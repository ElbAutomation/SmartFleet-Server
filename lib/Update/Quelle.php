<?php
// HTTPS-Abrufe (Spec 2026-09-28-server-updates, Abschnitt 8). curl, wenn
// vorhanden, sonst allow_url_fopen - beides nicht Pflicht; ohne beides gibt
// es kein automatisches Update. holen(): nur https, keine Weiterleitung,
// hoechstens $max Bytes, 3 s Verbindung / 8 s gesamt. kopf() und laden()
// fuer die Updates von GitHub: nur github.com und codeload.github.com.
declare(strict_types=1);

namespace FM\Update;

final class Quelle
{
    const HOSTS = array('github.com', 'codeload.github.com');
    const WEITERLEITUNGEN = 3;

    public static function moeglich(): bool
    {
        return self::moeglichAus(function_exists('curl_init'), (string)ini_get('allow_url_fopen'), stream_get_wrappers());
    }

    /**
     * allow_url_fopen=0 liefert ini_get() als "0", nicht als "" - ein Test auf
     * "nicht leer" meldete dann Netz, das es nicht gibt. Ohne openssl fehlt
     * ausserdem der https-Wrapper.
     */
    public static function moeglichAus(bool $curl, string $fopenIni, array $wrapper): bool
    {
        return $curl || (filter_var($fopenIni, FILTER_VALIDATE_BOOLEAN) && in_array('https', $wrapper, true));
    }

    /** https auf einen der Hosts von GitHub, sonst nichts. */
    public static function erlaubt(string $url): bool
    {
        return preg_match('#^https://([a-z0-9.-]+)/#i', $url, $m) === 1 && in_array(strtolower($m[1]), self::HOSTS, true);
    }

    /**
     * Status und Location einer Adresse, ohne der Weiterleitung zu folgen
     * (fuer releases/latest).
     *
     * @return array{status: int, location: string}
     */
    public static function kopf(string $url): array
    {
        $leer = array('status' => 0, 'location' => '');
        if (!self::erlaubt($url)) {
            return $leer;
        }
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            if ($c === false) {
                return $leer;
            }
            curl_setopt_array($c, array(
                CURLOPT_HTTPHEADER     => array('User-Agent: SmartFleet-Server'),
                CURLOPT_NOBODY         => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            ));
            curl_exec($c);
            $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            $loc = (string)curl_getinfo($c, CURLINFO_REDIRECT_URL);
            $fehler = curl_errno($c);
            curl_close($c);
            return $fehler === 0 ? array('status' => $status, 'location' => $loc) : $leer;
        }
        $h = self::oeffnen($url, 'HEAD', 8);
        if ($h === null) {
            return $leer;
        }
        $k = self::kopfAus(stream_get_meta_data($h));
        fclose($h);
        return $k;
    }

    /**
     * Laedt $url nach $ziel. Folgt hoechstens WEITERLEITUNGEN Weiterleitungen,
     * jede wieder nur zu GitHub. Mehr als $max Bytes oder mehr als $sekunden
     * gelten als Fehlschlag; $ziel ist danach geloescht.
     *
     * @return array{ok: bool, status: int, bytes: int}
     */
    public static function laden(string $url, string $ziel, int $max, int $sekunden): array
    {
        $status = 0;
        for ($i = 0; $i <= self::WEITERLEITUNGEN; $i++) {
            if (!self::erlaubt($url)) {
                break;
            }
            $r = self::ladenEinmal($url, $ziel, $max, $sekunden);
            $status = $r['status'];
            if (in_array($status, array(301, 302, 303, 307, 308), true) && $r['location'] !== '') {
                $url = $r['location'];
                continue;
            }
            if ($r['ok'] && $status === 200) {
                clearstatcache();
                return array('ok' => true, 'status' => 200, 'bytes' => (int)filesize($ziel));
            }
            break;
        }
        @unlink($ziel);
        return array('ok' => false, 'status' => $status, 'bytes' => 0);
    }

    /** Ein Abruf ohne Weiterleitung; der Koerper landet in $ziel. */
    private static function ladenEinmal(string $url, string $ziel, int $max, int $sekunden): array
    {
        $fehl = array('ok' => false, 'status' => 0, 'location' => '');
        $f = @fopen($ziel, 'wb');
        if ($f === false) {
            return $fehl;
        }
        $zuViel = false;
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            if ($c === false) {
                fclose($f);
                return $fehl;
            }
            $n = 0;
            curl_setopt_array($c, array(
                CURLOPT_HTTPHEADER     => array('User-Agent: SmartFleet-Server'),
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => $sekunden,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
                CURLOPT_WRITEFUNCTION  => function ($ch, string $teil) use ($f, &$n, $max, &$zuViel): int {
                    $n += strlen($teil);
                    if ($n > $max) {
                        $zuViel = true;
                        return 0;
                    }
                    return (int)fwrite($f, $teil);
                },
            ));
            curl_exec($c);
            $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            $loc = (string)curl_getinfo($c, CURLINFO_REDIRECT_URL);
            $fehler = curl_errno($c);
            curl_close($c);
            fclose($f);
            return array('ok' => $fehler === 0 && !$zuViel, 'status' => $status, 'location' => $loc);
        }
        $h = self::oeffnen($url, 'GET', $sekunden);
        if ($h === null) {
            fclose($f);
            return $fehl;
        }
        $k = self::kopfAus(stream_get_meta_data($h));
        $n = stream_copy_to_stream($h, $f, $max + 1);
        fclose($h);
        fclose($f);
        return array('ok' => $n !== false && $n <= $max, 'status' => $k['status'], 'location' => $k['location']);
    }

    /** @return resource|null */
    private static function oeffnen(string $url, string $methode, int $sekunden)
    {
        if (!self::moeglichAus(false, (string)ini_get('allow_url_fopen'), stream_get_wrappers())) {
            return null;
        }
        $ctx = stream_context_create(array(
            'http' => array('method' => $methode, 'header' => 'User-Agent: SmartFleet-Server', 'timeout' => $sekunden,
                'follow_location' => 0, 'ignore_errors' => true),
            'ssl'  => array('verify_peer' => true, 'verify_peer_name' => true),
        ));
        $h = @fopen($url, 'rb', false, $ctx);
        return $h === false ? null : $h;
    }

    /** Letzter Status und Location aus den Kopfzeilen eines fopen-Abrufs. */
    private static function kopfAus(array $meta): array
    {
        $status = 0;
        $loc = '';
        foreach (isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) ? $meta['wrapper_data'] : array() as $zeile) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$zeile, $m) === 1) {
                $status = (int)$m[1];
            } elseif (preg_match('#^Location:\s*(\S+)#i', (string)$zeile, $m) === 1) {
                $loc = $m[1];
            }
        }
        return array('status' => $status, 'location' => $loc);
    }

    public static function holen(string $url, int $von = -1, int $bis = -1, int $max = 2097152): array
    {
        $leer = array('status' => 0, 'body' => '');
        if (preg_match('#^https://[^/]+/#i', $url) !== 1) {
            return $leer;
        }
        $kopf = array('User-Agent: SmartFleet-Server');
        if ($von >= 0 && $bis >= $von) {
            $kopf[] = 'Range: bytes=' . $von . '-' . $bis;
        }
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            if ($c === false) {
                return $leer;
            }
            $body = '';
            curl_setopt_array($c, array(
                CURLOPT_HTTPHEADER     => $kopf,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
                CURLOPT_WRITEFUNCTION  => function ($ch, string $teil) use (&$body, $max): int {
                    if (strlen($body) + strlen($teil) > $max) {
                        return 0;
                    }
                    $body .= $teil;
                    return strlen($teil);
                },
            ));
            curl_exec($c);
            $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            $fehler = curl_errno($c);
            curl_close($c);
            return $fehler === 0 ? array('status' => $status, 'body' => $body) : $leer;
        }
        if (!self::moeglichAus(false, (string)ini_get('allow_url_fopen'), stream_get_wrappers())) {
            return $leer;
        }
        $ctx = stream_context_create(array(
            'http' => array('header' => implode("\r\n", $kopf), 'timeout' => 8, 'follow_location' => 0, 'ignore_errors' => true),
            'ssl'  => array('verify_peer' => true, 'verify_peer_name' => true),
        ));
        $h = @fopen($url, 'rb', false, $ctx);
        if ($h === false) {
            return $leer;
        }
        $body = (string)stream_get_contents($h, $max + 1);
        $meta = stream_get_meta_data($h);
        fclose($h);
        if (strlen($body) > $max) {
            return $leer;
        }
        $status = 0;
        foreach (isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) ? $meta['wrapper_data'] : array() as $zeile) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$zeile, $m) === 1) {
                $status = (int)$m[1];
            }
        }
        return array('status' => $status, 'body' => $body);
    }
}
