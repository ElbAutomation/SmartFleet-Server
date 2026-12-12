<?php
declare(strict_types=1);

// JSON-Endpunkt des Popups "Fernwartung" (assets/fernwartung.js). Die
// Entscheidungen stehen in FM\Ui\FernwartungApi, hier nur die Verkabelung -
// Verkabelung ueber FM\Ui\Anfrage. CSRF im Kopf X-CSRF-Token.

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// Kein Autoloader - jede benutzte Klasse explizit (siehe challenge.php: B64
// braucht Challenge::erzeugen()).
foreach (array('Config', 'Db', 'B64', 'Auth', 'Session', 'Store', 'Rollen', 'Audit', 'Challenge',
               'Events', 'Lang', 'Fernwartung', 'Nummern', 'Rpc') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Anfrage.php';
require_once __DIR__ . '/../lib/Ui/FernwartungApi.php';

if (!defined('FM_FERNWARTUNG_API_TESTMODUS')) {
    FM\Ui\Anfrage::jsonKopf();
    FM\Ui\Anfrage::nurPost();

    $req   = FM\Ui\Anfrage::jsonRumpf(786432);
    $okReq = FM\Ui\Anfrage::siteAktion($req);

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $sid = FM\Ui\Layout::sid();
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);
    $wer = FM\Ui\Anfrage::wer($pdo, $chk, true);
    FM\Ui\Anfrage::pruefen($chk, $sid, $okReq);

    $erg = FM\Ui\FernwartungApi::entscheiden(
        $pdo, $chk, $wer, $req['site'], $req['aktion'],
        isset($req['daten']) ? $req['daten'] : array(), $now,
        // Gateway-Nummer (mehrere Gateways je Standort); fehlt sie, das erste.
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
    FM\Ui\Anfrage::antworten($status, $erg);
}
