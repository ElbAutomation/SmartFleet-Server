<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen', 'Events', 'Metrics', 'BackupStore', 'B64', 'Ed', 'Lizenz', 'Audit', 'Vault') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Ui/Fleet.php';
require_once __DIR__ . '/../lib/Ui/Site.php';
require_once __DIR__ . '/../lib/Ui/Meldungen.php';
require_once __DIR__ . '/../lib/Ui/Backups.php';
require_once __DIR__ . '/../lib/Ui/Projekt.php';
require_once __DIR__ . '/../lib/Ui/Dokumentation.php';
require_once __DIR__ . '/../lib/Ui/VaultApi.php';
require_once __DIR__ . '/../lib/Ui/VaultPanel.php';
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

function ms_geraet_finden(PDO $pdo, string $siteId, int $msno, int $now): ?array
{
    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return null;
    }

    if ($msno === 0) {

        $name = FM\Ui\Miniservers::loxberryName($site);

        $lastSeen = ($site['last_seen'] !== null) ? (int)$site['last_seen'] : null;
        return array(
            'site_id'      => $siteId,
            'site_name'    => (string)$site['name'],
            'msno'         => 0,
            'name'         => (string)$name,
            'ist_loxberry' => true,
            'last_seen'    => $lastSeen,
            'alter_s'      => ($lastSeen !== null) ? ($now - $lastSeen) : null,

            'loxberry_version' => isset($site['loxberry_version']) ? (string)$site['loxberry_version'] : '',
            'loxberry_id'       => isset($site['loxberry_id']) ? (string)$site['loxberry_id'] : '',
        );
    }

    foreach ($store->miniservers($siteId) as $m) {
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

function ms_status_gruende_text(string $zustand, ?int $alterS, bool $reachable, int $fehlerN, int $warnN): string
{
    if ($zustand === 'ok') {
        return '';
    }
    if ($zustand === 'info') {
        return FM\Lang::t('site.grund_info');
    }
    $texte = array();
    if ($alterS !== null && $alterS > FM\Ui\Fleet::STALE_S) {
        $texte[] = FM\Lang::t('site.grund_heartbeat');
    } elseif (!$reachable) {
        $texte[] = FM\Lang::t('site.grund_nicht_erreichbar');
    }
    if ($fehlerN > 0) {
        $texte[] = FM\Lang::t('fleet.grund_fehler', $fehlerN);
    }
    if ($warnN > 0) {
        $texte[] = FM\Lang::t('fleet.grund_warn_meldung', $warnN);
    }
    return implode("\n", $texte);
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
        $zustand = FM\Ui\Miniservers::zustand($geraet['last_seen'], $geraet['alter_s'], $reachable);

        $schwereJeMsno = FM\Events::schwereJeMsno($pdo, $siteId);
        if (isset($schwereJeMsno[0])) {
            $zustand = FM\Ui\Miniservers::schlechterer($zustand, $schwereJeMsno[0]);
        }
        $anzahlJeMsno = FM\Events::anzahlJeMsno($pdo, $siteId);
        $anzahl = isset($anzahlJeMsno[0]) ? $anzahlJeMsno[0] : array('error' => 0, 'warn' => 0);
        $gruende = ms_status_gruende_text($zustand, $geraet['alter_s'], $reachable, $anzahl['error'], $anzahl['warn']);

        $live = FM\Metrics::live($pdo, $siteId);
        $v = isset($live['lb'][0]) ? $live['lb'][0] : array();

        return array(
            'status'        => array('zustand' => $zustand, 'gruende' => $gruende),
            'werte'         => FM\Metrics::loxberryWerte($v),
            'load'          => FM\Metrics::loxberryLoadWerte($v),
            'verlauf'       => lb_verlauf_daten($pdo, $siteId, $now),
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

    return array(
        'status'        => array('zustand' => $zustand, 'gruende' => $gruende),
        'werte'         => ms_werte_aus_live($v),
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

function lb_verlauf_daten(PDO $pdo, string $siteId, int $now): array
{
    $von = $now - FM\Metrics::RETENTION[300];
    $reihe = function (string $mkey) use ($pdo, $siteId, $von, $now) {
        $rows = FM\Metrics::historie($pdo, $siteId, 0, $mkey, 300, $von, $now, 'lb');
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
            . FM\Ui\Layout::esc($k) . ': ' . FM\Ui\Layout::esc(number_format($werte[$i], 2, ',', '.')) . '</span>' . "\n";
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
    string $zoneKlasse, bool $hatDaten, string $vollbildUrl, string $legendeHtml = ''
): void {
    echo '<div class="fm-verlauf-tile">' . "\n";
    echo '<div class="fm-verlauf-kopf">' . "\n";
    echo '<span class="fm-verlauf-label">' . FM\Ui\Layout::esc($label) . '</span>' . "\n";
    if ($badgeWert !== null) {
        $klasseAttr = $zoneKlasse !== '' ? ' fm-verlauf-wert-' . $zoneKlasse : '';
        echo '<span class="fm-verlauf-wert' . $klasseAttr . '">'
            . FM\Ui\Layout::esc(number_format($badgeWert, $nachkommastellen, ',', '.')) . $einheit . '</span>' . "\n";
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
    echo '</div>' . "\n";
}

function ms_uebersicht_verlauf_rendern(array $geraet, ?array $verlauf, ?array $werte): void
{
    if ($verlauf === null || $werte === null) {
        return;
    }

    $urlBasis = 'chart.php?' . http_build_query(array('site' => $geraet['site_id'], 'msno' => $geraet['msno']));
    $grenzenCpu  = FM\Metrics::GERAETE_GRENZEN['cpu'];
    $grenzenTemp = FM\Metrics::GERAETE_GRENZEN['temp'];
    $grenzenSp   = FM\Metrics::GERAETE_GRENZEN['speicher'];

    echo '<div class="fm-verlauf-row">' . "\n";

    ms_verlauf_kachel_rendern(
        'fm-verlauf-cpu', FM\Lang::t('ms.verlauf_cpu_label'), $werte['cpu'], 0, ' %',
        ms_verlauf_zone_klasse($werte['cpu'], $grenzenCpu), !empty($verlauf['cpu']),
        $urlBasis . '&metrik=cpu'
    );

    $tempLegende = '<div class="fm-verlauf-legende">'
        . '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-primaer"></i>' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_temp_cpu')) . '</span>'
        . '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-sekundaer"></i>' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_temp_stm32')) . '</span>'
        . '</div>' . "\n";
    ms_verlauf_kachel_rendern(
        'fm-verlauf-temp', FM\Lang::t('ms.verlauf_temp_label'), $werte['temp'], 0, ' °C',
        ms_verlauf_zone_klasse($werte['temp'], $grenzenTemp), (!empty($verlauf['temp_cpu']) || !empty($verlauf['temp_stm32'])),
        $urlBasis . '&metrik=temp', $tempLegende
    );

    ms_verlauf_kachel_rendern(
        'fm-verlauf-heap', FM\Lang::t('ms.verlauf_heap_label'), $werte['speicher_mb'], 1, ' MB',
        ms_verlauf_zone_klasse($werte['speicher_pct'], $grenzenSp), !empty($verlauf['heap_mb']),
        $urlBasis . '&metrik=heap'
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

function lb_uebersicht_verlauf_rendern(array $geraet, ?array $verlauf, ?array $werte): void
{
    if ($verlauf === null || $werte === null) {
        return;
    }

    $urlBasis = 'chart.php?' . http_build_query(array('site' => $geraet['site_id'], 'msno' => $geraet['msno']));
    $grenzenCpu  = FM\Metrics::GERAETE_GRENZEN['cpu'];
    $grenzenTemp = FM\Metrics::GERAETE_GRENZEN['temp'];
    $grenzenRam  = FM\Metrics::GERAETE_GRENZEN['speicher'];

    echo '<div class="fm-verlauf-row">' . "\n";

    ms_verlauf_kachel_rendern(
        'fm-verlauf-cpu', FM\Lang::t('ms.verlauf_cpu_label'), $werte['cpu'], 0, ' %',
        ms_verlauf_zone_klasse($werte['cpu'], $grenzenCpu), !empty($verlauf['cpu']),
        $urlBasis . '&metrik=cpu'
    );

    ms_verlauf_kachel_rendern(
        'fm-verlauf-temp', FM\Lang::t('ms.chart_temp_label'), $werte['temp'], 0, ' °C',
        ms_verlauf_zone_klasse($werte['temp'], $grenzenTemp), !empty($verlauf['temp']),
        $urlBasis . '&metrik=temp'
    );

    ms_verlauf_kachel_rendern(
        'fm-verlauf-ram', FM\Lang::t('ms.verlauf_ram_label'), $werte['ram_pct'], 0, ' %',
        ms_verlauf_zone_klasse($werte['ram_pct'], $grenzenRam), !empty($verlauf['ram']),
        $urlBasis . '&metrik=ram'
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

function ms_uebersicht_statusbox_rendern(array $geraet, array $status, array $metaZeilen): void
{
    $titleAttr = ($status['gruende'] !== '') ? ' title="' . FM\Ui\Layout::esc($status['gruende']) . '"' : '';
    echo '<div class="fm-systemstatus fm-systemstatus-' . $status['zustand'] . '"' . $titleAttr . '>' . "\n";
    $typDatei = $geraet['ist_loxberry'] ? 'device-loxberry' : 'device-miniserver';
    $typLabel = $geraet['ist_loxberry']
        ? FM\Lang::t('common.geraetetyp_loxberry')
        : FM\Lang::t('common.geraetetyp_miniserver');
    echo '<span class="fm-systemstatus-typicon" title="' . FM\Ui\Layout::esc($typLabel) . '">'
        . FM\Ui\Layout::deviceIconSvg($typDatei, 56) . '</span>' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc(FM\Lang::t('common.label_zustand')) . '</div>' . "\n";
    echo '<div class="fm-systemstatus-mitte">' . "\n";
    echo '<span class="fm-systemstatus-icon" aria-hidden="true">' . ms_tile_icon($status['zustand']) . '</span>' . "\n";
    echo '<span class="fm-systemstatus-text">' . FM\Ui\Layout::esc(ms_zustand_label($status['zustand'])) . '</span>' . "\n";
    echo '<div class="fm-systemstatus-meta">' . "\n";
    foreach ($metaZeilen as $z) {
        echo '<p>' . FM\Ui\Layout::esc($z[0]) . ': <strong>' . FM\Ui\Layout::esc($z[1]) . '</strong></p>' . "\n";
    }
    echo '</div>' . "\n";
    echo '</div>' . "\n";
    echo '</div>' . "\n";
}

function ms_uebersicht_miniserver_rendern(array $geraet, array $uebersicht): void
{
    $status = $uebersicht['status'];
    $werte  = $uebersicht['werte'];

    echo '<div class="fm-geraet-uebersicht-grid">' . "\n";

    ms_uebersicht_statusbox_rendern($geraet, $status, array(
        array(FM\Lang::t('ms.spalte_firmware'), $geraet['firmware'] !== '' ? $geraet['firmware'] : '-'),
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

    ms_uebersicht_verlauf_rendern($geraet, $uebersicht['verlauf'], $werte);
    echo '<script type="application/json" id="fm-uebersicht-verlauf">'
        . json_encode(ms_uebersicht_verlauf_json($uebersicht['verlauf']), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    ms_devicebaum_rendern($uebersicht['devicetree'], $uebersicht['devicetree_at'], $uebersicht['reachable']);
}

function ms_loxberry_id_kurz(string $id): string
{
    if ($id === '') {
        return '-';
    }
    return (strlen($id) > 9) ? substr($id, 0, 9) . '...' : $id;
}

function ms_uebersicht_loxberry_rendern(array $geraet, array $uebersicht): void
{
    $status = $uebersicht['status'];
    $werte  = $uebersicht['werte'];

    echo '<div class="fm-geraet-uebersicht-grid">' . "\n";

    ms_uebersicht_statusbox_rendern($geraet, $status, array(
        array(FM\Lang::t('ms.spalte_version'), $geraet['loxberry_version'] !== '' ? $geraet['loxberry_version'] : '-'),
        array(FM\Lang::t('ms.spalte_seriennummer'), ms_loxberry_id_kurz($geraet['loxberry_id'])),
        array(FM\Lang::t('common.zuletzt_gesehen'), ms_alter_text($geraet['alter_s'])),
    ));

    ms_uebersicht_chart_box('fm-chart-cpu', FM\Lang::t('ms.chart_cpu_label'), $werte['cpu']);
    ms_uebersicht_chart_box('fm-chart-temp', FM\Lang::t('ms.chart_temp_label'), $werte['temp']);
    ms_uebersicht_chart_box('fm-chart-speicher', FM\Lang::t('ms.chart_speicher_label'), $werte['ram_pct']);
    $loadKategorien = array(FM\Lang::t('ms.load_1min'), FM\Lang::t('ms.load_5min'), FM\Lang::t('ms.load_15min'));
    ms_uebersicht_load_chart_box('fm-chart-load', FM\Lang::t('ms.chart_load_label'), $uebersicht['load'], $loadKategorien);

    echo '<script type="application/json" id="fm-uebersicht-gauges">'
        . json_encode(ms_uebersicht_loxberry_charts_daten($werte, $uebersicht['load']), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    echo '</div>' . "\n";

    lb_uebersicht_verlauf_rendern($geraet, $uebersicht['verlauf'], $werte);
    echo '<script type="application/json" id="fm-uebersicht-verlauf">'
        . json_encode(lb_uebersicht_verlauf_json($uebersicht['verlauf']), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
}

function ms_uebersicht_rendern(array $geraet, array $uebersicht): void
{
    if ($geraet['ist_loxberry']) {
        ms_uebersicht_loxberry_rendern($geraet, $uebersicht);
        return;
    }
    ms_uebersicht_miniserver_rendern($geraet, $uebersicht);
}

function ms_uebersicht_charts_daten(array $werte): array
{
    $grenzenCpu      = FM\Metrics::GERAETE_GRENZEN['cpu'];
    $grenzenSpeicher = FM\Metrics::GERAETE_GRENZEN['speicher'];
    $grenzenTemp     = FM\Metrics::GERAETE_GRENZEN['temp'];
    $grenzenBus      = FM\Metrics::GERAETE_GRENZEN['bus'];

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
    bool $projektErlaubt = true
): void {

    $reiter = array(
        'uebersicht'   => FM\Lang::t('ms.reiter_uebersicht'),
        'systemstatus' => FM\Lang::t('ms.reiter_systemstatus'),
        'charts'       => FM\Lang::t('ms.reiter_charts'),
        'backup'       => FM\Lang::t('ms.reiter_backup'),
        'projekt'      => FM\Lang::t('ms.reiter_projekt'),
        'dokumentation' => FM\Lang::t('ms.reiter_dokumentation'),
    );
    if (!FM\Rollen::darf($user, 'betrachter_backup')) {
        unset($reiter['backup']);
    }

    if ((int)$geraet['msno'] === 0) {
        unset($reiter['charts'], $reiter['projekt'], $reiter['dokumentation']);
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
        FM\Lang::t('ms.geraet_seite_titel', $geraet['name']), 'miniserver', $user, '', $breadcrumb, false,
        $kontoFlash, $remoteSupportAktiv, $securityCfg
    );

    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-titelzeile">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc($geraet['name']) . '</div>' . "\n";

    if (!$geraet['ist_loxberry']) {
        $mac = ms_deep_link_mac($geraet['serial']);
        if ($mac !== '') {
            $externIcon = ms_extern_icon_svg();
            echo '<div class="fm-geraet-links">' . "\n";
            echo '<a class="fm-btn fm-btn-sekundaer fm-btn-geraet-link" href="' . FM\Ui\Layout::esc('loxone://ms?mac=' . $mac) . '">'
                . $externIcon . FM\Ui\Layout::esc(FM\Lang::t('ms.link_loxoneapp')) . '</a>' . "\n";
            echo '<a class="fm-btn fm-btn-sekundaer fm-btn-geraet-link" href="' . FM\Ui\Layout::esc('loxoneconfig.document://connect/' . $mac) . '">'
                . $externIcon . FM\Ui\Layout::esc(FM\Lang::t('ms.link_loxoneconfig')) . '</a>' . "\n";
            echo '</div>' . "\n";
        }
    }
    echo '</div>' . "\n";
    echo '<p>' . FM\Lang::t('common.zuletzt_gesehen') . ': ' . FM\Ui\Layout::esc(ms_alter_text($geraet['alter_s'])) . '</p>' . "\n";

    $banner = FM\Ui\Meldungen::banner($msg, $msgAnzahl);
    if ($banner['text'] === '') {
        $banner = FM\Ui\Projekt::bannerCustom($msg);
    }
    if ($banner['text'] !== '') {
        echo '<div class="fm-banner ' . $banner['klasse'] . '">' . FM\Ui\Layout::esc($banner['text']) . '</div>' . "\n";
    }

    echo '<div class="fm-tabs">' . "\n";
    foreach ($reiter as $key => $label) {
        $klasse = 'fm-tab' . ($key === $tab ? ' fm-tab-active' : '');
        echo '<button type="button" class="' . $klasse . '" data-tab="' . FM\Ui\Layout::esc($key) . '">'
            . FM\Ui\Layout::esc($label) . '</button>' . "\n";
    }
    echo '</div>' . "\n";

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
        } elseif ($key === 'uebersicht') {
            ms_uebersicht_rendern($geraet, $uebersicht);
        } elseif ($key === 'systemstatus') {

            FM\Ui\Meldungen::rendern(
                $meldungen, $geraet['site_id'], $geraeteNamen, $user, $csrf,
                array('seite' => 'miniserver', 'msno' => $geraet['msno'])
            );
        } elseif ($key === 'backup') {

            FM\Ui\Backups::rendern($backups, $geraeteNamen);
        } elseif ($key === 'projekt') {
            FM\Ui\Projekt::rendern($projekt, $geraet['site_id'], $geraet['msno'], $projektCustom, $user['rolle'], $csrf,
                isset($user['id']) && is_numeric($user['id']) ? (int)$user['id'] : 0);
            if (FM\Rollen::darf($user, 'administrator')) {
                ms_projekt_custom_popups_rendern($geraet['site_id'], $geraet['msno'], $csrf);
            }
        } elseif ($key === 'dokumentation') {
            FM\Ui\Dokumentation::rendern($projekt, $dokuModell, $dokuPartnerName, $geraet['site_id'], $geraet['msno']);
        }
        echo '</div>' . "\n";
    }

    echo '</div>' . "\n";

    echo '<script src="assets/echarts-5.6.0.min.js"></script>' . "\n";
    echo '<script src="assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";

    if (FM\Rollen::darf($user, 'administrator') && $projektErlaubt) {
        echo '<script src="assets/fm-projekt-custom.js?v=' . FM\Ui\Layout::assetVersion('fm-projekt-custom.js') . '"></script>' . "\n";
    }
    if ($tresorSichtbar && FM\Rollen::darf($user, 'betrachter_backup')) {
        FM\Ui\VaultPanel::skripte();
    }

    echo FM\Ui\Layout::foot();
}

function ms_projekt_custom_popups_rendern(string $siteId, int $msno, string $csrf): void
{
    echo '<div class="fm-modal-overlay" id="fm-projekt-custom-upload-modal" hidden>' . "\n";
    echo '<div class="fm-modal-karte" role="dialog" aria-modal="true">' . "\n";
    echo '<button type="button" class="fm-modal-schliessen" data-modal-schliessen '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('kopf.schliessen')) . '"></button>' . "\n";

    echo '<h3 class="fm-modal-titel" id="fm-pcu-titel" '
        . 'data-titel-hochladen="' . FM\Ui\Layout::esc(FM\Lang::t('ms.projekt_custom_hochladen')) . '" '
        . 'data-titel-einchecken="' . FM\Ui\Layout::esc(FM\Lang::t('ms.projekt_custom_einchecken_titel')) . '">'
        . FM\Ui\Layout::esc(FM\Lang::t('ms.projekt_custom_hochladen')) . '</h3>' . "\n";
    echo '<p class="fm-form-help" id="fm-pcu-einchecken-hinweis" hidden>'
        . FM\Ui\Layout::esc(FM\Lang::t('ms.projekt_custom_einchecken_hinweis')) . '</p>' . "\n";
    echo '<input type="hidden" id="fm-pcu-site" value="' . FM\Ui\Layout::esc($siteId) . '">' . "\n";
    echo '<input type="hidden" id="fm-pcu-msno" value="' . (string)$msno . '">' . "\n";
    echo '<input type="hidden" id="fm-pcu-checkin-fuer" value="">' . "\n";
    echo '<input type="hidden" id="fm-pcu-csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
    echo '<div id="fm-pcu-dropzone" class="fm-dropzone" tabindex="0">' . "\n";
    echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.projekt_custom_upload_hinweis')) . '</p>' . "\n";
    echo '<input type="file" id="fm-pcu-datei" accept=".loxone,.LoxPlan,.LxPlan" hidden>' . "\n";
    echo '<button type="button" class="fm-btn fm-btn-sekundaer" id="fm-pcu-datei-knopf">'
        . FM\Ui\Layout::esc(FM\Lang::t('ms.projekt_custom_datei_waehlen')) . '</button>' . "\n";
    echo '</div>' . "\n";
    echo '<div id="fm-pcu-fortschritt" class="fm-fortschritt" hidden><div class="fm-fortschritt-balken"></div></div>' . "\n";
    echo '<p id="fm-pcu-fehler" class="fm-banner fm-banner-danger" hidden></p>' . "\n";
    echo '</div></div>' . "\n";

    echo '<div class="fm-modal-overlay" id="fm-projekt-custom-umbenennen-modal" hidden>' . "\n";
    echo '<div class="fm-modal-karte" role="dialog" aria-modal="true">' . "\n";
    echo '<button type="button" class="fm-modal-schliessen" data-modal-schliessen '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('kopf.schliessen')) . '"></button>' . "\n";
    echo '<h3 class="fm-modal-titel">' . FM\Ui\Layout::esc(FM\Lang::t('ms.projekt_custom_bearbeiten')) . '</h3>' . "\n";
    echo '<form method="post" action="projekt-custom.php">' . "\n";
    echo '<input type="hidden" name="aktion" value="umbenennen">' . "\n";
    echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($siteId) . '">' . "\n";
    echo '<input type="hidden" name="msno" value="' . (string)$msno . '">' . "\n";
    echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
    echo '<input type="hidden" name="id" id="fm-pcr-id" value="">' . "\n";
    echo '<label for="fm-pcr-name">' . FM\Ui\Layout::esc(FM\Lang::t('ms.projekt_custom_bearbeiten_name_feld')) . '</label>' . "\n";
    echo '<input type="text" name="neuer_name" id="fm-pcr-name" maxlength="190" required>' . "\n";
    echo '<label for="fm-pcr-bemerkung">' . FM\Ui\Layout::esc(FM\Lang::t('ms.projekt_custom_bearbeiten_bemerkung_feld')) . '</label>' . "\n";
    echo '<textarea name="bemerkung" id="fm-pcr-bemerkung" maxlength="2000" rows="3"></textarea>' . "\n";
    echo '<div class="fm-modal-aktionen">' . "\n";
    echo '<button type="submit" class="fm-modal-aktion-zeile">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>' . "\n";
    echo '<button type="button" class="fm-modal-aktion-zeile" data-modal-schliessen>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.abbrechen')) . '</button>' . "\n";
    echo '</div></form></div></div>' . "\n";

    echo '<div class="fm-modal-overlay" id="fm-projekt-custom-loeschen-modal" hidden>' . "\n";
    echo '<div class="fm-modal-karte" role="dialog" aria-modal="true">' . "\n";
    echo '<button type="button" class="fm-modal-schliessen" data-modal-schliessen '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('kopf.schliessen')) . '"></button>' . "\n";
    echo '<h3 class="fm-modal-titel">' . FM\Ui\Layout::esc(FM\Lang::t('ms.projekt_custom_loeschen_titel')) . '</h3>' . "\n";
    echo '<p class="fm-modal-beschreibung" id="fm-pcl-text"></p>' . "\n";
    echo '<div class="fm-modal-aktionen">' . "\n";
    echo '<form method="post" action="projekt-custom.php">' . "\n";
    echo '<input type="hidden" name="aktion" value="loeschen">' . "\n";
    echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($siteId) . '">' . "\n";
    echo '<input type="hidden" name="msno" value="' . (string)$msno . '">' . "\n";
    echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
    echo '<input type="hidden" name="id" id="fm-pcl-id" value="">' . "\n";
    echo '<button type="submit" class="fm-modal-aktion-zeile fm-modal-aktion-loeschen">' . FM\Ui\Layout::esc(FM\Lang::t('ms.projekt_custom_endgueltig_loeschen_knopf')) . '</button>' . "\n";
    echo '</form>' . "\n";
    echo '<button type="button" class="fm-modal-aktion-zeile" data-modal-schliessen>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.abbrechen')) . '</button>' . "\n";
    echo '</div></div></div>' . "\n";
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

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
            http_response_code(404);
            echo FM\Ui\Layout::head(FM\Lang::t('ms.nicht_gefunden_titel'), 'miniserver', $user, '', array(
                array('label' => FM\Lang::t('nav.miniserver'), 'href' => 'miniserver.php'),
                array('label' => FM\Lang::t('ms.unbekannt')),
            ), false, $flash['konto'], FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg));
            echo '<div class="fm-card"><div class="fm-banner fm-banner-danger">' . FM\Ui\Layout::esc(FM\Lang::t('ms.ist_unbekannt')) . '</div>'
                . '<p><a href="miniserver.php">' . FM\Ui\Layout::esc(FM\Lang::t('ms.zurueck_zur_uebersicht')) . '</a></p></div>' . "\n";
            echo FM\Ui\Layout::foot();
            exit;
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
        $dokuPartnerName = '';
        if (isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== '') {
            $dokuBs = new FM\BackupStore($cfg['storage_dir']);
            $dokuModell = FM\Ui\Dokumentation::modellFuerAnsicht($pdo, $dokuBs, $userAmStandort, $geraet['site_id'], $geraet['msno']);
            if ($dokuModell !== null) {
                $dokuPartnerName = FM\Ui\Dokumentation::partnername($pdo);
            }
        }

        $sid  = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
        $csrf = FM\Ui\Layout::csrfToken($sid);
        $msg  = $flash['msg'];

        $msgAnzahl = $flash['n'];

        ms_geraet_seite_rendern(
            $geraet, $uebersicht, $tab, $userAmStandort, $meldungen, $geraeteNamen, $csrf, $msg, $msgAnzahl,
            $flash['konto'], FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg),
            $backups, $projekt, $projektCustom, $dokuModell, $dokuPartnerName,
            FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), 'tresor'),
            FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), 'dokumentation'),
            FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), 'projekt')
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
            . FM\Lang::t('ms.spalte_firmware') . ': ' . FM\Ui\Layout::esc($r['firmware']) . '<br>'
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
        FM\Lang::t('nav.miniserver'), 'miniserver', $user, $extraHead, array(), true, $flash['konto'],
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
        echo '<tr>' . "\n";
        echo '<td><span class="fm-badge ' . ms_badge_klasse($r['zustand']) . '">'
            . FM\Ui\Layout::esc(ms_zustand_label($r['zustand'])) . '</span></td>' . "\n";

        echo '<td><a href="' . FM\Ui\Layout::esc(FM\Ui\Miniservers::geraetUrl($r['site_id'], $r['msno'])) . '">'
            . FM\Ui\Layout::esc($r['name']) . '</a></td>' . "\n";

        echo '<td class="fm-col-msno fm-num">' . (int)$r['msno'] . '</td>' . "\n";

        echo '<td><a href="site.php?' . FM\Ui\Layout::esc(http_build_query(array('id' => $r['site_id']))) . '">'
            . FM\Ui\Layout::esc($r['site_name']) . '</a></td>' . "\n";
        echo '<td class="fm-col-serial">' . FM\Ui\Layout::esc($r['serial']) . '</td>' . "\n";
        echo '<td class="fm-col-firmware">' . FM\Ui\Layout::esc($r['firmware']) . '</td>' . "\n";
        echo '<td class="fm-col-projekt">' . FM\Ui\Layout::esc($r['project']) . '</td>' . "\n";
        echo '<td>' . FM\Ui\Layout::esc(ms_alter_text($r['alter_s'])) . '</td>' . "\n";
        echo '</tr>' . "\n";
    }

    echo '</tbody></table>' . "\n";
    echo '</div>' . "\n";
    echo '</div>' . "\n";

    echo '<script src="assets/leaflet-1.9.4.js"></script>' . "\n";
    echo '<script src="assets/fm-karte.js?v=' . FM\Ui\Layout::assetVersion('fm-karte.js') . '"></script>' . "\n";

    echo FM\Ui\Layout::foot();
    exit;
}
