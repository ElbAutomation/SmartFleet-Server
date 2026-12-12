<?php
// Systemschema: ein Grundriss und darauf pixelgenau platzierte Boxen. Diese
// Klasse kennt weder HTTP noch Markup noch das Dateisystem - Rechte und
// Audit liegen in FM\Ui\SchemaApi, die Ausgabe in FM\Ui\SchemaListe und
// ui/schema.php, das Bild in FM\SchemaBild.
//
// Aufbau der Grenzen-Methoden bewusst Wort fuer Wort nach FM\Dashboard (das
// seinerseits FM\Chart folgt): dieselbe Rangfolge, dieselbe
// Rueckfallvorgabe, dieselbe fail-closed-Auslegung. Zwei Fassungen derselben
// Regel wuerden auseinanderlaufen.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Lizenz.php';
require_once __DIR__ . '/ChartFreigabe.php';
require_once __DIR__ . '/Lang.php';

final class Schema
{
    const CONFIG_KEY = 'schemas';
    const FELDER     = array('max_schemas');
    const MAX_OBERGRENZE = 1000;

    /**
     * Vorgaben je Stufe; 0 = unbegrenzt. Sie gelten, wenn die signierte
     * Matrix keinen Block "limits" fuer "schema" traegt, und entsprechen den
     * Werten der Spec.
     */
    const STANDARD = array(
        'free'       => array('max_schemas' => 2),
        'silver'     => array('max_schemas' => 2),
        'gold'       => array('max_schemas' => 0),
        'enterprise' => array('max_schemas' => 0),
    );

    /** Ist config.php[schemas] gesetzt (auch als leeres array()), gewinnt es bedingungslos. */
    public static function locked(array $cfg): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfg) && is_array($cfg[self::CONFIG_KEY]);
    }

    /** Alles-oder-nichts: bekannte Schluessel, ganze Zahlen im erlaubten Bereich. */
    public static function gueltigeGrenze($a): bool
    {
        if (!is_array($a)) {
            return false;
        }
        foreach ($a as $k => $v) {
            if (!in_array($k, self::FELDER, true) || !is_int($v)) {
                return false;
            }
            if ($v < 0 || $v > self::MAX_OBERGRENZE) {
                return false;
            }
        }
        return true;
    }

    public static function erlaubt(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): bool
    {
        return Lizenz::hat($tier, 'schema', $pfad, $signer);
    }

    public static function stufenGrenzen(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): array
    {
        $basis = isset(self::STANDARD[$tier]) ? self::STANDARD[$tier] : self::STANDARD['silver'];
        $m = Lizenz::grenzen($tier, 'schema', $pfad, $signer);
        if ($m !== null && self::gueltigeGrenze($m)) {
            $basis = array_merge($basis, $m);
        }
        return $basis;
    }

    /**
     * Wirksame Grenze. Rangfolge: config.php (gesperrt) vor Stufenvorgabe.
     * Unterhalb Enterprise kann config.php nur EINSCHRAENKEN - "unbegrenzt"
     * (0) gibt es dort nicht, sonst waere die Sperre ein Freibrief.
     *
     * @return array{max_schemas: ?int, gesperrt: bool}
     */
    public static function wirksam(
        array $cfg, string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null
    ): array {
        $basis    = self::stufenGrenzen($tier, $pfad, $signer);
        $gesperrt = self::locked($cfg);
        $wert     = (int)$basis['max_schemas'];
        if ($gesperrt) {
            $c = $cfg[self::CONFIG_KEY];
            if (self::gueltigeGrenze($c) && isset($c['max_schemas'])) {
                $v = (int)$c['max_schemas'];
                if ($tier === 'enterprise') {
                    $wert = $v;
                } elseif ($v > 0) {
                    // $basis 0 hiesse "unbegrenzt" - min(0, $v) waere dann 0
                    // und machte aus einer Einschraenkung das Gegenteil.
                    $wert = ($wert > 0) ? min($wert, $v) : $v;
                }
            }
        }
        return array(
            'max_schemas' => $wert > 0 ? $wert : null,
            'gesperrt'    => $gesperrt,
        );
    }

    /**
     * Wie das Hintergrundbild dargestellt wird (Nutzerwunsch 2026-09-27).
     * KATALOG, keine freie Zeichenkette aus dem Request - dasselbe Muster
     * wie bei stufe/zoom und Ui\Site::stummDauer().
     *
     * 'original'  natuerliche Pixelgroesse, das Fenster scrollt
     * 'passend'   in Breite UND Hoehe eingepasst, Seitenverhaeltnis bleibt
     * 'verzerrt'  auf volle Breite UND Hoehe gezogen
     */
    const BILD_MODI = array('original', 'passend', 'verzerrt');

    /** Der bisherige und weiterhin voreingestellte Fall. */
    const BILD_MODUS_STANDARD = 'passend';

    const NAME_MAX = 120;

    /** Wie Store::neueSiteId(): Praefix plus 16 Hex-Zeichen aus dem Zufallsgenerator. */
    public static function neueId(string $praefix): string
    {
        return $praefix . ':' . bin2hex(random_bytes(8));
    }

    /**
     * Anzahl der Schemata eines Standorts - die des Standorts UND die seiner
     * Miniserver zusammen, wie Dashboard::anzahl().
     */
    public static function anzahl(PDO $pdo, string $siteId): int
    {
        $st = $pdo->prepare('SELECT COUNT(*) AS n FROM fm_schema WHERE site_id = ?');
        $st->execute(array($siteId));
        $r = $st->fetch();
        return $r ? (int)$r['n'] : 0;
    }

    /**
     * Schemata EINER Ebene: $msno null = die des Standorts, sonst die dieses
     * Geraets. Bewusst nicht beides auf einmal - der Reiter zeigt genau die
     * Ebene, auf der er steht.
     *
     * @return array<int,array{id:string,name:string,msno:?int,updated_at:int,elemente:int,hat_bild:bool}>
     */
    public static function liste(PDO $pdo, string $siteId, ?int $msno): array
    {
        if ($msno === null) {
            $st = $pdo->prepare('SELECT id, name, msno, bild_datei, updated_at FROM fm_schema'
                . ' WHERE site_id = ? AND msno IS NULL ORDER BY name ASC');
            $st->execute(array($siteId));
        } else {
            $st = $pdo->prepare('SELECT id, name, msno, bild_datei, updated_at FROM fm_schema'
                . ' WHERE site_id = ? AND msno = ? ORDER BY name ASC');
            $st->execute(array($siteId, $msno));
        }
        $out = array();
        foreach ($st->fetchAll() as $r) {
            $zn = $pdo->prepare('SELECT COUNT(*) AS n FROM fm_schema_element WHERE schema_id = ?');
            $zn->execute(array((string)$r['id']));
            $n = $zn->fetch();
            $out[] = array(
                'id'         => (string)$r['id'],
                'name'       => (string)$r['name'],
                'msno'       => $r['msno'] === null ? null : (int)$r['msno'],
                'updated_at' => (int)$r['updated_at'],
                'elemente'   => $n ? (int)$n['n'] : 0,
                'hat_bild'   => $r['bild_datei'] !== null && $r['bild_datei'] !== '',
            );
        }
        return $out;
    }

    /**
     * @return array{id:string,site_id:string,msno:?int,name:string,bild_datei:?string,
     *               bild_typ:?string,bild_w:?int,bild_h:?int,bild_bytes:?int,
     *               created_at:int,updated_at:int,created_by:?int}|null
     */
    public static function lesen(PDO $pdo, string $id): ?array
    {
        $st = $pdo->prepare('SELECT id, site_id, msno, name, bild_datei, bild_typ, bild_w, bild_h,'
            . ' bild_bytes, bild_modus, created_at, updated_at, created_by FROM fm_schema WHERE id = ?');
        $st->execute(array($id));
        $r = $st->fetch();
        if (!$r) {
            return null;
        }
        return array(
            'id'         => (string)$r['id'],
            'site_id'    => (string)$r['site_id'],
            'msno'       => $r['msno'] === null ? null : (int)$r['msno'],
            'name'       => (string)$r['name'],
            'bild_datei' => $r['bild_datei'] === null ? null : (string)$r['bild_datei'],
            'bild_typ'   => $r['bild_typ'] === null ? null : (string)$r['bild_typ'],
            'bild_w'     => $r['bild_w'] === null ? null : (int)$r['bild_w'],
            'bild_h'     => $r['bild_h'] === null ? null : (int)$r['bild_h'],
            'bild_bytes' => $r['bild_bytes'] === null ? null : (int)$r['bild_bytes'],
            // Eine Zeile aus der Zeit vor Migration 048 hat den Wert nicht;
            // ein unbekannter Wert faellt auf die Vorgabe zurueck, statt die
            // Anzeige zu verweigern.
            'bild_modus' => self::bildModusGueltig((string)$r['bild_modus']),
            'created_at' => (int)$r['created_at'],
            'updated_at' => (int)$r['updated_at'],
            'created_by' => $r['created_by'] === null ? null : (int)$r['created_by'],
        );
    }

    /**
     * Ein Wert aus dem Katalog, sonst die Vorgabe. Fail-safe statt
     * fail-closed: Eine unbekannte Anzeigeart soll das Schema nicht
     * unsichtbar machen, sie soll es nur gewoehnlich darstellen.
     */
    public static function bildModusGueltig(string $modus): string
    {
        return in_array($modus, self::BILD_MODI, true) ? $modus : self::BILD_MODUS_STANDARD;
    }

    /**
     * Nur die Anzeigeart aendern - ohne Bildwechsel. Entschieden wird an der
     * EXISTENZ des Schemas, nicht an rowCount(): Wer denselben Modus noch
     * einmal setzt, aendert nichts, und rowCount() waere 0.
     *
     * Ein unbekannter Modus wird ABGEWIESEN (nicht auf die Vorgabe gezogen
     * wie beim Lesen): Beim Schreiben ist er ein Fehler des Aufrufers, und
     * ein stilles Ersetzen sieht aus wie ein Knopf ohne Wirkung.
     */
    public static function bildModusSetzen(PDO $pdo, string $id, string $modus, int $now): bool
    {
        if (!in_array($modus, self::BILD_MODI, true)) {
            return false;
        }
        if (self::lesen($pdo, $id) === null) {
            return false;
        }
        $pdo->prepare('UPDATE fm_schema SET bild_modus = ?, updated_at = ? WHERE id = ?')
            ->execute(array($modus, $now, $id));
        return true;
    }

    /** Getrimmt, nicht leer, hoechstens NAME_MAX Zeichen - mb_strlen, damit Umlaute einfach zaehlen. */
    private static function nameGueltig(string $name): ?string
    {
        $n = trim($name);
        if ($n === '' || mb_strlen($n) > self::NAME_MAX) {
            return null;
        }
        return $n;
    }

    /**
     * $max null = unbegrenzt. Die Zaehlung sitzt VOR dem Insert und ist
     * nicht sperrend: zwei gleichzeitige Anlagen koennen die Grenze knapp
     * ueberschreiten. Als geringfuegig eingestuft, dieselbe Abwaegung wie
     * bei Dashboard::anlegen() und Chart::auswahlAendern().
     *
     * @return array{ok:bool,code:string,id:string}
     */
    public static function anlegen(
        PDO $pdo, string $siteId, ?int $msno, string $name, ?int $userId, int $now, ?int $max
    ): array {
        $n = self::nameGueltig($name);
        if ($n === null) {
            return array('ok' => false, 'code' => 'name', 'id' => '');
        }
        if ($max !== null && self::anzahl($pdo, $siteId) >= $max) {
            return array('ok' => false, 'code' => 'grenze', 'id' => '');
        }
        $id = self::neueId('schema');
        $pdo->prepare('INSERT INTO fm_schema (id, site_id, msno, name, created_at, updated_at, created_by)'
            . ' VALUES (?,?,?,?,?,?,?)')
            ->execute(array($id, $siteId, $msno, $n, $now, $now, $userId));
        return array('ok' => true, 'code' => '', 'id' => $id);
    }

    /**
     * Entschieden wird an der EXISTENZ des Schemas, nicht an rowCount(): ohne
     * MYSQL_ATTR_FOUND_ROWS (Db::connect() setzt es nicht) zaehlt MySQL die
     * GEAENDERTEN Zeilen. Wer ein Schema auf seinen bisherigen Namen
     * umbenennt, in derselben Sekunde wie die letzte Aenderung, aendert
     * nichts - rowCount() waere 0, und das Popup meldete einen Namensfehler
     * fuer einen voellig gueltigen Namen.
     */
    public static function umbenennen(PDO $pdo, string $id, string $name, int $now): bool
    {
        $n = self::nameGueltig($name);
        if ($n === null) {
            return false;
        }
        if (self::lesen($pdo, $id) === null) {
            return false;
        }
        $pdo->prepare('UPDATE fm_schema SET name = ?, updated_at = ? WHERE id = ?')
            ->execute(array($n, $now, $id));
        return true;
    }

    /**
     * Loescht Elemente, Schema, eine etwaige oeffentliche Freigabe UND - ueber
     * den Rueckruf - das Hintergrundbild.
     *
     * $bildWeg wird mit (site_id, dateiname) gerufen, wenn eines hinterlegt
     * ist. FM\Schema kennt das Dateisystem nicht, und ein Pfad in dieser
     * Klasse waere die erste Stelle, an der Ablage und Datenmodell
     * verschmelzen; der Aufrufer reicht FM\SchemaBild::loeschen durch.
     *
     * Ohne die Freigabezeile bliebe eine Zeile zurueck, die FreigabeApi mit
     * "unbekannt" beantwortet (das Schema gibt es ja nicht mehr) - sie waere
     * einzeln nicht mehr loeschbar und verfiele bei unbegrenzter Gueltigkeit
     * nie. Dieselbe Ueberlegung wie in Dashboard::loeschen().
     *
     * msno 0 und art 'schema': dieselben Werte, unter denen FreigabeApi die
     * Zeile anlegt - eine Freigabe gehoert dem Schema, nicht einem Geraet.
     */
    public static function loeschen(PDO $pdo, string $id, ?callable $bildWeg = null): bool
    {
        $s = self::lesen($pdo, $id);
        if ($s === null) {
            return false;
        }
        if ($bildWeg !== null && $s['bild_datei'] !== null && $s['bild_datei'] !== '') {
            $bildWeg((string)$s['site_id'], (string)$s['bild_datei']);
        }
        ChartFreigabe::loeschen($pdo, (string)$s['site_id'], 0, 'schema', $id);
        $pdo->prepare('DELETE FROM fm_schema_element WHERE schema_id = ?')->execute(array($id));
        $pdo->prepare('DELETE FROM fm_schema WHERE id = ?')->execute(array($id));
        return true;
    }

    /**
     * Die sieben Elementarten. 'schemalink' heisst nicht 'schema', weil
     * ChartFreigabe::TYPEN das Wort fuer die FREIGABEART belegt - zwei
     * Bedeutungen derselben Zeichenkette in benachbarten Katalogen waeren
     * eine Falle fuer den naechsten Leser.
     *
     * Kein 'gauge' und kein 'zustand': Auf der Flaeche liegt kein Diagramm
     * (Spec Abschnitt 1), und ein Zeiger IST eines.
     */
    const ARTEN = array('wert', 'system', 'text', 'weblink', 'schemalink', 'dashlink', 'form');

    /** Arten mit einer Datenquelle - nur sie tragen Einheit und Wertzuordnung. */
    const DATEN_ARTEN = array('wert', 'system');

    const MAX_ELEMENTE = 200;

    /** Bezugsbreite einer Flaeche OHNE Hintergrundbild, in Pixeln. */
    const BEZUG_BREITE = 1600;

    /**
     * Hoechstlaenge von 'ziel' je Art. Die Spalte fasst 500 Zeichen; dass
     * eine URL sie ausreizen darf und ein Text nicht, ist Absicht - ein
     * 500 Zeichen langer Text in einer kleinen Box auf einem Grundriss ist
     * kein Text mehr, sondern ein Versehen.
     */
    const ZIEL_MAX = array(
        'wert' => 190, 'system' => 190, 'text' => 200, 'weblink' => 500,
        'schemalink' => 190, 'dashlink' => 190, 'form' => 0,
    );

    /**
     * Wo das Symbol steht: vor der Beschriftung (ohne Beschriftung vor dem
     * Wert) oder nach der Einheit. Ein Element traegt hoechstens EIN
     * Symbol - vorn und hinten zugleich stoert auf einem Grundriss mehr,
     * als es hilft.
     */
    const ICON_POS = array('vorn', 'hinten');

    /** Die Zustaende, fuer die ein Systemwert ein eigenes Symbol tragen kann. */
    const ICON_ZUSTAENDE = array('0', '1');

    const BESCHRIFTUNG_MAX = 120;
    const EINHEIT_MAX      = 24;
    const ZUORDNUNG_MAX    = 40;

    /**
     * Die vorgegebenen Woerter der Wertzuordnung (Sprachschluessel ohne
     * "schema."), dieselbe Liste wie PAARE in schema.js. Ein Element
     * speichert das gewaehlte Wort als Text in der Sprache dessen, der es
     * angelegt hat - zuordnungText() uebersetzt es beim Anzeigen.
     */
    const ZUORDNUNG_WOERTER = array(
        'zu_aus', 'zu_ein', 'zu_zu', 'zu_auf', 'zu_geschlossen', 'zu_offen',
        'zu_inaktiv', 'zu_aktiv', 'zu_nein', 'zu_ja', 'zu_normal', 'zu_stoerung',
        'zu_gesperrt', 'zu_frei',
    );

    /** @var array<string,string>|null Wort (jede Sprache) => Sprachschluessel */
    private static $zuordnungIndex = null;

    /**
     * Ein gespeicherter Zuordnungstext in der Sprache der Anfrage: Ist er
     * eines der vorgegebenen Woerter - in irgendeiner unterstuetzten
     * Sprache -, kommt die aktuelle Uebersetzung zurueck, sonst der Text
     * unveraendert. Ein selbst getippter Text ist Kundenbestand und bleibt
     * stehen. Ohne das las ein englischer Betrachter einer Freigabe
     * "Geschlossen", weil der Partner das Schema auf Deutsch angelegt hatte.
     */
    public static function zuordnungText(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }
        if (self::$zuordnungIndex === null) {
            self::$zuordnungIndex = array();
            foreach (array_keys(Lang::SPRACHEN) as $sprache) {
                foreach (self::ZUORDNUNG_WOERTER as $k) {
                    $wort = Lang::tIn($sprache, 'schema.' . $k);
                    if (!isset(self::$zuordnungIndex[$wort])) {
                        self::$zuordnungIndex[$wort] = $k;
                    }
                }
            }
        }
        return isset(self::$zuordnungIndex[$text]) ? Lang::t('schema.' . self::$zuordnungIndex[$text]) : $text;
    }

    /**
     * Die Ebene eines Elements (Nutzerwunsch 2026-09-27): -10 bis +10,
     * vorne ist groesser.
     *
     * Im CSS wird sie um Z_OFFSET verschoben, statt sie direkt als z-index
     * zu setzen: Ein negativer z-index legte das Element hinter das
     * Hintergrundbild, das im selben Stapelkontext liegt. Mit dem Versatz
     * bleiben alle Elemente ueber dem Bild und behalten trotzdem ihre
     * Reihenfolge untereinander.
     */
    const Z_MIN = -10;
    const Z_MAX = 10;
    const Z_OFFSET = 11;

    /** Schriftgroesse in Punkt, bezogen auf die 100 %-Ansicht des Bildes. */
    const PT_MIN = 6.0;
    const PT_MAX = 200.0;

    /**
     * Ein Element darf ueber den Bildrand ragen - das ist eine
     * gestalterische Entscheidung, keine Unstimmigkeit. Die Grenzen sind
     * trotzdem eng, damit kein Element irgendwo im Nichts landet und danach
     * unauffindbar ist.
     */
    const POS_MIN = -50.0;
    const POS_MAX = 200.0;
    const GROESSE_MAX = 200.0;

    /** '#RRGGBB', Gross- und Kleinschreibung. NULL heisst "keine Farbe". */
    private static function farbeGueltig($v): bool
    {
        return $v === null || (is_string($v) && preg_match('/^#[0-9A-Fa-f]{6}$/', $v) === 1);
    }

    /**
     * Nur http und https. Die Pruefung steht HIER und nicht nur im Browser:
     * "javascript:" im href ist ein Skriptaufruf mit den Rechten des
     * Betrachters, und die Freigabe-Seite zeigt dieselben Elemente ohne
     * Anmeldung. Kleingeschrieben verglichen, weil "JavaScript:" dasselbe
     * tut.
     */
    private static function linkGueltig(string $u): bool
    {
        $k = strtolower($u);
        return strpos($k, 'http://') === 0 || strpos($k, 'https://') === 0;
    }

    /** Ein Name aus dem Symbolkatalog. */
    public static function iconBekannt($name): bool
    {
        // Der Katalog (rund 240 KB) erst hier: Schema::erlaubt() steht auf
        // jeder Standortseite, die Symbole braucht nur das Systemschema.
        require_once __DIR__ . '/SchemaIconKatalog.php';
        return is_string($name) && isset(SchemaIconKatalog::ICONS[$name]);
    }

    /**
     * Die Symbolfelder eines Elements. Fehlt ein Feld, gilt seine Vorgabe
     * (kein Symbol, vorn, nicht gefuellt, Schriftfarbe) - ein Browser mit
     * dem Skript von vor Migration 059 soll ein Schema weiter speichern
     * koennen, statt an Feldern zu scheitern, die er nicht kennt.
     *
     * Eine Form traegt kein Symbol: Sie hat keinen Inhalt, vor den es
     * treten koennte (dieselbe Begruendung wie bei der Beschriftung). Die
     * Symbole je Zustand gibt es nur beim Systemwert, wie die
     * Wertzuordnung - ein Geraetewert wird nie 0 oder 1 im Sinne eines
     * Schaltzustands.
     */
    private static function iconFelderGueltig(array $e, string $art): bool
    {
        $icon = array_key_exists('icon', $e) ? $e['icon'] : null;
        if ($icon !== null && !self::iconBekannt($icon)) {
            return false;
        }
        $pos = array_key_exists('icon_pos', $e) ? $e['icon_pos'] : 'vorn';
        if (!in_array($pos, self::ICON_POS, true)) {
            return false;
        }
        $fill = array_key_exists('icon_fill', $e) ? $e['icon_fill'] : false;
        if (!is_bool($fill)) {
            return false;
        }
        if (!self::farbeGueltig(array_key_exists('icon_farbe', $e) ? $e['icon_farbe'] : null)) {
            return false;
        }
        $zustand = array_key_exists('icon_zustand', $e) ? $e['icon_zustand'] : null;
        if ($zustand !== null && !self::iconZustandGueltig($zustand)) {
            return false;
        }
        if ($art === 'form' && $icon !== null) {
            return false;
        }
        if ($art !== 'wert' && $zustand !== null) {
            return false;
        }
        return true;
    }

    /**
     * {"0": {"icon":..., "fill":bool, "farbe":?string}, "1": {...}} -
     * mindestens ein Zustand, keine fremden Schluessel. Ein Zustand ohne
     * eigenes Symbol steht gar nicht erst drin: "wie Standard" ist das
     * Fehlen des Eintrags, kein Eintrag mit icon null.
     */
    private static function iconZustandGueltig($z): bool
    {
        if (!is_array($z) || count($z) === 0) {
            return false;
        }
        foreach ($z as $k => $v) {
            if (!in_array((string)$k, self::ICON_ZUSTAENDE, true) || !is_array($v)) {
                return false;
            }
            foreach (array_keys($v) as $f) {
                if (!in_array($f, array('icon', 'fill', 'farbe'), true)) {
                    return false;
                }
            }
            if (!isset($v['icon']) || !self::iconBekannt($v['icon'])) {
                return false;
            }
            if (isset($v['fill']) && !is_bool($v['fill'])) {
                return false;
            }
            if (!self::farbeGueltig(array_key_exists('farbe', $v) ? $v['farbe'] : null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Die Spalte icon_zustand in die Form der API: Schluessel '0'/'1',
     * jeder Eintrag vollstaendig. Unlesbares ergibt null - ein kaputter
     * Eintrag soll das Element nicht unzeichenbar machen, sondern nur sein
     * Symbol je Zustand verlieren.
     */
    public static function iconZustandLesen($json): ?array
    {
        if (!is_string($json) || $json === '') {
            return null;
        }
        $d = json_decode($json, true);
        if (!is_array($d)) {
            return null;
        }
        $out = array();
        foreach (self::ICON_ZUSTAENDE as $k) {
            if (isset($d[$k]) && is_array($d[$k]) && self::iconBekannt(isset($d[$k]['icon']) ? $d[$k]['icon'] : null)) {
                $farbe = isset($d[$k]['farbe']) ? $d[$k]['farbe'] : null;
                $out[$k] = array(
                    'icon' => (string)$d[$k]['icon'],
                    'fill' => !empty($d[$k]['fill']),
                    'farbe' => self::farbeGueltig($farbe) ? $farbe : null,
                );
            }
        }
        return count($out) > 0 ? $out : null;
    }

    /** Die Gegenrichtung fuer das Speichern; die Form ist vorher geprueft. */
    private static function iconZustandSchreiben($z): ?string
    {
        if (!is_array($z) || count($z) === 0) {
            return null;
        }
        $out = array();
        foreach (self::ICON_ZUSTAENDE as $k) {
            if (isset($z[$k])) {
                $out[$k] = array(
                    'icon' => (string)$z[$k]['icon'],
                    'fill' => !empty($z[$k]['fill']),
                    'farbe' => isset($z[$k]['farbe']) ? $z[$k]['farbe'] : null,
                );
            }
        }
        // JSON_FORCE_OBJECT: Schluessel 0 und 1 ergaeben sonst eine Liste.
        $json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT);
        return $json === false ? null : $json;
    }

    /** Zahl im Bereich - int und float gelten beide, eine Zeichenkette nicht. */
    private static function zahlIm($v, float $min, float $max): bool
    {
        if (!is_int($v) && !is_float($v)) {
            return false;
        }
        $f = (float)$v;
        return $f >= $min && $f <= $max;
    }

    /**
     * Ein Element ist gueltig, wenn Art, Ziel, Lage, Stil, Stufe und Zoom
     * stimmen. $schemaMsno ist die Ebene des Schemas: null = Standort (jede
     * msno erlaubt), sonst muss das Element genau dieses Geraet meinen.
     *
     * stufe und zoom sind KATALOGSCHLUESSEL, nie Zahlen aus dem Request -
     * dasselbe Muster wie Dashboard::kachelGueltig() und Ui\Site::
     * stummDauer(). Sonst waere zoom=99999999999 der Weg um jede Grenze
     * herum.
     */
    public static function elementGueltig(array $e, ?int $schemaMsno): bool
    {
        foreach (array('art', 'ziel', 'stufe') as $f) {
            if (!isset($e[$f]) || !is_string($e[$f])) {
                return false;
            }
        }
        foreach (array('msno', 'rot', 'z') as $f) {
            if (!isset($e[$f]) || !is_int($e[$f])) {
                return false;
            }
        }
        if (!in_array($e['art'], self::ARTEN, true)) {
            return false;
        }
        $art = $e['art'];

        // 'form' ist ein gefaerbtes Rechteck ohne Inhalt - ein gefuelltes
        // ziel waere ein stiller Widerspruch.
        if ($art === 'form') {
            if ($e['ziel'] !== '') {
                return false;
            }
        } else {
            if ($e['ziel'] === '' || mb_strlen($e['ziel']) > self::ZIEL_MAX[$art]) {
                return false;
            }
            if ($art === 'weblink' && !self::linkGueltig($e['ziel'])) {
                return false;
            }
        }

        if ($e['msno'] < 0 || $e['msno'] > 999) {
            return false;
        }
        if ($schemaMsno !== null && $e['msno'] !== $schemaMsno) {
            return false;
        }

        if (!self::zahlIm(isset($e['x']) ? $e['x'] : null, self::POS_MIN, self::POS_MAX)
            || !self::zahlIm(isset($e['y']) ? $e['y'] : null, self::POS_MIN, self::POS_MAX)) {
            return false;
        }
        foreach (array('w', 'h') as $f) {
            if (!self::zahlIm(isset($e[$f]) ? $e[$f] : null, 0.0, self::GROESSE_MAX) || (float)$e[$f] <= 0.0) {
                return false;
            }
        }

        if ($e['rot'] < 0 || $e['rot'] > 359) {
            return false;
        }
        if ($e['z'] < self::Z_MIN || $e['z'] > self::Z_MAX) {
            return false;
        }
        if (!self::zahlIm(isset($e['schrift_pt']) ? $e['schrift_pt'] : null, self::PT_MIN, self::PT_MAX)) {
            return false;
        }

        foreach (array('fett', 'kursiv', 'rahmen') as $f) {
            if (!isset($e[$f]) || !is_bool($e[$f])) {
                return false;
            }
        }
        foreach (array('schrift_farbe', 'bg_farbe', 'rahmen_farbe') as $f) {
            if (!self::farbeGueltig(array_key_exists($f, $e) ? $e[$f] : null)) {
                return false;
            }
        }

        // Deckkraft in Prozent. Fehlt sie, gilt 100 - eine Zeile aus der
        // Zeit vor Migration 049 traegt sie nicht, und ein fehlender Wert
        // soll nicht das ganze Element abweisen.
        $alpha = array_key_exists('bg_alpha', $e) ? $e['bg_alpha'] : 100;
        if (!is_int($alpha) || $alpha < 0 || $alpha > 100) {
            return false;
        }

        $besch = array_key_exists('beschriftung', $e) ? $e['beschriftung'] : null;
        if ($besch !== null && (!is_string($besch) || mb_strlen($besch) > self::BESCHRIFTUNG_MAX)) {
            return false;
        }

        if (!self::iconFelderGueltig($e, $art)) {
            return false;
        }

        // Einheit und Wertzuordnung gehoeren zu einem WERT. An einem Text
        // oder einem Link haetten sie keine Bedeutung, und eine Angabe ohne
        // Bedeutung ist eine Angabe, die beim naechsten Lesen jemand fuer
        // wirksam haelt.
        $einheit = array_key_exists('einheit', $e) ? $e['einheit'] : null;
        $zu0     = array_key_exists('zu_0', $e) ? $e['zu_0'] : null;
        $zu1     = array_key_exists('zu_1', $e) ? $e['zu_1'] : null;
        $datenArt = in_array($art, self::DATEN_ARTEN, true);
        if (!$datenArt && ($einheit !== null || $zu0 !== null || $zu1 !== null)) {
            return false;
        }
        // '' ist bei der Einheit ausdruecklich erlaubt (= keine Einheit
        // anzeigen), bei der Zuordnung ausdruecklich nicht: ein Element, das
        // bei 0 gar nichts anzeigt, sieht aus wie ein defektes Element.
        if ($einheit !== null && (!is_string($einheit) || mb_strlen($einheit) > self::EINHEIT_MAX)) {
            return false;
        }
        foreach (array($zu0, $zu1) as $z) {
            if ($z !== null && (!is_string($z) || $z === '' || mb_strlen($z) > self::ZUORDNUNG_MAX)) {
                return false;
            }
        }

        if (!in_array($e['stufe'], ChartFreigabe::STUFEN, true)) {
            return false;
        }
        $zoom = array_key_exists('zoom', $e) ? $e['zoom'] : null;
        if ($zoom !== null && (!is_string($zoom) || !isset(ChartFreigabe::ZOOM_KATALOG[$zoom]))) {
            return false;
        }
        return true;
    }

    /**
     * @return array<int,array> Elemente eines Schemas, von hinten nach vorn
     *                          (aufsteigendes z) - in dieser Reihenfolge
     *                          zeichnet sie auch der Browser.
     */
    public static function elemente(PDO $pdo, string $id): array
    {
        $st = $pdo->prepare('SELECT id, schema_id, site_id, art, msno, ziel, x, y, w, h, rot, z,'
            . ' schrift_pt, fett, kursiv, rahmen, schrift_farbe, bg_farbe, bg_alpha, rahmen_farbe,'
            . ' beschriftung, einheit, zu_0, zu_1, stufe, zoom,'
            . ' icon, icon_pos, icon_fill, icon_farbe, icon_zustand'
            . ' FROM fm_schema_element WHERE schema_id = ? ORDER BY z ASC, id ASC');
        $st->execute(array($id));
        $out = array();
        foreach ($st->fetchAll() as $r) {
            $out[] = array(
                'id' => (string)$r['id'], 'site_id' => (string)$r['site_id'],
                'art' => (string)$r['art'], 'msno' => (int)$r['msno'], 'ziel' => (string)$r['ziel'],
                'x' => (float)$r['x'], 'y' => (float)$r['y'],
                'w' => (float)$r['w'], 'h' => (float)$r['h'],
                'rot' => (int)$r['rot'], 'z' => (int)$r['z'],
                'schrift_pt' => (float)$r['schrift_pt'],
                'fett' => (bool)(int)$r['fett'], 'kursiv' => (bool)(int)$r['kursiv'],
                'rahmen' => (bool)(int)$r['rahmen'],
                'schrift_farbe' => $r['schrift_farbe'] === null ? null : (string)$r['schrift_farbe'],
                'bg_farbe' => $r['bg_farbe'] === null ? null : (string)$r['bg_farbe'],
                'bg_alpha' => (int)$r['bg_alpha'],
                'rahmen_farbe' => $r['rahmen_farbe'] === null ? null : (string)$r['rahmen_farbe'],
                'beschriftung' => $r['beschriftung'] === null ? null : (string)$r['beschriftung'],
                'einheit' => $r['einheit'] === null ? null : (string)$r['einheit'],
                'zu_0' => $r['zu_0'] === null ? null : (string)$r['zu_0'],
                'zu_1' => $r['zu_1'] === null ? null : (string)$r['zu_1'],
                'stufe' => (string)$r['stufe'],
                'zoom' => $r['zoom'] === null ? null : (string)$r['zoom'],
                // Ein Name, der (nach einem Katalogwechsel) nicht mehr
                // bekannt ist, wird beim Lesen zu "kein Symbol" - das
                // Element bleibt zeichenbar.
                'icon' => self::iconBekannt($r['icon']) ? (string)$r['icon'] : null,
                'icon_pos' => in_array($r['icon_pos'], self::ICON_POS, true) ? (string)$r['icon_pos'] : 'vorn',
                'icon_fill' => (bool)(int)$r['icon_fill'],
                'icon_farbe' => $r['icon_farbe'] === null ? null : (string)$r['icon_farbe'],
                'icon_zustand' => self::iconZustandLesen($r['icon_zustand']),
            );
        }
        return $out;
    }

    /**
     * Schreibt die VOLLSTAENDIGE Elementliste eines Schemas - Zusammen-
     * setzung, Lage, Groesse, Drehung, Z-Level und Stil in einem Schritt,
     * wie Dashboard::kachelnSpeichern(). Ein einziges unstimmiges Element
     * lehnt die GANZE Liste ab; ein halb gespeichertes Schema waere
     * schlimmer als ein abgelehntes.
     *
     * Die Zaehlung gegen MAX_ELEMENTE ist nicht sperrend - zwei gleichzeitige
     * Speicherungen koennen die Grenze knapp ueberschreiten. Dieselbe
     * Abwaegung wie bei Chart::auswahlAendern().
     *
     * Jede Zeile bekommt dabei eine NEUE id (geloescht und neu geschrieben).
     * Sie werden deshalb zurueckgegeben, in der Reihenfolge der Eingabe:
     * Der Browser haelt sonst tote ids, und an der id haengt beides - die
     * Zuordnung der Werte beim naechsten Takt und der Verlauf beim Klick
     * auf ein Element (Nutzermeldung 2026-09-27: "Unbekannter Fehler").
     *
     * @param array $schema Zeile aus lesen() - liefert id, site_id und msno.
     * @return array{ok:bool,code:string,ids:array<int,string>}
     */
    public static function elementeSpeichern(PDO $pdo, array $schema, array $elemente, int $now): array
    {
        if (count($elemente) > self::MAX_ELEMENTE) {
            return array('ok' => false, 'code' => 'zuviele', 'ids' => array());
        }
        foreach ($elemente as $e) {
            if (!is_array($e) || !self::elementGueltig($e, $schema['msno'])) {
                return array('ok' => false, 'code' => 'element', 'ids' => array());
            }
        }
        $ids = array();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM fm_schema_element WHERE schema_id = ?')->execute(array($schema['id']));
            $ins = $pdo->prepare('INSERT INTO fm_schema_element'
                . ' (id, schema_id, site_id, art, msno, ziel, x, y, w, h, rot, z, schrift_pt,'
                . '  fett, kursiv, rahmen, schrift_farbe, bg_farbe, bg_alpha, rahmen_farbe,'
                . '  beschriftung, einheit, zu_0, zu_1, stufe, zoom,'
                . '  icon, icon_pos, icon_fill, icon_farbe, icon_zustand)'
                . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($elemente as $e) {
                $hol = function (string $f) use ($e) {
                    return array_key_exists($f, $e) ? $e[$f] : null;
                };
                $neueId = self::neueId('schemael');
                $ids[] = $neueId;
                $ins->execute(array(
                    $neueId, $schema['id'], $schema['site_id'],
                    $e['art'], $e['msno'], $e['ziel'],
                    (float)$e['x'], (float)$e['y'], (float)$e['w'], (float)$e['h'],
                    $e['rot'], $e['z'], (float)$e['schrift_pt'],
                    $e['fett'] ? 1 : 0, $e['kursiv'] ? 1 : 0, $e['rahmen'] ? 1 : 0,
                    $hol('schrift_farbe'), $hol('bg_farbe'),
                    (int)(array_key_exists('bg_alpha', $e) ? $e['bg_alpha'] : 100),
                    $hol('rahmen_farbe'),
                    $hol('beschriftung'), $hol('einheit'), $hol('zu_0'), $hol('zu_1'),
                    $e['stufe'], $hol('zoom'),
                    $hol('icon'),
                    array_key_exists('icon_pos', $e) ? $e['icon_pos'] : 'vorn',
                    !empty($e['icon_fill']) ? 1 : 0,
                    $hol('icon_farbe'),
                    self::iconZustandSchreiben($hol('icon_zustand')),
                ));
            }
            $pdo->prepare('UPDATE fm_schema SET updated_at = ? WHERE id = ?')
                ->execute(array($now, $schema['id']));
            $pdo->commit();
        } catch (\Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        return array('ok' => true, 'code' => '', 'ids' => $ids);
    }
}
