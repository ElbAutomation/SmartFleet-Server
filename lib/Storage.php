<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';

final class Storage
{

    const CONFIG_KEY = 'storage_limit_bytes';

    const WARN_FREI_PROZENT = 15.0;

    const ERROR_FREI_PROZENT = 5.0;

    const EVENT_SRC = 'storage';

    public static function locked(array $cfgFallback): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfgFallback)
            && is_int($cfgFallback[self::CONFIG_KEY]) && $cfgFallback[self::CONFIG_KEY] > 0;
    }

    public static function limitFor(array $config, array $cfgFallback = array()): ?int
    {
        if (self::locked($cfgFallback)) {
            return (int)$cfgFallback[self::CONFIG_KEY];
        }
        if (!isset($config[self::CONFIG_KEY])) {
            return null;
        }
        $v = $config[self::CONFIG_KEY];
        if (!is_int($v) || $v <= 0) {
            return null;
        }
        return $v;
    }

    public static function hatPlatz(BackupStore $bs, string $siteId, int $zusaetzlicheBytes, array $config, array $cfgFallback = array(),
                                    ?PDO $pdo = null, int $now = 0): bool
    {
        $limit = self::limitFor($config, $cfgFallback);
        if ($limit === null) {
            return true;
        }
        $belegt = $pdo !== null ? self::belegt($pdo, $bs, $siteId, $now) : $bs->sizeOf($siteId);
        return ($belegt + $zusaetzlicheBytes) <= $limit;
    }

    const BELEGT_TTL = 60;

    public static function belegt(PDO $pdo, BackupStore $bs, string $siteId, int $now = 0): int
    {
        $now = $now > 0 ? $now : time();
        $k = 'belegt_' . substr(hash('sha256', $siteId), 0, 16);
        $v = Meta::get($pdo, $k);
        if ($v !== null) {
            $teile = explode('|', (string)$v, 2);
            if (count($teile) === 2 && (int)$teile[0] > $now - self::BELEGT_TTL && (int)$teile[0] <= $now) {
                return (int)$teile[1];
            }
        }
        $belegt = $bs->sizeOf($siteId);
        Meta::set($pdo, $k, $now . '|' . $belegt);
        return $belegt;
    }

    public static function pruefeSchwellen(PDO $pdo, BackupStore $bs, string $siteId, array $config, array $cfgFallback, int $now): void
    {
        $limit = self::limitFor($config, $cfgFallback);
        if ($limit === null || $limit <= 0) {
            return;
        }
        $belegt = $bs->sizeOf($siteId);
        $freiProzent = 100.0 - (($belegt / $limit) * 100.0);

        $frei = max(0.0, $freiProzent);
        $args = array((int)round(100.0 - $frei), round($frei, 1), $belegt, $limit);
        if ($freiProzent < self::ERROR_FREI_PROZENT) {
            Events::note($pdo, $siteId, 'error', self::EVENT_SRC,
                self::meldungstext($belegt, $limit, $freiProzent), $now, Events::MSNO_SERVER, 'speicher_belegt', $args);
        } elseif ($freiProzent < self::WARN_FREI_PROZENT) {
            Events::note($pdo, $siteId, 'warn', self::EVENT_SRC,
                self::meldungstext($belegt, $limit, $freiProzent), $now, Events::MSNO_SERVER, 'speicher_belegt', $args);
        }
    }

    public static function meldeAbgelehnt(PDO $pdo, string $siteId, string $kontext, int $now): void
    {
        $args = isset(self::KONTEXT_CODES[$kontext]) ? array(array('code' => self::KONTEXT_CODES[$kontext])) : array($kontext);
        Events::note($pdo, $siteId, 'error', self::EVENT_SRC,
            $kontext . ' - Speicherlimit erreicht.', $now, Events::MSNO_SERVER, 'speicher_abgelehnt', $args);
    }

    const KONTEXT_CODES = array(
        'Sicherung abgelehnt'           => 'abgelehnt_sicherung',
        'Programmsicherung abgelehnt'   => 'abgelehnt_programmsicherung',
        'Eigene Projektdatei abgelehnt' => 'abgelehnt_projekt_eigen',
        'Hintergrundbild abgelehnt'     => 'abgelehnt_hintergrundbild',
    );

    private static function meldungstext(int $belegt, int $limit, float $freiProzent): string
    {
        $freiProzent = max(0.0, $freiProzent);
        return sprintf(
            'Speicher zu %.0f%% belegt (noch %.1f%% frei, %d von %d Bytes).',
            100.0 - $freiProzent,
            $freiProzent,
            $belegt,
            $limit
        );
    }
}
