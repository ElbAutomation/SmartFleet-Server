<?php
declare(strict_types=1);

namespace FM;

// Kein Autoloader - Lesequelle mit UTF-8-Reparatur.
require_once __DIR__ . '/XmlQuelle.php';

/**
 * Liest eine automatische .Loxone-Projektdatei (fm_ms_projekt) rein
 * statisch aus - kein Miniserver-Kontakt, funktioniert auch bei einem
 * offline befindlichen Standort. Siehe
 * docs/superpowers/specs/2026-09-13-dokumentation-phase1-design.md.
 *
 * Bewusst kein Wissen von Standort/Datenbank/BackupStore hier - reine
 * Auswertung einer Datei, wie FM\LoxoneDatei::metadaten() (das aber nur
 * den 8-KB-Kopf liest, keine Nachfolgeauswertung des Inhalts).
 */
final class Projektmodell
{
    /**
     * Hardwaretypen, die als eigener Eintrag im Hardware-Baum EINES
     * Miniservers zaehlen. ModbusServer bewusst NICHT enthalten
     * (Nutzerwunsch 2026-09-15: erscheint bereits im Modbus-Kapitel, eine
     * zweite Auflistung unter Hardware waere redundant) - jeMiniserver()
     * laeuft unabhaengig von dieser Liste.
     *
     * LoxAinV2/LoxAout/LoxDali/LoxDigin/LoxDIMM/LoxOCEAN/Comm232/Comm485/
     * LoxInternorm/MBusExtension/SchuecoExtension nachtraeglich ergaenzt
     * (Nutzerbeleg 2026-09-15, Test_Alle_Extensions.Loxone): Ohne sie
     * endet die Grenze in anfang() an diesen Erweiterungen NICHT ab -
     * ihre eigenen Anschluesse liefen dem naechsthoeheren erkannten
     * Hardware-Knoten (oft dem Miniserver selbst) mit unter, und die
     * Erweiterung selbst tauchte gar nicht als Hardware-Eintrag auf,
     * sondern nur als gewoehnliches "Objekt".
     *
     * NetworkDevice haengt NACHWEISLICH je Miniserver (Nutzerbeleg
     * 2026-09-15 an loxforum.Loxone: ein echtes NetworkDevice - Titel
     * "Haustür", eine Video-Gegensprechstation/Exosphere-Klingel - sitzt
     * dort unter einer LoxCaption "Intercom" innerhalb der Netzwerk-
     * peripherie-Gruppe eines konkreten LoxLIVE, NICHT davor. Eine fruehere
     * Fassung dieser Liste nahm faelschlich an, NetworkDevice sei
     * anlagenweit wie AudioServer/MTablet - das beruhte nur auf der
     * Position eines LEEREN "Netzwerkgeräte"-Platzhalters in zwei anderen
     * Dateien, nie auf einer tatsaechlichen Instanz; dieser eine reale Fund
     * widerlegt es).
     */
    private const HARDWARE_TYPEN = array(
        'LoxLIVE', 'LoxMORE', 'LoxREL', 'LoxTree', 'LoxAIR', 'CommDMX', 'Comm1wire', 'LoxKnx', 'NetworkDevice',
        'LoxAinV2', 'LoxAout', 'LoxDali', 'LoxDigin', 'LoxDIMM', 'LoxOCEAN',
        'Comm232', 'Comm485', 'LoxInternorm', 'MBusExtension', 'SchuecoExtension',
        // LoxAIRDevice (Nutzerbeleg 2026-09-16 an Test_Alle_Extensions.Loxone:
        // "Nano IO Air"/"Multi Extension Air" haengen als eigenstaendige
        // Funkgeraete an einer LoxAIR-Basiserweiterung ODER direkt an einem
        // Miniserver Compact) fehlte hier bisher komplett - die Geraete samt
        // ihrer LoxAIRsensor/LoxAIRactor/LoxAIRAsensor-Anschluesse waren
        // dadurch in der Dokumentation unsichtbar, unabhaengig von jedem
        // Bild. Wie jeder andere hier gelistete Typ bekommt es trotz
        // Verschachtelung einen eigenen Hardware-Eintrag (siehe
        // anfang(), 'hwNah').
        'LoxAIRDevice',
        // Nutzerbeleg 2026-09-15 an einer echten Projektdatei:
        // eine LoxCaption "Netzwerkperipherie" (je Miniserver, direkt unter
        // dessen LoxLIVE) buendelt LanInt ("Netzwerk Interkommunikation"),
        // ModbusServer (bereits ueber jeMiniserver() erfasst) UND Plugin
        // (z.B. gid="Exo", Title="Exosphere" - Loxones eigene Cloud-
        // Integration). Eine eigene LoxCaption "Intercom" (ebenfalls je
        // Miniserver) enthaelt IntercomDevice-Knoten (Loxones eigene
        // Video-Gegensprechanlage/IP-Kamera, z.B. Titel "Gartentor"/
        // "Haustür" - NICHT zu verwechseln mit dem gleichnamigen
        // Doorcontroller/Door-Funktionsobjekt, das per Ref auf das Geraet
        // verweist und weiterhin als Objekt zaehlt).
        'LanInt', 'Plugin', 'IntercomDevice',
    );

    /**
     * Hardwaretypen, die anlagenweit (NICHT je Miniserver) vorkommen -
     * genau wie Place/Category sitzen sie in einem eigenen `LoxCaption`
     * VOR dem ersten `LoxLIVE`, nie als dessen Nachfahre. Nutzerbeleg
     * 2026-09-15 an drei unabhaengigen Dateien: `AudioServer` sitzt in
     * einem `LoxCaption Title="Audio"`, `MTablet` in einem `LoxCaption
     * Title="Verwaltete Tablets"` - beide Male VOR dem ersten `LoxLIVE`
     * (Dokumentreihenfolge belegt es zweifelsfrei: die Zeilennummer der
     * Caption liegt vor der des ersten LoxLIVE, ein XML-Knoten kann nicht
     * Nachfahre eines erst spaeter geoeffneten Elements sein). `NetworkDevice`
     * gehoert NICHT hierher (siehe HARDWARE_TYPEN) - anders als Audio/
     * Tablets ist davon ein echtes Vorkommen belegt, und das sitzt je
     * Miniserver. `MusicExt` (z.B. eine physische "Stereo Extension") haengt
     * mehrere Ebenen tief unter einer eigenen Gruppierungs-LoxCaption (z.B.
     * "Tree Turbo") innerhalb eines AudioServer - dafuer reicht ein
     * uneingeschraenkter Nachfahren-Scan (siehe anfang(), offeneAw),
     * es gibt keine verschachtelten AudioServer/MTablet, an denen man
     * abbrechen muesste.
     */
    private const ANLAGENWEITE_HARDWARE_TYPEN = array('MTablet', 'AudioServer');

    /**
     * Anzeigenamen fuer die Loxone-Miniserver-Modellreihen, ueber das
     * `Miniserver`-Attribut des LoxLIVE-Knotens (Nutzerbeleg 2026-09-15, an
     * fuenf vom Nutzer bereitgestellten Beispieldateien - je eine pro
     * Modell - UND den beiden bereits bekannten echten Kundendateien
     * gegengeprueft, die beide "2" fuehren und tatsaechlich Gen.-2-Anlagen
     * sind): das Attribut fehlt bei Gen. 1 komplett (kein "0"). Ein
     * unbekannter Code faellt auf einen rohen Hinweis zurueck statt zu
     * schweigen.
     */
    private const MINISERVER_MODELL = array(
        ''  => 'Miniserver Gen. 1',
        '0' => 'Miniserver Gen. 1',
        '1' => 'Miniserver Go Gen. 1',
        '2' => 'Miniserver Gen. 2',
        '3' => 'Miniserver Go Gen. 2',
        '4' => 'Miniserver Compact',
    );

    /** Physische Anschluesse mit fester Terminal-Kennung (IName) und ihre Richtung. */
    private const ANSCHLUSS_ART = array(
        'DigitalIn' => 'eingang', 'Actor' => 'ausgang', 'VoltageIn' => 'analog',
        // Anschluesse eines LoxAIRDevice (Nutzerbeleg 2026-09-16) - dieselbe
        // Bedeutung wie DigitalIn/Actor/VoltageIn, nur unter eigenem XML-Typ,
        // weil Funkgeraete keine physischen Klemmen am Miniserver belegen.
        'LoxAIRsensor' => 'eingang', 'LoxAIRactor' => 'ausgang', 'LoxAIRAsensor' => 'analog',
        // Ausgaenge einer Dimmer Extension (Nutzerbeleg 2026-09-16: "Hier
        // fehlen mir die Ausgaenge AQ1 - AQ4 in der Tabelle" - belegt an
        // Test_Alle_Extensions.Loxone: AQ1-AQ4 einer LoxDIMM tragen
        // Type="Dimmer", nicht "Actor". Ohne diesen Eintrag rutschten sie
        // in innenItem() stillschweigend durch,
        // weder als Anschluss noch als Fehler erkennbar).
        'Dimmer' => 'ausgang',
        // Ausgaenge einer AO Extension (Nutzerbeleg 2026-09-16: "Unter der
        // AO Extension fehlt die Tabelle mit den Ausgaengen AQ1-AQ4") -
        // belegt an Test_Alle_Extensions.Loxone: AQ1-AQ4 einer LoxAout
        // tragen Type="VoltageOut", ebenfalls nicht "Actor".
        'VoltageOut' => 'ausgang',
        // Analoger Ausgang eines LoxAIRDevice (Nutzerbeleg 2026-09-16:
        // "unter der Multiextension Air fehlt der Smartaktor RGBW") -
        // belegt an Test_Alle_Extensions.Loxone: der "Smartaktor RGBW"
        // traegt Type="LoxAIRAactor" (mit zwei "A": Air-Analog-Aktor),
        // nicht "LoxAIRactor" (das digitale Relais).
        'LoxAIRAactor' => 'ausgang',
        // Stromsensor-Eingaenge einer AI Extension (Nutzerbeleg 2026-09-16,
        // beim Nachfragen nach weiteren fehlenden Anschlusstypen gefunden -
        // belegt an Test_Alle_Extensions.Loxone: die AI Extension traegt
        // NEBEN ihren vier VoltageIn-Eingaengen AI1-AI4 zwei zusaetzliche
        // Stromsensor-Eingaenge AI5/AI6 ("Strom 1"/"Strom 2") mit
        // Type="DimCurrentIn").
        'DimCurrentIn' => 'analog',
    );

    /**
     * Virtuelle Eingaenge MIT Adresse und Unterbefehlen (Cmd-Kindern) -
     * Schluessel ist der XML-Typ, Wert die Art-Bezeichnung im Modell.
     */
    private const VIRTUAL_EINGANG_MIT_ADRESSE = array('VirtualHttpIn' => 'http', 'VirtualUdpIn' => 'udp');

    /** Deren jeweilige Unterbefehl-Typen (tragen den eigentlichen Wert/Muster). */
    private const VIRTUAL_EINGANG_BEFEHL_TYPEN = array('VirtualHttpInCmd', 'VirtualUdpInCmd');

    /**
     * Virtuelle Eingaenge OHNE Adresse und ohne Unterbefehle - reine
     * Werte/Parameter (Nutzerbeleg 2026-09-15: VirtualIn allein 177x in
     * einer echten Anlage, bislang komplett uebersehen; VirtualTextIn
     * wurde faelschlich verworfen, weil die alte Logik eine Adresse
     * verlangte, die dieser Typ gar nicht besitzt).
     */
    private const VIRTUAL_EINGANG_EINFACH = array('VirtualIn', 'VirtualTextIn');

    /**
     * Adress-Praefixe eines virtuellen Ausgangs (VirtualOut) und ihre Art -
     * Nutzerbeleg 2026-09-15 (Loxone-Fachwissen, an einer echten Anlage
     * fuer /dev/udp/ und /dev/tcp/ zusaetzlich bestaetigt): alles ohne
     * Treffer gilt als HTTP/HTTPS, der weitaus haeufigste Fall. Reihenfolge
     * unwichtig, die Praefixe sind eindeutig ueberschneidungsfrei.
     */
    private const VIRTUAL_AUSGANG_PRAEFIXE = array(
        '/dev/udp/'     => 'udp',
        '/dev/tcp/'     => 'tcp',
        'wol://'        => 'wol',
        'miniserver://' => 'gateway',
    );

    /**
     * Typen, die NIE als Objekt (Funktionsbaustein) zaehlen - Infrastruktur,
     * physische Hardware/Anschluesse und Hilfsknoten. Siehe anfang().
     * 'Program'/'Page' sind Visualisierungsseiten (Nutzerbeleg 2026-09-15,
     * an der Multi-Miniserver-Beispieldatei: jede Seite verweist per Ref auf
     * "ihren" Miniserver, traegt aber selbst ein aufloesbares IoData/Pr -
     * ohne den Ausschluss wuerden sie als generische Objekte "Program"/
     * "Page" durchrutschen).
     */
    private const OBJEKT_AUSSCHLUSS = array(
        'Document', 'HP', 'Co', 'IoData', 'Display',
        'Place', 'PlaceCaption', 'Category', 'CategoryCaption', 'LoxCaption', 'InputCaption', 'WeatherCaption',
        'LoxLIVE', 'LoxMORE', 'LoxREL', 'LoxTree', 'LoxAIR', 'CommDMX', 'Comm1wire', 'LoxKnx', 'ModbusServer', 'ModbusDev',
        'NetworkDevice', 'MTablet', 'AudioServer',
        'LoxAinV2', 'LoxAout', 'LoxDali', 'LoxDigin', 'LoxDIMM', 'LoxOCEAN',
        'Comm232', 'Comm485', 'LoxInternorm', 'MBusExtension', 'SchuecoExtension',
        'LanInt', 'Plugin', 'IntercomDevice',
        'DigitalIn', 'Actor', 'VoltageIn', 'EIBactor', 'EIBsensor', 'ModbusASensor', 'ModbusAActor',
        'LoxAIRDevice', 'LoxAIRsensor', 'LoxAIRactor', 'LoxAIRAsensor', 'LoxAIRAactor', 'VoltageOut', 'DimCurrentIn',
        'Lox1wireDevice', 'Lox1wireAsensor', 'Lox1wireDsensor', 'LoxDMXdevice',
        // MusicExt fehlte hier bisher, obwohl es (wie Lox1wireDevice/
        // LoxDMXdevice) schon seit Phase 1 als 'geraet' erfasst wird -
        // beim Ergaenzen von DaliDevice/LoxInternormDevice/LoxOCEANDevice
        // aufgefallen (Nutzerbeleg 2026-09-16), dieselbe Luecke direkt
        // mitkorrigiert: ohne den Ausschluss waere ein MusicExt zusaetzlich
        // als generisches Objekt "MusicExt" durchgerutscht.
        'MusicExt',
        // DaliDevice/LoxInternormDevice/LoxOCEANDevice (Nutzerbeleg
        // 2026-09-16) - dieselbe Rolle wie Lox1wireDevice/LoxDMXdevice/
        // MusicExt: ein 'geraet', kein generisches Objekt. Ihre eigenen
        // Anschlusstypen (DaliActor/DaliSensor/DaliSwitch/InternormSensor/
        // InternormAsensor/LoxOCEANactor) werden zwar nirgends als eigene
        // Anschluesse ausgewertet (siehe innenItem()),
        // rutschten OHNE diesen Ausschluss aber trotzdem als Objekte durch.
        'DaliDevice', 'DaliActor', 'DaliSensor', 'DaliSwitch',
        'LoxInternormDevice', 'InternormSensor', 'InternormAsensor',
        'LoxOCEANDevice', 'LoxOCEANactor',
        'WeatherServer', 'WeatherData', 'Online',
        'TreeDevice', 'TreeSensor', 'TreeActor', 'TreeAsensor', 'TreeAactor', 'TreeBranch',
        'VirtualIn', 'VirtualHttpIn', 'VirtualHttpInCmd', 'VirtualUdpIn', 'VirtualUdpInCmd', 'VirtualTextIn',
        'VirtualOut', 'VirtualOutCmd',
        'CallerVirtualIn', 'Caller',
        'Program', 'Page',
        'SysVar', 'User', 'UserGroup', 'Permission', 'RightGroup', 'Mode', 'CalendarEntry', 'InputRef', 'OutputRef',
    );

    /**
     * Nutzerwunsch 2026-09-15: "In einem Projekt koennen mehrere Miniserver
     * vorkommen" (Loxone Client/Gateway-Konfiguration) - "jeder Miniserver
     * soll mit seiner Hardware, Objekten etc. getrennt aufgelistet werden".
     * Belegt an einer Beispieldatei mit drei gleichrangigen LoxLIVE-Knoten
     * (Geschwister, nicht verschachtelt): Raeume/Kategorien liegen VOR dem
     * ersten Miniserver und gelten anlagenweit gemeinsam, aber Hardware/
     * KNX/Modbus/virtuelle Ein-Ausgaenge/Objekte haengen jeweils UNTER
     * "ihrem" LoxLIVE-Knoten.
     *
     * 'miniserver' ist deshalb IMMER eine Liste (Nutzerentscheidung), auch
     * bei nur einem Miniserver - kein Sonderfall zwischen "Single" und
     * "Multi" in den Aufrufern.
     *
     * $firmwareJeSerial (Nutzerwunsch 2026-09-15: "die firmware kann auch
     * mit in den cache. sie aendert sich nur wenn sich auch das loxone
     * projekt .loxone aendert") ist eine bereits fertige Seriennummer=>
     * Firmware-Abbildung, die der Aufrufer aus `fm_miniserver.devicetree`
     * liest (siehe ui/dokumentation.php::dokumentation_firmware_je_serial())
     * und hier nur noch auf die Hardware-Eintraege anwendet
     * (wendeFirmwareAn()). Diese Klasse fragt die Datenbank dafuer NICHT
     * selbst ab - "kein Miniserver-Kontakt" bleibt gewahrt, es wird nur ein
     * vom Aufrufer bereits ermitteltes Ergebnis entgegengenommen.
     */
    /** Anschluss-Geraete-Container, siehe innenItem(): 'geraete'. */
    private const GERAETE_TYPEN = array(
        'Lox1wireDevice', 'LoxDMXdevice', 'MusicExt', 'TreeDevice', 'DaliDevice', 'LoxInternormDevice', 'LoxOCEANDevice',
    );

    // --- Zustand eines Lesedurchlaufs (Serveroptimierung M29) -------------
    //
    // Bis 1.6.3 lud ausDatei() die ganze Datei per simplexml in ein DOM und
    // lief rund acht Mal darueber (Raeume, Nutzer, Objekte, je Miniserver
    // Hardware, Modbus, virtuelle E/A, dazu je Anschluss eine Suche nach
    // dem Raum unter den Nachfahren). Eine 20-MB-Datei kostete so rund
    // 475 MB Prozessspeicher. Jetzt EIN XMLReader-Durchlauf: ein Stapel der
    // offenen Knoten ersetzt Eltern- und Vorfahrensuche, und was erst am
    // Ende feststeht (der Raum eines Anschlusses haengt an Nachfahren, ein
    // Raum kann theoretisch auch nach seiner Verwendung stehen), wird nach
    // dem Durchlauf aufgeloest. Alle Listen stehen in der Reihenfolge der
    // Knotenanfaenge - genau die der frueheren Tiefensuche.

    /** @var array<string,string> */
    private $raeume = array();
    /** @var array<string,string> */
    private $kategorien = array();
    /** @var array<string,array> */
    private $nutzerNachUuid = array();
    /** @var list<array> */
    private $gruppenRoh = array();
    /** @var array<string,?string> */
    private $kopf = array();
    /** @var array<int,array> Objekt-Kandidaten je Knotennummer, ohne IoData wieder entfernt */
    private $objekte = array();
    /** @var list<array> Hardware-Eintraege (je Miniserver und anlagenweit), Anschluesse als Item-Nummern */
    private $eintraege = array();
    /** @var list<array> Anschluesse, Geraete und KNX-Adressen, raum/kategorie ueber 'rid' */
    private $items = array();
    /** @var list<array{0:?array,1:list<array>}> je Item: eigene IoData [Pr,Cr] und [Nr,Pr,Cr] der Nachfahren */
    private $raumRef = array();
    /** @var list<int> */
    private $anlagenweit = array();
    /** @var list<array> */
    private $miniserver = array();
    /** @var list<array> */
    private $modbus = array();
    /** @var list<array> */
    private $virtEin = array();
    /** @var list<array> */
    private $virtAus = array();

    // Offene Knoten der jeweiligen Rolle - Vorfahren des aktuellen Knotens.
    private $offeneMs = array();
    private $offeneAw = array();
    private $offeneMb = array();
    private $offeneVin = array();
    private $offeneVout = array();
    private $offeneRid = array();

    private function __construct()
    {
    }

    /**
     * Nutzerwunsch 2026-09-15: "In einem Projekt koennen mehrere Miniserver
     * vorkommen" (Loxone Client/Gateway-Konfiguration) - "jeder Miniserver
     * soll mit seiner Hardware, Objekten etc. getrennt aufgelistet werden".
     * Belegt an einer Beispieldatei mit drei gleichrangigen LoxLIVE-Knoten
     * (Geschwister, nicht verschachtelt): Raeume/Kategorien liegen VOR dem
     * ersten Miniserver und gelten anlagenweit gemeinsam, aber Hardware/
     * KNX/Modbus/virtuelle Ein-Ausgaenge haengen jeweils UNTER "ihrem"
     * LoxLIVE-Knoten.
     *
     * 'miniserver' ist deshalb IMMER eine Liste (Nutzerentscheidung), auch
     * bei nur einem Miniserver - kein Sonderfall zwischen "Single" und
     * "Multi" in den Aufrufern.
     *
     * $firmwareJeSerial (Nutzerwunsch 2026-09-15: "die firmware kann auch
     * mit in den cache. sie aendert sich nur wenn sich auch das loxone
     * projekt .loxone aendert") ist eine bereits fertige Seriennummer=>
     * Firmware-Abbildung, die der Aufrufer aus `fm_miniserver.devicetree`
     * liest (siehe ui/dokumentation.php::dokumentation_firmware_je_serial())
     * und hier nur noch auf die Hardware-Eintraege anwendet
     * (wendeFirmwareAn()). Diese Klasse fragt die Datenbank dafuer NICHT
     * selbst ab - "kein Miniserver-Kontakt" bleibt gewahrt, es wird nur ein
     * vom Aufrufer bereits ermitteltes Ergebnis entgegengenommen.
     */
    public static function ausDatei(string $pfad, array $firmwareJeSerial = array(), ?array &$fehler = null): ?array
    {
        $fehler = null;
        if (!is_file($pfad)) {
            $fehler = self::fehler('datei', $pfad, 'Datei nicht gefunden');
            return null;
        }
        if (!class_exists('XMLReader')) {
            $fehler = self::fehler('erweiterung', $pfad, 'PHP-Erweiterung XMLReader fehlt');
            return null;
        }
        $vorher = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $r = new \XMLReader();
        $lauf = new self();
        $wurzel = null;
        $gelesen = false;
        $intern = null;
        // PARSEHUGE wie in ChartProjekt: ein einzelner Wert ueber 10 MB (etwa
        // ein eingebettetes Bild) liegt sonst ueber der Grenze von libxml.
        if (@$r->open(XmlQuelle::uri($pfad), null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE)) {
            try {
                $gelesen = $lauf->durchlaufen($r, $wurzel);
            } catch (\Throwable $e) {
                $intern = $e;
            }
            $r->close();
        }
        $xmlFehler = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($vorher);

        // Wie frueher bei simplexml: jeder Fehler ab Stufe ERROR macht die
        // ganze Datei unlesbar, auch wenn er erst hinter dem Dokumentknoten
        // steht - lieber kein Modell als eines aus einer halben Datei.
        $erster = null;
        foreach ($xmlFehler as $e) {
            if ($e->level >= LIBXML_ERR_ERROR) {
                $erster = $e;
                break;
            }
        }
        if ($erster !== null) {
            $fehler = self::fehler('xml', $pfad, trim($erster->message), (int)$erster->line, (int)$erster->column);
            return null;
        }
        if ($intern !== null) {
            $fehler = self::fehler('intern', $pfad, get_class($intern) . ': ' . $intern->getMessage()
                . ' (' . basename($intern->getFile()) . ':' . $intern->getLine() . ')');
            return null;
        }
        if ($wurzel === null || !$gelesen) {
            $fehler = self::fehler('xml', $pfad, 'XML nicht lesbar');
            return null;
        }
        if ($lauf->kopf === array()) {
            $fehler = self::fehler('kein_dokument', $pfad, 'Kein Knoten <C Type="Document"> unter dem Wurzelelement <' . $wurzel . '>');
            return null;
        }
        try {
            $modell = $lauf->modell();
        } catch (\Throwable $e) {
            $fehler = self::fehler('intern', $pfad, get_class($e) . ': ' . $e->getMessage()
                . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            return null;
        }
        return $firmwareJeSerial === array() ? $modell : self::wendeFirmwareAn($modell, $firmwareJeSerial);
    }

    /**
     * Ein read() mit Fehlerbehandlung wie in ChartProjekt: PHP 7.4 meldet
     * defektes XML als false, neuere Versionen koennen werfen.
     */
    private static function weiter(\XMLReader $r, bool &$kaputt): bool
    {
        try {
            return @$r->read();
        } catch (\Throwable $e) {
            $kaputt = true;
            return false;
        }
    }

    /**
     * Der eine Durchlauf. $wurzel bekommt den Namen des Wurzelelements.
     * Ausgewertet wird nur der erste <C Type="Document"> direkt unter der
     * Wurzel; der Rest der Datei wird trotzdem bis zum Ende gelesen, damit
     * ein Fehler dort wie frueher die ganze Datei verwirft.
     *
     * @return bool false, wenn das Lesen abbrach (der Aufrufer prueft dann die libxml-Fehler)
     */
    private function durchlaufen(\XMLReader $r, ?string &$wurzel): bool
    {
        $stapel = array();   // offene Knoten im Dokument, [0] ist der Dokumentknoten
        $imDokument = false;
        $fertig = false;
        $nr = 0;
        $kaputt = false;
        while (self::weiter($r, $kaputt)) {
            $art = $r->nodeType;
            if ($art === \XMLReader::ELEMENT) {
                if ($wurzel === null) {
                    $wurzel = $r->localName;
                    continue;
                }
                if (!$imDokument) {
                    if (!$fertig && $r->depth === 1 && $r->getAttribute('Type') === 'Document') {
                        $this->kopf = array(
                            'ersteller'     => self::attr($r, 'Creator'),
                            'kunde'         => self::attr($r, 'Cust'),
                            'titel'         => self::attr($r, 'Title'),
                            'firmware_ziel' => self::firmwareFormatieren(self::attr($r, 'ConfigVersion')),
                            'datum'         => self::attr($r, 'Date'),
                            'ort'           => self::attr($r, 'Town'),
                        );
                        $fertig = true;
                        if ($r->isEmptyElement) {
                            continue;
                        }
                        $imDokument = true;
                        $stapel = array(array('typ' => 'Document', 'nr' => 0, 'io' => null, 'hwNah' => null));
                    }
                    continue;
                }
                $leer = $r->isEmptyElement;
                $stapel[] = $this->anfang($r, $stapel[count($stapel) - 1], ++$nr);
                if ($leer) {
                    $this->ende(array_pop($stapel), $stapel);
                }
            } elseif ($art === \XMLReader::END_ELEMENT && $imDokument) {
                if (count($stapel) === 1) {
                    $imDokument = false;
                    $stapel = array();
                    continue;
                }
                $this->ende(array_pop($stapel), $stapel);
            }
        }
        return !$kaputt;
    }

    /** Attribut oder null, wenn es fehlt oder leer ist. */
    private static function attr(\XMLReader $r, string $name): ?string
    {
        $wert = $r->getAttribute($name);
        return ($wert === null || $wert === '') ? null : $wert;
    }

    /** Attribut als Text, '' wenn es fehlt (frueher (string)$knoten[$name]). */
    private static function text(\XMLReader $r, string $name): string
    {
        return (string)$r->getAttribute($name);
    }

    private static function attrAlsInt(\XMLReader $r, string $name): ?int
    {
        $wert = self::text($r, $name);
        return ($wert !== '' && is_numeric($wert)) ? (int)$wert : null;
    }

    /**
     * Anfang eines Elements unter dem Dokumentknoten: alles, was sich an
     * seinen eigenen Attributen und den offenen Vorfahren entscheidet.
     *
     * @return array der neue offene Knoten (Rahmen)
     */
    private function anfang(\XMLReader $r, array &$eltern, int $nr): array
    {
        $typ = self::text($r, 'Type');
        $rahmen = array('typ' => $typ, 'nr' => $nr, 'io' => null, 'hwNah' => $eltern['hwNah']);

        // Die erste IoData unter einem Knoten traegt dessen Raum (Pr) und
        // Kategorie (Cr) - fuer Objekte und fuer die Anschluesse der Hardware.
        if ($r->localName === 'IoData' && $eltern['io'] === null) {
            $eltern['io'] = array(self::text($r, 'Pr'), self::text($r, 'Cr'));
        }
        // Modbus-Register: jeder Nachfahre eines ModbusServer mit numerischer
        // Adresse, auch ohne eigenen Type.
        if ($this->offeneMb !== array()) {
            $this->registerPruefen($r);
        }
        if ($typ === '') {
            return $rahmen;
        }

        if ($typ === 'Place' || $typ === 'Category') {
            $uuid = self::text($r, 'U');
            if ($uuid !== '') {
                if ($typ === 'Place') {
                    $this->raeume[$uuid] = self::text($r, 'Title');
                } else {
                    $this->kategorien[$uuid] = self::text($r, 'Title');
                }
            }
        } elseif ($typ === 'User' || $typ === 'UserGroup') {
            $this->nutzerLesen($r, $typ);
        }

        // Objekte (Funktionsbausteine wie Memory/PushButton/DayTimer) sind
        // anlagenweit, NICHT je Miniserver (Nutzerbeleg 2026-09-15, an einem
        // Absturz der Objektzahl von "mehreren hundert" auf "vielleicht noch
        // 20" gefunden: in einer echten Projektdatei schliesst
        // das einzige LoxLIVE bereits bei Zeile 7396 - praktisch alle echten
        // Funktionsbausteine liegen als Geschwister DANACH, ausserhalb jedes
        // LoxLIVE). Ob einer zaehlt, entscheidet seine IoData (ende()) und
        // ob deren Raum bekannt ist (modell()).
        if (!isset(self::ausschluss()[$typ])) {
            $this->objekte[$nr] = array('name' => self::text($r, 'Title'), 'typ' => $typ, 'uuid' => self::text($r, 'U'), 'io' => null);
            $rahmen['obj'] = true;
        }

        // Inneres Element eines Hardware-Eintrags: je Miniserver gehoert ein
        // Knoten zum NAECHSTEN Hardware-Vorfahren (eine verschachtelte
        // Extension ist ein eigener Eintrag und haelt ihre Anschluesse fuer
        // sich, Bugfix 2026-09-15), anlagenweit (Audioserver, Tablets) zu
        // jedem offenen Eintrag ohne Grenze.
        $bis = $eltern['hwNah'];
        if (($bis !== null && $bis >= 0) || $this->offeneAw !== array()) {
            $item = $this->innenItem($r, $typ, $eltern['typ']);
            if ($item !== null) {
                $rid = count($this->raumRef);
                $this->raumRef[] = array(null, array());
                $item['rid'] = $rid;
                $id = count($this->items);
                $this->items[] = $item;
                if ($bis !== null && $bis >= 0) {
                    $this->eintraege[$bis][$item['liste']][] = $id;
                }
                foreach ($this->offeneAw as $aw) {
                    $this->eintraege[$aw][$item['liste']][] = $id;
                }
                $rahmen['rid'] = $rid;
            }
        }

        if ($typ === 'LoxLIVE') {
            $rahmen['ms'] = count($this->miniserver);
            $this->miniserver[] = array(
                'name'     => self::text($r, 'Title'),
                'modell'   => self::modellName(self::text($r, 'Miniserver')),
                'serial'   => self::attr($r, 'Serial'),
                'hardware' => array(), 'modbus' => array(), 'ein' => array(), 'einfach' => array(), 'aus' => array(),
            );
        }
        if (in_array($typ, self::HARDWARE_TYPEN, true)) {
            // Ausserhalb jedes Miniservers kein Eintrag, aber trotzdem eine
            // Grenze fuer die Nachfahren (-1).
            $rahmen['hwNah'] = -1;
            if ($this->offeneMs !== array() || isset($rahmen['ms'])) {
                $id = $this->neuerEintrag($r, $typ);
                $rahmen['hwNah'] = $id;
                foreach ($this->offeneMs as $ms) {
                    $this->miniserver[$ms]['hardware'][] = $id;
                }
                if (isset($rahmen['ms'])) {
                    $this->miniserver[$rahmen['ms']]['hardware'][] = $id;
                }
            }
        }
        if (in_array($typ, self::ANLAGENWEITE_HARDWARE_TYPEN, true)) {
            $rahmen['aw'] = $this->neuerEintrag($r, $typ);
            $this->anlagenweit[] = $rahmen['aw'];
        }

        if ($this->offeneMs !== array()) {
            $this->jeMiniserver($r, $typ, $rahmen);
        }

        // Erst jetzt die eigene Rolle oeffnen: alle Sammlungen oben meinen
        // NACHFAHREN, nie den Knoten selbst.
        if (isset($rahmen['ms'])) {
            $this->offeneMs[] = $rahmen['ms'];
        }
        if (isset($rahmen['aw'])) {
            $this->offeneAw[] = $rahmen['aw'];
        }
        if (isset($rahmen['mb'])) {
            $this->offeneMb[] = $rahmen['mb'];
        }
        if (isset($rahmen['vin'])) {
            $this->offeneVin[] = $rahmen['vin'];
        }
        if (isset($rahmen['vout'])) {
            $this->offeneVout[] = $rahmen['vout'];
        }
        if (isset($rahmen['rid'])) {
            $this->offeneRid[] = $rahmen['rid'];
        }
        return $rahmen;
    }

    /** Ende eines Elements: Rollen schliessen, Raum und IoData weiterreichen. */
    private function ende(array $rahmen, array &$stapel): void
    {
        if (isset($rahmen['ms'])) {
            array_pop($this->offeneMs);
        }
        if (isset($rahmen['aw'])) {
            array_pop($this->offeneAw);
        }
        if (isset($rahmen['mb'])) {
            array_pop($this->offeneMb);
        }
        if (isset($rahmen['vin'])) {
            array_pop($this->offeneVin);
        }
        if (isset($rahmen['vout'])) {
            array_pop($this->offeneVout);
        }
        $io = $rahmen['io'];
        if (isset($rahmen['rid'])) {
            array_pop($this->offeneRid);
            $this->raumRef[$rahmen['rid']][0] = $io;
        }
        // Raum eines Anschlusses/Geraets: zuerst die eigene IoData, sonst die
        // des ersten Nachfahren (in Dokumentreihenfolge) mit bekanntem Raum -
        // gesammelt wird hier, entschieden in raumVon().
        if ($io !== null && $io[0] !== '') {
            foreach ($this->offeneRid as $rid) {
                $this->raumRef[$rid][1][] = array($rahmen['nr'], $io[0], $io[1]);
            }
        }
        if (isset($rahmen['obj'])) {
            if ($io === null) {
                unset($this->objekte[$rahmen['nr']]);
            } else {
                $this->objekte[$rahmen['nr']]['io'] = $io;
            }
        }
    }

    /** @return array<string,bool> OBJEKT_AUSSCHLUSS als Schluessel */
    private static function ausschluss(): array
    {
        static $a = null;
        if ($a === null) {
            $a = array_fill_keys(self::OBJEKT_AUSSCHLUSS, true);
        }
        return $a;
    }

    /**
     * Nutzer und Nutzergruppen (Nutzerwunsch 2026-09-15: "Nutzer, deren
     * Rolle (Administrator), Gruppen"). Beide Typen sitzen anlagenweit VOR
     * dem ersten LoxLIVE, wie Place/Category (Nutzerbeleg an
     * Test_Alle_Extensions.Loxone UND loxforum.Loxone). Bewusst NICHT
     * ausgewertet: `RightGroup` (eine interne, an jeden Raum/jede Kategorie
     * gekoppelte Rechtemaske, kein vom Kunden benanntes Konzept) und
     * `Permission` (Katalog moeglicher Zugriffswege wie "FTP"/"Webseite" -
     * kein Nutzer-/Gruppenbezug ohne weitere Aufloesung). `UgType="3"` ist
     * die in jedem Loxone-Projekt automatisch vorhandene, leere Sondergruppe
     * "Niemand" - an beiden verfuegbaren Dateien identisch vorgefunden,
     * daher als technische Konstante behandelt und ausgeblendet, nicht als
     * eine vom Kunden verwaltete Gruppe. `UgType="4"` ("Vollzugriff")
     * markiert entsprechend die ebenfalls automatische Administrator-
     * Gruppe. Verschachtelte Gruppen (`UserGroups`-Attribut) kommen in
     * beiden verfuegbaren Dateien nie vor und werden deshalb nicht
     * aufgeloest - nur direkte Mitgliedschaft ueber das `User`-Attribut.
     */
    private function nutzerLesen(\XMLReader $r, string $typ): void
    {
        if ($typ === 'User') {
            $this->nutzerNachUuid[self::text($r, 'U')] = array(
                'name'          => self::text($r, 'Title'),
                'hauptbenutzer' => self::text($r, 'Main') === 'true',
                'email'         => self::attr($r, 'Ema'),
                'telefon'       => self::attr($r, 'Phn'),
                'gruppen'       => array(),
                'rolle'         => 'Benutzer',
            );
            return;
        }
        $ugTyp = self::text($r, 'UgType');
        if ($ugTyp === '3') {
            return;
        }
        $this->gruppenRoh[] = array(
            'name'             => self::text($r, 'Title'),
            'vollzugriff'      => $ugTyp === '4',
            'mitglieder_uuids' => array_values(array_filter(explode(',', self::text($r, 'User')), function (string $u): bool {
                return $u !== '';
            })),
        );
    }

    /**
     * Was ein Knoten als inneres Element eines Hardware-Eintrags ist:
     * Anschluss, Geraet, KNX-Gruppenadresse oder nichts. Raum und Kategorie
     * kommen erst in modell() dazu.
     */
    private function innenItem(\XMLReader $r, string $typ, string $elternTyp): ?array
    {
        if (isset(self::ANSCHLUSS_ART[$typ])) {
            $iname = self::text($r, 'IName');
            // Zwei Sichten auf dieselben Klemmen werden uebersprungen:
            //
            // Unter einem LoxDeviceCaption (Nutzerbeleg 2026-09-16 an
            // Test_Alle_Extensions.Loxone: eine "Nano IO Air" traegt ihre
            // sechs echten Eingaenge I1-I6 als DIREKTE Kinder, zusaetzlich
            // einen "Touch"-LoxDeviceCaption, der dieselben Sensoren NOCH
            // EINMAL mit abweichenden Raum-/Kategorie-Bezuegen auffuehrt).
            // LoxDeviceCaption bleibt ein Container fuer echte Geraete, nur
            // ANSCHLUSS_ART-Typen DIREKT darunter gelten als zweite Sicht.
            //
            // Die Kabelbruch-Ueberwachung einer AI Extension (Nutzerbeleg
            // 2026-09-16, per Loxone-Config-Screenshot: die AI Extension zeigt
            // acht Eintraege, keinen digitalen Eingang): jeder VoltageIn-Kanal
            // traegt einen DigitalIn "Open Wire N" daneben - ein Diagnose-
            // signal der Firmware, keine Klemme. Strukturell erkannt (Typ des
            // Elternknotens), nicht ueber den Title.
            if ($iname === '' || $elternTyp === 'LoxDeviceCaption' || ($typ === 'DigitalIn' && $elternTyp === 'LoxAinV2')) {
                return null;
            }
            return array('liste' => 'anschluesse', 'daten' => array(
                'iname'        => $iname,
                'titel'        => self::text($r, 'Title'),
                'beschreibung' => self::attr($r, 'Desc'),
                'art'          => self::ANSCHLUSS_ART[$typ],
            ));
        }
        if (in_array($typ, self::GERAETE_TYPEN, true)) {
            // Geraete an ihrer Erweiterung (Nutzerbeleg 2026-09-16 an
            // Test_Alle_Extensions.Loxone). Ihre EIGENEN Anschluesse
            // (TreeSensor/DaliActor/InternormSensor/LoxOCEANactor) bleiben
            // bewusst aussen vor - 'geraete' traegt keine Anschluss-Liste.
            return array('liste' => 'geraete', 'daten' => array(
                'titel'        => self::text($r, 'Title'),
                // MusicExt/DaliDevice/LoxOCEANDevice tragen weder ROMID
                // noch Serial - seriennummer bleibt fuer diese Typen null.
                'seriennummer' => self::attr($r, 'ROMID') ?? self::attr($r, 'Serial'),
                'typ'          => $typ,
            ));
        }
        if ($typ === 'EIBactor' || $typ === 'EIBsensor') {
            // KNX-Gruppenadressen gehoeren zur jeweiligen KNX-Erweiterung
            // (Nutzerbeleg 2026-09-15 an loxforum.Loxone: sie liegen
            // VERSCHACHTELT unter ihrem LoxKnx-Knoten).
            $adresse = self::text($r, 'EibAddr');
            if ($adresse === '') {
                return null;
            }
            return array('liste' => 'gruppenadressen', 'daten' => array(
                'adresse'  => $adresse,
                'titel'    => self::text($r, 'Title'),
                'richtung' => $typ === 'EIBactor' ? 'aktor' : 'sensor',
                'iname'    => self::attr($r, 'IName'),
                // KNX-Datenpunkttyp (Nutzerwunsch 2026-09-16) - roher
                // Attributwert, den Klartext macht die UI-Schicht
                // (FM\Ui\Dokumentation::eibTypLabel()).
                'eib_typ'  => self::attr($r, 'EIBType'),
            ));
        }
        return null;
    }

    /** Legt einen Hardware-Eintrag aus den Attributen des Knotens an; Anschluesse kommen als Items dazu. */
    private function neuerEintrag(\XMLReader $r, string $typ): int
    {
        $this->eintraege[] = array(
            'typ'                    => $typ,
            // Aufgeloestes Miniserver-Modell-Label (Phase 4: SVG-
            // Anschlussskizzen) - NUR fuer den Miniserver-Knoten selbst.
            // Siehe FM\Ui\Dokumentation::hardwareBildDatei().
            'miniserver_modell'      => $typ === 'LoxLIVE' ? self::modellName(self::text($r, 'Miniserver')) : null,
            // Rohe Unterscheidungsmerkmale baugleicher Extensions (Nutzerbeleg
            // 2026-09-16/17 an Test_Alle_Extensions.Loxone): Protocol="3" bei
            // der Froeling- gegenueber der RS232-Extension (beide Comm232),
            // TId bei LoxAIRDevice (NanoIO/MultiExtensionAir), SubType beim
            // Audioserver (1025 im Miniserver Compact eingebaut, 1
            // eigenstaendig). Siehe FM\Ui\Dokumentation::hardwareBildDatei().
            'protokoll'              => self::attr($r, 'Protocol'),
            'tid'                    => self::attr($r, 'TId'),
            'subtyp'                 => self::attr($r, 'SubType'),
            // Eingebaute Schnittstelle statt eigener Erweiterung (Nutzerbeleg
            // 2026-09-16: Air/Tree im Miniserver Compact) - an allen echten
            // Dateien traegt genau sie IDev="true".
            'eingebaut'              => self::text($r, 'IDev') === 'true',
            // MAC als Rueckfall (Nutzerbeleg 2026-09-15: NetworkDevice/
            // MTablet/AudioServer tragen kein Serial-Attribut).
            'serial'                 => self::attr($r, 'Serial') ?? self::attr($r, 'MAC'),
            'titel'                  => self::text($r, 'Title'),
            // Die Projektdatei kennt je Erweiterung keine Firmware, nur die
            // Hardware-Revision der Platine (HwVersion) - Firmware ergaenzt
            // wendeFirmwareAn() aus dem Live-Geraetebaum.
            'hwversion'              => self::attr($r, 'HwVersion'),
            // Addr ist generisch bei jedem netzwerkfaehigen Typ vorhanden.
            'adresse'                => self::attr($r, 'Addr'),
            'schaltschrank'          => self::attr($r, 'SwitchBoard'),
            'schaltschrank_reihe'    => self::attrAlsInt($r, 'SwitchBoardRow'),
            'schaltschrank_position' => self::attrAlsInt($r, 'SwitchBoardPos'),
            'details'                => self::hardwareZusatzDetails($r, $typ),
            'anschluesse'            => array(),
            'geraete'                => array(),
            'gruppenadressen'        => array(),
        );
        return count($this->eintraege) - 1;
    }

    /**
     * Modbus und virtuelle Ein-/Ausgaenge gehoeren zu jedem offenen
     * Miniserver (Nachfahren seines LoxLIVE-Knotens).
     */
    private function jeMiniserver(\XMLReader $r, string $typ, array &$rahmen): void
    {
        if ($typ === 'ModbusServer') {
            $rahmen['mb'] = count($this->modbus);
            $this->modbus[] = array('titel' => self::text($r, 'Title'), 'adresse' => self::text($r, 'Address'), 'register' => array());
            foreach ($this->offeneMs as $ms) {
                $this->miniserver[$ms]['modbus'][] = $rahmen['mb'];
            }
            return;
        }

        // Nutzerbeleg 2026-09-15 an einer echten Anlage: VirtualIn (177x,
        // ganz ohne Adresse) und alle Unterbefehle fielen in einer frueheren
        // Fassung unter den Tisch. Eingaenge MIT Adresse (http/udp) tragen
        // ihre Unterbefehle als 'befehle'; Eingaenge OHNE Adresse (reine
        // Werte/Parameter) landen getrennt in 'eingaenge_einfach'
        // (Nutzerentscheidung); Ausgaenge tragen ihre erkannte Art.
        if (in_array($typ, self::VIRTUAL_EINGANG_BEFEHL_TYPEN, true)) {
            foreach ($this->offeneVin as $v) {
                $this->virtEin[$v]['befehle'][] = array('titel' => self::text($r, 'Title'), 'muster' => self::text($r, 'Check'));
            }
        } elseif ($typ === 'VirtualOutCmd') {
            foreach ($this->offeneVout as $v) {
                $this->virtAus[$v]['befehle'][] = array(
                    'titel' => self::text($r, 'Title'),
                    'ein'   => self::attr($r, 'CmdOn'),
                    'aus'   => self::attr($r, 'CmdOff'),
                );
            }
        }
        if (isset(self::VIRTUAL_EINGANG_MIT_ADRESSE[$typ])) {
            // VirtualUdpIn traegt in der Praxis IMMER eine leere Address
            // (Nutzerbeleg 2026-09-15) - das Ziel ist der lokale Port.
            // Aufgenommen wird, wenn WENIGSTENS eine der beiden Angaben da ist.
            $adresse = self::text($r, 'Address');
            $port = self::attr($r, 'Port');
            if ($adresse === '' && $port === null) {
                return;
            }
            $rahmen['vin'] = count($this->virtEin);
            $this->virtEin[] = array(
                'art'     => self::VIRTUAL_EINGANG_MIT_ADRESSE[$typ],
                'titel'   => self::text($r, 'Title'),
                'adresse' => $adresse !== '' ? $adresse : null,
                'port'    => $port,
                // Abfragezyklus in Sekunden (Nutzerwunsch 2026-09-15) - nur
                // bei HTTP beobachtet, bei UDP leer.
                'zyklus'  => self::attr($r, 'Poll'),
                'befehle' => array(),
            );
            foreach ($this->offeneMs as $ms) {
                $this->miniserver[$ms]['ein'][] = $rahmen['vin'];
            }
        } elseif (in_array($typ, self::VIRTUAL_EINGANG_EINFACH, true)) {
            $einfach = array('titel' => self::text($r, 'Title'), 'beschreibung' => self::attr($r, 'Desc'));
            foreach ($this->offeneMs as $ms) {
                $this->miniserver[$ms]['einfach'][] = $einfach;
            }
        } elseif ($typ === 'VirtualOut') {
            $adresse = self::text($r, 'Address');
            if ($adresse === '') {
                return;
            }
            $rahmen['vout'] = count($this->virtAus);
            $this->virtAus[] = array(
                'art'     => self::virtualAusgangArt($adresse),
                'titel'   => self::text($r, 'Title'),
                'adresse' => $adresse,
                'befehle' => array(),
            );
            foreach ($this->offeneMs as $ms) {
                $this->miniserver[$ms]['aus'][] = $rahmen['vout'];
            }
        }
    }

    private function registerPruefen(\XMLReader $r): void
    {
        $modbusAdresse = self::text($r, 'ModbusAddress');
        if ($modbusAdresse === '' || !is_numeric($modbusAdresse)) {
            return;
        }
        $register = array(
            'titel'          => self::text($r, 'Title'),
            'iname'          => self::attr($r, 'IName'),
            'modbus_adresse' => (int)$modbusAdresse,
            'datentyp'       => self::attr($r, 'ModbusDataType'),
            'befehl'         => self::attr($r, 'ModbusCmd'),
            'zyklus'         => self::attr($r, 'ModbusPollingCycle'),
        );
        foreach ($this->offeneMb as $mb) {
            $this->modbus[$mb]['register'][] = $register;
        }
    }

    /**
     * Raum/Kategorie eines Hardware-Unterelements (Nutzerwunsch 2026-09-16:
     * "Raum und Kategorie gibt es vermutlich bei allen Extensions und deren
     * untergeordneten Geraeten ... ueberall hinzufuegen wo verfuegbar").
     * Physische Anschluesse und KNX-Punkte tragen IHRE EIGENE IoData; die
     * Geraete-Container (Lox1wireDevice/LoxDMXdevice/MusicExt) nie - dort
     * steckt der Raum am eingebetteten Baustein (Nutzerbeleg an drei echten
     * Dateien). Deshalb zwei Stufen: die eigene IoData, sonst der erste
     * Nachfahre mit einer aufloesbaren.
     *
     * @return array{0: ?string, 1: string} [Raum oder null, Kategorie ("" wenn unbekannt)]
     */
    private function raumVon(int $rid): array
    {
        list($eigen, $nachfahren) = $this->raumRef[$rid];
        $raum = $eigen !== null ? $eigen[0] : '';
        $kategorie = $eigen !== null ? $eigen[1] : '';
        if ($raum === '' || !isset($this->raeume[$raum])) {
            // Gesammelt am Ende der Nachfahren; die Reihenfolge der
            // Tiefensuche ist die ihrer Anfaenge (Knotennummer).
            usort($nachfahren, function (array $a, array $b): int {
                return $a[0] <=> $b[0];
            });
            foreach ($nachfahren as $n) {
                if (isset($this->raeume[$n[1]])) {
                    $raum = $n[1];
                    $kategorie = $n[2];
                    break;
                }
            }
        }
        if ($raum === '' || !isset($this->raeume[$raum])) {
            return array(null, '');
        }
        return array($this->raeume[$raum], isset($this->kategorien[$kategorie]) ? $this->kategorien[$kategorie] : '');
    }

    /** Baut aus dem Gesammelten das Modell in der Form, die die Aufrufer kennen. */
    private function modell(): array
    {
        $eintrag = function (int $id): array {
            $e = $this->eintraege[$id];
            foreach (array('anschluesse', 'geraete', 'gruppenadressen') as $liste) {
                $aus = array();
                foreach ($e[$liste] as $itemId) {
                    $daten = $this->items[$itemId]['daten'];
                    list($daten['raum'], $daten['kategorie']) = $this->raumVon($this->items[$itemId]['rid']);
                    $aus[] = $daten;
                }
                $e[$liste] = $aus;
            }
            return $e;
        };

        $objekte = array();
        foreach ($this->objekte as $o) {
            $raumUuid = $o['io'][0];
            if ($raumUuid === '' || !isset($this->raeume[$raumUuid])) {
                continue;
            }
            $kategorieUuid = $o['io'][1];
            $objekte[] = array(
                'name'      => $o['name'],
                'typ'       => $o['typ'],
                'raum'      => $this->raeume[$raumUuid],
                'kategorie' => isset($this->kategorien[$kategorieUuid]) ? $this->kategorien[$kategorieUuid] : '',
                'uuid'      => $o['uuid'],
            );
        }

        $miniserver = array();
        foreach ($this->miniserver as $ms) {
            $miniserver[] = array(
                'name'         => $ms['name'],
                'modell'       => $ms['modell'],
                'serial'       => $ms['serial'],
                'hardware'     => array_map($eintrag, $ms['hardware']),
                'modbus'       => array('server' => array_map(function (int $id): array {
                    return $this->modbus[$id];
                }, $ms['modbus'])),
                'virtuelle_io' => array(
                    'eingaenge'         => array_map(function (int $id): array {
                        return $this->virtEin[$id];
                    }, $ms['ein']),
                    'eingaenge_einfach' => $ms['einfach'],
                    'ausgaenge'         => array_map(function (int $id): array {
                        return $this->virtAus[$id];
                    }, $ms['aus']),
                ),
            );
        }

        list($nutzer, $nutzergruppen) = $this->nutzerAufloesen();
        return array(
            'kopf'                 => $this->kopf,
            'raeume'               => $this->raeume,
            'kategorien'           => $this->kategorien,
            'hardware_anlagenweit' => array_map($eintrag, $this->anlagenweit),
            'nutzer'               => $nutzer,
            'nutzergruppen'        => $nutzergruppen,
            'objekte'              => $objekte,
            'miniserver'           => $miniserver,
        );
    }

    /** @return array{0: array<int, array>, 1: array<int, array>} [Nutzer, Nutzergruppen] */
    private function nutzerAufloesen(): array
    {
        $nutzerNachUuid = $this->nutzerNachUuid;
        foreach ($this->gruppenRoh as $g) {
            foreach ($g['mitglieder_uuids'] as $uuid) {
                if (!isset($nutzerNachUuid[$uuid])) {
                    continue;
                }
                $nutzerNachUuid[$uuid]['gruppen'][] = $g['name'];
                if ($g['vollzugriff']) {
                    $nutzerNachUuid[$uuid]['rolle'] = 'Administrator';
                }
            }
        }
        foreach ($nutzerNachUuid as $uuid => $n) {
            if ($n['hauptbenutzer']) {
                $nutzerNachUuid[$uuid]['rolle'] = 'Administrator';
            }
        }

        $nutzergruppen = array();
        foreach ($this->gruppenRoh as $g) {
            $mitglieder = array();
            foreach ($g['mitglieder_uuids'] as $uuid) {
                if (isset($nutzerNachUuid[$uuid])) {
                    $mitglieder[] = $nutzerNachUuid[$uuid]['name'];
                }
            }
            $nutzergruppen[] = array('name' => $g['name'], 'vollzugriff' => $g['vollzugriff'], 'mitglieder' => $mitglieder);
        }
        return array(array_values($nutzerNachUuid), $nutzergruppen);
    }


    /**
     * Was beim Lesen schiefging, so genau, dass es sich beheben laesst: Art,
     * Meldung von libxml oder PHP, Fundstelle mit Auszug, Kennzeichen der
     * Datei und der Umgebung. Die Partner-UI zeigt es im Reiter Dokumentation.
     *
     * @return array{art:string,meldung:string,zeile:int,spalte:int,auszug:string,groesse:int,sha256:string,config:string,php:string,libxml:string}
     */
    private static function fehler(string $art, string $pfad, string $meldung, int $zeile = 0, int $spalte = 0): array
    {
        $groesse = is_file($pfad) ? (int)@filesize($pfad) : 0;
        $sha = $groesse > 0 ? (string)@hash_file('sha256', $pfad) : '';
        $config = '';
        if ($groesse > 0) {
            $kopf = (string)@file_get_contents($pfad, false, null, 0, 8192);
            if (preg_match('/<C\s+Type="Document"[^>]*\sConfigVersion="([^"]*)"/', $kopf, $m) === 1) {
                $config = $m[1];
            }
        }
        return array(
            'art'     => $art,
            'meldung' => $meldung,
            'zeile'   => $zeile,
            'spalte'  => $spalte,
            'auszug'  => $zeile > 0 ? self::auszug($pfad, $zeile, $spalte) : '',
            'groesse' => $groesse,
            'sha256'  => $sha,
            'config'  => $config,
            'php'     => PHP_VERSION,
            'libxml'  => defined('LIBXML_DOTTED_VERSION') ? LIBXML_DOTTED_VERSION : '',
        );
    }

    /**
     * Bis zu 60 Byte der Zeile $zeile um Spalte $spalte; jedes Byte ausserhalb
     * von druckbarem ASCII als \xNN, damit ein Kodierungsfehler sichtbar wird
     * statt als Ersatzzeichen zu verschwinden.
     */
    private static function auszug(string $pfad, int $zeile, int $spalte): string
    {
        $fh = @fopen($pfad, 'rb');
        if ($fh === false) {
            return '';
        }
        $text = '';
        for ($i = 1; $i <= $zeile; $i++) {
            $text = fgets($fh);
            if ($text === false) {
                $text = '';
                break;
            }
        }
        fclose($fh);
        $text = rtrim($text, "\r\n");
        $start = max(0, $spalte - 31);
        $stueck = substr($text, $start, 60);
        $aus = $start > 0 ? '…' : '';
        $n = strlen($stueck);
        for ($i = 0; $i < $n; $i++) {
            $o = ord($stueck[$i]);
            $aus .= ($o >= 0x20 && $o < 0x7F) ? $stueck[$i] : sprintf('\\x%02X', $o);
        }
        return $aus . ($start + 60 < strlen($text) ? '…' : '');
    }


    /**
     * Reichert jeden Hardware-Eintrag (anlagenweit UND je Miniserver) um
     * sein bekanntes 'firmware' an, sofern die Seriennummer in
     * $firmwareJeSerial vorkommt - siehe ausDatei()'s Parameterdoku.
     */
    private static function wendeFirmwareAn(array $modell, array $firmwareJeSerial): array
    {
        $anreichern = function (array $eintrag) use ($firmwareJeSerial): array {
            $eintrag['firmware'] = ($eintrag['serial'] !== null && isset($firmwareJeSerial[$eintrag['serial']]))
                ? $firmwareJeSerial[$eintrag['serial']] : null;
            return $eintrag;
        };
        $modell['hardware_anlagenweit'] = array_map($anreichern, $modell['hardware_anlagenweit']);
        foreach ($modell['miniserver'] as $i => $ms) {
            $modell['miniserver'][$i]['hardware'] = array_map($anreichern, $ms['hardware']);
        }
        return $modell;
    }

    /**
     * uuid => Desc aller Knoten mit Attribut U und nicht leerem Desc
     * (die Beschreibung eines Bausteins in Loxone Config). Streamend per
     * XMLReader, weil Projektdateien zig MB gross werden; bei jedem Fehler
     * ein leeres Array.
     *
     * @return array<string,string>
     */
    public static function beschreibungenAusDatei(string $pfad): array
    {
        $ergebnis = array();
        if (!is_file($pfad) || !class_exists('XMLReader')) {
            return $ergebnis;
        }
        $r = new \XMLReader();
        libxml_use_internal_errors(true);
        try {
            if (!@$r->open(XmlQuelle::uri($pfad), null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE)) {
                return array();
            }
            while (@$r->read()) {
                if ($r->nodeType !== \XMLReader::ELEMENT || !$r->hasAttributes) {
                    continue;
                }
                $u = $r->getAttribute('U');
                $d = $r->getAttribute('Desc');
                if ($u !== null && $u !== '' && $d !== null && trim($d) !== '') {
                    $ergebnis[$u] = $d;
                }
            }
            // read() endet auch bei einem Fehler mit false: ein kaputtes
            // Dokument liefert lieber nichts als eine Teilmenge.
            if (libxml_get_errors()) {
                $ergebnis = array();
            }
        } catch (\Throwable $e) {
            $ergebnis = array();
        }
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        $r->close();
        return $ergebnis;
    }


    /** Anzeigename zum Typcode (dieselben Codes meldet der Agent als mstype). */
    public static function modellName(string $code): string
    {
        return self::MINISERVER_MODELL[$code] ?? ('Miniserver (Typ ' . $code . ')');
    }

    /** Acht Ziffern ("17010703") -> Punktnotation ("17.1.7.3") - dieselbe Regel wie FM\LoxoneDatei (eigene Kopie, reine 5-Zeilen-Funktion). */
    private static function firmwareFormatieren(?string $s): ?string
    {
        if ($s === null) {
            return null;
        }
        if (preg_match('/\A\d{8}\z/', $s) !== 1) {
            return $s;
        }
        $teile = array();
        foreach (str_split($s, 2) as $paar) {
            $teile[] = (string)(int)$paar;
        }
        return implode('.', $teile);
    }

    /**
     * Typspezifische Zusatzattribute je Hardware-Knoten, ueber das generische
     * 'adresse'-Feld (Addr) hinaus (Nutzerwunsch 2026-09-15: "bei den
     * Integrationen und den Interkoms ... da muss es noch mehr geben ...
     * z.B. Adressen. Eventuell auch noch mehr"). Nutzerbeleg an
     * einer echten Projektdatei (Plugin/IntercomDevice) und
     * loxforum.Loxone (NetworkDevice). Reihenfolge der Schluessel = Reihenfolge
     * der Anzeige.
     *
     * Die Zugangsdaten (`IntercomDevice.VideoUser`/`VideoPwd`/
     * `IntAudioUser`/`ExtAudioUser`/`AudioPwd`, `NetworkDevice.IAU`/`EAU`/
     * `APWD`) sind ausdruecklich MIT dabei (Nutzerwunsch 2026-09-15:
     * "zugangsdatenfelder der interkoms etc. mit aufnehmen") - eine
     * fruehere Fassung hatte sie bewusst weggelassen, das wurde vom Nutzer
     * ausdruecklich zurueckgenommen. Die Dokumentation traegt dadurch
     * Klartext-Zugangsdaten, genau wie schon bei virtuellen Ein-/
     * Ausgaengen - deshalb bleibt der Endpunkt an die Rolle
     * betrachter_backup gebunden (siehe ui/dokumentation.php).
     *
     * BEWUSST WEITERHIN NICHT ausgelesen: `Plugin.CA`, das volle
     * X.509-Zertifikat im PEM-Format (mehrere KB Text, keine Tabellenzeile
     * wert und ohnehin kein Geheimnis, aber auch keine fuer den Kunden
     * lesbare Information).
     */
    private static function hardwareZusatzDetails(\XMLReader $r, string $typ): array
    {
        $felder = array();
        if ($typ === 'Plugin') {
            $felder = array('Beschreibung' => 'Desc');
        } elseif ($typ === 'IntercomDevice') {
            $felder = array(
                'Video (intern)'  => 'IntVideoUrl', 'Video (extern)' => 'ExtVideoUrl',
                'Schnappschuss'   => 'IntAlertImage',
                'Audio (intern)'  => 'IntAudioHost', 'Audio (extern)' => 'ExtAudioHost',
                'Proxy-Port'      => 'ProxyPort', 'UDP-Port' => 'UdpPort',
                // Zugangsdaten (Nutzerwunsch 2026-09-15: "zugangsdatenfelder
                // der interkoms etc. mit aufnehmen" - ausdruecklich UEBER die
                // anfaengliche Zurueckhaltung hinweg).
                'Video-Benutzer'  => 'VideoUser', 'Video-Passwort' => 'VideoPwd',
                'Audio-Benutzer (intern)' => 'IntAudioUser', 'Audio-Benutzer (extern)' => 'ExtAudioUser',
                'Audio-Passwort' => 'AudioPwd',
            );
        } elseif ($typ === 'NetworkDevice') {
            $felder = array(
                'Video-Adresse' => 'VUrl', 'Audio-Adresse' => 'AUrl',
                // Zugangsdaten, siehe IntercomDevice oben.
                'Audio-Benutzer (intern)' => 'IAU', 'Audio-Benutzer (extern)' => 'EAU', 'Audio-Passwort' => 'APWD',
            );
        } elseif ($typ === 'LanInt') {
            $felder = array('Port' => 'Pt');
        }
        $details = array();
        foreach ($felder as $label => $attr) {
            $wert = self::attr($r, $attr);
            if ($wert !== null) {
                $details[$label] = $wert;
            }
        }
        return $details;
    }

    /** Praefix-Erkennung eines virtuellen Ausgangs - siehe VIRTUAL_AUSGANG_PRAEFIXE. */
    private static function virtualAusgangArt(string $adresse): string
    {
        $adresseKlein = strtolower($adresse);
        foreach (self::VIRTUAL_AUSGANG_PRAEFIXE as $praefix => $art) {
            if (strpos($adresseKlein, strtolower($praefix)) === 0) {
                return $art;
            }
        }
        return 'http';
    }
}
