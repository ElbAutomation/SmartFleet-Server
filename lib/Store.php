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

    const JOB_PRUNE_BATCH = 1000;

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
            'UPDATE fm_enroll_token SET used_at = ?, deploy_code = NULL '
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

    public function peekTokenSiteName(string $token): ?string
    {
        $st = $this->pdo->prepare('SELECT site_name FROM fm_enroll_token WHERE token_hash = ?');
        $st->execute(array(hash('sha256', $token)));
        $row = $st->fetch();
        return $row ? (string)$row['site_name'] : null;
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

    public function siteIdByName(string $name): ?string
    {
        $st = $this->pdo->prepare(
            'SELECT id FROM fm_site WHERE name = ? ORDER BY created_at ASC LIMIT 1'
        );
        $st->execute(array($name));
        $id = $st->fetchColumn();
        return $id !== false ? (string)$id : null;
    }

    public function rebindSite(string $id, string $pub32, string $chain): void
    {
        $st = $this->pdo->prepare(
            'UPDATE fm_site SET pub = ?, chain = ?, state = \'active\', seq = 0, last_seen = NULL WHERE id = ?'
        );
        $st->bindValue(1, $pub32, PDO::PARAM_LOB);
        $st->bindValue(2, $chain);
        $st->bindValue(3, $id);
        $st->execute();
    }

    public function siteById(string $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_site WHERE id = ?');
        $st->execute(array($id));
        $row = $st->fetch();
        return $row ? $row : array();
    }

    public function setSiteState(string $id, string $state): void
    {
        $state = ($state === 'inactive') ? 'inactive' : 'active';
        $st = $this->pdo->prepare('UPDATE fm_site SET state = ? WHERE id = ?');
        $st->execute(array($state, $id));
    }

    public function renameSite(string $id, string $name): void
    {
        $st = $this->pdo->prepare('UPDATE fm_site SET name = ? WHERE id = ?');
        $st->execute(array(self::strField($name, 190), $id));
    }

    public function deleteSite(string $id): void
    {

        $bremsen = $this->metaSchluesselJeMs($id, null);
        foreach (array(
            'fm_site_desired', 'fm_site_config', 'fm_nonce', 'fm_job',
            'fm_metric_live', 'fm_metric_hist', 'fm_miniserver', 'fm_event',
            'fm_challenge', 'fm_alarm', 'fm_backup_upload', 'fm_backup',
            'fm_ms_projekt_upload', 'fm_ms_projekt',

            'fm_ms_projekt_custom_upload', 'fm_ms_projekt_custom',

            'fm_puser_site_rolle',

            'fm_vault_entry', 'fm_vault',

            'fm_chart_data', 'fm_chart_sel', 'fm_chart_katalog',
            'fm_chart_katalog_stand', 'fm_chart_wert', 'fm_chart_anforderung',

            'fm_chart_site_order',

            'fm_element_pruefung',

            'fm_chart_freigabe',

            'fm_dashboard_kachel', 'fm_dashboard',

            'fm_schema_element', 'fm_schema',

            'fm_alarm_regel',
        ) as $tabelle) {
            if ($tabelle === 'fm_alarm_regel') {
                foreach (array('fm_alarm_zustand', 'fm_alarm_empfaenger') as $abh) {
                    $this->pdo->prepare('DELETE a FROM ' . $abh . ' a JOIN fm_alarm_regel r ON r.id = a.regel_id WHERE r.site_id = ?')
                        ->execute(array($id));
                }
            }
            $this->pdo->prepare('DELETE FROM ' . $tabelle . ' WHERE site_id = ?')->execute(array($id));
        }
        $this->pdo->prepare('DELETE FROM fm_site WHERE id = ?')->execute(array($id));
        $this->metaSchluesselLoeschen($bremsen);
    }

    private function metaSchluesselJeMs(string $siteId, ?int $msno): array
    {
        require_once __DIR__ . '/ChartKatalog.php';
        require_once __DIR__ . '/ElementAnalyse.php';
        $nummern = array();
        if ($msno !== null) {
            $nummern[$msno] = true;
        } else {
            foreach (array('fm_miniserver', 'fm_chart_sel', 'fm_chart_katalog_stand',
                           'fm_ms_projekt', 'fm_element_pruefung') as $tabelle) {
                $st = $this->pdo->prepare('SELECT DISTINCT msno FROM ' . $tabelle . ' WHERE site_id = ?');
                $st->execute(array($siteId));
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) {
                    $nummern[(int)$n] = true;
                }
            }
        }
        $keys = array();
        foreach (array_keys($nummern) as $n) {
            $keys[] = ChartKatalog::bremseKey($siteId, (int)$n);
            $keys[] = ElementAnalyse::markerKey($siteId, (int)$n);
        }
        return $keys;
    }

    private function metaSchluesselLoeschen(array $keys): void
    {
        foreach ($keys as $k) {
            $this->pdo->prepare('DELETE FROM fm_meta WHERE k = ?')->execute(array($k));
        }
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

    public function updateLoxberryName(string $id, string $name): void
    {
        $st = $this->pdo->prepare('UPDATE fm_site SET loxberry_name = ? WHERE id = ?');
        $st->execute(array(self::strField($name, 190), $id));
    }

    public function updateLoxberryVersion(string $id, string $version): void
    {
        $st = $this->pdo->prepare('UPDATE fm_site SET loxberry_version = ? WHERE id = ?');
        $st->execute(array(self::strField($version, 190), $id));
    }

    public function updateLoxberryId(string $id, string $lbId): void
    {
        $st = $this->pdo->prepare('UPDATE fm_site SET loxberry_id = ? WHERE id = ?');
        $st->execute(array(self::strField($lbId, 190), $id));
    }

    public static function nutzerId(array $wer): ?int
    {
        return isset($wer['id']) && is_numeric($wer['id']) && (int)$wer['id'] > 0 ? (int)$wer['id'] : null;
    }

    public function addJob(string $siteId, string $type, array $payload, string $idem, int $now, ?int $von = null): void
    {
        $st = $this->pdo->prepare(
            'INSERT IGNORE INTO fm_job (site_id,type,payload,state,idem,created_at,created_by) '
            . 'VALUES (?,?,?,\'queued\',?,?,?)'
        );
        $st->execute(array($siteId, $type, json_encode($payload), $idem, $now, $von !== null && $von > 0 ? $von : null));
    }

    public function pruneJobs(string $siteId, int $keepDays, int $now, float $deadline): int
    {
        if ($keepDays <= 0) {
            return 0;
        }
        $del = $this->pdo->prepare(
            'DELETE FROM fm_job WHERE site_id = ? AND created_at < ? LIMIT ' . self::JOB_PRUNE_BATCH
        );
        $deleted = 0;
        while (microtime(true) < $deadline) {
            $del->execute(array($siteId, $now - $keepDays * 86400));
            $n = $del->rowCount();
            $deleted += $n;
            if ($n < self::JOB_PRUNE_BATCH) {
                break;
            }
        }
        return $deleted;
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

    private static function coordField($v, float $min, float $max): ?float
    {
        if (!is_numeric($v)) {
            return null;
        }
        $f = (float)$v;
        return ($f >= $min && $f <= $max) ? $f : null;
    }

    public function upsertMiniserver(string $siteId, int $msno, array $info, int $now): bool
    {
        $controls = isset($info['controls']) && is_numeric($info['controls'])
            ? (float)$info['controls'] : 0;
        if ($controls < 0) {
            $controls = 0;
        } elseif ($controls > self::INT_UNSIGNED_MAX) {
            $controls = self::INT_UNSIGNED_MAX;
        }

        $devicetree = (isset($info['devicetree']) && is_string($info['devicetree']) && $info['devicetree'] !== '')
            ? $info['devicetree'] : null;
        $devicetreeAt = ($devicetree !== null) ? $now : null;

        $st = $this->pdo->prepare(
            'INSERT INTO fm_miniserver '
            . '(site_id,msno,name,serial,mstype,firmware,project,location,latitude,longitude,controls,reachable,last_seen,devicetree,devicetree_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE name=VALUES(name), serial=VALUES(serial), '
            . 'mstype=VALUES(mstype), firmware=VALUES(firmware), project=VALUES(project), location=VALUES(location), '
            . 'latitude=VALUES(latitude), longitude=VALUES(longitude), controls=VALUES(controls), '
            . 'reachable=VALUES(reachable), last_seen=VALUES(last_seen), '
            . 'devicetree=COALESCE(VALUES(devicetree), devicetree), '
            . 'devicetree_at=COALESCE(VALUES(devicetree_at), devicetree_at)'
        );
        $st->execute(array(
            $siteId,
            $msno,
            self::strField($info['name'] ?? '', 190),
            self::strField($info['serial'] ?? '', 64),
            self::strField($info['mstype'] ?? '', 16),
            self::strField($info['firmware'] ?? '', 32),
            self::strField($info['project'] ?? '', 190),
            self::strField($info['location'] ?? '', 190),
            self::coordField($info['latitude'] ?? null, -90, 90),
            self::coordField($info['longitude'] ?? null, -180, 180),
            (int)$controls,
            !empty($info['reachable']) ? 1 : 0,
            $now,
            $devicetree,
            $devicetreeAt,
        ));

        return $st->rowCount() === 1;
    }

    public function miniservers(string $siteId): array
    {
        $st = $this->pdo->prepare(
            'SELECT *, name AS name_sync, COALESCE(NULLIF(display_name, \'\'), name) AS name '
            . 'FROM fm_miniserver WHERE site_id = ? ORDER BY msno ASC'
        );
        $st->execute(array($siteId));
        return $st->fetchAll();
    }

    public function miniserverByMsno(string $siteId, int $msno): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_miniserver WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $row = $st->fetch();
        return $row !== false ? $row : null;
    }

    public function setMiniserverDisplayName(string $siteId, int $msno, string $name): void
    {
        $st = $this->pdo->prepare('UPDATE fm_miniserver SET display_name = ? WHERE site_id = ? AND msno = ?');
        $st->execute(array(self::strField($name, 190), $siteId, $msno));
    }

    public function deleteMiniserver(string $siteId, int $msno): void
    {
        foreach (array(
            'fm_metric_live', 'fm_metric_hist', 'fm_event',
            'fm_backup_upload', 'fm_backup', 'fm_ms_projekt_upload', 'fm_ms_projekt',
            'fm_ms_projekt_custom_upload', 'fm_ms_projekt_custom',
            'fm_chart_data', 'fm_chart_sel', 'fm_chart_katalog',
            'fm_chart_katalog_stand', 'fm_chart_wert', 'fm_chart_anforderung',

            'fm_chart_site_order',
            'fm_element_pruefung',

            'fm_chart_freigabe',

            'fm_dashboard_kachel', 'fm_dashboard',

            'fm_schema_element', 'fm_schema',
        ) as $tabelle) {
            $this->pdo->prepare('DELETE FROM ' . $tabelle . ' WHERE site_id = ? AND msno = ?')
                ->execute(array($siteId, $msno));
        }
        $this->pdo->prepare('DELETE FROM fm_miniserver WHERE site_id = ? AND msno = ?')
            ->execute(array($siteId, $msno));
        $this->metaSchluesselLoeschen($this->metaSchluesselJeMs($siteId, $msno));
    }
}
