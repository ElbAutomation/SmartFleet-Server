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

foreach (array('Config', 'Db', 'Auth', 'Session', 'Audit', 'BackupStore', 'Rollen', 'ProjektAblage') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

function projekt_download_teil_bereinigen(string $s, string $fallback): string
{
    $ohneKritisch = str_replace(array("\r", "\n", '"', ';', '\\', '/'), '', $s);
    $sauber = preg_replace('/[\x00-\x1F\x7F]/', '', $ohneKritisch);
    if ($sauber === null) {
        $sauber = '';
    }
    $sauber = trim($sauber);
    if ($sauber === '') {
        $sauber = $fallback;
    }
    return str_replace(' ', '_', $sauber);
}

function projekt_download_dateiname(string $standort, int $msno, string $msName, int $ts): string
{
    $standortSauber = projekt_download_teil_bereinigen($standort, 'standort');
    $msNameSauber   = projekt_download_teil_bereinigen($msName, 'miniserver');
    return $standortSauber . '_' . $msno . '_' . $msNameSauber . '_' . gmdate('Ymd-His', $ts) . '.Loxone';
}

function projekt_download_dateiname_ascii(string $name): string
{
    $ersatz = array(
        'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue',
        'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue',
        'ß' => 'ss',
    );
    $t = strtr($name, $ersatz);
    $mitU = preg_replace('/[^\x20-\x7E]/u', '_', $t);
    $t = ($mitU !== null) ? $mitU : preg_replace('/[^\x20-\x7E]/', '_', $t);
    if ($t === null) {
        $t = '';
    }
    $t = trim($t);
    if ($t === '') {
        $t = 'standort';
    }
    return $t;
}

function projekt_download_pruefsummeDatei(string $sha256, string $dateiname): string
{
    return $sha256 . '  ' . $dateiname . "\n";
}

function projekt_download_entscheiden(PDO $pdo, FM\BackupStore $bs, array $chk, array $wer, string $siteId, int $msno, int $now, bool $pruefsumme = false, ?string $k = null): array
{
    $leer = array('ok' => false, 'code' => '', 'pfad' => '', 'size' => 0, 'name' => '', 'dateiname' => '', 'sha256' => '',
                  'verschluesselt' => false, 'k' => '');

    if (!FM\Ui\Layout::sessionOk($chk)) {
        $leer['code'] = 'sitzung';
        return $leer;
    }

    $st = $pdo->prepare(
        'SELECT p.size AS size, p.aktualisiert_at AS aktualisiert_at, p.dateiname AS dateiname, p.sha256 AS sha256, '
        . 'p.abgelegt AS abgelegt, p.schluessel_offen AS schluessel_offen, p.schluessel_tresor AS schluessel_tresor, '
        . 's.name AS site_name, m.name AS ms_name '
        . 'FROM fm_ms_projekt p '
        . 'LEFT JOIN fm_site s ON s.id = p.site_id '
        . 'LEFT JOIN fm_miniserver m ON m.site_id = p.site_id AND m.msno = p.msno '
        . 'WHERE p.site_id = ? AND p.msno = ?'
    );
    $st->execute(array($siteId, $msno));
    $row = $st->fetch();
    if (!$row) {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    $name = isset($row['dateiname']) && $row['dateiname'] !== null && $row['dateiname'] !== ''
        ? (string)$row['dateiname'] : $bs->pfadProjekt($siteId, $msno);

    $l = FM\ProjektAblage::lesepfad($bs, $siteId, $msno, $row);
    $verschluesselt = $l['zustand'] === 'offen' || $l['zustand'] === 'versiegelt';
    $versiegelt = isset($row['schluessel_tresor']) && $row['schluessel_tresor'] !== null && $row['schluessel_tresor'] !== '';
    if ($l['zustand'] === 'fehlt' || ($verschluesselt && !$versiegelt)) {
        $leer['code'] = 'unbekannt';
        return $leer;
    }
    $pfad = $l['datei'];

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        $leer['code'] = 'berechtigung';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, $pruefsumme ? 'download_projekt_pruefsumme' : 'download_projekt', $siteId, $name, $now);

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

    $siteName = ($row['site_name'] !== null && $row['site_name'] !== '') ? (string)$row['site_name'] : $siteId;
    $msName   = ($row['ms_name'] !== null && $row['ms_name'] !== '') ? (string)$row['ms_name'] : '';
    $dateiname = projekt_download_dateiname($siteName, $msno, $msName, (int)$row['aktualisiert_at']);

    return array('ok' => true, 'code' => '', 'pfad' => $pfad, 'size' => (int)$row['size'],
                 'name' => $name, 'dateiname' => $dateiname, 'sha256' => (string)$row['sha256'],
                 'verschluesselt' => $verschluesselt, 'k' => $verschluesselt && $k !== null ? $k : '');
}

if (!defined('FM_PROJEKT_DOWNLOAD_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    require_once __DIR__ . '/../lib/Lizenz.php';
    if (!FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), 'projekt')) {
        http_response_code(403);
        exit;
    }

    $sid = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);

    if (!FM\Ui\Layout::sessionOk($chk)) {
        http_response_code(401);
        exit;
    }

    $post = isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
    $ein = $post ? $_POST : $_GET;
    $k = null;
    if ($post) {
        $csrf = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';
        if ($csrf === '' || !hash_equals(FM\Ui\Layout::csrfToken($sid), $csrf)) {
            http_response_code(403);
            exit;
        }
        $k = FM\ProjektAblage::schluessel(isset($_POST['k']) ? (string)$_POST['k'] : '');
    }
    $siteId = isset($ein['site']) ? (string)$ein['site'] : '';
    $msno   = isset($ein['msno']) && is_numeric($ein['msno']) ? (int)$ein['msno'] : -1;

    $pruefsumme = isset($ein['sha256']) && $ein['sha256'] === '1';

    $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $wer = array(
        'id'          => (int)$chk['user_id'],
        'email'       => isset($user['email']) ? (string)$user['email'] : '',
        'herkunft'    => $herkunft,
        'rolle'       => isset($user['rolle']) ? (string)$user['rolle'] : '',
        'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global',
    );

    if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
        http_response_code(500);
        exit;
    }
    $bs = new FM\BackupStore($cfg['storage_dir']);

    $ergebnis = projekt_download_entscheiden($pdo, $bs, $chk, $wer, $siteId, $msno, $now, $pruefsumme, $k);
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
        $inhalt = projekt_download_pruefsummeDatei($ergebnis['sha256'], $ergebnis['dateiname']);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Length: ' . (string)strlen($inhalt));
        $pruefsummeDateiname = $ergebnis['dateiname'] . '.sha256';
        header('Content-Disposition: attachment; filename="' . projekt_download_dateiname_ascii($pruefsummeDateiname) . '"'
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

    $dateinameAscii = projekt_download_dateiname_ascii($ergebnis['dateiname']);
    header('Content-Disposition: attachment; filename="' . $dateinameAscii . '"'
        . "; filename*=UTF-8''" . rawurlencode($ergebnis['dateiname']));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    if ($ergebnis['verschluesselt']) {

        FM\Chiffrat::ausgeben($ergebnis['pfad'], $ergebnis['k']);
        exit;
    }
    $bs->stream($ergebnis['name']);
    exit;
}
