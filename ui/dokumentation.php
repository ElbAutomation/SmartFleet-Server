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

foreach (array('Config', 'Db', 'Auth', 'Session', 'Audit', 'BackupStore', 'Rollen', 'XmlQuelle', 'Projektmodell', 'ProjektAblage') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Dokumentation.php';

function dokumentation_teil_bereinigen(string $s, string $fallback): string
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

function dokumentation_dateiname(string $standort, int $msno, string $msName, int $ts, string $endung): string
{
    $standortSauber = dokumentation_teil_bereinigen($standort, 'standort');
    $msNameSauber   = dokumentation_teil_bereinigen($msName, 'miniserver');
    return 'dokumentation_' . $standortSauber . '_' . $msno . '_' . $msNameSauber . '_' . gmdate('Ymd-His', $ts) . '.' . $endung;
}

function dokumentation_dateiname_ascii(string $name): string
{
    $ersatz = array('ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss');
    $t = strtr($name, $ersatz);
    $mitU = preg_replace('/[^\x20-\x7E]/u', '_', $t);
    $t = ($mitU !== null) ? $mitU : preg_replace('/[^\x20-\x7E]/', '_', $t);
    if ($t === null) {
        $t = '';
    }
    $t = trim($t);
    return $t !== '' ? $t : 'dokumentation';
}

function dokumentation_entscheiden(PDO $pdo, FM\BackupStore $bs, array $chk, array $wer, string $siteId, int $msno, ?string $k = null): array
{
    $leer = array('ok' => false, 'code' => '', 'pfad' => '', 'name' => '', 'sha256' => '', 'site_name' => '', 'ms_name' => '');
    if (!FM\Ui\Layout::sessionOk($chk)) {
        $leer['code'] = 'sitzung';
        return $leer;
    }

    $st = $pdo->prepare(
        'SELECT p.dateiname AS dateiname, p.sha256 AS sha256, p.abgelegt AS abgelegt, p.schluessel_offen AS schluessel_offen, '
        . 'p.schluessel_tresor AS schluessel_tresor, s.name AS site_name, m.name AS ms_name '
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

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'betrachter_backup', $pdo)) {
        $leer['code'] = 'berechtigung';
        return $leer;
    }

    $pfad = $l['datei'];
    if ($verschluesselt) {
        if ($k === null) {
            $leer['code'] = 'schluessel';
            return $leer;
        }
        if (!FM\Chiffrat::schluesselPasst($pfad, $k)) {
            $leer['code'] = 'schluessel_falsch';
            return $leer;
        }
        $pfad = FM\ChiffratStrom::uri($pfad, $k);
    }

    return array(
        'ok' => true, 'code' => '', 'pfad' => $pfad, 'name' => $name,
        'sha256'    => (string)$row['sha256'],
        'site_name' => ($row['site_name'] !== null && $row['site_name'] !== '') ? (string)$row['site_name'] : $siteId,
        'ms_name'   => ($row['ms_name'] !== null && $row['ms_name'] !== '') ? (string)$row['ms_name'] : '',
    );
}

function dokumentation_optionen(): array
{
    return array('hardware' => true, 'uuid' => false);
}

if (!defined('FM_DOKUMENTATION_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $sid = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);
    if (!FM\Ui\Layout::sessionOk($chk)) {
        http_response_code(401);
        exit;
    }

    if (!FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), 'dokumentation')) {
        http_response_code(403);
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
    $format = isset($ein['format']) ? (string)$ein['format'] : 'html';
    if ($format !== 'md' && $format !== 'html' && $format !== 'pdf' && $format !== 'xlsx') {
        $format = 'html';
    }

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

    $ergebnis = dokumentation_entscheiden($pdo, $bs, $chk, $wer, $siteId, $msno, $k);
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

    $firmwareJeSerial = FM\Ui\Dokumentation::firmwareJeSerial($pdo, $siteId);
    $lesefehler = null;
    $modell = FM\Projektmodell::ausDatei($ergebnis['pfad'], $firmwareJeSerial, $lesefehler);
    if ($modell === null && is_array($lesefehler)) {

        $lesefehler['auszug'] = FM\ChiffratStrom::ist($ergebnis['pfad']) ? '' : ($lesefehler['auszug'] ?? '');
    }
    if ($modell === null) {

        http_response_code(422);
        header('Content-Type: text/plain; charset=utf-8');
        echo FM\Ui\Dokumentation::fehlerText($lesefehler !== null ? $lesefehler : array('art' => 'intern', 'meldung' => ''));
        exit;
    }

    $optionen = dokumentation_optionen();
    $partnerName = FM\Ui\Dokumentation::partnername($pdo);
    FM\Audit::log($pdo, $wer, 'dokumentation_erzeugt', $siteId, '(' . $format . ') ' . $ergebnis['name'], $now);

    if ($format === 'md') {
        $inhalt = FM\Ui\Dokumentation::alsMarkdown($modell, $optionen, $partnerName);
        $dateiname = dokumentation_dateiname($ergebnis['site_name'], $msno, $ergebnis['ms_name'], $now, 'md');
        header('Content-Type: text/markdown; charset=UTF-8');
    } elseif ($format === 'pdf') {

        require_once __DIR__ . '/../lib/Ui/DokumentationPdf.php';
        $inhalt = FM\Ui\DokumentationPdf::alsPdf($modell, $optionen, $partnerName);
        $dateiname = dokumentation_dateiname($ergebnis['site_name'], $msno, $ergebnis['ms_name'], $now, 'pdf');
        header('Content-Type: application/pdf');
    } elseif ($format === 'xlsx') {

        require_once __DIR__ . '/../lib/Ui/DokumentationExcel.php';
        $inhalt = FM\Ui\DokumentationExcel::alsExcel($modell, $optionen, $partnerName);
        if ($inhalt === '') {

            http_response_code(500);
            exit;
        }
        $dateiname = dokumentation_dateiname($ergebnis['site_name'], $msno, $ergebnis['ms_name'], $now, 'xlsx');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    } else {
        $inhalt = FM\Ui\Dokumentation::alsHtmlStandalone($modell, $optionen, $partnerName);
        $dateiname = dokumentation_dateiname($ergebnis['site_name'], $msno, $ergebnis['ms_name'], $now, 'html');
        header('Content-Type: text/html; charset=UTF-8');
    }
    header('Content-Length: ' . (string)strlen($inhalt));
    header('Content-Disposition: attachment; filename="' . dokumentation_dateiname_ascii($dateiname) . '"'
        . "; filename*=UTF-8''" . rawurlencode($dateiname));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $inhalt;
    exit;
}
