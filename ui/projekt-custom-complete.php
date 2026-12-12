<?php
// Sitzungsauthentifizierter Uebertragungsabschluss - siehe
// projekt-custom-init.php fuer die Begruendung der Sitzungspruefung ohne
// FM\Ui\Layout::requireSession().
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('json');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'Rollen', 'BackupStore', 'ProjektCustom', 'LoxoneDatei') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

function projekt_custom_complete_entscheiden(
    PDO $pdo, FM\BackupStore $bs, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, array $in, int $now
): array {
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return array('status' => 401, 'data' => array('error' => 'sitzung'));
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return array('status' => 403, 'data' => array('error' => 'csrf'));
    }
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return array('status' => 403, 'data' => array('error' => 'berechtigung'));
    }

    return FM\ProjektCustom::complete($pdo, $bs, $siteId, $wer, $in, $now);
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
    $chk = FM\Session::check($pdo, $sid, $now);

    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) {
        http_response_code(400);
        echo json_encode(array('error' => 'bad_json'));
        exit;
    }
    $siteId = isset($in['site']) && is_string($in['site']) ? $in['site'] : '';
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

    $r = projekt_custom_complete_entscheiden($pdo, $bs, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $in, $now);
    // Rueckmeldung oben wie bei den uebrigen Aktionen des Reiters (Entwurf
    // 2026-10-18, Punkt 9): das Skript laedt danach die Seite nach.
    if ($r['status'] === 200) {
        FM\Session::setFlash($pdo, $sid, array(
            'banner_msg' => 'projekt_custom_hochgeladen',
            'banner_name' => isset($r['data']['anzeigename']) ? (string)$r['data']['anzeigename'] : '',
        ));
    }
    http_response_code($r['status']);
    echo json_encode($r['data']);
    exit;
}
