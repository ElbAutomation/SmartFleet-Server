<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Elementkatalog.php';
require_once __DIR__ . '/Chart.php';
require_once __DIR__ . '/ChartKatalog.php';

final class ElementAnalyse
{

    const AGENT_MAX = 50;

    const VERSUCHE_MAX = 3;

    const AUSLIEFERPAUSE = 60;

    const EP_MAX = 50;

    const EP_REQUEST_MAX = 200;

    const AUSGAENGE_MAX = 64;

    const WARTESCHLANGE_MAX = 500;

    const VERFALL = 3600;

    const CUSTOM_MAX = 2000;

    const SCAN_VERSUCHE_JE_POLL = 2;

    const TYP_MUSTER = '/\A[A-Za-z0-9_ ]{1,80}\z/';

    const SCAN_PAUSE = 300;

    const DATEI = 'elements_custom.json';

    const HINWEIS_VORSICHT      = 'vorsicht';
    const HINWEIS_OHNE_AUSGANG  = 'ohne_ausgang';
    const HINWEIS_FEHLGESCHLAGEN = 'fehlgeschlagen';

    const HINWEIS_TAGE = 604800;

    const WARTUNG_INTERVALL = 3600;

    const META_WARTUNG = 'element_wartung_last';

    const DATEI_MAX_BYTES = Elementkatalog::MAX_BYTES;

    private static $tabelle = array();

    private static $fehltGemeldet = false;

    private static function tabelleDa(PDO $pdo): bool
    {
        $id = spl_object_id($pdo);
        if (isset(self::$tabelle[$id]) && self::$tabelle[$id][0] === $pdo) {
            return self::$tabelle[$id][1];
        }
        $da = true;
        try {
            $pdo->query('SELECT 1 FROM fm_element_pruefung LIMIT 1')->fetchColumn();
        } catch (\Throwable $e) {

            if (!self::fehltTabelle($e)) {
                throw $e;
            }
            $da = false;
            if (!self::$fehltGemeldet) {
                self::$fehltGemeldet = true;
                error_log('FM ElementAnalyse: fm_element_pruefung fehlt - Migration noch nicht gelaufen');
            }
        }
        self::$tabelle[$id] = array($pdo, $da);
        return $da;
    }

    private static function fehltTabelle(\Throwable $e): bool
    {
        if (!($e instanceof \PDOException)) {
            return false;
        }
        if ((string)$e->getCode() === '42S02') {
            return true;
        }
        return is_array($e->errorInfo) && isset($e->errorInfo[0]) && (string)$e->errorInfo[0] === '42S02';
    }

    private static function verzeichnis(array $cfg): ?string
    {
        if (!isset($cfg['data_dir']) || !is_string($cfg['data_dir']) || $cfg['data_dir'] === '') {
            return null;
        }
        return rtrim($cfg['data_dir'], '/') . '/elemente';
    }

    public static function custom(array $cfg): array
    {
        $d = self::verzeichnis($cfg);
        if ($d === null) {
            return array();
        }
        $j = self::lesen($d . '/' . self::DATEI);
        if ($j === null) {
            return array();
        }
        $a = json_decode($j, true);
        return is_array($a) ? $a : array();
    }

    private static function lesen(string $pfad): ?string
    {
        $j = @file_get_contents($pfad, false, null, 0, self::DATEI_MAX_BYTES + 1);
        if ($j === false || $j === '') {
            return null;
        }
        if (strlen($j) > self::DATEI_MAX_BYTES) {
            error_log('FM ElementAnalyse: ' . self::DATEI . ' ueber ' . self::DATEI_MAX_BYTES . ' Byte - ignoriert');
            return null;
        }
        return $j;
    }

    private static function schreiben(array $cfg, callable $aendern): bool
    {
        $d = self::verzeichnis($cfg);
        if ($d === null) {
            return false;
        }
        if (!is_dir($d) && !@mkdir($d, 0750, true) && !is_dir($d)) {
            return false;
        }
        $sperre = @fopen($d . '/.' . self::DATEI . '.lock', 'c');
        if ($sperre === false) {
            return false;
        }
        try {
            if (!flock($sperre, LOCK_EX)) {
                return false;
            }

            if (is_file($d . '/' . self::DATEI) && filesize($d . '/' . self::DATEI) > self::DATEI_MAX_BYTES) {
                error_log('FM ElementAnalyse: ' . self::DATEI . ' ist zu gross - nicht geschrieben');
                return false;
            }
            $j   = self::lesen($d . '/' . self::DATEI);
            $alt = ($j === null) ? array() : json_decode($j, true);
            if (!is_array($alt)) {
                $alt = array();
            }
            $neu = $aendern($alt);
            if ($neu === null) {
                return true;
            }
            if (!is_array($neu)) {
                return false;
            }
            if (count($neu) > self::CUSTOM_MAX) {

                $behalten = array();
                foreach ($neu as $k => $v) {
                    if (array_key_exists($k, $alt)) {
                        $behalten[$k] = $v;
                    }
                }
                $platz = self::CUSTOM_MAX - count($behalten);
                $abgelehnt = 0;
                foreach ($neu as $k => $v) {
                    if (array_key_exists($k, $alt)) {
                        continue;
                    }
                    if ($platz > 0) {
                        $behalten[$k] = $v;
                        $platz--;
                    } else {
                        $abgelehnt++;
                    }
                }
                if ($abgelehnt > 0) {
                    error_log('FM ElementAnalyse: elements_custom.json am Limit von ' . self::CUSTOM_MAX
                        . ' Typen - ' . $abgelehnt . ' neue abgelehnt');
                }
                $neu = $behalten;
            }
            ksort($neu);
            $text = json_encode($neu, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($text === false) {
                return false;
            }

            if (strlen($text) > self::DATEI_MAX_BYTES) {
                error_log('FM ElementAnalyse: ' . self::DATEI . ' wuerde ' . strlen($text)
                    . ' Byte - ueber der Grenze von ' . self::DATEI_MAX_BYTES . ', nicht geschrieben');
                return false;
            }
            $tmp = $d . '/' . self::DATEI . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $text) === false) {
                @unlink($tmp);
                return false;
            }
            @chmod($tmp, 0640);
            if (!@rename($tmp, $d . '/' . self::DATEI)) {
                @unlink($tmp);
                return false;
            }

            Elementkatalog::zuruecksetzen();
            return true;
        } finally {
            flock($sperre, LOCK_UN);
            fclose($sperre);
        }
    }

    private static function eintrag(string $art, array $live, string $typ, int $now, string $hinweis = '', bool $gemeldet = false): array
    {
        $e = array('art' => $art);
        $namen = array();
        foreach (array('de', 'en') as $s) {
            $nm = Elementkatalog::name($typ, $s);
            if ($nm !== null && $nm !== '') {
                $namen[$s] = $nm;
            }
        }
        if (count($namen) > 0) {
            $e['name'] = $namen;
        }
        $aus = array();
        foreach ($live as $l) {
            $o = array('live' => $l);

            $txt = array();
            foreach (array('de', 'en') as $s) {
                $t = Elementkatalog::text($typ, $l, $s);
                if ($t !== null && $t !== '') {
                    $txt[$s] = $t;
                }
            }
            if (count($txt) > 0) {
                $o['text'] = $txt;
            }
            $aus[] = $o;
        }
        if (count($aus) > 0) {
            $e['ausgaenge'] = $aus;
        }

        if ($hinweis !== self::HINWEIS_FEHLGESCHLAGEN && $hinweis !== self::HINWEIS_VORSICHT) {
            $e['gemessen_am'] = gmdate('Y-m-d', $now);
        }
        if ($hinweis !== '') {
            $e['hinweis'] = $hinweis;

            $e['hinweis_am'] = $now;
        }
        $e['gemeldet'] = $gemeldet ? gmdate('Y-m-d', $now) : false;
        return $e;
    }

    public static function meldenswert(array $e): bool
    {
        if (!isset($e['art']) || !is_string($e['art'])) {
            return false;
        }
        if (isset($e['hinweis']) && $e['hinweis'] === self::HINWEIS_FEHLGESCHLAGEN) {
            return false;
        }
        if ($e['art'] === 'unbekannt'
            && (!isset($e['ausgaenge']) || !is_array($e['ausgaenge']) || count($e['ausgaenge']) === 0)) {
            return false;
        }
        return true;
    }

    public static function inhaltsMerkmal(array $e): string
    {
        $art = (isset($e['art']) && is_string($e['art'])) ? $e['art'] : '';
        $live = array();
        if (isset($e['ausgaenge']) && is_array($e['ausgaenge'])) {
            foreach ($e['ausgaenge'] as $a) {
                if (is_array($a) && isset($a['live']) && is_string($a['live']) && $a['live'] !== '') {
                    $live[] = $a['live'];
                }
            }
        }
        sort($live);
        return $art . '|' . implode(',', $live);
    }

    private static function abschluss(bool $ok, string $typ, int $now): array
    {
        return $ok
            ? self::eintrag('ignorieren', array(), $typ, $now, self::HINWEIS_OHNE_AUSGANG)
            : self::eintrag('unbekannt', array(), $typ, $now, self::HINWEIS_FEHLGESCHLAGEN);
    }

    private static function einfuegenOhneUeberschreiben(array $alt, array $neu): array
    {
        foreach ($neu as $k => $e) {
            if (isset($alt[$k]) && is_array($alt[$k]) && isset($alt[$k]['art'])
                && in_array($alt[$k]['art'], array('baustein', 'ignorieren'), true)) {
                continue;
            }
            if (isset($alt[$k]) && is_array($alt[$k])
                && isset($alt[$k]['gemeldet']) && $alt[$k]['gemeldet'] !== false && $alt[$k]['gemeldet'] !== ''
                && self::inhaltsMerkmal($alt[$k]) === self::inhaltsMerkmal($e)) {
                $e['gemeldet'] = $alt[$k]['gemeldet'];
            }
            $alt[$k] = $e;
        }
        return $alt;
    }

    public static function wartung(PDO $pdo, array $cfg, int $now, int $max = 50): int
    {
        if (!self::tabelleDa($pdo)) {
            return 0;
        }
        $max = max(1, min(200, $max));
        $grenze = $now - self::VERFALL;
        $st = $pdo->prepare('SELECT site_id, typ FROM fm_element_pruefung WHERE versuche >= ? AND at <= ? '
            . 'ORDER BY at ASC LIMIT ' . $max);
        $st->execute(array(self::VERSUCHE_MAX, $grenze));
        $zeilen = $st->fetchAll();
        if (count($zeilen) === 0) {
            self::vermerkeVerfallen($pdo, $cfg, $now);
            return 0;
        }
        Elementkatalog::konfiguriere($cfg);
        $neu = array();
        foreach ($zeilen as $r) {
            $neu[(string)$r['typ']] = self::abschluss(false, (string)$r['typ'], $now);
        }
        if (!self::schreiben($cfg, function (array $alt) use ($neu) {
            return self::einfuegenOhneUeberschreiben($alt, $neu);
        })) {
            error_log('FM ElementAnalyse: verfallene Zeilen nicht vermerkt (elements_custom.json nicht schreibbar)');
            return 0;
        }
        $del = $pdo->prepare('DELETE FROM fm_element_pruefung WHERE site_id = ? AND typ = ? AND versuche >= ? AND at <= ?');
        $n = 0;
        foreach ($zeilen as $r) {
            $del->execute(array($r['site_id'], $r['typ'], self::VERSUCHE_MAX, $grenze));
            $n += $del->rowCount();
        }
        self::vermerkeVerfallen($pdo, $cfg, $now);
        return $n;
    }

    private static function vermerkeVerfallen(PDO $pdo, array $cfg, int $now): void
    {
        $pdo->prepare('INSERT IGNORE INTO fm_meta (k, v) VALUES (?, ?)')
            ->execute(array(self::META_WARTUNG, '0'));
        $st = $pdo->prepare('UPDATE fm_meta SET v = ? WHERE k = ? AND CAST(v AS SIGNED) <= ?');
        $st->execute(array((string)$now, self::META_WARTUNG, $now - self::WARTUNG_INTERVALL));
        if ($st->rowCount() !== 1) {
            return;
        }
        $grenze = $now - self::HINWEIS_TAGE;
        $geraeumt = array();
        $ok = self::schreiben($cfg, function (array $alt) use ($grenze, &$geraeumt) {
            $geraeumt = array();
            foreach ($alt as $k => $e) {
                if (!is_array($e) || !isset($e['hinweis']) || $e['hinweis'] !== self::HINWEIS_FEHLGESCHLAGEN) {
                    continue;
                }
                $am = (isset($e['hinweis_am']) && is_int($e['hinweis_am'])) ? $e['hinweis_am'] : 0;
                if ($am > $grenze) {
                    continue;
                }
                unset($alt[$k]['hinweis'], $alt[$k]['hinweis_am']);
                $geraeumt[strtoupper(trim((string)$k))] = true;
            }
            return count($geraeumt) > 0 ? $alt : null;
        });
        if (!$ok) {
            error_log('FM ElementAnalyse: abgelaufene Vermerke nicht geraeumt (elements_custom.json nicht schreibbar)');
            return;
        }

        if (count($geraeumt) > 0) {
            self::zeilenLoeschen($pdo, array_keys($geraeumt), self::VERSUCHE_MAX);
        }
    }

    public static function einreihen(PDO $pdo, array $cfg, string $site, int $msno, array $unbekannte, int $now): int
    {
        if (!self::tabelleDa($pdo)) {
            return 0;
        }
        Elementkatalog::konfiguriere($cfg);

        self::wartung($pdo, $cfg, $now);
        $custom = self::custom($cfg);

        $st = $pdo->prepare('SELECT COUNT(*) FROM fm_element_pruefung WHERE site_id = ? AND versuche < ?');
        $st->execute(array($site, self::VERSUCHE_MAX));
        $offen = (int)$st->fetchColumn();
        $ein = $pdo->prepare('INSERT IGNORE INTO fm_element_pruefung (site_id,msno,typ,block_uuid,versuche,at,angelegt_at) VALUES (?,?,?,?,0,0,?)');
        $vorsicht = array();
        $n = 0;
        foreach ($unbekannte as $typ => $uuids) {
            $typ = trim((string)$typ);
            if (preg_match(self::TYP_MUSTER, $typ) !== 1) {
                continue;
            }
            $k = strtoupper($typ);
            if (Elementkatalog::analysiert($typ)) {
                continue;
            }

            if (isset($custom[$k]['hinweis']) && $custom[$k]['hinweis'] === self::HINWEIS_FEHLGESCHLAGEN) {
                continue;
            }
            if (strpos($k, 'TEXT') !== false) {
                $vorsicht[$k] = $typ;
                continue;
            }
            if ($offen >= self::WARTESCHLANGE_MAX) {
                continue;
            }
            $b = '';
            foreach ((array)$uuids as $u) {
                if (is_string($u) && preg_match(Chart::UUID_MUSTER, $u) === 1) {
                    $b = $u;
                    break;
                }
            }
            if ($b === '') {
                continue;
            }
            $ein->execute(array($site, $msno, $k, $b, $now));
            if ($ein->rowCount() === 1) {
                $n++;
                $offen++;
            }
        }
        if (count($vorsicht) > 0) {
            self::vorsichtEintragen($pdo, $cfg, $site, $vorsicht, $now);
        }
        return $n;
    }

    private static function vorsichtEintragen(PDO $pdo, array $cfg, string $site, array $typen, int $now): void
    {
        $ok = self::schreiben($cfg, function (array $alt) use ($typen, $now) {
            $neu = 0;
            foreach ($typen as $k => $typ) {
                if (isset($alt[$k])) {
                    continue;
                }

                $alt[$k] = self::eintrag('ignorieren', array(), $typ, $now, self::HINWEIS_VORSICHT, true);
                $neu++;
            }
            return $neu > 0 ? $alt : null;
        });
        if (!$ok) {

            error_log('FM ElementAnalyse: elements_custom.json nicht schreibbar (TEXT-Typen)');
        }
        $del = $pdo->prepare('DELETE FROM fm_element_pruefung WHERE site_id = ? AND typ = ?');
        foreach (array_keys($typen) as $k) {
            $del->execute(array($site, $k));
        }
    }

    public static function fuerAgent(PDO $pdo, array $cfg, string $site, int $now, int $max = self::AGENT_MAX, ?array $msnos = null): array
    {
        $max = max(0, min(self::AGENT_MAX, $max));
        if ($max === 0 || !self::tabelleDa($pdo) || ($msnos !== null && count($msnos) === 0)) {
            return array();
        }

        self::wartung($pdo, $cfg, $now);
        $grenze = $now - self::AUSLIEFERPAUSE;
        $nur = '';
        $werte = array($site, self::VERSUCHE_MAX, $grenze);
        if ($msnos !== null) {
            $nur = ' AND msno IN (' . implode(',', array_fill(0, count($msnos), '?')) . ')';
            foreach ($msnos as $m) {
                $werte[] = (int)$m;
            }
        }
        $st = $pdo->prepare('SELECT msno, typ, block_uuid FROM fm_element_pruefung '
            . 'WHERE site_id = ? AND versuche < ? AND at <= ?' . $nur . ' ORDER BY at ASC, typ ASC LIMIT ' . $max);
        $st->execute($werte);
        $kandidaten = $st->fetchAll();
        $up = $pdo->prepare('UPDATE fm_element_pruefung SET versuche = versuche + 1, at = ? '
            . 'WHERE site_id = ? AND msno = ? AND typ = ? AND versuche < ? AND at <= ?');
        $aus = array();
        foreach ($kandidaten as $r) {
            $up->execute(array($now, $site, (int)$r['msno'], (string)$r['typ'], self::VERSUCHE_MAX, $grenze));
            if ($up->rowCount() === 1) {
                $aus[] = array('msno' => (int)$r['msno'], 'b' => (string)$r['block_uuid'], 'typ' => (string)$r['typ']);
            }
        }
        return $aus;
    }

    public static function ergebnis(PDO $pdo, array $cfg, string $site, array $ep, int $now): ?int
    {
        if (count($ep) === 0) {

            return 0;
        }
        if (!self::tabelleDa($pdo)) {
            return 0;
        }
        Elementkatalog::konfiguriere($cfg);
        $hole = $pdo->prepare('SELECT versuche FROM fm_element_pruefung WHERE site_id = ? AND msno = ? AND typ = ?');
        $neu = array();
        $fertig = array();
        $n = 0;
        foreach (array_slice($ep, 0, self::EP_MAX) as $e) {
            if (!is_array($e) || !isset($e['msno'], $e['b'], $e['typ'], $e['ok'])
                || !is_numeric($e['msno']) || !is_string($e['b']) || !is_string($e['typ'])
                || !(is_bool($e['ok']) || is_int($e['ok']))
                || preg_match(Chart::UUID_MUSTER, $e['b']) !== 1) {
                continue;
            }
            $typ = strtoupper(trim($e['typ']));
            if (preg_match(self::TYP_MUSTER, $typ) !== 1) {
                continue;
            }
            $msno = (int)$e['msno'];
            $hole->execute(array($site, $msno, $typ));
            $v = $hole->fetchColumn();
            if ($v === false) {
                continue;
            }
            $versuche = (int)$v;
            $ok = (bool)$e['ok'];
            $zahl = array();
            if ($ok) {
                if (!isset($e['ausgaenge']) || !is_array($e['ausgaenge']) || count($e['ausgaenge']) > self::AUSGAENGE_MAX) {
                    continue;
                }
                foreach ($e['ausgaenge'] as $name => $art) {
                    $name = (string)$name;
                    if ($art === 'zahl' && preg_match(Chart::OUT_MUSTER, $name) === 1) {
                        $zahl[$name] = true;
                    }
                }
            }
            $n++;
            if ($ok && count($zahl) > 0) {
                $neu[$typ] = self::eintrag('baustein', array_keys($zahl), $typ, $now);
                $fertig[$typ] = true;
            } elseif ($versuche >= self::VERSUCHE_MAX) {

                $neu[$typ] = self::abschluss($ok, $typ, $now);
                $fertig[$typ] = true;
            }
        }
        if (count($neu) > 0) {
            if (!self::schreiben($cfg, function (array $alt) use ($neu) {
                return self::einfuegenOhneUeberschreiben($alt, $neu);
            })) {

                error_log('FM ElementAnalyse: elements_custom.json nicht schreibbar');
                return null;
            }
        }

        $del = $pdo->prepare('DELETE FROM fm_element_pruefung WHERE site_id = ? AND typ = ?');
        foreach (array_keys($fertig) as $typ) {
            $del->execute(array($site, $typ));
        }
        return $n;
    }

    public static function ausSamples(PDO $pdo, array $cfg, string $site, array $samples, int $now): ?int
    {
        $rest = self::EP_REQUEST_MAX;
        $n = 0;
        $verloren = false;
        foreach ($samples as $s) {
            if ($rest <= 0) {
                break;
            }

            if (!is_array($s) || !isset($s['ep']) || !is_array($s['ep']) || count($s['ep']) === 0) {
                continue;
            }
            $nehmen = min(count($s['ep']), self::EP_MAX, $rest);
            $rest -= $nehmen;
            $r = self::ergebnis($pdo, $cfg, $site, array_slice($s['ep'], 0, $nehmen), $now);
            if ($r === null) {
                $verloren = true;
            } else {
                $n += $r;
            }
        }
        return $verloren ? null : $n;
    }

    public static function abgeschlossen(PDO $pdo): bool
    {

        if (!self::tabelleDa($pdo)) {
            return false;
        }
        return $pdo->query('SELECT 1 FROM fm_element_pruefung LIMIT 1')->fetchColumn() === false;
    }

    public static function ungemeldet(array $cfg): array
    {
        $aus = array();
        foreach (self::custom($cfg) as $typ => $e) {
            if (!is_array($e) || !self::meldenswert($e)) {
                continue;
            }
            if (isset($e['gemeldet']) && $e['gemeldet'] !== false && $e['gemeldet'] !== '') {
                continue;
            }
            $aus[(string)$typ] = $e;
        }
        return $aus;
    }

    public static function alsGemeldet(array $cfg, array $typen = array(), ?int $now = null): ?int
    {
        $now = $now === null ? time() : $now;
        $n = 0;
        $ok = self::schreiben($cfg, function (array $alt) use ($typen, $now, &$n) {
            $filter = array();
            foreach ($typen as $t) {
                if (is_string($t) && $t !== '') {
                    $filter[strtoupper(trim($t))] = true;
                }
            }
            foreach ($alt as $k => $e) {
                if (!is_array($e) || !isset($e['art'])) {
                    continue;
                }
                if (count($filter) > 0 && !isset($filter[strtoupper(trim((string)$k))])) {
                    continue;
                }
                if (isset($e['gemeldet']) && $e['gemeldet'] !== false && $e['gemeldet'] !== '') {
                    continue;
                }
                $alt[$k]['gemeldet'] = gmdate('Y-m-d', $now);
                $n++;
            }
            return $n > 0 ? $alt : null;
        });
        if (!$ok) {
            error_log('FM ElementAnalyse: "gemeldet" nicht vermerkt (elements_custom.json nicht schreibbar)');
            return null;
        }
        return $n;
    }

    public static function abgleichen(PDO $pdo, array $cfg): ?int
    {
        Elementkatalog::konfiguriere($cfg);

        $entschieden = array();
        $geraeumt = array();
        $ok = self::schreiben($cfg, function (array $alt) use (&$entschieden, &$geraeumt) {
            $entschieden = array();
            $geraeumt = array();
            $neu = $alt;
            foreach ($alt as $k => $e) {
                $typ = strtoupper(trim((string)$k));
                $p = Elementkatalog::paketArt($typ);
                if ($p === 'baustein' || $p === 'ignorieren') {
                    unset($neu[$k]);
                    $entschieden[$typ] = true;
                    continue;
                }
                if (is_array($e) && isset($e['hinweis']) && $e['hinweis'] === self::HINWEIS_FEHLGESCHLAGEN) {
                    unset($neu[$k]['hinweis']);
                    $geraeumt[$typ] = true;
                }
            }
            return count($entschieden) + count($geraeumt) > 0 ? $neu : null;
        });
        if (!$ok) {
            error_log('FM ElementAnalyse: Abgleich nicht geschrieben (elements_custom.json nicht schreibbar)');
            return null;
        }

        self::zeilenLoeschen($pdo, array_keys($entschieden), 0);
        self::zeilenLoeschen($pdo, array_keys($geraeumt), self::VERSUCHE_MAX);
        return count($entschieden) + count($geraeumt);
    }

    private static function zeilenLoeschen(PDO $pdo, array $typen, int $abVersuchen): void
    {
        foreach (array_chunk(array_values(array_unique($typen)), 100) as $teil) {
            $platz = implode(',', array_fill(0, count($teil), '?'));
            $st = $pdo->prepare('DELETE FROM fm_element_pruefung WHERE versuche >= ? AND typ IN (' . $platz . ')');
            $st->execute(array_merge(array($abVersuchen), $teil));
        }
    }

    public static function markerKey(string $site, int $msno): string
    {
        return 'element_scan_' . sha1($site . '|' . $msno);
    }

    private static function markerSetzen(PDO $pdo, string $key, string $q, string $e, string $status, int $now): void
    {
        $pdo->prepare('INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute(array($key, $q . '|' . $e . '|' . $status . '|' . $now));
    }

    public static function pruefenAnstossen(PDO $pdo, array $cfg, string $site, int $msno, int $now): int
    {

        if (!self::tabelleDa($pdo)) {
            return -1;
        }
        Elementkatalog::konfiguriere($cfg);
        $p = ChartKatalog::projektDatei($pdo, $cfg, $site, $msno);
        if ($p === null) {
            return -1;
        }
        $q   = (string)$p['sha256'];
        $e   = Elementkatalog::stand();
        $key = self::markerKey($site, $msno);

        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array($key));
        $v = $st->fetchColumn();
        $alt = $v === false ? null : (string)$v;
        $teile = $alt === null ? array() : explode('|', $alt);
        if (count($teile) === 4 && $teile[0] === $q && $teile[1] === $e) {
            if ($teile[2] === 'ok') {
                return -1;
            }
            $t = (int)$teile[3];
            if ($teile[2] === 'lauf' && $now >= $t && $now - $t < self::SCAN_PAUSE) {
                return -1;
            }
        }
        if ($alt === null) {

            $pdo->prepare('INSERT IGNORE INTO fm_meta (k,v) VALUES (?, ?)')->execute(array($key, ''));
            $alt = '';
        }
        $cas = $pdo->prepare('UPDATE fm_meta SET v = ? WHERE k = ? AND v = ?');
        $cas->execute(array($q . '|' . $e . '|lauf|' . $now, $key, $alt));
        if ($cas->rowCount() !== 1) {
            return -1;
        }
        $unb = ChartKatalog::unbekannteScan($pdo, $cfg, $site, $msno);
        if ($unb === null) {

            return -2;
        }
        $n = self::einreihen($pdo, $cfg, $site, $msno, $unb, $now);

        self::markerSetzen($pdo, $key, $q, Elementkatalog::stand(), 'ok', $now);
        return $n;
    }

    public static function anstossen(PDO $pdo, array $cfg, string $site, int $now, int $maxMs = 20): int
    {
        $maxMs = max(1, min(100, $maxMs));
        $st = $pdo->prepare('SELECT msno FROM fm_ms_projekt WHERE site_id = ? ORDER BY msno ASC LIMIT ' . $maxMs);
        $st->execute(array($site));
        $fehlversuche = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $m) {
            $n = self::pruefenAnstossen($pdo, $cfg, $site, (int)$m, $now);
            if ($n >= 0) {
                return $n;
            }
            if ($n === -2 && ++$fehlversuche >= self::SCAN_VERSUCHE_JE_POLL) {
                break;
            }
        }
        return 0;
    }

    public static function nachBau(PDO $pdo, array $cfg, string $site, int $msno, array $bau, int $now): int
    {
        if (!isset($bau['status']) || !in_array($bau['status'], array('gebaut', 'leer'), true)) {
            return 0;
        }
        $unb = isset($bau['unbekannte']) && is_array($bau['unbekannte']) ? $bau['unbekannte'] : array();
        $n = self::einreihen($pdo, $cfg, $site, $msno, $unb, $now);
        $p = ChartKatalog::projektDatei($pdo, $cfg, $site, $msno);
        if ($p !== null) {
            self::markerSetzen($pdo, self::markerKey($site, $msno), (string)$p['sha256'], Elementkatalog::stand(), 'ok', $now);
        }
        return $n;
    }
}
