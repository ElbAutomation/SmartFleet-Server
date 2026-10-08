<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM;

use PDO;
use Throwable;

final class Vault
{
    const MAX_CIPHER  = 8192;
    const MAX_RING    = 65536;
    const MAX_ENTRIES = 200;
    const MIN_ITER    = 600000;
    const MAX_ITER    = 5000000;

    const KEY_RE      = '/^(ms[0-9]{1,6}|tunnel[0-9]{0,6}|manuell:[A-Za-z0-9_-]{8,32})$/';

    public static function encNachricht(string $siteId, int $version, string $encPubB64): string
    {
        return "smartfleet-vault-enc-v1\n" . $siteId . "\n" . $version . "\n" . $encPubB64;
    }

    private static function feld($b64, int $bytes): ?string
    {
        if (!is_string($b64) || $b64 === '') {
            return null;
        }
        try {
            $raw = B64::decode($b64);
        } catch (Throwable $e) {
            return null;
        }
        return strlen($raw) === $bytes ? $raw : null;
    }

    private static function signaturOk(string $siteId, int $version, string $identPub, string $encPub, string $sig): bool
    {
        $ident = self::feld($identPub, 32);
        $s = self::feld($sig, 64);
        if ($ident === null || $s === null || self::feld($encPub, 32) === null) {
            return false;
        }
        return Ed::verify($ident, self::encNachricht($siteId, $version, $encPub), $s);
    }

    public static function einrichten(PDO $pdo, string $siteId, array $v, int $now): array
    {
        if (self::oeffentlich($pdo, $siteId) !== null) {
            return array('ok' => false, 'code' => 'vorhanden');
        }
        $iter = isset($v['kdf_iter']) ? (int)$v['kdf_iter'] : 0;
        $ring = isset($v['ring_wrap']) && is_string($v['ring_wrap']) ? $v['ring_wrap'] : '';
        if (self::feld($v['kdf_salt'] ?? null, 16) === null || $iter < self::MIN_ITER || $iter > self::MAX_ITER
            || $ring === '' || strlen($ring) > self::MAX_RING) {
            return array('ok' => false, 'code' => 'ungueltig');
        }
        if (!self::signaturOk($siteId, 1, (string)($v['ident_pub'] ?? ''), (string)($v['enc_pub'] ?? ''), (string)($v['enc_sig'] ?? ''))) {
            return array('ok' => false, 'code' => 'signatur');
        }
        $pdo->prepare('INSERT INTO fm_vault (site_id,kdf_salt,kdf_iter,ident_pub,enc_pub,enc_sig,key_version,ring_wrap,updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute(array($siteId, $v['kdf_salt'], $iter, $v['ident_pub'], $v['enc_pub'], $v['enc_sig'], 1, $ring, $now));
        return array('ok' => true, 'code' => '');
    }

    public static function oeffentlich(PDO $pdo, string $siteId): ?array
    {
        $st = $pdo->prepare('SELECT ident_pub, enc_pub, enc_sig, key_version FROM fm_vault WHERE site_id = ?');
        $st->execute(array($siteId));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        $r['key_version'] = (int)$r['key_version'];
        return $r;
    }

    public static function ganz(PDO $pdo, string $siteId): ?array
    {
        $st = $pdo->prepare('SELECT kdf_salt, kdf_iter, ident_pub, enc_pub, enc_sig, key_version, ring_wrap FROM fm_vault WHERE site_id = ?');
        $st->execute(array($siteId));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        $r['kdf_iter'] = (int)$r['kdf_iter'];
        $r['key_version'] = (int)$r['key_version'];
        return $r;
    }

    public static function annehmen(PDO $pdo, string $siteId, array $liste, string $herkunft, int $now): array
    {
        if ($herkunft !== 'agent' && $herkunft !== 'ui') {
            return array();
        }
        $o = self::oeffentlich($pdo, $siteId);
        if ($o === null) {
            return array();
        }
        $angenommen = array();
        $n = 0;
        foreach ($liste as $e) {
            if (++$n > self::MAX_ENTRIES) {
                break;
            }
            if (!is_array($e) || !isset($e['entry_key'], $e['cipher']) || !is_string($e['entry_key']) || !is_string($e['cipher'])) {
                continue;
            }
            $k = $e['entry_key'];
            $ver = isset($e['key_version']) ? (int)$e['key_version'] : 0;
            if (!preg_match(self::KEY_RE, $k) || $ver < 1 || $ver > $o['key_version']
                || $e['cipher'] === '' || strlen($e['cipher']) > self::MAX_CIPHER) {
                continue;
            }
            $manuell = strpos($k, 'manuell:') === 0;
            if (($herkunft === 'agent' && $manuell) || ($herkunft === 'ui' && !$manuell)) {
                continue;
            }
            $pdo->prepare('INSERT INTO fm_vault_entry (site_id,entry_key,key_version,rev,cipher,updated_at) VALUES (?,?,?,1,?,?) '
                . 'ON DUPLICATE KEY UPDATE key_version=VALUES(key_version), cipher=VALUES(cipher), updated_at=VALUES(updated_at), rev=rev+1')
                ->execute(array($siteId, $k, $ver, $e['cipher'], $now));
            $angenommen[] = $k;
        }
        return $angenommen;
    }

    public static function eintraege(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare('SELECT entry_key, key_version, rev, cipher, updated_at FROM fm_vault_entry WHERE site_id = ? ORDER BY entry_key');
        $st->execute(array($siteId));
        $out = array();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['key_version'] = (int)$r['key_version'];
            $r['rev'] = (int)$r['rev'];
            $r['updated_at'] = (int)$r['updated_at'];
            $out[] = $r;
        }
        return $out;
    }

    public static function erneuern(PDO $pdo, string $siteId, array $neu, array $eintraege, int $now): array
    {
        $ganz = self::ganz($pdo, $siteId);
        if ($ganz === null) {
            return array('ok' => false, 'code' => 'unbekannt');
        }
        $ver = isset($neu['key_version']) ? (int)$neu['key_version'] : 0;
        $ring = isset($neu['ring_wrap']) && is_string($neu['ring_wrap']) ? $neu['ring_wrap'] : '';
        $iter = isset($neu['kdf_iter']) ? (int)$neu['kdf_iter'] : 0;
        if ($ver !== $ganz['key_version'] + 1 || $ring === '' || strlen($ring) > self::MAX_RING
            || self::feld($neu['kdf_salt'] ?? null, 16) === null || $iter < self::MIN_ITER || $iter > self::MAX_ITER) {
            return array('ok' => false, 'code' => 'ungueltig');
        }
        if (!self::signaturOk($siteId, $ver, $ganz['ident_pub'], (string)($neu['enc_pub'] ?? ''), (string)($neu['enc_sig'] ?? ''))) {
            return array('ok' => false, 'code' => 'signatur');
        }
        $pdo->beginTransaction();
        try {
            $k = $pdo->prepare('UPDATE fm_vault SET kdf_salt=?, kdf_iter=?, enc_pub=?, enc_sig=?, key_version=?, ring_wrap=?, updated_at=? WHERE site_id=? AND key_version=?');
            $k->execute(array($neu['kdf_salt'], $iter, $neu['enc_pub'], $neu['enc_sig'], $ver, $ring, $now, $siteId, $ganz['key_version']));
            if ($k->rowCount() !== 1) {

                $pdo->rollBack();
                return array('ok' => false, 'code' => 'konflikt');
            }
            $u = $pdo->prepare('UPDATE fm_vault_entry SET key_version=?, cipher=?, rev=rev+1, updated_at=? WHERE site_id=? AND entry_key=? AND rev=?');
            foreach ($eintraege as $e) {
                if (!is_array($e) || !isset($e['entry_key'], $e['cipher'], $e['rev']) || !is_string($e['cipher'])
                    || strlen($e['cipher']) > self::MAX_CIPHER || !preg_match(self::KEY_RE, (string)$e['entry_key'])) {
                    continue;
                }
                $u->execute(array($ver, $e['cipher'], $now, $siteId, $e['entry_key'], (int)$e['rev']));
            }
            $pdo->commit();
        } catch (Throwable $t) {
            $pdo->rollBack();
            throw $t;
        }
        return array('ok' => true, 'code' => '');
    }

    public static function eintragLoeschen(PDO $pdo, string $siteId, string $key): bool
    {
        if (strpos($key, 'manuell:') !== 0) {
            return false;
        }
        $st = $pdo->prepare('DELETE FROM fm_vault_entry WHERE site_id = ? AND entry_key = ?');
        $st->execute(array($siteId, $key));
        return $st->rowCount() === 1;
    }

    public static function eintraegeLoeschenFuer(PDO $pdo, string $siteId, array $keys): int
    {
        $n = 0;
        $del = $pdo->prepare('DELETE FROM fm_vault_entry WHERE site_id = ? AND entry_key = ?');
        foreach ($keys as $k) {
            $del->execute(array($siteId, (string)$k));
            $n += $del->rowCount();
        }
        return $n;
    }

    public static function eintraegeLoeschen(PDO $pdo, string $siteId): int
    {
        $st = $pdo->prepare('DELETE FROM fm_vault_entry WHERE site_id = ?');
        $st->execute(array($siteId));
        return $st->rowCount();
    }

    public static function entfernen(PDO $pdo, string $siteId): void
    {
        self::eintraegeLoeschen($pdo, $siteId);
        $pdo->prepare('DELETE FROM fm_vault WHERE site_id = ?')->execute(array($siteId));
    }
}
