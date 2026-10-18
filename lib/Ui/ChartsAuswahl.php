<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Popup.php';
require_once __DIR__ . '/Meldungen.php';
require_once __DIR__ . '/../Lang.php';

final class ChartsAuswahl
{
    const TEXTE = array(
        'hilfe', 'hilfe_ohne_datum', 'suche', 'filter_raum', 'filter_kat', 'filter_typ', 'filter_visu',
        'filter_status', 'visu_ja', 'visu_nein', 'aktiv_ja', 'aktiv_nein', 'alle', 'spalte_raum',
        'spalte_aktiv', 'spalte_bezeichnung', 'spalte_beschreibung', 'spalte_kategorie', 'spalte_typ',
        'spalte_ausgang', 'spalte_wert', 'zaehler', 'zaehler_unbegrenzt', 'zaehler_voll', 'speichern', 'abwaehlen', 'abwaehlen_hinweis',
        'aktualisieren', 'aktualisieren_titel', 'aktualisieren_ok', 'gespeichert',
        'nicht_mehr_da', 'gesperrt', 'kein_projekt', 'bauen_laeuft', 'projekt_parse', 'zuordnung', 'leer',
        'mehr_laden', 'anzeige', 'filter_enger', 'anfordern', 'anfordern_hinweis', 'wert_wartet',
        'wert_angefordert_hinweis', 'wert_nicht_lesbar',
        'werte_aktualisieren', 'werte_aktualisieren_hinweis', 'werte_aktualisieren_ok', 'werte_aktualisieren_grenze',
        'fehler_chart_grenze', 'fehler_chart_anforderungen_grenze', 'fehler_unbekannt', 'fehler_berechtigung',

        'fehler_lizenz', 'fehler_sitzung', 'fehler_csrf', 'fehler_methode', 'fehler_antwort',
        'fehler_ungueltig', 'fehler_gesperrt', 'grenzen_titel', 'grenze_max', 'grenze_detail', 'grenze_stunden',
        'grenze_vorgabe', 'grenze_speichern', 'grenzen_gespeichert', 'grenze_voll_hinweis', 'meldung_schliessen',
        'baustein_aufklappen', 'spalte_msno', 'filter_msno', 'msno_kurz',
    );

    const SPALTEN = array(
        array('aktiv', 'chart.spalte_aktiv', 'fm-col-aktiv', true),
        array('bezeichnung', 'chart.spalte_bezeichnung', 'fm-col-bezeichnung', true),
        array('beschreibung', 'chart.spalte_beschreibung', 'fm-col-beschreibung', true),
        array('raum', 'chart.spalte_raum', 'fm-col-raum', true),
        array('kategorie', 'chart.spalte_kategorie', 'fm-col-kategorie', true),
        array('typ', 'chart.spalte_typ', 'fm-col-typ', true),
        array('ausgang', 'chart.spalte_ausgang', '', false),
        array('wert', 'chart.spalte_wert', '', false),
    );

    public static function rendern(string $siteId, ?int $msno, string $csrf, bool $darfAendern, bool $istInhaber = false): string
    {
        $alleMs = $msno === null;
        $texte = array();
        foreach (self::TEXTE as $k) {
            $texte[$k] = \FM\Lang::t('chart.' . $k);
        }
        $json = json_encode($texte, JSON_UNESCAPED_UNICODE);
        $t = function (string $k): string { return Layout::esc(\FM\Lang::t($k)); };
        $reset = function (string $ziel, string $key) use ($t): string {
            return '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-ch-reset="' . $ziel . '" '
                . 'aria-label="' . $t($key) . '" title="' . $t($key) . '">' . Layout::iconZuruecksetzen() . '</button>' . "\n";
        };
        $html  = '<div id="fm-charts-auswahl" class="fm-charts-auswahl"'
            . ' data-site="' . Layout::esc($siteId) . '"'
            . ' data-msno="' . ($alleMs ? '' : (int)$msno) . '"'
            . ($alleMs ? ' data-msno-alle="1"' : '')
            . ' data-csrf="' . Layout::esc($csrf) . '"'
            . ' data-edit="' . ($darfAendern ? '1' : '0') . '"'
            . ' data-inhaber="' . ($istInhaber ? '1' : '0') . '"'

            . ' data-icon-anfordern="' . Layout::esc(Layout::iconZuruecksetzen()) . '"'
            . ' data-icon-warten="' . Layout::esc(Layout::iconSanduhr()) . '"'
            . ' data-texte="' . Layout::esc($json === false ? '{}' : $json) . '">' . "\n";

        $html .= '<div class="fm-charts-meldung" data-ch="meldung"></div>' . "\n";
        $html .= '<p class="fm-charts-hinweis" data-ch="hilfe"></p>' . "\n";

        $html .= '<div data-ch="leer" hidden>' . "\n";
        $html .= '<p class="fm-charts-hinweis" data-ch="leer-text"></p>' . "\n";
        if ($darfAendern) {
            $html .= '<button type="button" class="fm-btn" data-ch-aktualisieren>' . $t('chart.aktualisieren') . '</button>' . "\n";
        }
        $html .= '</div>' . "\n";

        $html .= '<div data-ch="inhalt" hidden>' . "\n";

        $html .= '<div class="fm-filter-block">' . "\n";
        $html .= '<div class="fm-form-row fm-filter-zeile">' . "\n";
        $alle = \FM\Lang::t('common.alle');
        $ch   = 'data-ch-filter';

        if ($alleMs) {
            $html .= Meldungen::filterAuswahl('msno', \FM\Lang::t('chart.filter_msno'), array(), $alle, $ch);
        }
        $html .= Meldungen::filterAuswahl('raum', \FM\Lang::t('chart.filter_raum'), array(), $alle, $ch);
        $html .= Meldungen::filterAuswahl('kat', \FM\Lang::t('chart.filter_kat'), array(), $alle, $ch);
        $html .= Meldungen::filterAuswahl('typ', \FM\Lang::t('chart.filter_typ'), array(), $alle, $ch);
        $html .= Meldungen::filterAuswahl('visu', \FM\Lang::t('chart.filter_visu'), array(
            'ja' => \FM\Lang::t('chart.visu_ja'), 'nein' => \FM\Lang::t('chart.visu_nein'),
        ), $alle, $ch);
        $html .= Meldungen::filterAuswahl('aktiv', \FM\Lang::t('chart.filter_status'), array(
            'ja' => \FM\Lang::t('chart.aktiv_ja'), 'nein' => \FM\Lang::t('chart.aktiv_nein'),
        ), $alle, $ch);

        $html .= '<span class="fm-filter-wert-reset">' . "\n";
        $html .= Meldungen::filterAuswahl('wert', \FM\Lang::t('chart.filter_wert'), array(
            'ja' => \FM\Lang::t('chart.wert_ja'), 'nein' => \FM\Lang::t('chart.wert_nein'),
        ), $alle, $ch);
        $html .= $reset('auswahl', 'site.filter_zuruecksetzen');
        $html .= '</span>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        $html .= '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">'
            . $t('site.filter_suche') . '</span>' . "\n";
        $html .= '<span class="fm-form-control"><input type="search" data-ch-filter="suche" placeholder="'
            . $t('chart.suche') . '"></span></label>' . "\n";
        $html .= $reset('suche', 'site.filter_suche_zuruecksetzen');
        $html .= '</div>' . "\n";
        $html .= '</div>' . "\n";

        $html .= '<div class="fm-charts-werkzeug">' . "\n";
        $html .= '<div class="fm-charts-werkzeug-links"><span class="fm-charts-zaehler" data-ch="zaehler"></span></div>' . "\n";
        if ($darfAendern) {

            $html .= '<div class="fm-charts-werkzeug-rechts">'
                . '<button type="button" class="fm-btn fm-btn-sekundaer" data-ch="abwaehlen" '
                . 'title="' . $t('chart.abwaehlen_hinweis') . '">' . $t('chart.abwaehlen') . '</button>'
                . '<button type="button" class="fm-btn fm-btn-sekundaer" data-ch="werte-aktualisieren" '
                . 'title="' . $t('chart.werte_aktualisieren_hinweis') . '">' . $t('chart.werte_aktualisieren') . '</button>'
                . '</div>' . "\n";
        }
        $html .= '</div>' . "\n";

        $kopf = function (array $spalte) use ($t): string {
            if (!$spalte[3]) {
                return '<th' . ($spalte[2] !== '' ? ' class="' . $spalte[2] . '"' : '') . '>' . $t($spalte[1]) . '</th>';
            }
            return '<th' . ($spalte[2] !== '' ? ' class="' . $spalte[2] . '"' : '')
                . ' data-ch-sort="' . $spalte[0] . '" data-sortable data-nosort>' . $t($spalte[1]) . '</th>';
        };
        $html .= '<div class="fm-tabelle-wrap"><table class="fm-table" id="systemwerte-tabelle"><thead><tr>';

        if ($alleMs) {
            $html .= $kopf(array('msno', 'chart.spalte_msno', 'fm-col-msno', true));
        }
        foreach (self::SPALTEN as $spalte) {
            $html .= $kopf($spalte);

            if ($spalte[0] === 'aktiv') {
                $html .= '<th class="fm-devicebaum-pfeil"></th>';
            }
        }
        $html .= '</tr></thead><tbody></tbody></table></div>' . "\n";

        $html .= '<div class="fm-charts-mehr" data-ch="mehr" hidden>'
            . '<p class="fm-charts-hinweis" data-ch="anzeige"></p>'
            . '<button type="button" class="fm-btn fm-btn-sekundaer" data-ch="mehr-laden">' . $t('chart.mehr_laden') . '</button>'
            . '<p class="fm-charts-hinweis" data-ch="enger" hidden>' . $t('chart.filter_enger') . '</p>'
            . '</div>' . "\n";
        $html .= '</div>' . "\n";

        $html .= '<div data-ch="extra"></div>' . "\n";

        if ($darfAendern) {

            $fehler = Popup::meldung(' data-ch="popup-fehler"');
            $html .= Popup::loeschabfrage('fm-charts-abwaehlen-modal', array(
                'titel' => \FM\Lang::t('chart.abwaehlen'),
                'frage' => \FM\Lang::t('loeschen.frage_deaktivieren'),
                'folgen' => array(
                    'filter' => \FM\Lang::t('loeschen.folge_filter'),
                    'werte' => \FM\Lang::t('loeschen.folge_werte_bleiben'),
                    'aufzeichnung' => \FM\Lang::t('loeschen.folge_keine_aufzeichnung'),
                ),
                'knopf' => \FM\Lang::t('chart.abwaehlen'),
                'knopfAttr' => ' data-ch="abwaehlen-ok"',
                'art' => 'warn',
                'meldung' => $fehler,
            ));
            $html .= Popup::loeschabfrage('fm-charts-aktualisieren-modal', array(
                'titel' => \FM\Lang::t('chart.aktualisieren_titel'),
                'frage' => \FM\Lang::t('loeschen.frage_aktualisieren'),
                'folgen' => array('last' => \FM\Lang::t('loeschen.folge_last'), 'minuten' => \FM\Lang::t('loeschen.folge_minuten')),
                'knopf' => \FM\Lang::t('chart.aktualisieren'),
                'knopfAttr' => ' data-ch="aktualisieren-ok"',
                'art' => 'warn',
                'meldung' => $fehler,
            ));
        }
        $html .= '</div>' . "\n";
        $html .= '<script src="assets/charts-auswahl.js?v=' . Layout::assetVersion('charts-auswahl.js') . '"></script>' . "\n";
        return $html;
    }
}
