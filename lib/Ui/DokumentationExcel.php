<?php
// Excel-Ausgabe der Anlagendokumentation (Phase 3, siehe
// docs/superpowers/specs/2026-09-17-dokumentation-phase3-excel-design.md).
// Anders als DokumentationPdf (die die bestehenden HTML-Bausteine
// wiederverwendet) baut diese Klasse die Zeilen selbst aus $modell - die
// Zielform (acht flache Blaetter mit Bezugsspalte statt Ueberschriften und
// verschachtelten Unter-Tabellen) hat keine Entsprechung in den
// bestehenden Markdown-/HTML-Renderern.
declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/../Vendor.php';
require_once __DIR__ . '/Dokumentation.php';
require_once __DIR__ . '/../Lang.php';

final class DokumentationExcel
{
    /**
     * Roh-Text-Escape (Recherche am Quelltext von SimpleXLSXGen 1.5.17):
     * jeder String-Zellwert mit "<" wird sonst als bibliothekseigenes
     * Formatierungs-Markup geparst (<b>/<style>/<a href>/<f>-Formel/...,
     * SimpleXLSXGen.php ab Zeile 832) - gefaehrlich bei freien
     * Kundendaten. Ausserdem erkennt die Bibliothek mehrere Zahlen-/
     * Datums-/Prozent-/Adress-Muster in JEDEM String automatisch und
     * wandelt sie um: eine reine Ziffernfolge OHNE fuehrende Null wird
     * eine Zahl (Zeile 947), "JJJJ-MM-TT" bzw. "JJJJ-MM-TT hh:mm:ss" wird
     * ein Datums-/Zeitwert (Zeile 973/982), "x@y.z" bzw. "http://..." wird
     * ein Hyperlink (Zeile 990/995). Eine Ziffernfolge MIT fuehrender Null
     * ("0123") faellt zwar durch alle diese Regeln, bleibt aber ohnehin
     * Text (Zeile 988, "Long Number" setzt nur die Zellausrichtung, nie
     * den Wert) - sie ist NICHT der Grund fuer dieses Escaping, auch wenn
     * eine fruehere Fassung dieses Kommentars (und der zugehoerige Test)
     * das faelschlich annahm. Ein fuehrendes NUL-Byte schaltet alle diese
     * Erkennungen ab ("RAW value as string", SimpleXLSXGen.php:828 -
     * entspricht der Bibliotheks-eigenen SimpleXLSXGen::raw()-Hilfsmethode,
     * Zeile 1319) - JEDER Datenzellenwert (nie eine von uns selbst
     * verfasste Kopfzeile, siehe kopfzelle()) laeuft deshalb hier durch.
     * null/'' bleiben unveraendert, damit SimpleXLSXGen daraus weiterhin
     * eine echte leere Zelle macht statt eines leeren Text-Zellwerts.
     */
    private static function zelle($wert): string
    {
        if ($wert === null || $wert === '') {
            return '';
        }
        return "\0" . (string)$wert;
    }

    /**
     * Fette, hellgrau hinterlegte Kopfzeilen-Zelle - bewusst OHNE
     * zelle()-Escape, <b> und <style bgcolor="..."> sollen ja von
     * SimpleXLSXGen erkannt werden (Zeile 844/856/862 der Bibliothek). Nur
     * fuer selbst verfasste Spaltenkoepfe (FM\Lang::t()-Ergebnisse), nie
     * fuer Kundendaten.
     */
    private static function kopfzelle(string $text): string
    {
        return '<b><style bgcolor="D9D9D9">' . $text . '</style></b>';
    }

    /** Excel-Spaltenbuchstabe (1-basiert: 1 => "A", 27 => "AA"). */
    private static function spaltenBuchstabe(int $nummer): string
    {
        $buchstabe = '';
        while ($nummer > 0) {
            $rest = ($nummer - 1) % 26;
            $buchstabe = chr(65 + $rest) . $buchstabe;
            $nummer = intdiv($nummer - $rest, 26);
        }
        return $buchstabe;
    }

    /**
     * Zellbereich der Kopf- bis zur letzten Datenzeile eines Blatts
     * ("A1:I42"), fuer AutoFilter::autoFilter() - Spaltenzahl kommt aus der
     * Kopfzeile, da jede Zeile eines Blatts gleich viele Spalten hat.
     */
    private static function bereich(array $zeilen): string
    {
        return 'A1:' . self::spaltenBuchstabe(count($zeilen[0])) . count($zeilen);
    }

    /**
     * Blatt 1: Uebersicht, zweispaltig (Feld/Wert) statt einer echten
     * Tabelle - dieselbe Kopf-Feldreihenfolge wie am Anfang von
     * Dokumentation::alsMarkdown()/alsHtml(), danach die
     * Zusammenfassungs-Zahlen aus deren Uebersicht-Abschnitt.
     */
    private static function uebersichtBlatt(array $modell, string $titel, string $dokuTitel): array
    {
        $k = $modell['kopf'];
        $zeilen = array(array(self::kopfzelle(\FM\Lang::t('doku.sp_feld')), self::kopfzelle(\FM\Lang::t('doku.sp_wert'))));
        $zeilen[] = array(self::zelle(\FM\Lang::t('doku.sp_anlage')), self::zelle(trim($titel . " \xe2\x80\x93 " . $dokuTitel)));

        $felder = array(
            'doku.feld_ersteller'     => $k['ersteller'],
            'doku.feld_kunde'         => $k['kunde'],
            'doku.feld_firmware'      => $k['firmware_ziel'],
            'doku.feld_programmdatum' => $k['datum'],
            'doku.feld_ort'           => $k['ort'],
        );
        foreach ($felder as $schluessel => $wert) {
            if ($wert === null) {
                continue;
            }
            $zeilen[] = array(self::zelle(\FM\Lang::t($schluessel)), self::zelle($wert));
        }

        $zahlen = array(
            'doku.uebersicht_raeume'               => count($modell['raeume']),
            'doku.uebersicht_kategorien'            => count($modell['kategorien']),
            'doku.uebersicht_hardware_anlagenweit'  => count($modell['hardware_anlagenweit']),
            'doku.uebersicht_nutzer'                => count($modell['nutzer']),
            'doku.uebersicht_objekte'               => count($modell['objekte']),
            'doku.uebersicht_miniserver'             => count($modell['miniserver']),
        );
        foreach ($zahlen as $schluessel => $wert) {
            // $wert ist hier immer ein natives PHP-int (aus count()) - ein
            // int kann kein "<"-Markup tragen und wird von SimpleXLSXGen
            // ueber einen eigenen is_int()-Zweig als echte Zahlenzelle
            // geschrieben (sortier-/summierbar in Excel), statt wie bei
            // zelle() ueblich als escapter Text.
            $zeilen[] = array(self::zelle(\FM\Lang::t($schluessel)), $wert);
        }
        return $zeilen;
    }

    /**
     * Blatt 2: Hardware - anlagenweite UND je-Miniserver-Hardware in EINER
     * flachen Tabelle, unterschieden ueber die Spalte "Miniserver"
     * ("Anlagenweit" fuer hardware_anlagenweit). 'details' (typspezifische
     * Zusatzfelder, siehe FM\Projektmodell::hardwareZusatzDetails()) wird
     * zu EINEM zusammengefassten Text "Label: Wert; Label2: Wert2" statt
     * eigener Spalten je Hardwaretyp (Spec Abschnitt 5: die Felder
     * unterscheiden sich zu stark zwischen Typen fuer feste Spalten).
     */
    private static function hardwareBlatt(array $modell): array
    {
        $zeilen = array(array(
            self::kopfzelle(\FM\Lang::t('doku.sp_miniserver')),
            self::kopfzelle(\FM\Lang::t('doku.sp_bezeichnung')),
            self::kopfzelle(\FM\Lang::t('doku.sp_typ')),
            self::kopfzelle(\FM\Lang::t('doku.feld_seriennummer')),
            self::kopfzelle(\FM\Lang::t('doku.feld_firmware')),
            self::kopfzelle(\FM\Lang::t('doku.feld_hardware_version')),
            self::kopfzelle(\FM\Lang::t('doku.feld_adresse')),
            self::kopfzelle(\FM\Lang::t('doku.feld_schaltschrank')),
            self::kopfzelle(\FM\Lang::t('doku.sp_details')),
        ));
        $anlagenweit = \FM\Lang::t('doku.wert_anlagenweit');
        foreach ($modell['hardware_anlagenweit'] as $hw) {
            $zeilen[] = self::hardwareZeile($anlagenweit, $hw);
        }
        foreach ($modell['miniserver'] as $ms) {
            foreach ($ms['hardware'] as $hw) {
                $zeilen[] = self::hardwareZeile($ms['name'], $hw);
            }
        }
        return $zeilen;
    }

    private static function hardwareZeile(string $miniserver, array $hw): array
    {
        $details = array();
        foreach (($hw['details'] ?? array()) as $label => $wert) {
            if ($wert === null || $wert === '') {
                continue;
            }
            $details[] = $label . ': ' . $wert;
        }
        $schaltschrank = $hw['schaltschrank'] !== null
            ? $hw['schaltschrank'] . Dokumentation::schaltschrankZusatz($hw)
            : null;
        return array(
            self::zelle($miniserver),
            self::zelle($hw['titel']),
            self::zelle(Dokumentation::hardwareLabel($hw['typ'])),
            self::zelle($hw['serial']),
            self::zelle($hw['firmware'] ?? null),
            self::zelle($hw['hwversion']),
            self::zelle($hw['adresse']),
            self::zelle($schaltschrank),
            self::zelle(implode('; ', $details)),
        );
    }

    /**
     * Blatt 3: Anschluesse - vereint 'anschluesse' UND 'gruppenadressen'
     * (Nutzerentscheidung 2026-09-17: "KNX darf nicht extra behandelt
     * werden, auch andere Extensions haben viele Ein-/Ausgaenge") in EINER
     * flachen Tabelle mit Bezugsspalten "Miniserver"/"Hardware". Kennung
     * traegt IName bei 'anschluesse' bzw. die KNX-Adresse bei
     * 'gruppenadressen'; Typ (uebersetzter EIB-Datenpunkttyp) und
     * Beschreibung sind jeweils nur bei EINER der beiden Herkuenfte
     * gesetzt, bei der anderen leer.
     */
    private static function anschluesseBlatt(array $modell): array
    {
        $zeilen = array(array(
            self::kopfzelle(\FM\Lang::t('doku.sp_miniserver')),
            self::kopfzelle(\FM\Lang::t('doku.sp_hardware')),
            self::kopfzelle(\FM\Lang::t('doku.sp_kennung')),
            self::kopfzelle(\FM\Lang::t('doku.sp_bezeichnung')),
            self::kopfzelle(\FM\Lang::t('doku.sp_richtung')),
            self::kopfzelle(\FM\Lang::t('doku.sp_typ')),
            self::kopfzelle(\FM\Lang::t('doku.sp_beschreibung')),
            self::kopfzelle(\FM\Lang::t('doku.sp_raum')),
            self::kopfzelle(\FM\Lang::t('doku.sp_kategorie')),
        ));
        $anlagenweit = \FM\Lang::t('doku.wert_anlagenweit');
        foreach ($modell['hardware_anlagenweit'] as $hw) {
            self::anschluesseZeilenFuer($zeilen, $anlagenweit, $hw);
        }
        foreach ($modell['miniserver'] as $ms) {
            foreach ($ms['hardware'] as $hw) {
                self::anschluesseZeilenFuer($zeilen, $ms['name'], $hw);
            }
        }
        return $zeilen;
    }

    private static function anschluesseZeilenFuer(array &$zeilen, string $miniserver, array $hw): void
    {
        foreach ($hw['anschluesse'] as $a) {
            $zeilen[] = array(
                self::zelle($miniserver), self::zelle($hw['titel']), self::zelle($a['iname']),
                self::zelle($a['titel']), self::zelle($a['art']), self::zelle(null),
                self::zelle($a['beschreibung']), self::zelle($a['raum']), self::zelle($a['kategorie']),
            );
        }
        foreach ($hw['gruppenadressen'] as $g) {
            $zeilen[] = array(
                self::zelle($miniserver), self::zelle($hw['titel']), self::zelle($g['adresse']),
                self::zelle($g['titel']), self::zelle($g['richtung']), self::zelle(Dokumentation::eibTypLabel($g['eib_typ'])),
                self::zelle(null), self::zelle($g['raum']), self::zelle($g['kategorie']),
            );
        }
    }

    /** Blatt 4: Geraete - die an einer Hardware verschachtelten 'geraete' (z.B. MusicExt unter einem AudioServer), flach mit Bezugsspalte. */
    private static function geraeteBlatt(array $modell): array
    {
        $zeilen = array(array(
            self::kopfzelle(\FM\Lang::t('doku.sp_miniserver')),
            self::kopfzelle(\FM\Lang::t('doku.sp_hardware')),
            self::kopfzelle(\FM\Lang::t('doku.sp_bezeichnung')),
            self::kopfzelle(\FM\Lang::t('doku.feld_seriennummer')),
            self::kopfzelle(\FM\Lang::t('doku.sp_raum')),
            self::kopfzelle(\FM\Lang::t('doku.sp_kategorie')),
        ));
        $anlagenweit = \FM\Lang::t('doku.wert_anlagenweit');
        foreach ($modell['hardware_anlagenweit'] as $hw) {
            self::geraeteZeilenFuer($zeilen, $anlagenweit, $hw);
        }
        foreach ($modell['miniserver'] as $ms) {
            foreach ($ms['hardware'] as $hw) {
                self::geraeteZeilenFuer($zeilen, $ms['name'], $hw);
            }
        }
        return $zeilen;
    }

    private static function geraeteZeilenFuer(array &$zeilen, string $miniserver, array $hw): void
    {
        foreach ($hw['geraete'] as $g) {
            $zeilen[] = array(
                self::zelle($miniserver), self::zelle($hw['titel']), self::zelle($g['titel']),
                self::zelle($g['seriennummer']), self::zelle($g['raum']), self::zelle($g['kategorie']),
            );
        }
    }

    /** Blatt 5: Nutzer. */
    private static function nutzerBlatt(array $nutzer): array
    {
        $zeilen = array(array(
            self::kopfzelle(\FM\Lang::t('doku.sp_name')), self::kopfzelle(\FM\Lang::t('doku.sp_rolle')),
            self::kopfzelle(\FM\Lang::t('doku.sp_gruppen')), self::kopfzelle(\FM\Lang::t('doku.sp_email')),
            self::kopfzelle(\FM\Lang::t('doku.sp_telefon')), self::kopfzelle(\FM\Lang::t('doku.sp_hauptbenutzer')),
        ));
        foreach ($nutzer as $n) {
            $zeilen[] = array(
                self::zelle($n['name']), self::zelle($n['rolle']), self::zelle(implode(', ', $n['gruppen'])),
                self::zelle($n['email']), self::zelle($n['telefon']),
                self::zelle($n['hauptbenutzer'] ? \FM\Lang::t('doku.ja') : \FM\Lang::t('doku.nein')),
            );
        }
        return $zeilen;
    }

    /** Blatt 6: Nutzergruppen. */
    private static function nutzergruppenBlatt(array $nutzergruppen): array
    {
        $zeilen = array(array(
            self::kopfzelle(\FM\Lang::t('doku.sp_gruppe')), self::kopfzelle(\FM\Lang::t('doku.sp_vollzugriff')),
            self::kopfzelle(\FM\Lang::t('doku.sp_mitglieder')),
        ));
        foreach ($nutzergruppen as $g) {
            $zeilen[] = array(
                self::zelle($g['name']), self::zelle($g['vollzugriff'] ? \FM\Lang::t('doku.ja') : \FM\Lang::t('doku.nein')),
                self::zelle(implode(', ', $g['mitglieder'])),
            );
        }
        return $zeilen;
    }

    /** Blatt 7: Objekte - keine UUID-Spalte (dieselbe uuid=false-Vorgabe wie ueberall sonst in der Dokumentation). */
    private static function objekteBlatt(array $objekte): array
    {
        $zeilen = array(array(
            self::kopfzelle(\FM\Lang::t('doku.sp_name')), self::kopfzelle(\FM\Lang::t('doku.sp_typ')),
            self::kopfzelle(\FM\Lang::t('doku.sp_raum')), self::kopfzelle(\FM\Lang::t('doku.sp_kategorie')),
        ));
        foreach ($objekte as $o) {
            $zeilen[] = array(self::zelle($o['name']), self::zelle($o['typ']), self::zelle($o['raum']), self::zelle($o['kategorie']));
        }
        return $zeilen;
    }

    /**
     * Blatt 8: Sonstige Ein- und Ausgaenge - Modbus-Register UND virtuelle
     * Ein-/Ausgaenge in EINEM Blatt (Nutzerentscheidung 2026-09-17: beide
     * ohne physischen Hardware-Bezug). "Gehoert zu" verweist bei
     * Modbus-Registern auf ihren Server, bei Unterbefehlen auf ihren
     * Eingang/Ausgang - dasselbe Flach-mit-Bezug-Prinzip wie bei
     * Anschluessen/Geraeten.
     */
    private static function sonstigeIoBlatt(array $modell): array
    {
        $zeilen = array(array(
            self::kopfzelle(\FM\Lang::t('doku.sp_miniserver')),
            self::kopfzelle(\FM\Lang::t('doku.sp_art')),
            self::kopfzelle(\FM\Lang::t('doku.sp_richtung')),
            self::kopfzelle(\FM\Lang::t('doku.sp_bezeichnung')),
            self::kopfzelle(\FM\Lang::t('doku.feld_adresse')),
            self::kopfzelle(\FM\Lang::t('doku.sp_zusatz')),
            self::kopfzelle(\FM\Lang::t('doku.sp_gehoert_zu')),
        ));
        foreach ($modell['miniserver'] as $ms) {
            self::modbusZeilenFuer($zeilen, $ms['name'], $ms['modbus']);
            self::virtuelleIoZeilenFuer($zeilen, $ms['name'], $ms['virtuelle_io']);
        }
        return $zeilen;
    }

    private static function modbusZeilenFuer(array &$zeilen, string $miniserver, array $modbus): void
    {
        $server = \FM\Lang::t('doku.wert_server');
        $register = \FM\Lang::t('doku.wert_register');
        $art = \FM\Lang::t('doku.ausgang_modbus');
        foreach ($modbus['server'] as $s) {
            $zeilen[] = array(
                self::zelle($miniserver), self::zelle($art), self::zelle($server),
                self::zelle($s['titel']), self::zelle($s['adresse']), self::zelle(null), self::zelle(null),
            );
            foreach ($s['register'] as $r) {
                $zusatz = array();
                if ($r['datentyp'] !== null) { $zusatz[] = \FM\Lang::t('doku.sp_datentyp') . ': ' . $r['datentyp']; }
                if ($r['zyklus'] !== null) { $zusatz[] = \FM\Lang::t('doku.sp_zyklus') . ': ' . $r['zyklus']; }
                if ($r['befehl'] !== null) { $zusatz[] = \FM\Lang::t('doku.sp_befehl') . ': ' . $r['befehl']; }
                $zeilen[] = array(
                    self::zelle($miniserver), self::zelle($art), self::zelle($register),
                    self::zelle($r['titel']), self::zelle((string)$r['modbus_adresse']),
                    self::zelle(implode('; ', $zusatz)), self::zelle($s['titel']),
                );
            }
        }
    }

    private static function virtuelleIoZeilenFuer(array &$zeilen, string $miniserver, array $vio): void
    {
        $eingang = \FM\Lang::t('doku.wert_eingang');
        $ausgang = \FM\Lang::t('doku.wert_ausgang');
        $befehl = \FM\Lang::t('doku.wert_befehl');
        $einfach = \FM\Lang::t('doku.ausgang_einfach');

        foreach ($vio['eingaenge'] as $e) {
            $art = Dokumentation::ausgangArtLabel($e['art']);
            $zusatz = array();
            if ($e['port'] !== null) { $zusatz[] = \FM\Lang::t('doku.feld_port') . ': ' . $e['port']; }
            if (!empty($e['zyklus'])) { $zusatz[] = \FM\Lang::t('doku.feld_abfragezyklus') . ': ' . $e['zyklus'] . ' ' . \FM\Lang::t('doku.einheit_sekunden'); }
            $zeilen[] = array(
                self::zelle($miniserver), self::zelle($art), self::zelle($eingang),
                self::zelle($e['titel']), self::zelle($e['adresse']), self::zelle(implode('; ', $zusatz)), self::zelle(null),
            );
            foreach ($e['befehle'] as $b) {
                $zeilen[] = array(
                    self::zelle($miniserver), self::zelle(null), self::zelle($befehl),
                    self::zelle($b['titel']), self::zelle(null),
                    self::zelle(\FM\Lang::t('doku.sp_befehlserkennung') . ': ' . $b['muster']), self::zelle($e['titel']),
                );
            }
        }
        foreach ($vio['eingaenge_einfach'] as $e) {
            $zeilen[] = array(
                self::zelle($miniserver), self::zelle($einfach), self::zelle($eingang),
                self::zelle($e['titel']), self::zelle(null), self::zelle($e['beschreibung']), self::zelle(null),
            );
        }
        foreach ($vio['ausgaenge'] as $a) {
            $art = Dokumentation::ausgangArtLabel($a['art']);
            $zeilen[] = array(
                self::zelle($miniserver), self::zelle($art), self::zelle($ausgang),
                self::zelle($a['titel']), self::zelle($a['adresse']), self::zelle(null), self::zelle(null),
            );
            foreach ($a['befehle'] as $b) {
                $zusatz = array();
                if ($b['ein'] !== null) { $zusatz[] = \FM\Lang::t('doku.sp_befehl_ein') . ': ' . $b['ein']; }
                if ($b['aus'] !== null) { $zusatz[] = \FM\Lang::t('doku.sp_befehl_aus') . ': ' . $b['aus']; }
                $zeilen[] = array(
                    self::zelle($miniserver), self::zelle(null), self::zelle($befehl),
                    self::zelle($b['titel']), self::zelle(null), self::zelle(implode('; ', $zusatz)), self::zelle($a['titel']),
                );
            }
        }
    }

    /**
     * $modell/$partnerName: siehe Dokumentation::alsMarkdown(). $optionen
     * wird nur fuer Signaturgleichheit mit alsMarkdown()/alsHtml()/
     * DokumentationPdf::alsPdf() entgegengenommen, aber NICHT ausgewertet -
     * die Excel-Ausgabe zeigt immer alles (kein hardware=false, kein
     * uuid=true; siehe Spec Abschnitt 3, Punkt 7 zur Objekte-Tabelle).
     */
    public static function alsExcel(array $modell, array $optionen, string $partnerName): string
    {
        $k = $modell['kopf'];
        $titel = ($k['titel'] !== null && $k['titel'] !== '') ? $k['titel'] : \FM\Lang::t('doku.titel_fallback');
        $dokuTitel = trim($partnerName . ' ' . \FM\Lang::t('doku.anlagendokumentation'));

        // Jedes Blatt zuerst als Array einsammeln statt inline zu erzeugen -
        // bereich() braucht die fertigen Zeilen, um Spalten- und Zeilenzahl
        // fuer den AutoFilter-Bereich zu kennen.
        $uebersicht = self::uebersichtBlatt($modell, $titel, $dokuTitel);
        $hardware = self::hardwareBlatt($modell);
        $anschluesse = self::anschluesseBlatt($modell);
        $geraete = self::geraeteBlatt($modell);
        $nutzer = self::nutzerBlatt($modell['nutzer']);
        $nutzergruppen = self::nutzergruppenBlatt($modell['nutzergruppen']);
        $objekte = self::objekteBlatt($modell['objekte']);
        $sonstigeIo = self::sonstigeIoBlatt($modell);

        $xlsx = \Shuchkin\SimpleXLSXGen::fromArray($uebersicht, \FM\Lang::t('doku.blatt_uebersicht'));
        $xlsx->autoFilter(self::bereich($uebersicht));
        $xlsx->addSheet($hardware, \FM\Lang::t('doku.blatt_hardware'))->autoFilter(self::bereich($hardware));
        $xlsx->addSheet($anschluesse, \FM\Lang::t('doku.blatt_anschluesse'))->autoFilter(self::bereich($anschluesse));
        $xlsx->addSheet($geraete, \FM\Lang::t('doku.blatt_geraete'))->autoFilter(self::bereich($geraete));
        $xlsx->addSheet($nutzer, \FM\Lang::t('doku.blatt_nutzer'))->autoFilter(self::bereich($nutzer));
        $xlsx->addSheet($nutzergruppen, \FM\Lang::t('doku.blatt_nutzergruppen'))->autoFilter(self::bereich($nutzergruppen));
        $xlsx->addSheet($objekte, \FM\Lang::t('doku.blatt_objekte'))->autoFilter(self::bereich($objekte));
        $xlsx->addSheet($sonstigeIo, \FM\Lang::t('doku.blatt_sonstige_io'))->autoFilter(self::bereich($sonstigeIo));

        // SimpleXLSXGen::fromArray() setzt den Dokumenttitel intern auf
        // den Namen des ERSTEN Blatts ("Uebersicht") - hier auf den
        // echten Anlagentitel ueberschrieben. setTitle() laeuft selbst
        // durch esc() (SimpleXLSXGen.php:402), Kundendaten sind hier also
        // unbedenklich, kein zelle()-Escape noetig.
        $xlsx->setTitle($titel . " \xe2\x80\x93 " . $dokuTitel);

        return (string)$xlsx;
    }
}
