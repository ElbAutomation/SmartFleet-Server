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

    const LOXBERRY_ID_LAENGE = 12;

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

    public function peekToken(string $token): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_enroll_token WHERE token_hash = ?');
        $st->execute(array(hash('sha256', $token)));
        $row = $st->fetch();
        return $row ? $row : null;
    }

    public function peekTokenSiteName(string $token): ?string
    {
        $st = $this->pdo->prepare('SELECT site_name FROM fm_enroll_token WHERE token_hash = ?');
        $st->execute(array(hash('sha256', $token)));
        $row = $st->fetch();
        return $row ? (string)$row['site_name'] : null;
    }

    public function setAgentChip(string $deviceId, string $chip): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET chip = ? WHERE id = ?');
        $st->execute(array($chip, $deviceId));
    }

    public function setAgentVersion(string $deviceId, string $version): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET agent_version = ? WHERE id = ?');
        $st->execute(array($version, $deviceId));
    }

    public function setUpdateMeldung(string $deviceId, ?string $verfuegbar, ?int $stufe): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET update_verfuegbar = ?, update_stufe = ? WHERE id = ?');
        $st->execute(array($verfuegbar, $stufe, $deviceId));
    }

    public function setAgentTyp(string $deviceId, string $typ): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET typ = ? WHERE id = ?');
        $st->execute(array($typ === 'esp32' ? 'esp32' : 'loxberry', $deviceId));
    }

    public function createSite(string $id, string $name, string $pub32, string $chain, int $now): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO fm_site (id,name,state,last_seen,created_at) '
            . 'VALUES (?,?,\'active\',NULL,?)'
        );
        $st->bindValue(1, $id);
        $st->bindValue(2, $name);
        $st->bindValue(3, $now, PDO::PARAM_INT);
        $st->execute();

        $this->pdo->prepare('DELETE l FROM fm_lokal l JOIN fm_device d ON d.id = l.device_id WHERE d.id = ? OR d.site_id = ?')
            ->execute(array($id, $id));
        $this->pdo->prepare('DELETE FROM fm_device WHERE id = ? OR site_id = ?')->execute(array($id, $id));
        $this->pdo->prepare('DELETE FROM fm_nummer WHERE site_id = ?')->execute(array($id));
        $this->createDevice($id, $id, $pub32, $chain, 'loxberry', $now);
        require_once __DIR__ . '/Nummern.php';
        Nummern::geraetAnlegen($this->pdo, $id, $id);
    }

    public function deviceById(string $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_device WHERE id = ?');
        $st->execute(array($id));
        $row = $st->fetch();
        return $row ? self::geraetName($row) : array();
    }

    private static function geraetName(array $row): array
    {
        $row['name_sync'] = isset($row['name']) ? $row['name'] : null;
        if (isset($row['display_name']) && trim((string)$row['display_name']) !== '') {
            $row['name'] = (string)$row['display_name'];
        }
        return $row;
    }

    public function setGeraetAnzeigename(string $deviceId, string $name): void
    {
        $name = trim($name);
        $this->pdo->prepare('UPDATE fm_device SET display_name = ? WHERE id = ?')
            ->execute(array($name === '' ? null : self::strField($name, 190), $deviceId));
    }

    public function createDevice(string $id, string $siteId, string $pub32, string $chain, string $typ, int $now): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO fm_device (id,site_id,pub,chain,state,seq,typ,created_at) '
            . 'VALUES (?,?,?,?,\'active\',0,?,?)'
        );
        $st->bindValue(1, $id);
        $st->bindValue(2, $siteId);
        $st->bindValue(3, $pub32, PDO::PARAM_LOB);
        $st->bindValue(4, $chain);
        $st->bindValue(5, $typ === 'esp32' ? 'esp32' : 'loxberry');
        $st->bindValue(6, $now, PDO::PARAM_INT);
        $st->execute();
    }

    public function rebindDevice(string $id, string $pub32, string $chain): void
    {
        $st = $this->pdo->prepare(
            'UPDATE fm_device SET pub = ?, chain = ?, state = \'active\', seq = 0, last_seen = NULL, liste_at = NULL WHERE id = ?'
        );
        $st->bindValue(1, $pub32, PDO::PARAM_LOB);
        $st->bindValue(2, $chain);
        $st->bindValue(3, $id);
        $st->execute();
    }

    public function touchDevice(string $id, int $now, int $seq): void
    {

        $this->pdo->prepare('UPDATE fm_device d LEFT JOIN fm_site s ON s.id = d.site_id '
            . 'SET d.last_seen = ?, d.seq = ?, s.last_seen = ? WHERE d.id = ?')
            ->execute(array($now, $seq, $now, $id));
    }

    public function deleteDevice(string $deviceId): string
    {
        $d = $this->deviceById($deviceId);
        if (count($d) === 0) {
            return 'unbekannt';
        }
        $siteId = (string)$d['site_id'];
        if (count($this->geraete($siteId)) <= 1) {
            return 'letztes_geraet';
        }
        require_once __DIR__ . '/Nummern.php';
        $g = null;
        try {
            $g = Nummern::geraetMsno($this->pdo, $deviceId);
        } catch (\RuntimeException $e) {
            $g = null;
        }
        if ($g !== null) {

            $this->deleteMiniserver($siteId, $g);
            require_once __DIR__ . '/BackupStore.php';
            BackupStore::miniserverAblageEntfernen($siteId, $g);
            foreach (array('fm_alarm_zustand', 'fm_alarm_empfaenger') as $abh) {
                $this->pdo->prepare('DELETE a FROM ' . $abh . ' a JOIN fm_alarm_regel r ON r.id = a.regel_id WHERE r.site_id = ? AND r.msno = ?')
                    ->execute(array($siteId, $g));
            }
            $this->pdo->prepare('DELETE FROM fm_alarm_regel WHERE site_id = ? AND msno = ?')->execute(array($siteId, $g));

            $this->pdo->prepare('DELETE FROM fm_vault_entry WHERE site_id = ? AND entry_key = ?')
                ->execute(array($siteId, $g === 0 ? 'tunnel' : 'tunnel' . $g));
        }
        $this->pdo->prepare('DELETE FROM fm_job WHERE device_id = ?')->execute(array($deviceId));
        $this->pdo->prepare('DELETE FROM fm_nonce WHERE site_id = ?')->execute(array($deviceId));
        Nummern::geraetEntfernen($this->pdo, $deviceId);
        $this->pdo->prepare('DELETE FROM fm_device WHERE id = ?')->execute(array($deviceId));
        return '';
    }

    public function geraeteVieler(array $siteIds): array
    {
        $aus = array();
        foreach ($siteIds as $id) {
            $aus[(string)$id] = array();
        }
        if (count($aus) === 0) {
            return $aus;
        }
        $st = $this->pdo->prepare('SELECT * FROM fm_device WHERE site_id IN (' . implode(',', array_fill(0, count($aus), '?'))
            . ') ORDER BY created_at ASC, id ASC');
        $st->execute(array_keys($aus));
        foreach ($st->fetchAll() as $r) {
            $aus[(string)$r['site_id']][] = self::geraetName($r);
        }
        return $aus;
    }

    public function geraete(string $siteId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_device WHERE site_id = ? ORDER BY created_at ASC, id ASC');
        $st->execute(array($siteId));
        return array_map(array(self::class, 'geraetName'), $st->fetchAll());
    }

    public function primaerGeraet(string $siteId): ?array
    {
        $alle = $this->geraete($siteId);
        return count($alle) > 0 ? $alle[0] : null;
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
        $this->pdo->prepare('UPDATE fm_site SET state = \'active\', last_seen = NULL WHERE id = ?')
            ->execute(array($id));

        $primaer = $this->primaerGeraet($id);
        if ($primaer !== null) {
            $this->rebindDevice((string)$primaer['id'], $pub32, $chain);
        } else {
            $row = $this->siteById($id);
            $this->createDevice($id, $id, $pub32, $chain, 'loxberry', isset($row['created_at']) ? (int)$row['created_at'] : time());
            require_once __DIR__ . '/Nummern.php';
            Nummern::geraetAnlegen($this->pdo, $id, $id);
        }
    }

    public function siteState(string $id): string
    {
        $st = $this->pdo->prepare('SELECT state FROM fm_site WHERE id = ?');
        $st->execute(array($id));
        $v = $st->fetchColumn();
        return $v === false ? '' : (string)$v;
    }

    public function siteById(string $id, ?string $deviceId = null): array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_site WHERE id = ?');
        $st->execute(array($id));
        $row = $st->fetch();
        if (!$row) {
            return array();
        }
        $g = null;
        if ($deviceId !== null) {
            $d = $this->deviceById($deviceId);
            $g = (count($d) > 0 && (string)$d['site_id'] === $id) ? $d : null;
        }
        if ($g === null) {
            $g = $this->primaerGeraet($id);
        }
        return self::siteMitGeraet($row, $g);
    }

    public static function siteMitGeraet(array $row, ?array $g): array
    {
        $alt = array(
            'loxberry_name' => 'name', 'loxberry_version' => 'version', 'loxberry_id' => 'serial',
            'agent_typ' => 'typ', 'agent_chip' => 'chip', 'agent_version' => 'agent_version',
            'update_verfuegbar' => 'update_verfuegbar', 'update_stufe' => 'update_stufe',
        );
        foreach ($alt as $feld => $spalte) {
            $row[$feld] = $g !== null ? $g[$spalte] : null;
        }
        if ($row['agent_typ'] === null) {
            $row['agent_typ'] = 'loxberry';
        }
        return $row;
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
            'fm_challenge', 'fm_backup_upload', 'fm_backup',
            'fm_ms_projekt_upload', 'fm_ms_projekt',

            'fm_ms_projekt_custom_upload', 'fm_ms_projekt_custom',

            'fm_puser_site_rolle',

            'fm_vault_entry', 'fm_vault',

            'fm_chart_data', 'fm_chart_block', 'fm_chart_sel', 'fm_chart_katalog',
            'fm_chart_katalog_stand', 'fm_chart_wert', 'fm_chart_anforderung',

            'fm_chart_site_order',

            'fm_element_pruefung',

            'fm_chart_freigabe',

            'fm_dashboard_kachel', 'fm_dashboard',

            'fm_schema_element', 'fm_schema',

            'fm_alarm_regel',

            'fm_rpc', 'fm_rpc_sitzung',
        ) as $tabelle) {
            if ($tabelle === 'fm_alarm_regel') {
                foreach (array('fm_alarm_zustand', 'fm_alarm_empfaenger') as $abh) {
                    $this->pdo->prepare('DELETE a FROM ' . $abh . ' a JOIN fm_alarm_regel r ON r.id = a.regel_id WHERE r.site_id = ?')
                        ->execute(array($id));
                }
            }
            $this->pdo->prepare('DELETE FROM ' . $tabelle . ' WHERE site_id = ?')->execute(array($id));
        }

        $this->pdo->prepare('DELETE n FROM fm_nonce n JOIN fm_device d ON d.id = n.site_id WHERE d.site_id = ?')
            ->execute(array($id));
        $this->pdo->prepare('DELETE l FROM fm_lokal l JOIN fm_device d ON d.id = l.device_id WHERE d.site_id = ?')
            ->execute(array($id));
        $this->pdo->prepare('DELETE FROM fm_nummer WHERE site_id = ?')->execute(array($id));
        $this->pdo->prepare('DELETE FROM fm_device WHERE site_id = ?')->execute(array($id));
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

    public function updateLoxberryName(string $deviceId, string $name): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET name = ? WHERE id = ?');
        $st->execute(array(self::strField($name, 190), $deviceId));
    }

    public function updateLoxberryVersion(string $deviceId, string $version): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET version = ? WHERE id = ?');
        $st->execute(array(self::strField($version, 190), $deviceId));
    }

    public function updateLoxberryId(string $deviceId, string $lbId): void
    {
        $lbId = self::strField($lbId, 190);

        $vorher = $this->deviceById($deviceId);
        if (!isset($vorher['typ']) || $vorher['typ'] !== 'esp32') {
            $lbId = mb_substr($lbId, 0, self::LOXBERRY_ID_LAENGE);
        }
        $st = $this->pdo->prepare('UPDATE fm_device SET serial = ? WHERE id = ?');
        $st->execute(array($lbId, $deviceId));

        $st = $this->pdo->prepare('SELECT COUNT(*) FROM fm_device WHERE serial = ? AND id <> ?');
        $st->execute(array($lbId, $deviceId));
        if ((int)$st->fetchColumn() > 0) {
            require_once __DIR__ . '/Events.php';
            $eigen = $this->deviceById($deviceId);
            if (count($eigen) > 0) {
                Events::note($this->pdo, (string)$eigen['site_id'], 'warn', 'geraet_doppelt',
                    'Zwei Gateways melden dieselbe Kennung (' . $lbId . ') - vermutlich ein kopiertes Speicherabbild.',
                    time(), 0, 'geraet_doppelt', array((string)$lbId));
            }
        }
    }

    public static function nutzerId(array $wer): ?int
    {
        return isset($wer['id']) && is_numeric($wer['id']) && (int)$wer['id'] > 0 ? (int)$wer['id'] : null;
    }

    public function addJob(string $siteId, string $type, array $payload, string $idem, int $now, ?int $von = null, ?string $deviceId = null): void
    {
        if ($deviceId === null) {
            require_once __DIR__ . '/Nummern.php';
            $msno = (isset($payload['msno']) && is_int($payload['msno'])) ? $payload['msno'] : null;
            if ($msno !== null && Nummern::istGeraet($this->pdo, $siteId, $msno)) {
                $deviceId = Nummern::geraetZuMsno($this->pdo, $siteId, $msno);
            } elseif ($msno !== null && Nummern::bekannt($this->pdo, $siteId, $msno)) {
                $deviceId = Nummern::besitzer($this->pdo, $siteId, $msno);
            } else {

                $p = $this->primaerGeraet($siteId);
                $deviceId = $p !== null ? (string)$p['id'] : null;
            }
        }
        $st = $this->pdo->prepare(
            'INSERT IGNORE INTO fm_job (site_id,device_id,type,payload,state,idem,created_at,created_by) '
            . 'VALUES (?,?,?,?,\'queued\',?,?,?)'
        );
        $st->execute(array($siteId, $deviceId, $type, json_encode($payload), $idem, $now, $von !== null && $von > 0 ? $von : null));
    }

    public function herrenloseJobsUebernehmen(string $deviceId, ?string $siteId = null): int
    {

        if ($siteId === null) {
            $d = $this->deviceById($deviceId);
            if (count($d) === 0) {
                return 0;
            }
            $siteId = (string)$d['site_id'];
        }
        $st = $this->pdo->prepare('SELECT id, payload FROM fm_job WHERE site_id = ? AND device_id IS NULL AND state = \'queued\'');
        $st->execute(array($siteId));
        $zeilen = $st->fetchAll();
        if (count($zeilen) === 0) {
            return 0;
        }
        require_once __DIR__ . '/Nummern.php';
        $up = $this->pdo->prepare('UPDATE fm_job SET device_id = ? WHERE id = ? AND device_id IS NULL');
        $n = 0;
        foreach ($zeilen as $z) {
            $p = json_decode((string)$z['payload'], true);
            if (!is_array($p) || !isset($p['msno']) || !is_int($p['msno'])) {
                continue;
            }
            if (Nummern::besitzer($this->pdo, $siteId, $p['msno']) === $deviceId) {
                $up->execute(array($deviceId, (int)$z['id']));
                $n += $up->rowCount();
            }
        }
        return $n;
    }

    public function jobsVerwerfen(array $jobIds, string $grund, int $now): void
    {
        if (count($jobIds) === 0) {
            return;
        }
        $in = implode(',', array_fill(0, count($jobIds), '?'));
        $this->pdo->prepare('UPDATE fm_job SET state = \'failed\', acked_at = ?, result = ? WHERE id IN (' . $in . ')')
            ->execute(array_merge(array($now, mb_substr($grund, 0, 4000)), array_map('intval', $jobIds)));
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

    public function queuedJobs(string $deviceId, int $limit): array
    {
        $fail = $this->pdo->prepare(
            'UPDATE fm_job SET state = \'failed\', '
            . 'result = \'nicht quittiert nach 3 Auslieferungsversuchen\' '
            . 'WHERE device_id = ? AND state = \'delivered\' AND attempts >= 3'
        );
        $fail->execute(array($deviceId));

        $st = $this->pdo->prepare(
            'SELECT id,type,payload FROM fm_job '
            . 'WHERE device_id = ? AND state IN (\'queued\',\'delivered\') AND attempts < 3 '
            . 'ORDER BY id ASC LIMIT ' . (int)$limit
        );
        $st->execute(array($deviceId));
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

    public function ackJobs(string $deviceId, array $acks, int $now): int
    {
        $n = 0;

        $st = $this->pdo->prepare(
            'UPDATE fm_job SET state = ?, acked_at = ?, result = ?, result_code = ?, result_args = ? WHERE id = ? AND device_id = ?'
        );
        require_once __DIR__ . '/Meldungstext.php';
        foreach ($acks as $a) {
            if (!is_array($a) || !isset($a['job'])) {
                continue;
            }
            $state  = (isset($a['status']) && $a['status'] === 'ok') ? 'done' : 'failed';
            $result = isset($a['result']) ? mb_substr((string)$a['result'], 0, 4000) : null;

            $code = isset($a['code']) ? Meldungstext::code($a['code']) : null;
            $args = ($code !== null && isset($a['args'])) ? Meldungstext::args($a['args']) : null;
            $st->execute(array($state, $now, $result, $code, $args, (int)$a['job'], $deviceId));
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

    public function configs(array $siteIds): array
    {
        $aus = array();
        foreach ($siteIds as $id) {
            $aus[(string)$id] = array();
        }
        if (count($aus) === 0) {
            return $aus;
        }
        $st = $this->pdo->prepare('SELECT site_id, json FROM fm_site_config WHERE site_id IN ('
            . implode(',', array_fill(0, count($aus), '?')) . ')');
        $st->execute(array_keys($aus));
        foreach ($st->fetchAll() as $row) {
            $c = json_decode((string)$row['json'], true);
            $aus[(string)$row['site_id']] = is_array($c) ? $c : array();
        }
        return $aus;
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

        $lat = self::coordField($info['latitude'] ?? null, -90, 90);
        $lon = self::coordField($info['longitude'] ?? null, -180, 180);
        if ($lat === null || $lon === null || ($lat == 0.0 && $lon == 0.0)) {
            $lat = null;
            $lon = null;
        }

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
            $lat,
            $lon,
            (int)$controls,
            !empty($info['reachable']) ? 1 : 0,
            $now,
            $devicetree,
            $devicetreeAt,
        ));

        return $st->rowCount() === 1;
    }

    public function miniservers(string $siteId, bool $mitBaum = false): array
    {
        $spalten = $mitBaum ? '*' : self::SPALTEN_OHNE_BAUM;
        $st = $this->pdo->prepare(
            'SELECT ' . $spalten . ', name AS name_sync, COALESCE(NULLIF(display_name, \'\'), name) AS name '
            . 'FROM fm_miniserver WHERE site_id = ? ORDER BY msno ASC'
        );
        $st->execute(array($siteId));
        return $st->fetchAll();
    }

    const SPALTEN_OHNE_BAUM = 'site_id, msno, display_name, serial, mstype, firmware, project, location, latitude, longitude, '
        . 'controls, reachable, last_seen';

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
            'fm_chart_data', 'fm_chart_block', 'fm_chart_sel', 'fm_chart_katalog',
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

        $this->pdo->prepare('DELETE FROM fm_nummer WHERE site_id = ? AND msno = ? AND art = \'ms\'')
            ->execute(array($siteId, $msno));
        $this->pdo->prepare('DELETE l FROM fm_lokal l JOIN fm_device d ON d.id = l.device_id WHERE d.site_id = ? AND l.msno = ?')
            ->execute(array($siteId, $msno));
        $this->metaSchluesselLoeschen($this->metaSchluesselJeMs($siteId, $msno));
    }
}
