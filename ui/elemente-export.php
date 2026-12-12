<?php
// Download der Bausteindaten zum Anhaengen an die Mail (Spec
// 2026-09-21-elementdatei, Abschnitt 6): Ist der Bericht zu lang fuer eine
// mailto:-Adresse, traegt die Mail nur den Hinweis und der Browser laedt
// diese Datei.
//
// NUR LESEND, deshalb GET und kein CSRF-Merkzeichen: Der Endpunkt aendert
// nichts, und ein CSRF-Schutz sichert Aenderungen, nicht Lesezugriffe.
// Anmeldung und Rolle (Administrator und hoeher) gelten unveraendert -
// dieselbe Schranke wie beim Banner selbst.
//
// Geliefert wird GENAU derselbe Bericht wie in der Mail (eine gemeinsame
// Funktion, FM\Ui\ElementBanner::auswahl() + ::bericht()): nur Typ, Art,
// Live-Namen und Messdatum, keine Anlagenkennung, kein Bausteinname, keine
// Seriennummer.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
// 'json', anders als bei den uebrigen Downloads (download.php,
// dokumentation.php): Deren Nutzlast ist ein ZIP oder ein PDF, und eine
// HTML-Fehlerseite ist dort das einzig Lesbare, was noch geht. Hier IST die
// Nutzlast JSON - eine HTML-Seite unter dem Namen elements_custom_*.json
// waere weder lesbar noch das, was Content-Type verspricht.
FM\ErrorHandler::install('json');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'B64', 'Ed', 'Auth', 'Session', 'Rollen', 'Lizenz', 'Lang', 'Audit',
               'Elementkatalog', 'Chart', 'ChartProjekt', 'ChartKatalog', 'ElementAnalyse') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';

/**
 * @return array{ok:bool,code:string,json:string,name:string}
 */
function elemente_export_entscheiden(
    PDO $pdo,
    array $cfg,
    array $chk,
    array $user,
    string $methode,
    int $now
): array {
    $leer = array('ok' => false, 'code' => '', 'json' => '', 'name' => '');

    if ($methode !== 'GET' && $methode !== 'HEAD') {
        $leer['code'] = 'methode';
        return $leer;
    }
    if (!FM\Ui\Layout::sessionOk($chk)) {
        $leer['code'] = 'sitzung';
        return $leer;
    }
    if (!FM\Ui\ElementBanner::rolleReicht($user, $pdo)) {
        $leer['code'] = 'berechtigung';
        return $leer;
    }

    $eintraege = FM\Ui\ElementBanner::auswahl($cfg, $now);
    // Wie beim Backup-Download (ui/download.php): der Audit-Eintrag steht
    // VOR der Auslieferung, und erst NACH der Rechtepruefung - ein
    // abgewiesener Versuch soll nicht wie ein ausgelieferter Download in
    // der Spur stehen. Im Detail nur die Anzahl der Typen.
    FM\Audit::log($pdo, $user, 'elemente_export', '', (string)count($eintraege), $now);

    return array(
        'ok'   => true,
        'code' => '',
        'json' => FM\Ui\ElementBanner::berichtJson(FM\Ui\ElementBanner::bericht($eintraege)),
        'name' => FM\Ui\ElementBanner::dateiname($now),
    );
}

/** HTTP-Status zu einem Antwortcode - eigene Funktion, damit sie pruefbar ist. */
function elemente_export_status(string $code): int
{
    switch ($code) {
        case '':
            return 200;
        case 'methode':
            return 405;
        case 'sitzung':
            return 401;
        default:
            return 403;
    }
}

if (!defined('FM_ELEMENTE_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $sid = FM\Ui\Layout::sid();
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);

    $user = array();
    if (!empty($chk['ok']) && !empty($chk['user_id'])) {
        $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
        // Fuer FM\Audit::log(), wie in download.php/dokumentation.php.
        $user['herkunft'] = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    }

    $methode = isset($_SERVER['REQUEST_METHOD']) ? (string)$_SERVER['REQUEST_METHOD'] : '';
    $erg = elemente_export_entscheiden($pdo, $cfg, $chk, $user, $methode, $now);

    if (!$erg['ok']) {
        if ($erg['code'] === 'methode') {
            // HEAD ist erlaubt (siehe unten) und gehoert deshalb in die Liste.
            header('Allow: GET, HEAD');
        }
        http_response_code(elemente_export_status($erg['code']));
        exit;
    }

    // Der Dateiname entsteht ausschliesslich aus einem Datum (siehe
    // ElementBanner::dateiname()) - es gibt darin nichts zu maskieren, und
    // damit auch keinen Weg, ueber Content-Disposition eine zweite
    // Kopfzeile unterzuschieben.
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $erg['name'] . '"');
    header('Content-Length: ' . strlen($erg['json']));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($methode !== 'HEAD') {
        echo $erg['json'];
    }
    exit;
}
