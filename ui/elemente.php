<?php
// Ja/Nein des Banners "Neue Bausteindaten" (Spec 2026-09-21-elementdatei,
// Abschnitt 6). Duenne HTTP-Verkabelung um elemente_entscheiden(); die
// gesamte Entscheidung steht in dieser einen Funktion, damit Rolle, CSRF,
// Methode und der Schreibfehlschlag einzeln pruefbar sind.
//
// Aufruf: POST, Rumpf JSON {"aktion":"ja"|"nein"}, Header X-CSRF-Token.
// Antwort: JSON {ok, code, data}. Bei "ja" traegt data die fertige
// mailto:-Adresse und das Kennzeichen, ob zusaetzlich die Datei
// heruntergeladen werden muss (elemente-export.php).
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
// 'json', nicht 'html' wie sonst in ui/: Dieser Endpunkt wird
// ausschliesslich per fetch() aus fm.js gerufen und antwortet nur JSON -
// eine HTML-Fehlerseite waere fuer den Aufrufer genauso unlesbar wie ein
// JSON-Klumpen fuer einen Menschen im Browser (siehe ErrorHandler).
FM\ErrorHandler::install('json');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG: kein Autoloader - jede benutzte Klasse wird ausdruecklich geladen.
foreach (array('Config', 'Db', 'B64', 'Ed', 'Auth', 'Session', 'Rollen', 'Lizenz', 'Lang', 'Audit',
               'Elementkatalog', 'Chart', 'ChartProjekt', 'ChartKatalog', 'ElementAnalyse', 'Version',
               'MailConfig', 'Mailer') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Anfrage.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';

/**
 * Die ganze Entscheidung an einer Stelle.
 *
 * Reihenfolge: Methode, Sitzung, CSRF, Rolle, Aktion. Die billigen
 * Pruefungen zuerst (dieselbe Regel wie bei der Request-Signatur des
 * Agenten), und die Rolle VOR jedem Dateizugriff.
 *
 * "ja" vermerkt die Eintraege als gemeldet und verschickt den Bericht ueber
 * den Mailversand des Servers; scheitert der, liefert es die mailto:-Adresse
 * als Rueckfall. "vorschau" liefert den Text dieser Mail. Liefert
 * ElementAnalyse::alsGemeldet() null, liess sich der Vermerk NICHT
 * schreiben - dann gibt es keine Mail, sondern einen Fehler. Sonst hielte
 * der Partner eine abgeschickte Mail fuer erledigt, waehrend der Banner
 * beim naechsten Seitenaufruf unveraendert wieder dasteht (oder,
 * schlimmer, das Gegenteil: er verschwaende und nichts waere vermerkt).
 *
 * "nein" laesst die Eintraege unangetastet - sie werden weiter ausgewertet
 * (Spec 6) - und merkt sich nur den Fingerabdruck der abgelehnten Menge.
 * Kommt spaeter ein Typ dazu, aendert sich der Fingerabdruck und der
 * Banner erscheint erneut.
 *
 * @return array{ok:bool,code:string,data:array}
 */
function elemente_entscheiden(
    PDO $pdo,
    array $cfg,
    array $chk,
    array $user,
    string $methode,
    string $csrf,
    string $csrfIst,
    string $aktion,
    int $now,
    ?callable $sender = null
): array {
    $leer = array('ok' => false, 'code' => '', 'data' => array());

    if ($methode !== 'POST') {
        $leer['code'] = 'methode';
        return $leer;
    }
    if (!FM\Ui\Layout::sessionOk($chk)) {
        $leer['code'] = 'sitzung';
        return $leer;
    }
    if (!FM\Ui\Layout::csrfGleich($csrf, $csrfIst)) {
        $leer['code'] = 'csrf';
        return $leer;
    }
    if (!FM\Ui\ElementBanner::rolleReicht($user, $pdo)) {
        $leer['code'] = 'berechtigung';
        return $leer;
    }
    if ($aktion !== 'ja' && $aktion !== 'nein' && $aktion !== 'vorschau') {
        $leer['code'] = 'ungueltig';
        return $leer;
    }

    if ($aktion === 'vorschau') {
        // "Inhalt anzeigen": genau die Mail, die "Ja" verschicken wuerde -
        // dieselbe Auswahl, derselbe Text. Aendert nichts, kein Audit.
        $eintraege = FM\Ui\ElementBanner::auswahl($cfg, $now);
        if (count($eintraege) === 0) {
            $leer['code'] = 'leer';
            return $leer;
        }
        $m = FM\Ui\ElementBanner::serverMail($cfg, $eintraege);
        return array('ok' => true, 'code' => '', 'data' => array(
            'text' => FM\Lang::t('elemente.vorschau_an', $m['an']) . "\n"
                . FM\Lang::t('elemente.vorschau_betreff', $m['betreff']) . "\n\n" . $m['text'],
        ));
    }

    if ($aktion === 'nein') {
        // Die EINTRAEGE, nicht nur ihre Namen: Der Merker traegt den Inhalt
        // mit, damit eine spaeter nachgereichte echte Messung den Banner
        // zurueckbringt (siehe ElementBanner::hash()).
        $offen = FM\ElementAnalyse::ungemeldet($cfg);
        $typen = array_keys($offen);
        // Wie ueberall in dieser Oberflaeche steht der Audit-Eintrag VOR der
        // Wirkung. Im Detail nur die ANZAHL - die Typkennungen gehoeren so
        // wenig ins Ereignisprotokoll wie in die Mail.
        FM\Audit::log($pdo, $user, 'elemente_abgelehnt', '', (string)count($typen), $now);
        if (!FM\Ui\ElementBanner::abgelehntSetzen($pdo, FM\Ui\ElementBanner::hash($offen), count($typen), $now)) {
            $leer['code'] = 'schreibfehler';
            return $leer;
        }
        return array('ok' => true, 'code' => '', 'data' => array());
    }

    // Die Warteschlange ERNEUT pruefen: Zwischen dem Aufbau der Seite und
    // diesem Klick koennen Minuten liegen, und ein Poll in dieser Zeit reiht
    // neue Typen ein. Dann ist die Analyse nicht mehr abgeschlossen (Spec 6:
    // "kein Typ der Anlage wartet mehr auf Analyse"), und ein jetzt
    // gesendeter Bericht waere ein halber. Nichts wird vermerkt - der
    // Partner kann es spaeter erneut versuchen.
    if (!FM\ElementAnalyse::abgeschlossen($pdo)) {
        $leer['code'] = 'nicht_abgeschlossen';
        return $leer;
    }

    // Die Mail wird aus derselben Auswahl gebaut, die elemente-export.php
    // liefert (ungemeldet plus heute gemeldet) - sonst haetten Mailtext und
    // Anhang verschiedene Staende.
    $eintraege = FM\Ui\ElementBanner::auswahl($cfg, $now);
    if (count($eintraege) === 0) {
        $leer['code'] = 'leer';
        return $leer;
    }
    $offen = FM\ElementAnalyse::ungemeldet($cfg);
    if (count($offen) === 0) {
        // Dieser Aufruf hat selbst nichts beizutragen: Die Auswahl besteht
        // ausschliesslich aus Eintraegen, die HEUTE schon gemeldet wurden.
        // Dann gibt es keine zweite Mail - sonst schickte jeder Klick
        // denselben Bericht erneut. Die Datei zum Anhaengen liefert
        // elemente-export.php weiterhin.
        $leer['code'] = 'bereits_gemeldet';
        return $leer;
    }

    $typen = array();
    foreach (array_keys($offen) as $t) {
        $typen[] = (string)$t;
    }
    FM\Audit::log($pdo, $user, 'elemente_gemeldet', '', (string)count($typen), $now);

    $vermerkt = FM\ElementAnalyse::alsGemeldet($cfg, $typen, $now);
    if ($vermerkt === null) {
        $leer['code'] = 'schreibfehler';
        return $leer;
    }
    if ($vermerkt === 0) {
        // Null Vermerke, obwohl es eben noch ungemeldete Eintraege gab. Zwei
        // Ursachen sind denkbar, und sie sind nicht gleichwertig:
        //
        //   - Ein zweiter Administrator war im selben Moment schneller.
        //     Dann sind die Eintraege jetzt vermerkt, nur eben nicht von
        //     uns - die Mail ist trotzdem richtig, dieser Aufruf hatte
        //     schliesslich selbst etwas beizutragen.
        //   - alsGemeldet() hat die Typen nicht wiedererkannt (eine
        //     Normalisierung, die auseinandergelaufen ist). Dann steht die
        //     Menge noch da, und eine Mail waere die schlimmste Antwort:
        //     Der Partner haelt es fuer erledigt, der Banner kommt wieder.
        //
        // Unterschieden wird an der Wirkung, nicht an der Vermutung.
        if (count(FM\ElementAnalyse::ungemeldet($cfg)) > 0) {
            $leer['code'] = 'schreibfehler';
            return $leer;
        }
    }

    // Erst der Vermerk (oben), dann der Versand: So bleibt "nicht
    // vermerkt" gleichbedeutend mit "nichts gesendet" (fehler_schreibfehler).
    // Der Server schickt den Bericht selbst, ueber denselben Mailweg wie
    // Alarme und Notzugang (Nutzerentscheidung 2026-10-31) - ohne
    // Laengengrenze und ohne Datei zum Anhaengen.
    $m = FM\Ui\ElementBanner::serverMail($cfg, $eintraege);
    $versand = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
    $ergebnis = call_user_func($versand, FM\MailConfig::effective($pdo, $cfg), $m['an'], $m['betreff'], $m['text']);
    if (is_array($ergebnis) && !empty($ergebnis['ok'])) {
        return array('ok' => true, 'code' => '', 'data' => array('gesendet' => true, 'an' => $m['an']));
    }
    $grund = (is_array($ergebnis) && isset($ergebnis['error']) && is_string($ergebnis['error'])) ? $ergebnis['error'] : '';

    // Rueckfall: der bisherige Weg ueber das Mailprogramm. Zu lang fuer eine
    // Adresse, traegt die Mail nur den Hinweis, und das Skript laedt die
    // Datei zum Anhaengen herunter.
    $version = FM\Version::aktuell();
    $mailto  = FM\Ui\ElementBanner::mailto(
        $m['an'], $m['betreff'], FM\Ui\ElementBanner::mailText(
            $version, FM\Ui\ElementBanner::berichtJson(FM\Ui\ElementBanner::bericht($eintraege))
        )
    );
    $export = false;
    if (strlen($mailto) > FM\Ui\ElementBanner::MAILTO_MAX) {
        $export = true;
        $mailto = FM\Ui\ElementBanner::mailto(
            $m['an'], $m['betreff'], FM\Ui\ElementBanner::mailText(
                $version, FM\Lang::t('elemente.mail_hinweis', FM\Ui\ElementBanner::dateiname($now))
            )
        );
    }

    return array('ok' => true, 'code' => '', 'data' => array(
        'gesendet' => false, 'grund' => $grund, 'mailto' => $mailto, 'export' => $export,
    ));
}

/**
 * HTTP-Status zu einem Antwortcode. Eigene Funktion statt eines switch im
 * HTTP-Block, damit die Zuordnung pruefbar ist - ein Endpunkt, der einen
 * Fehler mit 200 quittiert, faellt sonst niemandem auf.
 *
 * csrf und berechtigung teilen sich 403; nicht_abgeschlossen und
 * bereits_gemeldet sind 409 (Konflikt: die Lage hat sich geaendert, die
 * Anfrage war nicht falsch).
 */
function elemente_status(string $code): int
{
    switch ($code) {
        case '':
            return 200;
        case 'methode':
            return 405;
        case 'sitzung':
            return 401;
        case 'csrf':
        case 'berechtigung':
            return 403;
        case 'nicht_abgeschlossen':
        case 'bereits_gemeldet':
            return 409;
        case 'schreibfehler':
            return 500;
        default:
            return 400;
    }
}

if (!defined('FM_ELEMENTE_TESTMODUS')) {
    FM\Ui\Anfrage::jsonKopf();

    $methode = isset($_SERVER['REQUEST_METHOD']) ? (string)$_SERVER['REQUEST_METHOD'] : '';
    if ($methode !== 'POST') {
        header('Allow: POST');
    }

    $req    = FM\Ui\Anfrage::jsonRumpf(8192);
    $aktion = (is_array($req) && isset($req['aktion']) && is_string($req['aktion'])) ? $req['aktion'] : '';

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $sid = FM\Ui\Layout::sid();
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);

    $user = array();
    if (!empty($chk['ok']) && !empty($chk['user_id'])) {
        $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
        // Dasselbe Feld wie in download.php/dokumentation.php: FM\Audit::log()
        // liest 'id', 'email' und 'herkunft' aus DIESEM Datensatz.
        $user['herkunft'] = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    }

    $csrfIst = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string)$_SERVER['HTTP_X_CSRF_TOKEN'] : '';
    $erg = elemente_entscheiden(
        $pdo, $cfg, $chk, $user, $methode,
        FM\Ui\Layout::csrfToken($sid), $csrfIst, $aktion, $now
    );

    FM\Ui\Anfrage::antworten(elemente_status($erg['ok'] ? '' : $erg['code']), $erg);
}
