<?php
// Vollbild-Verlauf EINER Systemkennzahl (CPU/Temperatur/RAM/Heap) eines
// Miniservers oder LoxBerry - hinter der Lupe der Verlaufs-Kacheln in
// miniserver.php. Heisst seit der generischen Chart-Vollansicht (Phase 2)
// jetzt "systemchart.php" (ehemals server/ui/chart.php) - reiner Namenstausch,
// gleiches Verhalten wie zuvor.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen', 'Metrics', 'ChartFreigabe', 'Nummern', 'Spanne') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';
require_once __DIR__ . '/../lib/Ui/FreigabeModal.php';
require_once __DIR__ . '/../lib/Systemmetriken.php';
require_once __DIR__ . '/../lib/Lang.php';

/**
 * Welche Kennzahlen diese Seite kennt - Schluessel ist der URL-Parameter
 * "metrik". Jede traegt eine oder mehrere Reihen (Temperatur: zwei), deren
 * "name" ein Lang-Schluessel ist, keine feste Zeichenkette - dieselbe
 * Uebersetzungspflicht wie im Rest der Partner-UI. 'umrechnen' markiert die
 * einzige Reihe, die vor der Anzeige umgerechnet wird (Heap kB -> MB,
 * Nutzerwunsch: absolut statt Prozent).
 *
 * Der Koerper liegt seit 2026-09-23 in FM\Systemmetriken (geteilt mit der
 * Geraeteseite und den Dashboard-Kacheln); diese Funktion bleibt als
 * Einstiegspunkt stehen, damit keine Aufrufstelle angefasst werden muss.
 */
function ms_verlauf_metriken(): array
{
    return FM\Systemmetriken::miniserver();
}

/**
 * Wie ms_verlauf_metriken(), aber fuer den LoxBerry selbst (msno=0) - drei
 * statt vier Kennzahlen (kein Heap/zweiter Temperaturfuehler), scope 'lb'
 * statt 'ms' bei jeder Reihe (siehe ms_verlauf_reihen_lesen()). RAM kommt
 * bereits als Prozentwert vom Agenten, keine 'umrechnen'-Stufe noetig.
 *
 * Der Koerper liegt seit 2026-09-23 in FM\Systemmetriken (geteilt mit der
 * Geraeteseite und den Dashboard-Kacheln); diese Funktion bleibt als
 * Einstiegspunkt stehen, damit keine Aufrufstelle angefasst werden muss.
 */
function lb_verlauf_metriken(): array
{
    return FM\Systemmetriken::loxberry();
}

/**
 * Liest die Reihen EINER Kennzahl fuer EINE Stufe - reine Funktion auf
 * FM\Metrics::historie(), siehe dort fuer die Verdichtungslogik (Mittelwert
 * je Eimer).
 *
 * Der Koerper liegt seit 2026-09-23 in FM\Systemmetriken (geteilt mit der
 * Geraeteseite und den Dashboard-Kacheln); diese Funktion bleibt als
 * Einstiegspunkt stehen, damit keine Aufrufstelle angefasst werden muss.
 *
 * @return array<int,array{name:string,rolle:string,daten:array<int,array{0:int,1:float}>}>
 */
function ms_verlauf_reihen_lesen(PDO $pdo, string $siteId, int $msno, array $reihenDef, int $step, int $von, int $bis, string $scope = 'ms'): array
{
    return FM\Systemmetriken::reihenLesen($pdo, $siteId, $msno, $reihenDef, $step, $von, $bis, $scope, FM\Chart::HISTORIE_MAX_EINZEL);
}

/** Beide Fenster einer Kennzahl in Sekunden, ohne Frist ab dem aeltesten Wert (FM\Spanne::reihe()). */
function ms_verlauf_spanne(PDO $pdo, string $siteId, int $msno, array $reihenDef, array $frist, int $now, string $scope): array
{
    return FM\Spanne::reihe($frist, $now, function (int $step) use ($pdo, $siteId, $msno, $reihenDef, $scope): ?int {
        return FM\Metrics::aeltester($pdo, $siteId, $scope, $msno, array_column($reihenDef, 'mkey'), $step);
    });
}

/**
 * Reine Ausgabefunktion, kein Datenbankzugriff - dasselbe Testbarkeits-
 * Muster wie site_seite_rendern()/ms_geraet_seite_rendern().
 *
 * @param array{site_id:string,site_name:string,msno:int,ms_name:string} $kontext
 * @param array{metrik_key:string,label:string,einheit:string,fein:array,grob:array} $daten
 */
function ms_verlauf_seite_rendern(
    array $kontext, array $daten, array $user, ?array $kontoFlash, bool $remoteSupportAktiv, ?array $securityCfg,
    // Fertiges Markup des Streifens "Neue Bausteindaten"
    // (FM\Ui\ElementBanner::html(), leer = kein Streifen).
    string $elementBanner = '',
    bool $freigabeAktiv = false, string $csrf = '', bool $darfFreigeben = false
): void {
    $siteUrl = 'site.php?' . http_build_query(array('id' => $kontext['site_id']));
    $msUrl   = 'miniserver.php?' . http_build_query(array('site' => $kontext['site_id'], 'msno' => $kontext['msno']));
    $titel   = FM\Lang::t($daten['label']) . ' - ' . $kontext['ms_name'];

    $extraHead = '<script src="assets/echarts-5.6.0.min.js?v=' . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n"
        . '<script src="assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";

    // Standort und Miniserver als ZWEI eigene Breadcrumb-Glieder (Nutzerfund:
    // in einem einzigen Glied zusammengefasst, liess sich der Standort nicht
    // separat anspringen) - derselbe Aufbau wie ms_geraet_seite_rendern() in
    // miniserver.php (Standorte -> Standort -> Geraet), hier nur um die
    // Kennzahl als viertes Glied ergaenzt.
    echo FM\Ui\Layout::head($titel, 'miniserver', $user, $extraHead, array(
        array('label' => FM\Lang::t('nav.standorte'), 'href' => 'index.php'),
        array('label' => $kontext['site_name'], 'href' => $siteUrl),
        array('label' => $kontext['ms_name'], 'href' => $msUrl),
        array('label' => FM\Lang::t($daten['label'])),
    ), false, $kontoFlash, $remoteSupportAktiv, $securityCfg, false, $elementBanner);

    $grobSek = isset($daten['spanne'][3600]) ? (int)$daten['spanne'][3600] : FM\Metrics::RETENTION[3600];
    $feinSek = isset($daten['spanne'][300]) ? (int)$daten['spanne'][300] : FM\Metrics::RETENTION[300];
    // 'frist' mit null = ohne Frist; dann nennen die Knoepfe keine Laenge.
    $frist = isset($daten['frist']) ? $daten['frist'] : array('fein' => $feinSek, 'grob' => $grobSek);
    echo '<div class="fm-card fm-verlauf-vollbild">' . "\n";
    echo '<div class="fm-verlauf-vollbild-kopf">' . "\n";
    echo '<div>' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc(FM\Lang::t($daten['label'])) . '</div>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc($kontext['site_name'] . ' · ' . $kontext['ms_name']) . '</p>' . "\n";
    echo '</div>' . "\n";
    echo '<div class="fm-verlauf-werkzeugleiste">' . "\n";
    echo '<div class="fm-verlauf-bereich" role="group" aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zeitraum')) . '">' . "\n";
    echo '<button type="button" class="fm-verlauf-bereich-knopf fm-aktiv" data-stufe="fein">' . FM\Ui\Layout::esc(FM\Spanne::text($frist['fein'])) . '</button>' . "\n";
    echo '<button type="button" class="fm-verlauf-bereich-knopf" data-stufe="grob">' . FM\Ui\Layout::esc(FM\Spanne::text($frist['grob'], true)) . '</button>' . "\n";
    echo '</div>' . "\n";
    // Download, Bild-Export, Bereich-Zoom, Freigabe, automatische
    // Aktualisierung (Nutzerwunsch) - eigene quadratische Knopf-Klasse, auf
    // dieselbe Hoehe wie der Zeitraum-Umschalter vermessen, rechts davon.
    echo '<div class="fm-verlauf-werkzeug">' . "\n";
    echo '<button type="button" class="fm-verlauf-icon-knopf" data-verlauf-download '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_download')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_download')) . '">' . FM\Ui\Layout::iconDownload() . '</button>' . "\n";
    echo '<button type="button" class="fm-verlauf-icon-knopf" data-verlauf-bild '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_bild')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_bild')) . '">' . FM\Ui\Layout::iconKamera() . '</button>' . "\n";
    echo '<button type="button" class="fm-verlauf-icon-knopf" data-verlauf-zoom-bereich '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zoom_bereich')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zoom_bereich')) . '">' . FM\Ui\Layout::iconBereichZoom() . '</button>' . "\n";
    // Spec 4.1: NUR fuer Administratoren - dieselbe Schranke wie in chart.php,
    // samt Popup und freigabe.js weiter unten.
    if ($darfFreigeben) {
        echo '<button type="button" class="fm-verlauf-icon-knopf' . ($freigabeAktiv ? ' fm-verlauf-icon-knopf-freigabe-aktiv' : '') . '" '
            . 'data-freigabe-oeffnen data-art="system" data-ziel-a="' . FM\Ui\Layout::esc($daten['metrik_key']) . '" '
            . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('freigabe.knopf_titel')) . '" '
            . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('freigabe.knopf_titel')) . '">' . FM\Ui\Layout::iconTeilen() . '</button>' . "\n";
    }
    // Standardmaessig ein (Nutzerwunsch: Daueranzeige auf einem Monitor).
    echo '<button type="button" class="fm-verlauf-icon-knopf fm-aktiv" data-verlauf-auto-refresh aria-pressed="true" '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_auto_refresh')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_auto_refresh')) . '">' . FM\Ui\Layout::iconAktualisieren() . '</button>' . "\n";
    echo '</div>' . "\n";
    echo '</div>' . "\n";

    // Ueber ALLE Reihen pruefen, nicht nur die erste - bei der Temperatur-
    // Kennzahl koennte sonst eine leere CPU-Reihe faelschlich "keine Daten"
    // anzeigen, obwohl STM32 welche hat.
    $hatDaten = false;
    foreach (array_merge($daten['fein'], $daten['grob']) as $reihe) {
        if (!empty($reihe['daten'])) {
            $hatDaten = true;
            break;
        }
    }
    if ($hatDaten) {
        echo '<div class="fm-verlauf-vollbild-chart" id="fm-verlauf-vollbild"></div>' . "\n";
        echo '<p class="fm-verlauf-vollbild-hinweis fm-verlauf-hinweis-maus">' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_hinweis')) . '</p>' . "\n";
        echo '<p class="fm-verlauf-vollbild-hinweis fm-verlauf-hinweis-touch">' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_hinweis_touch')) . '</p>' . "\n";
    } else {
        echo '<div class="fm-banner fm-banner-info">' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</div>' . "\n";
    }
    echo '</div>' . "\n";

    // Popup-Markup, freigabe.js und Knopf-Verdrahtung VOR jedem anderen
    // Inline-Skript und AUSSERHALB von $hatDaten - Begruendung wortgleich wie
    // in chart.php: hinter dem grossen Skriptblock war window.FMFreigabe noch
    // undefined, und innerhalb von $hatDaten blieb der Knopf bei einer
    // Kennzahl ohne Messwerte tot.
    if ($darfFreigeben) {
        echo FM\Ui\FreigabeModal::html($csrf, $frist['fein']);
        echo '<script src="assets/freigabe.js?v=' . FM\Ui\Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
        echo '<script>' . "\n"
            . '(function () {' . "\n"
            . '  var freigabeKnopf = document.querySelector("[data-freigabe-oeffnen]");' . "\n"
            . '  if (freigabeKnopf && window.FMFreigabe) {' . "\n"
            . '    freigabeKnopf.addEventListener("click", function () {' . "\n"
            . '      window.FMFreigabe.oeffnen({' . "\n"
            . '        site: ' . json_encode($kontext['site_id']) . ', msno: ' . (int)$kontext['msno'] . ',' . "\n"
            . '        art: freigabeKnopf.dataset.art, zielA: freigabeKnopf.dataset.zielA, zielB: freigabeKnopf.dataset.zielB,' . "\n"
            . '        knopf: freigabeKnopf' . "\n"
            . '      });' . "\n"
            . '    });' . "\n"
            . '  }' . "\n"
            . '})();' . "\n"
            . '</script>' . "\n";
    }

    if ($hatDaten) {
        // spanne_fein/spanne_grob (in Millisekunden) legen die FESTE
        // Achsenbreite in FMCharts.verlaufGross() fest - die Aufbewahrung
        // des Standorts (Metrics::retentionFor), nicht in JS dupliziert.
        echo '<script type="application/json" id="fm-verlauf-vollbild-daten">'
            . json_encode(array(
                'einheit'     => $daten['einheit'],
                'fein'        => $daten['fein'],
                'grob'        => $daten['grob'],
                'spanne_fein' => $feinSek * 1000,
                'spanne_grob' => $grobSek * 1000,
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
            . '  document.querySelectorAll(".fm-verlauf-bereich .fm-verlauf-bereich-knopf").forEach(function (btn) {' . "\n"
            . '    btn.addEventListener("click", function () {' . "\n"
            . '      document.querySelectorAll(".fm-verlauf-bereich .fm-verlauf-bereich-knopf").forEach(function (b) { b.classList.remove("fm-aktiv"); });' . "\n"
            . '      btn.classList.add("fm-aktiv");' . "\n"
            . '      aktuelleStufe = btn.dataset.stufe;' . "\n"
            . '      zeichnen();' . "\n"
            . '    });' . "\n"
            . '  });' . "\n"
            . '  var downloadKnopf = document.querySelector("[data-verlauf-download]");' . "\n"
            . '  if (downloadKnopf) {' . "\n"
            . '    downloadKnopf.addEventListener("click", function () {' . "\n"
            . '      var sichtbar = window.FMCharts.serienImSichtbarenBereich("fm-verlauf-vollbild", d[aktuelleStufe]);' . "\n"
            . '      var basis = ' . json_encode(FM\Lang::t($daten['label'])) . '.replace(/[^\p{L}\p{N}]+/gu, "_");' . "\n"
            . '      window.FMCharts.csvExport(basis + "_" + aktuelleStufe + ".csv", sichtbar);' . "\n"
            . '    });' . "\n"
            . '  }' . "\n"
            . '  var bildKnopf = document.querySelector("[data-verlauf-bild]");' . "\n"
            . '  if (bildKnopf) {' . "\n"
            . '    bildKnopf.addEventListener("click", function () {' . "\n"
            . '      var basis = ' . json_encode(FM\Lang::t($daten['label'])) . '.replace(/[^\p{L}\p{N}]+/gu, "_");' . "\n"
            . '      window.FMCharts.bildExport("fm-verlauf-vollbild", basis + "_" + aktuelleStufe + ".png");' . "\n"
            . '    });' . "\n"
            . '  }' . "\n"
            . '  var zoomKnopf = document.querySelector("[data-verlauf-zoom-bereich]");' . "\n"
            . '  if (zoomKnopf) {' . "\n"
            . '    zoomKnopf.addEventListener("click", function () {' . "\n"
            . '      window.FMCharts.bereichZoomAktivieren("fm-verlauf-vollbild");' . "\n"
            . '    });' . "\n"
            . '  }' . "\n"
            // Freigabe-Verdrahtung steht oben, ausserhalb von $hatDaten; der
            // Auto-Refresh bleibt hier, er braucht ein Diagramm.
            . '  window.FMCharts.autoRefreshEinrichten(document.querySelector("[data-verlauf-auto-refresh]"), 60 * 1000);' . "\n"
            . '})();' . "\n"
            . '</script>' . "\n";
    }

    echo FM\Ui\Layout::foot();
}

/**
 * Ist $msno ein Gateway (LoxBerry oder SmartFleet-Gateway) des Standorts?
 * Dann die Standortzeile mit den Angaben DIESES Gateways (Store::siteById()
 * mit Geraet), sonst null. Seit mehreren Gateways je Standort ist das nicht
 * mehr nur msno 0 (Spec 2026-10-06-mehrere-geraete).
 */
function systemchart_geraet(PDO $pdo, string $siteId, int $msno): ?array
{
    if ($msno < 0 || !FM\Nummern::istGeraet($pdo, $siteId, $msno)) {
        return null;
    }
    $geraet = FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
    $site = (new FM\Store($pdo))->siteById($siteId, $geraet);
    return empty($site) ? null : $site;
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $siteId = isset($_GET['site']) ? (string)$_GET['site'] : '';
    $msno   = isset($_GET['msno']) && is_numeric($_GET['msno']) ? (int)$_GET['msno'] : -1;
    // msno=0 steht fuer den LoxBerry selbst (siehe FM\Ui\Miniservers::
    // geraetUrl() und ms_geraet_finden() in miniserver.php) - eigener
    // Kennzahlenkatalog (lb_-mkeys, scope 'lb') statt der Miniserver-Reihen.
    // Seit mehreren Gateways je Standort jede Geraetenummer, nicht nur 0.
    $geraetSite = $siteId !== '' ? systemchart_geraet($pdo, $siteId, $msno) : null;
    $istLoxberry = $geraetSite !== null;
    $metrikKey = isset($_GET['metrik']) ? (string)$_GET['metrik'] : '';
    $metriken  = $istLoxberry ? lb_verlauf_metriken() : ms_verlauf_metriken();
    if (!isset($metriken[$metrikKey])) {
        $metrikKey = 'cpu';
    }
    $metrik = $metriken[$metrikKey];
    $scope = $istLoxberry ? 'lb' : 'ms';

    $store = new FM\Store($pdo);
    $site  = $istLoxberry ? $geraetSite : ($siteId !== '' ? $store->siteById($siteId) : null);
    $msDaten = null;
    if (!empty($site) && $istLoxberry) {
        // Keine eigene fm_miniserver-Zeile fuer den LoxBerry - derselbe
        // Ruecksetzwert wie ueberall sonst (FM\Ui\Miniservers::loxberryName()).
        $msDaten = array('name' => FM\Ui\Miniservers::loxberryName($site));
    } elseif (!empty($site) && $msno >= 0) {
        foreach ($store->miniservers($siteId) as $m) {
            if ((int)$m['msno'] === $msno) {
                $msDaten = $m;
                break;
            }
        }
    }

    // Ein SmartFleet-Gateway (ESP32) steht auf msno 0 an Stelle des LoxBerry,
    // hat aber eigene Kennzahlen.
    if (!empty($site) && $istLoxberry && isset($site['agent_typ']) && $site['agent_typ'] === 'esp32') {
        $metriken = FM\Systemmetriken::esp32();
        // Neu aus der Anfrage: der LoxBerry-Katalog oben hat einen ihm
        // unbekannten Schluessel (heap, rssi) schon auf 'cpu' gesetzt.
        $metrikKey = isset($_GET['metrik']) ? (string)$_GET['metrik'] : '';
        if (!isset($metriken[$metrikKey])) {
            $metrikKey = 'speicher';
        }
        $metrik = $metriken[$metrikKey];
    }

    // Rollen pro Standort (2026-09-17, Review-Fund finale Pruefrunde): bis
    // hierhin gab es fuer systemchart.php gar keine Zugriffspruefung - jede
    // angemeldete Rolle konnte den Verlauf eines beliebigen Standorts sehen,
    // wenn sie dessen ID kannte. Derselbe Fehlercode wie bei einem
    // unbekannten Standort, damit die Antwort nicht verraet, ob es den
    // Standort gibt, nur eben nicht fuer diesen Nutzer.
    if (empty($site) || $msDaten === null || !FM\Rollen::darfAmStandort($user, $siteId, 'betrachter', $pdo)) {
        FM\Ui\Layout::nichtGefunden($pdo, $cfg, $user, 'ms', FM\Ui\Layout::kontoFlashLesen($pdo));
    }

    $now = time();
    // Die Frist des Standorts, nicht die Vorgabe: eine in den Einstellungen
    // verlaengerte Aufbewahrung fuellte sonst die Tabelle, ohne dass der
    // Verlauf die aelteren Werte je zeigte (bis 1.6.2).
    $frist = FM\Spanne::standort($pdo, $cfg, $siteId)['system'];
    $s = ms_verlauf_spanne($pdo, $siteId, $msno, $metrik['reihen'], $frist, $now, $scope);
    $spanne = array(300 => $s['fein'], 3600 => $s['grob']);
    $kontext = array(
        'site_id' => $siteId, 'site_name' => (string)$site['name'],
        'msno' => $msno, 'ms_name' => (string)$msDaten['name'],
    );
    $daten = array(
        'metrik_key' => $metrikKey, 'label' => $metrik['label'], 'einheit' => $metrik['einheit'],
        'fein' => ms_verlauf_reihen_lesen($pdo, $siteId, $msno, $metrik['reihen'], 300, $now - $spanne[300], $now, $scope),
        'grob' => ms_verlauf_reihen_lesen($pdo, $siteId, $msno, $metrik['reihen'], 3600, $now - $spanne[3600], $now, $scope),
        'spanne' => $spanne, 'frist' => $frist,
    );

    $csrf = FM\Ui\Layout::csrfToken(FM\Ui\Layout::sid());
    $freigabeAktiv = FM\ChartFreigabe::finden(
        $pdo, $siteId, $msno, 'system', FM\ChartFreigabe::ziel('system', $metrikKey)
    ) !== null;
    // Spec 4.1: dieselbe Mindestrolle wie FreigabeApi::MIN.
    $darfFreigeben = FM\Rollen::darfAmStandort($user, $siteId, 'administrator', $pdo);

    ms_verlauf_seite_rendern(
        $kontext, $daten, $user, FM\Ui\Layout::kontoFlashLesen($pdo),
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg),
        FM\Ui\ElementBanner::html($pdo, $cfg, $user, $csrf),
        $freigabeAktiv, $csrf, $darfFreigeben
    );
    exit;
}
