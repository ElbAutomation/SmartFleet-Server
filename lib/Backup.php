<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/B64.php';
require_once __DIR__ . '/Chiffrat.php';
require_once __DIR__ . '/Vault.php';

final class Backup
{
    const CHUNK      = 1048576;

    const VOLL_TAGE  = 7;
    const GUARD_KEY  = 'default';
    const STALE      = 86400;

    public static function guard(PDO $pdo): array
    {
        $st = $pdo->prepare('SELECT canary, status, checked_at FROM fm_backup_guard WHERE k = ?');
        $st->execute(array(self::GUARD_KEY));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return array('canary' => '', 'status' => 0, 'ok' => false);
        }
        return array(
            'canary' => (string)$r['canary'],
            'status' => (int)$r['status'],
            'ok'     => ((int)$r['status'] === 403),
        );
    }

    public static function setGuard(PDO $pdo, string $canary, int $status, int $now): void
    {
        $st = $pdo->prepare(
            'INSERT INTO fm_backup_guard (k,canary,status,checked_at) VALUES (?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE canary=VALUES(canary), status=VALUES(status), '
            . 'checked_at=VALUES(checked_at)'
        );
        $st->execute(array(self::GUARD_KEY, $canary, $status, $now));
    }

    private static function feld(array $in, string $k, string $muster): string
    {
        if (!isset($in[$k]) || !is_string($in[$k])) {
            return '';
        }
        return preg_match($muster, $in[$k]) === 1 ? $in[$k] : '';
    }

    public static function init(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now, array $config = array(), array $cfgFallback = array()): array
    {
        $g = self::guard($pdo);
        if (!$g['ok']) {

            return array('status' => 409, 'data' => array(
                'error' => 'guard_unconfirmed',
                'message' => 'Der Schutz der Ablage ist nicht bestaetigt.',
            ));
        }

        if (!empty($in['stream'])) {
            return self::initStream($pdo, $bs, $siteId, $in, $now, $config, $cfgFallback);
        }

        $fp   = self::feld($in, 'fingerprint', '/\A[a-f0-9]{64}\z/');
        $sha  = self::feld($in, 'sha256',      '/\A[a-f0-9]{64}\z/');
        $msno = isset($in['msno']) && is_numeric($in['msno']) ? (int)$in['msno'] : -1;
        $size = isset($in['size']) && is_numeric($in['size']) ? (int)$in['size'] : -1;

        $ts = isset($in['ts']) && is_numeric($in['ts']) ? (int)$in['ts'] : 0;
        if ($ts <= 0 || $ts > $now + 3600) {
            $ts = $now;
        }
        $files = isset($in['files']) && is_numeric($in['files']) ? (int)$in['files'] : 0;
        $scope = self::feld($in, 'scope', '/\A[a-z+]{1,32}\z/');
        if ($scope === '') {
            $scope = 'system';
        }

        $loxname = self::feld($in, 'loxname',
            '/\ABackup_[0-9]{1,3}(?:\.[0-9]{1,3}){3}_[0-9]{14}_[0-9]{1,12}\z/');

        if ($fp === '' || $sha === '' || $msno < 0 || $msno > 4294967295
            || $size < 1) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $st = $pdo->prepare('SELECT id FROM fm_backup WHERE site_id = ? AND msno = ? AND fingerprint = ?');
        $st->execute(array($siteId, $msno, $fp));
        if ($st->fetch()) {
            return array('status' => 200, 'data' => array(
                'upload' => '', 'next' => 0, 'known' => 1));
        }

        $st = $pdo->prepare(
            'SELECT id, received, chunks FROM fm_backup_upload '
            . 'WHERE site_id = ? AND msno = ? AND fingerprint = ?');
        $st->execute(array($siteId, $msno, $fp));
        $l = $st->fetch(PDO::FETCH_ASSOC);
        if ($l) {
            $pdo->prepare('UPDATE fm_backup_upload SET updated_at = ? WHERE id = ?')
                ->execute(array($now, $l['id']));
            return array('status' => 200, 'data' => array(
                'upload' => (string)$l['id'],
                'next'   => (int)$l['received'],
                'known'  => 0));
        }

        if (!Storage::hatPlatz($bs, $siteId, $size, $config, $cfgFallback)) {
            Storage::meldeAbgelehnt($pdo, $siteId, 'Sicherung abgelehnt', $now);
            return array('status' => 507, 'data' => array(
                'error' => 'quota_exceeded', 'message' => 'Speicherlimit erreicht.'));
        }

        self::sweep($pdo, $bs, $now);

        $id  = bin2hex(random_bytes(16));
        $tmp = 'up-' . $id . '.part';
        @file_put_contents($bs->path($tmp), '');

        $chunks = (int)ceil($size / self::CHUNK);
        $st = $pdo->prepare(
            'INSERT INTO fm_backup_upload '
            . '(id,site_id,msno,ts,scope,fingerprint,sha256,size,files,chunks,received,tmp_name,loxname,created_at,updated_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,0,?,?,?,?)');
        $st->execute(array($id, $siteId, $msno, $ts, $scope, $fp, $sha,
                           $size, $files, $chunks, $tmp,
                           ($loxname !== '' ? $loxname : null), $now, $now));

        return array('status' => 200, 'data' => array(
            'upload' => $id, 'next' => 0, 'chunk' => self::CHUNK, 'known' => 0));
    }

    public static function chunk(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now = 0, array $config = array(), array $cfgFallback = array()): array
    {
        if ($now <= 0) {
            $now = time();
        }
        $id = self::feld($in, 'upload', '/\A[a-f0-9]{32}\z/');
        $n  = isset($in['n']) && is_numeric($in['n']) ? (int)$in['n'] : -1;
        if ($id === '' || $n < 0) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $st = $pdo->prepare('SELECT * FROM fm_backup_upload WHERE id = ? AND site_id = ?');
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

        $p = $bs->path((string)$u['tmp_name']);
        if ($p === '') {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }

        clearstatcache(true, $p);
        $bisher = (int)@filesize($p);
        if ($bisher + strlen($roh) > (int)$u['size']) {
            return array('status' => 413, 'data' => array(
                'error' => 'too_large', 'message' => 'Mehr Bytes als angekuendigt.'));
        }

        if ((int)($u['stream'] ?? 0) === 1
            && !Storage::hatPlatz($bs, $siteId, $bisher + strlen($roh), $config, $cfgFallback)) {
            @unlink($p);
            $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array($id));
            Storage::meldeAbgelehnt($pdo, $siteId, 'Sicherung abgelehnt', $now);
            return array('status' => 507, 'data' => array(
                'error' => 'quota_exceeded', 'message' => 'Speicherlimit erreicht.'));
        }

        $fh = @fopen($p, 'ab');
        if ($fh === false) {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht beschreibbar.'));
        }
        fwrite($fh, $roh);
        fclose($fh);

        $pdo->prepare('UPDATE fm_backup_upload SET received = received + 1, updated_at = ? WHERE id = ?')
            ->execute(array(time(), $id));

        return array('status' => 200, 'data' => array('next' => $received + 1));
    }

    public static function complete(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now, array $config = array(), array $cfgFallback = array()): array
    {
        $id = self::feld($in, 'upload', '/\A[a-f0-9]{32}\z/');
        if ($id === '') {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $st = $pdo->prepare('SELECT * FROM fm_backup_upload WHERE id = ? AND site_id = ?');
        $st->execute(array($id, $siteId));
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            return array('status' => 404, 'data' => array(
                'error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        if ((int)($u['stream'] ?? 0) === 1) {
            return self::completeStream($pdo, $bs, $siteId, $u, $in, $now, $config, $cfgFallback);
        }

        $p = $bs->path((string)$u['tmp_name']);
        if ($p !== '') {

            clearstatcache(true, $p);
        }
        $ist = $p === '' ? -1 : (int)@filesize($p);

        if ($ist !== (int)$u['size'] || hash_file('sha256', $p) !== (string)$u['sha256']) {

            @unlink($p);
            $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array($id));
            return array('status' => 422, 'data' => array(
                'error' => 'checksum', 'message' => 'Pruefsumme oder Groesse stimmt nicht.'));
        }

        $name = $bs->neuerPfad($siteId, (int)$u['msno']);
        if (!@rename($p, $bs->path($name))) {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }

        $st = $pdo->prepare(
            'INSERT INTO fm_backup (site_id,msno,ts,scope,fingerprint,sha256,size,files,name,loxname,created_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE ts=VALUES(ts), sha256=VALUES(sha256), '
            . 'size=VALUES(size), files=VALUES(files), name=VALUES(name), '
            . 'loxname=VALUES(loxname), created_at=VALUES(created_at)');
        $st->execute(array($siteId, (int)$u['msno'], (int)$u['ts'], (string)$u['scope'],
                           (string)$u['fingerprint'], (string)$u['sha256'],
                           (int)$u['size'], (int)$u['files'], $name,
                           (isset($u['loxname']) && $u['loxname'] !== null) ? (string)$u['loxname'] : null,
                           $now));

        $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array($id));

        $weg = self::prune($pdo, $bs, $siteId, (int)$u['msno'], self::keepFor($pdo, $siteId));

        Storage::pruefeSchwellen($pdo, $bs, $siteId, $config, $cfgFallback, $now);

        return array('status' => 200, 'data' => array(
            'ok' => 1, 'name' => $name, 'pruned' => $weg));
    }

    private static function initStream(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now, array $config, array $cfgFallback): array
    {
        $lfp  = self::feld($in, 'list_fp', '/\A[a-f0-9]{64}\z/');
        $msno = isset($in['msno']) && is_numeric($in['msno']) ? (int)$in['msno'] : -1;
        $max  = isset($in['size_max']) && is_numeric($in['size_max']) ? (int)$in['size_max'] : -1;
        $ts   = isset($in['ts']) && is_numeric($in['ts']) ? (int)$in['ts'] : 0;
        if ($ts <= 0 || $ts > $now + 3600) {
            $ts = $now;
        }
        $scope = self::feld($in, 'scope', '/\A[a-z+]{1,32}\z/');
        if ($scope === '') {
            $scope = 'system';
        }
        $loxname = self::feld($in, 'loxname',
            '/\ABackup_[0-9]{1,3}(?:\.[0-9]{1,3}){3}_[0-9]{14}_[0-9]{1,12}\z/');
        if ($lfp === '' || $msno < 0 || $msno > 4294967295 || $max < 1) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $siegel = null;
        $kv = null;
        if (isset($in['siegel'])) {
            $siegel = self::feld($in, 'siegel', '/\A[A-Za-z0-9_-]{100,400}\z/');
            $kv = isset($in['key_version']) && is_numeric($in['key_version']) ? (int)$in['key_version'] : 0;
            $tresor = Vault::oeffentlich($pdo, $siteId);
            if ($tresor === null) {
                return array('status' => 409, 'data' => array(
                    'error' => 'kein_tresor', 'message' => 'Kein Passwort Tresor eingerichtet.'));
            }
            if ($siegel === '' || $kv < 1 || $kv > (int)$tresor['key_version']) {
                return array('status' => 400, 'data' => array(
                    'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
            }
        }

        $st = $pdo->prepare('SELECT list_fp, voll_at, schluessel_tresor FROM fm_backup WHERE site_id = ? AND msno = ? ORDER BY ts DESC, id DESC LIMIT 1');
        $st->execute(array($siteId, $msno));
        $g = $st->fetch(PDO::FETCH_ASSOC);
        if ($g && (string)$g['list_fp'] === $lfp && $g['voll_at'] !== null
            && (int)$g['voll_at'] > $now - self::VOLL_TAGE * 86400
            && ($siegel === null || $g['schluessel_tresor'] !== null)) {
            return array('status' => 200, 'data' => array('upload' => '', 'next' => 0, 'known' => 1));
        }

        $st = $pdo->prepare('SELECT id, tmp_name FROM fm_backup_upload WHERE site_id = ? AND msno = ? AND stream = 1');
        $st->execute(array($siteId, $msno));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $alt) {
            $p = $bs->path((string)$alt['tmp_name']);
            if ($p !== '') {
                @unlink($p);
            }
            $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array($alt['id']));
        }

        if (!Storage::hatPlatz($bs, $siteId, 1, $config, $cfgFallback)) {
            Storage::meldeAbgelehnt($pdo, $siteId, 'Sicherung abgelehnt', $now);
            return array('status' => 507, 'data' => array(
                'error' => 'quota_exceeded', 'message' => 'Speicherlimit erreicht.'));
        }
        self::sweep($pdo, $bs, $now);

        $id  = bin2hex(random_bytes(16));
        $tmp = 'up-' . $id . '.part';
        @file_put_contents($bs->path($tmp), '');

        $st = $pdo->prepare(
            'INSERT INTO fm_backup_upload '
            . '(id,site_id,msno,ts,scope,fingerprint,sha256,size,files,chunks,received,tmp_name,loxname,stream,list_fp,'
            . 'schluessel_tresor,key_version,created_at,updated_at) '
            . "VALUES (?,?,?,?,?,'','',?,0,?,0,?,?,1,?,?,?,?,?)");
        $st->execute(array($id, $siteId, $msno, $ts, $scope, $max, (int)ceil($max / self::CHUNK), $tmp,
                           ($loxname !== '' ? $loxname : null), $lfp, $siegel, $kv, $now, $now));
        return array('status' => 200, 'data' => array(
            'upload' => $id, 'next' => 0, 'chunk' => self::CHUNK, 'known' => 0));
    }

    private static function completeStream(PDO $pdo, BackupStore $bs, string $siteId, array $u, array $in, int $now, array $config, array $cfgFallback): array
    {
        $id = (string)$u['id'];
        $p  = $bs->path((string)$u['tmp_name']);
        $weg = function () use ($pdo, $p, $id) {
            if ($p !== '') {
                @unlink($p);
            }
            $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array($id));
        };
        if (isset($u['schluessel_tresor']) && $u['schluessel_tresor'] !== null && $u['schluessel_tresor'] !== '') {
            return self::completeVersiegelt($pdo, $bs, $siteId, $u, $in, $now, $config, $cfgFallback, $p, $weg);
        }
        $head  = isset($in['head']) && is_string($in['head']) ? base64_decode($in['head'], true) : false;
        $size  = isset($in['size']) && is_numeric($in['size']) ? (int)$in['size'] : -1;
        $tail  = self::feld($in, 'sha256_tail', '/\A[a-f0-9]{64}\z/');
        $fp    = self::feld($in, 'fingerprint', '/\A[a-f0-9]{64}\z/');
        $files = isset($in['files']) && is_numeric($in['files']) ? (int)$in['files'] : 0;

        $voll = !isset($in['vollstaendig']) || !empty($in['vollstaendig']);
        $lfp  = $voll ? (string)$u['list_fp'] : null;
        $vat  = $voll ? $now : null;
        if ($head === false || strlen($head) !== 32 || $tail === '' || $fp === '' || $size < 33 || $p === '') {
            $weg();
            return array('status' => 400, 'data' => array('error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }
        clearstatcache(true, $p);
        if ((int)@filesize($p) !== $size || $size > (int)$u['size']) {
            $weg();
            return array('status' => 422, 'data' => array(
                'error' => 'checksum', 'message' => 'Pruefsumme oder Groesse stimmt nicht.'));
        }
        $fh = @fopen($p, 'r+b');
        if ($fh === false) {
            return array('status' => 500, 'data' => array('error' => 'store', 'message' => 'Ablage nicht beschreibbar.'));
        }

        fseek($fh, 32);
        $t = hash_init('sha256');
        $ganz = hash_init('sha256');
        hash_update($ganz, $head);
        while (!feof($fh)) {
            $block = fread($fh, 1048576);
            if ($block === false || $block === '') {
                break;
            }
            hash_update($t, $block);
            hash_update($ganz, $block);
        }
        if (!hash_equals(hash_final($t), $tail)) {
            fclose($fh);
            $weg();
            return array('status' => 422, 'data' => array(
                'error' => 'checksum', 'message' => 'Pruefsumme oder Groesse stimmt nicht.'));
        }
        fseek($fh, 0);
        fwrite($fh, $head);
        fclose($fh);
        $sha  = hash_final($ganz);
        $msno = (int)$u['msno'];

        $st = $pdo->prepare('SELECT id FROM fm_backup WHERE site_id = ? AND msno = ? AND fingerprint = ?');
        $st->execute(array($siteId, $msno, $fp));
        $bekannt = $st->fetchColumn();
        if ($bekannt !== false) {
            $weg();
            if ($voll) {
                $pdo->prepare('UPDATE fm_backup SET ts = ?, list_fp = ?, voll_at = ? WHERE id = ?')
                    ->execute(array((int)$u['ts'], $lfp, $vat, (int)$bekannt));
            } else {
                $pdo->prepare('UPDATE fm_backup SET ts = ? WHERE id = ?')->execute(array((int)$u['ts'], (int)$bekannt));
            }
            return array('status' => 200, 'data' => array('ok' => 1, 'known' => 1));
        }

        $name = $bs->neuerPfad($siteId, $msno);
        if (!@rename($p, $bs->path($name))) {
            return array('status' => 500, 'data' => array('error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }
        $pdo->prepare(
            'INSERT INTO fm_backup (site_id,msno,ts,scope,fingerprint,sha256,size,files,name,loxname,list_fp,voll_at,created_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute(array($siteId, $msno, (int)$u['ts'], (string)$u['scope'], $fp, $sha, $size, $files, $name,
                            (isset($u['loxname']) && $u['loxname'] !== null) ? (string)$u['loxname'] : null,
                            $lfp, $vat, $now));
        $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array($id));
        $geraeumt = self::prune($pdo, $bs, $siteId, $msno, self::keepFor($pdo, $siteId));
        Storage::pruefeSchwellen($pdo, $bs, $siteId, $config, $cfgFallback, $now);
        return array('status' => 200, 'data' => array('ok' => 1, 'name' => $name, 'pruned' => $geraeumt));
    }

    public static function nachTresorEntfernt(PDO $pdo, BackupStore $bs, string $siteId): int
    {
        $n = 0;
        $st = $pdo->prepare('SELECT id, name FROM fm_backup WHERE site_id = ? AND schluessel_tresor IS NOT NULL');
        $st->execute(array($siteId));
        $del = $pdo->prepare('DELETE FROM fm_backup WHERE id = ?');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $bs->remove((string)$r['name']);
            $del->execute(array((int)$r['id']));
            $n++;
        }
        $st = $pdo->prepare('SELECT id, tmp_name FROM fm_backup_upload WHERE site_id = ? AND schluessel_tresor IS NOT NULL');
        $st->execute(array($siteId));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $p = $bs->path((string)$r['tmp_name']);
            if ($p !== '') {
                @unlink($p);
            }
            $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array((string)$r['id']));
        }
        return $n;
    }

    const KOPF_AD = 'SFK1';

    const KOPF_KLAR = 32;

    private static function completeVersiegelt(PDO $pdo, BackupStore $bs, string $siteId, array $u, array $in, int $now,
        array $config, array $cfgFallback, string $p, callable $weg): array
    {
        $size  = isset($in['size']) && is_numeric($in['size']) ? (int)$in['size'] : -1;
        $sha   = self::feld($in, 'sha256', '/\A[a-f0-9]{64}\z/');
        $fp    = self::feld($in, 'fingerprint', '/\A[a-f0-9]{64}\z/');
        $kopf  = self::feld($in, 'kopf', '/\A[A-Za-z0-9_-]{96}\z/');
        $files = isset($in['files']) && is_numeric($in['files']) ? (int)$in['files'] : 0;
        $voll  = !isset($in['vollstaendig']) || !empty($in['vollstaendig']);
        $lfp   = $voll ? (string)$u['list_fp'] : null;
        $vat   = $voll ? $now : null;
        if ($sha === '' || $fp === '' || $kopf === '' || $size <= Chiffrat::KOPF || $p === '') {
            $weg();
            return array('status' => 400, 'data' => array('error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }
        clearstatcache(true, $p);
        if ((int)@filesize($p) !== $size || $size > (int)$u['size'] || hash_file('sha256', $p) !== $sha) {
            $weg();
            return array('status' => 422, 'data' => array(
                'error' => 'checksum', 'message' => 'Pruefsumme oder Groesse stimmt nicht.'));
        }

        $fh = @fopen($p, 'rb');
        $k25 = $fh !== false ? (string)fread($fh, Chiffrat::KOPF) : '';
        if ($fh !== false) {
            fclose($fh);
        }
        $seg = strlen($k25) === Chiffrat::KOPF ? unpack('N', substr($k25, 21, 4))[1] : 0;
        if (substr($k25, 0, strlen(Chiffrat::MAGIC)) !== Chiffrat::MAGIC || $seg < 1024 || $seg > Chiffrat::STUECK) {
            $weg();
            return array('status' => 422, 'data' => array('error' => 'format', 'message' => 'Kein SFX1-Container.'));
        }
        $msno = (int)$u['msno'];
        $siegel = (string)$u['schluessel_tresor'];
        $kv = (int)$u['key_version'];

        $st = $pdo->prepare('SELECT id, name, schluessel_tresor FROM fm_backup WHERE site_id = ? AND msno = ? AND fingerprint = ?');
        $st->execute(array($siteId, $msno, $fp));
        $bekannt = $st->fetch(PDO::FETCH_ASSOC);

        if ($bekannt && $bekannt['schluessel_tresor'] !== null && $bekannt['schluessel_tresor'] !== '') {
            $weg();
            if ($voll) {
                $pdo->prepare('UPDATE fm_backup SET ts = ?, list_fp = ?, voll_at = ? WHERE id = ?')
                    ->execute(array((int)$u['ts'], $lfp, $vat, (int)$bekannt['id']));
            } else {
                $pdo->prepare('UPDATE fm_backup SET ts = ? WHERE id = ?')->execute(array((int)$u['ts'], (int)$bekannt['id']));
            }
            return array('status' => 200, 'data' => array('ok' => 1, 'known' => 1));
        }

        $name = $bs->neuerPfad($siteId, $msno);
        if (!@rename($p, $bs->path($name))) {
            return array('status' => 500, 'data' => array('error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }
        $loxname = (isset($u['loxname']) && $u['loxname'] !== null) ? (string)$u['loxname'] : null;
        if ($bekannt) {

            $pdo->prepare('UPDATE fm_backup SET ts = ?, sha256 = ?, size = ?, files = ?, name = ?, loxname = ?, list_fp = ?, voll_at = ?, '
                . 'schluessel_tresor = ?, key_version = ?, kopf = ?, sha256_klar = NULL, created_at = ? WHERE id = ?')
                ->execute(array((int)$u['ts'], $sha, $size, $files, $name, $loxname, $lfp, $vat, $siegel, $kv, $kopf, $now, (int)$bekannt['id']));
            $bs->remove((string)$bekannt['name']);
        } else {
            $pdo->prepare(
                'INSERT INTO fm_backup (site_id,msno,ts,scope,fingerprint,sha256,size,files,name,loxname,list_fp,voll_at,'
                . 'schluessel_tresor,key_version,kopf,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute(array($siteId, $msno, (int)$u['ts'], (string)$u['scope'], $fp, $sha, $size, $files, $name,
                                $loxname, $lfp, $vat, $siegel, $kv, $kopf, $now));
        }
        $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array((string)$u['id']));
        $geraeumt = self::prune($pdo, $bs, $siteId, $msno, self::keepFor($pdo, $siteId));
        Storage::pruefeSchwellen($pdo, $bs, $siteId, $config, $cfgFallback, $now);
        return array('status' => 200, 'data' => array('ok' => 1, 'name' => $name, 'pruned' => $geraeumt));
    }

    public static function kopfOeffnen(string $kopfB64, string $pfad, string $k): ?string
    {
        try {
            $roh = B64::decode($kopfB64);
        } catch (\Throwable $e) {
            return null;
        }
        $fh = @fopen($pfad, 'rb');
        if ($fh === false || strlen($roh) !== Chiffrat::NONCE + self::KOPF_KLAR + Chiffrat::TAG || strlen($k) !== Chiffrat::SCHLUESSEL) {
            if ($fh !== false) {
                fclose($fh);
            }
            return null;
        }
        $sfx = (string)fread($fh, Chiffrat::KOPF);
        fclose($fh);
        $klar = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($roh, Chiffrat::NONCE), self::KOPF_AD . $sfx,
            substr($roh, 0, Chiffrat::NONCE), $k);
        return ($klar === false || strlen($klar) !== self::KOPF_KLAR) ? null : $klar;
    }

    public static function klartextAusgeben(string $kopfKlar, string $pfad, string $k, bool $ausgeben): ?string
    {
        $h = hash_init('sha256');
        hash_update($h, $kopfKlar);
        if ($ausgeben) {
            echo $kopfKlar;
        }
        try {
            foreach (Chiffrat::segmente($pfad, $k) as $teil) {
                hash_update($h, $teil);
                if ($ausgeben) {
                    echo $teil;
                    if (function_exists('flush')) {
                        flush();
                    }
                }
            }
        } catch (\RuntimeException $e) {
            return null;
        }
        return hash_final($h);
    }

    public static function keepFor(PDO $pdo, string $siteId): int
    {
        $des = (new Store($pdo))->desired($siteId);
        if (isset($des['backup']) && is_array($des['backup']) && isset($des['backup']['keep'])
            && is_int($des['backup']['keep'])
            && $des['backup']['keep'] >= 1 && $des['backup']['keep'] <= 100) {
            return $des['backup']['keep'];
        }
        return 7;
    }

    public static function prune(PDO $pdo, BackupStore $bs, string $siteId, int $msno, int $keep): int
    {
        $st = $pdo->prepare(
            'SELECT id, name FROM fm_backup WHERE site_id = ? AND msno = ? '
            . 'ORDER BY ts DESC, id DESC');
        $st->execute(array($siteId, $msno));
        $alle = $st->fetchAll(PDO::FETCH_ASSOC);

        $weg = 0;
        for ($i = $keep; $i < count($alle); $i++) {
            $bs->remove((string)$alle[$i]['name']);
            $pdo->prepare('DELETE FROM fm_backup WHERE id = ?')
                ->execute(array($alle[$i]['id']));
            $weg++;
        }
        return $weg;
    }

    public static function sweep(PDO $pdo, BackupStore $bs, int $now): int
    {
        $st = $pdo->prepare('SELECT id, tmp_name FROM fm_backup_upload WHERE updated_at < ? LIMIT 50');
        $st->execute(array($now - self::STALE));
        $alt = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($alt as $a) {
            $bs->remove((string)$a['tmp_name']);
            $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array($a['id']));
        }
        return count($alt);
    }
}
