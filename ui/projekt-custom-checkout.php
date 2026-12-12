<?php
// Auschecken: sperrt eine eigene Projektdatei UND liefert sie im selben
// Response aus (Spec Abschnitt 6) - POST, kein Seiteneffekt ueber GET.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'Audit', 'Rollen', 'BackupStore', 'ProjektAblage') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

/** Dieselbe Bereinigung wie projekt-download.php's Helfer - eigene Kopie aus demselben Grund (siehe dortiger Kommentar). */
function projekt_custom_checkout_dateiname_ascii(string $name): string
{
    $ersatz = array('ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss');
    $t = strtr($name, $ersatz);
    $mitU = preg_replace('/[^\x20-\x7E]/u', '_', $t);
    $t = ($mitU !== null) ? $mitU : preg_replace('/[^\x20-\x7E]/', '_', $t);
    $t = trim((string)$t);
    return $t === '' ? 'projektdatei' : $t;
}

/**
 * Reine Entscheidungsfunktion wie projekt_download_entscheiden() -
 * $relativ ist der Wert aus fm_ms_projekt_custom.dateiname (Segmentform,
 * die BackupStore::path()/stream() erwarten), $pfad der volle Dateisystempfad
 * nur fuer filesize().
 */
function projekt_custom_checkout_entscheiden(
    PDO $pdo, FM\BackupStore $bs, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, string $id, int $now,
    ?string $k = null
): array {
    $leer = array('ok' => false, 'code' => '', 'pfad' => '', 'relativ' => '', 'dateiname' => '', 'verschluesselt' => false, 'k' => '', 'size' => 0);

    if (!FM\Ui\Layout::sessionOk($chk)) { $leer['code'] = 'sitzung'; return $leer; }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) { $leer['code'] = 'csrf'; return $leer; }

    $st = $pdo->prepare('SELECT * FROM fm_ms_projekt_custom WHERE id = ? AND site_id = ?');
    $st->execute(array($id, $siteId));
    $zeile = $st->fetch(PDO::FETCH_ASSOC);
    if ($zeile === false) { $leer['code'] = 'unbekannt'; return $leer; }

    $eigeneId = isset($wer['id']) && is_numeric($wer['id']) ? (int)$wer['id'] : -1;
    if ($zeile['ausgecheckt_von'] !== null && (int)$zeile['ausgecheckt_von'] !== $eigeneId) {
        $leer['code'] = 'gesperrt';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, 'projekt_custom_auschecken', $siteId, (string)$zeile['anzeigename'], $now);
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) { $leer['code'] = 'berechtigung'; return $leer; }

    $relativ = (string)$zeile['dateiname'];
    $pfad = $bs->path($relativ);
    if ($pfad === '' || !is_file($pfad)) { $leer['code'] = 'unbekannt'; return $leer; }

    // Versiegelt (Spec 2026-10-20, Abschnitt 7): erst den freigegebenen
    // Schluessel pruefen, DANN sperren - ein falsches Masterpasswort darf
    // keine Sperre hinterlassen.
    $verschluesselt = isset($zeile['schluessel_tresor']) && $zeile['schluessel_tresor'] !== null && $zeile['schluessel_tresor'] !== '';
    if ($verschluesselt) {
        if ($k === null) { $leer['code'] = 'schluessel'; return $leer; }
        if (!FM\Chiffrat::schluesselPasst($pfad, $k)) { $leer['code'] = 'schluessel_falsch'; return $leer; }
    }

    $email = isset($wer['email']) ? (string)$wer['email'] : '';
    $updated = $pdo->prepare(
        'UPDATE fm_ms_projekt_custom SET ausgecheckt_von = ?, ausgecheckt_email = ?, ausgecheckt_at = ? WHERE id = ?'
    )->execute(array($eigeneId, $email, $now, $id));
    if (!$updated) { $leer['code'] = 'store'; return $leer; }

    return array('ok' => true, 'code' => '', 'pfad' => $pfad, 'relativ' => $relativ, 'dateiname' => (string)$zeile['anzeigename'],
                 'verschluesselt' => $verschluesselt, 'k' => $verschluesselt ? (string)$k : '', 'size' => (int)$zeile['size']);
}

if (!defined('FM_PROJEKT_CUSTOM_CHECKOUT_TESTMODUS')) {
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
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
    // um - seit dieser Knopf per fetch() aufgerufen wird (sofortige
    // Aktualisierung der Zeile statt eines Seiten-Neuladens, Nutzerwunsch
    // 2026-09-13), muss ein Fehlschlag JSON liefern, kein Redirect-Ziel, dem
    // fetch() sonst einfach folgt und dessen HTML als vermeintlichen Erfolg
    // ansaehe.
    $chk = FM\Session::check($pdo, $sid, $now);
    $siteId = isset($_POST['site']) ? (string)$_POST['site'] : '';
    $msno   = isset($_POST['msno']) && is_numeric($_POST['msno']) ? (int)$_POST['msno'] : 0;
    $id     = isset($_POST['id']) ? (string)$_POST['id'] : '';
    $csrf   = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';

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

    $k = FM\ProjektAblage::schluessel(isset($_POST['k']) ? (string)$_POST['k'] : '');
    $ergebnis = projekt_custom_checkout_entscheiden($pdo, $bs, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $id, $now, $k);
    if (!$ergebnis['ok']) {
        $codeZuStatus = array(
            'sitzung' => 401, 'csrf' => 403, 'berechtigung' => 403, 'gesperrt' => 409, 'unbekannt' => 404, 'store' => 500,
            'schluessel' => 409, 'schluessel_falsch' => 409,
        );
        http_response_code($codeZuStatus[$ergebnis['code']] ?? 500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(array('error' => $ergebnis['code']));
        exit;
    }

    @ini_set('zlib.output_compression', '0');
    while (ob_get_level() > 0) {
        if (!@ob_end_flush()) { break; }
    }

    header('Content-Type: application/octet-stream');
    $groesse = $ergebnis['verschluesselt'] ? $ergebnis['size'] : @filesize($ergebnis['pfad']);
    if ($groesse !== false) { header('Content-Length: ' . (string)$groesse); }
    $dateinameAscii = projekt_custom_checkout_dateiname_ascii($ergebnis['dateiname']);
    header('Content-Disposition: attachment; filename="' . $dateinameAscii . '"'
        . "; filename*=UTF-8''" . rawurlencode($ergebnis['dateiname']));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    if ($ergebnis['verschluesselt']) {
        FM\Chiffrat::ausgeben($ergebnis['pfad'], $ergebnis['k']);
        exit;
    }
    $bs->stream($ergebnis['relativ']);
    exit;
}
