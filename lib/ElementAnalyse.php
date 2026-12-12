<?php
// Analyse unbekannter Bausteintypen auf der Kundenanlage
// (Spec 2026-09-21-elementdatei, Abschnitt 5).
//
// Der Ablauf in einem Satz: Was die Projektdatei an Typen enthaelt, die
// weder analysiert noch ignoriert sind, kommt in die Warteschlange
// fm_element_pruefung; der Poll gibt hoechstens AGENT_MAX Eintraege je
// Minute an den Agent, der genau einmal /jdev/sps/io/<uuid>/all abruft; die
// Antwort (Feld 'ep' im Spool) wird hier ausgewertet und landet in
// elements_custom.json.
//
// ZWEI DINGE WERDEN NIE ABGERUFEN, und beide Sperren sitzen schon beim
// Einreihen, nicht erst beim Ausliefern:
//   - Typen, die der Elementkatalog als 'ignorieren' fuehrt (Blacklist).
//   - Typen, deren Name "TEXT" enthaelt: bei den Texteingaengen SCHREIBT
//     /all (Stats4Lox Issue 143). Sie gehen ohne einen einzigen Abruf als
//     'ignorieren' mit Vermerk 'vorsicht' nach elements_custom.json.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Datei.php';
require_once __DIR__ . '/Elementkatalog.php';
require_once __DIR__ . '/Chart.php';
require_once __DIR__ . '/ChartKatalog.php';

final class ElementAnalyse
{
    /** Hoechstens so viele Pruefauftraege je Poll (Spec 5.1: 50 je Minute). */
    const AGENT_MAX = 50;

    /** Nach so vielen Auslieferungen ohne brauchbares Ergebnis ist Schluss. */
    const VERSUCHE_MAX = 3;

    /**
     * Mindestabstand zwischen zwei Auslieferungen DESSELBEN Eintrags. Ohne
     * ihn wuerde ein Standort, der (etwa nach einem Netzausfall) mehrere
     * Polls in derselben Minute nachholt, seine drei Versuche in Sekunden
     * verbrauchen - der Miniserver haette gar keine Gelegenheit gehabt,
     * wieder erreichbar zu werden.
     */
    const AUSLIEFERPAUSE = 60;

    /** Hoechstzahl der Antworten in EINEM Aufruf von ergebnis(). */
    const EP_MAX = 50;

    /**
     * Obergrenze der 'ep'-Antworten ueber ALLE Datensaetze eines Polls -
     * dieselbe Ueberlegung wie bei Chart::ANFORDERUNG_INGEST_MAX: EP_MAX
     * begrenzt nur einen Datensatz, ein Rumpf traegt aber viele. Jede
     * Antwort kostet eine Abfrage, und was darueber hinaus kaeme, waere
     * ohnehin nicht angefordert worden.
     */
    const EP_REQUEST_MAX = 200;

    /** Hoechstzahl der Ausgaenge einer Antwort; mehr ist keine Bausteinantwort. */
    const AUSGAENGE_MAX = 64;

    /**
     * Deckel der Warteschlange je Standort - gezaehlt werden nur OFFENE
     * Zeilen (versuche < VERSUCHE_MAX). Eine Projektdatei mit hunderten
     * unbekannter Typen ist kein Grund, den Miniserver tagelang abzufragen;
     * abgearbeitet wird von vorne, der Rest kommt beim naechsten Scan.
     */
    const WARTESCHLANGE_MAX = 500;

    /**
     * Nach so vielen Sekunden ohne Antwort verfaellt eine Zeile, deren
     * Versuche aufgebraucht sind.
     *
     * DER FALL, DER DAS BRAUCHT: Server aktualisiert, Client noch nicht. Ein
     * Agent, der 'element_pruefung' gar nicht kennt, antwortet nie - die
     * Zeile stuende sonst fuer immer, belegte einen Platz in der
     * Warteschlange und liesse den Banner (Spec Abschnitt 6) nie erscheinen.
     * Behandelt wird sie wie ein dreifacher Fehlschlag (art unbekannt,
     * Vermerk fehlgeschlagen) - dieselbe Funktion wie im ok=0-Pfad. Eine
     * Endlosschleife entsteht dadurch nicht: Genau dieser Vermerk haelt den
     * Typ in einreihen() draussen, bis der naechste Import ihn raeumt.
     */
    const VERFALL = 3600;

    /**
     * Hoechstzahl der Typen in elements_custom.json. Die Datei wird bei
     * JEDEM Poll gelesen (Elementkatalog::stand) - sie darf nicht beliebig
     * wachsen, auch nicht durch eine Projektdatei voller Fantasietypen.
     * 2000 ist das Vierfache des ausgelieferten Bestands.
     */
    const CUSTOM_MAX = 2000;

    /** Hoechstens so viele Scan-VERSUCHE je Poll (siehe anstossen()). */
    const SCAN_VERSUCHE_JE_POLL = 2;

    /**
     * Zulaessige Typkennung. Absichtlich enger als das, was in einer
     * Projektdatei stehen kann: Der Typ wandert in eine JSON-Datei, in eine
     * Tabellenspalte und in eine E-Mail. Was nicht passt, wird nicht
     * analysiert (und bleibt damit schlicht unbekannt).
     */
    const TYP_MUSTER = '/\A[A-Za-z0-9_ ]{1,80}\z/';

    /** Mindestabstand zwischen zwei Scan-Versuchen nach einem Fehlschlag. */
    const SCAN_PAUSE = 300;

    /** Name der Analysedatei im Datenordner (neben elements_import.json). */
    const DATEI = 'elements_custom.json';

    /** Vermerke in elements_custom.json (Schluessel 'hinweis'). */
    const HINWEIS_VORSICHT      = 'vorsicht';
    const HINWEIS_OHNE_AUSGANG  = 'ohne_ausgang';
    const HINWEIS_FEHLGESCHLAGEN = 'fehlgeschlagen';

    /**
     * Nach so vielen Sekunden verfaellt der Vermerk 'fehlgeschlagen'.
     *
     * Er ist der Riegel, der einen dreimal nicht erreichbaren Typ aus der
     * Warteschlange heraushaelt. Bis hierher raeumte ihn NUR der geglueckte
     * woechentliche Import (abgleichen()) - faellt der aus (kein Netz,
     * Quelle weg, `elementkatalog_update => false`), waere der Riegel
     * dauerhaft und der Typ kaeme nie wieder dran. Der Import bleibt der
     * zweite, schnellere Weg; diese Frist ist die Rueckfallebene und
     * absichtlich genauso lang wie sein Intervall.
     */
    const HINWEIS_TAGE = 604800;

    /**
     * Mindestabstand, in dem die Wartung die DATEI durchsieht. Das Raeumen
     * verfallener Warteschlangenzeilen ist eine indizierte Abfrage und
     * laeuft bei jedem Aufruf; elements_custom.json zu lesen und zu
     * schreiben ist teurer und hat es nicht eilig.
     */
    const WARTUNG_INTERVALL = 3600;

    /** Schluessel des Wartungsriegels in fm_meta. */
    const META_WARTUNG = 'element_wartung_last';

    /**
     * Groessengrenze der Analysedatei in Byte - beim Lesen UND beim
     * Schreiben. Sie wird bei jedem Poll gelesen (Elementkatalog::stand());
     * eine Datei, die aus dem Ruder laeuft, waere ein Poll, der aus dem
     * Ruder laeuft. Dieselbe Zahl gilt fuer elements_import.json.
     */
    const DATEI_MAX_BYTES = Elementkatalog::MAX_BYTES;

    /**
     * Je PDO-Objekt: gibt es fm_element_pruefung schon?
     *
     * Gespeichert wird das OBJEKT NEBEN der Antwort, nicht nur die Antwort.
     * spl_object_id() wird nach der Freigabe eines Objekts wiederverwendet -
     * eine zweite Verbindung kann also dieselbe Kennung bekommen wie eine
     * laengst geschlossene und bekaeme deren Antwort. Die festgehaltene
     * Referenz schliesst das aus (das Objekt wird nicht frei), der
     * Identitaetsvergleich ist der Gurt dazu.
     *
     * @var array<int,array{0:PDO,1:bool}>
     */
    private static $tabelle = array();
    /** @var bool die fehlende Tabelle wird hoechstens EINMAL je Prozess gemeldet */
    private static $fehltGemeldet = false;

    /**
     * Gibt es die Warteschlangentabelle schon?
     *
     * Auf einer Bestandsinstallation laeuft Db::migrate() erst beim Oeffnen
     * der Einstellungen - bis dahin fehlt fm_element_pruefung. Ohne diese
     * Probe liefe der Poll jedes Mal ZUERST die ganze Projektdatei durch
     * (unbekannteScan, bei 64 MB rund vier Sekunden) und schlueg erst
     * danach am fehlenden INSERT fehl; die Ausnahme faenge der fail-open-
     * Zweig, und im Fehlerlog stuende jede Minute dieselbe Zeile.
     *
     * Das Ergebnis haengt am PDO-Objekt (ein Request = eine Verbindung =
     * eine Abfrage) und die Meldung am Prozess.
     */
    private static function tabelleDa(PDO $pdo): bool
    {
        $id = spl_object_id($pdo);
        if (isset(self::$tabelle[$id]) && self::$tabelle[$id][0] === $pdo) {
            return self::$tabelle[$id][1];
        }
        $da = true;
        try {
            $pdo->query('SELECT 1 FROM fm_element_pruefung LIMIT 1')->fetchColumn();
        } catch (\Throwable $e) {
            // NUR die fehlende Tabelle wird hier abgefangen. Alles andere -
            // Verbindung weg, Rechte entzogen, Datenbank voll - ist ein
            // echter Fehler und gehoert dem Aufrufer, der ihn schon
            // behandelt (der Poll fail-open, der Banner fail-open). Ein
            // pauschales catch haette jede Datenbankstoerung in ein
            // stillschweigendes "gibt es halt nicht" verwandelt.
            if (!self::fehltTabelle($e)) {
                throw $e;
            }
            $da = false;
            if (!self::$fehltGemeldet) {
                self::$fehltGemeldet = true;
                error_log('FM ElementAnalyse: fm_element_pruefung fehlt - Migration noch nicht gelaufen');
            }
        }
        self::$tabelle[$id] = array($pdo, $da);
        return $da;
    }

    /** SQLSTATE 42S02 = "Base table or view not found" - beide Wege, auf denen PDO ihn meldet. */
    private static function fehltTabelle(\Throwable $e): bool
    {
        if (!($e instanceof \PDOException)) {
            return false;
        }
        if ((string)$e->getCode() === '42S02') {
            return true;
        }
        return is_array($e->errorInfo) && isset($e->errorInfo[0]) && (string)$e->errorInfo[0] === '42S02';
    }

    private static function verzeichnis(array $cfg): ?string
    {
        if (!isset($cfg['data_dir']) || !is_string($cfg['data_dir']) || $cfg['data_dir'] === '') {
            return null;
        }
        return rtrim($cfg['data_dir'], '/') . '/elemente';
    }

    /**
     * Roher Inhalt von elements_custom.json (ohne die Normalisierung des
     * Elementkatalogs - hier werden auch 'hinweis' und 'gemeldet'
     * gebraucht). Leeres Feld bei jedem Mangel, nie ein Wurf.
     */
    public static function custom(array $cfg): array
    {
        $d = self::verzeichnis($cfg);
        if ($d === null) {
            return array();
        }
        $j = self::lesen($d . '/' . self::DATEI);
        if ($j === null) {
            return array();
        }
        $a = json_decode($j, true);
        return is_array($a) ? $a : array();
    }

    /**
     * Liest die Analysedatei mit Groessengrenze. Eine Datei ueber
     * DATEI_MAX_BYTES gilt als UNGUELTIG (null), nicht als abgeschnittener
     * Inhalt: Ein halb gelesener Katalog waere schlimmer als gar keiner -
     * und auf ihn aufzuschreiben hiesse, den Rest zu loeschen.
     *
     * @return string|null
     */
    private static function lesen(string $pfad): ?string
    {
        $j = @file_get_contents($pfad, false, null, 0, self::DATEI_MAX_BYTES + 1);
        if ($j === false || $j === '') {
            return null;
        }
        if (strlen($j) > self::DATEI_MAX_BYTES) {
            error_log('FM ElementAnalyse: ' . self::DATEI . ' ueber ' . self::DATEI_MAX_BYTES . ' Byte - ignoriert');
            return null;
        }
        return $j;
    }

    /**
     * Aendert elements_custom.json unter einer Dateisperre und schreibt
     * atomar (Temp-Datei im selben Verzeichnis, dann rename - ein halb
     * geschriebener Katalog waere fuer den Elementkatalog eine kaputte Datei
     * und damit ein stiller Totalausfall aller custom-Analysen).
     *
     * Gelesen wird INNERHALB der Sperre: Zwei gleichzeitige Polls desselben
     * Servers duerfen einander nicht ueberschreiben.
     *
     * @param callable $aendern bekommt den aktuellen Inhalt, liefert den
     *   neuen - oder null, wenn nichts zu tun ist.
     * @return bool false nur, wenn wirklich nicht geschrieben werden konnte
     */
    private static function schreiben(array $cfg, callable $aendern): bool
    {
        $d = self::verzeichnis($cfg);
        if ($d === null) {
            return false;
        }
        if (!is_dir($d) && !@mkdir($d, 0750, true) && !is_dir($d)) {
            return false;
        }
        $sperre = @fopen($d . '/.' . self::DATEI . '.lock', 'c');
        if ($sperre === false) {
            return false;
        }
        try {
            if (!flock($sperre, LOCK_EX)) {
                return false;
            }
            // Ist die vorhandene Datei zu gross, wird NICHT geschrieben:
            // Wir saehen nur einen Ausschnitt von ihr, und ein Schreiben
            // darauf wuerde den Rest verwerfen.
            if (is_file($d . '/' . self::DATEI) && filesize($d . '/' . self::DATEI) > self::DATEI_MAX_BYTES) {
                error_log('FM ElementAnalyse: ' . self::DATEI . ' ist zu gross - nicht geschrieben');
                return false;
            }
            $j   = self::lesen($d . '/' . self::DATEI);
            $alt = ($j === null) ? array() : json_decode($j, true);
            if (!is_array($alt)) {
                $alt = array();
            }
            $neu = $aendern($alt);
            if ($neu === null) {
                return true;
            }
            if (!is_array($neu)) {
                return false;
            }
            if (count($neu) > self::CUSTOM_MAX) {
                // Vorhandene Eintraege bleiben IMMER - sie tragen Analysen,
                // die es sonst nirgends mehr gibt. Abgelehnt werden nur neue
                // Typen, und das laut, sonst faellt ein Katalog am Anschlag
                // niemandem auf.
                $behalten = array();
                foreach ($neu as $k => $v) {
                    if (array_key_exists($k, $alt)) {
                        $behalten[$k] = $v;
                    }
                }
                $platz = self::CUSTOM_MAX - count($behalten);
                $abgelehnt = 0;
                foreach ($neu as $k => $v) {
                    if (array_key_exists($k, $alt)) {
                        continue;
                    }
                    if ($platz > 0) {
                        $behalten[$k] = $v;
                        $platz--;
                    } else {
                        $abgelehnt++;
                    }
                }
                if ($abgelehnt > 0) {
                    error_log('FM ElementAnalyse: elements_custom.json am Limit von ' . self::CUSTOM_MAX
                        . ' Typen - ' . $abgelehnt . ' neue abgelehnt');
                }
                $neu = $behalten;
            }
            ksort($neu);
            $text = json_encode($neu, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($text === false) {
                return false;
            }
            // Die Zahl der Typen allein ist keine Groessengrenze: Ein
            // Eintrag traegt Namen in zwei Sprachen, bis zu 64 Ausgaenge mit
            // Beschreibungen - und Schluessel, die der Lader gar nicht
            // kennt. Gemessen wird deshalb am fertigen Text, und zwar VOR
            // dem Schreiben: Eine Datei, die der Lader danach verwirft,
            // waere ein stiller Totalausfall aller Analysen.
            if (strlen($text) > self::DATEI_MAX_BYTES) {
                error_log('FM ElementAnalyse: ' . self::DATEI . ' wuerde ' . strlen($text)
                    . ' Byte - ueber der Grenze von ' . self::DATEI_MAX_BYTES . ', nicht geschrieben');
                return false;
            }
            if (!Datei::atomar($d . '/' . self::DATEI, $text, 0640)) {
                return false;
            }
            // Der Elementkatalog haelt Quellen und Stand je Prozess im
            // Speicher - ohne das hier saehe derselbe Poll die eigene
            // Analyse nicht, und der Katalogbau merkte die Aenderung nicht.
            Elementkatalog::zuruecksetzen();
            return true;
        } finally {
            flock($sperre, LOCK_UN);
            fclose($sperre);
        }
    }

    /**
     * Ein Eintrag im Format von elements.json (Spec Abschnitt 3), erweitert
     * um die beiden Schluessel 'hinweis' und 'gemeldet'. Der Lader
     * (FM\Elementkatalog) liest nur die bekannten Felder und uebergeht die
     * beiden - sie gehoeren dem Banner (Spec Abschnitt 6) und dieser Klasse.
     *
     * @param string[] $live Live-Namen der Ausgaenge mit Zahlenwert
     */
    private static function eintrag(string $art, array $live, string $typ, int $now, string $hinweis = '', bool $gemeldet = false): array
    {
        $e = array('art' => $art);
        $namen = array();
        foreach (array('de', 'en') as $s) {
            $nm = Elementkatalog::name($typ, $s);
            if ($nm !== null && $nm !== '') {
                $namen[$s] = $nm;
            }
        }
        if (count($namen) > 0) {
            $e['name'] = $namen;
        }
        $aus = array();
        foreach ($live as $l) {
            $o = array('live' => $l);
            // Beschreibungstexte kommen aus den Stats4Lox-Dateien, falls
            // dort dokumentiert (Spec 5.4). Fuer einen bis eben unbekannten
            // Typ ist das praktisch nie der Fall - Elementkatalog::text()
            // liefert nur fuer 'baustein' etwas. Der Aufruf bleibt trotzdem
            // stehen: Sobald ein Import die Ausgaenge eines Typs kennt,
            // wandert die Beschreibung ohne weitere Aenderung mit.
            $txt = array();
            foreach (array('de', 'en') as $s) {
                $t = Elementkatalog::text($typ, $l, $s);
                if ($t !== null && $t !== '') {
                    $txt[$s] = $t;
                }
            }
            if (count($txt) > 0) {
                $o['text'] = $txt;
            }
            $aus[] = $o;
        }
        if (count($aus) > 0) {
            $e['ausgaenge'] = $aus;
        }
        // gemessen_am nur, wenn wirklich gemessen wurde. Ein Typ, den der
        // Miniserver nie beantwortet hat (fehlgeschlagen), und einer, der
        // nie abgerufen werden durfte (vorsicht), tragen KEIN Messdatum -
        // ein Datum daneben behauptete eine Messung, die es nicht gab, und
        // wandert ueber den Bericht sogar nach draussen.
        if ($hinweis !== self::HINWEIS_FEHLGESCHLAGEN && $hinweis !== self::HINWEIS_VORSICHT) {
            $e['gemessen_am'] = gmdate('Y-m-d', $now);
        }
        if ($hinweis !== '') {
            $e['hinweis'] = $hinweis;
            // Zeitpunkt des Vermerks - daran haengt sein Verfall (siehe
            // HINWEIS_TAGE). Ohne ihn waere 'fehlgeschlagen' ein Riegel
            // ohne Ablauf, sobald der woechentliche Import ausfaellt.
            $e['hinweis_am'] = $now;
        }
        $e['gemeldet'] = $gemeldet ? gmdate('Y-m-d', $now) : false;
        return $e;
    }

    /**
     * Ist dieser Eintrag ein Ergebnis, das man dem Autor melden kann?
     *
     * NEIN fuer den Vermerk 'fehlgeschlagen' und fuer ein blankes
     * 'unbekannt' ohne Ausgaenge: Beides sagt "wir wissen es nicht". Ein
     * Banner "N neue Bausteintypen ermittelt" fuer einen Typ, der nie
     * geantwortet hat, waere eine Falschaussage - und der Bericht dazu
     * bestuende aus einem Namen und zwei leeren Feldern. Genau dieser Fall
     * tritt bei einem Agenten ohne ep-Unterstuetzung fuer JEDEN unbekannten
     * Typ der Anlage ein.
     *
     * JA fuer 'ignorieren': Dass ein Typ keine Messwerte liefert, ist ein
     * Ergebnis - und fuer den ausgelieferten Bestand genauso nuetzlich wie
     * eine Ausgangsliste.
     */
    public static function meldenswert(array $e): bool
    {
        if (!isset($e['art']) || !is_string($e['art'])) {
            return false;
        }
        if (isset($e['hinweis']) && $e['hinweis'] === self::HINWEIS_FEHLGESCHLAGEN) {
            return false;
        }
        if ($e['art'] === 'unbekannt'
            && (!isset($e['ausgaenge']) || !is_array($e['ausgaenge']) || count($e['ausgaenge']) === 0)) {
            return false;
        }
        return true;
    }

    /**
     * Fingerabdruck des INHALTS eines Eintrags: Art und Live-Namen der
     * Ausgaenge, sortiert. Zwei Stellen brauchen ihn, und beide wuerden
     * ohne ihn falsch liegen:
     *
     * - einfuegenOhneUeberschreiben() traegt 'gemeldet' nur weiter, wenn er
     *   gleich bleibt. Sonst erbte eine echte Messung den Stempel des
     *   fehlgeschlagenen Eintrags, den sie ersetzt - und waere damit fuer
     *   immer als gemeldet abgetan, ohne je gemeldet worden zu sein.
     * - Ui\ElementBanner::hash() macht daraus den Merker hinter "Nein".
     *   Ueber die blossen Typnamen gebildet, kaeme der Banner nach einer
     *   spaeteren echten Messung desselben Typs nie zurueck.
     */
    public static function inhaltsMerkmal(array $e): string
    {
        $art = (isset($e['art']) && is_string($e['art'])) ? $e['art'] : '';
        $live = array();
        if (isset($e['ausgaenge']) && is_array($e['ausgaenge'])) {
            foreach ($e['ausgaenge'] as $a) {
                if (is_array($a) && isset($a['live']) && is_string($a['live']) && $a['live'] !== '') {
                    $live[] = $a['live'];
                }
            }
        }
        sort($live);
        return $art . '|' . implode(',', $live);
    }

    /**
     * Die endgueltige Entscheidung ueber einen Typ, der seine drei Versuche
     * verbraucht hat - EINE Funktion fuer beide Wege dorthin (Antwort ohne
     * Zahlenausgang, und gar keine Antwort). Zwei Fassungen davon waeren
     * zwei Fassungen derselben Regel.
     *
     * @param bool $ok true = der Miniserver hat geantwortet, nur ohne
     *   Zahlenausgang (kein Messwertlieferant); false = keine Antwort, der
     *   Typ bleibt unbekannt und wird beim naechsten Import erneut versucht.
     */
    private static function abschluss(bool $ok, string $typ, int $now): array
    {
        return $ok
            ? self::eintrag('ignorieren', array(), $typ, $now, self::HINWEIS_OHNE_AUSGANG)
            : self::eintrag('unbekannt', array(), $typ, $now, self::HINWEIS_FEHLGESCHLAGEN);
    }

    /**
     * Traegt Eintraege ein, ohne eine bereits getroffene Entscheidung zu
     * ueberschreiben.
     *
     * Eine vorhandene Analyse (`baustein`/`ignorieren`) bleibt stehen: Sie
     * kann aus einer besser ausgestatteten Anlage stammen oder von Hand
     * gepflegt sein, und ein spaeterer, aermerer Abruf duerfte sie nicht
     * verkuerzen.
     *
     * `gemeldet` wandert nur dann mit, wenn der INHALT derselbe bleibt
     * (Art und Ausgaenge, siehe inhaltsMerkmal()). Sonst waere der Stempel
     * eines Eintrags, der nichts sagt, die Zusicherung fuer einen, der
     * etwas sagt: Ein Typ, der dreimal nicht erreichbar war (unbekannt,
     * 'fehlgeschlagen', irgendwann als gemeldet abgehakt), wuerde nach
     * seiner spaeteren ECHTEN Messung nie wieder angeboten. Bleibt der
     * Inhalt gleich, ist ein erneutes Anbieten dagegen nur Laerm.
     */
    private static function einfuegenOhneUeberschreiben(array $alt, array $neu): array
    {
        foreach ($neu as $k => $e) {
            if (isset($alt[$k]) && is_array($alt[$k]) && isset($alt[$k]['art'])
                && in_array($alt[$k]['art'], array('baustein', 'ignorieren'), true)) {
                continue;
            }
            if (isset($alt[$k]) && is_array($alt[$k])
                && isset($alt[$k]['gemeldet']) && $alt[$k]['gemeldet'] !== false && $alt[$k]['gemeldet'] !== ''
                && self::inhaltsMerkmal($alt[$k]) === self::inhaltsMerkmal($e)) {
                $e['gemeldet'] = $alt[$k]['gemeldet'];
            }
            $alt[$k] = $e;
        }
        return $alt;
    }

    /**
     * Raeumt Zeilen weg, deren Versuche aufgebraucht sind und deren letzte
     * Auslieferung laenger als VERFALL Sekunden zurueckliegt - ueber ALLE
     * Standorte, nicht nur den gerade pollenden. Ein Standort, dessen Agent
     * gar nicht mehr pollt, raeumte sich sonst nie selbst auf und liesse den
     * Banner fuer immer ausbleiben; jeder andere Poll erledigt das mit,
     * dieselbe Bauart wie der flottenweite Alarmlauf.
     *
     * Der Typ wird dabei wie ein dreifacher Fehlschlag behandelt. Geloescht
     * wird erst NACH dem erfolgreichen Schreiben, und die DELETE-Bedingung
     * wiederholt beide Merkmale: Ein Poll, der die Zeile zwischenzeitlich
     * erneut ausgeliefert hat, verliert sie dadurch nicht.
     *
     * ZWEITER TEIL, hoechstens einmal je WARTUNG_INTERVALL: Der Vermerk
     * 'fehlgeschlagen' verfaellt nach HINWEIS_TAGE. Das Raeumen der Zeilen
     * oben ist eine indizierte Abfrage und darf bei jedem Poll laufen; die
     * Datei durchzusehen und neu zu schreiben ist teurer und hat es nicht
     * eilig - deshalb der Riegel in fm_meta, gesetzt wie der Alarmlauf in
     * EINER Anweisung.
     *
     * @return int Zahl der verfallenen Zeilen
     */
    public static function wartung(PDO $pdo, array $cfg, int $now, int $max = 50): int
    {
        if (!self::tabelleDa($pdo)) {
            return 0;
        }
        $max = max(1, min(200, $max));
        $grenze = $now - self::VERFALL;
        $st = $pdo->prepare('SELECT site_id, typ FROM fm_element_pruefung WHERE versuche >= ? AND at <= ? '
            . 'ORDER BY at ASC LIMIT ' . $max);
        $st->execute(array(self::VERSUCHE_MAX, $grenze));
        $zeilen = $st->fetchAll();
        if (count($zeilen) === 0) {
            self::vermerkeVerfallen($pdo, $cfg, $now);
            return 0;
        }
        Elementkatalog::konfiguriere($cfg);
        $neu = array();
        foreach ($zeilen as $r) {
            $neu[(string)$r['typ']] = self::abschluss(false, (string)$r['typ'], $now);
        }
        if (!self::schreiben($cfg, function (array $alt) use ($neu) {
            return self::einfuegenOhneUeberschreiben($alt, $neu);
        })) {
            error_log('FM ElementAnalyse: verfallene Zeilen nicht vermerkt (elements_custom.json nicht schreibbar)');
            return 0;
        }
        $del = $pdo->prepare('DELETE FROM fm_element_pruefung WHERE site_id = ? AND typ = ? AND versuche >= ? AND at <= ?');
        $n = 0;
        foreach ($zeilen as $r) {
            $del->execute(array($r['site_id'], $r['typ'], self::VERSUCHE_MAX, $grenze));
            $n += $del->rowCount();
        }
        self::vermerkeVerfallen($pdo, $cfg, $now);
        return $n;
    }

    /**
     * Raeumt abgelaufene 'fehlgeschlagen'-Vermerke aus elements_custom.json
     * (Zeitpunkt in 'hinweis_am'). Der Eintrag bleibt als schlichtes
     * 'unbekannt' stehen - der naechste Scan reiht den Typ dann wieder ein.
     *
     * Ein Eintrag OHNE 'hinweis_am' gilt als abgelaufen: Er stammt aus einer
     * Fassung vor dieser Frist, und ihn ewig stehen zu lassen waere genau
     * der Dauerriegel, gegen den die Frist gebaut ist.
     *
     * Gelaufen wird hoechstens einmal je WARTUNG_INTERVALL, und der Riegel
     * sitzt VOR der Arbeit: Pruefen und Schreiben in einer Anweisung (wie
     * Api\Sync::alarmlaufErlaubt) - zwanzig Standorte pollen unabhaengig
     * voneinander, und keiner von ihnen soll die Datei im Minutentakt
     * durchsehen.
     */
    private static function vermerkeVerfallen(PDO $pdo, array $cfg, int $now): void
    {
        // Erst lesen: bis 1.6.3 schrieb jeder Poll zweimal in fm_meta, obwohl
        // die Arbeit nur stuendlich faellig ist (Serveroptimierung M7). Der
        // Riegel selbst entscheidet danach.
        $zuletzt = Meta::get($pdo, self::META_WARTUNG);
        if ($zuletzt !== null && (int)$zuletzt > $now - self::WARTUNG_INTERVALL) {
            return;
        }
        if (!Meta::riegel($pdo, self::META_WARTUNG, $now, self::WARTUNG_INTERVALL)) {
            return;
        }
        $grenze = $now - self::HINWEIS_TAGE;
        $geraeumt = array();
        $ok = self::schreiben($cfg, function (array $alt) use ($grenze, &$geraeumt) {
            $geraeumt = array();
            foreach ($alt as $k => $e) {
                if (!is_array($e) || !isset($e['hinweis']) || $e['hinweis'] !== self::HINWEIS_FEHLGESCHLAGEN) {
                    continue;
                }
                $am = (isset($e['hinweis_am']) && is_int($e['hinweis_am'])) ? $e['hinweis_am'] : 0;
                if ($am > $grenze) {
                    continue;
                }
                unset($alt[$k]['hinweis'], $alt[$k]['hinweis_am']);
                $geraeumt[strtoupper(trim((string)$k))] = true;
            }
            return count($geraeumt) > 0 ? $alt : null;
        });
        if (!$ok) {
            error_log('FM ElementAnalyse: abgelaufene Vermerke nicht geraeumt (elements_custom.json nicht schreibbar)');
            return;
        }
        // Eine Zeile mit aufgebrauchten Versuchen wuerde das erneute
        // Einreihen blockieren - dieselbe Aufraeumung wie im Abgleich.
        if (count($geraeumt) > 0) {
            self::zeilenLoeschen($pdo, array_keys($geraeumt), self::VERSUCHE_MAX);
        }
    }

    /**
     * Reiht die nicht analysierten Typen eines Miniservers ein (Ergebnis von
     * ChartKatalog::bauen()/unbekannteScan(): [typ => [block_uuid, ...]]).
     *
     * Bereits vorhandene Zeilen bleiben unveraendert - INSERT IGNORE, nicht
     * "erst suchen, dann schreiben": Zwei gleichzeitige Polls duerfen den
     * Versuchszaehler eines laufenden Eintrags nicht zuruecksetzen.
     *
     * @return int Zahl der NEU eingereihten Typen
     */
    public static function einreihen(PDO $pdo, array $cfg, string $site, int $msno, array $unbekannte, int $now): int
    {
        if (!self::tabelleDa($pdo)) {
            return 0;
        }
        Elementkatalog::konfiguriere($cfg);
        // Erst aufraeumen, dann lesen: Die Wartung kann gerade einen Typ auf
        // 'fehlgeschlagen' gesetzt haben, und der soll nicht im selben
        // Aufruf wieder eingereiht werden.
        self::wartung($pdo, $cfg, $now);
        $custom = self::custom($cfg);
        // Nur OFFENE Zeilen zaehlen gegen die Grenze - eine verbrauchte
        // wartet auf die Wartung, nicht auf den Agenten, und duerfte den
        // Platz nicht dauerhaft belegen.
        $st = $pdo->prepare('SELECT COUNT(*) FROM fm_element_pruefung WHERE site_id = ? AND versuche < ?');
        $st->execute(array($site, self::VERSUCHE_MAX));
        $offen = (int)$st->fetchColumn();
        $ein = $pdo->prepare('INSERT IGNORE INTO fm_element_pruefung (site_id,msno,typ,block_uuid,versuche,at,angelegt_at) VALUES (?,?,?,?,0,0,?)');
        $vorsicht = array();
        $n = 0;
        foreach ($unbekannte as $typ => $uuids) {
            $typ = trim((string)$typ);
            if (preg_match(self::TYP_MUSTER, $typ) !== 1) {
                continue;
            }
            $k = strtoupper($typ);
            if (Elementkatalog::analysiert($typ)) {
                continue;
            }
            // Ein Typ, der schon dreimal nicht erreichbar war, steht mit dem
            // Vermerk 'fehlgeschlagen' in custom. Ohne diese Ausnahme waere
            // er sofort wieder in der Schlange: 'fehlgeschlagen' laesst ihn
            // absichtlich als 'unbekannt' stehen. Erneut versucht wird beim
            // naechsten Import (Task 5), der den Vermerk raeumt.
            if (isset($custom[$k]['hinweis']) && $custom[$k]['hinweis'] === self::HINWEIS_FEHLGESCHLAGEN) {
                continue;
            }
            if (strpos($k, 'TEXT') !== false) {
                $vorsicht[$k] = $typ;
                continue;
            }
            if ($offen >= self::WARTESCHLANGE_MAX) {
                continue;
            }
            $b = '';
            foreach ((array)$uuids as $u) {
                if (is_string($u) && preg_match(Chart::UUID_MUSTER, $u) === 1) {
                    $b = $u;
                    break;
                }
            }
            if ($b === '') {
                continue;
            }
            $ein->execute(array($site, $msno, $k, $b, $now));
            if ($ein->rowCount() === 1) {
                $n++;
                $offen++;
            }
        }
        if (count($vorsicht) > 0) {
            self::vorsichtEintragen($pdo, $cfg, $site, $vorsicht, $now);
        }
        return $n;
    }

    /** Typen mit TEXT im Namen: ohne Abruf ignorieren, und aus der Schlange nehmen. */
    private static function vorsichtEintragen(PDO $pdo, array $cfg, string $site, array $typen, int $now): void
    {
        $ok = self::schreiben($cfg, function (array $alt) use ($typen, $now) {
            $neu = 0;
            foreach ($typen as $k => $typ) {
                if (isset($alt[$k])) {
                    continue;
                }
                // 'gemeldet' sofort: Dass ein Texteingang nicht abgefragt
                // wird, ist keine Erkenntnis, die uns jemand schicken muss
                // (Spec 5.2).
                $alt[$k] = self::eintrag('ignorieren', array(), $typ, $now, self::HINWEIS_VORSICHT, true);
                $neu++;
            }
            return $neu > 0 ? $alt : null;
        });
        if (!$ok) {
            // Nicht schreibbar (kein data_dir, keine Rechte): Der Typ bleibt
            // unbekannt. Abgerufen wird er trotzdem nie - die Sperre sitzt in
            // einreihen(), nicht in der Datei.
            error_log('FM ElementAnalyse: elements_custom.json nicht schreibbar (TEXT-Typen)');
        }
        $del = $pdo->prepare('DELETE FROM fm_element_pruefung WHERE site_id = ? AND typ = ?');
        foreach (array_keys($typen) as $k) {
            $del->execute(array($site, $k));
        }
    }

    /**
     * Die Pruefauftraege fuer den naechsten Poll. Ausgeliefert wird nur, was
     * noch Versuche frei hat und seit AUSLIEFERPAUSE Sekunden nicht
     * mitgegeben wurde; der Versuchszaehler steigt dabei.
     *
     * Gezaehlt wird beim AUSLIEFERN, und die Bedingung steht in derselben
     * Anweisung wie das Schreiben (kein SELECT-dann-UPDATE): Ein zweiter,
     * gleichzeitiger Poll darf denselben Eintrag nicht ein zweites Mal
     * zaehlen. Nur Zeilen, deren UPDATE wirklich gegriffen hat, gehen an
     * den Agent - sonst bekaeme er einen Auftrag, den niemand zaehlt.
     *
     * $msnos: nur diese Miniserver (die des abfragenden Gateways, Spec
     * 2026-10-06-mehrere-geraete) - sonst zaehlte ein Gateway Versuche fuer
     * Eintraege, die es nie bekommt. null = alle (ein Gateway am Standort).
     *
     * @return array<int, array{msno:int,b:string,typ:string}>
     */
    public static function fuerAgent(PDO $pdo, array $cfg, string $site, int $now, int $max = self::AGENT_MAX, ?array $msnos = null): array
    {
        $max = max(0, min(self::AGENT_MAX, $max));
        if ($max === 0 || !self::tabelleDa($pdo) || ($msnos !== null && count($msnos) === 0)) {
            return array();
        }
        // Vor dem Ausliefern aufraeumen: Was der Agent nie beantwortet hat,
        // soll den Platz nicht belegen (siehe VERFALL).
        self::wartung($pdo, $cfg, $now);
        $grenze = $now - self::AUSLIEFERPAUSE;
        $nur = '';
        $werte = array($site, self::VERSUCHE_MAX, $grenze);
        if ($msnos !== null) {
            $nur = ' AND msno IN (' . implode(',', array_fill(0, count($msnos), '?')) . ')';
            foreach ($msnos as $m) {
                $werte[] = (int)$m;
            }
        }
        $st = $pdo->prepare('SELECT msno, typ, block_uuid FROM fm_element_pruefung '
            . 'WHERE site_id = ? AND versuche < ? AND at <= ?' . $nur . ' ORDER BY at ASC, typ ASC LIMIT ' . $max);
        $st->execute($werte);
        $kandidaten = $st->fetchAll();
        $up = $pdo->prepare('UPDATE fm_element_pruefung SET versuche = versuche + 1, at = ? '
            . 'WHERE site_id = ? AND msno = ? AND typ = ? AND versuche < ? AND at <= ?');
        $aus = array();
        foreach ($kandidaten as $r) {
            $up->execute(array($now, $site, (int)$r['msno'], (string)$r['typ'], self::VERSUCHE_MAX, $grenze));
            if ($up->rowCount() === 1) {
                $aus[] = array('msno' => (int)$r['msno'], 'b' => (string)$r['block_uuid'], 'typ' => (string)$r['typ']);
            }
        }
        return $aus;
    }

    /**
     * Wertet die Antworten des Agenten aus (Spec 5.3/5.4/5.5).
     *
     * $ep ist eine Liste von {msno, b, typ, ok, ausgaenge:{name=>'zahl'|'text'}}.
     * Angenommen wird NUR, was in der Warteschlange DIESES Standorts steht -
     * die Zeile ist die Berechtigung, nicht der Inhalt der Antwort. Ohne
     * diese Bedingung koennte ein Standort den Elementkatalog des ganzen
     * Servers mit beliebigen Typen fuellen.
     *
     * @return int|null Zahl der ausgewerteten Antworten - oder NULL, wenn
     *   eine Entscheidung feststand, sich aber nicht schreiben liess.
     *   0 und null sind ausdruecklich verschieden: 0 heisst "nichts dabei,
     *   was hierher gehoert" (der Normalfall bei Muell), null heisst "wir
     *   wussten etwas und haben es verloren" - die Warteschlangenzeilen
     *   bleiben dann stehen, damit es erneut versucht wird.
     */
    public static function ergebnis(PDO $pdo, array $cfg, string $site, array $ep, int $now): ?int
    {
        if (count($ep) === 0) {
            // Kein Datenbankzugriff fuer eine leere Liste: Ein Agent ohne
            // offenen Auftrag sendet sie bei JEDEM Datensatz.
            return 0;
        }
        if (!self::tabelleDa($pdo)) {
            return 0;
        }
        Elementkatalog::konfiguriere($cfg);
        $hole = $pdo->prepare('SELECT versuche FROM fm_element_pruefung WHERE site_id = ? AND msno = ? AND typ = ?');
        $neu = array();
        $fertig = array();
        $n = 0;
        foreach (array_slice($ep, 0, self::EP_MAX) as $e) {
            if (!is_array($e) || !isset($e['msno'], $e['b'], $e['typ'], $e['ok'])
                || !is_numeric($e['msno']) || !is_string($e['b']) || !is_string($e['typ'])
                || !(is_bool($e['ok']) || is_int($e['ok']))
                || preg_match(Chart::UUID_MUSTER, $e['b']) !== 1) {
                continue;
            }
            $typ = strtoupper(trim($e['typ']));
            if (preg_match(self::TYP_MUSTER, $typ) !== 1) {
                continue;
            }
            $msno = (int)$e['msno'];
            $hole->execute(array($site, $msno, $typ));
            $v = $hole->fetchColumn();
            if ($v === false) {
                continue;
            }
            $versuche = (int)$v;
            $ok = (bool)$e['ok'];
            $zahl = array();
            if ($ok) {
                if (!isset($e['ausgaenge']) || !is_array($e['ausgaenge']) || count($e['ausgaenge']) > self::AUSGAENGE_MAX) {
                    continue;
                }
                foreach ($e['ausgaenge'] as $name => $art) {
                    $name = (string)$name;
                    if ($art === 'zahl' && preg_match(Chart::OUT_MUSTER, $name) === 1) {
                        $zahl[$name] = true;
                    }
                }
            }
            $n++;
            if ($ok && count($zahl) > 0) {
                $neu[$typ] = self::eintrag('baustein', array_keys($zahl), $typ, $now);
                $fertig[$typ] = true;
            } elseif ($versuche >= self::VERSUCHE_MAX) {
                // Endgueltig - dieselbe Entscheidung wie in der Wartung.
                $neu[$typ] = self::abschluss($ok, $typ, $now);
                $fertig[$typ] = true;
            }
        }
        if (count($neu) > 0) {
            if (!self::schreiben($cfg, function (array $alt) use ($neu) {
                return self::einfuegenOhneUeberschreiben($alt, $neu);
            })) {
                // Nicht geschrieben heisst nicht erledigt: Die Zeilen bleiben
                // stehen, damit der naechste Versuch es erneut probiert.
                error_log('FM ElementAnalyse: elements_custom.json nicht schreibbar');
                return null;
            }
        }
        // Ein endgueltig entschiedener Typ verschwindet fuer den GANZEN
        // Standort aus der Schlange: Die Antwort gilt dem Typ, nicht dem
        // Geraet - ein zweiter Miniserver muesste denselben Baustein nicht
        // noch einmal abfragen.
        $del = $pdo->prepare('DELETE FROM fm_element_pruefung WHERE site_id = ? AND typ = ?');
        foreach (array_keys($fertig) as $typ) {
            $del->execute(array($site, $typ));
        }
        return $n;
    }

    /**
     * Nimmt die 'ep'-Antworten aus den Spool-Datensaetzen eines Polls -
     * dasselbe Muster wie 'cr' in Chart::ingest(): ueber alle Datensaetze
     * hinweg gedeckelt, und NICHT an 'records' gebunden (eine Antwort
     * traegt keinen Messwert, der doppelt gezaehlt werden koennte).
     */
    public static function ausSamples(PDO $pdo, array $cfg, string $site, array $samples, int $now): ?int
    {
        $rest = self::EP_REQUEST_MAX;
        $n = 0;
        $verloren = false;
        foreach ($samples as $s) {
            if ($rest <= 0) {
                break;
            }
            // Ein leeres oder fehlendes 'ep' ist der NORMALFALL (der Agent
            // hat nichts zu melden) - es darf keine einzige Abfrage kosten,
            // auch nicht bei tausend Datensaetzen in einem Rumpf.
            if (!is_array($s) || !isset($s['ep']) || !is_array($s['ep']) || count($s['ep']) === 0) {
                continue;
            }
            $nehmen = min(count($s['ep']), self::EP_MAX, $rest);
            $rest -= $nehmen;
            $r = self::ergebnis($pdo, $cfg, $site, array_slice($s['ep'], 0, $nehmen), $now);
            if ($r === null) {
                $verloren = true;
            } else {
                $n += $r;
            }
        }
        return $verloren ? null : $n;
    }

    /**
     * Wartet irgendwo auf dieser Installation noch ein Typ auf Analyse?
     * Grundlage des Banners (Spec Abschnitt 6): gemeldet wird erst, wenn
     * nichts mehr aussteht.
     *
     * JEDE Zeile zaehlt, auch eine mit aufgebrauchten Versuchen: Sie ist
     * noch nicht entschieden, und ein Banner "alles ermittelt" waere neben
     * einer offenen Frage schlicht falsch. Dass eine solche Zeile nicht
     * ewig stehenbleibt, besorgt die Wartung (VERFALL) - sie faellt dort
     * mit Vermerk 'fehlgeschlagen' heraus, und erst dann ist die Sache
     * abgeschlossen.
     */
    public static function abgeschlossen(PDO $pdo): bool
    {
        // Ohne Tabelle laesst sich die Frage nicht beantworten - und "im
        // Zweifel ja" hiesse, den Banner auf einer Installation zu zeigen,
        // auf der die Analyse noch gar nicht laufen kann.
        if (!self::tabelleDa($pdo)) {
            return false;
        }
        return $pdo->query('SELECT 1 FROM fm_element_pruefung LIMIT 1')->fetchColumn() === false;
    }

    /**
     * Eintraege aus elements_custom.json, die noch nicht gemeldet wurden -
     * und die ein Ergebnis sind (siehe meldenswert()). Ein Typ, der nie
     * geantwortet hat, ist kein Fund, ueber den der Banner jubeln darf.
     */
    public static function ungemeldet(array $cfg): array
    {
        $aus = array();
        foreach (self::custom($cfg) as $typ => $e) {
            if (!is_array($e) || !self::meldenswert($e)) {
                continue;
            }
            if (isset($e['gemeldet']) && $e['gemeldet'] !== false && $e['gemeldet'] !== '') {
                continue;
            }
            $aus[(string)$typ] = $e;
        }
        return $aus;
    }

    /**
     * Vermerkt Eintraege als gemeldet (leere Liste = alle ungemeldeten).
     *
     * @return int|null Zahl der vermerkten Eintraege, oder null, wenn sich
     *   der Vermerk nicht schreiben liess. Der Aufrufer (Banner, Task 6)
     *   darf den Banner dann NICHT als erledigt behandeln - er kaeme sonst
     *   nie wieder, obwohl nichts vermerkt ist.
     */
    public static function alsGemeldet(array $cfg, array $typen = array(), ?int $now = null): ?int
    {
        $now = $now === null ? time() : $now;
        $n = 0;
        $ok = self::schreiben($cfg, function (array $alt) use ($typen, $now, &$n) {
            $filter = array();
            foreach ($typen as $t) {
                if (is_string($t) && $t !== '') {
                    $filter[strtoupper(trim($t))] = true;
                }
            }
            foreach ($alt as $k => $e) {
                if (!is_array($e) || !isset($e['art'])) {
                    continue;
                }
                if (count($filter) > 0 && !isset($filter[strtoupper(trim((string)$k))])) {
                    continue;
                }
                if (isset($e['gemeldet']) && $e['gemeldet'] !== false && $e['gemeldet'] !== '') {
                    continue;
                }
                $alt[$k]['gemeldet'] = gmdate('Y-m-d', $now);
                $n++;
            }
            return $n > 0 ? $alt : null;
        });
        if (!$ok) {
            error_log('FM ElementAnalyse: "gemeldet" nicht vermerkt (elements_custom.json nicht schreibbar)');
            return null;
        }
        return $n;
    }

    /**
     * Abgleich nach einem geglueckten Import (Spec 2026-09-21-elementdatei,
     * Abschnitt 4). Zwei Dinge in einem Schreibvorgang:
     *
     * 1. Jeder Eintrag, ueber dessen Typ INZWISCHEN die ausgelieferte
     *    elements.json entscheidet ('baustein' oder 'ignorieren'), wird
     *    entfernt. Er wird nicht mehr gebraucht - das Paket hat dort
     *    ohnehin Vorrang (Elementkatalog::wirksam) -, und eine Analyse, die
     *    nichts mehr bewirkt, gehoert nicht in eine Datei, die bei jedem
     *    Poll gelesen wird.
     * 2. Der Vermerk 'fehlgeschlagen' wird geraeumt. Er ist der Riegel, der
     *    einen dreimal nicht erreichbaren Typ aus der Warteschlange
     *    heraushaelt (siehe einreihen()) - und ohne dieses Raeumen waere er
     *    ein DAUERHAFTER Riegel: Der Typ kaeme nie wieder dran. Spec 5.5
     *    sagt ausdruecklich "wird beim naechsten Import erneut versucht".
     *    Der Eintrag bleibt als schlichtes 'unbekannt' stehen, der naechste
     *    Scan reiht ihn wieder ein.
     *
     * Geschrieben wird ueber dieselbe gesperrte, atomare Funktion wie jede
     * andere Aenderung an der Datei. Die Warteschlangenzeilen der
     * betroffenen Typen werden erst DANACH geloescht.
     *
     * @return int|null Zahl der geaenderten Eintraege, oder null, wenn sich
     *   die Datei nicht schreiben liess (dann bleibt alles, wie es war).
     */
    public static function abgleichen(PDO $pdo, array $cfg): ?int
    {
        Elementkatalog::konfiguriere($cfg);
        // Als Menge gefuehrt, nicht als Liste: Der Rueckgabewert ist eine
        // Zahl von Typen, und zwei Schreibweisen desselben Typs (oder ein
        // zweiter Durchgang der Schliessfunktion) duerfen sie nicht
        // aufblaehen. Dieselben Schluessel treiben unten das Loeschen.
        $entschieden = array();
        $geraeumt = array();
        $ok = self::schreiben($cfg, function (array $alt) use (&$entschieden, &$geraeumt) {
            $entschieden = array();
            $geraeumt = array();
            $neu = $alt;
            foreach ($alt as $k => $e) {
                $typ = strtoupper(trim((string)$k));
                $p = Elementkatalog::paketArt($typ);
                if ($p === 'baustein' || $p === 'ignorieren') {
                    unset($neu[$k]);
                    $entschieden[$typ] = true;
                    continue;
                }
                if (is_array($e) && isset($e['hinweis']) && $e['hinweis'] === self::HINWEIS_FEHLGESCHLAGEN) {
                    unset($neu[$k]['hinweis']);
                    $geraeumt[$typ] = true;
                }
            }
            return count($entschieden) + count($geraeumt) > 0 ? $neu : null;
        });
        if (!$ok) {
            error_log('FM ElementAnalyse: Abgleich nicht geschrieben (elements_custom.json nicht schreibbar)');
            return null;
        }
        // Reste in der Warteschlange: Fuer einen entschiedenen Typ hat sie
        // keinen Zweck mehr; fuer einen geraeumten koennte noch eine Zeile
        // mit aufgebrauchten Versuchen stehen, die das erneute Einreihen
        // blockiert. In Haeppchen, damit aus 2000 Typen nicht 2000
        // Anweisungen werden.
        self::zeilenLoeschen($pdo, array_keys($entschieden), 0);
        self::zeilenLoeschen($pdo, array_keys($geraeumt), self::VERSUCHE_MAX);
        return count($entschieden) + count($geraeumt);
    }

    /** Warteschlangenzeilen der genannten Typen loeschen (ab $abVersuchen Auslieferungen), ueber alle Standorte. */
    private static function zeilenLoeschen(PDO $pdo, array $typen, int $abVersuchen): void
    {
        foreach (array_chunk(array_values(array_unique($typen)), 100) as $teil) {
            $platz = implode(',', array_fill(0, count($teil), '?'));
            $st = $pdo->prepare('DELETE FROM fm_element_pruefung WHERE versuche >= ? AND typ IN (' . $platz . ')');
            $st->execute(array_merge(array($abVersuchen), $teil));
        }
    }

    /** Schluessel des Scan-Markers in fm_meta; public, damit Store dieselbe Formel benutzt. */
    public static function markerKey(string $site, int $msno): string
    {
        return 'element_scan_' . sha1($site . '|' . $msno);
    }

    /** Marker setzen (Quell-sha256, Elementkatalogstand, Status, Zeit). */
    private static function markerSetzen(PDO $pdo, string $key, string $q, string $e, string $status, int $now): void
    {
        Meta::set($pdo, $key, $q . '|' . $e . '|' . $status . '|' . $now);
    }

    /**
     * Prueft im Poll, ob die Projektdatei eines Miniservers auf unbekannte
     * Typen durchgesehen werden muss, und reiht sie gegebenenfalls ein.
     *
     * WARUM EIN EIGENER SCAN und nicht einfach das Ergebnis von
     * ChartKatalog::bauen(): bauen() liefert 'unbekannte' nur direkt nach
     * einem echten Bau. Schluege das Einreihen dort ein einziges Mal fehl,
     * stuende der Katalog danach auf "aktuell" - und niemand wuerde die
     * Typen je wieder ansehen. Der Scan haengt stattdessen an einem Marker
     * aus Quell-sha256 und Elementkatalogstand: Solange sich keines von
     * beiden aendert, gibt es nichts Neues; aendert sich eines, wird erneut
     * gelesen. Da jede Analyse den Stand aendert, laeuft die Sache von
     * selbst leer.
     *
     * Der Marker ist zugleich der Riegel gegen Gleichzeitigkeit: Gesetzt
     * wird er mit EINER Anweisung, deren WHERE den zuvor gelesenen Wert
     * verlangt (Compare-and-Swap). Wer verliert, scannt nicht - zwei
     * gleichzeitige Durchlaeufe einer 64-MB-Datei waeren genau der Fall,
     * den ein Shared Host nicht vertraegt. Ein Fehlschlag laesst den
     * 'lauf'-Marker stehen und drosselt damit SCAN_PAUSE Sekunden.
     *
     * @return int eingereihte Typen (>= 0, die Datei wurde gelesen),
     *   -1 = nichts zu tun (kein Projekt, Marker aktuell, gedrosselt,
     *   anderer Prozess), -2 = versucht, aber NICHT lesbar (kaputte Datei,
     *   Miniserver nicht zuzuordnen). Die beiden negativen Faelle sind
     *   getrennt, damit ein unzuordenbarer Miniserver im Poll nicht die
     *   anderen desselben Standorts blockiert.
     */
    public static function pruefenAnstossen(PDO $pdo, array $cfg, string $site, int $msno, int $now): int
    {
        // VOR allem anderen: Ohne Warteschlangentabelle hat ein Scan keinen
        // Empfaenger. Ohne diese Probe liefe die ganze Projektdatei durch
        // und erst das Einreihen danach schluege fehl - jede Minute neu.
        if (!self::tabelleDa($pdo)) {
            return -1;
        }
        Elementkatalog::konfiguriere($cfg);
        $p = ChartKatalog::projektDatei($pdo, $cfg, $site, $msno);
        if ($p === null) {
            return -1;
        }
        $q   = (string)$p['sha256'];
        $e   = Elementkatalog::stand();
        $key = self::markerKey($site, $msno);
        // Erst LESEN: Der haeufigste Fall ist "nichts zu tun", und der soll
        // den Poll nicht jede Minute eine fm_meta-Zeile schreiben lassen.
        $alt = Meta::get($pdo, $key);
        $teile = $alt === null ? array() : explode('|', $alt);
        if (count($teile) === 4 && $teile[0] === $q && $teile[1] === $e) {
            if ($teile[2] === 'ok') {
                return -1;
            }
            $t = (int)$teile[3];
            if ($teile[2] === 'lauf' && $now >= $t && $now - $t < self::SCAN_PAUSE) {
                return -1;
            }
        }
        // Nur EIN gleichzeitiger Poll gewinnt (fehlt die Zeile, entscheidet
        // das Anlegen).
        if (!Meta::cas($pdo, $key, $alt, $q . '|' . $e . '|lauf|' . $now)) {
            return -1;
        }
        $unb = ChartKatalog::unbekannteScan($pdo, $cfg, $site, $msno);
        if ($unb === null) {
            // Nicht gelesen (kaputte Datei, Miniserver nicht zuzuordnen):
            // Der 'lauf'-Marker bleibt stehen und drosselt; sobald die
            // Seriennummer nachgetragen ist, laeuft der naechste Versuch.
            return -2;
        }
        $n = self::einreihen($pdo, $cfg, $site, $msno, $unb, $now);
        // Der Marker traegt den Stand NACH dem Einreihen: Ein TEXT-Typ hat
        // elements_custom.json gerade veraendert, und der Poll soll deshalb
        // nicht sofort ein zweites Mal scannen.
        self::markerSetzen($pdo, $key, $q, Elementkatalog::stand(), 'ok', $now);
        return $n;
    }

    /**
     * Derselbe Anstoss fuer einen ganzen Standort: hoechstens EIN geglueckter
     * Scan je Poll, egal wie viele Miniserver der Standort hat. Das Lesen
     * einer grossen Projektdatei kostet Sekunden - zwanzig davon
     * nacheinander waeren das Zeitlimit.
     *
     * Ein Miniserver, dessen Datei sich nicht lesen laesst (-2), beendet den
     * Durchgang NICHT: Sonst stuende ein einziger unzuordenbarer Miniserver
     * dauerhaft vor allen anderen desselben Standorts, und deren Typen
     * kaemen nie in die Warteschlange. Auch ein Fehlversuch kostet aber
     * einen vollen Lesedurchgang, deshalb hoechstens
     * SCAN_VERSUCHE_JE_POLL davon.
     */
    public static function anstossen(PDO $pdo, array $cfg, string $site, int $now, int $maxMs = 20): int
    {
        $maxMs = max(1, min(100, $maxMs));
        // Nur Zeilen, die ProjektAblage::lesepfad() lesen koennte: nicht
        // abgelegt, oder versiegelt ohne offenen Schluessel, ergibt dort
        // immer pfad '' - seit Server 1.6.x der Normalfall, und jede solche
        // Zeile kostete je Poll eine Abfrage und ein is_file (M7).
        $st = $pdo->prepare('SELECT msno FROM fm_ms_projekt WHERE site_id = ? AND (abgelegt IS NULL OR abgelegt <> 0) '
            . "AND NOT (schluessel_offen IS NULL AND schluessel_tresor IS NOT NULL AND schluessel_tresor <> '') "
            . 'ORDER BY msno ASC LIMIT ' . $maxMs);
        $st->execute(array($site));
        $fehlversuche = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $m) {
            $n = self::pruefenAnstossen($pdo, $cfg, $site, (int)$m, $now);
            if ($n >= 0) {
                return $n;
            }
            if ($n === -2 && ++$fehlversuche >= self::SCAN_VERSUCHE_JE_POLL) {
                break;
            }
        }
        return 0;
    }

    /**
     * Nach einem echten Katalogbau: dessen unbekannte Typen einreihen und
     * den Scan-Marker setzen, damit der Poll dieselbe Datei nicht noch
     * einmal liest. Nur nach einem Bau, der die Datei wirklich gelesen hat
     * ('gebaut'/'leer') - bei 'zuordnung' wurde kein Baustein angesehen.
     */
    public static function nachBau(PDO $pdo, array $cfg, string $site, int $msno, array $bau, int $now): int
    {
        if (!isset($bau['status']) || !in_array($bau['status'], array('gebaut', 'leer'), true)) {
            return 0;
        }
        $unb = isset($bau['unbekannte']) && is_array($bau['unbekannte']) ? $bau['unbekannte'] : array();
        $n = self::einreihen($pdo, $cfg, $site, $msno, $unb, $now);
        $p = ChartKatalog::projektDatei($pdo, $cfg, $site, $msno);
        if ($p !== null) {
            self::markerSetzen($pdo, self::markerKey($site, $msno), (string)$p['sha256'], Elementkatalog::stand(), 'ok', $now);
        }
        return $n;
    }
}
