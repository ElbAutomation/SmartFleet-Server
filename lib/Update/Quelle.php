<?php
// HTTPS-Abruf fuer Versionsliste und Paket (Spec 2026-09-28-server-updates,
// Abschnitt 8). curl, wenn vorhanden, sonst allow_url_fopen - beides nicht
// Pflicht; ohne beides gibt es kein automatisches Update. Nur https, keine
// Weiterleitung, hoechstens $max Bytes, 3 s Verbindung / 8 s gesamt.
declare(strict_types=1);

namespace FM\Update;

final class Quelle
{
    const INDEX = 'https://smartfleetmanager.de/downloads/server/index.txt';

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

    /** Verzeichnis-URL der Versionsliste (mit abschliessendem Schraegstrich). */
    public static function basis(string $indexUrl): string
    {
        return substr($indexUrl, 0, (int)strrpos($indexUrl, '/') + 1);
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
