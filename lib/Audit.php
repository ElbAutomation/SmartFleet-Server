<?php
// Audit-Spur der Partner-UI: wer hat wann was ausgeloest (Spec 7.1).
//
// log() laeuft VOR der eigentlichen Handlung (siehe Aufrufer, z.B. das
// Aufraeumen des Jobs in Sync). Es darf deshalb UNTER KEINEN UMSTAENDEN
// werfen - stuerbe es, verloere der Partner die Handlung dazu, noch bevor
// sie ueberhaupt beginnt.
//
// Genau dieser Fehler wurde in diesem Projekt schon einmal gefunden:
// Metrics::recordBgFailure() war selbst ungesichert, und mit einer wirklich
// gekappten Datenbankverbindung warf der Fehlerzaehler dieselbe Ausnahme
// noch einmal - aus dem eigenen catch heraus, wo sie niemand mehr fing (siehe
// tests/php/t_27_rollup.php). log() haelt sich deshalb strikt an dasselbe
// Muster: der GESAMTE Rumpf steht in einem try/catch, das nichts
// weiterwirft, und es gibt keinen zweiten Schreibversuch, der seinerseits
// scheitern koennte.
declare(strict_types=1);

namespace FM;

use PDO;
use Throwable;

final class Audit
{
    // Spaltenbreiten aus schema/081_grundlage.sql (fm_audit) - Werte werden
    // GEKUERZT, nicht abgeschnitten bis der INSERT scheitert. MySQL und
    // MariaDB stehen beide standardmaessig auf STRICT_TRANS_TABLES; ein zu
    // langer Wert wirft dort, statt ihn stillschweigend zu kappen.
    const EMAIL_MAX    = 190;
    const HERKUNFT_MAX = 64;
    const AKTION_MAX   = 32;
    const SITE_MAX     = 190;
    const DETAIL_MAX   = 190;

    // Vorgabe fuer Audit::prune() im Poll, wenn keine andere Frist gilt.
    const RETENTION_DAYS = 365;

    /**
     * Traegt eine Zeile in die Audit-Spur ein. Wirft NIEMALS - siehe
     * Klassenkommentar.
     *
     * $wer traegt id/email/herkunft des angemeldeten Partners; jedes Feld
     * ist optional, ein leeres oder fehlendes Array ist gueltig (z.B. wenn
     * die Handlung nicht von einer Sitzung ausgeht).
     */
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
            // Absichtlich verschluckt - siehe Klassenkommentar. Ein
            // Audit-Eintrag, der nicht geschrieben werden kann, darf die
            // eigentliche Handlung nicht verhindern. Kein zweiter
            // Schreibversuch (z.B. ein Fehlerzaehler in fm_meta) - genau das
            // war der Fehler bei Metrics::recordBgFailure().
        }
    }

    /**
     * Die juengsten Eintraege eines Standorts, neueste zuerst.
     */
    public static function recent(PDO $pdo, string $siteId, int $limit): array
    {
        $st = $pdo->prepare(
            'SELECT * FROM fm_audit WHERE site_id = ? ORDER BY ts DESC, id DESC LIMIT ' . max(1, (int)$limit)
        );
        $st->execute(array($siteId));
        return $st->fetchAll();
    }

    /**
     * Entfernt Eintraege, die aelter als keepDays sind. Arbeitet mit LIMIT,
     * damit es die Zeitscheibe des Polls nicht sprengt - gleiches Muster wie
     * Session::prune().
     *
     * @return int Zahl der entfernten Eintraege.
     */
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
