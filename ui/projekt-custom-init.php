<?php
// Sitzungsauthentifizierter Upload-Start fuer eigene Projektdateien -
// JSON-Endpunkt fuer server/ui/assets/fm-projekt-custom.js. Rollenpruefung
// und Audit-Eintrag liegen HIER (nicht in FM\ProjektCustom, das kennt keine
// Rollen) - Reihenfolge wie ui/action.php: Sitzung, CSRF, (bei Checkin:
// Zeile bekannt - das prueft FM\ProjektCustom::init() selbst ueber
// checkin_fuer), Audit VOR der Rolle, Rolle, Wirkung.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('json');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'Store', 'Audit', 'Rollen', 'BackupStore', 'Storage', 'Backup', 'ProjektCustom', 'LoxoneDatei') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

function projekt_custom_init_entscheiden(
    PDO $pdo, FM\BackupStore $bs, array $chk, string $csrfSoll, string $csrfIst, array $wer,
    string $siteId, int $msno, array $in, int $now, array $config, array $cfgFallback
): array {
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return array('status' => 401, 'data' => array('error' => 'sitzung'));
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return array('status' => 403, 'data' => array('error' => 'csrf'));
    }

    $anzeigename = isset($in['anzeigename']) && is_string($in['anzeigename']) ? $in['anzeigename'] : '';
    $checkinFuer = isset($in['checkin_fuer']) && is_string($in['checkin_fuer']) ? $in['checkin_fuer'] : '';
    FM\Audit::log($pdo, $wer, $checkinFuer !== '' ? 'projekt_custom_einchecken_start' : 'projekt_custom_upload_start',
        $siteId, $anzeigename, $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return array('status' => 403, 'data' => array('error' => 'berechtigung'));
    }

    return FM\ProjektCustom::init($pdo, $bs, $siteId, $msno, $wer, $in, $now, $config, $cfgFallback);
}

if (!defined('FM_PROJEKT_CUSTOM_UPLOAD_TESTMODUS')) {
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit;
    }

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    require_once __DIR__ . '/../lib/Lizenz.php';
    if (!FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), 'projekt_eigene')) {
        http_response_code(403);
        exit;
    }

    $now = time();
    $sid = FM\Ui\Layout::sid();
    // Kein FM\Ui\Layout::requireSession(): das leitet per header('Location: ...')
    // um und beendet das Skript - fuer einen JSON-Endpunkt falsch, der Aufrufer
    // ist fetch(), kein Browser-Navigationsziel. Stattdessen wie
    // projekt-download.php direkt FM\Session::check() lesen.
    $chk = FM\Session::check($pdo, $sid, $now);

    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) {
        http_response_code(400);
        echo json_encode(array('error' => 'bad_json'));
        exit;
    }

    $siteId = isset($in['site']) && is_string($in['site']) ? $in['site'] : '';
    $msno   = isset($in['msno']) && is_numeric($in['msno']) ? (int)$in['msno'] : -1;
    $csrf   = isset($in['csrf']) && is_string($in['csrf']) ? $in['csrf'] : '';

    $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $wer = array(
        'id' => (int)$chk['user_id'], 'email' => isset($user['email']) ? (string)$user['email'] : '',
        'herkunft' => $herkunft, 'rolle' => isset($user['rolle']) ? (string)$user['rolle'] : '',
        'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global',
    );

    if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
        http_response_code(500);
        exit;
    }
    $bs = new FM\BackupStore($cfg['storage_dir']);
    $store = new FM\Store($pdo);

    $r = projekt_custom_init_entscheiden($pdo, $bs, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer,
        $siteId, $msno, $in, $now, $store->config($siteId), $cfg);
    http_response_code($r['status']);
    echo json_encode($r['data']);
    exit;
}
