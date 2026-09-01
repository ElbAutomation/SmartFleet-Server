<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).













declare(strict_types=1);

namespace FM;

final class Rollen
{




    const RANG = array(
        'betrachter'        => 0,
        'betrachter_backup' => 1,
        'techniker'         => 2,
        'inhaber'           => 3,
    );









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
            'techniker'         => 'Techniker',
            'inhaber'           => 'Inhaber',
        );
    }
}
