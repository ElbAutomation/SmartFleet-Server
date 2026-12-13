<?php
// Vier Rollen als Rangfolge (Spec 7.0.2). Vorbild ist Loxone Exosphere mit
// fuenf hierarchischen Rollen; Owner und Administrator fallen hier zusammen,
// weil sie sich dort nur im Recht unterscheiden, den Workspace zu loeschen -
// den gibt es in diesem Produkt nicht.
//
// Eine Rangfolge, kein Rechtegitter: eine Pruefung lautet "mindestens
// Administrator", nicht "hat Recht X". Sieben Rechte mal vier Rollen waeren
// 28 Felder, die einzeln falsch sein koennen; eine Rangfolge hat drei
// Schwellen.
//
// Die wichtigste Zusicherung dieser Klasse: eine unbekannte Rolle ergibt
// Rang 0, nicht Rang 3. Ein Tippfehler in der Datenbank, eine Rolle aus einer
// neueren Fassung, ein NULL-Feld - all das muss zur KLEINSTEN Berechtigung
// fuehren. Wer im Zweifel Vollzugriff gibt, hat keins.
declare(strict_types=1);

namespace FM;

use PDO;

final class Rollen
{
    // Die vier Rollen mit ihrem Rang. Reihenfolge der Schluessel ist die
    // Reihenfolge der Spalten in Spec 7.0.2 - betrachter_backup ist der
    // wichtigste Schnitt (ein Backup traegt die vollstaendige Konfiguration
    // samt recovery.key).
    const RANG = array(
        'betrachter'        => 0,
        'betrachter_backup' => 1,
        'administrator'     => 2,
        'inhaber'           => 3,
    );

    /**
     * Rang einer Rolle. Eine Rolle, die nicht in RANG steht, ergibt 0 - das
     * ist die zentrale Sicherheitsentscheidung dieser Klasse, siehe
     * Klassenkommentar. Der Parametertyp ist bewusst "string", nicht
     * "?string": ein aufrufender Datensatz mit einem NULL-Feld muss das VOR
     * dem Aufruf abfangen (siehe darf()) - genau das haelt diese Funktion
     * selbst so einfach, dass an ihr nichts mehr falsch sein kann.
     */
    public static function rang(string $rolle): int
    {
        return isset(self::RANG[$rolle]) ? self::RANG[$rolle] : 0;
    }

    /**
     * Darf ein Nutzer mindestens $mindestens? $user ist ein Datensatz mit
     * (mindestens) dem Feld 'rolle' - typischerweise fm_puser oder das $wer-
     * Array, das die oeffentlichen Skripte fuer Audit::log() bauen (Feldtypen
     * sind streng, siehe CLAUDE.md: ein 'rolle'-Feld, das kein String ist -
     * z.B. NULL aus einer Datenbankspalte - zaehlt wie eine unbekannte Rolle,
     * nicht wie ein Fehler).
     */
    public static function darf(array $user, string $mindestens): bool
    {
        $roh = (isset($user['rolle']) && is_string($user['rolle'])) ? $user['rolle'] : '';
        return self::rang($roh) >= self::rang($mindestens);
    }

    /** Kurzform fuer darf($user, 'inhaber') - an mehreren Stellen gebraucht. */
    public static function istInhaber(array $user): bool
    {
        return self::darf($user, 'inhaber');
    }

    /** Anzeigenamen fuer die Oberflaeche, in derselben Reihenfolge wie RANG. */
    public static function labels(): array
    {
        return array(
            'betrachter'        => 'Betrachter',
            'betrachter_backup' => 'Betrachter Plus',
            'administrator'     => 'Administrator',
            'inhaber'           => 'Inhaber',
        );
    }

    /** Die Rollen, die zur Auswahl stehen (Nutzer anlegen, Rolle setzen, Alarmempfaenger). */
    public static function verfuegbareRollen(): array
    {
        return self::labels();
    }

    /**
     * Der Datensatz aus FM\Auth::userById() mit der wirksamen Rolle. Seit
     * es keine Lizenzstufen mehr gibt, ist das die gespeicherte Rolle; die
     * Aufrufstellen direkt nach userById() bleiben der eine Ort, an dem eine
     * Rolle je Anfrage verrechnet wuerde.
     */
    public static function klammereNutzer(array $user, PDO $pdo): array
    {
        return $user;
    }

    /**
     * Die dem Nutzer zugeordneten Standorte, oder null fuer "alle
     * Standorte" (Modus 'global', oder Inhaber - Abschnitt 2 der Spec:
     * Inhaber ist immer global). Ein LEERES Array bedeutet "aktuell KEIN
     * Standort zugaenglich" - das trifft im Modus 'pro_standort' zu, wenn
     * keine Zeile in fm_puser_site_rolle steht.
     *
     * $user['rolle_modus'] fehlt/ist kein String -> wie 'global' behandelt
     * (dieselbe Feldtypstrenge wie bei 'rolle').
     */
    public static function standorteVon(array $user, PDO $pdo): ?array
    {
        if (self::istInhaber($user)) {
            return null;
        }
        $modus = (isset($user['rolle_modus']) && is_string($user['rolle_modus'])) ? $user['rolle_modus'] : 'global';
        if ($modus !== 'pro_standort') {
            return null;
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

    /**
     * standorteVon() fuer eine ganze Nutzerliste mit einer Abfrage statt
     * einer je Nutzer (Einstellungsseite, Serveroptimierung M18). Liefert je
     * Schluessel von $users dasselbe wie standorteVon().
     */
    public static function standorteVieler(array $users, PDO $pdo): array
    {
        $aus = array();
        $ids = array();
        foreach ($users as $k => $user) {
            $modus = (isset($user['rolle_modus']) && is_string($user['rolle_modus'])) ? $user['rolle_modus'] : 'global';
            if (self::istInhaber($user) || $modus !== 'pro_standort') {
                $aus[$k] = null;
                continue;
            }
            $aus[$k] = array();
            $userId = (isset($user['id']) && is_numeric($user['id'])) ? (int)$user['id'] : 0;
            if ($userId > 0) {
                $ids[$k] = $userId;
            }
        }
        if (count($ids) === 0) {
            return $aus;
        }
        $eindeutig = array_values(array_unique($ids));
        $st = $pdo->prepare('SELECT puser_id, site_id, rolle FROM fm_puser_site_rolle WHERE puser_id IN ('
            . implode(',', array_fill(0, count($eindeutig), '?')) . ')');
        $st->execute($eindeutig);
        $je = array();
        foreach ($st->fetchAll() as $row) {
            $je[(int)$row['puser_id']][(string)$row['site_id']] = (string)$row['rolle'];
        }
        foreach ($ids as $k => $userId) {
            $aus[$k] = isset($je[$userId]) ? $je[$userId] : array();
        }
        return $aus;
    }

    /**
     * Die wirksame Rolle fuer GENAU EINEN Standort. Liefert '' (leer), wenn
     * keine Zuweisung besteht - das ist Rang 0, wie eine unbekannte Rolle,
     * ABSICHTLICH NICHT dasselbe wie "kein Zugriff" (siehe darfAmStandort()
     * und Abschnitt 4 der Spec: diese Funktion dient der ANZEIGE/Weitergabe
     * an rein lizenzunwissende Rendering-Funktionen, nicht der
     * Zugriffsentscheidung selbst).
     *
     * Im Modus 'global' (kein $standorte-Array) gilt die Rolle aus $user.
     */
    public static function rolleAmStandort(array $user, string $siteId, PDO $pdo): string
    {
        $standorte = self::standorteVon($user, $pdo);
        if ($standorte === null) {
            return (isset($user['rolle']) && is_string($user['rolle'])) ? $user['rolle'] : '';
        }
        return isset($standorte[$siteId]) ? $standorte[$siteId] : '';
    }

    /**
     * Die eigentliche Zugriffsentscheidung fuer einen Standort - ersetzt
     * darf($user, ...) an jeder Stelle, die bereits eine $siteId im Kontext
     * hat. Anders als rolleAmStandort() unterscheidet diese Funktion
     * ausdruecklich zwischen Rang 0 (z.B. betrachter) und KEINEM Zugriff:
     * fehlt im Modus 'pro_standort' die Zuordnung, liefert sie sofort
     * false, auch fuer $mindestens = 'betrachter' - rang('') kommt dabei
     * gar nicht erst ins Spiel.
     */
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
