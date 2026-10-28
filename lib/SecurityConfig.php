<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';

final class SecurityConfig
{
    const META_KEY = 'security_cfg';

    const CONFIG_KEY = 'security';

    private static function vorgabe(): array
    {
        return array(
            'email_2fa_erlaubt' => false,
            'totp_2fa_erlaubt'  => false,
            'zwei_faktor_erzwingen' => false,
        );
    }

    private static function ableiten(array $cfg): array
    {
        if (!empty($cfg['zwei_faktor_erzwingen'])) {
            $cfg['email_2fa_erlaubt'] = true;
        }
        return $cfg;
    }

    public static function load(PDO $pdo): array
    {
        $vorgabe = self::vorgabe();
        $row = Meta::get($pdo, self::META_KEY);
        if ($row === null) {
            return $vorgabe;
        }
        $daten = json_decode($row, true);
        if (!is_array($daten)) {
            return $vorgabe;
        }
        return self::ableiten(array_merge($vorgabe, $daten));
    }

    public static function persist(PDO $pdo, array $cfg): void
    {
        $cfg = self::ableiten(array_merge(self::vorgabe(), $cfg));
        Meta::set($pdo, self::META_KEY, (string)json_encode($cfg));
    }

    public static function locked(array $cfgFallback): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfgFallback) && is_array($cfgFallback[self::CONFIG_KEY]);
    }

    public static function loadEffective(PDO $pdo, array $cfgFallback): array
    {
        if (self::locked($cfgFallback)) {
            return self::ableiten(array_merge(self::vorgabe(), $cfgFallback[self::CONFIG_KEY]));
        }
        return self::load($pdo);
    }
}
