<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).




declare(strict_types=1);

namespace FM;

use PDO;
use Exception;

class StoreException extends Exception
{
}

final class Store
{
    private $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function newSiteId(): string
    {
        return 'site:' . bin2hex(random_bytes(8));
    }










    public function takeToken(string $token, int $now): array
    {
        $hash = hash('sha256', $token);
        $st = $this->pdo->prepare(
            'UPDATE fm_enroll_token SET used_at = ? '
            . 'WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?'
        );
        $st->execute(array($now, $hash, $now));
        if ($st->rowCount() !== 1) {
            throw new StoreException('Token ist unbekannt, verbraucht oder abgelaufen');
        }
        $sel = $this->pdo->prepare('SELECT * FROM fm_enroll_token WHERE token_hash = ?');
        $sel->execute(array($hash));
        $row = $sel->fetch();
        if (!$row) {
            throw new StoreException('Token nach dem Einloesen nicht auffindbar');
        }
        return $row;
    }

    public function bindTokenToSite(string $token, string $siteId): void
    {
        $st = $this->pdo->prepare('UPDATE fm_enroll_token SET site_id = ? WHERE token_hash = ?');
        $st->execute(array($siteId, hash('sha256', $token)));
    }

    public function createSite(string $id, string $name, string $pub32, string $chain, int $now): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO fm_site (id,name,pub,chain,state,seq,last_seen,created_at) '
            . 'VALUES (?,?,?,?,\'active\',0,NULL,?)'
        );
        $st->bindValue(1, $id);
        $st->bindValue(2, $name);
        $st->bindValue(3, $pub32, PDO::PARAM_LOB);
        $st->bindValue(4, $chain);
        $st->bindValue(5, $now, PDO::PARAM_INT);
        $st->execute();
    }

    public function siteById(string $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_site WHERE id = ?');
        $st->execute(array($id));
        $row = $st->fetch();
        return $row ? $row : array();
    }









    public function nonceInsert(string $siteId, string $nonce, int $now): bool
    {
        try {
            $st = $this->pdo->prepare('INSERT INTO fm_nonce (site_id,nonce,seen_at) VALUES (?,?,?)');
            $st->execute(array($siteId, $nonce, $now));
            return true;
        } catch (\PDOException $e) {



            if ($e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }
    }

    public function pruneNonces(int $olderThan): int
    {
        $st = $this->pdo->prepare('DELETE FROM fm_nonce WHERE seen_at < ?');
        $st->execute(array($olderThan));
        return $st->rowCount();
    }

    public function touchSite(string $id, int $now, int $seq): void
    {
        $st = $this->pdo->prepare('UPDATE fm_site SET last_seen = ?, seq = ? WHERE id = ?');
        $st->execute(array($now, $seq, $id));
    }












    public static function backupErwartet(array $siteCfg): bool
    {
        return !isset($siteCfg['backup_erwartet']) || (bool)$siteCfg['backup_erwartet'];
    }

    public function addJob(string $siteId, string $type, array $payload, string $idem, int $now): void
    {
        $st = $this->pdo->prepare(
            'INSERT IGNORE INTO fm_job (site_id,type,payload,state,idem,created_at) '
            . 'VALUES (?,?,?,\'queued\',?,?)'
        );
        $st->execute(array($siteId, $type, json_encode($payload), $idem, $now));
    }








    public function queuedJobs(string $siteId, int $limit): array
    {
        $fail = $this->pdo->prepare(
            'UPDATE fm_job SET state = \'failed\', '
            . 'result = \'nicht quittiert nach 3 Auslieferungsversuchen\' '
            . 'WHERE site_id = ? AND state = \'delivered\' AND attempts >= 3'
        );
        $fail->execute(array($siteId));

        $st = $this->pdo->prepare(
            'SELECT id,type,payload FROM fm_job '
            . 'WHERE site_id = ? AND state IN (\'queued\',\'delivered\') AND attempts < 3 '
            . 'ORDER BY id ASC LIMIT ' . (int)$limit
        );
        $st->execute(array($siteId));
        $out = array();
        foreach ($st->fetchAll() as $r) {
            $p = json_decode($r['payload'], true);
            $out[] = array('id' => (int)$r['id'], 'type' => $r['type'],
                           'payload' => is_array($p) ? $p : array());
        }
        return $out;
    }

    public function markDelivered(array $jobIds, int $now): void
    {
        if (count($jobIds) === 0) {
            return;
        }
        $in = implode(',', array_fill(0, count($jobIds), '?'));
        $st = $this->pdo->prepare(
            'UPDATE fm_job SET state = \'delivered\', delivered_at = ?, attempts = attempts + 1 '
            . 'WHERE id IN (' . $in . ')'
        );
        $st->execute(array_merge(array($now), array_map('intval', $jobIds)));
    }


    public function ackJobs(string $siteId, array $acks, int $now): int
    {
        $n = 0;
        $st = $this->pdo->prepare(
            'UPDATE fm_job SET state = ?, acked_at = ?, result = ? WHERE id = ? AND site_id = ?'
        );
        foreach ($acks as $a) {
            if (!is_array($a) || !isset($a['job'])) {
                continue;
            }
            $state  = (isset($a['status']) && $a['status'] === 'ok') ? 'done' : 'failed';
            $result = isset($a['result']) ? mb_substr((string)$a['result'], 0, 4000) : null;
            $st->execute(array($state, $now, $result, (int)$a['job'], $siteId));
            $n += $st->rowCount();
        }
        return $n;
    }

    public function desired(string $siteId): array
    {
        $st = $this->pdo->prepare('SELECT json FROM fm_site_desired WHERE site_id = ?');
        $st->execute(array($siteId));
        $row = $st->fetch();
        if (!$row) {
            return array();
        }
        $d = json_decode($row['json'], true);
        return is_array($d) ? $d : array();
    }

    public function setDesired(string $siteId, array $desired, int $now): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO fm_site_desired (site_id,json,updated_at) VALUES (?,?,?) '
            . 'ON DUPLICATE KEY UPDATE json = VALUES(json), updated_at = VALUES(updated_at)'
        );
        $st->execute(array($siteId, json_encode($desired), $now));
    }









    public function config(string $siteId): array
    {
        $st = $this->pdo->prepare('SELECT json FROM fm_site_config WHERE site_id = ?');
        $st->execute(array($siteId));
        $row = $st->fetch();
        if (!$row) {
            return array();
        }
        $c = json_decode($row['json'], true);
        return is_array($c) ? $c : array();
    }

    public function setConfig(string $siteId, array $cfg, int $now): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO fm_site_config (site_id,json,updated_at) VALUES (?,?,?) '
            . 'ON DUPLICATE KEY UPDATE json = VALUES(json), updated_at = VALUES(updated_at)'
        );
        $st->execute(array($siteId, json_encode($cfg), $now));
    }


    const INT_UNSIGNED_MAX = 4294967295;






    private static function strField($v, int $max): string
    {
        if (is_array($v) || $v === null) {
            return '';
        }
        return mb_substr((string)$v, 0, $max, 'UTF-8');
    }










    public function upsertMiniserver(string $siteId, int $msno, array $info, int $now): void
    {
        $controls = isset($info['controls']) && is_numeric($info['controls'])
            ? (float)$info['controls'] : 0;
        if ($controls < 0) {
            $controls = 0;
        } elseif ($controls > self::INT_UNSIGNED_MAX) {
            $controls = self::INT_UNSIGNED_MAX;
        }

        $st = $this->pdo->prepare(
            'INSERT INTO fm_miniserver '
            . '(site_id,msno,name,serial,mstype,project,controls,reachable,last_seen) '
            . 'VALUES (?,?,?,?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE name=VALUES(name), serial=VALUES(serial), '
            . 'mstype=VALUES(mstype), project=VALUES(project), controls=VALUES(controls), '
            . 'reachable=VALUES(reachable), last_seen=VALUES(last_seen)'
        );
        $st->execute(array(
            $siteId,
            $msno,
            self::strField($info['name'] ?? '', 190),
            self::strField($info['serial'] ?? '', 64),
            self::strField($info['mstype'] ?? '', 16),
            self::strField($info['project'] ?? '', 190),
            (int)$controls,
            !empty($info['reachable']) ? 1 : 0,
            $now,
        ));
    }

    public function miniservers(string $siteId): array
    {
        $st = $this->pdo->prepare(
            'SELECT * FROM fm_miniserver WHERE site_id = ? ORDER BY msno ASC'
        );
        $st->execute(array($siteId));
        return $st->fetchAll();
    }
}
