<?php
// Vollansicht EINES Dashboards - das Raster aus Kacheln, das der Partner
// zurechtzieht (Spec 2026-09-23-dashboards, Abschnitt 6). Aufbau wie
// ui/chart.php: eine reine Ausgabefunktion, darunter der Bootstrap hinter
// FM_UI_TESTMODUS, damit der Markup-Test sie ohne HTTP und ohne Datenbank
// aufrufen kann.
//
// KEIN eigener Rechtecode: die Entscheidung faellt in
// FM\Ui\DashboardApi::entscheiden(), damit Seite und Endpunkt nie
// auseinanderlaufen koennen. Hier steht nur, was die Seite ZUSAETZLICH
// braucht: der Anzeigename des Geraets fuer die Brotkrumen und die Frage,
// ob der Bearbeitungsmodus angeboten wird.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// Kein Autoloader in diesem Projekt - jede benutzte Klasse ausdruecklich
// laden. Auch die, die ueber FM\Ui\DashboardApi ohnehin hereinkaemen:
// require_once ist idempotent, und ein transitiver Pfad, der sich einmal
// aendert, nimmt sonst diese Seite mit.
foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen',
               'ChartFreigabe', 'Dashboard', 'Metrics', 'Spanne', 'Lang') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Firmware.php';
require_once __DIR__ . '/../lib/Ui/DashboardApi.php';
require_once __DIR__ . '/../lib/Ui/FreigabeModal.php';

/**
 * Die Texte, die dashboard.js braucht. Sie reisen als JSON-Attribut mit -
 * dasselbe Muster wie FM\Ui\FreigabeModal::html(): ein window.FMLang.t()
 * gibt es im Browser nicht, ein Versuch damit hat dort schon einmal die
 * rohen Schluessel angezeigt.
 *
 * Die Fehlercodes 'ungueltig' und 'methode' haben bewusst KEINEN eigenen
 * Text: sie treffen nur einen falsch gebauten Request, den diese Seite gar
 * nicht senden kann; dashboard.js faellt dafuer auf fehler_unbekannt
 * zurueck. Ein Schluessel mehr in de.ini/en.ini waere eine Zeile, die
 * niemand je zu sehen bekommt.
 */
function dashboard_texte(): array
{
    $keys = array(
        'quelle_fehlt', 'takt_fehler', 'layout_schmal', 'kachel_entfernen',
        'kachel_neu', 'takt', 'ungespeichert', 'aktueller_wert', 'bearbeiten', 'bearbeiten_aus',
        'art_wert', 'art_system', 'art_gauge', 'art_zustand',
        'stufe_grob',
        'zoom_alles', 'zoom_stunden_6', 'zoom_stunden_24', 'zoom_tage_2', 'zoom_tage_7', 'zoom_tage_30',
        'fehler_name', 'fehler_kachel', 'fehler_zuviele',
        'fehler_sitzung', 'fehler_csrf', 'fehler_antwort', 'fehler_berechtigung', 'fehler_unbekannt',
    );
    $out = array();
    foreach ($keys as $k) {
        $out[$k] = FM\Lang::t('dashboard.' . $k);
    }
    // Eine Gauge ohne Messwert und ein Verlauf ohne Punkte zeigen "Keine
    // Daten" - NICHT eine Null. miniserver.php laesst eine Gauge ohne Wert
    // aus demselben Grund ganz weg: ein Zeiger auf 0 % waere eine Aussage,
    // die niemand gemessen hat.
    $out['keine_daten'] = FM\Lang::t('ms.chart_keine_daten');
    // Beschriftung des Schliessen-Kreuzes an der Meldung. Derselbe
    // Sprachschluessel wie im Reiter "Systemwerte" (charts-auswahl.js) -
    // zwei Fassungen desselben Satzes laufen beim naechsten Umformulieren
    // auseinander.
    $out['meldung_schliessen'] = FM\Lang::t('chart.meldung_schliessen');
    return $out;
}

/**
 * Die Icon-Knoepfe der Vollansicht, fertig maskiert - sie stehen seit
 * 2026-09-24 in der Kopfzeile der Seite (Layout::shareKopf()), rechts neben
 * Dashboard- und Standortname, nicht mehr in der Karte. Grund: Die
 * Vollansicht soll dieselbe Flaeche fuer die Kacheln haben wie die
 * oeffentliche Freigabe-Seite; jede eigene Zeile darueber waere eine Zeile
 * weniger Diagramm.
 *
 * Leer ohne Aenderungsrecht: Ein Betrachter bekaeme sonst Knoepfe, deren
 * Aktionen die API mit "berechtigung" beantwortet.
 */
function dashboard_werkzeug(array $dash, bool $darfAendern, bool $freigabeAktiv): string
{
    if (!$darfAendern) {
        return '';
    }
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    $t   = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t($k)); };

    // Ein Dashboard oeffnet IMMER im Lesemodus (Nutzerwunsch): Der Stift
    // schaltet das Bearbeiten ein, ein zweiter Klick wieder aus - und
    // speichert dabei. Einen eigenen "Layout speichern"-Knopf gibt es
    // deshalb nicht mehr; er war der einzige Weg, ein Dashboard versehentlich
    // umzubauen, ohne es zu wollen.
    //
    // disabled am Hinzufuegen-Knopf, solange nicht bearbeitet wird: Eine
    // Kachel, die man im Lesemodus anlegt, koennte danach niemand speichern.
    // Derselbe kleine, quadratische Icon-Knopf wie der Stift daneben
    // (Nutzerwunsch): fm-btn waere breit, gruen und traege Text - zwei
    // Knoepfe unterschiedlicher Bauart nebeneinander sehen aus wie zwei
    // verschiedene Sorten Aktion.
    $html  = '<button type="button" class="fm-verlauf-icon-knopf" data-db="hinzufuegen" disabled '
        . 'aria-label="' . $t('dashboard.kachel_hinzufuegen') . '" '
        . 'title="' . $t('dashboard.kachel_hinzufuegen') . '">'
        . FM\Ui\Layout::iconPlus() . '</button>' . "\n";
    $html .= '<button type="button" class="fm-verlauf-icon-knopf" data-db="bearbeiten-umschalten" '
        . 'aria-pressed="false" '
        . 'aria-label="' . $t('dashboard.bearbeiten') . '" title="' . $t('dashboard.bearbeiten') . '">'
        . FM\Ui\Layout::iconStift() . '</button>' . "\n";
    // Freigabe-Knopf, dasselbe Muster wie in chart.php: art="dash", Ziel ist
    // die Dashboard-id.
    $html .= '<button type="button" class="fm-verlauf-icon-knopf'
        . ($freigabeAktiv ? ' fm-verlauf-icon-knopf-freigabe-aktiv' : '') . '" '
        . 'data-freigabe-oeffnen data-art="dash" data-ziel-a="' . $esc((string)$dash['id']) . '" '
        . 'aria-label="' . $t('freigabe.knopf_titel') . '" title="' . $t('freigabe.knopf_titel') . '">'
        . FM\Ui\Layout::iconTeilen() . '</button>' . "\n";
    return $html;
}

/**
 * Das Raster selbst - die Karte mit den Kacheln, ihren Startdaten und den
 * drei Skripten. Herausgezogen aus dashboard_seite_rendern(), weil share.php
 * (die oeffentliche Freigabe-Seite) genau dieses Stueck braucht, aber weder
 * Layout::head() noch die Navigation: zwei Fassungen desselben Rasters
 * liefen mit dem ersten geaenderten data-Attribut auseinander.
 *
 * $assetPraefix ist der Weg von der aufrufenden Seite zu ui/assets/. Leer
 * fuer die Seiten IN ui/, 'ui/' fuer share.php in der Serverwurzel - ein
 * Skript ohne Praefix waere dort ein 404.
 *
 * $share schaltet die oeffentliche Betriebsart: kein Kopf (den setzt
 * share.php selbst, samt Standortname) und data-share="1", woran
 * dashboard.js erkennt, dass es dashboard-api.php NICHT erreichen kann und
 * seinen Takt stattdessen als Seitenneuladen haelt.
 *
 * @param array $dash    Zeile aus FM\Dashboard::lesen()
 * @param array $kacheln Zeilen aus FM\Dashboard::kacheln()
 * @param array $daten   Eintraege aus FM\DashboardDaten::alle(), gleiche Reihenfolge
 * @param array $spannen FM\Spanne::fuerOberflaeche(); nur zum Bearbeiten noetig
 */
function dashboard_raster_rendern(
    string $siteId, array $dash, array $kacheln, array $daten, bool $darfAendern,
    string $csrf, bool $freigabeAktiv, string $assetPraefix = '', bool $share = false, array $spannen = array()
): void {
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    $t   = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t($k)); };

    $texteJson = json_encode(dashboard_texte(), JSON_UNESCAPED_UNICODE);
    // Die Schwellen der Gauge-Kacheln kommen aus FM\Metrics::GERAETE_GRENZEN,
    // derselben Quelle wie die Gauges auf der Geraeteseite (miniserver.php ->
    // fm.js). Eine zweite Fassung dieser Zahlen im JavaScript hiesse, dass
    // dieselbe Kennzahl hier gelb wird und dort noch nicht.
    $grenzenJson = json_encode(FM\Metrics::GERAETE_GRENZEN);
    // Die Vorgabegroesse einer frisch hinzugefuegten Kachel reist mit, statt
    // in dashboard.js ein zweites Mal zu stehen. Faellt eine der Zahlen unter
    // FM\Dashboard::MIN_GROESSE, lehnt der Server die neue Kachel ab - und
    // weil sie im Raster stehenbleibt, scheitert danach JEDES Speichern, bis
    // der Partner selbst darauf kommt, welche Kachel schuld ist. Dieselbe
    // Ueberlegung wie bei data-grenzen: eine Quelle, kein Abgleich zweier.
    $vorgabenJson = json_encode(FM\Dashboard::VORGABE_GROESSE);

    echo '<div class="fm-card fm-dashboard" id="fm-dashboard"'
        . ' data-site="' . $esc($siteId) . '"'
        . ' data-id="' . $esc((string)$dash['id']) . '"'
        // Leer = Dashboard des Standorts (jedes Geraet waehlbar), sonst die
        // Nummer des Geraets, auf das die Kacheln beschraenkt sind.
        . ' data-msno="' . ($dash['msno'] === null ? '' : (int)$dash['msno']) . '"'
        . ' data-csrf="' . $esc($csrf) . '"'
        . ' data-spalten="' . FM\Dashboard::SPALTEN . '"'
        . ' data-texte="' . $esc($texteJson === false ? '{}' : $texteJson) . '"'
        // Wie weit die 5-Minuten-Werte zurueckreichen und wie die Ansicht
        // deshalb heisst, je Art ('wert', 'system') - siehe FM\Spanne.
        . ' data-spannen="' . $esc((string)json_encode($spannen, JSON_UNESCAPED_UNICODE)) . '"'
        . ' data-grenzen="' . $esc($grenzenJson === false ? '{}' : $grenzenJson) . '"'
        . ' data-vorgaben="' . $esc($vorgabenJson === false ? '{}' : $vorgabenJson) . '"'
        . ($share ? ' data-share="1"' : '')
        . ' data-edit="' . ($darfAendern ? '1' : '0') . '">' . "\n";


    // Meldung und Schmal-Hinweis stehen OBEN, wie in jedem Popup dieses
    // Projekts - nicht unter dem Raster, wo sie beim Speichern niemand sieht.
    echo '<div class="fm-dashboard-meldung" data-db="meldung" hidden></div>' . "\n";
    echo '<p class="fm-dashboard-hinweis" data-db="schmal" hidden>' . $t('dashboard.layout_schmal') . '</p>' . "\n";

    // Immer ausgegeben, sichtbar nur ohne Kacheln: dashboard.js blendet ihn
    // beim Hinzufuegen aus und nach dem Entfernen der letzten wieder ein.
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

    // Die Kacheldaten des ersten Aufrufs - jeder weitere Stand kommt ueber
    // die API. Dasselbe Muster wie fm-uebersicht-verlauf in miniserver.php.
    echo '<script type="application/json" id="fm-dashboard-daten">'
        . json_encode($daten, JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    if ($darfAendern) {
        // Symbolknoepfe sind in diesem Projekt IMMER gezeichnet (SVG), nie ein
        // Schriftzeichen - dashboard.js baut die Kachel im Browser, also reist
        // das Symbol als <template> mit (Muster: fm-charts-icon-zahnrad).
        //
        // Beide Vorlagen stehen INNERHALB dieses Blocks: kachelFuellen() haengt
        // Kreuz und Zahnrad nur im Bearbeitungsmodus an, ein Betrachter laedt
        // sie sonst mit und benutzt sie nie.
        echo '<template id="fm-dashboard-icon-weg">' . FM\Ui\Layout::iconTrash() . '</template>' . "\n";
        // Zahnrad je Kachel - dasselbe Symbol wie im Reiter "Charts", wo es die
        // Konfiguration einer Karte oeffnet.
        echo '<template id="fm-dashboard-icon-zahnrad">' . FM\Ui\Layout::iconZahnrad() . '</template>' . "\n";

        echo FM\Ui\FreigabeModal::html($csrf);
        // Popup "Kachel hinzufuegen" (Popup-Redesign, Variante Abschnitte):
        // Inhalt (Geraet, Art als Umschalter, Quelle) und Darstellung (Ansicht,
        // Zoomausschnitt). Die Quelle entfaellt beim Geraetezustand, die
        // Darstellung gibt es nur bei Systemwert und Geraetewert (popup.js).
        // Die Auswahllisten fuellt dashboard.js.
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

        // Popup "Kachel einstellen" (Variante "Mit Quelle"): der Inhalt als
        // Wertliste, darunter Ansicht und Zoomausschnitt. Art, Geraet und
        // Quelle aendern hiesse eine andere Kachel.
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

    // Der Zaehler bis zur naechsten Aktualisierung steht UNTER der Karte,
    // rechts und klein (Nutzerwunsch 2026-09-24). Ausserhalb der Karte, weil
    // er nicht zum Inhalt gehoert, sondern zum Betrieb der Anzeige - und
    // weil jede Zeile IN der Karte eine Zeile weniger Diagramm waere.
    // dashboard.js fuellt ihn im Sekundentakt; ohne Skript bleibt er leer
    // und damit unsichtbar (:empty in fm.css).
    echo '<p class="fm-dashboard-takt" data-db="takt"></p>' . "\n";

    // Reihenfolge ist bindend: echarts vor fm-charts.js, Gridstack vor
    // dashboard.js - dashboard.js greift beim Start auf beide zu.
    echo '<script src="' . $assetPraefix . 'assets/echarts-5.6.0.min.js?v=' . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n";
    echo '<script src="' . $assetPraefix . 'assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";
    echo '<script src="' . $assetPraefix . 'assets/gridstack-12.4.0.min.js?v=' . FM\Ui\Layout::assetVersion('gridstack-12.4.0.min.js') . '"></script>' . "\n";
    if ($share) {
        // Sonst kommt fm-api.js aus Layout::head(), das share.php nicht benutzt.
        echo '<script src="' . $assetPraefix . 'assets/fm-api.js?v=' . FM\Ui\Layout::assetVersion('fm-api.js') . '"></script>' . "\n";
    }
    if ($darfAendern) {
        // Nur mit dem Freigabe-Knopf - ohne ihn waere freigabe.js ein
        // Skript ohne Popup. Es MUSS vor dashboard.js stehen: dashboard.js
        // prueft window.FMFreigabe beim Verdrahten des Knopfes.
        echo '<script src="' . $assetPraefix . 'assets/freigabe.js?v=' . FM\Ui\Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
    }
    echo '<script src="' . $assetPraefix . 'assets/dashboard.js?v=' . FM\Ui\Layout::assetVersion('dashboard.js') . '"></script>' . "\n";
}

/**
 * Die Seite in der Partner-UI: Kopf, Brotkrumen, Raster, Fuss.
 *
 * Reine Ausgabefunktion, kein Datenbankzugriff - dasselbe Testbarkeits-
 * muster wie chart_wert_seite_rendern() in ui/chart.php.
 *
 * @param array{site_id:string,site_name:string,msno:?int,ms_name:string} $kontext
 * @param array $dash    Zeile aus FM\Dashboard::lesen()
 * @param array $kacheln Zeilen aus FM\Dashboard::kacheln()
 * @param array $daten   Eintraege aus FM\DashboardDaten::alle(), gleiche Reihenfolge
 */
function dashboard_seite_rendern(
    array $kontext, array $dash, array $kacheln, array $daten, array $user, bool $darfAendern,
    string $csrf, ?array $kontoFlash, bool $remoteSupportAktiv, ?array $securityCfg, bool $freigabeAktiv
): void {
    $extraHead = '<link rel="stylesheet" href="assets/gridstack-12.4.0.min.css?v='
        . FM\Ui\Layout::assetVersion('gridstack-12.4.0.min.css') . '">' . "\n";

    // Vollbild, immer (Nutzerwunsch 2026-09-24): weder Kopfzeile mit Menue
    // noch Breadcrumb - nur das Raster. Dasselbe Muster wie der Passwort
    // Tresor im eigenen Tab (site_tresor_fenster_rendern()), und aus
    // demselben Grund: Ein Dashboard laeuft dauerhaft auf einem Monitor, und
    // dort ist jede Zeile Rahmen eine Zeile weniger Diagramm. Der Rueckweg
    // ist der Tab selbst - dashboard-liste.js oeffnet die Seite in einem
    // neuen, der aufrufende bleibt stehen.
    //
    // Deshalb auch KEIN Breadcrumb, obwohl die Daten dafuer dastehen: Ein
    // Rueckweg, der den Vollbild-Tab verlaesst statt ihn zu schliessen,
    // laesst den aufrufenden Tab doppelt zurueck.
    //
    // autoReload bleibt FALSE, und das ist der Kern dieser Seite: fm.js
    // tauscht beim Auto-Reload das ganze <main> aus. Das wuerde Gridstack
    // und jede echarts-Instanz darin zerstoeren. dashboard.js haelt
    // stattdessen seinen eigenen Minutentakt und fuellt die Kacheln
    // nach, ohne das Geruest anzufassen.
    // Dieselbe Kopfzeile wie die oeffentliche Freigabe-Seite: Marke links,
    // rechts "Dashboard · Standort" in EINER Zeile und daneben die
    // Werkzeuge. Kein Partnername - wer hier ist, ist angemeldet und weiss,
    // bei wem.
    // Der Warnhinweis steht in der MITTE des Kopfes und ist versteckt, bis
    // dashboard.js im Bearbeitungsmodus etwas Ungespeichertes bemerkt
    // (Nutzerwunsch 2026-09-25, als Ersatz fuer die weggefallene Meldung
    // "Layout gespeichert"): Eine Meldung NACH dem Speichern half niemandem,
    // eine Warnung DAVOR schon. Nur mit Aenderungsrecht - ohne es kann
    // nichts ungespeichert sein.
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
        (string)$kontext['site_id'], $dash, $kacheln, $daten, $darfAendern, $csrf, $freigabeAktiv,
        '', false, isset($kontext['spannen']) ? $kontext['spannen'] : array()
    );

    echo FM\Ui\Layout::foot();
}

/**
 * Fehlerseite im Rahmen der Anwendung statt eines nackten Statuscodes -
 * genau wie ui/chart.php es tut. Ein leeres 404 waere fuer den Partner
 * nicht von einem Serverausfall zu unterscheiden.
 */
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
    FM\Ui\Firmware::vorbereiten($pdo, $cfg);
    // requireSession() wie in ui/chart.php - sie leitet selbst auf login.php
    // und beendet; ein eigener Anmeldepfad wuerde von dem der anderen Seiten
    // abweichen.
    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $kontoFlash    = FM\Ui\Layout::kontoFlashLesen($pdo);
    $remoteSupport = FM\Auth::remoteSupportAktiv($pdo);
    $securityCfg   = FM\SecurityConfig::loadEffective($pdo, $cfg);

    $siteId = isset($_GET['site']) ? (string)$_GET['site'] : '';
    $dashId = isset($_GET['id']) ? (string)$_GET['id'] : '';
    $now    = time();

    // Rolle, Standortzustand und Zugehoerigkeit des Dashboards zum
    // Standort entscheidet ausschliesslich DashboardApi.
    $gelesen = FM\Ui\DashboardApi::entscheiden(
        $pdo, $session, $user, $siteId, 'seite', array('id' => $dashId), $now, $cfg
    );
    if (!$gelesen['ok']) {
        http_response_code(404);
        dashboard_fehlerseite_rendern($user, 'ms.ist_unbekannt', $kontoFlash, $remoteSupport, $securityCfg);
        exit;
    }
    $dash = $gelesen['data']['dashboard'];
    $store  = new FM\Store($pdo);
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
        'site_name' => $gelesen['data']['site_name'],
        'msno'      => $dash['msno'],
        'ms_name'   => $msName,
        'spannen'   => FM\Spanne::fuerOberflaeche($pdo, $cfg, $siteId),
    );

    // Dieselbe Mindestrolle wie DashboardApi::MIN['kacheln_speichern'] - der
    // Bearbeitungsmodus zeigt nur, was die API danach auch zulaesst.
    $darfAendern = FM\Rollen::darfAmStandort($user, $siteId, 'administrator', $pdo);
    // msno 0: eine Freigabe gehoert dem Dashboard, nicht einem Geraet -
    // dieselbe Zeile, die FreigabeApi mit art='dash' anlegt und die
    // share.php ueber das Token findet.
    $freigabeAktiv = FM\ChartFreigabe::finden($pdo, $siteId, 0, 'dash', (string)$dash['id']) !== null;

    dashboard_seite_rendern(
        $kontext, $dash, $gelesen['data']['kacheln'],
        $gelesen['data']['werte'],
        $user, $darfAendern,
        FM\Ui\Layout::csrfToken(FM\Ui\Layout::sid()),
        $kontoFlash, $remoteSupport, $securityCfg, $freigabeAktiv
    );
    exit;
}
