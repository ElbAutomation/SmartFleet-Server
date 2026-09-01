<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).


declare(strict_types=1);

require_once __DIR__ . '/../../lib/ErrorHandler.php';
FM\ErrorHandler::install();

date_default_timezone_set('UTC');




foreach (array('Config', 'Db', 'Auth', 'Session', 'Store', 'Metrics', 'Events', 'Rollen') as $m) {
    require_once __DIR__ . '/../../lib/' . $m . '.php';
}
require_once __DIR__ . '/../../lib/Ui/Layout.php';
require_once __DIR__ . '/../../lib/Ui/Site.php';










function site_alter_text(?int $sekunden): string
{
    if ($sekunden === null) {
        return 'noch nie';
    }
    if ($sekunden < 0) {
        $sekunden = 0;
    }
    if ($sekunden < 90) {
        return 'vor ' . $sekunden . ' Sek.';
    }
    if ($sekunden < 5400) {
        return 'vor ' . (int)round($sekunden / 60) . ' Min.';
    }
    if ($sekunden < 172800) {
        return 'vor ' . (int)round($sekunden / 3600) . ' Std.';
    }
    return 'vor ' . (int)round($sekunden / 86400) . ' Tg.';
}

function site_zeitpunkt_text(?int $ts): string
{
    if ($ts === null) {
        return '-';
    }
    return gmdate('Y-m-d H:i', $ts) . ' UTC';
}


function site_sev_badge_klasse(string $sev): string
{
    switch ($sev) {
        case 'error':
            return 'fm-badge-error';
        case 'warn':
            return 'fm-badge-warn';
        case 'info':
            return 'fm-badge-ok';
        default:
            return 'fm-badge-off';
    }
}


function site_msg_banner(string $code): array
{
    switch ($code) {
        case 'ok':
            return array('klasse' => 'fm-banner-info', 'text' => 'Auftrag eingereiht.');
        case 'csrf':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Die Sitzung ist abgelaufen - bitte die Seite neu laden und erneut versuchen.');
        case 'standort':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Unbekannter Standort.');
        case 'typ':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Unbekannter Auftragstyp.');
        case 'geplant':
            return array('klasse' => 'fm-banner-warn', 'text' => 'Diese Aktion ist noch nicht verfuegbar - der Agent kennt sie noch nicht.');


        case 'stumm_an':
            return array('klasse' => 'fm-banner-info', 'text' => 'Die Alarme dieses Standorts sind jetzt stummgeschaltet.');
        case 'stumm_aus':
            return array('klasse' => 'fm-banner-info', 'text' => 'Die Stummschaltung ist aufgehoben.');
        case 'dauer':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Unbekannte Dauer.');




        case 'berechtigung':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Dafuer fehlt die Berechtigung.');
        case 'sitzung':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Bitte erneut anmelden.');
        case 'unvollstaendig':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Die Anfrage war unvollstaendig - bitte erneut versuchen.');
        case 'challenge':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Die Anfrage ist abgelaufen oder wurde schon verwendet - bitte erneut versuchen.');
        default:
            return array('klasse' => '', 'text' => '');
    }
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
        $html .= '<span class="fm-form-help">noch nicht verfuegbar</span>' . "\n";
    }
    $html .= '</form>' . "\n";
    return $html;
}













function site_seite_rendern(array $daten, string $tab, string $msg, string $csrf, array $user): void
{
    $site = $daten['site'];

    $reiter = array(
        'live'          => 'Live',
        'verlauf'       => 'Verlauf',
        'inventar'      => 'Inventar',
        'backups'       => 'Backups',
        'meldungen'     => 'Meldungen',
        'auftraege'     => 'Auftraege',
        'einstellungen' => 'Einstellungen',
    );
    if (!isset($reiter[$tab])) {
        $tab = 'live';
    }

    echo FM\Ui\Layout::head('Standort ' . $site['name'], 'fleet', $user);

    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc($site['name']) . '</div>' . "\n";
    echo '<p>Zuletzt gesehen: ' . FM\Ui\Layout::esc(site_alter_text($site['alter_s']))
        . ' &middot; Zustand: ' . FM\Ui\Layout::esc($site['state']) . '</p>' . "\n";

    $banner = site_msg_banner($msg);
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













    $liveUrl = 'live.php?id=' . rawurlencode((string)$site['id']);
    echo '<div class="fm-tabpanel' . ($tab === 'live' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="live"'
        . ' data-live-url="' . FM\Ui\Layout::esc($liveUrl) . '">' . "\n";
    echo '<h3>LoxBerry</h3>' . "\n";
    $lb = isset($daten['live']['lb'][0]) ? $daten['live']['lb'][0] : array();
    if (empty($lb)) {
        echo '<p>Keine Live-Werte.</p>' . "\n";
    } else {
        echo '<table class="fm-table"><thead><tr><th>Kennzahl</th><th>Wert</th></tr></thead><tbody>' . "\n";
        foreach ($lb as $k => $v) {


            echo '<tr><td>' . FM\Ui\Layout::esc((string)$k) . '</td>'
                . '<td class="fm-num" data-live="lb.0.' . FM\Ui\Layout::esc((string)$k) . '">'
                . FM\Ui\Layout::esc((string)$v) . '</td></tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
    }
    echo '<h3>Miniserver</h3>' . "\n";
    $ms = isset($daten['live']['ms']) ? $daten['live']['ms'] : array();
    if (empty($ms)) {
        echo '<p>Keine Live-Werte.</p>' . "\n";
    } else {
        foreach ($ms as $msno => $werte) {
            echo '<h4>Miniserver ' . (int)$msno . '</h4>' . "\n";
            echo '<table class="fm-table"><thead><tr><th>Kennzahl</th><th>Wert</th></tr></thead><tbody>' . "\n";
            foreach ($werte as $k => $v) {
                echo '<tr><td>' . FM\Ui\Layout::esc((string)$k) . '</td>'
                    . '<td class="fm-num" data-live="ms.' . (int)$msno . '.' . FM\Ui\Layout::esc((string)$k) . '">'
                    . FM\Ui\Layout::esc((string)$v) . '</td></tr>' . "\n";
            }
            echo '</tbody></table>' . "\n";
        }
    }
    echo '</div>' . "\n";


    echo '<div class="fm-tabpanel' . ($tab === 'verlauf' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="verlauf">' . "\n";
    if (empty($daten['verlauf'])) {
        echo '<p>Noch keine Historie.</p>' . "\n";
    } else {
        echo '<table class="fm-table"><thead><tr>'
            . '<th>Zeitraum</th><th>Bereich</th><th>Miniserver</th><th>Kennzahl</th>'
            . '<th>Min</th><th>Mittel</th><th>Max</th><th>Anzahl</th></tr></thead><tbody>' . "\n";
        foreach ($daten['verlauf'] as $v) {
            $n = (int)$v['n'];
            $avg = $n > 0 ? ((float)$v['vsum'] / $n) : 0.0;
            echo '<tr>';
            echo '<td>' . FM\Ui\Layout::esc(site_zeitpunkt_text((int)$v['bucket'])) . ' (' . (int)$v['step'] . ' s)</td>';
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


    echo '<div class="fm-tabpanel' . ($tab === 'inventar' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="inventar">' . "\n";
    if (empty($daten['inventar'])) {
        echo '<p>Kein Miniserver angemeldet.</p>' . "\n";
    } else {
        echo '<table class="fm-table"><thead><tr>'
            . '<th>#</th><th>Name</th><th>Seriennummer</th><th>Typ</th><th>Projekt</th>'
            . '<th>Kontrollen</th><th>Erreichbar</th><th>Zuletzt gesehen</th></tr></thead><tbody>' . "\n";
        foreach ($daten['inventar'] as $m) {
            $erreichbar = ((int)$m['reachable'] === 1);
            echo '<tr>';
            echo '<td class="fm-num">' . (int)$m['msno'] . '</td>';
            echo '<td>' . FM\Ui\Layout::esc((string)$m['name']) . '</td>';
            echo '<td>' . FM\Ui\Layout::esc((string)$m['serial']) . '</td>';
            echo '<td>' . FM\Ui\Layout::esc((string)$m['mstype']) . '</td>';
            echo '<td>' . FM\Ui\Layout::esc((string)$m['project']) . '</td>';
            echo '<td class="fm-num">' . (int)$m['controls'] . '</td>';
            echo '<td><span class="fm-badge ' . ($erreichbar ? 'fm-badge-ok' : 'fm-badge-error') . '">'
                . ($erreichbar ? 'ja' : 'nein') . '</span></td>';
            echo '<td>' . FM\Ui\Layout::esc(site_zeitpunkt_text($m['last_seen'] !== null ? (int)$m['last_seen'] : null)) . '</td>';
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
    }
    echo '</div>' . "\n";


    echo '<div class="fm-tabpanel' . ($tab === 'backups' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="backups">' . "\n";
    if (empty($daten['backups'])) {
        echo '<p>Noch kein Backup vorhanden.</p>' . "\n";
    } else {







        $downloadVerfuegbar = is_file(__DIR__ . '/download.php');




        $darfBackupHerunterladen = FM\Rollen::darf($user, 'betrachter_backup');
        echo '<table class="fm-table"><thead><tr>'
            . '<th>Zeitpunkt</th><th>Miniserver</th><th>Umfang</th><th>Groesse</th>'
            . '<th>Dateien</th><th>Pruefsumme</th><th></th></tr></thead><tbody>' . "\n";
        foreach ($daten['backups'] as $b) {
            echo '<tr>';
            echo '<td>' . FM\Ui\Layout::esc(site_zeitpunkt_text((int)$b['ts'])) . '</td>';
            echo '<td class="fm-num">' . (int)$b['msno'] . '</td>';
            echo '<td>' . FM\Ui\Layout::esc((string)$b['scope']) . '</td>';
            echo '<td class="fm-num">' . number_format((float)$b['size'] / 1024 / 1024, 2, ',', '.') . ' MB</td>';
            echo '<td class="fm-num">' . (int)$b['files'] . '</td>';
            echo '<td><code>' . FM\Ui\Layout::esc(substr((string)$b['sha256'], 0, 12)) . '&hellip;</code></td>';
            if (!$downloadVerfuegbar) {
                echo '<td><span class="fm-form-help">noch nicht verfuegbar</span></td>';
            } elseif ($darfBackupHerunterladen) {
                echo '<td><a href="download.php?id=' . (int)$b['id'] . '">Herunterladen</a></td>';
            } else {
                echo '<td><span class="fm-form-help">keine Berechtigung</span></td>';
            }
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
    }
    echo '</div>' . "\n";


    echo '<div class="fm-tabpanel' . ($tab === 'meldungen' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="meldungen">' . "\n";
    if (empty($daten['meldungen'])) {
        echo '<p>Keine Meldungen.</p>' . "\n";
    } else {
        echo '<table class="fm-table"><thead><tr>'
            . '<th>Zeitpunkt</th><th>Schwere</th><th>Quelle</th><th>Miniserver</th><th>Meldung</th><th>Anzahl</th></tr></thead><tbody>' . "\n";
        foreach ($daten['meldungen'] as $e) {
            echo '<tr>';
            echo '<td>' . FM\Ui\Layout::esc(site_zeitpunkt_text((int)$e['ts'])) . '</td>';
            echo '<td><span class="fm-badge ' . site_sev_badge_klasse((string)$e['sev']) . '">' . FM\Ui\Layout::esc((string)$e['sev']) . '</span></td>';
            echo '<td>' . FM\Ui\Layout::esc((string)$e['src']) . '</td>';
            echo '<td class="fm-num">' . (int)$e['msno'] . '</td>';


            echo '<td>' . FM\Ui\Layout::esc((string)$e['msg']) . '</td>';
            echo '<td class="fm-num">' . (int)$e['n'] . '</td>';
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
    }
    echo '</div>' . "\n";


    echo '<div class="fm-tabpanel' . ($tab === 'auftraege' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="auftraege">' . "\n";
    echo '<h3>Aktionen</h3>' . "\n";



    if (FM\Rollen::darf($user, 'techniker')) {
        echo '<div class="fm-aktionen">' . "\n";
        foreach (FM\Ui\Site::JOB_KATALOG as $typ => $label) {
            $geplant = !isset(FM\Ui\Site::AUSFUEHRBAR[$typ]);
            echo site_aktion_formular($site['id'], $typ, $label, $csrf, $geplant);
        }
        echo '</div>' . "\n";
    } else {
        echo '<p class="fm-form-help">Dafuer fehlt die Berechtigung.</p>' . "\n";
    }









    echo '<h3>Alarme stummschalten</h3>' . "\n";
    if (FM\Rollen::darf($user, 'techniker')) {
        $stummBis = isset($daten['stumm_bis']) ? (int)$daten['stumm_bis'] : 0;
        if ($stummBis > 0) {
            echo '<p class="fm-form-help">Stummgeschaltet bis '
                . FM\Ui\Layout::esc(gmdate('Y-m-d H:i', $stummBis)) . ' UTC.</p>' . "\n";
        }
        echo '<form method="post" action="action.php" class="fm-aktion-form">' . "\n";
        echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<select name="stumm">' . "\n";
        foreach (FM\Ui\Site::STUMM_DAUERN as $schluessel => $sekunden) {
            if ($schluessel === 'aus' && $stummBis === 0) {
                continue;
            }
            $label = ($schluessel === 'aus') ? 'Stummschaltung aufheben' : ('fuer ' . $schluessel);
            echo '<option value="' . FM\Ui\Layout::esc((string)$schluessel) . '">'
                . FM\Ui\Layout::esc($label) . '</option>' . "\n";
        }
        echo '</select>' . "\n";
        echo '<button type="submit">Uebernehmen</button>' . "\n";
        echo '</form>' . "\n";
        echo '<p class="fm-form-help">Ein stummgeschalteter Standort meldet keine Alarme per '
            . 'E-Mail. In dieser Uebersicht bleibt er sichtbar.</p>' . "\n";
    } else {
        echo '<p class="fm-form-help">Dafuer fehlt die Berechtigung.</p>' . "\n";
    }

    echo '<h3>Verlauf der Auftraege</h3>' . "\n";
    if (empty($daten['auftraege'])) {
        echo '<p>Noch kein Auftrag.</p>' . "\n";
    } else {
        echo '<table class="fm-table"><thead><tr>'
            . '<th>Angelegt</th><th>Typ</th><th>Zustand</th><th>Versuche</th><th>Ergebnis</th></tr></thead><tbody>' . "\n";
        foreach ($daten['auftraege'] as $j) {
            echo '<tr>';
            echo '<td>' . FM\Ui\Layout::esc(site_zeitpunkt_text((int)$j['created_at'])) . '</td>';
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

    echo '<h3>Aufbewahrung (wirksam, inklusive Vorgabe)</h3>' . "\n";
    $retention = FM\Metrics::retentionFor($config);
    echo '<table class="fm-table"><thead><tr><th>Verdichtungsstufe</th><th>Aufbewahrung</th></tr></thead><tbody>' . "\n";
    foreach ($retention as $step => $ttl) {
        echo '<tr><td>' . (int)$step . ' s</td><td>' . (int)round($ttl / 86400) . ' Tage</td></tr>' . "\n";
    }
    echo '</tbody></table>' . "\n";
    echo '<p>Meldungen: ' . (int)FM\Events::keepDaysFor($config) . ' Tage.</p>' . "\n";

    echo '<h3>Historien-Auswahl (wirksam)</h3>' . "\n";
    $histKeys = FM\Metrics::histKeysFor($config);
    if (empty($histKeys)) {
        echo '<p>Historie ist fuer diesen Standort abgeschaltet.</p>' . "\n";
    } else {
        echo '<p>' . FM\Ui\Layout::esc(implode(', ', array_keys($histKeys))) . '</p>' . "\n";
    }

    echo '<h3>Backup-Zeitplan (Sollzustand)</h3>' . "\n";
    if (empty($desired) || !isset($desired['backup'])) {
        echo '<p>Noch nicht gesetzt - der Agent behaelt seine lokale Vorgabe.</p>' . "\n";
    } else {




        $json = json_encode($desired['backup'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            echo '<p>Der Sollzustand laesst sich nicht anzeigen (ungueltige Daten).</p>' . "\n";
        } else {
            echo '<pre>' . FM\Ui\Layout::esc($json) . '</pre>' . "\n";
        }
    }
    echo '</div>' . "\n";

    echo '</div>' . "\n";

    echo FM\Ui\Layout::foot();
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);


    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Auth::userById($pdo, (int)$session['user_id']);

    $siteId = isset($_GET['id']) ? (string)$_GET['id'] : '';
    $tab    = isset($_GET['tab']) ? (string)$_GET['tab'] : 'live';
    $msg    = isset($_GET['msg']) ? (string)$_GET['msg'] : '';

    $now   = time();
    $daten = FM\Ui\Site::daten($pdo, $siteId, $now);

    if (empty($daten['site'])) {
        http_response_code(404);
        echo FM\Ui\Layout::head('Standort nicht gefunden', 'fleet', $user);
        echo '<div class="fm-card"><div class="fm-banner fm-banner-danger">Dieser Standort ist unbekannt.</div>'
            . '<p><a href="index.php">Zurueck zur Flottenuebersicht</a></p></div>' . "\n";
        echo FM\Ui\Layout::foot();
        exit;
    }

    $sid  = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $csrf = FM\Ui\Layout::csrfToken($sid);

    site_seite_rendern($daten, $tab, $msg, $csrf, $user);
    exit;
}
