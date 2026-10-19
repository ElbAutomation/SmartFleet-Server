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

final class ChartsView
{
    const TEXTE = array(
        'hilfe', 'keine_karten', 'zahnrad_titel', 'zahnrad_typ', 'zahnrad_typ_linie', 'zahnrad_typ_balken',
        'zahnrad_wert_modus', 'zahnrad_avg', 'zahnrad_max', 'zahnrad_speichern',
        'reihenfolge_knopf', 'reihenfolge_titel', 'reihenfolge_speichern', 'reihenfolge_griff', 'reihenfolge_position',
        'mehr_laden', 'anzeige', 'vollansicht', 'fehler_lizenz', 'fehler_sitzung', 'fehler_csrf', 'fehler_methode',
        'fehler_antwort', 'fehler_ungueltig', 'fehler_berechtigung', 'fehler_unbekannt', 'gespeichert',
        'lizenz_begrenzt', 'lizenz_voll', 'lizenz_unbegrenzt',
    );

    public static function rendern(string $siteId, ?int $msno, string $csrf, bool $darfAendern): string
    {
        $alleMs = $msno === null;
        $texte = array();
        foreach (self::TEXTE as $k) {
            $texte[$k] = \FM\Lang::t('chartview.' . $k);
        }
        $json = json_encode($texte, JSON_UNESCAPED_UNICODE);
        $t = function (string $k): string { return Layout::esc(\FM\Lang::t($k)); };

        $html  = '<div id="fm-charts-view" class="fm-charts-view"'
            . ' data-site="' . Layout::esc($siteId) . '"'
            . ' data-msno="' . ($alleMs ? '' : (int)$msno) . '"'
            . ($alleMs ? ' data-msno-alle="1"' : '')
            . ' data-csrf="' . Layout::esc($csrf) . '"'
            . ' data-edit="' . ($darfAendern ? '1' : '0') . '"'
            . ' data-freigabe-text="' . Layout::esc(\FM\Lang::t('freigabe.aktiv_markierung')) . '"'
            . ' data-texte="' . Layout::esc($json === false ? '{}' : $json) . '">' . "\n";

        $html .= '<div class="fm-charts-meldung" data-cv="meldung"></div>' . "\n";
        $html .= '<div class="fm-charts-werkzeug">' . "\n";
        $html .= '<div class="fm-charts-werkzeug-links"><div>' . "\n";
        $html .= '<p class="fm-charts-hinweis">' . $t('chartview.hilfe') . '</p>' . "\n";

        $html .= '<p class="fm-form-help" data-cv="lizenz" hidden></p>' . "\n";
        $html .= '</div></div>' . "\n";
        if ($darfAendern) {

            $html .= '<div class="fm-charts-werkzeug-rechts">' . "\n";
            $html .= '<button type="button" class="fm-charts-alle-freigaben-loeschen" '
                . 'data-cv-alle-freigaben-loeschen hidden '
                . 'aria-label="' . Layout::esc(\FM\Lang::t('freigabe.alle_loeschen')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('freigabe.alle_loeschen')) . '">' . Layout::iconTeilen() . '</button>' . "\n";
            $html .= '<button type="button" class="fm-btn fm-btn-sekundaer" data-ch-reihenfolge>'
                . $t('chartview.reihenfolge_knopf') . '</button>' . "\n";
            $html .= '</div>' . "\n";
        }
        $html .= '</div>' . "\n";

        $html .= '<p class="fm-charts-hinweis" data-cv="keine-karten" hidden>' . $t('chartview.keine_karten') . '</p>' . "\n";
        $html .= '<div class="fm-charts-grid" data-cv="grid"></div>' . "\n";
        $html .= '<div class="fm-charts-view-mehr" data-cv="mehr" hidden>'
            . '<p class="fm-charts-hinweis" data-cv="anzeige"></p>'
            . '<button type="button" class="fm-btn fm-btn-sekundaer" data-cv="mehr-laden">' . $t('chartview.mehr_laden') . '</button>'
            . '</div>' . "\n";

        $inhalt = '<form class="fm-form-row" data-cv="konfig-form">'
            . Popup::zeile(\FM\Lang::t('chartview.zahnrad_typ'), Popup::segment('fm-cv-typ', array(
                'linie' => array(\FM\Lang::t('chartview.zahnrad_typ_linie'), Popup::icon('kurve')),
                'balken' => array(\FM\Lang::t('chartview.zahnrad_typ_balken'), Popup::icon('balken')),
            ), 'linie', ' data-cv="konfig-typ"'), array('tag' => 'div'))
            . Popup::zeile(\FM\Lang::t('chartview.zahnrad_wert_modus'), Popup::segment('fm-cv-modus', array(
                'avg' => array(\FM\Lang::t('chartview.zahnrad_avg'), ''),
                'max' => array(\FM\Lang::t('chartview.zahnrad_max'), ''),
            ), 'avg', ' data-cv="konfig-wert-modus"'), array('tag' => 'div'))
            . Popup::zeile(\FM\Lang::t('chartview.einheit_anzeigen'), '<label class="fm-switch"><input type="checkbox" id="fm-cv-einheit-an" data-cv="konfig-einheit-an" checked>'
                . '<span class="fm-switch-track"></span></label>', array('tag' => 'div'))
            . Popup::zeile(\FM\Lang::t('chartview.einheit_label'), '<input type="text" maxlength="32" data-cv="konfig-einheit">',
                array('attr' => ' data-pop-sperre="fm-cv-einheit-an="'))
            . Popup::hinweis(Layout::esc(\FM\Lang::t('chartview.einheit_gemeldet')) . ' <span data-cv="konfig-einheit-auto"></span>', ' data-cv="konfig-einheit-auto-zeile" hidden')
            . '</form>' . "\n";
        $html .= Popup::karte('fm-charts-konfig-modal', \FM\Lang::t('chartview.zahnrad_titel'), $inhalt,
            Popup::fuss('<button type="button" class="fm-btn" data-cv="konfig-speichern">' . $t('chartview.zahnrad_speichern') . '</button>'),
            array('meldung' => Popup::meldung(' data-cv="konfig-fehler"')));

        $inhalt = '<div class="fm-charts-reihenfolge-suche"><input type="search" data-cv="reihenfolge-suche" placeholder="'
            . $t('chartview.reihenfolge_suche') . '" aria-label="' . $t('chartview.reihenfolge_suche') . '"></div>' . "\n"
            . '<ul class="fm-charts-reihenfolge-liste" data-cv="reihenfolge-liste"></ul>'
            . '<div class="fm-charts-reihenfolge-ansage" data-cv="reihenfolge-ansage" aria-live="polite"></div>' . "\n";
        $html .= Popup::karte('fm-charts-reihenfolge-modal', \FM\Lang::t('chartview.reihenfolge_titel'), $inhalt,
            Popup::fuss('<button type="button" class="fm-btn" data-cv="reihenfolge-speichern">' . $t('chartview.reihenfolge_speichern') . '</button>'),
            array('meldung' => Popup::meldung(' data-cv="reihenfolge-fehler"')));

        $html .= Popup::loeschabfrage('fm-charts-alle-freigaben-modal', array(
            'titel' => \FM\Lang::t('freigabe.alle_loeschen_titel'),
            'frage' => \FM\Lang::t($alleMs ? 'loeschen.frage_alle_freigaben_standort' : 'loeschen.frage_alle_freigaben_miniserver'),
            'folgen' => array('links' => \FM\Lang::t('loeschen.folge_links')),
            'knopf' => \FM\Lang::t('freigabe.endgueltig_loeschen_knopf'),
            'knopfAttr' => ' data-cv-alle-freigaben-ja',
        ));

        $html .= '<template id="fm-charts-icon-zahnrad">' . Layout::iconZahnrad() . '</template>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '<script src="assets/charts-view.js?v=' . Layout::assetVersion('charts-view.js') . '"></script>' . "\n";
        return $html;
    }
}
