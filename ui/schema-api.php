<?php
// Systemschema: duenne HTTP-Verkabelung um FM\Ui\SchemaApi::entscheiden().
// Die gesamte Rechte-, Lizenz- und Audit-Logik steht dort; hier nur Sitzung
// laden, CSRF pruefen, JSON lesen, Status zuordnen, JSON senden; die
// Verkabelung steht in FM\Ui\Anfrage.
//
// Aufruf: POST, Rumpf JSON {site, aktion, daten}, Header X-CSRF-Token.
// Antwort: JSON {ok, code, data}.
//
// Der Upload des Hintergrundbildes laeuft NICHT hier durch: er kommt als
// multipart/form-data und hat mit ui/schema-bild.php einen eigenen
// Einstieg, weil diese Datei den Rumpf als JSON liest.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'B64', 'Ed', 'Auth', 'Session', 'Store', 'Rollen', 'Lizenz', 'Audit',
               'BackupStore', 'Chart', 'ChartFreigabe', 'Dashboard', 'DashboardDaten',
               'Schema', 'SchemaBild', 'SchemaDaten', 'Systemmetriken') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Firmware.php';
require_once __DIR__ . '/../lib/Ui/Anfrage.php';
require_once __DIR__ . '/../lib/Ui/SchemaApi.php';

/**
 * Der Rueckruf, mit dem SchemaApi eine Bilddatei abraeumt. Steht hier und
 * nicht in der Bibliothek, weil erst diese Ebene die Konfiguration kennt -
 * FM\Schema und FM\Ui\SchemaApi sollen ohne Dateisystem testbar bleiben.
 *
 * Kein storage_dir konfiguriert heisst: kein Rueckruf. Die Zeile
 * verschwindet dann trotzdem; ein Schema, das sich nicht loeschen laesst,
 * weil die Ablage klemmt, waere der groessere Schaden.
 */
function schema_bild_rueckruf(array $cfg): ?callable
{
    if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
        return null;
    }
    $bs = new FM\BackupStore($cfg['storage_dir']);
    return function (string $siteId, string $datei) use ($bs): void {
        FM\SchemaBild::loeschen($bs, $siteId, $datei);
    };
}

if (!defined('FM_SCHEMA_API_TESTMODUS')) {
    FM\Ui\Anfrage::jsonKopf();
    FM\Ui\Anfrage::nurPost();

    $req   = FM\Ui\Anfrage::jsonRumpf(262144);
    $okReq = FM\Ui\Anfrage::siteAktion($req);

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    FM\Ui\Firmware::vorbereiten($pdo, $cfg);

    $sid = FM\Ui\Layout::sid();
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);
    $wer = FM\Ui\Anfrage::wer($pdo, $chk);
    FM\Ui\Anfrage::pruefen($chk, $sid, $okReq);

    $erg = FM\Ui\SchemaApi::entscheiden(
        $pdo, $chk, $wer, $req['site'], $req['aktion'],
        isset($req['daten']) ? $req['daten'] : array(), $now,
        null, null, null, $cfg, schema_bild_rueckruf($cfg)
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
            case 'lizenz':
                $status = 403;
                break;
            default:
                $status = 400;
        }
    }
    FM\Ui\Anfrage::antworten($status, $erg);
}
