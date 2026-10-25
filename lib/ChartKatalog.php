<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Elementkatalog.php';
require_once __DIR__ . '/ChartProjekt.php';
require_once __DIR__ . '/Chart.php';
require_once __DIR__ . '/BackupStore.php';
require_once __DIR__ . '/ProjektAblage.php';

final class ChartKatalog
{

    const LESER = 2;

    public static function baustand(): string
    {
        return substr(hash('sha256', Elementkatalog::stand() . '|' . self::LESER), 0, 16);
    }

    const BATCH = 200;

    const UNBEKANNT_BEISPIELE = 2;

    const UNBEKANNT_TYPEN_MAX = 500;

    private static $unbekannte = array();

    const MAX_ZEILEN = 60000;

    private static $maxZeilen = null;

    public static function setzeMaxZeilen(?int $n): void
    {
        self::$maxZeilen = $n;
    }

    const SUCHE_MAX  = 190;
    const OFFSET_MAX = 1000000;

    const SORT = array(
        'msno' => 'k.msno',
        'bezeichnung' => 'k.block_name', 'beschreibung' => 'k.beschr', 'raum' => 'k.raum', 'kategorie' => 'k.kategorie',
        'typ' => 'k.typ',
        'aktiv' => '(EXISTS (SELECT 1 FROM fm_chart_sel s2 WHERE s2.site_id = k.site_id AND s2.msno = k.msno AND s2.block_uuid = k.block_uuid))',
        'visu' => 'k.visu',
    );

    private static function kuerzen(string $s, int $n): string
    {
        return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n);
    }

    public static function projektDatei(PDO $pdo, array $cfg, string $siteId, int $msno): ?array
    {
        if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
            return null;
        }
        $row = self::projektZeile($pdo, $siteId, $msno);
        if ($row === null) {
            return null;
        }

        $l = ProjektAblage::lesepfad(new BackupStore($cfg['storage_dir']), $siteId, $msno, $row);
        if ($l['pfad'] === '') {
            return null;
        }
        return array('pfad' => $l['pfad'], 'sha256' => (string)$row['sha256'], 'quelle_ts' => (string)$row['quelle_ts'],
                     'aktualisiert_at' => (int)$row['aktualisiert_at']);
    }

    private static function projektZeile(PDO $pdo, string $siteId, int $msno): ?array
    {
        $st = $pdo->prepare('SELECT dateiname, sha256, quelle_ts, aktualisiert_at, schluessel_offen, schluessel_tresor, abgelegt '
            . 'FROM fm_ms_projekt WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? $row : null;
    }

    public static function stand(PDO $pdo, string $siteId, int $msno): ?array
    {
        $st = $pdo->prepare('SELECT * FROM fm_chart_katalog_stand WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $r = $st->fetch();
        return $r ? $r : null;
    }

    public static function zustand(PDO $pdo, array $cfg, string $siteId, int $msno): string
    {
        Elementkatalog::konfiguriere($cfg);
        $p = self::projektDatei($pdo, $cfg, $siteId, $msno);
        if ($p === null) {
            return self::zustandOhneDatei($pdo, $cfg, $siteId, $msno);
        }
        $s = self::stand($pdo, $siteId, $msno);
        if ($s === null || $s['quelle_sha256'] !== $p['sha256'] || $s['elemente_sha'] !== self::baustand()
            || $s['zuordnung'] !== 'ok') {
            return 'bauen';
        }
        return 'aktuell';
    }

    private static function zustandOhneDatei(PDO $pdo, array $cfg, string $siteId, int $msno): string
    {
        $row = self::projektZeile($pdo, $siteId, $msno);
        if ($row === null || !isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
            return 'kein_projekt';
        }
        $l = ProjektAblage::lesepfad(new BackupStore($cfg['storage_dir']), $siteId, $msno, $row);
        if ($l['zustand'] !== 'versiegelt' && !((int)$row['abgelegt'] === 0)) {
            return 'kein_projekt';
        }
        $s = self::stand($pdo, $siteId, $msno);
        $passt = $s !== null && $s['quelle_sha256'] === (string)$row['sha256'];
        if (!$passt || $s['elemente_sha'] !== self::baustand()) {
            ProjektAblage::neuAnfordern($pdo, $siteId, $msno, $passt ? self::baustand() : 'katalog', time());
        }
        if (!$passt) {
            return 'kein_projekt';
        }
        return $s['zuordnung'] === 'ok' ? 'aktuell' : 'zuordnung';
    }

    private static function schluessel($z): ?string
    {
        if (!is_array($z) || !isset($z['b'], $z['o']) || preg_match(Chart::UUID_MUSTER, (string)$z['b']) !== 1
            || preg_match(Chart::OUT_MUSTER, (string)$z['o']) !== 1) {
            return null;
        }
        return (string)$z['b'] . '|' . (string)$z['o'];
    }

    private static function einfuegen(PDO $pdo, string $siteId, int $msno, array $stapel): void
    {
        if (count($stapel) === 0) {
            return;
        }
        $ph  = implode(',', array_fill(0, count($stapel), '(?,?,?,?,?,?,?,?,?,?,?,?,?)'));
        $arg = array();
        foreach ($stapel as $z) {
            array_push($arg, $siteId, $msno, (string)$z['b'], (string)$z['o'],
                self::kuerzen((string)($z['k'] ?? ''), 64), self::kuerzen((string)($z['ou'] ?? ''), 64),
                self::kuerzen((string)($z['name'] ?? ''), 190), self::kuerzen((string)($z['beschr'] ?? ''), 255),
                self::kuerzen((string)($z['raum'] ?? ''), 190), self::kuerzen((string)($z['kat'] ?? ''), 190),
                self::kuerzen((string)($z['typ'] ?? ''), 64), !empty($z['visu']) ? 1 : 0,
                self::kuerzen((string)($z['einheit'] ?? ''), 32));
        }
        $pdo->prepare('INSERT INTO fm_chart_katalog (site_id,msno,block_uuid,out_name,k_name,out_uuid,block_name,beschr,raum,kategorie,typ,visu,einheit) VALUES ' . $ph)
            ->execute($arg);
    }

    public static function zeilenErsetzen(PDO $pdo, string $siteId, int $msno, array $zeilen): int
    {
        $eigene = !$pdo->inTransaction();
        if ($eigene) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare('DELETE FROM fm_chart_katalog WHERE site_id = ? AND msno = ?')->execute(array($siteId, $msno));
            $gesehen = array();
            $puffer  = array();
            $n = 0;
            foreach ($zeilen as $z) {
                $k = self::schluessel($z);
                if ($k === null || isset($gesehen[$k])) {
                    continue;
                }
                $gesehen[$k] = true;
                $puffer[] = $z;
                $n++;
                if (count($puffer) >= self::BATCH) {
                    self::einfuegen($pdo, $siteId, $msno, $puffer);
                    $puffer = array();
                }
            }
            self::einfuegen($pdo, $siteId, $msno, $puffer);
            if ($eigene) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($eigene && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $n;
    }

    public static function sperrName(PDO $pdo, string $siteId, int $msno): string
    {
        static $cache = array();
        $id = spl_object_id($pdo);
        if (!isset($cache[$id])) {
            $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
            if ($db === null || $db === false || $db === '') {
                $db = 'no-dsn-database';
            }
            $cache[$id] = (string)$db;
        }
        return 'fm_chartkat_' . substr(sha1($cache[$id] . '|' . $siteId . '|' . $msno), 0, 16);
    }

    private static function sperre(PDO $pdo, string $name): bool
    {
        $st = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $st->execute(array($name));
        return (bool)$st->fetchColumn();
    }

    public static function bauen(PDO $pdo, array $cfg, string $siteId, int $msno, int $now): array
    {
        self::$unbekannte = array();
        try {
            $r = self::bauenIntern($pdo, $cfg, $siteId, $msno, $now);
        } catch (\Throwable $e) {
            self::$unbekannte = array();
            throw $e;
        }
        if (!in_array($r['status'], array('gebaut', 'leer', 'zuordnung'), true)) {
            self::$unbekannte = array();
        }
        $r['unbekannte'] = self::$unbekannte;
        return $r;
    }

    public static function unbekannteTypen(): array
    {
        return self::$unbekannte;
    }

    private static function merkeUnbekannt(array &$idx, array &$unb, array $b): void
    {
        if (count($b['co']) === 0) {
            return;
        }
        $typ = $b['typ'];

        if (Elementkatalog::analysiert($typ)) {
            return;
        }
        $u = strtoupper($typ);
        if (!isset($idx[$u])) {
            if (count($unb) >= self::UNBEKANNT_TYPEN_MAX) {
                return;
            }
            $idx[$u] = $typ;
            $unb[$typ] = array();
        }
        $ta = $idx[$u];
        if (count($unb[$ta]) < self::UNBEKANNT_BEISPIELE) {
            $unb[$ta][] = $b['u'];
        }
    }

    private static function zuordnung(PDO $pdo, array $meta, string $siteId, int $msno): array
    {
        $ms = $meta['miniserver'];
        if (count($ms) === 1) {
            return array((string)key($ms), true);
        }
        $st = $pdo->prepare('SELECT serial FROM fm_miniserver WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $serial = strtoupper(trim((string)$st->fetchColumn()));
        $erlaubt = null;
        foreach ($ms as $u => $m) {
            if ($serial !== '' && $m['serial'] === $serial) {
                $erlaubt = (string)$u;
            }
        }
        return array($erlaubt, false);
    }

    public static function unbekannteScan(PDO $pdo, array $cfg, string $siteId, int $msno): ?array
    {
        Elementkatalog::konfiguriere($cfg);
        $p = self::projektDatei($pdo, $cfg, $siteId, $msno);
        if ($p === null) {
            return null;
        }
        $meta = ChartProjekt::stammdaten($p['pfad']);
        if ($meta === null || count($meta['miniserver']) === 0) {
            return null;
        }
        list($erlaubt, $einzeln) = self::zuordnung($pdo, $meta, $siteId, $msno);
        if ($erlaubt === null) {
            return null;
        }
        $unb = array();
        $idx = array();
        $bausteine = 0;
        ChartProjekt::lesen(
            $p['pfad'],
            function (array $b) use (&$unb, &$idx, &$bausteine, $erlaubt, $einzeln) {
                $bausteine++;
                if ($b['ms'] !== $erlaubt && !($einzeln && $b['ms'] === '')) {
                    return;
                }
                self::merkeUnbekannt($idx, $unb, $b);
            },
            $meta
        );
        return $bausteine === 0 ? null : $unb;
    }

    private static function bauenIntern(PDO $pdo, array $cfg, string $siteId, int $msno, int $now): array
    {
        Elementkatalog::konfiguriere($cfg);
        $z = self::zustand($pdo, $cfg, $siteId, $msno);
        if ($z === 'kein_projekt') {
            return array('ok' => false, 'status' => 'kein_projekt', 'anzahl' => 0);
        }
        if ($z === 'aktuell') {
            $s = self::stand($pdo, $siteId, $msno);
            return array('ok' => true, 'status' => 'aktuell', 'anzahl' => (int)$s['anzahl']);
        }
        $lock = self::sperrName($pdo, $siteId, $msno);
        if (!self::sperre($pdo, $lock)) {
            return array('ok' => false, 'status' => 'laeuft', 'anzahl' => 0);
        }
        try {
            $p    = self::projektDatei($pdo, $cfg, $siteId, $msno);
            $meta = ChartProjekt::stammdaten($p['pfad']);

            if ($meta === null || count($meta['miniserver']) === 0) {
                return array('ok' => false, 'status' => 'parse', 'anzahl' => 0);
            }

            list($erlaubt, $einzeln) = self::zuordnung($pdo, $meta, $siteId, $msno);
            $zuordnung = $erlaubt === null ? 'mehrdeutig' : 'ok';
            $eigene = !$pdo->inTransaction();
            if ($eigene) {
                $pdo->beginTransaction();
            }
            $n = 0;
            $bausteine = 0;
            $abbruch = '';
            try {
                $pdo->prepare('DELETE FROM fm_chart_katalog WHERE site_id = ? AND msno = ?')->execute(array($siteId, $msno));
                if ($erlaubt !== null) {
                    $gesehen = array();
                    $puffer  = array();
                    $unbIndex = array();
                    $unb = array();
                    ChartProjekt::lesen(
                        $p['pfad'],
                        function (array $b) use ($pdo, $siteId, $msno, &$gesehen, &$puffer, &$n, &$bausteine, &$unbIndex, &$unb, $erlaubt, $einzeln, $meta) {
                            $bausteine++;

                            $meiner = $b['ms'] === $erlaubt || ($einzeln && $b['ms'] === '');
                            if (!$meiner) {
                                return;
                            }
                            $typ = $b['typ'];
                            if (Elementkatalog::art($typ) !== 'baustein') {

                                self::merkeUnbekannt($unbIndex, $unb, $b);
                                return;
                            }
                            $ausg = Elementkatalog::ausgaenge($typ);

                            $verb = array();
                            $festLive = array();
                            $vorlage = false;
                            foreach ($ausg as $o) {
                                if (strpos($o['live'], '%d') === false) {
                                    $festLive[$o['live']] = true;
                                } else {
                                    $vorlage = true;
                                }
                            }
                            foreach ($b['co'] as $c) {
                                $lv = Elementkatalog::liveName($typ, $c[0]);
                                if ($lv !== null && !isset($verb[$lv])) {
                                    $verb[$lv] = $c;
                                }
                            }
                            $kandidaten = array();
                            foreach ($festLive as $lv => $_) {
                                $kandidaten[] = array($lv, isset($verb[$lv]) ? $verb[$lv] : array('', ''));
                            }
                            if ($vorlage) {
                                foreach ($verb as $lv => $c) {
                                    if (!isset($festLive[$lv])) {
                                        $kandidaten[] = array($lv, $c);
                                    }
                                }
                            }
                            foreach ($kandidaten as $kd) {
                                $c = $kd[1];
                                $z = array('b' => $b['u'], 'o' => $kd[0], 'k' => $c[0], 'ou' => $c[1], 'name' => $b['title'],
                                    'beschr' => $b['desc'], 'raum' => isset($meta['raeume'][$b['pr']]) ? $meta['raeume'][$b['pr']] : '',
                                    'kat' => isset($meta['kategorien'][$b['cr']]) ? $meta['kategorien'][$b['cr']] : '',
                                    'typ' => $typ, 'visu' => $b['visu'] ? 1 : 0,
                                    'einheit' => isset($b['unit']) ? (string)$b['unit'] : '');
                                $k = self::schluessel($z);
                                if ($k === null || isset($gesehen[$k])) {
                                    continue;
                                }
                                if ($n >= (self::$maxZeilen ?? self::MAX_ZEILEN)) {

                                    throw new \OverflowException('Katalog ueber MAX_ZEILEN');
                                }
                                $gesehen[$k] = true;
                                $puffer[] = $z;
                                $n++;
                                if (count($puffer) >= self::BATCH) {
                                    self::einfuegen($pdo, $siteId, $msno, $puffer);
                                    $puffer = array();
                                }
                            }
                        },
                        $meta
                    );
                    self::einfuegen($pdo, $siteId, $msno, $puffer);

                    self::$unbekannte = $unb;
                    if ($bausteine === 0) {
                        $abbruch = 'leer';
                    }
                }
            } catch (\OverflowException $e) {
                $abbruch = 'zu_viele';
            } catch (\Throwable $e) {
                if ($eigene && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            if ($abbruch !== '') {
                if ($eigene && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return array('ok' => false, 'status' => 'parse', 'anzahl' => 0);
            }
            if ($eigene) {
                $pdo->commit();
            }

            if ($zuordnung === 'ok' && $bausteine > 0 && $n === 0) {
                $zuordnung = 'leer';
            }

            $pdo->prepare(
                'INSERT INTO fm_chart_katalog_stand (site_id,msno,quelle_sha256,elemente_sha,quelle_ts,gebaut_at,anzahl,zuordnung) VALUES (?,?,?,?,?,?,?,?) '
                . 'ON DUPLICATE KEY UPDATE quelle_sha256 = VALUES(quelle_sha256), elemente_sha = VALUES(elemente_sha), quelle_ts = VALUES(quelle_ts), '
                . 'gebaut_at = VALUES(gebaut_at), anzahl = VALUES(anzahl), zuordnung = VALUES(zuordnung)'
            )->execute(array($siteId, $msno, $p['sha256'], self::baustand(), $p['quelle_ts'], $now, $n, $zuordnung));
            $status = $zuordnung === 'ok' ? 'gebaut' : ($zuordnung === 'leer' ? 'leer' : 'zuordnung');
            return array('ok' => $zuordnung === 'ok', 'status' => $status, 'anzahl' => $n);
        } finally {
            $pdo->prepare('DO RELEASE_LOCK(?)')->execute(array($lock));
        }
    }

    const BAU_PAUSE = 300;

    public static function bremseKey(string $siteId, int $msno): string
    {
        return 'chart_bau_' . sha1($siteId . '|' . $msno);
    }

    public static function bauGedrosselt(PDO $pdo, array $cfg, string $siteId, int $msno, int $now): ?string
    {
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array(self::bremseKey($siteId, $msno)));
        $v = $st->fetchColumn();
        $m = is_string($v) ? json_decode($v, true) : null;
        if (!is_array($m) || !isset($m['t'], $m['q'], $m['e'], $m['s']) || !is_int($m['t'])
            || !in_array($m['s'], self::DROSSEL_STATUS, true)) {
            return null;
        }
        $p = self::projektDatei($pdo, $cfg, $siteId, $msno);
        if ($p === null || $m['q'] !== $p['sha256'] || $m['e'] !== self::baustand()) {
            return null;
        }
        if ($now - $m['t'] >= self::BAU_PAUSE || $now < $m['t']) {
            return null;
        }
        return $m['s'];
    }

    const DROSSEL_STATUS = array('parse', 'zuordnung', 'abbruch', 'leer');

    public static function bauVermerken(PDO $pdo, array $cfg, string $siteId, int $msno, string $status, int $now): void
    {
        $key = self::bremseKey($siteId, $msno);
        $p = in_array($status, self::DROSSEL_STATUS, true) ? self::projektDatei($pdo, $cfg, $siteId, $msno) : null;
        if ($p === null) {
            $pdo->prepare('DELETE FROM fm_meta WHERE k = ?')->execute(array($key));
            return;
        }
        $pdo->prepare('INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute(array($key, json_encode(array('t' => $now, 'q' => $p['sha256'], 'e' => self::baustand(), 's' => $status))));
    }

    public static function klausel(string $siteId, ?int $msno, array $f, int $now): array
    {
        $von = 'FROM fm_chart_katalog k '
            . 'LEFT JOIN fm_chart_sel s ON s.site_id = k.site_id AND s.msno = k.msno AND s.block_uuid = k.block_uuid AND s.out_name = k.out_name '
            . 'LEFT JOIN fm_chart_wert w ON w.site_id = k.site_id AND w.msno = k.msno AND w.block_uuid = k.block_uuid AND w.out_name = k.out_name '
            . 'LEFT JOIN fm_chart_anforderung a ON a.site_id = k.site_id AND a.msno = k.msno AND a.block_uuid = k.block_uuid AND a.out_name = k.out_name AND a.angefordert_at > ? '
            . 'WHERE k.site_id = ?';
        $arg = array($now - Chart::ANFORDERUNG_TTL, $siteId);
        if ($msno !== null) {
            $von .= ' AND k.msno = ?';
            $arg[] = $msno;
        } elseif (isset($f['msno']) && is_string($f['msno']) && ctype_digit($f['msno']) && $f['msno'] !== '') {
            $von .= ' AND k.msno = ?';
            $arg[] = (int)$f['msno'];
        }
        if (isset($f['q']) && is_string($f['q']) && trim($f['q']) !== '') {

            $like = '%' . addcslashes(self::kuerzen(trim($f['q']), self::SUCHE_MAX), '\\%_') . '%';
            $von .= ' AND (k.block_name LIKE ? OR k.beschr LIKE ? OR k.raum LIKE ? OR k.kategorie LIKE ? OR k.typ LIKE ? OR k.out_name LIKE ?)';
            array_push($arg, $like, $like, $like, $like, $like, $like);
        }
        foreach (array('raum' => 'k.raum', 'kat' => 'k.kategorie', 'typ' => 'k.typ') as $feld => $spalte) {
            if (isset($f[$feld]) && is_string($f[$feld]) && $f[$feld] !== '') {
                $von .= ' AND ' . $spalte . ' = ?';
                $arg[] = $f[$feld];
            }
        }
        if (isset($f['aktiv']) && ($f['aktiv'] === 'ja' || $f['aktiv'] === 'nein')) {
            $von .= $f['aktiv'] === 'ja' ? ' AND s.block_uuid IS NOT NULL' : ' AND s.block_uuid IS NULL';
        }
        if (isset($f['visu']) && ($f['visu'] === 'ja' || $f['visu'] === 'nein')) {
            $von .= ' AND k.visu = ' . ($f['visu'] === 'ja' ? '1' : '0');
        }

        if (isset($f['wert']) && ($f['wert'] === 'ja' || $f['wert'] === 'nein')) {
            $von .= $f['wert'] === 'ja' ? ' AND w.wert IS NOT NULL' : ' AND w.wert IS NULL';
        }
        return array($von, $arg);
    }

    public static function suchen(PDO $pdo, string $siteId, ?int $msno, array $f, int $offset, int $limit, ?int $now = null): array
    {
        $now = $now === null ? time() : $now;
        $offset = min(self::OFFSET_MAX, max(0, $offset));
        $limit  = max(1, min(300, $limit));
        list($von, $arg) = self::klausel($siteId, $msno, $f, $now);
        $st = $pdo->prepare('SELECT COUNT(*) ' . $von);
        $st->execute($arg);
        $gesamt = (int)$st->fetchColumn();

        $sortKey = isset($f['sort']) && is_string($f['sort']) && isset(self::SORT[$f['sort']]) ? $f['sort'] : 'bezeichnung';
        $dir     = (isset($f['dir']) && $f['dir'] === 'desc') ? 'DESC' : 'ASC';
        $spalte  = self::SORT[$sortKey];
        if ($sortKey === 'aktiv') {

            $dir = ($dir === 'ASC') ? 'DESC' : 'ASC';
        }
        $sql = 'SELECT k.msno, k.block_uuid, k.out_name, k.block_name, k.beschr, k.raum, k.kategorie, k.typ, k.visu, '
            . 'k.einheit AS einheit_kat, w.einheit AS einheit_agent, s.einheit AS einheit_sel, '
            . '(s.block_uuid IS NOT NULL) AS gewaehlt, w.wert, w.ts AS wert_ts, w.status AS wert_status, (a.block_uuid IS NOT NULL) AS angefordert '

            . $von . ' ORDER BY ' . $spalte . ' ' . $dir . ', k.msno ASC, k.block_uuid ASC, k.out_name ASC '
            . 'LIMIT ' . $limit . ' OFFSET ' . $offset;
        $st = $pdo->prepare($sql);
        $st->execute($arg);
        $zeilen = array();
        foreach ($st->fetchAll() as $r) {
            $zeilen[] = array(
                'msno' => (int)$r['msno'], 'b' => (string)$r['block_uuid'], 'o' => (string)$r['out_name'], 'name' => (string)$r['block_name'],
                'beschr' => (string)$r['beschr'], 'raum' => (string)$r['raum'], 'kat' => (string)$r['kategorie'],
                'typ' => (string)$r['typ'], 'visu' => (int)$r['visu'], 'gewaehlt' => (bool)(int)$r['gewaehlt'],
                'wert' => $r['wert'] === null ? null : (float)$r['wert'], 'wert_ts' => $r['wert_ts'] === null ? 0 : (int)$r['wert_ts'],
                'wert_status' => $r['wert_status'] === null ? -1 : (int)$r['wert_status'], 'angefordert' => (bool)(int)$r['angefordert'],

                'einheit' => Chart::einheitWirksam(
                    $r['einheit_sel'] === null ? null : (string)$r['einheit_sel'],
                    $r['einheit_agent'] === null ? '' : (string)$r['einheit_agent'],
                    (string)$r['einheit_kat']
                ),
            );
        }
        return array('gesamt' => $gesamt, 'zeilen' => $zeilen);
    }

    public static function optionen(PDO $pdo, string $siteId, ?int $msno): array
    {
        $aus = array();
        $msKlausel = $msno !== null ? ' AND msno = ?' : '';
        $msArg = $msno !== null ? array($msno) : array();
        foreach (array('raum' => 'raum', 'kat' => 'kategorie', 'typ' => 'typ') as $schluessel => $spalte) {
            $st = $pdo->prepare('SELECT DISTINCT ' . $spalte . ' FROM fm_chart_katalog WHERE site_id = ?' . $msKlausel
                . ' AND ' . $spalte . " <> '' ORDER BY " . $spalte . ' LIMIT 2000');
            $st->execute(array_merge(array($siteId), $msArg));
            $aus[$schluessel] = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($msno === null) {
            $st = $pdo->prepare('SELECT DISTINCT msno FROM fm_chart_katalog WHERE site_id = ? ORDER BY msno LIMIT 1000');
            $st->execute(array($siteId));
            $aus['msno'] = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        return $aus;
    }

    public static function vorhanden(PDO $pdo, string $siteId, int $msno, array $schluessel): array
    {
        $aus = array();
        $st = $pdo->prepare('SELECT 1 FROM fm_chart_katalog WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?');
        foreach ($schluessel as $k) {
            $teile = explode('|', (string)$k, 2);
            if (count($teile) !== 2) {
                continue;
            }
            $st->execute(array($siteId, $msno, $teile[0], $teile[1]));
            if ($st->fetchColumn() !== false) {
                $aus[$k] = true;
            }
        }
        return $aus;
    }
}
