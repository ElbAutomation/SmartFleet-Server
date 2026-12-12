<?php
// Endpunkt des Standort-Tresors: duenne HTTP-Verkabelung um
// FM\Ui\VaultApi::entscheiden(). Die gesamte Rechte-, Lizenz- und
// Audit-Logik steht dort; hier nur Sitzung laden, CSRF pruefen, JSON lesen,
// Status zuordnen, JSON senden.
//
// Aufruf: POST, Rumpf JSON {site, aktion, daten}, Header X-CSRF-Token.
// Antwort: JSON {ok, code, data}.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG: kein Autoloader - jede benutzte Klasse wird ausdruecklich
// geladen (siehe challenge.php: Unit-Testlaeufer laden ohnehin alles, ein
// fehlender Eintrag faellt erst beim ersten echten Aufruf auf).
foreach (array('Config', 'Db', 'B64', 'Ed', 'Auth', 'Session', 'Store', 'Rollen', 'Lizenz', 'Audit', 'Vault', 'BackupStore', 'ProjektAblage') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Anfrage.php';
require_once __DIR__ . '/../lib/Ui/VaultApi.php';

if (!defined('FM_VAULT_TESTMODUS')) {
    FM\Ui\Anfrage::jsonKopf();
    FM\Ui\Anfrage::nurPost();

    $req   = FM\Ui\Anfrage::jsonRumpf(262144);
    $okReq = FM\Ui\Anfrage::siteAktion($req);

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $sid = FM\Ui\Layout::sid();
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);
    $wer = FM\Ui\Anfrage::wer($pdo, $chk);
    FM\Ui\Anfrage::pruefen($chk, $sid, $okReq);

    // Die Ablage braucht "Tresor entfernen": versiegelte Projektdateien
    // werden dabei geloescht (FM\ProjektAblage::nachTresorEntfernt).
    $ablage = isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== ''
        ? new FM\BackupStore($cfg['storage_dir']) : null;
    $erg = FM\Ui\VaultApi::entscheiden(
        $pdo, $chk, $wer, $req['site'], $req['aktion'],
        isset($req['daten']) ? $req['daten'] : array(), $now,
        null, null, null, $ablage
    );

    // unbekannt und berechtigung sind nach aussen nicht zu unterscheiden (404).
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
            case 'lizenz':
                $status = 403;
                break;
            case 'konflikt':
                $status = 409;
                break;
            default:
                $status = 400;
        }
    }
    FM\Ui\Anfrage::antworten($status, $erg);
}
