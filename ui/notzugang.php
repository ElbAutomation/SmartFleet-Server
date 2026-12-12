<?php
// Notzugang: der Weg zurueck in den Server, wenn ein verteilter Rateangriff
// den Partner aus seinem eigenen Server aussperrt (Spec 7.0.1, Task-11-
// Brief). Siehe server/lib/Notzugang.php fuer den vollstaendigen Ablauf und
// die Begruendung jeder Entscheidung - dieser sicherheitskritische Teil der
// Partner-UI ist der Weg, der am ehesten missbraucht wird, deshalb dort
// bewusst ausfuehrlich dokumentiert.
//
// notzugang.php?k=<64 Hex-Zeichen> zeigt bei einem gueltigen Schluessel die
// GENAU GLEICHE Anmeldung wie login.php - Passwort und zweiter Faktor
// bleiben verlangt, die URL ERSETZT die Anmeldung nicht (Unterschied zu
// WordPress' Recovery Mode, wo der Link die Anmeldung ersetzt und ein
// abgefangener Link genuegt). Deshalb wird login_schritt() aus login.php
// UNVERAENDERT wiederverwendet (ueber FM_LOGIN_NUR_FUNKTIONEN, dasselbe
// Muster, das auch tests/php/t_45_login.php benutzt), statt eine zweite
// Fassung der Anmeldelogik zu bauen.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG: kein Autoloader - jede hier DIREKT benutzte Klasse wird explizit
// geladen (siehe login.php). Auth/Totp/Mailer/MailConfig kommen zusaetzlich
// ueber das require_once von login.php weiter unten (dessen eigene
// Ladeliste) - die hier direkt referenzierten (Config, Db, Session,
// Notzugang, Audit) stehen TROTZDEM hier noch einmal, damit dieses Skript
// nicht unbemerkt von der Ladeliste eines anderen Skripts abhaengt. Genau
// das war die Ursache des stillen Fehlers in t_11_sync.php (siehe
// CLAUDE.md).
foreach (array('Config', 'Db', 'Session', 'Notzugang', 'Audit', 'Lizenz') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

// login.php nur die Funktionsdefinitionen entnehmen (login_schritt(),
// login_seite_ausgeben(), ...), ohne dass dessen eigener HTTP-Hauptteil
// mitlaeuft.
if (!defined('FM_LOGIN_NUR_FUNKTIONEN')) {
    define('FM_LOGIN_NUR_FUNKTIONEN', true);
}
require_once __DIR__ . '/login.php';

// Kein "use" - siehe login.php: alle oeffentlichen Skripte schreiben die
// Klassen voll qualifiziert, damit es an jeder Stelle gleich aussieht.

/**
 * Die Antwort auf einen falschen, abgelaufenen oder fehlenden Schluessel -
 * ABSICHTLICH IDENTISCH mit der auf eine unbekannte Seite (Brief, viertes
 * von vier Dingen, die leicht falsch gemacht werden). Kein "Schluessel
 * abgelaufen", kein Hinweis auf "Notzugang" - das wuerde einem Angreifer
 * bestaetigen, die richtige Stelle gefunden zu haben. Reine Funktion (kein
 * Datenbankzugriff, kein header()/exit) - wie login_seite_ausgeben(), damit
 * sie ohne HTTP testbar ist.
 */
function notzugang_unbekannte_seite(): string
{
    return "<!DOCTYPE html>\n<html><head><title>404 Not Found</title></head>"
        . "<body><h1>Not Found</h1><p>The requested URL was not found on this server.</p></body></html>\n";
}

/**
 * Verarbeitet EINEN Request, dessen Schluessel bereits als gueltig geprueft
 * wurde (FM\Notzugang::pruefen()) - Audit-Eintrag ZUERST (Review-Befund 2:
 * ohne ihn stehen fuer eine Anmeldung ueber den Notzugang nur dieselben
 * login_ok/login_pending-Eintraege wie bei einer normalen Anmeldung, und die
 * Frage "kam der Zugriff ueber den normalen Weg oder ueber den Notzugang?"
 * laesst sich im Nachhinein nicht mehr beantworten - genau die Frage, die
 * man nach einem Zwischenfall stellt. Eine EIGENE Aktion
 * 'notzugang_zugriff', nicht nur ein Detail an einer bestehenden - danach
 * dieselbe login_schritt()-Logik wie login.php, UNVERAENDERT, siehe
 * Klassenkommentar oben.
 *
 * Reine Funktion bezueglich HTTP (kein header()/setcookie()/exit) - wie
 * login_haupt() in login.php, deshalb ohne echten HTTP-Request testbar.
 *
 * FM\Lizenz::gueltig() wird HIER UNABHAENGIG erneut geprueft, NACH dem
 * Audit-Eintrag (der haelt fest, dass der gueltige Schluessel benutzt wurde -
 * unabhaengig davon, ob die anschliessende Anmeldung gelingt), aber VOR
 * login_schritt() - der Notzugang ruft login_haupt() bewusst nicht auf
 * (siehe dessen Klassenkommentar), muesste die Pruefung also sonst gar
 * nicht durchlaufen. Nutzerentscheidung 2026-09-05: eine ungueltige
 * Lizenzmatrix sperrt AUSNAHMSLOS jede Anmeldung, auch den Notzugang, der
 * sonst genau der Weg zurueck waere.
 *
 * @return array ['weiter'=>string,'fehler'=>string,'sid'=>?string]
 */
function notzugang_schritt(
    PDO $pdo,
    array $post,
    array $cfg,
    ?string $sid,
    string $herkunft,
    int $now,
    string $lizenzPfad = FM\Lizenz::STANDARD_PFAD,
    ?string $lizenzSignerPub32 = null
): array {
    $email = isset($post['email']) ? (string)$post['email'] : '';
    FM\Audit::log($pdo, array('email' => $email, 'herkunft' => $herkunft), 'notzugang_zugriff', '', '', $now);

    if (!FM\Lizenz::gueltig($lizenzPfad, $lizenzSignerPub32)) {
        return array('weiter' => 'lizenz_ungueltig', 'fehler' => '', 'sid' => null);
    }

    return login_schritt($pdo, $post, $cfg, $sid, $now);
}

// ============================================================
// HTTP-Hauptteil. FM_NOTZUGANG_TESTMODUS wird vom Testlaeufer VOR dem Laden
// dieser Datei gesetzt, damit er nur die Funktionsdefinition oben bekommt.
// ============================================================
if (!defined('FM_NOTZUGANG_TESTMODUS')) {
    // So frueh wie moeglich, vor JEDER Ausgabe - siehe Klassenkommentar
    // FM\Notzugang: ohne den Header truege jeder Klick auf einen externen
    // Link auf dieser Seite den Schluessel im Referer nach draussen. Gilt
    // fuer BEIDE Antworten dieses Skripts (unbekannte Seite UND echte
    // Anmeldung), deshalb VOR der Schluesselpruefung gesetzt.
    header('Referrer-Policy: no-referrer');

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $now = time();

    $key = isset($_GET['k']) ? (string)$_GET['k'] : '';

    if (!FM\Notzugang::pruefen($pdo, $key, $now)) {
        http_response_code(404);
        echo notzugang_unbekannte_seite();
        exit;
    }

    // Ab hier exakt derselbe Ablauf wie login.php's HTTP-Hauptteil - mit
    // einer anderen Formular-Aktion, damit der Schluessel ueber ALLE Schritte
    // (Passwort, dann ggf. der zweite Faktor) mitgefuehrt wird. Ohne das
    // wuerde spaetestens der zweite Schritt an FM\Notzugang::pruefen()
    // scheitern, weil der Parameter im zweiten POST fehlt.
    $formAction = 'notzugang.php?k=' . rawurlencode($key);
    $herkunft   = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';

    $sidCookie = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : null;

    // notzugang_schritt() (oben) - NICHT login_haupt(): der Notzugang hat die
    // Anmeldung ja gerade wieder erreichbar gemacht (siehe login_haupt() in
    // login.php). Ein zweiter FM\Notzugang::aktiv()-Check hier wuerde sich
    // selbst aussperren, weil aktiv() waehrend eines gueltigen Zugriffs
    // natuerlich true liefert.
    $ergebnis = notzugang_schritt($pdo, $_POST, $cfg, $sidCookie, $herkunft, $now);

    // Cookie und Weiterleitung: dieselbe, geteilte Funktion wie login.php
    // (Review-Befund 4) - kein zweiter, unabhaengig gepflegter Cookie-Block.
    login_abschliessen($ergebnis);

    login_seite_ausgeben($ergebnis, $_POST, $formAction);
    exit;
}
