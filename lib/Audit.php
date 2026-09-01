<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).















declare(strict_types=1);

namespace FM;

use PDO;
use Throwable;

final class Audit
{




    const EMAIL_MAX    = 190;
    const HERKUNFT_MAX = 64;
    const AKTION_MAX   = 32;
    const SITE_MAX     = 190;
    const DETAIL_MAX   = 190;


    const RETENTION_DAYS = 365;









    public static function log(PDO $pdo, array $wer, string $aktion, string $siteId, string $detail, int $now): void
    {
        try {
            $userId = null;
            if (isset($wer['id']) && is_numeric($wer['id']) && (int)$wer['id'] > 0) {
                $userId = (int)$wer['id'];
            }
            $email    = isset($wer['email']) ? (string)$wer['email'] : '';
            $herkunft = isset($wer['herkunft']) ? (string)$wer['herkunft'] : '';

            $st = $pdo->prepare(
                'INSERT INTO fm_audit (ts,user_id,email,herkunft,aktion,site_id,detail) '
                . 'VALUES (?,?,?,?,?,?,?)'
            );
            $st->execute(array(
                $now,
                $userId,
                mb_substr($email, 0, self::EMAIL_MAX, 'UTF-8'),
                mb_substr($herkunft, 0, self::HERKUNFT_MAX, 'UTF-8'),
                mb_substr($aktion, 0, self::AKTION_MAX, 'UTF-8'),
                mb_substr($siteId, 0, self::SITE_MAX, 'UTF-8'),
                mb_substr($detail, 0, self::DETAIL_MAX, 'UTF-8'),
            ));
        } catch (Throwable $e) {





        }
    }




    public static function recent(PDO $pdo, string $siteId, int $limit): array
    {
        $st = $pdo->prepare(
            'SELECT * FROM fm_audit WHERE site_id = ? ORDER BY ts DESC, id DESC LIMIT ' . max(1, (int)$limit)
        );
        $st->execute(array($siteId));
        return $st->fetchAll();
    }








    public static function prune(PDO $pdo, int $keepDays, int $now, int $limit = 500): int
    {
        if ($keepDays <= 0) {
            $keepDays = self::RETENTION_DAYS;
        }
        $cutoff = $now - $keepDays * 86400;
        $st = $pdo->prepare('DELETE FROM fm_audit WHERE ts < ? LIMIT ' . (int)$limit);
        $st->execute(array($cutoff));
        return $st->rowCount();
    }
}
