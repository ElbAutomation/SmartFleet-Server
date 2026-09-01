<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).


declare(strict_types=1);

require_once __DIR__ . '/../../lib/ErrorHandler.php';
FM\ErrorHandler::install();

date_default_timezone_set('UTC');




foreach (array('Config', 'Db', 'Auth', 'Session') as $m) {
    require_once __DIR__ . '/../../lib/' . $m . '.php';
}
require_once __DIR__ . '/../../lib/Ui/Layout.php';
require_once __DIR__ . '/../../lib/Ui/Fleet.php';










function fleet_alter_text(?int $sekunden): string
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






function fleet_sort_link(string $spalte, string $label, string $aktSpalte, string $aktRichtung, string $zustandFilter): string
{
    $neueRichtung = ($aktSpalte === $spalte && $aktRichtung === 'asc') ? 'desc' : 'asc';
    $qs = http_build_query(array('sort' => $spalte, 'dir' => $neueRichtung, 'zustand' => $zustandFilter));
    $pfeil = '';
    if ($aktSpalte === $spalte) {
        $pfeil = ($aktRichtung === 'asc') ? ' &#9650;' : ' &#9660;';
    }
    return '<a href="index.php?' . FM\Ui\Layout::esc($qs) . '">' . FM\Ui\Layout::esc($label) . $pfeil . '</a>';
}






function fleet_badge_klasse(string $zustand): string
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

function fleet_zustand_label(string $zustand): string
{
    switch ($zustand) {
        case 'ok':
            return 'OK';
        case 'warn':
            return 'Warnung';
        case 'error':
            return 'Fehler';
        default:
            return 'Neu';
    }
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);


    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Auth::userById($pdo, (int)$session['user_id']);

    $now = time();
    $rows = FM\Ui\Fleet::rows($pdo, $now);

    $zustandFilter = isset($_GET['zustand']) ? (string)$_GET['zustand'] : '';
    $sortSpalte    = isset($_GET['sort']) ? (string)$_GET['sort'] : 'zustand';
    $sortRichtung  = (isset($_GET['dir']) && $_GET['dir'] === 'desc') ? 'desc' : 'asc';



    $zaehlung = array('ok' => 0, 'warn' => 0, 'error' => 0, 'neu' => 0);
    foreach ($rows as $r) {
        $zaehlung[$r['zustand']]++;
    }

    $rows = FM\Ui\Fleet::filtern($rows, $zustandFilter);
    $rows = FM\Ui\Fleet::sortieren($rows, $sortSpalte, $sortRichtung);

    echo FM\Ui\Layout::head('Flotte', 'fleet', $user);

    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-title">Flottenuebersicht</div>' . "\n";

    echo '<div class="fm-tile-grid">' . "\n";
    foreach (array('error' => 'Fehler', 'warn' => 'Warnung', 'neu' => 'Neu', 'ok' => 'OK') as $z => $label) {
        echo '<div class="fm-tile"><div class="fm-tile-label">' . FM\Ui\Layout::esc($label) . '</div>'
            . '<div class="fm-tile-value fm-num">' . (int)$zaehlung[$z] . '</div></div>' . "\n";
    }
    echo '</div>' . "\n";

    echo '<form method="get" action="index.php" class="fm-form-row">' . "\n";
    echo '<label class="fm-form-label"><span class="fm-form-label-text">Zustand</span>' . "\n";
    echo '<span class="fm-form-control"><select name="zustand" onchange="this.form.submit()">' . "\n";
    echo '<option value=""' . ($zustandFilter === '' ? ' selected' : '') . '>alle</option>' . "\n";
    foreach (FM\Ui\Fleet::ZUSTAND_LISTE as $z) {
        $sel = ($zustandFilter === $z) ? ' selected' : '';
        echo '<option value="' . FM\Ui\Layout::esc($z) . '"' . $sel . '>'
            . FM\Ui\Layout::esc(fleet_zustand_label($z)) . '</option>' . "\n";
    }
    echo '</select></span></label>' . "\n";
    echo '<input type="hidden" name="sort" value="' . FM\Ui\Layout::esc($sortSpalte) . '">' . "\n";
    echo '<input type="hidden" name="dir" value="' . FM\Ui\Layout::esc($sortRichtung) . '">' . "\n";
    echo '</form>' . "\n";

    echo '<table class="fm-table">' . "\n<thead><tr>\n";
    echo '<th>' . fleet_sort_link('zustand', 'Zustand', $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . fleet_sort_link('name', 'Standort', $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . fleet_sort_link('last_seen', 'Zuletzt gesehen', $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . fleet_sort_link('ms_erreichbar', 'Miniserver', $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . fleet_sort_link('backup_alter_s', 'Letztes Backup', $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . fleet_sort_link('fehler', 'Meldungen', $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '</tr></thead>' . "\n<tbody>\n";

    if (empty($rows)) {
        echo '<tr><td colspan="6">Keine Standorte' . ($zustandFilter !== '' ? ' in diesem Zustand' : '') . '.</td></tr>' . "\n";
    }

    foreach ($rows as $r) {
        echo '<tr>' . "\n";
        echo '<td><span class="fm-badge ' . fleet_badge_klasse($r['zustand']) . '">'
            . FM\Ui\Layout::esc(fleet_zustand_label($r['zustand'])) . '</span></td>' . "\n";



        echo '<td><a href="site.php?' . FM\Ui\Layout::esc(http_build_query(array('id' => $r['id']))) . '">'
            . FM\Ui\Layout::esc($r['name']) . '</a></td>' . "\n";
        echo '<td>' . FM\Ui\Layout::esc(fleet_alter_text($r['alter_s'])) . '</td>' . "\n";
        echo '<td class="fm-num">' . (int)$r['ms_erreichbar'] . ' / ' . (int)$r['ms_gesamt'] . '</td>' . "\n";
        echo '<td>' . FM\Ui\Layout::esc(fleet_alter_text($r['backup_alter_s'])) . '</td>' . "\n";
        echo '<td class="fm-num">' . (int)$r['fehler'] . '</td>' . "\n";
        echo '</tr>' . "\n";
    }

    echo '</tbody></table>' . "\n";
    echo '</div>' . "\n";

    echo FM\Ui\Layout::foot();
    exit;
}
