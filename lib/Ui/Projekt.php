<?php
// Der Reiter "Projekt" auf miniserver.php - der automatische Programmstand
// (FM\Ui\Site::projektForMsno()) und seit 2026-09-12 zusaetzlich eigene,
// vom Partner hochgeladene Dateien (FM\Ui\Site::projektCustomForMsno()).
// Siehe docs/superpowers/specs/2026-09-12-projekt-custom-dateien-design.md.
declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Meldungen.php';
require_once __DIR__ . '/TresorSchluessel.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Rollen.php';

final class Projekt
{
    /** Anzeigename der gerade hochgeladenen Datei (miniserver.php setzt ihn aus dem Flash). */
    public static $hochgeladenName = '';

    /**
     * Tresor des Standorts fuer die Ablage (Spec 2026-10-20): aktiv (Lizenz,
     * eingerichtet, Siegel moeglich), lizenz (Lizenzfunktion tresor), ort
     * und geraet (Untertitel des Masterpasswort-Popups).
     *
     * @var array{aktiv:bool, lizenz:bool, ort:string, geraet:string}
     */
    private static $tresor = array('aktiv' => false, 'lizenz' => true, 'ort' => '', 'geraet' => '');

    /** Redirect-Codes von ui/projekt-custom.php/ui/projekt-custom-checkout.php - dieselbe Form wie FM\Ui\Meldungen::banner(). */
    public static function bannerCustom(string $code): array
    {
        switch ($code) {
            case 'projekt_custom_hochgeladen':
                return array('klasse' => 'fm-banner-info', 'text' => self::$hochgeladenName !== ''
                    ? \FM\Lang::t('ms.projekt_custom_msg_hochgeladen_name', self::$hochgeladenName)
                    : \FM\Lang::t('ms.projekt_custom_msg_hochgeladen'));
            case 'projekt_custom_umbenannt':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('ms.projekt_custom_msg_umbenannt'));
            case 'projekt_custom_geloescht':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('ms.projekt_custom_msg_geloescht'));
            case 'projekt_custom_entsperrt':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('ms.projekt_custom_msg_entsperrt'));
            case 'projekt_custom_zurueckgezogen':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('ms.projekt_custom_msg_zurueckgezogen'));
            case 'projekt_custom_kopiert':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('ms.projekt_custom_msg_kopiert'));
            case 'gesperrt':
                return array('klasse' => 'fm-banner-warn', 'text' => \FM\Lang::t('ms.projekt_custom_msg_gesperrt'));
            case 'kein_tresor':
                return array('klasse' => 'fm-banner-warn', 'text' => \FM\Lang::t('ms.projekt_custom_ohne_tresor'));
            case 'unbekannt':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('ms.projekt_custom_msg_unbekannt'));
            default:
                return array('klasse' => '', 'text' => '');
        }
    }

    /**
     * $projekt['ablage'] (FM\ProjektAblage::ablage()) waehlt den Zustand der
     * Zeile; ohne den Schluessel gilt die Datei als Altbestand. $tresor:
     * siehe self::$tresor.
     */
    public static function rendern(
        ?array $projekt, string $siteId, int $msno, array $custom, string $rolle, string $csrf, int $eigeneNutzerId = 0, bool $eigeneErlaubt = true,
        array $tresor = array()
    ): void {
        self::$tresor = array_merge(array('aktiv' => false, 'lizenz' => true, 'ort' => '', 'geraet' => ''), $tresor);
        echo '<h3 class="fm-projekt-abschnitt">' . Layout::esc(\FM\Lang::t('ms.projekt_ueberschrift')) . '</h3>' . "\n";
        echo '<p class="fm-form-help">' . Layout::esc(\FM\Lang::t('ms.projekt_hinweis')) . '</p>' . "\n";

        $istAdmin = \FM\Rollen::darf(array('rolle' => $rolle), 'administrator');
        $istInhaber = \FM\Rollen::darf(array('rolle' => $rolle), 'inhaber');

        if ($projekt === null) {
            echo '<p>' . Layout::esc(\FM\Lang::t('ms.projekt_keiner')) . '</p>' . "\n";
        } else {
            self::automatischeZeileRendern($projekt, $siteId, $msno, $istAdmin && $eigeneErlaubt, $csrf, $istInhaber);
        }

        if ($istAdmin) {
            if ($eigeneErlaubt) {
                self::customTabelleRendern($custom, $siteId, $msno, $istInhaber, $csrf, $eigeneNutzerId);
            } else {
                echo '<h3 class="fm-projekt-abschnitt">' . Layout::esc(\FM\Lang::t('ms.projekt_custom_ueberschrift')) . '</h3>' . "\n";
                echo Layout::funktionHinweise(false, true, 'administrator');
            }
        }
    }

    /** Verweis zum Einrichten des Tresors (Einstellungen, nur der Inhaber kann es). */
    private static function tresorVerweis(bool $istInhaber): string
    {
        return $istInhaber ? ' <a href="settings.php?tab=standort">' . Layout::esc(\FM\Lang::t('ms.projekt_tresor_einrichten')) . '</a>' : '';
    }

    /** Abzeichen der Spalte "Ablage"; $titelAlt: Hover-Hinweis am Altbestand. */
    private static function ablageBadge(string $ablage, string $titelAlt): string
    {
        if ($ablage === 'verschluesselt') {
            return '<span class="fm-badge fm-badge-ok fm-badge-schloss">' . Layout::iconLock()
                . Layout::esc(\FM\Lang::t('ms.projekt_ablage_verschluesselt')) . '</span>';
        }
        if ($ablage === 'altbestand') {
            return '<span class="fm-badge fm-badge-warn" title="' . Layout::esc(\FM\Lang::t($titelAlt)) . '">'
                . Layout::esc(\FM\Lang::t('ms.projekt_ablage_unverschluesselt')) . '</span>';
        }
        return '<span class="fm-badge fm-badge-off">' . Layout::esc(\FM\Lang::t('ms.projekt_ablage_keine')) . '</span>';
    }

    private static function automatischeZeileRendern(array $projekt, string $siteId, int $msno, bool $istAdmin, string $csrf, bool $istInhaber = false): void
    {
        $downloadHref = 'projekt-download.php?' . http_build_query(array('site' => $siteId, 'msno' => $msno));
        $ablage = isset($projekt['ablage']) ? (string)$projekt['ablage'] : 'altbestand';
        $siegel = isset($projekt['schluessel_tresor']) && $projekt['schluessel_tresor'] !== null ? (string)$projekt['schluessel_tresor'] : '';
        if ($ablage === 'verschluesselt' && $siegel === '') {
            $ablage = 'keine';
        }

        // Ohne gespeicherte Datei: eine feste blaue Box sagt warum, die
        // Buttons entfallen. Version, Groesse und Firmware stehen trotzdem
        // da, sie kommen aus der Datenbank.
        if ($ablage === 'keine') {
            if (!self::$tresor['lizenz']) {
                $text = Layout::esc(\FM\Lang::t('ms.projekt_tresor_lizenz'));
            } elseif (self::$tresor['aktiv']) {
                $text = Layout::esc(\FM\Lang::t('ms.projekt_tresor_neu'));
            } else {
                $text = Layout::esc(\FM\Lang::t('ms.projekt_ohne_tresor')) . self::tresorVerweis($istInhaber);
            }
            echo '<div class="fm-banner fm-banner-info fm-banner-fest">' . $text . '</div>' . "\n";
        }

        $zusatz = array();
        if (isset($projekt['config_version']) && $projekt['config_version'] !== null && $projekt['config_version'] !== '') {
            $zusatz['ms.projekt_firmware'] = (string)$projekt['config_version'];
        }
        if (isset($projekt['creator']) && $projekt['creator'] !== null && $projekt['creator'] !== '') {
            $zusatz['ms.projekt_creator'] = (string)$projekt['creator'];
        }
        if (isset($projekt['cust']) && $projekt['cust'] !== null && $projekt['cust'] !== '') {
            $zusatz['ms.projekt_cust'] = (string)$projekt['cust'];
        }

        echo '<table class="fm-table" id="projekt-tabelle"><thead><tr>'
            . '<th>' . Layout::esc(\FM\Lang::t('site.spalte_zeitpunkt')) . '</th>'
            . '<th class="fm-col-groesse">' . Layout::esc(\FM\Lang::t('site.spalte_groesse')) . '</th>';
        foreach (array_keys($zusatz) as $schluessel) {
            echo '<th class="fm-col-zusatz">' . Layout::esc(\FM\Lang::t($schluessel)) . '</th>';
        }
        echo '<th data-nosort>' . Layout::esc(\FM\Lang::t('ms.projekt_spalte_ablage')) . '</th>';
        echo '<th data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_aktionen')) . '</th></tr></thead><tbody>' . "\n";
        echo '<tr>';
        echo '<td>' . Layout::zeit((int)$projekt['aktualisiert_at']) . '</td>';
        echo '<td class="fm-col-groesse fm-num">' . Layout::esc(Layout::groesse((int)$projekt['size'])) . '</td>';
        foreach ($zusatz as $wert) {
            echo '<td class="fm-col-zusatz">' . Layout::esc($wert) . '</td>';
        }
        echo '<td>' . self::ablageBadge($ablage, 'ms.projekt_ablage_unverschluesselt_titel') . '</td>';
        echo '<td>';
        if ($ablage === 'keine') {
            echo "\xe2\x80\x93</td></tr>\n</tbody></table>\n";
            return;
        }
        if ($ablage === 'verschluesselt') {
            echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer"'
                . TresorSchluessel::ausloeser('projekt-download.php', array('site' => $siteId, 'msno' => (string)$msno), $siegel, $siteId,
                    'tresordl.titel_programm', 'tresordl.knopf_herunterladen', array(self::$tresor['ort'], self::$tresor['geraet']))
                . ' aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '">' . Layout::iconSave() . '</button> ';
        } else {
            echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref) . '" '
                . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '">' . Layout::iconSave() . '</a> ';
        }
        echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref . '&sha256=1') . '" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_pruefsumme_herunterladen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_pruefsumme_herunterladen')) . '">' . Layout::iconHash() . '</a>';
        // Kopie nur mit Tresor: eigene Projektdateien liegen immer verschluesselt.
        if ($istAdmin && self::$tresor['aktiv']) {
            echo ' <form method="post" action="projekt-custom.php" style="display:inline">'
                . '<input type="hidden" name="aktion" value="kopie">'
                . '<input type="hidden" name="site" value="' . Layout::esc($siteId) . '">'
                . '<input type="hidden" name="msno" value="' . (string)$msno . '">'
                . '<input type="hidden" name="csrf" value="' . Layout::esc($csrf) . '">'
                . '<input type="hidden" name="tz_min" value="0" data-tz-offset>'
                . '<button type="submit" class="fm-btn-icon-aktion fm-btn-sekundaer" '
                . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_kopie_speichern')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_kopie_speichern')) . '">'
                . Layout::iconCopy() . '</button></form>';
        }
        echo '</td>';
        echo '</tr>' . "\n";
        echo '</tbody></table>' . "\n";
    }

    private static function customTabelleRendern(array $custom, string $siteId, int $msno, bool $istInhaber, string $csrf, int $eigeneNutzerId): void
    {
        echo '<h3 class="fm-projekt-abschnitt">' . Layout::esc(\FM\Lang::t('ms.projekt_custom_ueberschrift')) . '</h3>' . "\n";
        // Eigene Projektdateien nur mit Tresor (Spec 2026-10-20, 7): ohne
        // ihn eine feste blaue Box statt des Hochladens; aeltere,
        // unverschluesselte Dateien bleiben darunter erreichbar. Die Warnung
        // zum Masterpasswort (W1) steht seit 2026-10-21 nur im Handbuch
        // (Nutzerwunsch: zu viele Hinweisboxen).
        if (!self::$tresor['aktiv']) {
            echo '<div class="fm-banner fm-banner-info fm-banner-fest">' . Layout::esc(\FM\Lang::t('ms.projekt_custom_ohne_tresor'))
                . self::tresorVerweis($istInhaber) . '</div>' . "\n";
            if (empty($custom)) {
                return;
            }
        } else {
            echo '<button type="button" class="fm-btn fm-btn-sekundaer fm-projekt-hochladen-knopf" data-modal-oeffnen="fm-projekt-custom-upload-modal" '
                . 'data-upload-site="' . Layout::esc($siteId) . '" data-upload-msno="' . (string)$msno . '" data-checkin-fuer="">'
                . Layout::esc(\FM\Lang::t('ms.projekt_custom_hochladen')) . '</button>' . "\n";
        }

        if (empty($custom)) {
            echo '<p>' . Layout::esc(\FM\Lang::t('ms.projekt_custom_keine')) . '</p>' . "\n";
            return;
        }

        // Filterleiste + Suche (Nutzerwunsch 2026-09-14: "analog dem
        // &tab=backup") - dasselbe Markup und dasselbe initFilter() (fm.js)
        // wie Backups::rendern(), nur mit dem einen Feld, das hier ueberhaupt
        // Sinn ergibt: Status (frei/gesperrt). Ein Miniserver-Filter wie bei
        // Backups entfaellt - diese Tabelle ist bereits auf EIN Geraet
        // beschraenkt. Die Suche vergleicht gegen den gesamten sichtbaren
        // Zeilentext (Name/Firmware/Ersteller/Kunde/Bemerkung), auch wenn
        // einzelne Spalten ab 900px ausgeblendet sind - initFilter() liest
        // zeile.textContent, nicht nur das gerade Sichtbare.
        $statusOptionen = array(
            'frei'     => \FM\Lang::t('ms.projekt_custom_filter_frei'),
            'gesperrt' => \FM\Lang::t('ms.projekt_custom_filter_gesperrt'),
        );
        echo '<div class="fm-filter-block" data-filter-target="projekt-custom-tabelle">' . "\n";
        echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
        echo Meldungen::filterAuswahl(
            'status', \FM\Lang::t('ms.projekt_custom_filter_status'), $statusOptionen, \FM\Lang::t('common.alle')
        );
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '">' . Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">'
            . Layout::esc(\FM\Lang::t('site.filter_suche')) . '</span>' . "\n";
        echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
            . 'placeholder="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_filter_suche_platzhalter')) . '"></span></label>' . "\n";
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '">' . Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";

        // Zeitpunkt/Name/Groesse/Firmware/Ersteller/Kunde/Bemerkung/Aktionen -
        // anders als bei der automatischen Zeile (eine einzige, wo eine
        // fehlende Spalte einfach entfaellt) sind Firmware/Ersteller/Kunde/
        // Bemerkung hier FESTE Spalten: bei mehreren Zeilen kann nicht jede
        // Zeile eigene Spalten mitbringen, eine leere Zelle statt einer
        // fehlenden Spalte ist hier die richtige Form (Nutzerwunsch
        // 2026-09-13: "soll auch Firmware, Ersteller, Kunde zeigen wie oben").
        // fm-col-*-Klassen auf Kopf UND Zelle: dieselbe Grundlage, ueber die
        // die schmale-Bildschirme-Regeln weiter unten in fm.css (900px-
        // Bereich) einzelne Spalten ausblenden - Muster wie bei
        // #backups-tabelle/#nutzer-tabelle/#meldungen-tabelle. Bei FUENF
        // Aktions-Icons in der letzten Spalte ist dieses Risiko hier groesser
        // als anderswo.
        echo '<table class="fm-table" id="projekt-custom-tabelle"><thead><tr>'
            . '<th data-sort-dir="desc">' . Layout::esc(\FM\Lang::t('site.spalte_zeitpunkt')) . '</th>'
            . '<th>' . Layout::esc(\FM\Lang::t('ms.projekt_custom_spalte_name')) . '</th>'
            . '<th class="fm-col-groesse">' . Layout::esc(\FM\Lang::t('site.spalte_groesse')) . '</th>'
            . '<th class="fm-col-firmware">' . Layout::esc(\FM\Lang::t('ms.projekt_firmware')) . '</th>'
            . '<th class="fm-col-ersteller">' . Layout::esc(\FM\Lang::t('ms.projekt_creator')) . '</th>'
            . '<th class="fm-col-kunde">' . Layout::esc(\FM\Lang::t('ms.projekt_cust')) . '</th>'
            . '<th class="fm-col-bemerkung">' . Layout::esc(\FM\Lang::t('ms.projekt_custom_spalte_bemerkung')) . '</th>'
            . '<th class="fm-col-ablage" data-nosort>' . Layout::esc(\FM\Lang::t('ms.projekt_spalte_ablage')) . '</th>'
            . '<th data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_aktionen')) . '</th></tr></thead><tbody>' . "\n";

        foreach ($custom as $zeile) {
            $gesperrtVon = isset($zeile['ausgecheckt_von']) && $zeile['ausgecheckt_von'] !== null
                ? (int)$zeile['ausgecheckt_von'] : null;
            $gesperrt = $gesperrtVon !== null;
            $vonMirGesperrt = $gesperrt && $eigeneNutzerId > 0 && $gesperrtVon === $eigeneNutzerId;

            $zeilenKlasse = $gesperrt ? ' class="fm-projekt-custom-gesperrt"' : '';
            // Nur ein Hover-Hinweis, seit die Spalte "Status" durch die
            // Zeilenfarbe ersetzt wurde; die Zeit in Ortszeit ueber
            // Layout::zeitTitel().
            $titelAttr = $gesperrt
                ? Layout::zeitTitel(\FM\Lang::t('ms.projekt_custom_gesperrt_hinweis',
                    (string)$zeile['ausgecheckt_email'], '{zeit}'), (int)$zeile['ausgecheckt_at'])
                : '';

            echo '<tr' . $zeilenKlasse . $titelAttr
                . ' data-status="' . ($gesperrt ? 'gesperrt' : 'frei') . '"'
                . ' data-projekt-custom-id="' . Layout::esc((string)$zeile['id']) . '">';
            echo '<td>' . Layout::zeit((int)$zeile['aktualisiert_at']) . '</td>';
            echo '<td>' . Layout::esc((string)$zeile['anzeigename']) . '</td>';
            echo '<td class="fm-col-groesse fm-num">' . Layout::esc(Layout::groesse((int)$zeile['size'])) . '</td>';
            echo '<td class="fm-col-firmware">' . (isset($zeile['config_version']) && $zeile['config_version'] !== null
                ? Layout::esc((string)$zeile['config_version']) : '') . '</td>';
            echo '<td class="fm-col-ersteller">' . (isset($zeile['creator']) && $zeile['creator'] !== null
                ? Layout::esc((string)$zeile['creator']) : '') . '</td>';
            echo '<td class="fm-col-kunde">' . (isset($zeile['cust']) && $zeile['cust'] !== null
                ? Layout::esc((string)$zeile['cust']) : '') . '</td>';
            echo '<td class="fm-col-bemerkung">' . (isset($zeile['bemerkung']) && $zeile['bemerkung'] !== null
                ? Layout::esc((string)$zeile['bemerkung']) : '') . '</td>';
            $siegel = isset($zeile['schluessel_tresor']) && $zeile['schluessel_tresor'] !== null ? (string)$zeile['schluessel_tresor'] : '';
            echo '<td class="fm-col-ablage">' . self::ablageBadge($siegel !== '' ? 'verschluesselt' : 'altbestand',
                'ms.projekt_custom_ablage_unverschluesselt_titel') . '</td>';
            echo '<td>';
            self::customAktionenRendern(
                (string)$zeile['id'], $siteId, $msno, $gesperrt, $vonMirGesperrt, $istInhaber, $csrf,
                (string)$zeile['anzeigename'], isset($zeile['bemerkung']) ? (string)$zeile['bemerkung'] : '',
                isset($zeile['ausgecheckt_at']) ? (int)$zeile['ausgecheckt_at'] : 0,
                isset($zeile['ausgecheckt_email']) ? (string)$zeile['ausgecheckt_email'] : '',
                $siegel
            );
            echo '</td>';
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
    }

    private static function customAktionenRendern(
        string $id, string $siteId, int $msno, bool $gesperrt, bool $vonMirGesperrt, bool $istInhaber, string $csrf,
        string $anzeigename, string $bemerkung, int $ausgechecktAt = 0, string $ausgechecktEmail = '', string $siegel = ''
    ): void {
        $untertitel = array(self::$tresor['ort'], $anzeigename);
        $verstecktFelder = '<input type="hidden" name="id" value="' . Layout::esc($id) . '">'
            . '<input type="hidden" name="site" value="' . Layout::esc($siteId) . '">'
            . '<input type="hidden" name="msno" value="' . (string)$msno . '">'
            . '<input type="hidden" name="csrf" value="' . Layout::esc($csrf) . '">';

        // Reihenfolge der Symbole (Nutzerwunsch 2026-09-13): Ein-/Auschecken,
        // Download, Hash, Loeschen, Bearbeiten - Entsperren haengt sich fuer
        // den Inhaber ganz hinten an.
        //
        // Zwei sich gegenseitig ausschliessende Knopf-Gruppen fuer Slot 1
        // (Nutzerwunsch: "Auschecken/Einchecken soll EIN Button sein, je
        // nach Zustand"): .fm-pc-frei (Auschecken) und .fm-pc-gesperrt-ich
        // (Einchecken+Zurueckziehen). Die Klasse fm-pc-frei traegt AUCH der
        // Loeschen-Knopf in Slot 4, obwohl er visuell an anderer Stelle
        // steht - ein erfolgreiches Auschecken (fm-projekt-custom.js) blendet
        // ALLE Elemente mit dieser Klasse in der Zeile zugleich aus, ohne
        // dass die Seite neu laden muss (Nutzerwunsch: "soll sich das
        // Formular direkt aktualisieren"). Fuer eine Datei, die schon BEIM
        // Laden gesperrt ist (durch mich ODER durch jemand anderen), gibt es
        // keinen LIVE-Uebergang zurueck zu "frei" (Einchecken/Zurueckziehen/
        // Entsperren laden die Seite ohnehin neu) - die fm-pc-frei-Elemente
        // werden dort deshalb gar nicht erst ausgegeben.
        if (!$gesperrt) {
            echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer fm-pc-frei fm-pc-auschecken-knopf" '
                . 'data-projekt-custom-id="' . Layout::esc($id) . '" data-projekt-custom-site="' . Layout::esc($siteId) . '" '
                . 'data-projekt-custom-msno="' . (string)$msno . '" data-projekt-custom-csrf="' . Layout::esc($csrf) . '" '
                . ($siegel !== '' ? TresorSchluessel::siegelAttr($siegel, $siteId, 'tresordl.titel_auschecken', 'tresordl.knopf_auschecken', $untertitel) . ' ' : '')
                . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_auschecken')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_auschecken')) . '">'
                . Layout::iconDownload() . '</button> ';
            echo '<span class="fm-pc-gesperrt-ich" hidden>';
            self::einCheckenKnopfRendern($id, $siteId, $msno, $anzeigename, 0, '');
            echo ' ';
            self::zurueckziehenFormularRendern($verstecktFelder);
            echo '</span> ';
        } elseif ($vonMirGesperrt) {
            echo '<span class="fm-pc-gesperrt-ich">';
            self::einCheckenKnopfRendern($id, $siteId, $msno, $anzeigename, $ausgechecktAt, $ausgechecktEmail);
            echo ' ';
            self::zurueckziehenFormularRendern($verstecktFelder);
            echo '</span> ';
        }
        // gesperrt durch jemand anderen: weder Auschecken noch
        // Einchecken/Zurueckziehen - nur Download/Hash/Bearbeiten und, fuer
        // den Inhaber, Entsperren.

        $downloadHref = 'projekt-custom-download.php?' . http_build_query(array('site' => $siteId, 'id' => $id));
        if ($siegel !== '') {
            echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer"'
                . TresorSchluessel::ausloeser('projekt-custom-download.php', array('site' => $siteId, 'id' => $id), $siegel, $siteId,
                    'tresordl.titel_datei', 'tresordl.knopf_herunterladen', $untertitel)
                . ' aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '">' . Layout::iconSave() . '</button> ';
        } else {
            echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref) . '" '
                . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '">' . Layout::iconSave() . '</a> ';
        }
        echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref . '&sha256=1') . '" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_pruefsumme_herunterladen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_pruefsumme_herunterladen')) . '">' . Layout::iconHash() . '</a> ';

        if (!$gesperrt) {
            // Sicherheitsabfrage per Popup statt direktem Absenden
            // (Nutzerwunsch: "so wie beim Loeschen eines Miniservers") -
            // dasselbe data-Attribut-Muster wie data-ms-loeschen (site.php),
            // verdrahtet in fm-projekt-custom.js::initProjektCustom(). Das
            // eigentliche Formular liegt im Popup selbst (miniserver.php,
            // ms_projekt_custom_popups_rendern()).
            echo '<button type="button" class="fm-btn-icon-aktion fm-btn-loeschen fm-pc-frei" data-projekt-custom-loeschen '
                . 'data-projekt-custom-id="' . Layout::esc($id) . '" '
                . 'data-projekt-custom-name="' . Layout::esc($anzeigename) . '" '
                . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_loeschen')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_loeschen')) . '">'
                . Layout::iconTrash() . '</button> ';
        }

        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer fm-pc-bearbeiten-knopf" data-projekt-custom-bearbeiten '
            . 'data-projekt-custom-id="' . Layout::esc($id) . '" '
            . 'data-projekt-custom-name="' . Layout::esc($anzeigename) . '" '
            . 'data-projekt-custom-bemerkung="' . Layout::esc($bemerkung) . '" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_bearbeiten')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_bearbeiten')) . '">'
            . Layout::iconEdit() . '</button>';

        if ($gesperrt && !$vonMirGesperrt && $istInhaber) {
            echo ' <form method="post" action="projekt-custom.php" style="display:inline">'
                . $verstecktFelder . '<input type="hidden" name="aktion" value="entsperren">'
                . '<button type="submit" class="fm-btn-icon-aktion fm-btn-sekundaer" '
                . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_entsperren')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_entsperren')) . '">'
                . Layout::iconUnlock() . '</button></form>';
        }
    }

    /**
     * Name, Zeitpunkt und Adresse des Auscheckens reisen fuer die Karte der
     * Bezugsdatei im Upload-Popup mit (Popup-Redesign); 0/'' = unbekannt
     * (gerade erst im Browser ausgecheckt, ohne Neuladen).
     */
    private static function einCheckenKnopfRendern(string $id, string $siteId, int $msno, string $name = '', int $at = 0, string $email = ''): void
    {
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-modal-oeffnen="fm-projekt-custom-upload-modal" '
            . 'data-upload-site="' . Layout::esc($siteId) . '" data-upload-msno="' . (string)$msno . '" '
            . 'data-checkin-fuer="' . Layout::esc($id) . '" '
            . 'data-checkin-name="' . Layout::esc($name) . '" data-checkin-at="' . ($at > 0 ? (string)$at : '') . '" '
            . 'data-checkin-email="' . Layout::esc($email) . '" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_einchecken')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_einchecken')) . '">'
            . Layout::iconUpload() . '</button>';
    }

    private static function zurueckziehenFormularRendern(string $verstecktFelder): void
    {
        echo '<form method="post" action="projekt-custom.php" style="display:inline">'
            . $verstecktFelder . '<input type="hidden" name="aktion" value="zurueckziehen">'
            . '<button type="submit" class="fm-btn-icon-aktion fm-btn-sekundaer" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_zurueckziehen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_zurueckziehen')) . '">'
            . Layout::iconUndo() . '</button></form>';
    }
}
