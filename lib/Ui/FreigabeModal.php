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

final class FreigabeModal
{
    public static function html(string $csrf): string
    {
        $t = function (string $k): string { return Layout::esc(\FM\Lang::t($k)); };

        $texte = array();
        foreach (array('lizenz', 'sitzung', 'csrf', 'methode', 'antwort',
                       'ungueltig', 'berechtigung', 'unbekannt') as $k) {
            $texte[$k] = \FM\Lang::t('freigabe.fehler_' . $k);
        }

        $texte['nur_silver'] = \FM\Lang::t('lizenz.nur_silver');
        $json = json_encode($texte, JSON_UNESCAPED_UNICODE);

        $html = '<div class="fm-modal-overlay" id="fm-freigabe-modal" hidden'
            . ' data-csrf="' . Layout::esc($csrf) . '"'
            . ' data-texte="' . Layout::esc($json === false ? '{}' : $json) . '"'
            . ' data-titel-neu="' . $t('freigabe.popup_titel_neu') . '"'
            . ' data-titel-bearbeiten="' . $t('freigabe.popup_titel_bearbeiten') . '"'
            . ' data-speichern-neu="' . $t('freigabe.speichern') . '"'
            . ' data-speichern-bearbeiten="' . $t('freigabe.speichern_bearbeiten') . '">' . "\n";

        $opt = function (array $werte) use ($t): string {
            $h = '';
            foreach ($werte as $wert => $key) {
                $h .= '<option value="' . $wert . '">' . $t($key) . '</option>';
            }
            return $h;
        };
        $link = '<div data-fr="ergebnis-block" hidden><div class="fm-form-row">'
            . Popup::zeile(\FM\Lang::t('freigabe.link_label'), '<span class="fm-pop-kombi fm-freigabe-link-zeile">'
                . '<input type="text" readonly id="fm-freigabe-link-feld" data-fr="link-feld" class="fm-pop-ergebnis">'
                . trim(Layout::kopierenKnopf('fm-freigabe-link-feld')) . '</span>', array('tag' => 'div'))
            . '</div></div>' . "\n";
        $zugriff = Popup::zeile(\FM\Lang::t('freigabe.zugriff_label'), Popup::segment('fm-fr-zugriff', array(
                'login' => array(\FM\Lang::t('freigabe.zugriff_login'), Popup::icon('schloss')),
                'offen' => array(\FM\Lang::t('freigabe.zugriff_offen'), Popup::icon('link')),
            ), 'login', ' data-fr="zugriff"'), array('tag' => 'div'))
            . Popup::zeile(\FM\Lang::t('freigabe.gueltig_label'), '<select data-fr="gueltig">' . $opt(array(
                '' => 'freigabe.gueltig_unbegrenzt', 'stunde_1' => 'freigabe.gueltig_stunde_1', 'tag_1' => 'freigabe.gueltig_tag_1',
                'woche_1' => 'freigabe.gueltig_woche_1', 'monat_1' => 'freigabe.gueltig_monat_1')) . '</select>');
        $darstellung = Popup::zeile(\FM\Lang::t('freigabe.ansicht_label'), '<select data-fr="ansicht">'
                . $opt(array('fein' => 'freigabe.ansicht_fein', 'grob' => 'freigabe.ansicht_grob')) . '</select>')
            . Popup::zeile(\FM\Lang::t('freigabe.zoom_label'), '<select data-fr="zoom">' . $opt(array(
                '' => 'freigabe.zoom_aktuell', 'stunden_6' => 'freigabe.zoom_stunden_6', 'stunden_24' => 'freigabe.zoom_stunden_24',
                'tage_2' => 'freigabe.zoom_tage_2', 'tage_7' => 'freigabe.zoom_tage_7', 'tage_30' => 'freigabe.zoom_tage_30')) . '</select>')

            . Popup::zeile(\FM\Lang::t('freigabe.theme_label'), Popup::segment('fm-fr-theme', array(
                'hell' => array(\FM\Lang::t('freigabe.theme_hell'), ''),
                'dunkel' => array(\FM\Lang::t('freigabe.theme_dunkel'), ''),
            ), 'hell', ' data-fr="theme"'), array('tag' => 'div'));
        $inhalt = $link . Popup::reiter('fr', array(
                'zugriff' => array(\FM\Lang::t('freigabe.zugriff_label'), Popup::icon('schloss')),
                'darstellung' => array(\FM\Lang::t('freigabe.reiter_darstellung'), Popup::icon('auge')),
            ))
            . '<form data-fr="form" class="fm-form-row">'
            . Popup::reiterInhalt('fr', 'zugriff', $zugriff, true)
            . Popup::reiterInhalt('fr', 'darstellung', $darstellung, false)
            . '</form>' . "\n";
        $fuss = Popup::fuss(
            '<button type="button" class="fm-btn" data-fr="speichern">' . $t('freigabe.speichern') . '</button>',
            '<button type="button" class="fm-btn fm-btn-danger" data-fr="loeschen" hidden>' . Layout::iconTrash() . $t('freigabe.loeschen') . '</button>'
        );
        $karte = Popup::karte('fm-freigabe-modal', \FM\Lang::t('freigabe.popup_titel_neu'), $inhalt, $fuss, array(
            'titelAttr' => ' data-fr="titel"',
            'meldung' => Popup::meldung(' data-fr="fehler"'),
        ));

        $html .= substr($karte, strpos($karte, "\n") + 1);
        $html .= "\n";

        $html .= Popup::loeschabfrage('fm-freigabe-loeschen-modal', array(
            'titel' => \FM\Lang::t('freigabe.loeschen_titel'),
            'frage' => \FM\Lang::t('loeschen.frage_freigabe'),
            'folgen' => array('link' => \FM\Lang::t('loeschen.folge_link')),
            'knopf' => \FM\Lang::t('freigabe.endgueltig_loeschen_knopf'),
            'knopfAttr' => ' data-fr="loeschen-ja"',
        ));

        return $html;
    }
}
