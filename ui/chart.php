<?php
// Vollbild-Verlauf EINES Chart-Werts (Phase 2 "Darstellung") - hinter der
// Lupe der Mini-Karten im Reiter "Charts" (charts-view.js). Adressiert
// ueber site+msno+block_uuid(b)+out_name(o), nicht ueber einen festen
// Kennzahlenkatalog wie systemchart.php (die frueheren Systemkennzahlen-
// Kacheln CPU/Temperatur/RAM/Heap - dieselbe UX, andere Datenquelle:
// FM\Chart::historie() statt FM\Metrics::historie()).
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen', 'Lizenz', 'Chart', 'ChartFreigabe') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/FreigabeModal.php';
require_once __DIR__ . '/../lib/Lang.php';

/**
 * Lizenzpruefung des generischen Vollbild-Verlaufs - dieselbe Bedingung wie
 * an jedem anderen Chart-Einstiegspunkt (FM\Chart::erlaubt(), siehe
 * FM\Ui\ChartsViewApi::entscheiden() und FM\Ui\ChartsApi::entscheiden()).
 * Fehlte diese Pruefung hier, koennte ein Partner ohne "charts" in der
 * Lizenz (etwa nach einem Downgrade, solange alte fm_chart_sel/
 * fm_chart_data-Zeilen noch stehen) die Seite trotzdem direkt oeffnen.
 * Eigene Funktion statt Inline-Aufruf im Bootstrap-Block, damit sie ohne
 * HTTP-Kontext testbar bleibt - $pfad/$signer optional durchreichbar wie
 * bei FM\Chart::erlaubt() selbst, fuer eine Test-Matrix (t_134).
 */
function chart_wert_lizenz_ok(string $tier, string $pfad = FM\Lizenz::STANDARD_PFAD, ?string $signer = null): bool
{
    return FM\Chart::erlaubt($tier, $pfad, $signer);
}

/**
 * Liest Label, Konfiguration (chart_typ/wert_modus) und beide Stufen
 * (fein/grob) fuer einen einzelnen Chart-Wert. null = Wert nicht (mehr)
 * aktiviert (dasselbe 404-Verhalten wie bei einem unbekannten Standort).
 *
 * $tier/$cfg gehen in FM\Chart::wirksam() ein: Die "Stundenwerte"-Frist
 * haengt an Lizenzstufe, config.php-Sperre und (bei Enterprise) an
 * Inhaber-/Standort-Ueberschreibung - keine feste Zahl, dieselbe Quelle
 * wie im Reiter "Charts" (siehe FM\Ui\ChartsApi::entscheiden()).
 */
function chart_wert_daten_lesen(
    PDO $pdo, string $siteId, int $msno, string $blockUuid, string $outName, int $now, string $tier, array $cfg
): ?array {
    // Die drei Einheitsquellen kommen mit: Katalog (Projektdatei), Agent-
    // Meldung und Ueberschreibung des Partners. Aufgeloest wird unten mit
    // Chart::einheitWirksam(), derselben Regel wie auf Kachel und Karte.
    $st = $pdo->prepare(
        'SELECT s.skey, s.label, s.chart_typ, s.wert_modus, s.einheit AS einheit_sel, '
        . 'k.einheit AS einheit_kat, w.einheit AS einheit_agent FROM fm_chart_sel s '
        . FM\Chart::JOIN_KATALOG_WERT
        . 'WHERE s.site_id = ? AND s.msno = ? AND s.block_uuid = ? AND s.out_name = ?'
    );
    $st->execute(array($siteId, $msno, $blockUuid, $outName));
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    $skey = (string)$row['skey'];
    $fein = FM\Chart::historie($pdo, $siteId, $msno, $skey, FM\Chart::STEP_DETAIL, $now - 86400, $now);
    $stundenFrist = (int)FM\Chart::wirksam($pdo, $tier, $cfg, $siteId)['stunden_tage'];
    $stundenTage = FM\Chart::anzeigeTage($stundenFrist);
    $grob = FM\Chart::historie($pdo, $siteId, $msno, $skey, FM\Chart::STEP_STUNDE, $now - $stundenTage * 86400, $now);
    // Unbegrenzt (0): die Achse reichte sonst ueber MAX_TAGE (zehn Jahre),
    // die Daten waren ein Strich am rechten Rand. Dann ab dem ersten Wert,
    // auf ganze Tage, mindestens einer.
    if ($stundenFrist <= 0 && $grob !== array()) {
        $stundenTage = max(1, min($stundenTage, (int)ceil(($now - (int)$grob[0]['t']) / 86400)));
    }
    return array(
        'label' => (string)$row['label'], 'chart_typ' => (string)$row['chart_typ'], 'wert_modus' => (string)$row['wert_modus'],
        'einheit' => FM\Chart::einheitWirksam(
            $row['einheit_sel'] === null ? null : (string)$row['einheit_sel'],
            $row['einheit_agent'] === null ? '' : (string)$row['einheit_agent'],
            $row['einheit_kat'] === null ? '' : (string)$row['einheit_kat']
        ),
        'fein' => $fein, 'grob' => $grob, 'spanne_grob' => $stundenTage * 86400 * 1000,
    );
}

/**
 * Reine Ausgabefunktion - dasselbe Testbarkeits-Muster wie
 * ms_verlauf_seite_rendern() in systemchart.php.
 *
 * @param array{site_id:string,site_name:string,msno:int,ms_name:string,block_uuid:string,out_name:string} $kontext
 * @param array{label:string,chart_typ:string,wert_modus:string,fein:array,grob:array,spanne_grob:int} $daten
 */
function chart_wert_seite_rendern(
    array $kontext, array $daten, array $user, ?array $kontoFlash, bool $remoteSupportAktiv, ?array $securityCfg,
    bool $freigabeAktiv = false, string $csrf = '', bool $darfFreigeben = false
): void {
    // tab=charts an beiden Zielen (Nutzerwunsch): ein Ruecksprung aus der
    // Vollansicht soll direkt wieder im Charts-Reiter landen, nicht auf der
    // jeweiligen Standard-Uebersicht - miniserver.php und site.php lesen
    // beide $_GET['tab'].
    $siteUrl = 'site.php?' . http_build_query(array('id' => $kontext['site_id'], 'tab' => 'charts'));
    $msUrl   = 'miniserver.php?' . http_build_query(array('site' => $kontext['site_id'], 'msno' => $kontext['msno'], 'tab' => 'charts'));
    $titel   = $daten['label'] . ' - ' . $kontext['ms_name'];

    $extraHead = '<script src="assets/echarts-5.6.0.min.js?v=' . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n"
        . '<script src="assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";

    echo FM\Ui\Layout::head($titel, 'miniserver', $user, $extraHead, array(
        array('label' => FM\Lang::t('nav.standorte'), 'href' => 'index.php'),
        array('label' => $kontext['site_name'], 'href' => $siteUrl),
        array('label' => $kontext['ms_name'], 'href' => $msUrl),
        array('label' => $daten['label']),
    ), false, $kontoFlash, $remoteSupportAktiv, $securityCfg);

    echo '<div class="fm-card fm-verlauf-vollbild">' . "\n";
    echo '<div class="fm-verlauf-vollbild-kopf">' . "\n";
    echo '<div>' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc($daten['label']) . '</div>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc($kontext['site_name'] . ' · ' . $kontext['ms_name']) . '</p>' . "\n";
    echo '</div>' . "\n";
    // Der aktuelle Messwert samt Einheit, mittig zwischen Titel und
    // Werkzeugleiste und in derselben Schrift und Groesse wie der Titel
    // (Nutzervorgabe 2026-09-25). Er stand vorher als kleiner Monospace-Wert
    // direkt hinter dem Titel.
    //
    // Die Beschriftung kommt als data-Attribut mit, nicht aus dem Skript
    // darunter: So bleibt der uebersetzte Text dort, wo alle anderen Texte
    // dieser Seite entstehen. Gefuellt wird das Element unten aus denselben
    // Daten, die das Diagramm zeichnet - ohne Messwert bleibt es leer, damit
    // nicht "Aktueller Wert:" ohne Zahl dasteht.
    echo '<div class="fm-verlauf-vollbild-aktuell" data-verlauf-wert '
        . 'data-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_aktueller_wert')) . '"></div>' . "\n";
    echo '<div class="fm-verlauf-werkzeugleiste">' . "\n";
    echo '<div class="fm-verlauf-bereich" role="group" aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zeitraum')) . '">' . "\n";
    echo '<button type="button" class="fm-verlauf-bereich-knopf fm-aktiv" data-stufe="fein">' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_24h')) . '</button>' . "\n";
    echo '<button type="button" class="fm-verlauf-bereich-knopf" data-stufe="grob">' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_stunden')) . '</button>' . "\n";
    echo '</div>' . "\n";
    // Download, Bild-Export, Bereich-Zoom, Freigabe, automatische
    // Aktualisierung (Nutzerwunsch) - quadratische Icon-Knoepfe
    // (fm-verlauf-icon-knopf, eigene Klasse: exakt so hoch wie der
    // Zeitraum-Umschalter, aber quadratisch statt textbreit, und NICHT vom
    // generischen Zeitraum-Klick-Handler erfasst), rechts davon.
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
    // Spec 4.1: NUR fuer Administratoren. Ohne das Recht entfaellt der Knopf
    // vollstaendig - und weiter unten ebenso Popup-Markup und freigabe.js,
    // nicht nur der Knopf: ein Betrachter bekaeme sonst ein Popup geliefert,
    // dessen einzige Aktionen die API mit "unbekannt" beantwortet.
    if ($darfFreigeben) {
        echo '<button type="button" class="fm-verlauf-icon-knopf' . ($freigabeAktiv ? ' fm-verlauf-icon-knopf-freigabe-aktiv' : '') . '" '
            . 'data-freigabe-oeffnen data-art="wert" data-ziel-a="' . FM\Ui\Layout::esc($kontext['block_uuid']) . '" '
            . 'data-ziel-b="' . FM\Ui\Layout::esc($kontext['out_name']) . '" '
            . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('freigabe.knopf_titel')) . '" '
            . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('freigabe.knopf_titel')) . '">' . FM\Ui\Layout::iconTeilen() . '</button>' . "\n";
    }
    // Standardmaessig ein (Nutzerwunsch: Daueranzeige auf einem Monitor).
    echo '<button type="button" class="fm-verlauf-icon-knopf fm-aktiv" data-verlauf-auto-refresh aria-pressed="true" '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_auto_refresh')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_auto_refresh')) . '">' . FM\Ui\Layout::iconAktualisieren() . '</button>' . "\n";
    echo '</div>' . "\n";
    echo '</div>' . "\n";

    $hatDaten = count($daten['fein']) > 0 || count($daten['grob']) > 0;
    if ($hatDaten) {
        echo '<div class="fm-verlauf-vollbild-chart" id="fm-verlauf-vollbild"></div>' . "\n";
        echo '<p class="fm-verlauf-vollbild-hinweis fm-verlauf-hinweis-maus">' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_hinweis')) . '</p>' . "\n";
        echo '<p class="fm-verlauf-vollbild-hinweis fm-verlauf-hinweis-touch">' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_hinweis_touch')) . '</p>' . "\n";
    } else {
        echo '<div class="fm-banner fm-banner-info">' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</div>' . "\n";
    }
    echo '</div>' . "\n";

    // Popup-Markup, freigabe.js und die Knopf-Verdrahtung stehen HIER, VOR
    // jedem anderen Inline-Skript und AUSSERHALB von $hatDaten. Beides ist
    // Absicht und war zweimal falsch:
    //   * Lag das <script src="freigabe.js"> hinter dem grossen Inline-Block,
    //     war window.FMFreigabe zum Zeitpunkt von dessen Ausfuehrung noch
    //     undefined - die Bedingung schlug fehl, der Knopf bekam NIE einen
    //     Click-Handler, und zwar immer, nicht nur in Sonderfaellen.
    //   * Lag die Verdrahtung innerhalb von if ($hatDaten), blieb der Knopf
    //     bei einem Chart ohne Messwerte tot, obwohl er sichtbar ist.
    if ($darfFreigeben) {
        echo FM\Ui\FreigabeModal::html($csrf);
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
        $reiheWert = function (array $r) use ($daten): float {
            return $daten['wert_modus'] === 'max' ? $r['max'] : $r['avg'];
        };
        $fein = array_map(function ($r) { return array($r['t'] * 1000, round($r['avg'], 2)); }, $daten['fein']);
        $grob = array_map(function ($r) use ($reiheWert) { return array($r['t'] * 1000, round($reiheWert($r), 2)); }, $daten['grob']);
        echo '<script type="application/json" id="fm-verlauf-vollbild-daten">'
            . json_encode(array(
                'einheit' => $daten['einheit'], 'typ' => $daten['chart_typ'],
                'fein' => array(array('name' => $daten['label'], 'rolle' => 'primaer', 'daten' => $fein)),
                'grob' => array(array('name' => $daten['label'], 'rolle' => 'primaer', 'daten' => $grob)),
                'spanne_fein' => 86400 * 1000, 'spanne_grob' => $daten['spanne_grob'],
            ), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
        echo '<script>' . "\n"
            . '(function () {' . "\n"
            . '  var el = document.getElementById("fm-verlauf-vollbild-daten");' . "\n"
            . '  if (!el) { return; }' . "\n"
            . '  var d = JSON.parse(el.textContent);' . "\n"
            . '  var aktuelleStufe = "fein";' . "\n"
            // Der letzte Punkt der FEINEN Reihe, unabhaengig von der gewaehlten
            // Stufe: die Stundenstufe endet im laufenden, noch unfertigen
            // Eimer und zeigte damit einen aelteren Stand als die Karte im
            // Reiter, die ebenfalls aus den Detailwerten liest.
            . '  var wertEl = document.querySelector("[data-verlauf-wert]");' . "\n"
            . '  if (wertEl) {' . "\n"
            . '    var punkte = (d.fein[0] && d.fein[0].daten) ? d.fein[0].daten : [];' . "\n"
            . '    var letzter = punkte.length ? punkte[punkte.length - 1][1] : null;' . "\n"
            . '    if (letzter !== null && letzter !== undefined) {' . "\n"
            . '      var zahlText = (window.FMCharts && window.FMCharts.zahlLokal)' . "\n"
            . '        ? window.FMCharts.zahlLokal(letzter) : String(letzter);' . "\n"
            . '      var label = wertEl.getAttribute("data-label") || "";' . "\n"
            . '      wertEl.textContent = (label ? label + ": " : "") + zahlText' . "\n"
            // Geschuetztes Leerzeichen: Wert und Einheit duerfen nie auf zwei
            // Zeilen fallen (Nutzerbefund 2026-09-27).
            . '        + (d.einheit ? " " + d.einheit : "");' . "\n"
            . '    }' . "\n"
            . '  }' . "\n"
            . '  function zeichnen() {' . "\n"
            . '    var reihe = aktuelleStufe === "fein" ? d.fein : d.grob;' . "\n"
            . '    var spanne = aktuelleStufe === "fein" ? d.spanne_fein : d.spanne_grob;' . "\n"
            . '    window.FMCharts.verlaufGross("fm-verlauf-vollbild", reihe, d.einheit, spanne, d.typ);' . "\n"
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
            . '      var reihe = aktuelleStufe === "fein" ? d.fein : d.grob;' . "\n"
            . '      var sichtbar = window.FMCharts.serienImSichtbarenBereich("fm-verlauf-vollbild", reihe);' . "\n"
            . '      var basis = ' . json_encode($daten['label']) . '.replace(/[^\p{L}\p{N}]+/gu, "_");' . "\n"
            . '      window.FMCharts.csvExport(basis + "_" + aktuelleStufe + ".csv", sichtbar);' . "\n"
            . '    });' . "\n"
            . '  }' . "\n"
            . '  var bildKnopf = document.querySelector("[data-verlauf-bild]");' . "\n"
            . '  if (bildKnopf) {' . "\n"
            . '    bildKnopf.addEventListener("click", function () {' . "\n"
            . '      var basis = ' . json_encode($daten['label']) . '.replace(/[^\p{L}\p{N}]+/gu, "_");' . "\n"
            . '      window.FMCharts.bildExport("fm-verlauf-vollbild", basis + "_" + aktuelleStufe + ".png");' . "\n"
            . '    });' . "\n"
            . '  }' . "\n"
            . '  var zoomKnopf = document.querySelector("[data-verlauf-zoom-bereich]");' . "\n"
            . '  if (zoomKnopf) {' . "\n"
            . '    zoomKnopf.addEventListener("click", function () {' . "\n"
            . '      window.FMCharts.bereichZoomAktivieren("fm-verlauf-vollbild");' . "\n"
            . '    });' . "\n"
            . '  }' . "\n"
            // Die Freigabe-Verdrahtung steht bewusst NICHT hier, sondern
            // weiter oben ausserhalb von $hatDaten - siehe den Kommentar
            // dort. Der Auto-Refresh dagegen gehoert hierher: ohne Diagramm
            // gibt es nichts aufzufrischen.
            . '  window.FMCharts.autoRefreshEinrichten(document.querySelector("[data-verlauf-auto-refresh]"), 60 * 1000);' . "\n"
            . '})();' . "\n"
            . '</script>' . "\n";
    }

    echo FM\Ui\Layout::foot();
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $siteId = isset($_GET['site']) ? (string)$_GET['site'] : '';
    $msno   = isset($_GET['msno']) && is_numeric($_GET['msno']) ? (int)$_GET['msno'] : -1;
    $blockUuid = isset($_GET['b']) ? (string)$_GET['b'] : '';
    $outName   = isset($_GET['o']) ? (string)$_GET['o'] : '';

    $store = new FM\Store($pdo);
    $site  = $siteId !== '' ? $store->siteById($siteId) : null;
    $msDaten = null;
    if (!empty($site) && $msno >= 1) {
        foreach ($store->miniservers($siteId) as $m) {
            if ((int)$m['msno'] === $msno) {
                $msDaten = $m;
                break;
            }
        }
    }

    // Dieselbe Rollenpruefung wie systemchart.php: mindestens Betrachter am
    // Standort, sonst derselbe Fehlercode wie bei einem unbekannten
    // Standort (verraet nicht, ob es den Standort gibt, nur eben nicht fuer
    // diesen Nutzer).
    if (empty($site) || $msDaten === null || !FM\Rollen::darfAmStandort($user, $siteId, 'betrachter', $pdo)) {
        FM\Ui\Layout::nichtGefunden($pdo, $cfg, $user, 'ms', FM\Ui\Layout::kontoFlashLesen($pdo));
    }

    $now  = time();
    $tier = FM\Lizenz::stufeDesPartners($pdo);

    // Lizenzpruefung wie an jedem anderen Chart-Einstiegspunkt (siehe
    // chart_wert_lizenz_ok() oben) - ohne sie waere diese Seite eine
    // Umgehung fuer einen Partner ohne "charts" in der Lizenz.
    if (!chart_wert_lizenz_ok($tier)) {
        http_response_code(403);
        echo FM\Ui\Layout::head(FM\Lang::t('ms.nicht_gefunden_titel'), 'miniserver', $user, '', array(
            array('label' => FM\Lang::t('nav.miniserver'), 'href' => 'miniserver.php'),
            array('label' => FM\Lang::t('ms.unbekannt')),
        ), false, FM\Ui\Layout::kontoFlashLesen($pdo), FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg));
        echo '<div class="fm-card">' . FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'lizenz.nur_silver')
            . '<p><a href="miniserver.php">' . FM\Ui\Layout::esc(FM\Lang::t('ms.zurueck_zur_uebersicht')) . '</a></p></div>' . "\n";
        echo FM\Ui\Layout::foot();
        exit;
    }

    $daten = chart_wert_daten_lesen($pdo, $siteId, $msno, $blockUuid, $outName, $now, $tier, $cfg);
    if ($daten === null) {
        FM\Ui\Layout::nichtGefunden($pdo, $cfg, $user, 'ms', FM\Ui\Layout::kontoFlashLesen($pdo), false);
    }

    $kontext = array(
        'site_id' => $siteId, 'site_name' => (string)$site['name'], 'msno' => $msno, 'ms_name' => (string)$msDaten['name'],
        'block_uuid' => $blockUuid, 'out_name' => $outName,
    );
    $freigabeAktiv = FM\ChartFreigabe::finden(
        $pdo, $siteId, $msno, 'wert', FM\ChartFreigabe::ziel('wert', $blockUuid, $outName)
    ) !== null;
    $csrf = FM\Ui\Layout::csrfToken(FM\Ui\Layout::sid());
    // Spec 4.1: dieselbe Mindestrolle wie FreigabeApi::MIN - der Knopf zeigt
    // nur, was die API danach auch zulaesst.
    $darfFreigeben = FM\Rollen::darfAmStandort($user, $siteId, 'administrator', $pdo);
    chart_wert_seite_rendern(
        $kontext, $daten, $user, FM\Ui\Layout::kontoFlashLesen($pdo), FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg),
        $freigabeAktiv, $csrf, $darfFreigeben
    );
    exit;
}
