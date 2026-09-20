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
            'betrachter_backup' => 'Betrachter Plus',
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

    public static function standorteVon(array $user, PDO $pdo): ?array
    {
        if (self::istInhaber($user)) {
            return null;
        }
        $modus = (isset($user['rolle_modus']) && is_string($user['rolle_modus'])) ? $user['rolle_modus'] : 'global';
        if ($modus !== 'pro_standort') {
            return null;
        }
        if (!Lizenz::hat(Lizenz::stufeDesPartners($pdo), self::LIZENZ_FEATURE)) {
            return array();
        }
        $userId = (isset($user['id']) && is_numeric($user['id'])) ? (int)$user['id'] : 0;
        if ($userId <= 0) {
            return array();
        }
        $st = $pdo->prepare('SELECT site_id, rolle FROM fm_puser_site_rolle WHERE puser_id = ?');
        $st->execute(array($userId));
        $out = array();
        foreach ($st->fetchAll() as $row) {
            $out[(string)$row['site_id']] = (string)$row['rolle'];
        }
        return $out;
    }

    public static function rolleAmStandort(array $user, string $siteId, PDO $pdo): string
    {
        $standorte = self::standorteVon($user, $pdo);
        if ($standorte === null) {
            return (isset($user['rolle']) && is_string($user['rolle'])) ? $user['rolle'] : '';
        }
        return isset($standorte[$siteId]) ? $standorte[$siteId] : '';
    }

    public static function darfAmStandort(array $user, string $siteId, string $mindestens, PDO $pdo): bool
    {
        $standorte = self::standorteVon($user, $pdo);
        if ($standorte === null) {
            return self::darf($user, $mindestens);
        }
        if (!isset($standorte[$siteId])) {
            return false;
        }
        return self::darf(array('rolle' => $standorte[$siteId]), $mindestens);
    }
}
