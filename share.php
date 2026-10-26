<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

require_once __DIR__ . '/lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'Store', 'Rollen', 'Lizenz', 'Chart', 'ChartFreigabe',
               'Dashboard', 'DashboardDaten', 'Schema', 'SchemaDaten', 'Metrics', 'MailConfig') as $m) {
    require_once __DIR__ . '/lib/' . $m . '.php';
}
require_once __DIR__ . '/lib/Ui/Layout.php';
require_once __DIR__ . '/lib/Ui/Miniservers.php';
require_once __DIR__ . '/lib/Lang.php';

if (!defined('FM_UI_TESTMODUS')) {
    define('FM_UI_TESTMODUS', true);
}
require_once __DIR__ . '/ui/chart.php';
require_once __DIR__ . '/ui/systemchart.php';

require_once __DIR__ . '/ui/dashboard.php';

require_once __DIR__ . '/ui/schema.php';

function share_entscheiden(
    PDO $pdo, string $token, array $sessionChk, array $wer,
    ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null, ?int $now = null
): array {
    $now = $now !== null ? $now : time();

    if (preg_match('/^[a-z][0-9a-f]{48}$/D', $token) !== 1) {
        return array('status' => 'nicht_gefunden');
    }

    if (!in_array($token[0], FM\ChartFreigabe::TYPEN, true)) {
        return array('status' => 'nicht_gefunden');
    }
    $zeile = FM\ChartFreigabe::findenPerToken($pdo, $token);
    if ($zeile === null) {
        return array('status' => 'nicht_gefunden');
    }

    if ($zeile['ablauf_at'] !== null && $zeile['ablauf_at'] <= $now) {
        return array('status' => 'nicht_gefunden');
    }
    $store = new FM\Store($pdo);
    $site  = $store->siteById($zeile['site_id']);
    if (empty($site)) {
        return array('status' => 'nicht_gefunden');
    }

    if (!isset($site['state']) || $site['state'] !== 'active') {
        return array('status' => 'nicht_gefunden');
    }

    if ((int)$zeile['msno'] > 0) {
        $gefunden = false;
        foreach ($store->miniservers($zeile['site_id']) as $m) {
            if ((int)$m['msno'] === (int)$zeile['msno']) {
                $gefunden = true;
                break;
            }
        }
        if (!$gefunden) {
            return array('status' => 'nicht_gefunden');
        }
    }

    $tierF = $stufe !== null ? $stufe : FM\Lizenz::stufeDesPartners($pdo);
    if (!FM\ChartFreigabe::erlaubt($tierF, $matrixPfad !== null ? $matrixPfad : FM\Lizenz::STANDARD_PFAD, $signerPub32)) {
        return array('status' => 'lizenz_fehlt');
    }

    if ($zeile['login_pflicht']) {

        $ok = FM\Ui\Layout::sessionOk($sessionChk) && FM\Rollen::darfAmStandort($wer, $zeile['site_id'], 'betrachter', $pdo);
        if (!$ok) {
            return array('status' => 'login_noetig', 'next' => 'share.php?t=' . $token);
        }
    }

    if ($zeile['art'] === 'wert') {
        $tier = $stufe !== null ? $stufe : FM\Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : FM\Lizenz::STANDARD_PFAD;
        if (!chart_wert_lizenz_ok($tier, $pfad, $signerPub32)) {
            return array('status' => 'lizenz_fehlt');
        }
    }

    if ($zeile['art'] === 'dash') {
        $tier = $stufe !== null ? $stufe : FM\Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : FM\Lizenz::STANDARD_PFAD;

        if (!FM\Dashboard::erlaubt($tier, $pfad, $signerPub32)) {
            return array('status' => 'lizenz_fehlt');
        }

        $dash = FM\Dashboard::lesen($pdo, (string)$zeile['ziel']);
        if ($dash === null || $dash['site_id'] !== $zeile['site_id']) {
            return array('status' => 'nicht_gefunden');
        }
        return array('status' => 'gefunden', 'zeile' => $zeile, 'site' => $site, 'dash' => $dash);
    }

    if ($zeile['art'] === 'schema') {
        $tier = $stufe !== null ? $stufe : FM\Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : FM\Lizenz::STANDARD_PFAD;

        if (!FM\Schema::erlaubt($tier, $pfad, $signerPub32)) {
            return array('status' => 'lizenz_fehlt');
        }

        $schema = FM\Schema::lesen($pdo, (string)$zeile['ziel']);
        if ($schema === null || $schema['site_id'] !== $zeile['site_id']) {
            return array('status' => 'nicht_gefunden');
        }
        return array('status' => 'gefunden', 'zeile' => $zeile, 'site' => $site, 'schema' => $schema);
    }

    return array('status' => 'gefunden', 'zeile' => $zeile, 'site' => $site);
}

function share_sprache(array $user, array $cookie, string $acceptLanguage): string
{
    if (!empty($user)) {
        if (isset($user['sprache']) && is_string($user['sprache']) && isset(FM\Lang::SPRACHEN[$user['sprache']])) {
            return $user['sprache'];
        }
        $wahl = isset($cookie[FM\Lang::COOKIE]) ? (string)$cookie[FM\Lang::COOKIE] : '';
        if (isset(FM\Lang::SPRACHEN[$wahl])) {
            return $wahl;
        }
    }
    return FM\Lang::ausBrowser($acceptLanguage, 'en');
}

function share_daten_lesen(PDO $pdo, array $zeile, array $site, int $now, array $cfg): ?array
{
    $msDaten = null;
    if ((int)$zeile['msno'] === 0) {

        $msDaten = array('name' => FM\Ui\Miniservers::loxberryName($site));
    } else {
        foreach ((new FM\Store($pdo))->miniservers($zeile['site_id']) as $m) {
            if ((int)$m['msno'] === (int)$zeile['msno']) {
                $msDaten = $m;
                break;
            }
        }
    }
    if ($msDaten === null) {
        return null;
    }
    $msName = (string)$msDaten['name'];

    if ($zeile['art'] === 'wert') {
        list($blockUuid, $outName) = array_pad(explode('|', $zeile['ziel'], 2), 2, '');
        $tier = FM\Lizenz::stufeDesPartners($pdo);
        $daten = chart_wert_daten_lesen($pdo, $zeile['site_id'], (int)$zeile['msno'], $blockUuid, $outName, $now, $tier, $cfg);
        if ($daten === null) {
            return null;
        }
        return array(
            'titel' => $daten['label'], 'ms_name' => $msName, 'einheit' => $daten['einheit'], 'typ' => $daten['chart_typ'],
            'fein' => array(array('name' => $daten['label'], 'rolle' => 'primaer',
                'daten' => array_map(function ($r) { return array($r['t'] * 1000, round($r['avg'], 2)); }, $daten['fein']))),
            'grob' => array(array('name' => $daten['label'], 'rolle' => 'primaer',
                'daten' => array_map(function ($r) { return array($r['t'] * 1000, round($r['avg'], 2)); }, $daten['grob']))),
            'spanne_fein' => 86400 * 1000, 'spanne_grob' => $daten['spanne_grob'],
        );
    }

    $istLoxberry = ((int)$zeile['msno'] === 0);
    $metriken = $istLoxberry ? lb_verlauf_metriken() : ms_verlauf_metriken();
    if (!isset($metriken[$zeile['ziel']])) {
        return null;
    }
    $metrik = $metriken[$zeile['ziel']];
    $scope = $istLoxberry ? 'lb' : 'ms';
    return array(
        'titel' => FM\Lang::t($metrik['label']), 'ms_name' => $msName, 'einheit' => $metrik['einheit'], 'typ' => 'linie',
        'fein' => ms_verlauf_reihen_lesen($pdo, $zeile['site_id'], (int)$zeile['msno'], $metrik['reihen'], 300, $now - FM\Metrics::RETENTION[300], $now, $scope),
        'grob' => ms_verlauf_reihen_lesen($pdo, $zeile['site_id'], (int)$zeile['msno'], $metrik['reihen'], 3600, $now - FM\Metrics::RETENTION[3600], $now, $scope),
        'spanne_fein' => FM\Metrics::RETENTION[300] * 1000, 'spanne_grob' => FM\Metrics::RETENTION[3600] * 1000,
    );
}

function share_body_attr(?string $theme): string
{
    return $theme === 'dunkel' ? ' class="fm-dark"' : '';
}

function share_seite_rendern(string $partnerName, string $siteName, array $zeile, array $daten): void
{

    $titel = $daten['titel'] . ' - ' . $daten['ms_name'];
    echo '<!DOCTYPE html>' . "\n<html lang=\"" . FM\Ui\Layout::esc(FM\Lang::aktuell()) . "\">\n<head>\n";
    echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    echo '<meta name="robots" content="noindex, nofollow">' . "\n";
    echo '<title>' . FM\Ui\Layout::esc($titel) . ' - SmartFleet</title>' . "\n";
    echo '<link rel="stylesheet" href="ui/assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '">' . "\n";
    echo '<script src="ui/assets/echarts-5.6.0.min.js?v=' . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n";
    echo '<script src="ui/assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";
    echo "</head>\n<body" . share_body_attr(isset($zeile['theme']) ? (string)$zeile['theme'] : null) . ">\n";

    $werkzeug = '';

    $werkzeug .= '<button type="button" class="fm-verlauf-icon-knopf" data-verlauf-zoom-bereich '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zoom_bereich')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zoom_bereich')) . '">'
        . FM\Ui\Layout::iconBereichZoom() . '</button>' . "\n";
    $werkzeug .= '<button type="button" class="fm-verlauf-icon-knopf fm-aktiv" data-verlauf-auto-refresh aria-pressed="true" '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_auto_refresh')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_auto_refresh')) . '">'
        . FM\Ui\Layout::iconAktualisieren() . '</button>' . "\n";
    echo FM\Ui\Layout::shareKopf(
        $partnerName, (string)$daten['titel'], $siteName . ' · ' . $daten['ms_name'], $werkzeug
    );
    echo '<main class="fm-share-inhalt">' . "\n";
    echo '<div class="fm-verlauf-vollbild-chart" id="fm-verlauf-vollbild"></div>' . "\n";
    echo '</main>' . "\n";

    $zoomSekunden = $zeile['zoom'] !== null && isset(FM\ChartFreigabe::ZOOM_KATALOG[$zeile['zoom']])
        ? FM\ChartFreigabe::ZOOM_KATALOG[$zeile['zoom']] : null;
    echo '<script type="application/json" id="fm-share-daten">'
        . json_encode(array(
            'einheit' => $daten['einheit'], 'typ' => $daten['typ'], 'stufe' => $zeile['stufe'],
            'fein' => $daten['fein'], 'grob' => $daten['grob'],
            'spanne_fein' => $daten['spanne_fein'], 'spanne_grob' => $daten['spanne_grob'],
            'zoom_sekunden' => $zoomSekunden,
        ), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
    echo '<script>' . "\n"
        . '(function () {' . "\n"
        . '  var d = JSON.parse(document.getElementById("fm-share-daten").textContent);' . "\n"
        . '  var reihe = d.stufe === "fein" ? d.fein : d.grob;' . "\n"
        . '  var spanne = d.stufe === "fein" ? d.spanne_fein : d.spanne_grob;' . "\n"
        . '  window.FMCharts.verlaufGross("fm-verlauf-vollbild", reihe, d.einheit, spanne, d.typ);' . "\n"
        . '  if (d.zoom_sekunden) {' . "\n"
        . '    var chart = window.echarts.getInstanceByDom(document.getElementById("fm-verlauf-vollbild"));' . "\n"
        . '    var jetzt = Date.now();' . "\n"
        . '    chart.setOption({ xAxis: { min: jetzt - d.zoom_sekunden * 1000, max: jetzt } });' . "\n"
        . '  }' . "\n"
        . '  var zoomKnopf = document.querySelector("[data-verlauf-zoom-bereich]");' . "\n"
        . '  if (zoomKnopf) {' . "\n"
        . '    zoomKnopf.addEventListener("click", function () {' . "\n"
        . '      window.FMCharts.bereichZoomAktivieren("fm-verlauf-vollbild");' . "\n"
        . '    });' . "\n"
        . '  }' . "\n"
        . '  window.FMCharts.autoRefreshEinrichten(document.querySelector("[data-verlauf-auto-refresh]"), 60 * 1000);' . "\n"
        . '})();' . "\n"
        . '</script>' . "\n";
    echo "</body>\n</html>\n";
}

function share_dashboard_seite_rendern(
    string $partnerName, string $siteName, array $dash, array $kacheln, array $daten, ?string $theme
): void {
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    echo '<!DOCTYPE html>' . "\n<html lang=\"" . $esc(FM\Lang::aktuell()) . "\">\n<head>\n";
    echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    echo '<meta name="robots" content="noindex, nofollow">' . "\n";
    echo '<title>' . $esc((string)$dash['name']) . ' - SmartFleet</title>' . "\n";
    echo '<link rel="stylesheet" href="ui/assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '">' . "\n";
    echo '<link rel="stylesheet" href="ui/assets/gridstack-12.4.0.min.css?v='
        . FM\Ui\Layout::assetVersion('gridstack-12.4.0.min.css') . '">' . "\n";
    echo "</head>\n<body" . share_body_attr($theme) . ">\n";

    echo FM\Ui\Layout::shareKopf($partnerName, (string)$dash['name'], $siteName);
    echo '<main class="fm-share-inhalt fm-share-inhalt-breit">' . "\n";

    dashboard_raster_rendern(
        (string)$dash['site_id'], $dash, $kacheln, $daten, false, '', false, 'ui/', true
    );
    echo '</main>' . "\n";
    echo "</body>\n</html>\n";
}

function share_schema_seite_rendern(
    string $partnerName, string $siteName, array $schema, array $elemente, array $daten, string $token,
    ?string $theme
): void {
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    echo '<!DOCTYPE html>' . "\n<html lang=\"" . $esc(FM\Lang::aktuell()) . "\">\n<head>\n";
    echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    echo '<meta name="robots" content="noindex, nofollow">' . "\n";
    echo '<title>' . $esc((string)$schema['name']) . ' - SmartFleet</title>' . "\n";
    echo '<link rel="stylesheet" href="ui/assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '">' . "\n";

    echo "</head>\n<body" . share_body_attr($theme) . ">\n";
    echo FM\Ui\Layout::shareKopf($partnerName, (string)$schema['name'], $siteName);
    echo '<main class="fm-share-inhalt fm-share-inhalt-breit">' . "\n";

    schema_flaeche_rendern(
        (string)$schema['site_id'], $schema, $elemente, $daten, false, '', false, 'ui/', true, $token
    );
    echo '</main>' . "\n";
    echo "</body>\n</html>\n";
}

function share_nicht_gefunden_rendern(): void
{
    http_response_code(404);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>' . FM\Ui\Layout::esc(FM\Lang::t('share.nicht_gefunden_titel')) . ' - SmartFleet</title>'
        . '<link rel="stylesheet" href="ui/assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '"></head><body>'
        . '<main class="fm-share-inhalt"><p>' . FM\Ui\Layout::esc(FM\Lang::t('share.nicht_gefunden_text')) . '</p></main>'
        . '</body></html>';
}

function share_lizenz_fehlt_rendern(): void
{
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>' . FM\Ui\Layout::esc(FM\Lang::t('share.lizenz_fehlt_titel')) . ' - SmartFleet</title>'
        . '<link rel="stylesheet" href="ui/assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '"></head><body>'
        . '<main class="fm-share-inhalt"><p>' . FM\Ui\Layout::esc(FM\Lang::t('share.lizenz_fehlt_text')) . '</p></main>'
        . '</body></html>';
}

if (!defined('FM_SHARE_TESTMODUS')) {
    header('X-Robots-Tag: noindex, nofollow');

    header('Vary: Accept-Language, Cookie');

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $now = time();

    FM\ChartFreigabe::abgelaufeneLoeschen($pdo, $now);

    $token = isset($_GET['t']) ? (string)$_GET['t'] : '';
    $sid = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $chk = FM\Session::check($pdo, $sid, $now);
    $wer = array();
    $user = array();
    if (!empty($chk['ok']) && !empty($chk['user_id'])) {
        $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
        if (!empty($user)) {
            $wer = array('id' => (int)$user['id'], 'rolle' => isset($user['rolle']) ? (string)$user['rolle'] : '',
                'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global');
        }
    }

    FM\Lang::fuerAnfrage(share_sprache(
        FM\Ui\Layout::sessionOk($chk) && is_array($user) ? $user : array(), $_COOKIE,
        isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? (string)$_SERVER['HTTP_ACCEPT_LANGUAGE'] : ''
    ));

    $erg = share_entscheiden($pdo, $token, $chk, $wer, null, null, null, $now);
    switch ($erg['status']) {
        case 'nicht_gefunden':
            share_nicht_gefunden_rendern();
            exit;
        case 'login_noetig':

            header('Location: ui/login.php?next=' . rawurlencode($erg['next']));
            exit;
        case 'lizenz_fehlt':
            share_lizenz_fehlt_rendern();
            exit;
    }

    if ($erg['zeile']['art'] === 'dash') {

        $kacheln = FM\Dashboard::kacheln($pdo, (string)$erg['dash']['id']);
        $daten   = FM\DashboardDaten::alle(
            $pdo, $erg['dash'], $kacheln, $now, FM\Lizenz::stufeDesPartners($pdo), $cfg
        );
        share_dashboard_seite_rendern(
            FM\MailConfig::partnerName($pdo), (string)$erg['site']['name'], $erg['dash'], $kacheln, $daten,
            isset($erg['zeile']['theme']) ? (string)$erg['zeile']['theme'] : null
        );
        exit;
    }

    if ($erg['zeile']['art'] === 'schema') {

        $elemente = FM\Schema::elemente($pdo, (string)$erg['schema']['id']);
        $daten    = FM\SchemaDaten::alle(
            $pdo, $erg['schema'], $elemente, $now, FM\Lizenz::stufeDesPartners($pdo), $cfg
        );
        share_schema_seite_rendern(
            FM\MailConfig::partnerName($pdo), (string)$erg['site']['name'],
            $erg['schema'], $elemente, $daten, $token,
            isset($erg['zeile']['theme']) ? (string)$erg['zeile']['theme'] : null
        );
        exit;
    }

    $daten = share_daten_lesen($pdo, $erg['zeile'], $erg['site'], $now, $cfg);
    if ($daten === null) {
        share_nicht_gefunden_rendern();
        exit;
    }
    share_seite_rendern(FM\MailConfig::partnerName($pdo), (string)$erg['site']['name'], $erg['zeile'], $daten);
    exit;
}
