<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Lizenz.php';

final class Rollen
{

    const RANG = array(
        'betrachter'        => 0,
        'betrachter_backup' => 1,
        'administrator'     => 2,
        'inhaber'           => 3,
    );

    const LIZENZ_FEATURE = 'rollen';

    const KLEINSTE_OHNE_LIZENZ = 'administrator';

    public static function rang(string $rolle): int
    {
        return isset(self::RANG[$rolle]) ? self::RANG[$rolle] : 0;
    }

    public static function darf(array $user, string $mindestens): bool
    {
        $roh = (isset($user['rolle']) && is_string($user['rolle'])) ? $user['rolle'] : '';
        return self::rang($roh) >= self::rang($mindestens);
    }

    public static function istInhaber(array $user): bool
    {
        return self::darf($user, 'inhaber');
    }

    public static function labels(): array
    {
        return array(
            'betrachter'        => 'Betrachter',
            'betrachter_backup' => 'Betrachter mit Backup-Zugriff',
            'administrator'     => 'Administrator',
            'inhaber'           => 'Inhaber',
        );
    }

    public static function verfuegbareRollen(
        string $tier,
        string $pfad = Lizenz::STANDARD_PFAD,
        ?string $signerPub32 = null
    ): array {
        if (Lizenz::hat($tier, self::LIZENZ_FEATURE, $pfad, $signerPub32)) {
            return self::labels();
        }
        $alle = self::labels();
        return array(
            'administrator' => $alle['administrator'],
            'inhaber'       => $alle['inhaber'],
        );
    }

    public static function rolleFuerStufe(
        string $rolle,
        string $tier,
        string $pfad = Lizenz::STANDARD_PFAD,
        ?string $signerPub32 = null
    ): string {
        if (!isset(self::RANG[$rolle])) {
            return $rolle;
        }
        if (Lizenz::hat($tier, self::LIZENZ_FEATURE, $pfad, $signerPub32)) {
            return $rolle;
        }
        if (self::rang($rolle) < self::rang(self::KLEINSTE_OHNE_LIZENZ)) {
            return self::KLEINSTE_OHNE_LIZENZ;
        }
        return $rolle;
    }

    public static function klammereNutzer(array $user, PDO $pdo): array
    {
        if (isset($user['rolle']) && is_string($user['rolle'])) {
            $user['rolle'] = self::rolleFuerStufe($user['rolle'], Lizenz::stufeDesPartners($pdo));
        }
        return $user;
    }
}
