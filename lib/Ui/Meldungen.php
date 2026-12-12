<?php
// Der Systemstatus-Reiter (fm_event, Nutzerwunsch: Filterleiste, Tabelle,
// Sammelaktionen, Detail-Popup) - urspruenglich Teil von site.php, seit
// 2026-09-11 hier, weil miniserver.php denselben Inhalt zeigt, nur nach
// EINER Miniservernummer gefiltert (Nutzerwunsch: "soll den gleichen
// Systemstatus zeigen ... nur nach dem Miniserver gefiltert"). Eine
// zweite, unabhaengige Kopie dieses knapp 200-zeiligen Blocks samt seiner
// gut zehn Hilfsfunktionen waere ein Wartungsrisiko - ein Fix an einer
// Stelle vergessen, und beide Seiten zeigen etwas anderes.
declare(strict_types=1);

namespace FM\Ui;

use FM\Metrics;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Popup.php';
require_once __DIR__ . '/../Metrics.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Rollen.php';
require_once __DIR__ . '/../AlarmPruefung.php';

final class Meldungen
{
    /**
     * Loest die Miniservernummer einer Meldung in einen Namen auf (0 =
     * LoxBerry). Ein unbekannter Wert (ein Miniserver, der seither aus dem
     * Inventar verschwunden ist) faellt auf "Miniserver <Nummer>" zurueck
     * statt eine nackte Zahl anzuzeigen oder die Meldung zu unterschlagen.
     * Auch von der Backups-Tabelle (site.php) benutzt - deshalb oeffentlich
     * und nicht nur innerhalb von rendern() gebraucht.
     */
    public static function geraetName(int $msno, array $namen): string
    {
        return isset($namen[$msno]) ? $namen[$msno] : \FM\Lang::t('site.geraet_unbekannt', $msno);
    }

    /**
     * Menschenlesbare Bezeichnung der Meldungsquelle statt des internen
     * Kanal-Schluessels aus fm_event.src. Ein unbekannter/kuenftiger Kanal
     * faellt auf den rohen Wert zurueck statt auf einen unuebersetzten
     * Sprachschluessel wie "site.quelle_xyz".
     */
    public static function quelleText(string $src): string
    {
        static $kanal = array(
            'ms_message'     => 'site.quelle_ms_message',
            'ms_message_ok'  => 'site.quelle_ms_message_ok',
            'backup'         => 'site.quelle_backup',
            'enroll_rebind'  => 'site.quelle_enroll_rebind',
            'geraet_hinzugefuegt' => 'site.quelle_enroll_rebind',
            'geraet_doppelt' => 'site.quelle_gateway',
            'ms_konflikt'    => 'site.quelle_ms_konflikt',
            'tunnel_url'     => 'site.quelle_tunnel',
            'tunnel_closed'  => 'site.quelle_tunnel',
            'healthcheck'    => 'site.quelle_healthcheck',
            'storage'        => 'site.quelle_storage',
            Metrics::EVENT_SRC_CPU      => 'site.quelle_ms_cpu',
            Metrics::EVENT_SRC_SPEICHER => 'site.quelle_ms_speicher',
            Metrics::EVENT_SRC_TEMP     => 'site.quelle_ms_temp',
            Metrics::EVENT_SRC_BUS_RECEIVE => 'site.quelle_ms_bus_receive',
            Metrics::EVENT_SRC_BUS_FRAME   => 'site.quelle_ms_bus_frame',
            Metrics::EVENT_SRC_BUS_OVERRUN => 'site.quelle_ms_bus_overrun',
            Metrics::EVENT_SRC_BUS_PARITY  => 'site.quelle_ms_bus_parity',
            // Alarm "Backup ueberfaellig" (AlarmPruefung::SRC_BACKUP).
            'alarm_backup'   => 'site.quelle_backup',
            // Loxone-Firmware (FM\LoxoneFirmware::SRC).
            'alarm_firmware' => 'site.quelle_firmware',
            'tunnel_error'   => 'site.quelle_tunnel',
            // Meldungen von Plugin und Gateway (FM::Events, fm_agent_melden).
            'projekt'        => 'site.quelle_projekt',
            'chart'          => 'site.quelle_chart',
            'vault'          => 'site.quelle_vault',
            'netz'           => 'site.quelle_netz',
            'agent_update'   => 'site.quelle_agent_update',
            'gateway'        => 'site.quelle_gateway',
        );
        return isset($kanal[$src]) ? \FM\Lang::t($kanal[$src]) : $src;
    }

    /** Badge-CSS-Klasse je Schweregrad einer Meldung. */
    private static function sevBadgeKlasse(string $sev): string
    {
        switch ($sev) {
            case 'error':
                return 'fm-badge-error';
            case 'warn':
                return 'fm-badge-warn';
            case 'info':
                return 'fm-badge-info';
            default:
                return 'fm-badge-off';
        }
    }

    /**
     * Uebersetzte Beschriftung eines Schweregrads. Dieselben Sprachschluessel
     * wie die Zustands-Kacheln (common.zustand_error/warn/info). Ein
     * unbekannter Wert faellt auf den rohen Wert zurueck.
     */
    private static function sevLabel(string $sev): string
    {
        static $schluessel = array(
            'error' => 'common.zustand_error',
            'warn'  => 'common.zustand_warn',
            'info'  => 'common.zustand_info',
        );
        return isset($schluessel[$sev]) ? \FM\Lang::t($schluessel[$sev]) : $sev;
    }

    /** CSS-Klasse fuer die Zeilenfaerbung nach Schweregrad. */
    private static function sevRowKlasse(string $sev): string
    {
        switch ($sev) {
            case 'error':
                return 'fm-row-error';
            case 'warn':
                return 'fm-row-warn';
            case 'info':
                return 'fm-row-info';
            default:
                return '';
        }
    }

    /**
     * Zerlegt einen Meldungstext in Titel und Untertitel fuer das Detail-
     * Popup: viele Miniserver-Systemmeldungen haben die Form "<lesbarer
     * Titel>: <technischer Bezeichner>" - vor dem ERSTEN Doppelpunkt steht
     * der lesbare Teil, danach der technische. Ohne Doppelpunkt bleibt der
     * ganze Text der Titel, ohne Untertitel.
     *
     * @return array{titel:string,untertitel:string}
     */
    private static function titelTeile(string $msg): array
    {
        $pos = strpos($msg, ':');
        if ($pos === false) {
            return array('titel' => $msg, 'untertitel' => '');
        }
        return array(
            'titel'      => trim(substr($msg, 0, $pos)),
            'untertitel' => trim(substr($msg, $pos + 1)),
        );
    }

    /**
     * Ein <select> der Filterleiste (Schwere/Quelle/Geraet/Raum). $optionen
     * ist wert => beschriftung; option value bleibt der ROHE Wert (fuer den
     * Abgleich mit data-sev/-quelle/... in fm.js), die Beschriftung ist die
     * bereits uebersetzte/aufgeloeste Anzeige.
     *
     * Oeffentlich, weil auch die Filterleiste der Backup-Tabelle (site.php,
     * Reiter "Backups") sie benutzt - dieselbe Markup-Logik, kein Grund fuer
     * eine zweite Kopie (siehe geraetName() oben, gleiches Muster).
     *
     * $attr benennt das Attribut, an dem das Feld erkannt wird. Vorgabe ist
     * data-filter, also die generische Logik in fm.js. Der Reiter
     * "Systemwerte" sucht serverseitig und uebergibt deshalb data-ch-filter:
     * gleiche Optik, aber fm.js bindet nichts daran - sonst filterte der
     * Browser zusaetzlich die gerade geladenen 300 Zeilen und versteckte
     * Treffer, die der Server bewusst geliefert hat.
     */
    public static function filterAuswahl(string $feld, string $label, array $optionen, string $alleLabel, string $attr = 'data-filter'): string
    {
        $html = '<label class="fm-form-label"><span class="fm-form-label-text">' . Layout::esc($label) . '</span>' . "\n";
        $html .= '<span class="fm-form-control"><select ' . $attr . '="' . Layout::esc($feld) . '">' . "\n";
        $html .= '<option value="">' . Layout::esc($alleLabel) . '</option>' . "\n";
        foreach ($optionen as $wert => $beschriftung) {
            $html .= '<option value="' . Layout::esc((string)$wert) . '">'
                . Layout::esc((string)$beschriftung) . '</option>' . "\n";
        }
        $html .= '</select></span></label>' . "\n";
        return $html;
    }

    /**
     * Icon je Meldungs-Aktion - dieselben Zeichen-Referenzen wie
     * fleet_tile_icon() (index.php), damit die Bildsprache konsistent
     * bleibt statt ein eigenes Icon-System einzufuehren.
     */
    private static function aktionIcon(string $aktion): string
    {
        switch ($aktion) {
            // Gezeichnet statt Schriftzeichen (Projektregel).
            case 'quittieren':
                return Layout::iconCheck();
            case 'quittierung_aufheben':
                return Layout::iconUndo();
            default:
                return Layout::iconX();
        }
    }

    /**
     * Baut ein Aktions-Formular fuer EINE Meldungszeile (Quittieren/
     * Quittierung aufheben/Loeschen). Traegt die Dedup-Kennung der Meldung
     * (sev/src/msno/msg) als versteckte Felder mit - siehe
     * FM\Events::quittieren()/loeschen(): das trifft ALLE zu dieser Meldung
     * zusammengefassten Stunden-Eimer, nicht nur einen einzelnen.
     *
     * $rueck (optional): ['seite' => 'miniserver', 'msno' => int] - setzt
     * die beiden versteckten Felder, die action.php braucht, um NICHT auf
     * site.php zurueckzuleiten, sondern auf die Seite, von der die Aktion
     * kam (miniserver.php's Systemstatus-Reiter). Ohne $rueck (site.php)
     * bleibt das Verhalten unveraendert - der Vorgabe-Rueckweg von
     * action.php.
     */
    private static function aktionFormular(
        string $siteId,
        array $e,
        string $aktion,
        string $label,
        string $csrf,
        string $klasse,
        string $bestaetigenName = '',
        ?array $rueck = null
    ): string {
        $html = '<form method="post" action="action.php" class="fm-meldung-aktion-form">' . "\n";
        $html .= '<input type="hidden" name="site" value="' . Layout::esc($siteId) . '">' . "\n";
        $html .= '<input type="hidden" name="meldung_aktion" value="' . Layout::esc($aktion) . '">' . "\n";
        $html .= '<input type="hidden" name="meldung_sev" value="' . Layout::esc((string)$e['sev']) . '">' . "\n";
        $html .= '<input type="hidden" name="meldung_src" value="' . Layout::esc((string)$e['src']) . '">' . "\n";
        $html .= '<input type="hidden" name="meldung_msno" value="' . (int)$e['msno'] . '">' . "\n";
        $html .= '<input type="hidden" name="meldung_msg" value="' . Layout::esc((string)$e['msg']) . '">' . "\n";
        $html .= '<input type="hidden" name="csrf" value="' . Layout::esc($csrf) . '">' . "\n";
        if ($rueck !== null) {
            $html .= '<input type="hidden" name="rueckseite" value="' . Layout::esc((string)$rueck['seite']) . '">' . "\n";
            $html .= '<input type="hidden" name="msno" value="' . (int)$rueck['msno'] . '">' . "\n";
        }
        // Loeschen fragt ueber die Vorlage E nach (popup.js faengt den Klick
        // ab und laesst ihn nach der Bestaetigung erneut durch), nie ueber
        // confirm() des Browsers.
        $onclick = ($bestaetigenName !== '')
            ? ' data-pop-bestaetigen="fm-meldung-loeschen-modal" data-pop-bestaetigen-name="' . Layout::esc($bestaetigenName) . '"'
            : '';
        $html .= '<button type="submit" class="fm-btn-icon-aktion ' . $klasse . '"' . $onclick
            . ' aria-label="' . Layout::esc($label) . '" title="' . Layout::esc($label) . '">'
            . self::aktionIcon($aktion) . '</button>' . "\n";
        $html .= '</form>' . "\n";
        return $html;
    }

    /**
     * Rueckmeldung von action.php (ueber den Sitzungs-Flash, FM\Ui\Layout::
     * flashLesen()) fuer alles, was eine
     * Meldungs-Aktion (meldung_entscheiden()/meldung_sammel_entscheiden() in
     * action.php) zurueckgeben kann - eigener, in sich abgeschlossener
     * Codesatz, unabhaengig von site.php's uebrigen Aktionen (Backups,
     * Auftraege, Einstellungen), die diesen Reiter nicht betreffen. Ein
     * unbekannter Code liefert einen leeren Text - der Aufrufer zeigt dann
     * keinen Banner, statt eines leeren.
     */
    public static function banner(string $code, int $anzahl = 0): array
    {
        switch ($code) {
            case 'csrf':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_csrf'));
            case 'standort':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_standort'));
            case 'sitzung':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_sitzung'));
            case 'unvollstaendig':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_unvollstaendig'));
            case 'berechtigung':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_berechtigung'));
            case 'meldung_aktion':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_meldung_aktion'));
            case 'meldung_sev':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_meldung_sev'));
            case 'meldung_quittieren':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('site.msg_meldung_quittiert'));
            case 'meldung_quittierung_aufheben':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('site.msg_meldung_quittierung_aufgehoben'));
            case 'meldung_loeschen':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('site.msg_meldung_geloescht'));
            case 'meldung_leer':
                return array('klasse' => 'fm-banner-warn', 'text' => \FM\Lang::t('site.msg_meldung_leer'));
            case 'meldung_quittieren_alle':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::tAnzahl('site.msg_meldung_quittieren_alle', (int)$anzahl));
            case 'meldung_loeschen_alle':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::tAnzahl('site.msg_meldung_loeschen_alle', (int)$anzahl));
            default:
                return array('klasse' => '', 'text' => '');
        }
    }

    /**
     * Rendert den kompletten Inhalt des Systemstatus-/Meldungen-Reiters:
     * Filterleiste, Tabelle, Sammelaktionen (nur mit $aktionErlaubt),
     * Detail-Popup. Von site.php (ungefiltert, $rueck = null) UND
     * miniserver.php (auf eine Miniservernummer gefiltert, $rueck gesetzt)
     * gleichermassen benutzt.
     *
     * @param array $meldungen Zeilen wie von FM\Events::recent()/
     *   recentForMsno() geliefert.
     * @param array $geraeteNamen msno => Anzeigename (site.php: alle
     *   Geraete des Standorts; miniserver.php: nur der eine Eintrag dieses
     *   Geraets - ausreichend, weil $meldungen dort schon gefiltert ist).
     * @param ?array $rueck ['seite' => 'miniserver', 'msno' => int] - siehe
     *   aktionFormular().
     */
    public static function rendern(
        array $meldungen,
        string $siteId,
        array $geraeteNamen,
        array $user,
        string $csrf,
        ?array $rueck = null
    ): void {
        if (empty($meldungen)) {
            echo '<p>' . Layout::esc(\FM\Lang::t('site.keine_meldungen')) . '</p>' . "\n";
            return;
        }

        // Aktionen (Quittieren/Loeschen) verlangen mindestens Administrator -
        // dieselbe Rollenpruefung wie bei den Auftraegen.
        $meldungenAktionErlaubt = \FM\Rollen::darf($user, 'administrator');

        // Auswahllisten der Filterleiste aus den TATSAECHLICH vorhandenen
        // Werten aufgebaut - eine feste Liste zeigte sonst Optionen an, die
        // es in dieser Meldungsliste gar nicht gibt. Reihenfolge: erstes
        // Auftreten, nicht alphabetisch - i.d.R. die haeufigste zuerst.
        $sevOptionen = array();
        $quelleOptionen = array();
        $geraetOptionen = array();
        $raumOptionen = array();
        foreach ($meldungen as $e) {
            // Quittierte stehen unter "Quittiert" (Entwurf 2026-10-18, Punkt 1),
            // nicht mehr unter ihrer Schwere.
            if (!empty($e['quittiert'])) {
                $sevOptionen['quittiert'] = \FM\Lang::t('site.meldung_quittiert');
            } else {
                $sevOptionen[(string)$e['sev']] = self::sevLabel((string)$e['sev']);
            }
            // Wert ist der Anzeigename: Kanaele mit demselben Namen (etwa
            // tunnel_url und tunnel_error, beide "Fernwartung") sind ein Eintrag.
            $quelleOptionen[self::quelleText((string)$e['src'])] = self::quelleText((string)$e['src']);
            $geraetOptionen[(int)$e['msno']] = self::geraetName((int)$e['msno'], $geraeteNamen);
            $raum = (isset($e['room']) && $e['room'] !== null && $e['room'] !== '') ? (string)$e['room'] : '-';
            $raumOptionen[$raum] = $raum;
        }
        if (isset($sevOptionen['quittiert'])) {
            $q = $sevOptionen['quittiert'];
            unset($sevOptionen['quittiert']);
            $sevOptionen['quittiert'] = $q;
        }

        // data-filter-target bindet den ganzen Block (beide Zeilen) an DIESE
        // Tabelle (initFilter() in fm.js).
        echo '<div class="fm-filter-block" data-filter-target="meldungen-tabelle">' . "\n";
        echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
        echo self::filterAuswahl('sev', \FM\Lang::t('site.spalte_schwere'), $sevOptionen, \FM\Lang::t('common.alle'));
        echo self::filterAuswahl('quelle', \FM\Lang::t('site.spalte_quelle'), $quelleOptionen, \FM\Lang::t('common.alle'));
        echo self::filterAuswahl('geraet', \FM\Lang::t('site.spalte_geraet'), $geraetOptionen, \FM\Lang::t('common.alle'));
        echo self::filterAuswahl('raum', \FM\Lang::t('site.spalte_raum'), $raumOptionen, \FM\Lang::t('common.alle'));
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '">' . Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">'
            . Layout::esc(\FM\Lang::t('site.filter_suche')) . '</span>' . "\n";
        echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
            . 'placeholder="' . Layout::esc(\FM\Lang::t('site.filter_suche_platzhalter')) . '"></span></label>' . "\n";
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '">' . Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";

        // Sammelaktionen: wirken auf alle GERADE SICHTBAREN Zeilen - also
        // unter Beruecksichtigung der aktiven Filter/Suche oben. fm.js liest
        // dafuer die versteckten Formularfelder jeder sichtbaren Zeile aus
        // (dieselben wie bei der Einzel-Aktion) und fuellt sie in dieses
        // eine Sammelformular um.
        if ($meldungenAktionErlaubt) {
            echo '<div class="fm-meldung-sammel-zeile">' . "\n";
            echo '<form method="post" action="action.php" id="fm-meldung-sammel-form">' . "\n";
            echo '<input type="hidden" name="site" value="' . Layout::esc($siteId) . '">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . Layout::esc($csrf) . '">' . "\n";
            echo '<input type="hidden" name="meldung_aktion" value="">' . "\n";
            echo '<input type="hidden" name="meldung_liste" value="">' . "\n";
            if ($rueck !== null) {
                echo '<input type="hidden" name="rueckseite" value="' . Layout::esc((string)$rueck['seite']) . '">' . "\n";
                echo '<input type="hidden" name="msno" value="' . (int)$rueck['msno'] . '">' . "\n";
            }
            echo '<button type="button" class="fm-btn fm-btn-erfolg" data-meldung-sammel="quittieren_alle">'
                . Layout::esc(\FM\Lang::t('site.meldung_alle_quittieren')) . '</button>' . "\n";
            echo '<button type="button" class="fm-btn fm-btn-loeschen" data-meldung-sammel="loeschen_alle" '
                . 'data-pop-bestaetigen-liste="fm-meldungen-loeschen-modal">'
                . Layout::esc(\FM\Lang::t('site.meldung_alle_loeschen')) . '</button>' . "\n";
            echo '</form>' . "\n";
            echo '</div>' . "\n";
        }

        // fm-col-* : auf schmalen Bildschirmen werden Spalten schrittweise
        // ausgeblendet, statt die Tabelle aus dem Bild laufen zu lassen -
        // die Klasse bindet th UND td derselben Spalte an dieselbe CSS-Regel
        // (siehe fm.css), unabhaengig von der Spaltenreihenfolge (robuster
        // als nth-child).
        echo '<table class="fm-table" id="meldungen-tabelle"><thead><tr>'
            . '<th class="fm-col-zeitpunkt">' . Layout::esc(\FM\Lang::t('site.spalte_zeitpunkt')) . '</th>'
            . '<th class="fm-col-zuletzt">' . Layout::esc(\FM\Lang::t('common.zuletzt_gesehen')) . '</th>'
            . '<th class="fm-col-schwere">' . Layout::esc(\FM\Lang::t('site.spalte_schwere')) . '</th>'
            . '<th class="fm-col-quelle">' . Layout::esc(\FM\Lang::t('site.spalte_quelle')) . '</th>'
            . '<th class="fm-col-geraet">' . Layout::esc(\FM\Lang::t('site.spalte_geraet')) . '</th>'
            . '<th class="fm-col-raum">' . Layout::esc(\FM\Lang::t('site.spalte_raum')) . '</th>'
            . '<th>' . Layout::esc(\FM\Lang::t('site.spalte_meldung')) . '</th>'
            . '<th class="fm-col-anzahl">' . Layout::esc(\FM\Lang::t('site.spalte_anzahl')) . '</th>'
            . '<th data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_aktionen')) . '</th></tr></thead><tbody>' . "\n";
        foreach ($meldungen as $e) {
            // last_ts kann bei einer Zeile aus der Zeit vor dieser Spalte
            // NULL sein (Migration ohne Rueckwirkung) - dann ist das erste
            // Auftreten zugleich das einzige bekannte.
            $letzteSeen = ($e['last_ts'] !== null) ? (int)$e['last_ts'] : (int)$e['ts'];
            // detail ist der volle, unveraenderte Beschreibungstext des
            // Miniservers (fremde Eingabe) - als Tooltip auf der
            // Meldungszelle, wenn vorhanden. Ohne detail faellt der Tooltip
            // auf msg selbst zurueck.
            // Standortpruefungen (AlarmPruefung) sind deutsch gespeichert und
            // werden hier uebersetzt; alle anderen Texte bleiben unveraendert.
            // $eRoh behaelt den gespeicherten Text: Quittieren/Loeschen
            // treffen die Meldung ueber genau diesen Schluessel
            // (Events::quittieren()), nicht ueber den angezeigten.
            $eRoh = $e;
            $e['msg'] = \FM\AlarmPruefung::anzeigeText((string)$e['src'], (string)$e['sev'], (string)$e['msg'],
                isset($e['detail']) && $e['detail'] !== null ? (string)$e['detail'] : null,
                isset($e['code']) ? (string)$e['code'] : null, isset($e['args']) ? $e['args'] : null);
            // Fernwartung: detail ist dort ein Zeitstempel, kein Text.
            if (strpos((string)$e['src'], 'tunnel_') === 0) {
                $e['detail'] = null;
            }
            $tooltipText = (isset($e['detail']) && $e['detail'] !== null && $e['detail'] !== '')
                ? (string)$e['detail'] : (string)$e['msg'];
            $detailAttr = ' title="' . Layout::esc($tooltipText) . '"';
            $geraetName = self::geraetName((int)$e['msno'], $geraeteNamen);
            $raum = (isset($e['room']) && $e['room'] !== null && $e['room'] !== '') ? (string)$e['room'] : '-';
            $istQuittiert = !empty($e['quittiert']);
            $titelTeile = self::titelTeile((string)$e['msg']);

            // data-sev/-quelle/-geraet/-raum: von initFilter() (fm.js)
            // gelesen, nicht vom sichtbaren Zellentext - eine uebersetzte
            // Beschriftung und der Filterwert muessen exakt zusammenpassen,
            // unabhaengig von der Sprache.
            // data-msg-titel/-untertitel/-beschreibung: fuers Detail-Popup
            // beim Anklicken der Zeile (initMeldungModal() in fm.js) - der
            // volle, unveraenderte Text, unabhaengig davon, ob die
            // zugehoerige Spalte gerade sichtbar oder per CSS gekuerzt/
            // ausgeblendet ist.
            // Quittiert: Zeile gedaempft (fm-meldung-quittiert), Abzeichen und
            // Filterwert "Quittiert" statt der Schwere; data-sev-label traegt
            // die Schwere weiter ins Detail-Popup.
            echo '<tr class="' . self::sevRowKlasse((string)$e['sev']) . ($istQuittiert ? ' fm-meldung-quittiert' : '') . '"'
                . ' data-sev="' . Layout::esc($istQuittiert ? 'quittiert' : (string)$e['sev']) . '"'
                . ' data-quelle="' . Layout::esc(self::quelleText((string)$e['src'])) . '"'
                . ' data-geraet="' . Layout::esc((string)(int)$e['msno']) . '"'
                . ' data-raum="' . Layout::esc($raum) . '"'
                . ' data-msg-titel="' . Layout::esc($titelTeile['titel']) . '"'
                . ' data-msg-untertitel="' . Layout::esc($titelTeile['untertitel']) . '"'
                . ' data-beschreibung="' . Layout::esc($tooltipText) . '"'
                // Fuer die Zeitleiste im Detail-Popup (Popup-Redesign):
                // zuletzt gemeldet, wann und von wem quittiert.
                . ' data-zuletzt-ts="' . $letzteSeen . '"'
                . ' data-quittiert-at="' . (isset($e['quittiert_at']) && $e['quittiert_at'] !== null ? (int)$e['quittiert_at'] : '') . '"'
                . ' data-quittiert-name="' . Layout::esc(isset($e['quittiert_name']) && $e['quittiert_name'] !== null ? (string)$e['quittiert_name'] : '') . '"'
                . ' data-sev-label="' . Layout::esc(self::sevLabel((string)$e['sev'])) . '"'
                . ' data-quelle-text="' . Layout::esc(self::quelleText((string)$e['src'])) . '">';
            echo '<td class="fm-col-zeitpunkt">' . Layout::zeit((int)$e['ts']) . '</td>';
            echo '<td class="fm-col-zuletzt">' . Layout::zeit($letzteSeen) . '</td>';
            echo '<td class="fm-col-schwere">' . ($istQuittiert
                ? '<span class="fm-badge fm-badge-off">' . Layout::esc(\FM\Lang::t('site.meldung_quittiert')) . '</span>'
                : '<span class="fm-badge ' . self::sevBadgeKlasse((string)$e['sev']) . '">' . Layout::esc(self::sevLabel((string)$e['sev'])) . '</span>')
                . '</td>';
            echo '<td class="fm-col-quelle">' . Layout::esc(self::quelleText((string)$e['src'])) . '</td>';
            echo '<td class="fm-col-geraet">' . Layout::esc($geraetName) . '</td>';
            echo '<td class="fm-col-raum">' . Layout::esc($raum) . '</td>';
            // Meldungstext stammt aus def.log eines Miniservers - fremde
            // Eingabe, deshalb IMMER durch esc().
            // .fm-meldung-link ist bewusst kein <a> - die ganze Zeile
            // oeffnet das Detail-Popup, nicht nur der Text; die Linkoptik
            // zeigt dem Nutzer nur, dass hier etwas anklickbar ist.
            echo '<td class="fm-td-meldung"' . $detailAttr . '>'
                . '<span class="fm-meldung-link">' . Layout::esc((string)$e['msg']) . '</span></td>';
            echo '<td class="fm-num fm-col-anzahl">' . (int)$e['n'] . '</td>';
            echo '<td class="fm-meldung-aktionen">';
            if ($meldungenAktionErlaubt) {
                if ($istQuittiert) {
                    echo self::aktionFormular(
                        $siteId, $eRoh, 'quittierung_aufheben',
                        \FM\Lang::t('site.meldung_quittierung_aufheben'), $csrf, 'fm-btn-sekundaer', '', $rueck
                    );
                } else {
                    echo self::aktionFormular(
                        $siteId, $eRoh, 'quittieren',
                        \FM\Lang::t('site.meldung_quittieren'), $csrf, 'fm-btn-erfolg', '', $rueck
                    );
                }
                echo self::aktionFormular(
                    $siteId, $eRoh, 'loeschen',
                    \FM\Lang::t('site.meldung_loeschen'), $csrf, 'fm-btn-loeschen',
                    $titelTeile['titel'] !== '' ? $titelTeile['titel'] : (string)$e['msg'], $rueck
                );
            } else {
                echo '-';
            }
            echo '</td>';
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";

        // Detail-Popup (angelehnt an die Loxone-App): ein Klick auf eine
        // Zeile oeffnet dieses EINE, wiederverwendbare Geruest -
        // initMeldungModal() (fm.js) befuellt es aus den data-*-Attributen
        // der angeklickten Zeile und leitet Quittieren/Loeschen an das dort
        // schon vorhandene Formular weiter, statt die Aktionslogik hier zu
        // verdoppeln.
        // Popup-Redesign (Variante "Mit Zeitleiste"): Symbol im Farbkreis,
        // Titel, Schweregrad und Quelle; Abschnitt Details (Geraet, Raum,
        // Beschreibung) und Verlauf (aufgetreten, zuletzt gemeldet,
        // quittiert). Quittieren und Loeschen im Fuss - sie klicken den
        // echten Knopf der Zeile (initMeldungModal() in fm.js).
        $L = function (string $k): string { return \FM\Lang::t($k); };
        $warn = Layout::aktionIconSvg('<path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5M12 17.2h.01"/>');
        $info = Layout::aktionIconSvg('<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5h.01"/>');
        $inhalt = '<template data-modal-icon-warn>' . $warn . '</template><template data-modal-icon-info>' . $info . '</template>'
            . '<div class="fm-pop-symbol" data-modal-icon></div>' . "\n"
            . '<p class="fm-pop-untertitel"><span class="fm-meldung-chip" data-modal-sev></span> <span data-modal-untertitel></span></p>' . "\n"
            . Popup::abschnitt($L('site.meldung_abschnitt_details'), Popup::icon('status'))
            . Popup::wertliste(array(
                array($L('site.meldung_geraet'), '<span data-modal-geraet></span>'),
                array($L('site.meldung_raum'), '<span data-modal-raum></span>'),
            ), ' style="max-width: none"')
            . '<p class="fm-meldung-beschreibung" data-modal-beschreibung></p>' . "\n"
            . Popup::abschnitt($L('site.meldung_abschnitt_verlauf'), Popup::icon('uhr'))
            . '<ul class="fm-zeitleiste">'
            . '<li data-modal-aufgetreten-zeile>' . Layout::esc($L('site.modal_aufgetreten')) . ' <span data-modal-aufgetreten></span></li>'
            . '<li>' . Layout::esc($L('site.meldung_zuletzt')) . ' <span data-modal-zuletzt></span></li>'
            . '<li data-modal-quittiert-zeile><span data-modal-quittiert></span> <span data-modal-quittiert-zeit></span></li>'
            . '</ul>' . "\n";
        $fuss = $meldungenAktionErlaubt ? Popup::fuss(
            '<button type="button" class="fm-btn" data-modal-aktion="erfolg"></button>',
            '<button type="button" class="fm-btn fm-btn-danger" data-modal-aktion="loeschen">' . Layout::iconTrash()
                . Layout::esc($L('site.meldung_loeschen')) . '</button>'
        ) : '';
        $karte = Popup::karte('fm-meldung-modal', '', $inhalt, $fuss, array(
            'klasse' => 'fm-meldung-detail',
            'titelAttr' => ' data-modal-titel',
            'meldung' => '',
            'overlayAttr' => ' data-label-quittiert="' . Layout::esc($L('site.meldung_quittiert_von')) . '"'
                . ' data-label-offen="' . Layout::esc($L('site.meldung_nicht_quittiert')) . '"'
                . ' data-label-quittiert-ohne="' . Layout::esc($L('site.meldung_quittiert')) . '"',
        ));
        echo $karte;
        if ($meldungenAktionErlaubt) {
            // Vorlage E fuer eine Meldung und fuer "Alle loeschen".
            echo Popup::loeschabfrage('fm-meldung-loeschen-modal', array(
                'titel' => \FM\Lang::t('site.meldung_loeschen'),
                'frage' => \FM\Lang::t('loeschen.frage_meldung'),
                'knopf' => \FM\Lang::t('site.meldung_loeschen'),
            ));
            echo Popup::loeschabfrage('fm-meldungen-loeschen-modal', array(
                'titel' => \FM\Lang::t('site.meldung_alle_loeschen'),
                'frage' => \FM\Lang::t('loeschen.frage_meldungen_alle'),
                'knopf' => \FM\Lang::t('site.meldung_alle_loeschen'),
            ));
        }
    }
}
