<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).








declare(strict_types=1);

namespace FM;

use PDO;

final class Challenge
{

    const TTL = 300;






    public static function erzeugen(PDO $pdo, string $siteId, int $now): array
    {



        $nonce   = B64::encode(random_bytes(16));
        $expires = $now + self::TTL;

        $st = $pdo->prepare(
            'INSERT INTO fm_challenge (nonce,site_id,expires_at,created_at) VALUES (?,?,?,?)'
        );
        $st->execute(array($nonce, $siteId, $expires, $now));

        return array('nonce' => $nonce, 'expires' => $expires);
    }












    public static function einloesen(PDO $pdo, string $nonce, string $siteId, int $now): bool
    {
        $st = $pdo->prepare(
            'DELETE FROM fm_challenge WHERE nonce = ? AND site_id = ? AND expires_at > ?'
        );
        $st->execute(array($nonce, $siteId, $now));

        return $st->rowCount() === 1;
    }








    public static function prune(PDO $pdo, int $now, int $limit = 500): int
    {
        $st = $pdo->prepare('DELETE FROM fm_challenge WHERE expires_at < ? LIMIT ' . (int)$limit);
        $st->execute(array($now));

        return $st->rowCount();
    }
}
