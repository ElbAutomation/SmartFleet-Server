<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Metrics', 'Events', 'Rollen', 'BackupStore', 'Storage') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Site.php';
require_once __DIR__ . '/../lib/Ui/Fleet.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Lang.php';

function site_alter_text(?int $sekunden): string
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

function site_zeitpunkt_text(?int $ts): string
{
    if ($ts === null) {
        return '-';
    }
    return FM\Ui\Layout::zeit($ts);
}

function site_meldung_titel_teile(string $msg): array
{
    $pos = strpos($msg, ':');
    if ($pos === false) {
        return array('titel' => $msg, 'untertitel' => '');
    }
    return array(
        'titel'      => trim(substr($msg, 0, $pos)),
        'untertitel' => trim(substr($msg, $pos + 1)),
    );
}

function site_zeitplan_parse(?string $cron): array
{
    $leer = array('aktiv' => false, 'uhrzeit' => '', 'wochentage' => array());
    if ($cron === null || $cron === '') {
        return $leer;
    }
    $teile = preg_split('/\s+/', trim($cron));
    if ($teile === false || count($teile) !== 5) {
        return $leer;
    }
    list($min, $std, $tag, $mon, $wtag) = $teile;
    if (!ctype_digit($min) || (int)$min > 59 || !ctype_digit($std) || (int)$std > 23) {
        return $leer;
    }
    if ($tag !== '*' || $mon !== '*') {
        return $leer;
    }

    $namenNachZahl = array(0 => 'sun', 1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat');
    $wochentage = array();
    if ($wtag !== '*') {
        foreach (explode(',', $wtag) as $w) {
            if (!ctype_digit($w) || !isset($namenNachZahl[(int)$w])) {
                return $leer;
            }
            $wochentage[$namenNachZahl[(int)$w]] = true;
        }
    }

    return array(
        'aktiv'      => true,
        'uhrzeit'    => sprintf('%02d:%02d', (int)$std, (int)$min),
        'wochentage' => $wochentage,
    );
}

function site_storage_vorbelegung(?int $limitBytes): array
{
    if ($limitBytes === null || $limitBytes <= 0) {
        return array('', 'GB');
    }
    $gb = 1024 * 1024 * 1024;
    $mb = 1024 * 1024;
    if ($limitBytes % $gb === 0) {
        return array((string)((int)($limitBytes / $gb)), 'GB');
    }
    return array((string)round($limitBytes / $mb, 3), 'MB');
}

function site_storage_unterhalb_html(int $belegt, ?int $limitBytes, bool $mitLeerHinweis): string
{
    $html = '';
    if ($mitLeerHinweis) {
        $html .= '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.speicher_leer_hinweis')) . '</span>' . "\n";
    }
    if ($limitBytes === null || $limitBytes <= 0) {
        $html .= '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t(
            'site.speicher_belegt_unbegrenzt', FM\Ui\Layout::groesse($belegt)
        )) . '</span>' . "\n";
        return $html;
    }
    $prozent = min(100.0, max(0.0, ($belegt / $limitBytes) * 100.0));
    $klasse = 'fm-meter-bar';
    if ($prozent >= (100.0 - FM\Storage::ERROR_FREI_PROZENT)) {
        $klasse .= ' fm-meter-danger';
    } elseif ($prozent >= (100.0 - FM\Storage::WARN_FREI_PROZENT)) {
        $klasse .= ' fm-meter-warn';
    }
    $html .= '<div class="fm-meter"><div class="' . $klasse . '" style="width:'
        . FM\Ui\Layout::esc(sprintf('%.1f', $prozent)) . '%"></div></div>' . "\n";
    $html .= '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t(
        'site.speicher_balken_text', FM\Ui\Layout::groesse($belegt), FM\Ui\Layout::groesse($limitBytes)
    )) . '</span>' . "\n";
    return $html;
}

function site_geraet_name(int $msno, array $namen): string
{
    return isset($namen[$msno]) ? $namen[$msno] : FM\Lang::t('site.geraet_unbekannt', $msno);
}

function site_quelle_label(string $src): string
{
    static $kanal = array(
        'ms_message'     => 'site.quelle_ms_message',
        'backup'         => 'site.quelle_backup',
        'enroll_rebind'  => 'site.quelle_enroll_rebind',
        'tunnel_url'     => 'site.quelle_tunnel',
        'tunnel_closed'  => 'site.quelle_tunnel',
        'healthcheck'    => 'site.quelle_healthcheck',
        'storage'        => 'site.quelle_storage',
        FM\Metrics::EVENT_SRC_CPU      => 'site.quelle_ms_cpu',
        FM\Metrics::EVENT_SRC_SPEICHER => 'site.quelle_ms_speicher',
        FM\Metrics::EVENT_SRC_TEMP     => 'site.quelle_ms_temp',
    );
    return isset($kanal[$src]) ? FM\Lang::t($kanal[$src]) : $src;
}

function site_sev_badge_klasse(string $sev): string
{
    switch ($sev) {
        case 'error':
            return 'fm-badge-error';
        case 'warn':
            return 'fm-badge-warn';
        case 'info':
            return 'fm-badge-info';
        default:
            return 'fm-badge-off';
    }
}

function site_sev_label(string $sev): string
{
    static $schluessel = array(
        'error' => 'common.zustand_error',
        'warn'  => 'common.zustand_warn',
        'info'  => 'common.zustand_info',
    );
    return isset($schluessel[$sev]) ? FM\Lang::t($schluessel[$sev]) : $sev;
}

function site_sev_row_klasse(string $sev): string
{
    switch ($sev) {
        case 'error':
            return 'fm-row-error';
        case 'warn':
            return 'fm-row-warn';
        case 'info':
            return 'fm-row-info';
        default:
            return '';
    }
}

function site_ms_badge_klasse(string $zustand): string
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

function site_ms_zustand_label(string $zustand): string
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

function site_ms_tile_icon(string $zustand): string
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

function site_ms_gruende_tooltip(string $zustand, ?int $alterS, bool $reachable, int $fehlerN, int $warnN): string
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

function site_verbindung_zustand(?int $alterS): array
{

    if ($alterS === null || $alterS > FM\Ui\Fleet::STALE_S) {
        return array('klasse' => 'error', 'text' => FM\Lang::t('site.verbindung_offline'));
    }
    if ($alterS <= 120) {
        return array('klasse' => 'ok', 'text' => FM\Lang::t('site.verbindung_ok'));
    }
    return array('klasse' => 'warn', 'text' => FM\Lang::t('site.verbindung_verzoegert'));
}

function site_verbindung_icon(string $klasse): string
{
    switch ($klasse) {
        case 'ok':
            return '&#10003;';
        case 'warn':
            return '!';
        default:
            return '&#10005;';
    }
}

function site_msg_banner(string $code, int $anzahl = 0): array
{
    switch ($code) {
        case 'ok':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_ok'));
        case 'csrf':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_csrf'));
        case 'standort':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_standort'));
        case 'typ':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_typ'));
        case 'geplant':
            return array('klasse' => 'fm-banner-warn', 'text' => FM\Lang::t('site.msg_geplant'));

        case 'stumm_an':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_stumm_an'));
        case 'stumm_aus':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_stumm_aus'));
        case 'dauer':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_dauer'));

        case 'berechtigung':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_berechtigung'));
        case 'sitzung':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_sitzung'));
        case 'unvollstaendig':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_unvollstaendig'));
        case 'challenge':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_challenge'));

        case 'meldung_aktion':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_meldung_aktion'));
        case 'meldung_sev':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_meldung_sev'));
        case 'meldung_quittieren':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_meldung_quittiert'));
        case 'meldung_quittierung_aufheben':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_meldung_quittierung_aufgehoben'));
        case 'meldung_loeschen':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_meldung_geloescht'));
        case 'meldung_leer':
            return array('klasse' => 'fm-banner-warn', 'text' => FM\Lang::t('site.msg_meldung_leer'));
        case 'meldung_quittieren_alle':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_meldung_quittieren_alle', $anzahl));
        case 'meldung_loeschen_alle':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_meldung_loeschen_alle', $anzahl));

        case 'retention_gespeichert':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_retention_gespeichert'));
        case 'meldungen_retention_gespeichert':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_meldungen_retention_gespeichert'));
        case 'retention_ungueltig':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_retention_ungueltig'));
        case 'storage_gespeichert':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_storage_gespeichert'));
        case 'storage_ungueltig':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_storage_ungueltig'));
        case 'gesperrt':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_gesperrt'));
        case 'backup_zeitplan_gespeichert':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_zeitplan_gespeichert'));
        case 'zeitplan_ungueltig':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_zeitplan_ungueltig'));
        default:
            return array('klasse' => '', 'text' => '');
    }
}

function site_filter_auswahl(string $feld, string $label, array $optionen, string $alleLabel): string
{
    $html = '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc($label) . '</span>' . "\n";
    $html .= '<span class="fm-form-control"><select data-filter="' . FM\Ui\Layout::esc($feld) . '">' . "\n";
    $html .= '<option value="">' . FM\Ui\Layout::esc($alleLabel) . '</option>' . "\n";
    foreach ($optionen as $wert => $beschriftung) {
        $html .= '<option value="' . FM\Ui\Layout::esc((string)$wert) . '">'
            . FM\Ui\Layout::esc((string)$beschriftung) . '</option>' . "\n";
    }
    $html .= '</select></span></label>' . "\n";
    return $html;
}

function site_meldung_aktion_icon(string $aktion): string
{
    switch ($aktion) {
        case 'quittieren':
            return '&#10003;';
        case 'quittierung_aufheben':
            return '&#8634;';
        default:
            return '&#10005;';
    }
}

function site_meldung_aktion_formular(
    string $siteId,
    array $e,
    string $aktion,
    string $label,
    string $csrf,
    string $klasse,
    string $confirmText = ''
): string {
    $html = '<form method="post" action="action.php" class="fm-meldung-aktion-form">' . "\n";
    $html .= '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($siteId) . '">' . "\n";
    $html .= '<input type="hidden" name="meldung_aktion" value="' . FM\Ui\Layout::esc($aktion) . '">' . "\n";
    $html .= '<input type="hidden" name="meldung_sev" value="' . FM\Ui\Layout::esc((string)$e['sev']) . '">' . "\n";
    $html .= '<input type="hidden" name="meldung_src" value="' . FM\Ui\Layout::esc((string)$e['src']) . '">' . "\n";
    $html .= '<input type="hidden" name="meldung_msno" value="' . (int)$e['msno'] . '">' . "\n";
    $html .= '<input type="hidden" name="meldung_msg" value="' . FM\Ui\Layout::esc((string)$e['msg']) . '">' . "\n";
    $html .= '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
    $onclick = ($confirmText !== '')
        ? ' onclick="return confirm(' . htmlspecialchars(json_encode($confirmText), ENT_QUOTES, 'UTF-8') . ')"'
        : '';
    $html .= '<button type="submit" class="fm-btn-icon-aktion ' . $klasse . '"' . $onclick
        . ' aria-label="' . FM\Ui\Layout::esc($label) . '" title="' . FM\Ui\Layout::esc($label) . '">'
        . site_meldung_aktion_icon($aktion) . '</button>' . "\n";
    $html .= '</form>' . "\n";
    return $html;
}

function site_aktion_formular(string $siteId, string $typ, string $label, string $csrf, bool $geplant): string
{
    $html = '<form method="post" action="action.php" class="fm-aktion-form">' . "\n";
    $html .= '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($siteId) . '">' . "\n";
    $html .= '<input type="hidden" name="typ" value="' . FM\Ui\Layout::esc($typ) . '">' . "\n";
    $html .= '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
    $klasse = $geplant ? 'fm-btn fm-btn-ghost' : 'fm-btn';
    $html .= '<button type="submit" class="' . $klasse . '">' . FM\Ui\Layout::esc($label) . '</button>' . "\n";
    if ($geplant) {
        $html .= '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.noch_nicht_verfuegbar')) . '</span>' . "\n";
    }
    $html .= '</form>' . "\n";
    return $html;
}

function site_seite_rendern(
    array $daten,
    string $tab,
    string $msg,
    string $csrf,
    array $user,
    int $now,
    int $msgAnzahl = 0,
    ?array $kontoFlash = null,
    bool $remoteSupportAktiv = false,
    ?array $securityCfg = null,
    array $cfgFallback = array()
): void
{
    $site = $daten['site'];

    $reiter = array(
        'live'          => FM\Lang::t('site.reiter_uebersicht'),
        'meldungen'     => FM\Lang::t('site.reiter_meldungen'),
        'backups'       => FM\Lang::t('site.reiter_backups'),
        'auftraege'     => FM\Lang::t('site.reiter_auftraege'),
        'verlauf'       => FM\Lang::t('site.reiter_verlauf'),
        'einstellungen' => FM\Lang::t('site.reiter_einstellungen'),
    );
    if (!FM\Rollen::darf($user, 'betrachter_backup')) {
        unset($reiter['backups']);
    }
    if (!isset($reiter[$tab])) {
        $tab = 'live';
    }

    $extraHead = '<link rel="stylesheet" href="assets/leaflet-1.9.4.css">' . "\n";

    $breadcrumb = array(
        array('label' => FM\Lang::t('nav.standorte'), 'href' => 'index.php'),
        array('label' => $site['name'], 'href' => 'site.php?' . http_build_query(array('id' => $site['id']))),
    );
    if ($tab !== 'live') {
        $breadcrumb[] = array('label' => $reiter[$tab]);
    }
    echo FM\Ui\Layout::head(
        FM\Lang::t('site.seite_titel', $site['name']), 'fleet', $user, $extraHead, $breadcrumb, false, $kontoFlash,
        $remoteSupportAktiv, $securityCfg
    );

    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc($site['name']) . '</div>' . "\n";
    echo '<p>' . FM\Lang::t('common.zuletzt_gesehen') . ': ' . FM\Ui\Layout::esc(site_alter_text($site['alter_s']))
        . ' &middot; ' . FM\Lang::t('common.label_zustand') . ': ' . FM\Ui\Layout::esc($site['state']) . '</p>' . "\n";

    $banner = site_msg_banner($msg, $msgAnzahl);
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

    $schwereJeMsno = $daten['schwere_je_msno'];

    $anzahlJeMsno = $daten['anzahl_je_msno'];

    $msZeilen = array();
    foreach ($daten['inventar'] as $m) {
        $lastSeen  = ($m['last_seen'] !== null) ? (int)$m['last_seen'] : null;
        $alterS    = ($lastSeen !== null) ? ($now - $lastSeen) : null;
        $reachable = ((int)$m['reachable'] === 1);
        $msno      = (int)$m['msno'];
        $zustand   = FM\Ui\Miniservers::zustand($lastSeen, $alterS, $reachable);
        if (isset($schwereJeMsno[$msno])) {
            $zustand = FM\Ui\Miniservers::schlechterer($zustand, $schwereJeMsno[$msno]);
        }
        $msZeilen[] = array(
            'msno'      => $msno,
            'name'      => (string)$m['name'],
            'serial'    => (string)$m['serial'],
            'firmware'  => (string)$m['firmware'],
            'project'   => (string)$m['project'],
            'alter_s'   => $alterS,
            'reachable' => $reachable,
            'zustand'   => $zustand,
            'lat'       => ($m['latitude']  !== null) ? (float)$m['latitude']  : null,
            'lon'       => ($m['longitude'] !== null) ? (float)$m['longitude'] : null,
        );
    }

    $lbZustand = FM\Ui\Miniservers::zustand($site['last_seen'], $site['alter_s'], true);
    if (isset($schwereJeMsno[0])) {
        $lbZustand = FM\Ui\Miniservers::schlechterer($lbZustand, $schwereJeMsno[0]);
    }

    $lbName = ($site['loxberry_name'] !== null && $site['loxberry_name'] !== '')
        ? $site['loxberry_name'] : 'LoxBerry';

    $geraeteNamen = array(0 => $lbName, FM\Events::MSNO_SERVER => FM\Lang::t('site.geraet_server'));
    foreach ($msZeilen as $msZeile) {
        $geraeteNamen[$msZeile['msno']] = $msZeile['name'];
    }

    $zaehlung = array('ok' => 0, 'warn' => 0, 'error' => 0, 'info' => 0);
    $zaehlung[$lbZustand]++;
    foreach ($msZeilen as $msZeile) {
        $zaehlung[$msZeile['zustand']]++;
    }

    $kartenPunkte = array();
    foreach ($msZeilen as $msZeile) {
        if ($msZeile['lat'] === null || $msZeile['lon'] === null) {
            continue;
        }
        $tooltip = '<strong>' . FM\Ui\Layout::esc($msZeile['name']) . '</strong><br>'
            . FM\Lang::t('common.label_zustand') . ': ' . FM\Ui\Layout::esc(site_ms_zustand_label($msZeile['zustand'])) . '<br>'
            . FM\Lang::t('ms.spalte_seriennummer') . ': ' . FM\Ui\Layout::esc($msZeile['serial']) . '<br>'
            . FM\Lang::t('common.zuletzt_gesehen') . ': ' . FM\Ui\Layout::esc(site_alter_text($msZeile['alter_s']));
        $kartenPunkte[] = array(
            'lat'     => $msZeile['lat'],
            'lon'     => $msZeile['lon'],
            'zustand' => $msZeile['zustand'],
            'tooltip' => $tooltip,
        );
    }

    $verbindung = site_verbindung_zustand($site['alter_s']);

    echo '<div class="fm-tabpanel' . ($tab === 'live' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="live" data-auto-reload="15">' . "\n";

    echo '<div class="fm-uebersicht-grid">' . "\n";

    echo '<div class="fm-systemstatus fm-systemstatus-' . $verbindung['klasse'] . '">' . "\n";
    echo '<span class="fm-systemstatus-pin" title="' . FM\Ui\Layout::esc(FM\Lang::t('common.standort')) . '">'
        . FM\Ui\Layout::deviceIconSvg('pin-standort', 31) . '</span>' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc(FM\Lang::t('site.systemstatus_label')) . '</div>' . "\n";
    echo '<div class="fm-systemstatus-mitte">' . "\n";
    echo '<span class="fm-systemstatus-icon" aria-hidden="true">' . site_verbindung_icon($verbindung['klasse']) . '</span>' . "\n";
    echo '<span class="fm-systemstatus-text">' . FM\Ui\Layout::esc($verbindung['text']) . '</span>' . "\n";
    if (!empty($daten['tunnel_offen'])) {
        echo '<span class="fm-systemstatus-tunnel">' . FM\Ui\Layout::esc(FM\Lang::t('site.fernwartung_aktiv')) . '</span>' . "\n";
    }

    if ($remoteSupportAktiv) {
        echo '<span class="fm-systemstatus-tunnel">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.remote_support_aktiv')) . '</span>' . "\n";
    }
    echo '</div>' . "\n";
    echo '</div>' . "\n";

    echo '<div class="fm-tile-grid fm-tile-grid-2x2">' . "\n";
    foreach (array('error' => 'common.zustand_error', 'warn' => 'common.zustand_warn', 'info' => 'common.zustand_info', 'ok' => 'common.zustand_ok') as $z => $schluessel) {
        echo '<div class="fm-tile fm-tile-' . $z . '">'
            . '<div class="fm-tile-head"><div class="fm-tile-label">' . FM\Ui\Layout::esc(FM\Lang::t($schluessel)) . '</div>'
            . '<span class="fm-tile-icon" aria-hidden="true">' . site_ms_tile_icon($z) . '</span></div>'
            . '<div class="fm-tile-value fm-num">' . (int)$zaehlung[$z] . '</div></div>' . "\n";
    }
    echo '</div>' . "\n";

    echo '<div data-static-block="karte">' . "\n";

    echo '<div id="fm-karte" class="fm-map" data-zoom-offset="6"></div>' . "\n";

    echo '<script type="application/json" id="fm-karte-daten">'
        . json_encode($kartenPunkte, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . '</script>' . "\n";
    echo '</div>' . "\n";

    echo '</div>' . "\n";

    echo '<table class="fm-table"><thead><tr>'
        . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('common.label_zustand')) . '</th>'
        . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_geraet')) . '</th>'

        . '<th class="fm-num" data-sort-dir="asc">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_ms_nummer')) . '</th>'
        . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_seriennummer')) . '</th>'
        . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_firmware')) . '</th>'
        . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_projekt')) . '</th>'
        . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('common.zuletzt_gesehen')) . '</th>'
        . '</tr></thead><tbody>' . "\n";

    $lbAnzahl = isset($anzahlJeMsno[0]) ? $anzahlJeMsno[0] : array('error' => 0, 'warn' => 0);
    $lbTooltip = site_ms_gruende_tooltip($lbZustand, $site['alter_s'], true, $lbAnzahl['error'], $lbAnzahl['warn']);
    $lbTooltipAttr = ($lbTooltip !== '') ? ' title="' . FM\Ui\Layout::esc($lbTooltip) . '"' : '';
    echo '<tr>';
    echo '<td><span class="fm-badge ' . site_ms_badge_klasse($lbZustand) . '"' . $lbTooltipAttr . '>'
        . FM\Ui\Layout::esc(site_ms_zustand_label($lbZustand)) . '</span></td>';

    echo '<td><a href="' . FM\Ui\Layout::esc(FM\Ui\Miniservers::geraetUrl($site['id'], 0)) . '">'
        . FM\Ui\Layout::esc($lbName) . '</a></td><td class="fm-num">-</td><td>-</td><td>-</td><td>-</td>';
    echo '<td>' . FM\Ui\Layout::esc(site_alter_text($site['alter_s'])) . '</td>';
    echo '</tr>' . "\n";

    if (empty($msZeilen)) {
        echo '<tr><td colspan="7">' . FM\Ui\Layout::esc(FM\Lang::t('site.kein_miniserver_angemeldet')) . '</td></tr>' . "\n";
    } else {
        foreach ($msZeilen as $msZeile) {
            $msAnzahl = isset($anzahlJeMsno[$msZeile['msno']]) ? $anzahlJeMsno[$msZeile['msno']] : array('error' => 0, 'warn' => 0);
            $msTooltip = site_ms_gruende_tooltip(
                $msZeile['zustand'], $msZeile['alter_s'], $msZeile['reachable'], $msAnzahl['error'], $msAnzahl['warn']
            );
            $msTooltipAttr = ($msTooltip !== '') ? ' title="' . FM\Ui\Layout::esc($msTooltip) . '"' : '';
            echo '<tr>';
            echo '<td><span class="fm-badge ' . site_ms_badge_klasse($msZeile['zustand']) . '"' . $msTooltipAttr . '>'
                . FM\Ui\Layout::esc(site_ms_zustand_label($msZeile['zustand'])) . '</span></td>';
            echo '<td><a href="' . FM\Ui\Layout::esc(FM\Ui\Miniservers::geraetUrl($site['id'], (int)$msZeile['msno'])) . '">'
                . FM\Ui\Layout::esc($msZeile['name']) . '</a></td>';
            echo '<td class="fm-num">' . (int)$msZeile['msno'] . '</td>';
            echo '<td>' . FM\Ui\Layout::esc($msZeile['serial']) . '</td>';
            echo '<td>' . FM\Ui\Layout::esc($msZeile['firmware']) . '</td>';
            echo '<td>' . FM\Ui\Layout::esc($msZeile['project']) . '</td>';
            echo '<td>' . FM\Ui\Layout::esc(site_alter_text($msZeile['alter_s'])) . '</td>';
            echo '</tr>' . "\n";
        }
    }
    echo '</tbody></table>' . "\n";

    echo '</div>' . "\n";

    echo '<div class="fm-tabpanel' . ($tab === 'verlauf' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="verlauf" data-auto-reload="15">' . "\n";
    if (empty($daten['verlauf'])) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.noch_keine_historie')) . '</p>' . "\n";
    } else {
        echo '<table class="fm-table"><thead><tr>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_zeitraum')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_bereich')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_miniserver')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_kennzahl')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_min')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_mittel')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_max')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_anzahl')) . '</th></tr></thead><tbody>' . "\n";
        foreach ($daten['verlauf'] as $v) {
            $n = (int)$v['n'];
            $avg = $n > 0 ? ((float)$v['vsum'] / $n) : 0.0;
            echo '<tr>';
            echo '<td>' . site_zeitpunkt_text((int)$v['bucket']) . ' (' . (int)$v['step'] . ' s)</td>';
            echo '<td>' . FM\Ui\Layout::esc((string)$v['scope']) . '</td>';
            echo '<td class="fm-num">' . (int)$v['msno'] . '</td>';
            echo '<td>' . FM\Ui\Layout::esc((string)$v['mkey']) . '</td>';
            echo '<td class="fm-num">' . FM\Ui\Layout::esc((string)$v['vmin']) . '</td>';
            echo '<td class="fm-num">' . FM\Ui\Layout::esc((string)round($avg, 2)) . '</td>';
            echo '<td class="fm-num">' . FM\Ui\Layout::esc((string)$v['vmax']) . '</td>';
            echo '<td class="fm-num">' . $n . '</td>';
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
    }
    echo '</div>' . "\n";

    echo '<div class="fm-tabpanel' . ($tab === 'meldungen' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="meldungen" data-auto-reload="15">' . "\n";
    if (empty($daten['meldungen'])) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.keine_meldungen')) . '</p>' . "\n";
    } else {

        $meldungenAktionErlaubt = FM\Rollen::darf($user, 'administrator');

        $sevOptionen = array();
        $quelleOptionen = array();
        $geraetOptionen = array();
        $raumOptionen = array();
        foreach ($daten['meldungen'] as $e) {
            $sevOptionen[(string)$e['sev']] = site_sev_label((string)$e['sev']);
            $quelleOptionen[(string)$e['src']] = site_quelle_label((string)$e['src']);
            $geraetOptionen[(int)$e['msno']] = site_geraet_name((int)$e['msno'], $geraeteNamen);
            $raum = (isset($e['room']) && $e['room'] !== null && $e['room'] !== '') ? (string)$e['room'] : '-';
            $raumOptionen[$raum] = $raum;
        }

        echo '<div class="fm-filter-block" data-filter-target="meldungen-tabelle">' . "\n";
        echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
        echo site_filter_auswahl('sev', FM\Lang::t('site.spalte_schwere'), $sevOptionen, FM\Lang::t('common.alle'));
        echo site_filter_auswahl('quelle', FM\Lang::t('site.spalte_quelle'), $quelleOptionen, FM\Lang::t('common.alle'));
        echo site_filter_auswahl('geraet', FM\Lang::t('site.spalte_geraet'), $geraetOptionen, FM\Lang::t('common.alle'));
        echo site_filter_auswahl('raum', FM\Lang::t('site.spalte_raum'), $raumOptionen, FM\Lang::t('common.alle'));
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
            . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('site.filter_zuruecksetzen')) . '" '
            . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('site.filter_zuruecksetzen')) . '">&#8634;</button>' . "\n";
        echo '</div>' . "\n";
        echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.filter_suche')) . '</span>' . "\n";
        echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
            . 'placeholder="' . FM\Ui\Layout::esc(FM\Lang::t('site.filter_suche_platzhalter')) . '"></span></label>' . "\n";
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('site.filter_suche_zuruecksetzen')) . '" '
            . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('site.filter_suche_zuruecksetzen')) . '">&#8634;</button>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";

        if ($meldungenAktionErlaubt) {
            echo '<div class="fm-meldung-sammel-zeile">' . "\n";
            echo '<form method="post" action="action.php" id="fm-meldung-sammel-form">' . "\n";
            echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
            echo '<input type="hidden" name="meldung_aktion" value="">' . "\n";
            echo '<input type="hidden" name="meldung_liste" value="">' . "\n";
            echo '<button type="button" class="fm-btn fm-btn-erfolg" data-meldung-sammel="quittieren_alle">'
                . FM\Ui\Layout::esc(FM\Lang::t('site.meldung_alle_quittieren')) . '</button>' . "\n";
            echo '<button type="button" class="fm-btn fm-btn-loeschen" data-meldung-sammel="loeschen_alle" '
                . 'data-confirm="' . FM\Ui\Layout::esc(FM\Lang::t('site.meldung_alle_loeschen_sicher')) . '">'
                . FM\Ui\Layout::esc(FM\Lang::t('site.meldung_alle_loeschen')) . '</button>' . "\n";
            echo '</form>' . "\n";
            echo '</div>' . "\n";
        }

        echo '<table class="fm-table" id="meldungen-tabelle"><thead><tr>'
            . '<th class="fm-col-zeitpunkt">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_zeitpunkt')) . '</th>'
            . '<th class="fm-col-zuletzt">' . FM\Ui\Layout::esc(FM\Lang::t('common.zuletzt_gesehen')) . '</th>'
            . '<th class="fm-col-schwere">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_schwere')) . '</th>'
            . '<th class="fm-col-quelle">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_quelle')) . '</th>'
            . '<th class="fm-col-geraet">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_geraet')) . '</th>'
            . '<th class="fm-col-raum">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_raum')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_meldung')) . '</th>'
            . '<th class="fm-col-anzahl">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_anzahl')) . '</th>'
            . '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_aktionen')) . '</th></tr></thead><tbody>' . "\n";
        foreach ($daten['meldungen'] as $e) {

            $letzteSeen = ($e['last_ts'] !== null) ? (int)$e['last_ts'] : (int)$e['ts'];

            $tooltipText = (isset($e['detail']) && $e['detail'] !== null && $e['detail'] !== '')
                ? (string)$e['detail'] : (string)$e['msg'];
            $detailAttr = ' title="' . FM\Ui\Layout::esc($tooltipText) . '"';
            $geraetName = site_geraet_name((int)$e['msno'], $geraeteNamen);
            $raum = (isset($e['room']) && $e['room'] !== null && $e['room'] !== '') ? (string)$e['room'] : '-';
            $istQuittiert = !empty($e['quittiert']);
            $titelTeile = site_meldung_titel_teile((string)$e['msg']);

            echo '<tr class="' . site_sev_row_klasse((string)$e['sev']) . '"'
                . ' data-sev="' . FM\Ui\Layout::esc((string)$e['sev']) . '"'
                . ' data-quelle="' . FM\Ui\Layout::esc((string)$e['src']) . '"'
                . ' data-geraet="' . FM\Ui\Layout::esc((string)(int)$e['msno']) . '"'
                . ' data-raum="' . FM\Ui\Layout::esc($raum) . '"'
                . ' data-msg-titel="' . FM\Ui\Layout::esc($titelTeile['titel']) . '"'
                . ' data-msg-untertitel="' . FM\Ui\Layout::esc($titelTeile['untertitel']) . '"'
                . ' data-beschreibung="' . FM\Ui\Layout::esc($tooltipText) . '">';
            echo '<td class="fm-col-zeitpunkt">' . site_zeitpunkt_text((int)$e['ts']) . '</td>';
            echo '<td class="fm-col-zuletzt">' . site_zeitpunkt_text($letzteSeen) . '</td>';
            echo '<td class="fm-col-schwere"><span class="fm-badge ' . site_sev_badge_klasse((string)$e['sev']) . '">'
                . FM\Ui\Layout::esc(site_sev_label((string)$e['sev'])) . '</span></td>';
            echo '<td class="fm-col-quelle">' . FM\Ui\Layout::esc(site_quelle_label((string)$e['src'])) . '</td>';
            echo '<td class="fm-col-geraet">' . FM\Ui\Layout::esc($geraetName) . '</td>';
            echo '<td class="fm-col-raum">' . FM\Ui\Layout::esc($raum) . '</td>';

            echo '<td class="fm-td-meldung"' . $detailAttr . '>'
                . '<span class="fm-meldung-link">' . FM\Ui\Layout::esc((string)$e['msg']) . '</span></td>';
            echo '<td class="fm-num fm-col-anzahl">' . (int)$e['n'] . '</td>';
            echo '<td class="fm-meldung-aktionen">';
            if ($meldungenAktionErlaubt) {
                if ($istQuittiert) {
                    echo site_meldung_aktion_formular(
                        $site['id'], $e, 'quittierung_aufheben',
                        FM\Lang::t('site.meldung_quittierung_aufheben'), $csrf, 'fm-btn-sekundaer'
                    );
                } else {
                    echo site_meldung_aktion_formular(
                        $site['id'], $e, 'quittieren',
                        FM\Lang::t('site.meldung_quittieren'), $csrf, 'fm-btn-erfolg'
                    );
                }
                echo site_meldung_aktion_formular(
                    $site['id'], $e, 'loeschen',
                    FM\Lang::t('site.meldung_loeschen'), $csrf, 'fm-btn-loeschen',
                    FM\Lang::t('site.meldung_loeschen_sicher')
                );
            } else {
                echo '-';
            }
            echo '</td>';
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";

        echo '<div class="fm-modal-overlay" id="fm-meldung-modal" hidden'
            . ' data-label-aufgetreten="' . FM\Ui\Layout::esc(FM\Lang::t('site.modal_aufgetreten')) . '">' . "\n";
        echo '<div class="fm-modal-karte" role="dialog" aria-modal="true">' . "\n";

        echo '<button type="button" class="fm-modal-schliessen" data-modal-schliessen '
            . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('site.modal_schliessen')) . '"></button>' . "\n";
        echo '<div class="fm-modal-icon" data-modal-icon></div>' . "\n";
        echo '<h3 class="fm-modal-titel" data-modal-titel></h3>' . "\n";
        echo '<p class="fm-modal-untertitel" data-modal-untertitel></p>' . "\n";
        echo '<div class="fm-modal-meta">' . "\n";
        echo '<p data-modal-aufgetreten></p>' . "\n";
        echo '<p data-modal-geraet></p>' . "\n";
        echo '<p data-modal-raum></p>' . "\n";
        echo '</div>' . "\n";
        echo '<p class="fm-modal-beschreibung" data-modal-beschreibung></p>' . "\n";
        if ($meldungenAktionErlaubt) {
            echo '<div class="fm-modal-aktionen">' . "\n";
            echo '<button type="button" class="fm-modal-aktion-zeile fm-modal-aktion-erfolg" data-modal-aktion="erfolg"></button>' . "\n";
            echo '<button type="button" class="fm-modal-aktion-zeile fm-modal-aktion-loeschen" data-modal-aktion="loeschen">'
                . FM\Ui\Layout::esc(FM\Lang::t('site.meldung_loeschen')) . '</button>' . "\n";
            echo '</div>' . "\n";
        }
        echo '</div>' . "\n";
        echo '</div>' . "\n";
    }
    echo '</div>' . "\n";

    if (isset($reiter['backups'])) {
        echo '<div class="fm-tabpanel' . ($tab === 'backups' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="backups">' . "\n";
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.backups_hinweis')) . '</p>' . "\n";
        if (empty($daten['backups'])) {
            echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.keine_backups')) . '</p>' . "\n";
        } else {

            echo '<table class="fm-table" id="backups-tabelle"><thead><tr>'
                . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_miniserver')) . '</th>'
                . '<th class="fm-col-msno fm-num">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_ms_nummer')) . '</th>'
                . '<th data-sort-dir="desc">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_zeitpunkt')) . '</th>'
                . '<th class="fm-col-groesse">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_groesse')) . '</th>'
                . '<th class="fm-col-dateien">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_dateien')) . '</th>'
                . '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_aktionen')) . '</th></tr></thead><tbody>' . "\n";
            foreach ($daten['backups'] as $b) {
                $downloadHref = 'download.php?' . http_build_query(array('id' => (int)$b['id']));
                echo '<tr>';
                echo '<td>' . FM\Ui\Layout::esc(site_geraet_name((int)$b['msno'], $geraeteNamen)) . '</td>';
                echo '<td class="fm-col-msno fm-num">' . (int)$b['msno'] . '</td>';
                echo '<td>' . FM\Ui\Layout::zeit((int)$b['ts']) . '</td>';
                echo '<td class="fm-col-groesse fm-num">' . FM\Ui\Layout::esc(FM\Ui\Layout::groesse((int)$b['size'])) . '</td>';
                echo '<td class="fm-col-dateien fm-num">' . (int)$b['files'] . '</td>';

                echo '<td>';
                echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . FM\Ui\Layout::esc($downloadHref) . '" '
                    . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('site.backup_herunterladen')) . '" '
                    . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('site.backup_herunterladen')) . '">&#11015;</a> ';
                echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . FM\Ui\Layout::esc($downloadHref . '&sha256=1') . '" '
                    . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('site.backup_pruefsumme_herunterladen')) . '" '
                    . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('site.backup_pruefsumme_herunterladen')) . '">#</a>';
                echo '</td>';
                echo '</tr>' . "\n";
            }
            echo '</tbody></table>' . "\n";
        }
        echo '</div>' . "\n";
    }

    echo '<div class="fm-tabpanel' . ($tab === 'auftraege' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="auftraege">' . "\n";
    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_aktionen')) . '</h3>' . "\n";

    if (FM\Rollen::darf($user, 'administrator')) {
        echo '<div class="fm-aktionen">' . "\n";
        foreach (FM\Ui\Site::JOB_KATALOG as $typ => $label) {
            $geplant = !isset(FM\Ui\Site::AUSFUEHRBAR[$typ]);
            echo site_aktion_formular($site['id'], $typ, FM\Lang::t('site.job_' . $typ), $csrf, $geplant);
        }
        echo '</div>' . "\n";
    } else {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.msg_berechtigung')) . '</p>' . "\n";
    }

    echo '<hr>' . "\n";
    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_stummschalten')) . '</h3>' . "\n";
    if (FM\Rollen::darf($user, 'administrator')) {
        $stummBis = isset($daten['stumm_bis']) ? (int)$daten['stumm_bis'] : 0;
        if ($stummBis > 0) {
            echo '<p class="fm-form-help">'
                . FM\Lang::t('site.stummgeschaltet_bis', FM\Ui\Layout::zeit($stummBis)) . '</p>' . "\n";
        }
        echo '<form method="post" action="action.php" class="fm-aktion-form">' . "\n";
        echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<select name="stumm">' . "\n";
        foreach (FM\Ui\Site::STUMM_DAUERN as $schluessel => $sekunden) {
            if ($schluessel === 'aus' && $stummBis === 0) {
                continue;
            }
            $label = ($schluessel === 'aus') ? FM\Lang::t('site.stumm_aufheben') : FM\Lang::t('site.stumm_fuer', $schluessel);
            echo '<option value="' . FM\Ui\Layout::esc((string)$schluessel) . '">'
                . FM\Ui\Layout::esc($label) . '</option>' . "\n";
        }
        echo '</select>' . "\n";
        echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('site.uebernehmen')) . '</button>' . "\n";
        echo '</form>' . "\n";
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.stumm_hinweis')) . '</p>' . "\n";
    } else {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.msg_berechtigung')) . '</p>' . "\n";
    }

    echo '<hr>' . "\n";
    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_verlauf_auftraege')) . '</h3>' . "\n";
    if (empty($daten['auftraege'])) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.noch_kein_auftrag')) . '</p>' . "\n";
    } else {
        echo '<table class="fm-table"><thead><tr>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_angelegt')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_typ')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('common.label_zustand')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_versuche')) . '</th>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_ergebnis')) . '</th></tr></thead><tbody>' . "\n";
        foreach ($daten['auftraege'] as $j) {
            echo '<tr>';
            echo '<td>' . site_zeitpunkt_text((int)$j['created_at']) . '</td>';
            echo '<td>' . FM\Ui\Layout::esc((string)$j['type']) . '</td>';
            echo '<td>' . FM\Ui\Layout::esc((string)$j['state']) . '</td>';
            echo '<td class="fm-num">' . (int)$j['attempts'] . '</td>';
            echo '<td>' . FM\Ui\Layout::esc($j['result'] !== null ? (string)$j['result'] : '') . '</td>';
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
    }
    echo '</div>' . "\n";

    echo '<div class="fm-tabpanel' . ($tab === 'einstellungen' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="einstellungen">' . "\n";
    $config = $daten['einstellungen']['config'];
    $desired = $daten['einstellungen']['desired'];

    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_aufbewahrung')) . '</h3>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.aufbewahrung_messwerte_hinweis')) . '</p>' . "\n";
    $retentionGesperrt = FM\Metrics::locked($cfgFallback);
    $retention = FM\Metrics::retentionFor($config, $cfgFallback);

    if ($retentionGesperrt) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_gesperrt_hinweis')) . '</p>' . "\n";
    }
    if ($retentionGesperrt || !FM\Rollen::darf($user, 'administrator')) {
        echo '<table class="fm-table"><thead><tr><th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_verdichtungsstufe'))
            . '</th><th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_aufbewahrung')) . '</th></tr></thead><tbody>' . "\n";
        foreach ($retention as $step => $ttl) {
            echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_sekunden', (int)$step)) . '</td>'
                . '<td>' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_tage', (int)round($ttl / 86400))) . '</td></tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
        if (!$retentionGesperrt) {
            echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_keine_berechtigung')) . '</p>' . "\n";
        }
    } else {

        echo '<form method="post" action="action.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="retention_speichern">' . "\n";
        echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_label_fein')) . '</span>'
            . '<span class="fm-form-control"><input type="number" class="fm-input-tage" name="retention_tage_fein" min="1" required value="'
            . (int)round($retention[300] / 86400) . '"><span class="fm-input-einheit">' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_tage_kurz')) . '</span></span></label>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_label_grob')) . '</span>'
            . '<span class="fm-form-control"><input type="number" class="fm-input-tage" name="retention_tage_grob" min="1" required value="'
            . (int)round($retention[3600] / 86400) . '"><span class="fm-input-einheit">' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_tage_kurz')) . '</span></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.speichern')) . '</button>' . "\n";
        echo '</form>' . "\n";
    }

    echo '<hr>' . "\n";
    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_meldungsaufbewahrung')) . '</h3>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.meldungsaufbewahrung_hinweis')) . '</p>' . "\n";
    $meldungenGesperrt = FM\Events::locked($cfgFallback);
    $meldungenTage = FM\Events::keepDaysFor($config, $cfgFallback);
    if ($meldungenGesperrt) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_gesperrt_hinweis')) . '</p>' . "\n";
    }
    if ($meldungenGesperrt || !FM\Rollen::darf($user, 'administrator')) {
        echo '<table class="fm-table"><thead><tr><th>' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_label_meldungen'))
            . '</th><th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_aufbewahrung')) . '</th></tr></thead><tbody>' . "\n";
        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_label_meldungen')) . '</td>'
            . '<td>' . FM\Ui\Layout::esc(FM\Lang::t('site.meldungen_tage', $meldungenTage)) . '</td></tr>' . "\n";
        echo '</tbody></table>' . "\n";
        if (!$meldungenGesperrt) {
            echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_keine_berechtigung')) . '</p>' . "\n";
        }
    } else {
        echo '<form method="post" action="action.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="meldungen_retention_speichern">' . "\n";
        echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_label_meldungen')) . '</span>'
            . '<span class="fm-form-control"><input type="number" class="fm-input-tage" name="meldungen_retention_tage" min="1" required value="'
            . $meldungenTage . '"><span class="fm-input-einheit">' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_tage_kurz')) . '</span></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.speichern')) . '</button>' . "\n";
        echo '</form>' . "\n";
    }

    echo '<hr>' . "\n";
    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_miniserver_backups')) . '</h3>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.miniserver_backups_hinweis')) . '</p>' . "\n";

    $zeitplanCron = (isset($desired['backup']['cron']) && is_string($desired['backup']['cron']))
        ? $desired['backup']['cron'] : null;
    $zeitplan = site_zeitplan_parse($zeitplanCron);

    $keepAktuell = (isset($desired['backup']['keep']) && is_int($desired['backup']['keep']))
        ? $desired['backup']['keep'] : 7;

    $scopeAktuell = (isset($desired['backup']['scope']) && is_array($desired['backup']['scope']))
        ? $desired['backup']['scope'] : array();
    $statsAktuell = !empty($scopeAktuell['stats']);
    $logsAktuell  = !empty($scopeAktuell['logs']);
    if (FM\Rollen::darf($user, 'administrator')) {

        echo '<form method="post" action="action.php" class="fm-form-row" id="fm-anker-backup-zeitplan">' . "\n";
        echo '<input type="hidden" name="aktion" value="backup_zeitplan_speichern">' . "\n";
        echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label" for="fm-zeitplan-aktiv"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_aktiv_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="zeitplan_aktiv" value="1" id="fm-zeitplan-aktiv"'
            . ($zeitplan['aktiv'] ? ' checked' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '</span></label>' . "\n";
        echo '<label class="fm-form-label" for="fm-zeitplan-uhrzeit"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_uhrzeit_label')) . '</span>'
            . '<span class="fm-form-control"><input type="time" class="fm-input" name="zeitplan_uhrzeit" id="fm-zeitplan-uhrzeit" value="'
            . FM\Ui\Layout::esc($zeitplan['uhrzeit']) . '"></span></label>' . "\n";
        echo '<span class="fm-form-label"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_wochentage_label')) . '</span>' . "\n";
        echo '<span class="fm-form-control fm-zeitplan-wochentage">' . "\n";
        foreach (array('mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun') as $wtag) {
            $checked = isset($zeitplan['wochentage'][$wtag]) ? ' checked' : '';
            echo '<label class="fm-zeitplan-tag"><input type="checkbox" name="zeitplan_wochentag[]" value="'
                . $wtag . '"' . $checked . '> ' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_tag_' . $wtag)) . '</label>' . "\n";
        }
        echo '</span></span>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_hinweis')) . '</span>' . "\n";
        echo '<label class="fm-form-label" for="fm-zeitplan-keep"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_keep_label')) . '</span>'
            . '<span class="fm-form-control"><input type="number" class="fm-input-tage" name="zeitplan_keep" id="fm-zeitplan-keep" min="1" max="100" required value="'
            . (int)$keepAktuell . '"></span></label>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_keep_hinweis')) . '</span>' . "\n";
        echo '<label class="fm-form-label" for="fm-zeitplan-stats"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_stats_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="zeitplan_stats" value="1" id="fm-zeitplan-stats"'
            . ($statsAktuell ? ' checked' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '</span></label>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_stats_hinweis')) . '</span>' . "\n";
        echo '<label class="fm-form-label" for="fm-zeitplan-logs"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_logs_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="zeitplan_logs" value="1" id="fm-zeitplan-logs"'
            . ($logsAktuell ? ' checked' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '</span></label>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_logs_hinweis')) . '</span>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.speichern')) . '</button>' . "\n";
        echo '</form>' . "\n";
    } else {
        echo '<p class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.backup_zeitplan_label')) . '</p>' . "\n";
        if (!$zeitplan['aktiv']) {
            echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.backup_zeitplan_nicht_gesetzt')) . '</p>' . "\n";
        } else {
            echo '<p>' . FM\Ui\Layout::esc($zeitplan['uhrzeit']) . '</p>' . "\n";
        }
        echo '<p class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_keep_label')) . '</p>' . "\n";
        echo '<p>' . (int)$keepAktuell . '</p>' . "\n";
        echo '<p class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_stats_label')) . '</p>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t($statsAktuell ? 'common.ja' : 'common.nein')) . '</p>' . "\n";
        echo '<p class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_logs_label')) . '</p>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t($logsAktuell ? 'common.ja' : 'common.nein')) . '</p>' . "\n";
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_keine_berechtigung')) . '</p>' . "\n";
    }

    echo '<hr>' . "\n";
    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_speicher')) . '</h3>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.speicher_hinweis')) . '</p>' . "\n";
    $storageGesperrt = FM\Storage::locked($cfgFallback);
    $storageLimit    = FM\Storage::limitFor($config, $cfgFallback);
    $storageBelegt   = isset($daten['einstellungen']['belegt']) ? (int)$daten['einstellungen']['belegt'] : 0;

    if ($storageGesperrt) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_gesperrt_hinweis')) . '</p>' . "\n";
    }
    if ($storageGesperrt || !FM\Rollen::darf($user, 'administrator')) {
        echo '<p class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.speicher_label')) . '</p>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc($storageLimit !== null
            ? FM\Ui\Layout::groesse($storageLimit) : FM\Lang::t('site.speicher_unbegrenzt')) . '</p>' . "\n";
        echo site_storage_unterhalb_html($storageBelegt, $storageLimit, false);
        if (!$storageGesperrt) {
            echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_keine_berechtigung')) . '</p>' . "\n";
        }
    } else {
        list($storageVorWert, $storageVorEinheit) = site_storage_vorbelegung($storageLimit);
        echo '<form method="post" action="action.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="storage_speichern">' . "\n";
        echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.speicher_label')) . '</span>'
            . '<span class="fm-form-control"><span class="fm-storage-spalte">'
            . '<span class="fm-storage-eingabe"><input type="number" class="fm-input-tage" name="storage_wert" min="0" step="0.001" value="'
            . FM\Ui\Layout::esc($storageVorWert) . '">'
            . '<select name="storage_einheit">'
            . '<option value="MB"' . ($storageVorEinheit === 'MB' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_mb')) . '</option>'
            . '<option value="GB"' . ($storageVorEinheit === 'GB' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_gb')) . '</option>'
            . '</select></span>'
            . site_storage_unterhalb_html($storageBelegt, $storageLimit, true)
            . '</span></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.speichern')) . '</button>' . "\n";
        echo '</form>' . "\n";
    }

    echo '</div>' . "\n";

    echo '</div>' . "\n";

    echo '<script src="assets/leaflet-1.9.4.js"></script>' . "\n";
    echo '<script src="assets/fm-karte.js?v=' . FM\Ui\Layout::assetVersion('fm-karte.js') . '"></script>' . "\n";

    echo FM\Ui\Layout::foot();
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $siteId = isset($_GET['id']) ? (string)$_GET['id'] : '';
    $tab    = isset($_GET['tab']) ? (string)$_GET['tab'] : 'live';
    $msg    = isset($_GET['msg']) ? (string)$_GET['msg'] : '';

    $msgAnzahl = isset($_GET['n']) && is_numeric($_GET['n']) ? (int)$_GET['n'] : 0;

    $now   = time();
    $daten = FM\Ui\Site::daten($pdo, $siteId, $now);

    if (!empty($daten['site'])) {
        $bsGroesse = new FM\BackupStore(isset($cfg['backup_dir']) && is_string($cfg['backup_dir']) ? $cfg['backup_dir'] : '');
        $daten['einstellungen']['belegt'] = $bsGroesse->sizeOf($siteId);
    }

    if (empty($daten['site'])) {
        http_response_code(404);
        echo FM\Ui\Layout::head(FM\Lang::t('site.nicht_gefunden_titel'), 'fleet', $user, '', array(
            array('label' => FM\Lang::t('nav.standorte'), 'href' => 'index.php'),
            array('label' => FM\Lang::t('site.unbekannt')),
        ), false, FM\Ui\Layout::kontoFlashLesen($pdo), FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg));
        echo '<div class="fm-card"><div class="fm-banner fm-banner-danger">' . FM\Ui\Layout::esc(FM\Lang::t('site.ist_unbekannt')) . '</div>'
            . '<p><a href="index.php">' . FM\Ui\Layout::esc(FM\Lang::t('site.zurueck_zur_uebersicht')) . '</a></p></div>' . "\n";
        echo FM\Ui\Layout::foot();
        exit;
    }

    $sid  = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $csrf = FM\Ui\Layout::csrfToken($sid);

    site_seite_rendern(
        $daten, $tab, $msg, $csrf, $user, $now, $msgAnzahl, FM\Ui\Layout::kontoFlashLesen($pdo),
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg), $cfg
    );
    exit;
}
