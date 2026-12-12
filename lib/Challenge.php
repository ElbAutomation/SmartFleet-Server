<?php
// Challenge-Response fuers Tunnel-Oeffnen (Spec 4.3). Die Challenge ist die
// Nonce, die in das HMAC des Browsers eingeht - sie beweist dem Agent, dass
// die Antwort fuer GENAU diese Anfrage und nicht fuer eine mitgeschnittene
// aeltere gilt.
//
// Erzeugen und Einloesen sind bewusst zwei kleine Funktionen ohne
// gemeinsamen Zustand ausserhalb der Tabelle - wie Session und Auth. Das
// Einloesen ist der kritische Teil: siehe einloesen() unten.
declare(strict_types=1);

namespace FM;

use PDO;

final class Challenge
{
    // Fuenf Minuten Gueltigkeit (Spec 4.3).
    const TTL = 300;

    /**
     * Erzeugt eine neue Challenge fuer einen Standort.
     *
     * @return array ['nonce' => string, 'expires' => int]
     */
    public static function erzeugen(PDO $pdo, string $siteId, int $now): array
    {
        // 16 Byte aus random_bytes(), wie die Request-Nonce (FM::Sig::new_nonce
        // auf der Agent-Seite) - nicht uniqid() oder rand(), die beide
        // erratbar sind.
        $nonce   = B64::encode(random_bytes(16));
        $expires = $now + self::TTL;

        $st = $pdo->prepare(
            'INSERT INTO fm_challenge (nonce,site_id,expires_at,created_at) VALUES (?,?,?,?)'
        );
        $st->execute(array($nonce, $siteId, $expires, $now));

        return array('nonce' => $nonce, 'expires' => $expires);
    }

    /**
     * Loest eine Challenge ein und verbrennt sie im selben Zug.
     *
     * Pruefen und Verbrennen sind hier absichtlich EINE Anweisung, genau wie
     * bei Store::nonceInsert() fuer den Request-Replay-Schutz (siehe
     * CLAUDE.md): ein SELECT-dann-DELETE haette ein Zeitfenster, in das ein
     * zweiter Request mit derselben Antwort passt und dieselbe Challenge ein
     * zweites Mal einloest. Der DELETE mit allen drei Bedingungen (Nonce,
     * Standort, noch nicht abgelaufen) UND rowCount() === 1 ist die Pruefung
     * - es gibt keinen Schritt davor.
     */
    public static function einloesen(PDO $pdo, string $nonce, string $siteId, int $now): bool
    {
        $st = $pdo->prepare(
            'DELETE FROM fm_challenge WHERE nonce = ? AND site_id = ? AND expires_at > ?'
        );
        $st->execute(array($nonce, $siteId, $now));

        return $st->rowCount() === 1;
    }

    /**
     * Entfernt abgelaufene Challenges. Wie Session::prune() und
     * Auth::pruneTries() ueber den Poll angetrieben, mit LIMIT, damit es
     * dessen Zeitscheibe nicht sprengt.
     *
     * @return int Zahl der entfernten Challenges.
     */
    public static function prune(PDO $pdo, int $now, int $limit = 500): int
    {
        $st = $pdo->prepare('DELETE FROM fm_challenge WHERE expires_at < ? LIMIT ' . (int)$limit);
        $st->execute(array($now));

        return $st->rowCount();
    }
}
