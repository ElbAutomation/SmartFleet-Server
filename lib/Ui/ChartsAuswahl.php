<?php
// Container und Texte fuer die Auswahl der Chart-Werte. Aufbau und Logik
// liegen in ui/assets/charts-auswahl.js; hier nur das, was der Server weiss:
// Standort, Miniserver, CSRF-Token, Recht und die uebersetzten Texte.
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
        'spalte_ausgang', 'spalte_wert', 'zaehler', 'zaehler_voll', 'speichern', 'abwaehlen', 'abwaehlen_hinweis',
        'aktualisieren', 'aktualisieren_titel', 'aktualisieren_ok', 'gespeichert',
        'geloescht', 'geloescht_seit', 'geloescht_hinweis', 'geloescht_hinweis_1', 'geloescht_anzeigen',
        'loeschen', 'loeschen_hinweis', 'loeschen_ok', 'fehler_nicht_geloescht', 'kein_projekt', 'bauen_laeuft', 'projekt_parse', 'zuordnung', 'leer',
        'mehr_laden', 'anzeige', 'filter_enger', 'anfordern', 'anfordern_hinweis', 'wert_wartet',
        'wert_angefordert_hinweis', 'wert_nicht_lesbar',
        'werte_aktualisieren', 'werte_aktualisieren_hinweis', 'werte_aktualisieren_ok', 'werte_aktualisieren_grenze',
        'fehler_chart_grenze', 'fehler_chart_anforderungen_grenze', 'fehler_unbekannt', 'fehler_berechtigung',
        // csrf und methode kommen nicht aus ChartsApi, sondern von der
        // HTTP-Verkabelung (ui/charts-auswahl.php, 403/405) - ohne Text
        // zeigte das Skript dafuer "Ungueltige Eingabe".
        // fehler_antwort erzeugt kein Endpunkt: Es ist der Fall "gar keine
        // auswertbare Antwort" (Netzfehler oder HTML-Fehlerseite), den nur
        // das Skript sieht.
        'fehler_sitzung', 'fehler_csrf', 'fehler_methode', 'fehler_antwort',
        'fehler_ungueltig', 'grenze_voll_hinweis', 'meldung_schliessen',
        'baustein_aufklappen', 'spalte_msno', 'filter_msno', 'msno_kurz',
    );

    /**
     * Spalten der Tabelle: Schluessel = der von ChartKatalog::SORT erwartete
     * Name (der Server sortiert, nicht der Browser), Wert = Sprachschluessel,
     * CSS-Klasse und ob die Spalte sortierbar ist.
     *
     * "ausgang" und "wert" sind seit der Baumansicht (Nutzerwunsch
     * 2026-09-22) Kindspalten - nur in den aufgeklappten Ausgangs-Zeilen
     * eines Bausteins befuellt, nicht in dessen Hauptzeile. Ein Baustein
     * kann mehrere Ausgaenge mit unterschiedlichem Wert tragen, "nach Wert
     * sortieren" haette auf der Bausteinzeile keine eindeutige Bedeutung
     * mehr - die Koepfe bleiben deshalb stehen (die Kindzeilen zeigen
     * weiterhin Ausgang und Wert), sind aber nicht mehr anklickbar
     * (ChartKatalog::SORT kennt beide Schluessel nicht mehr).
     */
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

    /**
     * $msno null = ALLE Miniserver des Standorts (Reiter "Systemwerte" auf
     * site.php, Nutzerwunsch 2026-09-22) statt eines einzelnen
     * (miniserver.php) - data-msno bleibt dann leer und data-msno-alle="1"
     * signalisiert charts-auswahl.js den Wechsel: eine eigene Spalte "MS
     * No." (vor Bezeichnung) und ein eigener MS-No.-Filter kommen dazu.
     */
    public static function rendern(string $siteId, ?int $msno, string $csrf, bool $darfAendern): string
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
            // Die Symbole des Anfordern-Knopfes kommen fertig vom Server, das
            // Skript muss kein zweites Icon-System mitbringen. Vor der
            // Anforderung dasselbe Zeichen wie der Filter-Zuruecksetzen-
            // Knopf (Layout::iconZuruecksetzen()), nur vertikal gespiegelt
            // (fm.css .fm-icon-gespiegelt) - Nutzerkorrektur 2026-09-22:
            // dasselbe Symbol wie beim Filter, seit 2026-10-18 gezeichnet
            // statt des Zeichens &#8634;. Waehrend die Anforderung laeuft, eine
            // gezeichnete Sanduhr (iconSanduhr()).
            . ' data-icon-anfordern="' . Layout::esc(Layout::iconZuruecksetzen()) . '"'
            . ' data-icon-warten="' . Layout::esc(Layout::iconSanduhr()) . '"'
            . ' data-icon-loeschen="' . Layout::esc(Layout::iconTrash()) . '"'
            . ' data-texte="' . Layout::esc($json === false ? '{}' : $json) . '">' . "\n";
        // Nutzerwunsch 2026-09-22: Meldungen (Fehler wie "keine auswertbare
        // Antwort") stehen ganz oben, noch vor dem Einleitungstext - nicht
        // erst darunter, wo ein Fehler leicht uebersehen wird.
        $html .= '<div class="fm-charts-meldung" data-ch="meldung"></div>' . "\n";
        // Aktivierte Werte, die es in der Projektdatei nicht mehr gibt: Zahl
        // und Link auf den Filter "Geloescht" (vom Skript gefuellt).
        $html .= '<div class="fm-banner fm-banner-warn fm-banner-fest" data-ch="geloescht-hinweis" hidden></div>' . "\n";
        $html .= '<p class="fm-charts-hinweis" data-ch="hilfe"></p>' . "\n";

        // Kein Katalog: der Grund (kein_projekt/bauen_laeuft/projekt_parse/
        // zuordnung, vom Skript eingesetzt) und, mit Recht, der Knopf zum
        // Neu-Einlesen. Welcher Text gilt, weiss erst die Antwort von "suche".
        $html .= '<div data-ch="leer" hidden>' . "\n";
        $html .= '<p class="fm-charts-hinweis" data-ch="leer-text"></p>' . "\n";
        if ($darfAendern) {
            $html .= '<button type="button" class="fm-btn" data-ch-aktualisieren>' . $t('chart.aktualisieren') . '</button>' . "\n";
        }
        $html .= '</div>' . "\n";

        $html .= '<div data-ch="inhalt" hidden>' . "\n";
        // Filter wie im Reiter Backup (Backups::rendern()), aber mit
        // data-ch-filter statt data-filter: gefiltert, gesucht und sortiert
        // wird serverseitig (die Tabelle zeigt nur einen Ausschnitt), die
        // generische Logik in fm.js darf hier nichts binden. Die Optionen
        // von Raum/Kategorie/Typ fuellt das Skript nach dem Abruf von
        // "optionen".
        $html .= '<div class="fm-filter-block">' . "\n";
        $html .= '<div class="fm-form-row fm-filter-zeile">' . "\n";
        $alle = \FM\Lang::t('common.alle');
        $ch   = 'data-ch-filter';
        // MS-No.-Filter (Nutzerwunsch 2026-09-22): nur in der site-weiten
        // Ansicht - miniserver.php kennt seinen Miniserver schon. Optionen
        // (Nummer -> Anzeigename) fuellt das Skript nach dem Abruf von
        // "optionen" (msno/msno_namen), dasselbe Muster wie der Typ-Filter
        // (typ_namen).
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
            'geloescht' => \FM\Lang::t('chart.aktiv_geloescht'),
        ), $alle, $ch);
        // Wert-Filter und Zuruecksetzen-Knopf zusammen in einem eigenen
        // Flex-Element (Nutzerwunsch 2026-09-22): reicht die Zeile nicht
        // mehr fuer alle Filter, sprang bisher nur der kleine Knopf allein
        // in eine zweite Zeile - jetzt springen beide gemeinsam, nie der
        // Knopf fuer sich.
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

        // Nutzerwunsch 2026-09-22: kein "Aenderungen speichern"-Knopf mehr -
        // jede Aktivierung/Deaktivierung geht sofort raus (charts-auswahl.js,
        // speichernAuto()). Der Zaehler bleibt als reine Anzeige.
        $html .= '<div class="fm-charts-werkzeug">' . "\n";
        $html .= '<div class="fm-charts-werkzeug-links"><span class="fm-charts-zaehler" data-ch="zaehler"></span></div>' . "\n";
        if ($darfAendern) {
            // Nutzerkorrektur 2026-09-22: "Alle abwaehlen" wirkt nur noch
            // auf die sichtbaren (gefilterten) Zeilen, nicht mehr auf die
            // gesamte Auswahl - daher der Hinweis als Tooltip direkt am
            // Knopf, nicht erst in der Bestaetigung. "Aktualisieren" an
            // dieser Stelle bedeutet jetzt "Werte aktualisieren" (fordert
            // die sichtbaren Zeilen mit bekanntem Wert erneut an) statt
            // die Projektdatei neu einzulesen - dieser schwerere Vorgang
            // bleibt dem Knopf im leeren Zustand vorbehalten (kein_projekt
            // usw., siehe oben), wo es keine Werte gibt, die man
            // aktualisieren koennte.
            $html .= '<div class="fm-charts-werkzeug-rechts">'
                . '<button type="button" class="fm-btn fm-btn-sekundaer" data-ch="abwaehlen" '
                . 'title="' . $t('chart.abwaehlen_hinweis') . '">' . $t('chart.abwaehlen') . '</button>'
                . '<button type="button" class="fm-btn fm-btn-sekundaer" data-ch="werte-aktualisieren" '
                . 'title="' . $t('chart.werte_aktualisieren_hinweis') . '">' . $t('chart.werte_aktualisieren') . '</button>'
                . '</div>' . "\n";
        }
        $html .= '</div>' . "\n";

        // data-nosort haelt initSortableTables() (fm.js) von dieser Tabelle
        // fern - sortiert wird serverseitig ueber alle Zeilen, nicht im
        // Browser ueber die geladenen 300. data-sortable steht trotzdem hier:
        // daran haengt allein das Pfeil-CSS, das sonst nur fm.js setzt.
        // Nicht sortierbare Koepfe (Ausgang, Wert - Kindspalten seit der
        // Baumansicht) bleiben schlichte <th>, ohne diese Attribute.
        $kopf = function (array $spalte) use ($t): string {
            if (!$spalte[3]) {
                return '<th' . ($spalte[2] !== '' ? ' class="' . $spalte[2] . '"' : '') . '>' . $t($spalte[1]) . '</th>';
            }
            return '<th' . ($spalte[2] !== '' ? ' class="' . $spalte[2] . '"' : '')
                . ' data-ch-sort="' . $spalte[0] . '" data-sortable data-nosort>' . $t($spalte[1]) . '</th>';
        };
        $html .= '<div class="fm-tabelle-wrap"><table class="fm-table" id="systemwerte-tabelle"><thead><tr>';
        // MS No. (Nutzerwunsch 2026-09-22): nur in der site-weiten Ansicht,
        // als erste Spalte, vor allen anderen - miniserver.php zeigt sie
        // gar nicht erst (dort ist ohnehin nur ein Miniserver zu sehen).
        // Sortierbar wie die uebrigen Bausteinspalten (ChartKatalog::SORT
        // kennt 'msno').
        if ($alleMs) {
            $html .= $kopf(array('msno', 'chart.spalte_msno', 'fm-col-msno', true));
        }
        foreach (self::SPALTEN as $spalte) {
            $html .= $kopf($spalte);
            // Eigene, titellose Spalte fuer den Aufklapp-Pfeil des
            // Baustein-Baums, direkt nach "Aktiv" (Nutzerkorrektur
            // 2026-09-22: der Pfeil sass zuvor mit im Bezeichnungstext und
            // verschob dessen Ausrichtung gegenueber den anderen Zeilen -
            // charts-auswahl.js fuellt sie nur in der Bausteinzeile, sonst
            // bleibt sie leer). Kein data-ch-sort: eine leere Spalte ohne
            // Titel ist nichts, wonach sich sortieren liesse.
            if ($spalte[0] === 'aktiv') {
                $html .= '<th class="fm-devicebaum-pfeil"></th>';
            }
        }
        $html .= '</tr></thead><tbody></tbody></table></div>' . "\n";
        // Blaettern: die ersten 300 Zeilen kommen mit der Suche, je Klick
        // 100 weitere. Wer mehr sehen will, soll filtern statt laden - der
        // Hinweis steht deshalb direkt beim Knopf.
        $html .= '<div class="fm-charts-mehr" data-ch="mehr" hidden>'
            . '<p class="fm-charts-hinweis" data-ch="anzeige"></p>'
            . '<button type="button" class="fm-btn fm-btn-sekundaer" data-ch="mehr-laden">' . $t('chart.mehr_laden') . '</button>'
            . '<p class="fm-charts-hinweis" data-ch="enger" hidden>' . $t('chart.filter_enger') . '</p>'
            . '</div>' . "\n";
        $html .= '</div>' . "\n";
        // Zusatzblock (Grenzen des Standorts, "nicht mehr im Katalog")

        if ($darfAendern) {
            // Bestaetigungen ohne Datenverlust: Vorlage E in Gelb.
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
            // Endgueltiges Loeschen eines geloeschten Werts: Vorlage E in Rot.
            // Die Zahlen der Verweise liefert "loeschen_info".
            $html .= Popup::loeschabfrage('fm-charts-loeschen-modal', array(
                'titel' => \FM\Lang::t('chart.loeschen_titel'),
                'frage' => \FM\Lang::t('loeschen.frage_systemwert'),
                'folgen' => array(
                    'werte' => \FM\Lang::t('loeschen.folge_gespeicherte_werte'),
                    'charts' => \FM\Lang::t('loeschen.folge_charts_eintrag'),
                    'dashboards' => \FM\Lang::t('loeschen.folge_bleibt_dashboards'),
                    'alarme' => \FM\Lang::t('loeschen.folge_bleibt_alarme'),
                    'schemas' => \FM\Lang::t('loeschen.folge_bleibt_schemas'),
                    'bleibt' => \FM\Lang::t('loeschen.folge_quelle_fehlt'),
                ),
                'knopf' => \FM\Lang::t('chart.loeschen'),
                'knopfAttr' => ' data-ch="loeschen-ok"',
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
