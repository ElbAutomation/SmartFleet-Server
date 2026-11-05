<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';

FM\ErrorHandler::install('json');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'B64', 'Ed', 'Auth', 'Session', 'Rollen', 'Lizenz', 'Lang', 'Audit',
               'Elementkatalog', 'Chart', 'ChartProjekt', 'ChartKatalog', 'ElementAnalyse', 'Version',
               'MailConfig', 'Mailer') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Anfrage.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';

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

        $offen = FM\ElementAnalyse::ungemeldet($cfg);
        $typen = array_keys($offen);

        FM\Audit::log($pdo, $user, 'elemente_abgelehnt', '', (string)count($typen), $now);
        if (!FM\Ui\ElementBanner::abgelehntSetzen($pdo, FM\Ui\ElementBanner::hash($offen), count($typen), $now)) {
            $leer['code'] = 'schreibfehler';
            return $leer;
        }
        return array('ok' => true, 'code' => '', 'data' => array());
    }

    if (!FM\ElementAnalyse::abgeschlossen($pdo)) {
        $leer['code'] = 'nicht_abgeschlossen';
        return $leer;
    }

    $eintraege = FM\Ui\ElementBanner::auswahl($cfg, $now);
    if (count($eintraege) === 0) {
        $leer['code'] = 'leer';
        return $leer;
    }
    $offen = FM\ElementAnalyse::ungemeldet($cfg);
    if (count($offen) === 0) {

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

        if (count(FM\ElementAnalyse::ungemeldet($cfg)) > 0) {
            $leer['code'] = 'schreibfehler';
            return $leer;
        }
    }

    $m = FM\Ui\ElementBanner::serverMail($cfg, $eintraege);
    $versand = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
    $ergebnis = call_user_func($versand, FM\MailConfig::effective($pdo, $cfg), $m['an'], $m['betreff'], $m['text']);
    if (is_array($ergebnis) && !empty($ergebnis['ok'])) {
        return array('ok' => true, 'code' => '', 'data' => array('gesendet' => true, 'an' => $m['an']));
    }
    $grund = (is_array($ergebnis) && isset($ergebnis['error']) && is_string($ergebnis['error'])) ? $ergebnis['error'] : '';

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

        $user['herkunft'] = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    }

    $csrfIst = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string)$_SERVER['HTTP_X_CSRF_TOKEN'] : '';
    $erg = elemente_entscheiden(
        $pdo, $cfg, $chk, $user, $methode,
        FM\Ui\Layout::csrfToken($sid), $csrfIst, $aktion, $now
    );

    FM\Ui\Anfrage::antworten(elemente_status($erg['ok'] ? '' : $erg['code']), $erg);
}
