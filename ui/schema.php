<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen',
               'Lizenz', 'ChartFreigabe', 'Schema', 'SchemaBild', 'Metrics', 'Lang') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Firmware.php';
require_once __DIR__ . '/../lib/Ui/SchemaApi.php';
require_once __DIR__ . '/../lib/SchemaIconKatalog.php';
require_once __DIR__ . '/../lib/Ui/FreigabeModal.php';

function schema_texte(): array
{
    $keys = array(
        'quelle_fehlt', 'quelle_waehlen', 'takt_fehler', 'layout_schmal', 'element_entfernen',
        'element_neu', 'takt', 'ungespeichert', 'leer',
        'art_wert', 'art_system', 'art_text', 'art_weblink', 'art_schemalink',
        'art_dashlink', 'art_form', 'art_gruppe_werte', 'art_gruppe_beschriftung', 'art_gruppe_links',
        'stufe_fein', 'stufe_grob',
        'zoom_alles', 'zoom_stunden_6', 'zoom_stunden_24', 'zoom_tage_2', 'zoom_tage_7', 'zoom_tage_30',

        'zuordnung_keine', 'zuordnung_eigene', 'element_einstellen',
        'zu_aus', 'zu_ein', 'zu_zu', 'zu_auf', 'zu_geschlossen', 'zu_offen',
        'zu_inaktiv', 'zu_aktiv', 'zu_nein', 'zu_ja', 'zu_normal', 'zu_stoerung',
        'zu_gesperrt', 'zu_frei',
        'bild_warnung', 'bild_ohne', 'bild_kein', 'schrift',
        'bild_modus_original', 'bild_modus_passend', 'bild_modus_verzerrt',
        'fehler_grenze', 'fehler_name', 'fehler_element', 'fehler_zuviele', 'fehler_lizenz',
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

    $out['keine_daten'] = FM\Lang::t('ms.chart_keine_daten');

    $out['meldung_schliessen'] = FM\Lang::t('chart.meldung_schliessen');
    return $out;
}

function schema_zahl(float $v, int $stellen): string
{
    return number_format($v, $stellen, '.', '');
}

function schema_bild_url(array $schema, string $assetPraefix, string $token): string
{
    $url = $assetPraefix . 'schema-bild.php?id=' . rawurlencode((string)$schema['id'])
        . '&v=' . (int)$schema['updated_at'];
    if ($token !== '') {
        $url .= '&t=' . rawurlencode($token);
    }
    return $url;
}

function schema_werkzeug(array $schema, bool $darfAendern, bool $freigabeAktiv): string
{
    if (!$darfAendern) {
        return '';
    }
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    $t   = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t($k)); };

    $html  = '<button type="button" class="fm-verlauf-icon-knopf" data-sb="hinzufuegen" disabled '
        . 'aria-label="' . $t('schema.element_hinzufuegen') . '" '
        . 'title="' . $t('schema.element_hinzufuegen') . '">'
        . FM\Ui\Layout::iconPlus() . '</button>' . "\n";

    $html .= '<button type="button" class="fm-verlauf-icon-knopf" data-sb="bild" disabled '
        . 'aria-label="' . $t('schema.bild') . '" title="' . $t('schema.bild') . '">'
        . FM\Ui\Layout::iconBild() . '</button>' . "\n";
    $html .= '<button type="button" class="fm-verlauf-icon-knopf" data-sb="bearbeiten-umschalten" '
        . 'aria-pressed="false" '
        . 'aria-label="' . $t('schema.bearbeiten') . '" title="' . $t('schema.bearbeiten') . '">'
        . FM\Ui\Layout::iconStift() . '</button>' . "\n";

    $html .= '<button type="button" class="fm-verlauf-icon-knopf'
        . ($freigabeAktiv ? ' fm-verlauf-icon-knopf-freigabe-aktiv' : '') . '" '
        . 'data-freigabe-oeffnen data-art="schema" data-ziel-a="' . $esc((string)$schema['id']) . '" '
        . 'aria-label="' . $t('freigabe.knopf_titel') . '" title="' . $t('freigabe.knopf_titel') . '">'
        . FM\Ui\Layout::iconTeilen() . '</button>' . "\n";
    return $html;
}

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

function schema_icon_svg(array $sym): string
{
    $id = 'fm-si-' . $sym['icon'] . ($sym['fill'] ? '-f' : '');
    return '<svg class="fm-schema-el-icon" aria-hidden="true" focusable="false"'
        . ($sym['farbe'] !== null && $sym['farbe'] !== '' ? ' style="color:' . FM\Ui\Layout::esc($sym['farbe']) . '"' : '')
        . '><use href="#' . FM\Ui\Layout::esc($id) . '"></use></svg>';
}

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

        . ' data-einheit="' . $esc($e['einheit'] === null ? '' : $e['einheit']) . '"'
        . ' data-einheit-gesetzt="' . ($e['einheit'] === null ? '0' : '1') . '"'

        . ' data-zu0="' . $esc($e['zu_0'] === null ? '' : (string)FM\Schema::zuordnungText($e['zu_0'])) . '"'
        . ' data-zu1="' . $esc($e['zu_1'] === null ? '' : (string)FM\Schema::zuordnungText($e['zu_1'])) . '"'
        . ' data-stufe="' . $esc($e['stufe']) . '"'
        . ' data-zoom="' . $esc($e['zoom'] === null ? '' : $e['zoom']) . '"'
        . ' data-icon="' . $esc(isset($e['icon']) && $e['icon'] !== null ? $e['icon'] : '') . '"'
        . ' data-icon-pos="' . $esc(isset($e['icon_pos']) ? $e['icon_pos'] : 'vorn') . '"'
        . ' data-icon-fill="' . (!empty($e['icon_fill']) ? '1' : '0') . '"'
        . ' data-icon-farbe="' . $esc(isset($e['icon_farbe']) && $e['icon_farbe'] !== null ? $e['icon_farbe'] : '') . '"'

        . ' data-icon-zustand="' . $esc(isset($e['icon_zustand']) && $e['icon_zustand'] !== null
            ? (string)json_encode($e['icon_zustand'], JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT) : '') . '"'
        . ' style="' . $esc($stil) . '">' . "\n";

    echo schema_inhalt_html($e, $inhaltText, $zustand) . "\n";
    echo '</div>' . "\n";
}

function schema_flaeche_rendern(
    string $siteId, array $schema, array $elemente, array $daten, bool $darfAendern,
    string $csrf, bool $freigabeAktiv, string $assetPraefix = '', bool $share = false,
    string $token = ''
): void {
    $esc = function (string $s): string { return FM\Ui\Layout::esc($s); };
    $t   = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t($k)); };

    $texteJson = json_encode(schema_texte(), JSON_UNESCAPED_UNICODE);

    $bw = ($schema['bild_w'] === null || (int)$schema['bild_w'] <= 0)
        ? FM\Schema::BEZUG_BREITE : (int)$schema['bild_w'];
    $bh = ($schema['bild_h'] === null || (int)$schema['bild_h'] <= 0)
        ? (int)round(FM\Schema::BEZUG_BREITE * 9 / 16) : (int)$schema['bild_h'];

    echo '<div class="fm-card fm-schema" id="fm-schema"'
        . ' data-site="' . $esc($siteId) . '"'
        . ' data-id="' . $esc((string)$schema['id']) . '"'

        . ' data-msno="' . ($schema['msno'] === null ? '' : (int)$schema['msno']) . '"'
        . ' data-csrf="' . $esc($csrf) . '"'
        . ' data-bezug-breite="' . $bw . '"'
        . ' data-bezug-hoehe="' . $bh . '"'
        . ' data-max-elemente="' . FM\Schema::MAX_ELEMENTE . '"'

        . ' data-bild-max="' . FM\SchemaBild::MAX_BYTES . '"'

        . ' data-bild-modus="' . $esc(FM\Schema::bildModusGueltig(
            isset($schema['bild_modus']) ? (string)$schema['bild_modus'] : ''
        )) . '"'
        . ' data-texte="' . $esc($texteJson === false ? '{}' : $texteJson) . '"'
        . ($share ? ' data-share="1"' : '')
        . ' data-edit="' . ($darfAendern ? '1' : '0') . '">' . "\n";

    echo '<div class="fm-schema-meldung" data-sb="meldung" hidden></div>' . "\n";
    echo '<p class="fm-schema-hinweis" data-sb="schmal" hidden>' . $t('schema.layout_schmal') . '</p>' . "\n";

    if (count($elemente) === 0) {
        echo '<p class="fm-schema-hinweis" data-sb="leer">' . $t('schema.leer') . '</p>' . "\n";
    }

    $hatBild = $schema['bild_datei'] !== null && $schema['bild_datei'] !== '';
    $modus   = FM\Schema::bildModusGueltig(
        isset($schema['bild_modus']) ? (string)$schema['bild_modus'] : ''
    );

    echo schema_icon_vorrat($elemente);
    echo '<div class="fm-schema-flaeche fm-schema-modus-' . $esc($modus)
        . ($hatBild ? '' : ' fm-schema-flaeche-leer') . '"'
        . ' data-sb="flaeche" style="aspect-ratio:' . $bw . ' / ' . $bh . '">' . "\n";
    if ($hatBild) {
        echo '<img class="fm-schema-bild" alt="" draggable="false" src="'
            . $esc(schema_bild_url($schema, $assetPraefix, $token)) . '">' . "\n";
    }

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

        $vor = '';
        if ($e['art'] === 'text') {
            $vor = (string)$e['ziel'];
        } elseif ($e['art'] === 'weblink' || $e['art'] === 'schemalink' || $e['art'] === 'dashlink') {
            $vor = ($e['beschriftung'] !== null && $e['beschriftung'] !== '')
                ? (string)$e['beschriftung'] : (string)$e['ziel'];
        }

        $d = isset($textVon[(string)$e['id']]) ? $textVon[(string)$e['id']] : null;
        $zustand = ($d !== null && isset($d['zustand']) && is_int($d['zustand'])) ? $d['zustand'] : null;
        schema_element_rendern($e, $vor, $zustand);
    }
    echo '</div>' . "\n";

    echo '<script type="application/json" id="fm-schema-daten">'
        . json_encode($daten, JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    schema_verlauf_popup($t);

    if ($darfAendern) {
        schema_editor_vorlagen($t);
        echo FM\Ui\FreigabeModal::html($csrf);
        schema_popups($t);
    }

    echo '</div>' . "\n";

    echo '<p class="fm-schema-takt" data-sb="takt"></p>' . "\n";

    echo '<script src="' . $assetPraefix . 'assets/echarts-5.6.0.min.js?v='
        . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n";
    echo '<script src="' . $assetPraefix . 'assets/fm-charts.js?v='
        . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";
    echo '<script src="' . $assetPraefix . 'assets/schema-geometrie.js?v='
        . FM\Ui\Layout::assetVersion('schema-geometrie.js') . '"></script>' . "\n";
    if ($share) {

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

function schema_verlauf_popup(callable $t): void
{

    $zahl = function (string $key, string $label): string {
        return '<div class="fm-kennzahl"><span>' . $label . '</span><b data-sb="kennzahl-' . $key . '">-</b></div>';
    };
    $inhalt = '<div class="fm-kennzahlen">' . $zahl('aktuell', $t('schema.kennzahl_aktuell')) . $zahl('min', $t('schema.kennzahl_min'))
        . $zahl('max', $t('schema.kennzahl_max')) . $zahl('mittel', $t('schema.kennzahl_mittel')) . '</div>' . "\n"
        . '<div class="fm-verlauf-leiste">'
        . FM\Ui\Popup::segment('fm-sb-verlauf-ansicht', array(
            'fein' => array(FM\Lang::t('schema.stufe_fein'), ''),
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

function schema_editor_vorlagen(callable $t): void
{
    echo '<template id="fm-schema-icon-weg">' . FM\Ui\Layout::iconTrash() . '</template>' . "\n";

    echo '<template id="fm-schema-icon-zahnrad">' . FM\Ui\Layout::iconZahnrad() . '</template>' . "\n";

    echo '<template id="fm-schema-auswahl-vorlage">'
        . '<div class="fm-schema-auswahl" data-sb="auswahl">'
        . '<span class="fm-schema-dreher" data-sb="dreher"></span>'
        . '<span class="fm-schema-griff" data-griff="ol"></span>'
        . '<span class="fm-schema-griff" data-griff="or"></span>'
        . '<span class="fm-schema-griff" data-griff="ul"></span>'
        . '<span class="fm-schema-griff" data-griff="ur"></span>'
        . '</div></template>' . "\n";
}

function schema_popups(callable $t): void
{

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

    $pf = ' ' . FM\Ui\Popup::pflicht();
    ob_start();

    echo '<div class="fm-schema-el-vorschau">' . "\n";
    echo '<div class="fm-schema-el" data-sb="el-vorschau">'
        . '<span class="fm-schema-el-inhalt" data-sb="el-vorschau-text"></span></div>' . "\n";

    echo '<p class="fm-schema-vorschau-zustand" data-sb="el-vorschau-zustand"></p>' . "\n";
    echo '</div>' . "\n";

    echo FM\Ui\Popup::reiter('se', array(
        'inhalt' => array(FM\Lang::t('schema.reiter_inhalt'), FM\Ui\Popup::icon('status')),
        'darstellung' => array(FM\Lang::t('schema.element_stil'), FM\Ui\Popup::icon('palette')),
        'symbol' => array(FM\Lang::t('schema.reiter_symbol'), FM\Ui\Popup::icon('formen')),
    ));
    echo '<form data-sb="el-form" class="fm-form-row">' . "\n";
    echo '<div class="fm-pop-reiter-inhalt" data-pop-reiter-inhalt="se:inhalt" role="tabpanel">' . "\n";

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

    echo $feldZeile($t('schema.beschriftung'),
                    '<input type="text" data-sb="e-beschriftung" maxlength="120">',
                    ' data-sb="e-zeile-beschriftung"');

    echo $feldZeile($t('schema.einheit'), '<span class="fm-pop-kombi"><input type="text" data-sb="e-einheit" maxlength="24">'
                    . $schalter('e-einheit-keine') . '<span class="fm-switch-label">' . $t('schema.einheit_keine_kurz') . '</span></span>',
                    ' data-sb="e-zeile-einheit"');
    echo $feldZeile($t('schema.stufe'), '<select data-sb="e-stufe"></select>',
                    ' data-sb="e-zeile-stufe"');
    echo $feldZeile($t('schema.zoom'), '<select data-sb="e-zoom"></select>',
                    ' data-sb="e-zeile-zoom"');
    echo '</div>' . "\n";

    echo '<div class="fm-form-row" data-sb="e-zeile-zuordnung">' . "\n";
    echo $feldZeile($t('schema.zuordnung'), '<select data-sb="e-zu-vorschlag"></select>');

    echo $feldZeile($t('schema.zu_01'), '<span class="fm-pop-kombi">'
                    . '<input type="text" data-sb="e-zu0" maxlength="40" disabled aria-label="' . $t('schema.zu_0') . '" placeholder="0">'
                    . '<input type="text" data-sb="e-zu1" maxlength="40" disabled aria-label="' . $t('schema.zu_1') . '" placeholder="1"></span>');
    echo '</div>' . "\n";

    $schieberFeld = function (string $sb, int $min, int $max, string $einheit = ''): string {
        return '<span class="fm-schieber-feld">'
            . '<span class="fm-schieber-eingabe">'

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

    echo $feldZeile($t('schema.bg_farbe'),
        '<span class="fm-stil-zeile">'
        . '<input type="color" data-sb="e-bg-farbe" title="' . $t('schema.bg_farbe') . '"'
        . ' aria-label="' . $t('schema.bg_farbe') . '">'
        . $schieberFeld('e-bg-alpha', 0, 100, '%')
        . '</span>');

    echo $feldZeile($t('schema.rahmen'),
        '<span class="fm-stil-zeile">'
        . $schalter('e-rahmen')

        . '<input type="color" data-sb="e-rahmen-farbe" disabled'
        . ' title="' . $t('schema.rahmen_farbe') . '"'
        . ' aria-label="' . $t('schema.rahmen_farbe') . '">'
        . '</span>');

    echo $feldZeile($t('schema.drehung'), $schieberFeld('e-rot', 0, 360, '°'));
    echo $feldZeile($t('schema.z_level'),
                    $schieberFeld('e-z', FM\Schema::Z_MIN, FM\Schema::Z_MAX));
    echo '</div>' . "\n";
    echo '</div>' . "\n";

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

    $fuss = '<div class="fm-modal-speichern-zeile fm-schema-knopfzeile">'
        . '<button type="button" class="fm-btn" data-sb="bild-hochladen">' . $t('schema.bild_uebernehmen') . '</button>'
        . '<button type="button" class="fm-btn fm-btn-danger" data-sb="bild-weg">' . FM\Ui\Layout::iconTrash() . $t('schema.bild_entfernen') . '</button>'
        . '</div>' . "\n";
    echo FM\Ui\Popup::karte('fm-schema-bild-modal', FM\Lang::t('schema.bild_titel'), $inhalt, $fuss,
        array('meldung' => '<div class="fm-banner fm-banner-danger" data-sb="bild-fehler" hidden><span></span></div>'));
}

function schema_seite_rendern(
    array $kontext, array $schema, array $elemente, array $daten, array $user, bool $darfAendern,
    string $csrf, ?array $kontoFlash, bool $remoteSupportAktiv, ?array $securityCfg, bool $freigabeAktiv
): void {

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
        (string)$kontext['site_id'], $schema, $elemente, $daten, $darfAendern, $csrf, $freigabeAktiv
    );

    echo FM\Ui\Layout::foot();
}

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

    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $kontoFlash    = FM\Ui\Layout::kontoFlashLesen($pdo);
    $remoteSupport = FM\Auth::remoteSupportAktiv($pdo);
    $securityCfg   = FM\SecurityConfig::loadEffective($pdo, $cfg);

    $siteId   = isset($_GET['site']) ? (string)$_GET['site'] : '';
    $schemaId = isset($_GET['id']) ? (string)$_GET['id'] : '';
    $now      = time();

    $gelesen = FM\Ui\SchemaApi::entscheiden(
        $pdo, $session, $user, $siteId, 'lesen', array('id' => $schemaId), $now, null, null, null, $cfg
    );
    if (!$gelesen['ok']) {
        $lizenz = ($gelesen['code'] === 'lizenz');
        http_response_code($lizenz ? 403 : 404);
        schema_fehlerseite_rendern(
            $user, $lizenz ? 'schema.fehler_lizenz' : 'ms.ist_unbekannt',
            $kontoFlash, $remoteSupport, $securityCfg
        );
        exit;
    }
    $schema = $gelesen['data']['schema'];

    $werte = FM\Ui\SchemaApi::entscheiden(
        $pdo, $session, $user, $siteId, 'daten', array('id' => $schemaId), $now, null, null, null, $cfg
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
    );

    $darfAendern = FM\Rollen::darfAmStandort($user, $siteId, 'administrator', $pdo);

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
