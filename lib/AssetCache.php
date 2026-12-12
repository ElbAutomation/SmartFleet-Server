<?php
declare(strict_types=1);

// Browser-Cache und Kompression fuer die versionierten Assets der Partner-UI
// (Serveroptimierung M21). Header- und Deflate-Anweisungen in einer .htaccess
// brauchen AllowOverride FileInfo und die passenden Module - fehlt eines,
// antwortet Apache fuer das ganze Verzeichnis mit 500, und ein <IfModule>
// schuetzt davor nicht. Entscheidung 2026-10-26: nur, wenn die Installation
// vorher geprueft hat, dass es keinen 500 gibt.
//
// Deshalb: In einem Testverzeichnis unter ui/assets dieselben Regeln, eine
// Probedatei, Abruf ueber base_url. Nur bei 200, unveraendertem Inhalt und
// gesetztem Cache-Control entsteht ui/assets/.htaccess. Die Pruefung laeuft
// taeglich wieder (Api\Sync): aendert der Hoster etwas, scheitert der Abruf im
// Testverzeichnis (es erbt die Regeln des Elternverzeichnisses), und die
// .htaccess wird wieder entfernt.

namespace FM;

require_once __DIR__ . '/Datei.php';

final class AssetCache
{
    /** Abstand der Pruefungen (Sekunden). */
    const PRUEF_ABSTAND = 86400;

    /** Erste Zeile jeder von hier geschriebenen .htaccess - nur solche werden ersetzt oder entfernt. */
    const MARKE = '# SmartFleet: Browser-Cache fuer versionierte Assets (automatisch geprueft)';

    const REGELN = self::MARKE . "\n"
        . "<IfModule mod_headers.c>\n"
        . "  <If \"%{QUERY_STRING} =~ /(^|&)v=/\">\n"
        . "    Header set Cache-Control \"public, max-age=31536000, immutable\"\n"
        . "  </If>\n"
        . "</IfModule>\n"
        . "<IfModule mod_deflate.c>\n"
        . "  AddOutputFilterByType DEFLATE text/css application/javascript text/javascript\n"
        . "</IfModule>\n";

    /**
     * @param callable|null $holen fn(string $url): array{status:int,header:string,body:string} (Test-Haken)
     * @return string|null 'ok', 'nein' oder null (keine base_url / Verzeichnis nicht beschreibbar)
     */
    public static function pruefen(array $cfg, ?callable $holen = null, ?string $assets = null): ?string
    {
        $basis = isset($cfg['base_url']) && is_string($cfg['base_url']) ? rtrim($cfg['base_url'], '/') : '';
        $assets = $assets !== null ? $assets : __DIR__ . '/../ui/assets';
        if ($basis === '' || !is_dir($assets) || !is_writable($assets)) {
            return null;
        }
        $holen = $holen !== null ? $holen : array(self::class, 'holen');

        // Ohne fuehrenden Punkt: viele Hoster sperren Punktdateien global.
        $name = 'fmcachetest-' . bin2hex(random_bytes(6));
        $test = $assets . '/' . $name;
        $inhalt = 'fm-' . bin2hex(random_bytes(6));
        $ok = false;
        if (@mkdir($test, 0755) && @file_put_contents($test . '/.htaccess', self::REGELN) !== false
            && @file_put_contents($test . '/probe.txt', $inhalt) !== false) {
            $r = $holen($basis . '/ui/assets/' . $name . '/probe.txt?v=1');
            $ok = isset($r['status'], $r['header'], $r['body']) && (int)$r['status'] === 200
                && trim((string)$r['body']) === $inhalt
                && preg_match('/^cache-control:.*max-age=31536000/mi', (string)$r['header']) === 1;
        }
        @unlink($test . '/probe.txt');
        @unlink($test . '/.htaccess');
        @rmdir($test);

        $ziel = $assets . '/.htaccess';
        $vorhanden = is_file($ziel) ? (string)@file_get_contents($ziel) : null;
        $unsere = $vorhanden === null || strpos($vorhanden, self::MARKE) === 0;
        if ($ok) {
            if ($unsere && $vorhanden !== self::REGELN) {
                return Datei::atomar($ziel, self::REGELN) ? 'ok' : null;
            }
            return 'ok';
        }
        if ($vorhanden !== null && $unsere) {
            @unlink($ziel);
        }
        return 'nein';
    }

    /** GET mit 3 s Zeitgrenze, ohne Weiterleitung. @return array{status:int,header:string,body:string} */
    public static function holen(string $url): array
    {
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            curl_setopt_array($c, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 3,
                CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_FOLLOWLOCATION => false));
            $roh = curl_exec($c);
            $status = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
            $kopf = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
            curl_close($c);
            if (!is_string($roh)) {
                return array('status' => 0, 'header' => '', 'body' => '');
            }
            return array('status' => $status, 'header' => substr($roh, 0, $kopf), 'body' => (string)substr($roh, $kopf));
        }
        $ctx = stream_context_create(array('http' => array('timeout' => 3, 'follow_location' => 0, 'ignore_errors' => true)));
        $body = @file_get_contents($url, false, $ctx);
        $kopf = isset($http_response_header) && is_array($http_response_header) ? $http_response_header : array();
        $status = 0;
        if (isset($kopf[0]) && preg_match('/\s(\d{3})\s/', $kopf[0] . ' ', $m)) {
            $status = (int)$m[1];
        }
        return array('status' => $status, 'header' => implode("\r\n", $kopf), 'body' => is_string($body) ? $body : '');
    }
}
