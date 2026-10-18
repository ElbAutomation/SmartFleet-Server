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

foreach (array('Config', 'Db', 'B64', 'Auth', 'Session', 'Store', 'Rollen', 'Audit', 'Challenge',
               'Events', 'Lang', 'Fernwartung', 'Nummern', 'Rpc') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/FernwartungApi.php';

function fernwartung_api_senden(int $status, array $antwort): void
{
    http_response_code($status);
    $json = json_encode($antwort);
    echo ($json === false) ? '{"ok":false,"code":"ungueltig","data":{}}' : $json;
    exit;
}

if (!defined('FM_FERNWARTUNG_API_TESTMODUS')) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    $leer = array('ok' => false, 'code' => '', 'data' => new stdClass());

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        $leer['code'] = 'methode';
        fernwartung_api_senden(405, $leer);
    }

    $max   = 786432;
    $roh   = (string)file_get_contents('php://input', false, null, 0, $max + 1);
    $req   = strlen($roh) > $max ? null : json_decode($roh, true);
    $okReq = is_array($req) && isset($req['site'], $req['aktion'])
        && is_string($req['site']) && is_string($req['aktion'])
        && (!isset($req['daten']) || is_array($req['daten']));

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $sid = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);

    $wer = array();
    if (!empty($chk['ok']) && !empty($chk['user_id'])) {
        $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
        if (!empty($user)) {

            if (isset($user['sprache']) && is_string($user['sprache']) && $user['sprache'] !== '') {
                FM\Lang::fuerAnfrage($user['sprache']);
            }
            $wer = array(
                'id'          => (int)$user['id'],
                'email'       => (string)$user['email'],
                'rolle'       => isset($user['rolle']) ? (string)$user['rolle'] : '',
                'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global',
            );
        }
    }

    if (FM\Ui\Layout::sessionOk($chk)) {
        $ist = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string)$_SERVER['HTTP_X_CSRF_TOKEN'] : '';
        if ($ist === '' || !hash_equals(FM\Ui\Layout::csrfToken($sid), $ist)) {
            $leer['code'] = 'csrf';
            fernwartung_api_senden(403, $leer);
        }
    }

    if (!$okReq) {
        if (!FM\Ui\Layout::sessionOk($chk)) {
            $leer['code'] = 'sitzung';
            fernwartung_api_senden(401, $leer);
        }
        $leer['code'] = 'ungueltig';
        fernwartung_api_senden(400, $leer);
    }

    $erg = FM\Ui\FernwartungApi::entscheiden(
        $pdo, $chk, $wer, $req['site'], $req['aktion'],
        isset($req['daten']) ? $req['daten'] : array(), $now,

        (isset($req['msno']) && is_int($req['msno']) && $req['msno'] >= 0) ? $req['msno'] : 0,
        $cfg
    );

    $status = 200;
    if (!$erg['ok']) {
        switch ($erg['code']) {
            case 'sitzung':
                $status = 401;
                break;
            case 'unbekannt':
            case 'berechtigung':
                $status = 404;
                $erg['code'] = 'unbekannt';
                break;
            default:
                $status = 400;
        }
    }
    if (empty($erg['data'])) {
        $erg['data'] = new stdClass();
    }
    fernwartung_api_senden($status, $erg);
}
