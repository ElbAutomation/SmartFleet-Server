<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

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

        'LoxMORE'          => 'hardware-loxmore.svg',

    );

    private const COMM232_BILD = array('3' => 'hardware-comm232-froeling.svg');
    private const COMM232_BILD_STANDARD = 'hardware-comm232.svg';

    private const COMM485_BILD = array('3' => 'hardware-comm485-modbus.svg');
    private const COMM485_BILD_STANDARD = 'hardware-comm485.svg';

    private const LOXAIRDEVICE_BILD = array('MultiExtensionAir' => 'hardware-loxairdevice-multiext.svg');

    private const AUDIOSERVER_BILD_STANDALONE = 'hardware-audioserver.svg';

    private const MINISERVER_BILD = array(
        'Miniserver Gen. 1'    => 'miniserver-gen1.svg',
        'Miniserver Go Gen. 1' => 'miniserver-go.svg',
        'Miniserver Gen. 2'    => 'miniserver-gen2.svg',
        'Miniserver Go Gen. 2' => 'miniserver-go.svg',
        'Miniserver Compact'   => 'miniserver-compact.svg',
    );

    public static function bildFuerMiniserverModell(string $modellLabel): ?string
    {
        return self::MINISERVER_BILD[$modellLabel] ?? null;
    }

    public static function hardwareLabel(string $typ): string
    {
        $schluessel = 'doku.hw_' . $typ;
        $text = \FM\Lang::t($schluessel);
        return $text !== $schluessel ? $text : $typ;
    }

    public static function ausgangArtLabel(string $art): string
    {
        $schluessel = 'doku.ausgang_' . $art;
        $text = \FM\Lang::t($schluessel);
        return $text !== $schluessel ? $text : $art;
    }

    public static function eibTypLabel(?string $eibType): string
    {
        if ($eibType === null) {
            $eibType = '0';
        }
        $schluessel = 'doku.eibtyp_' . $eibType;
        $text = \FM\Lang::t($schluessel);
        return $text !== $schluessel ? $text : $eibType;
    }

    private static function mdZelle($wert): string
    {
        return str_replace(array('|', "\r\n", "\r", "\n"), array('\\|', ' ', ' ', ' '), (string)$wert);
    }

    private static function mdCode($wert): string
    {
        return '`' . self::mdZelle($wert) . '`';
    }

    private static function htmlAdresse(string $wert): string
    {
        return '<span class="dk-mono">' . Layout::esc($wert) . '</span>';
    }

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

        $s .= self::objekteAlsMarkdown($modell['objekte'], $optionen);
        return $s;
    }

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

        $h .= self::objekteAlsHtml($modell['objekte'], $optionen);
        $h .= '</div>';
        return $h;
    }

    private static function hardwareBildDatei(array $hw): ?string
    {
        if ($hw['typ'] === 'LoxLIVE' && !empty($hw['miniserver_modell'])) {
            return self::bildFuerMiniserverModell($hw['miniserver_modell']);
        }

        if (!empty($hw['eingebaut'])) {
            return null;
        }

        if ($hw['typ'] === 'Comm232') {
            return self::COMM232_BILD[$hw['protokoll'] ?? ''] ?? self::COMM232_BILD_STANDARD;
        }
        if ($hw['typ'] === 'Comm485') {
            return self::COMM485_BILD[$hw['protokoll'] ?? ''] ?? self::COMM485_BILD_STANDARD;
        }
        if ($hw['typ'] === 'LoxAIRDevice') {
            return self::LOXAIRDEVICE_BILD[$hw['tid'] ?? ''] ?? null;
        }

        if ($hw['typ'] === 'AudioServer') {
            if (($hw['subtyp'] ?? '') === '1025') {
                return self::bildFuerMiniserverModell('Miniserver Compact');
            }
            return self::AUDIOSERVER_BILD_STANDALONE;
        }
        return self::HARDWARE_BILD[$hw['typ']] ?? null;
    }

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

    public static function miniserverAlsHtml(array $ms, array $optionen): string
    {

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

    public static function partnername(\PDO $pdo): string
    {
        $row = $pdo->query('SELECT name FROM fm_partner LIMIT 1')->fetch();
        return ($row && isset($row['name']) && $row['name'] !== null) ? (string)$row['name'] : '';
    }

    public static function modellFuerAnsicht(\PDO $pdo, \FM\BackupStore $bs, array $user, string $siteId, int $msno, ?array &$fehler = null): ?array
    {

        require_once __DIR__ . '/../ProjektAblage.php';
        $fehler = null;
        if (!\FM\Rollen::darf($user, 'betrachter_backup')) {
            return null;
        }
        $row = \FM\ProjektAblage::zeile($pdo, $siteId, $msno);
        if ($row === null) {
            return null;
        }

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

                \FM\ProjektAblage::neuAnfordern($pdo, $siteId, $msno, 'vorschau:' . \FM\ProjektAblage::VORSCHAU_VERSION, time());
            } elseif (!isset($row['abgelegt']) || (int)$row['abgelegt'] === 1) {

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

    public static function rendern(?array $projekt, ?array $modell, string $partnerName, string $siteId, int $msno, ?array $fehler = null,
        array $ablage = array()): void
    {
        $ablage = array_merge(array('zustand' => 'altbestand', 'siegel' => '', 'lizenz' => true, 'aktiv' => false,
                                    'inhaber' => false, 'ort' => '', 'geraet' => ''), $ablage);

        if ($projekt !== null && $modell === null && $fehler !== null) {
            echo self::fehlerHtml($fehler);
            return;
        }

        if ($projekt === null) {
            echo '<p>' . Layout::esc(\FM\Lang::t('ms.dokumentation_keiner')) . '</p>' . "\n";
            return;
        }

        $zustand = $ablage['zustand'] === 'verschluesselt' && $ablage['siegel'] === '' ? 'keine' : $ablage['zustand'];
        if ($zustand !== 'altbestand') {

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

    const FEHLERARTEN = array('xml', 'datei', 'kein_dokument', 'erweiterung', 'intern');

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

    private static function fehlerKurz(array $f): array
    {
        $art = isset($f['art']) && in_array($f['art'], self::FEHLERARTEN, true) ? (string)$f['art'] : 'intern';
        return array(
            \FM\Lang::t('ms.dokumentation_fehler_titel_' . $art),
            \FM\Lang::t('ms.dokumentation_fehler_grund_' . $art) . ' ' . \FM\Lang::t('ms.dokumentation_fehler_folge'),
        );
    }

    public static function fehlerText(array $f): string
    {
        list($titel, $grund) = self::fehlerKurz($f);
        $text = $titel . "\n" . $grund . "\n\n";
        foreach (self::fehlerAngaben($f) as $k => $v) {
            $text .= $k . ': ' . $v . "\n";
        }
        return $text;
    }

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
