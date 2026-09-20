<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen', 'Metrics') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Lang.php';

function ms_verlauf_metriken(): array
{
    return array(
        'cpu' => array(
            'label' => 'ms.verlauf_cpu_label', 'einheit' => '%',
            'reihen' => array(
                array('mkey' => 'sys_cpu', 'name' => 'ms.verlauf_cpu_label', 'rolle' => 'primaer'),
            ),
        ),
        'temp' => array(
            'label' => 'ms.verlauf_temp_label', 'einheit' => '°C',
            'reihen' => array(
                array('mkey' => 'sys_temperature', 'name' => 'ms.verlauf_temp_cpu', 'rolle' => 'primaer'),
                array('mkey' => 'sys_temperature_stm32', 'name' => 'ms.verlauf_temp_stm32', 'rolle' => 'sekundaer'),
            ),
        ),
        'heap' => array(
            'label' => 'ms.verlauf_heap_label', 'einheit' => 'MB',
            'reihen' => array(
                array('mkey' => 'sys_heap_used', 'name' => 'ms.verlauf_heap_label', 'rolle' => 'primaer', 'umrechnen' => true),
            ),
        ),
    );
}

function lb_verlauf_metriken(): array
{
    return array(
        'cpu' => array(
            'label' => 'ms.verlauf_cpu_label', 'einheit' => '%',
            'reihen' => array(
                array('mkey' => 'lb_cpu_usage', 'name' => 'ms.verlauf_cpu_label', 'rolle' => 'primaer'),
            ),
        ),
        'temp' => array(

            'label' => 'ms.chart_temp_label', 'einheit' => '°C',
            'reihen' => array(
                array('mkey' => 'lb_temp_cpu', 'name' => 'ms.chart_temp_label', 'rolle' => 'primaer'),
            ),
        ),
        'ram' => array(
            'label' => 'ms.verlauf_ram_label', 'einheit' => '%',
            'reihen' => array(
                array('mkey' => 'lb_ram_used_percent', 'name' => 'ms.verlauf_ram_label', 'rolle' => 'primaer'),
            ),
        ),
    );
}

function ms_verlauf_reihen_lesen(PDO $pdo, string $siteId, int $msno, array $reihenDef, int $step, int $von, int $bis, string $scope = 'ms'): array
{
    $out = array();
    foreach ($reihenDef as $r) {
        $rows = FM\Metrics::historie($pdo, $siteId, $msno, $r['mkey'], $step, $von, $bis, $scope);
        $umrechnen = !empty($r['umrechnen']);
        $daten = array_map(function (array $row) use ($umrechnen) {
            $wert = $umrechnen ? $row['wert'] / 1024 : $row['wert'];
            return array($row['bucket'] * 1000, round($wert, 2));
        }, $rows);
        $out[] = array('name' => FM\Lang::t($r['name']), 'rolle' => $r['rolle'], 'daten' => $daten);
    }
    return $out;
}

function ms_verlauf_seite_rendern(
    array $kontext, array $daten, array $user, ?array $kontoFlash, bool $remoteSupportAktiv, ?array $securityCfg
): void {
    $siteUrl = 'site.php?' . http_build_query(array('id' => $kontext['site_id']));
    $msUrl   = 'miniserver.php?' . http_build_query(array('site' => $kontext['site_id'], 'msno' => $kontext['msno']));
    $titel   = FM\Lang::t($daten['label']) . ' - ' . $kontext['ms_name'];

    $extraHead = '<script src="assets/echarts-5.6.0.min.js"></script>' . "\n"
        . '<script src="assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";

    echo FM\Ui\Layout::head($titel, 'miniserver', $user, $extraHead, array(
        array('label' => FM\Lang::t('nav.standorte'), 'href' => 'index.php'),
        array('label' => $kontext['site_name'], 'href' => $siteUrl),
        array('label' => $kontext['ms_name'], 'href' => $msUrl),
        array('label' => FM\Lang::t($daten['label'])),
    ), false, $kontoFlash, $remoteSupportAktiv, $securityCfg);

    echo '<div class="fm-card fm-verlauf-vollbild">' . "\n";
    echo '<div class="fm-verlauf-vollbild-kopf">' . "\n";
    echo '<div>' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc(FM\Lang::t($daten['label'])) . '</div>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc($kontext['site_name'] . ' · ' . $kontext['ms_name']) . '</p>' . "\n";
    echo '</div>' . "\n";
    echo '<div class="fm-verlauf-bereich" role="group" aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zeitraum')) . '">' . "\n";
    echo '<button type="button" class="fm-verlauf-bereich-knopf fm-aktiv" data-stufe="fein">' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_24h')) . '</button>' . "\n";
    echo '<button type="button" class="fm-verlauf-bereich-knopf" data-stufe="grob">' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_8t')) . '</button>' . "\n";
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

    if ($hatDaten) {

        echo '<script type="application/json" id="fm-verlauf-vollbild-daten">'
            . json_encode(array(
                'einheit'     => $daten['einheit'],
                'fein'        => $daten['fein'],
                'grob'        => $daten['grob'],
                'spanne_fein' => FM\Metrics::RETENTION[300] * 1000,
                'spanne_grob' => FM\Metrics::RETENTION[3600] * 1000,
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
            . '  document.querySelectorAll(".fm-verlauf-bereich-knopf").forEach(function (btn) {' . "\n"
            . '    btn.addEventListener("click", function () {' . "\n"
            . '      document.querySelectorAll(".fm-verlauf-bereich-knopf").forEach(function (b) { b.classList.remove("fm-aktiv"); });' . "\n"
            . '      btn.classList.add("fm-aktiv");' . "\n"
            . '      aktuelleStufe = btn.dataset.stufe;' . "\n"
            . '      zeichnen();' . "\n"
            . '    });' . "\n"
            . '  });' . "\n"
            . '})();' . "\n"
            . '</script>' . "\n";
    }

    echo FM\Ui\Layout::foot();
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $siteId = isset($_GET['site']) ? (string)$_GET['site'] : '';
    $msno   = isset($_GET['msno']) && is_numeric($_GET['msno']) ? (int)$_GET['msno'] : -1;

    $istLoxberry = ($msno === 0);
    $metrikKey = isset($_GET['metrik']) ? (string)$_GET['metrik'] : '';
    $metriken  = $istLoxberry ? lb_verlauf_metriken() : ms_verlauf_metriken();
    if (!isset($metriken[$metrikKey])) {
        $metrikKey = 'cpu';
    }
    $metrik = $metriken[$metrikKey];
    $scope = $istLoxberry ? 'lb' : 'ms';

    $store = new FM\Store($pdo);
    $site  = $siteId !== '' ? $store->siteById($siteId) : null;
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
    $kontext = array(
        'site_id' => $siteId, 'site_name' => (string)$site['name'],
        'msno' => $msno, 'ms_name' => (string)$msDaten['name'],
    );
    $daten = array(
        'metrik_key' => $metrikKey, 'label' => $metrik['label'], 'einheit' => $metrik['einheit'],
        'fein' => ms_verlauf_reihen_lesen($pdo, $siteId, $msno, $metrik['reihen'], 300, $now - FM\Metrics::RETENTION[300], $now, $scope),
        'grob' => ms_verlauf_reihen_lesen($pdo, $siteId, $msno, $metrik['reihen'], 3600, $now - FM\Metrics::RETENTION[3600], $now, $scope),
    );

    ms_verlauf_seite_rendern(
        $kontext, $daten, $user, FM\Ui\Layout::kontoFlashLesen($pdo),
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg)
    );
    exit;
}
