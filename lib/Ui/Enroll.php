<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use PDO;

final class Enroll
{

    const TOKEN_BYTES = 16;

    public static function createCode(
        PDO $pdo, string $name, int $gueltigBis, int $now,
        string $modus = 'standort', ?string $zielSite = null, ?string $zielGeraet = null, ?string $siteId = null
    ): array {
        $token = bin2hex(random_bytes(self::TOKEN_BYTES));
        $hash  = hash('sha256', $token);

        if (!in_array($modus, array('standort', 'hinzufuegen', 'ersetzen'), true)) {
            $modus = 'standort';
        }
        $st = $pdo->prepare(
            'INSERT INTO fm_enroll_token (token_hash,site_name,expires_at,created_at,modus,ziel_site,ziel_geraet,site_id) '
            . 'VALUES (?,?,?,?,?,?,?,?)'
        );

        $st->execute(array($hash, $name, $gueltigBis, $now, $modus,
            $modus === 'standort' ? null : $zielSite, $modus === 'ersetzen' ? $zielGeraet : null,
            $modus === 'standort' ? $siteId : null));

        return array('code' => $token, 'expires' => $gueltigBis);
    }
}
