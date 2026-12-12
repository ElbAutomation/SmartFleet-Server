<?php
// Zugangsschicht der Partner-UI: Nutzer, Passwoerter, Verzoegerung.
//
// Ruling U1: Die Verzoegerung wird VOR dem Hashen entschieden, nicht danach.
// Argon2id braucht auf der Zielplattform gemessen 0,233 s je Pruefung - das
// drosselt Rateversuche angenehm, hat aber eine Kehrseite: zehn gleichzeitige
// Anmeldeversuche wuerden alle zehn Datenbankverbindungen fuer eine
// Viertelsekunde belegen. verify() liest deshalb ZUERST fm_login_try fuer
// Mailname und Herkunft; ist das Fenster ausgeschoepft, kehrt es sofort mit
// reason='throttled' zurueck, OHNE password_verify() aufzurufen. So ist die
// Schutzmassnahme selbst nicht der Angriffspunkt.
declare(strict_types=1);

namespace FM;

use PDO;
use PDOException;

require_once __DIR__ . '/Rollen.php';
require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/SecurityConfig.php';

final class Auth
{
    // Erlaubte Fehlversuche je Mailname UND Herkunft, innerhalb des Fensters.
    const MAX_TRIES = 5;
    // Fensterlaenge in Sekunden.
    const WINDOW = 900;
    // Mindestlaenge eines Passworts in Zeichen. Kein Zwang zu Sonderzeichen -
    // Laenge traegt mehr.
    const MIN_LEN = 12;

    // Eingebautes Support-Konto (Nutzerwunsch 2026-09-05, schema/
    // 019_remotesupport.sql) - Rolle Inhaber, standardmaessig deaktiviert,
    // nicht loeschbar (siehe settings_nutzer_loeschen()). Der Partner
    // aktiviert es bei Bedarf, teilt das dabei einmalig gezeigte Passwort
    // dem Support mit und deaktiviert danach wieder.
    const REMOTE_SUPPORT_EMAIL = 'RemoteSupport@smartfleetmanager.de';

    // Ein fest vorab erzeugter, gueltiger Argon2id-Hash zu einem Wert, der nie
    // ein echtes Passwort ist. Gegen ihn wird password_verify() aufgerufen,
    // wenn der Mailname unbekannt ist - so braucht die Pruefung eines
    // unbekannten Kontos exakt so lange wie die eines falschen Passworts, und
    // die Antwortzeit verraet nicht, welche Konten existieren.
    const BLIND_HASH = '$argon2id$v=19$m=65536,t=4,p=1$'
        . 'V3B3TkluR0k0cHdzRHFwbw$aDUv4UifYHELONe2k+yW/2bYpBU9aY86qBfSYjLS5IU';

    /**
     * Legt einen neuen Nutzer an.
     *
     * @return array ['ok'=>bool,'id'=>int,'error'=>string]
     */
    public static function createUser(
        PDO $pdo,
        string $email,
        string $passwort,
        string $rolle,
        int $now,
        string $name = '',
        array $cfgFallback = array()
    ): array {
        $email = trim($email);
        $name  = trim($name);
        if (mb_strlen($passwort, 'UTF-8') < self::MIN_LEN) {
            return array('ok' => false, 'id' => 0, 'error' => 'passwort_zu_kurz');
        }

        // Verteidigung an der Stelle, die tatsaechlich in die Datenbank
        // schreibt (Spec 7.0.2): eine unbekannte Rolle bekommt die kleinste
        // Berechtigung, nicht die groesste. Ein Aufrufer, der die Pruefung
        // vor dem Aufruf vergisst (oder ein kuenftiger Aufrufer, der noch
        // nichts von Rollen weiss), bekommt trotzdem das sichere Ergebnis.
        if (!isset(Rollen::RANG[$rolle])) {
            $rolle = 'betrachter';
        }

        // Reiter "Sicherheit", "Erzwinge 2FA" (Nutzerwunsch 2026-09-06): dann
        // ist E-Mail-2FA per Vorgabe an, fuer jeden neu angelegten Nutzer -
        // die Zieladresse ist ohnehin immer die Anmeldeadresse, es braucht
        // also nichts weiter einzurichten. Wiederherstellungscodes entstehen
        // hier bewusst NICHT (niemand sieht sie in diesem Moment) - dieselbe
        // Grenze wie bei jedem anderen automatisch vergebenen Zustand.
        $mfaTyp = !empty(SecurityConfig::loadEffective($pdo, $cfgFallback)['zwei_faktor_erzwingen']) ? 'email' : '';

        $hash = password_hash($passwort, PASSWORD_ARGON2ID);
        $st = $pdo->prepare(
            'INSERT INTO fm_puser (email,name,pw_hash,rolle,mfa_typ,state,created_at) '
            . 'VALUES (?,?,?,?,?,\'active\',?)'
        );
        try {
            $st->execute(array($email, $name, $hash, $rolle, $mfaTyp, $now));
        } catch (PDOException $ex) {
            if ($ex->getCode() === '23000') {
                return array('ok' => false, 'id' => 0, 'error' => 'email_vergeben');
            }
            throw $ex;
        }
        return array('ok' => true, 'id' => (int)$pdo->lastInsertId(), 'error' => '');
    }

    /**
     * Reiter "Sicherheit", "Erzwinge 2FA" (Nutzerwunsch 2026-09-06,
     * Nachtrag): beim Einschalten gilt die Vorgabe RUECKWIRKEND fuer JEDEN
     * bereits bestehenden Nutzer ohne zweiten Faktor, nicht nur fuer kuenftig
     * neu angelegte (siehe createUser()) - ausdruecklich gewuenscht, nachdem
     * die erste Fassung nur neue Nutzer erfasste. Ein Nutzer mit
     * Authenticator-2FA bleibt unberuehrt (dieselbe Untergrenze wie bei
     * settings_mfa_deaktivieren(): "erzwungen" gilt nur fuer die
     * automatisch vergebene E-Mail-2FA).
     *
     * Idempotent und ohne Zeitstempel-Buchfuehrung aufrufbar - betrifft bei
     * jedem Aufruf nur noch die Zeilen, die tatsaechlich noch keinen zweiten
     * Faktor haben, ein wiederholter Aufruf mit bereits erzwungener 2FA
     * aendert nichts mehr.
     *
     * @return int Anzahl der geaenderten Nutzer.
     */
    public static function erzwingeEmailFuerBestehende(PDO $pdo): int
    {
        $st = $pdo->prepare("UPDATE fm_puser SET mfa_typ = 'email' WHERE mfa_typ = ''");
        $st->execute();
        return $st->rowCount();
    }

    /**
     * Prueft Mailname und Passwort, mit Verzoegerung gegen Rateversuche.
     *
     * @return array ['ok'=>bool,'user'=>array,'reason'=>string,'wait'=>int]
     */
    public static function verify(PDO $pdo, string $email, string $passwort, string $herkunft, int $now): array
    {
        $email    = substr(trim($email), 0, 190);
        $herkunft = substr($herkunft, 0, 64);

        // Erst die Verzoegerung - vor jedem password_verify() (U1).
        $t = self::throttleCheck($pdo, $email, $herkunft, $now);
        if ($t['blocked']) {
            return array('ok' => false, 'user' => array(), 'reason' => 'throttled', 'wait' => $t['wait']);
        }

        $sel = $pdo->prepare('SELECT * FROM fm_puser WHERE email = ?');
        $sel->execute(array($email));
        $user = $sel->fetch();

        if (!$user) {
            // Unbekannter Mailname verhaelt sich wie ein falsches Passwort -
            // gleiche Begruendung, gleiche Laufzeit.
            password_verify($passwort, self::BLIND_HASH);
            self::recordTry($pdo, $email, $herkunft, $now);
            return array('ok' => false, 'user' => array(), 'reason' => 'bad_credentials', 'wait' => 0);
        }

        // Ein deaktiviertes Konto (Nutzerwunsch 2026-09-05) verhaelt sich
        // ebenso wie ein falsches Passwort, NICHT wie ein eigener Fehlerfall -
        // sonst verriete die Antwortzeit/-form einem Angreifer, dass die
        // Mailadresse existiert, aber gesperrt ist. password_verify() laeuft
        // trotzdem (gegen den echten Hash, das Ergebnis wird verworfen), damit
        // die Laufzeit dieselbe bleibt wie bei einem tatsaechlichen Passwort-
        // vergleich.
        if ((isset($user['state']) ? (string)$user['state'] : 'active') !== 'active') {
            password_verify($passwort, $user['pw_hash']);
            self::recordTry($pdo, $email, $herkunft, $now);
            return array('ok' => false, 'user' => array(), 'reason' => 'bad_credentials', 'wait' => 0);
        }

        if (!password_verify($passwort, $user['pw_hash'])) {
            self::recordTry($pdo, $email, $herkunft, $now);
            return array('ok' => false, 'user' => array(), 'reason' => 'bad_credentials', 'wait' => 0);
        }

        // Richtiges Passwort: Zaehler fuer diese Kombination loeschen.
        self::clearTries($pdo, $email, $herkunft);

        if (password_needs_rehash($user['pw_hash'], PASSWORD_ARGON2ID)) {
            $newHash = password_hash($passwort, PASSWORD_ARGON2ID);
            $pdo->prepare('UPDATE fm_puser SET pw_hash = ? WHERE id = ?')
                ->execute(array($newHash, (int)$user['id']));
            $user['pw_hash'] = $newHash;
        }

        $pdo->prepare('UPDATE fm_puser SET last_login = ? WHERE id = ?')
            ->execute(array($now, (int)$user['id']));
        $user['last_login'] = $now;

        return array('ok' => true, 'user' => self::sanitize($user), 'reason' => '', 'wait' => 0);
    }

    /**
     * Liefert einen Nutzer anhand seiner Kennung, ohne die geheimen Felder.
     *
     * @return array Leeres Array, wenn die Kennung unbekannt ist.
     */
    public static function userById(PDO $pdo, int $id): array
    {
        $st = $pdo->prepare('SELECT * FROM fm_puser WHERE id = ?');
        $st->execute(array($id));
        $row = $st->fetch();
        if (!$row) {
            return array();
        }
        return self::sanitize($row);
    }

    /**
     * Aendert Name und Mailadresse eines bestehenden Nutzers (Bearbeiten-
     * Formular, Nutzerwunsch 2026-09-05). Ob die Mailadresse ueberhaupt
     * geaendert werden darf (beim Support-Konto nicht - dessen Identitaet
     * haengt an REMOTE_SUPPORT_EMAIL), entscheidet der Aufrufer VOR diesem
     * Aufruf, nicht diese Funktion.
     *
     * @return array ['ok'=>bool,'error'=>string]
     */
    public static function updateStammdaten(PDO $pdo, int $id, string $name, string $email): array
    {
        $email = trim($email);
        $name  = trim($name);
        $st = $pdo->prepare('UPDATE fm_puser SET name = ?, email = ? WHERE id = ?');
        try {
            $st->execute(array($name, $email, $id));
        } catch (PDOException $ex) {
            if ($ex->getCode() === '23000') {
                return array('ok' => false, 'error' => 'email_vergeben');
            }
            throw $ex;
        }
        return array('ok' => true, 'error' => '');
    }

    /**
     * Setzt das Passwort eines bestehenden Nutzers neu.
     */
    public static function setPassword(PDO $pdo, int $id, string $neu, int $now): bool
    {
        if (mb_strlen($neu, 'UTF-8') < self::MIN_LEN) {
            return false;
        }
        $hash = password_hash($neu, PASSWORD_ARGON2ID);
        $st = $pdo->prepare('UPDATE fm_puser SET pw_hash = ? WHERE id = ?');
        $st->execute(array($hash, $id));
        return $st->rowCount() === 1;
    }

    /**
     * Aktiviert ein Konto. NUR beim eingebauten Support-Konto
     * (REMOTE_SUPPORT_EMAIL) wird dabei auch ein frisches Zufallspasswort
     * gesetzt - Nutzerentscheidung 2026-09-05, NACHDEM zunaechst jedes Konto
     * so behandelt wurde: gewoehnliche Konten behalten ihr bestehendes
     * Passwort, nur state wechselt auf active. Das Support-Konto hat dagegen
     * NIE ein bekanntes Passwort (siehe deaktivieren()), ohne ein neues waere
     * es nach dem Aktivieren gar nicht benutzbar.
     *
     * @return string das neue Klartextpasswort beim Support-Konto, sonst ''
     *   (dann gibt es nichts anzuzeigen - siehe settings_nutzer_aktivieren()).
     */
    public static function aktivieren(PDO $pdo, int $id, array $cfgFallback = array()): string
    {
        if (!self::istRemoteSupport(self::emailFuer($pdo, $id))) {
            $pdo->prepare("UPDATE fm_puser SET state = 'active' WHERE id = ?")->execute(array($id));
            return '';
        }
        $passwort = self::zufallsPasswort();
        $hash = password_hash($passwort, PASSWORD_ARGON2ID);
        $pdo->prepare("UPDATE fm_puser SET pw_hash = ?, state = 'active' WHERE id = ?")
            ->execute(array($hash, $id));
        // Nutzerwunsch 2026-09-06: das Support-Konto traegt IMMER E-Mail-2FA,
        // sofern die Option unter "Sicherheit" ueberhaupt erlaubt ist - bei
        // jeder Aktivierung neu geprueft, siehe syncRemoteSupportMfa().
        self::syncRemoteSupportMfa($pdo, !empty(SecurityConfig::loadEffective($pdo, $cfgFallback)['email_2fa_erlaubt']));
        return $passwort;
    }

    /**
     * Haelt das eingebaute Support-Konto (REMOTE_SUPPORT_EMAIL) daran fest,
     * E-Mail-2FA genau dann zu tragen, wenn die Option unter "Sicherheit"
     * erlaubt ist (Nutzerwunsch 2026-09-06) - dieses Konto ist ein
     * bekannter, jederzeit moeglicher Angriffspunkt (ein aktiviertes
     * Support-Konto hat ein Klartextpasswort, das bis zur naechsten
     * Deaktivierung gueltig bleibt) und soll deshalb IMMER den staerksten
     * verfuegbaren zweiten Faktor tragen - unabhaengig davon, ob "Erzwinge
     * 2FA" (das gilt fuer ALLE Nutzer) ueberhaupt eingeschaltet ist.
     *
     * Wirkt UNABHAENGIG vom Aktiv/Inaktiv-Zustand des Kontos - siehe die
     * beiden Aufrufer: aktivieren() (bei jeder Aktivierung neu ausgewertet)
     * und settings_security_config_speichern() (wenn sich die Option selbst
     * aendert, waehrend das Konto gerade aktiv ODER inaktiv ist).
     *
     * Schaltet die Option spaeter wieder ab, geht das Konto auf mfa_typ=''
     * zurueck - "immer aktiv, SOFERN die Option erlaubt ist" impliziert
     * dieselbe Umkehrung, sonst bliebe ein zweiter Faktor bestehen, dessen
     * Versandweg laut Konfiguration gar nicht mehr erlaubt ist.
     */
    public static function syncRemoteSupportMfa(PDO $pdo, bool $emailErlaubt): void
    {
        $pdo->prepare('UPDATE fm_puser SET mfa_typ = ? WHERE email = ?')
            ->execute(array($emailErlaubt ? 'email' : '', self::REMOTE_SUPPORT_EMAIL));
    }

    /**
     * Deaktiviert ein Konto. NUR beim eingebauten Support-Konto wird das
     * Passwort dabei durch ein NIE gezeigtes Zufallspasswort ersetzt
     * (Nutzerwunsch: "dient nur zum Loeschen des Passworts") - ein
     * gewoehnliches Konto behaelt seinen Hash, damit ein spaeteres
     * Aktivieren mit dem bisherigen Passwort weiterfunktioniert.
     *
     * Bestehende Sitzungen werden bei JEDEM Konto sofort beendet (Session::
     * endAllFor()) - eine schon angemeldete Sitzung wuerde FM\Auth::
     * verify()s state-Pruefung sonst nie erneut durchlaufen, unabhaengig
     * davon, ob auch das Passwort wechselt.
     */
    public static function deaktivieren(PDO $pdo, int $id): void
    {
        if (self::istRemoteSupport(self::emailFuer($pdo, $id))) {
            $hash = password_hash(self::zufallsPasswort(), PASSWORD_ARGON2ID);
            $pdo->prepare("UPDATE fm_puser SET pw_hash = ?, state = 'inactive' WHERE id = ?")
                ->execute(array($hash, $id));
        } else {
            $pdo->prepare("UPDATE fm_puser SET state = 'inactive' WHERE id = ?")->execute(array($id));
        }
        Session::endAllFor($pdo, $id);
    }

    /**
     * Ist das eingebaute Support-Konto gerade aktiv? Nutzerwunsch
     * 2026-09-06: gut sichtbar im Kopf jeder Seite und im Verbindungsstatus
     * von site.php - ein aktiviertes Support-Konto ist ein Zugang, den ein
     * Inhaber nicht vergessen soll, wieder zu deaktivieren.
     */
    public static function remoteSupportAktiv(PDO $pdo): bool
    {
        $st = $pdo->prepare("SELECT state FROM fm_puser WHERE email = ?");
        $st->execute(array(self::REMOTE_SUPPORT_EMAIL));
        $row = $st->fetch();
        return $row !== false && (string)$row['state'] === 'active';
    }

    /** Case-insensitiv wie die Spaltencollation (utf8mb4_unicode_ci). */
    public static function istRemoteSupport(string $email): bool
    {
        return strcasecmp($email, self::REMOTE_SUPPORT_EMAIL) === 0;
    }

    private static function emailFuer(PDO $pdo, int $id): string
    {
        $st = $pdo->prepare('SELECT email FROM fm_puser WHERE id = ?');
        $st->execute(array($id));
        $row = $st->fetch();
        return $row ? (string)$row['email'] : '';
    }

    /**
     * Loescht ein Konto vollstaendig. Sitzungen zuerst beenden (wie bei
     * deaktivieren()) - eine Zeile in fm_psession auf einen geloeschten
     * Nutzer waere ein toter Verweis, ueber den sich niemand mehr anmelden
     * kann, der aber unnoetig liegen bliebe.
     */
    public static function loeschen(PDO $pdo, int $id): bool
    {
        Session::endAllFor($pdo, $id);
        // Zuweisungen aus fm_puser_site_rolle zuerst entfernen (Review-Fund,
        // finale Pruefrunde): id ist AUTO_INCREMENT, ein spaeter wiederver-
        // wendeter Wert wuerde sonst fremde Standort-Rollen erben.
        $pdo->prepare('DELETE FROM fm_puser_site_rolle WHERE puser_id = ?')->execute(array($id));
        $st = $pdo->prepare('DELETE FROM fm_puser WHERE id = ?');
        $st->execute(array($id));
        return $st->rowCount() === 1;
    }

    /**
     * 192 Bit Zufall, base64url - lang genug, dass niemand auf die Idee
     * kommt, es sich zu merken statt es sofort zu kopieren (Nutzerwunsch:
     * "das Passwort wird nicht gespeichert, kopiere es jetzt").
     */
    private static function zufallsPasswort(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }

    /**
     * Die reine Drosselentscheidung, herausgezogen aus verify() (U1), damit
     * dieselbe Bremse auch fuer den zweiten Faktor benutzt werden kann
     * (siehe login.php: TOTP und Wiederherstellungscodes waeren sonst
     * unbegrenzt ratbar - der Zaehlmechanismus soll dabei nur einmal
     * existieren, nicht in login.php ein zweites Mal). Ein eigener
     * Schluessel (z.B. 'mfa:'.email statt email) haelt die beiden Zaehler
     * getrennt.
     *
     * @return array ['blocked'=>bool,'wait'=>int]
     */
    public static function throttleCheck(PDO $pdo, string $email, string $herkunft, int $now): array
    {
        $email    = substr(trim($email), 0, 190);
        $herkunft = substr($herkunft, 0, 64);

        $since = $now - self::WINDOW;
        $st = $pdo->prepare(
            'SELECT COUNT(*) c, MIN(ts) mn FROM fm_login_try '
            . 'WHERE email = ? AND herkunft = ? AND ts > ?'
        );
        $st->execute(array($email, $herkunft, $since));
        $row = $st->fetch();
        $tries = (int)$row['c'];
        if ($tries >= self::MAX_TRIES) {
            $wait = ((int)$row['mn'] + self::WINDOW) - $now;
            if ($wait < 1) {
                $wait = 1;
            }
            return array('blocked' => true, 'wait' => $wait);
        }
        return array('blocked' => false, 'wait' => 0);
    }

    /**
     * Traegt einen Fehlversuch ein - oeffentlich, damit der zweite Faktor
     * (login.php) denselben Zaehler benutzen kann wie das Passwort.
     */
    public static function recordTry(PDO $pdo, string $email, string $herkunft, int $now): void
    {
        $email    = substr(trim($email), 0, 190);
        $herkunft = substr($herkunft, 0, 64);
        $st = $pdo->prepare('INSERT INTO fm_login_try (email,herkunft,ts) VALUES (?,?,?)');
        $st->execute(array($email, $herkunft, $now));
    }

    /**
     * Loescht den Zaehler nach einem Erfolg - wie verify() es beim
     * richtigen Passwort tut.
     */
    public static function clearTries(PDO $pdo, string $email, string $herkunft): void
    {
        $email    = substr(trim($email), 0, 190);
        $herkunft = substr($herkunft, 0, 64);
        $pdo->prepare('DELETE FROM fm_login_try WHERE email = ? AND herkunft = ?')
            ->execute(array($email, $herkunft));
    }

    /**
     * Raeumt abgelaufene Anmeldeversuche weg. Offener Punkt 3 des Plans, im
     * Abschluss-Review als unerledigt aufgefallen: clearTries() greift nur
     * nach einer GEGLUECKTEN Anmeldung - genau die Versuche eines
     * Rateangriffs bleiben also fuer immer stehen, und das ist der Fall, in
     * dem die Tabelle waechst.
     *
     * Ein Eintrag aelter als WINDOW zaehlt in throttleCheck() ohnehin nicht
     * mehr mit; er ist ab dann reiner Ballast. Grosszuegig das Doppelte
     * stehenlassen, damit eine ungenaue Serveruhr nichts verwirft, was noch
     * gebraucht wird.
     *
     * LIMIT wie in Session::prune(): Der Poll ist eine Zeitscheibe, kein
     * Wartungsfenster - lieber jedes Mal ein Stueck als einmal alles.
     */
    public static function pruneTries(PDO $pdo, int $now, int $limit = 500): int
    {
        $st = $pdo->prepare('DELETE FROM fm_login_try WHERE ts < ? LIMIT ' . (int)$limit);
        $st->execute(array($now - (self::WINDOW * 2)));
        return $st->rowCount();
    }

    // Entfernt geheime Felder, bevor eine Nutzerzeile nach aussen gegeben wird.
    private static function sanitize(array $row): array
    {
        unset($row['pw_hash'], $row['totp_secret'], $row['recovery']);
        return $row;
    }
}
