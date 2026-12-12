<?php
// Das Hintergrundbild eines Systemschemas - ausliefern (GET) und annehmen
// (POST). Beides in EINER Datei, weil es dieselbe Ressource ist; ein
// zweiter Endpunkt fuer dasselbe Bild waere eine Datei mehr mit denselben
// Rechtepruefungen.
//
// Die Entscheidung, WER das Bild sehen darf, steht in
// schema_bild_entscheiden() - einer reinen Funktion ohne $_SERVER und ohne
// header(), damit sie ohne HTTP-Kontext testbar ist. Dasselbe Muster wie
// chart_wert_daten_lesen() in ui/chart.php und share_zeile_finden() in
// share.php.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'B64', 'Ed', 'Auth', 'Session', 'Store', 'Rollen', 'Lizenz', 'Audit',
               'BackupStore', 'Storage', 'Events', 'Chart', 'ChartFreigabe',
               'Dashboard', 'DashboardDaten', 'Schema', 'SchemaBild', 'SchemaDaten',
               'Systemmetriken') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/SchemaApi.php';

/**
 * Darf dieser Aufrufer dieses Bild sehen?
 *
 * Zwei Wege hinein, sonst keiner:
 *  - eine gueltige Sitzung mit mindestens der Rolle "betrachter" am
 *    Standort des Schemas,
 *  - ODER das Token einer gueltigen, nicht abgelaufenen Freigabe GENAU
 *    dieses Schemas.
 *
 * Der zweite Weg ist noetig, weil eine oeffentliche Freigabe sonst eine
 * leere Flaeche zeigte - das Bild IST die Freigabe. Er ist eng gefasst:
 * Das Token eines anderen Schemas oeffnet dieses nicht.
 *
 * Bewusst KEINE Lizenzpruefung: Fehlt "schema", kommt niemand mehr auf eine
 * Seite, die dieses Bild einbindet - weder share.php noch ui/schema.php.
 * Eine zweite Sperre an der Bilddatei brauchte eine zweite Stelle, an der
 * sie richtig sein muss.
 *
 * $chk darf null sein (kein Sitzungsversuch unternommen).
 *
 * @return array{status:string,datei:string,typ:string,site_id:string}
 *         status: 'gefunden' | 'kein_bild' | 'verweigert'
 */
function schema_bild_entscheiden(
    PDO $pdo, ?array $chk, array $wer, string $schemaId, string $token, int $now
): array {
    $nein = array('status' => 'verweigert', 'datei' => '', 'typ' => '', 'site_id' => '');

    $schema = FM\Schema::lesen($pdo, $schemaId);
    if ($schema === null) {
        // Dieselbe generische Antwort wie bei fehlender Berechtigung - wer
        // kein Recht hat, soll nicht erfahren, welche ids es gibt.
        return $nein;
    }
    $store = new FM\Store($pdo);
    $site  = $store->siteById((string)$schema['site_id']);
    if (empty($site) || !isset($site['state']) || $site['state'] !== 'active') {
        return $nein;
    }

    $erlaubt = false;
    if ($chk !== null && FM\Ui\Layout::sessionOk($chk)
        && FM\Rollen::darfAmStandort($wer, (string)$schema['site_id'], 'betrachter', $pdo)) {
        $erlaubt = true;
    }
    if (!$erlaubt && $token !== '') {
        $f = FM\ChartFreigabe::findenPerToken($pdo, $token);
        if ($f !== null && $f['art'] === 'schema' && $f['ziel'] === (string)$schema['id']
            && $f['site_id'] === (string)$schema['site_id']
            && ($f['ablauf_at'] === null || $f['ablauf_at'] > $now)) {
            $erlaubt = true;
        }
    }
    if (!$erlaubt) {
        return $nein;
    }
    if ($schema['bild_datei'] === null || $schema['bild_datei'] === ''
        || $schema['bild_typ'] === null || !isset(FM\SchemaBild::MIME[$schema['bild_typ']])) {
        return array('status' => 'kein_bild', 'datei' => '', 'typ' => '',
                     'site_id' => (string)$schema['site_id']);
    }
    return array(
        'status'  => 'gefunden',
        'datei'   => (string)$schema['bild_datei'],
        // Der Content-Type kommt aus der ZEILE, die beim Upload aus
        // getimagesize() entstanden ist - nie aus dem Dateinamen.
        'typ'     => (string)$schema['bild_typ'],
        'site_id' => (string)$schema['site_id'],
    );
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $sid = FM\Ui\Layout::sid();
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
                'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus'])
                    ? $user['rolle_modus'] : 'global',
            );
        }
    }

    $schemaId = isset($_GET['id']) ? (string)$_GET['id'] : '';
    $token    = isset($_GET['t']) ? (string)$_GET['t'] : '';

    // --- POST: ein neues Bild annehmen -----------------------------------
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        $senden = function (int $status, array $a): void {
            http_response_code($status);
            $json = json_encode($a);
            echo ($json === false) ? '{"ok":false,"code":"ungueltig","data":{}}' : $json;
            exit;
        };

        // CSRF wie bei den JSON-Endpunkten. Ein Upload ist eine aendernde
        // Aktion und braucht denselben Schutz, auch wenn er nicht durch
        // ui/schema-api.php laeuft.
        if (FM\Ui\Layout::sessionOk($chk)) {
            $ist = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string)$_SERVER['HTTP_X_CSRF_TOKEN'] : '';
            if (!FM\Ui\Layout::csrfGleich(FM\Ui\Layout::csrfToken($sid), $ist)) {
                $senden(403, array('ok' => false, 'code' => 'csrf', 'data' => new stdClass()));
            }
        } else {
            $senden(401, array('ok' => false, 'code' => 'sitzung', 'data' => new stdClass()));
        }

        $siteId = isset($_POST['site']) ? (string)$_POST['site'] : '';
        if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
            $senden(500, array('ok' => false, 'code' => 'ablage', 'data' => new stdClass()));
        }
        $bs = new FM\BackupStore((string)$cfg['storage_dir']);
        $bs->ensure();

        $datei = isset($_FILES['bild']) && is_array($_FILES['bild'])
            ? $_FILES['bild'] : array('error' => UPLOAD_ERR_NO_FILE);
        $erg = FM\Ui\SchemaApi::bildSetzen(
            $pdo, $chk, $wer, $siteId, $schemaId, $datei, $bs, $cfg, $now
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
                case 'speicher':
                    $status = 507;
                    break;
                default:
                    $status = 400;
            }
        }
        if (empty($erg['data'])) {
            $erg['data'] = new stdClass();
        }
        $senden($status, $erg);
    }

    // --- GET: das Bild ausliefern ----------------------------------------
    $erg = schema_bild_entscheiden($pdo, $chk, $wer, $schemaId, $token, $now);
    if ($erg['status'] !== 'gefunden') {
        http_response_code($erg['status'] === 'kein_bild' ? 404 : 403);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo $erg['status'];
        exit;
    }

    if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
        http_response_code(404);
        exit;
    }
    $bs   = new FM\BackupStore((string)$cfg['storage_dir']);
    $rel  = $bs->pfadSchemaBild($erg['site_id'], $erg['datei']);
    $voll = $rel === '' ? '' : $bs->path($rel);
    if ($voll === '' || !is_file($voll)) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: ' . FM\SchemaBild::MIME[$erg['typ']]);
    // Ohne nosniff koennte ein Browser eine hochgeladene Datei als etwas
    // anderes deuten, als der Content-Type sagt.
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . (string)filesize($voll));
    // private: Das Bild haengt an einer Sitzung oder einem Token, ein
    // gemeinsamer Zwischenspeicher darf es nicht weitergeben. Die Adresse
    // traegt ein v=<updated_at>, ein Wechsel ergibt also eine neue URL.
    header('Cache-Control: private, max-age=86400');
    // Kein Content-Disposition: Das Bild ist Seiteninhalt, kein Download.
    readfile($voll);
    exit;
}
