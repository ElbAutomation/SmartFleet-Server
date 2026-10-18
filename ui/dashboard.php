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

foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen',
               'Lizenz', 'ChartFreigabe', 'Dashboard', 'Metrics', 'Lang') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/DashboardApi.php';
require_once __DIR__ . '/../lib/Ui/FreigabeModal.php';

function dashboard_texte(): array
{
    $keys = array(
        'quelle_fehlt', 'takt_fehler', 'layout_schmal', 'kachel_entfernen',
        'kachel_neu', 'takt', 'ungespeichert', 'aktueller_wert', 'bearbeiten', 'bearbeiten_aus',
        'art_wert', 'art_system', 'art_gauge', 'art_zustand',
        'stufe_fein', 'stufe_grob',
        'zoom_alles', 'zoom_stunden_6', 'zoom_stunden_24', 'zoom_tage_2', 'zoom_tage_7', 'zoom_tage_30',
        'fehler_grenze', 'fehler_name', 'fehler_kachel', 'fehler_zuviele', 'fehler_lizenz',
        'fehler_sitzung', 'fehler_csrf', 'fehler_antwort', 'fehler_berechtigung', 'fehler_unbekannt',
    );
    $out = array();
    foreach ($keys as $k) {
        $out[$k] = FM\Lang::t('dashboard.' . $k);
    }

    $out['keine_daten'] = FM\Lang::t('ms.chart_keine_daten');

    $out['meldung_schliessen'] = FM\Lang::t('chart.meldung_schliessen');
    return $out;
}

function dashboard_werkzeug(array $dash, bool $darfAendern, bool $freigabeAktiv): string
{
    if (!$darfAendern) {
        return '';
    }
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    $t   = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t($k)); };

    $html  = '<button type="button" class="fm-verlauf-icon-knopf" data-db="hinzufuegen" disabled '
        . 'aria-label="' . $t('dashboard.kachel_hinzufuegen') . '" '
        . 'title="' . $t('dashboard.kachel_hinzufuegen') . '">'
        . FM\Ui\Layout::iconPlus() . '</button>' . "\n";
    $html .= '<button type="button" class="fm-verlauf-icon-knopf" data-db="bearbeiten-umschalten" '
        . 'aria-pressed="false" '
        . 'aria-label="' . $t('dashboard.bearbeiten') . '" title="' . $t('dashboard.bearbeiten') . '">'
        . FM\Ui\Layout::iconStift() . '</button>' . "\n";

    $html .= '<button type="button" class="fm-verlauf-icon-knopf'
        . ($freigabeAktiv ? ' fm-verlauf-icon-knopf-freigabe-aktiv' : '') . '" '
        . 'data-freigabe-oeffnen data-art="dash" data-ziel-a="' . $esc((string)$dash['id']) . '" '
        . 'aria-label="' . $t('freigabe.knopf_titel') . '" title="' . $t('freigabe.knopf_titel') . '">'
        . FM\Ui\Layout::iconTeilen() . '</button>' . "\n";
    return $html;
}

function dashboard_raster_rendern(
    string $siteId, array $dash, array $kacheln, array $daten, bool $darfAendern,
    string $csrf, bool $freigabeAktiv, string $assetPraefix = '', bool $share = false
): void {
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    $t   = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t($k)); };

    $texteJson = json_encode(dashboard_texte(), JSON_UNESCAPED_UNICODE);

    $grenzenJson = json_encode(FM\Metrics::GERAETE_GRENZEN);

    $vorgabenJson = json_encode(FM\Dashboard::VORGABE_GROESSE);

    echo '<div class="fm-card fm-dashboard" id="fm-dashboard"'
        . ' data-site="' . $esc($siteId) . '"'
        . ' data-id="' . $esc((string)$dash['id']) . '"'

        . ' data-msno="' . ($dash['msno'] === null ? '' : (int)$dash['msno']) . '"'
        . ' data-csrf="' . $esc($csrf) . '"'
        . ' data-spalten="' . FM\Dashboard::SPALTEN . '"'
        . ' data-texte="' . $esc($texteJson === false ? '{}' : $texteJson) . '"'
        . ' data-grenzen="' . $esc($grenzenJson === false ? '{}' : $grenzenJson) . '"'
        . ' data-vorgaben="' . $esc($vorgabenJson === false ? '{}' : $vorgabenJson) . '"'
        . ($share ? ' data-share="1"' : '')
        . ' data-edit="' . ($darfAendern ? '1' : '0') . '">' . "\n";

    echo '<div class="fm-dashboard-meldung" data-db="meldung" hidden></div>' . "\n";
    echo '<p class="fm-dashboard-hinweis" data-db="schmal" hidden>' . $t('dashboard.layout_schmal') . '</p>' . "\n";

    echo '<p class="fm-dashboard-hinweis" data-db="leer"' . (count($kacheln) === 0 ? '' : ' hidden') . '>' . $t('dashboard.leer') . '</p>' . "\n";

    echo '<div class="grid-stack" data-db="grid">' . "\n";
    foreach ($kacheln as $k) {
        echo '<div class="grid-stack-item" data-kachel-id="' . $esc((string)$k['id']) . '"'
            . ' data-art="' . $esc((string)$k['art']) . '"'
            . ' data-msno="' . (int)$k['msno'] . '"'
            . ' data-ziel="' . $esc((string)$k['ziel']) . '"'
            . ' data-stufe="' . $esc((string)$k['stufe']) . '"'
            . ' data-zoom="' . $esc(isset($k['zoom']) && $k['zoom'] !== null ? (string)$k['zoom'] : '') . '"'
            . ' gs-x="' . (int)$k['x'] . '" gs-y="' . (int)$k['y'] . '"'
            . ' gs-w="' . (int)$k['w'] . '" gs-h="' . (int)$k['h'] . '">' . "\n";
        echo '<div class="grid-stack-item-content fm-dashboard-kachel"></div>' . "\n";
        echo '</div>' . "\n";
    }
    echo '</div>' . "\n";

    echo '<script type="application/json" id="fm-dashboard-daten">'
        . json_encode($daten, JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    if ($darfAendern) {

        echo '<template id="fm-dashboard-icon-weg">' . FM\Ui\Layout::iconTrash() . '</template>' . "\n";

        echo '<template id="fm-dashboard-icon-zahnrad">' . FM\Ui\Layout::iconZahnrad() . '</template>' . "\n";

        echo FM\Ui\FreigabeModal::html($csrf);

        $L = function (string $k): string { return FM\Lang::t($k); };
        $inhalt = '<form data-db="kachel-form" class="fm-form-row"><div class="fm-pop-reiter-inhalt">'
            . FM\Ui\Popup::abschnitt($L('dashboard.abschnitt_inhalt'), FM\Ui\Popup::icon('status'))
            . FM\Ui\Popup::zeile($L('dashboard.geraet'), '<select data-db="k-geraet" data-pop-pflicht></select>', array('pflicht' => true))
            . FM\Ui\Popup::zeile($L('dashboard.art'), FM\Ui\Popup::segment('fm-db-art', array(
                'wert' => array($L('dashboard.art_wert'), FM\Ui\Popup::icon('kurve')),
                'system' => array($L('dashboard.art_system'), FM\Ui\Popup::icon('balken')),
                'gauge' => array($L('dashboard.art_gauge'), FM\Ui\Popup::icon('tacho')),
                'zustand' => array($L('dashboard.art_zustand'), FM\Ui\Popup::icon('status')),
            ), 'wert', ' data-db="k-art"'), array('tag' => 'div', 'pflicht' => true))
            . FM\Ui\Popup::zeile($L('dashboard.quelle'), '<select data-db="k-quelle" data-pop-pflicht></select>',
                array('pflicht' => true, 'attr' => ' data-pop-wenn="fm-db-art!=zustand"'))
            . FM\Ui\Popup::hinweis('', ' data-db="k-aktuell" hidden')
            . '<div class="fm-pop-darstellung" data-pop-wenn="fm-db-art=wert,system">'
            . FM\Ui\Popup::abschnitt($L('dashboard.abschnitt_darstellung'), FM\Ui\Popup::icon('auge'))
            . FM\Ui\Popup::zeile($L('dashboard.stufe'), '<select data-db="k-stufe"></select>')
            . FM\Ui\Popup::zeile($L('dashboard.zoom'), '<select data-db="k-zoom"></select>')
            . '</div>'
            . '</div></form>' . "\n";
        echo FM\Ui\Popup::karte('fm-dashboard-kachel-modal', $L('dashboard.kachel_hinzufuegen_titel'), $inhalt,
            FM\Ui\Popup::fuss('<button type="button" class="fm-btn" data-pop-absenden data-db="kachel-speichern">'
                . FM\Ui\Layout::iconPlus() . $t('dashboard.anlegen') . '</button>'),
            array('breite' => 'mittel', 'meldung' => FM\Ui\Popup::meldung(' data-db="kachel-fehler"')));

        $inhalt = '<form data-db="konfig-form" class="fm-form-row">'
            . FM\Ui\Popup::zeile($L('dashboard.abschnitt_inhalt'), FM\Ui\Popup::wertliste(array(
                array($L('dashboard.art'), '<span data-db="kf-art"></span>'),
                array($L('dashboard.quelle'), '<span data-db="konfig-name"></span>'),
            )), array('tag' => 'div', 'oben' => true))
            . FM\Ui\Popup::zeile($L('dashboard.stufe'), '<select data-db="kf-stufe"></select>')
            . FM\Ui\Popup::zeile($L('dashboard.zoom'), '<select data-db="kf-zoom"></select>')
            . '</form>' . "\n";
        echo FM\Ui\Popup::karte('fm-dashboard-konfig-modal', $L('dashboard.kachel_konfig_titel'), $inhalt,
            FM\Ui\Popup::fuss('<button type="button" class="fm-btn" data-db="konfig-speichern">' . $t('dashboard.speichern') . '</button>'),
            array('meldung' => FM\Ui\Popup::meldung(' data-db="konfig-fehler"')));
    }

    echo '</div>' . "\n";

    echo '<p class="fm-dashboard-takt" data-db="takt"></p>' . "\n";

    echo '<script src="' . $assetPraefix . 'assets/echarts-5.6.0.min.js?v=' . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n";
    echo '<script src="' . $assetPraefix . 'assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";
    echo '<script src="' . $assetPraefix . 'assets/gridstack-12.4.0.min.js?v=' . FM\Ui\Layout::assetVersion('gridstack-12.4.0.min.js') . '"></script>' . "\n";
    if ($darfAendern) {

        echo '<script src="' . $assetPraefix . 'assets/freigabe.js?v=' . FM\Ui\Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
    }
    echo '<script src="' . $assetPraefix . 'assets/dashboard.js?v=' . FM\Ui\Layout::assetVersion('dashboard.js') . '"></script>' . "\n";
}

function dashboard_seite_rendern(
    array $kontext, array $dash, array $kacheln, array $daten, array $user, bool $darfAendern,
    string $csrf, ?array $kontoFlash, bool $remoteSupportAktiv, ?array $securityCfg, bool $freigabeAktiv
): void {
    $extraHead = '<link rel="stylesheet" href="assets/gridstack-12.4.0.min.css?v='
        . FM\Ui\Layout::assetVersion('gridstack-12.4.0.min.css') . '">' . "\n";

    $mitte = $darfAendern
        ? '<p class="fm-share-warnung" data-db="ungespeichert" hidden>'
            . FM\Ui\Layout::esc(FM\Lang::t('dashboard.ungespeichert')) . '</p>' . "\n"
        : '';
    $kopf = FM\Ui\Layout::shareKopf(
        '', (string)$dash['name'], (string)$kontext['site_name'],
        dashboard_werkzeug($dash, $darfAendern, $freigabeAktiv), $mitte
    );
    echo FM\Ui\Layout::head(
        (string)$dash['name'], $kontext['msno'] === null ? 'fleet' : 'miniserver', $user,
        $extraHead, array(), false, $kontoFlash, $remoteSupportAktiv, $securityCfg, true, '', $kopf
    );

    dashboard_raster_rendern(
        (string)$kontext['site_id'], $dash, $kacheln, $daten, $darfAendern, $csrf, $freigabeAktiv
    );

    echo FM\Ui\Layout::foot();
}

function dashboard_fehlerseite_rendern(
    array $user, string $bannerKey, ?array $kontoFlash, bool $remoteSupportAktiv, ?array $securityCfg
): void {
    echo FM\Ui\Layout::head(FM\Lang::t('ms.nicht_gefunden_titel'), 'fleet', $user, '', array(
        array('label' => FM\Lang::t('nav.standorte'), 'href' => 'index.php'),
        array('label' => FM\Lang::t('ms.unbekannt')),
    ), false, $kontoFlash, $remoteSupportAktiv, $securityCfg);
    echo '<div class="fm-card"><div class="fm-banner fm-banner-danger">'
        . FM\Ui\Layout::esc(FM\Lang::t($bannerKey)) . '</div>'
        . '<p><a href="index.php">' . FM\Ui\Layout::esc(FM\Lang::t('ms.zurueck_zur_uebersicht')) . '</a></p></div>' . "\n";
    echo FM\Ui\Layout::foot();
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $kontoFlash    = FM\Ui\Layout::kontoFlashLesen($pdo);
    $remoteSupport = FM\Auth::remoteSupportAktiv($pdo);
    $securityCfg   = FM\SecurityConfig::loadEffective($pdo, $cfg);

    $siteId = isset($_GET['site']) ? (string)$_GET['site'] : '';
    $dashId = isset($_GET['id']) ? (string)$_GET['id'] : '';
    $now    = time();

    $gelesen = FM\Ui\DashboardApi::entscheiden(
        $pdo, $session, $user, $siteId, 'lesen', array('id' => $dashId), $now, null, null, null, $cfg
    );
    if (!$gelesen['ok']) {
        $lizenz = ($gelesen['code'] === 'lizenz');
        http_response_code($lizenz ? 403 : 404);
        dashboard_fehlerseite_rendern(
            $user, $lizenz ? 'dashboard.fehler_lizenz' : 'ms.ist_unbekannt',
            $kontoFlash, $remoteSupport, $securityCfg
        );
        exit;
    }
    $dash = $gelesen['data']['dashboard'];

    $werte = FM\Ui\DashboardApi::entscheiden(
        $pdo, $session, $user, $siteId, 'daten', array('id' => $dashId), $now, null, null, null, $cfg
    );

    $store  = new FM\Store($pdo);
    $site   = $store->siteById($siteId);
    $msName = '';
    if ($dash['msno'] !== null) {
        foreach ($store->miniservers($siteId) as $m) {
            if ((int)$m['msno'] === (int)$dash['msno']) {
                $msName = (string)$m['name'];
                break;
            }
        }
    }
    $kontext = array(
        'site_id'   => $siteId,
        'site_name' => empty($site) ? '' : (string)$site['name'],
        'msno'      => $dash['msno'],
        'ms_name'   => $msName,
    );

    $darfAendern = FM\Rollen::darfAmStandort($user, $siteId, 'administrator', $pdo);

    $freigabeAktiv = FM\ChartFreigabe::finden($pdo, $siteId, 0, 'dash', (string)$dash['id']) !== null;

    dashboard_seite_rendern(
        $kontext, $dash, $gelesen['data']['kacheln'],
        $werte['ok'] ? $werte['data']['kacheln'] : array(),
        $user, $darfAendern,
        FM\Ui\Layout::csrfToken(isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : ''),
        $kontoFlash, $remoteSupport, $securityCfg, $freigabeAktiv
    );
    exit;
}
