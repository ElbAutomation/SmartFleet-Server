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
               'Elementkatalog', 'Chart', 'ChartProjekt', 'ChartKatalog', 'ElementAnalyse') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';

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

    FM\Audit::log($pdo, $user, 'elemente_export', '', (string)count($eintraege), $now);

    return array(
        'ok'   => true,
        'code' => '',
        'json' => FM\Ui\ElementBanner::berichtJson(FM\Ui\ElementBanner::bericht($eintraege)),
        'name' => FM\Ui\ElementBanner::dateiname($now),
    );
}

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

    $sid = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);

    $user = array();
    if (!empty($chk['ok']) && !empty($chk['user_id'])) {
        $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);

        $user['herkunft'] = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    }

    $methode = isset($_SERVER['REQUEST_METHOD']) ? (string)$_SERVER['REQUEST_METHOD'] : '';
    $erg = elemente_export_entscheiden($pdo, $cfg, $chk, $user, $methode, $now);

    if (!$erg['ok']) {
        if ($erg['code'] === 'methode') {

            header('Allow: GET, HEAD');
        }
        http_response_code(elemente_export_status($erg['code']));
        exit;
    }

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
