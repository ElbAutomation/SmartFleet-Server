<?php
// Oeffentlicher Endpunkt: EIN Chart oder EIN Dashboard per Zufalls-Link
// ansehen, ohne die Partner-UI. Siehe
// docs/superpowers/specs/2026-09-22-chart-freigabe-design.md und
// docs/superpowers/specs/2026-09-23-dashboards-design.md Abschnitt 8.
//
// Dies ist der EINZIGE oeffentliche, unauthentifizierte Endpunkt der
// Partner-UI. Der Ablauf (Token pruefen, Zeile finden, Ablauf, Standort,
// Standortzustand, Login-Pflicht) gilt fuer beide Arten unveraendert; ein
// neuer Typ bekommt einen weiteren Fall, keine eigene Reihenfolge.
declare(strict_types=1);

require_once __DIR__ . '/lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'Store', 'Rollen', 'Lizenz', 'Chart', 'ChartFreigabe',
               'Dashboard', 'DashboardDaten', 'Schema', 'SchemaDaten', 'Metrics', 'MailConfig') as $m) {
    require_once __DIR__ . '/lib/' . $m . '.php';
}
require_once __DIR__ . '/lib/Ui/Layout.php';
require_once __DIR__ . '/lib/Ui/Miniservers.php';
require_once __DIR__ . '/lib/Lang.php';

if (!defined('FM_UI_TESTMODUS')) {
    define('FM_UI_TESTMODUS', true);
}
require_once __DIR__ . '/ui/chart.php';
require_once __DIR__ . '/ui/systemchart.php';
// Das Raster eines Dashboards kommt aus derselben Funktion wie in der
// Partner-UI (dashboard_raster_rendern) - eine zweite Fassung liefe mit dem
// ersten geaenderten data-Attribut auseinander.
require_once __DIR__ . '/ui/dashboard.php';
// Dasselbe fuer die Flaeche eines Systemschemas - schema_flaeche_rendern()
// ist genau dieselbe Funktion, die auch die Partner-UI benutzt.
require_once __DIR__ . '/ui/schema.php';

/**
 * Ergebnis: 'gefunden' (mit allem, was share_seite_rendern() braucht),
 * 'nicht_gefunden' (unbekanntes Token oder verwaiste Zeile), 'login_noetig'
 * (mit dem next-Redirect-Ziel), 'lizenz_fehlt'. Reine Funktion (kein
 * $_SERVER/header()), damit sie ohne HTTP-Kontext testbar ist - dasselbe
 * Muster wie chart_wert_lizenz_ok()/chart_wert_daten_lesen().
 *
 * $stufe/$matrixPfad/$signerPub32 sind reine Test-Einhaengepunkte mit
 * denselben Namen und derselben Bedeutung wie in FreigabeApi::entscheiden():
 * null bedeutet "die echte Stufe dieses Partners, die echte signierte
 * Matrix". Ohne sie liesse sich der Lizenz-Zweig nicht pruefen - in der
 * ausgelieferten Matrix traegt JEDE Stufe "charts", ein Fehlschlag ist damit
 * gar nicht herstellbar (dasselbe Argument wie in t_134/t_106).
 */
function share_entscheiden(
    PDO $pdo, string $token, array $sessionChk, array $wer,
    ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null, ?int $now = null
): array {
    $now = $now !== null ? $now : time();
    // Erstes Zeichen ist der Typ dessen, was geteilt wird (FM\ChartFreigabe::
    // TYPEN): 'c' ein einzelnes Chart, 'd' ein Dashboard. Die Verzweigung
    // steht schon HIER, vor jedem Datenbankzugriff - genau wie beim Bau des
    // Praefixes vorgesehen, und ohne Aenderung am URL-Format oder an
    // login.php's next-Pruefung.
    if (preg_match('/^[a-z][0-9a-f]{48}$/D', $token) !== 1) {
        return array('status' => 'nicht_gefunden');
    }
    // Die erlaubten Typzeichen sind die WERTE des Typkatalogs - eine Liste
    // fuer Datenmodell und Endpunkt, nicht zwei. Vorher standen sie hier
    // einzeln aufgezaehlt, und eine neue Art (schema) fiel genau an dieser
    // Stelle stillschweigend durch: Das Token war gueltig, die Zeile stand
    // in der Tabelle, und der Endpunkt antwortete trotzdem
    // "nicht_gefunden".
    if (!in_array($token[0], FM\ChartFreigabe::TYPEN, true)) {
        return array('status' => 'nicht_gefunden');
    }
    $zeile = FM\ChartFreigabe::findenPerToken($pdo, $token);
    if ($zeile === null) {
        return array('status' => 'nicht_gefunden');
    }
    // Abgelaufen (Nutzerwunsch: nach der Gueltigkeitsdauer automatisch
    // geloescht)? Der Bootstrap raeumt abgelaufene Zeilen bereits VOR diesem
    // Aufruf weg (FM\ChartFreigabe::abgelaufeneLoeschen()) - diese zweite,
    // direkte Pruefung ist die Absicherung fuer die kurze Luecke dazwischen
    // UND macht share_entscheiden() selbst korrekt testbar, ohne den
    // Bootstrap-Sweep mitaufrufen zu muessen.
    if ($zeile['ablauf_at'] !== null && $zeile['ablauf_at'] <= $now) {
        return array('status' => 'nicht_gefunden');
    }
    $store = new FM\Store($pdo);
    $site  = $store->siteById($zeile['site_id']);
    if (empty($site)) {
        return array('status' => 'nicht_gefunden');
    }
    // Ein deaktivierter Standort liefert nichts mehr - dieselbe Pruefung wie
    // in ui/action.php und ui/challenge.php, und dieselbe generische Antwort
    // wie bei einem unbekannten Token (kein Hinweis darauf, DASS es den Link
    // gibt). Bewusst ANDERS als beim Passwort-Tresor, wo der Zustand
    // absichtlich nicht geprueft wird: dort sitzt ein angemeldeter Inhaber
    // davor, der die Zugangsdaten eines stillgelegten Standorts weiter lesen
    // koennen soll. Hier ist es ein oeffentlicher, unauthentifizierter
    // Endpunkt - wer einen Standort deaktiviert, erwartet, dass auch dessen
    // Freigabe-Links schweigen.
    if (!isset($site['state']) || $site['state'] !== 'active') {
        return array('status' => 'nicht_gefunden');
    }
    // Gilt nur fuer msno > 0, und das ist Absicht, nicht Nachlaessigkeit:
    // msno 0 ist der LoxBerry (der steht in fm_miniserver nie) UND die
    // Ablage eines Dashboards, das seine Geraete in den Kacheln traegt
    // (Spec 2026-09-23-dashboards Abschnitt 8). Beide laufen hier bewusst
    // vorbei; wer das "repariert", sperrt die Haelfte aller Freigaben aus.
    if ((int)$zeile['msno'] > 0) {
        $gefunden = false;
        foreach ($store->miniservers($zeile['site_id']) as $m) {
            if ((int)$m['msno'] === (int)$zeile['msno']) {
                $gefunden = true;
                break;
            }
        }
        if (!$gefunden) {
            return array('status' => 'nicht_gefunden');
        }
    }

    // Freigabelinks sind eine Lizenzfunktion (ab Silver) - fuer jede Art,
    // vor der Anmeldepruefung: ohne Lizenz gibt es nichts zu sehen, auch
    // nicht nach dem Login.
    $tierF = $stufe !== null ? $stufe : FM\Lizenz::stufeDesPartners($pdo);
    if (!FM\ChartFreigabe::erlaubt($tierF, $matrixPfad !== null ? $matrixPfad : FM\Lizenz::STANDARD_PFAD, $signerPub32)) {
        return array('status' => 'lizenz_fehlt');
    }

    if ($zeile['login_pflicht']) {
        // ACHTUNG, die Reihenfolge traegt hier die Sicherheit: sessionOk() ist
        // die eigentliche Schranke, NICHT darfAmStandort(). "betrachter" ist
        // Rang 0, und eine leere $wer-Struktur (= anonymer Besucher) ergibt
        // ebenfalls Rang 0 - darfAmStandort() allein liefert fuer einen
        // Unangemeldeten also true. Wer diese Bedingung jemals umstellt oder
        // die Rollenpruefung fuer sich allein verwendet, oeffnet den Endpunkt
        // fuer jeden. Zugesichert in tests/php/t_138_share_php.php.
        $ok = FM\Ui\Layout::sessionOk($sessionChk) && FM\Rollen::darfAmStandort($wer, $zeile['site_id'], 'betrachter', $pdo);
        if (!$ok) {
            return array('status' => 'login_noetig', 'next' => 'share.php?t=' . $token);
        }
    }

    if ($zeile['art'] === 'wert') {
        $tier = $stufe !== null ? $stufe : FM\Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : FM\Lizenz::STANDARD_PFAD;
        if (!chart_wert_lizenz_ok($tier, $pfad, $signerPub32)) {
            return array('status' => 'lizenz_fehlt');
        }
    }

    if ($zeile['art'] === 'dash') {
        $tier = $stufe !== null ? $stufe : FM\Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : FM\Lizenz::STANDARD_PFAD;
        // Geprueft wird "dashboards", NICHT "charts": fehlt letztere, bleibt
        // eine einzelne Kachel der Art 'wert' ohne Daten, das uebrige
        // Dashboard erscheint trotzdem. Ein Dashboard, das wegen EINER
        // Kachel ganz verschwindet, waere auf einem Monitor die schlechtere
        // Antwort (Spec Abschnitt 8).
        if (!FM\Dashboard::erlaubt($tier, $pfad, $signerPub32)) {
            return array('status' => 'lizenz_fehlt');
        }
        // Das Dashboard muss es geben UND es muss zu dem Standort gehoeren,
        // der in der Freigabezeile steht. FreigabeApi laesst eine fremde id
        // gar nicht erst eintragen - das hier ist die zweite Schranke, denn
        // eine Zeile kann auch von Hand, aus einem Datenbank-Import oder aus
        // einer aelteren Fassung stammen. Ein Dashboard buendelt Werte
        // MEHRERER Geraete; eine Zeile mit fremdem Ziel waere deshalb der
        // teuerste Fehler dieses Endpunkts.
        //
        // Ist das Dashboard geloescht, antwortet der Endpunkt wie auf ein
        // unbekanntes Token - die Freigabezeile selbst bleibt stehen, genau
        // wie bei einem abgewaehlten Chart-Wert.
        $dash = FM\Dashboard::lesen($pdo, (string)$zeile['ziel']);
        if ($dash === null || $dash['site_id'] !== $zeile['site_id']) {
            return array('status' => 'nicht_gefunden');
        }
        return array('status' => 'gefunden', 'zeile' => $zeile, 'site' => $site, 'dash' => $dash);
    }

    if ($zeile['art'] === 'schema') {
        $tier = $stufe !== null ? $stufe : FM\Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : FM\Lizenz::STANDARD_PFAD;
        // Geprueft wird "schema", NICHT "charts" - aus demselben Grund wie
        // beim Dashboard: Fehlt letztere, bleibt ein einzelnes Wert-Element
        // ohne Daten, der Grundriss erscheint trotzdem. Ein Schema, das wegen
        // EINES Elements ganz verschwindet, waere die schlechtere Antwort.
        if (!FM\Schema::erlaubt($tier, $pfad, $signerPub32)) {
            return array('status' => 'lizenz_fehlt');
        }
        // Zweite Schranke wie beim Dashboard: Das Schema muss es geben UND es
        // muss zu dem Standort gehoeren, der in der Freigabezeile steht. Ein
        // Systemschema buendelt Werte MEHRERER Geraete; eine Zeile mit
        // fremdem Ziel waere deshalb der teuerste Fehler dieses Endpunkts.
        $schema = FM\Schema::lesen($pdo, (string)$zeile['ziel']);
        if ($schema === null || $schema['site_id'] !== $zeile['site_id']) {
            return array('status' => 'nicht_gefunden');
        }
        return array('status' => 'gefunden', 'zeile' => $zeile, 'site' => $site, 'schema' => $schema);
    }

    return array('status' => 'gefunden', 'zeile' => $zeile, 'site' => $site);
}

/**
 * Die Sprache einer Freigabe-Seite. Angemeldet gilt dasselbe wie in der
 * Partner-UI (Profilsprache, sonst die Cookie-Wahl). Ohne Anmeldung gibt es
 * keinen Hinweis auf eine Wunschsprache ausser dem Browser - dessen Sprache,
 * und wenn keine unterstuetzte darunter ist, Englisch. Das Cookie fm_lang
 * zaehlt dort bewusst nicht: der Empfaenger eines Links hat es nie gesetzt.
 */
function share_sprache(array $user, array $cookie, string $acceptLanguage): string
{
    if (!empty($user)) {
        if (isset($user['sprache']) && is_string($user['sprache']) && isset(FM\Lang::SPRACHEN[$user['sprache']])) {
            return $user['sprache'];
        }
        $wahl = isset($cookie[FM\Lang::COOKIE]) ? (string)$cookie[FM\Lang::COOKIE] : '';
        if (isset(FM\Lang::SPRACHEN[$wahl])) {
            return $wahl;
        }
    }
    return FM\Lang::ausBrowser($acceptLanguage, 'en');
}

/**
 * Liest Titel + Chart-Daten fuer eine gefundene Freigabe-Zeile - Wieder-
 * verwendung der bereits testbaren Funktionen aus chart.php/systemchart.php,
 * kein Duplikat der Datenlogik. null = Chart nicht mehr vorhanden.
 */
function share_daten_lesen(PDO $pdo, array $zeile, array $site, int $now, array $cfg): ?array
{
    $msDaten = null;
    if ((int)$zeile['msno'] === 0) {
        // loxberryName() braucht den VOLLEN Standort-Datensatz (Feld
        // loxberry_name), nicht nur die Id - $site kommt bereits fertig aus
        // share_entscheiden() (Store::siteById()), kein zweiter Datenbankzugriff noetig.
        $msDaten = array('name' => FM\Ui\Miniservers::loxberryName($site));
    } else {
        foreach ((new FM\Store($pdo))->miniservers($zeile['site_id']) as $m) {
            if ((int)$m['msno'] === (int)$zeile['msno']) {
                $msDaten = $m;
                break;
            }
        }
    }
    if ($msDaten === null) {
        return null;
    }
    $msName = (string)$msDaten['name'];

    if ($zeile['art'] === 'wert') {
        list($blockUuid, $outName) = array_pad(explode('|', $zeile['ziel'], 2), 2, '');
        $tier = FM\Lizenz::stufeDesPartners($pdo);
        $daten = chart_wert_daten_lesen($pdo, $zeile['site_id'], (int)$zeile['msno'], $blockUuid, $outName, $now, $tier, $cfg);
        if ($daten === null) {
            return null;
        }
        return array(
            'titel' => $daten['label'], 'ms_name' => $msName, 'einheit' => $daten['einheit'], 'typ' => $daten['chart_typ'],
            'fein' => array(array('name' => $daten['label'], 'rolle' => 'primaer',
                'daten' => array_map(function ($r) { return array($r['t'] * 1000, round($r['avg'], 2)); }, $daten['fein']))),
            'grob' => array(array('name' => $daten['label'], 'rolle' => 'primaer',
                'daten' => array_map(function ($r) { return array($r['t'] * 1000, round($r['avg'], 2)); }, $daten['grob']))),
            'spanne_fein' => 86400 * 1000, 'spanne_grob' => $daten['spanne_grob'],
        );
    }

    // art === 'system'
    $istLoxberry = ((int)$zeile['msno'] === 0);
    $metriken = $istLoxberry ? lb_verlauf_metriken() : ms_verlauf_metriken();
    if (!isset($metriken[$zeile['ziel']])) {
        return null;
    }
    $metrik = $metriken[$zeile['ziel']];
    $scope = $istLoxberry ? 'lb' : 'ms';
    return array(
        'titel' => FM\Lang::t($metrik['label']), 'ms_name' => $msName, 'einheit' => $metrik['einheit'], 'typ' => 'linie',
        'fein' => ms_verlauf_reihen_lesen($pdo, $zeile['site_id'], (int)$zeile['msno'], $metrik['reihen'], 300, $now - FM\Metrics::RETENTION[300], $now, $scope),
        'grob' => ms_verlauf_reihen_lesen($pdo, $zeile['site_id'], (int)$zeile['msno'], $metrik['reihen'], 3600, $now - FM\Metrics::RETENTION[3600], $now, $scope),
        'spanne_fein' => FM\Metrics::RETENTION[300] * 1000, 'spanne_grob' => FM\Metrics::RETENTION[3600] * 1000,
    );
}

/**
 * Die <body>-Attribute einer Freigabe-Seite: die Klasse fm-dark, wenn die
 * Freigabe auf "dunkel" steht (Nutzerwunsch 2026-09-27).
 *
 * Bis dahin war jede Freigabe hell - diese Seite laedt fm.js nicht und hat
 * deshalb auch keinen Themenumschalter, an dem ein Betrachter etwas aendern
 * koennte. Deshalb bestimmt die FREIGABE das Aussehen, nicht das Cookie
 * fm_theme: Ein angemeldeter Partner mit dunkler Oberflaeche soll denselben
 * Link genauso sehen wie der anonyme Betrachter, dem er ihn geschickt hat -
 * sonst pruefte er eine Darstellung, die beim Empfaenger anders aussieht.
 *
 * Die Diagramme ziehen mit: fm-charts.js liest seine Farben zur Laufzeit mit
 * getComputedStyle(document.body) aus den Tokens, und genau dort haengt die
 * Klasse.
 *
 * Parameter ist der THEME-Schluessel, nicht die Freigabezeile: Die
 * Dashboard-Seite bekommt die Zeile bewusst nicht (t_149 sichert das zu -
 * was sie nicht kennt, kann sie nicht ins Markup schreiben), und ein
 * einzelner Schluessel reicht hier. null oder ein unbekannter Wert ergibt
 * hell, wie eine Zeile von vor Migration 051.
 */
function share_body_attr(?string $theme): string
{
    return $theme === 'dunkel' ? ' class="fm-dark"' : '';
}

/** Reine Ausgabefunktion - kein Layout::head()/foot(), keine Navigation. */
function share_seite_rendern(string $partnerName, string $siteName, array $zeile, array $daten): void
{
    // Browser-Tab-Titel wie chart.php/systemchart.php: "<Label> - <Miniserver>".
    $titel = $daten['titel'] . ' - ' . $daten['ms_name'];
    echo '<!DOCTYPE html>' . "\n<html lang=\"" . FM\Ui\Layout::esc(FM\Lang::aktuell()) . "\">\n<head>\n";
    echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    echo '<meta name="robots" content="noindex, nofollow">' . "\n";
    echo '<title>' . FM\Ui\Layout::esc($titel) . ' - SmartFleet</title>' . "\n";
    echo '<link rel="stylesheet" href="ui/assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '">' . "\n";
    echo '<script src="ui/assets/echarts-5.6.0.min.js?v=' . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n";
    echo '<script src="ui/assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";
    echo "</head>\n<body" . share_body_attr(isset($zeile['theme']) ? (string)$zeile['theme'] : null) . ">\n";
    // Titel, Standort und Geraet stehen in EINER Zeile oben rechts, nicht
    // als Ueberschrift ueber dem Diagramm (Nutzerwunsch 2026-09-24): Jede
    // Zeile Kopf ist eine Zeile weniger Diagramm.
    $werkzeug = '';
    // NUR Zoom und Aktualisierung (Nutzerwunsch) - Download/Bild/Freigabe
    // gehoeren zur Partner-UI, nicht auf eine oeffentliche, anonyme Seite.
    $werkzeug .= '<button type="button" class="fm-verlauf-icon-knopf" data-verlauf-zoom-bereich '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zoom_bereich')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_zoom_bereich')) . '">'
        . FM\Ui\Layout::iconBereichZoom() . '</button>' . "\n";
    $werkzeug .= '<button type="button" class="fm-verlauf-icon-knopf fm-aktiv" data-verlauf-auto-refresh aria-pressed="true" '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_auto_refresh')) . '" '
        . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_auto_refresh')) . '">'
        . FM\Ui\Layout::iconAktualisieren() . '</button>' . "\n";
    echo FM\Ui\Layout::shareKopf(
        $partnerName, (string)$daten['titel'], $siteName . ' · ' . $daten['ms_name'], $werkzeug
    );
    echo '<main class="fm-share-inhalt">' . "\n";
    echo '<div class="fm-verlauf-vollbild-chart" id="fm-verlauf-vollbild"></div>' . "\n";
    echo '</main>' . "\n";

    $zoomSekunden = $zeile['zoom'] !== null && isset(FM\ChartFreigabe::ZOOM_KATALOG[$zeile['zoom']])
        ? FM\ChartFreigabe::ZOOM_KATALOG[$zeile['zoom']] : null;
    echo '<script type="application/json" id="fm-share-daten">'
        . json_encode(array(
            'einheit' => $daten['einheit'], 'typ' => $daten['typ'], 'stufe' => $zeile['stufe'],
            'fein' => $daten['fein'], 'grob' => $daten['grob'],
            'spanne_fein' => $daten['spanne_fein'], 'spanne_grob' => $daten['spanne_grob'],
            'zoom_sekunden' => $zoomSekunden,
        ), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
    echo '<script>' . "\n"
        . '(function () {' . "\n"
        . '  var d = JSON.parse(document.getElementById("fm-share-daten").textContent);' . "\n"
        . '  var reihe = d.stufe === "fein" ? d.fein : d.grob;' . "\n"
        . '  var spanne = d.stufe === "fein" ? d.spanne_fein : d.spanne_grob;' . "\n"
        . '  window.FMCharts.verlaufGross("fm-verlauf-vollbild", reihe, d.einheit, spanne, d.typ);' . "\n"
        . '  if (d.zoom_sekunden) {' . "\n"
        . '    var chart = window.echarts.getInstanceByDom(document.getElementById("fm-verlauf-vollbild"));' . "\n"
        . '    var jetzt = Date.now();' . "\n"
        . '    chart.setOption({ xAxis: { min: jetzt - d.zoom_sekunden * 1000, max: jetzt } });' . "\n"
        . '  }' . "\n"
        . '  var zoomKnopf = document.querySelector("[data-verlauf-zoom-bereich]");' . "\n"
        . '  if (zoomKnopf) {' . "\n"
        . '    zoomKnopf.addEventListener("click", function () {' . "\n"
        . '      window.FMCharts.bereichZoomAktivieren("fm-verlauf-vollbild");' . "\n"
        . '    });' . "\n"
        . '  }' . "\n"
        . '  window.FMCharts.autoRefreshEinrichten(document.querySelector("[data-verlauf-auto-refresh]"), 60 * 1000);' . "\n"
        . '})();' . "\n"
        . '</script>' . "\n";
    echo "</body>\n</html>\n";
}

/**
 * Die geteilte Seite EINES Dashboards - schreibgeschuetzt, ohne Kopfzeile
 * und Navigation, wie share_seite_rendern() beim Chart.
 *
 * Der Kopf und die Assetpfade stehen hier statt in Layout::head(): share.php
 * liegt in der SERVERWURZEL, Layout::head() schreibt seine Pfade aber
 * relativ zu ui/ (assets/fm.css). Von hier aus waere jedes davon ein 404.
 * Das Raster selbst kommt aus dashboard_raster_rendern(), also aus derselben
 * Funktion wie in der Partner-UI.
 */
function share_dashboard_seite_rendern(
    string $partnerName, string $siteName, array $dash, array $kacheln, array $daten, ?string $theme
): void {
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    echo '<!DOCTYPE html>' . "\n<html lang=\"" . $esc(FM\Lang::aktuell()) . "\">\n<head>\n";
    echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    echo '<meta name="robots" content="noindex, nofollow">' . "\n";
    echo '<title>' . $esc((string)$dash['name']) . ' - SmartFleet</title>' . "\n";
    echo '<link rel="stylesheet" href="ui/assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '">' . "\n";
    echo '<link rel="stylesheet" href="ui/assets/gridstack-12.4.0.min.css?v='
        . FM\Ui\Layout::assetVersion('gridstack-12.4.0.min.css') . '">' . "\n";
    echo "</head>\n<body" . share_body_attr($theme) . ">\n";
    // Derselbe Kopf wie beim geteilten Chart und wie in der Vollansicht:
    // Name und Standort in EINER Zeile oben rechts. Ein Dashboard buendelt
    // mehrere Geraete, deshalb steht hier KEIN Geraetename - den traegt
    // jede Kachel selbst.
    echo FM\Ui\Layout::shareKopf($partnerName, (string)$dash['name'], $siteName);
    echo '<main class="fm-share-inhalt fm-share-inhalt-breit">' . "\n";
    // Kein CSRF-Token: ohne Sitzung gibt es keines, und die Seite sendet
    // nichts. $darfAendern ist false, damit entfallen Werkzeugleiste,
    // Freigabe-Knopf, beide Popups und freigabe.js.
    dashboard_raster_rendern(
        (string)$dash['site_id'], $dash, $kacheln, $daten, false, '', false, 'ui/', true
    );
    echo '</main>' . "\n";
    echo "</body>\n</html>\n";
}

/**
 * Die Freigabe-Seite EINES Systemschemas. Aufbau zeichengleich zu
 * share_dashboard_seite_rendern(); die Flaeche kommt aus
 * schema_flaeche_rendern(), also aus derselben Funktion wie in der
 * Partner-UI.
 *
 * Das TOKEN reist mit: Ohne Sitzung ist es der einzige Weg an das
 * Hintergrundbild (ui/schema-bild.php). Ohne es bliebe die Flaeche leer -
 * und das Bild IST die Freigabe.
 */
function share_schema_seite_rendern(
    string $partnerName, string $siteName, array $schema, array $elemente, array $daten, string $token,
    ?string $theme
): void {
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    echo '<!DOCTYPE html>' . "\n<html lang=\"" . $esc(FM\Lang::aktuell()) . "\">\n<head>\n";
    echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    echo '<meta name="robots" content="noindex, nofollow">' . "\n";
    echo '<title>' . $esc((string)$schema['name']) . ' - SmartFleet</title>' . "\n";
    echo '<link rel="stylesheet" href="ui/assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '">' . "\n";
    // Kein Gridstack-Stylesheet: die Flaeche ist kein Raster.
    echo "</head>\n<body" . share_body_attr($theme) . ">\n";
    echo FM\Ui\Layout::shareKopf($partnerName, (string)$schema['name'], $siteName);
    echo '<main class="fm-share-inhalt fm-share-inhalt-breit">' . "\n";
    // Kein CSRF-Token: ohne Sitzung gibt es keines, und die Seite sendet
    // nichts. $darfAendern ist false, damit entfallen Werkzeugleiste,
    // Freigabe-Knopf, die drei Editor-Popups und freigabe.js - das
    // Verlaufs-Popup bleibt.
    schema_flaeche_rendern(
        (string)$schema['site_id'], $schema, $elemente, $daten, false, '', false, 'ui/', true, $token
    );
    echo '</main>' . "\n";
    echo "</body>\n</html>\n";
}

function share_nicht_gefunden_rendern(): void
{
    http_response_code(404);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>' . FM\Ui\Layout::esc(FM\Lang::t('share.nicht_gefunden_titel')) . ' - SmartFleet</title>'
        . '<link rel="stylesheet" href="ui/assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '"></head><body>'
        . '<main class="fm-share-inhalt"><p>' . FM\Ui\Layout::esc(FM\Lang::t('share.nicht_gefunden_text')) . '</p></main>'
        . '</body></html>';
}

function share_lizenz_fehlt_rendern(): void
{
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>' . FM\Ui\Layout::esc(FM\Lang::t('share.lizenz_fehlt_titel')) . ' - SmartFleet</title>'
        . '<link rel="stylesheet" href="ui/assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '"></head><body>'
        . '<main class="fm-share-inhalt"><p>' . FM\Ui\Layout::esc(FM\Lang::t('share.lizenz_fehlt_text')) . '</p></main>'
        . '</body></html>';
}

if (!defined('FM_SHARE_TESTMODUS')) {
    header('X-Robots-Tag: noindex, nofollow');
    // Die Sprache haengt am Browser (share_sprache()) - ein Zwischenspeicher
    // darf eine englische Fassung nicht an einen deutschen Browser geben.
    header('Vary: Accept-Language, Cookie');

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $now = time();

    // Kein Cron auf Shared Hosting - abgelaufene Freigaben (Nutzerwunsch:
    // "nach dieser Zeit wird die Freigabe automatisch geloescht") raeumen
    // sich stattdessen bei jedem Aufruf dieses ohnehin haeufig besuchten
    // Endpunkts mit auf, dasselbe traege Muster wie FM\Notzugang::ausloesen().
    FM\ChartFreigabe::abgelaufeneLoeschen($pdo, $now);

    $token = isset($_GET['t']) ? (string)$_GET['t'] : '';
    $sid = FM\Ui\Layout::sid();
    $chk = FM\Session::check($pdo, $sid, $now);
    $wer = array();
    $user = array();
    if (!empty($chk['ok']) && !empty($chk['user_id'])) {
        $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
        if (!empty($user)) {
            $wer = array('id' => (int)$user['id'], 'rolle' => isset($user['rolle']) ? (string)$user['rolle'] : '',
                'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global');
        }
    }
    // Vor jeder Ausgabe, auch vor den Fehlerseiten.
    FM\Lang::fuerAnfrage(share_sprache(
        FM\Ui\Layout::sessionOk($chk) && is_array($user) ? $user : array(), $_COOKIE,
        isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? (string)$_SERVER['HTTP_ACCEPT_LANGUAGE'] : ''
    ));

    $erg = share_entscheiden($pdo, $token, $chk, $wer, null, null, null, $now);
    switch ($erg['status']) {
        case 'nicht_gefunden':
            share_nicht_gefunden_rendern();
            exit;
        case 'login_noetig':
            // $erg['next'] hat bereits exakt das Format "share.php?t=..." (siehe
            // share_entscheiden()) - identisch zu dem, was login_next_validieren()
            // in login.php erwartet. login.php liegt in ui/, der Sprung dorthin
            // braucht deshalb das ui/-Praefix; login.php selbst haengt beim
            // Erfolg wiederum '../' vor $next, weil es von SEINEM Verzeichnis aus
            // zurueck zur Serverwurzel muss (siehe login_abschliessen(), Task 8).
            header('Location: ui/login.php?next=' . rawurlencode($erg['next']));
            exit;
        case 'lizenz_fehlt':
            share_lizenz_fehlt_rendern();
            exit;
    }

    if ($erg['zeile']['art'] === 'dash') {
        // Die Stufe entscheidet hier zweierlei: die Spanne der groben Stufe
        // (Chart::wirksam()) und, je Kachel der Art 'wert', die Lizenz
        // "charts" (DashboardDaten::wert()). Der ZUGANG haengt dagegen an
        // Dashboard::erlaubt(), und das hat share_entscheiden() geprueft -
        // fehlt nur "charts", bleibt eine einzelne Kachel leer und das
        // Dashboard steht.
        //
        // Ohne Matrixpfad und Signaturschluessel, anders als in
        // share_entscheiden(): hier laeuft kein Test mehr mit, und die
        // ausgelieferte, signierte Matrix ist die richtige Quelle.
        $kacheln = FM\Dashboard::kacheln($pdo, (string)$erg['dash']['id']);
        $daten   = FM\DashboardDaten::alle(
            $pdo, $erg['dash'], $kacheln, $now, FM\Lizenz::stufeDesPartners($pdo), $cfg
        );
        share_dashboard_seite_rendern(
            FM\MailConfig::partnerName($pdo), (string)$erg['site']['name'], $erg['dash'], $kacheln, $daten,
            isset($erg['zeile']['theme']) ? (string)$erg['zeile']['theme'] : null
        );
        exit;
    }

    if ($erg['zeile']['art'] === 'schema') {
        // Dieselbe Aufteilung wie beim Dashboard: Der ZUGANG haengt an
        // Schema::erlaubt() (in share_entscheiden() geprueft), die Lizenz
        // "charts" nur an den einzelnen Wert-Elementen. Fehlt sie, bleibt
        // ein Element leer und der Grundriss steht.
        $elemente = FM\Schema::elemente($pdo, (string)$erg['schema']['id']);
        $daten    = FM\SchemaDaten::alle(
            $pdo, $erg['schema'], $elemente, $now, FM\Lizenz::stufeDesPartners($pdo), $cfg
        );
        share_schema_seite_rendern(
            FM\MailConfig::partnerName($pdo), (string)$erg['site']['name'],
            $erg['schema'], $elemente, $daten, $token,
            isset($erg['zeile']['theme']) ? (string)$erg['zeile']['theme'] : null
        );
        exit;
    }

    $daten = share_daten_lesen($pdo, $erg['zeile'], $erg['site'], $now, $cfg);
    if ($daten === null) {
        share_nicht_gefunden_rendern();
        exit;
    }
    share_seite_rendern(FM\MailConfig::partnerName($pdo), (string)$erg['site']['name'], $erg['zeile'], $daten);
    exit;
}
