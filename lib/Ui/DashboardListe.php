<?php
// Reiter "Dashboards" am Standort und am Geraet: die Tabelle der angelegten
// Dashboards, aus der eines geoeffnet wird (ui/dashboard.php baut dann die
// Vollansicht). Aufbau wie FM\Ui\ChartsView - hier steht nur, was der Server
// weiss: Standort, Ebene, CSRF-Token, Recht und die uebersetzten Texte; die
// Zeilen holt ui/assets/dashboard-liste.js ueber ui/dashboard-api.php.
//
// KEIN eigener Rechte- oder Lizenzcode: $darfAendern reicht der Aufrufer
// durch, alles andere entscheidet FM\Ui\DashboardApi::entscheiden() beim
// Abruf - genauso wie in ui/dashboard.php.
declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Popup.php';
require_once __DIR__ . '/../Lang.php';
// Kein Autoloader in diesem Projekt - das Freigabe-Popup dieser Liste
// ausdruecklich laden. site.php und miniserver.php kennen es sonst nicht.
require_once __DIR__ . '/FreigabeModal.php';

final class DashboardListe
{
    /**
     * Die Texte, die dashboard-liste.js braucht - und NUR die. Sie reisen
     * als JSON in data-texte mit; ein window.FMLang.t() gibt es im Browser
     * nicht.
     *
     * Bewusst OHNE 'neu'/'neu_titel', 'name', 'anlegen', 'speichern',
     * 'spalte_*' und die Popup-Ueberschriften: die rendert der Server
     * ohnehin, und ein Text im JSON-Attribut steht in der Seite, egal ob
     * das Markup dazu existiert. "Neues Dashboard" wuerde sonst auch in der
     * Betrachter-Ansicht auftauchen, obwohl es dort keinen Knopf gibt.
     */
    const TEXTE = array(
        // 'ansehen' ist die Beschriftung des Auge-Knopfes. Sie fehlte in
        // dieser Liste, seit der Knopf dazukam - t() gibt dann den
        // SCHLUESSEL zurueck, und im Titel stand roh "ansehen".
        'oeffnen', 'ansehen', 'umbenennen', 'loeschen',
        'fehler_grenze', 'fehler_name', 'fehler_lizenz', 'fehler_sitzung', 'fehler_csrf',
        'fehler_antwort', 'fehler_berechtigung', 'fehler_unbekannt',
        'lizenz_begrenzt', 'lizenz_voll', 'lizenz_unbegrenzt',
    );

    /**
     * @param string   $siteId      Standort, dessen Dashboards gezeigt werden
     * @param int|null $msno        null = die Ebene des Standorts; 0 ist der
     *                              LoxBerry und damit eine ECHTE Geraeteebene
     * @param string   $csrf        Token fuer ui/dashboard-api.php
     * @param bool     $darfAendern ab Administrator: anlegen, umbenennen, loeschen
     * @param bool     $freigabeModal false, wenn die Seite das Freigabe-Popup
     *                              samt freigabe.js schon ausgegeben hat (Dashboard-
     *                              und Schema-Liste auf derselben Seite: sonst zwei
     *                              #fm-freigabe-modal und freigabe.js zweimal)
     */
    public static function rendern(string $siteId, ?int $msno, string $csrf, bool $darfAendern, bool $freigabeModal = true): string
    {
        $texte = array();
        foreach (self::TEXTE as $k) {
            $texte[$k] = \FM\Lang::t('dashboard.' . $k);
        }
        // Derselbe Sprachschluessel wie am Freigabe-Knopf der Vollansicht -
        // zwei Fassungen desselben Wortes liefen beim naechsten Umformulieren
        // auseinander. Steht deshalb ausserhalb der dashboard.*-Schleife.
        $texte['teilen'] = \FM\Lang::t('freigabe.knopf_titel');
        $json = json_encode($texte, JSON_UNESCAPED_UNICODE);
        $t = function (string $k): string { return Layout::esc(\FM\Lang::t($k)); };

        // data-msno ist LEER auf der Standort-Ebene und "0" beim LoxBerry.
        // Eine Wahrheitspruefung ($msno ? ... : '') machte aus dem LoxBerry
        // die Standort-Ebene - derselbe Fehler, den DashboardApi mit isset()
        // vermeidet und der sich durch dieses Datenmodell zieht.
        $html  = '<div id="fm-dashboards" class="fm-dashboards"'
            . ' data-site="' . Layout::esc($siteId) . '"'
            . ' data-msno="' . ($msno === null ? '' : (int)$msno) . '"'
            . ' data-csrf="' . Layout::esc($csrf) . '"'
            . ' data-edit="' . ($darfAendern ? '1' : '0') . '"'
            . ' data-texte="' . Layout::esc($json === false ? '{}' : $json) . '">' . "\n";

        // Meldungszeile OBEN, wie in jedem Popup dieses Projekts - nicht
        // unter der Tabelle, wo sie nach einem Loeschen niemand sieht.
        //
        // Bewusst OHNE die Klasse .fm-banner (anders als die Fehlerzeilen in
        // den Popups unten): initDismissableBanners() in fm.js haengt an
        // JEDE .fm-banner ein Schliessen-Kreuz, dessen Klick das Element per
        // remove() aus dem Baum nimmt. Danach schriebe meldungZeigen() in
        // einen abgehaengten Knoten - jede weitere Fehlermeldung waere still
        // verschwunden. .fm-charts-meldung ist dieselbe Loesung wie in
        // FM\Ui\ChartsView (verbirgt sich per :empty).
        $html .= '<div class="fm-charts-meldung fm-dashboards-meldung" data-dl="meldung" hidden></div>' . "\n";

        $html .= '<div class="fm-charts-werkzeug">' . "\n";
        $html .= '<div class="fm-charts-werkzeug-links"><div>' . "\n";
        $html .= '<p class="fm-charts-hinweis">' . $t('dashboard.hilfe') . '</p>' . "\n";
        // Belegte und freie Lizenzplaetze des Standorts (Nutzerwunsch
        // 2026-10-01, Vorbild Reiter Standorte). Den Satz setzt das Skript
        // aus 'anzahl' und 'max' der Listenantwort.
        $html .= '<p class="fm-form-help" data-dl="lizenz" hidden></p>' . "\n";
        $html .= '</div></div>' . "\n";
        if ($darfAendern) {
            $html .= '<div class="fm-charts-werkzeug-rechts">' . "\n";
            // Nur sichtbar, solange ein Dashboard der Liste eine Freigabe hat
            // (fm-liste.js); loescht nur deren Freigaben (Nutzervorgabe
            // 2026-11-04, Entwurf Variante B).
            $html .= Layout::alleFreigabenKnopf(' data-dl="alle-freigaben"');
            $html .= '<button type="button" class="fm-btn" data-dl="neu">' . $t('dashboard.neu') . '</button>' . "\n";
            $html .= '</div>' . "\n";
        }
        $html .= '</div>' . "\n";

        // Der Leertext steht im Markup und wird nur ein-/ausgeblendet - er
        // muss deshalb nicht in data-texte mitreisen.
        $html .= '<p class="fm-charts-hinweis" data-dl="keine" hidden>' . $t('dashboard.keine') . '</p>' . "\n";

        // Die drei Inhaltsspalten sind sortierbar (Nutzerwunsch). Gebunden
        // wird NICHT beim Seitenaufbau, sondern von dashboard-liste.js nach
        // jedem Fuellen ueber window.FMTabellen.sortierbar() - die Zeilen
        // entstehen erst im Browser, zur Zeit von initInhalt() ist die
        // Tabelle noch leer. Die Sperre gegen doppelte Bindung sitzt in
        // fm.js.
        //
        // Der Name traegt data-sort-dir="asc" von Anfang an: die Vorgabe ist
        // aufsteigend nach Name (Dashboard::liste() sortiert schon so), und
        // der Pfeil soll das von der ersten Sekunde an zeigen statt erst
        // nach einem Klick.
        $html .= '<div class="fm-tabelle-wrap"><table class="fm-table" id="dashboards-tabelle"><thead><tr>';
        $html .= '<th data-sort-dir="asc">' . $t('dashboard.spalte_name') . '</th>';
        $html .= '<th>' . $t('dashboard.spalte_kacheln') . '</th>';
        $html .= '<th>' . $t('dashboard.spalte_geaendert') . '</th>';
        // Titellose Aktionsspalte - ohne Text gibt es nichts zu sortieren,
        // data-nosort steht trotzdem da (initSortableTables() ueberspringt
        // leere Koepfe schon von selbst, aber ein spaeterer Titel duerfte
        // die Regel nicht stillschweigend aufheben).
        $html .= '<th data-nosort></th>';
        $html .= '</tr></thead><tbody data-dl="tbody"></tbody></table></div>' . "\n";

        if ($darfAendern) {
            $html .= self::popups($t);
            $html .= Popup::alleFreigabenAbfrage('fm-dashboard-alle-freigaben-modal', ' data-dl="alle-freigaben-ja"',
                $msno === null ? 'loeschen.frage_alle_freigaben_dash_standort' : 'loeschen.frage_alle_freigaben_dash_geraet');
        }

        $html .= '</div>' . "\n";
        // Freigabe je Zeile (Nutzerwunsch 2026-09-25): dasselbe Popup wie in
        // der Vollansicht, damit ein Dashboard nicht erst geoeffnet werden
        // muss, um es zu teilen. Das Skript MUSS vor dashboard-liste.js
        // stehen - das prueft beim Bauen einer Zeile window.FMFreigabe.
        if ($darfAendern && $freigabeModal) {
            $html .= FreigabeModal::html($csrf);
            $html .= '<script src="assets/freigabe.js?v=' . Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
        }
        // fm-liste.js ist der gemeinsame Kern beider Listen; stehen beide auf
        // einer Seite, laeuft es zweimal und steigt beim zweiten Mal aus.
        $html .= '<script src="assets/fm-liste.js?v=' . Layout::assetVersion('fm-liste.js') . '"></script>' . "\n";
        $html .= '<script src="assets/dashboard-liste.js?v=' . Layout::assetVersion('dashboard-liste.js') . '"></script>' . "\n";
        return $html;
    }

    /**
     * Die drei Popups - nur fuer den, der sie auch benutzen darf. Aufbau
     * nach den Popup-Design-Regeln: Meldung oben, Felder in einer
     * .fm-form-row, der Speichern-Knopf in einer .fm-modal-speichern-zeile
     * AUSSERHALB des <form> (innerhalb stuende er links statt zentriert,
     * weil .fm-modal-karte .fm-form-row text-align auf left zuruecksetzt).
     *
     * OFFEN fuer den CSS-Task: #fm-dashboard-neu-modal,
     * #fm-dashboard-umbenennen-modal und #fm-dashboard-loeschen-modal
     * brauchen je eine FESTE Hoehe auf .fm-modal-karte, sonst springt die
     * Karte, sobald die Fehlermeldung erscheint. Ebenso gehoert
     * #dashboards-tabelle in die Selektorliste der 30px/18px-Aktionsknoepfe
     * in fm.css - sonst bleibt es bei der kompakten 24px-Vorgabe.
     *
     * @param callable(string):string $t
     */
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

        // Loeschabfrage: eigenes Overlay in der Standardkarte, oben rot
        // hinterlegt "Endgueltig loeschen", darunter "Abbrechen" - nie eine
        // Inline-Abfrage im Formular.
        $html .= Popup::loeschabfrage('fm-dashboard-loeschen-modal', array(
            'titel' => \FM\Lang::t('dashboard.loeschen_titel'),
            'frage' => \FM\Lang::t('loeschen.frage_dashboard'),
            'folgen' => array('kacheln' => \FM\Lang::t('loeschen.folge_kacheln')),
            'knopf' => \FM\Lang::t('dashboard.endgueltig_loeschen'),
            'knopfAttr' => ' data-dl="del-ja"',
            'meldung' => Popup::meldung(' data-dl="del-fehler"'),
        ));

        // Symbolknoepfe sind in diesem Projekt IMMER gezeichnet (SVG), nie
        // ein Schriftzeichen - dashboard-liste.js baut die Zeilen im
        // Browser, also reisen die Symbole als <template> mit (Muster:
        // fm-charts-icon-zahnrad in ChartsView).
        // Auge: oeffnet das Dashboard. Steht LINKS vom Stift, damit das
        // Haeufigste (ansehen) vor dem Selteneren (umbenennen) kommt.
        $html .= '<template id="fm-dashboards-icon-eye">' . Layout::iconEye() . '</template>' . "\n";
        $html .= '<template id="fm-dashboards-icon-edit">' . Layout::iconEdit() . '</template>' . "\n";
        $html .= '<template id="fm-dashboards-icon-trash">' . Layout::iconTrash() . '</template>' . "\n";
        $html .= '<template id="fm-dashboards-icon-teilen">' . Layout::iconTeilen() . '</template>' . "\n";
        return $html;
    }
}
