<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Cert.php';
require_once __DIR__ . '/Events.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Meldungstext.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Ui/Fleet.php';

final class AlarmPruefung
{
    const STALE_S       = \FM\Ui\Fleet::STALE_S;
    const BACKUP_WARN_S = \FM\Ui\Fleet::BACKUP_WARN_S;

    const PLATTE_WARN_PROZENT  = 90.0;
    const PLATTE_ERROR_PROZENT = 95.0;

    const ZERT_WARN_S  = 30 * 86400;
    const ZERT_ERROR_S = 7 * 86400;

    const ZERT_CHECK_INTERVAL_S = 3600;

    const SRC_BACKUP = 'alarm_backup';
    const SRC_PLATTE = 'alarm_platte';
    const SRC_ZERT   = 'alarm_zert';

    public static function laufen(PDO $pdo, int $now, ?array $fleetRows = null): void
    {
        foreach ($fleetRows !== null ? $fleetRows : \FM\Ui\Fleet::rows($pdo, $now) as $row) {
            if (!isset($row['id'])) {
                continue;
            }
            $siteId = (string)$row['id'];

            $lastSeen = array_key_exists('last_seen', $row) ? $row['last_seen'] : null;
            $backupAlterS = array_key_exists('backup_alter_s', $row) ? $row['backup_alter_s'] : null;
            if ($lastSeen !== null && $backupAlterS !== null && $backupAlterS > self::BACKUP_WARN_S) {
                Events::note($pdo, $siteId, 'warn', self::SRC_BACKUP, self::gespeicherterText(self::SRC_BACKUP, 'warn'),
                    $now, Events::MSNO_SERVER);
            }

            $prozent = self::diskPercent($pdo, $siteId);
            if ($prozent !== null) {
                $sev = $prozent >= self::PLATTE_ERROR_PROZENT ? 'error' : ($prozent >= self::PLATTE_WARN_PROZENT ? 'warn' : '');
                if ($sev !== '') {
                    Events::note($pdo, $siteId, $sev, self::SRC_PLATTE, self::gespeicherterText(self::SRC_PLATTE, $sev), $now, 0);
                }
            }

            $restS = self::zertRestS($pdo, $siteId, $now);
            if ($restS !== null) {
                $sev = $restS <= self::ZERT_ERROR_S ? 'error' : ($restS <= self::ZERT_WARN_S ? 'warn' : '');
                if ($sev !== '') {
                    Events::note($pdo, $siteId, $sev, self::SRC_ZERT, self::gespeicherterText(self::SRC_ZERT, $sev),
                        $now, Events::MSNO_SERVER);
                }
            }
        }
    }

    private static function text(string $src, string $sev): ?string
    {
        switch ($src) {
            case self::SRC_BACKUP:
                return Lang::t('alarm.meldung_backup', (int)round(self::BACKUP_WARN_S / 86400));
            case self::SRC_PLATTE:
                return Lang::t('alarm.meldung_platte', (int)($sev === 'error' ? self::PLATTE_ERROR_PROZENT : self::PLATTE_WARN_PROZENT));
            case self::SRC_ZERT:
                return Lang::t('alarm.meldung_zert', (int)(($sev === 'error' ? self::ZERT_ERROR_S : self::ZERT_WARN_S) / 86400));
        }
        return null;
    }

    private static function gespeicherterText(string $src, string $sev): string
    {
        return (string)Lang::mitSprache('de', function () use ($src, $sev) { return self::text($src, $sev); });
    }

    public static function anzeigeText(string $src, string $sev, string $msg, ?string $detail = null,
        ?string $code = null, $args = null): string
    {

        require_once __DIR__ . '/Fernwartung.php';
        $fw = Fernwartung::anzeige($src, $msg, $detail);
        if ($fw !== null) {
            return $fw;
        }
        $t = self::text($src, $sev);
        if ($t !== null) {
            return $t;
        }
        return Meldungstext::text($code, $args, $msg);
    }

    const STUMM_MAX_S = 30 * 86400;

    const STUMM_KEY = 'stumm_bis';

    public static function stummBis(PDO $pdo, string $siteId): int
    {
        $store = new Store($pdo);
        $cfg   = $store->config($siteId);
        return isset($cfg[self::STUMM_KEY]) ? (int)$cfg[self::STUMM_KEY] : 0;
    }

    public static function stummSetzen(PDO $pdo, string $siteId, int $bis, int $now): int
    {
        $max = $now + self::STUMM_MAX_S;
        if ($bis > $max) {
            $bis = $max;
        }
        if ($bis <= $now) {
            $bis = 0;
        }
        $store = new Store($pdo);
        $cfg   = $store->config($siteId);
        if ($bis === 0) {
            unset($cfg[self::STUMM_KEY]);
        } else {
            $cfg[self::STUMM_KEY] = $bis;
        }
        $store->setConfig($siteId, $cfg, $now);
        return $bis;
    }

    private static function diskPercent(PDO $pdo, string $siteId): ?float
    {
        $st = $pdo->prepare(
            "SELECT MAX(val) FROM fm_metric_live WHERE site_id = ? AND scope = 'lb' "
            . "AND mkey = 'lb_disk_root_percent'"
        );
        $st->execute(array($siteId));
        $val = $st->fetchColumn();
        if ($val === false || $val === null) {
            return null;
        }
        return (float)$val;
    }

    private static function zertRestS(PDO $pdo, string $siteId, int $now): ?int
    {
        $kurz     = substr(hash('sha256', $siteId), 0, 16);
        $expKey   = 'alarm_zert_exp_' . $kurz;
        $checkKey = 'alarm_zert_checked_' . $kurz;

        $expCached    = self::metaGet($pdo, $expKey);
        $checkedAtRaw = self::metaGet($pdo, $checkKey);
        $checkedAt    = ($checkedAtRaw !== null) ? (int)$checkedAtRaw : null;

        $brauchtPruefung = ($expCached === null) || ($checkedAt === null)
            || ($now - $checkedAt >= self::ZERT_CHECK_INTERVAL_S);

        if ($brauchtPruefung) {
            $exp = self::liesZertifikatExp($pdo, $siteId);
            if ($exp === null) {
                return null;
            }
            self::metaSet($pdo, $expKey, (string)$exp);
            self::metaSet($pdo, $checkKey, (string)$now);
            return $exp - $now;
        }
        return (int)$expCached - $now;
    }

    private static function liesZertifikatExp(PDO $pdo, string $siteId): ?int
    {
        $st = $pdo->prepare("SELECT chain FROM fm_device WHERE site_id = ? AND state = 'active'");
        $st->execute(array($siteId));
        $frueh = null;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $chain) {
            $parts = explode('~', (string)$chain);
            if ($parts[0] === '') {
                continue;
            }
            try {
                $leaf = Cert::decode($parts[0]);
            } catch (\Throwable $e) {
                continue;
            }
            if (isset($leaf['exp']) && ($frueh === null || (int)$leaf['exp'] < $frueh)) {
                $frueh = (int)$leaf['exp'];
            }
        }
        return $frueh;
    }

    private static function metaGet(PDO $pdo, string $key): ?string
    {
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array($key));
        $row = $st->fetch();
        return $row ? (string)$row['v'] : null;
    }

    private static function metaSet(PDO $pdo, string $key, string $value): void
    {
        $pdo->prepare('INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute(array($key, $value));
    }
}
