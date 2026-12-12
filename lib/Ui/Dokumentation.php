<?php
// Reiter "Dokumentation" - erzeugt Markdown/HTML aus FM\Projektmodell.
// Siehe docs/superpowers/specs/2026-09-13-dokumentation-phase1-design.md.
//
// HINWEIS: Der Inhalt der erzeugten Dokumente (alsMarkdown()/alsHtml()/
// alsHtmlStandalone() - Ueberschriften wie "Uebersicht"/"Hardware"/"KNX-
// Gruppenadressen") war urspruenglich ABSICHTLICH fest auf Deutsch kodiert,
// analog einem Vorbild-LoxBerry-Plugin (LoxTools), das seinen Bericht
// ebenfalls einsprachig Deutsch erzeugt. Seit Nutzerwunsch 2026-09-15 ("die
// ganze dokumentation soll multilingual sein, keine festen strings in
// deutsch") ist das aufgehoben: JEDE feste Zeichenkette hier laeuft ueber
// FM\Lang::t() mit dem Schluesselpraefix "doku.*" (server/lang/de.ini +
// en.ini), genau wie der Rest der Partner-UI. Lang::t() liest die aktuelle
// Sprache anhand des fm_lang-Cookies - dasselbe Cookie gilt fuer die
// eingebettete Live-Vorschau UND fuer die Downloads (dokumentation.php),
// weil der Download ueber ein normales <form>-GET derselben Seite ausgeloest
// wird und das Cookie automatisch mitschickt. Nur die Rohdaten aus der
// .Loxone-Datei selbst (Titel, Nutzernamen, Geraetebezeichnungen etc.)
// bleiben unuebersetzt - das ist Anlageninhalt, keine Oberflaechen-Sprache.
declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/TresorSchluessel.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Rollen.php';
require_once __DIR__ . '/../BackupStore.php';
require_once __DIR__ . '/../Projektmodell.php';
require_once __DIR__ . '/../Version.php';

final class Dokumentation
{
    /**
     * Zuordnung Hardware-XML-Typ -> SVG-Dateiname unter server/icons/
     * (Phase 4: SVG-Anschlussskizzen). Ausschliesslich nach dem
     * strukturellen XML-Typ, NIE nach dem frei vom Kunden vergebenen
     * Title-Text (Nutzerentscheidung 2026-09-16, Befund: zwei AudioServer-
     * Knoten in Test_Alle_Extensions.Loxone mit demselben Typ, aber
     * unterschiedlichem, teils irrefuehrendem Title). Ein fehlender
     * Schluessel zeigt schlicht kein Bild, kein Platzhalter, kein Fehler.
     * Waechst mit, sobald weitere SVGs vorliegen.
     */
    private const HARDWARE_BILD = array(
        'LoxDIMM'          => 'hardware-loxdimm.svg',
        'LoxAIR'           => 'hardware-loxair.svg',
        'LoxTree'          => 'hardware-loxtree.svg',
        'Comm1wire'        => 'hardware-comm1wire.svg',
        'LoxAinV2'         => 'hardware-loxainv2.svg',
        'LoxAout'          => 'hardware-loxaout.svg',
        'LoxDali'          => 'hardware-loxdali.svg',
        'LoxDigin'         => 'hardware-loxdigin.svg',
        'CommDMX'          => 'hardware-commdmx.svg',
        'LoxOCEAN'         => 'hardware-loxocean.svg',
        'LoxInternorm'     => 'hardware-loxinternorm.svg',
        'LoxKnx'           => 'hardware-loxknx.svg',
        'MBusExtension'    => 'hardware-mbusextension.svg',
        'LoxREL'           => 'hardware-loxrel.svg',
        'SchuecoExtension' => 'hardware-schuecoextension.svg',
        // LoxMORE = generische "Extension (Erweiterungsmodul)" (Nutzerbeleg
        // 2026-09-16: "ich habe noch eine weitere extension gezeichnet ...
        // das sin die 'Extension (Erweiterungsmodul)'"; XML-Beleg an
        // Test_Alle_Extensions.Loxone: Type="LoxMORE" Title="Extension",
        // 3 Instanzen, keine mit IDev="true").
        'LoxMORE'          => 'hardware-loxmore.svg',
        // Comm232/Comm485/LoxAIRDevice/AudioServer NICHT hier - fuer diese
        // vier Typen gibt es je mehr als ein reales Geraet unter demselben
        // XML-Typ (Nutzerbeleg 2026-09-16, Screenshots aus Loxone Config:
        // "Froeling Extension" und "RS232 Extension" sind beide
        // Type="Comm232", aber Loxone Config selbst zeigt sie als
        // unterschiedlichen "Geraetetyp" an; AudioServer: Nutzerbeleg
        // 2026-09-17, der in den Miniserver Compact eingebaute Audioserver
        // muss dessen Bild zeigen, nicht das eigene). Eigene Zuordnung ueber
        // ein zweites Merkmal, siehe COMM232_BILD/COMM485_BILD/
        // LOXAIRDEVICE_BILD/AUDIOSERVER_BILD_STANDALONE und
        // hardwareBildDatei().
    );

    /**
     * Comm232-Geraete, unterschieden ueber das rohe Protocol-Attribut
     * (FM\Projektmodell::baueHardwareEintrag()s 'protokoll'-Feld) statt
     * ueber den Type allein - siehe HARDWARE_BILD-Kommentar. Protocol="3"
     * ist Froeling (Nutzerbeleg an Test_Alle_Extensions.Loxone); eine
     * gewoehnliche RS232 Extension traegt gar kein Protocol-Attribut.
     */
    private const COMM232_BILD = array('3' => 'hardware-comm232-froeling.svg');
    private const COMM232_BILD_STANDARD = 'hardware-comm232.svg';

    /**
     * Comm485-Geraete - dieselbe Protocol-basierte Unterscheidung wie
     * Comm232. Protocol="3" ist hier die hardwarebasierte Modbus-Extension
     * (physischer RS485-Anschluss, zu unterscheiden von den rein
     * netzwerkbasierten ModbusServer-Knoten aus sammleModbus() - diese
     * bleiben unveraendert ohne Bild, siehe Umsetzungsnotiz). Eine
     * gewoehnliche RS485/IR-Extension traegt kein Protocol-Attribut und
     * bekommt deshalb dasselbe generische Bild.
     */
    private const COMM485_BILD = array('3' => 'hardware-comm485-modbus.svg');
    private const COMM485_BILD_STANDARD = 'hardware-comm485.svg';

    /**
     * LoxAIRDevice-Geraete (Funkgeraete an einer Air Base Extension oder
     * direkt an einem Miniserver Compact), unterschieden ueber das rohe
     * TId-Attribut (Nutzerbeleg an Test_Alle_Extensions.Loxone:
     * TId="MultiExtensionAir" fuer die Multi Extension Air, TId="NanoIO"
     * fuer die Nano IO Air - fuer Letztere liegt noch keine Zeichnung vor).
     */
    private const LOXAIRDEVICE_BILD = array('MultiExtensionAir' => 'hardware-loxairdevice-multiext.svg');

    /**
     * Eigenstaendiger (nicht in einen Miniserver Compact eingebauter)
     * Audioserver - SubType="1" (siehe FM\Projektmodell::baueHardwareEintrag()
     * 'subtyp'-Feld-Kommentar). Der eingebaute Fall (SubType="1025") zeigt
     * stattdessen das Miniserver-Compact-Bild, siehe hardwareBildDatei().
     */
    private const AUDIOSERVER_BILD_STANDALONE = 'hardware-audioserver.svg';

    /**
     * Zuordnung Miniserver-Modell-Label (FM\Projektmodell::
     * miniserverModellLabel()) -> SVG-Dateiname. Beide Go-Varianten teilen
     * sich dieselbe Zeichnung (Nutzerbeleg 2026-09-16: nur eine Datei
     * geliefert, "Miniserver Go" ohne Generationstrennung in der Zeichnung
     * selbst unterscheidbar) - Layout::assetSvgRoh() liefert fuer eine
     * fehlende Datei ohnehin '', bildHtml() zeigt dann kein Bild, genau
     * wie bei einem fehlenden Tabelleneintrag.
     */
    private const MINISERVER_BILD = array(
        'Miniserver Gen. 1'    => 'miniserver-gen1.svg',
        'Miniserver Go Gen. 1' => 'miniserver-go.svg',
        'Miniserver Gen. 2'    => 'miniserver-gen2.svg',
        'Miniserver Go Gen. 2' => 'miniserver-go.svg',
        'Miniserver Compact'   => 'miniserver-compact.svg',
    );

    /**
     * Oeffentlich (anders als die uebrigen Bild-Helfer hier), weil
     * DokumentationPdf::deckblatt() dieselbe Zuordnung fuer das Titelbild
     * braucht (siehe Global Constraints im Umsetzungsplan zu Phase 4).
     */
    public static function bildFuerMiniserverModell(string $modellLabel): ?string
    {
        return self::MINISERVER_BILD[$modellLabel] ?? null;
    }

    /**
     * Anzeigename fuer einen im Projekt vorkommenden Hardwaretyp - uebersetzt
     * ueber den Lang-Schluessel "doku.hw_<Typ>" (Nutzerwunsch 2026-09-15:
     * "die ganze dokumentation soll multilingual sein, keine festen strings
     * in deutsch"). Ein unbekannter Typ (kein Schluessel in lang/*.ini)
     * zeigt weiterhin seinen Rohnamen, wie zuvor die array-Vorgabe ?? $typ -
     * Lang::t() liefert bei einem fehlenden Schluessel den Schluessel selbst
     * zurueck, das wird hier erkannt und durch den Rohnamen ersetzt.
     */
    public static function hardwareLabel(string $typ): string
    {
        $schluessel = 'doku.hw_' . $typ;
        $text = \FM\Lang::t($schluessel);
        return $text !== $schluessel ? $text : $typ;
    }

    /** Siehe hardwareLabel() - dieselbe Fallback-Logik fuer "doku.ausgang_<Art>". */
    public static function ausgangArtLabel(string $art): string
    {
        $schluessel = 'doku.ausgang_' . $art;
        $text = \FM\Lang::t($schluessel);
        return $text !== $schluessel ? $text : $art;
    }

    /**
     * Klartext-Name des KNX-Datenpunkttyps einer Gruppenadresse (Nutzerwunsch
     * 2026-09-16, Kundenmail per Screenshot: "Type" im Loxone-Config-
     * Eigenschaftsfenster eines KNX-Aktors/Sensors). $eibType ist der rohe
     * EIBType-Attributwert aus FM\Projektmodell ("0".."9" oder null, wenn
     * das Attribut in der .Loxone-Datei fehlt).
     *
     * Fehlendes Attribut => Index "0" (Schalten/Tasten EIS1/DPT1), NICHT
     * "kein Typ bekannt" - das war bis 2026-09-17 anders (siehe Git-
     * Historie) und fuehrte zu genau der Kundenbeschwerde, die diese
     * Aenderung ausloeste: "in der Spalte Typ fehlen viele Eintraege. Der
     * Typ Schalten/Tasten fehlt z.B. komplett." Beleg an loxforum.Loxone:
     * 67 von 135 EIBactor/EIBsensor-Knoten tragen KEIN EIBType-Attribut,
     * und praktisch jeder davon ist am Titel erkennbar binaer -
     * Schaltausgaenge ("... SA"), Schaltstatus ("... SSA"), Fensterkontakte
     * ("Fenster ..."), "Riegelkontakt", "Türöffner ...". Deckt sich mit
     * Loxones eigenem KNX-Importwerkzeug (kreuzers.home.dic.at): "Bei einer
     * Datenlaenge von 1 Bit wird automatisch EIS 1 (Schalten/Tasten) als
     * Loxone-Datentyp gesetzt" - Loxone Config schreibt den Vorgabewert
     * schlicht nicht explizit ins XML. Eine Handvoll abweichender Titel
     * ("... Wert dimmen" ohne EIBType, obwohl dieselbe Adresse andernorts
     * MIT EIBType="5" auftaucht) sind vermutlich verwaiste Altdatensaetze
     * aus wiederholtem Bearbeiten des echten Kundenprojekts - eine
     * plausible Vorgabe fuer alle ist der Beschwerde und dem Befund
     * trotzdem naeher als ein durchgaengig leeres Feld.
     *
     * Ein unbekannter, in lang/*.ini nicht hinterlegter Index (z.B. ein
     * kuenftiger, hier noch nicht bekannter Loxone-Config-Typ) zeigt seinen
     * Rohwert statt zu verschwinden - dieselbe Fallback-Logik wie
     * hardwareLabel()/ausgangArtLabel().
     */
    public static function eibTypLabel(?string $eibType): string
    {
        if ($eibType === null) {
            $eibType = '0';
        }
        $schluessel = 'doku.eibtyp_' . $eibType;
        $text = \FM\Lang::t($schluessel);
        return $text !== $schluessel ? $text : $eibType;
    }

    /** Markdown-Tabellenzelle: "|" bricht die Tabelle, Zeilenumbrueche ebenso - beides durch ein Leerzeichen ersetzen. */
    private static function mdZelle($wert): string
    {
        return str_replace(array('|', "\r\n", "\r", "\n"), array('\\|', ' ', ' ', ' '), (string)$wert);
    }

    /**
     * Markdown-Entsprechung von "Courier-Schrift" (Nutzerwunsch 2026-09-15:
     * lange Adressen sollen in Courier stehen) - Inline-Code-Backticks statt
     * einer HTML-Klasse, wie es fuer reinen Markdown-Text ueblich ist. Ein
     * hartes Umbrechen ist im Markdown-Rohtext nicht sinnvoll (reiner Text
     * ohne Layout-Kontrolle, der jeweilige Betrachter bricht ohnehin um) -
     * das eigentliche "laeuft aus der Seite" betrifft nur die HTML-Ansicht.
     */
    private static function mdCode($wert): string
    {
        return '`' . self::mdZelle($wert) . '`';
    }

    /**
     * HTML-Entsprechung von "Courier-Schrift + hart umbrechen" fuer lange
     * Adressen (Nutzerwunsch 2026-09-15: "die Adresse kann sehr lang sein,
     * breche sie hart um ... in Courier Schriftart").
     */
    private static function htmlAdresse(string $wert): string
    {
        return '<span class="dk-mono">' . Layout::esc($wert) . '</span>';
    }

    /**
     * Klammerzusatz "(Reihe X, Platz Y)" fuer die Schaltschrank-Zeile - nur die
     * tatsaechlich vorhandenen der beiden Zahlen, kein Klammerpaar bei keiner von beiden.
     * Liefert reinen Text (auch fuer HTML), Aufrufer escaped bei Bedarf selbst.
     */
    public static function schaltschrankZusatz(array $hw): string
    {
        $teile = array();
        if ($hw['schaltschrank_reihe'] !== null) {
            $teile[] = \FM\Lang::t('doku.feld_reihe') . ' ' . (int)$hw['schaltschrank_reihe'];
        }
        if ($hw['schaltschrank_position'] !== null) {
            $teile[] = \FM\Lang::t('doku.feld_platz') . ' ' . (int)$hw['schaltschrank_position'];
        }
        return $teile === array() ? '' : ' (' . implode(', ', $teile) . ')';
    }

    /**
     * $partnerName: Name des Systemintegrators aus fm_partner.name
     * (Nutzerwunsch 2026-09-15: "EFH – ElbAutomation Anlagendokumentation" -
     * der eigene Firmenname soll auf jedem erzeugten Dokument stehen,
     * unabhaengig davon, was im Creator-Feld der jeweiligen .Loxone-Datei
     * steht). Leerer String laesst die Ueberschrift wie zuvor.
     */
    public static function alsMarkdown(array $modell, array $optionen, string $partnerName): string
    {
        $k = $modell['kopf'];
        $titel = ($k['titel'] !== null && $k['titel'] !== '') ? $k['titel'] : \FM\Lang::t('doku.titel_fallback');
        $dokuTitel = trim($partnerName . ' ' . \FM\Lang::t('doku.anlagendokumentation'));
        $s = '# ' . $titel . " \xe2\x80\x93 " . $dokuTitel . "\n\n";
        if ($k['ersteller'] !== null) { $s .= \FM\Lang::t('doku.feld_ersteller') . ': ' . $k['ersteller'] . "  \n"; }
        if ($k['kunde'] !== null) { $s .= \FM\Lang::t('doku.feld_kunde') . ': ' . $k['kunde'] . "  \n"; }
        if ($k['firmware_ziel'] !== null) { $s .= \FM\Lang::t('doku.feld_firmware') . ': ' . $k['firmware_ziel'] . "  \n"; }
        if ($k['datum'] !== null) { $s .= \FM\Lang::t('doku.feld_programmdatum') . ': ' . $k['datum'] . "  \n"; }
        if ($k['ort'] !== null) { $s .= \FM\Lang::t('doku.feld_ort') . ': ' . $k['ort'] . "  \n"; }

        $s .= "\n## " . \FM\Lang::t('doku.ueberschrift_uebersicht') . "\n\n"
            . '- ' . \FM\Lang::t('doku.uebersicht_raeume') . ': ' . count($modell['raeume']) . "\n"
            . '- ' . \FM\Lang::t('doku.uebersicht_kategorien') . ': ' . count($modell['kategorien']) . "\n"
            . '- ' . \FM\Lang::t('doku.uebersicht_hardware_anlagenweit') . ': ' . count($modell['hardware_anlagenweit']) . "\n"
            . '- ' . \FM\Lang::t('doku.uebersicht_nutzer') . ': ' . count($modell['nutzer']) . "\n"
            . '- ' . \FM\Lang::t('doku.uebersicht_objekte') . ': ' . count($modell['objekte']) . "\n"
            . '- ' . \FM\Lang::t('doku.uebersicht_miniserver') . ': ' . count($modell['miniserver']) . "\n\n";

        if (!empty($optionen['hardware']) && !empty($modell['hardware_anlagenweit'])) {
            $s .= '## ' . \FM\Lang::t('doku.uebersicht_hardware_anlagenweit') . "\n\n"
                . self::hardwareEintraegeAlsMarkdown($modell['hardware_anlagenweit'], '###');
        }

        $s .= self::nutzerAlsMarkdown($modell['nutzer'], $modell['nutzergruppen']);

        foreach ($modell['miniserver'] as $ms) {
            $s .= self::miniserverAlsMarkdown($ms, $optionen);
        }

        // Objekte sind anlagenweit, NICHT je Miniserver (Nutzerbeleg
        // 2026-09-15: Funktionsbausteine wie Memory/PushButton/DayTimer
        // liegen strukturell ausserhalb jedes LoxLIVE - siehe
        // FM\Projektmodell::ausDatei(). Deshalb EIN gemeinsamer Abschnitt
        // am Ende, statt eines je-Miniserver-Unterkapitels wie zuvor.
        $s .= self::objekteAlsMarkdown($modell['objekte'], $optionen);
        return $s;
    }

    /**
     * Nutzerwunsch 2026-09-15: "Schaue in der .loxone nach, ob hier auch
     * Informationen zu Nutzern, deren Rolle (Administrator), Gruppen etc.
     * vorliegen. Diese sollen auch aufgefuehrt werden." Siehe FM\Projektmodell
     * ::sammleNutzer() fuer die Datenquelle und die bewussten Grenzen (kein
     * RightGroup/Permission).
     */
    private static function nutzerAlsMarkdown(array $nutzer, array $nutzergruppen): string
    {
        if (empty($nutzer) && empty($nutzergruppen)) {
            return '';
        }
        $s = '## ' . \FM\Lang::t('doku.uebersicht_nutzer') . "\n\n";
        if (!empty($nutzer)) {
            $s .= '| ' . \FM\Lang::t('doku.sp_name') . ' | ' . \FM\Lang::t('doku.sp_rolle') . ' | '
                . \FM\Lang::t('doku.sp_gruppen') . ' | ' . \FM\Lang::t('doku.sp_email') . ' | '
                . \FM\Lang::t('doku.sp_telefon') . " |\n| --- | --- | --- | --- | --- |\n";
            foreach ($nutzer as $n) {
                $s .= '| ' . self::mdZelle($n['name']) . ' | ' . self::mdZelle($n['rolle']) . ' | '
                    . self::mdZelle(implode(', ', $n['gruppen'])) . ' | ' . self::mdZelle($n['email'] ?? '') . ' | '
                    . self::mdZelle($n['telefon'] ?? '') . " |\n";
            }
            $s .= "\n";
        }
        if (!empty($nutzergruppen)) {
            $s .= '### ' . \FM\Lang::t('doku.ueberschrift_nutzergruppen') . "\n\n"
                . '| ' . \FM\Lang::t('doku.sp_gruppe') . ' | ' . \FM\Lang::t('doku.sp_vollzugriff') . ' | '
                . \FM\Lang::t('doku.sp_mitglieder') . " |\n| --- | --- | --- |\n";
            foreach ($nutzergruppen as $g) {
                $s .= '| ' . self::mdZelle($g['name']) . ' | '
                    . ($g['vollzugriff'] ? \FM\Lang::t('doku.ja') : \FM\Lang::t('doku.nein')) . ' | '
                    . self::mdZelle(implode(', ', $g['mitglieder'])) . " |\n";
            }
            $s .= "\n";
        }
        return $s;
    }

    /**
     * Rendert eine Liste von Hardware-Eintraegen (siehe FM\Projektmodell::
     * baueHardwareEintrag()) - gemeinsam genutzt fuer die je-Miniserver-
     * Hardware ($ueberschrift='####') UND die anlagenweite Hardware
     * ($ueberschrift='###', eine Ebene hoeher, weil es dort kein
     * umschliessendes "Hardware"-Unterkapitel gibt).
     */
    private static function hardwareEintraegeAlsMarkdown(array $hardware, string $ueberschrift): string
    {
        $s = '';
        foreach ($hardware as $hw) {
            $s .= $ueberschrift . ' ' . $hw['titel'] . ' (' . self::hardwareLabel($hw['typ']) . ")\n\n";
            if ($hw['serial'] !== null) { $s .= '- ' . \FM\Lang::t('doku.feld_seriennummer') . ': ' . $hw['serial'] . "\n"; }
            if (!empty($hw['firmware'])) { $s .= '- ' . \FM\Lang::t('doku.feld_firmware') . ': ' . $hw['firmware'] . "\n"; }
            if (!empty($hw['hwversion'])) { $s .= '- ' . \FM\Lang::t('doku.feld_hardware_version') . ': ' . $hw['hwversion'] . "\n"; }
            if (!empty($hw['adresse'])) { $s .= '- ' . \FM\Lang::t('doku.feld_adresse') . ': ' . self::mdCode($hw['adresse']) . "\n"; }
            foreach (($hw['details'] ?? array()) as $label => $wert) {
                $s .= '- ' . $label . ': ' . self::mdCode($wert) . "\n";
            }
            if ($hw['schaltschrank'] !== null) {
                $s .= '- ' . \FM\Lang::t('doku.feld_schaltschrank') . ': ' . $hw['schaltschrank'] . self::schaltschrankZusatz($hw) . "\n";
            }
            $s .= "\n";
            if (!empty($hw['anschluesse'])) {
                $s .= '| ' . \FM\Lang::t('doku.sp_anschluss') . ' | ' . \FM\Lang::t('doku.sp_art') . ' | '
                    . \FM\Lang::t('doku.sp_bezeichnung') . ' | ' . \FM\Lang::t('doku.sp_beschreibung') . ' | '
                    . \FM\Lang::t('doku.sp_raum') . ' | ' . \FM\Lang::t('doku.sp_kategorie') . " |\n| --- | --- | --- | --- | --- | --- |\n";
                foreach ($hw['anschluesse'] as $a) {
                    $s .= '| ' . self::mdZelle($a['iname']) . ' | ' . self::mdZelle($a['art']) . ' | '
                        . self::mdZelle($a['titel']) . ' | ' . self::mdZelle($a['beschreibung'] ?? '') . ' | '
                        . self::mdZelle($a['raum'] ?? '') . ' | ' . self::mdZelle($a['kategorie'] ?? '') . " |\n";
                }
                $s .= "\n";
            }
            if (!empty($hw['geraete'])) {
                $s .= '| ' . \FM\Lang::t('doku.sp_geraet') . ' | ' . \FM\Lang::t('doku.feld_seriennummer') . ' | '
                    . \FM\Lang::t('doku.sp_raum') . ' | ' . \FM\Lang::t('doku.sp_kategorie') . " |\n| --- | --- | --- | --- |\n";
                foreach ($hw['geraete'] as $g) {
                    $s .= '| ' . self::mdZelle($g['titel']) . ' | ' . self::mdZelle($g['seriennummer'] ?? '') . ' | '
                        . self::mdZelle($g['raum'] ?? '') . ' | ' . self::mdZelle($g['kategorie'] ?? '') . " |\n";
                }
                $s .= "\n";
            }
            // KNX-Gruppenadressen gehoeren zu IHRER KNX-Erweiterung, nicht in
            // ein separates, vom Hardware-Baum getrenntes Kapitel
            // (Nutzerwunsch 2026-09-15: "es muss immer der Bezug zu einer
            // Hardware Extension eingehalten werden"). Typ/Raum/Kategorie
            // (Nutzerwunsch 2026-09-16, Kundenmail: "Typ" - der KNX-
            // Datenpunkttyp - "haette den meisten Nutzen, dann Raum, dann
            // Kategorie" - Spaltenreihenfolge entspricht dieser Prioritaet).
            if (!empty($hw['gruppenadressen'])) {
                $s .= '| ' . \FM\Lang::t('doku.feld_adresse') . ' | ' . \FM\Lang::t('doku.sp_bezeichnung') . ' | '
                    . \FM\Lang::t('doku.sp_richtung') . ' | ' . \FM\Lang::t('doku.sp_typ') . ' | '
                    . \FM\Lang::t('doku.sp_raum') . ' | ' . \FM\Lang::t('doku.sp_kategorie') . " |\n| --- | --- | --- | --- | --- | --- |\n";
                foreach ($hw['gruppenadressen'] as $g) {
                    $s .= '| ' . self::mdZelle($g['adresse']) . ' | ' . self::mdZelle($g['titel']) . ' | ' . self::mdZelle($g['richtung']) . ' | '
                        . self::mdZelle(self::eibTypLabel($g['eib_typ'] ?? null)) . ' | '
                        . self::mdZelle($g['raum'] ?? '') . ' | ' . self::mdZelle($g['kategorie'] ?? '') . " |\n";
                }
                $s .= "\n";
            }
        }
        return $s;
    }

    /**
     * Ein Miniserver mit seiner Hardware (Nutzerwunsch 2026-09-15, Loxone
     * Client/Gateway-Konfiguration: "jeder Miniserver soll mit seiner
     * Hardware ... getrennt aufgelistet werden. Der Reihe nach durch.").
     * IMMER als eigener Abschnitt gerendert, auch wenn es nur einen
     * Miniserver gibt - kein Sonderfall Single/Multi, dieselbe Konsequenz
     * wie die Modellentscheidung "immer eine Liste". Objekte sind seit
     * 2026-09-15 NICHT mehr Teil davon - siehe alsMarkdown()/alsHtml().
     */
    private static function miniserverAlsMarkdown(array $ms, array $optionen): string
    {
        $s = '## ' . $ms['name'] . ' (' . $ms['modell'] . ")\n\n";
        if ($ms['serial'] !== null) { $s .= \FM\Lang::t('doku.feld_seriennummer') . ': ' . $ms['serial'] . "  \n"; }
        $s .= '- ' . \FM\Lang::t('doku.ueberschrift_hardware_module') . ': ' . count($ms['hardware']) . "\n\n";

        if (!empty($optionen['hardware']) && !empty($ms['hardware'])) {
            $s .= '### ' . \FM\Lang::t('doku.ueberschrift_hardware') . "\n\n" . self::hardwareEintraegeAlsMarkdown($ms['hardware'], '####');
        }

        if (!empty($ms['modbus']['server'])) {
            $s .= '### ' . \FM\Lang::t('doku.ueberschrift_modbus') . "\n\n";
            foreach ($ms['modbus']['server'] as $srv) {
                $s .= '#### ' . $srv['titel'] . ' (' . self::mdCode($srv['adresse']) . ")\n\n"
                    . '| ' . \FM\Lang::t('doku.sp_bezeichnung') . ' | ' . \FM\Lang::t('doku.feld_adresse') . ' | '
                    . \FM\Lang::t('doku.sp_datentyp') . ' | ' . \FM\Lang::t('doku.sp_befehl') . ' | '
                    . \FM\Lang::t('doku.sp_zyklus') . " |\n| --- | --- | --- | --- | --- |\n";
                foreach ($srv['register'] as $r) {
                    $s .= '| ' . self::mdZelle($r['titel']) . ' | ' . self::mdZelle((string)$r['modbus_adresse']) . ' | '
                        . self::mdZelle($r['datentyp'] ?? '') . ' | ' . self::mdZelle($r['befehl'] ?? '') . ' | '
                        . self::mdZelle($r['zyklus'] ?? '') . " |\n";
                }
                $s .= "\n";
            }
        }

        $s .= self::virtuelleIoAlsMarkdown($ms['virtuelle_io']);
        return $s;
    }

    private static function virtuelleIoAlsMarkdown(array $vio): string
    {
        if (empty($vio['eingaenge']) && empty($vio['eingaenge_einfach']) && empty($vio['ausgaenge'])) {
            return '';
        }
        $s = '### ' . \FM\Lang::t('doku.ueberschrift_virtuelle_io') . "\n\n";

        if (!empty($vio['eingaenge'])) {
            $s .= '#### ' . \FM\Lang::t('doku.ueberschrift_eingaenge') . "\n\n";
            foreach ($vio['eingaenge'] as $e) {
                $artLabel = $e['art'] === 'http' ? 'HTTP' : 'UDP';
                $s .= '##### ' . $e['titel'] . ' (' . $artLabel . ")\n\n";
                if ($e['adresse'] !== null) { $s .= \FM\Lang::t('doku.feld_adresse') . ': ' . self::mdCode($e['adresse']) . "  \n"; }
                if ($e['port'] !== null) { $s .= \FM\Lang::t('doku.feld_port') . ': ' . $e['port'] . "  \n"; }
                if (!empty($e['zyklus'])) {
                    $s .= \FM\Lang::t('doku.feld_abfragezyklus') . ': ' . $e['zyklus'] . ' ' . \FM\Lang::t('doku.einheit_sekunden') . "  \n";
                }
                $s .= "\n";
                if (!empty($e['befehle'])) {
                    $s .= '| ' . \FM\Lang::t('doku.sp_bezeichnung') . ' | ' . \FM\Lang::t('doku.sp_befehlserkennung') . " |\n| --- | --- |\n";
                    foreach ($e['befehle'] as $b) {
                        $s .= '| ' . self::mdZelle($b['titel']) . ' | ' . self::mdZelle($b['muster']) . " |\n";
                    }
                    $s .= "\n";
                }
            }
        }

        if (!empty($vio['eingaenge_einfach'])) {
            $s .= '#### ' . \FM\Lang::t('doku.ueberschrift_weitere_eingaenge') . "\n\n"
                . '| ' . \FM\Lang::t('doku.sp_bezeichnung') . ' | ' . \FM\Lang::t('doku.sp_beschreibung') . " |\n| --- | --- |\n";
            foreach ($vio['eingaenge_einfach'] as $e) {
                $s .= '| ' . self::mdZelle($e['titel']) . ' | ' . self::mdZelle($e['beschreibung'] ?? '') . " |\n";
            }
            $s .= "\n";
        }

        if (!empty($vio['ausgaenge'])) {
            $s .= '#### ' . \FM\Lang::t('doku.ueberschrift_ausgaenge') . "\n\n";
            foreach ($vio['ausgaenge'] as $a) {
                $s .= '##### ' . $a['titel'] . ' (' . self::ausgangArtLabel($a['art']) . ")\n\n"
                    . \FM\Lang::t('doku.feld_adresse') . ': ' . self::mdCode($a['adresse']) . "\n\n";
                if (!empty($a['befehle'])) {
                    $s .= '| ' . \FM\Lang::t('doku.sp_bezeichnung') . ' | ' . \FM\Lang::t('doku.sp_befehl_ein') . ' | '
                        . \FM\Lang::t('doku.sp_befehl_aus') . " |\n| --- | --- | --- |\n";
                    foreach ($a['befehle'] as $b) {
                        $s .= '| ' . self::mdZelle($b['titel']) . ' | ' . self::mdZelle($b['ein'] ?? '') . ' | '
                            . self::mdZelle($b['aus'] ?? '') . " |\n";
                    }
                    $s .= "\n";
                }
            }
        }
        return $s;
    }

    /**
     * Nutzerwunsch 2026-09-15: "Die Sortierung soll nicht mehr nach Räumen
     * oder Kategorien erfolgen. Objekte sollen ungruppiert in einer
     * einzigen Tabelle erscheinen" - ersetzt die fruehere Gruppierung nach
     * Raum/Kategorie/Liste vollstaendig (YAGNI: keine Option mehr, immer
     * dieselbe flache Tabelle mit beiden Spalten).
     */
    private static function objekteAlsMarkdown(array $objekte, array $optionen): string
    {
        $s = '## ' . \FM\Lang::t('doku.uebersicht_objekte') . "\n\n";
        $header = array(\FM\Lang::t('doku.sp_name'), \FM\Lang::t('doku.sp_typ'), \FM\Lang::t('doku.sp_raum'), \FM\Lang::t('doku.sp_kategorie'));
        if (!empty($optionen['uuid'])) { $header[] = 'UUID'; }
        $s .= '| ' . implode(' | ', $header) . " |\n" . '| ' . implode(' | ', array_fill(0, count($header), '---')) . " |\n";
        foreach ($objekte as $o) {
            $zeile = array(self::mdZelle($o['name']), self::mdZelle($o['typ']), self::mdZelle($o['raum']), self::mdZelle($o['kategorie']));
            if (!empty($optionen['uuid'])) { $zeile[] = self::mdZelle($o['uuid']); }
            $s .= '| ' . implode(' | ', $zeile) . " |\n";
        }
        $s .= "\n";
        return $s;
    }

    // table-layout:fixed + word-break auf th/td (Nutzerwunsch 2026-09-15:
    // "die Spalten muessen feste Breiten haben, innerhalb der Zellen hart
    // umbrechen - teilweise laufen die Tabellen aus der Seite heraus") -
    // gilt fuer JEDE Tabelle im Dokument einheitlich, keine Tabelle bekommt
    // eine eigene Sonderbreite. .dk-mono ist die Courier-Entsprechung fuer
    // lange Adressen (siehe htmlAdresse()).
    //
    // Jede von hardwareEintraegeAlsHtml()/nutzerAlsHtml()/miniserverAlsHtml()/
    // virtuelleIoAlsHtml()/objekteAlsHtml() erzeugte <table> traegt zusaetzlich
    // class="fm-table" (Nutzerwunsch 2026-09-15: "die tabellen sollten pro
    // spalte sortierbar sein") - initSortableTables() (fm.js) macht jede
    // <table class="fm-table"> mit thead/tbody automatisch spaltenweise
    // sortierbar, ohne dass diese Klasse hier extra behandelt werden muss.
    // Wirkt nur in der eingebetteten Live-Vorschau (dort laeuft fm.js); die
    // eigenstaendige Download-Datei (alsHtmlStandalone(), kein JS) zeigt die
    // Klasse einfach ungenutzt.
    private const CSS = '.dk-doc{font-family:Arial,Helvetica,sans-serif;color:#1a2330;line-height:1.45;}'
        . '.dk-doc h1{color:#143a66;border-bottom:3px solid #143a66;padding-bottom:.3rem;}'
        . '.dk-doc h2{color:#143a66;margin-top:1.6rem;border-bottom:1px solid #cdd8e6;}'
        . '.dk-doc h3{color:#0d2b4d;margin-top:1.1rem;}'
        . '.dk-doc h4{color:#0d2b4d;margin-top:.8rem;font-size:1rem;}'
        . '.dk-doc h5{color:#0d2b4d;margin-top:.6rem;font-size:.95rem;}'
        . '.dk-doc table{border-collapse:collapse;width:100%;margin:.4rem 0 1rem;font-size:.9rem;table-layout:fixed;}'
        . '.dk-doc th,.dk-doc td{border:1px solid #e2e8f0;padding:.35rem .6rem;text-align:left;vertical-align:top;'
        . 'word-break:break-word;overflow-wrap:anywhere;}'
        . '.dk-doc th{background:#143a66;color:#fff;}'
        . '.dk-doc .dk-mono{font-family:"Courier New",Courier,monospace;word-break:break-all;overflow-wrap:anywhere;}'
        . '.dk-hardware-bild{text-align:left;margin:.6rem 0;background:#fff;border-radius:6px;padding:.4rem;}'
        . '.dk-hardware-bild svg{max-width:840px;height:auto;}';

    /** $partnerName: siehe alsMarkdown(). */
    public static function alsHtml(array $modell, array $optionen, string $partnerName): string
    {
        $k = $modell['kopf'];
        $titel = ($k['titel'] !== null && $k['titel'] !== '') ? $k['titel'] : \FM\Lang::t('doku.titel_fallback');
        $dokuTitel = trim($partnerName . ' ' . \FM\Lang::t('doku.anlagendokumentation'));
        $h = '<div class="dk-doc"><h1>' . Layout::esc($titel) . " \xe2\x80\x93 " . Layout::esc($dokuTitel) . '</h1><p>';
        if ($k['ersteller'] !== null) { $h .= Layout::esc(\FM\Lang::t('doku.feld_ersteller')) . ': ' . Layout::esc($k['ersteller']) . '<br>'; }
        if ($k['kunde'] !== null) { $h .= Layout::esc(\FM\Lang::t('doku.feld_kunde')) . ': ' . Layout::esc($k['kunde']) . '<br>'; }
        if ($k['firmware_ziel'] !== null) { $h .= Layout::esc(\FM\Lang::t('doku.feld_firmware')) . ': ' . Layout::esc($k['firmware_ziel']) . '<br>'; }
        if ($k['datum'] !== null) { $h .= Layout::esc(\FM\Lang::t('doku.feld_programmdatum')) . ': ' . Layout::esc($k['datum']) . '<br>'; }
        if ($k['ort'] !== null) { $h .= Layout::esc(\FM\Lang::t('doku.feld_ort')) . ': ' . Layout::esc($k['ort']) . '<br>'; }
        $h .= '</p>';

        $h .= '<h2>' . Layout::esc(\FM\Lang::t('doku.ueberschrift_uebersicht')) . '</h2><ul>'
            . '<li>' . Layout::esc(\FM\Lang::t('doku.uebersicht_raeume')) . ': ' . count($modell['raeume']) . '</li>'
            . '<li>' . Layout::esc(\FM\Lang::t('doku.uebersicht_kategorien')) . ': ' . count($modell['kategorien']) . '</li>'
            . '<li>' . Layout::esc(\FM\Lang::t('doku.uebersicht_hardware_anlagenweit')) . ': ' . count($modell['hardware_anlagenweit']) . '</li>'
            . '<li>' . Layout::esc(\FM\Lang::t('doku.uebersicht_nutzer')) . ': ' . count($modell['nutzer']) . '</li>'
            . '<li>' . Layout::esc(\FM\Lang::t('doku.uebersicht_objekte')) . ': ' . count($modell['objekte']) . '</li>'
            . '<li>' . Layout::esc(\FM\Lang::t('doku.uebersicht_miniserver')) . ': ' . count($modell['miniserver']) . '</li></ul>';

        if (!empty($optionen['hardware']) && !empty($modell['hardware_anlagenweit'])) {
            $h .= '<h2>' . Layout::esc(\FM\Lang::t('doku.uebersicht_hardware_anlagenweit')) . '</h2>'
                . self::hardwareEintraegeAlsHtml($modell['hardware_anlagenweit'], 'h3');
        }

        $h .= self::nutzerAlsHtml($modell['nutzer'], $modell['nutzergruppen']);

        foreach ($modell['miniserver'] as $ms) {
            $h .= self::miniserverAlsHtml($ms, $optionen);
        }

        // Objekte sind anlagenweit, NICHT je Miniserver - siehe alsMarkdown().
        $h .= self::objekteAlsHtml($modell['objekte'], $optionen);
        $h .= '</div>';
        return $h;
    }

    /**
     * Fuer den Miniserver selbst (typ === 'LoxLIVE') zaehlt das aufgeloeste
     * Modell-Label (miniserver_modell, siehe FM\Projektmodell::
     * baueHardwareEintrag()), nicht der generische XML-Typ - der ist bei
     * jedem Miniserver-Modell identisch "LoxLIVE".
     */
    private static function hardwareBildDatei(array $hw): ?string
    {
        if ($hw['typ'] === 'LoxLIVE' && !empty($hw['miniserver_modell'])) {
            return self::bildFuerMiniserverModell($hw['miniserver_modell']);
        }
        // Eine in den Miniserver eingebaute Schnittstelle (z.B. dessen
        // eigene Tree-/Air-Schnittstelle) bekommt NIE ein Bild, unabhaengig
        // vom Typ - nur die eigenstaendige physische Erweiterung zeigt die
        // Zeichnung (Nutzerbeleg 2026-09-16, siehe 'eingebaut'-Feld-
        // Kommentar in FM\Projektmodell::baueHardwareEintrag()). Gilt
        // bewusst NICHT fuer LoxLIVE selbst (der obige Zweig ist bereits
        // behandelt) - der Miniserver ist nie "eingebaut in sich selbst".
        if (!empty($hw['eingebaut'])) {
            return null;
        }
        // Comm232/Comm485/LoxAIRDevice: mehrere reale Geraete teilen sich
        // denselben XML-Typ, unterschieden ueber 'protokoll'/'tid' statt
        // ueber den Typ allein - siehe COMM232_BILD/COMM485_BILD/
        // LOXAIRDEVICE_BILD-Kommentare.
        if ($hw['typ'] === 'Comm232') {
            return self::COMM232_BILD[$hw['protokoll'] ?? ''] ?? self::COMM232_BILD_STANDARD;
        }
        if ($hw['typ'] === 'Comm485') {
            return self::COMM485_BILD[$hw['protokoll'] ?? ''] ?? self::COMM485_BILD_STANDARD;
        }
        if ($hw['typ'] === 'LoxAIRDevice') {
            return self::LOXAIRDEVICE_BILD[$hw['tid'] ?? ''] ?? null;
        }
        // AudioServer: der in einen Miniserver Compact eingebaute Audioserver
        // (SubType="1025") zeigt dessen Bild, nicht sein eigenes - IDev fehlt
        // hier (anders als bei Tree/Air), das 'eingebaut'-Feld greift also
        // nicht (siehe 'subtyp'-Feld-Kommentar in FM\Projektmodell::
        // baueHardwareEintrag()). Jeder andere SubType (typischerweise "1")
        // ist ein eigenstaendiges Geraet und bekommt AUDIOSERVER_BILD_STANDALONE.
        if ($hw['typ'] === 'AudioServer') {
            if (($hw['subtyp'] ?? '') === '1025') {
                return self::bildFuerMiniserverModell('Miniserver Compact');
            }
            return self::AUDIOSERVER_BILD_STANDALONE;
        }
        return self::HARDWARE_BILD[$hw['typ']] ?? null;
    }

    /**
     * Vorschau-Modell fuer den Reiter "Dokumentation (Vorschau)" (Spec
     * 2026-10-20-projektdatei-verschluesselung-design.md, 9.1): nur Hardware
     * MIT Bild und ihre Ein-/Ausgaenge. Gebaut ueber eine Positivliste der
     * Felder, nicht durch Streichen - ein neues Feld im vollen Modell landet
     * so nicht versehentlich in der Vorschau. Die Zusatzattribute
     * ('details', hardwareZusatzDetails()) fehlen ganz: dort stehen die
     * Zugangsdaten der Intercoms. Nutzer, virtuelle Ein-/Ausgaenge, Modbus
     * und Objekte gehoeren nicht dazu.
     */
    public static function vorschauAus(array $modell): array
    {
        $kopf = array();
        foreach (array('titel', 'ersteller', 'kunde', 'firmware_ziel', 'datum', 'ort') as $f) {
            $kopf[$f] = isset($modell['kopf'][$f]) && is_string($modell['kopf'][$f]) ? $modell['kopf'][$f] : null;
        }
        $ms = array();
        foreach (($modell['miniserver'] ?? array()) as $m) {
            $ms[] = array(
                'name'     => (string)($m['name'] ?? ''),
                'modell'   => (string)($m['modell'] ?? ''),
                'serial'   => isset($m['serial']) ? (string)$m['serial'] : null,
                'hardware' => self::vorschauHardware($m['hardware'] ?? array()),
            );
        }
        return array(
            'kopf'                 => $kopf,
            'hardware_anlagenweit' => self::vorschauHardware($modell['hardware_anlagenweit'] ?? array()),
            'miniserver'           => $ms,
        );
    }

    private static function vorschauHardware(array $liste): array
    {
        $text = function ($v): ?string {
            return is_string($v) || is_int($v) ? (string)$v : null;
        };
        $aus = array();
        foreach ($liste as $hw) {
            if (!is_array($hw) || !isset($hw['typ']) || self::hardwareBildDatei($hw) === null) {
                continue;
            }
            $e = array('details' => array());
            foreach (array('typ', 'miniserver_modell', 'protokoll', 'tid', 'subtyp', 'serial', 'titel', 'hwversion',
                           'adresse', 'schaltschrank') as $f) {
                $e[$f] = $text($hw[$f] ?? null);
            }
            $e['titel'] = (string)$e['titel'];
            $e['eingebaut'] = !empty($hw['eingebaut']);
            $e['schaltschrank_reihe'] = isset($hw['schaltschrank_reihe']) && is_int($hw['schaltschrank_reihe']) ? $hw['schaltschrank_reihe'] : null;
            $e['schaltschrank_position'] = isset($hw['schaltschrank_position']) && is_int($hw['schaltschrank_position']) ? $hw['schaltschrank_position'] : null;
            $e['anschluesse'] = array();
            foreach (($hw['anschluesse'] ?? array()) as $a) {
                $e['anschluesse'][] = array('iname' => (string)($a['iname'] ?? ''), 'art' => (string)($a['art'] ?? ''),
                    'titel' => (string)($a['titel'] ?? ''), 'beschreibung' => $text($a['beschreibung'] ?? null),
                    'raum' => $text($a['raum'] ?? null), 'kategorie' => $text($a['kategorie'] ?? null));
            }
            $e['geraete'] = array();
            foreach (($hw['geraete'] ?? array()) as $g) {
                $e['geraete'][] = array('titel' => (string)($g['titel'] ?? ''), 'seriennummer' => $text($g['seriennummer'] ?? null),
                    'raum' => $text($g['raum'] ?? null), 'kategorie' => $text($g['kategorie'] ?? null));
            }
            $e['gruppenadressen'] = array();
            foreach (($hw['gruppenadressen'] ?? array()) as $g) {
                $e['gruppenadressen'][] = array('adresse' => (string)($g['adresse'] ?? ''), 'titel' => (string)($g['titel'] ?? ''),
                    'richtung' => (string)($g['richtung'] ?? ''), 'eib_typ' => $text($g['eib_typ'] ?? null),
                    'raum' => $text($g['raum'] ?? null), 'kategorie' => $text($g['kategorie'] ?? null));
            }
            $aus[] = $e;
        }
        return $aus;
    }

    /**
     * Rendering-Baustein fuer hardwareEintraegeAlsHtml() - ruft ihn mit
     * einem bereits aufgeloesten Dateinamen auf. Das data-bild-Attribut
     * traegt zusaetzlich zum eingebetteten SVG-Inhalt den reinen
     * Dateinamen - Browser ignorieren ein unbekanntes data-*-Attribut
     * folgenlos, es dient ausschliesslich der PDF-Nachbearbeitung (siehe
     * DokumentationPdf::bildDivZuImg()).
     *
     * Bis 2026-09-16 rief auch miniserverAlsHtml() diesen Baustein auf -
     * der Miniserver erschien dadurch zusaetzlich unter seiner eigenen
     * <h2>-Abschnittsueberschrift, bewusst als "erscheint zweimal"-Entwurf
     * aus Phase 4. Nutzerrueckmeldung zur Kontrolle strich das wieder:
     * das Bild soll ausschliesslich im Hardware-Kapitel stehen, siehe
     * miniserverAlsHtml().
     */
    private static function bildHtml(?string $datei): string
    {
        if ($datei === null) {
            return '';
        }
        $svg = Layout::assetSvgRoh($datei);
        if ($svg === '') {
            return '';
        }
        return '<div class="dk-hardware-bild" data-bild="' . Layout::esc($datei) . '">' . $svg . '</div>';
    }

    /**
     * HTML-Entsprechung von hardwareEintraegeAlsMarkdown() - $tag ist 'h4'
     * fuer die je-Miniserver-Hardware, 'h3' fuer die anlagenweite Hardware
     * (eine Ebene hoeher, kein umschliessendes "Hardware"-Unterkapitel dort).
     */
    public static function hardwareEintraegeAlsHtml(array $hardware, string $tag): string
    {
        $h = '';
        foreach ($hardware as $hw) {
            $h .= '<' . $tag . '>' . Layout::esc($hw['titel']) . ' (' . Layout::esc(self::hardwareLabel($hw['typ'])) . ')</' . $tag . '>';
            $h .= self::bildHtml(self::hardwareBildDatei($hw));
            if ($hw['serial'] !== null) { $h .= '<p>' . Layout::esc(\FM\Lang::t('doku.feld_seriennummer')) . ': ' . Layout::esc($hw['serial']) . '</p>'; }
            if (!empty($hw['firmware'])) { $h .= '<p>' . Layout::esc(\FM\Lang::t('doku.feld_firmware')) . ': ' . Layout::esc($hw['firmware']) . '</p>'; }
            if (!empty($hw['hwversion'])) { $h .= '<p>' . Layout::esc(\FM\Lang::t('doku.feld_hardware_version')) . ': ' . Layout::esc($hw['hwversion']) . '</p>'; }
            if (!empty($hw['adresse'])) { $h .= '<p>' . Layout::esc(\FM\Lang::t('doku.feld_adresse')) . ': ' . self::htmlAdresse($hw['adresse']) . '</p>'; }
            foreach (($hw['details'] ?? array()) as $label => $wert) {
                $h .= '<p>' . Layout::esc($label) . ': ' . self::htmlAdresse($wert) . '</p>';
            }
            if ($hw['schaltschrank'] !== null) {
                $h .= '<p>' . Layout::esc(\FM\Lang::t('doku.feld_schaltschrank')) . ': ' . Layout::esc($hw['schaltschrank']) . Layout::esc(self::schaltschrankZusatz($hw)) . '</p>';
            }
            if (!empty($hw['anschluesse'])) {
                $h .= '<table class="fm-table"><thead><tr><th>' . Layout::esc(\FM\Lang::t('doku.sp_anschluss')) . '</th><th>'
                    . Layout::esc(\FM\Lang::t('doku.sp_art')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_bezeichnung'))
                    . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_beschreibung')) . '</th><th>'
                    . Layout::esc(\FM\Lang::t('doku.sp_raum')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_kategorie'))
                    . '</th></tr></thead><tbody>';
                foreach ($hw['anschluesse'] as $a) {
                    $h .= '<tr><td>' . Layout::esc($a['iname']) . '</td><td>' . Layout::esc($a['art']) . '</td><td>'
                        . Layout::esc($a['titel']) . '</td><td>' . Layout::esc($a['beschreibung'] ?? '') . '</td><td>'
                        . Layout::esc($a['raum'] ?? '') . '</td><td>' . Layout::esc($a['kategorie'] ?? '') . '</td></tr>';
                }
                $h .= '</tbody></table>';
            }
            if (!empty($hw['geraete'])) {
                $h .= '<table class="fm-table"><thead><tr><th>' . Layout::esc(\FM\Lang::t('doku.sp_geraet')) . '</th><th>'
                    . Layout::esc(\FM\Lang::t('doku.feld_seriennummer')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_raum'))
                    . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_kategorie')) . '</th></tr></thead><tbody>';
                foreach ($hw['geraete'] as $g) {
                    $h .= '<tr><td>' . Layout::esc($g['titel']) . '</td><td>' . Layout::esc($g['seriennummer'] ?? '') . '</td><td>'
                        . Layout::esc($g['raum'] ?? '') . '</td><td>' . Layout::esc($g['kategorie'] ?? '') . '</td></tr>';
                }
                $h .= '</tbody></table>';
            }
            // Typ/Raum/Kategorie: siehe Kommentar in hardwareEintraegeAlsMarkdown().
            if (!empty($hw['gruppenadressen'])) {
                $h .= '<table class="fm-table"><thead><tr><th>' . Layout::esc(\FM\Lang::t('doku.feld_adresse')) . '</th><th>'
                    . Layout::esc(\FM\Lang::t('doku.sp_bezeichnung')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_richtung'))
                    . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_typ')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_raum'))
                    . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_kategorie')) . '</th></tr></thead><tbody>';
                foreach ($hw['gruppenadressen'] as $g) {
                    $h .= '<tr><td>' . Layout::esc($g['adresse']) . '</td><td>' . Layout::esc($g['titel']) . '</td><td>'
                        . Layout::esc($g['richtung']) . '</td><td>' . Layout::esc(self::eibTypLabel($g['eib_typ'] ?? null)) . '</td><td>'
                        . Layout::esc($g['raum'] ?? '') . '</td><td>' . Layout::esc($g['kategorie'] ?? '') . '</td></tr>';
                }
                $h .= '</tbody></table>';
            }
        }
        return $h;
    }

    /** Siehe nutzerAlsMarkdown() - dieselbe Gliederung, HTML-escaped. */
    public static function nutzerAlsHtml(array $nutzer, array $nutzergruppen): string
    {
        if (empty($nutzer) && empty($nutzergruppen)) {
            return '';
        }
        $h = '<h2>' . Layout::esc(\FM\Lang::t('doku.uebersicht_nutzer')) . '</h2>';
        if (!empty($nutzer)) {
            $h .= '<table class="fm-table"><thead><tr><th>' . Layout::esc(\FM\Lang::t('doku.sp_name')) . '</th><th>'
                . Layout::esc(\FM\Lang::t('doku.sp_rolle')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_gruppen'))
                . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_email')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_telefon'))
                . '</th></tr></thead><tbody>';
            foreach ($nutzer as $n) {
                $h .= '<tr><td>' . Layout::esc($n['name']) . '</td><td>' . Layout::esc($n['rolle']) . '</td><td>'
                    . Layout::esc(implode(', ', $n['gruppen'])) . '</td><td>' . Layout::esc($n['email'] ?? '') . '</td><td>'
                    . Layout::esc($n['telefon'] ?? '') . '</td></tr>';
            }
            $h .= '</tbody></table>';
        }
        if (!empty($nutzergruppen)) {
            $h .= '<h3>' . Layout::esc(\FM\Lang::t('doku.ueberschrift_nutzergruppen')) . '</h3>'
                . '<table class="fm-table"><thead><tr><th>' . Layout::esc(\FM\Lang::t('doku.sp_gruppe')) . '</th><th>'
                . Layout::esc(\FM\Lang::t('doku.sp_vollzugriff')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_mitglieder'))
                . '</th></tr></thead><tbody>';
            foreach ($nutzergruppen as $g) {
                $h .= '<tr><td>' . Layout::esc($g['name']) . '</td><td>'
                    . Layout::esc($g['vollzugriff'] ? \FM\Lang::t('doku.ja') : \FM\Lang::t('doku.nein')) . '</td><td>'
                    . Layout::esc(implode(', ', $g['mitglieder'])) . '</td></tr>';
            }
            $h .= '</tbody></table>';
        }
        return $h;
    }

    /** Siehe miniserverAlsMarkdown() - dieselbe Gliederung, HTML-escaped. */
    public static function miniserverAlsHtml(array $ms, array $optionen): string
    {
        // Kein Bild an dieser Ueberschrift (Nutzerentscheidung 2026-09-16,
        // Rueckmeldung zur Phase-4-Kontrolle: "Unter der Hauptueberschrift
        // kann der Miniserver weg. Also die Hardware Bilder nur im Kapitel
        // 'Hardware'.") - der Miniserver erschien hier zusaetzlich zu
        // seinem eigenen Hardware-Tabelleneintrag (hardwareEintraegeAlsHtml())
        // und damit doppelt im Dokument. Ersetzt die urspruengliche Phase-
        // 4-Entscheidung, das Bild bewusst an BEIDEN Stellen zu zeigen -
        // siehe bildHtml()-Kommentar, der das noch als Doppelaufruf
        // beschreibt.
        $h = '<h2>' . Layout::esc($ms['name']) . ' (' . Layout::esc($ms['modell']) . ')</h2>';
        $h .= '<p>';
        if ($ms['serial'] !== null) { $h .= Layout::esc(\FM\Lang::t('doku.feld_seriennummer')) . ': ' . Layout::esc($ms['serial']) . '<br>'; }
        $h .= '</p><ul>'
            . '<li>' . Layout::esc(\FM\Lang::t('doku.ueberschrift_hardware_module')) . ': ' . count($ms['hardware']) . '</li></ul>';

        if (!empty($optionen['hardware']) && !empty($ms['hardware'])) {
            $h .= '<h3>' . Layout::esc(\FM\Lang::t('doku.ueberschrift_hardware')) . '</h3>' . self::hardwareEintraegeAlsHtml($ms['hardware'], 'h4');
        }

        if (!empty($ms['modbus']['server'])) {
            $h .= '<h3>' . Layout::esc(\FM\Lang::t('doku.ueberschrift_modbus')) . '</h3>';
            foreach ($ms['modbus']['server'] as $srv) {
                $h .= '<h4>' . Layout::esc($srv['titel']) . ' (' . self::htmlAdresse($srv['adresse']) . ')</h4>'
                    . '<table class="fm-table"><thead><tr><th>' . Layout::esc(\FM\Lang::t('doku.sp_bezeichnung')) . '</th><th>'
                    . Layout::esc(\FM\Lang::t('doku.feld_adresse')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_datentyp'))
                    . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_befehl')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_zyklus'))
                    . '</th></tr></thead><tbody>';
                foreach ($srv['register'] as $r) {
                    $h .= '<tr><td>' . Layout::esc($r['titel']) . '</td><td>' . (int)$r['modbus_adresse'] . '</td><td>'
                        . Layout::esc($r['datentyp'] ?? '') . '</td><td>' . Layout::esc($r['befehl'] ?? '') . '</td><td>'
                        . Layout::esc($r['zyklus'] ?? '') . '</td></tr>';
                }
                $h .= '</tbody></table>';
            }
        }

        $h .= self::virtuelleIoAlsHtml($ms['virtuelle_io']);
        return $h;
    }

    private static function virtuelleIoAlsHtml(array $vio): string
    {
        if (empty($vio['eingaenge']) && empty($vio['eingaenge_einfach']) && empty($vio['ausgaenge'])) {
            return '';
        }
        $h = '<h3>' . Layout::esc(\FM\Lang::t('doku.ueberschrift_virtuelle_io')) . '</h3>';

        if (!empty($vio['eingaenge'])) {
            $h .= '<h4>' . Layout::esc(\FM\Lang::t('doku.ueberschrift_eingaenge')) . '</h4>';
            foreach ($vio['eingaenge'] as $e) {
                $artLabel = $e['art'] === 'http' ? 'HTTP' : 'UDP';
                $h .= '<h5>' . Layout::esc($e['titel']) . ' (' . $artLabel . ')</h5><p>';
                if ($e['adresse'] !== null) { $h .= Layout::esc(\FM\Lang::t('doku.feld_adresse')) . ': ' . self::htmlAdresse($e['adresse']) . '<br>'; }
                if ($e['port'] !== null) { $h .= Layout::esc(\FM\Lang::t('doku.feld_port')) . ': ' . Layout::esc($e['port']) . '<br>'; }
                if (!empty($e['zyklus'])) {
                    $h .= Layout::esc(\FM\Lang::t('doku.feld_abfragezyklus')) . ': ' . Layout::esc($e['zyklus']) . ' '
                        . Layout::esc(\FM\Lang::t('doku.einheit_sekunden')) . '<br>';
                }
                $h .= '</p>';
                if (!empty($e['befehle'])) {
                    $h .= '<table class="fm-table"><thead><tr><th>' . Layout::esc(\FM\Lang::t('doku.sp_bezeichnung')) . '</th><th>'
                        . Layout::esc(\FM\Lang::t('doku.sp_befehlserkennung')) . '</th></tr></thead><tbody>';
                    foreach ($e['befehle'] as $b) {
                        $h .= '<tr><td>' . Layout::esc($b['titel']) . '</td><td>' . Layout::esc($b['muster']) . '</td></tr>';
                    }
                    $h .= '</tbody></table>';
                }
            }
        }

        if (!empty($vio['eingaenge_einfach'])) {
            $h .= '<h4>' . Layout::esc(\FM\Lang::t('doku.ueberschrift_weitere_eingaenge')) . '</h4>'
                . '<table class="fm-table"><thead><tr><th>' . Layout::esc(\FM\Lang::t('doku.sp_bezeichnung')) . '</th><th>'
                . Layout::esc(\FM\Lang::t('doku.sp_beschreibung')) . '</th></tr></thead><tbody>';
            foreach ($vio['eingaenge_einfach'] as $e) {
                $h .= '<tr><td>' . Layout::esc($e['titel']) . '</td><td>' . Layout::esc($e['beschreibung'] ?? '') . '</td></tr>';
            }
            $h .= '</tbody></table>';
        }

        if (!empty($vio['ausgaenge'])) {
            $h .= '<h4>' . Layout::esc(\FM\Lang::t('doku.ueberschrift_ausgaenge')) . '</h4>';
            foreach ($vio['ausgaenge'] as $a) {
                $h .= '<h5>' . Layout::esc($a['titel']) . ' (' . Layout::esc(self::ausgangArtLabel($a['art'])) . ')</h5>'
                    . '<p>' . Layout::esc(\FM\Lang::t('doku.feld_adresse')) . ': ' . self::htmlAdresse($a['adresse']) . '</p>';
                if (!empty($a['befehle'])) {
                    $h .= '<table class="fm-table"><thead><tr><th>' . Layout::esc(\FM\Lang::t('doku.sp_bezeichnung')) . '</th><th>'
                        . Layout::esc(\FM\Lang::t('doku.sp_befehl_ein')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_befehl_aus'))
                        . '</th></tr></thead><tbody>';
                    foreach ($a['befehle'] as $b) {
                        $h .= '<tr><td>' . Layout::esc($b['titel']) . '</td><td>' . Layout::esc($b['ein'] ?? '') . '</td><td>'
                            . Layout::esc($b['aus'] ?? '') . '</td></tr>';
                    }
                    $h .= '</tbody></table>';
                }
            }
        }
        return $h;
    }

    /** Siehe objekteAlsMarkdown() - dieselbe flache Tabelle, HTML-escaped. */
    public static function objekteAlsHtml(array $objekte, array $optionen): string
    {
        $h = '<h2>' . Layout::esc(\FM\Lang::t('doku.uebersicht_objekte')) . '</h2><table class="fm-table"><thead><tr><th>'
            . Layout::esc(\FM\Lang::t('doku.sp_name')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_typ')) . '</th><th>'
            . Layout::esc(\FM\Lang::t('doku.sp_raum')) . '</th><th>' . Layout::esc(\FM\Lang::t('doku.sp_kategorie')) . '</th>';
        if (!empty($optionen['uuid'])) { $h .= '<th>UUID</th>'; }
        $h .= '</tr></thead><tbody>';
        foreach ($objekte as $o) {
            $h .= '<tr><td>' . Layout::esc($o['name']) . '</td><td>' . Layout::esc($o['typ']) . '</td><td>'
                . Layout::esc($o['raum']) . '</td><td>' . Layout::esc($o['kategorie']) . '</td>';
            if (!empty($optionen['uuid'])) { $h .= '<td>' . Layout::esc($o['uuid']) . '</td>'; }
            $h .= '</tr>';
        }
        $h .= '</tbody></table>';
        return $h;
    }

    /** $partnerName: siehe alsMarkdown(). */
    public static function alsHtmlStandalone(array $modell, array $optionen, string $partnerName): string
    {
        $k = $modell['kopf'];
        $titel = ($k['titel'] !== null && $k['titel'] !== '') ? $k['titel'] : \FM\Lang::t('doku.titel_fallback');
        $dokuTitel = trim($partnerName . ' ' . \FM\Lang::t('doku.anlagendokumentation'));
        return '<!DOCTYPE html><html lang="' . Layout::esc(\FM\Lang::aktuell()) . '"><head><meta charset="utf-8"><title>'
            . Layout::esc($titel) . " \xe2\x80\x93 " . Layout::esc($dokuTitel) . '</title>'
            . '<style>body{margin:1.5rem auto;max-width:950px;padding:0 1rem;background:#fff;}' . self::CSS . '</style>'
            . '</head><body>' . self::alsHtml($modell, $optionen, $partnerName) . '</body></html>';
    }

    /**
     * Liest Serial->Version aus einem Geraetebaum-Knoten (dieselbe JSON-Form
     * wie /data/status, siehe ms_devicebaum_top_knoten()/ms_devicebaum_
     * abflachen() in miniserver.php: {tag,attrs,children}) - rekursiv ueber
     * ALLE Knoten, unabhaengig von Tiefe oder Wurzel-Wrapper. `AppVersion`
     * vor `Version` (Managed Tablets tragen nur ersteres, alles andere nur
     * zweiteres). Placeholder-Kanaele (Serial="00000000" UND
     * Version="0.0.0.0") werden uebersprungen.
     */
    public static function geraetebaumFlach(array $knoten, array &$out): void
    {
        $attrs = (isset($knoten['attrs']) && is_array($knoten['attrs'])) ? $knoten['attrs'] : array();
        $serial = (isset($attrs['Serial']) && $attrs['Serial'] !== '') ? (string)$attrs['Serial']
            : ((isset($attrs['MAC']) && $attrs['MAC'] !== '') ? (string)$attrs['MAC'] : '');
        $version = (isset($attrs['AppVersion']) && $attrs['AppVersion'] !== '') ? (string)$attrs['AppVersion']
            : ((isset($attrs['Version']) && $attrs['Version'] !== '') ? (string)$attrs['Version'] : '');
        if ($serial !== '' && $version !== '' && !($serial === '00000000' && $version === '0.0.0.0')) {
            $out[$serial] = $version;
        }
        $kinder = (isset($knoten['children']) && is_array($knoten['children'])) ? $knoten['children'] : array();
        foreach ($kinder as $kind) {
            if (is_array($kind)) {
                self::geraetebaumFlach($kind, $out);
            }
        }
    }

    /**
     * Firmware/Version je Seriennummer, ueber ALLE Miniserver eines
     * Standorts zusammengefuehrt - siehe FM\Projektmodell::ausDatei()s
     * $firmwareJeSerial-Parameterdoku. Dieselbe gespeicherte Geraetebaum-
     * Spalte (`fm_miniserver.devicetree`), die miniserver.php fuer die
     * Geraetestatus-Tabelle liest - kein eigener Live-Kontakt. An EINER
     * Stelle statt zweier gleichlautender Kopien (Nutzerwunsch 2026-09-15:
     * dieselbe Logik wird jetzt sowohl vom Download-Endpunkt als auch von
     * modellFuerAnsicht() gebraucht).
     *
     * @return array<string,string> Seriennummer => Firmware/Version
     */
    public static function firmwareJeSerial(\PDO $pdo, string $siteId): array
    {
        $out = array();
        $st = $pdo->prepare('SELECT devicetree FROM fm_miniserver WHERE site_id = ?');
        $st->execute(array($siteId));
        foreach ($st->fetchAll() as $row) {
            if (!isset($row['devicetree']) || $row['devicetree'] === null || $row['devicetree'] === '') {
                continue;
            }
            $baum = json_decode((string)$row['devicetree'], true);
            if (is_array($baum)) {
                self::geraetebaumFlach($baum, $out);
            }
        }
        return $out;
    }

    /** Name des Systemintegrators aus fm_partner.name - siehe alsMarkdown(). */
    public static function partnername(\PDO $pdo): string
    {
        $row = $pdo->query('SELECT name FROM fm_partner LIMIT 1')->fetch();
        return ($row && isset($row['name']) && $row['name'] !== null) ? (string)$row['name'] : '';
    }

    /**
     * Liefert das (gecachte) Modell fuer die eingebettete Live-Vorschau im
     * Reiter "Dokumentation" (Nutzerwunsch 2026-09-15: "die html ansicht
     * benoetigt auch keinen separaten aufruf in einem neuen tab. sie soll
     * unten ... direkt angezeigt werden beim aufruf der seite"). Dieselbe
     * Rollenschranke wie der Download-Endpunkt (ui/dokumentation.php,
     * dokumentation_entscheiden()) - betrachter_backup, weil die Doku
     * Klartext-Zugangsdaten enthalten kann. Liefert null bei fehlender
     * Berechtigung, fehlendem Projekt oder einem Parse-Fehler - der
     * Aufrufer zeigt dann schlicht keine eingebettete Vorschau (dieselbe
     * "best effort"-Haltung wie beim Cache selbst).
     */
    public static function modellFuerAnsicht(\PDO $pdo, \FM\BackupStore $bs, array $user, string $siteId, int $msno, ?array &$fehler = null): ?array
    {
        // Seit Spec 2026-10-20 (9.1) liefert diese Methode die Vorschau
        // (vorschauAus()), nicht mehr das volle Modell: Der Reiter liest das
        // JSON, das der Server bei der Auswertung ablegt, und oeffnet keine
        // Projektdatei. Fuer Altbestand entsteht es beim ersten Aufruf.
        require_once __DIR__ . '/../ProjektAblage.php';
        $fehler = null;
        if (!\FM\Rollen::darf($user, 'betrachter_backup')) {
            return null;
        }
        $row = \FM\ProjektAblage::zeile($pdo, $siteId, $msno);
        if ($row === null) {
            return null;
        }
        // Der fruehere Zwischenspeicher des vollen Modells trug die
        // Zugangsdaten im Klartext neben der Projektdatei.
        $alt = $bs->path($bs->pfadDokumentationCache($siteId, $msno));
        if ($alt !== '' && is_file($alt)) {
            @unlink($alt);
        }
        $sha = (string)$row['sha256'];
        $j = \FM\ProjektAblage::vorschauLaden($bs, $siteId, $msno, $sha);
        if ($j === null) {
            $l = \FM\ProjektAblage::lesepfad($bs, $siteId, $msno, $row);
            if ($l['zustand'] === 'klartext' || $l['zustand'] === 'offen') {
                $j = \FM\ProjektAblage::vorschauBauen($bs, $siteId, $msno, $sha, $l['pfad']);
            } elseif ($l['zustand'] === 'versiegelt') {
                // Vorschau einer aelteren Fassung: nur das Gateway hat die
                // Datei noch lesbar (gebremst wie jede Neuanforderung).
                \FM\ProjektAblage::neuAnfordern($pdo, $siteId, $msno, 'vorschau:' . \FM\ProjektAblage::VORSCHAU_VERSION, time());
            } elseif (!isset($row['abgelegt']) || (int)$row['abgelegt'] === 1) {
                // Eingetragen, aber nicht in der Ablage: ausDatei() beschreibt das.
                \FM\Projektmodell::ausDatei($l['datei'], array(), $fehler);
            }
        }
        if ($j === null) {
            return null;
        }
        if (isset($j['fehler']) && is_array($j['fehler'])) {
            $fehler = $j['fehler'];
            return null;
        }
        return isset($j['vorschau']) && is_array($j['vorschau'])
            ? self::vorschauFirmware($j['vorschau'], self::firmwareJeSerial($pdo, $siteId)) : null;
    }

    /** Firmware je Seriennummer (Geraetestatus) erst beim Anzeigen, wie wendeFirmwareAn() im Projektmodell. */
    private static function vorschauFirmware(array $v, array $fw): array
    {
        $setze = function (array $liste) use ($fw): array {
            foreach ($liste as $i => $hw) {
                $s = isset($hw['serial']) ? $hw['serial'] : null;
                $liste[$i]['firmware'] = ($s !== null && isset($fw[$s])) ? $fw[$s] : null;
            }
            return $liste;
        };
        $v['hardware_anlagenweit'] = $setze(isset($v['hardware_anlagenweit']) ? $v['hardware_anlagenweit'] : array());
        foreach ((isset($v['miniserver']) ? $v['miniserver'] : array()) as $i => $ms) {
            $v['miniserver'][$i]['hardware'] = $setze(isset($ms['hardware']) ? $ms['hardware'] : array());
        }
        return $v;
    }

    /** HTML der Vorschau (vorschauAus()): Kopf, Hardware mit Bild und ihre Ein-/Ausgaenge. */
    public static function vorschauAlsHtml(array $v, string $partnerName): string
    {
        $k = $v['kopf'];
        $titel = (isset($k['titel']) && $k['titel'] !== null && $k['titel'] !== '') ? $k['titel'] : \FM\Lang::t('doku.titel_fallback');
        $dokuTitel = trim($partnerName . ' ' . \FM\Lang::t('doku.anlagendokumentation'));
        $h = '<div class="dk-doc"><h1>' . Layout::esc($titel) . " \xe2\x80\x93 " . Layout::esc($dokuTitel) . ' '
            . Layout::esc(\FM\Lang::t('ms.dokumentation_vorschau')) . '</h1><p>';
        foreach (array('ersteller' => 'doku.feld_ersteller', 'kunde' => 'doku.feld_kunde', 'firmware_ziel' => 'doku.feld_firmware',
                       'datum' => 'doku.feld_programmdatum', 'ort' => 'doku.feld_ort') as $f => $label) {
            if (isset($k[$f]) && $k[$f] !== null) {
                $h .= Layout::esc(\FM\Lang::t($label)) . ': ' . Layout::esc($k[$f]) . '<br>';
            }
        }
        $h .= '</p>';
        if (!empty($v['hardware_anlagenweit'])) {
            $h .= '<h2>' . Layout::esc(\FM\Lang::t('doku.uebersicht_hardware_anlagenweit')) . '</h2>'
                . self::hardwareEintraegeAlsHtml($v['hardware_anlagenweit'], 'h3');
        }
        foreach ((isset($v['miniserver']) ? $v['miniserver'] : array()) as $ms) {
            $h .= '<h2>' . Layout::esc($ms['name']) . ' (' . Layout::esc($ms['modell']) . ')</h2>';
            if (isset($ms['serial']) && $ms['serial'] !== null) {
                $h .= '<p>' . Layout::esc(\FM\Lang::t('doku.feld_seriennummer')) . ': ' . Layout::esc($ms['serial']) . '</p>';
            }
            if (!empty($ms['hardware'])) {
                $h .= '<h3>' . Layout::esc(\FM\Lang::t('doku.ueberschrift_hardware')) . '</h3>' . self::hardwareEintraegeAlsHtml($ms['hardware'], 'h4');
            }
        }
        return $h . '</div>';
    }

    /**
     * $modell: siehe modellFuerAnsicht() - null zeigt keine eingebettete
     * Vorschau (kein Projekt/keine Berechtigung/Parse-Fehler). $partnerName:
     * siehe alsMarkdown(). Die frueheren Download-Knoepfe fuer Markdown/HTML
     * bleiben (Nutzerwunsch traf nur die Vorschau selbst), der Knopf
     * "Ansehen" (oeffnete dieselbe HTML-Ansicht bisher in einem neuen Tab)
     * entfaellt - genau diese Ansicht steht jetzt direkt darunter.
     */
    /**
     * $ablage: zustand ('verschluesselt' | 'altbestand' | 'keine', siehe
     * FM\ProjektAblage::ablage(), ohne Angabe Altbestand), siegel, lizenz,
     * aktiv (Tresor), inhaber, ort und geraet (Untertitel des Popups).
     */
    public static function rendern(?array $projekt, ?array $modell, string $partnerName, string $siteId, int $msno, ?array $fehler = null,
        array $ablage = array()): void
    {
        $ablage = array_merge(array('zustand' => 'altbestand', 'siegel' => '', 'lizenz' => true, 'aktiv' => false,
                                    'inhaber' => false, 'ort' => '', 'geraet' => ''), $ablage);
        // Projektdatei nicht lesbar (Projektmodell::ausDatei()): Fehlerbox mit
        // allen Angaben zur Behebung, keine Download-Buttons - keiner davon
        // koennte funktionieren (Variante A, Wahl 2026-10-13).
        if ($projekt !== null && $modell === null && $fehler !== null) {
            echo self::fehlerHtml($fehler);
            return;
        }
        // Keine Hilfezeile ueber den Buttons (Nutzerwunsch 2026-10-21):
        // "(Vorschau)" in der Ueberschrift sagt es, den Rest das Handbuch.

        if ($projekt === null) {
            echo '<p>' . Layout::esc(\FM\Lang::t('ms.dokumentation_keiner')) . '</p>' . "\n";
            return;
        }

        $zustand = $ablage['zustand'] === 'verschluesselt' && $ablage['siegel'] === '' ? 'keine' : $ablage['zustand'];
        if ($zustand !== 'altbestand') {
            // Volle Dokumentation nur aus der gespeicherten Datei, bei
            // verschluesselter mit Masterpasswort (Spec 2026-10-20, 9.2).
            if ($zustand === 'keine') {
                if (!$ablage['lizenz']) {
                    $text = Layout::esc(\FM\Lang::t('ms.dokumentation_tresor_lizenz'));
                } elseif ($ablage['aktiv']) {
                    $text = Layout::esc(\FM\Lang::t('ms.dokumentation_tresor_neu'));
                } else {
                    $text = Layout::esc(\FM\Lang::t('ms.dokumentation_ohne_ablage'))
                        . ($ablage['inhaber'] ? ' <a href="settings.php?tab=standort">' . Layout::esc(\FM\Lang::t('ms.projekt_tresor_einrichten')) . '</a>' : '');
                }
                echo '<div class="fm-banner fm-banner-info fm-banner-fest">' . $text . '</div>' . "\n";
            }
            echo '<div class="fm-form-row fm-dokumentation-knopfe">' . "\n";
            foreach (array('md' => 'markdown', 'html' => 'html', 'pdf' => 'pdf', 'xlsx' => 'excel') as $format => $k) {
                echo '<button type="button" class="fm-btn fm-btn-sekundaer"'
                    . ($zustand === 'keine' ? ' disabled' : TresorSchluessel::ausloeser('dokumentation.php',
                        array('site' => $siteId, 'msno' => (string)$msno, 'format' => $format), (string)$ablage['siegel'], $siteId,
                        'tresordl.titel_dokumentation', 'tresordl.knopf_herunterladen', array($ablage['ort'], $ablage['geraet'])))
                    . '>' . ($zustand === 'verschluesselt' ? '<span class="fm-btn-schloss">' . Layout::iconLock() . '</span>' : '')
                    . Layout::esc(\FM\Lang::t('ms.dokumentation_als_' . $k)) . '</button>' . "\n";
            }
            echo '</div>' . "\n";
            self::vorschauRendern($modell, $partnerName);
            return;
        }

        // Nutzerwunsch 2026-09-15: "die auswahl Hardware anzeigen und UUID
        // kann entfallen. Immer mit Hardware. UUID kann entfallen." - die
        // beiden Kontrollkaesten sind komplett weg, dokumentation.php liefert
        // seither IMMER hardware=true/uuid=false (siehe dokumentation_optionen()
        // dort), unabhaengig von etwaigen GET-Parametern. fm-dokumentation-knopfe
        // gibt dem Formular Abstand zum Einleitungstext darueber (Nutzerwunsch:
        // "die button mit abstand zum einleitungstext").
        echo '<form method="get" action="dokumentation.php" class="fm-form-row fm-dokumentation-knopfe">' . "\n";
        echo '<input type="hidden" name="site" value="' . Layout::esc($siteId) . '">' . "\n";
        echo '<input type="hidden" name="msno" value="' . (string)$msno . '">' . "\n";
        echo '<button type="submit" name="format" value="md" formtarget="_self" class="fm-btn fm-btn-sekundaer">'
            . Layout::esc(\FM\Lang::t('ms.dokumentation_als_markdown')) . '</button>' . "\n";
        echo '<button type="submit" name="format" value="html" formtarget="_self" class="fm-btn fm-btn-sekundaer">'
            . Layout::esc(\FM\Lang::t('ms.dokumentation_als_html')) . '</button>' . "\n";
        echo '<button type="submit" name="format" value="pdf" formtarget="_self" class="fm-btn fm-btn-sekundaer">'
            . Layout::esc(\FM\Lang::t('ms.dokumentation_als_pdf')) . '</button>' . "\n";
        echo '<button type="submit" name="format" value="xlsx" formtarget="_self" class="fm-btn fm-btn-sekundaer">'
            . Layout::esc(\FM\Lang::t('ms.dokumentation_als_excel')) . '</button>' . "\n";
        echo '</form>' . "\n";
        self::vorschauRendern($modell, $partnerName);
    }

    private static function vorschauRendern(?array $modell, string $partnerName): void
    {
        if ($modell === null) {
            return;
        }
        // data-dk-akkordeon: Aufhaenger fuer initDokumentationAkkordeon()
        // (fm.js) - baut aus den Ueberschriften h2-h5 ein- und aufklappbare
        // Abschnitte, verkabelt die beiden Knoepfe und haengt an jeden
        // Abschnitt einen "Seitenanfang"-Link (Nutzerwunsch 2026-09-15).
        // data-dk-seitenanfang traegt den bereits uebersetzten Linktext -
        // JS selbst kennt FM\Lang::t() nicht, siehe Partner-UI-
        // Uebersetzungspflicht.
        echo '<div class="fm-dokumentation-vorschau" id="dk-oben" data-dk-akkordeon '
            . 'data-dk-seitenanfang="' . Layout::esc(\FM\Lang::t('ms.dokumentation_seitenanfang')) . '">' . "\n";
        echo '<div class="dk-werkzeugleiste">' . "\n";
        echo '<button type="button" class="fm-btn fm-btn-sekundaer" data-dk-alle-auf>'
            . Layout::esc(\FM\Lang::t('ms.dokumentation_alles_aufklappen')) . '</button>' . "\n";
        echo '<button type="button" class="fm-btn fm-btn-sekundaer" data-dk-alle-zu>'
            . Layout::esc(\FM\Lang::t('ms.dokumentation_alles_einklappen')) . '</button>' . "\n";
        echo '</div>' . "\n";
        echo self::vorschauAlsHtml($modell, $partnerName);
        echo '</div>' . "\n";
    }

    /** Bekannte Fehlerarten aus Projektmodell::ausDatei(); alles andere gilt als "intern". */
    const FEHLERARTEN = array('xml', 'datei', 'kein_dokument', 'erweiterung', 'intern');

    /**
     * Die technischen Angaben eines Lesefehlers als Liste Beschriftung => Wert,
     * gemeinsam fuer die Fehlerbox im Reiter und die Textantwort des Downloads.
     *
     * @return array<string,string>
     */
    public static function fehlerAngaben(array $f): array
    {
        $art = isset($f['art']) && is_string($f['art']) ? $f['art'] : 'intern';
        $zeilen = array(
            \FM\Lang::t('ms.dokumentation_fehler_angabe_fehler') => $art . ' – ' . (string)($f['meldung'] ?? ''),
        );
        if (!empty($f['zeile'])) {
            $zeilen[\FM\Lang::t('ms.dokumentation_fehler_angabe_stelle')]
                = \FM\Lang::t('ms.dokumentation_fehler_stelle', (int)$f['zeile'], (int)($f['spalte'] ?? 0));
        }
        if (isset($f['auszug']) && $f['auszug'] !== '') {
            $zeilen[\FM\Lang::t('ms.dokumentation_fehler_angabe_auszug')] = (string)$f['auszug'];
        }
        if (!empty($f['groesse'])) {
            $datei = Layout::groesse((int)$f['groesse']);
            if (isset($f['config']) && $f['config'] !== '') {
                $datei .= ' · Loxone Config ' . (string)$f['config'];
            }
            $zeilen[\FM\Lang::t('ms.dokumentation_fehler_angabe_datei')] = $datei;
        }
        if (isset($f['sha256']) && $f['sha256'] !== '') {
            $zeilen['sha256'] = (string)$f['sha256'];
        }
        $zeilen[\FM\Lang::t('ms.dokumentation_fehler_angabe_system')] = 'SmartFleet ' . \FM\Version::aktuell()
            . ' · PHP ' . (string)($f['php'] ?? PHP_VERSION) . ' · libxml ' . (string)($f['libxml'] ?? '');
        return $zeilen;
    }

    /** Kurztext (Titel und Grund) einer Fehlerart. @return array{0:string,1:string} */
    private static function fehlerKurz(array $f): array
    {
        $art = isset($f['art']) && in_array($f['art'], self::FEHLERARTEN, true) ? (string)$f['art'] : 'intern';
        return array(
            \FM\Lang::t('ms.dokumentation_fehler_titel_' . $art),
            \FM\Lang::t('ms.dokumentation_fehler_grund_' . $art) . ' ' . \FM\Lang::t('ms.dokumentation_fehler_folge'),
        );
    }

    /** Textfassung fuer die Antwort von dokumentation.php (statt einer leeren Seite). */
    public static function fehlerText(array $f): string
    {
        list($titel, $grund) = self::fehlerKurz($f);
        $text = $titel . "\n" . $grund . "\n\n";
        foreach (self::fehlerAngaben($f) as $k => $v) {
            $text .= $k . ': ' . $v . "\n";
        }
        return $text;
    }

    /** Die Fehlerbox im Reiter Dokumentation (Variante A). */
    public static function fehlerHtml(array $f): string
    {
        list($titel, $grund) = self::fehlerKurz($f);
        $angaben = '';
        foreach (self::fehlerAngaben($f) as $k => $v) {
            $angaben .= '<b>' . Layout::esc($k) . ':</b> ' . Layout::esc($v) . "\n";
        }
        return '<div class="fm-banner fm-banner-danger dk-fehler">' . "\n"
            . '<p class="dk-fehler-titel">' . Layout::esc($titel) . '</p>' . "\n"
            . '<p class="dk-fehler-text">' . Layout::esc($grund) . '</p>' . "\n"
            . '<pre class="fm-code dk-fehler-angaben" id="dk-fehler-angaben">' . rtrim($angaben, "\n") . '</pre>' . "\n"
            . '<button type="button" class="fm-btn fm-btn-sekundaer" data-copy-target="dk-fehler-angaben">'
            . Layout::esc(\FM\Lang::t('ms.dokumentation_fehler_kopieren')) . '</button>' . "\n"
            . '</div>' . "\n";
    }
}
