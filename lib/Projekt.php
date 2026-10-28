<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/ProjektAblage.php';

final class Projekt
{
    const CHUNK           = 1048576;
    const MAX_SIZE        = 67108864;
    const STALE           = 86400;
    const MAX_LOXAPP3_SIZE = 4194304;

    private static function feld(array $in, string $k, string $muster): string
    {
        if (!isset($in[$k]) || !is_string($in[$k])) {
            return '';
        }
        return preg_match($muster, $in[$k]) === 1 ? $in[$k] : '';
    }

    private static function freitext(array $in, string $k, int $maxLen): ?string
    {
        if (!isset($in[$k]) || !is_string($in[$k]) || $in[$k] === '') {
            return null;
        }
        $ohneSteuerzeichen = preg_replace('/[\x00-\x1F\x7F]/u', '', $in[$k]);
        $wert = trim((string)$ohneSteuerzeichen);
        if ($wert === '') {
            return null;
        }
        return mb_substr($wert, 0, $maxLen, 'UTF-8');
    }

    private static function loxapp3Speichern(BackupStore $bs, string $siteId, int $msno, array $in): void
    {
        if (!isset($in['loxapp3']) || !is_string($in['loxapp3']) || $in['loxapp3'] === '') {
            return;
        }
        $roh = base64_decode($in['loxapp3'], true);
        if ($roh === false || strlen($roh) < 1 || strlen($roh) > self::MAX_LOXAPP3_SIZE) {
            return;
        }
        $ziel = $bs->path($bs->pfadProjektJson($siteId, $msno));
        if ($ziel === '') {
            return;
        }
        @mkdir(dirname($ziel), 0750, true);
        Datei::atomar($ziel, $roh);
    }

    public static function init(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now, array $config = array(), array $cfgFallback = array()): array
    {
        $g = Backup::guard($pdo);
        if (!$g['ok']) {
            return array('status' => 409, 'data' => array(
                'error' => 'guard_unconfirmed',
                'message' => 'Der Schutz der Ablage ist nicht bestaetigt.',
            ));
        }

        $quelle_ts = self::feld($in, 'quelle_ts', '/\A[\x20-\x7E]{1,64}\z/');
        $sha  = self::feld($in, 'sha256', '/\A[a-f0-9]{64}\z/');
        $msno = isset($in['msno']) && is_numeric($in['msno']) ? (int)$in['msno'] : -1;
        $size = isset($in['size']) && is_numeric($in['size']) ? (int)$in['size'] : -1;

        $configVersion = self::freitext($in, 'config_version', 32);
        $creator       = self::freitext($in, 'creator', 190);
        $cust          = self::freitext($in, 'cust', 190);

        $configTs = isset($in['config_ts']) && is_numeric($in['config_ts']) && (int)$in['config_ts'] > 0
            ? (int)$in['config_ts'] : null;

        if ($quelle_ts === '' || $sha === '' || $msno < 0 || $msno > 4294967295
            || $size < 1 || $size > self::MAX_SIZE) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        self::loxapp3Speichern($bs, $siteId, $msno, $in);

        $st = $pdo->prepare('SELECT sha256, dateiname, abgelegt, neu_noetig FROM fm_ms_projekt WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $bekannteZeile = $st->fetch(PDO::FETCH_ASSOC);
        if ($bekannteZeile !== false && (string)$bekannteZeile['sha256'] === $sha && (int)$bekannteZeile['neu_noetig'] === 0) {

            if ((int)$bekannteZeile['abgelegt'] === 0) {
                return array('status' => 200, 'data' => array(
                    'upload' => '', 'next' => 0, 'known' => 1));
            }

            $bekannterName = isset($bekannteZeile['dateiname']) && $bekannteZeile['dateiname'] !== null && $bekannteZeile['dateiname'] !== ''
                ? (string)$bekannteZeile['dateiname'] : $bs->pfadProjekt($siteId, $msno);
            $vorhandenerPfad = $bs->path($bekannterName);
            if ($vorhandenerPfad !== '' && is_file($vorhandenerPfad)) {
                return array('status' => 200, 'data' => array(
                    'upload' => '', 'next' => 0, 'known' => 1));
            }

        }

        $st = $pdo->prepare(
            'SELECT id, received, chunks, schluessel, tmp_name FROM fm_ms_projekt_upload '
            . 'WHERE site_id = ? AND msno = ? AND quelle_ts = ?');
        $st->execute(array($siteId, $msno, $quelle_ts));
        $l = $st->fetch(PDO::FETCH_ASSOC);
        if ($l && ProjektAblage::schluessel($l['schluessel']) === null) {

            $bs->remove((string)$l['tmp_name']);
            $pdo->prepare('DELETE FROM fm_ms_projekt_upload WHERE id = ?')->execute(array($l['id']));
            $l = false;
        }
        if ($l) {
            $pdo->prepare('UPDATE fm_ms_projekt_upload SET updated_at = ? WHERE id = ?')
                ->execute(array($now, $l['id']));
            return array('status' => 200, 'data' => array(
                'upload' => (string)$l['id'],
                'next'   => (int)$l['received'],
                'known'  => 0));
        }

        if (!Storage::hatPlatz($bs, $siteId, $size, $config, $cfgFallback)) {
            Storage::meldeAbgelehnt($pdo, $siteId, 'Programmsicherung abgelehnt', $now);
            return array('status' => 507, 'data' => array(
                'error' => 'quota_exceeded', 'message' => 'Speicherlimit erreicht.'));
        }

        self::sweep($pdo, $bs, $now);

        $id  = bin2hex(random_bytes(16));
        $tmp = 'up-projekt-' . $id . '.part';
        @file_put_contents($bs->path($tmp), '');

        $chunks = (int)ceil($size / self::CHUNK);
        $st = $pdo->prepare(
            'INSERT INTO fm_ms_projekt_upload '
            . '(id,site_id,msno,quelle_ts,sha256,size,config_version,creator,cust,config_ts,chunks,received,tmp_name,schluessel,created_at,updated_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?)');
        $st->execute(array($id, $siteId, $msno, $quelle_ts, $sha, $size,
                           $configVersion, $creator, $cust, $configTs, $chunks, $tmp,
                           B64::encode(Chiffrat::neuerSchluessel()), $now, $now));

        return array('status' => 200, 'data' => array(
            'upload' => $id, 'next' => 0, 'chunk' => self::CHUNK, 'known' => 0));
    }

    public static function chunk(PDO $pdo, BackupStore $bs, string $siteId, array $in): array
    {
        return self::stueck($pdo, $bs, $siteId, $in, 'fm_ms_projekt_upload');
    }

    public static function stueck(PDO $pdo, BackupStore $bs, string $siteId, array $in, string $tabelle): array
    {
        $id = self::feld($in, 'upload', '/\A[a-f0-9]{32}\z/');
        $n  = isset($in['n']) && is_numeric($in['n']) ? (int)$in['n'] : -1;
        if ($id === '' || $n < 0) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $st = $pdo->prepare('SELECT * FROM ' . $tabelle . ' WHERE id = ? AND site_id = ?');
        $st->execute(array($id, $siteId));
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            return array('status' => 404, 'data' => array(
                'error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        $received = (int)$u['received'];
        if ($n !== $received) {
            return array('status' => 409, 'data' => array(
                'error' => 'out_of_order', 'next' => $received));
        }

        $roh = isset($in['data']) && is_string($in['data'])
             ? base64_decode($in['data'], true) : false;
        if ($roh === false) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_data', 'message' => 'Nutzdaten nicht lesbar.'));
        }
        if (strlen($roh) > self::CHUNK) {
            return array('status' => 413, 'data' => array(
                'error' => 'too_large', 'message' => 'Stueck zu gross.'));
        }
        if ($roh === '') {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_data', 'message' => 'Nutzdaten nicht lesbar.'));
        }
        $k = ProjektAblage::schluessel($u['schluessel'] ?? null);
        if ($k === null) {

            $bs->remove((string)$u['tmp_name']);
            $pdo->prepare('DELETE FROM ' . $tabelle . ' WHERE id = ?')->execute(array($id));
            return array('status' => 404, 'data' => array(
                'error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        $p = $bs->path((string)$u['tmp_name']);
        if ($p === '') {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }
        $r = self::segmentAnhaengen($p, $k, $received, (int)$u['size'], $roh);
        if ($r !== null) {
            return $r;
        }

        $pdo->prepare('UPDATE ' . $tabelle . ' SET received = received + 1, updated_at = ? WHERE id = ?')
            ->execute(array(time(), $id));

        return array('status' => 200, 'data' => array('next' => $received + 1));
    }

    public static function segmentAnhaengen(string $p, string $k, int $nr, int $size, string $roh): ?array
    {
        clearstatcache(true, $p);
        $vorher = (int)@filesize($p);
        $bisher = Chiffrat::klartextBisher($vorher, $nr);
        if ($bisher < 0 || $bisher + strlen($roh) > $size) {
            return array('status' => 413, 'data' => array(
                'error' => 'too_large', 'message' => 'Mehr Bytes als angekuendigt.'));
        }
        if ($vorher === 0) {
            $kopf = Chiffrat::kopf(self::CHUNK);
            $neu = $kopf;
        } else {
            $kopf = (string)@file_get_contents($p, false, null, 0, Chiffrat::KOPF);
            $neu = '';
        }
        if (strlen($kopf) !== Chiffrat::KOPF) {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }
        $neu .= Chiffrat::segment($k, $kopf, $nr, $bisher + strlen($roh) === $size, $roh);
        $fh = @fopen($p, 'ab');
        if ($fh === false) {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht beschreibbar.'));
        }
        $ok = fwrite($fh, $neu) === strlen($neu);
        fclose($fh);
        if (!$ok) {

            $fh = @fopen($p, 'r+b');
            if ($fh !== false) {
                ftruncate($fh, $vorher);
                fclose($fh);
            }
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht beschreibbar.'));
        }
        return null;
    }

    public static function complete(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now, array $config = array(), array $cfgFallback = array()): array
    {
        $id = self::feld($in, 'upload', '/\A[a-f0-9]{32}\z/');
        if ($id === '') {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $st = $pdo->prepare('SELECT * FROM fm_ms_projekt_upload WHERE id = ? AND site_id = ?');
        $st->execute(array($id, $siteId));
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            return array('status' => 404, 'data' => array(
                'error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        $p = $bs->path((string)$u['tmp_name']);
        if ($p !== '') {
            clearstatcache(true, $p);
        }
        $k = ProjektAblage::schluessel($u['schluessel'] ?? null);
        $ist = $p === '' ? -1 : Chiffrat::klartextBisher((int)@filesize($p), (int)$u['received']);

        if ($k === null || $ist !== (int)$u['size'] || Chiffrat::sha256($p, $k) !== (string)$u['sha256']) {
            @unlink($p);
            $pdo->prepare('DELETE FROM fm_ms_projekt_upload WHERE id = ?')->execute(array($id));
            return array('status' => 422, 'data' => array(
                'error' => 'checksum', 'message' => 'Pruefsumme oder Groesse stimmt nicht.'));
        }

        $stAlt = $pdo->prepare('SELECT dateiname FROM fm_ms_projekt WHERE site_id = ? AND msno = ?');
        $stAlt->execute(array($siteId, (int)$u['msno']));
        $alteZeile = $stAlt->fetch(PDO::FETCH_ASSOC);
        $alterName = null;
        if ($alteZeile !== false) {
            $alterName = isset($alteZeile['dateiname']) && $alteZeile['dateiname'] !== null && $alteZeile['dateiname'] !== ''
                ? (string)$alteZeile['dateiname'] : $bs->pfadProjekt($siteId, (int)$u['msno']);
        }

        $name = $bs->neuerProjektName($siteId, (int)$u['msno']);
        $ziel = $bs->path($name);
        if ($ziel === '') {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }
        if (!@rename($p, $ziel)) {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }

        $programm_ts = isset($u['config_ts']) && $u['config_ts'] !== null ? (int)$u['config_ts'] : 0;
        if ($programm_ts <= 0) {
            $programm_ts = strtotime((string)$u['quelle_ts']);
            if ($programm_ts === false || $programm_ts <= 0) {
                $programm_ts = $now;
            }
        }

        $siegel = ProjektAblage::versiegeln($pdo, $siteId, $k);
        $st = $pdo->prepare(
            'INSERT INTO fm_ms_projekt (site_id,msno,quelle_ts,sha256,dateiname,size,config_version,creator,cust,aktualisiert_at,'
            . 'schluessel_offen,schluessel_tresor,key_version,auswertung,auswertung_seit,auswertung_fehler,neu_noetig,abgelegt) '
            . "VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'offen',?,NULL,0,1) "
            . 'ON DUPLICATE KEY UPDATE quelle_ts=VALUES(quelle_ts), sha256=VALUES(sha256), '
            . 'dateiname=VALUES(dateiname), size=VALUES(size), config_version=VALUES(config_version), '
            . 'creator=VALUES(creator), cust=VALUES(cust), aktualisiert_at=VALUES(aktualisiert_at), '
            . 'schluessel_offen=VALUES(schluessel_offen), schluessel_tresor=VALUES(schluessel_tresor), '
            . 'key_version=VALUES(key_version), auswertung=VALUES(auswertung), auswertung_seit=VALUES(auswertung_seit), '
            . 'auswertung_fehler=NULL, neu_noetig=0, abgelegt=1');
        $st->execute(array($siteId, (int)$u['msno'], (string)$u['quelle_ts'],
                           (string)$u['sha256'], $name, (int)$u['size'],
                           $u['config_version'] ?? null, $u['creator'] ?? null, $u['cust'] ?? null,
                           $programm_ts, B64::encode($k),
                           $siegel !== null ? $siegel[0] : null, $siegel !== null ? $siegel[1] : null, $now));

        if ($alterName !== null && $alterName !== $name) {
            $bs->remove($alterName);
        }

        $pdo->prepare('DELETE FROM fm_ms_projekt_upload WHERE id = ?')->execute(array($id));

        Storage::pruefeSchwellen($pdo, $bs, $siteId, $config, $cfgFallback, $now);

        return array('status' => 200, 'data' => array('ok' => 1, 'name' => $name));
    }

    public static function sweep(PDO $pdo, BackupStore $bs, int $now): int
    {
        $st = $pdo->prepare('SELECT id, tmp_name FROM fm_ms_projekt_upload WHERE updated_at < ? LIMIT 50');
        $st->execute(array($now - self::STALE));
        $alt = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($alt as $a) {
            $bs->remove((string)$a['tmp_name']);
            $pdo->prepare('DELETE FROM fm_ms_projekt_upload WHERE id = ?')->execute(array($a['id']));
        }

        ProjektAblage::aufraeumen($pdo, $bs, $now);
        return count($alt);
    }
}
