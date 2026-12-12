<?php
// Flottenuebersicht - der Bildschirm, den der Partner nach der Anmeldung
// sieht. Muss in zwei Sekunden zeigen, wo etwas nicht stimmt (Spec 7.1).
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG: kein Autoloader - jede hier benutzte Klasse wird explizit
// geladen (siehe login.php, an dieser Stelle sind in Subsystem 3 schon
// zwei Fatal Errors entstanden).
foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Rollen') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Fleet.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';
require_once __DIR__ . '/../lib/Lang.php';

// Kein "use" - siehe login.php: alle oeffentlichen Skripte schreiben die
// Klassen voll qualifiziert, damit es an jeder Stelle gleich aussieht.

/**
 * Formatiert eine Sekundenzahl menschenlesbar ("vor 5 Min."). NULL heisst
 * "noch nie" - siehe Fleet::rows(): last_seen und der juengste
 * Backup-Zeitstempel koennen NULL sein, und "vor 1787000000 Sekunden"
 * waere keine sinnvolle Ausgabe.
 */
function fleet_alter_text(?int $sekunden): string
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

/**
 * Baut den Link fuer eine Spaltenueberschrift: sortiert danach, kehrt die
 * Richtung um, wenn schon danach sortiert wird, und behaelt den aktiven
 * Filter bei.
 */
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

/**
 * Badge-CSS-Klasse je Zustand. 'info' bekommt bewusst die neutrale
 * "off"-Farbe statt einer Warnfarbe - ein frisch angemeldeter Standort ist
 * kein Befund (siehe Fleet::zustand()).
 */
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
            return FM\Lang::t('common.zustand_ok');
        case 'warn':
            return FM\Lang::t('common.zustand_warn');
        case 'error':
            return FM\Lang::t('common.zustand_error');
        default:
            return FM\Lang::t('common.zustand_info');
    }
}

/**
 * Tooltip-Text fuer das Zustands-Abzeichen (Nutzerwunsch: beim Ueberfahren
 * mit der Maus soll sichtbar sein, WARUM ein Standort nicht OK ist). Baut
 * auf FM\Ui\Fleet::gruende() auf (siehe dort, in $r['gruende'] bereits
 * mitgeliefert) - EINE Quelle der Wahrheit fuer "was zaehlt als Grund",
 * hier nur noch die Uebersetzung in Text. Leer bei 'ok' (dann gibt es
 * nichts zu erklaeren, siehe Aufrufstelle - kein title-Attribut).
 *
 * \n statt <br>: title ist ein rohes HTML-Attribut, kein Markup-Feld -
 * Browser stellen mehrere Zeilen darin ueber Zeilenumbrueche im Text dar.
 */
function fleet_gruende_tooltip(array $r): string
{
    if ($r['zustand'] === 'ok') {
        return '';
    }
    if ($r['zustand'] === 'info') {
        return FM\Lang::t('fleet.grund_info');
    }
    $texte = array();
    foreach ($r['gruende'] as $g) {
        switch ($g['schluessel']) {
            case 'heartbeat':
                $texte[] = FM\Lang::t('fleet.grund_heartbeat');
                break;
            case 'fehler':
                $texte[] = FM\Lang::tAnzahl('fleet.grund_fehler', (int)$r['fehler']);
                break;
            case 'backup_alt':
                $texte[] = FM\Lang::t('fleet.grund_backup_alt');
                break;
            case 'miniserver':
                $texte[] = FM\Lang::t(
                    'fleet.grund_miniserver',
                    (int)$r['ms_gesamt'] - (int)$r['ms_erreichbar'],
                    (int)$r['ms_gesamt']
                );
                break;
            case 'warn_meldung':
                $texte[] = FM\Lang::tAnzahl('fleet.grund_warn_meldung', (int)$r['warn_meldungen']);
                break;
        }
    }
    return implode("\n", $texte);
}

/**
 * Symbol je Zustand fuer die Kennzahl-Kacheln - einfache Zeichen statt
 * eines Icon-Fonts, siehe fm.css. Bewusst eigene Auswahl statt der
 * Sortierpfeile (&#9650;/&#9660;) oder des Loeschen-Kreuzes
 * (settings.php) - dieselben Zeichen an mehreren Stellen mit
 * unterschiedlicher Bedeutung waeren verwirrend.
 */
function fleet_tile_icon(string $zustand): string
{
    switch ($zustand) {
        case 'ok':
            return '&#10003;'; // Haekchen
        case 'warn':
            return '!';
        case 'error':
            return '&#10005;'; // Kreuz
        default:
            return 'i'; // Info
    }
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    // Session zuerst - bevor irgendetwas gelesen wird.
    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $now = time();
    $rows = FM\Ui\Fleet::rows($pdo, $now, FM\Rollen::standorteVon($user, $pdo));

    // Kartenpunkte VOR dem Filtern/Sortieren einsammeln - die Karte zeigt
    // immer ALLE Standorte (Nutzerwunsch), unabhaengig vom Zustandsfilter
    // der Tabelle darunter. Nur Standorte mit bekannter Position (siehe
    // Fleet::koordinaten()) tauchen ueberhaupt auf - ein Standort ganz ohne
    // Miniserver-Koordinaten hat schlicht keine Position zum Einzeichnen.
    $koordinaten  = FM\Ui\Fleet::koordinaten($pdo);
    $kartenPunkte = array();
    foreach ($rows as $r) {
        if (!isset($koordinaten[$r['id']])) {
            continue;
        }
        // Dieselben aufbereiteten Texte wie die Tabellenzeile (siehe unten,
        // foreach ueber $rows) - der Hover-Text auf der Karte darf nicht von
        // der Tabelle abweichen (Nutzerwunsch: "wie in der Tabelle gezeigt").
        // Fertig maskiertes HTML: fm-karte.js (gemeinsam mit miniserver.php)
        // baut daraus keinen eigenen String zusammen, siehe dortiger
        // Kopfkommentar.
        $tooltip = '<strong>' . FM\Ui\Layout::esc($r['name']) . '</strong><br>'
            . FM\Lang::t('common.label_zustand') . ': ' . FM\Ui\Layout::esc(fleet_zustand_label($r['zustand'])) . '<br>'
            . FM\Lang::t('common.zuletzt_gesehen') . ': ' . FM\Ui\Layout::esc(fleet_alter_text($r['alter_s'])) . '<br>'
            . FM\Lang::t('fleet.spalte_ms_erreichbar') . ': '
            . FM\Ui\Layout::esc(FM\Lang::t('common.x_von_y', (int)$r['ms_erreichbar'], (int)$r['ms_gesamt'])) . '<br>'
            . FM\Lang::t('fleet.spalte_letztes_backup') . ': ' . FM\Ui\Layout::esc(fleet_alter_text($r['backup_alter_s'])) . '<br>'
            . FM\Lang::t('common.meldungen') . ': ' . (int)$r['fehler'];

        $kartenPunkte[] = array(
            'lat'     => $koordinaten[$r['id']]['lat'],
            'lon'     => $koordinaten[$r['id']]['lon'],
            'zustand' => $r['zustand'],
            'href'    => 'site.php?' . http_build_query(array('id' => $r['id'])),
            'tooltip' => $tooltip,
        );
    }

    $zustandFilter = isset($_GET['zustand']) ? (string)$_GET['zustand'] : '';
    // Vorgabe: nach Standortname aufsteigend (A-Z, seit 2026-10-18 wie die
    // Gateway- und die Miniserver-Liste; vorher absteigend). NUR ohne 'dir'-Parameter, nicht
    // pauschal ohne 'sort' - jeder Spaltenkopf (fleet_sort_link()) schickt
    // beide Parameter explizit mit, ein fehlendes 'dir' kommt also nur beim
    // allerersten Aufruf der Seite vor.
    $sortSpalte    = isset($_GET['sort']) ? (string)$_GET['sort'] : 'name';
    $sortRichtung  = isset($_GET['dir']) ? ((string)$_GET['dir'] === 'desc' ? 'desc' : 'asc') : 'asc';

    // Zusammenfassung ueber ALLE Standorte, unabhaengig vom Filter - das ist
    // der Zwei-Sekunden-Ueberblick, der Filter ist nur die Vertiefung.
    $zaehlung = array('ok' => 0, 'warn' => 0, 'error' => 0, 'info' => 0);
    foreach ($rows as $r) {
        $zaehlung[$r['zustand']]++;
    }

    $rows = FM\Ui\Fleet::filtern($rows, $zustandFilter);
    $rows = FM\Ui\Fleet::sortieren($rows, $sortSpalte, $sortRichtung);

    // Leaflet ist selbst mitgeliefert (server/ui/assets/leaflet-1.9.4.*),
    // keine CDN-Bindung - dieselbe Unabhaengigkeit wie beim Rest der
    // Oberflaeche (siehe fm.css-Kopfkommentar zu Schriften). Die Kartenkacheln
    // selbst kommen zwangslaeufig von openstreetmap.org - das ist der Zweck
    // dieser Karte, keine Ausnahme von der Regel.
    $extraHead = '<link rel="stylesheet" href="assets/leaflet-1.9.4.css">' . "\n";
    echo FM\Ui\Layout::head(
        FM\Lang::t('nav.standorte'), 'fleet', $user, $extraHead, array(), true, FM\Ui\Layout::kontoFlashLesen($pdo),
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg), false,
        FM\Ui\ElementBanner::html($pdo, $cfg, $user, FM\Ui\Layout::csrfToken(
            FM\Ui\Layout::sid()
        ))
    );

    // Die Karte steht IMMER, auch ganz ohne einen einzigen Standort mit
    // bekannter Position - dann als Weltkarte ohne PINs (fm-karte.js:
    // fitWorld()), statt ganz zu fehlen. Ein leeres graues Rechteck waere
    // die Alternative gewesen (Leaflet-Container ohne Kartenkacheln) - eine
    // tatsaechliche Weltkarte sagt dagegen ehrlich "noch keine Position
    // bekannt", nicht "hier ist etwas kaputt".
    // data-static-block="karte": fm.js laesst dieses Element beim
    // automatischen Neuladen (planeAutoReload()) komplett unangetastet -
    // siehe dessen Kopfkommentar zu uebernehmeStatischeBloecke().
    echo '<div class="fm-card" data-static-block="karte">' . "\n";
    echo '<div id="fm-karte" class="fm-map"></div>' . "\n";
    // JSON_HEX_TAG: ein Standortname (fremde Eingabe, siehe unten bei der
    // Tabellenzeile) darf kein "</script>" enthalten koennen - der
    // HTML-Parser sucht danach unabhaengig vom type-Attribut.
    echo '<script type="application/json" id="fm-karte-daten">'
        . json_encode($kartenPunkte, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . '</script>' . "\n";
    echo '</div>' . "\n";

    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc(FM\Lang::t('fleet.uebersicht_titel')) . '</div>' . "\n";

    echo '<div class="fm-tile-grid">' . "\n";
    foreach (array('error' => 'common.zustand_error', 'warn' => 'common.zustand_warn',
                   'info' => 'common.zustand_info', 'ok' => 'common.zustand_ok') as $z => $schluessel) {
        echo '<div class="fm-tile fm-tile-' . $z . '">'
            . '<div class="fm-tile-head"><div class="fm-tile-label">' . FM\Ui\Layout::esc(FM\Lang::t($schluessel)) . '</div>'
            . '<span class="fm-tile-icon" aria-hidden="true">' . fleet_tile_icon($z) . '</span></div>'
            . '<div class="fm-tile-value fm-num">' . (int)$zaehlung[$z] . '</div></div>' . "\n";
    }
    echo '</div>' . "\n";

    // fm-filter-zeile: ohne diese Klasse erbt das Label die 260px-Breite
    // von .fm-form-label-text (fuer die Formulare der Einstellungsseiten
    // gedacht) - bei einem kurzen Wort wie "Zustand" ein sehr grosser,
    // sichtbarer Leerraum vor dem Dropdown. Derselbe Fund und Fix wie bei
    // miniserver.php (Partner-Rueckmeldung 2026-09-14).
    echo '<form method="get" action="index.php" class="fm-form-row fm-filter-zeile">' . "\n";
    echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('common.label_zustand')) . '</span>' . "\n";
    echo '<span class="fm-form-control"><select name="zustand" onchange="this.form.submit()">' . "\n";
    echo '<option value=""' . ($zustandFilter === '' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('common.alle')) . '</option>' . "\n";
    foreach (FM\Ui\Fleet::ZUSTAND_LISTE as $z) {
        $sel = ($zustandFilter === $z) ? ' selected' : '';
        echo '<option value="' . FM\Ui\Layout::esc($z) . '"' . $sel . '>'
            . FM\Ui\Layout::esc(fleet_zustand_label($z)) . '</option>' . "\n";
    }
    echo '</select></span></label>' . "\n";
    echo '<input type="hidden" name="sort" value="' . FM\Ui\Layout::esc($sortSpalte) . '">' . "\n";
    echo '<input type="hidden" name="dir" value="' . FM\Ui\Layout::esc($sortRichtung) . '">' . "\n";
    echo '</form>' . "\n";

    // Eigener Bildlauf-Container (Nutzerwunsch: Tabelle war auf schmalen
    // Bildschirmen nicht responsive) - dieselbe Absicherung wie
    // .fm-tabpanel-active bei den Standort-Reitern, aber hier gebraucht,
    // weil die Flottentabelle direkt in .fm-card steht, nicht in einem
    // Tabpanel. Ohne eigenen overflow-x waere die Tabelle (width:100%) auf
    // ein Telefon zusammengequetscht statt scrollbar.
    echo '<div class="fm-tabelle-wrap">' . "\n";
    echo '<table class="fm-table" id="fleet-tabelle">' . "\n<thead><tr>\n";
    echo '<th class="fm-col-zustand">' . fleet_sort_link('zustand', FM\Lang::t('common.label_zustand'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-standort">' . fleet_sort_link('name', FM\Lang::t('fleet.spalte_standort'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-zuletzt">' . fleet_sort_link('last_seen', FM\Lang::t('common.zuletzt_gesehen'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    // Gateways je Standort (mehrere Gateways, Variante B: eigene Spalte).
    echo '<th class="fm-col-gateways fm-num">' . fleet_sort_link('gateways_anzahl', FM\Lang::t('fleet.spalte_gateways'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-miniserver">' . fleet_sort_link('ms_erreichbar', FM\Lang::t('fleet.spalte_ms_erreichbar'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-backup">' . fleet_sort_link('backup_alter_s', FM\Lang::t('fleet.spalte_letztes_backup'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-meldungen">' . fleet_sort_link('fehler', FM\Lang::t('common.meldungen'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '</tr></thead>' . "\n<tbody>\n";

    if (empty($rows)) {
        $schluessel = ($zustandFilter !== '') ? 'fleet.keine_standorte_gefiltert' : 'fleet.keine_standorte';
        echo '<tr><td colspan="7">' . FM\Ui\Layout::esc(FM\Lang::t($schluessel)) . '</td></tr>' . "\n";
    }

    foreach ($rows as $r) {
        // data-row-href (initClickableRows(), fm.js): die ganze Zeile fuehrt
        // ins Standort-Detail, nicht nur der Name-Link darin (Nutzerwunsch).
        $ziel = 'site.php?' . http_build_query(array('id' => $r['id']));
        echo '<tr data-row-href="' . FM\Ui\Layout::esc($ziel) . '">' . "\n";
        $gruendeTooltip = fleet_gruende_tooltip($r);
        $tooltipAttr = ($gruendeTooltip !== '') ? ' title="' . FM\Ui\Layout::esc($gruendeTooltip) . '"' : '';
        echo '<td class="fm-col-zustand"><span class="fm-badge ' . fleet_badge_klasse($r['zustand']) . '"' . $tooltipAttr . '>'
            . FM\Ui\Layout::esc(fleet_zustand_label($r['zustand'])) . '</span></td>' . "\n";
        // Der Standortname stammt aus der Anmeldung eines Agenten - fremde
        // Eingabe, deshalb IMMER durch esc(). Der eigene Link bleibt
        // zusaetzlich zur klickbaren Zeile bestehen - u.a. fuer Rechtsklick
        // ("Link in neuem Tab oeffnen") und Tastaturbedienung.
        echo '<td class="fm-col-standort"><a href="' . FM\Ui\Layout::esc($ziel) . '">'
            . FM\Ui\Layout::esc($r['name']) . '</a></td>' . "\n";
        echo '<td class="fm-col-zuletzt">' . FM\Ui\Layout::esc(fleet_alter_text($r['alter_s'])) . '</td>' . "\n";
        // "2 von 2", nicht "2/2" - eine blanke Bruchschreibweise ohne
        // erklaerenden Spaltenkopf liest sich wie zwei unabhaengige Zahlen,
        // nicht wie "erreichbar von gesamt" (Partner-Rueckmeldung).
        echo '<td class="fm-col-gateways fm-num">' . (isset($r['gateways_anzahl']) ? (int)$r['gateways_anzahl'] : 1) . '</td>' . "\n";
        echo '<td class="fm-col-miniserver fm-num">' . FM\Ui\Layout::esc(FM\Lang::t('common.x_von_y', (int)$r['ms_erreichbar'], (int)$r['ms_gesamt'])) . '</td>' . "\n";
        echo '<td class="fm-col-backup">' . FM\Ui\Layout::esc(fleet_alter_text($r['backup_alter_s'])) . '</td>' . "\n";
        echo '<td class="fm-col-meldungen fm-num">' . (int)$r['fehler'] . '</td>' . "\n";
        echo '</tr>' . "\n";
    }

    echo '</tbody></table>' . "\n";
    echo '</div>' . "\n";
    echo '</div>' . "\n";

    // fm-karte.js definiert nur window.FMKarte.init() und ruft sie nicht
    // mehr selbst auf - das macht fm.js (initInhalt()), einmal beim ersten
    // Laden und erneut nach jedem sanften Neuladen des Seiteninhalts.
    echo '<script src="assets/leaflet-1.9.4.js"></script>' . "\n";
    echo '<script src="assets/fm-karte.js?v=' . FM\Ui\Layout::assetVersion('fm-karte.js') . '"></script>' . "\n";

    echo FM\Ui\Layout::foot();
    exit;
}
