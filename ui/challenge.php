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

foreach (array('Config', 'Db', 'B64', 'Auth', 'Session', 'Store', 'Rollen', 'Challenge') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

function challenge_entscheiden(PDO $pdo, array $chk, array $wer, string $siteId, int $now): array
{
    $leer = array('ok' => false, 'code' => '', 'nonce' => '', 'expires' => 0);

    if (!FM\Ui\Layout::sessionOk($chk)) {
        $leer['code'] = 'sitzung';
        return $leer;
    }
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        $leer['code'] = 'berechtigung';
        return $leer;
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    if ($site['state'] !== 'active') {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    $c = FM\Challenge::erzeugen($pdo, $siteId, $now);

    return array('ok' => true, 'code' => '', 'nonce' => $c['nonce'], 'expires' => $c['expires']);
}

if (!defined('FM_CHALLENGE_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $sid = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);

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

    $siteId = isset($_GET['site']) ? (string)$_GET['site'] : '';
    $erg    = challenge_entscheiden($pdo, $chk, $wer, $siteId, $now);

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    if (!$erg['ok']) {

        $code = 404;
        if ($erg['code'] === 'sitzung') {
            $code = 401;
        } elseif ($erg['code'] === 'berechtigung') {
            $code = 403;
        }
        http_response_code($code);
        echo '{}';
        exit;
    }

    $json = json_encode(array('nonce' => $erg['nonce'], 'expires' => $erg['expires']));
    echo ($json === false) ? '{}' : $json;
    exit;
}
