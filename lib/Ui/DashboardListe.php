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

final class DashboardListe
{

    const TEXTE = array(

        'oeffnen', 'ansehen', 'umbenennen', 'loeschen',
        'fehler_grenze', 'fehler_name', 'fehler_lizenz', 'fehler_sitzung', 'fehler_csrf',
        'fehler_antwort', 'fehler_berechtigung', 'fehler_unbekannt',
        'lizenz_begrenzt', 'lizenz_voll', 'lizenz_unbegrenzt',
    );

    public static function rendern(string $siteId, ?int $msno, string $csrf, bool $darfAendern, bool $freigabeModal = true): string
    {
        $texte = array();
        foreach (self::TEXTE as $k) {
            $texte[$k] = \FM\Lang::t('dashboard.' . $k);
        }

        $texte['teilen'] = \FM\Lang::t('freigabe.knopf_titel');
        $json = json_encode($texte, JSON_UNESCAPED_UNICODE);
        $t = function (string $k): string { return Layout::esc(\FM\Lang::t($k)); };

        $html  = '<div id="fm-dashboards" class="fm-dashboards"'
            . ' data-site="' . Layout::esc($siteId) . '"'
            . ' data-msno="' . ($msno === null ? '' : (int)$msno) . '"'
            . ' data-csrf="' . Layout::esc($csrf) . '"'
            . ' data-edit="' . ($darfAendern ? '1' : '0') . '"'
            . ' data-texte="' . Layout::esc($json === false ? '{}' : $json) . '">' . "\n";

        $html .= '<div class="fm-charts-meldung fm-dashboards-meldung" data-dl="meldung" hidden></div>' . "\n";

        $html .= '<div class="fm-charts-werkzeug">' . "\n";
        $html .= '<div class="fm-charts-werkzeug-links"><div>' . "\n";
        $html .= '<p class="fm-charts-hinweis">' . $t('dashboard.hilfe') . '</p>' . "\n";

        $html .= '<p class="fm-form-help" data-dl="lizenz" hidden></p>' . "\n";
        $html .= '</div></div>' . "\n";
        if ($darfAendern) {
            $html .= '<div class="fm-charts-werkzeug-rechts">' . "\n";

            $html .= Layout::alleFreigabenKnopf(' data-dl="alle-freigaben"');
            $html .= '<button type="button" class="fm-btn" data-dl="neu">' . $t('dashboard.neu') . '</button>' . "\n";
            $html .= '</div>' . "\n";
        }
        $html .= '</div>' . "\n";

        $html .= '<p class="fm-charts-hinweis" data-dl="keine" hidden>' . $t('dashboard.keine') . '</p>' . "\n";

        $html .= '<div class="fm-tabelle-wrap"><table class="fm-table" id="dashboards-tabelle"><thead><tr>';
        $html .= '<th data-sort-dir="asc">' . $t('dashboard.spalte_name') . '</th>';
        $html .= '<th>' . $t('dashboard.spalte_kacheln') . '</th>';
        $html .= '<th>' . $t('dashboard.spalte_geaendert') . '</th>';

        $html .= '<th data-nosort></th>';
        $html .= '</tr></thead><tbody data-dl="tbody"></tbody></table></div>' . "\n";

        if ($darfAendern) {
            $html .= self::popups($t);
            $html .= Popup::alleFreigabenAbfrage('fm-dashboard-alle-freigaben-modal', ' data-dl="alle-freigaben-ja"',
                $msno === null ? 'loeschen.frage_alle_freigaben_dash_standort' : 'loeschen.frage_alle_freigaben_dash_geraet');
        }

        $html .= '</div>' . "\n";

        if ($darfAendern && $freigabeModal) {
            $html .= FreigabeModal::html($csrf);
            $html .= '<script src="assets/freigabe.js?v=' . Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
        }

        $html .= '<script src="assets/fm-liste.js?v=' . Layout::assetVersion('fm-liste.js') . '"></script>' . "\n";
        $html .= '<script src="assets/dashboard-liste.js?v=' . Layout::assetVersion('dashboard-liste.js') . '"></script>' . "\n";
        return $html;
    }

    private static function popups(callable $t): string
    {
        $html  = Popup::formularKlein('fm-dashboard-neu-modal', \FM\Lang::t('dashboard.neu_titel'),
            array(array(\FM\Lang::t('dashboard.name'), '<input type="text" data-dl="neu-name" maxlength="120" data-pop-pflicht>', true)),
            \FM\Lang::t('dashboard.anlegen'), ' data-dl="neu-speichern"',
            array('formAttr' => ' data-dl="neu-form"', 'meldung' => Popup::meldung(' data-dl="neu-fehler"')));
        $html .= Popup::formularKlein('fm-dashboard-umbenennen-modal', \FM\Lang::t('dashboard.umbenennen_titel'),
            array(array(\FM\Lang::t('dashboard.name'), '<input type="text" data-dl="um-name" maxlength="120" data-pop-pflicht>', true)),
            \FM\Lang::t('dashboard.speichern'), ' data-dl="um-speichern"',
            array('formAttr' => ' data-dl="um-form"', 'meldung' => Popup::meldung(' data-dl="um-fehler"'),
                'geaendert' => true));

        $html .= Popup::loeschabfrage('fm-dashboard-loeschen-modal', array(
            'titel' => \FM\Lang::t('dashboard.loeschen_titel'),
            'frage' => \FM\Lang::t('loeschen.frage_dashboard'),
            'folgen' => array('kacheln' => \FM\Lang::t('loeschen.folge_kacheln')),
            'knopf' => \FM\Lang::t('dashboard.endgueltig_loeschen'),
            'knopfAttr' => ' data-dl="del-ja"',
            'meldung' => Popup::meldung(' data-dl="del-fehler"'),
        ));

        $html .= '<template id="fm-dashboards-icon-eye">' . Layout::iconEye() . '</template>' . "\n";
        $html .= '<template id="fm-dashboards-icon-edit">' . Layout::iconEdit() . '</template>' . "\n";
        $html .= '<template id="fm-dashboards-icon-trash">' . Layout::iconTrash() . '</template>' . "\n";
        $html .= '<template id="fm-dashboards-icon-teilen">' . Layout::iconTeilen() . '</template>' . "\n";
        return $html;
    }
}
