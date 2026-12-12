<?php
// Reiner Download einer eigenen Projektdatei - ohne Auschecken, ohne
// Sperr-Seiteneffekt (Nutzerwunsch 2026-09-13: "sodass man ohne Ein-/
// Auschecken einfach herunterladen kann"). Dasselbe Sicherheitsmuster wie
// projekt-download.php (Sitzung zuerst, Rolle danach, Audit vor der
// Auslieferung), nur die Namensbildung ist einfacher: der Anzeigename
// steht schon in der Datenbank, es muss kein sprechender Name aus
// Standort/Miniserver/Zeitpunkt zusammengesetzt werden.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'Audit', 'BackupStore', 'Rollen', 'ProjektAblage') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

/** ASCII-Rueckfallebene fuer Content-Disposition - eigene Kopie wie bei projekt-download.php (siehe dortiger Kommentar). */
function projekt_custom_download_dateiname_ascii(string $name): string
{
    $ersatz = array('ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss');
    $t = strtr($name, $ersatz);
    $mitU = preg_replace('/[^\x20-\x7E]/u', '_', $t);
    $t = ($mitU !== null) ? $mitU : preg_replace('/[^\x20-\x7E]/', '_', $t);
    $t = trim((string)$t);
    return $t === '' ? 'projektdatei' : $t;
}

/** Dasselbe Format wie projekt_download_pruefsummeDatei() - eigene Kopie aus demselben Grund. */
function projekt_custom_download_pruefsummeDatei(string $sha256, string $dateiname): string
{
    return $sha256 . '  ' . $dateiname . "\n";
}

function projekt_custom_download_entscheiden(
    PDO $pdo, FM\BackupStore $bs, array $chk, array $wer, string $siteId, string $id, int $now, bool $pruefsumme = false,
    ?string $k = null
): array {
    $leer = array('ok' => false, 'code' => '', 'pfad' => '', 'relativ' => '', 'dateiname' => '', 'sha256' => '',
                  'verschluesselt' => false, 'k' => '', 'size' => 0);

    if (!FM\Ui\Layout::sessionOk($chk)) {
        $leer['code'] = 'sitzung';
        return $leer;
    }

    $st = $pdo->prepare('SELECT * FROM fm_ms_projekt_custom WHERE id = ? AND site_id = ?');
    $st->execute(array($id, $siteId));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    $relativ = (string)$row['dateiname'];
    $pfad = $bs->path($relativ);
    if ($pfad === '' || !is_file($pfad)) {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        $leer['code'] = 'berechtigung';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, $pruefsumme ? 'download_projekt_custom_pruefsumme' : 'download_projekt_custom',
        $siteId, (string)$row['anzeigename'], $now);

    // Versiegelt: nur mit dem Schluessel, den der Browser nach dem
    // Masterpasswort freigibt (Spec 2026-10-20, Abschnitt 7).
    $verschluesselt = isset($row['schluessel_tresor']) && $row['schluessel_tresor'] !== null && $row['schluessel_tresor'] !== '';
    if ($verschluesselt && !$pruefsumme) {
        if ($k === null) {
            $leer['code'] = 'schluessel';
            return $leer;
        }
        if (!FM\Chiffrat::schluesselPasst($pfad, $k)) {
            $leer['code'] = 'schluessel_falsch';
            return $leer;
        }
    }

    return array('ok' => true, 'code' => '', 'pfad' => $pfad, 'relativ' => $relativ,
                 'dateiname' => (string)$row['anzeigename'], 'sha256' => (string)$row['sha256'],
                 'verschluesselt' => $verschluesselt, 'k' => $verschluesselt && $k !== null ? $k : '', 'size' => (int)$row['size']);
}

if (!defined('FM_PROJEKT_CUSTOM_DOWNLOAD_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    require_once __DIR__ . '/../lib/Lizenz.php';
    if (!FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), 'projekt_eigene')) {
        http_response_code(403);
        exit;
    }

    $sid = FM\Ui\Layout::sid();
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);

    if (!FM\Ui\Layout::sessionOk($chk)) {
        http_response_code(401);
        exit;
    }

    // Versiegelte Datei: POST mit CSRF und dem freigegebenen Schluessel k,
    // nie in der URL. Altbestand und Pruefsumme weiter per GET.
    $post = isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
    $ein = $post ? $_POST : $_GET;
    $k = null;
    if ($post) {
        $csrf = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';
        if (!FM\Ui\Layout::csrfGleich(FM\Ui\Layout::csrfToken($sid), $csrf)) {
            http_response_code(403);
            exit;
        }
        $k = FM\ProjektAblage::schluessel(isset($_POST['k']) ? (string)$_POST['k'] : '');
    }
    $siteId = isset($ein['site']) ? (string)$ein['site'] : '';
    $id     = isset($ein['id']) ? (string)$ein['id'] : '';
    $pruefsumme = isset($ein['sha256']) && $ein['sha256'] === '1';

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

    $ergebnis = projekt_custom_download_entscheiden($pdo, $bs, $chk, $wer, $siteId, $id, $now, $pruefsumme, $k);
    if (!$ergebnis['ok']) {
        $code = 404;
        if ($ergebnis['code'] === 'sitzung') {
            $code = 401;
        } elseif ($ergebnis['code'] === 'berechtigung') {
            $code = 403;
        } elseif ($ergebnis['code'] === 'schluessel' || $ergebnis['code'] === 'schluessel_falsch') {
            $code = 409;
        }
        http_response_code($code);
        exit;
    }

    if ($pruefsumme) {
        $inhalt = projekt_custom_download_pruefsummeDatei($ergebnis['sha256'], $ergebnis['dateiname']);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Length: ' . (string)strlen($inhalt));
        $pruefsummeDateiname = $ergebnis['dateiname'] . '.sha256';
        header('Content-Disposition: attachment; filename="' . projekt_custom_download_dateiname_ascii($pruefsummeDateiname) . '"'
            . "; filename*=UTF-8''" . rawurlencode($pruefsummeDateiname));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $inhalt;
        exit;
    }

    @ini_set('zlib.output_compression', '0');
    while (ob_get_level() > 0) {
        if (!@ob_end_flush()) {
            break;
        }
    }

    header('Content-Type: application/octet-stream');
    $groesse = $ergebnis['verschluesselt'] ? $ergebnis['size'] : @filesize($ergebnis['pfad']);
    if ($groesse !== false) {
        header('Content-Length: ' . (string)$groesse);
    }
    $dateinameAscii = projekt_custom_download_dateiname_ascii($ergebnis['dateiname']);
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
