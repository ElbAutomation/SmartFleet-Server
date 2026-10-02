<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'Store', 'Metrics', 'Rollen') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

function live_entscheiden(PDO $pdo, array $chk, array $wer, string $siteId): array
{
    $leer = array('ok' => false, 'code' => '', 'daten' => array());

    if (!FM\Ui\Layout::sessionOk($chk)) {
        $leer['code'] = 'sitzung';
        return $leer;
    }
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'betrachter', $pdo)) {
        $leer['code'] = 'berechtigung';
        return $leer;
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    return array(
        'ok'    => true,
        'code'  => '',
        'daten' => FM\Metrics::live($pdo, $siteId),
    );
}

if (!defined('FM_LIVE_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $sid = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $chk = FM\Session::check($pdo, $sid, time());

    $wer = array();
    if (!empty($chk['ok']) && !empty($chk['user_id'])) {
        $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
        if (!empty($user)) {
            $wer = array(
                'id'          => (int)$user['id'],
                'email'       => (string)$user['email'],
                'rolle'       => isset($user['rolle']) ? (string)$user['rolle'] : '',
                'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global',
            );
        }
    }

    $siteId = isset($_GET['id']) ? (string)$_GET['id'] : '';
    $erg    = live_entscheiden($pdo, $chk, $wer, $siteId);

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    if (!$erg['ok']) {

        http_response_code($erg['code'] === 'sitzung' ? 401 : 404);
        echo '{}';
        exit;
    }

    $json = json_encode($erg['daten']);
    echo ($json === false) ? '{}' : $json;
    exit;
}
