<?php
// Tab der Fernwartung eines SmartFleet-Gateways (Spec
// 2026-10-11-esp32-p4b-fernwartung, 15): zeigt den Aufbau der Sitzung und
// danach die Seite des Gateways selbst, im Vollbild in einem isolierten
// iframe. Die Aufrufe der Seite stellt assets/fm-fernsitzung.js ueber
// fernwartung-api.php (aufruf/ergebnisse). Rolle wie dort: Administrator am
// Standort.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// Kein Autoloader - jede benutzte Klasse explizit.
foreach (array('Config', 'Db', 'Auth', 'Session', 'Store', 'Rollen', 'Lang', 'Nummern') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

/**
 * Darf dieser Aufrufer die Fernwartung dieses Gateways sehen? Reine
 * Funktion wie live_entscheiden().
 *
 * @return array ['ok'=>bool,'code'=>string,'standort'=>string,'geraet'=>string]
 */
function fernsitzung_entscheiden(PDO $pdo, array $wer, string $siteId, int $msno): array
{
    $aus = array('ok' => false, 'code' => '', 'standort' => '', 'geraet' => '');
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        $aus['code'] = 'berechtigung';
        return $aus;
    }
    $store = new FM\Store($pdo);
    $site = $store->siteById($siteId);
    if (empty($site)) {
        $aus['code'] = 'berechtigung';   // kein Hinweis, ob es den Standort gibt
        return $aus;
    }
    $geraet = FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
    if ($geraet === null && $msno !== 0) {
        $aus['code'] = 'kein_gateway';
        return $aus;
    }
    $gs = $store->siteById($siteId, $geraet !== null ? $geraet : $siteId);
    if (!isset($gs['agent_typ']) || $gs['agent_typ'] !== 'esp32') {
        $aus['code'] = 'kein_gateway';
        return $aus;
    }
    $aus['ok'] = true;
    $aus['standort'] = isset($site['name']) ? (string)$site['name'] : $siteId;
    $aus['geraet'] = isset($gs['loxberry_name']) && is_string($gs['loxberry_name']) ? $gs['loxberry_name'] : '';
    return $aus;
}

if (!defined('FM_FERNSITZUNG_TESTMODUS')) {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $chk = FM\Ui\Layout::requireSession($pdo);
    $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
    if (isset($user['sprache']) && is_string($user['sprache']) && $user['sprache'] !== '') {
        FM\Lang::fuerAnfrage($user['sprache']);
    }
    $wer = array(
        'id' => (int)$user['id'], 'email' => (string)$user['email'],
        'rolle' => isset($user['rolle']) ? (string)$user['rolle'] : '',
        'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global',
    );
    $siteId = isset($_GET['site']) && is_string($_GET['site']) ? $_GET['site'] : '';
    $msno = isset($_GET['msno']) && is_string($_GET['msno']) && ctype_digit($_GET['msno']) ? (int)$_GET['msno'] : 0;
    $e = fernsitzung_entscheiden($pdo, $wer, $siteId, $msno);
    $sid = FM\Ui\Layout::sid();

    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    $t = function (string $k) use ($esc): string { return $esc(FM\Lang::t('fernwartung.' . $k)); };
    $texte = array();
    foreach (array('fs_aufbau', 'fs_aufbau_hinweis', 'fs_laden', 'fs_ende', 'fs_ende_hinweis', 'fs_neustart', 'fs_neustart_text',
                   'fs_ohne_sitzung', 'fs_nicht_offen', 'fs_fehler_laden', 'fs_ohne_k', 'fs_schritt_offen', 'schritt_abgeschickt',
                   'schritt_abgeholt', 'gw_nw_w_titel', 'gw_nw_w_hinweis', 'gw_nw_ok', 'gw_nw_zurueck_titel', 'gw_nw_zurueck',
                   'gw_nw_unklar', 'fs_pw_geaendert', 'fs_pw_hilfe', 'fs_pw_kopieren', 'fs_kopieren', 'fs_kopiert') as $k) {
        $texte[$k] = FM\Lang::t('fernwartung.' . $k);
    }
    $json = json_encode($texte, JSON_UNESCAPED_UNICODE);
    $titel = $e['ok'] ? sprintf(FM\Lang::t('fernwartung.fs_titel'), $e['standort']) : FM\Lang::t('fernwartung.titel');
    $theme = isset($_COOKIE[FM\Ui\Layout::THEME_COOKIE]) && $_COOKIE[FM\Ui\Layout::THEME_COOKIE] === 'dark' ? 'dark' : 'light';

    echo '<!DOCTYPE html>' . "\n" . '<html lang="' . $esc(FM\Lang::aktuell()) . '">' . "\n<head>\n"
        . '<meta charset="utf-8">' . "\n" . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . FM\Ui\Layout::faviconLink()
        . '<title>' . $esc($titel) . '</title>' . "\n"
        . '<link rel="stylesheet" href="assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '">' . "\n"
        . "</head>\n" . '<body class="fm-fs-body' . ($theme === 'dark' ? ' fm-dark' : '') . '">' . "\n";
    echo '<main class="fm-fs" data-fs data-fs-site="' . $esc($siteId) . '" data-fs-msno="' . $msno . '"'
        . ' data-fs-csrf="' . $esc(FM\Ui\Layout::csrfToken($sid)) . '" data-fs-standort="' . $esc($e['standort']) . '"'
        . ' data-fs-texte="' . $esc($json === false ? '{}' : $json) . '">' . "\n";
    echo '<div class="fm-fs-mitte" data-fs-karte><div class="fm-card fm-fs-karte">'
        . '<h1 class="fm-card-title">' . $esc($titel) . '</h1>';
    if (!$e['ok']) {
        echo '<div class="fm-banner fm-banner-warn"><span>' . $t('fs_fehler_' . $e['code']) . '</span></div></div></div></main></body></html>';
        exit;
    }
    if ($e['geraet'] !== '') {
        echo '<p class="fm-form-help">' . $esc(sprintf(FM\Lang::t('fernwartung.fs_geraet'), $e['geraet'])) . '</p>';
    }
    // Inhalt (Aufbau, Laden, Ende) fuellt fm-fernsitzung.js
    echo '<div class="fm-fw" data-fs-inhalt></div>'
        . '<div class="fm-fw-knopfzeile" data-fs-schliessen-zeile hidden><button type="button" class="fm-btn fm-btn-sekundaer" data-fs-schliessen>'
        . $t('fs_tab_schliessen') . '</button></div>'
        . '</div></div>' . "\n";
    echo '<iframe class="fm-fs-geraet" data-fs-geraet title="' . $esc($titel) . '" sandbox="allow-scripts" hidden></iframe>' . "\n";
    echo '</main>' . "\n"
        . '<script src="assets/fm-api.js?v=' . FM\Ui\Layout::assetVersion('fm-api.js') . '"></script>' . "\n"
        . '<script src="assets/fm-tunnel.js?v=' . FM\Ui\Layout::assetVersion('fm-tunnel.js') . '"></script>' . "\n"
        . '<script src="assets/fm-fernbruecke.js?v=' . FM\Ui\Layout::assetVersion('fm-fernbruecke.js') . '"></script>' . "\n"
        . '<script src="assets/fm-fernsitzung.js?v=' . FM\Ui\Layout::assetVersion('fm-fernsitzung.js') . '"></script>' . "\n"
        . "</body>\n</html>\n";
}
