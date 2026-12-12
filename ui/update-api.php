<?php
// AJAX-Endpunkt des Reiters "Updates" (Spec 2026-09-28-server-updates,
// Abschnitt 7). Nur Inhaber, nur POST mit JSON und CSRF.
//
// BEWUSST OHNE Wartungssperre: Waehrend eines manuellen Updates treibt genau
// dieser Endpunkt die Schritte an - auch im Wartungsmodus.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('json');
date_default_timezone_set('UTC');

foreach (array('B64', 'Ed', 'Config', 'Db', 'Auth', 'Session', 'Rollen', 'Lang', 'Cert', 'Lizenz', 'Version',
               'ReleaseKey', 'UpdatePlaner', 'UpdateUpload') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

function update_api_ok(array $daten): array
{
    return array('status' => 200, 'data' => array('ok' => true, 'code' => '', 'data' => $daten));
}

function update_api_fehler(string $code, int $status = 200, string $arg = ''): array
{
    return array('status' => $status, 'data' => array('ok' => false, 'code' => $code, 'arg' => $arg));
}

/** Groesstes Stueck des Update-Protokolls je Antwort. */
const UPDATE_API_LOG_STUECK = 262144;

/**
 * Das Protokoll des laufenden bzw. letzten Updates (update.log)
 * ab Byte $ab - das Popup holt so nur das Neue. Liegt $ab hinter dem Ende,
 * hat ein neuer Lauf begonnen: dann leer mit bis=0, der naechste Abruf
 * liest von vorn.
 */
function update_api_log(string $dir, int $ab): array
{
    $pfad = $dir . '/update.log';
    clearstatcache(true, $pfad);
    $groesse = is_file($pfad) ? (int)filesize($pfad) : 0;
    if ($ab < 0 || $ab > $groesse || $groesse === 0) {
        return array('text' => '', 'bis' => 0);
    }
    $h = @fopen($pfad, 'rb');
    if ($h === false) {
        return array('text' => '', 'bis' => 0);
    }
    fseek($h, $ab);
    $text = (string)fread($h, UPDATE_API_LOG_STUECK);
    fclose($h);
    return array('text' => $text, 'bis' => $ab + strlen($text));
}

/**
 * Pfad des Update-Protokolls fuer den Download, '' ohne Protokoll. Bewusst
 * ohne FM\Update\Ablauf: die Klasse kommt erst ueber die Laufkopie
 * (UpdatePlaner::ablauf) und ist hier sonst nicht geladen.
 */
function update_api_log_datei(array $cfg): string
{
    if (!isset($cfg['data_dir']) || !is_string($cfg['data_dir']) || $cfg['data_dir'] === '') {
        return '';
    }
    $pfad = rtrim($cfg['data_dir'], '/') . '/update/update.log';
    return is_file($pfad) ? $pfad : '';
}

/** Uebersicht plus das neue Stueck des Protokolls ab daten.log_ab. */
function update_api_stand(PDO $pdo, array $cfg, int $now, string $dir, array $d): array
{
    $u = FM\UpdatePlaner::uebersicht($pdo, $cfg, $now);
    $u['log'] = $dir !== '' ? update_api_log($dir, isset($d['log_ab']) ? (int)$d['log_ab'] : 0) : array('text' => '', 'bis' => 0);
    return $u;
}

function update_api_log_name(string $version): string
{
    return 'smartfleet-update-' . preg_replace('/[^0-9.]/', '', $version) . '-' . gmdate('Ymd-His') . '.log';
}

/**
 * Fuehrt $arbeit unter der Update-Sperre aus (Review, Important 2): Ohne sie
 * konnte "Zurueckspielen" parallel zum eigenen Antreiben laufen und einen
 * gemischten Stand als "zurueckgespielt" melden. Wer die Sperre nicht
 * bekommt, erfaehrt "laeuft".
 */
function update_api_gesperrt(PDO $pdo, callable $arbeit): array
{
    if (!FM\Update\Lader::sperren($pdo)) {
        return update_api_fehler('laeuft');
    }
    try {
        return $arbeit();
    } finally {
        FM\Update\Lader::entsperren($pdo);
    }
}

/**
 * "Zurueckspielen" nur, wenn niemand den Lauf antreibt: nach einem
 * gescheiterten Rueckfall, oder wenn das Wartungsflag verfallen ist.
 */
function update_api_zurueck_erlaubt(array $u): bool
{
    $z = $u['zustand'];
    if ($z === null) {
        return false;
    }
    $nach = array('kopieren', 'migrieren', 'abschluss');
    return ($z['schritt'] === 'fehler' && in_array($z['fehler_schritt'], $nach, true))
        || (!empty($u['laeuft']) && in_array($z['schritt'], $nach, true) && empty($u['wartung_aktiv']));
}

/**
 * Schlanke Standseite fuer GET - auch im Wartungsmodus erreichbar (Review,
 * Important 1; Spec 9.4). Die Wartungsseite verlinkt hierher. Bewusst ohne
 * Layout: Das kann mitten im Kopieren halb ausgetauscht sein.
 */
function update_api_seite(array $u, string $csrf): string
{
    $e = function (string $s): string {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    };
    $z = $u['zustand'];
    $zeile = FM\Lang::t('update.keine_neuere');
    if ($z !== null) {
        $zeile = FM\Lang::t('update.fortschritt', (string)$z['ziel_v']) . ': '
            . (in_array($z['schritt'], array('fehler', 'zurueckgespielt'), true)
                ? FM\Lang::t('update.schritt.' . $z['schritt'], (string)$z['fehler'])
                : FM\Lang::t('update.schritt.' . $z['schritt']));
    }
    $h = '<!DOCTYPE html><html lang="' . $e(FM\Lang::aktuell()) . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>SmartFleet</title><style>'
        . 'body{margin:0;font-family:system-ui,sans-serif;background:#f4f7f5;color:#1d2a24;padding:16px}'
        . 'main{max-width:560px;margin:40px auto}h1{font-size:20px}p{color:#5c6d65}a{color:#1f7a4d}'
        . 'button{font:inherit;padding:8px 16px;margin:4px;border-radius:6px;border:1px solid #1f7a4d;background:#1f7a4d;color:#fff}'
        . 'button.zweit{background:transparent;color:#1f7a4d}'
        . '@media (prefers-color-scheme: dark){body{background:#101814;color:#e4ede8}p{color:#90a89b}a{color:#6fd39b}'
        . 'button{border-color:#6fd39b;background:#2e8b5a}button.zweit{color:#6fd39b}}'
        . '</style></head><body><main data-csrf="' . $e($csrf) . '">'
        . '<h1>' . $e(FM\Lang::t('update.lauf_titel')) . '</h1>'
        . '<p>SmartFleet ' . $e((string)$u['installiert']) . '</p>'
        . '<p id="zeile">' . $e($zeile) . '</p><p>';
    if (!empty($u['laeuft'])) {
        $h .= '<button type="button" id="fortsetzen">' . $e(FM\Lang::t('update.fortsetzen')) . '</button>';
    }
    if (update_api_zurueck_erlaubt($u)) {
        $h .= '<button type="button" class="zweit" id="zurueck">' . $e(FM\Lang::t('update.zurueckspielen')) . '</button>';
    }
    $h .= '</p>';
    if (empty($u['wartung_aktiv'])) {
        $h .= '<p><a href="settings.php?tab=updates">' . $e(FM\Lang::t('update.zur_verwaltung')) . '</a></p>';
    }
    $h .= '<script>(function(){var m=document.querySelector("main"),c=m.getAttribute("data-csrf");'
        . 'function api(a){return fetch("update-api.php",{method:"POST",credentials:"same-origin",'
        . 'headers:{"Content-Type":"application/json"},body:JSON.stringify({aktion:a,csrf:c,daten:{}})})'
        . '.then(function(r){return r.json();});}'
        . 'function weiter(){api("schritt").then(function(r){if(r.ok&&r.data.laeuft){setTimeout(weiter,300);}else{location.reload();}})'
        . '.catch(function(){setTimeout(weiter,3000);});}'
        . 'var f=document.getElementById("fortsetzen");if(f){f.addEventListener("click",function(){f.disabled=true;weiter();});}'
        . 'var z=document.getElementById("zurueck");if(z){z.addEventListener("click",function(){z.disabled=true;'
        . 'api("zurueckspielen").then(function(){location.reload();});});}'
        . '})();</script></main></body></html>';
    return $h;
}

function update_api_entscheiden(PDO $pdo, array $cfg, array $chk, string $csrfSoll, array $user, array $req, int $now): array
{
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return update_api_fehler('sitzung', 401);
    }
    $csrf = (isset($req['csrf']) && is_string($req['csrf'])) ? $req['csrf'] : '';
    if ($csrf === '' || !hash_equals($csrfSoll, $csrf)) {
        return update_api_fehler('csrf', 403);
    }
    if (!FM\Rollen::darf($user, 'inhaber')) {
        return update_api_fehler('berechtigung', 403);
    }
    $aktion = (isset($req['aktion']) && is_string($req['aktion'])) ? $req['aktion'] : '';
    $d = (isset($req['daten']) && is_array($req['daten'])) ? $req['daten'] : array();
    $dir = (isset($cfg['data_dir']) && is_string($cfg['data_dir'])) ? rtrim($cfg['data_dir'], '/') . '/update' : '';

    // Legt config.php Updates fest, spielt der Betreiber sie ein: kein
    // Hochladen und kein Installieren von Hand (Verwerfen bleibt erlaubt).
    if (in_array($aktion, array('upload_init', 'upload_chunk', 'upload_complete', 'installieren'), true)
        && FM\UpdatePlaner::manuellGesperrt($cfg)) {
        return update_api_fehler('gesperrt', 403);
    }

    switch ($aktion) {
        case 'status':
            if ($dir !== '') {
                FM\UpdateUpload::aufraeumen($dir, $now);
            }
            return update_api_ok(update_api_stand($pdo, $cfg, $now, $dir, $d));
        case 'pruefen':
            // Ein gescheiterter Abruf wird gemeldet - der Reiter zeigt sonst
            // "geprueft", obwohl keine Liste ankam.
            // Gateway-Firmware gleich mit (Spec 2026-10-06, 2.3) - ihr Ergebnis
            // entscheidet nicht ueber die Antwort an den Reiter.
            FM\GeraeteUpdate::indexAktualisieren($pdo, $cfg, $now);
            if (FM\UpdatePlaner::indexAktualisieren($pdo, $cfg, $now) === null) {
                return update_api_fehler('pruefung');
            }
            return update_api_ok(FM\UpdatePlaner::uebersicht($pdo, $cfg, $now));
        case 'einstellungen':
            $r = FM\UpdatePlaner::speichern($pdo, $cfg, !empty($d['auto']),
                (isset($d['fenster']) && is_string($d['fenster'])) ? $d['fenster'] : '', $now);
            return $r['ok'] ? update_api_ok(FM\UpdatePlaner::uebersicht($pdo, $cfg, $now)) : update_api_fehler($r['code']);
        case 'geraete_einstellungen':
            // Updates der Geraete (Spec 2026-10-06, 2.1) - eigene Einstellung,
            // wie die Server-Updates an die Lizenzfunktion "maintenance" gebunden.
            $r = FM\GeraeteUpdate::speichern($pdo, $cfg, !empty($d['auto']),
                (isset($d['fenster']) && is_string($d['fenster'])) ? $d['fenster'] : '');
            return $r['ok'] ? update_api_ok(FM\GeraeteUpdate::anzeige($pdo, $cfg)) : update_api_fehler($r['code']);
        case 'statistik':
            // Installationsstatistik (Spec 2026-10-30) - Sperre ueber config.php
            // prueft Statistik::speichern() selbst.
            $r = FM\Statistik::speichern($pdo, $cfg, !empty($d['an']));
            return $r['ok'] ? update_api_ok(FM\UpdatePlaner::uebersicht($pdo, $cfg, $now)) : update_api_fehler('statistik_gesperrt');
        case 'erneut':
            FM\UpdatePlaner::erneutVersuchen($pdo);
            return update_api_ok(FM\UpdatePlaner::uebersicht($pdo, $cfg, $now));
        case 'upload_init':
            if ($dir === '') {
                return update_api_fehler('intern');
            }
            return update_api_gesperrt($pdo, function () use ($pdo, $cfg, $dir, $d) {
                $ab = FM\UpdatePlaner::ablauf($cfg, $pdo);
                if ($ab->gesperrt()) {
                    return update_api_fehler($ab->laeuft() ? 'laeuft' : 'rueckfall_offen');
                }
                $r = FM\UpdateUpload::init($dir, isset($d['groesse']) ? (int)$d['groesse'] : 0,
                    (isset($d['sha256']) && is_string($d['sha256'])) ? $d['sha256'] : '',
                    (isset($d['name']) && is_string($d['name'])) ? $d['name'] : '');
                return $r['ok'] ? update_api_ok(array()) : update_api_fehler($r['code']);
            });
        case 'upload_chunk':
            $r = FM\UpdateUpload::chunk($dir, isset($d['offset']) ? (int)$d['offset'] : -1,
                (isset($d['daten']) && is_string($d['daten'])) ? $d['daten'] : '');
            return $r['ok'] ? update_api_ok(array()) : update_api_fehler($r['code']);
        case 'upload_complete':
            $r = FM\UpdateUpload::complete($dir);
            if (!$r['ok']) {
                return update_api_fehler($r['code']);
            }
            $p = FM\UpdatePlaner::ablauf($cfg, $pdo)->vorpruefen($r['pfad'], FM\Version::aktuell());
            if (!$p['ok']) {
                // Ein abgelehntes Paket bleibt nicht liegen.
                FM\UpdateUpload::verwerfen($dir);
                return update_api_fehler($p['code'], 200, $p['stufe']);
            }
            FM\UpdateUpload::geprueft($dir, $p['v']);
            return update_api_ok(array('v' => $p['v'], 'upload' => FM\UpdateUpload::bereit($dir)));
        case 'upload_verwerfen':
            if ($dir !== '') {
                FM\UpdateUpload::verwerfen($dir);
            }
            return update_api_ok(FM\UpdatePlaner::uebersicht($pdo, $cfg, $now));
        case 'installieren':
            return update_api_gesperrt($pdo, function () use ($pdo, $cfg, $dir, $now, $d) {
                $r = FM\UpdatePlaner::ablauf($cfg, $pdo)->starteManuell($dir . '/upload.zip', FM\Version::aktuell(), $now);
                if ($r['ok']) {
                    FM\UpdateUpload::verwerfen($dir);   // das Archiv liegt jetzt als paket.zip beim Lauf
                }
                return $r['ok'] ? update_api_ok(update_api_stand($pdo, $cfg, $now, $dir, $d)) : update_api_fehler($r['code']);
            });
        case 'schritt':
            $ab = FM\UpdatePlaner::ablauf($cfg, $pdo);
            if (FM\Update\Lader::sperren($pdo)) {
                try {
                    // method_exists: mitten im Kopieren kann UpdatePlaner noch alt sein.
                    if ($ab->laeuft() && (!method_exists('FM\UpdatePlaner', 'frisch') || FM\UpdatePlaner::frisch($cfg))) {
                        $ab->schritt($now, 8.0);
                    }
                    FM\UpdatePlaner::abschlussMelden($pdo, $cfg, $ab);
                } finally {
                    FM\Update\Lader::entsperren($pdo);
                }
            }
            return update_api_ok(update_api_stand($pdo, $cfg, $now, $dir, $d));
        case 'zurueckspielen':
            return update_api_gesperrt($pdo, function () use ($pdo, $cfg, $now) {
                if (!update_api_zurueck_erlaubt(FM\UpdatePlaner::uebersicht($pdo, $cfg, $now))) {
                    return update_api_fehler('laeuft');
                }
                $r = FM\UpdatePlaner::ablauf($cfg, $pdo)->zurueckspielen($now);
                return $r['ok'] ? update_api_ok(FM\UpdatePlaner::uebersicht($pdo, $cfg, $now)) : update_api_fehler($r['code']);
            });
    }
    return update_api_fehler('aktion', 400);
}

if (!defined('FM_UPDATE_API_TESTMODUS')) {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $methode = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($methode === 'GET') {
        // Standseite - auch im Wartungsmodus (Spec 9.4, Review Important 1).
        $cfg = FM\Config::load();
        $pdo = FM\Db::connect($cfg['db']);
        $sid = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
        $chk = FM\Session::check($pdo, $sid, time());
        if (!FM\Ui\Layout::sessionOk($chk)) {
            header('Location: login.php');
            exit;
        }
        $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
        if (!is_array($user) || !FM\Rollen::darf($user, 'inhaber')) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo FM\Lang::t('update.code.berechtigung');
            exit;
        }
        if (isset($_GET['log'])) {
            // Update-Protokoll als Datei, fuer eine Supportanfrage.
            $datei = update_api_log_datei($cfg);
            if ($datei === '') {
                http_response_code(404);
                header('Content-Type: text/plain; charset=utf-8');
                echo FM\Lang::t('update.log.fehlt');
                exit;
            }
            $u = FM\UpdatePlaner::uebersicht($pdo, $cfg, time());
            $v = is_array($u['zustand']) && $u['zustand']['ziel_v'] !== null ? (string)$u['zustand']['ziel_v'] : FM\Version::aktuell();
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . update_api_log_name($v) . '"');
            header('Content-Length: ' . (string)filesize($datei));
            readfile($datei);
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo update_api_seite(FM\UpdatePlaner::uebersicht($pdo, $cfg, time()), FM\Ui\Layout::csrfToken($sid));
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    if ($methode !== 'POST') {
        header('Allow: GET, POST');
        http_response_code(405);
        echo '{"ok":false,"code":"methode"}';
        exit;
    }
    $max = 1500000;
    $roh = (string)file_get_contents('php://input', false, null, 0, $max + 1);
    $req = strlen($roh) > $max ? null : json_decode($roh, true);
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $sid = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);
    $user = (!empty($chk['ok']) && !empty($chk['user_id']))
        ? FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo) : array();
    try {
        $r = update_api_entscheiden($pdo, $cfg, $chk, FM\Ui\Layout::csrfToken($sid), is_array($user) ? $user : array(),
                                    is_array($req) ? $req : array(), $now);
    } catch (Throwable $e) {
        error_log('fm update-api: ' . $e->getMessage());
        $r = update_api_fehler('intern', 500);
    }
    http_response_code($r['status']);
    $json = json_encode($r['data'], JSON_UNESCAPED_UNICODE);
    echo $json === false ? '{"ok":false,"code":"intern"}' : $json;
    exit;
}
