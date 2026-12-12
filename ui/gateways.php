<?php
declare(strict_types=1);

// Hauptreiter "Gateways" (Nutzerwunsch 2026-10-07): alle Gateways aller
// Standorte, die der Nutzer sehen darf - LoxBerrys mit Plugin und
// SmartFleet-Gateways -, analog zum Reiter "Miniserver" (miniserver.php):
// Filter nach Zustand, sortierbare Spalten. Der Name fuehrt auf die Seite
// des Gateways, der Standort auf die Standortseite.

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen', 'Events', 'Lizenz', 'Nummern') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Ui/Geraetebox.php';
require_once __DIR__ . '/../lib/Ui/Gateways.php';
require_once __DIR__ . '/../lib/Ui/GatewayListe.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';
require_once __DIR__ . '/../lib/Lang.php';

function gw_alter_text(?int $sekunden): string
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

function gw_sort_link(string $spalte, string $label, string $aktSpalte, string $aktRichtung, string $zustandFilter): string
{
    $neueRichtung = ($aktSpalte === $spalte && $aktRichtung === 'asc') ? 'desc' : 'asc';
    $qs = http_build_query(array('sort' => $spalte, 'dir' => $neueRichtung, 'zustand' => $zustandFilter));
    $pfeil = '';
    if ($aktSpalte === $spalte) {
        $pfeil = ($aktRichtung === 'asc') ? ' &#9650;' : ' &#9660;';
    }
    return '<a href="gateways.php?' . FM\Ui\Layout::esc($qs) . '">' . FM\Ui\Layout::esc($label) . $pfeil . '</a>';
}

/** Die Tabelle (eigene Funktion, damit sie sich ohne Datenbank pruefen laesst). */
function gw_liste_tabelle_rendern(array $rows, string $sortSpalte, string $sortRichtung, string $zustandFilter): void
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $th = function (string $spalte, string $lang, string $klasse = '') use ($sortSpalte, $sortRichtung, $zustandFilter): string {
        return '<th' . ($klasse !== '' ? ' class="' . $klasse . '"' : '') . '>'
            . gw_sort_link($spalte, FM\Lang::t($lang), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    };
    echo '<div class="fm-tabelle-wrap">' . "\n";
    echo '<table class="fm-table" id="gateway-liste-tabelle">' . "\n<thead><tr>\n";
    echo $th('zustand', 'common.label_zustand');
    echo $th('name', 'site.spalte_gateway');
    echo $th('site_name', 'fleet.spalte_standort');
    echo $th('typ', 'site.spalte_typ', 'fm-col-typ');
    echo $th('serial', 'ms.spalte_seriennummer', 'fm-col-serial');
    echo $th('version', 'ms.spalte_version', 'fm-col-firmware');
    echo $th('miniserver', 'site.spalte_miniserver_anzahl', 'fm-num');
    echo $th('last_seen', 'common.zuletzt_gesehen');
    echo '</tr></thead>' . "\n<tbody>\n";

    if (empty($rows)) {
        $schluessel = ($zustandFilter !== '') ? 'gw.keine_gateways_gefiltert' : 'gw.keine_gateways';
        echo '<tr><td colspan="8">' . $esc(FM\Lang::t($schluessel)) . '</td></tr>' . "\n";
    }
    foreach ($rows as $r) {
        // Namen stammen aus der Meldung eines Gateways - fremde Eingabe,
        // deshalb immer durch esc().
        $typ = FM\Lang::t($r['typ'] === 'esp32' ? 'common.geraetetyp_gateway' : 'common.geraetetyp_loxberry');
        $ziel = FM\Ui\Miniservers::geraetUrl($r['site_id'], (int)$r['msno']);
        // data-row-href (initClickableRows(), fm.js): die ganze Zeile fuehrt
        // auf die Seite des Gateways, wie in der Standortuebersicht.
        echo '<tr data-row-href="' . $esc($ziel) . '">' . "\n";
        echo '<td><span class="fm-badge ' . FM\Ui\Geraetebox::badgeKlasse($r['zustand']) . '">'
            . $esc(FM\Ui\Geraetebox::zustandLabel($r['zustand'])) . '</span></td>' . "\n";
        echo '<td><a href="' . $esc($ziel) . '">' . $esc((string)$r['name']) . '</a></td>' . "\n";
        echo '<td><a href="site.php?' . $esc(http_build_query(array('id' => $r['site_id']))) . '">' . $esc((string)$r['site_name']) . '</a></td>' . "\n";
        echo '<td class="fm-col-typ">' . $esc($typ) . '</td>' . "\n";
        echo '<td class="fm-col-serial">' . $esc(FM\Ui\Gateways::seriennummer((string)$r['typ'], (string)$r['serial'])) . '</td>' . "\n";
        echo '<td class="fm-col-firmware">' . $esc((string)$r['version'] !== '' ? (string)$r['version'] : '-') . '</td>' . "\n";
        echo '<td class="fm-num">' . (int)$r['miniserver'] . '</td>' . "\n";
        echo '<td>' . $esc(gw_alter_text($r['alter_s'])) . '</td>' . "\n";
        echo '</tr>' . "\n";
    }
    echo '</tbody></table>' . "\n";
    echo '</div>' . "\n";
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    // Session zuerst - bevor irgendetwas gelesen wird.
    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);
    $flash   = FM\Ui\Layout::flashLesen($pdo);

    $now  = time();
    $rows = FM\Ui\GatewayListe::rows($pdo, $now, FM\Rollen::standorteVon($user, $pdo));

    $zustandFilter = isset($_GET['zustand']) ? (string)$_GET['zustand'] : '';
    $sortSpalte    = isset($_GET['sort']) ? (string)$_GET['sort'] : 'site_name';
    $sortRichtung  = isset($_GET['dir']) ? ((string)$_GET['dir'] === 'desc' ? 'desc' : 'asc') : 'asc';
    $rows = FM\Ui\GatewayListe::filtern($rows, $zustandFilter);
    $rows = FM\Ui\GatewayListe::sortieren($rows, $sortSpalte, $sortRichtung);

    echo FM\Ui\Layout::head(
        FM\Lang::t('nav.gateways'), 'gateways', $user, '', array(), true, $flash['konto'],
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg), false,
        FM\Ui\ElementBanner::html($pdo, $cfg, $user, FM\Ui\Layout::csrfToken(
            FM\Ui\Layout::sid()
        ))
    );

    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc(FM\Lang::t('nav.gateways')) . '</div>' . "\n";
    // Filter nach Zustand wie im Reiter "Miniserver".
    echo '<form method="get" action="gateways.php" class="fm-form-row fm-filter-zeile">' . "\n";
    echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('common.label_zustand')) . '</span>' . "\n";
    echo '<span class="fm-form-control"><select name="zustand" onchange="this.form.submit()">' . "\n";
    echo '<option value=""' . ($zustandFilter === '' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('common.alle')) . '</option>' . "\n";
    foreach (FM\Ui\Miniservers::ZUSTAND_LISTE as $z) {
        echo '<option value="' . FM\Ui\Layout::esc($z) . '"' . ($zustandFilter === $z ? ' selected' : '') . '>'
            . FM\Ui\Layout::esc(FM\Ui\Geraetebox::zustandLabel($z)) . '</option>' . "\n";
    }
    echo '</select></span></label>' . "\n";
    echo '<input type="hidden" name="sort" value="' . FM\Ui\Layout::esc($sortSpalte) . '">' . "\n";
    echo '<input type="hidden" name="dir" value="' . FM\Ui\Layout::esc($sortRichtung) . '">' . "\n";
    echo '</form>' . "\n";

    gw_liste_tabelle_rendern($rows, $sortSpalte, $sortRichtung, $zustandFilter);
    echo '</div>' . "\n"; // .fm-card

    echo FM\Ui\Layout::foot();
    exit;
}
