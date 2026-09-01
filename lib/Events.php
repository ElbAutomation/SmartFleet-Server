<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

















declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Store.php';

final class Events
{

    const VALID_SEV = array('error' => 1, 'warn' => 1, 'info' => 1, 'debug' => 1);


    const SRC_MAX = 32;









    const MSG_MAX = 190;







    const BUCKET_STEP = 3600;


    const RETENTION_DAYS = 90;


    const PRUNE_BATCH = 1000;








    const TUNNEL_URL_SRC    = 'tunnel_url';
    const TUNNEL_CLOSED_SRC = 'tunnel_closed';

    public static function bucket(int $ts): int
    {
        return $ts - ($ts % self::BUCKET_STEP);
    }






    public static function keepDaysFor(array $cfg): int
    {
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
            'INSERT INTO fm_event (site_id,ts,bucket,sev,src,msno,msg,n,created_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE n = n + VALUES(n)'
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

            $up->execute(array($siteId, $ts, $bucket, $sev, $src, $msno, $msg, $n, $now));
            $stored++;
        }

        return array('stored' => $stored, 'skipped' => $skipped);
    }






















    public static function forgetTunnelUrl(PDO $pdo, string $siteId): int
    {
        $del = $pdo->prepare('DELETE FROM fm_event WHERE site_id = ? AND src = ?');
        $del->execute(array($siteId, self::TUNNEL_URL_SRC));
        return $del->rowCount();
    }


    public static function recent(PDO $pdo, string $siteId, int $limit): array
    {
        if ($limit <= 0) {
            $limit = 50;
        }
        $st = $pdo->prepare(
            'SELECT ts, sev, src, msno, msg, n FROM fm_event WHERE site_id = ? '
            . 'ORDER BY ts DESC, id DESC LIMIT ' . (int)$limit
        );
        $st->execute(array($siteId));
        return $st->fetchAll();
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
