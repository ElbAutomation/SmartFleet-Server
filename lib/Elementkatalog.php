<?php
// Elementkatalog: je Bausteintyp die Art (baustein / unbekannt / ignorieren),
// die vom Miniserver gelieferten Ausgaenge und die Klartexte in de/en.
// Drei Dateien werden zusammengefuehrt:
//   elements.json         (Paket, lib/elemente/)      Autor, per tools/build-elemente.pl
//   elements_import.json  (data_dir/elemente/)        Import: Namen, neue Typen, nie eine Analyse
//   elements_custom.json  (data_dir/elemente/)        Analysen dieser Anlage
// Vorrang bei Art und Ausgaengen: elements.json (baustein/ignorieren) >
// custom > import; "ignorieren" in elements.json hebt nichts auf.
// Namen: elements.json vor custom vor import.
declare(strict_types=1);

namespace FM;

final class Elementkatalog
{
    const ARTEN = array('baustein', 'unbekannt', 'ignorieren');

    /**
     * Groessengrenze der beiden Dateien im Datenordner
     * (elements_import.json, elements_custom.json) in Byte. EINE Zahl fuer
     * alle drei Stellen, die sie braucht: hier beim Lesen,
     * ElementAnalyse::DATEI_MAX_BYTES beim Schreiben der Analysedatei und
     * ElementkatalogUpdate::IMPORT_MAX_BYTES beim Schreiben der
     * Importdatei. Liefen sie auseinander, schriebe die eine Seite eine
     * Datei, die die andere nicht mehr liest - und nichts daran saehe nach
     * einem Fehler aus.
     */
    const MAX_BYTES = 1048576;

    /** @var string */
    private static $basis = '';
    /** @var string|null */
    private static $daten = null;
    /** @var array<string, array|null> */
    private static $quellen = array();
    /** @var array<string, array> */
    private static $ausgangsCache = array();
    /** @var array<string, array|null> */
    private static $artCache = array();
    /** @var string|null */
    private static $standCache = null;

    public static function setzeVerzeichnisse(string $basis, ?string $daten): void
    {
        self::$basis = $basis;
        self::$daten = $daten;
        self::zuruecksetzen();
    }

    /**
     * Datenverzeichnis aus der Serverkonfiguration (data_dir/elemente). Fehlt
     * data_dir, bleibt die bisherige Einstellung; der Cache wird nur bei einer
     * Aenderung geleert.
     */
    public static function konfiguriere(array $cfg): void
    {
        if (!isset($cfg['data_dir']) || !is_string($cfg['data_dir']) || $cfg['data_dir'] === '') {
            return;
        }
        $d = rtrim($cfg['data_dir'], '/') . '/elemente';
        if ($d !== self::$daten) {
            self::$daten = $d;
            self::zuruecksetzen();
        }
    }

    public static function zuruecksetzen(): void
    {
        self::$quellen = array();
        self::$ausgangsCache = array();
        self::$artCache = array();
        self::$standCache = null;
    }

    private static function basis(): string
    {
        return self::$basis !== '' ? self::$basis : __DIR__ . '/elemente';
    }

    /**
     * Gelesene und normalisierte Quelle ('elements', 'import', 'custom'); null,
     * wenn die Datei fehlt oder als Ganzes unbrauchbar ist. Einzelne
     * ungueltige Eintraege werden uebersprungen, nie geworfen.
     */
    private static function quelle(string $q): ?array
    {
        if (array_key_exists($q, self::$quellen)) {
            return self::$quellen[$q];
        }
        if ($q === 'elements') {
            // Die ausgelieferte Datei gehoert zum Paket: Wer sie austauscht,
            // hat ohnehin Dateizugriff auf den Server. Eine Grenze gilt
            // deshalb nur fuer die beiden Dateien im Datenordner, die aus
            // dem Netz (Import) und aus dem Betrieb (Analyse) wachsen.
            $pfad = self::basis() . '/elements.json';
            return self::$quellen[$q] = self::leseDatei($pfad);
        }
        if (self::$daten === null) {
            return self::$quellen[$q] = null;
        }
        return self::$quellen[$q] = self::leseDatei(self::$daten . '/elements_' . $q . '.json', self::MAX_BYTES);
    }

    /**
     * @param int|null $maxBytes Groessengrenze; eine groessere Datei gilt als
     *   ungueltig (null), nicht als abgeschnittener Inhalt - ein halb
     *   gelesener Katalog waere schlimmer als gar keiner.
     */
    private static function leseDatei(string $pfad, ?int $maxBytes = null): ?array
    {
        if ($maxBytes !== null) {
            // Ein Byte mehr lesen, als erlaubt ist: Daran - und nicht an
            // filesize() - erkennt man die Ueberschreitung auch dann, wenn
            // die Datei zwischen Pruefung und Lesen waechst.
            $j = @file_get_contents($pfad, false, null, 0, $maxBytes + 1);
            if (is_string($j) && strlen($j) > $maxBytes) {
                error_log('FM Elementkatalog: ' . basename($pfad) . ' ueber ' . $maxBytes . ' Byte - ignoriert');
                return null;
            }
        } else {
            $j = @file_get_contents($pfad);
        }
        if ($j === false || $j === '') {
            return null;
        }
        $a = json_decode($j, true);
        if (!is_array($a) || count($a) < 1) {
            return null;
        }
        $norm = array();
        foreach ($a as $typ => $e) {
            $typ = (string)$typ;
            if ($typ === '' || !is_array($e) || !isset($e['art']) || !is_string($e['art']) || !in_array($e['art'], self::ARTEN, true)) {
                continue;
            }
            $n = array('art' => $e['art'], 'name' => self::sprachen(isset($e['name']) ? $e['name'] : null), 'ausgaenge' => array());
            if (isset($e['gemessen_am']) && is_string($e['gemessen_am'])) {
                $n['gemessen_am'] = $e['gemessen_am'];
            }
            if (isset($e['ausgaenge']) && is_array($e['ausgaenge'])) {
                foreach ($e['ausgaenge'] as $o) {
                    if (!is_array($o) || !isset($o['live']) || !is_string($o['live']) || $o['live'] === '') {
                        continue;
                    }
                    $aus = array('live' => $o['live']);
                    if (isset($o['config']) && is_string($o['config']) && $o['config'] !== '' && $o['config'] !== $o['live']) {
                        $aus['config'] = $o['config'];
                    }
                    $aus['text'] = self::sprachen(isset($o['text']) ? $o['text'] : null);
                    $n['ausgaenge'][] = $aus;
                }
            }
            $norm[strtoupper($typ)] = $n;
        }
        return count($norm) > 0 ? $norm : null;
    }

    /** @return array<string, string> nur nichtleere Zeichenketten fuer de und en */
    private static function sprachen($m): array
    {
        $r = array();
        if (is_array($m)) {
            foreach (array('de', 'en') as $s) {
                if (isset($m[$s]) && is_string($m[$s]) && $m[$s] !== '') {
                    $r[$s] = $m[$s];
                }
            }
        }
        return $r;
    }

    /**
     * Wirksame Art samt liefernder Quelle: array('art' =>, 'q' =>) oder null.
     */
    private static function wirksam(string $typ): ?array
    {
        $k = strtoupper($typ);
        if (array_key_exists($k, self::$artCache)) {
            return self::$artCache[$k];
        }
        $e = self::quelle('elements');
        $c = self::quelle('custom');
        $i = self::quelle('import');
        $r = null;
        if ($e !== null && isset($e[$k]) && $e[$k]['art'] !== 'unbekannt') {
            $r = array('art' => $e[$k]['art'], 'q' => 'elements');
        } elseif ($c !== null && isset($c[$k])) {
            $r = array('art' => $c[$k]['art'], 'q' => 'custom');
        } elseif ($i !== null && isset($i[$k])) {
            // Ein Import ist nie eine Analyse: "baustein" gilt dort nicht.
            $r = array('art' => $i[$k]['art'] === 'ignorieren' ? 'ignorieren' : 'unbekannt', 'q' => 'import');
        } elseif ($e !== null && isset($e[$k])) {
            $r = array('art' => 'unbekannt', 'q' => 'elements');
        }
        return self::$artCache[$k] = $r;
    }

    /** 'baustein', 'unbekannt', 'ignorieren' oder null (keiner Datei bekannt). */
    public static function art(string $typ): ?string
    {
        $w = self::wirksam($typ);
        return $w === null ? null : $w['art'];
    }

    public static function analysiert(string $typ): bool
    {
        $a = self::art($typ);
        return $a === 'baustein' || $a === 'ignorieren';
    }

    /**
     * Anzeigename des Typs: die angefragte Sprache aus elements, custom, import
     * (in dieser Reihenfolge), sonst dasselbe fuer en; null, wenn keiner da ist.
     *
     * DER TEXT IST NICHT ESCAPT. Er kann aus dem woechentlichen Import
     * stammen, also von einer fremden Quelle, und HTML-Zeichen sind dort
     * ausdruecklich erlaubt (ElementkatalogUpdate::nameOk prueft nur auf
     * Steuer- und Formatzeichen sowie Laenge). Jede Ausgabestelle escapt
     * oder JSON-kodiert deshalb selbst: Ui\ChartsApi gibt die Texte als
     * JSON aus und das Browser-Skript setzt sie mit textContent; was in
     * eine HTML-Vorlage wandert, geht durch Ui\Layout::esc().
     */
    public static function name(string $typ, string $sprache): ?string
    {
        $k = strtoupper($typ);
        $s = $sprache === 'de' ? 'de' : 'en';
        foreach (array($s, 'en') as $sp) {
            foreach (array('elements', 'custom', 'import') as $q) {
                $t = self::quelle($q);
                if ($t !== null && isset($t[$k]['name'][$sp])) {
                    return self::saeubern($t[$k]['name'][$sp]);
                }
            }
        }
        return null;
    }

    /**
     * Entfernt Steuerzeichen aus importiertem Text. Nutzerfund 2026-09-22
     * (Baustein WALLBOX, Ausgang Tp): die Beschreibung trug kein echtes
     * Steuerzeichen, sondern die LITERALE Zeichenfolge "\n" (Rueckstrich
     * plus n) - Stats4Lox nutzt sie als eigenen Formatierungshinweis in
     * "Ziel Ladeleistung des aktuellen Modus.\nAusgang ist 0, wenn ..." und
     * zeigt sie in der eigenen Oberflaeche als Zeilenumbruch an; bei uns
     * landete sie roh im Tooltip. Beide Faelle werden ersetzt statt entfernt
     * (aus "Satz.\nSatz" wird "Satz. Satz", nicht "Satz.Satz"), danach
     * werden doppelte Leerzeichen wieder zu einem. Der woechentliche Import
     * prueft echte Steuerzeichen schon bei NEUEN Typen (Abschnitt 4,
     * Ablehnung der ganzen Quelle) - hier greift es zusaetzlich fuer
     * bereits vorhandene Daten (die ausgelieferte elements.json, Messungen
     * in elements_custom.json), ohne dass die Quelle neu gebaut werden muss.
     */
    private static function saeubern(string $s): string
    {
        $s = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
        $s = str_replace(array('\n', '\r', '\t'), ' ', $s);
        $s = (string)preg_replace('/ {2,}/', ' ', $s);
        return trim($s);
    }

    /**
     * Vorbereitete Ausgaenge eines Typs (nur bei art = baustein):
     * live, config, text, sowie die Regexe fuer Vorlagen.
     *
     * @return array<int, array>
     */
    private static function vorbereitet(string $typ): array
    {
        $k = strtoupper($typ);
        if (isset(self::$ausgangsCache[$k])) {
            return self::$ausgangsCache[$k];
        }
        $aus = array();
        $w = self::wirksam($k);
        if ($w !== null && $w['art'] === 'baustein') {
            $t = self::quelle($w['q']);
            foreach ($t[$k]['ausgaenge'] as $o) {
                $o['live_re'] = strpos($o['live'], '%d') !== false ? self::vorlage($o['live']) : null;
                $o['config_re'] = isset($o['config']) && strpos($o['config'], '%d') !== false ? self::vorlage($o['config']) : null;
                $aus[] = $o;
            }
        }
        return self::$ausgangsCache[$k] = $aus;
    }

    /** @return array<int, array{live:string,config?:string,text:array}> */
    public static function ausgaenge(string $typ): array
    {
        $r = array();
        foreach (self::vorbereitet($typ) as $o) {
            unset($o['live_re'], $o['config_re']);
            $r[] = $o;
        }
        return $r;
    }

    /** Ersetzt der Reihe nach jedes "%d" durch eine Zahl aus $zahlen. */
    private static function einsetzen(string $vorlage, array $zahlen): string
    {
        $i = 0;
        return preg_replace_callback('/%d/', function () use ($zahlen, &$i) {
            return isset($zahlen[$i]) ? $zahlen[$i++] : '';
        }, $vorlage);
    }

    /** Regex einer Namensvorlage ("AQ%d"): %d = Ziffern (Capture); sonst woertlich. */
    private static function vorlage(string $name): string
    {
        $teile = preg_split('/(%d)/', $name, -1, PREG_SPLIT_DELIM_CAPTURE);
        $re = '';
        foreach ($teile as $t) {
            $re .= $t === '%d' ? '([0-9]+)' : preg_quote($t, '/');
        }
        return '/\A' . $re . '\z/u';
    }

    /**
     * Live-Name zu einem Namen aus der Projektdatei oder aus der Live-Antwort;
     * null, wenn er kein Ausgang des Typs ist (auch bei unbekannt/ignorieren).
     */
    public static function liveName(string $typ, string $k): ?string
    {
        $aus = self::vorbereitet($typ);
        foreach ($aus as $o) {
            if ($o['live_re'] === null && ($o['live'] === $k || (isset($o['config']) && $o['config'] === $k && $o['config_re'] === null))) {
                return $o['live'];
            }
        }
        foreach ($aus as $o) {
            if ($o['live_re'] !== null && preg_match($o['live_re'], $k) === 1) {
                return $k;
            }
            if ($o['config_re'] !== null && preg_match($o['config_re'], $k, $m) === 1) {
                array_shift($m);
                return $o['live_re'] !== null ? self::einsetzen($o['live'], $m) : $o['live'];
            }
        }
        return null;
    }

    /** Klartext eines Ausgangs (Live-Name); Rueckfall auf en, dann de; Vorlagen mit eingesetzter Zahl. */
    public static function text(string $typ, string $live, string $sprache): ?string
    {
        $s = $sprache === 'de' ? 'de' : 'en';
        $reihe = array($s, 'en', 'de');
        $aus = self::vorbereitet($typ);
        foreach ($aus as $o) {
            if ($o['live_re'] === null && $o['live'] === $live) {
                return self::waehleText($o['text'], $reihe, array());
            }
        }
        foreach ($aus as $o) {
            if ($o['live_re'] !== null && preg_match($o['live_re'], $live, $m) === 1) {
                array_shift($m);
                return self::waehleText($o['text'], $reihe, $m);
            }
        }
        return null;
    }

    private static function waehleText(array $text, array $reihe, array $zahlen): ?string
    {
        foreach ($reihe as $sp) {
            if (isset($text[$sp])) {
                $t = count($zahlen) > 0 ? self::einsetzen($text[$sp], $zahlen) : $text[$sp];
                return self::saeubern($t);
            }
        }
        return null;
    }

    /**
     * Normalisierter Inhalt der AUSGELIEFERTEN elements.json, unabhaengig von
     * custom und import; leeres Feld, wenn die Datei fehlt. Der Import
     * braucht sie (welche Typen sind schon entschieden, welche muessen in den
     * Quellen stehen), der Abgleich ebenso.
     *
     * @return array<string, array{art:string,name:array,ausgaenge:array}>
     */
    public static function paket(): array
    {
        $e = self::quelle('elements');
        return $e === null ? array() : $e;
    }

    /**
     * Art laut ausgelieferter elements.json - auch 'unbekannt', und null,
     * wenn das Paket den Typ gar nicht kennt. Bewusst etwas anderes als
     * art(): Der Abgleich (Spec 4) fragt, ob ueber einen Typ INZWISCHEN IM
     * PAKET entschieden ist; art() lieferte dafuer die Antwort aus
     * elements_custom.json selbst zurueck.
     */
    public static function paketArt(string $typ): ?string
    {
        $e = self::quelle('elements');
        $k = strtoupper($typ);
        return $e !== null && isset($e[$k]) ? $e[$k]['art'] : null;
    }

    /**
     * 16-stelliger Hash der wirksamen Fassung aller drei Dateien (Marker fuer
     * veraltete Kataloge). Je Prozess einmal gerechnet; zuruecksetzen() leert
     * den Merker.
     */
    public static function stand(): string
    {
        if (self::$standCache === null) {
            $j = json_encode(array(self::quelle('elements'), self::quelle('import'), self::quelle('custom')));
            self::$standCache = substr(hash('sha256', $j === false ? '' : $j), 0, 16);
        }
        return self::$standCache;
    }
}
