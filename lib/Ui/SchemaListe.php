<?php
// Reiter "Systemschema" am Standort und am Geraet: die Tabelle der
// angelegten Schemata, aus der eines geoeffnet wird (ui/schema.php baut dann
// die Vollansicht). Aufbau wie FM\Ui\DashboardListe - hier steht nur, was
// der Server weiss: Standort, Ebene, CSRF-Token, Recht und die uebersetzten
// Texte; die Zeilen holt ui/assets/schema-liste.js ueber ui/schema-api.php.
//
// KEIN eigener Rechte- oder Lizenzcode: $darfAendern reicht der Aufrufer
// durch, alles andere entscheidet FM\Ui\SchemaApi::entscheiden() beim Abruf.
declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Popup.php';
require_once __DIR__ . '/../Lang.php';
// Kein Autoloader in diesem Projekt - das Freigabe-Popup dieser Liste
// ausdruecklich laden. site.php und miniserver.php kennen es sonst nicht.
require_once __DIR__ . '/FreigabeModal.php';

final class SchemaListe
{
    /**
     * Die Texte, die schema-liste.js braucht - und NUR die. Sie reisen als
     * JSON in data-texte mit; ein window.FMLang.t() gibt es im Browser
     * nicht.
     *
     * Bewusst OHNE 'neu'/'neu_titel', 'name', 'anlegen', 'speichern' und die
     * Popup-Ueberschriften: die rendert der Server ohnehin, und ein Text im
     * JSON-Attribut steht in der Seite, egal ob das Markup dazu existiert.
     * "Neues Systemschema" wuerde sonst auch in der Betrachter-Ansicht
     * auftauchen, obwohl es dort keinen Knopf gibt.
     */
    const TEXTE = array(
        'oeffnen', 'ansehen', 'umbenennen', 'loeschen', 'bild_ja', 'bild_nein',
        'fehler_grenze', 'fehler_name', 'fehler_lizenz', 'fehler_sitzung', 'fehler_csrf',
        'fehler_antwort', 'fehler_berechtigung', 'fehler_unbekannt',
        'lizenz_begrenzt', 'lizenz_voll', 'lizenz_unbegrenzt',
    );

    /**
     * @param string   $siteId      Standort, dessen Schemata gezeigt werden
     * @param int|null $msno        null = die Ebene des Standorts; 0 ist der
     *                              LoxBerry und damit eine ECHTE Geraeteebene
     * @param string   $csrf        Token fuer ui/schema-api.php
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
            $texte[$k] = \FM\Lang::t('schema.' . $k);
        }
        // Derselbe Sprachschluessel wie am Freigabe-Knopf der Vollansicht -
        // zwei Fassungen desselben Wortes liefen beim naechsten Umformulieren
        // auseinander.
        $texte['teilen'] = \FM\Lang::t('freigabe.knopf_titel');
        $json = json_encode($texte, JSON_UNESCAPED_UNICODE);
        $t = function (string $k): string { return Layout::esc(\FM\Lang::t($k)); };

        // data-msno ist LEER auf der Standort-Ebene und "0" beim LoxBerry.
        // Eine Wahrheitspruefung ($msno ? ... : '') machte aus dem LoxBerry
        // die Standort-Ebene - derselbe Fehler, den SchemaApi mit isset()
        // vermeidet und der sich durch dieses Datenmodell zieht.
        $html  = '<div id="fm-schemata" class="fm-schemata"'
            . ' data-site="' . Layout::esc($siteId) . '"'
            . ' data-msno="' . ($msno === null ? '' : (int)$msno) . '"'
            . ' data-csrf="' . Layout::esc($csrf) . '"'
            . ' data-edit="' . ($darfAendern ? '1' : '0') . '"'
            . ' data-texte="' . Layout::esc($json === false ? '{}' : $json) . '">' . "\n";

        // Meldungszeile OBEN, wie in jedem Popup dieses Projekts - nicht
        // unter der Tabelle, wo sie nach einem Loeschen niemand sieht.
        //
        // Bewusst OHNE die Klasse .fm-banner: initDismissableBanners() in
        // fm.js haengt an JEDE .fm-banner ein Schliessen-Kreuz, dessen Klick
        // das Element per remove() aus dem Baum nimmt. Danach schriebe
        // meldungZeigen() in einen abgehaengten Knoten - jede weitere
        // Fehlermeldung waere still verschwunden.
        $html .= '<div class="fm-charts-meldung fm-schemata-meldung" data-sl="meldung" hidden></div>' . "\n";

        $html .= '<div class="fm-charts-werkzeug">' . "\n";
        $html .= '<div class="fm-charts-werkzeug-links"><div>' . "\n";
        $html .= '<p class="fm-charts-hinweis">' . $t('schema.hilfe') . '</p>' . "\n";
        // Belegte und freie Lizenzplaetze des Standorts (Nutzerwunsch
        // 2026-10-01, Vorbild Reiter Standorte). Den Satz setzt das Skript
        // aus 'anzahl' und 'max' der Listenantwort.
        $html .= '<p class="fm-form-help" data-sl="lizenz" hidden></p>' . "\n";
        $html .= '</div></div>' . "\n";
        if ($darfAendern) {
            $html .= '<div class="fm-charts-werkzeug-rechts">' . "\n";
            // Wie bei den Dashboards: nur sichtbar, solange ein Schema der
            // Liste eine Freigabe hat, loescht nur deren Freigaben.
            $html .= Layout::alleFreigabenKnopf(' data-sl="alle-freigaben"');
            $html .= '<button type="button" class="fm-btn" data-sl="neu">' . $t('schema.neu') . '</button>' . "\n";
            $html .= '</div>' . "\n";
        }
        $html .= '</div>' . "\n";

        // Der Leertext steht im Markup und wird nur ein-/ausgeblendet - er
        // muss deshalb nicht in data-texte mitreisen.
        $html .= '<p class="fm-charts-hinweis" data-sl="keine" hidden>' . $t('schema.keine') . '</p>' . "\n";

        // Die drei Inhaltsspalten sind sortierbar. Gebunden wird NICHT beim
        // Seitenaufbau, sondern von schema-liste.js nach jedem Fuellen ueber
        // window.FMTabellen.sortierbar() - die Zeilen entstehen erst im
        // Browser, zur Zeit von initInhalt() ist die Tabelle noch leer.
        //
        // Der Name traegt data-sort-dir="asc" von Anfang an: die Vorgabe ist
        // aufsteigend nach Name (Schema::liste() sortiert schon so), und der
        // Pfeil soll das von der ersten Sekunde an zeigen statt erst nach
        // einem Klick.
        $html .= '<div class="fm-tabelle-wrap"><table class="fm-table" id="schemata-tabelle"><thead><tr>';
        $html .= '<th data-sort-dir="asc">' . $t('schema.spalte_name') . '</th>';
        $html .= '<th>' . $t('schema.spalte_elemente') . '</th>';
        $html .= '<th>' . $t('schema.spalte_bild') . '</th>';
        $html .= '<th>' . $t('schema.spalte_geaendert') . '</th>';
        // Titellose Aktionsspalte - ohne Text gibt es nichts zu sortieren,
        // data-nosort steht trotzdem da (ein spaeterer Titel duerfte die
        // Regel nicht stillschweigend aufheben).
        $html .= '<th data-nosort></th>';
        $html .= '</tr></thead><tbody data-sl="tbody"></tbody></table></div>' . "\n";

        if ($darfAendern) {
            $html .= self::popups($t);
            $html .= Popup::alleFreigabenAbfrage('fm-schema-alle-freigaben-modal', ' data-sl="alle-freigaben-ja"',
                $msno === null ? 'loeschen.frage_alle_freigaben_schema_standort' : 'loeschen.frage_alle_freigaben_schema_geraet');
        }

        $html .= '</div>' . "\n";
        // Freigabe je Zeile, wie bei den Dashboards: dasselbe Popup wie in
        // der Vollansicht, damit ein Schema nicht erst geoeffnet werden muss,
        // um es zu teilen. Das Skript MUSS vor schema-liste.js stehen - das
        // prueft beim Bauen einer Zeile window.FMFreigabe.
        if ($darfAendern && $freigabeModal) {
            $html .= FreigabeModal::html($csrf);
            $html .= '<script src="assets/freigabe.js?v=' . Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
        }
        // fm-liste.js ist der gemeinsame Kern beider Listen; stehen beide auf
        // einer Seite, laeuft es zweimal und steigt beim zweiten Mal aus.
        $html .= '<script src="assets/fm-liste.js?v=' . Layout::assetVersion('fm-liste.js') . '"></script>' . "\n";
        $html .= '<script src="assets/schema-liste.js?v=' . Layout::assetVersion('schema-liste.js') . '"></script>' . "\n";
        return $html;
    }

    /**
     * Die drei Popups - nur fuer den, der sie auch benutzen darf. Aufbau
     * nach den Popup-Design-Regeln: Meldung oben, Felder in einer
     * .fm-form-row, der Speichern-Knopf in einer .fm-modal-speichern-zeile
     * AUSSERHALB des <form> (innerhalb stuende er links statt zentriert,
     * weil .fm-modal-karte .fm-form-row text-align auf left zuruecksetzt).
     *
     * @param callable(string):string $t
     */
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

        // Loeschabfrage: eigenes Overlay in der Standardkarte, oben rot
        // hinterlegt "Endgueltig loeschen", darunter "Abbrechen" - nie eine
        // Inline-Abfrage im Formular.
        $html .= Popup::loeschabfrage('fm-schema-loeschen-modal', array(
            'titel' => \FM\Lang::t('schema.loeschen_titel'),
            'frage' => \FM\Lang::t('loeschen.frage_schema'),
            'folgen' => array('elemente' => \FM\Lang::t('loeschen.folge_elemente'), 'bild' => \FM\Lang::t('loeschen.folge_bild')),
            'knopf' => \FM\Lang::t('schema.endgueltig_loeschen'),
            'knopfAttr' => ' data-sl="del-ja"',
            'meldung' => Popup::meldung(' data-sl="del-fehler"'),
        ));

        // Symbolknoepfe sind in diesem Projekt IMMER gezeichnet (SVG), nie
        // ein Schriftzeichen - schema-liste.js baut die Zeilen im Browser,
        // also reisen die Symbole als <template> mit.
        $html .= '<template id="fm-schemata-icon-eye">' . Layout::iconEye() . '</template>' . "\n";
        $html .= '<template id="fm-schemata-icon-edit">' . Layout::iconEdit() . '</template>' . "\n";
        $html .= '<template id="fm-schemata-icon-trash">' . Layout::iconTrash() . '</template>' . "\n";
        $html .= '<template id="fm-schemata-icon-teilen">' . Layout::iconTeilen() . '</template>' . "\n";
        return $html;
    }
}
