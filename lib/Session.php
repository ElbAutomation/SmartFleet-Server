<?php
// Sitzungen der Partner-UI, in einer eigenen Tabelle statt PHPs
// Sitzungsverwaltung.
//
// Begruendung (siehe fm_psession in schema/081_grundlage.sql): PHPs session.save_path
// zeigt beim Hoster typischerweise auf ein gemeinsames Verzeichnis, lesbar
// fuer andere Kunden desselben Servers. Wer diese Sitzung uebernimmt, saehe
// die Konfiguration aller Kundenanlagen samt recovery.key.
//
// Gespeichert wird NUR der Hash der Sitzungs-ID. Die Klartext-ID gibt es
// genau einmal - als Rueckgabewert von start() - und geht ins Cookie. Wer
// die Tabelle liest, kann damit keine Sitzung uebernehmen.
declare(strict_types=1);

namespace FM;

use PDO;

final class Session
{
    /** @var array<string,?string> sid_hash => flash aus check(), fuer takeFlash() im selben Request */
    private static $flashGelesen = array();

    // Untaetigkeits-Ablauf: 8 Stunden.
    const IDLE = 28800;
    // Absolute Obergrenze ab der Anmeldung: 30 Tage. Wird durch Aktivitaet
    // NICHT verschoben - sonst gilt eine einmal geoeffnete Sitzung ewig.
    const MAX_LIFE = 2592000;

    /**
     * Legt eine neue Sitzung an und liefert die Sitzungs-ID im Klartext.
     * Das ist die einzige Stelle, an der der Klartext ueberhaupt existiert -
     * der Aufrufer traegt ihn ins Cookie ein.
     *
     * $pending: true direkt nach richtigem Passwort, aber vor dem zweiten
     * Faktor. Die Sitzung existiert schon, darf aber nichts ausser der
     * Code-Eingabe.
     */
    public static function start(PDO $pdo, int $userId, string $herkunft, bool $pending, int $now): string
    {
        $sid  = bin2hex(random_bytes(32));
        $hash = hash('sha256', $sid);

        $st = $pdo->prepare(
            'INSERT INTO fm_psession (sid_hash,user_id,pending,herkunft,created_at,last_seen,expires_at) '
            . 'VALUES (?,?,?,?,?,?,?)'
        );
        $st->execute(array(
            $hash,
            $userId,
            $pending ? 1 : 0,
            substr($herkunft, 0, 64),
            $now,
            $now,
            min($now + self::IDLE, $now + self::MAX_LIFE),
        ));

        return $sid;
    }

    /**
     * Prueft eine Sitzungs-ID und schiebt bei Gueltigkeit die Untaetigkeits-
     * Frist weiter. Ein Update je Pruefung ist vertretbar; wer das sparen
     * will, handelt sich einen zweiten Zustand ein.
     *
     * @return array ['ok'=>bool,'user_id'=>int,'pending'=>bool]
     */
    public static function check(PDO $pdo, string $sid, int $now): array
    {
        $miss = array('ok' => false, 'user_id' => 0, 'pending' => false);
        if ($sid === '') {
            return $miss;
        }
        $hash = hash('sha256', $sid);

        $st = $pdo->prepare('SELECT * FROM fm_psession WHERE sid_hash = ?');
        $st->execute(array($hash));
        $row = $st->fetch();
        if (!$row) {
            return $miss;
        }
        if ((int)$row['expires_at'] < $now) {
            return $miss;
        }

        // Neue Frist: Untaetigkeit von jetzt an, aber nie ueber die absolute
        // Obergrenze ab der Anmeldung hinaus.
        $newExpires = min($now + self::IDLE, (int)$row['created_at'] + self::MAX_LIFE);
        $upd = $pdo->prepare('UPDATE fm_psession SET last_seen = ?, expires_at = ? WHERE sid_hash = ?');
        $upd->execute(array($now, $newExpires, $hash));
        // Der Flash steht schon in dieser Zeile - takeFlash() im selben
        // Request braucht ihn nicht noch einmal zu lesen (M17).
        self::$flashGelesen[$hash] = isset($row['flash']) ? $row['flash'] : null;

        return array(
            'ok'      => true,
            'user_id' => (int)$row['user_id'],
            'pending' => (bool)((int)$row['pending']),
        );
    }

    /**
     * Nach bestandenem zweitem Faktor: macht eine wartende Sitzung
     * vollwertig.
     */
    public static function promote(PDO $pdo, string $sid, int $now): bool
    {
        if ($sid === '') {
            return false;
        }
        $hash = hash('sha256', $sid);
        $st = $pdo->prepare(
            'UPDATE fm_psession SET pending = 0 WHERE sid_hash = ? AND expires_at >= ?'
        );
        $st->execute(array($hash, $now));
        return $st->rowCount() === 1;
    }

    /**
     * Beendet eine einzelne Sitzung (Abmelden).
     */
    public static function end(PDO $pdo, string $sid): void
    {
        if ($sid === '') {
            return;
        }
        $hash = hash('sha256', $sid);
        $pdo->prepare('DELETE FROM fm_psession WHERE sid_hash = ?')->execute(array($hash));
    }

    /**
     * Beendet alle Sitzungen eines Nutzers, auf allen Geraeten - wirkt
     * sofort.
     *
     * @return int Zahl der beendeten Sitzungen.
     */
    public static function endAllFor(PDO $pdo, int $userId): int
    {
        $st = $pdo->prepare('DELETE FROM fm_psession WHERE user_id = ?');
        $st->execute(array($userId));
        return $st->rowCount();
    }

    /**
     * Entfernt abgelaufene Sitzungen. Arbeitet mit LIMIT, damit es die
     * Zeitscheibe des Polls nicht sprengt.
     *
     * @return int Zahl der entfernten Sitzungen.
     */
    public static function prune(PDO $pdo, int $now, int $limit = 500): int
    {
        $st = $pdo->prepare('DELETE FROM fm_psession WHERE expires_at < ? LIMIT ' . (int)$limit);
        $st->execute(array($now));
        return $st->rowCount();
    }

    /**
     * Legt kurzlebige Daten fuer die naechste Anfrage DIESER Sitzung ab
     * (Nutzerwunsch: das globale "Mein Konto"-Popup, Ui\Layout::head(), muss
     * nach einem Redirect ueber einen Fehler und die eingegebenen Werte
     * Bescheid wissen, ohne das ueber die URL zu transportieren). Ein neuer
     * Aufruf ersetzt einen noch ungelesenen Flash vollstaendig - es gibt
     * immer hoechstens einen je Sitzung.
     */
    public static function setFlash(PDO $pdo, string $sid, array $data): void
    {
        unset(self::$flashGelesen[hash('sha256', $sid)]);
        if ($sid === '') {
            return;
        }
        $hash = hash('sha256', $sid);
        $pdo->prepare('UPDATE fm_psession SET flash = ? WHERE sid_hash = ?')
            ->execute(array(json_encode($data), $hash));
    }

    /**
     * Liest den Flash dieser Sitzung UND loescht ihn im selben Zug - ein
     * erneutes Laden derselben Seite (Reload, Lesezeichen) darf ihn kein
     * zweites Mal zeigen. Liefert null, wenn keiner vorliegt oder die
     * Sitzung unbekannt ist.
     */
    public static function takeFlash(PDO $pdo, string $sid): ?array
    {
        if ($sid === '') {
            return null;
        }
        $hash = hash('sha256', $sid);
        if (array_key_exists($hash, self::$flashGelesen)) {
            $row = array('flash' => self::$flashGelesen[$hash]);
            unset(self::$flashGelesen[$hash]);
        } else {
            $st = $pdo->prepare('SELECT flash FROM fm_psession WHERE sid_hash = ?');
            $st->execute(array($hash));
            $row = $st->fetch();
        }
        if (!$row || $row['flash'] === null || $row['flash'] === '') {
            return null;
        }
        $pdo->prepare('UPDATE fm_psession SET flash = NULL WHERE sid_hash = ?')->execute(array($hash));
        $decoded = json_decode((string)$row['flash'], true);
        return is_array($decoded) ? $decoded : null;
    }
}
