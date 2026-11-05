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

foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen', 'Events', 'Metrics', 'BackupStore', 'B64', 'Ed', 'Lizenz', 'Audit', 'Vault', 'Chart', 'ChartKatalog', 'ChartFreigabe', 'Dashboard', 'Schema', 'Systemmetriken', 'Nummern', 'ProjektAblage') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Firmware.php';
require_once __DIR__ . '/../lib/Ui/Popup.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Ui/Fleet.php';
require_once __DIR__ . '/../lib/Ui/Site.php';
require_once __DIR__ . '/../lib/Ui/Meldungen.php';
require_once __DIR__ . '/../lib/Ui/Backups.php';
require_once __DIR__ . '/../lib/Ui/Auftraege.php';
require_once __DIR__ . '/../lib/Ui/Projekt.php';
require_once __DIR__ . '/../lib/Ui/ChartsAuswahl.php';
require_once __DIR__ . '/../lib/Ui/Dokumentation.php';
require_once __DIR__ . '/../lib/Ui/VaultApi.php';
require_once __DIR__ . '/../lib/Ui/VaultPanel.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';
require_once __DIR__ . '/../lib/Ui/Geraetebox.php';
require_once __DIR__ . '/../lib/Ui/MsTabs.php';
require_once __DIR__ . '/../lib/Fernwartung.php';
require_once __DIR__ . '/../lib/Ui/FernwartungPopup.php';
require_once __DIR__ . '/../lib/Ui/GeraeteUpdateUi.php';
require_once __DIR__ . '/../lib/Ui/Gateways.php';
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

function ms_deep_link_mac(string $serial): string
{
    $hex = strtoupper((string)preg_replace('/[^0-9A-Fa-f]/', '', $serial));
    return (strlen($hex) === 12) ? $hex : '';
}

function ms_extern_icon_svg(): string
{
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path>'
        . '<polyline points="15 3 21 3 21 9"></polyline>'
        . '<line x1="10" y1="14" x2="21" y2="3"></line></svg>';
}

function ms_liste_zeile_html(array $r): string
{

    $h = '<tr data-row-href="' . FM\Ui\Layout::esc(FM\Ui\Miniservers::geraetUrl($r['site_id'], $r['msno'])) . '">' . "\n";
    $h .= '<td><span class="fm-badge ' . ms_badge_klasse($r['zustand']) . '">'
        . FM\Ui\Layout::esc(ms_zustand_label($r['zustand'])) . '</span></td>' . "\n";

    $h .= '<td><a href="' . FM\Ui\Layout::esc(FM\Ui\Miniservers::geraetUrl($r['site_id'], $r['msno'])) . '">'
        . FM\Ui\Layout::esc($r['name']) . '</a></td>' . "\n";

    $h .= '<td class="fm-col-msno fm-num">' . (int)$r['msno'] . '</td>' . "\n";

    $h .= '<td><a href="site.php?' . FM\Ui\Layout::esc(http_build_query(array('id' => $r['site_id']))) . '">'
        . FM\Ui\Layout::esc($r['site_name']) . '</a></td>' . "\n";
    $h .= '<td class="fm-col-serial">' . FM\Ui\Layout::esc($r['serial']) . '</td>' . "\n";
    $h .= '<td class="fm-col-firmware">' . FM\Ui\Firmware::html((string)$r['firmware']) . '</td>' . "\n";
    $h .= '<td class="fm-col-projekt">' . FM\Ui\Layout::esc($r['project']) . '</td>' . "\n";
    $h .= '<td>' . FM\Ui\Layout::esc(ms_alter_text($r['alter_s'])) . '</td>' . "\n";
    $h .= '</tr>' . "\n";
    return $h;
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
    return FM\Ui\Geraetebox::badgeKlasse($zustand);
}

function ms_zustand_label(string $zustand): string
{
    return FM\Ui\Geraetebox::zustandLabel($zustand);
}

function ms_tile_icon(string $zustand): string
{
    return FM\Ui\Geraetebox::tileIcon($zustand);
}

function ms_geraet_finden(PDO $pdo, string $siteId, int $msno, int $now): ?array
{
    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return null;
    }

    if (FM\Nummern::istGeraet($pdo, $siteId, $msno)) {

        $geraetId = FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
        $mehrere = count($store->geraete($siteId)) > 1;
        $site = $store->siteById($siteId, $geraetId);
        $geraetZeile = $geraetId !== null ? $store->deviceById($geraetId) : array();

        $name = FM\Ui\Miniservers::loxberryName($site);

        $lastSeen = ($mehrere && isset($geraetZeile['last_seen']))
            ? ($geraetZeile['last_seen'] !== null ? (int)$geraetZeile['last_seen'] : null)
            : (($site['last_seen'] !== null) ? (int)$site['last_seen'] : null);
        return array(
            'site_id'      => $siteId,
            'site_name'    => (string)$site['name'],
            'msno'         => $msno,
            'geraet_id'    => $geraetId !== null ? $geraetId : $siteId,
            'mehrere_gateways' => $mehrere,
            'name'         => (string)$name,
            'ist_loxberry' => true,
            'last_seen'    => $lastSeen,
            'alter_s'      => ($lastSeen !== null) ? ($now - $lastSeen) : null,

            'loxberry_version' => isset($site['loxberry_version']) ? (string)$site['loxberry_version'] : '',
            'loxberry_id'       => isset($site['loxberry_id']) ? (string)$site['loxberry_id'] : '',

            'agent_typ'         => isset($site['agent_typ']) ? (string)$site['agent_typ'] : 'loxberry',

            'agent_version'     => isset($site['agent_version']) ? (string)$site['agent_version'] : '',
        );
    }

    foreach ($store->miniservers($siteId, true) as $m) {
        if ((int)$m['msno'] === $msno) {
            $lastSeen = ($m['last_seen'] !== null) ? (int)$m['last_seen'] : null;
            return array(
                'site_id'      => $siteId,
                'site_name'    => (string)$site['name'],
                'msno'         => $msno,
                'name'         => (string)$m['name'],
                'ist_loxberry' => false,
                'last_seen'    => $lastSeen,
                'alter_s'      => ($lastSeen !== null) ? ($now - $lastSeen) : null,
                'firmware'     => (string)$m['firmware'],
                'serial'       => (string)$m['serial'],
                'devicetree'    => isset($m['devicetree']) ? $m['devicetree'] : null,
                'devicetree_at' => isset($m['devicetree_at']) ? (int)$m['devicetree_at'] : null,
            );
        }
    }
    return null;
}

function ms_status_gruende_text(string $zustand, ?int $alterS, bool $reachable, int $fehlerN, int $warnN,
    bool $agent = false): string
{
    return FM\Ui\Geraetebox::gruendeText($zustand, $alterS, $reachable, $fehlerN, $warnN, $agent);
}

function ms_werte_aus_live(array $v): array
{
    return FM\Metrics::miniserverWerte($v);
}

function ms_uebersicht_daten(PDO $pdo, array $geraet, int $now): array
{
    $siteId = $geraet['site_id'];
    $msno   = $geraet['msno'];

    if ($geraet['ist_loxberry']) {
        $reachable = true;
        $zustand = FM\Ui\Miniservers::zustandAgent($geraet['last_seen'], $geraet['alter_s']);

        $schwereJeMsno = FM\Events::schwereJeMsno($pdo, $siteId);
        if (isset($schwereJeMsno[$msno])) {
            $zustand = FM\Ui\Miniservers::schlechterer($zustand, $schwereJeMsno[$msno]);
        }
        $anzahlJeMsno = FM\Events::anzahlJeMsno($pdo, $siteId);
        $anzahl = isset($anzahlJeMsno[$msno]) ? $anzahlJeMsno[$msno] : array('error' => 0, 'warn' => 0);
        $gruende = ms_status_gruende_text($zustand, $geraet['alter_s'], $reachable, $anzahl['error'], $anzahl['warn'], true);

        $live = FM\Metrics::live($pdo, $siteId);
        $v = isset($live['lb'][$msno]) ? $live['lb'][$msno] : array();

        if (esp_ist_gateway($geraet)) {
            return array(
                'status'        => array('zustand' => $zustand, 'gruende' => $gruende),
                'werte'         => esp_werte_aus_live($v),
                'verlauf'       => esp_verlauf_daten($pdo, $siteId, $now, $msno),
                'devicetree'    => null,
                'devicetree_at' => null,
                'reachable'     => $reachable,
            );
        }

        return array(
            'status'        => array('zustand' => $zustand, 'gruende' => $gruende),
            'werte'         => FM\Metrics::loxberryWerte($v),
            'load'          => FM\Metrics::loxberryLoadWerte($v),
            'verlauf'       => lb_verlauf_daten($pdo, $siteId, $now, $msno),
            'devicetree'    => null,
            'devicetree_at' => null,
            'reachable'     => $reachable,
        );
    }

    $reachable = false;
    foreach ((new FM\Store($pdo))->miniservers($siteId) as $m) {
        if ((int)$m['msno'] === $msno) {
            $reachable = ((int)$m['reachable'] === 1);
            break;
        }
    }

    $zustand = FM\Ui\Miniservers::zustand($geraet['last_seen'], $geraet['alter_s'], $reachable);
    $schwereJeMsno = FM\Events::schwereJeMsno($pdo, $siteId);
    if (isset($schwereJeMsno[$msno])) {
        $zustand = FM\Ui\Miniservers::schlechterer($zustand, $schwereJeMsno[$msno]);
    }
    $anzahlJeMsno = FM\Events::anzahlJeMsno($pdo, $siteId);
    $anzahl = isset($anzahlJeMsno[$msno]) ? $anzahlJeMsno[$msno] : array('error' => 0, 'warn' => 0);
    $gruende = ms_status_gruende_text($zustand, $geraet['alter_s'], $reachable, $anzahl['error'], $anzahl['warn']);

    $live = FM\Metrics::live($pdo, $siteId);
    $v = isset($live['ms'][$msno]) ? $live['ms'][$msno] : array();

    $werte = ms_werte_aus_live($v);
    $werte['cpu_grenzen'] = FM\Metrics::cpuGrenzen(FM\Metrics::mstypeVon($pdo, $siteId, $msno));
    $werte['cpu_zone'] = $werte['cpu'] === null
        ? null : FM\Metrics::cpuMittel($pdo, $siteId, $msno, FM\Metrics::bucket($now, 300));

    return array(
        'status'        => array('zustand' => $zustand, 'gruende' => $gruende),
        'werte'         => $werte,
        'verlauf'       => ms_verlauf_daten($pdo, $siteId, $msno, $now),
        'devicetree'    => $geraet['devicetree'],
        'devicetree_at' => $geraet['devicetree_at'],

        'reachable'     => $reachable,
    );
}

function ms_verlauf_daten(PDO $pdo, string $siteId, int $msno, int $now): array
{
    $von = $now - FM\Metrics::RETENTION[300];
    $reihe = function (string $mkey, ?callable $umrechnen = null) use ($pdo, $siteId, $msno, $von, $now) {
        $rows = FM\Metrics::historie($pdo, $siteId, $msno, $mkey, 300, $von, $now);
        return array_map(function (array $r) use ($umrechnen) {
            $wert = $umrechnen !== null ? $umrechnen($r['wert']) : $r['wert'];
            return array($r['bucket'] * 1000, round($wert, 2));
        }, $rows);
    };
    return array(
        'cpu'        => $reihe('sys_cpu'),
        'temp_cpu'   => $reihe('sys_temperature'),
        'temp_stm32' => $reihe('sys_temperature_stm32'),
        'heap_mb'    => $reihe('sys_heap_used', function (float $v): float { return $v / 1024; }),
    );
}

function esp_ist_gateway(array $geraet): bool
{
    return !empty($geraet['ist_loxberry']) && isset($geraet['agent_typ']) && $geraet['agent_typ'] === 'esp32';
}

function esp_werte_aus_live(array $v): array
{
    return FM\Metrics::gatewayWerte($v);
}

function esp_verlauf_daten(PDO $pdo, string $siteId, int $now, int $msno = 0): array
{
    $von = $now - FM\Metrics::RETENTION[300];
    $out = array();
    foreach (FM\Systemmetriken::esp32() as $key => $m) {
        $out[$key] = FM\Systemmetriken::reihenLesen($pdo, $siteId, $msno, $m['reihen'], 300, $von, $now, 'lb');
    }
    return $out;
}

function esp_groesse_text(?float $bytes): string
{
    if ($bytes === null) {
        return '-';
    }
    if ($bytes >= 1048576) {
        return FM\Ui\Layout::dezimal($bytes / 1048576, 1) . "\u{00A0}MB";
    }
    return FM\Ui\Layout::dezimal($bytes / 1024, 0) . "\u{00A0}KB";
}

function esp_chart_box(string $domId, string $label, ?float $wert, string $zusatz): void
{
    echo '<div class="fm-chart-box">' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc($label) . '</div>' . "\n";
    if ($wert === null) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</p>' . "\n";
    } else {
        echo '<div class="fm-chart" id="' . FM\Ui\Layout::esc($domId) . '"></div>' . "\n";
        if ($zusatz !== '') {
            echo '<div class="fm-chart-zusatz">' . FM\Ui\Layout::esc($zusatz) . '</div>' . "\n";
        }
    }
    echo '</div>' . "\n";
}

function esp_netz_box(): void
{
    echo '<div class="fm-chart-box">' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc(FM\Lang::t('esp.netz_label')) . '</div>' . "\n";
    echo '<div class="fm-chart-netz">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<rect x="6" y="3" width="12" height="11" rx="1.5"/><path d="M9 14v3h6v-3"/><path d="M12 17v4"/><path d="M9 7v3M12 7v3M15 7v3"/></svg>'
        . '<span class="fm-chart-netz-titel">' . FM\Ui\Layout::esc(FM\Lang::t('esp.netz_lan')) . '</span>'
        . '<span class="fm-chart-netz-unter">' . FM\Ui\Layout::esc(FM\Lang::t('esp.netz_verbunden')) . '</span>'
        . '</div>' . "\n";
    echo '</div>' . "\n";
}

const ESP_GRENZEN_TEMP = array('min' => 20, 'max' => 100, 'warn' => 70, 'fehler' => 80);

function ms_uebersicht_esp32_rendern(array $geraet, array $uebersicht): void
{
    $w = $uebersicht['werte'];
    $grenzenRam = FM\Metrics::GERAETE_GRENZEN['speicher'];

    echo '<div class="fm-geraet-uebersicht-grid">' . "\n";
    list($updZeilen, $updKnopf) = ms_geraete_update_zeilen($geraet);
    ms_uebersicht_statusbox_rendern($geraet, $uebersicht['status'], array_merge(array(
        array(FM\Lang::t('ms.spalte_firmware'), $geraet['loxberry_version'] !== '' ? $geraet['loxberry_version'] : '-'),
    ), $updZeilen, array(
        array(FM\Lang::t('esp.geraete_id'), $geraet['loxberry_id'] !== '' ? $geraet['loxberry_id'] : '-'),
        array(FM\Lang::t('common.zuletzt_gesehen'), ms_alter_text($geraet['alter_s'])),
    )), $updKnopf);

    esp_chart_box('fm-chart-temp', FM\Lang::t('ms.chart_temp_label'), $w['temp'], '');
    esp_chart_box('fm-chart-heap', FM\Lang::t('esp.chart_heap'), $w['heap_pct'],
        FM\Lang::t('esp.frei_min', esp_groesse_text($w['heap_frei']), esp_groesse_text($w['heap_min'])));
    esp_chart_box('fm-chart-psram', FM\Lang::t('esp.chart_psram'), $w['psram_pct'],
        FM\Lang::t('esp.frei_von', esp_groesse_text($w['psram_frei']), esp_groesse_text($w['psram_gesamt'])));
    if ($w['lan']) {
        esp_netz_box();
    } else {
        esp_chart_box('fm-chart-rssi', FM\Lang::t('esp.chart_rssi'), $w['rssi'], '');
    }

    $gauges = array();
    if ($w['temp'] !== null) {
        $gauges[] = array('dom' => 'fm-chart-temp', 'typ' => 'temperatur', 'wert' => $w['temp'],
            'min' => ESP_GRENZEN_TEMP['min'], 'max' => ESP_GRENZEN_TEMP['max'],
            'warn' => ESP_GRENZEN_TEMP['warn'], 'fehler' => ESP_GRENZEN_TEMP['fehler']);
    }
    if ($w['heap_pct'] !== null) {
        $gauges[] = array('dom' => 'fm-chart-heap', 'typ' => 'ring', 'wert' => $w['heap_pct'], 'min' => 0, 'max' => 100,
            'warn' => $grenzenRam['warn'], 'fehler' => $grenzenRam['fehler'], 'einheit' => '%');
    }
    if ($w['psram_pct'] !== null) {
        $gauges[] = array('dom' => 'fm-chart-psram', 'typ' => 'ring', 'wert' => $w['psram_pct'], 'min' => 0, 'max' => 100,
            'warn' => $grenzenRam['warn'], 'fehler' => $grenzenRam['fehler'], 'einheit' => '%');
    }
    if (!$w['lan'] && $w['rssi'] !== null) {

        $gauges[] = array('dom' => 'fm-chart-rssi', 'typ' => 'ring', 'wert' => $w['rssi'], 'min' => -90, 'max' => -30,
            'warn' => 1000, 'fehler' => 1000, 'einheit' => 'dBm');
    }
    echo '<script type="application/json" id="fm-uebersicht-gauges">'
        . json_encode($gauges, JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
    echo '</div>' . "\n";

    $verlauf = $uebersicht['verlauf'];
    $urlBasis = 'systemchart.php?' . http_build_query(array('site' => $geraet['site_id'], 'msno' => (int)$geraet['msno']));
    $kacheln = array(
        'temp' => array('fm-verlauf-temp', FM\Lang::t('ms.chart_temp_label'), $w['temp'], 1, "\u{00A0}°C",
            ms_verlauf_zone_klasse($w['temp'], ESP_GRENZEN_TEMP)),
        'speicher' => array('fm-verlauf-speicher', FM\Lang::t('esp.verlauf_speicher_label'), $w['heap_pct'], 0, "\u{00A0}%",
            ms_verlauf_zone_klasse($w['heap_pct'], $grenzenRam)),
    );
    if (!$w['lan']) {
        $kacheln['rssi'] = array('fm-verlauf-rssi', FM\Lang::t('esp.verlauf_rssi_label'), $w['rssi'], 0, "\u{00A0}dBm", '');
    }
    $json = array();
    echo '<div class="fm-verlauf-row">' . "\n";
    foreach ($kacheln as $key => $k) {
        $hatDaten = false;
        foreach ($verlauf[$key] as $reihe) {
            $hatDaten = $hatDaten || !empty($reihe['daten']);
        }

        $legende = '';
        if ($key === 'speicher' && $hatDaten) {
            $legende = '<div class="fm-verlauf-legende">'
                . '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-primaer"></i>' . FM\Ui\Layout::esc(FM\Lang::t('esp.reihe_intern')) . '</span>'
                . '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-sekundaer"></i>' . FM\Ui\Layout::esc(FM\Lang::t('esp.reihe_psram')) . '</span>'
                . '</div>' . "\n";
        }
        ms_verlauf_kachel_rendern($k[0], $k[1], $k[2], $k[3], $k[4], $k[5], $hatDaten, $urlBasis . '&metrik=' . $key, $legende);
        if ($hatDaten) {
            $json[] = array('dom' => $k[0], 'serien' => $verlauf[$key]);
        }
    }
    echo '</div>' . "\n";
    echo '<script type="application/json" id="fm-uebersicht-verlauf">'
        . json_encode($json, JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
}

function lb_verlauf_daten(PDO $pdo, string $siteId, int $now, int $msno = 0): array
{
    $von = $now - FM\Metrics::RETENTION[300];
    $reihe = function (string $mkey) use ($pdo, $siteId, $von, $now, $msno) {
        $rows = FM\Metrics::historie($pdo, $siteId, $msno, $mkey, 300, $von, $now, 'lb');
        return array_map(function (array $r) {
            return array($r['bucket'] * 1000, round($r['wert'], 2));
        }, $rows);
    };
    return array(
        'cpu'  => $reihe('lb_cpu_usage'),
        'temp' => $reihe('lb_temp_cpu'),
        'ram'  => $reihe('lb_ram_used_percent'),
    );
}

function ms_uebersicht_chart_box(string $domId, string $label, ?float $wert): void
{
    echo '<div class="fm-chart-box">' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc($label) . '</div>' . "\n";
    if ($wert === null) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</p>' . "\n";
    } else {
        echo '<div class="fm-chart" id="' . FM\Ui\Layout::esc($domId) . '"></div>' . "\n";
    }
    echo '</div>' . "\n";
}

function ms_uebersicht_bus_chart_box(string $domId, string $label, ?array $werte): void
{
    echo '<div class="fm-chart-box">' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc($label) . '</div>' . "\n";
    if ($werte === null) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</p>' . "\n";
    } else {
        echo '<div class="fm-chart" id="' . FM\Ui\Layout::esc($domId) . '"></div>' . "\n";
    }
    echo '</div>' . "\n";
}

function ms_uebersicht_load_chart_box(string $domId, string $label, ?array $werte, array $kategorien): void
{
    echo '<div class="fm-chart-box">' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc($label) . '</div>' . "\n";
    if ($werte === null) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</p>' . "\n";
        echo '</div>' . "\n";
        return;
    }
    echo '<div class="fm-chart" id="' . FM\Ui\Layout::esc($domId) . '"></div>' . "\n";
    $rollen = array('primaer', 'sekundaer', 'tertiaer');
    echo '<div class="fm-verlauf-legende">' . "\n";
    foreach ($kategorien as $i => $k) {
        echo '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-' . $rollen[$i] . '"></i>'
            . FM\Ui\Layout::esc($k) . ': ' . FM\Ui\Layout::esc(FM\Ui\Layout::dezimal($werte[$i], 2)) . '</span>' . "\n";
    }
    echo '</div>' . "\n";
    echo '</div>' . "\n";
}

function ms_verlauf_zone_klasse(?float $wert, ?array $grenzen): string
{
    if ($wert === null || $grenzen === null) {
        return '';
    }
    if ($wert >= $grenzen['fehler']) {
        return 'err';
    }
    if ($wert >= $grenzen['warn']) {
        return 'warn';
    }
    return 'ok';
}

function ms_verlauf_kachel_rendern(
    string $domId, string $label, ?float $badgeWert, int $nachkommastellen, string $einheit,
    string $zoneKlasse, bool $hatDaten, string $vollbildUrl, string $legendeHtml = '',
    bool $freigabeAktiv = false
): void {
    echo '<div class="fm-verlauf-tile">' . "\n";
    echo '<div class="fm-verlauf-kopf">' . "\n";
    echo '<span class="fm-verlauf-label">' . FM\Ui\Layout::esc($label) . '</span>' . "\n";
    if ($badgeWert !== null) {
        $klasseAttr = $zoneKlasse !== '' ? ' fm-verlauf-wert-' . $zoneKlasse : '';
        echo '<span class="fm-verlauf-wert' . $klasseAttr . '">'
            . FM\Ui\Layout::esc(FM\Ui\Layout::dezimal($badgeWert, $nachkommastellen)) . $einheit . '</span>' . "\n";
    }
    echo '</div>' . "\n";
    if ($hatDaten) {
        echo '<div class="fm-verlauf-chart" id="' . FM\Ui\Layout::esc($domId) . '"></div>' . "\n";
    } else {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</p>' . "\n";
    }
    echo $legendeHtml;
    echo '<a class="fm-verlauf-zoom" href="' . FM\Ui\Layout::esc($vollbildUrl) . '" '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_vollbild')) . '">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">'
        . '<circle cx="11" cy="11" r="7"></circle><line x1="21" y1="21" x2="16.2" y2="16.2"></line></svg></a>' . "\n";
    if ($freigabeAktiv) {
        echo '<span class="fm-verlauf-freigabe" title="' . FM\Ui\Layout::esc(FM\Lang::t('freigabe.aktiv_markierung')) . '">'
            . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><polyline points="16 6 12 2 8 6"/><line x1="12" y1="2" x2="12" y2="15"/></svg></span>' . "\n";
    }
    echo '</div>' . "\n";
}

function ms_uebersicht_verlauf_rendern(array $geraet, ?array $verlauf, ?array $werte, array $freigabeAktiv = array()): void
{
    if ($verlauf === null || $werte === null) {
        return;
    }

    $urlBasis = 'systemchart.php?' . http_build_query(array('site' => $geraet['site_id'], 'msno' => $geraet['msno']));
    $grenzenCpu  = isset($werte['cpu_grenzen']) ? $werte['cpu_grenzen'] : FM\Metrics::GERAETE_GRENZEN['cpu'];
    $grenzenTemp = FM\Metrics::GERAETE_GRENZEN['temp'];
    $grenzenSp   = FM\Metrics::GERAETE_GRENZEN['speicher'];

    echo '<div class="fm-verlauf-row">' . "\n";

    ms_verlauf_kachel_rendern(
        'fm-verlauf-cpu', FM\Lang::t('ms.verlauf_cpu_label'), $werte['cpu'], 0, "\u{00A0}%",
        ms_verlauf_zone_klasse(isset($werte['cpu_zone']) ? $werte['cpu_zone'] : null, $grenzenCpu), !empty($verlauf['cpu']),
        $urlBasis . '&metrik=cpu', '', !empty($freigabeAktiv['cpu'])
    );

    $tempLegende = '<div class="fm-verlauf-legende">'
        . '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-primaer"></i>' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_temp_cpu')) . '</span>'
        . '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-sekundaer"></i>' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_temp_stm32')) . '</span>'
        . '</div>' . "\n";
    ms_verlauf_kachel_rendern(
        'fm-verlauf-temp', FM\Lang::t('ms.verlauf_temp_label'), $werte['temp'], 0, "\u{00A0}°C",
        ms_verlauf_zone_klasse($werte['temp'], $grenzenTemp), (!empty($verlauf['temp_cpu']) || !empty($verlauf['temp_stm32'])),
        $urlBasis . '&metrik=temp', $tempLegende, !empty($freigabeAktiv['temp'])
    );

    ms_verlauf_kachel_rendern(
        'fm-verlauf-heap', FM\Lang::t('ms.verlauf_heap_label'), $werte['speicher_mb'], 1, "\u{00A0}MB",
        ms_verlauf_zone_klasse($werte['speicher_pct'], $grenzenSp), !empty($verlauf['heap_mb']),
        $urlBasis . '&metrik=heap', '', !empty($freigabeAktiv['heap'])
    );

    echo '</div>' . "\n";
}

function ms_uebersicht_verlauf_json(?array $verlauf): array
{
    if ($verlauf === null) {
        return array();
    }
    $out = array();
    if (!empty($verlauf['cpu'])) {
        $out[] = array('dom' => 'fm-verlauf-cpu', 'serien' => array(
            array('name' => 'CPU', 'rolle' => 'primaer', 'daten' => $verlauf['cpu']),
        ));
    }
    if (!empty($verlauf['temp_cpu']) || !empty($verlauf['temp_stm32'])) {
        $serien = array();
        if (!empty($verlauf['temp_cpu'])) {
            $serien[] = array('name' => 'CPU', 'rolle' => 'primaer', 'daten' => $verlauf['temp_cpu']);
        }
        if (!empty($verlauf['temp_stm32'])) {
            $serien[] = array('name' => 'STM32', 'rolle' => 'sekundaer', 'daten' => $verlauf['temp_stm32']);
        }
        $out[] = array('dom' => 'fm-verlauf-temp', 'serien' => $serien);
    }
    if (!empty($verlauf['heap_mb'])) {
        $out[] = array('dom' => 'fm-verlauf-heap', 'serien' => array(
            array('name' => 'Speicher', 'rolle' => 'primaer', 'daten' => $verlauf['heap_mb']),
        ));
    }
    return $out;
}

function lb_uebersicht_verlauf_rendern(array $geraet, ?array $verlauf, ?array $werte, array $freigabeAktiv = array()): void
{
    if ($verlauf === null || $werte === null) {
        return;
    }

    $urlBasis = 'systemchart.php?' . http_build_query(array('site' => $geraet['site_id'], 'msno' => $geraet['msno']));
    $grenzenCpu  = FM\Metrics::GERAETE_GRENZEN['cpu'];
    $grenzenTemp = FM\Metrics::GERAETE_GRENZEN['temp'];
    $grenzenRam  = FM\Metrics::GERAETE_GRENZEN['speicher'];

    echo '<div class="fm-verlauf-row">' . "\n";

    ms_verlauf_kachel_rendern(
        'fm-verlauf-cpu', FM\Lang::t('ms.verlauf_cpu_label'), $werte['cpu'], 0, "\u{00A0}%",
        ms_verlauf_zone_klasse($werte['cpu'], $grenzenCpu), !empty($verlauf['cpu']),
        $urlBasis . '&metrik=cpu', '', !empty($freigabeAktiv['cpu'])
    );

    ms_verlauf_kachel_rendern(
        'fm-verlauf-temp', FM\Lang::t('ms.chart_temp_label'), $werte['temp'], 0, "\u{00A0}°C",
        ms_verlauf_zone_klasse($werte['temp'], $grenzenTemp), !empty($verlauf['temp']),
        $urlBasis . '&metrik=temp', '', !empty($freigabeAktiv['temp'])
    );

    ms_verlauf_kachel_rendern(
        'fm-verlauf-ram', FM\Lang::t('ms.verlauf_ram_label'), $werte['ram_pct'], 0, "\u{00A0}%",
        ms_verlauf_zone_klasse($werte['ram_pct'], $grenzenRam), !empty($verlauf['ram']),
        $urlBasis . '&metrik=ram', '', !empty($freigabeAktiv['ram'])
    );

    echo '</div>' . "\n";
}

function lb_uebersicht_verlauf_json(?array $verlauf): array
{
    if ($verlauf === null) {
        return array();
    }
    $out = array();
    if (!empty($verlauf['cpu'])) {
        $out[] = array('dom' => 'fm-verlauf-cpu', 'serien' => array(
            array('name' => 'CPU', 'rolle' => 'primaer', 'daten' => $verlauf['cpu']),
        ));
    }
    if (!empty($verlauf['temp'])) {
        $out[] = array('dom' => 'fm-verlauf-temp', 'serien' => array(
            array('name' => 'CPU', 'rolle' => 'primaer', 'daten' => $verlauf['temp']),
        ));
    }
    if (!empty($verlauf['ram'])) {
        $out[] = array('dom' => 'fm-verlauf-ram', 'serien' => array(
            array('name' => 'RAM', 'rolle' => 'primaer', 'daten' => $verlauf['ram']),
        ));
    }
    return $out;
}

function ms_uebersicht_statusbox_rendern(array $geraet, array $status, array $metaZeilen, string $zusatzHtml = ''): void
{
    echo FM\Ui\Geraetebox::statusbox($geraet, $status, $metaZeilen, $zusatzHtml);
}

function ms_geraete_update_zeilen(array $geraet): array
{
    $u = isset($geraet['geraete_update']) && is_array($geraet['geraete_update']) ? $geraet['geraete_update'] : null;
    if ($u === null) {
        return array(array(), '');
    }
    return array(
        array(array(FM\Lang::t('geraeteupdate.verfuegbar'), (string)$u['neu'])),
        !empty($u['knopf']) ? FM\Ui\GeraeteUpdateUi::knopf() : '',
    );
}

function ms_uebersicht_miniserver_rendern(array $geraet, array $uebersicht, array $freigabeAktiv = array()): void
{
    $status = $uebersicht['status'];
    $werte  = $uebersicht['werte'];

    echo '<div class="fm-geraet-uebersicht-grid">' . "\n";

    ms_uebersicht_statusbox_rendern($geraet, $status, array(
        array(FM\Lang::t('ms.spalte_firmware'), FM\Ui\Firmware::html((string)$geraet['firmware']), true),
        array(FM\Lang::t('ms.spalte_seriennummer'), $geraet['serial'] !== '' ? $geraet['serial'] : '-'),
        array(FM\Lang::t('common.zuletzt_gesehen'), ms_alter_text($geraet['alter_s'])),
    ));

    ms_uebersicht_chart_box('fm-chart-cpu', FM\Lang::t('ms.chart_cpu_label'), $werte['cpu']);
    ms_uebersicht_chart_box('fm-chart-temp', FM\Lang::t('ms.chart_temp_label'), $werte['temp']);
    ms_uebersicht_chart_box('fm-chart-speicher', FM\Lang::t('ms.chart_speicher_label'), $werte['speicher_pct']);
    ms_uebersicht_bus_chart_box('fm-chart-bus', FM\Lang::t('ms.chart_bus_label'), ms_uebersicht_bus_werte($werte));

    echo '<script type="application/json" id="fm-uebersicht-gauges">'
        . json_encode(ms_uebersicht_charts_daten($werte), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    echo '</div>' . "\n";

    ms_uebersicht_verlauf_rendern($geraet, $uebersicht['verlauf'], $werte, $freigabeAktiv);
    echo '<script type="application/json" id="fm-uebersicht-verlauf">'
        . json_encode(ms_uebersicht_verlauf_json($uebersicht['verlauf']), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    ms_devicebaum_rendern($uebersicht['devicetree'], $uebersicht['devicetree_at'], $uebersicht['reachable']);
}

function ms_loxberry_id_kurz(string $id): string
{
    return FM\Ui\Gateways::seriennummer('loxberry', $id);
}

function ms_uebersicht_loxberry_rendern(array $geraet, array $uebersicht, array $freigabeAktiv = array()): void
{
    $status = $uebersicht['status'];
    $werte  = $uebersicht['werte'];

    echo '<div class="fm-geraet-uebersicht-grid">' . "\n";

    list($updZeilen, $updKnopf) = ms_geraete_update_zeilen($geraet);
    $pluginZeile = (isset($geraet['agent_version']) && $geraet['agent_version'] !== '')
        ? array(array(FM\Lang::t('geraeteupdate.plugin'), $geraet['agent_version'])) : array();
    ms_uebersicht_statusbox_rendern($geraet, $status, array_merge(array(
        array(FM\Lang::t('ms.spalte_version'), $geraet['loxberry_version'] !== '' ? $geraet['loxberry_version'] : '-'),
    ), $pluginZeile, $updZeilen, array(
        array(FM\Lang::t('ms.spalte_seriennummer'), ms_loxberry_id_kurz($geraet['loxberry_id'])),
        array(FM\Lang::t('common.zuletzt_gesehen'), ms_alter_text($geraet['alter_s'])),
    )), $updKnopf);

    ms_uebersicht_chart_box('fm-chart-cpu', FM\Lang::t('ms.chart_cpu_label'), $werte['cpu']);
    ms_uebersicht_chart_box('fm-chart-temp', FM\Lang::t('ms.chart_temp_label'), $werte['temp']);
    ms_uebersicht_chart_box('fm-chart-speicher', FM\Lang::t('ms.chart_speicher_label'), $werte['ram_pct']);
    $loadKategorien = array(FM\Lang::t('ms.load_1min'), FM\Lang::t('ms.load_5min'), FM\Lang::t('ms.load_15min'));
    ms_uebersicht_load_chart_box('fm-chart-load', FM\Lang::t('ms.chart_load_label'), $uebersicht['load'], $loadKategorien);

    echo '<script type="application/json" id="fm-uebersicht-gauges">'
        . json_encode(ms_uebersicht_loxberry_charts_daten($werte, $uebersicht['load']), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    echo '</div>' . "\n";

    lb_uebersicht_verlauf_rendern($geraet, $uebersicht['verlauf'], $werte, $freigabeAktiv);
    echo '<script type="application/json" id="fm-uebersicht-verlauf">'
        . json_encode(lb_uebersicht_verlauf_json($uebersicht['verlauf']), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
}

function ms_uebersicht_rendern(array $geraet, array $uebersicht, array $freigabeAktiv = array()): void
{
    if (esp_ist_gateway($geraet)) {
        ms_uebersicht_esp32_rendern($geraet, $uebersicht);
        return;
    }
    if ($geraet['ist_loxberry']) {
        ms_uebersicht_loxberry_rendern($geraet, $uebersicht, $freigabeAktiv);
        return;
    }
    ms_uebersicht_miniserver_rendern($geraet, $uebersicht, $freigabeAktiv);
}

function ms_uebersicht_charts_daten(array $werte): array
{
    $grenzenCpu      = isset($werte['cpu_grenzen']) ? $werte['cpu_grenzen'] : FM\Metrics::GERAETE_GRENZEN['cpu'];
    $grenzenSpeicher = FM\Metrics::GERAETE_GRENZEN['speicher'];
    $grenzenTemp     = FM\Metrics::GERAETE_GRENZEN['temp'];
    $grenzenBus      = FM\Metrics::GERAETE_GRENZEN['bus'];

    $out = array();
    if ($werte['cpu'] !== null) {

        $out[] = array('dom' => 'fm-chart-cpu', 'typ' => 'prozent', 'wert' => $werte['cpu'],
                        'zone' => isset($werte['cpu_zone']) ? $werte['cpu_zone'] : null,
                        'warn' => $grenzenCpu['warn'], 'fehler' => $grenzenCpu['fehler'], 'einheit' => '%');
    }
    if ($werte['temp'] !== null) {
        $out[] = array('dom' => 'fm-chart-temp', 'typ' => 'temperatur', 'wert' => $werte['temp'],
                        'min' => $grenzenTemp['min'], 'max' => $grenzenTemp['max'],
                        'warn' => $grenzenTemp['warn'], 'fehler' => $grenzenTemp['fehler']);
    }
    if ($werte['speicher_pct'] !== null) {

        $out[] = array('dom' => 'fm-chart-speicher', 'typ' => 'ring', 'wert' => $werte['speicher_pct'],
                        'min' => 0, 'max' => 100,
                        'warn' => $grenzenSpeicher['warn'], 'fehler' => $grenzenSpeicher['fehler'], 'einheit' => '%');
    }
    $busWerte = ms_uebersicht_bus_werte($werte);
    if ($busWerte !== null) {

        $out[] = array('dom' => 'fm-chart-bus', 'typ' => 'buspolar', 'werte' => $busWerte,
                        'kategorien' => array('Receive', 'Frame', 'Overrun', 'Parity'),
                        'warn' => $grenzenBus['warn'], 'fehler' => $grenzenBus['fehler']);
    }
    return $out;
}

function ms_uebersicht_bus_werte(array $werte): ?array
{
    if ($werte['bus_receive'] === null || $werte['bus_frame'] === null
        || $werte['bus_overrun'] === null || $werte['bus_parity'] === null) {
        return null;
    }
    return array($werte['bus_receive'], $werte['bus_frame'], $werte['bus_overrun'], $werte['bus_parity']);
}

function ms_uebersicht_loxberry_charts_daten(array $werte, ?array $load): array
{
    $grenzenCpu  = FM\Metrics::GERAETE_GRENZEN['cpu'];
    $grenzenRam  = FM\Metrics::GERAETE_GRENZEN['speicher'];
    $grenzenTemp = FM\Metrics::GERAETE_GRENZEN['temp'];

    $out = array();
    if ($werte['cpu'] !== null) {
        $out[] = array('dom' => 'fm-chart-cpu', 'typ' => 'prozent', 'wert' => $werte['cpu'],
                        'warn' => $grenzenCpu['warn'], 'fehler' => $grenzenCpu['fehler'], 'einheit' => '%');
    }
    if ($werte['temp'] !== null) {
        $out[] = array('dom' => 'fm-chart-temp', 'typ' => 'temperatur', 'wert' => $werte['temp'],
                        'min' => $grenzenTemp['min'], 'max' => $grenzenTemp['max'],
                        'warn' => $grenzenTemp['warn'], 'fehler' => $grenzenTemp['fehler']);
    }
    if ($werte['ram_pct'] !== null) {
        $out[] = array('dom' => 'fm-chart-speicher', 'typ' => 'ring', 'wert' => $werte['ram_pct'],
                        'min' => 0, 'max' => 100,
                        'warn' => $grenzenRam['warn'], 'fehler' => $grenzenRam['fehler'], 'einheit' => '%');
    }
    if ($load !== null) {

        $out[] = array('dom' => 'fm-chart-load', 'typ' => 'load', 'werte' => $load);
    }
    return $out;
}

function ms_devicebaum_kategorie(string $tag): string
{
    switch ($tag) {
        case 'Miniserver':
        case 'Link':
        case 'Extension':
        case 'OneWireDevice':
            return 'bus';
        case 'TreeBranch':
        case 'TreeDevice':
        case 'TreeTurbo':
            return 'tree';
        case 'AirDevice':
            return 'air';
        case 'NetworkDevices':
        case 'GenericNetworkDevice':
            return 'network';
        case 'ManagedTablets':
        case 'ManagedTablet':
            return 'tablet';
        case 'MultiMediaServer':
            return 'multimedia';
        default:
            return 'sonstiges';
    }
}

const MS_ONEWIRE_OFFLINE_NACH_S = 3600;

function ms_devicebaum_online(string $tag, array $attrs): ?bool
{
    $serial  = isset($attrs['Serial']) ? (string)$attrs['Serial'] : '';
    $version = isset($attrs['Version']) ? (string)$attrs['Version'] : '';
    if ($serial === '00000000' && $version === '0.0.0.0') {
        return null;
    }
    if ($tag === 'OneWireDevice') {

        if (strpos($serial, '01.') === 0) {
            return null;
        }
        if (isset($attrs['TimeDiff']) && is_numeric($attrs['TimeDiff'])) {
            return ((float)$attrs['TimeDiff']) <= MS_ONEWIRE_OFFLINE_NACH_S;
        }
    }
    if (!isset($attrs['Online']) || $attrs['Online'] === '') {
        return null;
    }
    return ((string)$attrs['Online']) === 'true';
}

function ms_devicebaum_label(string $tag, array $attrs): string
{
    if (isset($attrs['Type']) && $attrs['Type'] !== '') {
        return (string)$attrs['Type'];
    }
    return $tag;
}

function ms_devicebaum_top_knoten(array $baum): array
{
    if (($baum['tag'] ?? '') === 'Miniserver') {
        return array($baum);
    }
    $kinder = (isset($baum['children']) && is_array($baum['children'])) ? $baum['children'] : array();
    return array_values(array_filter($kinder, 'is_array'));
}

function ms_devicebaum_abflachen(array $baum, int $tiefe = 0, ?bool $erreichbar = null, ?int $aktualisiertAt = null): array
{
    $attrs = (isset($baum['attrs']) && is_array($baum['attrs'])) ? $baum['attrs'] : array();
    $tag   = (string)($baum['tag'] ?? '');
    if ($tag === 'Miniserver' && $erreichbar !== null) {
        $online = $erreichbar;
    } else {
        $online = ms_devicebaum_online($tag, $attrs);
        if ($erreichbar === false && $online !== null) {
            $online = false;
        }
    }
    $zuletztGesehen = null;
    if ($aktualisiertAt !== null && isset($attrs['TimeDiff']) && is_numeric($attrs['TimeDiff'])) {
        $zuletztGesehen = $aktualisiertAt - (int)round((float)$attrs['TimeDiff']);
    }
    $zeile = array(
        'tiefe'           => $tiefe,
        'tag'             => $tag,
        'attrs'           => $attrs,
        'kategorie'       => ms_devicebaum_kategorie($tag),
        'online'          => $online,
        'zuletzt_gesehen' => $zuletztGesehen,
        'label'           => ms_devicebaum_label($tag, $attrs),
        'aufgeklappt'     => $tiefe <= 2,
    );
    $out = array($zeile);
    $kinder = (isset($baum['children']) && is_array($baum['children'])) ? $baum['children'] : array();
    foreach ($kinder as $kind) {
        if (!is_array($kind)) {
            continue;
        }
        $out = array_merge($out, ms_devicebaum_abflachen($kind, $tiefe + 1, $erreichbar, $aktualisiertAt));
    }
    return $out;
}

function ms_devicebaum_rendern(?string $baumJson, ?int $aktualisiertAt, ?bool $erreichbar = null): void
{

    echo '<hr>' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_titel')) . '</div>' . "\n";

    $baum = ($baumJson !== null) ? json_decode($baumJson, true) : null;
    $zeilen = array();
    if (is_array($baum)) {
        foreach (ms_devicebaum_top_knoten($baum) as $top) {
            $zeilen = array_merge($zeilen, ms_devicebaum_abflachen($top, 0, $erreichbar, $aktualisiertAt));
        }
    }
    if (!$zeilen) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_leer')) . '</p>' . "\n";
        return;
    }

    if ($aktualisiertAt !== null) {
        echo '<p class="fm-muted">' . FM\Ui\Layout::esc(
            FM\Lang::t('ms.geraetestatus_stand', ms_alter_text(time() - $aktualisiertAt))
        ) . '</p>' . "\n";
    }

    echo '<table class="fm-table fm-devicebaum" id="fm-devicebaum">' . "\n<thead><tr>\n";
    echo '<th></th>' . "\n";
    echo '<th></th>' . "\n";
    echo '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_name')) . '</th>' . "\n";
    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_typ')) . '</th>' . "\n";
    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_seriennummer')) . '</th>' . "\n";
    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_version')) . '</th>' . "\n";

    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_akku')) . '</th>' . "\n";
    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_akku_schwach')) . '</th>' . "\n";
    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('common.zuletzt_gesehen')) . '</th>' . "\n";
    echo '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_status')) . '</th>' . "\n";
    echo '</tr></thead>' . "\n<tbody>\n";

    foreach ($zeilen as $i => $z) {
        $hatKinder = false;
        for ($j = $i + 1; $j < count($zeilen); $j++) {
            if ($zeilen[$j]['tiefe'] <= $z['tiefe']) {
                break;
            }
            if ($zeilen[$j]['tiefe'] === $z['tiefe'] + 1) {
                $hatKinder = true;
                break;
            }
        }
        $versteckt = !$z['aufgeklappt'] ? ' hidden' : '';

        $klasse = 'fm-devicebaum-zeile' . ($z['tiefe'] <= 2 ? ' fm-devicebaum-haupt' : '');
        echo '<tr class="' . $klasse . '" data-tiefe="' . $z['tiefe'] . '"'
            . ($hatKinder ? ' data-hat-kinder="1"' : '') . $versteckt . '>' . "\n";
        echo '<td class="fm-devicebaum-farbe fm-devicebaum-kat-' . FM\Ui\Layout::esc($z['kategorie']) . '"></td>' . "\n";
        echo '<td class="fm-devicebaum-pfeil">';
        if ($hatKinder) {

            $kinderOffen = ($z['tiefe'] + 1) <= 2;
            echo '<button type="button" class="fm-devicebaum-toggle" aria-expanded="' . ($kinderOffen ? 'true' : 'false') . '" '
                . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_aufklappen')) . '">&#9656;</button>';
        }
        echo '</td>' . "\n";

        echo '<td class="fm-devicebaum-name" style="--tiefe:' . $z['tiefe'] . '">' . FM\Ui\Layout::esc(
            isset($z['attrs']['Name']) && $z['attrs']['Name'] !== '' ? (string)$z['attrs']['Name'] : $z['label']
        ) . '</td>' . "\n";
        echo '<td class="fm-devicebaum-typ fm-devicebaum-schmal">' . FM\Ui\Layout::esc($z['label']) . '</td>' . "\n";

        echo '<td class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(isset($z['attrs']['Serial']) ? (string)$z['attrs']['Serial']
            : (isset($z['attrs']['MAC']) ? (string)$z['attrs']['MAC'] : '')) . '</td>' . "\n";

        echo '<td class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(
            isset($z['attrs']['AppVersion']) && $z['attrs']['AppVersion'] !== '' ? (string)$z['attrs']['AppVersion']
                : (isset($z['attrs']['Version']) ? (string)$z['attrs']['Version'] : '')
        ) . '</td>' . "\n";
        echo '<td class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(
            isset($z['attrs']['Battery']) && $z['attrs']['Battery'] !== '' ? (string)$z['attrs']['Battery'] . '%' : ''
        ) . '</td>' . "\n";
        echo '<td class="fm-devicebaum-schmal">';
        if (isset($z['attrs']['BatteryWeak']) && ((string)$z['attrs']['BatteryWeak']) === 'true') {
            echo '<span class="fm-badge fm-badge-warn">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_akku_schwach')) . '</span>';
        }
        echo '</td>' . "\n";

        echo '<td class="fm-devicebaum-schmal">' . ($z['zuletzt_gesehen'] !== null ? FM\Ui\Layout::zeit($z['zuletzt_gesehen']) : '') . '</td>' . "\n";
        echo '<td>';
        if ($z['online'] === true) {
            echo '<span class="fm-badge fm-badge-ok">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_online')) . '</span>';
        } elseif ($z['online'] === false) {
            echo '<span class="fm-badge fm-badge-error">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_offline')) . '</span>';
        }
        echo '</td>' . "\n";
        echo '</tr>' . "\n";
    }

    echo '</tbody></table>' . "\n";
}

function ms_geraet_seite_rendern(
    array $geraet,
    array $uebersicht,
    string $tab,
    array $user,
    array $meldungen,
    array $geraeteNamen,
    string $csrf,
    string $msg = '',
    int $msgAnzahl = 0,
    ?array $kontoFlash = null,
    bool $remoteSupportAktiv = false,
    ?array $securityCfg = null,
    array $backups = array(),
    ?array $projekt = null,
    array $projektCustom = array(),
    ?array $dokuModell = null,
    string $dokuPartnerName = '',
    bool $tresorSichtbar = false,
    bool $dokuErlaubt = true,
    bool $projektErlaubt = true,
    bool $chartsErlaubt = true,
    bool $alarmeErlaubt = true,
    bool $projektEigeneErlaubt = true,

    string $elementBanner = '',

    array $freigabeAktiv = array(),

    bool $dashboardsErlaubt = true,

    bool $schemaErlaubt = true,

    ?array $dokuFehler = null
): void {

    $reiter = array(
        'uebersicht'   => FM\Lang::t('ms.reiter_uebersicht'),
        'systemstatus' => FM\Lang::t('ms.reiter_systemstatus'),
        'systemwerte'  => FM\Lang::t('ms.reiter_systemwerte'),

        'alarme'       => FM\Lang::t('alarm.reiter'),
        'charts'       => FM\Lang::t('ms.reiter_charts'),
        'dashboards'   => FM\Lang::t('ms.reiter_dashboards'),
        'systemschema' => FM\Lang::t('ms.reiter_systemschema'),
        'backup'       => FM\Lang::t('ms.reiter_backup'),
        'projekt'      => FM\Lang::t('ms.reiter_projekt'),
        'dokumentation' => FM\Lang::t('ms.reiter_dokumentation'),
    );
    if (!FM\Rollen::darf($user, 'betrachter_backup')) {
        unset($reiter['backup']);
    }

    if ($geraet['ist_loxberry']) {
        unset($reiter['systemwerte'], $reiter['charts'], $reiter['projekt'], $reiter['dokumentation']);
    }

    $reiter['tresor'] = FM\Lang::t('site.reiter_tresor');
    if (!isset($reiter[$tab])) {
        $tab = 'uebersicht';
    }

    $geraetHref = 'miniserver.php?' . http_build_query(array('site' => $geraet['site_id'], 'msno' => $geraet['msno']));
    $breadcrumb = array(
        array('label' => FM\Lang::t('nav.standorte'), 'href' => 'index.php'),
        array('label' => $geraet['site_name'], 'href' => 'site.php?' . http_build_query(array('id' => $geraet['site_id']))),
        array('label' => $geraet['name'], 'href' => $geraetHref),
    );
    if ($tab !== 'uebersicht') {
        $breadcrumb[] = array('label' => $reiter[$tab]);
    }

    echo FM\Ui\Layout::head(
        FM\Lang::t('ms.geraet_seite_titel', $geraet['name']), (int)$geraet['msno'] === 0 ? 'gateways' : 'miniserver', $user, '', $breadcrumb, false,
        $kontoFlash, $remoteSupportAktiv, $securityCfg, false, $elementBanner
    );

    echo FM\Ui\MsTabs::html(isset($geraet['ms_tabs']) ? $geraet['ms_tabs'] : array(),
        (string)$geraet['site_id'], (int)$geraet['msno'], $tab);
    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-titelzeile">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc($geraet['name']) . '</div>' . "\n";

    if (!empty($geraet['fernwartung'])) {
        echo '<div class="fm-geraet-links">' . $geraet['fernwartung']['knopf'] . '</div>' . "\n";
    }
    if (!$geraet['ist_loxberry']) {
        $mac = ms_deep_link_mac($geraet['serial']);
        if ($mac !== '') {
            $externIcon = ms_extern_icon_svg();

            $rcHinweis = FM\Ui\Firmware::rcKopfHinweis((string)($geraet['firmware'] ?? ''));
            $rcKlasse = $rcHinweis !== '' ? ' fm-btn-rc-abgelaufen' : '';
            echo '<div class="fm-geraet-links">' . "\n";
            echo '<a class="fm-btn fm-btn-sekundaer fm-btn-geraet-link' . $rcKlasse . '" href="' . FM\Ui\Layout::esc('loxone://ms?mac=' . $mac) . '">'
                . $externIcon . FM\Ui\Layout::esc(FM\Lang::t('ms.link_loxoneapp')) . '</a>' . "\n";
            echo '<a class="fm-btn fm-btn-sekundaer fm-btn-geraet-link' . $rcKlasse . '" href="' . FM\Ui\Layout::esc('loxoneconfig.document://connect/' . $mac) . '">'
                . $externIcon . FM\Ui\Layout::esc(FM\Lang::t('ms.link_loxoneconfig')) . '</a>' . "\n";
            echo $rcHinweis;
            echo '</div>' . "\n";
        }
    }
    echo '</div>' . "\n";
    echo '<p>' . FM\Lang::t('common.zuletzt_gesehen') . ': ' . FM\Ui\Layout::esc(ms_alter_text($geraet['alter_s'])) . '</p>' . "\n";

    $banner = FM\Ui\Meldungen::banner($msg, $msgAnzahl);
    if ($banner['text'] === '') {
        $banner = FM\Ui\Projekt::bannerCustom($msg);
    }

    if ($banner['text'] === '') {
        $banner = FM\Ui\Auftraege::banner($msg);
    }

    echo '<div id="fm-meldung-oben" class="fm-meldung-oben">';
    if ($banner['text'] !== '') {
        echo '<div class="fm-banner ' . $banner['klasse'] . '">' . FM\Ui\Layout::esc($banner['text']) . '</div>';
    }
    echo '</div>' . "\n";

    echo '<div class="fm-tabs">' . "\n";
    foreach ($reiter as $key => $label) {
        $klasse = 'fm-tab' . ($key === $tab ? ' fm-tab-active' : '');
        echo '<button type="button" class="' . $klasse . '" data-tab="' . FM\Ui\Layout::esc($key) . '">'
            . FM\Ui\Layout::esc($label) . '</button>' . "\n";
    }
    echo '</div>' . "\n";

    $freigabeModalDa = false;
    if (FM\Rollen::darf($user, 'administrator')
        && ((isset($reiter['dashboards']) && $dashboardsErlaubt) || (isset($reiter['systemschema']) && $schemaErlaubt))) {
        require_once __DIR__ . '/../lib/Ui/FreigabeModal.php';
        echo FM\Ui\FreigabeModal::html($csrf);
        echo '<script src="assets/freigabe.js?v=' . FM\Ui\Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
        $freigabeModalDa = true;
    }
    foreach (array_keys($reiter) as $key) {

        if ($key === 'tresor' && !($tresorSichtbar && FM\Rollen::darf($user, 'betrachter_backup'))) {
            echo '<div class="fm-tabpanel' . ($tab === 'tresor' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="tresor">'
                . FM\Ui\Layout::funktionHinweise($tresorSichtbar, FM\Rollen::darf($user, 'betrachter_backup'), 'betrachter_backup')
                . '</div>' . "\n";
            continue;
        }
        if ($key === 'tresor') {
            FM\Ui\VaultPanel::rendern(array('id' => $geraet['site_id']), $user, $csrf, $tab === 'tresor');
            continue;
        }

        $autoReloadAttr = ($key === 'uebersicht' || $key === 'systemstatus') ? ' data-auto-reload="15"' : '';
        echo '<div class="fm-tabpanel' . ($tab === $key ? ' fm-tabpanel-active' : '') . '" data-tabpanel="'
            . FM\Ui\Layout::esc($key) . '"' . $autoReloadAttr . '>';
        if ($key === 'projekt' && !($projektErlaubt && FM\Rollen::darf($user, 'administrator'))) {
            echo FM\Ui\Layout::funktionHinweise($projektErlaubt, FM\Rollen::darf($user, 'administrator'), 'administrator');
        } elseif ($key === 'dokumentation' && !($dokuErlaubt && FM\Rollen::darf($user, 'betrachter_backup'))) {
            echo FM\Ui\Layout::funktionHinweise($dokuErlaubt, FM\Rollen::darf($user, 'betrachter_backup'), 'betrachter_backup');
        } elseif ($key === 'systemwerte' && !$chartsErlaubt && !$alarmeErlaubt) {

            echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'lizenz.nur_silver');
        } elseif ($key === 'uebersicht') {
            ms_uebersicht_rendern($geraet, $uebersicht, $freigabeAktiv);
        } elseif ($key === 'systemstatus') {

            FM\Ui\Meldungen::rendern(
                $meldungen, $geraet['site_id'], $geraeteNamen, $user, $csrf,
                array('seite' => 'miniserver', 'msno' => $geraet['msno'])
            );
        } elseif ($key === 'backup') {

            $backupKnopf = array('knopf' => '', 'popup' => '');

            if (FM\Rollen::darf($user, 'administrator') && !esp_ist_gateway($geraet)) {
                $gMsno = (int)$geraet['msno'];
                $gName = isset($geraeteNamen[$gMsno]) ? (string)$geraeteNamen[$gMsno] : '';
                $backupKnopf = FM\Ui\Auftraege::backupErstellen((string)$geraet['site_id'], $csrf,
                    array($gMsno => $gMsno === 0 ? $gName : FM\Lang::t('auftrag.ziel_ms', $gName, $gMsno)), $gMsno);
            }
            $tAblage = isset($geraet['tresor_ablage']) && is_array($geraet['tresor_ablage']) ? $geraet['tresor_ablage'] : array();
            FM\Ui\Backups::rendern($backups, $geraeteNamen, $backupKnopf['knopf'], array(
                'site' => (string)$geraet['site_id'], 'ort' => isset($tAblage['ort']) ? (string)$tAblage['ort'] : '',
                'vorhanden' => !empty($tAblage['aktiv']), 'inhaber' => FM\Rollen::darf($user, 'inhaber'),
            ));
            echo $backupKnopf['popup'];
        } elseif ($key === 'projekt') {
            FM\Ui\Projekt::rendern($projekt, $geraet['site_id'], $geraet['msno'], $projektCustom, $user['rolle'], $csrf,
                isset($user['id']) && is_numeric($user['id']) ? (int)$user['id'] : 0, $projektEigeneErlaubt,
                isset($geraet['tresor_ablage']) ? $geraet['tresor_ablage'] : array());
            if (FM\Rollen::darf($user, 'administrator') && $projektEigeneErlaubt) {
                ms_projekt_custom_popups_rendern($geraet['site_id'], $geraet['msno'], $csrf);
            }
        } elseif ($key === 'dokumentation') {
            FM\Ui\Dokumentation::rendern($projekt, $dokuModell, $dokuPartnerName, $geraet['site_id'], $geraet['msno'], $dokuFehler,
                array_merge(isset($geraet['tresor_ablage']) ? $geraet['tresor_ablage'] : array(), array(
                    'zustand' => isset($projekt['ablage']) ? (string)$projekt['ablage'] : 'altbestand',
                    'siegel'  => isset($projekt['schluessel_tresor']) ? (string)$projekt['schluessel_tresor'] : '',
                    'inhaber' => FM\Rollen::darf($user, 'inhaber'),
                )));
        } elseif ($key === 'systemwerte' && $chartsErlaubt) {
            echo FM\Ui\ChartsAuswahl::rendern(
                (string)$geraet['site_id'], (int)$geraet['msno'], $csrf, FM\Rollen::darf($user, 'administrator'),
                FM\Rollen::darf($user, 'inhaber')
            );
        } elseif ($key === 'alarme' && !$alarmeErlaubt) {
            echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'lizenz.nur_silver');
        } elseif ($key === 'alarme') {
            require_once __DIR__ . '/../lib/Ui/AlarmReiter.php';
            echo FM\Ui\AlarmReiter::rendern(
                (string)$geraet['site_id'], (int)$geraet['msno'], $csrf, FM\Rollen::darf($user, 'administrator')
            );
        } elseif ($key === 'charts' && !$chartsErlaubt) {
            echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'lizenz.nur_silver');
        } elseif ($key === 'charts' && $chartsErlaubt) {
            require_once __DIR__ . '/../lib/Ui/ChartsView.php';
            echo FM\Ui\ChartsView::rendern(
                (string)$geraet['site_id'], (int)$geraet['msno'], $csrf, FM\Rollen::darf($user, 'administrator')
            );
        } elseif ($key === 'dashboards' && !$dashboardsErlaubt) {

            echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'lizenz.nur_silver');
        } elseif ($key === 'dashboards') {
            require_once __DIR__ . '/../lib/Ui/DashboardListe.php';

            echo FM\Ui\DashboardListe::rendern(
                (string)$geraet['site_id'], (int)$geraet['msno'], $csrf, FM\Rollen::darf($user, 'administrator'), !$freigabeModalDa
            );
            $freigabeModalDa = $freigabeModalDa || FM\Rollen::darf($user, 'administrator');
        } elseif ($key === 'systemschema' && !$schemaErlaubt) {

            echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'lizenz.nicht_freigeschaltet');
        } elseif ($key === 'systemschema') {
            require_once __DIR__ . '/../lib/Ui/SchemaListe.php';
            echo FM\Ui\SchemaListe::rendern(
                (string)$geraet['site_id'], (int)$geraet['msno'], $csrf, FM\Rollen::darf($user, 'administrator'), !$freigabeModalDa
            );
            $freigabeModalDa = $freigabeModalDa || FM\Rollen::darf($user, 'administrator');
        }
        echo '</div>' . "\n";
    }

    echo '</div>' . "\n";

    echo '<script src="assets/echarts-5.6.0.min.js?v=' . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n";
    echo '<script src="assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";

    if (FM\Rollen::darf($user, 'administrator') && $projektErlaubt && $projektEigeneErlaubt) {
        echo '<script src="assets/fm-projekt-custom.js?v=' . FM\Ui\Layout::assetVersion('fm-projekt-custom.js') . '" data-fm-neu-binden></script>' . "\n";
    }
    if ($tresorSichtbar && FM\Rollen::darf($user, 'betrachter_backup')) {
        FM\Ui\VaultPanel::skripte();
    }

    if ($projektErlaubt && FM\Rollen::darf($user, 'betrachter_backup')) {
        echo FM\Ui\TresorSchluessel::popup($csrf);
        echo FM\Ui\TresorSchluessel::skripte(!$tresorSichtbar);
    }
    if (!empty($geraet['geraete_update']['popup'])) {
        echo $geraet['geraete_update']['popup'];
    }
    if (!empty($geraet['fernwartung'])) {
        echo $geraet['fernwartung']['popup'];
        echo FM\Ui\FernwartungPopup::skripte();
    }

    echo FM\Ui\Layout::foot();
}

function ms_projekt_custom_popups_rendern(string $siteId, int $msno, string $csrf): void
{

    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $inhalt = '<input type="hidden" id="fm-pcu-site" value="' . $esc($siteId) . '">'
        . '<input type="hidden" id="fm-pcu-msno" value="' . (string)$msno . '">'
        . '<input type="hidden" id="fm-pcu-checkin-fuer" value="">'
        . '<input type="hidden" id="fm-pcu-csrf" value="' . $esc($csrf) . '">' . "\n"
        . '<div class="fm-pc-bezug" id="fm-pcu-bezug" hidden>' . FM\Ui\Popup::icon('datei')
        . '<div><b data-pcu-bezug="name"></b><small><span data-pcu-bezug="wer"></span> <span data-pcu-bezug="zeit"></span></small></div></div>' . "\n"
        . '<div id="fm-pcu-dropzone" class="fm-dropzone fm-pc-ablage" tabindex="0">'
        . FM\Ui\Layout::iconUpload()
        . '<p>' . $esc(FM\Lang::t('ms.projekt_custom_upload_hinweis')) . '</p>'
        . '<input type="file" id="fm-pcu-datei" accept=".loxone,.LoxPlan,.LxPlan" hidden>'
        . '<button type="button" class="fm-btn fm-btn-sekundaer" id="fm-pcu-datei-knopf">' . $esc(FM\Lang::t('ms.projekt_custom_datei_waehlen')) . '</button>'
        . '<small>.loxone · .LoxPlan</small>'
        . '<b class="fm-pc-name" id="fm-pcu-name" hidden></b>'
        . '<div id="fm-pcu-fortschritt" class="fm-fortschritt" hidden><div class="fm-fortschritt-balken"></div></div>'
        . '</div>' . "\n";
    echo FM\Ui\Popup::karte('fm-projekt-custom-upload-modal', FM\Lang::t('ms.projekt_custom_hochladen'), $inhalt, '', array(
        'titelAttr' => ' id="fm-pcu-titel" data-titel-hochladen="' . $esc(FM\Lang::t('ms.projekt_custom_hochladen')) . '"'
            . ' data-titel-einchecken="' . $esc(FM\Lang::t('ms.projekt_custom_einchecken_titel')) . '"',
        'meldung' => FM\Ui\Popup::meldung(' id="fm-pcu-fehler"'),
    ));

    echo FM\Ui\Popup::formularKlein('fm-projekt-custom-umbenennen-modal', FM\Lang::t('ms.projekt_custom_bearbeiten'),
        array(
            array(FM\Lang::t('ms.projekt_custom_bearbeiten_name_feld'),
                '<input type="text" name="neuer_name" id="fm-pcr-name" maxlength="190" required data-pop-pflicht>', true),
            array(FM\Lang::t('ms.projekt_custom_bearbeiten_bemerkung_feld'),
                '<textarea name="bemerkung" id="fm-pcr-bemerkung" maxlength="2000" rows="3"></textarea>', false),
        ),
        FM\Lang::t('einstellungen.gemeinsam.speichern'), '',
        array(
            'formAttr' => ' method="post" action="projekt-custom.php" id="fm-pcr-form"',
            'versteckt' => '<input type="hidden" name="aktion" value="umbenennen">'
                . '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($siteId) . '">'
                . '<input type="hidden" name="msno" value="' . (string)$msno . '">'
                . '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">'
                . '<input type="hidden" name="id" id="fm-pcr-id" value="">',
            'submit' => 'fm-pcr-form',
            'geaendert' => true,
        ));

    echo FM\Ui\Popup::loeschabfrage('fm-projekt-custom-loeschen-modal', array(
        'titel' => FM\Lang::t('ms.projekt_custom_loeschen_titel'),
        'frage' => FM\Lang::t('loeschen.frage_projekt'),
        'knopf' => FM\Lang::t('ms.projekt_custom_endgueltig_loeschen_knopf'),
        'form' => array('action' => 'projekt-custom.php', 'felder' =>
            '<input type="hidden" name="aktion" value="loeschen">'
            . '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($siteId) . '">'
            . '<input type="hidden" name="msno" value="' . (string)$msno . '">'
            . '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">'
            . '<input type="hidden" name="id" id="fm-pcl-id" value="">'),
    ));
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    FM\Ui\Firmware::vorbereiten($pdo, $cfg);

    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $flash = FM\Ui\Layout::flashLesen($pdo);

    if (isset($_GET['site']) && isset($_GET['msno']) && is_numeric($_GET['msno'])) {
        $jetzt  = time();
        $geraet = ms_geraet_finden($pdo, (string)$_GET['site'], (int)$_GET['msno'], $jetzt);
        $tab    = isset($_GET['tab']) ? (string)$_GET['tab'] : 'uebersicht';

        if ($geraet !== null && !FM\Rollen::darfAmStandort($user, (string)$geraet['site_id'], 'betrachter', $pdo)) {
            $geraet = null;
        }

        if ($geraet === null) {
            FM\Ui\Layout::nichtGefunden($pdo, $cfg, $user, 'ms', $flash['konto']);
        }

        $uebersicht = ms_uebersicht_daten($pdo, $geraet, $jetzt);

        $meldungen = FM\Events::recentForMsno($pdo, $geraet['site_id'], $geraet['msno'], FM\Ui\Site::MELDUNGEN_LIMIT);
        $geraeteNamen = array($geraet['msno'] => $geraet['name']);

        $backups = FM\Ui\Site::backupsForMsno($pdo, $geraet['site_id'], $geraet['msno']);
        $projekt = FM\Ui\Site::projektForMsno($pdo, $geraet['site_id'], $geraet['msno']);
        $projektCustom = FM\Ui\Site::projektCustomForMsno($pdo, $geraet['site_id'], $geraet['msno']);

        $userAmStandort = $user;
        $userAmStandort['rolle'] = FM\Rollen::rolleAmStandort($user, (string)$geraet['site_id'], $pdo);

        $dokuModell = null;
        $dokuFehler = null;
        $dokuPartnerName = '';
        if (isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== '') {
            $dokuBs = new FM\BackupStore($cfg['storage_dir']);
            $dokuModell = FM\Ui\Dokumentation::modellFuerAnsicht($pdo, $dokuBs, $userAmStandort, $geraet['site_id'], $geraet['msno'], $dokuFehler);
            if ($dokuModell !== null) {
                $dokuPartnerName = FM\Ui\Dokumentation::partnername($pdo);
            }
        }

        $sid  = FM\Ui\Layout::sid();
        $csrf = FM\Ui\Layout::csrfToken($sid);
        $msg  = $flash['msg'];

        $msgAnzahl = $flash['n'];

        FM\Ui\Projekt::$hochgeladenName = $flash['name'];

        $art = 'system';
        $aktivRoh = FM\ChartFreigabe::aktiveZiele($pdo, $geraet['site_id'], (int)$geraet['msno'], $art);
        $metrikSchluessel = $geraet['ist_loxberry'] ? array('cpu', 'temp', 'ram') : array('cpu', 'temp', 'heap');
        $freigabeAktiv = array();
        foreach ($metrikSchluessel as $mk) {
            $freigabeAktiv[$mk] = isset($aktivRoh[$geraet['msno'] . '|' . $mk]);
        }

        $geraet['geraete_update'] = $geraet['ist_loxberry']
            ? FM\Ui\GeraeteUpdateUi::fuerSeite($pdo, $user,
                (new FM\Store($pdo))->siteById((string)$geraet['site_id'], (string)$geraet['geraet_id']), $csrf, (int)$geraet['msno'])
            : null;

        if ($projekt !== null) {
            $projekt['ablage'] = isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== ''
                ? FM\ProjektAblage::ablage(new FM\BackupStore($cfg['storage_dir']), (string)$geraet['site_id'], (int)$geraet['msno'], $projekt)
                : 'keine';
        }

        $stufeSeite = FM\Lizenz::stufeDesPartners($pdo);
        $geraet['tresor_ablage'] = array(
            'aktiv'  => FM\ProjektAblage::tresorAktiv($pdo, (string)$geraet['site_id']),

            'lizenz' => FM\Lizenz::hat($stufeSeite, 'tresor')
                || FM\Lizenz::hat($stufeSeite, 'projekt'),
            'ort'    => (string)$geraet['site_name'],
            'geraet' => (string)$geraet['name'],
        );
        $geraet['ms_tabs'] = FM\Ui\MsTabs::liste($pdo, (string)$geraet['site_id'], $jetzt);
        $geraet['fernwartung'] = $geraet['ist_loxberry']
            ? FM\Ui\FernwartungPopup::fuerSeite($pdo, $user, (string)$geraet['site_id'], $csrf, $jetzt, (int)$geraet['msno']) : null;
        ms_geraet_seite_rendern(
            $geraet, $uebersicht, $tab, $userAmStandort, $meldungen, $geraeteNamen, $csrf, $msg, $msgAnzahl,
            $flash['konto'], FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg),
            $backups, $projekt, $projektCustom, $dokuModell, $dokuPartnerName,
            FM\Lizenz::hat($stufeSeite, 'tresor'),
            FM\Lizenz::hat($stufeSeite, 'dokumentation'),
            FM\Lizenz::hat($stufeSeite, 'projekt'),
            FM\Chart::erlaubt($stufeSeite),
            FM\Lizenz::hat($stufeSeite, 'alarme'),
            FM\Lizenz::hat($stufeSeite, 'projekt_eigene'),
            FM\Ui\ElementBanner::html($pdo, $cfg, $user, $csrf),
            $freigabeAktiv,
            FM\Dashboard::erlaubt($stufeSeite),
            FM\Schema::erlaubt($stufeSeite),
            $dokuFehler
        );
        exit;
    }

    $now  = time();
    $rows = FM\Ui\Miniservers::rows($pdo, $now, FM\Rollen::standorteVon($user, $pdo));

    $kartenPunkte = array();
    foreach ($rows as $r) {
        if ($r['lat'] === null || $r['lon'] === null) {
            continue;
        }
        $tooltip = '<strong>' . FM\Ui\Layout::esc($r['name']) . '</strong><br>'
            . FM\Lang::t('fleet.spalte_standort') . ': ' . FM\Ui\Layout::esc($r['site_name']) . '<br>'
            . FM\Lang::t('common.label_zustand') . ': ' . FM\Ui\Layout::esc(ms_zustand_label($r['zustand'])) . '<br>'
            . FM\Lang::t('ms.spalte_seriennummer') . ': ' . FM\Ui\Layout::esc($r['serial']) . '<br>'
            . FM\Lang::t('ms.spalte_firmware') . ': ' . FM\Ui\Firmware::html((string)$r['firmware']) . '<br>'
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
    $sortRichtung  = isset($_GET['dir']) ? ((string)$_GET['dir'] === 'desc' ? 'desc' : 'asc') : 'asc';

    $zaehlung = array('ok' => 0, 'warn' => 0, 'error' => 0, 'info' => 0);
    foreach ($rows as $r) {
        $zaehlung[$r['zustand']]++;
    }

    $rows = FM\Ui\Miniservers::filtern($rows, $zustandFilter);
    $rows = FM\Ui\Miniservers::sortieren($rows, $sortSpalte, $sortRichtung);

    $extraHead = '<link rel="stylesheet" href="assets/leaflet-1.9.4.css">' . "\n";
    echo FM\Ui\Layout::head(
        FM\Lang::t('nav.miniserver'), 'miniserver', $user, $extraHead, array(), true, $flash['konto'],
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg), false,
        FM\Ui\ElementBanner::html($pdo, $cfg, $user, FM\Ui\Layout::csrfToken(
            FM\Ui\Layout::sid()
        ))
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

    echo '<form method="get" action="miniserver.php" class="fm-form-row fm-filter-zeile">' . "\n";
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

    echo '<div class="fm-tabelle-wrap">' . "\n";
    echo '<table class="fm-table" id="miniserver-tabelle">' . "\n<thead><tr>\n";
    echo '<th>' . ms_sort_link('zustand', FM\Lang::t('common.label_zustand'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . ms_sort_link('name', FM\Lang::t('ms.spalte_miniserver'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-msno fm-num">' . ms_sort_link('msno', FM\Lang::t('site.spalte_ms_nummer'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . ms_sort_link('site_name', FM\Lang::t('fleet.spalte_standort'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-serial">' . ms_sort_link('serial', FM\Lang::t('ms.spalte_seriennummer'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-firmware">' . ms_sort_link('firmware', FM\Lang::t('ms.spalte_firmware'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-projekt">' . ms_sort_link('project', FM\Lang::t('ms.spalte_projekt'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . ms_sort_link('last_seen', FM\Lang::t('common.zuletzt_gesehen'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '</tr></thead>' . "\n<tbody>\n";

    if (empty($rows)) {
        $schluessel = ($zustandFilter !== '') ? 'ms.keine_miniserver_gefiltert' : 'ms.keine_miniserver';
        echo '<tr><td colspan="8">' . FM\Ui\Layout::esc(FM\Lang::t($schluessel)) . '</td></tr>' . "\n";
    }

    foreach ($rows as $r) {
        echo ms_liste_zeile_html($r);
    }

    echo '</tbody></table>' . "\n";
    echo '</div>' . "\n";
    echo '</div>' . "\n";

    echo '<script src="assets/leaflet-1.9.4.js"></script>' . "\n";
    echo '<script src="assets/fm-karte.js?v=' . FM\Ui\Layout::assetVersion('fm-karte.js') . '"></script>' . "\n";

    echo FM\Ui\Layout::foot();
    exit;
}
