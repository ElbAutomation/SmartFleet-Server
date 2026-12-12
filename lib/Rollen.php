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
//
// 2026-09-05: Das volle Rechtemanagement (Betrachter/Betrachter mit
// Backup-Zugriff als eigene Stufen, siehe unten) ist eine Gold-Funktion
// (Matrix-Schluessel 'rollen', FM\Lizenz::hat()). Free/Silver kennen nur
// Administrator und Inhaber - siehe verfuegbareRollen()/rolleFuerStufe().
// rang()/darf() selbst bleiben bewusst OHNE Lizenzwissen (reine Funktionen,
// keine Datenbank/Zertifikatspruefung darin) - die Klammerung auf die
// Stufe passiert VORHER, einmal je Anfrage, ueber rolleFuerStufe().
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Lizenz.php';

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

    /** Matrix-Schluessel fuer das volle Rechtemanagement (Gold+), siehe Klassenkommentar. */
    const LIZENZ_FEATURE = 'rollen';

    /** Die kleinste Rolle, auf die ohne 'rollen' geklammert wird - siehe rolleFuerStufe(). */
    const KLEINSTE_OHNE_LIZENZ = 'administrator';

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

    /**
     * Die Rollen, die bei dieser Lizenzstufe UEBERHAUPT zur Auswahl stehen
     * (Nutzer anlegen/Rolle setzen in den Einstellungen) - bei Free/Silver
     * nur Administrator und Inhaber, bei Gold/Enterprise alle vier.
     *
     * Reine Anzeige-/Auswahlhilfe, keine Durchsetzung - die eigentliche
     * Klammerung sitzt in rolleFuerStufe(), das AUCH eine ausserhalb dieser
     * Liste liegende, aber gespeicherte Rolle abfaengt (z.B. nach einer
     * Rueckstufung von Gold auf Silver).
     */
    /**
     * $pfad/$signerPub32: durchgereicht an FM\Lizenz::hat() - wie dort nur
     * fuer Tests gedacht, die ohne eine echte lizenz-matrix.txt/Roots.php
     * auskommen sollen (siehe tests/php/t_76_lizenz.php).
     */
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

    /**
     * Die WIRKSAME Rolle: eine gespeicherte Rolle, die die aktuelle
     * Lizenzstufe nicht (mehr) kennt - betrachter/betrachter_backup ohne
     * 'rollen' - zaehlt als KLEINSTE_OHNE_LIZENZ (Administrator), nicht als
     * unbekannte Rolle (Rang 0) und nicht als Fehler.
     *
     * Nutzerwunsch (Ruckstufungsfall): die Datenbank behaelt den
     * gespeicherten Wert unveraendert - eine Ruckstufung von Gold auf
     * Silver loescht/aendert keine Zeile in fm_puser. Nur die WIRKUNG
     * weitet sich automatisch auf Administrator, bis die Stufe wieder
     * 'rollen' hat; dann gilt wieder die urspruenglich gespeicherte Rolle.
     *
     * Diese Funktion ist der EINZIGE Ort, an dem eine aus der Datenbank
     * gelesene Rolle mit der Lizenzstufe verrechnet wird - jede
     * aufrufende Seite ruft sie GENAU EINMAL auf, direkt nach
     * FM\Auth::userById(), bevor $user/$wer irgendwohin weitergereicht
     * wird. rang()/darf() selbst bleiben absichtlich unwissend ueber
     * Lizenzen (siehe Klassenkommentar).
     *
     * Eine unbekannte Rolle (Tippfehler, keine der vier) bleibt unbekannt -
     * sie wird NICHT auf Administrator angehoben, das waere die falsche
     * Richtung fuer die zentrale Sicherheitsentscheidung dieser Klasse.
     */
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

    /**
     * Bequemlichkeit fuer die oeffentlichen Skripte: nimmt den rohen
     * Datensatz aus FM\Auth::userById() und liefert ihn mit der WIRKSAMEN
     * Rolle zurueck (siehe rolleFuerStufe()) - jede Aufrufstelle braucht so
     * nur diese eine Zeile, direkt nach userById(), statt Feldtyppruefung
     * und Stufenermittlung selbst zu wiederholen.
     *
     * Ein leeres/fehlendes 'rolle'-Feld bleibt unangetastet (kein String,
     * also kein Fall fuer rolleFuerStufe() - rang() behandelt das ohnehin
     * schon als Rang 0).
     */
    public static function klammereNutzer(array $user, PDO $pdo, ?string $stufe = null): array
    {
        if (isset($user['rolle']) && is_string($user['rolle'])) {
            $user['rolle'] = self::rolleFuerStufe($user['rolle'], $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo));
        }
        return $user;
    }

    /**
     * Die dem Nutzer zugeordneten Standorte, oder null fuer "alle
     * Standorte" (Modus 'global', oder Inhaber - Abschnitt 2 der Spec:
     * Inhaber ist immer global). Ein LEERES Array bedeutet "aktuell KEIN
     * Standort zugaenglich" - das trifft im Modus 'pro_standort' zu, wenn
     * entweder keine Zeile in fm_puser_site_rolle steht ODER die
     * Lizenzstufe das Merkmal 'rollen' nicht (mehr) hat (Ruckstufungsfall,
     * sicherste Variante: kein Rueckfall auf eine globale Rolle).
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

    /**
     * standorteVon() fuer eine ganze Nutzerliste mit einer Abfrage statt
     * einer je Nutzer (Einstellungsseite, Serveroptimierung M18). Liefert je
     * Schluessel von $users dasselbe wie standorteVon().
     */
    public static function standorteVieler(array $users, PDO $pdo, ?string $stufe = null): array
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
        if (!Lizenz::hat($stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo), self::LIZENZ_FEATURE)) {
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
     * Im Modus 'global' (kein $standorte-Array) wird die Rolle NICHT erneut
     * gegen die Lizenzstufe geklammert - das erledigt klammereNutzer() laut
     * eigenem Klassenkommentar bereits als der EINZIGE Ort dafuer, GENAU
     * EINMAL, bevor $user ueberhaupt hier ankommt. Eine zweite Klammerung
     * hier waere nicht nur ueberfluessig, sondern schlaegt auch fehl, wenn
     * $user von Hand gebaut wurde (wie in fast jedem Testfall) und
     * fm_partner gerade keine 'rollen'-faehige Stufe traegt - dann waere
     * JEDE Rolle faelschlich mindestens administrator.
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
     *
     * Im Modus 'global' NICHT erneut klammern - siehe rolleAmStandort()
     * oben, derselbe Grund: darf($user, $mindestens) benutzt direkt die
     * bereits (einmalig, bei der Sitzungsanmeldung) geklammerte Rolle aus
     * $user, genau wie die alte darf()-Stelle es tat, die diese Funktion
     * ersetzt.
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
