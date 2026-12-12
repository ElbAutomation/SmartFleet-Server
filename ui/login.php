<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG beim Erweitern von login.php: Es gibt keinen Autoloader. Jede
// Klasse, die diese Datei benutzt, muss HIER geladen werden - in
// Subsystem 3 sind daran schon zwei Fatal Errors entstanden, weil ein
// selten betretener Zweig eine Klasse benutzte, die der Handler nicht
// geladen hatte.
foreach (array('Config', 'Db', 'Auth', 'Session', 'Totp', 'Mailer', 'MailConfig', 'Audit', 'Notzugang', 'Lizenz', 'Lang', 'Meta') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/MailLayout.php';
require_once __DIR__ . '/../lib/Mailcode.php';

// Kein "use": alle anderen oeffentlichen Skripte des Projekts (hello.php,
// sync.php, ...) schreiben die Klassen voll qualifiziert (FM\...), damit
// bleibt es hier konsistent.

// ============================================================
// Die eigentliche Entscheidungslogik - pruefbar ohne HTTP.
//
// Drei Zustaende:
//  1. Kein Konto vorhanden -> Ersteinrichtung (nur, solange
//     fm_puser wirklich leer ist, abgesehen vom deaktivierten
//     Support-Konto - SERVERSEITIG geprueft, nie ueber
//     ein Feld aus dem Request, sonst legt sich ein Fremder einen
//     zweiten "ersten" Nutzer an). Seit Task 12 geht der eigentlichen
//     Nutzeranlage ein erprobter Mailweg VORAUS (setup_schritt_mail())
//     - der Server verschickt genau zwei Dinge, und beide entscheiden
//     ueber den Zugang: den Anmeldecode des zweiten Faktors und den
//     Notzugang. Ohne erprobten Mailweg gibt es deshalb KEIN Konto.
//  2. Passwort -> bei Erfolg eine Sitzung, pending=1 falls ein
//     zweiter Faktor gesetzt ist, sonst gleich vollwertig.
//  3. Zweiter Faktor (nur bei einer ausstehenden Sitzung) -> TOTP,
//     E-Mail-Code oder Wiederherstellungscode, danach Session::promote.
// ============================================================

/**
 * Gesamtentscheidung fuer einen HTTP-Request auf login.php - die Stelle, an
 * der der Notzugang die normale Anmeldung abschaltet (Spec 7.0.1, Task-11-
 * Brief). Bei aktivem Notzugang (FM\Notzugang::aktiv()) wird UEBERHAUPT
 * NICHTS geprueft - weder Passwort noch Wiederherstellungscode. Diese
 * Pruefung steht deshalb VOR login_schritt(), nicht als eine zusaetzliche
 * Bedingung irgendwo darin: ein POST mit richtigem Passwort darf waehrend
 * eines aktiven Notzugangs KEINE Sitzung erzeugen (Brief-Testfall).
 *
 * NOCH DAVOR (Nutzerwunsch 2026-09-05, Fund desselben Tages: eine falsch
 * geformte lizenz-matrix.txt liess den Server nicht etwa sauber ablehnen,
 * sondern mit einem Fatal Error abstuerzen - siehe FM\Lizenz::gueltig()):
 * FM\Lizenz::gueltig() muss zutreffen, sonst findet UEBERHAUPT KEINE
 * Anmeldung statt - AUSNAHMSLOS, auch nicht die des Inhabers und auch nicht
 * die ueber den Notzugang (siehe notzugang_schritt() in notzugang.php, das
 * dieselbe Pruefung unabhaengig wiederholt, weil es login_schritt() DIREKT
 * aufruft, nicht diese Funktion). Bewusst keine Ausnahme fuer den Notzugang:
 * eine ungueltige Matrix soll die Installation vollstaendig lahmlegen, nicht
 * nur die Gold-Funktionen (Nutzerentscheidung, mit dem Risiko eines
 * kompletten Aussperrens explizit abgewogen).
 *
 * notzugang.php ruft dagegen login_schritt() DIREKT auf (ueber
 * notzugang_schritt() in notzugang.php), nicht diese Funktion - dort ist die
 * Anmeldung ja gerade wieder erreichbar gemacht, nachdem
 * FM\Notzugang::pruefen() den Schluessel bestaetigt hat.
 *
 * $cfg wird an FM\Notzugang::aktiv() weitergereicht (Review-Befund 1a): steht
 * darin ausdruecklich notzugang => false, gilt der Notzugang als beendet,
 * UNABHAENGIG vom Datenbankzustand - der Ausweg fuer den Fall, dass die
 * Datenbank allein den Partner 24 Stunden aussperren wuerde, obwohl er per
 * Dateizugriff laengst zurueckgerudert hat.
 *
 * $lizenzPfad/$lizenzSignerPub32: durchgereicht an FM\Lizenz::gueltig() - wie
 * dort nur fuer Tests gedacht, die ohne die echte lizenz-matrix.txt/
 * Roots.php auskommen sollen.
 *
 * @return array ['weiter'=>string,'fehler'=>string,'sid'=>?string]
 *   weiter='gesperrt' zeigt die Kurzseite ohne Formular, weiter=
 *   'lizenz_ungueltig' eine andere - siehe login_seite_ausgeben().
 */
function login_haupt(
    PDO $pdo,
    array $post,
    array $cfg,
    ?string $sid,
    int $now,
    string $lizenzPfad = FM\Lizenz::STANDARD_PFAD,
    ?string $lizenzSignerPub32 = null
): array {
    if (!FM\Lizenz::gueltig($lizenzPfad, $lizenzSignerPub32)) {
        return array('weiter' => 'lizenz_ungueltig', 'fehler' => '', 'sid' => null);
    }
    if (FM\Notzugang::aktiv($pdo, $now, $cfg)) {
        return array('weiter' => 'gesperrt', 'fehler' => '', 'sid' => null);
    }
    return login_schritt($pdo, $post, $cfg, $sid, $now);
}

/**
 * @return array ['weiter'=>string,'fehler'=>string,'sid'=>?string]
 */
function login_schritt(PDO $pdo, array $post, array $cfg, ?string $sid, int $now): array
{
    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';

    // Zustand 1: serverseitig geprueft, nie ueber einen Parameter aus dem
    // Request - sonst koennte ein Fremder sich hier einen zweiten "ersten"
    // Nutzer anlegen. Das eingebaute Support-Konto (schema/019) steht in
    // jeder frischen Installation; deaktiviert zaehlt es nicht, sonst kaeme
    // die Ersteinrichtung nie.
    $st = $pdo->prepare("SELECT COUNT(*) FROM fm_puser WHERE LOWER(email) <> LOWER(?) OR state <> 'inactive'");
    $st->execute(array(FM\Auth::REMOTE_SUPPORT_EMAIL));
    $anzahl = (int)$st->fetchColumn();
    if ($anzahl === 0) {
        // Kein Nutzer ohne erprobten Mailweg (Task-12-Brief, woertlich:
        // "Ohne funktionierenden Mailzugang darf der Server gar nicht
        // installiert werden."). setup_schritt_mail() ist selbst
        // idempotent - ist der Versand schon erprobt, liefert sie sofort
        // 'setup_mail_ok' zurueck, OHNE eine neue Testmail zu verlangen.
        $mailErgebnis = setup_schritt_mail($pdo, $cfg, $post, $now, $herkunft);
        if ($mailErgebnis['weiter'] !== 'setup_mail_ok') {
            return $mailErgebnis;
        }
        return login_schritt_setup($pdo, $post, $cfg, $now, $herkunft);
    }

    // Zustand 3: nur, wenn eine ausstehende (pending) Sitzung vorliegt -
    // eine fertige oder unbekannte Sitzung zaehlt hier wie keine.
    if ($sid !== null && $sid !== '') {
        $chk = FM\Session::check($pdo, $sid, $now);
        if ($chk['ok'] && $chk['pending']) {
            return login_schritt_mfa($pdo, $post, $cfg, $sid, (int)$chk['user_id'], $now, $herkunft);
        }
    }

    // Zustand 2
    return login_schritt_passwort($pdo, $post, $cfg, $now, $herkunft);
}

/**
 * Prueft, ob 'sendmail' als Weg ueberhaupt eine Chance hat - NICHT per
 * PATH-Suche nach einer Datei namens "sendmail" (die koennte ganz woanders
 * liegen als das, was PHP tatsaechlich benutzt), sondern am Programm, das
 * PHPs eingebautes mail() wirklich aufruft: php.ini's sendmail_path
 * (z.B. "/usr/sbin/sendmail -t -i"). Das erste Wort ist der Programmpfad,
 * der Rest sind Optionen. Fehlt sendmail_path oder ist die Datei nicht
 * ausfuehrbar, kann mail() ohnehin nichts verschicken - Mailer::probe()
 * wuerde das zwar auch selbst melden, aber erst nach einer Testmail und
 * dem Umweg ueber den Drosselzaehler. Kein Beweis, dass der Versand
 * FUNKTIONIERT (dafuer bleibt die Testmail noetig) - nur, ob die Wahl
 * "sendmail" ueberhaupt sinnvoll ANGEBOTEN werden sollte.
 */
function sendmail_verfuegbar(): bool
{
    $pfad = ini_get('sendmail_path');
    if ($pfad === false || trim($pfad) === '') {
        return false;
    }
    $teile = preg_split('/\s+/', trim($pfad));
    $programm = $teile[0];
    return $programm !== '' && is_executable($programm);
}

// Schluessel fuer die AUSSTEHENDE Versandbestaetigung in fm_meta - getrennt
// von FM\MailConfig::META_KEY ('mail_cfg'): Dort steht nur eine ERPROBTE
// Konfiguration, nie ein Zwischenstand. Ein Kandidat, der nie bestaetigt
// wird (falsche Adresse, Partner bricht ab), darf niemals als wirksame
// Konfiguration gelten - selbst nicht kurzzeitig.
const MAIL_PENDING_META_KEY = 'mail_probe_pending';

/**
 * Laedt die ausstehende Versandbestaetigung, falls eine existiert.
 *
 * @return array|null ['code'=>string,'expires_at'=>int,'kandidat'=>array]
 */
function mail_probe_pending_laden(PDO $pdo): ?array
{
    $row = FM\Meta::get($pdo, MAIL_PENDING_META_KEY);
    if ($row === null) {
        return null;
    }
    $daten = json_decode($row, true);
    if (!is_array($daten) || !isset($daten['code'], $daten['expires_at'], $daten['kandidat'])) {
        return null;
    }
    return $daten;
}

function mail_probe_pending_speichern(PDO $pdo, array $pending): void
{
    FM\Meta::set($pdo, MAIL_PENDING_META_KEY, (string)json_encode($pending));
}

function mail_probe_pending_loeschen(PDO $pdo): void
{
    FM\Meta::loeschen($pdo, MAIL_PENDING_META_KEY);
}

/**
 * Schreibt eine neu bestaetigte admin_mail nach config.php zurueck - wird
 * AUSSCHLIESSLICH aufgerufen, nachdem der Bestaetigungscode fuer genau
 * diese Adresse stimmte (siehe setup_schritt_mail(), Klassenkommentar-
 * Nachtrag zum Aenderungsfenster).
 *
 * Ersetzt gezielt die eine Zeile per regulaerem Ausdruck, ruehrt den Rest
 * der Datei nicht an - dort stehen die privaten PKI-Schluessel dieser
 * Installation. Kein Neuschreiben der ganzen Struktur (das waere ein
 * woertliches Nachbauen von config_inhalt() aus setup.php an zweiter
 * Stelle, mit dem Risiko, dass beide auseinanderlaufen).
 *
 * Der Aufrufer hat $neueAdresse bereits gegen ' und \ geprueft (siehe
 * dort) - ohne diese beiden Zeichen ist var_export() ihrer Zeichenkette
 * immer exakt 'wert', nie eine Escape-Sequenz, und das Suchmuster kommt
 * dadurch ohne Escape-Handling im regulaeren Ausdruck selbst aus.
 *
 * $pfad ist austauschbar (Vorgabe: die echte config.php neben lib/) - fuer
 * einen Test gegen eine Wegwerfkopie, ohne die echte Datei anzufassen.
 *
 * @return bool false, wenn die Zeile nicht GENAU einmal gefunden wurde
 *   (nichts wird dann angetastet) oder die Datei nicht schreibbar ist -
 *   der Partner muesste die Adresse dann per Hand in config.php nachziehen.
 */
function config_admin_mail_aktualisieren(string $neueAdresse, ?string $pfad = null): bool
{
    if ($pfad === null) {
        $pfad = __DIR__ . '/../config.php';
    }
    $inhalt = @file_get_contents($pfad);
    if ($inhalt === false) {
        return false;
    }
    $muster    = "/'admin_mail'\\s*=>\\s*'[^']*'/";
    $ersetzung = "'admin_mail' => " . var_export($neueAdresse, true);
    $neuerInhalt = preg_replace($muster, $ersetzung, $inhalt, -1, $anzahl);
    if ($neuerInhalt === null || $anzahl !== 1) {
        return false;
    }
    return @file_put_contents($pfad, $neuerInhalt) !== false;
}

/**
 * Vorgelagerter Schritt der Ersteinrichtung (Task-12-Brief): ohne erprobten
 * Mailweg entsteht KEIN Konto. Wird bei JEDEM Request aufgerufen, solange
 * fm_puser leer ist (login_schritt()) - deshalb selbst idempotent: Ist der
 * Versand schon erprobt (FM\MailConfig::load()['probed_ok']), liefert diese
 * Funktion SOFORT 'setup_mail_ok' zurueck, OHNE eine neue Testmail zu
 * verschicken ("einmal, nicht jedes Mal" - Task-12-Brief).
 *
 * $cfg ist die komplette config.php-Struktur. admin_mail LIESST sich von
 * dort, ist aber ueber $eingabe['admin_mail_neu'] korrigierbar (Partner-
 * Nachtrag: ein Tippfehler beim Einrichten liess sich sonst nur per
 * FTP-Zugriff auf config.php beheben). Die Aenderung wird NIE sofort
 * uebernommen, sondern erst nach geglueckter Codebestaetigung dorthin
 * zurueckgeschrieben (config_admin_mail_aktualisieren(), unten beim
 * bestaetigten Zweig) - vorher bleibt config.php die Wahrheit.
 *
 * DAS IST TROTZDEM NUR IN EINEM ENGEN FENSTER SICHER: Diese Funktion laeuft
 * unauthentifiziert (kein Konto existiert noch). Waere die Adresse frei
 * aenderbar UND eine erfolgreiche Bestaetigung dauerhaft wirksam, koennte
 * in genau diesem Fenster jeder Fremde, der die Seite erreicht, admin_mail
 * auf ein eigenes Postfach umbiegen, den Code dort empfangen und sich zum
 * ersten (Inhaber-)Konto machen. Der Schutz davor ist strukturell, nicht
 * eine zusaetzliche Pruefung hier: login_schritt() ruft diese Funktion
 * AUSSCHLIESSLICH auf, solange fm_puser leer ist (Zustand 1, siehe dort),
 * und der Zweig oben liefert sofort 'setup_mail_ok', sobald probed_ok
 * einmal gesetzt ist - eine Aenderung ist also nur moeglich, solange
 * WEDER ein Konto existiert NOCH je ein Versand bestaetigt wurde. Nach der
 * ersten erfolgreichen Bestaetigung (typischerweise Minuten nach der
 * Installation) ist dieses Fenster fuer immer zu.
 *
 * Der Partner waehlt den Mailweg SELBST, ueber das eigene Feld $eingabe['weg']
 * ('sendmail'|'smtp') - NICHT danach erschlossen, ob smtp_host gefuellt ist.
 * Ein Server, auf dem sendmail funktionieren SOLL, aber nicht funktioniert,
 * muss eine Fehlermeldung geben duerfen, statt still auf einen Weg zu
 * rutschen, den niemand gewaehlt hat.
 *
 * $prober ist austauschbar (Vorgabe: FM\Mailer::probe()) - dasselbe Muster
 * wie $prober in settings.php (settings_mail_probe()) und $sender in
 * login_mail_code_senden().
 *
 * @return array ['weiter'=>string,'fehler'=>string,'sid'=>null,'admin_mail'=>string,
 *   'sendmail_verfuegbar'?=>bool]
 *   weiter='setup_kein_mail' (config.php ohne admin_mail, TERMINAL - kein
 *   Formular), 'setup_mail' (Auswahl/Formular zeigen, ggf. mit Fehler -
 *   'sendmail_verfuegbar' steht NUR hier, login_seite_ausgeben() zeigt die
 *   Weg-Auswahl nur, wenn es true ist, sonst direkt das SMTP-Formular),
 *   'setup_mail_code' (die Testmail ging technisch raus, WARTET auf den
 *   4-stelligen Code daraus - siehe Klassenkommentar-Nachtrag unten),
 *   'setup_mail_ok' (Code bestaetigt - NIE an login_seite_ausgeben()
 *   gereicht, login_schritt() faellt stattdessen sofort zu
 *   login_schritt_setup() durch).
 *
 * NACHTRAG (Partner-Feedback): Ein technisch GEGLUECKTER Versand beweist
 * nicht, dass admin_mail stimmt - mail()/SMTP nehmen eine vertippte, aber
 * syntaktisch gueltige Adresse anstandslos an. Deshalb setzt eine
 * geglueckte Probe nicht mehr sofort probed_ok=true, sondern erzeugt einen
 * 4-stelligen Code, schickt ihn MIT der Testmail und legt ihn unter
 * MAIL_PENDING_META_KEY ab (eigener fm_meta-Schluessel, siehe dort: ein
 * unbestaetigter Kandidat darf nie als wirksame Konfiguration gelten).
 * Erst die korrekte Eingabe dieses Codes (unten, gedrosselt wie ein
 * Anmeldeversuch - 10.000 moegliche Codes waeren sonst in Minuten
 * durchprobiert) macht die Konfiguration wirksam. Ein "zurueck" im Feld
 * $eingabe verwirft den Kandidaten wieder, falls die Mail nie ankommt.
 */
function setup_schritt_mail(PDO $pdo, array $cfg, array $eingabe, int $now, string $herkunft = '', ?callable $prober = null): array
{
    $adminMail = isset($cfg['admin_mail']) ? trim((string)$cfg['admin_mail']) : '';
    if ($adminMail === '' || filter_var($adminMail, FILTER_VALIDATE_EMAIL) === false) {
        return array('weiter' => 'setup_kein_mail', 'fehler' => '', 'sid' => null, 'admin_mail' => '');
    }

    $mailCfg = FM\MailConfig::load($pdo);
    if (!empty($mailCfg['probed_ok'])) {
        return array('weiter' => 'setup_mail_ok', 'fehler' => '', 'sid' => null, 'admin_mail' => $adminMail);
    }

    // Einmal berechnet, in JEDE 'setup_mail'-Antwort dieser Funktion
    // gereicht - login_seite_ausgeben() entscheidet danach, ob es ueberhaupt
    // eine Auswahl zeigt oder direkt das SMTP-Formular.
    $sendmailOk = sendmail_verfuegbar();

    // Steht eine Bestaetigung aus (Testmail schon raus, Code noch nicht
    // eingegeben)? Dann entscheidet DIESER Zweig, nicht die Weg-Auswahl
    // weiter unten - die wuerde sonst bei jedem Klick eine neue Testmail
    // ausloesen, waehrend der Partner noch auf die erste wartet.
    $pending = mail_probe_pending_laden($pdo);
    if ($pending !== null) {
        // Die Adresse, an die DIESER Kandidat tatsaechlich ging - kann von
        // config.php abweichen, wenn sie beim Absenden geaendert wurde.
        // Fehlt sie (aeltere Datensaetze vor diesem Feld), faellt es auf
        // die config.php-Adresse zurueck.
        $pendingMail = (isset($pending['admin_mail']) && (string)$pending['admin_mail'] !== '')
            ? (string)$pending['admin_mail'] : $adminMail;

        if (!empty($eingabe['zurueck'])) {
            // Die Mail kam nie an, oder die Adresse/der Zugang war falsch -
            // der Partner will es mit anderen Angaben erneut versuchen.
            mail_probe_pending_loeschen($pdo);
            return array(
                'weiter' => 'setup_mail', 'fehler' => '', 'sid' => null,
                'admin_mail' => $adminMail, 'sendmail_verfuegbar' => $sendmailOk,
            );
        }

        if ((int)$pending['expires_at'] <= $now) {
            mail_probe_pending_loeschen($pdo);
            return array(
                'weiter' => 'setup_mail',
                'fehler' => FM\Lang::t('login.fehler.code_abgelaufen'),
                'sid' => null, 'admin_mail' => $adminMail, 'sendmail_verfuegbar' => $sendmailOk,
            );
        }

        $codeEingabe = isset($eingabe['code']) ? trim((string)$eingabe['code']) : '';
        if ($codeEingabe === '') {
            // Kein Versuch - nur die Eingabe des Codes anzeigen.
            return array('weiter' => 'setup_mail_code', 'fehler' => '', 'sid' => null, 'admin_mail' => $pendingMail);
        }

        // Gedrosselt wie ein Anmeldeversuch, eigener Schluessel: 10.000
        // moegliche vierstellige Codes sind ohne Bremse in Minuten
        // durchprobiert.
        $codeDrosselSchluessel = 'setup:mail:code';
        if ($herkunft !== '') {
            $tc = FM\Auth::throttleCheck($pdo, $codeDrosselSchluessel, $herkunft, $now);
            if (!empty($tc['blocked'])) {
                return array(
                    'weiter' => 'setup_mail_code',
                    'fehler' => FM\Lang::t('login.fehler.zu_viele_versuche_moment'),
                    'sid' => null, 'admin_mail' => $pendingMail,
                );
            }
            FM\Auth::recordTry($pdo, $codeDrosselSchluessel, $herkunft, $now);
        }

        if (!hash_equals((string)$pending['code'], $codeEingabe)) {
            return array(
                'weiter' => 'setup_mail_code', 'fehler' => FM\Lang::t('login.fehler.code_falsch'),
                'sid' => null, 'admin_mail' => $pendingMail,
            );
        }

        // Bestaetigt: JETZT erst wird der Kandidat zur wirksamen Konfiguration.
        $gespeichert = $pending['kandidat'];
        $gespeichert['probed_ok'] = true;
        FM\MailConfig::persist($pdo, $gespeichert);

        // Wurde die Adresse gegenueber config.php geaendert, ist SIE jetzt
        // bewiesen erreichbar - genau der richtige (und einzig sichere)
        // Zeitpunkt, sie dorthin zurueckzuschreiben (siehe Klassenkommentar-
        // Nachtrag oben). Schlaegt das Schreiben fehl (kein Schreibrecht),
        // bleibt config.php beim alten Wert - der Mailweg ist trotzdem
        // erprobt und wirksam, nur die Adresse fuer KUENFTIGE kritische
        // Mails (Notzugang) muesste dann per Hand nachgezogen werden.
        if ($pendingMail !== '' && $pendingMail !== $adminMail) {
            config_admin_mail_aktualisieren($pendingMail);
        }

        mail_probe_pending_loeschen($pdo);
        return array('weiter' => 'setup_mail_ok', 'fehler' => '', 'sid' => null, 'admin_mail' => $pendingMail);
    }

    $weg = isset($eingabe['weg']) ? (string)$eingabe['weg'] : '';
    if ($weg !== 'sendmail' && $weg !== 'smtp') {
        // Kein Versuch - nur die Auswahl anzeigen (z.B. der erste Aufruf).
        return array(
            'weiter' => 'setup_mail', 'fehler' => '', 'sid' => null,
            'admin_mail' => $adminMail, 'sendmail_verfuegbar' => $sendmailOk,
        );
    }

    // Die Zieladresse fuer DIESEN Versuch - config.php, es sei denn, der
    // Partner hat sie ueber "Ändern" korrigiert. Erst nach geglueckter
    // Codebestaetigung wird sie dauerhaft (siehe oben) - bis dahin nur die
    // Adresse dieses einen Versuchs.
    $zielMail = $adminMail;
    $adminMailNeu = isset($eingabe['admin_mail_neu']) ? trim((string)$eingabe['admin_mail_neu']) : '';
    if ($adminMailNeu !== '') {
        // ' und \ ausgeschlossen, nicht nur FILTER_VALIDATE_EMAIL: RFC 5322
        // erlaubt beides technisch im lokalen Teil, aber
        // config_admin_mail_aktualisieren() ersetzt eine einfache
        // var_export()-Zeichenkette per reguraerem Ausdruck - lieber eine
        // in der Praxis nie gebrauchte Adresse ablehnen als eine defekte
        // config.php riskieren.
        if (filter_var($adminMailNeu, FILTER_VALIDATE_EMAIL) === false
            || strpos($adminMailNeu, "'") !== false || strpos($adminMailNeu, '\\') !== false) {
            return array(
                'weiter' => 'setup_mail', 'fehler' => FM\Lang::t('login.fehler.email_ungueltig'),
                'sid' => null, 'admin_mail' => $adminMail, 'sendmail_verfuegbar' => $sendmailOk,
            );
        }
        $zielMail = $adminMailNeu;
    }

    if ($weg === 'sendmail') {
        $mailerCfg   = array('weg' => 'sendmail', 'from' => $zielMail);
        $gespeichert = array(
            'from' => $zielMail, 'smtp_host' => '', 'smtp_port' => 25,
            'smtp_user' => '', 'smtp_pass' => '',
            'weg' => 'sendmail', 'smtp_verschluesselung' => '',
        );
    } else {
        $host = isset($eingabe['smtp_host']) ? trim((string)$eingabe['smtp_host']) : '';
        if ($host === '') {
            return array(
                'weiter' => 'setup_mail', 'fehler' => FM\Lang::t('login.fehler.smtp_host_fehlt'),
                'sid' => null, 'admin_mail' => $zielMail, 'sendmail_verfuegbar' => $sendmailOk,
            );
        }
        $port = isset($eingabe['smtp_port']) && is_numeric($eingabe['smtp_port']) ? (int)$eingabe['smtp_port'] : 25;
        $user = isset($eingabe['smtp_user']) ? trim((string)$eingabe['smtp_user']) : '';
        $pass = isset($eingabe['smtp_pass']) ? (string)$eingabe['smtp_pass'] : '';
        $vers = isset($eingabe['smtp_verschluesselung']) ? (string)$eingabe['smtp_verschluesselung'] : 'starttls';

        $mailerCfg = array('weg' => 'smtp', 'smtp' => array(
            'host' => $host, 'port' => $port, 'user' => $user, 'pass' => $pass,
            'verschluesselung' => $vers, 'from' => $zielMail,
        ));
        $gespeichert = array(
            'from' => $zielMail, 'smtp_host' => $host, 'smtp_port' => $port,
            'smtp_user' => $user, 'smtp_pass' => $pass,
            'weg' => 'smtp', 'smtp_verschluesselung' => $vers,
        );
    }

    // Gedrosselt wie ein Anmeldeversuch (Reviewbefund 4). Solange fm_puser
    // leer ist, erreicht diese Stelle JEDER unangemeldet - und bei weg=smtp
    // baut sie eine ausgehende Verbindung zu einem frei waehlbaren Host und
    // Port auf. Ungedrosselt ist das ein Portscanner, den der Server fuer
    // einen Fremden ausfuehrt, und ein Weg, seine IP fuer Verbindungsversuche
    // zu benutzen. Das Zeitfenster ist kurz (nur bis zum ersten Nutzer), aber
    // es ist genau das Fenster, in dem der Server unbeaufsichtigt steht.
    //
    // Derselbe Zaehler wie bei der Anmeldung, mit eigenem Schluessel und
    // getrennt nach Herkunft: Ein Fremder, der die Drosselung ausloest, darf
    // den Partner nicht an seiner eigenen Installation hindern (Ruling V12).
    $drosselSchluessel = 'setup:mail';
    if ($herkunft !== '') {
        $t = FM\Auth::throttleCheck($pdo, $drosselSchluessel, $herkunft, $now);
        if (!empty($t['blocked'])) {
            return array(
                'weiter' => 'setup_mail',
                'fehler' => FM\Lang::t('login.fehler.zu_viele_versuche_moment'),
                'sid' => null, 'admin_mail' => $zielMail, 'sendmail_verfuegbar' => $sendmailOk,
            );
        }
        FM\Auth::recordTry($pdo, $drosselSchluessel, $herkunft, $now);
    }

    // Der Code entsteht VOR dem Versand, damit er mit in die Mail kann -
    // vier Stellen, wie ein PIN, nicht kryptografisch stark: er schuetzt vor
    // einer vertippten Adresse, nicht vor einem Angreifer (der braesse sich
    // ohnehin an der Drosselung unten die Zaehne aus).
    $code = str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);

    // Testmail an die Zieladresse - AUF BEIDEN WEGEN (Task-12-Brief: auch
    // sendmail wird erprobt, nicht nur der SMTP-Zugang - ein Hoster mit
    // abgeschaltetem mail() faellt sonst erst beim ersten Anmeldecode auf).
    $lauf = ($prober !== null) ? $prober : array('FM\\Mailer', 'probe');
    $baseUrl = isset($cfg['base_url']) ? (string)$cfg['base_url'] : '';
    $res  = call_user_func($lauf, $mailerCfg, $zielMail, $code, $baseUrl, FM\MailConfig::partnerName($pdo));

    if (empty($res['ok'])) {
        $grund  = (isset($res['error']) && (string)$res['error'] !== '') ? (string)$res['error'] : '';
        $fehler = ($grund !== '')
            ? FM\Lang::t('login.fehler.testmail_fehlgeschlagen_grund', $zielMail, $grund)
            : FM\Lang::t('login.fehler.testmail_fehlgeschlagen', $zielMail);
        return array(
            'weiter' => 'setup_mail', 'fehler' => $fehler, 'sid' => null,
            'admin_mail' => $zielMail, 'sendmail_verfuegbar' => $sendmailOk,
        );
    }

    // NUR technisch geglueckt - ob die Adresse tatsaechlich stimmt, zeigt
    // erst die Eingabe des Codes (Partner-Feedback: ein angenommener
    // Versand kann trotzdem an eine vertippte Adresse gegangen sein).
    // Deshalb hier NOCH KEIN probed_ok, nur der Kandidat als Wartezustand -
    // admin_mail traegt die Zieladresse mit, damit eine spaetere
    // Bestaetigung weiss, welche Adresse sie ggf. nach config.php
    // zurueckschreiben muss.
    mail_probe_pending_speichern($pdo, array(
        'code' => $code,
        'expires_at' => $now + 900,
        'kandidat' => $gespeichert,
        'admin_mail' => $zielMail,
    ));

    return array('weiter' => 'setup_mail_code', 'fehler' => '', 'sid' => null, 'admin_mail' => $zielMail);
}

function login_schritt_setup(PDO $pdo, array $post, array $cfg, int $now, string $herkunft): array
{
    $email        = isset($post['email']) ? (string)$post['email'] : '';
    $passwort     = isset($post['passwort']) ? (string)$post['passwort'] : '';
    $wiederholung = isset($post['passwort_wiederholen']) ? (string)$post['passwort_wiederholen'] : '';
    if ($email === '' || $passwort === '') {
        // Kein Versuch - nur das Formular fuer die Ersteinrichtung zeigen.
        // Die E-Mail-Adresse wird mit der gerade bestaetigten
        // Administrator-Adresse vorbelegt (Partner-Wunsch) - nur ein
        // Vorschlag, das Feld bleibt aenderbar. FM\MailConfig::load() ist
        // hier zuverlaessiger als config.php: traegt die tatsaechlich
        // erprobte Adresse, auch wenn ein Schreibversuch nach config.php
        // (config_admin_mail_aktualisieren()) mangels Schreibrecht
        // scheiterte.
        $mailCfg   = FM\MailConfig::load($pdo);
        $vorschlag = isset($mailCfg['from']) ? (string)$mailCfg['from'] : '';
        return array('weiter' => 'setup', 'fehler' => '', 'sid' => null, 'admin_mail' => $vorschlag);
    }

    // Serverseitig geprueft, nicht nur im Skript unten (Partner-Wunsch: die
    // beiden Symbole sind Anzeige, keine Sicherung - ohne JavaScript liesse
    // sich sonst ein abweichendes Feld unbemerkt absenden).
    if ($passwort !== $wiederholung) {
        return array('weiter' => 'setup', 'fehler' => FM\Lang::t('login.fehler.passwoerter_verschieden'), 'sid' => null);
    }

    // Der erste Nutzer ist immer Inhaber (Spec 7.0.2) - er entsteht hier, wo
    // es noch niemanden gibt, der ihm eine Rolle geben koennte. Fest im Code,
    // NIEMALS aus $post gelesen: ein POST-Feld 'rolle' waere sonst der
    // einzige ungesicherte Weg, mit dem sich ein erster Zugang eine andere
    // Rolle als Inhaber geben liesse.
    $r = FM\Auth::createUser($pdo, $email, $passwort, 'inhaber', $now, '', $cfg);
    if (!$r['ok']) {
        $fehler = ($r['error'] === 'passwort_zu_kurz')
            ? FM\Lang::t('login.fehler.passwort_zu_kurz', FM\Auth::MIN_LEN)
            : FM\Lang::t('login.fehler.einrichtung_fehlgeschlagen');
        return array('weiter' => 'setup', 'fehler' => $fehler, 'sid' => null);
    }

    $wer = array('id' => $r['id'], 'email' => $email, 'herkunft' => $herkunft);
    FM\Audit::log($pdo, $wer, 'setup', '', '', $now);

    // Der erste Nutzer hat noch keinen zweiten Faktor - die Sitzung ist
    // sofort vollwertig.
    $sidNeu = FM\Session::start($pdo, (int)$r['id'], $herkunft, false, $now);
    return array('weiter' => 'fleet', 'fehler' => '', 'sid' => $sidNeu);
}

function login_schritt_passwort(PDO $pdo, array $post, array $cfg, int $now, string $herkunft): array
{
    $email    = isset($post['email']) ? (string)$post['email'] : '';
    $passwort = isset($post['passwort']) ? (string)$post['passwort'] : '';
    if ($email === '' || $passwort === '') {
        // Kein Versuch - nur die Anmeldeseite zeigen (z.B. der erste Aufruf).
        return array('weiter' => 'login', 'fehler' => '', 'sid' => null);
    }

    $r = FM\Auth::verify($pdo, $email, $passwort, $herkunft, $now);
    if (!$r['ok']) {
        $wer = array('email' => $email, 'herkunft' => $herkunft);
        if ($r['reason'] === 'throttled') {
            FM\Audit::log($pdo, $wer, 'login_throttled', '', '', $now);
            return array('weiter' => 'login', 'fehler' => FM\Lang::t('login.fehler.zu_viele_versuche_kurz'), 'sid' => null);
        }
        FM\Audit::log($pdo, $wer, 'login_fail', '', '', $now);
        return array('weiter' => 'login', 'fehler' => FM\Lang::t('login.fehler.email_oder_passwort_falsch'), 'sid' => null);
    }

    $user   = $r['user'];
    $wer    = array('id' => $user['id'], 'email' => $user['email'], 'herkunft' => $herkunft);
    $hatMfa = isset($user['mfa_typ']) && $user['mfa_typ'] !== '';

    $sidNeu = FM\Session::start($pdo, (int)$user['id'], $herkunft, $hatMfa, $now);

    if (!$hatMfa) {
        FM\Audit::log($pdo, $wer, 'login_ok', '', '', $now);
        return array('weiter' => 'fleet', 'fehler' => '', 'sid' => $sidNeu);
    }

    FM\Audit::log($pdo, $wer, 'login_pending', '', (string)$user['mfa_typ'], $now);

    if ($user['mfa_typ'] === 'email') {
        // Den vollstaendigen (nicht maskierten) Datensatz braucht nur der
        // Mailversand - Auth::userById() hat mfa_mail bereits, aber holen
        // wir ihn hier konsistent ueber denselben Weg wie im MFA-Schritt.
        $roh = login_user_roh($pdo, (int)$user['id']);
        login_mail_code_senden($pdo, $cfg, $roh, $sidNeu, $now);
    }

    return array('weiter' => 'mfa', 'fehler' => '', 'sid' => $sidNeu);
}

function login_schritt_mfa(PDO $pdo, array $post, array $cfg, string $sid, int $userId, int $now, string $herkunft): array
{
    $user = login_user_roh($pdo, $userId);
    if (empty($user)) {
        // Nutzer zwischenzeitlich verschwunden - zurueck auf Los.
        return array('weiter' => 'login', 'fehler' => '', 'sid' => null);
    }

    $eingabe = isset($post['code']) ? trim((string)$post['code']) : '';
    if ($eingabe === '') {
        // Kein Versuch - nur die Eingabeseite fuer den zweiten Faktor zeigen.
        return array('weiter' => 'mfa', 'fehler' => '', 'sid' => $sid);
    }

    $wer = array('id' => (int)$user['id'], 'email' => (string)$user['email'], 'herkunft' => $herkunft);

    // Derselbe Drosselmechanismus wie beim Passwort (Ruling U1: VOR jeder
    // Pruefung entscheiden, nicht danach), unter einem eigenen Schluessel -
    // 'mfa:'.email statt email - damit sich Passwort- und Faktor-Versuche
    // in fm_login_try nicht vermischen. TOTP hat sonst keine eigene Bremse:
    // sechs Stellen mit einem Schritt Toleranz sind drei von einer Million
    // moegliche Codes je Zeitfenster, und ein neues Fenster alle 30 Sekunden
    // macht daraus bei genug Versuchen eine ernsthafte Trefferchance. Ein
    // Wiederherstellungscode waere ohne diese Bremse ebenso erratbar.
    $mfaSchluessel = 'mfa:' . (string)$user['email'];
    $throt = FM\Auth::throttleCheck($pdo, $mfaSchluessel, $herkunft, $now);
    if ($throt['blocked']) {
        FM\Audit::log($pdo, $wer, 'mfa_throttled', '', '', $now);
        return array('weiter' => 'mfa', 'fehler' => FM\Lang::t('login.fehler.zu_viele_versuche_kurz'), 'sid' => $sid);
    }

    $ok = false;
    if ($user['mfa_typ'] === 'totp' && !empty($user['totp_secret'])) {
        $ok = FM\Totp::check((string)$user['totp_secret'], $eingabe, $now);
    } elseif ($user['mfa_typ'] === 'email') {
        $ok = login_mail_code_pruefen($pdo, $sid, $eingabe, $now);
    }

    // Ein Wiederherstellungscode wirkt unabhaengig vom gewaehlten zweiten
    // Faktor - er ist genau fuer den Fall gedacht, dass dieser nicht mehr
    // erreichbar ist (Telefon verloren, Mailversand kaputt).
    if (!$ok) {
        $ok = login_recovery_pruefen($pdo, $user, $eingabe);
    }

    if (!$ok) {
        FM\Auth::recordTry($pdo, $mfaSchluessel, $herkunft, $now);
        FM\Audit::log($pdo, $wer, 'mfa_fail', '', '', $now);
        return array('weiter' => 'mfa', 'fehler' => FM\Lang::t('login.fehler.code_falsch_oder_abgelaufen'), 'sid' => $sid);
    }

    // Erfolgreicher zweiter Faktor loescht den Zaehler - wie bei
    // Auth::verify() beim richtigen Passwort.
    FM\Auth::clearTries($pdo, $mfaSchluessel, $herkunft);
    FM\Session::promote($pdo, $sid, $now);
    FM\Audit::log($pdo, $wer, 'login_ok', '', '', $now);
    return array('weiter' => 'fleet', 'fehler' => '', 'sid' => $sid);
}

// Liefert die vollstaendige Nutzerzeile inklusive der geheimen Felder
// (totp_secret, recovery, mfa_mail) - Auth::userById() entfernt diese
// bewusst (sanitize()), hier werden sie aber gebraucht.
function login_user_roh(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT * FROM fm_puser WHERE id = ?');
    $st->execute(array($id));
    $row = $st->fetch();
    return $row ? $row : array();
}

// Wiederherstellungscodes stehen als Hash, durch Komma getrennt, in
// fm_puser.recovery (siehe schema/007_ui.sql). Ein verbrauchter wird
// GELEERT, nicht entfernt, damit die Zahl der verbleibenden ablesbar
// bleibt.
function login_recovery_pruefen(PDO $pdo, array $user, string $eingabe): bool
{
    if ($eingabe === '' || empty($user['recovery'])) {
        return false;
    }
    $hash  = hash('sha256', $eingabe);
    $teile = explode(',', (string)$user['recovery']);
    foreach ($teile as $i => $h) {
        $h = trim($h);
        if ($h === '') {
            continue;
        }
        if (hash_equals($h, $hash)) {
            $teile[$i] = '';
            $pdo->prepare('UPDATE fm_puser SET recovery = ? WHERE id = ?')
                ->execute(array(implode(',', $teile), (int)$user['id']));
            return true;
        }
    }
    return false;
}

// E-Mail-Einmalcode: steht in FM\Mailcode (Serveroptimierung M35).
function login_mail_code_senden(PDO $pdo, array $cfg, array $user, string $sid, int $now, ?callable $sender = null): void
{
    FM\Mailcode::senden($pdo, $cfg, $user, $sid, $now, $sender);
}

function login_mail_code_pruefen(PDO $pdo, string $sid, string $eingabe, int $now): bool
{
    return FM\Mailcode::pruefen($pdo, $sid, $eingabe, $now);
}

// Baut die Anmeldeseite fuer einen der drei Zustaende. Reine Ausgabe, keine
// Entscheidung - die steht vollstaendig in login_schritt() und ist dort
// geprueft. JEDER Wert von aussen (Fehlermeldung, eingegebene E-Mail,
// $formAction) geht durch Layout::esc().
//
// $formAction: wohin die Formulare posten. Vorgabe 'login.php' - notzugang.php
// uebergibt stattdessen 'notzugang.php?k=<Schluessel>', damit der Schluessel
// ueber ALLE Schritte hinweg mitgefuehrt wird (sonst wuerde spaetestens der
// zweite Faktor an FM\Notzugang::pruefen() scheitern, weil der Parameter im
// zweiten POST fehlt). Genau DESHALB wird hier nichts kopiert, sondern
// dieselbe Funktion mit einem anderen Ziel aufgerufen (Task-11-Brief).
// Die Statussymbol-Anzeige fuer Passwort/Wiederholung (frueher
// login_passwort_pruefung_skript() hier lokal) lebt jetzt in
// FM\Ui\Layout::passwortPruefungSkript() - das Bearbeiten-Popup der
// Nutzerverwaltung und das globale "Mein Konto"-Popup (Ui\Layout::head(),
// Nutzerwunsch 2026-09-05) brauchen dieselbe Anzeige ausserhalb von
// login.php.

function login_seite_ausgeben(array $ergebnis, array $post, string $formAction = 'login.php'): void
{
    $fehler = FM\Ui\Layout::esc($ergebnis['fehler']);
    $email  = isset($post['email']) ? FM\Ui\Layout::esc((string)$post['email']) : '';
    $action = FM\Ui\Layout::esc($formAction);

    echo '<!DOCTYPE html>' . "\n";
    echo '<html lang="' . FM\Ui\Layout::esc(FM\Lang::aktuell()) . '">' . "\n<head>\n";
    echo '<meta charset="utf-8">' . "\n";
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    echo FM\Ui\Layout::faviconLink();
    echo '<title>' . FM\Ui\Layout::esc(FM\Lang::t('login.titel')) . '</title>' . "\n";
    echo '<link rel="stylesheet" href="assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '">' . "\n";
    echo "</head>\n<body>\n";
    echo '<main class="fm-main fm-main-login">' . "\n";
    // Nutzerwunsch 2026-09-06: das Server-Logo gross links neben der
    // Anmeldebox. Eigenstaendiger Geschwisterknoten VOR der Karte, kein
    // umschliessendes Element - .fm-main-login ist schon ein Flex-Container
    // (justify-content:center), der die beiden nebeneinander zentriert;
    // keine der drei fruehen Rueckkehrstellen unten muss dadurch einen
    // zusaetzlichen Tag schliessen.
    echo '<div class="fm-login-logo">' . FM\Ui\Layout::iconSvg(140) . '</div>' . "\n";
    // Die 80%-Hoehe laesst sich nicht per CSS-Prozent zum Kartennachbarn
    // ausdruecken (siehe Kommentar bei .fm-login-logo in fm.css) - ein
    // knappes Skript setzt Hoehe und Breite der Logo-Box deshalb explizit,
    // gleich bei jedem Laden und bei einer Fenstergroessenaenderung.
    echo '<script>(function(){function s(){var l=document.querySelector(".fm-login-logo"),c=document.querySelector(".fm-login-card");if(!l||!c){return;}var h=Math.round(c.offsetHeight*0.8);l.style.height=h+"px";l.style.width=h+"px";}window.addEventListener("load",s);window.addEventListener("resize",s);})();</script>' . "\n";
    echo '<div class="fm-card fm-login-card">' . "\n";
    echo FM\Ui\Layout::sprachumschalter($formAction);

    if ($fehler !== '') {
        echo '<div class="fm-banner fm-banner-danger">' . $fehler . '</div>' . "\n";
    }

    if ($ergebnis['weiter'] === 'lizenz_ungueltig') {
        // Anders als 'gesperrt' (Notzugang, absichtlich vage) ist das hier
        // ein Betriebsproblem des Servers selbst, kein sicherheitskritischer
        // Zustand, der vor einem Angreifer verborgen werden muesste -
        // deshalb konkret genug, dass der Betreiber weiss, wo er nachsehen
        // muss.
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.nicht_moeglich_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('login.lizenz_ungueltig_text')) . '</p>' . "\n";
        echo '</div>' . "\n" . FM\Ui\Layout::foot();
        return;
    }

    if ($ergebnis['weiter'] === 'gesperrt') {
        // Notzugang aktiv: eine kurze Seite OHNE Formular - nicht gedrosselt
        // (es gibt nichts zu drosseln), und OHNE Hinweis auf den Notzugang
        // selbst (Brief: "nichts zu raten"). Ein Fremder, der login.php
        // waehrend eines aktiven Notzugangs aufruft, soll nicht erfahren,
        // WARUM sich nichts anmelden laesst.
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.nicht_moeglich_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('login.gesperrt_text')) . '</p>' . "\n";
        echo '</div>' . "\n" . FM\Ui\Layout::foot();
        return;
    }

    if ($ergebnis['weiter'] === 'setup_kein_mail') {
        // TERMINAL - kein Formular, kein Weg weiter: admin_mail gehoert
        // ausschliesslich in config.php (Task-12-Brief), nicht in ein
        // Feld dieser Oberflaeche.
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.einrichten_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Lang::t('login.setup_kein_mail_text') . '</p>' . "\n";
        echo '</div>' . "\n" . FM\Ui\Layout::foot();
        return;
    }

    if ($ergebnis['weiter'] === 'setup_mail') {
        $adminMail  = isset($ergebnis['admin_mail']) ? FM\Ui\Layout::esc((string)$ergebnis['admin_mail']) : '';
        $sendmailOk = !empty($ergebnis['sendmail_verfuegbar']);
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.einrichten_titel')) . '</h1>' . "\n";
        if ($sendmailOk) {
            echo '<p>' . FM\Lang::t('login.setup_mail_sendmail_ok_text') . '</p>' . "\n";
        } else {
            echo '<p>' . FM\Lang::t('login.setup_mail_kein_sendmail_text') . '</p>' . "\n";
        }
        echo '<form method="post" action="' . $action . '">' . "\n";

        // "Ändern" oeffnet ein Eingabefeld fuer die Zieladresse - siehe
        // setup_schritt_mail()-Klassenkommentar, warum das erst NACH
        // Bestaetigung des Codes dauerhaft nach config.php zurueckgeschrieben
        // wird und bis dahin nur diesen einen Versuch betrifft.
        echo '<p id="fm-mail-zeile">' . FM\Ui\Layout::esc(FM\Lang::t('login.testmail_geht_an')) . ' <strong>' . $adminMail . '</strong> '
            . '<button type="button" id="fm-mail-aendern-knopf" class="fm-btn-ghost">' . FM\Ui\Layout::esc(FM\Lang::t('login.aendern_knopf')) . '</button></p>' . "\n";
        echo '<div id="fm-mail-aendern-feld" hidden>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.andere_email_label'))
            . '<input type="email" name="admin_mail_neu" id="fm-mail-neu" value="' . $adminMail . '"></label>' . "\n";
        echo '</div>' . "\n";
        echo '<script>(function () {' . "\n";
        echo '  var zeile = document.getElementById("fm-mail-zeile");' . "\n";
        echo '  var knopf = document.getElementById("fm-mail-aendern-knopf");' . "\n";
        echo '  var feld  = document.getElementById("fm-mail-aendern-feld");' . "\n";
        echo '  var eingabe = document.getElementById("fm-mail-neu");' . "\n";
        echo '  knopf.addEventListener("click", function () {' . "\n";
        echo '    zeile.hidden = true;' . "\n";
        echo '    feld.hidden = false;' . "\n";
        echo '    eingabe.focus();' . "\n";
        echo '  });' . "\n";
        echo '})();</script>' . "\n";

        // Die Auswahl gibt es nur, wenn sendmail ueberhaupt eine Chance hat -
        // sonst waere sie eine Option, die immer scheitert (Partner-Wunsch).
        if ($sendmailOk) {
            echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.mailversand_label')) . '<select id="fm-mailweg-auswahl">' . "\n";
            echo '<option value="sendmail">' . FM\Ui\Layout::esc(FM\Lang::t('login.option_sendmail')) . '</option>' . "\n";
            echo '<option value="smtp">' . FM\Ui\Layout::esc(FM\Lang::t('login.option_smtp')) . '</option>' . "\n";
            echo '</select></label>' . "\n";
        }

        // Ohne sendmail steht das SMTP-Formular von Anfang an offen; mit
        // sendmail beginnt es versteckt und das Skript unten blendet es erst
        // bei Auswahl "SMTP-Zugang" ein - ohne JavaScript bliebe es sichtbar
        // (kein <noscript>-Sonderfall noetig, "hidden" wirkt nur zusammen mit
        // dem Skript, das es setzt).
        echo '<fieldset id="fm-smtp-felder"' . ($sendmailOk ? ' hidden' : '') . '>' . "\n";
        echo '<legend>' . FM\Ui\Layout::esc(FM\Lang::t('login.option_smtp')) . '</legend>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_host')) . '<input type="text" name="smtp_host"></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_port')) . '<input type="number" name="smtp_port" value="25"></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_benutzer')) . '<input type="text" name="smtp_user"></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_passwort')) . '<input type="password" name="smtp_pass" autocomplete="new-password"></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_verschluesselung')) . '<select name="smtp_verschluesselung">' . "\n";
        echo '<option value="starttls">' . FM\Ui\Layout::esc(FM\Lang::t('login.option_starttls')) . '</option>' . "\n";
        echo '<option value="ssl">' . FM\Ui\Layout::esc(FM\Lang::t('login.option_ssl')) . '</option>' . "\n";
        echo '<option value="keine">' . FM\Ui\Layout::esc(FM\Lang::t('login.option_keine')) . '</option>' . "\n";
        echo '</select></label>' . "\n";
        echo '</fieldset>' . "\n";

        if ($sendmailOk) {
            $textSmtp     = FM\Lang::t('login.knopf_smtp_testen');
            $textSendmail = FM\Lang::t('login.knopf_sendmail_testen');
            echo '<input type="hidden" name="weg" id="fm-weg-feld" value="sendmail">' . "\n";
            echo '<button type="submit" id="fm-mail-absenden">' . FM\Ui\Layout::esc($textSendmail) . '</button>' . "\n";
            // Reines Anzeige-Verhalten, keine Sicherheitsentscheidung - die
            // trifft weiterhin ausschliesslich der Server anhand des Feldes
            // "weg" (siehe setup_schritt_mail()-Dokblock). Die beiden Texte
            // kommen ueber json_encode() ins Skript - eine Uebersetzung mit
            // einem Anfuehrungszeichen darin wuerde sonst das Inline-Skript
            // zerschneiden.
            echo '<script>(function () {' . "\n";
            echo '  var textSmtp = ' . json_encode($textSmtp, JSON_UNESCAPED_UNICODE) . ';' . "\n";
            echo '  var textSendmail = ' . json_encode($textSendmail, JSON_UNESCAPED_UNICODE) . ';' . "\n";
            echo '  var auswahl = document.getElementById("fm-mailweg-auswahl");' . "\n";
            echo '  var felder  = document.getElementById("fm-smtp-felder");' . "\n";
            echo '  var wegFeld = document.getElementById("fm-weg-feld");' . "\n";
            echo '  var knopf   = document.getElementById("fm-mail-absenden");' . "\n";
            echo '  function aktualisieren() {' . "\n";
            echo '    var istSmtp = auswahl.value === "smtp";' . "\n";
            echo '    felder.hidden = !istSmtp;' . "\n";
            echo '    wegFeld.value = auswahl.value;' . "\n";
            echo '    knopf.textContent = istSmtp ? textSmtp : textSendmail;' . "\n";
            echo '  }' . "\n";
            echo '  auswahl.addEventListener("change", aktualisieren);' . "\n";
            echo '  aktualisieren();' . "\n";
            echo '})();</script>' . "\n";
        } else {
            echo '<input type="hidden" name="weg" value="smtp">' . "\n";
            echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('login.knopf_smtp_testen')) . '</button>' . "\n";
        }
        echo '</form>' . "\n";
    } elseif ($ergebnis['weiter'] === 'setup_mail_code') {
        $adminMail = isset($ergebnis['admin_mail']) ? FM\Ui\Layout::esc((string)$ergebnis['admin_mail']) : '';
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.einrichten_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Lang::t('login.mail_code_text', $adminMail) . '</p>' . "\n";
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('login.spam_hinweis')) . '</p>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.bestaetigungscode_label')) . '<input type="text" name="code" inputmode="numeric" '
            . 'pattern="[0-9]{4}" maxlength="4" autocomplete="one-time-code" required autofocus></label>' . "\n";
        echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.bestaetigen')) . '</button>' . "\n";
        echo '</form>' . "\n";
        // Eigenes Formular, absichtlich OHNE das required-Codefeld - sonst
        // bloeckte die Browser-eigene Formularpruefung diesen Klick, solange
        // das Codefeld leer ist.
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<input type="hidden" name="zurueck" value="1">' . "\n";
        echo '<button type="submit" class="fm-btn fm-btn-danger">' . FM\Ui\Layout::esc(FM\Lang::t('login.keine_mail_knopf')) . '</button>' . "\n";
        echo '</form>' . "\n";
    } elseif ($ergebnis['weiter'] === 'setup') {
        // $post['email'] gewinnt, sobald der Partner selbst etwas eingegeben
        // hat (z.B. nach einem Fehler weiter unten) - erst wenn das Feld
        // wirklich leer ist, zeigt sich der Vorschlag aus der gerade
        // bestaetigten Administrator-Adresse. Nur vorbelegt, nicht fest:
        // das Eingabefeld bleibt ein ganz normales <input>.
        $emailVorschlag = ($email !== '')
            ? $email
            : (isset($ergebnis['admin_mail']) ? FM\Ui\Layout::esc((string)$ergebnis['admin_mail']) : '');
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.einrichten_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('login.setup_intro_text')) . '</p>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_email')) . '<input type="email" name="email" value="' . $emailVorschlag . '" required></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_passwort_mind', FM\Auth::MIN_LEN))
            . '<span class="fm-eingabe-mit-status">'
            . '<input type="password" id="fm-passwort" name="passwort" autocomplete="new-password" required>'
            . '<span class="fm-status-icon" aria-hidden="true"></span>'
            . '</span></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('kopf.passwort_wiederholen'))
            . '<span class="fm-eingabe-mit-status">'
            . '<input type="password" id="fm-passwort-wdh" name="passwort_wiederholen" autocomplete="new-password" required>'
            . '<span class="fm-status-icon" aria-hidden="true"></span>'
            . '</span></label>' . "\n";
        echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('login.knopf_konto_anlegen')) . '</button>' . "\n";
        echo '</form>' . "\n";
        echo FM\Ui\Layout::passwortPruefungSkript('fm-passwort', 'fm-passwort-wdh', FM\Auth::MIN_LEN);
    } elseif ($ergebnis['weiter'] === 'mfa') {
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.mfa_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('login.mfa_hinweis')) . '</p>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_code')) . '<input type="text" name="code" autocomplete="one-time-code" required autofocus></label>' . "\n";
        echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.bestaetigen')) . '</button>' . "\n";
        echo '</form>' . "\n";
    } else {
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.anmeldung_titel')) . '</h1>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_email')) . '<input type="email" name="email" value="' . $email . '" required autofocus></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_passwort')) . '<input type="password" name="passwort" autocomplete="current-password" required></label>' . "\n";
        echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('login.anmelden_knopf')) . '</button>' . "\n";
        echo '</form>' . "\n";
        // Nur auf der echten Anmeldeseite, NICHT waehrend eines Notzugangs
        // (formAction dort 'notzugang.php?k=...') - passwort-vergessen.php
        // prueft FM\Notzugang::aktiv() unabhaengig und wuerde waehrend einer
        // aktiven Episode ohnehin ablehnen; der Link waere dort eine
        // Sackgasse.
        // Praefix-Vergleich, kein Gleichheitstest: seit dem next-Parameter der
        // Chart-Freigabe lautet $formAction auch "login.php?next=share.php?t=..."
        // Ein exakter Vergleich liess den Link bei JEDEM Login ueber einen
        // Freigabe-Link verschwinden - wer dann sein Passwort nicht wusste,
        // sass fest. Der Notzugang ("notzugang.php?k=...") faellt weiterhin
        // heraus, er faengt nicht mit "login.php" an.
        if (strpos($formAction, 'login.php') === 0) {
            echo '<p class="fm-form-help"><a href="passwort-vergessen.php">'
                . FM\Ui\Layout::esc(FM\Lang::t('login.passwort_vergessen_link')) . '</a></p>' . "\n";
        }
    }

    echo '</div>' . "\n";
    echo FM\Ui\Layout::foot();
}

// Setzt das Sitzungscookie nach einer Anmeldung - gemeinsam fuer login.php
// UND notzugang.php (Review-Befund 4: dieser sicherheitsrelevante Block war
// in notzugang.php zuvor kopiert statt geteilt; wer an den Cookie-Flags
// etwas aendert - Secure, HttpOnly, SameSite -, aendert es sonst an einer
// Stelle und uebersieht die andere).
function login_cookie_setzen(string $sid): void
{
    // Secure nur bei TLS setzen - sonst kommt das Cookie ueber eine
    // Testinstallation per HTTP gar nicht erst an (Spec 7.0.1).
    $secure = isset($_SERVER['HTTPS']);
    setcookie(FM\Ui\Layout::SID_COOKIE, $sid, array(
        'expires'  => time() + FM\Session::MAX_LIFE,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => $secure,
    ));
}

// Schliesst eine Anmeldeserie ab: Cookie bei Bedarf, Weiterleitung bei
// Erfolg (dann ohne Rueckkehr) - ebenfalls gemeinsam fuer login.php UND
// notzugang.php (Review-Befund 4).
function login_abschliessen(array $ergebnis, ?string $next = null): void
{
    if ($ergebnis['sid'] !== null) {
        login_cookie_setzen($ergebnis['sid']);
    }
    if ($ergebnis['weiter'] === 'fleet') {
        // $next ist relativ zur Serverwurzel (Format "share.php?t=...", siehe
        // login_next_validieren()) - login.php selbst liegt aber in ui/, ein
        // Redirect dorthin braucht deshalb das '../'-Praefix. Ohne next bleibt
        // es beim bisherigen Ziel index.php (liegt im selben Verzeichnis wie
        // login.php, kein Praefix noetig).
        header('Location: ' . ($next !== null ? '../' . $next : 'index.php'));
        exit;
    }
}

/**
 * Validiert den next-Parameter gegen ein striktes Vollmuster - die gesamte
 * Absicherung gegen einen offenen Redirect. NICHTS ausser genau diesem
 * Format wird je akzeptiert.
 */
function login_next_validieren($roh): ?string
{
    if (!is_string($roh)) {
        return null;
    }
    // Token seit dem Typ-Praefix (FM\ChartFreigabe::TYP) 49 statt 48 Zeichen:
    // ein fuehrender Kleinbuchstabe plus die 48 Hex-Zeichen.
    return (preg_match('/^share\.php\?t=[a-z][0-9a-f]{48}$/D', $roh) === 1) ? $roh : null;
}

// ============================================================
// HTTP-Hauptteil. FM_LOGIN_NUR_FUNKTIONEN wird VOR dem Laden dieser Datei
// gesetzt, damit nur die Funktionsdefinitionen geladen werden, ohne dass
// header()/setcookie()/exit mitlaufen - von Testlaeufern (siehe
// tests/php/t_45_login.php) UND von notzugang.php, das login_schritt()
// und login_seite_ausgeben() unveraendert wiederverwendet, statt eine
// zweite Fassung der Anmeldelogik zu bauen (Task-11-Brief).
// ============================================================
if (!defined('FM_LOGIN_NUR_FUNKTIONEN')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    // Ausloesung nur ueber config.php (Spec 7.0.1) - siehe FM\Notzugang und
    // login_haupt(). ausloesen() ist idempotent und selbst ratenbegrenzt,
    // ein Aufruf bei jedem Request ist deshalb unbedenklich.
    if (!empty($cfg['notzugang'])) {
        FM\Notzugang::ausloesen($pdo, $cfg, time());
    }

    // next: WEITERLEITUNG NACH ERFOLGREICHEM LOGIN, ausschliesslich fuer
    // share.php-Freigabe-Links (Rueckkehr nach einem erzwungenen Login).
    // Striktes Vollmuster ist die GESAMTE Absicherung gegen einen offenen
    // Redirect - kein anderer Wert wird je akzeptiert.
    $next = login_next_validieren(isset($_GET['next']) ? $_GET['next'] : null);

    $sidCookie = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : null;
    $ergebnis  = login_haupt($pdo, $_POST, $cfg, $sidCookie, time());

    login_abschliessen($ergebnis, $next);

    $formAction = $next !== null ? ('login.php?next=' . rawurlencode($next)) : 'login.php';
    login_seite_ausgeben($ergebnis, $_POST, $formAction);
    exit;
}
