<?php
// Mini-Zertifikat: signiertes JSON in JWS-Kompaktform.
//
//   b64u(payload-json) "." b64u(signatur)
//
// Kein X.509 und damit kein ASN.1-Parser. Signiert wird IMMER die uebertragene
// Bytefolge b64u(payload-json), niemals ein neu serialisiertes Objekt - damit
// gibt es kein Kanonisierungsproblem.
declare(strict_types=1);

namespace FM;

use Exception;

// Harte Abhaengigkeiten selbst laden statt auf die Require-Liste des
// Aufrufers zu vertrauen (Fund 2026-09-05, siehe Lizenz::hat()-Kommentar):
// jede Funktion hier benutzt B64, encode()/verifyOne() zusaetzlich Ed - ein
// Aufrufer, der zufaellig keine der beiden vorher geladen hatte, bekam
// "Class 'FM\B64' not found" statt eines ordentlichen Fehlers.
require_once __DIR__ . '/B64.php';
require_once __DIR__ . '/Ed.php';

class CertException extends Exception
{
}

final class Cert
{
    const REQUIRED  = array('v', 'typ', 'sub', 'pub', 'iss', 'nbf', 'exp');
    const VALID_TYP = array('ca', 'srv', 'site');

    public static function encode(array $payload, string $signerSecret64): string
    {
        foreach (self::REQUIRED as $f) {
            if (!isset($payload[$f])) {
                throw new CertException('Pflichtfeld fehlt: ' . $f);
            }
        }
        if (!in_array($payload['typ'], self::VALID_TYP, true)) {
            throw new CertException('unbekannter typ');
        }
        if ((int)$payload['v'] !== 1) {
            throw new CertException('nur Formatversion 1');
        }
        foreach (array('v', 'nbf', 'exp') as $f) {
            $payload[$f] = (int)$payload[$f];
        }
        if (isset($payload['upd'])) {
            $payload['upd'] = (int)$payload['upd'];
        }
        ksort($payload);
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new CertException('Payload nicht kodierbar');
        }
        $b64 = B64::encode($json);
        return $b64 . '.' . B64::encode(Ed::sign($signerSecret64, $b64));
    }

    /** Liest ohne zu pruefen. Der Aufrufer MUSS danach verifyOne benutzen. */
    public static function decode(string $cert): array
    {
        if ($cert === '') {
            throw new CertException('leeres Zertifikat');
        }
        $parts = explode('.', $cert);
        if (count($parts) !== 2) {
            throw new CertException('erwartet genau zwei durch Punkt getrennte Teile');
        }
        $payload = json_decode(B64::decode($parts[0]), true);
        if (!is_array($payload)) {
            throw new CertException('Payload ist kein Objekt');
        }
        foreach (self::REQUIRED as $f) {
            if (!isset($payload[$f])) {
                throw new CertException('Pflichtfeld fehlt: ' . $f);
            }
        }
        // Typstrikt, im Gegensatz zur Perl-Seite (siehe Kommentar dort zu
        // _is_json_number/_is_json_string): PHPs is_string()/is_int()/
        // is_float() unterscheiden zuverlaessig zwischen JSON-Zahl und
        // JSON-String, deshalb wird hier auch eine als Zahl kodierte
        // Zeichenkette ("1787000000") abgelehnt statt akzeptiert.
        foreach (array('typ', 'sub', 'pub', 'iss') as $f) {
            if (!is_string($payload[$f])) {
                throw new CertException("Feld '$f' muss ein String sein");
            }
        }
        foreach (array('v', 'nbf', 'exp') as $f) {
            if (!is_int($payload[$f]) && !is_float($payload[$f])) {
                throw new CertException("Feld '$f' muss eine Zahl sein");
            }
        }
        if (isset($payload['tier']) && !is_string($payload['tier'])) {
            throw new CertException("Feld 'tier' muss ein String sein");
        }
        if (isset($payload['max_standorte'])
            && !is_int($payload['max_standorte']) && !is_float($payload['max_standorte'])) {
            throw new CertException("Feld 'max_standorte' muss eine Zahl sein");
        }
        // "Automatische Updates bis" (Spec 2026-09-28-server-updates, Abschnitt 6).
        if (isset($payload['upd']) && !is_int($payload['upd']) && !is_float($payload['upd'])) {
            throw new CertException("Feld 'upd' muss eine Zahl sein");
        }
        if (!in_array($payload['typ'], self::VALID_TYP, true)) {
            throw new CertException('unbekannter typ');
        }
        if ((int)$payload['v'] !== 1) {
            throw new CertException('nur Formatversion 1');
        }
        return $payload;
    }

    public static function verifyOne(string $cert, string $issuerPub32): bool
    {
        $parts = explode('.', $cert);
        if (count($parts) !== 2) {
            return false;
        }
        try {
            $sig = B64::decode($parts[1]);
        } catch (\Throwable $e) {
            return false;
        }
        // Geprueft wird ueber den UNVERAENDERTEN ersten Teil, so wie er ankam.
        return Ed::verify($issuerPub32, $parts[0], $sig);
    }

    /**
     * Prueft eine Kette aus genau zwei Gliedern (Blatt und Partner-CA) bis zu
     * einer eingebauten Wurzel und gibt das Blatt-Payload zurueck.
     *
     * Reihenfolge: erst Struktur, dann Signaturen, dann Zeit. Die Zeit kommt
     * bewusst zuletzt, damit ein abgelaufenes echtes Zertifikat von einem
     * gefaelschten unterscheidbar protokolliert werden kann.
     *
     * @param array $opts expect_typ (Pflicht), expect_sub, now, roots
     * @throws CertException
     */
    public static function verifyChain(string $chain, array $opts): array
    {
        if (!isset($opts['expect_typ'])) {
            throw new CertException('expect_typ ist Pflicht');
        }
        $expectTyp = $opts['expect_typ'];
        $now       = isset($opts['now']) ? (int)$opts['now'] : time();
        $roots     = isset($opts['roots']) ? $opts['roots'] : Roots::all();
        if (count($roots) === 0) {
            throw new CertException('keine Vertrauenswurzel bekannt');
        }
        if ($chain === '') {
            throw new CertException('leere Kette');
        }

        $parts = explode('~', $chain);
        if (count($parts) !== 2) {
            throw new CertException('Kette muss genau zwei Glieder haben, hat ' . count($parts));
        }

        $leaf = self::decode($parts[0]);
        $ca   = self::decode($parts[1]);

        if ($ca['typ'] !== 'ca') {
            throw new CertException("zweites Glied hat typ '" . $ca['typ'] . "', erwartet 'ca'");
        }
        if ($leaf['typ'] !== $expectTyp) {
            throw new CertException("Blatt hat typ '" . $leaf['typ'] . "', erwartet '" . $expectTyp . "'");
        }
        if ($leaf['iss'] !== $ca['sub']) {
            throw new CertException("Blatt nennt Aussteller '" . $leaf['iss']
                . "', die CA heisst '" . $ca['sub'] . "'");
        }
        if (!isset($roots[$ca['iss']])) {
            throw new CertException("unbekannte Wurzel '" . $ca['iss'] . "'");
        }
        if (!self::verifyOne($parts[1], $roots[$ca['iss']])) {
            throw new CertException('Signatur der CA ist ungueltig');
        }
        if (!self::verifyOne($parts[0], B64::decode($ca['pub']))) {
            throw new CertException('Signatur des Blatts ist ungueltig');
        }
        foreach (array('CA' => $ca, 'Blatt' => $leaf) as $what => $p) {
            if ($now < (int)$p['nbf']) {
                throw new CertException($what . ' ist noch nicht gueltig (nbf)');
            }
            if ($now > (int)$p['exp']) {
                throw new CertException($what . ' ist abgelaufen (exp)');
            }
        }
        if (isset($opts['expect_sub']) && $leaf['sub'] !== $opts['expect_sub']) {
            throw new CertException("Blatt gehoert zu '" . $leaf['sub']
                . "', erwartet '" . $opts['expect_sub'] . "'");
        }
        return $leaf;
    }
}
