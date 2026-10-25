<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Projekt.php';
require_once __DIR__ . '/ProjektAblage.php';

final class ProjektCustom
{
    const CHUNK    = 1048576;
    const MAX_SIZE = 67108864;
    const STALE    = 86400;

    private static function feld(array $in, string $k, string $muster): string
    {
        if (!isset($in[$k]) || !is_string($in[$k])) {
            return '';
        }
        return preg_match($muster, $in[$k]) === 1 ? $in[$k] : '';
    }

    private static function anzeigename(array $in): string
    {
        if (!isset($in['anzeigename']) || !is_string($in['anzeigename']) || $in['anzeigename'] === '') {
            return '';
        }
        $ohneSteuerzeichen = preg_replace('/[\x00-\x1F\x7F]/u', '', $in['anzeigename']);
        $wert = trim((string)$ohneSteuerzeichen);
        return mb_substr($wert, 0, 190, 'UTF-8');
    }

    public static function init(
        PDO $pdo, BackupStore $bs, string $siteId, int $msno, array $wer, array $in, int $now,
        array $config = array(), array $cfgFallback = array()
    ): array {
        $g = Backup::guard($pdo);
        if (!$g['ok']) {
            return array('status' => 409, 'data' => array(
                'error' => 'guard_unconfirmed', 'message' => 'Der Schutz der Ablage ist nicht bestaetigt.'));
        }
        if (!ProjektAblage::tresorAktiv($pdo, $siteId)) {
            return array('status' => 409, 'data' => array(
                'error' => 'kein_tresor', 'message' => 'Ohne Passwort-Tresor werden keine Projektdateien gespeichert.'));
        }

        $anzeigename = self::anzeigename($in);
        $sha  = self::feld($in, 'sha256', '/\A[a-f0-9]{64}\z/');
        $size = isset($in['size']) && is_numeric($in['size']) ? (int)$in['size'] : -1;
        $checkinFuer = self::feld($in, 'checkin_fuer', '/\A[a-f0-9]{32}\z/');

        if ($anzeigename === '' || $sha === '' || $size < 1 || $size > self::MAX_SIZE) {
            return array('status' => 400, 'data' => array('error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }
        if (!LoxoneDatei::endungErlaubt($anzeigename)) {
            return array('status' => 400, 'data' => array(
                'error' => 'endung_ungueltig', 'message' => 'Nur .loxone/.LoxPlan/.LxPlan sind erlaubt.'));
        }

        if ($checkinFuer !== '') {
            $st = $pdo->prepare('SELECT ausgecheckt_von FROM fm_ms_projekt_custom WHERE id = ? AND site_id = ? AND msno = ?');
            $st->execute(array($checkinFuer, $siteId, $msno));
            $bestehend = $st->fetch(PDO::FETCH_ASSOC);
            $eigeneId = isset($wer['id']) && is_numeric($wer['id']) ? (int)$wer['id'] : -1;
            if ($bestehend === false || (int)$bestehend['ausgecheckt_von'] !== $eigeneId) {
                return array('status' => 403, 'data' => array(
                    'error' => 'gesperrt', 'message' => 'Diese Datei ist nicht von dir ausgecheckt.'));
            }
        }

        if (!Storage::hatPlatz($bs, $siteId, $size, $config, $cfgFallback)) {
            Storage::meldeAbgelehnt($pdo, $siteId, 'Eigene Projektdatei abgelehnt', $now);
            return array('status' => 507, 'data' => array('error' => 'quota_exceeded', 'message' => 'Speicherlimit erreicht.'));
        }

        self::sweep($pdo, $bs, $now);

        $id  = bin2hex(random_bytes(16));
        $tmp = 'up-projektcustom-' . $id . '.part';
        @file_put_contents($bs->path($tmp), '');

        $chunks = (int)ceil($size / self::CHUNK);
        $email = isset($wer['email']) ? (string)$wer['email'] : '';
        $userId = isset($wer['id']) && is_numeric($wer['id']) ? (int)$wer['id'] : 0;
        $st = $pdo->prepare(
            'INSERT INTO fm_ms_projekt_custom_upload '
            . '(id,site_id,msno,anzeigename,size,sha256,chunks,received,tmp_name,checkin_fuer,'
            . 'hochgeladen_von,hochgeladen_email,schluessel,created_at,updated_at) '
            . 'VALUES (?,?,?,?,?,?,?,0,?,?,?,?,?,?,?)');
        $st->execute(array($id, $siteId, $msno, $anzeigename, $size, $sha, $chunks, $tmp,
            $checkinFuer !== '' ? $checkinFuer : null, $userId, $email,
            B64::encode(Chiffrat::neuerSchluessel()), $now, $now));

        return array('status' => 200, 'data' => array('upload' => $id, 'next' => 0, 'chunk' => self::CHUNK));
    }

    public static function chunk(PDO $pdo, BackupStore $bs, string $siteId, array $in): array
    {
        $id = self::feld($in, 'upload', '/\A[a-f0-9]{32}\z/');
        $n  = isset($in['n']) && is_numeric($in['n']) ? (int)$in['n'] : -1;
        if ($id === '' || $n < 0) {
            return array('status' => 400, 'data' => array('error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $st = $pdo->prepare('SELECT * FROM fm_ms_projekt_custom_upload WHERE id = ? AND site_id = ?');
        $st->execute(array($id, $siteId));
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            return array('status' => 404, 'data' => array('error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        $received = (int)$u['received'];
        if ($n !== $received) {
            return array('status' => 409, 'data' => array('error' => 'out_of_order', 'next' => $received));
        }

        $roh = isset($in['data']) && is_string($in['data']) ? base64_decode($in['data'], true) : false;
        if ($roh === false) {
            return array('status' => 400, 'data' => array('error' => 'bad_data', 'message' => 'Nutzdaten nicht lesbar.'));
        }
        if (strlen($roh) > self::CHUNK) {
            return array('status' => 413, 'data' => array('error' => 'too_large', 'message' => 'Stueck zu gross.'));
        }
        if ($roh === '') {
            return array('status' => 400, 'data' => array('error' => 'bad_data', 'message' => 'Nutzdaten nicht lesbar.'));
        }
        $k = ProjektAblage::schluessel($u['schluessel'] ?? null);
        if ($k === null) {
            $bs->remove((string)$u['tmp_name']);
            $pdo->prepare('DELETE FROM fm_ms_projekt_custom_upload WHERE id = ?')->execute(array($id));
            return array('status' => 404, 'data' => array('error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        $p = $bs->path((string)$u['tmp_name']);
        if ($p === '') {
            return array('status' => 500, 'data' => array('error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }
        $r = Projekt::segmentAnhaengen($p, $k, $received, (int)$u['size'], $roh);
        if ($r !== null) {
            return $r;
        }

        $pdo->prepare('UPDATE fm_ms_projekt_custom_upload SET received = received + 1, updated_at = ? WHERE id = ?')
            ->execute(array(time(), $id));

        return array('status' => 200, 'data' => array('next' => $received + 1));
    }

    public static function complete(PDO $pdo, BackupStore $bs, string $siteId, array $wer, array $in, int $now): array
    {
        $id = self::feld($in, 'upload', '/\A[a-f0-9]{32}\z/');
        if ($id === '') {
            return array('status' => 400, 'data' => array('error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $st = $pdo->prepare('SELECT * FROM fm_ms_projekt_custom_upload WHERE id = ? AND site_id = ?');
        $st->execute(array($id, $siteId));
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            return array('status' => 404, 'data' => array('error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        $p = $bs->path((string)$u['tmp_name']);
        if ($p !== '') {
            clearstatcache(true, $p);
        }
        $k = ProjektAblage::schluessel($u['schluessel'] ?? null);
        $ist = $p === '' ? -1 : Chiffrat::klartextBisher((int)@filesize($p), (int)$u['received']);

        if ($k === null || $ist !== (int)$u['size'] || Chiffrat::sha256($p, $k) !== (string)$u['sha256']) {
            @unlink($p);
            $pdo->prepare('DELETE FROM fm_ms_projekt_custom_upload WHERE id = ?')->execute(array($id));
            return array('status' => 422, 'data' => array('error' => 'checksum', 'message' => 'Pruefsumme oder Groesse stimmt nicht.'));
        }

        $uri = ChiffratStrom::uri($p, $k);
        $meta = LoxoneDatei::metadaten($uri);
        ChiffratStrom::entfernen($uri);
        if ($meta === null) {
            @unlink($p);
            $pdo->prepare('DELETE FROM fm_ms_projekt_custom_upload WHERE id = ?')->execute(array($id));
            return array('status' => 422, 'data' => array('error' => 'kein_loxone_kopf', 'message' => 'Kein gueltiger .Loxone-Dateikopf.'));
        }

        $siegel = ProjektAblage::versiegeln($pdo, $siteId, $k);
        if ($siegel === null) {
            @unlink($p);
            $pdo->prepare('DELETE FROM fm_ms_projekt_custom_upload WHERE id = ?')->execute(array($id));
            return array('status' => 409, 'data' => array(
                'error' => 'kein_tresor', 'message' => 'Ohne Passwort-Tresor werden keine Projektdateien gespeichert.'));
        }

        $msno = (int)$u['msno'];
        $checkinFuer = isset($u['checkin_fuer']) ? (string)$u['checkin_fuer'] : '';
        $name = $bs->neuerProjektCustomName($siteId, $msno);
        $ziel = $bs->path($name);
        if ($ziel === '' || !@rename($p, $ziel)) {
            return array('status' => 500, 'data' => array('error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }

        $anzeigeZeit = ($meta['config_ts'] !== null && $meta['config_ts'] > 0) ? (int)$meta['config_ts'] : $now;

        if ($checkinFuer !== '') {
            $stAlt = $pdo->prepare('SELECT dateiname FROM fm_ms_projekt_custom WHERE id = ?');
            $stAlt->execute(array($checkinFuer));
            $alteZeile = $stAlt->fetch(PDO::FETCH_ASSOC);
            $alterName = $alteZeile !== false ? (string)$alteZeile['dateiname'] : null;

            $pdo->prepare(
                'UPDATE fm_ms_projekt_custom SET dateiname = ?, size = ?, sha256 = ?, '
                . 'config_version = ?, creator = ?, cust = ?, config_ts = ?, aktualisiert_at = ?, '
                . 'schluessel_tresor = ?, key_version = ?, '
                . 'ausgecheckt_von = NULL, ausgecheckt_email = NULL, ausgecheckt_at = NULL '
                . 'WHERE id = ?'
            )->execute(array($name, (int)$u['size'], (string)$u['sha256'],
                $meta['config_version'], $meta['creator'], $meta['cust'], $meta['config_ts'], $anzeigeZeit,
                $siegel[0], $siegel[1], $checkinFuer));

            if ($alterName !== null && $alterName !== $name) {
                $bs->remove($alterName);
            }
            $neueId = $checkinFuer;
        } else {
            $neueId = bin2hex(random_bytes(16));
            $email = isset($wer['email']) ? (string)$wer['email'] : '';
            $userId = isset($wer['id']) && is_numeric($wer['id']) ? (int)$wer['id'] : null;
            $pdo->prepare(
                'INSERT INTO fm_ms_projekt_custom '
                . '(id,site_id,msno,dateiname,anzeigename,size,sha256,config_version,creator,cust,config_ts,'
                . 'herkunft,hochgeladen_von,hochgeladen_email,hochgeladen_at,aktualisiert_at,schluessel_tresor,key_version) '
                . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,\'upload\',?,?,?,?,?,?)'
            )->execute(array($neueId, $siteId, $msno, $name, (string)$u['anzeigename'], (int)$u['size'], (string)$u['sha256'],
                $meta['config_version'], $meta['creator'], $meta['cust'], $meta['config_ts'],
                $userId, $email, $now, $anzeigeZeit, $siegel[0], $siegel[1]));
        }

        $pdo->prepare('DELETE FROM fm_ms_projekt_custom_upload WHERE id = ?')->execute(array($id));

        return array('status' => 200, 'data' => array('ok' => 1, 'id' => $neueId, 'name' => $name, 'anzeigename' => (string)$u['anzeigename']));
    }

    public static function sweep(PDO $pdo, BackupStore $bs, int $now): int
    {
        $st = $pdo->prepare('SELECT id, tmp_name FROM fm_ms_projekt_custom_upload WHERE updated_at < ? LIMIT 50');
        $st->execute(array($now - self::STALE));
        $alt = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($alt as $a) {
            $bs->remove((string)$a['tmp_name']);
            $pdo->prepare('DELETE FROM fm_ms_projekt_custom_upload WHERE id = ?')->execute(array($a['id']));
        }
        return count($alt);
    }
}
