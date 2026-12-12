<?php
declare(strict_types=1);

namespace FM;

// TOTP nach RFC 6238 (auf Basis von HOTP, RFC 4226), SHA-1, 30-Sekunden-Schritt.
// Der QR-Code ist reine Bequemlichkeit beim Einrichten - Geheimnis und URI
// stehen ohnehin als Text daneben, siehe qrSvg().
class Totp
{
    // Base32 nach RFC 4648, nur die Dekodierung wird fuer code() gebraucht.
    private static function b32decode(string $s): string
    {
        $al = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split(strtoupper(rtrim($s, '='))) as $c) {
            $p = strpos($al, $c);
            if ($p === false) {
                continue;   // Muell ueberspringen statt zu sterben
            }
            $bits .= str_pad(decbin($p), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $b) {
            if (strlen($b) === 8) {
                $out .= chr(bindec($b));
            }
        }
        return $out;
    }

    // Gegenstueck fuer secret(): 20 zufaellige Byte ergeben exakt 32
    // Base32-Zeichen, ohne Fuellzeichen - 160 Bit sind durch 5 teilbar.
    private static function b32encode(string $bin): string
    {
        $al = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($bin) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }
            $out .= $al[bindec($chunk)];
        }
        return $out;
    }

    public static function secret(): string
    {
        return self::b32encode(random_bytes(20));
    }

    public static function code(string $secret, int $zeit, int $stellen = 6): string
    {
        $key = self::b32decode($secret);
        // Der Zaehler ist 64 Bit. PHP 7.4 hat kein portables pack('J'), und auf
        // einer 32-Bit-Plattform braeche es - deshalb zwei 32-Bit-Woerter, das
        // obere ist bis zum Jahr 2106 ohnehin null.
        $ctr = pack('N*', 0, (int)floor($zeit / 30));
        $h = hash_hmac('sha1', $ctr, $key, true);
        $o = ord($h[19]) & 0xf;
        $v = ((ord($h[$o])     & 0x7f) << 24)
           | ((ord($h[$o + 1]) & 0xff) << 16)
           | ((ord($h[$o + 2]) & 0xff) << 8)
           |  (ord($h[$o + 3]) & 0xff);
        return str_pad((string)($v % (10 ** $stellen)), $stellen, '0', STR_PAD_LEFT);
    }

    // Vergleich ueber hash_equals - ein "===" wuerde ueber die Laufzeit
    // verraten, wie viele Stellen bereits stimmen. Immer 6 Stellen, wie der
    // Standardwert von code(); eine falsche Laenge wird sofort abgelehnt,
    // statt sie an code() mit variabler Stellenzahl weiterzureichen.
    //
    // toleranz=2 statt 1 (Partner-Rueckmeldung 2026-09-06: ein nachweislich
    // richtiger Code aus der App wurde abgelehnt). Nachgerechnet: der Code
    // war fuer ein 30-Sekunden-Fenster gueltig, das zum Zeitpunkt der
    // Pruefung schon laenger als die alte Toleranz von +-30s zurueck lag -
    // die Zeit zum Ablesen, Abtippen und Abschicken allein kann das schon
    // ausschoepfen, ganz ohne Uhrenabweichung des Telefons. +-60s (5 Schritte
    // insgesamt) ist die in TOTP-Implementierungen uebliche Groessenordnung
    // und bleibt fuer einen zweiten Faktor immer noch ein kurzes Fenster.
    public static function check(string $secret, string $eingabe, int $zeit, int $toleranz = 2): bool
    {
        if ($secret === '' || preg_match('/\A[0-9]{6}\z/', $eingabe) !== 1) {
            return false;
        }
        for ($i = -$toleranz; $i <= $toleranz; $i++) {
            if (hash_equals(self::code($secret, $zeit + $i * 30), $eingabe)) {
                return true;
            }
        }
        return false;
    }

    // otpauth-URI zum Einrichten in einer Authenticator-App.
    public static function uri(string $secret, string $konto, string $aussteller): string
    {
        $label = rawurlencode($aussteller) . ':' . rawurlencode($konto);
        $params = http_build_query(array(
            'secret'    => $secret,
            'issuer'    => $aussteller,
            'algorithm' => 'SHA1',
            'digits'    => 6,
            'period'    => 30,
        ));
        return 'otpauth://totp/' . $label . '?' . $params;
    }

    // Das Geheimnis in Vierergruppen zum fehlerfreien Abtippen von Hand.
    public static function gruppen(string $secret): string
    {
        if ($secret === '') {
            return '';
        }
        return trim(chunk_split($secret, 4, ' '));
    }

    // QR-Code als SVG ueber BaconQrCode 2.0.8 (mitgeliefert, siehe
    // vendor/VERSIONEN.md). DIES IST DIE EINZIGE STELLE IM PROJEKT, DIE
    // BaconQrCode ERWAEHNEN DARF - 2.0.8 ist die letzte Fassung fuer PHP 7.4,
    // ab 3.0 wird 8.1 verlangt. Wer die Bibliothek ersetzen muss, aendert
    // genau diese eine Funktion.
    //
    // Scheitert die Erzeugung, gibt es KEINEN QR-Code - aber die Einrichtung
    // bleibt moeglich, weil Geheimnis und URI ohnehin als Text danebenstehen.
    // Deshalb hier eine leere Zeichenkette statt einer Ausnahme: ein QR-Code
    // ist Bequemlichkeit, kein Sicherheitsmerkmal.
    public static function qrSvg(string $text, int $groesse = 240): string
    {
        if ($text === '') {
            return '';
        }
        // require_once auf eine FEHLENDE Datei ist ein Fatal Error, den kein
        // try/catch faengt - der Einrichtungsdialog waere dann tot, statt nur
        // ohne QR-Code auszukommen. Genau dieser Fall ist beim Bauen schon
        // eingetreten: vendor/ fehlte im Tarball zur Testmaschine.
        // Deshalb erst pruefen, ob die Datei da ist.
        $vendor = __DIR__ . '/Vendor.php';
        if (!is_file($vendor)) {
            return '';
        }
        try {
            require_once $vendor;
            $renderer = new \BaconQrCode\Renderer\ImageRenderer(
                new \BaconQrCode\Renderer\RendererStyle\RendererStyle($groesse, 1),
                new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
            );
            $writer = new \BaconQrCode\Writer($renderer);
            return $writer->writeString($text);
        } catch (\Throwable $e) {
            return '';
        }
    }
}
