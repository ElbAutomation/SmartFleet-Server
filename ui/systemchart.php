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

foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen', 'Metrics', 'ChartFreigabe', 'Nummern') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';
require_once __DIR__ . '/../lib/Ui/FreigabeModal.php';
require_once __DIR__ . '/../lib/Systemmetriken.php';
require_once __DIR__ . '/../lib/Lang.php';

function ms_verlauf_metriken(): array
{
    return FM\Systemmetriken::miniserver();
}

function lb_verlauf_metriken(): array
{
    return FM\Systemmetriken::loxberry();
}

function ms_verlauf_reihen_lesen(PDO $pdo, string $siteId, int $msno, array $reihenDef, int $step, int $von, int $bis, string $scope = 'ms'): array
{
    return FM\Systemmetriken::reihenLesen($pdo, $siteId, $msno, $reihenDef, $step, $von, $bis, $scope);
}

function ms_verlauf_seite_rendern(
    array $kontext, array $daten, array $user, ?array $kontoFlash, bool $remoteSupportAktiv, ?array $securityCfg,

    string $elementBanner = '',
    bool $freigabeAktiv = false, string $csrf = '', bool $darfFreigeben = false
): void {
    $siteUrl = 'site.php?' . http_build_query(array('id' => $kontext['site_id']));
    $msUrl   = 'miniserver.php?' . http_build_query(array('site' => $kontext['site_id'], 'msno' => $kontext['msno']));
    $titel   = FM\Lang::t($daten['label']) . ' - ' . $kontext['ms_name'];

    $extraHead = '<script src="assets/echarts-5.6.0.min.js?v=' . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n"
        . '<script src="assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";

    echo FM\Ui\Layout::head($titel, 'miniserver', $user, $extraHead, array(
        array('label' => FM\Lang::t('nav.standorte'), 'href' => 'index.php'),
        array('label' => $kontext['site_name'], 'href' => $siteUrl),
        array('label' => $kontext['ms_name'], 'href' => $msUrl),
        array('label' => FM\Lang::t($daten['label'])),
    ), false, $kontoFlash, $remoteSupportAktiv, $securityCfg, false, $elementBanner);

    echo '<div class="fm-card fm-verlauf-vollbild">' . "\n";
    echo '<div class="fm-verlauf-vollbild-kopf">' . "\n";
    echo '<div>' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc(FM\Lang::t($daten['label'])) . '</div>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc($kontext['site_name'] . ' · ' . $kontext['ms_name']) . '</p>' . "\n";
    echo '</div>' . "\n";
    echo '<div class="fm-verlauf-werkzeugleiste">' . "\n";
    echo '<div class="fm-verlauf-bereich" role="group" aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zeitraum')) . '">' . "\n";
    echo '<button type="button" class="fm-verlauf-bereich-knopf fm-aktiv" data-stufe="fein">' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_24h')) . '</button>' . "\n";
    echo '<button type="button" class="fm-verlauf-bereich-knopf" data-stufe="grob">' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_8t')) . '</button>' . "\n";
    echo '</div>' . "\n";

    echo '<div class="fm-verlauf-werkzeug">' . "\n";
    echo '<button type="button" class="fm-verlauf-icon-knopf" data-verlauf-download '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_download')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_download')) . '">' . FM\Ui\Layout::iconDownload() . '</button>' . "\n";
    echo '<button type="button" class="fm-verlauf-icon-knopf" data-verlauf-bild '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_bild')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_bild')) . '">' . FM\Ui\Layout::iconKamera() . '</button>' . "\n";
    echo '<button type="button" class="fm-verlauf-icon-knopf" data-verlauf-zoom-bereich '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zoom_bereich')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zoom_bereich')) . '">' . FM\Ui\Layout::iconBereichZoom() . '</button>' . "\n";

    if ($darfFreigeben) {
        echo '<button type="button" class="fm-verlauf-icon-knopf' . ($freigabeAktiv ? ' fm-verlauf-icon-knopf-freigabe-aktiv' : '') . '" '
            . 'data-freigabe-oeffnen data-art="system" data-ziel-a="' . FM\Ui\Layout::esc($daten['metrik_key']) . '" '
            . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('freigabe.knopf_titel')) . '" '
            . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('freigabe.knopf_titel')) . '">' . FM\Ui\Layout::iconTeilen() . '</button>' . "\n";
    }

    echo '<button type="button" class="fm-verlauf-icon-knopf fm-aktiv" data-verlauf-auto-refresh aria-pressed="true" '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_auto_refresh')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_auto_refresh')) . '">' . FM\Ui\Layout::iconAktualisieren() . '</button>' . "\n";
    echo '</div>' . "\n";
    echo '</div>' . "\n";

    $hatDaten = false;
    foreach (array_merge($daten['fein'], $daten['grob']) as $reihe) {
        if (!empty($reihe['daten'])) {
            $hatDaten = true;
            break;
        }
    }
    if ($hatDaten) {
        echo '<div class="fm-verlauf-vollbild-chart" id="fm-verlauf-vollbild"></div>' . "\n";
        echo '<p class="fm-verlauf-vollbild-hinweis">' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_hinweis')) . '</p>' . "\n";
    } else {
        echo '<div class="fm-banner fm-banner-info">' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</div>' . "\n";
    }
    echo '</div>' . "\n";

    if ($darfFreigeben) {
        echo FM\Ui\FreigabeModal::html($csrf);
        echo '<script src="assets/freigabe.js?v=' . FM\Ui\Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
        echo '<script>' . "\n"
            . '(function () {' . "\n"
            . '  var freigabeKnopf = document.querySelector("[data-freigabe-oeffnen]");' . "\n"
            . '  if (freigabeKnopf && window.FMFreigabe) {' . "\n"
            . '    freigabeKnopf.addEventListener("click", function () {' . "\n"
            . '      window.FMFreigabe.oeffnen({' . "\n"
            . '        site: ' . json_encode($kontext['site_id']) . ', msno: ' . (int)$kontext['msno'] . ',' . "\n"
            . '        art: freigabeKnopf.dataset.art, zielA: freigabeKnopf.dataset.zielA, zielB: freigabeKnopf.dataset.zielB,' . "\n"
            . '        knopf: freigabeKnopf' . "\n"
            . '      });' . "\n"
            . '    });' . "\n"
            . '  }' . "\n"
            . '})();' . "\n"
            . '</script>' . "\n";
    }

    if ($hatDaten) {

        echo '<script type="application/json" id="fm-verlauf-vollbild-daten">'
            . json_encode(array(
                'einheit'     => $daten['einheit'],
                'fein'        => $daten['fein'],
                'grob'        => $daten['grob'],
                'spanne_fein' => (isset($daten['spanne'][300]) ? $daten['spanne'][300] : FM\Metrics::RETENTION[300]) * 1000,
                'spanne_grob' => (isset($daten['spanne'][3600]) ? $daten['spanne'][3600] : FM\Metrics::RETENTION[3600]) * 1000,
            ), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
        echo '<script>' . "\n"
            . '(function () {' . "\n"
            . '  var el = document.getElementById("fm-verlauf-vollbild-daten");' . "\n"
            . '  if (!el) { return; }' . "\n"
            . '  var d = JSON.parse(el.textContent);' . "\n"
            . '  var aktuelleStufe = "fein";' . "\n"
            . '  var spanne = { fein: d.spanne_fein, grob: d.spanne_grob };' . "\n"
            . '  function zeichnen() {' . "\n"
            . '    window.FMCharts.verlaufGross("fm-verlauf-vollbild", d[aktuelleStufe], d.einheit, spanne[aktuelleStufe]);' . "\n"
            . '  }' . "\n"
            . '  zeichnen();' . "\n"
            . '  document.querySelectorAll(".fm-verlauf-bereich .fm-verlauf-bereich-knopf").forEach(function (btn) {' . "\n"
            . '    btn.addEventListener("click", function () {' . "\n"
            . '      document.querySelectorAll(".fm-verlauf-bereich .fm-verlauf-bereich-knopf").forEach(function (b) { b.classList.remove("fm-aktiv"); });' . "\n"
            . '      btn.classList.add("fm-aktiv");' . "\n"
            . '      aktuelleStufe = btn.dataset.stufe;' . "\n"
            . '      zeichnen();' . "\n"
            . '    });' . "\n"
            . '  });' . "\n"
            . '  var downloadKnopf = document.querySelector("[data-verlauf-download]");' . "\n"
            . '  if (downloadKnopf) {' . "\n"
            . '    downloadKnopf.addEventListener("click", function () {' . "\n"
            . '      var sichtbar = window.FMCharts.serienImSichtbarenBereich("fm-verlauf-vollbild", d[aktuelleStufe]);' . "\n"
            . '      var basis = ' . json_encode(FM\Lang::t($daten['label'])) . '.replace(/[^\p{L}\p{N}]+/gu, "_");' . "\n"
            . '      window.FMCharts.csvExport(basis + "_" + aktuelleStufe + ".csv", sichtbar);' . "\n"
            . '    });' . "\n"
            . '  }' . "\n"
            . '  var bildKnopf = document.querySelector("[data-verlauf-bild]");' . "\n"
            . '  if (bildKnopf) {' . "\n"
            . '    bildKnopf.addEventListener("click", function () {' . "\n"
            . '      var basis = ' . json_encode(FM\Lang::t($daten['label'])) . '.replace(/[^\p{L}\p{N}]+/gu, "_");' . "\n"
            . '      window.FMCharts.bildExport("fm-verlauf-vollbild", basis + "_" + aktuelleStufe + ".png");' . "\n"
            . '    });' . "\n"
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
    }

    echo FM\Ui\Layout::foot();
}

function systemchart_geraet(PDO $pdo, string $siteId, int $msno): ?array
{
    if ($msno < 0 || !FM\Nummern::istGeraet($pdo, $siteId, $msno)) {
        return null;
    }
    $geraet = FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
    $site = (new FM\Store($pdo))->siteById($siteId, $geraet);
    return empty($site) ? null : $site;
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $siteId = isset($_GET['site']) ? (string)$_GET['site'] : '';
    $msno   = isset($_GET['msno']) && is_numeric($_GET['msno']) ? (int)$_GET['msno'] : -1;

    $geraetSite = $siteId !== '' ? systemchart_geraet($pdo, $siteId, $msno) : null;
    $istLoxberry = $geraetSite !== null;
    $metrikKey = isset($_GET['metrik']) ? (string)$_GET['metrik'] : '';
    $metriken  = $istLoxberry ? lb_verlauf_metriken() : ms_verlauf_metriken();
    if (!isset($metriken[$metrikKey])) {
        $metrikKey = 'cpu';
    }
    $metrik = $metriken[$metrikKey];
    $scope = $istLoxberry ? 'lb' : 'ms';

    $store = new FM\Store($pdo);
    $site  = $istLoxberry ? $geraetSite : ($siteId !== '' ? $store->siteById($siteId) : null);
    $msDaten = null;
    if (!empty($site) && $istLoxberry) {

        $msDaten = array('name' => FM\Ui\Miniservers::loxberryName($site));
    } elseif (!empty($site) && $msno >= 0) {
        foreach ($store->miniservers($siteId) as $m) {
            if ((int)$m['msno'] === $msno) {
                $msDaten = $m;
                break;
            }
        }
    }

    if (!empty($site) && $istLoxberry && isset($site['agent_typ']) && $site['agent_typ'] === 'esp32') {
        $metriken = FM\Systemmetriken::esp32();

        $metrikKey = isset($_GET['metrik']) ? (string)$_GET['metrik'] : '';
        if (!isset($metriken[$metrikKey])) {
            $metrikKey = 'speicher';
        }
        $metrik = $metriken[$metrikKey];
    }

    if (empty($site) || $msDaten === null || !FM\Rollen::darfAmStandort($user, $siteId, 'betrachter', $pdo)) {
        http_response_code(404);
        echo FM\Ui\Layout::head(FM\Lang::t('ms.nicht_gefunden_titel'), 'miniserver', $user, '', array(
            array('label' => FM\Lang::t('nav.miniserver'), 'href' => 'miniserver.php'),
            array('label' => FM\Lang::t('ms.unbekannt')),
        ), false, FM\Ui\Layout::kontoFlashLesen($pdo), FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg));
        echo '<div class="fm-card"><div class="fm-banner fm-banner-danger">' . FM\Ui\Layout::esc(FM\Lang::t('ms.ist_unbekannt')) . '</div>'
            . '<p><a href="miniserver.php">' . FM\Ui\Layout::esc(FM\Lang::t('ms.zurueck_zur_uebersicht')) . '</a></p></div>' . "\n";
        echo FM\Ui\Layout::foot();
        exit;
    }

    $now = time();

    $spanne = FM\Metrics::retentionFor($store->config($siteId), $cfg);
    $kontext = array(
        'site_id' => $siteId, 'site_name' => (string)$site['name'],
        'msno' => $msno, 'ms_name' => (string)$msDaten['name'],
    );
    $daten = array(
        'metrik_key' => $metrikKey, 'label' => $metrik['label'], 'einheit' => $metrik['einheit'],
        'fein' => ms_verlauf_reihen_lesen($pdo, $siteId, $msno, $metrik['reihen'], 300, $now - $spanne[300], $now, $scope),
        'grob' => ms_verlauf_reihen_lesen($pdo, $siteId, $msno, $metrik['reihen'], 3600, $now - $spanne[3600], $now, $scope),
        'spanne' => $spanne,
    );

    $csrf = FM\Ui\Layout::csrfToken(isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '');
    $freigabeAktiv = FM\ChartFreigabe::finden(
        $pdo, $siteId, $msno, 'system', FM\ChartFreigabe::ziel('system', $metrikKey)
    ) !== null;

    $darfFreigeben = FM\Rollen::darfAmStandort($user, $siteId, 'administrator', $pdo);

    ms_verlauf_seite_rendern(
        $kontext, $daten, $user, FM\Ui\Layout::kontoFlashLesen($pdo),
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg),
        FM\Ui\ElementBanner::html($pdo, $cfg, $user, $csrf),
        $freigabeAktiv, $csrf, $darfFreigeben
    );
    exit;
}
