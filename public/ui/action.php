<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).


declare(strict_types=1);

require_once __DIR__ . '/../../lib/ErrorHandler.php';
FM\ErrorHandler::install();

date_default_timezone_set('UTC');




foreach (array('Config', 'Db', 'Auth', 'Session', 'Store', 'Audit', 'Rollen', 'Challenge',
               'Alarm') as $m) {
    require_once __DIR__ . '/../../lib/' . $m . '.php';
}
require_once __DIR__ . '/../../lib/Ui/Layout.php';
require_once __DIR__ . '/../../lib/Ui/Site.php';






























































function action_katalog_typ(array $katalog, string $gesucht): ?string
{
    foreach (array_keys($katalog) as $schluessel) {




        if ((string)$schluessel === $gesucht) {
            return (string)$schluessel;
        }
    }
    return null;
}

function action_ausfuehren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $typ,
    int $now,
    array $tunnelDaten = array()
): array {
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return array('ok' => false, 'code' => 'sitzung', 'meldung' => 'Bitte erneut anmelden.');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return array('ok' => false, 'code' => 'csrf', 'meldung' => 'Die Sitzung ist abgelaufen - bitte die Seite neu laden.');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return array('ok' => false, 'code' => 'standort', 'meldung' => 'Unbekannter Standort.');
    }








    $typErlaubt = action_katalog_typ(FM\Ui\Site::AUSFUEHRBAR, $typ);
    $geplant    = false;
    if ($typErlaubt === null) {
        $typErlaubt = action_katalog_typ(FM\Ui\Site::GEPLANT, $typ);
        $geplant    = ($typErlaubt !== null);
    }
    if ($typErlaubt === null) {
        return array('ok' => false, 'code' => 'typ', 'meldung' => 'Unbekannter Auftragstyp.');
    }




    FM\Audit::log($pdo, $wer, 'aktion_' . $typErlaubt, $siteId, '', $now);







    if (!FM\Rollen::darf($wer, 'techniker')) {
        return array('ok' => false, 'code' => 'berechtigung', 'meldung' => 'Dafuer fehlt die Berechtigung.');
    }

    if ($geplant) {


        return array('ok' => false, 'code' => 'geplant', 'meldung' => 'Diese Aktion ist noch nicht verfuegbar.');
    }



    $payload = array();
    if (isset(FM\Ui\Site::CHALLENGE_TYPEN[$typErlaubt])) {
        $nonce = isset($tunnelDaten['nonce']) ? (string)$tunnelDaten['nonce'] : '';
        $ts    = isset($tunnelDaten['ts']) && is_numeric($tunnelDaten['ts']) ? (int)$tunnelDaten['ts'] : $now;








        $antwort = ($typErlaubt === 'tunnel_open' && isset($tunnelDaten['antwort']))
            ? (string)$tunnelDaten['antwort'] : '';

        if ($nonce === '' || ($typErlaubt === 'tunnel_open' && $antwort === '')) {
            return array('ok' => false, 'code' => 'unvollstaendig', 'meldung' => 'Die Anfrage ist unvollstaendig - bitte erneut versuchen.');
        }






        if (!FM\Challenge::einloesen($pdo, $nonce, $siteId, $now)) {
            return array('ok' => false, 'code' => 'challenge', 'meldung' => 'Die Anfrage ist abgelaufen oder wurde schon verwendet - bitte erneut versuchen.');
        }

        $payload = ($typErlaubt === 'tunnel_open')
            ? array('nonce' => $nonce, 'ts' => $ts, 'antwort' => $antwort)
            : array('nonce' => $nonce, 'ts' => $ts);











        $idem = substr(hash('sha256', $siteId . '|' . $typErlaubt . '|' . $nonce), 0, 32);
        $store->addJob($siteId, $typErlaubt, $payload, $idem, $now);

        return array('ok' => true, 'code' => '', 'meldung' => 'Auftrag eingereiht.');
    }


















    $idem = substr(hash('sha256', $siteId . '|' . $typErlaubt . '|' . intdiv($now, 300)), 0, 32);
    $store->addJob($siteId, $typErlaubt, array(), $idem, $now);





    return array('ok' => true, 'code' => '', 'meldung' => 'Auftrag eingereiht.');
}



























function alarm_stumm_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $dauer,
    int $now
): array {
    $nein = function (string $code, string $meldung): array {
        return array('ok' => false, 'code' => $code, 'meldung' => $meldung, 'bis' => 0);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung', 'Bitte erneut anmelden.');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf', 'Die Sitzung ist abgelaufen - bitte die Seite neu laden.');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort', 'Unbekannter Standort.');
    }






    $sekunden = FM\Ui\Site::stummDauer($dauer);
    if ($sekunden === null) {
        return $nein('dauer', 'Unbekannte Dauer.');
    }





    FM\Audit::log($pdo, $wer, ($sekunden === 0 ? 'alarm_stumm_aus' : 'alarm_stumm'), $siteId, $dauer, $now);

    if (!FM\Rollen::darf($wer, 'techniker')) {
        return $nein('berechtigung', 'Dafuer fehlt die Berechtigung.');
    }

    $bis = FM\Alarm::stummSetzen($pdo, $siteId, ($sekunden === 0 ? 0 : $now + $sekunden), $now);

    return array(
        'ok'      => true,
        'code'    => '',
        'meldung' => ($bis === 0 ? 'Stummschaltung aufgehoben.' : 'Stummgeschaltet.'),
        'bis'     => $bis,
    );
}

if (!defined('FM_ACTION_TESTMODUS')) {



    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit;
    }

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);




    $chk = FM\Ui\Layout::requireSession($pdo);

    $now    = time();
    $sid    = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $siteId = isset($_POST['site']) ? (string)$_POST['site'] : '';
    $typ    = isset($_POST['typ']) ? (string)$_POST['typ'] : '';
    $csrf   = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';



    $tunnelDaten = array(
        'nonce'   => isset($_POST['nonce']) ? (string)$_POST['nonce'] : '',
        'ts'      => isset($_POST['ts']) ? (string)$_POST['ts'] : '',
        'antwort' => isset($_POST['antwort']) ? (string)$_POST['antwort'] : '',
    );

    $user     = FM\Auth::userById($pdo, (int)$chk['user_id']);
    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $wer = array(
        'id'       => (int)$chk['user_id'],
        'email'    => isset($user['email']) ? (string)$user['email'] : '',
        'herkunft' => $herkunft,
        'rolle'    => isset($user['rolle']) ? (string)$user['rolle'] : '',
    );







    $stumm = isset($_POST['stumm']) ? (string)$_POST['stumm'] : '';
    if ($stumm !== '') {
        $ergebnis = alarm_stumm_entscheiden($pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $stumm, $now);





        $erfolgCode = ($ergebnis['bis'] === 0) ? 'stumm_aus' : 'stumm_an';
    } else {
        $ergebnis   = action_ausfuehren($pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $typ, $now, $tunnelDaten);
        $erfolgCode = 'ok';
    }

    header('Location: site.php?' . http_build_query(array(
        'id'  => $siteId,
        'msg' => ($ergebnis['code'] !== '' ? $ergebnis['code'] : $erfolgCode),
    )));
    exit;
}
