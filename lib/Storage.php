<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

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

    public static function hatPlatz(BackupStore $bs, string $siteId, int $zusaetzlicheBytes, array $config, array $cfgFallback = array()): bool
    {
        $limit = self::limitFor($config, $cfgFallback);
        if ($limit === null) {
            return true;
        }
        return ($bs->sizeOf($siteId) + $zusaetzlicheBytes) <= $limit;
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
