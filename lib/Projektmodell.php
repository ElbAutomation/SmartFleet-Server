<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM;

use SimpleXMLElement;

require_once __DIR__ . '/XmlQuelle.php';

final class Projektmodell
{

    private const MODELL_VERSION = 18;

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

    public static function ausDatei(string $pfad, array $firmwareJeSerial = array(), ?array &$fehler = null): ?array
    {
        $fehler = null;
        if (!is_file($pfad)) {
            $fehler = self::fehler('datei', $pfad, 'Datei nicht gefunden');
            return null;
        }
        if (!function_exists('simplexml_load_file')) {
            $fehler = self::fehler('erweiterung', $pfad, 'PHP-Erweiterung SimpleXML fehlt');
            return null;
        }
        $vorher = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $xml = @simplexml_load_file(XmlQuelle::uri($pfad), 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        $xmlFehler = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($vorher);
        if ($xml === false) {
            $erster = null;
            foreach ($xmlFehler as $e) {
                if ($e->level >= LIBXML_ERR_ERROR) {
                    $erster = $e;
                    break;
                }
            }
            $fehler = $erster === null
                ? self::fehler('xml', $pfad, 'XML nicht lesbar')
                : self::fehler('xml', $pfad, trim($erster->message), (int)$erster->line, (int)$erster->column);
            return null;
        }

        try {
            return self::auswerten($xml, $firmwareJeSerial, $pfad, $fehler);
        } catch (\Throwable $e) {
            $fehler = self::fehler('intern', $pfad, get_class($e) . ': ' . $e->getMessage()
                . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            return null;
        }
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

    private static function auswerten(SimpleXMLElement $xml, array $firmwareJeSerial, string $pfad, ?array &$fehler): ?array
    {
        $doc = null;
        foreach ($xml->children() as $kind) {
            if ((string)$kind['Type'] === 'Document') {
                $doc = $kind;
                break;
            }
        }
        if ($doc === null) {
            $fehler = self::fehler('kein_dokument', $pfad, 'Kein Knoten <C Type="Document"> unter dem Wurzelelement <' . $xml->getName() . '>');
            return null;
        }

        list($raeume, $kategorien) = self::sammlePlaetzeUndKategorien($doc);
        $hardwareAnlagenweit = self::sammleAnlagenweiteHardware($doc, $raeume, $kategorien);
        list($nutzer, $nutzergruppen) = self::sammleNutzer($doc);

        $objekte = self::sammleObjekte($doc, $raeume, $kategorien);

        $miniserverListe = array();
        foreach (self::alleKnoten($doc) as $knoten) {
            if ((string)$knoten['Type'] !== 'LoxLIVE') {
                continue;
            }
            $miniserverListe[] = array(
                'name'         => (string)$knoten['Title'],
                'modell'       => self::miniserverModellLabel($knoten),
                'serial'       => self::attrOderNull($knoten, 'Serial'),
                'hardware'     => self::sammleHardware($knoten, $raeume, $kategorien),
                'modbus'       => self::sammleModbus($knoten),
                'virtuelle_io' => self::sammleVirtuelleIo($knoten),
            );
        }

        $modell = array(
            'kopf'                => self::sammleKopf($doc),
            'raeume'              => $raeume,
            'kategorien'          => $kategorien,
            'hardware_anlagenweit' => $hardwareAnlagenweit,
            'nutzer'              => $nutzer,
            'nutzergruppen'       => $nutzergruppen,
            'objekte'             => $objekte,
            'miniserver'          => $miniserverListe,
        );
        return $firmwareJeSerial === array() ? $modell : self::wendeFirmwareAn($modell, $firmwareJeSerial);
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

    public static function ausDateiGecacht(string $pfad, string $cachePfad, string $quelleSha256, array $firmwareJeSerial = array(), ?array &$fehler = null): ?array
    {
        $fehler = null;
        $cache = self::ladeCache($cachePfad, $quelleSha256);
        if ($cache !== null) {
            return $cache;
        }
        $modell = self::ausDatei($pfad, $firmwareJeSerial, $fehler);
        if ($modell !== null) {
            self::schreibeCache($cachePfad, $quelleSha256, $modell);
        }
        return $modell;
    }

    private const BESCHREIBUNGEN_VERSION = 2;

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

    public static function beschreibungenGecacht(string $pfad, string $cachePfad, string $quelleSha256): array
    {
        if (is_file($cachePfad)) {
            $roh = @file_get_contents($cachePfad);
            $d = $roh === false ? null : json_decode($roh, true);
            if (is_array($d) && isset($d['quelle_sha256'], $d['version'], $d['beschreibungen'])
                && $d['quelle_sha256'] === $quelleSha256 && $d['version'] === self::BESCHREIBUNGEN_VERSION
                && is_array($d['beschreibungen'])) {
                return $d['beschreibungen'];
            }
        }
        $b = self::beschreibungenAusDatei($pfad);
        $json = json_encode(
            array('quelle_sha256' => $quelleSha256, 'version' => self::BESCHREIBUNGEN_VERSION, 'beschreibungen' => (object)$b),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($json !== false) {
            @mkdir(dirname($cachePfad), 0750, true);
            $tmp = $cachePfad . '.tmp-' . bin2hex(random_bytes(8));
            if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $cachePfad)) {
                @unlink($tmp);
            }
        }
        return $b;
    }

    private static function ladeCache(string $cachePfad, string $quelleSha256): ?array
    {
        if (!is_file($cachePfad)) {
            return null;
        }
        $roh = @file_get_contents($cachePfad);
        if ($roh === false) {
            return null;
        }
        $daten = json_decode($roh, true);
        if (!is_array($daten) || !isset($daten['quelle_sha256'], $daten['modell'], $daten['modell_version'])
            || $daten['quelle_sha256'] !== $quelleSha256 || $daten['modell_version'] !== self::MODELL_VERSION
            || !is_array($daten['modell'])) {
            return null;
        }
        return $daten['modell'];
    }

    private static function schreibeCache(string $cachePfad, string $quelleSha256, array $modell): void
    {
        $json = json_encode(
            array('quelle_sha256' => $quelleSha256, 'modell_version' => self::MODELL_VERSION, 'modell' => $modell),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($json === false) {
            return;
        }
        @mkdir(dirname($cachePfad), 0750, true);
        $tmp = $cachePfad . '.tmp-' . bin2hex(random_bytes(8));
        if (@file_put_contents($tmp, $json) === false) {
            return;
        }
        if (!@rename($tmp, $cachePfad)) {
            @unlink($tmp);
        }
    }

    private static function alleKnoten(SimpleXMLElement $wurzel): \Generator
    {
        foreach ($wurzel->children() as $kind) {
            yield $kind;
            yield from self::alleKnoten($kind);
        }
    }

    private static function alleKnotenBisHardware(SimpleXMLElement $wurzel): \Generator
    {
        foreach ($wurzel->children() as $kind) {
            yield $kind;
            if (in_array((string)$kind['Type'], self::HARDWARE_TYPEN, true)) {
                continue;
            }
            yield from self::alleKnotenBisHardware($kind);
        }
    }

    private static function attrOderNull(SimpleXMLElement $knoten, string $name): ?string
    {
        $wert = (string)$knoten[$name];
        return $wert !== '' ? $wert : null;
    }

    private static function attrAlsInt(SimpleXMLElement $knoten, string $name): ?int
    {
        $wert = (string)$knoten[$name];
        return ($wert !== '' && is_numeric($wert)) ? (int)$wert : null;
    }

    private static function miniserverModellLabel(SimpleXMLElement $knoten): string
    {
        return self::modellName((string)$knoten['Miniserver']);
    }

    public static function modellName(string $code): string
    {
        return self::MINISERVER_MODELL[$code] ?? ('Miniserver (Typ ' . $code . ')');
    }

    private static function sammlePlaetzeUndKategorien(SimpleXMLElement $doc): array
    {
        $raeume = array();
        $kategorien = array();
        foreach (self::alleKnoten($doc) as $knoten) {
            $typ = (string)$knoten['Type'];
            $uuid = (string)$knoten['U'];
            if ($uuid === '') {
                continue;
            }
            if ($typ === 'Place') {
                $raeume[$uuid] = (string)$knoten['Title'];
            } elseif ($typ === 'Category') {
                $kategorien[$uuid] = (string)$knoten['Title'];
            }
        }
        return array($raeume, $kategorien);
    }

    private static function sammleNutzer(SimpleXMLElement $doc): array
    {
        $nutzerNachUuid = array();
        $gruppenRoh = array();
        foreach (self::alleKnoten($doc) as $knoten) {
            $typ = (string)$knoten['Type'];
            if ($typ === 'User') {
                $nutzerNachUuid[(string)$knoten['U']] = array(
                    'name'          => (string)$knoten['Title'],
                    'hauptbenutzer' => ((string)$knoten['Main']) === 'true',
                    'email'         => self::attrOderNull($knoten, 'Ema'),
                    'telefon'       => self::attrOderNull($knoten, 'Phn'),
                    'gruppen'       => array(),
                    'rolle'         => 'Benutzer',
                );
            } elseif ($typ === 'UserGroup') {
                if ((string)$knoten['UgType'] === '3') {
                    continue;
                }
                $mitgliederUuids = array_values(array_filter(explode(',', (string)$knoten['User']), function (string $u): bool {
                    return $u !== '';
                }));
                $gruppenRoh[] = array(
                    'name'             => (string)$knoten['Title'],
                    'vollzugriff'      => ((string)$knoten['UgType']) === '4',
                    'mitglieder_uuids' => $mitgliederUuids,
                );
            }
        }

        foreach ($gruppenRoh as $g) {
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

        $nutzer = array_values($nutzerNachUuid);
        $nutzergruppen = array();
        foreach ($gruppenRoh as $g) {
            $mitglieder = array();
            foreach ($g['mitglieder_uuids'] as $uuid) {
                if (isset($nutzerNachUuid[$uuid])) {
                    $mitglieder[] = $nutzerNachUuid[$uuid]['name'];
                }
            }
            $nutzergruppen[] = array('name' => $g['name'], 'vollzugriff' => $g['vollzugriff'], 'mitglieder' => $mitglieder);
        }
        return array($nutzer, $nutzergruppen);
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

    private static function sammleKopf(SimpleXMLElement $doc): array
    {
        return array(
            'ersteller'     => self::attrOderNull($doc, 'Creator'),
            'kunde'         => self::attrOderNull($doc, 'Cust'),
            'titel'         => self::attrOderNull($doc, 'Title'),
            'firmware_ziel' => self::firmwareFormatieren(self::attrOderNull($doc, 'ConfigVersion')),
            'datum'         => self::attrOderNull($doc, 'Date'),
            'ort'           => self::attrOderNull($doc, 'Town'),
        );
    }

    private static function hardwareZusatzDetails(SimpleXMLElement $knoten): array
    {
        $typ = (string)$knoten['Type'];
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
            $wert = self::attrOderNull($knoten, $attr);
            if ($wert !== null) {
                $details[$label] = $wert;
            }
        }
        return $details;
    }

    private static function ioDataRaumKategorie(SimpleXMLElement $knoten): array
    {
        foreach ($knoten->children() as $kind) {
            if ($kind->getName() === 'IoData') {
                return array((string)$kind['Pr'], (string)$kind['Cr']);
            }
        }
        return array('', '');
    }

    private static function raumUndKategorie(SimpleXMLElement $knoten, array $raeume, array $kategorien): array
    {
        list($raumUuid, $kategorieUuid) = self::ioDataRaumKategorie($knoten);
        if ($raumUuid === '' || !isset($raeume[$raumUuid])) {
            foreach (self::alleKnoten($knoten) as $nachfahre) {
                list($kandidatRaum, $kandidatKategorie) = self::ioDataRaumKategorie($nachfahre);
                if ($kandidatRaum !== '' && isset($raeume[$kandidatRaum])) {
                    $raumUuid = $kandidatRaum;
                    $kategorieUuid = $kandidatKategorie;
                    break;
                }
            }
        }
        if ($raumUuid === '' || !isset($raeume[$raumUuid])) {
            return array(null, '');
        }
        return array($raeume[$raumUuid], isset($kategorien[$kategorieUuid]) ? $kategorien[$kategorieUuid] : '');
    }

    private static function istAlternativeGeraeteAnsicht(SimpleXMLElement $knoten): bool
    {
        $eltern = $knoten->xpath('..');
        return !empty($eltern) && (string)$eltern[0]['Type'] === 'LoxDeviceCaption';
    }

    private static function istKabelbruchUeberwachung(SimpleXMLElement $knoten): bool
    {
        if ((string)$knoten['Type'] !== 'DigitalIn') {
            return false;
        }
        $eltern = $knoten->xpath('..');
        return !empty($eltern) && (string)$eltern[0]['Type'] === 'LoxAinV2';
    }

    private static function baueHardwareEintrag(SimpleXMLElement $knoten, iterable $innereKnoten, array $raeume, array $kategorien): array
    {
        $eintrag = array(
            'typ'                    => (string)$knoten['Type'],

            'miniserver_modell'      => ((string)$knoten['Type'] === 'LoxLIVE') ? self::miniserverModellLabel($knoten) : null,

            'protokoll'              => self::attrOderNull($knoten, 'Protocol'),
            'tid'                    => self::attrOderNull($knoten, 'TId'),
            'subtyp'                 => self::attrOderNull($knoten, 'SubType'),

            'eingebaut'              => ((string)$knoten['IDev']) === 'true',

            'serial'                 => self::attrOderNull($knoten, 'Serial') ?? self::attrOderNull($knoten, 'MAC'),
            'titel'                  => (string)$knoten['Title'],

            'hwversion'              => self::attrOderNull($knoten, 'HwVersion'),

            'adresse'                => self::attrOderNull($knoten, 'Addr'),
            'schaltschrank'          => self::attrOderNull($knoten, 'SwitchBoard'),
            'schaltschrank_reihe'    => self::attrAlsInt($knoten, 'SwitchBoardRow'),
            'schaltschrank_position' => self::attrAlsInt($knoten, 'SwitchBoardPos'),
            'details'                => self::hardwareZusatzDetails($knoten),
            'anschluesse'            => array(),
            'geraete'                => array(),

            'gruppenadressen'        => array(),
        );
        foreach ($innereKnoten as $kind) {
            $kindTyp = (string)$kind['Type'];
            $iname = (string)$kind['IName'];
            if (isset(self::ANSCHLUSS_ART[$kindTyp]) && $iname !== ''
                && !self::istAlternativeGeraeteAnsicht($kind) && !self::istKabelbruchUeberwachung($kind)) {
                list($raum, $kategorie) = self::raumUndKategorie($kind, $raeume, $kategorien);
                $eintrag['anschluesse'][] = array(
                    'iname'        => $iname,
                    'titel'        => (string)$kind['Title'],
                    'beschreibung' => self::attrOderNull($kind, 'Desc'),
                    'art'          => self::ANSCHLUSS_ART[$kindTyp],
                    'raum'         => $raum,
                    'kategorie'    => $kategorie,
                );
            } elseif ($kindTyp === 'Lox1wireDevice' || $kindTyp === 'LoxDMXdevice' || $kindTyp === 'MusicExt'
                || $kindTyp === 'TreeDevice' || $kindTyp === 'DaliDevice' || $kindTyp === 'LoxInternormDevice'
                || $kindTyp === 'LoxOCEANDevice') {

                list($raum, $kategorie) = self::raumUndKategorie($kind, $raeume, $kategorien);
                $eintrag['geraete'][] = array(
                    'titel'        => (string)$kind['Title'],

                    'seriennummer' => self::attrOderNull($kind, 'ROMID') ?? self::attrOderNull($kind, 'Serial'),
                    'typ'          => $kindTyp,
                    'raum'         => $raum,
                    'kategorie'    => $kategorie,
                );
            } elseif ($kindTyp === 'EIBactor' || $kindTyp === 'EIBsensor') {
                $adresse = (string)$kind['EibAddr'];
                if ($adresse === '') {
                    continue;
                }
                list($raum, $kategorie) = self::raumUndKategorie($kind, $raeume, $kategorien);
                $eintrag['gruppenadressen'][] = array(
                    'adresse'  => $adresse,
                    'titel'    => (string)$kind['Title'],
                    'richtung' => $kindTyp === 'EIBactor' ? 'aktor' : 'sensor',
                    'iname'    => self::attrOderNull($kind, 'IName'),

                    'eib_typ'  => self::attrOderNull($kind, 'EIBType'),
                    'raum'     => $raum,
                    'kategorie' => $kategorie,
                );
            }
        }
        return $eintrag;
    }

    private static function sammleHardware(SimpleXMLElement $wurzel, array $raeume, array $kategorien): array
    {
        $kandidaten = array();
        if (in_array((string)$wurzel['Type'], self::HARDWARE_TYPEN, true)) {
            $kandidaten[] = $wurzel;
        }
        foreach (self::alleKnoten($wurzel) as $knoten) {
            $kandidaten[] = $knoten;
        }

        $out = array();
        foreach ($kandidaten as $knoten) {
            if (!in_array((string)$knoten['Type'], self::HARDWARE_TYPEN, true)) {
                continue;
            }
            $out[] = self::baueHardwareEintrag($knoten, self::alleKnotenBisHardware($knoten), $raeume, $kategorien);
        }
        return $out;
    }

    private static function sammleAnlagenweiteHardware(SimpleXMLElement $doc, array $raeume, array $kategorien): array
    {
        $out = array();
        foreach (self::alleKnoten($doc) as $knoten) {
            if (!in_array((string)$knoten['Type'], self::ANLAGENWEITE_HARDWARE_TYPEN, true)) {
                continue;
            }
            $out[] = self::baueHardwareEintrag($knoten, self::alleKnoten($knoten), $raeume, $kategorien);
        }
        return $out;
    }

    private static function sammleModbus(SimpleXMLElement $wurzel): array
    {
        $server = array();
        foreach (self::alleKnoten($wurzel) as $knoten) {
            if ((string)$knoten['Type'] !== 'ModbusServer') {
                continue;
            }
            $register = array();
            foreach (self::alleKnoten($knoten) as $kind) {
                $modbusAdresse = (string)$kind['ModbusAddress'];
                if ($modbusAdresse === '' || !is_numeric($modbusAdresse)) {
                    continue;
                }
                $register[] = array(
                    'titel'          => (string)$kind['Title'],
                    'iname'          => self::attrOderNull($kind, 'IName'),
                    'modbus_adresse' => (int)$modbusAdresse,
                    'datentyp'       => self::attrOderNull($kind, 'ModbusDataType'),
                    'befehl'         => self::attrOderNull($kind, 'ModbusCmd'),
                    'zyklus'         => self::attrOderNull($kind, 'ModbusPollingCycle'),
                );
            }
            $server[] = array(
                'titel'    => (string)$knoten['Title'],
                'adresse'  => (string)$knoten['Address'],
                'register' => $register,
            );
        }
        return array('server' => $server);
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

    private static function sammleVirtuelleIo(SimpleXMLElement $wurzel): array
    {
        $eingaenge = array();
        $eingaengeEinfach = array();
        $ausgaenge = array();
        foreach (self::alleKnoten($wurzel) as $knoten) {
            $typ = (string)$knoten['Type'];

            if (isset(self::VIRTUAL_EINGANG_MIT_ADRESSE[$typ])) {

                $adresse = (string)$knoten['Address'];
                $port = self::attrOderNull($knoten, 'Port');
                if ($adresse === '' && $port === null) {
                    continue;
                }
                $befehle = array();
                foreach (self::alleKnoten($knoten) as $kind) {
                    if (!in_array((string)$kind['Type'], self::VIRTUAL_EINGANG_BEFEHL_TYPEN, true)) {
                        continue;
                    }
                    $befehle[] = array(
                        'titel'  => (string)$kind['Title'],
                        'muster' => (string)$kind['Check'],
                    );
                }
                $eingaenge[] = array(
                    'art'     => self::VIRTUAL_EINGANG_MIT_ADRESSE[$typ],
                    'titel'   => (string)$knoten['Title'],
                    'adresse' => $adresse !== '' ? $adresse : null,
                    'port'    => $port,

                    'zyklus'  => self::attrOderNull($knoten, 'Poll'),
                    'befehle' => $befehle,
                );
            } elseif (in_array($typ, self::VIRTUAL_EINGANG_EINFACH, true)) {
                $eingaengeEinfach[] = array(
                    'titel'        => (string)$knoten['Title'],
                    'beschreibung' => self::attrOderNull($knoten, 'Desc'),
                );
            } elseif ($typ === 'VirtualOut') {
                $adresse = (string)$knoten['Address'];
                if ($adresse === '') {
                    continue;
                }
                $befehle = array();
                foreach (self::alleKnoten($knoten) as $kind) {
                    if ((string)$kind['Type'] !== 'VirtualOutCmd') {
                        continue;
                    }
                    $befehle[] = array(
                        'titel' => (string)$kind['Title'],
                        'ein'   => self::attrOderNull($kind, 'CmdOn'),
                        'aus'   => self::attrOderNull($kind, 'CmdOff'),
                    );
                }
                $ausgaenge[] = array(
                    'art'     => self::virtualAusgangArt($adresse),
                    'titel'   => (string)$knoten['Title'],
                    'adresse' => $adresse,
                    'befehle' => $befehle,
                );
            }
        }
        return array('eingaenge' => $eingaenge, 'eingaenge_einfach' => $eingaengeEinfach, 'ausgaenge' => $ausgaenge);
    }

    private static function sammleObjekte(SimpleXMLElement $wurzel, array $raeume, array $kategorien): array
    {
        $out = array();
        foreach (self::alleKnoten($wurzel) as $knoten) {
            $typ = (string)$knoten['Type'];
            if ($typ === '' || in_array($typ, self::OBJEKT_AUSSCHLUSS, true)) {
                continue;
            }
            $ioData = null;
            foreach ($knoten->children() as $kind) {
                if ($kind->getName() === 'IoData') {
                    $ioData = $kind;
                    break;
                }
            }
            if ($ioData === null) {
                continue;
            }
            $raumUuid = (string)$ioData['Pr'];
            if ($raumUuid === '' || !isset($raeume[$raumUuid])) {
                continue;
            }
            $kategorieUuid = (string)$ioData['Cr'];
            $out[] = array(
                'name'      => (string)$knoten['Title'],
                'typ'       => $typ,
                'raum'      => $raeume[$raumUuid],
                'kategorie' => isset($kategorien[$kategorieUuid]) ? $kategorien[$kategorieUuid] : '',
                'uuid'      => (string)$knoten['U'],
            );
        }
        return $out;
    }
}
