<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Rollen') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Lang.php';

function ms_alter_text(?int $sekunden): string
{
    if ($sekunden === null) {
        return FM\Lang::t('common.nie');
    }
    if ($sekunden < 0) {
        $sekunden = 0;
    }
    if ($sekunden < 90) {
        return FM\Lang::t('common.vor_sek', $sekunden);
    }
    if ($sekunden < 5400) {
        return FM\Lang::t('common.vor_min', (int)round($sekunden / 60));
    }
    if ($sekunden < 172800) {
        return FM\Lang::t('common.vor_std', (int)round($sekunden / 3600));
    }
    return FM\Lang::t('common.vor_tg', (int)round($sekunden / 86400));
}

function ms_sort_link(string $spalte, string $label, string $aktSpalte, string $aktRichtung, string $zustandFilter): string
{
    $neueRichtung = ($aktSpalte === $spalte && $aktRichtung === 'asc') ? 'desc' : 'asc';
    $qs = http_build_query(array('sort' => $spalte, 'dir' => $neueRichtung, 'zustand' => $zustandFilter));
    $pfeil = '';
    if ($aktSpalte === $spalte) {
        $pfeil = ($aktRichtung === 'asc') ? ' &#9650;' : ' &#9660;';
    }
    return '<a href="miniserver.php?' . FM\Ui\Layout::esc($qs) . '">' . FM\Ui\Layout::esc($label) . $pfeil . '</a>';
}

function ms_badge_klasse(string $zustand): string
{
    switch ($zustand) {
        case 'ok':
            return 'fm-badge-ok';
        case 'warn':
            return 'fm-badge-warn';
        case 'error':
            return 'fm-badge-error';
        default:
            return 'fm-badge-off';
    }
}

function ms_zustand_label(string $zustand): string
{
    switch ($zustand) {
        case 'ok':
            return FM\Lang::t('common.zustand_ok');
        case 'warn':
            return FM\Lang::t('common.zustand_warn');
        case 'error':
            return FM\Lang::t('common.zustand_error');
        default:
            return FM\Lang::t('common.zustand_info');
    }
}

function ms_tile_icon(string $zustand): string
{
    switch ($zustand) {
        case 'ok':
            return '&#10003;';
        case 'warn':
            return '!';
        case 'error':
            return '&#10005;';
        default:
            return 'i';
    }
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $now  = time();
    $rows = FM\Ui\Miniservers::rows($pdo, $now);

    $kartenPunkte = array();
    foreach ($rows as $r) {
        if ($r['lat'] === null || $r['lon'] === null) {
            continue;
        }
        $tooltip = '<strong>' . FM\Ui\Layout::esc($r['name']) . '</strong><br>'
            . FM\Lang::t('fleet.spalte_standort') . ': ' . FM\Ui\Layout::esc($r['site_name']) . '<br>'
            . FM\Lang::t('common.label_zustand') . ': ' . FM\Ui\Layout::esc(ms_zustand_label($r['zustand'])) . '<br>'
            . FM\Lang::t('ms.spalte_seriennummer') . ': ' . FM\Ui\Layout::esc($r['serial']) . '<br>'
            . FM\Lang::t('ms.spalte_projekt') . ': ' . FM\Ui\Layout::esc($r['project']) . '<br>'
            . FM\Lang::t('common.zuletzt_gesehen') . ': ' . FM\Ui\Layout::esc(ms_alter_text($r['alter_s']));

        $kartenPunkte[] = array(
            'lat'     => $r['lat'],
            'lon'     => $r['lon'],
            'zustand' => $r['zustand'],

            'href'    => 'site.php?' . http_build_query(array('id' => $r['site_id'])),
            'tooltip' => $tooltip,
        );
    }

    $zustandFilter = isset($_GET['zustand']) ? (string)$_GET['zustand'] : '';

    $sortSpalte    = isset($_GET['sort']) ? (string)$_GET['sort'] : 'site_name';
    $sortRichtung  = isset($_GET['dir']) ? ((string)$_GET['dir'] === 'desc' ? 'desc' : 'asc') : 'desc';

    $zaehlung = array('ok' => 0, 'warn' => 0, 'error' => 0, 'info' => 0);
    foreach ($rows as $r) {
        $zaehlung[$r['zustand']]++;
    }

    $rows = FM\Ui\Miniservers::filtern($rows, $zustandFilter);
    $rows = FM\Ui\Miniservers::sortieren($rows, $sortSpalte, $sortRichtung);

    $extraHead = '<link rel="stylesheet" href="assets/leaflet-1.9.4.css">' . "\n";
    echo FM\Ui\Layout::head(
        FM\Lang::t('nav.miniserver'), 'miniserver', $user, $extraHead, array(), true, FM\Ui\Layout::kontoFlashLesen($pdo),
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg)
    );

    echo '<div class="fm-card" data-static-block="karte">' . "\n";
    echo '<div id="fm-karte" class="fm-map"></div>' . "\n";

    echo '<script type="application/json" id="fm-karte-daten">'
        . json_encode($kartenPunkte, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . '</script>' . "\n";
    echo '</div>' . "\n";

    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc(FM\Lang::t('ms.uebersicht_titel')) . '</div>' . "\n";

    echo '<div class="fm-tile-grid">' . "\n";
    foreach (array('error' => 'common.zustand_error', 'warn' => 'common.zustand_warn', 'info' => 'common.zustand_info', 'ok' => 'common.zustand_ok') as $z => $schluessel) {
        echo '<div class="fm-tile fm-tile-' . $z . '">'
            . '<div class="fm-tile-head"><div class="fm-tile-label">' . FM\Ui\Layout::esc(FM\Lang::t($schluessel)) . '</div>'
            . '<span class="fm-tile-icon" aria-hidden="true">' . ms_tile_icon($z) . '</span></div>'
            . '<div class="fm-tile-value fm-num">' . (int)$zaehlung[$z] . '</div></div>' . "\n";
    }
    echo '</div>' . "\n";

    echo '<form method="get" action="miniserver.php" class="fm-form-row">' . "\n";
    echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('common.label_zustand')) . '</span>' . "\n";
    echo '<span class="fm-form-control"><select name="zustand" onchange="this.form.submit()">' . "\n";
    echo '<option value=""' . ($zustandFilter === '' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('common.alle')) . '</option>' . "\n";
    foreach (FM\Ui\Miniservers::ZUSTAND_LISTE as $z) {
        $sel = ($zustandFilter === $z) ? ' selected' : '';
        echo '<option value="' . FM\Ui\Layout::esc($z) . '"' . $sel . '>'
            . FM\Ui\Layout::esc(ms_zustand_label($z)) . '</option>' . "\n";
    }
    echo '</select></span></label>' . "\n";
    echo '<input type="hidden" name="sort" value="' . FM\Ui\Layout::esc($sortSpalte) . '">' . "\n";
    echo '<input type="hidden" name="dir" value="' . FM\Ui\Layout::esc($sortRichtung) . '">' . "\n";
    echo '</form>' . "\n";

    echo '<table class="fm-table">' . "\n<thead><tr>\n";
    echo '<th>' . ms_sort_link('zustand', FM\Lang::t('common.label_zustand'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . ms_sort_link('site_name', FM\Lang::t('fleet.spalte_standort'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . ms_sort_link('name', FM\Lang::t('ms.spalte_miniserver'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . ms_sort_link('serial', FM\Lang::t('ms.spalte_seriennummer'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . ms_sort_link('project', FM\Lang::t('ms.spalte_projekt'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . ms_sort_link('last_seen', FM\Lang::t('common.zuletzt_gesehen'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '</tr></thead>' . "\n<tbody>\n";

    if (empty($rows)) {
        $schluessel = ($zustandFilter !== '') ? 'ms.keine_miniserver_gefiltert' : 'ms.keine_miniserver';
        echo '<tr><td colspan="6">' . FM\Ui\Layout::esc(FM\Lang::t($schluessel)) . '</td></tr>' . "\n";
    }

    foreach ($rows as $r) {
        echo '<tr>' . "\n";
        echo '<td><span class="fm-badge ' . ms_badge_klasse($r['zustand']) . '">'
            . FM\Ui\Layout::esc(ms_zustand_label($r['zustand'])) . '</span></td>' . "\n";

        echo '<td><a href="site.php?' . FM\Ui\Layout::esc(http_build_query(array('id' => $r['site_id']))) . '">'
            . FM\Ui\Layout::esc($r['site_name']) . '</a></td>' . "\n";
        echo '<td>' . FM\Ui\Layout::esc($r['name']) . '</td>' . "\n";
        echo '<td>' . FM\Ui\Layout::esc($r['serial']) . '</td>' . "\n";
        echo '<td>' . FM\Ui\Layout::esc($r['project']) . '</td>' . "\n";
        echo '<td>' . FM\Ui\Layout::esc(ms_alter_text($r['alter_s'])) . '</td>' . "\n";
        echo '</tr>' . "\n";
    }

    echo '</tbody></table>' . "\n";
    echo '</div>' . "\n";

    echo '<script src="assets/leaflet-1.9.4.js"></script>' . "\n";
    echo '<script src="assets/fm-karte.js?v=' . FM\Ui\Layout::assetVersion('fm-karte.js') . '"></script>' . "\n";

    echo FM\Ui\Layout::foot();
    exit;
}
