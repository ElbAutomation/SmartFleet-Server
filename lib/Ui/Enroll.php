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









    public static function createCode(PDO $pdo, string $name, int $gueltigBis, int $now): array
    {
        $token = bin2hex(random_bytes(self::TOKEN_BYTES));
        $hash  = hash('sha256', $token);

        $st = $pdo->prepare(
            'INSERT INTO fm_enroll_token (token_hash,site_name,expires_at,created_at) '
            . 'VALUES (?,?,?,?)'
        );
        $st->execute(array($hash, $name, $gueltigBis, $now));

        return array('code' => $token, 'expires' => $gueltigBis);
    }
}
