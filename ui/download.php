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

foreach (array('Config', 'Db', 'Auth', 'Session', 'Audit', 'BackupStore', 'Rollen', 'Backup') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

function download_dateiname(string $standort, int $ts, string $endung): string
{
    $ohneKritisch = str_replace(array("\r", "\n", '"', ';', '\\'), '', $standort);
    $sauber = preg_replace('/[\x00-\x1F\x7F]/', '', $ohneKritisch);
    if ($sauber === null) {
        $sauber = '';
    }
    $sauber = trim($sauber);
    if ($sauber === '') {
        $sauber = 'standort';
    }
    return $sauber . '_' . gmdate('Ymd-His', $ts) . '.' . $endung;
}

function download_dateiname_ascii(string $name): string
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

function download_entscheiden(PDO $pdo, FM\BackupStore $bs, array $chk, array $wer, int $id, int $now, bool $pruefsumme = false, ?string $k = null): array
{
    $leer = array('ok' => false, 'code' => '', 'site_id' => '', 'backup_name' => '', 'dateiname' => '', 'pfad' => '', 'sha256' => '',
                  'versiegelt' => false, 'k' => '', 'kopf_klar' => '', 'sha256_klar' => '');

    if (!FM\Ui\Layout::sessionOk($chk)) {
        $leer['code'] = 'sitzung';
        return $leer;
    }

    $st = $pdo->prepare(
        'SELECT b.site_id AS site_id, b.name AS backup_name, b.ts AS ts, b.sha256 AS sha256, '
        . 'b.loxname AS loxname, b.schluessel_tresor AS schluessel_tresor, b.kopf AS kopf, b.sha256_klar AS sha256_klar, '
        . 's.name AS site_name '
        . 'FROM fm_backup b LEFT JOIN fm_site s ON s.id = b.site_id '
        . 'WHERE b.id = ?'
    );
    $st->execute(array($id));
    $row = $st->fetch();
    if (!$row) {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    $backupName = (string)$row['backup_name'];
    $pfad = $bs->path($backupName);
    if ($pfad === '' || !is_file($pfad)) {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    $siteId = (string)$row['site_id'];
    $siteName = ($row['site_name'] !== null && $row['site_name'] !== '')
        ? (string)$row['site_name']
        : $siteId;

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'betrachter_backup', $pdo)) {
        $leer['code'] = 'berechtigung';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, $pruefsumme ? 'download_pruefsumme' : 'download', $siteId, $backupName, $now);

    $loxname = (isset($row['loxname']) && is_string($row['loxname']) && $row['loxname'] !== '')
        ? $row['loxname'] : '';

    $endung = pathinfo($backupName, PATHINFO_EXTENSION);
    if ($endung === '') {
        $endung = 'zip';
    }
    $dateiname = ($loxname !== '') ? ($loxname . '.' . $endung) : download_dateiname($siteName, (int)$row['ts'], $endung);

    $versiegelt = isset($row['schluessel_tresor']) && $row['schluessel_tresor'] !== null && $row['schluessel_tresor'] !== '';
    $klarSha = $versiegelt && isset($row['sha256_klar']) && is_string($row['sha256_klar']) ? $row['sha256_klar'] : '';
    $kopfKlar = '';
    if ($versiegelt && !($pruefsumme && $klarSha !== '')) {
        if ($k === null) {
            $leer['code'] = 'schluessel';
            return $leer;
        }
        $kopfKlar = FM\Backup::kopfOeffnen((string)$row['kopf'], $pfad, $k);
        if ($kopfKlar === null || !FM\Chiffrat::schluesselPasst($pfad, $k)) {
            $leer['code'] = 'schluessel_falsch';
            return $leer;
        }
    }

    return array(
        'ok'          => true,
        'code'        => '',
        'site_id'     => $siteId,
        'backup_name' => $backupName,
        'dateiname'   => $dateiname,
        'pfad'        => $pfad,
        'sha256'      => $versiegelt ? $klarSha : (string)$row['sha256'],
        'versiegelt'  => $versiegelt,
        'k'           => $versiegelt && $k !== null ? $k : '',
        'kopf_klar'   => (string)$kopfKlar,
        'sha256_klar' => $klarSha,
        'id'          => $id,
    );
}

function download_pruefsummeDatei(string $sha256, string $dateiname): string
{
    return $sha256 . '  ' . $dateiname . "\n";
}

if (!defined('FM_DOWNLOAD_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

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
        try {
            $kRoh = FM\B64::decode(isset($_POST['k']) ? (string)$_POST['k'] : '');
        } catch (\Throwable $e) {
            $kRoh = '';
        }
        $k = strlen($kRoh) === FM\Chiffrat::SCHLUESSEL ? $kRoh : '';
    }
    $id = isset($ein['id']) ? (int)$ein['id'] : 0;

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

    $ergebnis = download_entscheiden($pdo, $bs, $chk, $wer, $id, $now, $pruefsumme, $k);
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

        if ($ergebnis['versiegelt'] && $ergebnis['sha256'] === '') {
            @set_time_limit(0);
            $h = FM\Backup::klartextAusgeben($ergebnis['kopf_klar'], $ergebnis['pfad'], $ergebnis['k'], false);
            if ($h === null) {
                http_response_code(409);
                exit;
            }
            $pdo->prepare('UPDATE fm_backup SET sha256_klar = ? WHERE id = ?')->execute(array($h, (int)$ergebnis['id']));
            $ergebnis['sha256'] = $h;
        }
        $inhalt = download_pruefsummeDatei($ergebnis['sha256'], $ergebnis['dateiname']);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Length: ' . (string)strlen($inhalt));
        $pruefsummeDateiname = $ergebnis['dateiname'] . '.sha256';
        header('Content-Disposition: attachment; filename="' . download_dateiname_ascii($pruefsummeDateiname) . '"'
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

    header('Content-Type: application/zip');

    $groesse = $ergebnis['versiegelt']
        ? FM\Backup::KOPF_KLAR + FM\Chiffrat::klartextGroesse($ergebnis['pfad'])
        : @filesize($ergebnis['pfad']);
    if ($groesse !== false && $groesse < FM\Backup::KOPF_KLAR) {
        $groesse = false;
    }
    if ($groesse !== false) {
        header('Content-Length: ' . (string)$groesse);
    }

    $dateinameAscii = download_dateiname_ascii($ergebnis['dateiname']);
    header('Content-Disposition: attachment; filename="' . $dateinameAscii . '"'
        . "; filename*=UTF-8''" . rawurlencode($ergebnis['dateiname']));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    if ($ergebnis['versiegelt']) {

        @set_time_limit(0);
        $h = FM\Backup::klartextAusgeben($ergebnis['kopf_klar'], $ergebnis['pfad'], $ergebnis['k'], true);
        if ($h !== null && $ergebnis['sha256_klar'] === '') {
            $pdo->prepare('UPDATE fm_backup SET sha256_klar = ? WHERE id = ?')->execute(array($h, (int)$ergebnis['id']));
        }
        exit;
    }
    $bs->stream($ergebnis['backup_name']);
    exit;
}
