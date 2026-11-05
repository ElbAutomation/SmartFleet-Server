<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Popup.php';
require_once __DIR__ . '/../Lang.php';

require_once __DIR__ . '/FreigabeModal.php';

final class SchemaListe
{

    const TEXTE = array(
        'oeffnen', 'ansehen', 'umbenennen', 'loeschen', 'bild_ja', 'bild_nein',
        'fehler_grenze', 'fehler_name', 'fehler_lizenz', 'fehler_sitzung', 'fehler_csrf',
        'fehler_antwort', 'fehler_berechtigung', 'fehler_unbekannt',
        'lizenz_begrenzt', 'lizenz_voll', 'lizenz_unbegrenzt',
    );

    public static function rendern(string $siteId, ?int $msno, string $csrf, bool $darfAendern, bool $freigabeModal = true): string
    {
        $texte = array();
        foreach (self::TEXTE as $k) {
            $texte[$k] = \FM\Lang::t('schema.' . $k);
        }

        $texte['teilen'] = \FM\Lang::t('freigabe.knopf_titel');
        $json = json_encode($texte, JSON_UNESCAPED_UNICODE);
        $t = function (string $k): string { return Layout::esc(\FM\Lang::t($k)); };

        $html  = '<div id="fm-schemata" class="fm-schemata"'
            . ' data-site="' . Layout::esc($siteId) . '"'
            . ' data-msno="' . ($msno === null ? '' : (int)$msno) . '"'
            . ' data-csrf="' . Layout::esc($csrf) . '"'
            . ' data-edit="' . ($darfAendern ? '1' : '0') . '"'
            . ' data-texte="' . Layout::esc($json === false ? '{}' : $json) . '">' . "\n";

        $html .= '<div class="fm-charts-meldung fm-schemata-meldung" data-sl="meldung" hidden></div>' . "\n";

        $html .= '<div class="fm-charts-werkzeug">' . "\n";
        $html .= '<div class="fm-charts-werkzeug-links"><div>' . "\n";
        $html .= '<p class="fm-charts-hinweis">' . $t('schema.hilfe') . '</p>' . "\n";

        $html .= '<p class="fm-form-help" data-sl="lizenz" hidden></p>' . "\n";
        $html .= '</div></div>' . "\n";
        if ($darfAendern) {
            $html .= '<div class="fm-charts-werkzeug-rechts">' . "\n";

            $html .= Layout::alleFreigabenKnopf(' data-sl="alle-freigaben"');
            $html .= '<button type="button" class="fm-btn" data-sl="neu">' . $t('schema.neu') . '</button>' . "\n";
            $html .= '</div>' . "\n";
        }
        $html .= '</div>' . "\n";

        $html .= '<p class="fm-charts-hinweis" data-sl="keine" hidden>' . $t('schema.keine') . '</p>' . "\n";

        $html .= '<div class="fm-tabelle-wrap"><table class="fm-table" id="schemata-tabelle"><thead><tr>';
        $html .= '<th data-sort-dir="asc">' . $t('schema.spalte_name') . '</th>';
        $html .= '<th>' . $t('schema.spalte_elemente') . '</th>';
        $html .= '<th>' . $t('schema.spalte_bild') . '</th>';
        $html .= '<th>' . $t('schema.spalte_geaendert') . '</th>';

        $html .= '<th data-nosort></th>';
        $html .= '</tr></thead><tbody data-sl="tbody"></tbody></table></div>' . "\n";

        if ($darfAendern) {
            $html .= self::popups($t);
            $html .= Popup::alleFreigabenAbfrage('fm-schema-alle-freigaben-modal', ' data-sl="alle-freigaben-ja"',
                $msno === null ? 'loeschen.frage_alle_freigaben_schema_standort' : 'loeschen.frage_alle_freigaben_schema_geraet');
        }

        $html .= '</div>' . "\n";

        if ($darfAendern && $freigabeModal) {
            $html .= FreigabeModal::html($csrf);
            $html .= '<script src="assets/freigabe.js?v=' . Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
        }

        $html .= '<script src="assets/fm-liste.js?v=' . Layout::assetVersion('fm-liste.js') . '"></script>' . "\n";
        $html .= '<script src="assets/schema-liste.js?v=' . Layout::assetVersion('schema-liste.js') . '"></script>' . "\n";
        return $html;
    }

    private static function popups(callable $t): string
    {
        $html  = Popup::formularKlein('fm-schema-neu-modal', \FM\Lang::t('schema.neu_titel'),
            array(array(\FM\Lang::t('schema.name'), '<input type="text" data-sl="neu-name" maxlength="120" data-pop-pflicht>', true)),
            \FM\Lang::t('schema.anlegen'), ' data-sl="neu-speichern"',
            array('formAttr' => ' data-sl="neu-form"', 'meldung' => Popup::meldung(' data-sl="neu-fehler"')));
        $html .= Popup::formularKlein('fm-schema-umbenennen-modal', \FM\Lang::t('schema.umbenennen_titel'),
            array(array(\FM\Lang::t('schema.name'), '<input type="text" data-sl="um-name" maxlength="120" data-pop-pflicht>', true)),
            \FM\Lang::t('schema.speichern'), ' data-sl="um-speichern"',
            array('formAttr' => ' data-sl="um-form"', 'meldung' => Popup::meldung(' data-sl="um-fehler"'),
                'geaendert' => true));

        $html .= Popup::loeschabfrage('fm-schema-loeschen-modal', array(
            'titel' => \FM\Lang::t('schema.loeschen_titel'),
            'frage' => \FM\Lang::t('loeschen.frage_schema'),
            'folgen' => array('elemente' => \FM\Lang::t('loeschen.folge_elemente'), 'bild' => \FM\Lang::t('loeschen.folge_bild')),
            'knopf' => \FM\Lang::t('schema.endgueltig_loeschen'),
            'knopfAttr' => ' data-sl="del-ja"',
            'meldung' => Popup::meldung(' data-sl="del-fehler"'),
        ));

        $html .= '<template id="fm-schemata-icon-eye">' . Layout::iconEye() . '</template>' . "\n";
        $html .= '<template id="fm-schemata-icon-edit">' . Layout::iconEdit() . '</template>' . "\n";
        $html .= '<template id="fm-schemata-icon-trash">' . Layout::iconTrash() . '</template>' . "\n";
        $html .= '<template id="fm-schemata-icon-teilen">' . Layout::iconTeilen() . '</template>' . "\n";
        return $html;
    }
}
