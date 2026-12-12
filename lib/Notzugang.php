<?php
// Notzugang der Partner-UI (Spec 7.0.1, "Der Notzugang").
//
// Wogegen das schuetzt: Die Anmeldedrosselung (FM\Auth::throttleCheck) trennt
// nach Herkunft, damit ein Angreifer den Partner nicht aus seinem eigenen
// Server aussperrt. Wer aus vielen Adressen gleichzeitig raet, schafft es
// trotzdem. Der Notzugang ist der Ausweg - und weil er der Weg ist, der am
// ehesten missbraucht wird, muss er der bestdokumentierte sein.
//
// WICHTIGER UNTERSCHIED zu WordPress' Recovery Mode: dort ERSETZT der Link
// die Anmeldung, ein abgefangener Link genuegt. Hier macht die geheime URL
// (notzugang.php?k=...) die normale Anmeldung nur wieder ERREICHBAR -
// Passwort und zweiter Faktor bleiben in jedem Fall verlangt. Das ist der
// Unterschied zwischen "ein Angreifer kennt eine URL" und "ein Angreifer hat
// alle Kundenanlagen", sobald ein Postfach kompromittiert ist.
//
// Ablauf:
//  1. Ausloesung NUR ueber config.php: ein Schluessel notzugang => true, den
//     nur setzen kann, wer Dateizugriff hat. Kein Formular, keine
//     Schaltflaeche, nichts, was sich aus dem Netz ausloesen liesse.
//  2. login.php prueft bei JEDEM Aufruf FM\Notzugang::aktiv() und schaltet
//     bei true VOLLSTAENDIG ab - siehe login.php:login_haupt().
//  3. Beim ersten Aufruf nach der Ausloesung erzeugt ausloesen() den
//     Schluessel, speichert NUR dessen Hash (wie die Sitzungs-ID, siehe
//     FM\Session) und verschickt die URL per FM\Mailer.
//  4. notzugang.php?k=... zeigt die NORMALE Anmeldung (login_schritt() aus
//     login.php, unveraendert wiederverwendet) - die URL ersetzt die
//     Anmeldung nicht.
//  5. 24 Stunden, dann laeuft die Episode von selbst ab. Zusaetzlich kann der
//     Partner sie in den Einstellungen vorzeitig beenden (beenden()), UND
//     der Betreiber ueber config.php (siehe aktiv()).
//
// DER NOTZUGANG DARF DEN PARTNER NIE FESTER AUSSPERREN, ALS ER VORHER WAR
// (Review-Befund 1, der schwerste Fund der ersten Review). Zwei Faellen ist
// das hier abgerungen:
//
//  a) config.php ENTSCHEIDET AUCH UEBER DAS ABSCHALTEN, nicht nur ueber das
//     Auf. Steht dort ausdruecklich notzugang => false, liefert aktiv()
//     SOFORT false, UNABHAENGIG vom Datenbankzustand - das ist die Symmetrie
//     zur Ausloesung: wer Dateizugriff hat, kommt damit auch wieder heraus.
//     Ohne das waere aktiv() rein datenbankgetrieben, und ein Betreiber, der
//     notzugang => false zuruecksetzt, weil er ausgesperrt ist, saesse trotzdem
//     24 Stunden fest - settings.php braucht eine Sitzung, an die er ohne
//     funktionierende Anmeldeseite gar nicht herankommt.
//  b) SCHEITERT DER MAILVERSAND, ENTSTEHT KEINE EPISODE. Der Partner loest
//     den Notzugang aus, WEIL er ausgesperrt ist. Verschickt sich die Mail
//     nicht (falsche admin_mail, Mailserver down, Kontingent voll), darf er
//     danach nicht FESTER ausgesperrt sein als vorher - eine Episode, deren
//     URL niemand erfahren hat, ist reine Falle. ausloesen() reserviert die
//     Zeile deshalb ERST NACH dem Versand endgueltig (siehe dort); scheitert
//     er, wird sie wieder entfernt.
//
// EMPFAENGER: die Mail geht AUSSCHLIESSLICH an config.php['admin_mail'],
// NIEMALS an alle Nutzer mit state='active'. Sobald es echte Rollen gibt,
// waere eine Notzugangs-Mail an jeden Nutzer der Weg, auf dem sich ein
// Nutzer mit nur lesenden Rechten selbst zum Admin macht - und das faellt
// niemandem auf, weil man diese Stelle nur im Ernstfall benutzt.
//
// | Mail                          | Empfaenger                          |
// |--------------------------------|-------------------------------------|
// | Anmeldecode (zweiter Faktor)   | fm_puser.mfa_mail des Nutzers        |
// | Notzugang und alles Kritische  | admin_mail aus config.php            |
//
// Diese Trennung nicht wieder zusammenfuehren.
//
// Fehlt admin_mail (oder ist es keine gueltige Adresse), wird der Notzugang
// GAR NICHT ERST scharf - kein Schluessel, keine Zeile in der Datenbank
// (siehe ausloesen()). NICHT in FM\Config::load() erzwungen: das wuerde bei
// einem fehlenden Feld den GESAMTEN Server toeten, auch hello/enroll/sync.
//
// Vier Dinge, die im Brief als leicht falsch gemacht genannt sind (plus die
// beiden obigen aus der Review):
//  - Der Schluesselvergleich in pruefen() laeuft ueber hash_equals() gegen
//    den gespeicherten Hash - ein === auf den Hash verriete ueber die
//    Laufzeit, wie viele Zeichen stimmen.
//  - notzugang.php setzt Referrer-Policy: no-referrer (dort, nicht hier -
//    diese Klasse macht keine HTTP-Ausgabe). Ohne den Header truege jeder
//    Klick auf einen externen Link den Schluessel im Referer nach draussen.
//  - Der Versand ist ratenbegrenzt (letzterMailVersuch(), 3600 Sekunden,
//    ueber fm_meta gefuehrt - NICHT ueber die Zeile in fm_notzugang, damit
//    ein zurueckgerollter Versuch (siehe b oben) die Bremse nicht mit
//    wegnimmt). Ein erneuter Aufruf INNERHALB einer laufenden Episode
//    erzeugt KEINEN neuen Schluessel.
//  - Ein falscher oder abgelaufener Schluessel liefert in notzugang.php
//    dieselbe Antwort wie eine unbekannte Seite.
//
// WETTLAUFSCHUTZ (Review-Befund 5): zwei gleichzeitige Ausloesungen duerfen
// nicht zwei Episoden anlegen - die zuerst verschickte URL waere sofort tot,
// und der Partner klickt aus der Mail auf eine 404, die ihm nichts erklaert.
// ausloesen() reserviert den Platz deshalb ueber einen UNIQUE-Index
// (aktiv_marker, schema/008_notzugang.sql) und faengt den
// Duplicate-Key-Fehler (SQLSTATE 23000) ab - dasselbe Muster wie beim
// Nonce-Replay-Schutz (CLAUDE.md).
declare(strict_types=1);

namespace FM;

use PDO;
use PDOException;

require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/MailConfig.php';
require_once __DIR__ . '/Audit.php';
require_once __DIR__ . '/Ui/MailLayout.php';

final class Notzugang
{
    // Gueltigkeitsdauer einer Episode (Spec 7.0.1: 24 Stunden).
    const GUELTIGKEIT = 86400;
    // Hoechstens ein Mailversuch je Stunde, siehe Klassenkommentar.
    const MAIL_RATE = 3600;
    // Schluessel in fm_meta fuer den Zeitpunkt des letzten Mailversuchs -
    // bewusst NICHT aus fm_notzugang abgeleitet, siehe Klassenkommentar.
    const META_MAIL_LAST = 'notzugang_mail_last';

    /**
     * Ist gerade eine Episode aktiv (nicht abgelaufen, nicht vorzeitig
     * beendet)? Das ist die Stelle, die login.php fuer die Sperrentscheidung
     * braucht - siehe Klassenkommentar Punkt 2.
     *
     * $cfg (optional): steht darin AUSDRUECKLICH notzugang => false, liefert
     * diese Funktion SOFORT false, unabhaengig vom Datenbankzustand
     * (Review-Befund 1a - die Symmetrie zur Ausloesung ueber config.php).
     * Ein fehlender Schluessel oder cfg=>true aendert daran nichts - dann
     * entscheidet weiterhin die Datenbank (die 24-Stunden-Frist). $cfg wird
     * mit array_key_exists() geprueft, nicht mit empty(): eine fehlende
     * Angabe ist etwas anderes als eine ausdrueckliche false.
     */
    public static function aktiv(PDO $pdo, int $now, array $cfg = array()): bool
    {
        if (array_key_exists('notzugang', $cfg) && $cfg['notzugang'] === false) {
            return false;
        }
        return self::aktiveZeile($pdo, $now) !== null;
    }

    /**
     * Loest den Notzugang aus bzw. haelt eine laufende Episode am Laufen -
     * idempotent und ratenbegrenzt, gedacht fuer einen Aufruf bei JEDEM
     * Request auf login.php, solange config.php['notzugang'] true ist.
     *
     * $cfg ist die vollstaendige config.php-Struktur (fuer admin_mail und
     * base_url) - dieselbe Form wie in settings_standort_anlegen().
     *
     * $sender ist austauschbar (Vorgabe: FM\Mailer::send()) - gleiches Muster
     * wie login_mail_code_senden()/settings_mail_probe(): ein Test kann so
     * belegen, WELCHE Adresse und WELCHE Konfiguration benutzt wurden, ohne
     * einen echten Mailversand vorauszusetzen.
     *
     * Reihenfolge (jede Stufe billiger als die naechste, und jede muss VOR
     * jeder Wirkung feststehen):
     *   1. admin_mail/base_url gueltig?
     *   2. schon eine aktive Episode? (schneller Vorabcheck)
     *   3. Ratenfrist seit dem letzten Mailversuch verstrichen?
     *   4. Platz reservieren (Wettlaufschutz, Review-Befund 5)
     *   5. Mail verschicken
     *   6. Scheitert der Versand: die Reservierung ZURUECKNEHMEN
     *      (Review-Befund 1b) - erst danach ist die Episode wirklich da.
     *
     * @return array ['url'=>string,'expires'=>int,'gesendet'=>bool,
     *   'fehlercode'=>string] - fehlercode ist '' bei Erfolg ODER bei einem
     *   stillen No-op (schon aktiv / ratenbegrenzt / Wettlauf verloren).
     *   'kein_admin_mail'/'keine_base_url'/'versand_fehlgeschlagen' zeigen an,
     *   dass GAR NICHTS (mehr) in der Datenbank steht.
     */
    public static function ausloesen(PDO $pdo, array $cfg, int $now, ?callable $sender = null): array
    {
        $leer = array('url' => '', 'expires' => 0, 'gesendet' => false, 'fehlercode' => '');

        // Billige Pruefung zuerst: ohne eine brauchbare admin_mail entsteht
        // GAR NICHTS - keine Datenbankzeile, kein Schluessel.
        $adminMail = isset($cfg['admin_mail']) ? trim((string)$cfg['admin_mail']) : '';
        if ($adminMail === '' || filter_var($adminMail, FILTER_VALIDATE_EMAIL) === false) {
            $leer['fehlercode'] = 'kein_admin_mail';
            return $leer;
        }

        $baseUrl = isset($cfg['base_url']) ? rtrim((string)$cfg['base_url'], '/') : '';
        if ($baseUrl === '') {
            $leer['fehlercode'] = 'keine_base_url';
            return $leer;
        }

        $aktive = self::aktiveZeile($pdo, $now);
        if ($aktive !== null) {
            // Schon eine laufende Episode: kein neuer Schluessel, kein
            // erneuter Versand - siehe Klassenkommentar.
            $leer['expires'] = (int)$aktive['expires_at'];
            return $leer;
        }

        // Ratenbegrenzung UNABHAENGIG vom aktiven Zustand: auch wenn die
        // letzte Episode inzwischen abgelaufen, beendet oder (Review-Befund
        // 1b) zurueckgerollt wurde, wird hoechstens einmal je Stunde ein
        // neuer Versuch unternommen - sonst koennte ein wiederholt
        // ausgeloester Notzugang (z.B. weil notzugang=>true dauerhaft in
        // config.php steht, oder der Versand dauerhaft scheitert) den
        // Empfaenger mit Mails bzw. den Mailserver mit Versuchen
        // ueberschuetten.
        if ($now - self::letzterMailVersuch($pdo) < self::MAIL_RATE) {
            return $leer;
        }

        $key     = bin2hex(random_bytes(32));
        $hash    = hash('sha256', $key);
        $expires = $now + self::GUELTIGKEIT;

        // Abgelaufene Marker loesen, damit der UNIQUE-Index nicht durch eine
        // laengst nicht mehr aktive Episode blockiert wird. Idempotent -
        // unbedenklich, wenn zwei Prozesse das gleichzeitig tun.
        $pdo->prepare('UPDATE fm_notzugang SET aktiv_marker = NULL WHERE aktiv_marker = 1 AND expires_at <= ?')
            ->execute(array($now));

        // Reservierung ueber eine Eindeutigkeitsbedingung (Review-Befund 5) -
        // dasselbe Muster wie der Nonce-Replay-Schutz (CLAUDE.md): geprueft
        // und eingetragen in EINER Anweisung, der Duplicate-Key-Fehler IST
        // die Erkennung. Gewinnt ein anderer Request das Rennen, tun wir
        // dasselbe wie bei einer bereits aktiven Episode: nichts, kein Fehler
        // nach aussen.
        try {
            $pdo->prepare(
                'INSERT INTO fm_notzugang (key_hash,created_at,expires_at,mail_last,used_at,ended_by,aktiv_marker) '
                . 'VALUES (?,?,?,?,NULL,NULL,1)'
            )->execute(array($hash, $now, $expires, $now));
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            return $leer;
        }
        $id = (int)$pdo->lastInsertId();

        // Ab hier gilt der Platz als reserviert - der Mailversuch wird JETZT
        // vermerkt (nicht erst nach dem Versand), damit die Ratenfrist auch
        // einen haengenden oder langsamen Versand mit abdeckt und kein
        // zweiter, gleichzeitiger Aufruf denselben Versand noch einmal
        // ausloesen kann (der wuerde ohnehin am UNIQUE-Index scheitern, aber
        // erst NACH einem eigenen, unnoetigen Versandversuch).
        self::mailVersuchMerken($pdo, $now);

        // Audit VOR dem Versand (U3, wie ueberall in diesem Projekt) - ein
        // Versand, der scheitert oder haengt, darf die Spur nicht verhindern.
        Audit::log($pdo, array(), 'notzugang_ausloesen', '', '', $now);

        // base_url ist die Installationswurzel - notzugang.php liegt aber in
        // ui/ (siehe index.php: "ui/login.php" ist der Weg dorthin). Ohne das
        // Praefix zeigt der Mail-Link ins Leere - Fund 2026-09-06 auf der
        // echten Installation testapp.smartfleetmanager.de: ein Klick auf den
        // Link aus Outlook lieferte 404, weil hier das "/ui" fehlte.
        $url = $baseUrl . '/ui/notzugang.php?k=' . $key;
        $partner = MailConfig::partnerName($pdo);
        // In der Sprache des Nutzers mit dieser Adresse, sonst Standardsprache.
        list($betreff, $text, $html) = Lang::mitSprache(Lang::fuerAdresse($pdo, $adminMail), function () use ($url, $baseUrl, $partner) {
            $html = \FM\Ui\MailLayout::render(
                Lang::t('notzugang.mail.titel'),
                '<p style="margin:0;">' . \FM\Ui\MailLayout::esc(Lang::t('notzugang.mail.text')) . '</p>'
                    . \FM\Ui\MailLayout::button(Lang::t('notzugang.mail.knopf'), $url)
                    . '<p style="margin:22px 0 0;">' . \FM\Ui\MailLayout::esc(Lang::t('notzugang.mail.gueltig')) . '</p>',
                $baseUrl,
                $partner
            );
            $text = Lang::t('notzugang.mail.text') . "\n\n" . $url . "\n\n" . Lang::t('notzugang.mail.gueltig');
            return array(Lang::t('notzugang.mail.betreff'), $text, $html);
        });

        // Dieselbe Aufloesung wie ueberall sonst (FM\MailConfig::effective(),
        // Reviewbefund 1 aus Task 10): ein Notzugang, der ueber einen anderen
        // Weg verschickt als der Anmeldecode, waere genau der Fall, den diese
        // Klasse verhindern soll.
        $mailerCfg = MailConfig::effective($pdo, $cfg);
        $versand   = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
        $res       = call_user_func($versand, $mailerCfg, $adminMail, $betreff, $text, $html);
        $gesendet  = !empty($res['ok']);

        Audit::log($pdo, array(), 'notzugang_mail', '', $gesendet ? 'ok' : 'fehler', $now);

        if (!$gesendet) {
            // Review-Befund 1b: ein Notzugang, dessen URL niemand erfahren
            // hat, darf nicht wirksam werden - er wuerde die Anmeldung 24
            // Stunden abschalten, ohne dass irgendjemand den Weg zurueck
            // kennt. Die reservierte Zeile wird VOLLSTAENDIG entfernt (nicht
            // nur der Marker), damit ein spaeterer, erfolgreicher Versuch
            // (ausserhalb der Ratenfrist) einen frischen Schluessel bekommt
            // und kein Blick in die Tabelle eine wirkungslose Karteileiche
            // findet.
            $pdo->prepare('DELETE FROM fm_notzugang WHERE id = ?')->execute(array($id));
            $leer['fehlercode'] = 'versand_fehlgeschlagen';
            return $leer;
        }

        return array('url' => $url, 'expires' => $expires, 'gesendet' => true, 'fehlercode' => '');
    }

    /**
     * Prueft einen Schluessel aus notzugang.php?k=... gegen die aktive
     * Episode. hash_equals() GEGEN DEN GESPEICHERTEN HASH - ein === auf den
     * Hash verriete ueber die Laufzeit, wie viele Zeichen stimmen.
     *
     * Liefert ein reines bool: ein falscher, abgelaufener oder fehlender
     * Schluessel sehen fuer den Aufrufer GLEICH aus - notzugang.php darf
     * daraus keine unterschiedliche Antwort bauen (Brief, viertes von vier
     * Dingen, die leicht falsch gemacht werden).
     */
    public static function pruefen(PDO $pdo, string $key, int $now): bool
    {
        if ($key === '') {
            return false;
        }
        $row = self::aktiveZeile($pdo, $now);
        if ($row === null) {
            return false;
        }
        $ok = hash_equals((string)$row['key_hash'], hash('sha256', $key));
        if ($ok && $row['used_at'] === null) {
            // Nur informativ (Zeitpunkt des ersten erfolgreichen Zugriffs) -
            // macht den Schluessel NICHT ungueltig. Die normale Anmeldung
            // braucht mehrere Schritte ueber notzugang.php?k=... (Passwort,
            // dann ggf. der zweite Faktor) - ein Schluessel, der nach dem
            // ersten Treffer verfaellt, wuerde den zweiten Schritt aussperren.
            $pdo->prepare('UPDATE fm_notzugang SET used_at = ? WHERE id = ? AND used_at IS NULL')
                ->execute(array($now, (int)$row['id']));
        }
        return $ok;
    }

    /**
     * Beendet eine laufende Episode vorzeitig (settings.php: Schaltflaeche).
     * $userId ist der Partner, der beendet - fuer die Audit-Spur des
     * AUFRUFERS zustaendig (settings.php loggt VOR diesem Aufruf, wie bei
     * jeder anderen Aktion dort); ended_by haelt hier zusaetzlich fest, wer
     * es innerhalb der Datenzeile war. aktiv_marker wird mit geloescht, sonst
     * bliebe der UNIQUE-Index bis zum natuerlichen Ablauf blockiert und eine
     * neue Episode liesse sich nicht anlegen, obwohl aktiv() schon false
     * liefert.
     */
    public static function beenden(PDO $pdo, int $userId, int $now): void
    {
        $pdo->prepare('UPDATE fm_notzugang SET ended_by = ?, aktiv_marker = NULL WHERE ended_by IS NULL AND expires_at > ?')
            ->execute(array($userId, $now));
    }

    // Die aktuell aktive Zeile (nicht beendet, nicht abgelaufen), oder null.
    // Gemeinsame Grundlage von aktiv(), ausloesen() und pruefen() - eine
    // einzige Definition von "aktiv", damit die drei nicht auseinanderlaufen
    // koennen.
    private static function aktiveZeile(PDO $pdo, int $now): ?array
    {
        $st = $pdo->prepare(
            'SELECT * FROM fm_notzugang WHERE ended_by IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1'
        );
        $st->execute(array($now));
        $row = $st->fetch();
        return $row ? $row : null;
    }

    // Zeitpunkt des letzten Mailversuchs - ueber fm_meta gefuehrt, NICHT aus
    // fm_notzugang abgeleitet (Review-Befund 1b: ein zurueckgerollter
    // Versand hinterlaesst dort keine Zeile mehr, die Ratenbremse muss ihn
    // trotzdem sehen, sonst haemmert ein dauerhaft scheiternder Versand bei
    // jedem Request auf den Mailserver).
    private static function letzterMailVersuch(PDO $pdo): int
    {
        $row = Meta::get($pdo, self::META_MAIL_LAST);
        return $row !== null ? (int)$row : 0;
    }

    private static function mailVersuchMerken(PDO $pdo, int $now): void
    {
        Meta::set($pdo, self::META_MAIL_LAST, (string)$now);
    }
}
