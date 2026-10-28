<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Events.php';

final class Metrics
{
    const HIST_KEYS = array(
        'sys_cpu' => 1, 'sys_heap_used' => 1,

        'sys_temperature' => 1, 'sys_temperature_stm32' => 1,
        'bus_receiveerrors' => 1, 'bus_frameerrors' => 1,
        'bus_overruns' => 1, 'bus_parityerrors' => 1,
        'device_monitor' => 1,
        'ms_rt_ms' => 1,
        'lb_load_1' => 1, 'lb_cpu_usage' => 1, 'lb_ram_free' => 1,
        'lb_ram_used_percent' => 1, 'lb_swap_used_percent' => 1,
        'lb_proc_zombie' => 1, 'lb_disk_root_percent' => 1,

        'lb_temp_cpu' => 1,

        'esp_heap_free' => 1, 'esp_heap_min' => 1, 'esp_psram_free' => 1,
        'esp_rssi' => 1, 'esp_temp' => 1,
    );

    const MAX_VALUES = 5000;

    const KEY_MAX = 64;

    const MSNO_MAX = 4294967295;

    const STEPS = array(300 => 3600);

    const CONFIG_KEY = 'metrik_retention';

    const RETENTION = array(
        300  => 86400,
        3600 => 691200,
    );

    const RETENTION_MAX_TAGE = 3650;

    const ROLLUP_BATCH = 200;

    const META_PRUNE_CURSOR = 'metrics_prune_cursor';
    const META_BG_FAILURES  = 'metrics_bg_failures';

    private static function bgLockName(PDO $pdo): string
    {
        static $cache = array();
        $id = spl_object_id($pdo);
        if (isset($cache[$id])) {
            return $cache[$id];
        }
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($db === null || $db === false || $db === '') {
            $db = 'no-dsn-database';
        }
        $name = 'fm_bg_' . substr(sha1((string)$db), 0, 16);
        $cache[$id] = $name;
        return $name;
    }

    private static function tryLock(PDO $pdo, string $name): bool
    {
        $st = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $st->execute(array($name));
        return (bool)$st->fetchColumn();
    }

    private static function unlock(PDO $pdo, string $name): void
    {
        $st = $pdo->prepare('DO RELEASE_LOCK(?)');
        $st->execute(array($name));
    }

    public static function recordBgFailure(PDO $pdo, string $message): void
    {
        try {
            $n = (int)(Meta::get($pdo, self::META_BG_FAILURES) ?? '0');
            Meta::set($pdo, self::META_BG_FAILURES, (string)($n + 1));
            Meta::set($pdo, self::META_BG_FAILURES . '_last', substr($message, 0, 500) . ' @ ' . time());
        } catch (\Throwable $e) {

        }
    }

    public static function locked(array $cfgFallback): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfgFallback) && is_array($cfgFallback[self::CONFIG_KEY]);
    }

    public static function retentionFor(array $cfg, array $cfgFallback = array()): array
    {
        if (self::locked($cfgFallback)) {
            return self::pruefeRetention($cfgFallback[self::CONFIG_KEY]) ?? self::RETENTION;
        }
        $raw = isset($cfg['retention']) ? $cfg['retention'] : null;
        return self::pruefeRetention($raw) ?? self::RETENTION;
    }

    private static function pruefeRetention($raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $out = self::RETENTION;
        foreach ($raw as $step => $ttl) {
            if (!is_int($step) || !isset(self::RETENTION[$step])) {
                return null;
            }
            if (!is_int($ttl) || $ttl <= 0) {
                return null;
            }
            $out[$step] = $ttl;
        }
        return $out;
    }

    public static function histKeysFor(array $cfg): array
    {
        if (!isset($cfg['hist_keys']) || !is_array($cfg['hist_keys']) || !self::isList($cfg['hist_keys'])) {
            return self::HIST_KEYS;
        }
        $out = array();
        foreach ($cfg['hist_keys'] as $k) {
            if (!is_string($k) || $k === '') {
                return self::HIST_KEYS;
            }
            $out[$k] = 1;
        }
        return $out;
    }

    private static function isList(array $a): bool
    {
        $i = 0;
        foreach ($a as $k => $v) {
            if ($k !== $i) {
                return false;
            }
            $i++;
        }
        return true;
    }

    public static function bucket(int $ts, int $step): int
    {
        if ($step < 1) {
            $step = 300;
        }
        return $ts - ($ts % $step);
    }

    public static function ingest(PDO $pdo, string $siteId, array $samples, int $now, ?array $siteCfg = null, ?float $bis = null): array
    {
        $live = 0;
        $hist = 0;
        $skipped = 0;
        $count = 0;
        $records = 0;

        $histKeys = self::histKeysFor($siteCfg !== null ? $siteCfg : (new Store($pdo))->config($siteId));

        $upLive = $pdo->prepare(
            'INSERT INTO fm_metric_live (site_id,scope,msno,mkey,val,ts) VALUES (?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE val = VALUES(val), ts = VALUES(ts)'
        );
        $upHist = $pdo->prepare(
            'INSERT INTO fm_metric_hist (site_id,scope,msno,mkey,step,bucket,vmin,vmax,vsum,n) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,1) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'vmin = LEAST(vmin, VALUES(vmin)), vmax = GREATEST(vmax, VALUES(vmax)), '
            . 'vsum = vsum + VALUES(vsum), n = n + 1'
        );

        foreach ($samples as $s) {

            $need = self::countValues($s);
            if ($records > 0 && ($count + $need > self::MAX_VALUES || ($bis !== null && microtime(true) >= $bis))) {
                break;
            }

            $records++;

            if (!is_array($s) || !isset($s['ts']) || !is_numeric($s['ts'])) {
                $skipped++;
                continue;
            }

            $eigeneTx = !$pdo->inTransaction();
            if ($eigeneTx) {
                $pdo->beginTransaction();
            }
            try {
                self::datensatz($pdo, $s, $siteId, $now, $upLive, $upHist, $count, $histKeys, $live, $hist, $skipped);
                if ($eigeneTx) {
                    $pdo->commit();
                }
            } catch (\Throwable $e) {
                if ($eigeneTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }

        return array('live' => $live, 'hist' => $hist, 'skipped' => $skipped,
                     'records' => $records);
    }

    private static function datensatz(PDO $pdo, array $s, string $siteId, int $now, \PDOStatement $upLive, \PDOStatement $upHist,
                                      int &$count, array $histKeys, int &$live, int &$hist, int &$skipped): void
    {
        $ts = (int)$s['ts'];

        if ($ts < $now - 86400 * 7 || $ts > $now + 3600) {
            $ts = $now;
        }
        $b = self::bucket($ts, 300);

        $lbMsno = (isset($s['lb_msno']) && is_int($s['lb_msno']) && $s['lb_msno'] >= 0) ? $s['lb_msno'] : 0;
        if (isset($s['lb']) && is_array($s['lb'])) {
            foreach ($s['lb'] as $k => $v) {
                $r = self::one($upLive, $upHist, $siteId, 'lb', $lbMsno, $k, $v, $ts, $b, $count, $histKeys);
                $live += $r[0]; $hist += $r[1]; $skipped += $r[2];
            }
        } elseif (isset($s['lb'])) {
            $skipped++;
        }

        if (isset($s['ms']) && is_array($s['ms'])) {
            foreach ($s['ms'] as $m) {
                if (!is_array($m) || !isset($m['msno']) || !is_numeric($m['msno'])) {
                    $skipped++;
                    continue;
                }

                $msnoNum = $m['msno'] + 0;
                if ($msnoNum < 0 || $msnoNum > self::MSNO_MAX) {
                    $skipped++;
                    continue;
                }
                $msno = (int)$msnoNum;

                if (isset($m['rt_ms']) && is_numeric($m['rt_ms'])) {
                    $r = self::one(
                        $upLive, $upHist, $siteId, 'ms', $msno,
                        'ms_rt_ms', $m['rt_ms'], $ts, $b, $count, $histKeys
                    );
                    $live += $r[0]; $hist += $r[1]; $skipped += $r[2];
                }

                if (!isset($m['v']) || !is_array($m['v'])) {
                    $skipped++;
                    continue;
                }
                foreach ($m['v'] as $k => $v) {
                    $r = self::one($upLive, $upHist, $siteId, 'ms', $msno, $k, $v, $ts, $b, $count, $histKeys);
                    $live += $r[0]; $hist += $r[1]; $skipped += $r[2];
                }

                $werteMs = self::mitCpuBewertung(
                    $pdo, $siteId, $msno, $b, self::miniserverWerte($m['v']), self::mstypeVon($pdo, $siteId, $msno)
                );
                self::pruefeGeraeteSchwellen($pdo, $siteId, $msno, $werteMs, $now);
            }
        } elseif (isset($s['ms'])) {
            $skipped++;
        }
    }

    const GERAETE_GRENZEN = array(
        'cpu'      => array('warn' => 60, 'fehler' => 80),

        'cpu_gen1' => array('warn' => 85, 'fehler' => 95),
        'speicher' => array('warn' => 80, 'fehler' => 95),
        'temp'     => array('min' => 0, 'max' => 100, 'warn' => 65, 'fehler' => 80),

        'bus'      => array('warn' => 25, 'fehler' => 100),
    );

    const CPU_STICHPROBEN = 6;

    const CPU_FENSTER_MAX_S = 21600;

    const BEZEICHNUNG_CODES = array(
        'CPU-Auslastung'  => 'wert_cpu',
        'Speicherbelegung' => 'wert_speicher',
        'CPU-Temperatur'  => 'wert_temp',
        'Receive Errors'  => 'wert_bus_receive',
        'Frame Errors'    => 'wert_bus_frame',
        'Overrun Errors'  => 'wert_bus_overrun',
        'Parity Errors'   => 'wert_bus_parity',
    );

    const EVENT_SRC_CPU          = 'ms_cpu';
    const EVENT_SRC_SPEICHER     = 'ms_speicher';
    const EVENT_SRC_TEMP         = 'ms_temp';
    const EVENT_SRC_BUS_RECEIVE  = 'ms_bus_receive';
    const EVENT_SRC_BUS_FRAME    = 'ms_bus_frame';
    const EVENT_SRC_BUS_OVERRUN  = 'ms_bus_overrun';
    const EVENT_SRC_BUS_PARITY   = 'ms_bus_parity';

    public static function miniserverWerte(array $v): array
    {
        $cpu = isset($v['sys_cpu']) && is_numeric($v['sys_cpu']) ? (float)$v['sys_cpu'] : null;

        $genutzt = isset($v['sys_heap_used'])  && is_numeric($v['sys_heap_used'])  ? (float)$v['sys_heap_used']  : null;
        $gesamt  = isset($v['sys_heap_total']) && is_numeric($v['sys_heap_total']) ? (float)$v['sys_heap_total'] : null;

        $speicher = ($genutzt !== null && $gesamt !== null && $gesamt > 0)
            ? round(($genutzt / $gesamt) * 100, 1) : null;

        $speicherMb = ($genutzt !== null) ? round($genutzt / 1024, 1) : null;

        $temp = null;
        $tempQuelle = null;
        if (isset($v['sys_temperature']) && is_numeric($v['sys_temperature'])) {
            $temp = (float)$v['sys_temperature'];
            $tempQuelle = 'sys_temperature';
        } elseif (isset($v['sys_temperature_stm32']) && is_numeric($v['sys_temperature_stm32'])) {
            $temp = (float)$v['sys_temperature_stm32'];
            $tempQuelle = 'sys_temperature_stm32';
        }

        $busReceive = isset($v['bus_receiveerrors']) && is_numeric($v['bus_receiveerrors']) ? (float)$v['bus_receiveerrors'] : null;
        $busFrame   = isset($v['bus_frameerrors'])   && is_numeric($v['bus_frameerrors'])   ? (float)$v['bus_frameerrors']   : null;
        $busOverrun = isset($v['bus_overruns'])      && is_numeric($v['bus_overruns'])      ? (float)$v['bus_overruns']      : null;
        $busParity  = isset($v['bus_parityerrors'])  && is_numeric($v['bus_parityerrors'])  ? (float)$v['bus_parityerrors']  : null;

        return array(
            'cpu' => $cpu, 'speicher_pct' => $speicher, 'speicher_mb' => $speicherMb, 'temp' => $temp, 'temp_quelle' => $tempQuelle,
            'bus_receive' => $busReceive, 'bus_frame' => $busFrame, 'bus_overrun' => $busOverrun, 'bus_parity' => $busParity,
        );
    }

    public static function loxberryWerte(array $v): array
    {
        $cpu = isset($v['lb_cpu_usage']) && is_numeric($v['lb_cpu_usage']) ? (float)$v['lb_cpu_usage'] : null;
        $ram = isset($v['lb_ram_used_percent']) && is_numeric($v['lb_ram_used_percent']) ? (float)$v['lb_ram_used_percent'] : null;

        $temp = isset($v['lb_temp_cpu']) && is_numeric($v['lb_temp_cpu']) ? (float)$v['lb_temp_cpu'] : null;

        return array('cpu' => $cpu, 'ram_pct' => $ram, 'temp' => $temp);
    }

    public static function gatewayWerte(array $v): array
    {
        $zahl = function (string $k) use ($v): ?float {
            return (isset($v[$k]) && is_numeric($v[$k])) ? (float)$v[$k] : null;
        };
        $belegt = function (?float $frei, ?float $gesamt): ?float {
            return ($frei !== null && $gesamt !== null && $gesamt > 0)
                ? round(max(0.0, min(100.0, ($gesamt - $frei) / $gesamt * 100)), 1) : null;
        };
        $w = array(
            'heap_frei'    => $zahl('esp_heap_free'),
            'heap_min'     => $zahl('esp_heap_min'),
            'heap_gesamt'  => $zahl('esp_heap_total'),
            'psram_frei'   => $zahl('esp_psram_free'),
            'psram_gesamt' => $zahl('esp_psram_total'),
            'rssi'         => $zahl('esp_rssi'),
            'temp'         => $zahl('esp_temp'),
            'lan'          => $zahl('esp_lan') === 1.0,
        );
        $w['heap_pct']  = $belegt($w['heap_frei'], $w['heap_gesamt']);
        $w['psram_pct'] = $belegt($w['psram_frei'], $w['psram_gesamt']);
        return $w;
    }

    public static function loxberryLoadWerte(array $v): ?array
    {
        if (!isset($v['lb_load_1'], $v['lb_load_5'], $v['lb_load_15'])
            || !is_numeric($v['lb_load_1']) || !is_numeric($v['lb_load_5']) || !is_numeric($v['lb_load_15'])) {
            return null;
        }
        return array((float)$v['lb_load_1'], (float)$v['lb_load_5'], (float)$v['lb_load_15']);
    }

    public static function pruefeGeraeteSchwellen(PDO $pdo, string $siteId, int $msno, array $werte, int $now): void
    {
        if ($werte['cpu'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_CPU, $werte['cpu'],
                isset($werte['cpu_grenzen']) ? $werte['cpu_grenzen'] : self::GERAETE_GRENZEN['cpu'], 'CPU-Auslastung', '%', $now
            );
        }
        if ($werte['speicher_pct'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_SPEICHER, $werte['speicher_pct'], self::GERAETE_GRENZEN['speicher'], 'Speicherbelegung', '%', $now
            );
        }
        if ($werte['temp'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_TEMP, $werte['temp'], self::GERAETE_GRENZEN['temp'], 'CPU-Temperatur', ' °C', $now
            );
        }

        if ($werte['bus_receive'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_BUS_RECEIVE, $werte['bus_receive'], self::GERAETE_GRENZEN['bus'], 'Receive Errors', '', $now
            );
        }
        if ($werte['bus_frame'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_BUS_FRAME, $werte['bus_frame'], self::GERAETE_GRENZEN['bus'], 'Frame Errors', '', $now
            );
        }
        if ($werte['bus_overrun'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_BUS_OVERRUN, $werte['bus_overrun'], self::GERAETE_GRENZEN['bus'], 'Overrun Errors', '', $now
            );
        }
        if ($werte['bus_parity'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_BUS_PARITY, $werte['bus_parity'], self::GERAETE_GRENZEN['bus'], 'Parity Errors', '', $now
            );
        }
    }

    private static function pruefeEinzelneSchwelle(
        PDO $pdo, string $siteId, int $msno, string $src, float $wert, array $grenzen, string $bezeichnung, string $einheit, int $now
    ): void {

        $bez = isset(self::BEZEICHNUNG_CODES[$bezeichnung])
            ? array('code' => self::BEZEICHNUNG_CODES[$bezeichnung]) : $bezeichnung;
        if ($wert >= $grenzen['fehler']) {
            $text = $bezeichnung . ' mindestens ' . $grenzen['fehler'] . $einheit . ' erreicht.';
            Events::note($pdo, $siteId, 'error', $src, $text, $now, $msno, 'schwelle_erreicht',
                array($bez, (string)$grenzen['fehler'], $einheit));
        } elseif ($wert >= $grenzen['warn']) {
            $text = $bezeichnung . ' mindestens ' . $grenzen['warn'] . $einheit . ' erreicht.';
            Events::note($pdo, $siteId, 'warn', $src, $text, $now, $msno, 'schwelle_erreicht',
                array($bez, (string)$grenzen['warn'], $einheit));
        }
    }

    public static function istGen1($mstype): bool
    {
        return is_scalar($mstype) && in_array(trim((string)$mstype), array('0', '1'), true);
    }

    public static function cpuGrenzen($mstype): array
    {
        return self::istGen1($mstype) ? self::GERAETE_GRENZEN['cpu_gen1'] : self::GERAETE_GRENZEN['cpu'];
    }

    public static function mstypeVon(PDO $pdo, string $siteId, int $msno): string
    {
        $st = $pdo->prepare('SELECT mstype FROM fm_miniserver WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $v = $st->fetchColumn();
        return $v === false || $v === null ? '' : (string)$v;
    }

    public static function cpuMittel(PDO $pdo, string $siteId, int $msno, int $bucket): ?float
    {
        $st = $pdo->prepare(
            'SELECT bucket, vsum, n FROM fm_metric_hist '
            . "WHERE site_id = ? AND scope = 'ms' AND msno = ? AND mkey = 'sys_cpu' AND step = 300 "
            . 'AND bucket <= ? AND bucket > ? ORDER BY bucket DESC LIMIT ' . (int)self::CPU_STICHPROBEN
        );
        $st->execute(array($siteId, $msno, $bucket, $bucket - self::CPU_FENSTER_MAX_S));
        $summe = 0.0;
        $anzahl = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $n = (int)$row['n'];
            if ($n <= 0) {
                continue;
            }
            $summe += (float)$row['vsum'] / $n;
            $anzahl++;
        }
        return $anzahl === self::CPU_STICHPROBEN ? round($summe / $anzahl, 1) : null;
    }

    public static function mitCpuBewertung(PDO $pdo, string $siteId, int $msno, int $bucket, array $werte, string $mstype): array
    {
        $werte['cpu_grenzen'] = self::cpuGrenzen($mstype);
        $werte['cpu'] = $werte['cpu'] === null ? null : self::cpuMittel($pdo, $siteId, $msno, $bucket);
        return $werte;
    }

    private static function countValues($s): int
    {
        if (!is_array($s)) {
            return 0;
        }
        $n = 0;
        if (isset($s['lb']) && is_array($s['lb'])) {
            $n += count($s['lb']);
        }
        if (isset($s['ms']) && is_array($s['ms'])) {
            foreach ($s['ms'] as $m) {
                if (!is_array($m)) {
                    continue;
                }
                if (isset($m['rt_ms'])) {
                    $n++;
                }
                if (isset($m['v']) && is_array($m['v'])) {
                    $n += count($m['v']);
                }
            }
        }
        return $n;
    }

    private static function one($upLive, $upHist, string $siteId, string $scope, int $msno,
                                $k, $v, int $ts, int $b, int &$count, array $histKeys): array
    {
        if (!is_string($k) || $k === '' || strlen($k) > self::KEY_MAX
            || preg_match('/[^a-z0-9_]/', $k)) {
            return array(0, 0, 1);
        }
        if (!is_numeric($v)) {
            return array(0, 0, 1);
        }
        $val = (float)$v;
        if (!is_finite($val)) {
            return array(0, 0, 1);
        }
        $count++;

        $upLive->execute(array($siteId, $scope, $msno, $k, $val, $ts));
        $h = 0;
        if (isset($histKeys[$k])) {
            $upHist->execute(array($siteId, $scope, $msno, $k, 300, $b, $val, $val, $val));
            $h = 1;
        }
        return array(1, $h, 0);
    }

    public static function live(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare(
            'SELECT scope, msno, mkey, val, ts FROM fm_metric_live WHERE site_id = ?'
        );
        $st->execute(array($siteId));
        $out = array('lb' => array(), 'ms' => array());
        foreach ($st->fetchAll() as $r) {
            $scope = $r['scope'] === 'ms' ? 'ms' : 'lb';
            $msno  = (int)$r['msno'];
            if (!isset($out[$scope][$msno])) {
                $out[$scope][$msno] = array();
            }
            $out[$scope][$msno][$r['mkey']] = $r['val'];
        }
        return $out;
    }

    public static function historie(PDO $pdo, string $siteId, int $msno, string $mkey, int $step, int $von, int $bis, string $scope = 'ms'): array
    {
        $st = $pdo->prepare(
            'SELECT bucket, vsum, n FROM fm_metric_hist '
            . 'WHERE site_id = ? AND scope = ? AND msno = ? AND mkey = ? AND step = ? AND bucket BETWEEN ? AND ? '
            . 'ORDER BY bucket ASC'
        );
        $st->execute(array($siteId, $scope, $msno, $mkey, $step, $von, $bis));
        $out = array();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $n = (int)$row['n'];
            if ($n <= 0) {
                continue;
            }
            $out[] = array('bucket' => (int)$row['bucket'], 'wert' => (float)$row['vsum'] / $n);
        }
        return $out;
    }

    public static function rollup(PDO $pdo, int $now, float $deadline): array
    {
        $lock = self::bgLockName($pdo);
        if (!self::tryLock($pdo, $lock)) {

            return array('rolled' => 0, 'done' => false, 'locked' => false);
        }
        try {
            $rolled = 0;
            foreach (self::STEPS as $from => $to) {
                if (microtime(true) >= $deadline) {
                    return array('rolled' => $rolled, 'done' => false, 'locked' => true);
                }

                $grenze = self::bucket($now, $to);

                $aelteste = $pdo->prepare(
                    'SELECT bucket FROM fm_metric_hist WHERE step = ? AND verdichtet = 0 AND bucket < ? ORDER BY bucket ASC LIMIT 1'
                );
                $summe = $pdo->prepare(
                    'INSERT INTO fm_metric_hist (site_id,scope,msno,mkey,step,bucket,vmin,vmax,vsum,n) '
                    . 'SELECT site_id, scope, msno, mkey, ?, ?, MIN(vmin), MAX(vmax), SUM(vsum), SUM(n) FROM fm_metric_hist '
                    . 'WHERE step = ? AND verdichtet = 0 AND bucket >= ? AND bucket < ? GROUP BY site_id, scope, msno, mkey '
                    . 'ON DUPLICATE KEY UPDATE '
                    . 'vmin = LEAST(vmin, VALUES(vmin)), vmax = GREATEST(vmax, VALUES(vmax)), '
                    . 'vsum = vsum + VALUES(vsum), n = n + VALUES(n)'
                );
                $markiere = $pdo->prepare(
                    'UPDATE fm_metric_hist SET verdichtet = 1 WHERE step = ? AND verdichtet = 0 AND bucket >= ? AND bucket < ?'
                );
                while (true) {
                    $aelteste->execute(array($from, $grenze));
                    $b = $aelteste->fetchColumn();
                    $aelteste->closeCursor();
                    if ($b === false) {
                        break;
                    }
                    $ziel = self::bucket((int)$b, $to);
                    $pdo->beginTransaction();
                    try {
                        $summe->execute(array($to, $ziel, $from, $ziel, $ziel + $to));
                        $markiere->execute(array($from, $ziel, $ziel + $to));
                        $rolled += $markiere->rowCount();
                        $pdo->commit();
                    } catch (\Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        throw $e;
                    }
                    if (microtime(true) >= $deadline) {
                        return array('rolled' => $rolled, 'done' => false, 'locked' => true);
                    }
                }
            }
            return array('rolled' => $rolled, 'done' => true, 'locked' => true);
        } finally {
            self::unlock($pdo, $lock);
        }
    }

    public static function prune(PDO $pdo, int $now, float $deadline, array $cfgFallback = array()): array
    {
        $lock = self::bgLockName($pdo);
        if (!self::tryLock($pdo, $lock)) {
            return array('deleted' => 0, 'done' => false, 'locked' => false);
        }
        try {
            $deleted = 0;
            $store = new Store($pdo);
            $sites = $pdo->query('SELECT DISTINCT site_id FROM fm_metric_hist ORDER BY site_id')
                         ->fetchAll(PDO::FETCH_COLUMN);
            $sites = self::rotateSites($sites, (Meta::get($pdo, self::META_PRUNE_CURSOR) ?? ''));

            foreach ($sites as $siteId) {
                if (microtime(true) >= $deadline) {
                    return array('deleted' => $deleted, 'done' => false, 'locked' => true);
                }

                Meta::set($pdo, self::META_PRUNE_CURSOR, $siteId);

                $retention = self::retentionFor($store->config($siteId), $cfgFallback);
                foreach ($retention as $step => $ttl) {
                    if (microtime(true) >= $deadline) {
                        return array('deleted' => $deleted, 'done' => false, 'locked' => true);
                    }
                    $st = $pdo->prepare(
                        'DELETE FROM fm_metric_hist WHERE site_id = ? AND step = ? AND bucket < ? LIMIT 1000'
                    );
                    $st->execute(array($siteId, $step, $now - $ttl));
                    $deleted += $st->rowCount();
                }

                if (microtime(true) >= $deadline) {
                    return array('deleted' => $deleted, 'done' => false, 'locked' => true);
                }

                $bekannteSteps = array_keys($retention);
                $platzhalter = implode(',', array_fill(0, count($bekannteSteps), '?'));
                $stVerwaist = $pdo->prepare(
                    "DELETE FROM fm_metric_hist WHERE site_id = ? AND step NOT IN ($platzhalter) LIMIT 1000"
                );
                $stVerwaist->execute(array_merge(array($siteId), $bekannteSteps));
                $deleted += $stVerwaist->rowCount();
            }
            return array('deleted' => $deleted, 'done' => true, 'locked' => true);
        } finally {
            self::unlock($pdo, $lock);
        }
    }

    private static function rotateSites(array $sites, string $cursor): array
    {
        if ($cursor === '' || count($sites) === 0) {
            return $sites;
        }
        $idx = 0;
        foreach ($sites as $i => $siteId) {
            if ($siteId > $cursor) {
                $idx = $i;
                return array_merge(array_slice($sites, $idx), array_slice($sites, 0, $idx));
            }
        }

        return $sites;
    }
}
