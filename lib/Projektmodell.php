<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/XmlQuelle.php';

final class Projektmodell
{

    private const HARDWARE_TYPEN = array(
        'LoxLIVE', 'LoxMORE', 'LoxREL', 'LoxTree', 'LoxAIR', 'CommDMX', 'Comm1wire', 'LoxKnx', 'NetworkDevice',
        'LoxAinV2', 'LoxAout', 'LoxDali', 'LoxDigin', 'LoxDIMM', 'LoxOCEAN',
        'Comm232', 'Comm485', 'LoxInternorm', 'MBusExtension', 'SchuecoExtension',

        'LoxAIRDevice',

        'LanInt', 'Plugin', 'IntercomDevice',
    );

    private const ANLAGENWEITE_HARDWARE_TYPEN = array('MTablet', 'AudioServer');

    private const MINISERVER_MODELL = array(
        ''  => 'Miniserver Gen. 1',
        '0' => 'Miniserver Gen. 1',
        '1' => 'Miniserver Go Gen. 1',
        '2' => 'Miniserver Gen. 2',
        '3' => 'Miniserver Go Gen. 2',
        '4' => 'Miniserver Compact',
    );

    private const ANSCHLUSS_ART = array(
        'DigitalIn' => 'eingang', 'Actor' => 'ausgang', 'VoltageIn' => 'analog',

        'LoxAIRsensor' => 'eingang', 'LoxAIRactor' => 'ausgang', 'LoxAIRAsensor' => 'analog',

        'Dimmer' => 'ausgang',

        'VoltageOut' => 'ausgang',

        'LoxAIRAactor' => 'ausgang',

        'DimCurrentIn' => 'analog',
    );

    private const VIRTUAL_EINGANG_MIT_ADRESSE = array('VirtualHttpIn' => 'http', 'VirtualUdpIn' => 'udp');

    private const VIRTUAL_EINGANG_BEFEHL_TYPEN = array('VirtualHttpInCmd', 'VirtualUdpInCmd');

    private const VIRTUAL_EINGANG_EINFACH = array('VirtualIn', 'VirtualTextIn');

    private const VIRTUAL_AUSGANG_PRAEFIXE = array(
        '/dev/udp/'     => 'udp',
        '/dev/tcp/'     => 'tcp',
        'wol://'        => 'wol',
        'miniserver://' => 'gateway',
    );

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

        'MusicExt',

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

    private const GERAETE_TYPEN = array(
        'Lox1wireDevice', 'LoxDMXdevice', 'MusicExt', 'TreeDevice', 'DaliDevice', 'LoxInternormDevice', 'LoxOCEANDevice',
    );

    private $raeume = array();

    private $kategorien = array();

    private $nutzerNachUuid = array();

    private $gruppenRoh = array();

    private $kopf = array();

    private $objekte = array();

    private $eintraege = array();

    private $items = array();

    private $raumRef = array();

    private $anlagenweit = array();

    private $miniserver = array();

    private $modbus = array();

    private $virtEin = array();

    private $virtAus = array();

    private $offeneMs = array();
    private $offeneAw = array();
    private $offeneMb = array();
    private $offeneVin = array();
    private $offeneVout = array();
    private $offeneRid = array();

    private function __construct()
    {
    }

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

    private static function weiter(\XMLReader $r, bool &$kaputt): bool
    {
        try {
            return @$r->read();
        } catch (\Throwable $e) {
            $kaputt = true;
            return false;
        }
    }

    private function durchlaufen(\XMLReader $r, ?string &$wurzel): bool
    {
        $stapel = array();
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

    private static function attr(\XMLReader $r, string $name): ?string
    {
        $wert = $r->getAttribute($name);
        return ($wert === null || $wert === '') ? null : $wert;
    }

    private static function text(\XMLReader $r, string $name): string
    {
        return (string)$r->getAttribute($name);
    }

    private static function attrAlsInt(\XMLReader $r, string $name): ?int
    {
        $wert = self::text($r, $name);
        return ($wert !== '' && is_numeric($wert)) ? (int)$wert : null;
    }

    private function anfang(\XMLReader $r, array &$eltern, int $nr): array
    {
        $typ = self::text($r, 'Type');
        $rahmen = array('typ' => $typ, 'nr' => $nr, 'io' => null, 'hwNah' => $eltern['hwNah']);

        if ($r->localName === 'IoData' && $eltern['io'] === null) {
            $eltern['io'] = array(self::text($r, 'Pr'), self::text($r, 'Cr'));
        }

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

        if (!isset(self::ausschluss()[$typ])) {
            $this->objekte[$nr] = array('name' => self::text($r, 'Title'), 'typ' => $typ, 'uuid' => self::text($r, 'U'), 'io' => null);
            $rahmen['obj'] = true;
        }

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

    private static function ausschluss(): array
    {
        static $a = null;
        if ($a === null) {
            $a = array_fill_keys(self::OBJEKT_AUSSCHLUSS, true);
        }
        return $a;
    }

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

    private function innenItem(\XMLReader $r, string $typ, string $elternTyp): ?array
    {
        if (isset(self::ANSCHLUSS_ART[$typ])) {
            $iname = self::text($r, 'IName');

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

            return array('liste' => 'geraete', 'daten' => array(
                'titel'        => self::text($r, 'Title'),

                'seriennummer' => self::attr($r, 'ROMID') ?? self::attr($r, 'Serial'),
                'typ'          => $typ,
            ));
        }
        if ($typ === 'EIBactor' || $typ === 'EIBsensor') {

            $adresse = self::text($r, 'EibAddr');
            if ($adresse === '') {
                return null;
            }
            return array('liste' => 'gruppenadressen', 'daten' => array(
                'adresse'  => $adresse,
                'titel'    => self::text($r, 'Title'),
                'richtung' => $typ === 'EIBactor' ? 'aktor' : 'sensor',
                'iname'    => self::attr($r, 'IName'),

                'eib_typ'  => self::attr($r, 'EIBType'),
            ));
        }
        return null;
    }

    private function neuerEintrag(\XMLReader $r, string $typ): int
    {
        $this->eintraege[] = array(
            'typ'                    => $typ,

            'miniserver_modell'      => $typ === 'LoxLIVE' ? self::modellName(self::text($r, 'Miniserver')) : null,

            'protokoll'              => self::attr($r, 'Protocol'),
            'tid'                    => self::attr($r, 'TId'),
            'subtyp'                 => self::attr($r, 'SubType'),

            'eingebaut'              => self::text($r, 'IDev') === 'true',

            'serial'                 => self::attr($r, 'Serial') ?? self::attr($r, 'MAC'),
            'titel'                  => self::text($r, 'Title'),

            'hwversion'              => self::attr($r, 'HwVersion'),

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

    private function raumVon(int $rid): array
    {
        list($eigen, $nachfahren) = $this->raumRef[$rid];
        $raum = $eigen !== null ? $eigen[0] : '';
        $kategorie = $eigen !== null ? $eigen[1] : '';
        if ($raum === '' || !isset($this->raeume[$raum])) {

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

    public static function modellName(string $code): string
    {
        return self::MINISERVER_MODELL[$code] ?? ('Miniserver (Typ ' . $code . ')');
    }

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

                'Video-Benutzer'  => 'VideoUser', 'Video-Passwort' => 'VideoPwd',
                'Audio-Benutzer (intern)' => 'IntAudioUser', 'Audio-Benutzer (extern)' => 'ExtAudioUser',
                'Audio-Passwort' => 'AudioPwd',
            );
        } elseif ($typ === 'NetworkDevice') {
            $felder = array(
                'Video-Adresse' => 'VUrl', 'Audio-Adresse' => 'AUrl',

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
