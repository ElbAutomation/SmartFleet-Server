<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Elementkatalog.php';
require_once __DIR__ . '/ElementAnalyse.php';

final class ElementkatalogUpdate
{

    const INTERVALL = 604800;

    const WIEDERHOLUNG = 3600;

    const SCHRITT_PAUSE = 60;

    const QUELLE = 'https://raw.githubusercontent.com/mschlenstedt/LoxBerry-Plugin-Stats4Lox-NG/main/templates/lang/';
    const MAX_BYTES = 5242880;

    const MIN_TYPEN = 100;

    const MAX_NEUE = 50;

    const TYP_MUSTER = '/\A[A-Z0-9_ ]{1,80}\z/';

    const NAME_MAX = 120;

    const NAME_VERBOTEN = '/[\p{Cc}\p{Cf}\p{Cs}\p{Co}]/u';

    const IMPORT_MAX_BYTES = Elementkatalog::MAX_BYTES;

    const TIMEOUT = 5;
    const VERBINDUNG = 3;

    const SCHRITTE = array('de', 'en', 'ini');

    const DATEIEN = array(
        'de'  => 'loxelements_de.json',
        'en'  => 'loxelements_en.json',
        'ini' => 'loxelements_en.ini',
    );

    const ZWISCHEN = 'import_quelle_';

    const IMPORT = 'elements_import.json';

    const META_LETZTER   = 'elemente_letzter_lauf';
    const META_SCHRITT   = 'elemente_schritt';
    const META_ABLEHNUNG = 'elemente_ablehnung';

    public static function faellig(PDO $pdo, int $now): bool
    {
        $pdo->prepare('INSERT IGNORE INTO fm_meta (k,v) VALUES (?,?)')->execute(array(self::META_LETZTER, '0'));
        $st = $pdo->prepare('UPDATE fm_meta SET v = ? WHERE k = ? AND CAST(v AS SIGNED) <= ?');
        $st->execute(array((string)$now, self::META_LETZTER, $now - self::INTERVALL));
        return $st->rowCount() === 1;
    }

    private static function meta(PDO $pdo, string $k): ?string
    {
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array($k));
        $r = $st->fetch();
        return $r ? (string)$r['v'] : null;
    }

    private static function metaSetzen(PDO $pdo, string $k, string $v): void
    {
        $pdo->prepare('INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute(array($k, $v));
    }

    public static function aktiv(array $cfg): bool
    {
        if (array_key_exists('elementkatalog_update', $cfg) && $cfg['elementkatalog_update'] === false) {
            return false;
        }
        return self::verzeichnis($cfg) !== null && self::quelle($cfg) !== null;
    }

    private static function verzeichnis(array $cfg): ?string
    {
        if (!isset($cfg['data_dir']) || !is_string($cfg['data_dir']) || $cfg['data_dir'] === '') {
            return null;
        }
        return rtrim($cfg['data_dir'], '/') . '/elemente';
    }

    public static function quelle(array $cfg): ?string
    {
        $q = isset($cfg['elementkatalog_quelle']) && is_string($cfg['elementkatalog_quelle']) && $cfg['elementkatalog_quelle'] !== ''
            ? rtrim($cfg['elementkatalog_quelle'], '/') . '/' : self::QUELLE;
        return preg_match('#^https://[^/]#i', $q) === 1 ? $q : null;
    }

    public static function curlOptionen(array $kopf): array
    {
        $https = defined('CURLPROTO_HTTPS') ? CURLPROTO_HTTPS : 2;
        return array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::VERBINDUNG,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => $https,
            CURLOPT_REDIR_PROTOCOLS => $https,
            CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            CURLOPT_HTTPHEADER => $kopf,
        );
    }

    public static function schreiber(string &$puffer): callable
    {
        return function ($c, string $teil) use (&$puffer) {
            if (strlen($puffer) + strlen($teil) > self::MAX_BYTES) {
                return 0;
            }
            $puffer .= $teil;
            return strlen($teil);
        };
    }

    public static function kopfleser(string &$etag): callable
    {
        return function ($c, string $zeile) use (&$etag) {
            if (stripos($zeile, 'HTTP/') === 0) {
                $etag = '';
            } elseif (stripos($zeile, 'etag:') === 0) {
                $etag = trim(substr($zeile, 5));
            }
            return strlen($zeile);
        };
    }

    public static function holen(string $url, ?string $etag): array
    {
        $leer = array('status' => 0, 'body' => '', 'etag' => '');
        if (preg_match('#^https://#i', $url) !== 1) {
            return $leer;
        }
        $kopf = array('User-Agent: SmartFleet');
        if ($etag !== null && $etag !== '') {
            $kopf[] = 'If-None-Match: ' . $etag;
        }
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            if ($c === false) {
                return $leer;
            }
            $body = '';
            $et = '';
            curl_setopt_array($c, self::curlOptionen($kopf) + array(
                CURLOPT_WRITEFUNCTION => self::schreiber($body),
                CURLOPT_HEADERFUNCTION => self::kopfleser($et),
            ));
            $ok = curl_exec($c);
            $status = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
            curl_close($c);
            if ($ok === false) {
                return $leer;
            }
            return array('status' => $status, 'body' => $body, 'etag' => $et);
        }
        if (!ini_get('allow_url_fopen')) {
            return $leer;
        }
        $ctx = stream_context_create(array('http' => array('method' => 'GET', 'timeout' => self::TIMEOUT,
            'follow_location' => 0, 'ignore_errors' => true, 'header' => implode("\r\n", $kopf))));
        $body = @file_get_contents($url, false, $ctx, 0, self::MAX_BYTES + 1);
        if ($body === false) {
            return $leer;
        }
        $status = 0;
        $et = '';
        foreach (isset($http_response_header) && is_array($http_response_header) ? $http_response_header : array() as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m) === 1) {
                $status = (int)$m[1];
                $et = '';
            } elseif (stripos($h, 'etag:') === 0) {
                $et = trim(substr($h, 5));
            }
        }
        return array('status' => $status, 'body' => $body, 'etag' => $et);
    }

    private static function nameOk(string $n): bool
    {
        if ($n === '') {
            return true;
        }
        return mb_check_encoding($n, 'UTF-8')
            && mb_strlen($n, 'UTF-8') <= self::NAME_MAX
            && preg_match(self::NAME_VERBOTEN, $n) !== 1;
    }

    public static function parseJson(string $body): ?array
    {
        $a = json_decode($body, true);
        if (!is_array($a) || count($a) < self::MIN_TYPEN) {
            return null;
        }
        $t = array();
        foreach ($a as $typ => $e) {
            $k = strtoupper(trim((string)$typ));
            if (preg_match(self::TYP_MUSTER, $k) !== 1 || !is_array($e)) {
                return null;
            }
            if (isset($e['outputs'])) {
                if (!is_array($e['outputs'])) {
                    return null;
                }
                foreach ($e['outputs'] as $o) {
                    if (!is_array($o) || !isset($o['name']) || !is_string($o['name']) || $o['name'] === '') {
                        return null;
                    }

                    if (array_key_exists('shortname', $o) && $o['shortname'] !== null && !is_string($o['shortname'])) {
                        return null;
                    }
                }
            }
            $n = isset($e['localname']) && is_string($e['localname']) ? trim($e['localname']) : '';
            if (!self::nameOk($n)) {
                return null;
            }

            if (!isset($t[$k]) || $t[$k] === '') {
                $t[$k] = $n;
            }
        }
        return count($t) >= self::MIN_TYPEN ? $t : null;
    }

    public static function parseIni(string $body): ?array
    {
        $zeilen = preg_split('/\r?\n/', $body);
        if (!is_array($zeilen)) {
            return null;
        }
        $t = array();
        $drin = false;
        foreach ($zeilen as $z) {
            if (preg_match('/\A\s*\[(.*?)\]\s*\z/', $z, $m) === 1) {
                $drin = strtoupper(trim($m[1])) === 'ELEMENTS';
                continue;
            }
            if (!$drin || preg_match('/\A\s*(.+?)\s*=\s*"(.*)"\s*\z/', $z, $m) !== 1) {
                continue;
            }
            $k = strtoupper(trim($m[1]));
            $n = trim($m[2]);
            if (preg_match(self::TYP_MUSTER, $k) !== 1 || !self::nameOk($n)) {
                return null;
            }
            $t[$k] = $n;
        }
        return count($t) >= self::MIN_TYPEN ? $t : null;
    }

    private static function mischen(array $q, array $paket): array
    {
        $alle = array_keys($q['de'] + $q['en'] + $q['ini']);
        sort($alle, SORT_STRING);
        $out = array();
        foreach ($alle as $typ) {
            if (isset($paket[$typ])) {
                continue;
            }
            $name = array();
            foreach (array('de', 'en') as $s) {
                if (isset($q[$s][$typ]) && $q[$s][$typ] !== '') {
                    $name[$s] = $q[$s][$typ];
                }
            }
            if (isset($q['ini'][$typ]) && $q['ini'][$typ] !== '') {
                foreach (array('en', 'de') as $s) {
                    if (!isset($name[$s])) {
                        $name[$s] = $q['ini'][$typ];
                    }
                }
            }
            if (!isset($name['de']) && isset($name['en'])) {
                $name['de'] = $name['en'];
            }
            if (!isset($name['en']) && isset($name['de'])) {
                $name['en'] = $name['de'];
            }
            $e = array('art' => 'unbekannt');
            if (count($name) > 0) {
                ksort($name);
                $e['name'] = $name;
            }
            $out[$typ] = $e;
        }
        return $out;
    }

    private static function leseZwischen(string $pfad): ?array
    {
        $j = @file_get_contents($pfad);
        if ($j === false || $j === '') {
            return null;
        }
        $a = json_decode($j, true);
        if (!is_array($a) || !isset($a['typen']) || !is_array($a['typen']) || count($a['typen']) < self::MIN_TYPEN) {
            return null;
        }
        $t = array();
        foreach ($a['typen'] as $k => $v) {
            $t[(string)$k] = is_string($v) ? $v : '';
        }
        return $t;
    }

    private static function schreibeDatei(string $pfad, string $inhalt): bool
    {
        $d = dirname($pfad);
        if (!is_dir($d) && !@mkdir($d, 0750, true) && !is_dir($d)) {
            return false;
        }
        $tmp = $pfad . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $inhalt) === false) {
            @unlink($tmp);
            return false;
        }
        @chmod($tmp, 0640);
        if (!@rename($tmp, $pfad)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    private static function antwort(string $status, string $schritt, int $dateien, string $grund = ''): array
    {
        return array('status' => $status, 'schritt' => $schritt, 'dateien' => $dateien, 'grund' => $grund);
    }

    private static function fehlschlag(PDO $pdo, int $now, string $schritt): array
    {
        self::metaSetzen($pdo, self::META_LETZTER, (string)($now - self::INTERVALL + self::WIEDERHOLUNG));
        return self::antwort('fehler', $schritt, 0);
    }

    private static function ablehnen(PDO $pdo, int $now, string $schritt, string $grund, array $typen): array
    {
        self::metaSetzen($pdo, self::META_ABLEHNUNG, $grund);
        self::metaSetzen($pdo, self::META_LETZTER, (string)$now);

        error_log('FM Elementkatalog-Import abgelehnt: ' . $grund . ' (' . count($typen) . ': '
            . implode(', ', array_slice($typen, 0, 10)) . (count($typen) > 10 ? ', ...' : '') . ')');
        return self::antwort('abgelehnt', $schritt, 0, $grund);
    }

    public static function pruefen(PDO $pdo, array $cfg, int $now, ?callable $holen = null): array
    {
        try {
            return self::lauf($pdo, $cfg, $now, $holen);
        } catch (\Throwable $e) {

            error_log('FM Elementkatalog-Import: Ausnahme - ' . $e->getMessage());
            try {
                return self::fehlschlag($pdo, $now, '');
            } catch (\Throwable $e2) {
                return self::antwort('fehler', '', 0);
            }
        }
    }

    private static function lauf(PDO $pdo, array $cfg, int $now, ?callable $holen): array
    {
        if (array_key_exists('elementkatalog_update', $cfg) && $cfg['elementkatalog_update'] === false) {
            return self::antwort('aus', '', 0);
        }
        $quelle = self::quelle($cfg);
        $ziel   = self::verzeichnis($cfg);
        if ($ziel === null || $quelle === null) {
            return self::antwort('fehler', '', 0);
        }
        $holen = $holen !== null ? $holen : array(__CLASS__, 'holen');

        $nr = (int)(string)self::meta($pdo, self::META_SCHRITT);
        if ($nr < 0 || $nr > 2) {
            $nr = 0;
        }
        $schritt = self::SCHRITTE[$nr];
        $name    = self::DATEIEN[$schritt];
        $cache   = $ziel . '/' . self::ZWISCHEN . $schritt . '.json';

        $qhash = sha1($quelle . $name);
        $etag = self::leseZwischen($cache) !== null && self::meta($pdo, 'elemente_quelle_' . $schritt) === $qhash
            ? self::meta($pdo, 'elemente_etag_' . $schritt) : null;
        if ($etag === '') {
            $etag = null;
        }
        try {
            $r = $holen($quelle . $name, $etag);
        } catch (\Throwable $e) {
            $r = array('status' => 0, 'body' => '', 'etag' => '');
        }
        $status = isset($r['status']) ? (int)$r['status'] : 0;
        $body   = isset($r['body']) && is_string($r['body']) ? $r['body'] : '';
        $neu    = 0;
        if ($status === 304 && $etag !== null) {

            $neu = 0;
        } elseif ($status !== 200 || $body === '') {

            return self::fehlschlag($pdo, $now, $schritt);
        } elseif (strlen($body) > self::MAX_BYTES) {
            return self::ablehnen($pdo, $now, $schritt, 'zu_gross', array($name));
        } elseif (!mb_check_encoding($body, 'UTF-8')) {
            return self::ablehnen($pdo, $now, $schritt, 'kein_utf8', array($name));
        } else {
            $typen = $schritt === 'ini' ? self::parseIni($body) : self::parseJson($body);
            if ($typen === null) {
                return self::ablehnen($pdo, $now, $schritt, 'quelle_ungueltig', array($name));
            }
            $inhalt = json_encode(array('typen' => $typen));

            if (!is_string($inhalt) || !self::schreibeDatei($cache, $inhalt)) {
                return self::fehlschlag($pdo, $now, $schritt);
            }
            self::metaSetzen($pdo, 'elemente_etag_' . $schritt, isset($r['etag']) ? (string)$r['etag'] : '');
            self::metaSetzen($pdo, 'elemente_quelle_' . $schritt, $qhash);
            $neu = 1;
        }

        if ($nr < 2) {
            self::metaSetzen($pdo, self::META_SCHRITT, (string)($nr + 1));
            self::metaSetzen($pdo, self::META_LETZTER, (string)($now - self::INTERVALL + self::SCHRITT_PAUSE));
            return self::antwort('schritt', $schritt, $neu);
        }
        self::metaSetzen($pdo, self::META_SCHRITT, '0');
        return self::abschluss($pdo, $cfg, $ziel, $now, $schritt, $neu);
    }

    private static function abschluss(PDO $pdo, array $cfg, string $ziel, int $now, string $schritt, int $neu): array
    {
        $q = array();
        foreach (self::SCHRITTE as $s) {
            $t = self::leseZwischen($ziel . '/' . self::ZWISCHEN . $s . '.json');
            if ($t === null) {

                self::metaSetzen($pdo, self::META_SCHRITT, '0');
                return self::fehlschlag($pdo, $now, $schritt);
            }
            $q[$s] = $t;
        }
        Elementkatalog::konfiguriere($cfg);
        $paket = Elementkatalog::paket();
        $union = $q['de'] + $q['en'] + $q['ini'];

        $fehlend = array();
        foreach ($paket as $typ => $e) {
            if (count($e['name']) === 0) {
                continue;
            }
            if (!array_key_exists($typ, $union)) {
                $fehlend[] = (string)$typ;
            }
        }
        if (count($fehlend) > 0) {
            return self::ablehnen($pdo, $now, $schritt, 'fehlende_typen', $fehlend);
        }

        $out = self::mischen($q, $paket);
        $pfad = $ziel . '/' . self::IMPORT;
        $vorher = @file_get_contents($pfad);
        $vorher = $vorher === false ? '' : $vorher;
        $alt = json_decode($vorher, true);
        $alt = is_array($alt) ? $alt : array();

        $neueTypen = array();
        foreach ($out as $typ => $e) {
            if (!array_key_exists($typ, $alt)) {
                $neueTypen[] = (string)$typ;
            }
        }
        if (count($neueTypen) > self::MAX_NEUE) {
            return self::ablehnen($pdo, $now, $schritt, 'zu_viele_neue', $neueTypen);
        }

        $text = count($out) > 0
            ? json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : '{}';
        if (!is_string($text)) {
            return self::fehlschlag($pdo, $now, $schritt);
        }
        if (strlen($text) > self::IMPORT_MAX_BYTES) {
            return self::ablehnen($pdo, $now, $schritt, 'import_zu_gross', array(strlen($text) . ' Byte'));
        }
        $geaendert = $text !== $vorher;
        if ($geaendert) {
            if (!self::schreibeDatei($pfad, $text)) {
                return self::fehlschlag($pdo, $now, $schritt);
            }

            Elementkatalog::zuruecksetzen();
        }
        self::metaSetzen($pdo, self::META_ABLEHNUNG, '');
        self::metaSetzen($pdo, self::META_LETZTER, (string)$now);

        try {
            ElementAnalyse::abgleichen($pdo, $cfg);
        } catch (\Throwable $e) {
            error_log('FM Elementkatalog-Import: Abgleich fehlgeschlagen: ' . $e->getMessage());
        }
        return self::antwort($geaendert ? 'aktualisiert' : 'aktuell', $schritt, $neu);
    }
}
