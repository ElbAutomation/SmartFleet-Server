<?php
// Reiter "Alarmmanagement" (Standort, Miniserver, LoxBerry): das Geruest aus
// Werkzeugleiste, Filter, Tabelle, Regel-Popup und Loeschabfrage, dazu der
// Block "Alarmmanagement" in den Standort-Einstellungen. Die Zeilen und alle
// Dropdowns fuellt alarme.js ueber ui/alarm-api.php - Muster DashboardListe.
//
// Das Popup folgt Variante 1 der abgestimmten Entwuerfe (Artefakt
// "Alarmregel-Popup"): drei anklickbare Karten Quelle -> Bedingung -> Alarm,
// darunter nur der Bereich der gewaehlten Karte. Damit passt die feste
// Kartenhoehe von selbst (Popup-Regeln: feste Hoehe statt springender Groesse).
declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Popup.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../AlarmLogik.php';

final class AlarmReiter
{
    /** Texte, die alarme.js zur Laufzeit braucht (Schluessel ohne "alarm."). */
    const TEXTE = array(
        'neu_titel', 'bearbeiten_titel', 'duplizieren_titel', 'kopie',
        'bearbeiten', 'duplizieren', 'loeschen', 'aktiv_schalten',
        'zustand_ausgeloest', 'zustand_ausgeloest_mehr', 'zustand_prueft', 'zustand_zuletzt', 'zustand_ok', 'filter_aus',
        'eingeschaltet', 'ausgeschaltet', 'gespeichert', 'geloescht', 'vorgaben_gespeichert',
        'grenze_hinweis', 'standortvorgabe', 'sofort', 'minuten', 'nie', 'stunden', 'keine_ruhe', 'stunden_kurz',
        'op_eq', 'op_ne', 'op_gt', 'op_lt', 'op_ge', 'op_le', 'op_getrennt',
        'quelle_status', 'quelle_verbindung', 'quelle_wert',
        'schweregrad_niedrig', 'schweregrad_mittel', 'schweregrad_hoch', 'schweregrad_kritisch',
        'gruppe_kennzahlen', 'gruppe_systemwerte', 'bitte_waehlen', 'aktueller_wert', 'kein_wert',
        'offen_quelle', 'offen_bedingung', 'offen_alarm', 'empfaenger_anzahl',
        'art_rolle', 'art_nutzer', 'art_mail', 'gruppe_rollen', 'gruppe_nutzer', 'gruppe_adressen',
        'neue_adresse', 'keine_treffer', 'entfernen', 'meldung_schliessen',
        'fehler_titel', 'fehler_geraet', 'fehler_quelle', 'fehler_wert', 'fehler_operator', 'fehler_schwelle',
        'fehler_schweregrad', 'fehler_dauer', 'fehler_erinnern', 'fehler_ruhe', 'fehler_empfaenger', 'fehler_adresse',
        'fehler_grenze', 'fehler_lizenz', 'fehler_sitzung', 'fehler_csrf', 'fehler_antwort',
        'fehler_berechtigung', 'fehler_unbekannt', 'fehler_ungueltig',
    );

    private static function texteJson(): string
    {
        $texte = array();
        foreach (self::TEXTE as $k) {
            $texte[$k] = \FM\Lang::t('alarm.' . $k);
        }
        foreach (array('info', 'warn', 'error') as $l) {
            $texte['level_' . $l] = \FM\Lang::t('common.zustand_' . $l);
        }
        $json = json_encode($texte, JSON_UNESCAPED_UNICODE);
        return $json === false ? '{}' : $json;
    }

    /** Fadenkreuz - Quelle. */
    public static function iconQuelle(): string
    {
        return Layout::aktionIconSvg('<circle cx="12" cy="12" r="7"/><circle cx="12" cy="12" r="2.2"/>'
            . '<path d="M12 2v3M12 19v3M2 12h3M19 12h3"/>');
    }

    /** Blitz - Bedingung. */
    public static function iconBedingung(): string
    {
        return Layout::aktionIconSvg('<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>');
    }

    /** Glocke - Alarm. */
    public static function iconGlocke(): string
    {
        return Layout::aktionIconSvg('<path d="M6 16V11a6 6 0 1 1 12 0v5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/>');
    }

    private static function iconRolle(): string
    {
        return Layout::aktionIconSvg('<circle cx="9" cy="8" r="3.2"/><path d="M3 19c.8-3.2 3.2-5 6-5s5.2 1.8 6 5"/>'
            . '<circle cx="17" cy="9" r="2.4"/><path d="M16 14.2c2.4 0 4.2 1.6 5 4.3"/>');
    }

    private static function iconNutzer(): string
    {
        return Layout::aktionIconSvg('<circle cx="12" cy="8" r="3.5"/><path d="M5 20c.9-3.6 3.7-5.6 7-5.6s6.1 2 7 5.6"/>');
    }

    private static function iconMail(): string
    {
        return Layout::aktionIconSvg('<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3.5 6.5 8.5 6.5 8.5-6.5"/>');
    }

    private static function iconWarn(): string
    {
        return Layout::aktionIconSvg('<path d="M12 3 2 20h20z"/><path d="M12 10v4M12 17h.01"/>');
    }

    /**
     * Der Reiter. $msno === null ist die Standort-Ebene, 0 der LoxBerry -
     * data-msno ist deshalb LEER bzw. "0", nie eine Wahrheitspruefung.
     */
    /**
     * $werkzeug: zusaetzliches HTML rechts in der Werkzeugzeile, vor
     * "Alarm anlegen" - auf der Standortseite die Stummschaltung (Zustand
     * und Button), die fuer alle Regeln des Standorts gilt.
     */
    public static function rendern(string $siteId, ?int $msno, string $csrf, bool $darfAendern, string $werkzeug = ''): string
    {
        $t = function (string $k): string { return Layout::esc(\FM\Lang::t($k)); };

        $html  = '<div id="fm-alarme" class="fm-alarme"'
            . ' data-site="' . Layout::esc($siteId) . '"'
            . ' data-msno="' . ($msno === null ? '' : (int)$msno) . '"'
            . ' data-csrf="' . Layout::esc($csrf) . '"'
            . ' data-edit="' . ($darfAendern ? '1' : '0') . '"'
            . ' data-texte="' . Layout::esc(self::texteJson()) . '">' . "\n";

        // Meldung ganz oben, mit Schliessen-Kreuz (alarme.js, bannerSetzen()).
        $html .= '<div class="fm-alarm-meldung" data-al="meldung" hidden></div>' . "\n";

        $html .= '<div class="fm-charts-werkzeug">' . "\n";
        $html .= '<div class="fm-charts-werkzeug-links"><p class="fm-charts-hinweis">' . $t('alarm.hilfe') . '</p></div>' . "\n";
        if ($darfAendern || $werkzeug !== '') {
            $html .= '<div class="fm-charts-werkzeug-rechts">' . $werkzeug
                . ($darfAendern ? '<button type="button" class="fm-btn fm-alarm-neu" data-al="neu">' . Layout::iconPlus()
                    . '<span>' . $t('alarm.neu') . '</span></button>' : '')
                . '</div>' . "\n";
        }
        $html .= '</div>' . "\n";
        $html .= '<p class="fm-form-help fm-alarm-grenze" data-al="grenze" hidden></p>' . "\n";

        // Filterleiste - initFilter() in fm.js liest die Zeilen erst beim
        // Anwenden, filtert also auch die im Browser gebauten.
        $html .= '<div class="fm-filter-block" data-filter-target="alarme-tabelle">' . "\n";
        $html .= '<div class="fm-form-row fm-filter-zeile">' . "\n";
        $html .= Meldungen::filterAuswahl('schweregrad', \FM\Lang::t('alarm.spalte_schweregrad'), array(
            'niedrig' => \FM\Lang::t('alarm.schweregrad_niedrig'), 'mittel' => \FM\Lang::t('alarm.schweregrad_mittel'),
            'hoch' => \FM\Lang::t('alarm.schweregrad_hoch'), 'kritisch' => \FM\Lang::t('alarm.schweregrad_kritisch'),
        ), \FM\Lang::t('common.alle'));
        $html .= Meldungen::filterAuswahl('zustand', \FM\Lang::t('alarm.spalte_zustand'), array(
            'ausgeloest' => \FM\Lang::t('alarm.filter_ausgeloest'), 'ok' => \FM\Lang::t('alarm.zustand_ok'),
            'aus' => \FM\Lang::t('alarm.filter_aus'),
        ), \FM\Lang::t('common.alle'));
        $html .= '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
            . 'aria-label="' . $t('site.filter_zuruecksetzen') . '" title="' . $t('site.filter_zuruecksetzen') . '">'
            . Layout::iconZuruecksetzen() . '</button>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        $html .= '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">' . $t('site.filter_suche') . '</span>'
            . '<span class="fm-form-control"><input type="search" data-filter="suche" placeholder="' . $t('alarm.suche_platzhalter') . '"></span></label>' . "\n";
        $html .= '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . $t('site.filter_suche_zuruecksetzen') . '" title="' . $t('site.filter_suche_zuruecksetzen') . '">'
            . Layout::iconZuruecksetzen() . '</button>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '</div>' . "\n";

        $html .= '<div class="fm-tabelle-wrap"><table class="fm-table" id="alarme-tabelle"><thead><tr>';
        $html .= '<th data-sort-dir="asc">' . $t('alarm.spalte_titel') . '</th>';
        $html .= '<th>' . $t('alarm.spalte_geraet') . '</th>';
        $html .= '<th>' . $t('alarm.spalte_bedingung') . '</th>';
        $html .= '<th>' . $t('alarm.spalte_schweregrad') . '</th>';
        $html .= '<th>' . $t('alarm.spalte_zustand') . '</th>';
        $html .= '<th>' . $t('alarm.spalte_empfaenger') . '</th>';
        $html .= '<th>' . $t('alarm.spalte_aktiv') . '</th>';
        $html .= '<th data-nosort></th>';
        // Ohne Regeln eine Zeile im Tabellenkoerper wie bei Standorten,
        // Miniservern und Gateways (alarme.js), kein Absatz ueber dem Kopf.
        $html .= '</tr></thead><tbody data-al="tbody" data-leer="' . $t('alarm.keine') . '"></tbody></table></div>' . "\n";

        if ($darfAendern) {
            $html .= self::popups($t);
        }
        $html .= self::templates();
        $html .= '</div>' . "\n";
        $html .= '<script src="assets/alarme.js?v=' . Layout::assetVersion('alarme.js') . '"></script>' . "\n";
        return $html;
    }

    /** Symbole fuer die im Browser gebauten Zeilen und Empfaenger. */
    private static function templates(): string
    {
        $html = '';
        foreach (array(
            'edit' => Layout::iconEdit(), 'kopie' => Layout::iconCopy(), 'trash' => Layout::iconTrash(),
            'rolle' => self::iconRolle(), 'nutzer' => self::iconNutzer(), 'mail' => self::iconMail(),
            'warn' => self::iconWarn(),
        ) as $k => $svg) {
            $html .= '<template id="fm-alarm-icon-' . $k . '">' . $svg . '</template>' . "\n";
        }
        return $html;
    }

    /** Eine Formularzeile Beschriftung + Feld. */
    private static function zeile(string $label, string $feld, string $attr = ''): string
    {
        return '<label class="fm-form-label"' . $attr . '><span class="fm-form-label-text">' . $label . '</span>'
            . '<span class="fm-form-control">' . $feld . '</span></label>' . "\n";
    }

    /** Regel-Popup und Loeschabfrage - nur fuer den, der aendern darf. */
    private static function popups(callable $t): string
    {
        $html  = '<div class="fm-modal-overlay" id="fm-alarm-regel-modal" hidden>' . "\n";
        $html .= '<div class="fm-modal-karte fm-pop fm-modal-karte-breit fm-pop-breit fm-alarm-modal-karte" role="dialog" aria-modal="true">' . "\n";
        $html .= '<button type="button" class="fm-modal-schliessen" data-modal-schliessen aria-label="' . $t('kopf.schliessen') . '"></button>' . "\n";
        $html .= '<h3 class="fm-modal-titel" data-al="popup-titel"></h3>' . "\n";
        $html .= '<div class="fm-alarm-meldung" data-al="popup-meldung" hidden></div>' . "\n";

        // Kopf: Titel, Beschreibung, Aktiv
        $html .= '<div class="fm-alarm-kopf">' . "\n";
        $html .= '<label class="fm-alarm-feld-oben"><span>' . $t('alarm.feld_titel') . ' ' . Popup::pflicht() . '</span>'
            . '<input type="text" id="fm-al-titel" maxlength="190"></label>' . "\n";
        $html .= '<label class="fm-alarm-feld-oben"><span>' . $t('alarm.feld_beschreibung') . '</span>'
            . '<input type="text" id="fm-al-beschreibung" maxlength="500"></label>' . "\n";
        $html .= '<div class="fm-alarm-aktiv-feld"><label class="fm-switch"><input type="checkbox" id="fm-al-aktiv">'
            . '<span class="fm-switch-track"></span></label><span class="fm-switch-label">' . $t('alarm.spalte_aktiv') . '</span></div>' . "\n";
        $html .= '</div>' . "\n";

        // Kette
        $html .= '<div class="fm-pop-kette">' . "\n";
        foreach (array(
            'quelle' => array(self::iconQuelle(), 'alarm.karte_quelle'),
            'bedingung' => array(self::iconBedingung(), 'alarm.karte_bedingung'),
            'alarm' => array(self::iconGlocke(), 'alarm.karte_alarm'),
        ) as $k => $def) {
            $html .= '<button type="button" class="fm-pop-glied" data-al-glied="' . $k . '">'
                . '<span class="fm-pop-glied-titel">' . $def[0] . '<span>' . $t($def[1]) . '</span></span>'
                . '<span class="fm-pop-glied-text" data-al-text="' . $k . '"></span></button>' . "\n";
        }
        $html .= '</div>' . "\n";

        // Bereich Quelle
        $html .= '<div class="fm-alarm-bereich" data-al-bereich="quelle"><div class="fm-form-row">' . "\n";
        $html .= self::zeile($t('alarm.feld_geraet'), '<select id="fm-al-geraet"></select>');
        $html .= self::zeile($t('alarm.feld_quelle'), '<select id="fm-al-quelle"></select>');
        $html .= self::zeile($t('alarm.quelle_wert'), '<select id="fm-al-wert"></select>', ' data-al-zeile="wert"');
        $html .= '<p class="fm-form-help" data-al="wert-hilfe" hidden></p>' . "\n";
        $html .= '</div></div>' . "\n";

        // Bereich Bedingung
        $html .= '<div class="fm-alarm-bereich" data-al-bereich="bedingung" hidden><div class="fm-form-row">' . "\n";
        $html .= self::zeile($t('alarm.feld_ausloesen'),
            '<span class="fm-alarm-ausloesen"><select id="fm-al-operator" class="fm-alarm-operator"></select>'
            . '<select id="fm-al-level" class="fm-alarm-level"></select>'
            . '<input type="text" inputmode="decimal" id="fm-al-schwelle" class="fm-alarm-schwelle">'
            . '<span class="fm-alarm-einheit" data-al="einheit"></span></span>');
        $html .= self::zeile($t('alarm.feld_dauer'), '<select id="fm-al-dauer"></select>', ' data-al-zeile="dauer"');
        $html .= '</div></div>' . "\n";

        // Bereich Alarm
        $html .= '<div class="fm-alarm-bereich" data-al-bereich="alarm" hidden><div class="fm-form-row">' . "\n";
        $sev = '';
        foreach (\FM\AlarmLogik::SCHWEREGRADE as $g) {
            $sev .= '<option value="' . $g . '">' . $t('alarm.schweregrad_' . $g) . '</option>';
        }
        $html .= self::zeile($t('alarm.spalte_schweregrad'),
            '<span class="fm-alarm-punkt" data-al="sev-punkt"></span><select id="fm-al-schweregrad">' . $sev . '</select>');
        $html .= '<div class="fm-form-label fm-alarm-empf-zeile"><span class="fm-form-label-text">' . $t('alarm.spalte_empfaenger')
            . ' ' . Popup::pflicht() . '</span>'
            . '<span class="fm-form-control"><span class="fm-alarm-empf-liste" data-al="empf-liste"></span></span></div>' . "\n";
        $html .= '<label class="fm-form-label"><span class="fm-form-label-text">' . $t('alarm.feld_weiterer') . '</span>'
            . '<span class="fm-form-control fm-nb-standort-suche-feld">'
            . '<input type="text" id="fm-al-suche" autocomplete="off" placeholder="' . $t('alarm.suche_empfaenger') . '">'
            . '<div class="fm-nb-standort-vorschlaege" data-al="vorschlaege" hidden></div>'
            . '</span></label>' . "\n";
        // Meldeverhalten (Erinnern, Erholung melden, Ruhezeit) gehoert zum
        // Alarm, nicht zur Bedingung: es aendert nicht, ob ein Alarm besteht,
        // sondern nur, welche Mails dazu verschickt werden.
        $html .= self::zeile($t('alarm.feld_erinnern'), '<select id="fm-al-erinnern"></select>');
        $html .= '<div class="fm-form-label" data-al-zeile="erholung"><span class="fm-form-label-text">' . $t('alarm.feld_erholung') . '</span>'
            . '<span class="fm-form-control"><label class="fm-switch"><input type="checkbox" id="fm-al-erholung">'
            . '<span class="fm-switch-track"></span></label></span></div>' . "\n";
        // Nur ohne Erholungsmail sinnvoll - alarme.js blendet die Zeile aus,
        // solange "Erholung melden" an ist.
        $html .= self::zeile($t('alarm.feld_ruhe'), '<select id="fm-al-ruhe"></select>', ' data-al-zeile="ruhe"');
        $html .= '</div></div>' . "\n";

        $html .= '<div class="fm-modal-speichern-zeile"><button type="button" class="fm-btn" data-al="speichern">'
            . $t('kopf.speichern') . '</button></div>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '</div>' . "\n";

        // Loeschabfrage (Vorlage E)
        $html .= Popup::loeschabfrage('fm-alarm-loeschen-modal', array(
            'titel' => \FM\Lang::t('alarm.loeschen_titel'),
            'frage' => \FM\Lang::t('loeschen.frage_regel'),
            'knopf' => \FM\Lang::t('dashboard.endgueltig_loeschen'),
            'knopfAttr' => ' data-al="del-ja"',
            'meldung' => '<div class="fm-alarm-meldung" data-al="del-meldung" hidden></div>',
        ));
        return $html;
    }

    /**
     * Block "Alarmmanagement" im Reiter Einstellungen des Standorts:
     * Standortvorgaben fuer Mindestdauer und Erinnerung. Ohne Recht eine
     * Nur-Lese-Tabelle wie "Meldungsaufbewahrung".
     *
     * @param array{dauer_s:int, erinnern_s:int} $vorgaben
     */
    public static function vorgabenBlock(string $siteId, string $csrf, bool $darfAendern, array $vorgaben): string
    {
        $t = function (string $k): string { return Layout::esc(\FM\Lang::t($k)); };
        $dauerText = function (int $s): string {
            return $s === 0 ? \FM\Lang::t('alarm.sofort') : \FM\Lang::t('alarm.minuten', (int)($s / 60));
        };
        $erinnernText = function (int $s): string {
            return $s === 0 ? \FM\Lang::t('alarm.nie') : \FM\Lang::t('alarm.stunden', (int)($s / 3600));
        };
        $ruheText = function (int $s): string {
            if ($s === 0) {
                return \FM\Lang::t('alarm.keine_ruhe');
            }
            return $s < 3600 ? \FM\Lang::t('alarm.minuten', (int)($s / 60)) : \FM\Lang::t('alarm.stunden_kurz', (int)($s / 3600));
        };

        $html  = '<hr>' . "\n";
        $html .= '<h3>' . $t('alarm.h3_vorgaben') . '</h3>' . "\n";
        $html .= '<p>' . $t('alarm.vorgaben_hinweis') . '</p>' . "\n";
        if (!$darfAendern) {
            $html .= '<table class="fm-table"><tbody>'
                . '<tr><td>' . $t('alarm.feld_dauer') . '</td><td>' . Layout::esc($dauerText($vorgaben['dauer_s'])) . '</td></tr>'
                . '<tr><td>' . $t('alarm.feld_erinnern') . '</td><td>' . Layout::esc($erinnernText($vorgaben['erinnern_s'])) . '</td></tr>'
                . '<tr><td>' . $t('alarm.feld_ruhe') . '</td><td>' . Layout::esc($ruheText(isset($vorgaben['ruhe_s']) ? (int)$vorgaben['ruhe_s'] : 0)) . '</td></tr>'
                . '</tbody></table>' . "\n";
            return $html;
        }
        $html .= '<div id="fm-alarm-vorgaben" data-site="' . Layout::esc($siteId) . '" data-csrf="' . Layout::esc($csrf) . '"'
            . ' data-texte="' . Layout::esc(self::texteJson()) . '">' . "\n";
        $html .= '<div class="fm-alarm-meldung" data-al="vg-meldung" hidden></div>' . "\n";
        $html .= '<div class="fm-form-row">' . "\n";
        $d = '';
        foreach (\FM\AlarmLogik::DAUERN as $s) {
            $d .= '<option value="' . $s . '"' . ($s === $vorgaben['dauer_s'] ? ' selected' : '') . '>' . Layout::esc($dauerText($s)) . '</option>';
        }
        $e = '';
        foreach (\FM\AlarmLogik::ERINNERUNGEN as $s) {
            $e .= '<option value="' . $s . '"' . ($s === $vorgaben['erinnern_s'] ? ' selected' : '') . '>' . Layout::esc($erinnernText($s)) . '</option>';
        }
        $html .= self::zeile($t('alarm.feld_dauer'), '<select id="fm-al-vg-dauer">' . $d . '</select>');
        $html .= self::zeile($t('alarm.feld_erinnern'), '<select id="fm-al-vg-erinnern">' . $e . '</select>');
        $r = '';
        $ruheVorgabe = isset($vorgaben['ruhe_s']) ? (int)$vorgaben['ruhe_s'] : 0;
        foreach (\FM\AlarmLogik::RUHEZEITEN as $s) {
            $r .= '<option value="' . $s . '"' . ($s === $ruheVorgabe ? ' selected' : '') . '>' . Layout::esc($ruheText($s)) . '</option>';
        }
        $html .= self::zeile($t('alarm.feld_ruhe'), '<select id="fm-al-vg-ruhe">' . $r . '</select>');
        $html .= '<button type="button" class="fm-btn" data-al="vg-speichern">' . $t('kopf.speichern') . '</button>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '</div>' . "\n";
        return $html;
    }
}
