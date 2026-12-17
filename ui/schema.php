<?php
// Vollansicht EINES Systemschemas - die Flaeche mit dem Grundriss und den
// frei platzierten Elementen. Aufbau wie ui/dashboard.php: eine reine
// Ausgabefunktion, darunter der Bootstrap hinter FM_UI_TESTMODUS, damit der
// Markup-Test sie ohne HTTP und ohne Datenbank aufrufen kann.
//
// KEIN eigener Rechtecode: die Entscheidung faellt in
// FM\Ui\SchemaApi::entscheiden(), damit Seite und Endpunkt nie
// auseinanderlaufen koennen.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// Kein Autoloader in diesem Projekt - jede benutzte Klasse ausdruecklich
// laden. Auch die, die ueber FM\Ui\SchemaApi ohnehin hereinkaemen:
// require_once ist idempotent, und ein transitiver Pfad, der sich einmal
// aendert, nimmt sonst diese Seite mit.
foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen',
               'ChartFreigabe', 'Schema', 'SchemaBild', 'Metrics', 'Spanne', 'Lang') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Firmware.php';
require_once __DIR__ . '/../lib/Ui/SchemaApi.php';
require_once __DIR__ . '/../lib/SchemaIconKatalog.php';
require_once __DIR__ . '/../lib/Ui/FreigabeModal.php';

/**
 * Die Texte, die schema.js braucht. Sie reisen als JSON-Attribut mit -
 * dasselbe Muster wie bei den Dashboards: ein window.FMLang.t() gibt es im
 * Browser nicht, ein Versuch damit hat dort schon einmal die rohen
 * Schluessel angezeigt.
 *
 * Die Fehlercodes 'ungueltig' und 'methode' haben bewusst KEINEN eigenen
 * Text: sie treffen nur einen falsch gebauten Request, den diese Seite gar
 * nicht senden kann; schema.js faellt dafuer auf fehler_unbekannt zurueck.
 */
function schema_texte(): array
{
    $keys = array(
        'quelle_fehlt', 'quelle_waehlen', 'takt_fehler', 'layout_schmal', 'element_entfernen',
        'element_neu', 'takt', 'ungespeichert', 'leer',
        'art_wert', 'art_system', 'art_text', 'art_weblink', 'art_schemalink',
        'art_dashlink', 'art_form', 'art_gruppe_werte', 'art_gruppe_beschriftung', 'art_gruppe_links',
        'stufe_grob',
        'zoom_alles', 'zoom_stunden_6', 'zoom_stunden_24', 'zoom_tage_2', 'zoom_tage_7', 'zoom_tage_30',
        // Die Wortpaare der Wertzuordnung: Sie stehen im Dropdown und
        // muessen deshalb uebersetzt sein. schema.js baut daraus die
        // Eintraege in beide Richtungen ("0:Gesperrt | 1:Frei" und
        // umgekehrt).
        'zuordnung_keine', 'zuordnung_eigene', 'element_einstellen',
        'zu_aus', 'zu_ein', 'zu_zu', 'zu_auf', 'zu_geschlossen', 'zu_offen',
        'zu_inaktiv', 'zu_aktiv', 'zu_nein', 'zu_ja', 'zu_normal', 'zu_stoerung',
        'zu_gesperrt', 'zu_frei',
        'bild_warnung', 'bild_ohne', 'bild_kein', 'schrift',
        'bild_modus_original', 'bild_modus_passend', 'bild_modus_verzerrt',
        'fehler_name', 'fehler_element', 'fehler_zuviele',
        'fehler_sitzung', 'fehler_csrf', 'fehler_antwort', 'fehler_berechtigung', 'fehler_unbekannt',
        'fehler_gross', 'fehler_typ', 'fehler_masse', 'fehler_lesen', 'fehler_upload',
        'fehler_ablage', 'fehler_speicher',
        'icon_standard', 'icon_bei_0', 'icon_bei_1', 'icon_gruppe_alle', 'icon_kein',
        'icon_wie_standard', 'icon_gewaehlt', 'icon_keins_gewaehlt', 'icon_zustand_leer',
        'icon_nichts_gefunden', 'icon_laden', 'icon_fehler', 'icon_vorschau_zustand',
    );
    $out = array();
    foreach ($keys as $k) {
        $out[$k] = FM\Lang::t('schema.' . $k);
    }
    // Ein Element ohne Messwert zeigt "Keine Daten" - NICHT eine Null. Ein
    // Zeiger auf 0 waere eine Aussage, die niemand gemessen hat.
    $out['keine_daten'] = FM\Lang::t('ms.chart_keine_daten');
    // Derselbe Sprachschluessel wie im Reiter "Systemwerte" - zwei Fassungen
    // desselben Satzes laufen beim naechsten Umformulieren auseinander.
    $out['meldung_schliessen'] = FM\Lang::t('chart.meldung_schliessen');
    return $out;
}

/**
 * Eine Zahl sprachunabhaengig ins Markup. number_format() mit ausdruecklich
 * gesetztem Dezimaltrenner statt (string)$v: Mit einem deutschen
 * Gebietsschema stuende sonst "20,5000" im Attribut, und parseFloat() im
 * Browser machte daraus 20.
 */
function schema_zahl(float $v, int $stellen): string
{
    return number_format($v, $stellen, '.', '');
}

/**
 * Die Adresse des Hintergrundbildes. IMMER ueber den Endpunkt, nie als
 * Dateipfad: Die Ablage liegt hinter einer .htaccess-Sperre, und der
 * Dateiname hat in der Seite nichts verloren.
 *
 * v=<updated_at> macht die Adresse nach jedem Bildwechsel neu - ohne das
 * zeigte ein Browser mit gefuelltem Zwischenspeicher weiter den alten
 * Grundriss.
 */
function schema_bild_url(array $schema, string $assetPraefix, string $token): string
{
    $url = $assetPraefix . 'schema-bild.php?id=' . rawurlencode((string)$schema['id'])
        . '&v=' . (int)$schema['updated_at'];
    if ($token !== '') {
        $url .= '&t=' . rawurlencode($token);
    }
    return $url;
}

/**
 * Die Icon-Knoepfe der Vollansicht, fertig maskiert - sie stehen in der
 * Kopfzeile der Seite (Layout::shareKopf()), rechts neben Schema- und
 * Standortname, nicht in der Karte: Die Flaeche soll dieselbe Hoehe haben
 * wie auf der oeffentlichen Freigabe-Seite.
 *
 * Leer ohne Aenderungsrecht: Ein Betrachter bekaeme sonst Knoepfe, deren
 * Aktionen die API mit "berechtigung" beantwortet.
 */
function schema_werkzeug(array $schema, bool $darfAendern, bool $freigabeAktiv): string
{
    if (!$darfAendern) {
        return '';
    }
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    $t   = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t($k)); };

    // Ein Schema oeffnet IMMER im Lesemodus, wie ein Dashboard: Der Stift
    // schaltet das Bearbeiten ein, ein zweiter Klick wieder aus - und
    // speichert dabei.
    //
    // disabled am Hinzufuegen-Knopf, solange nicht bearbeitet wird: Ein
    // Element, das man im Lesemodus anlegt, koennte danach niemand
    // speichern.
    $html  = '<button type="button" class="fm-verlauf-icon-knopf" data-sb="hinzufuegen" disabled '
        . 'aria-label="' . $t('schema.element_hinzufuegen') . '" '
        . 'title="' . $t('schema.element_hinzufuegen') . '">'
        . FM\Ui\Layout::iconPlus() . '</button>' . "\n";
    // disabled wie am Hinzufuegen-Knopf (Nutzerwunsch 2026-09-27): Ein
    // Bildwechsel im Lesemodus laedt die Seite neu und verwirft dabei jede
    // Auswahl - und er gehoert zum Bearbeiten, nicht zum Ansehen.
    $html .= '<button type="button" class="fm-verlauf-icon-knopf" data-sb="bild" disabled '
        . 'aria-label="' . $t('schema.bild') . '" title="' . $t('schema.bild') . '">'
        . FM\Ui\Layout::iconBild() . '</button>' . "\n";
    $html .= '<button type="button" class="fm-verlauf-icon-knopf" data-sb="bearbeiten-umschalten" '
        . 'aria-pressed="false" '
        . 'aria-label="' . $t('schema.bearbeiten') . '" title="' . $t('schema.bearbeiten') . '">'
        . FM\Ui\Layout::iconStift() . '</button>' . "\n";
    // Freigabe-Knopf, dasselbe Muster wie in dashboard.php: art="schema",
    // Ziel ist die Schema-id.
    $html .= '<button type="button" class="fm-verlauf-icon-knopf'
        . ($freigabeAktiv ? ' fm-verlauf-icon-knopf-freigabe-aktiv' : '') . '" '
        . 'data-freigabe-oeffnen data-art="schema" data-ziel-a="' . $esc((string)$schema['id']) . '" '
        . 'aria-label="' . $t('freigabe.knopf_titel') . '" title="' . $t('freigabe.knopf_titel') . '">'
        . FM\Ui\Layout::iconTeilen() . '</button>' . "\n";
    return $html;
}

/**
 * Ein Element als absolut positioniertes Kind der Flaeche.
 *
 * Der INHALT bleibt leer - schema.js fuellt ihn aus den Startdaten bzw. aus
 * dem Takt. Was hier steht, ist Lage und Stil, und zwar als data-Attribute
 * statt als fertiger style: Der Editor rechnet die Schriftgroesse bei jeder
 * Breitenaenderung neu, und ein bereits gesetzter style waere dann eine
 * zweite Quelle derselben Zahl.
 *
 * Ausnahme sind left/top/width/height und z-index: Sie haengen nicht an der
 * Anzeigebreite (Prozent ist Prozent) und stehen deshalb im style, damit die
 * Seite auch ohne JavaScript richtig aussieht.
 */
/**
 * Das Symbol, das ein Element bei $zustand zeigt (Spec
 * 2026-09-30-schema-symbole): das Symbol dieses Zustands, falls es eines
 * hat, sonst das Standardsymbol. Ohne eigene Farbe traegt ein
 * Zustandssymbol die Farbe des Standardsymbols. null = kein Symbol.
 *
 * Dieselbe Regel steht in schema.js (symbolWirksam) - der Server zeichnet
 * den ersten Stand, der Browser jeden weiteren Takt.
 *
 * @return array{icon:string,fill:bool,farbe:?string}|null
 */
function schema_icon_wirksam(array $e, ?int $zustand): ?array
{
    $std = null;
    if (isset($e['icon']) && $e['icon'] !== null) {
        $std = array('icon' => (string)$e['icon'], 'fill' => !empty($e['icon_fill']),
                     'farbe' => isset($e['icon_farbe']) ? $e['icon_farbe'] : null);
    }
    if ($zustand !== null && isset($e['icon_zustand'][(string)$zustand])) {
        $z = $e['icon_zustand'][(string)$zustand];
        return array('icon' => (string)$z['icon'], 'fill' => !empty($z['fill']),
                     'farbe' => $z['farbe'] !== null ? $z['farbe'] : ($std !== null ? $std['farbe'] : null));
    }
    return $std;
}

/**
 * Ein Symbol als Verweis auf den Symbolvorrat der Seite
 * (schema_icon_vorrat()). Die Farbe als Inline-Stil: Sie ist Kundenbestand,
 * geprueft auf '#RRGGBB' (Schema::farbeGueltig), und laeuft trotzdem durch
 * esc().
 */
function schema_icon_svg(array $sym): string
{
    $id = 'fm-si-' . $sym['icon'] . ($sym['fill'] ? '-f' : '');
    return '<svg class="fm-schema-el-icon" aria-hidden="true" focusable="false"'
        . ($sym['farbe'] !== null && $sym['farbe'] !== '' ? ' style="color:' . FM\Ui\Layout::esc($sym['farbe']) . '"' : '')
        . '><use href="#' . FM\Ui\Layout::esc($id) . '"></use></svg>';
}

/**
 * Der Symbolvorrat der Seite: ein unsichtbares <svg> mit je einem <symbol>
 * fuer genau die Symbole, die dieses Schema benutzt - Standard und je
 * Zustand, normal oder gefuellt. Kein zusaetzlicher Abruf, keine
 * Abhaengigkeit vom MIME-Typ, den ein Hoster fuer .svg ausliefert, und die
 * Freigabe-Seite bekommt ihn mit, weil sie diese Funktion ebenfalls ruft.
 * Ein Symbol, das der Editor spaeter waehlt, traegt schema.js hier nach.
 */
function schema_icon_vorrat(array $elemente): string
{
    $noetig = array();
    foreach ($elemente as $e) {
        if (isset($e['icon']) && $e['icon'] !== null) {
            $noetig[$e['icon'] . (!empty($e['icon_fill']) ? '-f' : '')] = array($e['icon'], !empty($e['icon_fill']));
        }
        if (isset($e['icon_zustand']) && is_array($e['icon_zustand'])) {
            foreach ($e['icon_zustand'] as $z) {
                $noetig[$z['icon'] . (!empty($z['fill']) ? '-f' : '')] = array($z['icon'], !empty($z['fill']));
            }
        }
    }
    $h = '<svg class="fm-schema-icon-vorrat" data-sb="icon-vorrat" aria-hidden="true" focusable="false"'
        . ' width="0" height="0">';
    foreach ($noetig as $id => $n) {
        if (!isset(FM\SchemaIconKatalog::ICONS[$n[0]])) {
            continue;
        }
        $pfad = FM\SchemaIconKatalog::ICONS[$n[0]][$n[1] ? 2 : 1];
        $h .= '<symbol id="fm-si-' . FM\Ui\Layout::esc($id) . '" viewBox="' . FM\SchemaIconKatalog::VIEWBOX . '">'
            . '<path d="' . FM\Ui\Layout::esc($pfad) . '"/></symbol>';
    }
    return $h . '</svg>' . "\n";
}

/**
 * Der Inhalt eines Elements: Symbol vorn oder hinten, dazwischen der Text
 * in einem eigenen <span>. Das Symbol steht NEBEN dem Text, nicht darin -
 * so kuerzt eine zu schmale Box nur den Text, das Symbol bleibt stehen.
 */
function schema_inhalt_html(array $e, string $text, ?int $zustand): string
{
    $sym = ($e['art'] === 'form') ? null : schema_icon_wirksam($e, $zustand);
    $svg = $sym !== null ? schema_icon_svg($sym) : '';
    $txt = '<span class="fm-schema-el-text">' . FM\Ui\Layout::esc($text) . '</span>';
    $hinten = isset($e['icon_pos']) && $e['icon_pos'] === 'hinten';
    return '<span class="fm-schema-el-inhalt">' . ($hinten ? $txt . $svg : $svg . $txt) . '</span>';
}

function schema_element_rendern(array $e, string $inhaltText, ?int $zustand = null): void
{
    $esc = function ($s): string { return FM\Ui\Layout::esc((string)$s); };

    $stil = 'left:' . schema_zahl((float)$e['x'], 4) . '%;'
        . 'top:' . schema_zahl((float)$e['y'], 4) . '%;'
        . 'width:' . schema_zahl((float)$e['w'], 4) . '%;'
        . 'height:' . schema_zahl((float)$e['h'], 4) . '%;'
        // Der Versatz haelt jedes Element ueber dem Hintergrundbild, auch
        // bei negativer Ebene - siehe FM\Schema::Z_OFFSET.
        . 'z-index:' . ((int)$e['z'] + FM\Schema::Z_OFFSET) . ';';
    if ((int)$e['rot'] !== 0) {
        $stil .= 'transform:rotate(' . (int)$e['rot'] . 'deg);';
    }

    echo '<div class="fm-schema-el" data-el-id="' . $esc($e['id']) . '"'
        . ' data-art="' . $esc($e['art']) . '"'
        . ' data-msno="' . (int)$e['msno'] . '"'
        . ' data-ziel="' . $esc($e['ziel']) . '"'
        . ' data-x="' . schema_zahl((float)$e['x'], 4) . '"'
        . ' data-y="' . schema_zahl((float)$e['y'], 4) . '"'
        . ' data-w="' . schema_zahl((float)$e['w'], 4) . '"'
        . ' data-h="' . schema_zahl((float)$e['h'], 4) . '"'
        . ' data-rot="' . (int)$e['rot'] . '"'
        . ' data-z="' . (int)$e['z'] . '"'
        . ' data-pt="' . schema_zahl((float)$e['schrift_pt'], 1) . '"'
        . ' data-fett="' . ($e['fett'] ? '1' : '0') . '"'
        . ' data-kursiv="' . ($e['kursiv'] ? '1' : '0') . '"'
        . ' data-rahmen="' . ($e['rahmen'] ? '1' : '0') . '"'
        . ' data-schrift-farbe="' . $esc($e['schrift_farbe'] === null ? '' : $e['schrift_farbe']) . '"'
        . ' data-bg-farbe="' . $esc($e['bg_farbe'] === null ? '' : $e['bg_farbe']) . '"'
        . ' data-bg-alpha="' . (isset($e['bg_alpha']) ? (int)$e['bg_alpha'] : 100) . '"'
        . ' data-rahmen-farbe="' . $esc($e['rahmen_farbe'] === null ? '' : $e['rahmen_farbe']) . '"'
        . ' data-beschriftung="' . $esc($e['beschriftung'] === null ? '' : $e['beschriftung']) . '"'
        // Leer und "keine Angabe" sind bei der Einheit VERSCHIEDENE Dinge
        // (fm_chart_sel.einheit-Kniff). Im Attribut laesst sich das nicht
        // unterscheiden, deshalb ein eigenes Flag daneben.
        . ' data-einheit="' . $esc($e['einheit'] === null ? '' : $e['einheit']) . '"'
        . ' data-einheit-gesetzt="' . ($e['einheit'] === null ? '0' : '1') . '"'
        // In der Sprache des Betrachters (Schema::zuordnungText()) - der
        // Editor erkennt so auch ein in der anderen Sprache gewaehltes Paar.
        . ' data-zu0="' . $esc($e['zu_0'] === null ? '' : (string)FM\Schema::zuordnungText($e['zu_0'])) . '"'
        . ' data-zu1="' . $esc($e['zu_1'] === null ? '' : (string)FM\Schema::zuordnungText($e['zu_1'])) . '"'
        . ' data-stufe="' . $esc($e['stufe']) . '"'
        . ' data-zoom="' . $esc($e['zoom'] === null ? '' : $e['zoom']) . '"'
        . ' data-icon="' . $esc(isset($e['icon']) && $e['icon'] !== null ? $e['icon'] : '') . '"'
        . ' data-icon-pos="' . $esc(isset($e['icon_pos']) ? $e['icon_pos'] : 'vorn') . '"'
        . ' data-icon-fill="' . (!empty($e['icon_fill']) ? '1' : '0') . '"'
        . ' data-icon-farbe="' . $esc(isset($e['icon_farbe']) && $e['icon_farbe'] !== null ? $e['icon_farbe'] : '') . '"'
        // Die Symbole je Zustand als JSON - dasselbe Muster wie data-texte.
        // JSON_FORCE_OBJECT: Mit den Schluesseln 0 und 1 machte json_encode
        // sonst eine Liste daraus, und ein im Browser entfernter Zustand 0
        // hinterliesse dort ein Loch, das als null zurueckkaeme.
        . ' data-icon-zustand="' . $esc(isset($e['icon_zustand']) && $e['icon_zustand'] !== null
            ? (string)json_encode($e['icon_zustand'], JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT) : '') . '"'
        . ' style="' . $esc($stil) . '">' . "\n";
    // Der Text ist Kundenbestand und laeuft durch esc(). Im Browser setzt
    // schema.js ihn ueber textContent, nie ueber innerHTML.
    echo schema_inhalt_html($e, $inhaltText, $zustand) . "\n";
    echo '</div>' . "\n";
}

/**
 * Die Flaeche selbst - die Karte mit dem Grundriss, den Elementen, ihren
 * Startdaten und den Skripten. Herausgezogen aus schema_seite_rendern(),
 * weil share.php (die oeffentliche Freigabe-Seite) genau dieses Stueck
 * braucht, aber weder Layout::head() noch die Navigation: zwei Fassungen
 * derselben Flaeche liefen mit dem ersten geaenderten data-Attribut
 * auseinander.
 *
 * $assetPraefix ist der Weg von der aufrufenden Seite zu ui/. Leer fuer die
 * Seiten IN ui/, 'ui/' fuer share.php in der Serverwurzel - ein Skript ohne
 * Praefix waere dort ein 404.
 *
 * $share schaltet die oeffentliche Betriebsart: data-share="1", woran
 * schema.js erkennt, dass es schema-api.php NICHT erreichen kann und seinen
 * Takt stattdessen als Seitenneuladen haelt. $token gehoert dazu - ohne ihn
 * bliebe die Flaeche auf der Freigabe-Seite ohne Grundriss.
 *
 * @param array $schema   Zeile aus FM\Schema::lesen()
 * @param array $elemente Zeilen aus FM\Schema::elemente()
 * @param array $daten    Eintraege aus FM\SchemaDaten::alle(), gleiche Reihenfolge
 * @param array $spannen  FM\Spanne::fuerOberflaeche(); die Freigabe-Seite hat keinen Verlauf
 */
function schema_flaeche_rendern(
    string $siteId, array $schema, array $elemente, array $daten, bool $darfAendern,
    string $csrf, bool $freigabeAktiv, string $assetPraefix = '', bool $share = false,
    string $token = '', array $spannen = array()
): void {
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    $t   = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t($k)); };

    $texteJson = json_encode(schema_texte(), JSON_UNESCAPED_UNICODE);

    // Ohne Hintergrundbild gilt eine gedachte Flaeche von 1600x900 - die
    // Bezugsbreite, auf die sich schrift_pt bezieht, braucht immer einen
    // Wert.
    $bw = ($schema['bild_w'] === null || (int)$schema['bild_w'] <= 0)
        ? FM\Schema::BEZUG_BREITE : (int)$schema['bild_w'];
    $bh = ($schema['bild_h'] === null || (int)$schema['bild_h'] <= 0)
        ? (int)round(FM\Schema::BEZUG_BREITE * 9 / 16) : (int)$schema['bild_h'];

    echo '<div class="fm-card fm-schema" id="fm-schema"'
        . ' data-site="' . $esc($siteId) . '"'
        . ' data-id="' . $esc((string)$schema['id']) . '"'
        // Leer = Schema des Standorts (jedes Geraet waehlbar), sonst die
        // Nummer des Geraets, auf das die Elemente beschraenkt sind.
        . ' data-msno="' . ($schema['msno'] === null ? '' : (int)$schema['msno']) . '"'
        . ' data-csrf="' . $esc($csrf) . '"'
        . ' data-bezug-breite="' . $bw . '"'
        . ' data-bezug-hoehe="' . $bh . '"'
        // Wie weit die 5-Minuten-Werte zurueckreichen und wie die Ansicht
        // deshalb heisst, je Art ('wert', 'system') - siehe FM\Spanne.
        . ' data-spannen="' . $esc((string)json_encode($spannen, JSON_UNESCAPED_UNICODE)) . '"'
        . ' data-max-elemente="' . FM\Schema::MAX_ELEMENTE . '"'
        // Die Groessengrenze reist mit, damit schema.js eine zu grosse
        // Datei melden kann, BEVOR sie uebertragen wird. Aus der Konstante,
        // nicht als zweite Zahl im Skript - zwei Fassungen derselben Grenze
        // liefen auseinander, und die im Browser waere die, der niemand
        // widerspricht.
        . ' data-bild-max="' . FM\SchemaBild::MAX_BYTES . '"'
        // Die Anzeigeart bestimmt, wie gross die Flaeche wird; gerechnet
        // wird sie in schema.js, weil sie vom Fenster abhaengt.
        . ' data-bild-modus="' . $esc(FM\Schema::bildModusGueltig(
            isset($schema['bild_modus']) ? (string)$schema['bild_modus'] : ''
        )) . '"'
        . ' data-texte="' . $esc($texteJson === false ? '{}' : $texteJson) . '"'
        . ($share ? ' data-share="1"' : '')
        . ' data-edit="' . ($darfAendern ? '1' : '0') . '">' . "\n";

    // Meldung und Schmal-Hinweis stehen OBEN, wie in jedem Popup dieses
    // Projekts - nicht unter der Flaeche, wo sie beim Speichern niemand
    // sieht.
    echo '<div class="fm-schema-meldung" data-sb="meldung" hidden></div>' . "\n";
    echo '<p class="fm-schema-hinweis" data-sb="schmal" hidden>' . $t('schema.layout_schmal') . '</p>' . "\n";

    if (count($elemente) === 0) {
        echo '<p class="fm-schema-hinweis" data-sb="leer">' . $t('schema.leer') . '</p>' . "\n";
    }

    // Das Seitenverhaeltnis steht als CSS-Variable am Container: So haelt die
    // Flaeche die Proportion des Bildes auch dann, wenn das Bild selbst noch
    // laedt - sonst sprangen alle Elemente beim Laden einmal.
    $hatBild = $schema['bild_datei'] !== null && $schema['bild_datei'] !== '';
    $modus   = FM\Schema::bildModusGueltig(
        isset($schema['bild_modus']) ? (string)$schema['bild_modus'] : ''
    );
    // aspect-ratio steht hier als Vorgabe FUER DEN MOMENT VOR dem ersten
    // Lauf von schema.js: Die endgueltige Groesse haengt vom Fenster ab und
    // wird dort gerechnet. Ohne diese Zeile waere die Flaeche bis dahin
    // hoehenlos und die Seite zuckte beim Laden.
    echo schema_icon_vorrat($elemente);
    echo '<div class="fm-schema-flaeche fm-schema-modus-' . $esc($modus)
        . ($hatBild ? '' : ' fm-schema-flaeche-leer') . '"'
        . ' data-sb="flaeche" style="aspect-ratio:' . $bw . ' / ' . $bh . '">' . "\n";
    if ($hatBild) {
        echo '<img class="fm-schema-bild" alt="" draggable="false" src="'
            . $esc(schema_bild_url($schema, $assetPraefix, $token)) . '">' . "\n";
    }

    // Von hinten nach vorn. FM\Schema::elemente() sortiert zwar schon so,
    // aber die Reihenfolge im Markup IST der Rueckfall, wenn z-index einmal
    // nicht greift (etwa in einem Ausdruck) - eine Zusicherung gehoert an
    // die Stelle, die sie behauptet, nicht zum Aufrufer. Stabil ueber den
    // Index, damit zwei Elemente auf derselben Ebene ihre Reihenfolge
    // behalten.
    $mitIndex = array();
    foreach ($elemente as $i => $e) {
        $mitIndex[] = array('i' => $i, 'e' => $e);
    }
    usort($mitIndex, function (array $a, array $b): int {
        $za = (int)$a['e']['z'];
        $zb = (int)$b['e']['z'];
        return ($za === $zb) ? ($a['i'] - $b['i']) : ($za - $zb);
    });
    $elemente = array();
    foreach ($mitIndex as $p) {
        $elemente[] = $p['e'];
    }

    $textVon = array();
    foreach ($daten as $d) {
        if (isset($d['id'])) {
            $textVon[(string)$d['id']] = $d;
        }
    }
    foreach ($elemente as $e) {
        // Nur die Arten OHNE Datenquelle tragen ihren Text schon im Markup.
        // Ein Messwert entsteht erst im Browser (er muss lokalisiert
        // formatiert werden) - deshalb bleibt er hier leer.
        $vor = '';
        if ($e['art'] === 'text') {
            $vor = (string)$e['ziel'];
        } elseif ($e['art'] === 'weblink' || $e['art'] === 'schemalink' || $e['art'] === 'dashlink') {
            $vor = ($e['beschriftung'] !== null && $e['beschriftung'] !== '')
                ? (string)$e['beschriftung'] : (string)$e['ziel'];
        }
        // Der erste Zustand kommt aus den Startdaten - so steht das
        // Zustandssymbol schon vor dem ersten Lauf von schema.js richtig.
        $d = isset($textVon[(string)$e['id']]) ? $textVon[(string)$e['id']] : null;
        $zustand = ($d !== null && isset($d['zustand']) && is_int($d['zustand'])) ? $d['zustand'] : null;
        schema_element_rendern($e, $vor, $zustand);
    }
    echo '</div>' . "\n";

    // Die Elementdaten des ersten Aufrufs - jeder weitere Stand kommt ueber
    // die API. Dasselbe Muster wie fm-dashboard-daten.
    echo '<script type="application/json" id="fm-schema-daten">'
        . json_encode($daten, JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    // Das Verlaufs-Popup bekommt JEDER, auch ein Betrachter und auch die
    // oeffentliche Freigabe-Seite: Auf der Flaeche liegt kein Diagramm
    // (Spec Abschnitt 1), der Verlauf ist der einzige Weg dorthin. Eine
    // Freigabe waere sonst weniger wert als eine Chart-Freigabe.
    schema_verlauf_popup($t);

    if ($darfAendern) {
        schema_editor_vorlagen($t);
        echo FM\Ui\FreigabeModal::html($csrf);
        schema_popups($t);
    }

    echo '</div>' . "\n";

    // Der Zaehler bis zur naechsten Aktualisierung steht UNTER der Karte,
    // rechts und klein - wie beim Dashboard. Ausserhalb der Karte, weil er
    // nicht zum Inhalt gehoert, sondern zum Betrieb der Anzeige.
    echo '<p class="fm-schema-takt" data-sb="takt"></p>' . "\n";

    // Reihenfolge ist bindend: echarts vor fm-charts.js (das Verlaufs-Popup),
    // die Geometrie vor schema.js, freigabe.js vor schema.js - schema.js
    // greift beim Start auf alle drei zu.
    echo '<script src="' . $assetPraefix . 'assets/echarts-5.6.0.min.js?v='
        . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n";
    echo '<script src="' . $assetPraefix . 'assets/fm-charts.js?v='
        . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";
    echo '<script src="' . $assetPraefix . 'assets/schema-geometrie.js?v='
        . FM\Ui\Layout::assetVersion('schema-geometrie.js') . '"></script>' . "\n";
    if ($share) {
        // Sonst kommt fm-api.js aus Layout::head(), das share.php nicht benutzt.
        echo '<script src="' . $assetPraefix . 'assets/fm-api.js?v='
            . FM\Ui\Layout::assetVersion('fm-api.js') . '"></script>' . "\n";
    }
    if ($darfAendern) {
        echo '<script src="' . $assetPraefix . 'assets/freigabe.js?v='
            . FM\Ui\Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
    }
    echo '<script src="' . $assetPraefix . 'assets/schema.js?v='
        . FM\Ui\Layout::assetVersion('schema.js') . '"></script>' . "\n";
}

/**
 * Das Verlaufs-Popup: ein Klick auf ein Wert-Element zeigt die Kurve, die
 * auf der Flaeche bewusst nicht liegt.
 *
 * Steht AUSSERHALB des $darfAendern-Blocks - es ist keine Bearbeitung,
 * sondern die einzige Art, an den Verlauf zu kommen. Auch auf der
 * oeffentlichen Freigabe-Seite.
 *
 * @param callable(string):string $t
 */
function schema_verlauf_popup(callable $t): void
{
    // Popup-Redesign (Variante "Mit Kennzahlen"): vier Kennzahlen des
    // sichtbaren Ausschnitts, darunter eine Leiste mit Zeitraum (Ansicht),
    // CSV und Bild, dann das Diagramm - es fuellt die feste Hoehe.
    $zahl = function (string $key, string $label): string {
        return '<div class="fm-kennzahl"><span>' . $label . '</span><b data-sb="kennzahl-' . $key . '">-</b></div>';
    };
    $inhalt = '<div class="fm-kennzahlen">' . $zahl('aktuell', $t('schema.kennzahl_aktuell')) . $zahl('min', $t('schema.kennzahl_min'))
        . $zahl('max', $t('schema.kennzahl_max')) . $zahl('mittel', $t('schema.kennzahl_mittel')) . '</div>' . "\n"
        . '<div class="fm-verlauf-leiste">'
        . FM\Ui\Popup::segment('fm-sb-verlauf-ansicht', array(
            // schema.js setzt beim Oeffnen die Laenge der Elementart ein.
            'fein' => array(FM\Spanne::text(86400), ''),
            'grob' => array(FM\Lang::t('schema.stufe_grob'), ''),
        ), 'fein', ' data-sb="verlauf-ansicht"')
        . '<span class="fm-verlauf-leiste-knoepfe">'
        . '<button type="button" class="fm-btn-icon" data-sb="verlauf-csv" title="' . $t('ms.verlauf_download') . '" aria-label="' . $t('ms.verlauf_download') . '">'
        . FM\Ui\Layout::iconDownload() . '</button>'
        . '<button type="button" class="fm-btn-icon" data-sb="verlauf-bild" title="' . $t('ms.verlauf_bild') . '" aria-label="' . $t('ms.verlauf_bild') . '">'
        . FM\Ui\Layout::iconKamera() . '</button>'
        . '</span></div>' . "\n"
        . '<div class="fm-schema-verlauf-chart" id="fm-schema-verlauf-chart"></div>' . "\n";
    echo FM\Ui\Popup::karte('fm-schema-verlauf-modal', '', $inhalt, '', array(
        'breite' => 'mittel',
        'titelAttr' => ' data-sb="verlauf-titel"',
        'meldung' => '<div class="fm-banner fm-banner-danger" data-sb="verlauf-fehler" hidden><span></span></div>',
    ));
}

/**
 * Auswahlrahmen und Symbole, die schema.js im Browser anhaengt.
 *
 * Symbolknoepfe sind in diesem Projekt IMMER gezeichnet (SVG), nie ein
 * Schriftzeichen - also reisen sie als <template> mit. Der Auswahlrahmen
 * steht aus demselben Grund hier und nicht als Zeichenkette im Skript.
 *
 * @param callable(string):string $t
 */
function schema_editor_vorlagen(callable $t): void
{
    echo '<template id="fm-schema-icon-weg">' . FM\Ui\Layout::iconTrash() . '</template>' . "\n";
    // Das Zahnrad sitzt in JEDEM Element oben rechts (Nutzerwunsch
    // 2026-09-27) und oeffnet dasselbe Popup wie das Plus. Es entsteht im
    // Browser, also reist das Symbol als <template> mit.
    echo '<template id="fm-schema-icon-zahnrad">' . FM\Ui\Layout::iconZahnrad() . '</template>' . "\n";
    // Vier Eckquadrate zum Skalieren und ein Griff darueber zum Drehen -
    // der Rahmen aus dem Loxone-Vorbild. Die Griffe tragen ihre Ecke im
    // data-Attribut; FMSchemaGeo.griffZuRahmen() versteht genau diese vier
    // Kuerzel.
    echo '<template id="fm-schema-auswahl-vorlage">'
        . '<div class="fm-schema-auswahl" data-sb="auswahl">'
        . '<span class="fm-schema-dreher" data-sb="dreher"></span>'
        . '<span class="fm-schema-griff" data-griff="ol"></span>'
        . '<span class="fm-schema-griff" data-griff="or"></span>'
        . '<span class="fm-schema-griff" data-griff="ul"></span>'
        . '<span class="fm-schema-griff" data-griff="ur"></span>'
        . '</div></template>' . "\n";
}

/**
 * Die drei Popups des Editors. Aufbau nach den Popup-Design-Regeln:
 * Meldung oben, Felder in einer .fm-form-row, der Speichern-Knopf in einer
 * .fm-modal-speichern-zeile AUSSERHALB des <form> (innerhalb stuende er
 * links statt zentriert).
 *
 * Die Felder bleiben leer bzw. ohne Optionen - schema.js fuellt sie, weil
 * erst dort feststeht, welche Quellen es gibt und welches Element gerade
 * gewaehlt ist.
 *
 * @param callable(string):string $t
 */
function schema_popups(callable $t): void
{
    // --- Element: EIN Popup fuer Anlegen UND Bearbeiten -------------------
    //
    // Das Zahnrad am Element und das Plus in der Kopfzeile fuehren beide
    // hierher. Oben eine Vorschau mit dem ECHTEN Live-Wert, darunter die
    // Quelle, unten die Darstellung.
    //
    // Aufbau streng nach den Popup-Design-Regeln:
    //   - EIN Feld je Zeile (label.fm-form-label > span.fm-form-label-text
    //     + span.fm-form-control),
    //   - Hilfetexte als <p class="fm-form-help"> UNMITTELBAR nach ihrem
    //     Label - die Einrueckung kommt aus der Geschwisterregel
    //     ".fm-form-label + .fm-form-help", ein Hilfetext IM Formularfeld
    //     bekaeme sie nicht,
    //   - Schalter als .fm-switch wie im Rest der Oberflaeche, nicht als
    //     nacktes <input type=checkbox> mit Text daneben.
    $feldZeile = function (string $label, string $inhalt, string $zeileAttr = '',
                           string $hilfe = '') use ($t): string {
        $h  = '<label class="fm-form-label"' . $zeileAttr . '>'
            . '<span class="fm-form-label-text">' . $label . '</span>'
            . '<span class="fm-form-control">' . $inhalt . '</span></label>' . "\n";
        if ($hilfe !== '') {
            $h .= '<p class="fm-form-help">' . $hilfe . '</p>' . "\n";
        }
        return $h;
    };
    $schalter = function (string $sb): string {
        return '<label class="fm-switch"><input type="checkbox" data-sb="' . $sb . '">'
            . '<span class="fm-switch-track"></span></label>';
    };

    // Popup-Redesign (Variante Reiter): Vorschau oben, darunter die Reiter
    // Inhalt (Art und genau die Felder der Art, bei Werten zusaetzlich
    // Beschriftung, Einheit, Wertzuordnung) und Darstellung (Stil). Welche
    // Zeile gilt, entscheidet weiter schema.js (zeigZeile). Keine
    // Hilfetexte; Pflichtfelder mit Stern.
    $pf = ' ' . FM\Ui\Popup::pflicht();
    ob_start();

    // Die Vorschau steht GANZ OBEN, ueber "Art" - man sieht zuerst, was
    // entsteht. Die innere Box traegt dieselbe Klasse wie ein echtes
    // Element, damit Rahmen, Ecken und Schrift nicht in zwei Fassungen
    // gepflegt werden.
    echo '<div class="fm-schema-el-vorschau">' . "\n";
    echo '<div class="fm-schema-el" data-sb="el-vorschau">'
        . '<span class="fm-schema-el-inhalt" data-sb="el-vorschau-text"></span></div>' . "\n";
    // Beim Waehlen von "Bei 0" / "Bei 1" zeigt die Vorschau diesen Zustand -
    // der Hinweis darunter sagt, dass es nicht der aktuelle Messwert ist.
    echo '<p class="fm-schema-vorschau-zustand" data-sb="el-vorschau-zustand"></p>' . "\n";
    echo '</div>' . "\n";

    echo FM\Ui\Popup::reiter('se', array(
        'inhalt' => array(FM\Lang::t('schema.reiter_inhalt'), FM\Ui\Popup::icon('status')),
        'darstellung' => array(FM\Lang::t('schema.element_stil'), FM\Ui\Popup::icon('palette')),
        'symbol' => array(FM\Lang::t('schema.reiter_symbol'), FM\Ui\Popup::icon('formen')),
    ));
    echo '<form data-sb="el-form" class="fm-form-row">' . "\n";
    echo '<div class="fm-pop-reiter-inhalt" data-pop-reiter-inhalt="se:inhalt" role="tabpanel">' . "\n";

    // --- Quelle ---
    echo '<div class="fm-form-row">' . "\n";
    echo $feldZeile($t('schema.art') . $pf, '<select data-sb="e-art"></select>');
    echo $feldZeile($t('schema.geraet') . $pf, '<select data-sb="e-geraet"></select>',
                    ' data-sb="e-zeile-geraet"');
    echo $feldZeile($t('schema.quelle') . $pf, '<select data-sb="e-quelle" data-pop-pflicht></select>',
                    ' data-sb="e-zeile-quelle"');
    echo $feldZeile($t('schema.text') . $pf, '<input type="text" data-sb="e-text" maxlength="200" data-pop-pflicht>',
                    ' data-sb="e-zeile-text"');
    echo $feldZeile($t('schema.url') . $pf,
                    '<input type="url" data-sb="e-url" maxlength="500" placeholder="https://" data-pop-pflicht>',
                    ' data-sb="e-zeile-url"');
    echo $feldZeile($t('schema.ziel_schema') . $pf, '<select data-sb="e-sprung" data-pop-pflicht></select>',
                    ' data-sb="e-zeile-sprung"');
    // Die Beschriftung hat je Art eine andere Aufgabe - und bei zwei Arten
    // gar keine (Nutzerfrage 2026-09-27: "Wo sehe ich das? Wozu ist das
    // da?"):
    //
    //   wert, system                     Vorsatz VOR dem Wert ("Kueche 21,5 °C")
    //   weblink, schemalink, dashlink     der sichtbare Linktext
    //   text                              nichts - der Inhalt steht im Feld "Text"
    //   form                              nichts - eine Flaeche hat keinen Inhalt
    //
    // Bei den letzten beiden ist die Zeile deshalb ausgeblendet. Ein Feld,
    // das nichts bewirkt, ist schlimmer als ein fehlendes: Man sucht
    // danach, wo es wirkt.
    echo $feldZeile($t('schema.beschriftung'),
                    '<input type="text" data-sb="e-beschriftung" maxlength="120">',
                    ' data-sb="e-zeile-beschriftung"');
    // Einheit genau wie im Zahnrad-Popup der Charts (FM\Ui\ChartsView):
    // Im FELD steht die Ueberschreibung, die automatisch erkannte Einheit
    // nur als Platzhalter - stuende sie als Inhalt darin, machte ein Klick
    // auf Uebernehmen aus einer geerbten Einheit eine feste. "Gar keine
    // Einheit" ist ein eigener SCHALTER, kein eingetipptes Leerzeichen
    // (Nutzerkorrektur 2026-09-27).
    // Feld und Schalter "keine" in EINER Zeile (Popup-Redesign: ein
    // Kombifeld statt zweier Zeilen).
    echo $feldZeile($t('schema.einheit'), '<span class="fm-pop-kombi"><input type="text" data-sb="e-einheit" maxlength="24">'
                    . $schalter('e-einheit-keine') . '<span class="fm-switch-label">' . $t('schema.einheit_keine_kurz') . '</span></span>',
                    ' data-sb="e-zeile-einheit"');
    echo $feldZeile($t('schema.stufe'), '<select data-sb="e-stufe"></select>',
                    ' data-sb="e-zeile-stufe"');
    echo $feldZeile($t('schema.zoom'), '<select data-sb="e-zoom"></select>',
                    ' data-sb="e-zeile-zoom"');
    echo '</div>' . "\n";

    // --- Wertzuordnung ---
    //
    // NUR bei einem Systemwert (Nutzerwunsch 2026-09-27), nicht bei einem
    // Geraetewert: Eine Kennzahl wie CPU-Auslastung wird nie 0 oder 1 im
    // Sinne eines Schaltzustands.
    //
    // Die beiden Textfelder sind gesperrt, solange im Dropdown nicht
    // "Eigene" steht - eine Auswahl im Dropdown GILT, und ein daneben
    // editierbares Feld, das nichts bewirkt, ist die schlimmere Variante
    // von beidem.
    echo '<div class="fm-form-row" data-sb="e-zeile-zuordnung">' . "\n";
    echo $feldZeile($t('schema.zuordnung'), '<select data-sb="e-zu-vorschlag"></select>');
    // Text bei 0 und bei 1 nebeneinander in EINER Zeile.
    echo $feldZeile($t('schema.zu_01'), '<span class="fm-pop-kombi">'
                    . '<input type="text" data-sb="e-zu0" maxlength="40" disabled aria-label="' . $t('schema.zu_0') . '" placeholder="0">'
                    . '<input type="text" data-sb="e-zu1" maxlength="40" disabled aria-label="' . $t('schema.zu_1') . '" placeholder="1"></span>');
    echo '</div>' . "\n";

    // --- Darstellung ---
    //
    // Hier stehen bewusst MEHRERE Felder in einer Zeile (Nutzerwunsch
    // 2026-09-27) - abweichend von der sonstigen Regel "ein Feld je Zeile".
    // Grund: Schriftgroesse, Fett, Kursiv und Textfarbe sind EINE
    // Entscheidung ueber die Schrift, so wie in einem
    // Textverarbeitungsprogramm; dasselbe gilt fuer Farbe und Deckkraft des
    // Hintergrunds und fuer Rahmen und Rahmenfarbe.
    //
    // Ein Zahlenfeld mit Schieber: Das Eingabefeld steht immer da, der
    // Schieber erscheint, sobald das Feld den Fokus hat (:focus-within im
    // CSS, kein JavaScript dafuer). Beide Richtungen haelt schema.js
    // synchron.
    $schieberFeld = function (string $sb, int $min, int $max, string $einheit = ''): string {
        return '<span class="fm-schieber-feld">'
            . '<span class="fm-schieber-eingabe">'
            // type=text, nicht number: Die Hoch/Runter-Pfeile eines
            // Zahlenfeldes sind unerwuenscht (Nutzerwunsch), und inputmode
            // holt auf dem Handy trotzdem die Zifferntastatur.
            . '<input type="text" inputmode="numeric" data-sb="' . $sb . '"'
            . ' data-min="' . $min . '" data-max="' . $max . '">'
            . ($einheit !== '' ? '<span class="fm-schieber-einheit">' . $einheit . '</span>' : '')
            . '</span>'
            . '<input type="range" class="fm-schieber" data-sb="' . $sb . '-schieber"'
            . ' min="' . $min . '" max="' . $max . '" step="1">'
            . '</span>';
    };

    echo '</div>' . "\n";
    echo '<div class="fm-pop-reiter-inhalt" data-pop-reiter-inhalt="se:darstellung" role="tabpanel" hidden>' . "\n";

    echo '<div class="fm-form-row">' . "\n";

    // Schrift: Groesse, Fett, Kursiv und Farbe in EINER Zeile.
    //
    // Die Groesse als Liste gaengiger Werte, aus der man waehlen KANN, ohne
    // auf sie festgelegt zu sein - und als type=text, damit keine
    // Hoch/Runter-Pfeile erscheinen. Ganze Zahlen: eine halbe Punktgroesse
    // hat auf einem Grundriss keine Bedeutung.
    //
    // Eigene Auswahlliste statt <datalist>: Deren Pfeil erscheint je nach
    // Browser nur beim Tippen oder gar nicht, und auf testapp liess sie
    // sich nicht oeffnen (Nutzermeldung 2026-09-27). Ein eigener Knopf mit
    // eigener Liste verhaelt sich ueberall gleich.
    $groessen = array(8, 9, 10, 11, 12, 14, 16, 18, 20, 22, 24, 26, 28, 36, 48, 72);
    $liste = '<ul class="fm-groesse-liste" data-sb="e-pt-liste" role="listbox" hidden>';
    foreach ($groessen as $g) {
        $liste .= '<li><button type="button" class="fm-groesse-eintrag" role="option"'
            . ' data-groesse="' . $g . '">' . $g . '</button></li>';
    }
    $liste .= '</ul>';
    echo $feldZeile($t('schema.schrift'),
        '<span class="fm-schrift-zeile">'
        . '<span class="fm-groesse-feld">'
        . '<input type="text" inputmode="numeric" class="fm-schrift-groesse" data-sb="e-pt"'
        . ' data-min="6" data-max="200">'
        . '<button type="button" class="fm-groesse-pfeil" data-sb="e-pt-auf"'
        . ' aria-expanded="false" aria-label="' . $t('schema.schrift_pt') . '"'
        . ' title="' . $t('schema.schrift_pt') . '">'
        . FM\Ui\Layout::iconChevronUnten() . '</button>'
        . $liste . '</span>'
        . '<button type="button" class="fm-schrift-knopf fm-schrift-fett" data-sb="e-fett"'
        . ' aria-pressed="false" title="' . $t('schema.fett') . '"'
        . ' aria-label="' . $t('schema.fett') . '">' . $t('schema.fett_kurz') . '</button>'
        . '<button type="button" class="fm-schrift-knopf fm-schrift-kursiv" data-sb="e-kursiv"'
        . ' aria-pressed="false" title="' . $t('schema.kursiv') . '"'
        . ' aria-label="' . $t('schema.kursiv') . '">' . $t('schema.kursiv_kurz') . '</button>'
        . '<input type="color" data-sb="e-schrift-farbe" title="' . $t('schema.schrift_farbe') . '"'
        . ' aria-label="' . $t('schema.schrift_farbe') . '">'
        . '</span>');

    // Hintergrund: Farbe und Deckkraft in EINER Zeile.
    echo $feldZeile($t('schema.bg_farbe'),
        '<span class="fm-stil-zeile">'
        . '<input type="color" data-sb="e-bg-farbe" title="' . $t('schema.bg_farbe') . '"'
        . ' aria-label="' . $t('schema.bg_farbe') . '">'
        . $schieberFeld('e-bg-alpha', 0, 100, '%')
        . '</span>');

    // Rahmen: Schalter und Farbe in EINER Zeile.
    echo $feldZeile($t('schema.rahmen'),
        '<span class="fm-stil-zeile">'
        . $schalter('e-rahmen')
        // Ohne Rahmen ist die Rahmenfarbe wirkungslos - ein bedienbares
        // Feld, das nichts bewirkt, ist die schlimmere Variante von beidem
        // (Nutzerwunsch 2026-09-27). schema.js schaltet sie mit dem Schalter
        // frei; gesperrt ist der Ausgangszustand, damit sie es auch ohne
        // JavaScript ist.
        . '<input type="color" data-sb="e-rahmen-farbe" disabled'
        . ' title="' . $t('schema.rahmen_farbe') . '"'
        . ' aria-label="' . $t('schema.rahmen_farbe') . '">'
        . '</span>');

    echo $feldZeile($t('schema.drehung'), $schieberFeld('e-rot', 0, 360, '°'));
    echo $feldZeile($t('schema.z_level'),
                    $schieberFeld('e-z', FM\Schema::Z_MIN, FM\Schema::Z_MAX));
    echo '</div>' . "\n";
    echo '</div>' . "\n";

    // --- Symbol ---
    //
    // Variante A der Spec 2026-09-30-schema-symbole: ein eigener Reiter
    // statt einer Zeile im Reiter "Inhalt" - das Raster braucht Platz, und
    // Auswahl, Position, Fuellung und Farbe stehen so an EINER Stelle.
    // Suche, Gruppen und Raster fuellt schema.js; der Katalog kommt erst
    // beim ersten Oeffnen ueber die API (aktion "icons").
    //
    // "Symbol fuer" (Standard / Bei 0 / Bei 1) nur beim Systemwert, wie die
    // Wertzuordnung. Die drei Knoepfe baut schema.js, weil sie das jeweils
    // gewaehlte Symbol als kleines Bild zeigen.
    echo '<div class="fm-pop-reiter-inhalt" data-pop-reiter-inhalt="se:symbol" role="tabpanel" hidden>' . "\n";
    echo '<div class="fm-form-row">' . "\n";
    echo $feldZeile($t('schema.icon_fuer'),
                    '<span class="fm-segment fm-icon-slots" data-sb="e-icon-slots" role="group"'
                    . ' aria-label="' . $t('schema.icon_fuer') . '"></span>',
                    ' data-sb="e-zeile-icon-slot"');
    echo '<div class="fm-icon-wahl">'
        . '<label class="fm-icon-suche">' . FM\Ui\Popup::icon('suche')
        . '<input type="text" data-sb="e-icon-suche" autocomplete="off"'
        . ' placeholder="' . $t('schema.icon_suche_platzhalter') . '" aria-label="' . $t('schema.icon_suche') . '"></label>'
        . '<div class="fm-icon-gruppen" data-sb="e-icon-gruppen" role="group" aria-label="' . $t('schema.icon_gruppe') . '"></div>'
        . '<div class="fm-icon-raster" data-sb="e-icon-raster" role="listbox" aria-label="' . $t('schema.icon_symbole') . '"></div>'
        . '<div class="fm-icon-gewaehlt" data-sb="e-icon-gewaehlt" aria-live="polite"></div>'
        . '</div>' . "\n";
    echo $feldZeile($t('schema.icon_position'), FM\Ui\Popup::segment('fm-se-icon-pos', array(
        'vorn' => array(FM\Lang::t('schema.icon_vorn'), FM\Ui\Popup::icon('vorn')),
        'hinten' => array(FM\Lang::t('schema.icon_hinten'), FM\Ui\Popup::icon('hinten')),
    ), 'vorn', ' data-sb="e-icon-pos"'));
    // Gefuellt und Farbe gelten fuer den gewaehlten Zustand; ohne Symbol
    // sind sie gesperrt (schema.js), die Farbe zusaetzlich ohne den
    // Schalter - ein bedienbares Feld, das nichts bewirkt, ist die
    // schlimmere Variante von beidem.
    echo $feldZeile($t('schema.icon_stil'),
        '<span class="fm-stil-zeile">'
        . $schalter('e-icon-fill') . '<span class="fm-switch-label">' . $t('schema.icon_gefuellt') . '</span>'
        . '<span class="fm-icon-farbe-schalter">' . $schalter('e-icon-eigene')
        . '<span class="fm-switch-label">' . $t('schema.icon_eigene_farbe') . '</span></span>'
        . '<input type="color" data-sb="e-icon-farbe" value="#E0A800" disabled'
        . ' title="' . $t('schema.icon_farbe') . '" aria-label="' . $t('schema.icon_farbe') . '">'
        . '</span>');
    echo '</div>' . "\n";
    echo '</div>' . "\n";
    echo '</form>' . "\n";
    $inhalt = (string)ob_get_clean();
    echo FM\Ui\Popup::karte('fm-schema-element-modal', FM\Lang::t('schema.element_titel'), $inhalt,
        FM\Ui\Popup::fuss('<button type="button" class="fm-btn" data-sb="el-speichern" data-pop-absenden>' . $t('schema.element_uebernehmen') . '</button>'),
        array('breite' => 'mittel', 'meldung' => '<div class="fm-banner fm-banner-danger" data-sb="el-fehler" hidden><span></span></div>'));

    // --- Hintergrundbild --------------------------------------------------
    // Popup-Redesign (Variante "Mit Vorschau"): die Vorschau zeigt den
    // Zustand nach dem Uebernehmen, ein Knopf waehlt ein anderes Bild, die
    // Anzeige ist ein Umschalter (Stellungen aus FM\Schema::BILD_MODI). Die
    // Warnung zum Seitenverhaeltnis erscheint erst, wenn ein neues Bild ein
    // anderes Verhaeltnis hat (schema.js); Hilfetexte entfallen.
    $modi = array();
    foreach (FM\Schema::BILD_MODI as $m) {
        $modi[$m] = array(FM\Lang::t('schema.bild_modus_' . $m), '');
    }
    $inhalt = '<div class="fm-banner fm-banner-warn" data-sb="bild-warnung" hidden>' . $t('schema.bild_warnung') . '</div>' . "\n"
        . '<div class="fm-schema-vorschau" data-sb="bild-vorschau">'
        . '<img class="fm-schema-vorschau-bild" data-sb="bild-vorschau-bild" alt="" hidden>'
        . '<p class="fm-schema-vorschau-leer" data-sb="bild-vorschau-leer">' . $t('schema.bild_kein') . '</p>'
        . '</div>' . "\n"
        . '<form data-sb="bild-form" class="fm-form-row">'
        . FM\Ui\Popup::zeile(FM\Lang::t('schema.bild_bild'),
            '<input type="file" data-sb="bild-datei" accept="image/png,image/jpeg" hidden>'
            . '<button type="button" class="fm-btn fm-btn-sekundaer" data-sb="bild-waehlen">' . FM\Ui\Layout::iconBild()
            . $t('schema.bild_waehlen') . '</button>', array('tag' => 'div'))
        . FM\Ui\Popup::zeile(FM\Lang::t('schema.bild_modus'), FM\Ui\Popup::segment('fm-sb-modus', $modi, 'passend', ' data-sb="bild-modus"'),
            array('tag' => 'div'))
        . '</form>' . "\n";
    // EINE Knopfzeile fuer beide Knoepfe (Popup-Regeln): links die
    // bestaetigende, rechts die gefaehrliche Aktion.
    $fuss = '<div class="fm-modal-speichern-zeile fm-schema-knopfzeile">'
        . '<button type="button" class="fm-btn" data-sb="bild-hochladen">' . $t('schema.bild_uebernehmen') . '</button>'
        . '<button type="button" class="fm-btn fm-btn-danger" data-sb="bild-weg">' . FM\Ui\Layout::iconTrash() . $t('schema.bild_entfernen') . '</button>'
        . '</div>' . "\n";
    echo FM\Ui\Popup::karte('fm-schema-bild-modal', FM\Lang::t('schema.bild_titel'), $inhalt, $fuss,
        array('meldung' => '<div class="fm-banner fm-banner-danger" data-sb="bild-fehler" hidden><span></span></div>'));
}

/**
 * Die Seite in der Partner-UI: Kopf, Flaeche, Fuss.
 *
 * Reine Ausgabefunktion, kein Datenbankzugriff - dasselbe Testbarkeits-
 * muster wie dashboard_seite_rendern().
 *
 * @param array{site_id:string,site_name:string,msno:?int,ms_name:string} $kontext
 */
function schema_seite_rendern(
    array $kontext, array $schema, array $elemente, array $daten, array $user, bool $darfAendern,
    string $csrf, ?array $kontoFlash, bool $remoteSupportAktiv, ?array $securityCfg, bool $freigabeAktiv
): void {
    // Vollbild, wie beim Dashboard: weder Kopfzeile mit Menue noch
    // Breadcrumb. Ein Systemschema laeuft dauerhaft auf einem Monitor, und
    // dort ist jede Zeile Rahmen eine Zeile weniger Grundriss. Der Rueckweg
    // ist der Tab selbst - schema-liste.js oeffnet die Seite in einem neuen.
    //
    // autoReload bleibt FALSE, und das ist der Kern dieser Seite: fm.js
    // tauscht beim Auto-Reload das ganze <main> aus. Das wuerde den Editor
    // mitten im Zustand zerreissen und jede echarts-Instanz im Popup
    // zerstoeren. schema.js haelt stattdessen seinen eigenen Takt.
    $mitte = $darfAendern
        ? '<p class="fm-share-warnung" data-sb="ungespeichert" hidden>'
            . FM\Ui\Layout::esc(FM\Lang::t('schema.ungespeichert')) . '</p>' . "\n"
        : '';
    $kopf = FM\Ui\Layout::shareKopf(
        '', (string)$schema['name'], (string)$kontext['site_name'],
        schema_werkzeug($schema, $darfAendern, $freigabeAktiv), $mitte
    );
    echo FM\Ui\Layout::head(
        (string)$schema['name'], $kontext['msno'] === null ? 'fleet' : 'miniserver', $user,
        '', array(), false, $kontoFlash, $remoteSupportAktiv, $securityCfg, true, '', $kopf
    );

    schema_flaeche_rendern(
        (string)$kontext['site_id'], $schema, $elemente, $daten, $darfAendern, $csrf, $freigabeAktiv,
        '', false, '', isset($kontext['spannen']) ? $kontext['spannen'] : array()
    );

    echo FM\Ui\Layout::foot();
}

/**
 * Fehlerseite im Rahmen der Anwendung statt eines nackten Statuscodes -
 * genau wie ui/dashboard.php es tut. Ein leeres 404 waere fuer den Partner
 * nicht von einem Serverausfall zu unterscheiden.
 */
function schema_fehlerseite_rendern(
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
    // requireSession() wie in ui/dashboard.php - sie leitet selbst auf
    // login.php und beendet.
    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $kontoFlash    = FM\Ui\Layout::kontoFlashLesen($pdo);
    $remoteSupport = FM\Auth::remoteSupportAktiv($pdo);
    $securityCfg   = FM\SecurityConfig::loadEffective($pdo, $cfg);

    $siteId   = isset($_GET['site']) ? (string)$_GET['site'] : '';
    $schemaId = isset($_GET['id']) ? (string)$_GET['id'] : '';
    $now      = time();

    // Rolle, Standortzustand und Zugehoerigkeit des Schemas zum
    // Standort entscheidet ausschliesslich SchemaApi.
    $gelesen = FM\Ui\SchemaApi::entscheiden(
        $pdo, $session, $user, $siteId, 'lesen', array('id' => $schemaId), $now, $cfg
    );
    if (!$gelesen['ok']) {
        http_response_code(404);
        schema_fehlerseite_rendern($user, 'ms.ist_unbekannt', $kontoFlash, $remoteSupport, $securityCfg);
        exit;
    }
    $schema = $gelesen['data']['schema'];

    // Die Werte des ersten Aufrufs. Scheitern sie (etwa weil eine Quelle
    // gerade nicht lesbar ist), bleibt das Geruest trotzdem stehen -
    // schema.js holt beim naechsten Takt nach.
    $werte = FM\Ui\SchemaApi::entscheiden(
        $pdo, $session, $user, $siteId, 'daten', array('id' => $schemaId), $now, $cfg
    );

    $store  = new FM\Store($pdo);
    $site   = $store->siteById($siteId);
    $msName = '';
    if ($schema['msno'] !== null) {
        foreach ($store->miniservers($siteId) as $m) {
            if ((int)$m['msno'] === (int)$schema['msno']) {
                $msName = (string)$m['name'];
                break;
            }
        }
    }
    $kontext = array(
        'site_id'   => $siteId,
        'site_name' => empty($site) ? '' : (string)$site['name'],
        'msno'      => $schema['msno'],
        'ms_name'   => $msName,
        'spannen'   => FM\Spanne::fuerOberflaeche($pdo, $cfg, $siteId),
    );

    // Dieselbe Mindestrolle wie SchemaApi::MIN['elemente_speichern'] - der
    // Bearbeitungsmodus zeigt nur, was die API danach auch zulaesst.
    $darfAendern = FM\Rollen::darfAmStandort($user, $siteId, 'administrator', $pdo);
    // msno 0: eine Freigabe gehoert dem Schema, nicht einem Geraet.
    $freigabeAktiv = FM\ChartFreigabe::finden($pdo, $siteId, 0, 'schema', (string)$schema['id']) !== null;

    schema_seite_rendern(
        $kontext, $schema, $gelesen['data']['elemente'],
        $werte['ok'] ? $werte['data']['elemente'] : array(),
        $user, $darfAendern,
        FM\Ui\Layout::csrfToken(FM\Ui\Layout::sid()),
        $kontoFlash, $remoteSupport, $securityCfg, $freigabeAktiv
    );
    exit;
}
