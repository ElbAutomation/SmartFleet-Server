<?php
// Charts (Spec 2026-09-20-charts-phase1-design.md): vom Partner gewaehlte
// Bausteinausgaenge. Diese Klasse haelt Grenzen, Katalog, Auswahl, Aufnahme,
// Historie, Verdichtung und Aufbewahrung - bewusst getrennt von FM\Metrics:
// dort sind Fristen global fest verdrahtet, hier sind sie einstellbar
// (config.php, Inhaber, Standort).
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Grenze.php';
require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Metrics.php';
require_once __DIR__ . '/ChartBlock.php';

final class Chart
{
    const CONFIG_KEY  = 'charts';
    const SITE_KEY    = 'chart_limits';
    const META_GLOBAL = 'chart_limits';
    const FELDER      = array('max_werte', 'detail_tage', 'stunden_tage');

    const STEP_DETAIL = 300;

    /** Auswahl s mit Katalog k und letztem Wert w: die drei Quellen der Einheit (einheitWirksam). */
    const JOIN_KATALOG_WERT = 'LEFT JOIN fm_chart_katalog k ON k.site_id = s.site_id AND k.msno = s.msno AND k.block_uuid = s.block_uuid AND k.out_name = s.out_name '
        . 'LEFT JOIN fm_chart_wert w ON w.site_id = s.site_id AND w.msno = s.msno AND w.block_uuid = s.block_uuid AND w.out_name = s.out_name ';
    const STEP_STUNDE = 3600;
    const MAX_TAGE    = 3650;
    const MAX_WERTE_OBERGRENZE = 100000;

    /**
     * Vorgaben, wenn weder config.php noch Inhaber noch Standort etwas
     * festlegen: Werte je Standort, Tage in 5-Minuten-Aufloesung, Tage als
     * Stundenwerte.
     */
    const VORGABE = array('max_werte' => 50, 'detail_tage' => 90, 'stunden_tage' => 1095);

    /** Ist config.php[charts] gesetzt (auch als leeres array()), gewinnt es bedingungslos. */
    public static function locked(array $cfg): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfg) && is_array($cfg[self::CONFIG_KEY]);
    }

    /** Alles-oder-nichts: bekannte Schluessel, ganze Zahlen im erlaubten Bereich. */
    public static function gueltig($a): bool
    {
        if (!is_array($a)) {
            return false;
        }
        foreach ($a as $k => $v) {
            if (!in_array($k, self::FELDER, true) || !is_int($v)) {
                return false;
            }
            if ($v === Grenze::UNBEGRENZT) {
                continue;
            }
            // Sonst jede ganze Zahl ab 1. Ein alter Wert 0 ("unbegrenzt" aus
            // frueheren Versionen) ist damit ungueltig, und die
            // naechste Ebene bzw. die Vorgabe greift.
            $max = ($k === 'max_werte') ? self::MAX_WERTE_OBERGRENZE : self::MAX_TAGE;
            if ($v < 1 || $v > $max) {
                return false;
            }
        }
        return true;
    }

    /**
     * Die Grenzen aus einem Formular (Standort oder Vorgabe). Ein leeres Feld
     * fehlt im Ergebnis; was keine Zahl ist, bleibt Text, gueltig() lehnt ab.
     */
    public static function ausFormular(array $post): array
    {
        $werte = array();
        foreach (self::FELDER as $f) {
            $roh = Grenze::eingabe($post, $f);
            if ($roh === Grenze::EINGABE) {
                $werte[$f] = Grenze::UNBEGRENZT;
            } elseif ($roh !== '') {
                $werte[$f] = (ctype_digit($roh) && strlen($roh) <= 9) ? (int)$roh : $roh;
            }
        }
        return $werte;
    }

    public static function inhaberGrenzen(PDO $pdo): array
    {
        $j = Meta::get($pdo, self::META_GLOBAL);
        $a = $j === null ? null : json_decode($j, true);
        return (is_array($a) && self::gueltig($a)) ? $a : array();
    }

    public static function inhaberSetzen(PDO $pdo, array $w): bool
    {
        if (!self::gueltig($w)) {
            return false;
        }
        Meta::set($pdo, self::META_GLOBAL, (string)json_encode($w));
        return true;
    }

    public static function standortGrenzen(PDO $pdo, string $siteId): array
    {
        $c = (new Store($pdo))->config($siteId);
        $a = isset($c[self::SITE_KEY]) ? $c[self::SITE_KEY] : null;
        return (is_array($a) && self::gueltig($a)) ? $a : array();
    }

    /** Was ohne eigene Grenzen eines Standorts gilt: VORGABE, darueber der Inhaber. */
    public static function vorgabe(PDO $pdo): array
    {
        return array_merge(self::VORGABE, self::inhaberGrenzen($pdo));
    }

    /** Leeres Array hebt die Ueberschreibung des Standorts auf. */
    public static function standortSetzen(PDO $pdo, string $siteId, array $w, int $now): bool
    {
        if (!self::gueltig($w)) {
            return false;
        }
        $store = new Store($pdo);
        $c = $store->config($siteId);
        if (count($w) === 0) {
            unset($c[self::SITE_KEY]);
        } else {
            $c[self::SITE_KEY] = $w;
        }
        $store->setConfig($siteId, $c, $now);
        return true;
    }

    /**
     * Wirksame Grenzen eines Standorts. Rangfolge: config.php (gesperrt) vor
     * Standort vor Inhaber vor VORGABE; fehlende Felder kommen von der
     * naechsten Ebene. Ist config.php gesetzt, gilt es fuer jeden Standort,
     * auch ueber der Vorgabe; eine ungueltige Angabe dort ergibt die Vorgabe
     * fuer alles.
     *
     * @return array max_werte, detail_tage, stunden_tage (int, null = unbegrenzt), gesperrt (bool)
     */
    public static function wirksam(PDO $pdo, array $cfg, string $siteId): array
    {
        $gesperrt = self::locked($cfg);
        $w        = self::VORGABE;
        $ebenen   = $gesperrt
            ? array(self::gueltig($cfg[self::CONFIG_KEY]) ? $cfg[self::CONFIG_KEY] : array())
            : array(self::inhaberGrenzen($pdo), self::standortGrenzen($pdo, $siteId));
        foreach ($ebenen as $o) {
            foreach ($o as $k => $v) {
                $w[$k] = $v;
            }
        }
        $aus = array();
        foreach (self::FELDER as $f) {
            $aus[$f] = (int)$w[$f] === Grenze::UNBEGRENZT ? null : (int)$w[$f];
        }
        $aus['gesperrt'] = $gesperrt;
        return $aus;
    }

    const UUID_MUSTER  = '/\A[0-9A-Za-z-]{1,64}\z/';
    // Ausgangsnamen tragen Unicode-Zeichen (z.B. das Theta der Temperaturausgaenge
    // "theta t", "theta c", "Q" mit Pfeil): Buchstaben, Ziffern, Symbole und "_".
    const OUT_MUSTER   = '/\A[\p{L}\p{M}\p{N}\p{S}_]{1,32}\z/u';

    private static function kuerzen(string $s, int $n): string
    {
        return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n);
    }

    public static function skey(string $blockUuid, string $out): string
    {
        return substr(hash('sha256', $blockUuid . '|' . $out), 0, 32);
    }

    /** Hoechstlaenge einer Einheit in Zeichen (Spaltenbreite 32). */
    const EINHEIT_MAX = 32;

    /**
     * Prueft eine Einheit aus fremder Hand - vom Agent gemeldet oder vom
     * Partner getippt. Rueckgabe: null = unbrauchbar (verwerfen), '' = leer,
     * sonst die bereinigte Einheit.
     *
     * Zu lang heisst VERWERFEN, nicht kuerzen: eine gekappte Einheit ist
     * falsch, eine fehlende nur unvollstaendig - und Falsches faellt an einer
     * Achsenbeschriftung niemandem auf.
     *
     * @param mixed $roh
     */
    public static function einheitPruefen($roh): ?string
    {
        if (!is_string($roh) || !mb_check_encoding($roh, 'UTF-8')) {
            return null;
        }
        // \p{C}: Steuer-, Format- und Bidi-Zeichen. Dieselbe Strenge wie beim
        // Elementimport - ein Bidi-Zeichen in einer Achsenbeschriftung dreht
        // die Leserichtung der halben Zeile um.
        $s = preg_replace('/\p{C}/u', '', $roh);
        if ($s === null) {
            return null;
        }
        $s = trim($s);
        if ($s === '') {
            return '';
        }
        return mb_strlen($s, 'UTF-8') > self::EINHEIT_MAX ? null : $s;
    }

    /**
     * Die wirksame Einheit eines Werts. EINE Stelle, weil sie an fuenf
     * Ausgabeorten gebraucht wird - zwei Fassungen derselben Regel zeigten
     * dieselbe Auswahl auf Kachel und Vollansicht verschieden, derselbe
     * Fehler, den wert_modus schon einmal hatte.
     *
     * @param ?string $sel null = keine Ueberschreibung, '' = ausdruecklich keine
     */
    public static function einheitWirksam(?string $sel, string $agent, string $katalog): string
    {
        if ($sel !== null) {
            return $sel;
        }
        return $agent !== '' ? $agent : $katalog;
    }

    /**
     * Die aktiven Eintraege - ohne die als geloescht markierten (Ausgang
     * nicht mehr in der Projektdatei, ChartKatalog::auswahlAbgleichen()):
     * Sie werden nicht abgefragt, nicht angenommen und lassen sich weder
     * aktivieren noch abwaehlen, nur endgueltig loeschen (geloeschtEntfernen()).
     */
    public static function auswahlLesen(PDO $pdo, string $siteId, ?int $msno = null): array
    {
        $sql = 'SELECT msno, block_uuid, out_name, skey, label FROM fm_chart_sel WHERE site_id = ? AND geloescht_at IS NULL';
        $arg = array($siteId);
        if ($msno !== null) {
            $sql .= ' AND msno = ?';
            $arg[] = $msno;
        }
        $st = $pdo->prepare($sql . ' ORDER BY msno, label, out_name');
        $st->execute($arg);
        return $st->fetchAll();
    }

    const CHART_TYPEN = array('linie', 'balken');
    const WERT_MODI    = array('avg', 'max');

    /**
     * Wie auswahlLesen(), aber mit Reihenfolge und Diagrammkonfiguration -
     * Grundlage des Reiters "Charts". Sortierung: eigene Reihenfolge
     * (position) zuerst, sonst die Reihenfolge des Aktivierens
     * (angelegt_at) - neue Werte ohne eigene position (Vorgabe 0) tragen
     * sich damit automatisch ans Ende ein, ohne dass beim Anlegen ein
     * Lese-dann-Schreib-Schritt fuer die naechste freie Position noetig
     * waere.
     */
    public static function layoutLesen(PDO $pdo, string $siteId, int $msno): array
    {
        $st = $pdo->prepare(
            'SELECT s.block_uuid, s.out_name, s.skey, s.label, s.position, s.chart_typ, s.wert_modus, s.geloescht_at, '
            . 's.einheit AS einheit_sel, k.einheit AS einheit_kat, w.einheit AS einheit_agent FROM fm_chart_sel s '
            . self::JOIN_KATALOG_WERT
            . 'WHERE s.site_id = ? AND s.msno = ? ORDER BY s.position ASC, s.angelegt_at ASC, s.out_name ASC'
        );
        $st->execute(array($siteId, $msno));
        $aus = array();
        foreach ($st->fetchAll() as $r) {
            $sel   = $r['einheit_sel'] === null ? null : (string)$r['einheit_sel'];
            $agent = $r['einheit_agent'] === null ? '' : (string)$r['einheit_agent'];
            $kat   = $r['einheit_kat'] === null ? '' : (string)$r['einheit_kat'];
            $aus[] = array(
                'block_uuid' => (string)$r['block_uuid'], 'out_name' => (string)$r['out_name'],
                'skey' => (string)$r['skey'], 'label' => (string)$r['label'],
                'position' => (int)$r['position'], 'chart_typ' => (string)$r['chart_typ'],
                'wert_modus' => (string)$r['wert_modus'],
                // Geloeschte Werte bleiben mit ihrem Verlauf im Reiter
                // stehen, bis sie im Reiter "Systemwerte" geloescht werden.
                'geloescht' => $r['geloescht_at'] === null ? 0 : (int)$r['geloescht_at'],
                // 'einheit' ist die UEBERSCHREIBUNG dieses Charts, nie der
                // wirksame Wert - dasselbe Muster wie die Grenzen-Box im
                // Reiter "Server". Stuende hier der wirksame Wert, machte ein
                // Klick auf Speichern aus einer geerbten Einheit
                // stillschweigend eine feste.
                'einheit' => $sel,
                'einheit_auto' => self::einheitWirksam(null, $agent, $kat),
                'einheit_wirksam' => self::einheitWirksam($sel, $agent, $kat),
            );
        }
        return $aus;
    }

    /**
     * Schreibt die komplette Reihenfolge eines Miniservers auf einmal -
     * dasselbe Muster wie beim Reihenfolge-Popup: position = Index in
     * $reihenfolge. Ein Paar, das nicht (mehr) zu einer fm_chart_sel-Zeile
     * dieses Miniservers passt, wird stillschweigend uebersprungen (der
     * Wert wurde inzwischen deaktiviert) - kein Fehler, dieselbe
     * Grosszuegigkeit wie bei auswahlSetzen() gegenueber einem fehlenden
     * Katalogeintrag.
     *
     * @param array $reihenfolge Liste von ['b' => block_uuid, 'o' => out_name]
     */
    public static function layoutSpeichern(PDO $pdo, string $siteId, int $msno, array $reihenfolge): void
    {
        $upd = $pdo->prepare(
            'UPDATE fm_chart_sel SET position = ? WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?'
        );
        foreach ($reihenfolge as $i => $w) {
            if (!is_array($w) || !isset($w['b'], $w['o']) || !is_string($w['b']) || !is_string($w['o'])) {
                continue;
            }
            $upd->execute(array($i, $siteId, $msno, $w['b'], $w['o']));
        }
    }

    /**
     * Diagrammtyp, Wert-Modus und Einheit EINES Charts (Zahnrad-Popup).
     * $wertModus wirkt nur auf die Stundenwerte-Stufe der Vollansicht - bei
     * den Detailwerten hat ein Eimer praktisch immer nur eine Messung.
     *
     * $einheit: null = keine Ueberschreibung (die automatische gilt),
     * '' = ausdruecklich KEINE Einheit, sonst die eigene. Eine unbrauchbare
     * Einheit laesst den ganzen Aufruf scheitern, statt stillschweigend die
     * beiden anderen Felder zu speichern - der Partner soll den Fehler sehen.
     *
     * @param mixed $einheit
     */
    public static function konfigSpeichern(
        PDO $pdo, string $siteId, int $msno, string $blockUuid, string $outName, string $typ, string $wertModus, $einheit = null
    ): bool {
        if (!in_array($typ, self::CHART_TYPEN, true) || !in_array($wertModus, self::WERT_MODI, true)) {
            return false;
        }
        $e = null;
        if ($einheit !== null) {
            $e = self::einheitPruefen($einheit);
            if ($e === null) {
                return false;
            }
        }
        $st = $pdo->prepare(
            'UPDATE fm_chart_sel SET chart_typ = ?, wert_modus = ?, einheit = ? WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?'
        );
        $st->execute(array($typ, $wertModus, $e, $siteId, $msno, $blockUuid, $outName));
        return $st->rowCount() === 1;
    }

    /**
     * Ersetzt die komplette gespeicherte Standort-Reihenfolge auf einmal -
     * dasselbe "immer die volle Liste" Muster wie layoutSpeichern(), nur in
     * fm_chart_site_order statt fm_chart_sel. Leere $reihenfolge loescht
     * die eigene Standort-Reihenfolge wieder (Rueckkehr zur Default-Regel).
     *
     * @param array $reihenfolge Liste von ['b'=>block_uuid,'o'=>out_name,'msno'=>int]
     */
    public static function siteOrderSpeichern(PDO $pdo, string $siteId, array $reihenfolge, int $now): void
    {
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM fm_chart_site_order WHERE site_id = ?')->execute(array($siteId));
            $ins = $pdo->prepare(
                'INSERT INTO fm_chart_site_order (site_id, msno, block_uuid, out_name, position) VALUES (?,?,?,?,?)'
            );
            foreach ($reihenfolge as $i => $w) {
                if (!is_array($w) || !isset($w['b'], $w['o'], $w['msno'])
                    || !is_string($w['b']) || !is_string($w['o']) || !is_int($w['msno'])) {
                    continue;
                }
                $ins->execute(array($siteId, $w['msno'], $w['b'], $w['o'], $i));
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Grundlage des Reiters "Charts": mit $msno die Karten EINES
     * Miniservers (wie layoutLesen(), nur mit msno-Feld angereichert), ohne
     * $msno die site-weite Liste - siehe Spec Abschnitt 4.2. Ohne eigene
     * Standort-Reihenfolge: Miniserver in ihrer normalen Reihenfolge
     * (msno ASC, wie Store::miniservers() sie ueberall liefert), darin
     * jeweils dessen eigene layoutLesen()-Reihenfolge. Mit eigener
     * Standort-Reihenfolge: deren position gewinnt fuer jede Karte, die
     * dort eine Zeile hat; eine Karte ohne solche Zeile (neu aktivierter
     * Wert) wird an genau der Stelle eingefuegt, an der sie in der
     * Default-Liste steht, aber HINTER alle Karten mit eigener Position
     * geschoben - sie verschwindet nicht, taucht aber am Ende auf.
     */
    public static function darstellungListe(PDO $pdo, string $siteId, ?int $msno): array
    {
        if ($msno !== null) {
            $aus = array();
            foreach (self::layoutLesen($pdo, $siteId, $msno) as $r) {
                $r['msno'] = $msno;
                $aus[] = $r;
            }
            return $aus;
        }

        $standard = array();
        foreach ((new Store($pdo))->miniservers($siteId) as $m) {
            $ms = (int)$m['msno'];
            foreach (self::layoutLesen($pdo, $siteId, $ms) as $r) {
                $r['msno'] = $ms;
                $standard[] = $r;
            }
        }

        $st = $pdo->prepare('SELECT msno, block_uuid, out_name, position FROM fm_chart_site_order WHERE site_id = ? ORDER BY position ASC');
        $st->execute(array($siteId));
        $eigen = $st->fetchAll();
        if (count($eigen) === 0) {
            return $standard;
        }
        $eigenePos = array();
        foreach ($eigen as $e) {
            $eigenePos[$e['msno'] . '|' . $e['block_uuid'] . '|' . $e['out_name']] = (int)$e['position'];
        }
        $mitPosition = array();
        $ohnePosition = array();
        foreach ($standard as $r) {
            $k = $r['msno'] . '|' . $r['block_uuid'] . '|' . $r['out_name'];
            if (isset($eigenePos[$k])) {
                $mitPosition[] = array('pos' => $eigenePos[$k], 'row' => $r);
            } else {
                $ohnePosition[] = $r;
            }
        }
        usort($mitPosition, function ($a, $b) { return $a['pos'] <=> $b['pos']; });
        $aus = array_map(function ($e) { return $e['row']; }, $mitPosition);
        return array_merge($aus, $ohnePosition);
    }

    /**
     * Ohne $msno die Auswahl des ganzen Standorts - das ist die Zahl, gegen
     * die die eingestellte Chart-Grenze zaehlt. MIT $msno die eines einzelnen
     * Miniservers, fuer die Rueckfrage "alle Werte DIESES Miniservers
     * abwaehlen": die kann der Browser nicht selbst zaehlen, er sieht immer
     * nur einen Ausschnitt der Liste.
     */
    public static function auswahlAnzahl(PDO $pdo, string $siteId, ?int $msno = null): int
    {
        // Geloeschte zaehlen nicht zur Grenze: Sie werden nicht abgefragt.
        $sql = 'SELECT COUNT(*) FROM fm_chart_sel WHERE site_id = ? AND geloescht_at IS NULL';
        $arg = array($siteId);
        if ($msno !== null) {
            $sql .= ' AND msno = ?';
            $arg[] = $msno;
        }
        $st = $pdo->prepare($sql);
        $st->execute($arg);
        return (int)$st->fetchColumn();
    }

    /**
     * Aktive Zeilen, die ein gegebener Filter zeigt - die Rueckfrage von
     * "Alle deaktivieren" (Nutzerkorrektur 2026-09-22: der Knopf wirkt nur
     * noch auf das Sichtbare, siehe auswahlSichtbareEntfernen()) nennt seit-
     * dem diese Zahl statt der gesamten Auswahl des Miniservers. Erzwingt
     * aktiv=ja, unabhaengig davon, was der Partner selbst dafuer eingestellt
     * hat - filtert er gerade auf "nicht aktiv", gibt es folgerichtig nichts
     * zu deaktivieren.
     *
     * @param array $filter q, raum, kat, typ, visu, wert - wie bei "suche"
     * @param ?int $msno null = alle Miniserver des Standorts (Reiter
     *   "Systemwerte" auf site.php)
     */
    public static function auswahlAnzahlSichtbar(PDO $pdo, string $siteId, ?int $msno, array $filter, int $now): int
    {
        $f = $filter;
        $f['aktiv'] = 'ja';
        list($von, $arg) = ChartKatalog::klausel($siteId, $msno, $f, $now);
        $st = $pdo->prepare('SELECT COUNT(*) ' . $von);
        $st->execute($arg);
        return (int)$st->fetchColumn();
    }

    /**
     * Ersetzt die Auswahl EINES Miniservers. Die Grenze gilt je Standort
     * ueber alle seine Miniserver. Ein bereits gewaehlter Ausgang, der im
     * Katalog nicht mehr steht, darf gewaehlt bleiben (ein voruebergehend
     * fehlender Ausgang loescht keine Auswahl); NEU gewaehlt werden kann nur,
     * was im Katalog steht.
     *
     * Der Katalog kommt seit 2026-09-21 aus der Projektdatei (FM\ChartKatalog).
     * Diese Datei laedt ihn bewusst NICHT per require_once - ChartKatalog.php
     * laedt umgekehrt Chart.php; die Aufrufer laden beide.
     */
    public static function auswahlSetzen(PDO $pdo, string $siteId, int $msno, array $wahl, ?int $maxWerte, array $wer, int $now): array
    {
        $fehl = function (string $c): array { return array('ok' => false, 'fehler' => $c); };
        $alt = array();
        foreach (self::auswahlLesen($pdo, $siteId, $msno) as $r) {
            $alt[$r['block_uuid'] . '|' . $r['out_name']] = $r;
        }
        $neu = array();
        foreach ($wahl as $w) {
            if (!is_array($w) || !isset($w['b'], $w['o']) || !is_string($w['b']) || !is_string($w['o'])
                || preg_match(self::UUID_MUSTER, $w['b']) !== 1 || preg_match(self::OUT_MUSTER, $w['o']) !== 1) {
                return $fehl('ungueltig');
            }
            $neu[$w['b'] . '|' . $w['o']] = $w;
        }
        $kat = count($neu) > 0 ? \FM\ChartKatalog::vorhanden($pdo, $siteId, $msno, array_keys($neu)) : array();
        foreach ($neu as $k => $w) {
            if (!isset($kat[$k]) && !isset($alt[$k])) {
                return $fehl('unbekannt');
            }
        }
        $andere = self::auswahlAnzahl($pdo, $siteId) - count($alt);
        if ($maxWerte !== null && $andere + count($neu) > $maxWerte) {
            return $fehl('chart_grenze');
        }

        Audit::log($pdo, $wer, 'chart_auswahl', $siteId, 'ms' . $msno . ': ' . count($neu) . ' Werte', $now);

        $von = isset($wer['email']) ? self::kuerzen((string)$wer['email'], 190) : '';
        $pdo->beginTransaction();
        try {
            foreach ($alt as $k => $r) {
                if (!isset($neu[$k])) {
                    $pdo->prepare('DELETE FROM fm_chart_sel WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?')
                        ->execute(array($siteId, $msno, $r['block_uuid'], $r['out_name']));
                }
            }
            $ins = $pdo->prepare(
                'INSERT IGNORE INTO fm_chart_sel (site_id,msno,block_uuid,out_name,skey,label,angelegt_at,angelegt_von) '
                . 'VALUES (?,?,?,?,?,?,?,?)'
            );
            $lab = $pdo->prepare('SELECT block_name FROM fm_chart_katalog WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?');
            foreach ($neu as $k => $w) {
                if (isset($alt[$k])) {
                    continue;
                }
                $lab->execute(array($siteId, $msno, $w['b'], $w['o']));
                $name = (string)$lab->fetchColumn();
                $label = self::kuerzen($name !== '' ? $name . ' - ' . $w['o'] : $w['b'], 190);
                $ins->execute(array($siteId, $msno, $w['b'], $w['o'], self::skey($w['b'], $w['o']), $label, $now, $von));
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return array('ok' => true, 'fehler' => '');
    }

    /**
     * Aendert die Auswahl eines Miniservers um ein Delta. Zaehlt der Endstand
     * (nach Abwaehlen und Hinzufuegen) ueber der Grenze, wird nichts geaendert.
     * Die Grenze wird in der Transaktion nach dem Schreiben erneut geprueft,
     * damit zwei gleichzeitige Aufrufe sie nicht beide vor dem Schreiben
     * unterschreiten.
     */
    public static function auswahlAendern(PDO $pdo, string $siteId, int $msno, array $hinzu, array $weg, ?int $maxWerte, array $wer, int $now): array
    {
        $fehl = function (string $c): array { return array('ok' => false, 'fehler' => $c); };
        $pruefe = function (array $liste) {
            $aus = array();
            foreach ($liste as $w) {
                if (!is_array($w) || !isset($w['b'], $w['o']) || !is_string($w['b']) || !is_string($w['o'])
                    || preg_match(self::UUID_MUSTER, $w['b']) !== 1 || preg_match(self::OUT_MUSTER, $w['o']) !== 1) {
                    return null;
                }
                $aus[$w['b'] . '|' . $w['o']] = $w;
            }
            return $aus;
        };
        $add = $pruefe($hinzu);
        $del = $pruefe($weg);
        if ($add === null || $del === null) {
            return $fehl('ungueltig');
        }
        $alt = array();
        foreach (self::auswahlLesen($pdo, $siteId, $msno) as $r) {
            $alt[$r['block_uuid'] . '|' . $r['out_name']] = $r;
        }
        $neu = array();
        foreach ($add as $k => $w) {
            if (!isset($alt[$k])) {
                $neu[$k] = $w;
            }
        }
        $entfernt = 0;
        foreach ($del as $k => $w) {
            if (isset($alt[$k])) {
                $entfernt++;
            }
        }
        if (count($neu) > 0) {
            $da = \FM\ChartKatalog::vorhanden($pdo, $siteId, $msno, array_keys($neu));
            foreach ($neu as $k => $w) {
                if (!isset($da[$k])) {
                    return $fehl('unbekannt');
                }
            }
        }
        $endstand = self::auswahlAnzahl($pdo, $siteId) + count($neu) - $entfernt;
        if ($maxWerte !== null && $endstand > $maxWerte) {
            return $fehl('chart_grenze');
        }
        Audit::log($pdo, $wer, 'chart_auswahl', $siteId, 'ms' . $msno . ': +' . count($neu) . ' -' . $entfernt, $now);
        $von = isset($wer['email']) ? self::kuerzen((string)$wer['email'], 190) : '';
        $pdo->beginTransaction();
        try {
            $delSt = $pdo->prepare('DELETE FROM fm_chart_sel WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?');
            foreach ($del as $k => $w) {
                if (isset($alt[$k])) {
                    $delSt->execute(array($siteId, $msno, $w['b'], $w['o']));
                }
            }
            $ins = $pdo->prepare(
                'INSERT IGNORE INTO fm_chart_sel (site_id,msno,block_uuid,out_name,skey,label,angelegt_at,angelegt_von) '
                . 'VALUES (?,?,?,?,?,?,?,?)'
            );
            $lab = $pdo->prepare('SELECT block_name FROM fm_chart_katalog WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?');
            foreach ($neu as $k => $w) {
                $lab->execute(array($siteId, $msno, $w['b'], $w['o']));
                $name = (string)$lab->fetchColumn();
                $ins->execute(array($siteId, $msno, $w['b'], $w['o'], self::skey($w['b'], $w['o']),
                    self::kuerzen($name !== '' ? $name . ' - ' . $w['o'] : $w['b'], 190), $now, $von));
            }
            if ($maxWerte !== null && self::auswahlAnzahl($pdo, $siteId) > $maxWerte) {
                $pdo->rollBack();
                return $fehl('chart_grenze');
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return array('ok' => true, 'fehler' => '');
    }

    /**
     * "Alle deaktivieren" (bis 2026-09-22 "Alle abwaehlen"): wirkt bewusst
     * nur auf das, was der aktuelle Filter der Tabelle gerade zeigt, nicht
     * auf die gesamte Auswahl des Miniservers (Nutzerkorrektur - ein
     * Standort kann tausende gewaehlte Werte haben, von denen die Tabelle
     * immer nur einen Ausschnitt laedt; "alles" haette Zeilen ausserhalb
     * dieses Ausschnitts mit abgewaehlt, ohne dass der Partner sie je
     * gesehen hat). Die Filterklausel kommt aus ChartKatalog::klausel() -
     * derselbe Code wie bei der Suche, damit "sichtbar" hier und dort
     * garantiert dasselbe bedeutet. Ein DELETE ... JOIN auf die gefilterte
     * Menge statt eines Zwischenschritts durch PHP: Bei tausenden Treffern
     * waere die Liste selbst der teure Teil gewesen, nicht das Loeschen.
     *
     * @param array $filter q, raum, kat, typ, aktiv, visu, wert - wie bei "suche"
     * @param ?int $msno null = alle Miniserver des Standorts (Reiter
     *   "Systemwerte" auf site.php) - der Join steht deshalb auf g.m =
     *   s.msno statt einer festen WHERE-Bedingung: klausel() schraenkt
     *   msno bereits selbst ein (fest oder ueber $filter['msno']), die
     *   Trefferzeilen g tragen ihre EIGENE msno mit.
     */
    public static function auswahlSichtbareEntfernen(PDO $pdo, string $siteId, ?int $msno, array $filter, array $wer, int $now): int
    {
        list($von, $arg) = ChartKatalog::klausel($siteId, $msno, $filter, $now);
        $sql = 'DELETE s FROM fm_chart_sel s INNER JOIN (SELECT k.msno AS m, k.block_uuid AS b, k.out_name AS o ' . $von . ') g '
            . 'ON g.m = s.msno AND g.b = s.block_uuid AND g.o = s.out_name WHERE s.site_id = ? AND s.geloescht_at IS NULL';
        $st = $pdo->prepare($sql);
        $st->execute(array_merge($arg, array($siteId)));
        $n = $st->rowCount();
        Audit::log($pdo, $wer, 'chart_auswahl', $siteId, 'ms' . ($msno ?? 'alle') . ': sichtbare deaktiviert (' . $n . ')', $now);
        return $n;
    }

    /**
     * Zahl der als geloescht markierten Werte - der Hinweis oben im Reiter
     * "Systemwerte".
     *
     * @param ?int $msno null = alle Miniserver des Standorts
     */
    public static function geloeschtAnzahl(PDO $pdo, string $siteId, ?int $msno): int
    {
        $sql = 'SELECT COUNT(*) FROM fm_chart_sel WHERE site_id = ? AND geloescht_at IS NOT NULL';
        $arg = array($siteId);
        if ($msno !== null) {
            $sql .= ' AND msno = ?';
            $arg[] = $msno;
        }
        $st = $pdo->prepare($sql);
        $st->execute($arg);
        return (int)$st->fetchColumn();
    }

    /**
     * Was nach dem Loeschen eines Werts auf ihn zeigt und stehen bleibt:
     * Dashboards, Alarmregeln und Systemschemas (je Stueck, nicht je
     * Kachel). Sie zeigen danach ihren Hinweis, dass die Quelle fehlt.
     *
     * @return array{dashboards:int, alarme:int, schemas:int}
     */
    public static function loeschFolgen(PDO $pdo, string $siteId, int $msno, string $b, string $o): array
    {
        $ziel = $b . '|' . $o;
        $zahl = function (string $sql, array $arg) use ($pdo): int {
            $st = $pdo->prepare($sql);
            $st->execute($arg);
            return (int)$st->fetchColumn();
        };
        return array(
            'dashboards' => $zahl("SELECT COUNT(DISTINCT dashboard_id) FROM fm_dashboard_kachel WHERE site_id = ? AND msno = ? AND art = 'wert' AND ziel = ?",
                array($siteId, $msno, $ziel)),
            'alarme' => $zahl("SELECT COUNT(*) FROM fm_alarm_regel WHERE site_id = ? AND msno = ? AND quelle = 'wert' AND quelle_key = ?",
                array($siteId, $msno, self::skey($b, $o))),
            'schemas' => $zahl("SELECT COUNT(DISTINCT schema_id) FROM fm_schema_element WHERE site_id = ? AND msno = ? AND art = 'wert' AND ziel = ?",
                array($siteId, $msno, $ziel)),
        );
    }

    /**
     * Loescht einen als geloescht markierten Wert endgueltig: Verlauf,
     * letzten Wert, offene Anforderung, Platz in der Standort-Reihenfolge,
     * Freigabe des Charts, den Eintrag in der Auswahl und die erhaltene
     * Katalogzeile. Dashboards, Alarmregeln und Systemschemas behalten
     * ihren Verweis, bis er dort entfernt wird.
     *
     * Nur fuer markierte Werte - ein vorhandener wird deaktiviert, nicht
     * geloescht (Fehler 'nicht_geloescht').
     */
    public static function geloeschtEntfernen(PDO $pdo, string $siteId, int $msno, string $b, string $o, array $wer, int $now): array
    {
        if (preg_match(self::UUID_MUSTER, $b) !== 1 || preg_match(self::OUT_MUSTER, $o) !== 1) {
            return array('ok' => false, 'fehler' => 'ungueltig');
        }
        $skey = self::skey($b, $o);
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT label FROM fm_chart_sel WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ? '
                . 'AND geloescht_at IS NOT NULL FOR UPDATE');
            $st->execute(array($siteId, $msno, $b, $o));
            $label = $st->fetchColumn();
            if ($label === false) {
                $pdo->rollBack();
                return array('ok' => false, 'fehler' => 'nicht_geloescht');
            }
            foreach (array('fm_chart_data', 'fm_chart_block') as $t) {
                $pdo->prepare('DELETE FROM ' . $t . ' WHERE site_id = ? AND msno = ? AND skey = ?')->execute(array($siteId, $msno, $skey));
            }
            foreach (array('fm_chart_wert', 'fm_chart_anforderung', 'fm_chart_site_order', 'fm_chart_sel', 'fm_chart_katalog') as $t) {
                $pdo->prepare('DELETE FROM ' . $t . ' WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?')
                    ->execute(array($siteId, $msno, $b, $o));
            }
            $pdo->prepare("DELETE FROM fm_chart_freigabe WHERE site_id = ? AND msno = ? AND art = 'wert' AND ziel = ?")
                ->execute(array($siteId, $msno, $b . '|' . $o));
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        Audit::log($pdo, $wer, 'chart_geloescht', $siteId, 'ms' . $msno . ': ' . (string)$label, $now);
        return array('ok' => true, 'fehler' => '');
    }

    public static function auswahlFuerAgent(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare(
            'SELECT msno, block_uuid, out_name FROM fm_chart_sel WHERE site_id = ? AND geloescht_at IS NULL ORDER BY msno, block_uuid, out_name'
        );
        $st->execute(array($siteId));
        $aus = array();
        foreach ($st->fetchAll() as $r) {
            $aus[] = array('msno' => (int)$r['msno'], 'b' => (string)$r['block_uuid'], 'o' => (string)$r['out_name']);
        }
        return $aus;
    }

    /**
     * Platz fuer die Auswahl in der Antwort an ein SmartFleet-Gateway, in Bytes.
     *
     * Die Firmware liest hoechstens 256 KB je Antwort (fm_sync.c). Eine
     * laengere scheitert dort an der Signatur und wird GANZ verworfen, samt
     * Auftraegen - das Gateway stuende still. Der Rest bleibt fuer Auftraege
     * und Tresornamen. Reicht fuer gut 3000 Werte je Gateway.
     */
    const GATEWAY_BYTES = 200 * 1024;

    /** Die Auswahl, gekuerzt auf GATEWAY_BYTES. */
    public static function auswahlFuerGateway(array $liste): array
    {
        $bytes = 2;
        foreach ($liste as $i => $e) {
            $bytes += strlen((string)json_encode($e)) + 1;
            if ($bytes > self::GATEWAY_BYTES) {
                return array_slice($liste, 0, $i);
            }
        }
        return $liste;
    }

    const ANFORDERUNG_MAX = 50;
    const ANFORDERUNG_TTL = 600;
    /**
     * Obergrenze der cr-Antworten ueber ALLE Datensaetze EINES Polls.
     *
     * ANFORDERUNG_MAX begrenzt nur einen einzelnen Datensatz. Ein Rumpf von
     * 2 MB traegt aber tausende Datensaetze, und jede cr-Antwort kostet drei
     * Abfragen (Katalogpruefung, Wert schreiben, Anforderung loeschen) - ohne
     * eine Gesamtgrenze wuerde ein einziger Poll sechsstellig viele Abfragen
     * ausloesen. Anders als bei 'ch' zaehlt Metrics::ingest die cr-Datensaetze
     * nicht mit (sie tragen keine Messwerte), 'records' bremst hier also
     * nichts.
     *
     * 500 = zehn Minuten Rueckstand bei ANFORDERUNG_MAX Antworten je Minute.
     * Was darueber hinaus kaeme, waere ohnehin wertlos: Eine Anforderung
     * verfaellt nach ANFORDERUNG_TTL (600 s), und danach fragt die
     * Oberflaeche neu. Hier gilt deshalb NICHT "lieber doppelt als weg" wie
     * bei Messwerten - ein verworfener Momentanwert ist einen Klick wert,
     * ein zurueckgehaltenes 'records' dagegen liesse den Agenten dieselbe
     * Telemetrie erneut senden.
     */
    const ANFORDERUNG_INGEST_MAX = 500;
    /**
     * Chartwerte je Aufruf. Deutlich ueber Metrics::MAX_VALUES (5000): Den
     * ersten Datensatz nimmt der Sync immer ganz an, und bei einer Auswahl
     * ohne Hoechstzahl kann er allein groesser sein.
     */
    const INGEST_MAX  = 20000;
    const HISTORIE_MAX = 5000;

    /** Einzelansicht: 90 Tage (die Vorgabe) im 5-Minuten-Takt, ohne Zusammenfassen. */
    const HISTORIE_MAX_EINZEL = 26000;

    /**
     * Nimmt Chartwerte aus den Sync-Datensaetzen an. Verworfen wird, was zu
     * keiner Auswahl gehoert oder nicht numerisch ist. Wie bei der Telemetrie
     * gilt: lieber doppelt als weg - ein doppelt gesendeter Wert verschiebt
     * den Mittelwert eines Eimers kaum, ein verlorener fehlt fuer immer.
     *
     * @return array werte, verworfen
     */
    public static function ingest(PDO $pdo, string $siteId, array $samples, int $now): array
    {
        $erlaubt = array();
        foreach (self::auswahlLesen($pdo, $siteId) as $r) {
            $erlaubt[(int)$r['msno'] . '|' . $r['block_uuid'] . '|' . $r['out_name']] = (string)$r['skey'];
        }
        $up = $pdo->prepare(
            'INSERT INTO fm_chart_data (site_id,msno,skey,step,bucket,vsum,vmax,n,verdichtet) VALUES (?,?,?,?,?,?,?,1,0) '
            . 'ON DUPLICATE KEY UPDATE vsum = vsum + VALUES(vsum), vmax = GREATEST(vmax, VALUES(vmax)), n = n + 1'
        );
        $werte = 0;
        $verworfen = 0;
        $crRest = self::ANFORDERUNG_INGEST_MAX;
        $letzte = array();
        foreach ($samples as $s) {
            if (!is_array($s) || !isset($s['ts']) || !is_numeric($s['ts'])) {
                continue;
            }
            $hatCr = isset($s['cr']) && is_array($s['cr']);
            $hatCh = isset($s['ch']) && is_array($s['ch']);
            if (!$hatCr && !$hatCh) {
                continue;
            }
            $ts = (int)$s['ts'];
            if ($ts < $now - 86400 * 7 || $ts > $now + 3600) {
                $ts = $now;
            }
            if ($hatCr && $crRest > 0) {
                // Der Rest des Budgets wird VOR dem Aufruf abgezogen, nicht
                // die Zahl der angenommenen Antworten danach: Bezahlt wird
                // je angesehenem Eintrag, auch je verworfenem.
                $nehmen = min(count($s['cr']), self::ANFORDERUNG_MAX, $crRest);
                $crRest -= $nehmen;
                try {
                    self::wertAnnehmen($pdo, $siteId, array_slice($s['cr'], 0, $nehmen), $now);
                } catch (\Throwable $e) {
                    error_log('FM Chart: cr nicht angenommen: ' . $e->getMessage());
                }
            }
            if (!$hatCh) {
                continue;
            }
            $bucket = $ts - ($ts % self::STEP_DETAIL);
            // Die Werte eines Datensatzes in EINER Transaktion statt je Wert
            // ein Commit (Serveroptimierung M5). Committet wird auch nach
            // einem Fehler - wie bisher im Autocommit bleibt, was schon
            // geschrieben ist ("lieber doppelt als weg", siehe oben).
            $eigeneTx = !$pdo->inTransaction();
            if ($eigeneTx) {
                $pdo->beginTransaction();
            }
            try {
                self::chZeilen($s['ch'], $siteId, $bucket, $ts, $erlaubt, $up, $werte, $verworfen, $letzte);
            } finally {
                if ($eigeneTx && $pdo->inTransaction()) {
                    try {
                        $pdo->commit();
                    } catch (\Throwable $e) {
                        error_log('FM Chart: Commit der Chartwerte gescheitert: ' . $e->getMessage());
                    }
                }
            }
        }
        self::letzteSpeichern($pdo, $siteId, $now, $letzte);
        return array('werte' => $werte, 'verworfen' => $verworfen);
    }

    /** Die ch-Eintraege eines Datensatzes von ingest(); Zaehler und $letzte per Referenz. */
    private static function chZeilen(array $liste, string $siteId, int $bucket, int $ts, array $erlaubt, \PDOStatement $up,
                                     int &$werte, int &$verworfen, array &$letzte): void
    {
        foreach ($liste as $c) {
            if ($werte >= self::INGEST_MAX) {
                // Nur diese Reihe abbrechen: cr-Antworten spaeterer Datensaetze
                // (klein, vor ch behandelt) gehen sonst verloren.
                break;
            }
            if (!is_array($c) || !isset($c['msno'], $c['b'], $c['o'], $c['v']) || !is_numeric($c['msno'])
                || !is_string($c['b']) || !is_string($c['o'])
                || !(is_int($c['v']) || is_float($c['v'])) || !is_finite((float)$c['v'])) {
                $verworfen++;
                continue;
            }
            $k = (int)$c['msno'] . '|' . $c['b'] . '|' . $c['o'];
            if (!isset($erlaubt[$k])) {
                $verworfen++;
                continue;
            }
            $v = (float)$c['v'];
            $up->execute(array($siteId, (int)$c['msno'], $erlaubt[$k], self::STEP_DETAIL, $bucket, $v, $v));
            $werte++;
            if (!isset($letzte[$k]) || $ts >= $letzte[$k][4]) {
                $letzte[$k] = array((int)$c['msno'], $c['b'], $c['o'], $v, $ts, self::einheitAusDatensatz($c));
            }
        }
    }

    /** Zuletzt bekannter Wert je Ausgang aus ingest(). */
    private static function letzteSpeichern(PDO $pdo, string $siteId, int $now, array $letzte): void
    {
        // Zuletzt bekannter Wert: nur der letzte je Ausgang, ein Fehler hier
        // darf die Aufnahme der Reihen nicht abbrechen.
        if ($letzte) {
            try {
                $speichern = self::wertStatement($pdo);
                $pdo->beginTransaction();
                try {
                    foreach ($letzte as $l) {
                        self::wertSpeichern($speichern, $siteId, $l[0], $l[1], $l[2], $l[3], min($l[4], $now), $l[5]);
                    }
                    $pdo->commit();
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
            } catch (\Throwable $e) {
                error_log('FM Chart: letzte Werte nicht gespeichert: ' . $e->getMessage());
            }
        }
    }

    /**
     * Fordert den aktuellen Wert eines Ausgangs an (Agent liest ihn beim naechsten
     * Poll). Die Obergrenze wird unter einer Sperre der Standortzeile geprueft:
     * zwei gleichzeitige Anforderungen duerfen sie nicht gemeinsam ueberschreiten.
     */
    public static function wertAnfordern(PDO $pdo, string $siteId, int $msno, string $b, string $o, int $now): array
    {
        if (preg_match(self::UUID_MUSTER, $b) !== 1 || preg_match(self::OUT_MUSTER, $o) !== 1) {
            return array('ok' => false, 'fehler' => 'ungueltig');
        }
        if (count(ChartKatalog::vorhanden($pdo, $siteId, $msno, array($b . '|' . $o))) === 0) {
            return array('ok' => false, 'fehler' => 'unbekannt');
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM fm_site WHERE id = ? FOR UPDATE')->execute(array($siteId));
            $st = $pdo->prepare('SELECT COUNT(*) FROM fm_chart_anforderung WHERE site_id = ? AND angefordert_at > ?');
            $st->execute(array($siteId, $now - self::ANFORDERUNG_TTL));
            $offen = (int)$st->fetchColumn();
            $st = $pdo->prepare('SELECT 1 FROM fm_chart_anforderung WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ? AND angefordert_at > ?');
            $st->execute(array($siteId, $msno, $b, $o, $now - self::ANFORDERUNG_TTL));
            $schon = $st->fetchColumn() !== false;
            if (!$schon && $offen >= self::ANFORDERUNG_MAX) {
                $pdo->rollBack();
                return array('ok' => false, 'fehler' => 'chart_anforderungen_grenze');
            }
            $pdo->prepare('INSERT INTO fm_chart_anforderung (site_id,msno,block_uuid,out_name,angefordert_at) VALUES (?,?,?,?,?) '
                . 'ON DUPLICATE KEY UPDATE angefordert_at = VALUES(angefordert_at)')->execute(array($siteId, $msno, $b, $o, $now));
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return array('ok' => true, 'fehler' => '');
    }

    /**
     * "Werte aktualisieren" (bis 2026-09-22 bedeutete der Knopf an dieser
     * Stelle "Aktualisieren" = Auftrag projekt_neu, die Projektdatei neu
     * vom Miniserver einlesen - siehe Klassenkommentar von
     * ChartKatalog::bauen(); dieser schwerere Vorgang bleibt dem Knopf im
     * leeren Zustand vorbehalten). Fordert fuer alle Zeilen, die der
     * aktuelle Filter zeigt UND die aktiv sind oder bereits einen Wert
     * tragen, denselben Ausgang an - fachlich dasselbe wie ein Klick auf
     * "Wert anfordern" je Zeile, nur gebuendelt. Bis 1.7.3 zaehlte nur der
     * vorhandene Wert; frisch angehakte Ausgaenge fielen damit heraus, obwohl
     * der Partner gerade auf sie wartet. Nur eine Zeile, die weder aktiv ist
     * noch je gelesen wurde, bleibt beim Knopf in ihrer Spalte.
     *
     * Dieselbe Sperre und Obergrenze wie wertAnfordern() (ANFORDERUNG_MAX
     * offene Anforderungen je Standort, ueber alle Miniserver): was nicht
     * mehr hineinpasst, bleibt unangetastet und wird als "uebersprungen"
     * gemeldet - der Partner sieht es beim naechsten Versuch, sobald
     * aeltere Anforderungen verfallen sind (ANFORDERUNG_TTL). Aktive
     * Ausgaenge kommen deshalb zuerst an die Reihe.
     *
     * @param array $filter q, raum, kat, typ, aktiv, visu, wert - wie bei "suche"
     * @param ?int $msno null = alle Miniserver des Standorts (Reiter
     *   "Systemwerte" auf site.php) - k.msno steht deshalb mit im SELECT
     *   und wird JE ZEILE fuer die Anforderung benutzt, nicht mehr der
     *   Funktionsparameter (der bei "alle" gar nicht mehr feststeht).
     * @return array{angefordert:int, uebersprungen:int}
     */
    public static function werteAktualisieren(PDO $pdo, string $siteId, ?int $msno, array $filter, int $now): array
    {
        list($von, $arg) = ChartKatalog::klausel($siteId, $msno, $filter, $now);
        $sql = 'SELECT k.msno, k.block_uuid, k.out_name ' . $von . ' AND (w.wert IS NOT NULL OR s.block_uuid IS NOT NULL) AND s.geloescht_at IS NULL '
            . 'ORDER BY (s.block_uuid IS NULL), k.msno, k.block_uuid, k.out_name LIMIT ' . (self::ANFORDERUNG_MAX * 4);
        $st = $pdo->prepare($sql);
        $st->execute($arg);
        $zeilen = $st->fetchAll();
        $angefordert = 0;
        $uebersprungen = 0;
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM fm_site WHERE id = ? FOR UPDATE')->execute(array($siteId));
            $stOffen = $pdo->prepare('SELECT COUNT(*) FROM fm_chart_anforderung WHERE site_id = ? AND angefordert_at > ?');
            $stOffen->execute(array($siteId, $now - self::ANFORDERUNG_TTL));
            $offen = (int)$stOffen->fetchColumn();
            $stSchon = $pdo->prepare('SELECT 1 FROM fm_chart_anforderung WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ? AND angefordert_at > ?');
            $ins = $pdo->prepare('INSERT INTO fm_chart_anforderung (site_id,msno,block_uuid,out_name,angefordert_at) VALUES (?,?,?,?,?) '
                . 'ON DUPLICATE KEY UPDATE angefordert_at = VALUES(angefordert_at)');
            foreach ($zeilen as $z) {
                $zMsno = (int)$z['msno'];
                $stSchon->execute(array($siteId, $zMsno, $z['block_uuid'], $z['out_name'], $now - self::ANFORDERUNG_TTL));
                $schon = $stSchon->fetchColumn() !== false;
                if (!$schon && $offen >= self::ANFORDERUNG_MAX) {
                    $uebersprungen++;
                    continue;
                }
                $ins->execute(array($siteId, $zMsno, $z['block_uuid'], $z['out_name'], $now));
                if (!$schon) {
                    $offen++;
                }
                $angefordert++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return array('angefordert' => $angefordert, 'uebersprungen' => $uebersprungen);
    }

    /** Offene Anforderungen (hoechstens ANFORDERUNG_TTL alt, hoechstens ANFORDERUNG_MAX). */
    public static function anforderungenFuerAgent(PDO $pdo, string $siteId, int $now): array
    {
        $st = $pdo->prepare('SELECT msno, block_uuid, out_name FROM fm_chart_anforderung WHERE site_id = ? AND angefordert_at > ? '
            . 'ORDER BY angefordert_at LIMIT ' . self::ANFORDERUNG_MAX);
        $st->execute(array($siteId, $now - self::ANFORDERUNG_TTL));
        $aus = array();
        foreach ($st->fetchAll() as $r) {
            $aus[] = array('msno' => (int)$r['msno'], 'b' => (string)$r['block_uuid'], 'o' => (string)$r['out_name']);
        }
        return $aus;
    }

    /** Loescht abgelaufene Anforderungen aller Standorte. */
    public static function anfordernAufraeumen(PDO $pdo, int $now): int
    {
        $st = $pdo->prepare('DELETE FROM fm_chart_anforderung WHERE angefordert_at < ?');
        $st->execute(array($now - self::ANFORDERUNG_TTL));
        return $st->rowCount();
    }

    private static function wertStatement(PDO $pdo): \PDOStatement
    {
        return $pdo->prepare('INSERT INTO fm_chart_wert (site_id,msno,block_uuid,out_name,wert,ts,status,einheit) VALUES (?,?,?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE wert = IF(VALUES(ts) >= ts, VALUES(wert), wert), '
            . 'status = IF(VALUES(ts) >= ts, VALUES(status), status), '
            // Eine LEERE Meldung ueberschreibt nie eine vorhandene Einheit -
            // bei benannten Ausgaengen meldet der Agent bauartbedingt keine,
            // das waere also der Normalfall und loeschte die Einheit aus der
            // Projektdatei bei jedem Poll.
            . 'einheit = IF(VALUES(ts) >= ts AND VALUES(einheit) <> \'\', VALUES(einheit), einheit), '
            . 'ts = GREATEST(ts, VALUES(ts))');
    }

    /**
     * Speichert den zuletzt bekannten Wert (v = null: Ausgang nicht lesbar). Ein
     * aelterer Zeitstempel ueberschreibt einen neueren nicht (die Zuweisungen
     * werden in dieser Reihenfolge ausgewertet, ts kommt zuletzt). Der
     * Zeitstempel ist immer Serverzeit oder hoechstens diese - nie eine Zukunft,
     * die spaetere echte Werte sperrte.
     */
    private static function wertSpeichern(\PDOStatement $st, string $siteId, int $msno, string $b, string $o, ?float $v, int $ts, string $einheit = ''): void
    {
        $st->execute(array($siteId, $msno, $b, $o, $v, $ts, $v === null ? 1 : 0, $einheit));
    }

    /**
     * Die Einheit eines Agentendatensatzes, zu '' entschaerft. Eine
     * unbrauchbare Einheit kostet keinen Messwert - sie wird zu "nichts
     * gemeldet", und die vorhandene bleibt stehen.
     *
     * @param array $c
     */
    private static function einheitAusDatensatz(array $c): string
    {
        if (!isset($c['e'])) {
            return '';
        }
        $e = self::einheitPruefen($c['e']);
        return $e === null ? '' : $e;
    }

    /**
     * Antworten des Agents auf Einzelanforderungen. Angenommen werden nur
     * Ausgaenge aus dem Katalog (sonst wuchse die Tabelle mit beliebigen
     * Schluesseln), hoechstens ANFORDERUNG_MAX je Aufruf.
     */
    public static function wertAnnehmen(PDO $pdo, string $siteId, array $cr, int $now): int
    {
        $n = 0;
        $speichern = self::wertStatement($pdo);
        $del = $pdo->prepare('DELETE FROM fm_chart_anforderung WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?');
        foreach (array_slice($cr, 0, self::ANFORDERUNG_MAX) as $c) {
            if (!is_array($c) || !isset($c['msno'], $c['b'], $c['o']) || !is_numeric($c['msno']) || !is_string($c['b']) || !is_string($c['o'])
                || preg_match(self::UUID_MUSTER, $c['b']) !== 1 || preg_match(self::OUT_MUSTER, $c['o']) !== 1) {
                continue;
            }
            $v = null;
            if (array_key_exists('v', $c) && $c['v'] !== null) {
                if (!(is_int($c['v']) || is_float($c['v'])) || !is_finite((float)$c['v'])) {
                    continue;
                }
                $v = (float)$c['v'];
            }
            $msno = (int)$c['msno'];
            if (count(ChartKatalog::vorhanden($pdo, $siteId, $msno, array($c['b'] . '|' . $c['o']))) === 0) {
                continue;
            }
            self::wertSpeichern($speichern, $siteId, $msno, $c['b'], $c['o'], $v, $now, self::einheitAusDatensatz($c));
            $del->execute(array($siteId, $msno, $c['b'], $c['o']));
            $n++;
        }
        return $n;
    }

    /**
     * @param string[] $schluessel "b|o" (hoechstens 100) @return array<string,array>
     * @param ?int $msno null = ueber alle Miniserver des Standorts nachsehen
     *   (Reiter "Systemwerte" auf site.php) - dieselbe Abwaegung wie beim
     *   Baum-Aufbau im Client (charts-auswahl.js): (block_uuid, out_name)
     *   ist praktisch site-weit eindeutig, eine Kollision zwischen zwei
     *   VERSCHIEDENEN Miniservern des Standorts ist nicht ausgeschlossen,
     *   aber vernachlaessigbar - eine msno je angefragtem Schluessel
     *   mitzuschicken haette die 10-Sekunden-Nachfrage (charts-auswahl.js,
     *   nachfragen()) unverhaeltnismaessig verkompliziert.
     */
    public static function werteAbfragen(PDO $pdo, string $siteId, ?int $msno, array $schluessel, ?int $now = null): array
    {
        $now = $now === null ? time() : $now;
        $aus = array();
        $msKlausel = $msno !== null ? ' AND k.msno = ?' : '';
        $st = $pdo->prepare('SELECT w.wert, w.ts, w.status, (a.block_uuid IS NOT NULL) AS angefordert FROM fm_chart_katalog k '
            . 'LEFT JOIN fm_chart_wert w ON w.site_id = k.site_id AND w.msno = k.msno AND w.block_uuid = k.block_uuid AND w.out_name = k.out_name '
            . 'LEFT JOIN fm_chart_anforderung a ON a.site_id = k.site_id AND a.msno = k.msno AND a.block_uuid = k.block_uuid AND a.out_name = k.out_name AND a.angefordert_at > ? '
            . 'WHERE k.site_id = ?' . $msKlausel . ' AND k.block_uuid = ? AND k.out_name = ? LIMIT 1');
        foreach (array_slice($schluessel, 0, 100) as $k) {
            $t = explode('|', (string)$k, 2);
            if (count($t) !== 2) {
                continue;
            }
            $arg = array($now - self::ANFORDERUNG_TTL, $siteId);
            if ($msno !== null) { $arg[] = $msno; }
            array_push($arg, $t[0], $t[1]);
            $st->execute($arg);
            $r = $st->fetch();
            if ($r) {
                $aus[$k] = array('wert' => $r['wert'] === null ? null : (float)$r['wert'], 'wert_ts' => $r['ts'] === null ? 0 : (int)$r['ts'],
                                 'wert_status' => $r['status'] === null ? -1 : (int)$r['status'], 'angefordert' => (bool)(int)$r['angefordert']);
            }
        }
        return $aus;
    }

    /**
     * Punkte einer Reihe. Passen mehr als $max Eimer in das Fenster, wird je w
     * Sekunden zusammengefasst (gruppenbreite()), alte Tage dann aus den
     * Stundenwerten (Metrics::stundenTeil()).
     *
     * $max senkt oder hebt die Punktzahl: eine Dashboard-Kachel braucht
     * weniger, die Einzelansicht zeigt jede Messung.
     */
    public static function historie(
        PDO $pdo, string $siteId, int $msno, string $skey, int $step, int $von, int $bis, int $max = self::HISTORIE_MAX
    ): array
    {
        $w = self::gruppenbreite($step, $von, $bis, $max);
        $letzter = $w > 0 ? self::rand($pdo, $siteId, $msno, $skey, $step, $bis, false) : null;
        $teile = array(array($step, $von, $bis));
        if ($step === self::STEP_DETAIL && $w >= Metrics::STUNDEN_AB && $letzter !== null) {
            $ersterWert    = max($von, (int)self::aeltester($pdo, $siteId, $msno, $skey, $step));
            $ersteStunde   = self::aeltester($pdo, $siteId, $msno, $skey, self::STEP_STUNDE);
            $letzteStunde  = self::rand($pdo, $siteId, $msno, $skey, self::STEP_STUNDE, $bis, false);
            $teil = ($ersteStunde === null || $letzteStunde === null) ? null
                : Metrics::stundenTeil($ersteStunde, $letzteStunde, $ersterWert, $letzter, $von, $bis);
            if ($teil !== null) {
                $w = self::STEP_STUNDE * (int)ceil($w / self::STEP_STUNDE);
                $teile = array(
                    array($step, $von, $teil[0] - 1), array(self::STEP_STUNDE, $teil[0], $teil[1] - 1), array($step, $teil[1], $bis),
                );
            }
        }
        // Seit Stufe 4 liegen abgeschlossene Tage als Block in fm_chart_block,
        // nur die letzten zwei als Zeilen - beides zusammen ergibt die Reihe.
        // Zusammengefasst wird schon beim Lesen: Ohne Frist sind es 105 000
        // Punkte je Jahr, als Ganzes sprengten sie memory_limit 128 MB.
        $gruppen = array();
        $st = $pdo->prepare('SELECT bucket, vsum, vmax, n FROM fm_chart_data WHERE site_id = ? AND msno = ? AND skey = ? AND step = ? '
            . 'AND bucket >= ? AND bucket <= ?');
        foreach ($teile as list($s, $a, $b)) {
            if ($b < $a) {
                continue;
            }
            $st->execute(array($siteId, $msno, $skey, $s, $a, $b));
            $zeilen = array();
            self::zeilenDazu($zeilen, $st->fetchAll());
            ChartBlock::jede($pdo, $siteId, $msno, array($skey), $s, $a, $b, function (string $sk, array $tag) use (&$gruppen, $w, $letzter) {
                self::gruppieren($gruppen, $tag, $w, $letzter);
            });
            self::gruppieren($gruppen, $zeilen, $w, $letzter);
        }
        return self::punkte($gruppen, $max);
    }

    /** Aeltester Eimer einer Reihe in dieser Stufe, null ohne Werte. */
    public static function aeltester(PDO $pdo, string $siteId, int $msno, string $skey, int $step): ?int
    {
        return self::rand($pdo, $siteId, $msno, $skey, $step, 4294967295, true);
    }

    /** Aeltester oder neuester Eimer einer Reihe bis $bis, aus Zeilen und Bloecken. */
    private static function rand(PDO $pdo, string $siteId, int $msno, string $skey, int $step, int $bis, bool $anfang): ?int
    {
        $st = $pdo->prepare('SELECT ' . ($anfang ? 'MIN' : 'MAX')
            . '(bucket) FROM fm_chart_data WHERE site_id = ? AND msno = ? AND skey = ? AND step = ? AND bucket <= ?');
        $st->execute(array($siteId, $msno, $skey, $step, $bis));
        $zeile = $st->fetchColumn();
        $block = $anfang
            ? ChartBlock::aeltester($pdo, $siteId, $msno, $skey, $step)
            : ChartBlock::neuester($pdo, $siteId, $msno, $skey, $step, $bis);
        if ($zeile === null || $zeile === false) {
            return $block;
        }
        if ($block === null) {
            return (int)$zeile;
        }
        return $anfang ? min($block, (int)$zeile) : max($block, (int)$zeile);
    }

    /** Zeilen aus fm_chart_data in Punkte bucket => [vsum, vmax, n] einrechnen (spaete Werte zu einem gepackten Tag addieren sich). */
    private static function zeilenDazu(array &$p, array $zeilen): void
    {
        foreach ($zeilen as $r) {
            $t = (int)$r['bucket'];
            $alt = isset($p[$t]) ? $p[$t] : null;
            $p[$t] = $alt === null
                ? array((float)$r['vsum'], (float)$r['vmax'], (int)$r['n'])
                : array($alt[0] + (float)$r['vsum'], max($alt[1], (float)$r['vmax']), $alt[2] + (int)$r['n']);
        }
    }

    /**
     * Passen mehr als $max Eimer in das Fenster, wird je w Sekunden
     * zusammengefasst (Mittel aus vsum/n, Maximum, t = erster Eimer der Gruppe;
     * Gruppen an festen Grenzen t DIV w) - vorher schnitt LIMIT die NEUESTEN
     * Punkte ab (E1). Die zwei abgezogenen Plaetze sind der neueste Eimer und
     * die angeschnittene Gruppe am Anfang. 0 = nicht zusammenfassen.
     */
    private static function gruppenbreite(int $step, int $von, int $bis, int $max): int
    {
        $eimer = $step > 0 ? intdiv(max(0, $bis - $von), $step) + 1 : 0;
        return $eimer > $max ? $step * (int)ceil($eimer / max(1, $max - 2)) : 0;
    }

    /**
     * Rechnet Eimer in die Gruppen ein, in beliebiger Reihenfolge. Der neueste
     * Eimer bleibt immer ein eigener Punkt: Er ist der "aktuelle Wert" der
     * Ansichten und darf kein Mittel mehrerer Messungen sein.
     *
     * @param array<int|string,array{0:int,1:float,2:float,3:int}> $gruppen [t, vsum, vmax, n]
     * @param array<int,array{0:float,1:float,2:int}> $p bucket => [vsum, vmax, n]
     */
    private static function gruppieren(array &$gruppen, array $p, int $w, ?int $letzter): void
    {
        foreach ($p as $t => $v) {
            $g = $w > 0 ? ($t === $letzter ? 'letzter' : intdiv($t, $w)) : $t;
            if (!isset($gruppen[$g])) {
                $gruppen[$g] = array($t, $v[0], $v[1], $v[2]);
            } else {
                $gruppen[$g][0] = min($gruppen[$g][0], $t);
                $gruppen[$g][1] += $v[0];
                $gruppen[$g][2] = max($gruppen[$g][2], $v[1]);
                $gruppen[$g][3] += $v[2];
            }
        }
    }

    /** Die Gruppen als Punkte fuer die Anzeige, nach Zeit sortiert. */
    private static function punkte(array $gruppen, int $max): array
    {
        usort($gruppen, function (array $a, array $b): int { return $a[0] <=> $b[0]; });
        $aus = array();
        foreach ($gruppen as $x) {
            $n = $x[3];
            $aus[] = array('t' => $x[0], 'avg' => $n > 0 ? $x[1] / $n : 0.0, 'max' => $x[2], 'n' => $n);
            if (count($aus) >= $max) {
                break;
            }
        }
        return $aus;
    }

    const HISTORIE_BATCH_LIMIT = 8000;

    /**
     * Verlauf mehrerer Reihen (EIN Miniserver, EINE Stufe) in einer
     * Abfrage - Grundlage des Kartenblocks im Reiter "Charts": 25 Karten
     * einzeln abzufragen waere 25 Round-Trips fuer denselben Zeitraum.
     * HISTORIE_BATCH_LIMIT ist eine Gesamtobergrenze ueber ALLE Schluessel,
     * nicht je Schluessel - bei 25 Karten und ~288 5-Minuten-Punkten je
     * Karte (24 h) bleibt reichlich Reserve.
     *
     * @return array skey => Liste von ['t'=>bucket,'avg'=>float,'max'=>float,'n'=>int]
     */
    public static function historieBatch(PDO $pdo, string $siteId, int $msno, array $skeys, int $step, int $von, int $bis): array
    {
        $skeys = array_values(array_unique(array_filter($skeys, 'is_string')));
        if (count($skeys) === 0) {
            return array();
        }
        $platzhalter = implode(',', array_fill(0, count($skeys), '?'));
        $st = $pdo->prepare(
            'SELECT skey, bucket, vsum, vmax, n FROM fm_chart_data WHERE site_id = ? AND msno = ? AND step = ? '
            . 'AND bucket >= ? AND bucket <= ? AND skey IN (' . $platzhalter . ') '
            . 'ORDER BY skey ASC, bucket ASC LIMIT ' . self::HISTORIE_BATCH_LIMIT
        );
        $st->execute(array_merge(array($siteId, $msno, $step, $von, $bis), $skeys));
        // Zeilen und Bloecke (Stufe 4) zusammen, wie historie().
        $je = ChartBlock::lesen($pdo, $siteId, $msno, $skeys, $step, $von, $bis);
        $zeilenJe = array();
        foreach ($st->fetchAll() as $r) {
            $zeilenJe[(string)$r['skey']][] = $r;
        }
        $aus = array();
        foreach ($skeys as $sk) {
            $p = isset($je[$sk]) ? $je[$sk] : array();
            if (isset($zeilenJe[$sk])) {
                self::zeilenDazu($p, $zeilenJe[$sk]);
            }
            ksort($p);
            $aus[$sk] = array();
            foreach ($p as $t => $v) {
                $aus[$sk][] = array('t' => $t, 'avg' => $v[2] > 0 ? $v[0] / $v[2] : 0.0, 'max' => $v[1], 'n' => $v[2]);
            }
        }
        return $aus;
    }

    const ROLLUP_BATCH = 200;
    const PRUNE_BATCH  = 5000;
    const META_LAST_RUN = 'chart_last_run';

    /**
     * Hoechstens ein Hintergrundlauf je 60 s ueber alle Standorte, in EINER
     * Anweisung entschieden (dasselbe Muster wie beim Alarmlauf): die
     * WHERE-Bedingung und rowCount() zusammen sind die Pruefung.
     */
    public static function laufErlaubt(PDO $pdo, int $now): bool
    {
        return Meta::riegel($pdo, self::META_LAST_RUN, $now, 60);
    }

    /**
     * Verdichtet vollstaendig vergangene Stunden: 5-Minuten-Zeilen gehen mit
     * Summe, Maximum und Anzahl in die Stundenzeile ein und werden als
     * verdichtet markiert (geloescht wird erst nach der Detailfrist, in
     * prune()). Die laufende Stunde bleibt unberuehrt.
     */
    public static function rollup(PDO $pdo, int $now, float $deadline): array
    {
        // Mengenweise je Stunde (Serveroptimierung M25): bis 1.6.3 vier
        // Anweisungen und ein Commit je 5-Minuten-Zeile (6,5 ms), also hoechstens
        // ~300 Zeilen je Minute fuer den ganzen Server. Jetzt die aelteste offene
        // Stunde fuer ALLE Reihen in einer Transaktion: INSERT ... SELECT ...
        // GROUP BY sperrt die gelesenen Zeilen und Luecken bis zum Commit, ein
        // spaeter Wert fuer dieselbe Stunde wartet also und faellt nicht
        // zwischen Summe und Markierung.
        $rolled = 0;
        $grenze = $now - ($now % self::STEP_STUNDE);
        $aelteste = $pdo->prepare(
            'SELECT bucket FROM fm_chart_data WHERE step = ? AND verdichtet = 0 AND bucket < ? ORDER BY bucket ASC LIMIT 1'
        );
        $summe = $pdo->prepare(
            'INSERT INTO fm_chart_data (site_id,msno,skey,step,bucket,vsum,vmax,n,verdichtet) '
            . 'SELECT site_id, msno, skey, ?, ?, SUM(vsum), MAX(vmax), SUM(n), 0 FROM fm_chart_data '
            . 'WHERE step = ? AND verdichtet = 0 AND bucket >= ? AND bucket < ? GROUP BY site_id, msno, skey '
            . 'ON DUPLICATE KEY UPDATE vsum = vsum + VALUES(vsum), vmax = GREATEST(vmax, VALUES(vmax)), n = n + VALUES(n)'
        );
        $mark = $pdo->prepare(
            'UPDATE fm_chart_data SET verdichtet = 1 WHERE step = ? AND verdichtet = 0 AND bucket >= ? AND bucket < ?'
        );
        while (microtime(true) < $deadline) {
            $aelteste->execute(array(self::STEP_DETAIL, $grenze));
            $b = $aelteste->fetchColumn();
            $aelteste->closeCursor();
            if ($b === false) {
                return array('rolled' => $rolled, 'done' => true);
            }
            $h = (int)$b - ((int)$b % self::STEP_STUNDE);
            $pdo->beginTransaction();
            try {
                $summe->execute(array(self::STEP_STUNDE, $h, self::STEP_DETAIL, $h, $h + self::STEP_STUNDE));
                $mark->execute(array(self::STEP_DETAIL, $h, $h + self::STEP_STUNDE));
                $rolled += $mark->rowCount();
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
        return array('rolled' => $rolled, 'done' => false);
    }

    /**
     * Loescht je Standort Detailwerte nach der Detailfrist und Stundenwerte
     * nach der Stundenfrist (wirksame Grenzen des Standorts). Eine Stufe ohne
     * Frist bleibt unangetastet.
     */
    public static function prune(PDO $pdo, int $now, float $deadline, array $cfg): array
    {
        $geloescht = 0;
        $sites = $pdo->query('SELECT DISTINCT site_id FROM fm_chart_data')->fetchAll();
        foreach ($sites as $s) {
            $site = (string)$s['site_id'];
            $g = self::wirksam($pdo, $cfg, $site);
            foreach (array(self::STEP_DETAIL => $g['detail_tage'], self::STEP_STUNDE => $g['stunden_tage']) as $step => $tage) {
                if ($tage === null) {
                    continue;   // unbegrenzt
                }
                $grenze = $now - $tage * 86400;
                $del = $pdo->prepare(
                    'DELETE FROM fm_chart_data WHERE site_id = ? AND step = ? AND bucket < ? LIMIT ' . self::PRUNE_BATCH
                );
                do {
                    if (microtime(true) >= $deadline) {
                        return array('geloescht' => $geloescht, 'done' => false);
                    }
                    $del->execute(array($site, $step, $grenze));
                    $n = $del->rowCount();
                    $geloescht += $n;
                } while ($n >= self::PRUNE_BATCH);
                // Bloecke ganz vor der Frist (Stufe 4).
                do {
                    if (microtime(true) >= $deadline) {
                        return array('geloescht' => $geloescht, 'done' => false);
                    }
                    $n = ChartBlock::prune($pdo, $site, $step, $grenze, self::PRUNE_BATCH);
                    $geloescht += $n;
                } while ($n >= self::PRUNE_BATCH);
            }
        }
        return array('geloescht' => $geloescht, 'done' => true);
    }

    public static function syncSchritt(PDO $pdo, string $siteId, array $in, int $records, int $now): array
    {
        if ($records > 0 && isset($in['samples']) && is_array($in['samples'])) {
            self::ingest($pdo, $siteId, array_slice($in['samples'], 0, $records), $now);
        }
        return self::auswahlFuerAgent($pdo, $siteId);
    }

    /** $ende: Gesamtfrist des Syncs (M10), kein Schritt laeuft darueber hinaus. */
    public static function hintergrund(PDO $pdo, int $now, array $cfg, ?float $ende = null): void
    {
        if (!self::laufErlaubt($pdo, $now)) {
            return;
        }
        $frist = function (float $budget) use ($ende): float {
            return $ende === null ? microtime(true) + $budget : min(microtime(true) + $budget, $ende);
        };
        self::rollup($pdo, $now, $frist(2.0));
        self::prune($pdo, $now, $frist(1.0), $cfg);
        // Abgeschlossene Tage packen (Stufe 4); bestehende Zeilen ziehen so
        // nach und nach um, aelteste zuerst.
        ChartBlock::archivieren($pdo, $now, $frist(1.0));
        self::anfordernAufraeumen($pdo, $now);
    }
}
