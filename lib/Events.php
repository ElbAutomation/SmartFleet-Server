<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Meldungstext.php';

final class Events
{

    const VALID_SEV = array('error' => 1, 'warn' => 1, 'info' => 1, 'debug' => 1);

    const SRC_MAX = 32;

    const MSG_MAX = 190;

    const DETAIL_MAX = 2000;

    const BUCKET_STEP = 3600;

    const RETENTION_DAYS = 90;

    const CONFIG_KEY = 'event_retention_tage';

    const PRUNE_BATCH = 1000;

    const TUNNEL_URL_SRC    = 'tunnel_url';
    const TUNNEL_CLOSED_SRC = 'tunnel_closed';

    const MSNO_SERVER = 9999;

    public static function bucket(int $ts): int
    {
        return $ts - ($ts % self::BUCKET_STEP);
    }

    public static function locked(array $cfgFallback): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfgFallback)
            && is_int($cfgFallback[self::CONFIG_KEY]) && $cfgFallback[self::CONFIG_KEY] > 0;
    }

    public static function keepDaysFor(array $cfg, array $cfgFallback = array()): int
    {
        if (self::locked($cfgFallback)) {
            return (int)$cfgFallback[self::CONFIG_KEY];
        }
        if (!isset($cfg['event_retention_days'])) {
            return self::RETENTION_DAYS;
        }
        $v = $cfg['event_retention_days'];
        if (!is_int($v) || $v <= 0) {
            return self::RETENTION_DAYS;
        }
        return $v;
    }

    public static function ingest(PDO $pdo, string $siteId, array $events, int $now): array
    {
        $stored  = 0;
        $skipped = 0;

        $up = $pdo->prepare(
            'INSERT INTO fm_event (site_id,ts,last_ts,bucket,sev,src,msno,msg,room,detail,code,args,n,created_at,seen_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE n = n + VALUES(n), last_ts = GREATEST(last_ts, VALUES(last_ts)), quittiert = 0, quittiert_at = NULL, quittiert_von = NULL, '

            . 'code = VALUES(code), args = VALUES(args), '

            . 'seen_at = VALUES(seen_at)'
        );

        foreach ($events as $e) {
            if (!is_array($e)) {
                $skipped++;
                continue;
            }

            if (!isset($e['sev']) || !is_string($e['sev']) || !isset(self::VALID_SEV[$e['sev']])) {
                $skipped++;
                continue;
            }
            $sev = $e['sev'];

            if (!isset($e['src']) || !is_string($e['src']) || $e['src'] === '') {
                $skipped++;
                continue;
            }
            $src = mb_substr($e['src'], 0, self::SRC_MAX, 'UTF-8');

            if (!isset($e['msg']) || !is_string($e['msg']) || $e['msg'] === '') {
                $skipped++;
                continue;
            }

            $msg = mb_substr($e['msg'], 0, self::MSG_MAX, 'UTF-8');

            $room = (isset($e['room']) && is_string($e['room']) && $e['room'] !== '')
                ? mb_substr($e['room'], 0, self::MSG_MAX, 'UTF-8') : null;

            $detail = (isset($e['detail']) && is_string($e['detail']) && $e['detail'] !== '')
                ? mb_substr($e['detail'], 0, self::DETAIL_MAX, 'UTF-8') : null;

            $code = isset($e['code']) ? Meldungstext::code($e['code']) : null;
            $args = ($code !== null && isset($e['args'])) ? Meldungstext::args($e['args']) : null;

            $msno = 0;
            if (isset($e['msno'])) {
                if (!is_numeric($e['msno'])) {
                    $skipped++;
                    continue;
                }
                $msnoNum = $e['msno'] + 0;
                if ($msnoNum < 0 || $msnoNum > Store::INT_UNSIGNED_MAX) {
                    $skipped++;
                    continue;
                }
                $msno = (int)$msnoNum;
            }

            $ts = (isset($e['ts']) && is_numeric($e['ts'])) ? (int)$e['ts'] : $now;
            if ($ts < $now - 86400 * 7 || $ts > $now + 3600) {
                $ts = $now;
            }

            $n = 1;
            if (isset($e['n']) && is_numeric($e['n'])) {
                $nNum = (int)$e['n'];
                if ($nNum >= 1 && $nNum <= Store::INT_UNSIGNED_MAX) {
                    $n = $nNum;
                }
            }

            $bucket = self::bucket($ts);

            $up->execute(array($siteId, $ts, $ts, $bucket, $sev, $src, $msno, $msg, $room, $detail, $code, $args, $n, $now, $now));
            $stored++;
        }

        return array('stored' => $stored, 'skipped' => $skipped);
    }

    public static function note(PDO $pdo, string $siteId, string $sev, string $src, string $msg, int $now, int $msno = 0,
        ?string $code = null, array $args = array()): void
    {
        $src = mb_substr($src, 0, self::SRC_MAX, 'UTF-8');
        $msg = mb_substr($msg, 0, self::MSG_MAX, 'UTF-8');
        $code = Meldungstext::code($code);
        $argsJson = $code !== null ? Meldungstext::args($args) : null;
        $bucket = self::bucket($now);
        $up = $pdo->prepare(
            'INSERT INTO fm_event (site_id,ts,last_ts,bucket,sev,src,msno,msg,code,args,n,created_at,seen_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,1,?,?) '
            . 'ON DUPLICATE KEY UPDATE n = n + 1, last_ts = GREATEST(last_ts, VALUES(last_ts)), quittiert = 0, quittiert_at = NULL, quittiert_von = NULL, '
            . 'code = VALUES(code), args = VALUES(args), seen_at = VALUES(seen_at)'
        );
        $up->execute(array($siteId, $now, $now, $bucket, $sev, $src, $msno, $msg, $code, $argsJson, $now, $now));
    }

    public static function tunnelOffen(PDO $pdo, string $siteId): bool
    {
        $st = $pdo->prepare('SELECT 1 FROM fm_event WHERE site_id = ? AND src = ? LIMIT 1');
        $st->execute(array($siteId, self::TUNNEL_URL_SRC));
        return $st->fetchColumn() !== false;
    }

    public static function forgetTunnelUrl(PDO $pdo, string $siteId, ?int $msno = null): int
    {

        $del = $pdo->prepare('DELETE FROM fm_event WHERE site_id = ? AND src = ?' . ($msno !== null ? ' AND msno = ?' : ''));
        $del->execute($msno !== null ? array($siteId, self::TUNNEL_URL_SRC, $msno) : array($siteId, self::TUNNEL_URL_SRC));
        return $del->rowCount();
    }

    public static function schwereJeMsno(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare(
            "SELECT msno, MIN(CASE sev WHEN 'error' THEN 0 ELSE 1 END) AS rang "
            . "FROM fm_event WHERE site_id = ? AND sev IN ('error','warn') AND quittiert = 0 GROUP BY msno"
        );
        $st->execute(array($siteId));
        $out = array();
        foreach ($st->fetchAll() as $row) {
            $out[(int)$row['msno']] = ((int)$row['rang'] === 0) ? 'error' : 'warn';
        }
        return $out;
    }

    public static function schwereAlleStandorte(PDO $pdo): array
    {
        $st = $pdo->query(
            "SELECT site_id, msno, MIN(CASE sev WHEN 'error' THEN 0 ELSE 1 END) AS rang "
            . "FROM fm_event WHERE sev IN ('error','warn') AND quittiert = 0 GROUP BY site_id, msno"
        );
        $out = array();
        foreach ($st->fetchAll() as $row) {
            $sid = (string)$row['site_id'];
            if (!isset($out[$sid])) {
                $out[$sid] = array();
            }
            $out[$sid][(int)$row['msno']] = ((int)$row['rang'] === 0) ? 'error' : 'warn';
        }
        return $out;
    }

    public static function anzahlJeMsno(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare(
            "SELECT msno, sev, COUNT(*) AS n FROM fm_event "
            . "WHERE site_id = ? AND sev IN ('error','warn') AND quittiert = 0 "
            . "GROUP BY msno, sev"
        );
        $st->execute(array($siteId));
        $out = array();
        foreach ($st->fetchAll() as $row) {
            $msno = (int)$row['msno'];
            if (!isset($out[$msno])) {
                $out[$msno] = array('error' => 0, 'warn' => 0);
            }
            $out[$msno][(string)$row['sev']] = (int)$row['n'];
        }
        return $out;
    }

    public static function recent(PDO $pdo, string $siteId, int $limit): array
    {
        if ($limit <= 0) {
            $limit = 50;
        }
        $st = $pdo->prepare(
            'SELECT agg.ts_min AS ts, agg.last_ts_max AS last_ts, e.sev, e.src, e.msno, e.msg, '
            . 'e.room, e.detail, e.code, e.args, agg.n_summe AS n, agg.quittiert_min AS quittiert, '
            . 'agg.quittiert_at, agg.quittiert_von, COALESCE(NULLIF(u.name, \'\'), u.email) AS quittiert_name '
            . 'FROM fm_event e '
            . 'JOIN ( '
            . '  SELECT sev, src, msno, msg, MIN(ts) AS ts_min, MAX(last_ts) AS last_ts_max, '
            . '         SUM(n) AS n_summe, MAX(id) AS id_max, MIN(quittiert) AS quittiert_min, '

            . '         CASE WHEN MIN(quittiert) = 1 THEN MAX(quittiert_at) END AS quittiert_at, '
            . '         CASE WHEN MIN(quittiert) = 1 THEN MAX(quittiert_von) END AS quittiert_von '
            . '  FROM fm_event WHERE site_id = ? GROUP BY sev, src, msno, msg '
            . ') agg ON agg.id_max = e.id '
            . 'LEFT JOIN fm_puser u ON u.id = agg.quittiert_von '
            . 'WHERE e.site_id = ? '
            . 'ORDER BY agg.last_ts_max DESC, agg.ts_min DESC LIMIT ' . (int)$limit
        );
        $st->execute(array($siteId, $siteId));
        return $st->fetchAll();
    }

    public static function recentForMsno(PDO $pdo, string $siteId, int $msno, int $limit): array
    {
        if ($limit <= 0) {
            $limit = 50;
        }
        $st = $pdo->prepare(
            'SELECT agg.ts_min AS ts, agg.last_ts_max AS last_ts, e.sev, e.src, e.msno, e.msg, '
            . 'e.room, e.detail, e.code, e.args, agg.n_summe AS n, agg.quittiert_min AS quittiert, '
            . 'agg.quittiert_at, agg.quittiert_von, COALESCE(NULLIF(u.name, \'\'), u.email) AS quittiert_name '
            . 'FROM fm_event e '
            . 'JOIN ( '
            . '  SELECT sev, src, msno, msg, MIN(ts) AS ts_min, MAX(last_ts) AS last_ts_max, '
            . '         SUM(n) AS n_summe, MAX(id) AS id_max, MIN(quittiert) AS quittiert_min, '

            . '         CASE WHEN MIN(quittiert) = 1 THEN MAX(quittiert_at) END AS quittiert_at, '
            . '         CASE WHEN MIN(quittiert) = 1 THEN MAX(quittiert_von) END AS quittiert_von '
            . '  FROM fm_event WHERE site_id = ? AND msno = ? GROUP BY sev, src, msno, msg '
            . ') agg ON agg.id_max = e.id '
            . 'LEFT JOIN fm_puser u ON u.id = agg.quittiert_von '
            . 'WHERE e.site_id = ? AND e.msno = ? '
            . 'ORDER BY agg.last_ts_max DESC, agg.ts_min DESC LIMIT ' . (int)$limit
        );
        $st->execute(array($siteId, $msno, $siteId, $msno));
        return $st->fetchAll();
    }

    public static function quittieren(
        PDO $pdo,
        string $siteId,
        string $sev,
        string $src,
        int $msno,
        string $msg,
        bool $quittiert,
        ?int $von = null,
        ?int $at = null
    ): void {

        $up = $pdo->prepare(
            'UPDATE fm_event SET quittiert = ?, quittiert_at = ?, quittiert_von = ? '
            . 'WHERE site_id = ? AND sev = ? AND src = ? AND msno = ? AND msg = ?'
        );
        $up->execute(array($quittiert ? 1 : 0, $quittiert ? $at : null, $quittiert ? $von : null, $siteId, $sev, $src, $msno, $msg));

        if ($quittiert) {
            require_once __DIR__ . '/AlarmLauf.php';
            AlarmLauf::zustaendeZuMeldungLoeschen($pdo, $siteId, $sev, $src, $msno, $msg);
        }
    }

    public static function loeschen(PDO $pdo, string $siteId, string $sev, string $src, int $msno, string $msg): void
    {
        $del = $pdo->prepare(
            'DELETE FROM fm_event WHERE site_id = ? AND sev = ? AND src = ? AND msno = ? AND msg = ?'
        );
        $del->execute(array($siteId, $sev, $src, $msno, $msg));
        require_once __DIR__ . '/AlarmLauf.php';
        AlarmLauf::zustaendeZuMeldungLoeschen($pdo, $siteId, $sev, $src, $msno, $msg);
    }

    public static function prune(PDO $pdo, string $siteId, int $keepDays, int $now, float $deadline): int
    {
        if ($keepDays <= 0) {
            $keepDays = self::RETENTION_DAYS;
        }
        $cutoff = $now - $keepDays * 86400;

        $del = $pdo->prepare(
            'DELETE FROM fm_event WHERE site_id = ? AND ts < ? LIMIT ' . (int)self::PRUNE_BATCH
        );

        $deleted = 0;
        while (microtime(true) < $deadline) {
            $del->execute(array($siteId, $cutoff));
            $n = $del->rowCount();
            $deleted += $n;
            if ($n < self::PRUNE_BATCH) {
                break;
            }
        }
        return $deleted;
    }
}
