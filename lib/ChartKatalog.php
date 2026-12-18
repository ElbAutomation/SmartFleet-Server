<?php
// Chart-Katalog aus der gespeicherten Projektdatei: Bau (nur bei geaenderter
// Datei oder geaendertem Elementkatalog), Suche mit Filtern, Sortierung und
// Blaettern. Schluessel eines Werts: (Standort, Miniserver, Baustein-UUID,
// Live-Name des Ausgangs) - Baustein-UUIDs koennen sich bei kopierten Projekten
// oder mehreren Standorten doppeln, der Standort steht deshalb immer dabei.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Elementkatalog.php';
require_once __DIR__ . '/ChartProjekt.php';
require_once __DIR__ . '/Chart.php';
require_once __DIR__ . '/BackupStore.php';
require_once __DIR__ . '/ProjektAblage.php';

final class ChartKatalog
{
    /**
     * Lesart der Projektdatei; bei Aenderung erhoehen, damit ein mit der
     * alten Lesart gebauter Katalog neu entsteht (2: UTF-8-Reparatur, vorher
     * brach der Katalog an einem ungueltigen Byte ab; 3: doppelte Attribute,
     * vorher brach er an "Attribute ... redefined" ab).
     */
    const LESER = 3;

    /** Stand, an dem ein gebauter Katalog haengt: Elementkatalog und Lesart. */
    public static function baustand(): string
    {
        return substr(hash('sha256', Elementkatalog::stand() . '|' . self::LESER), 0, 16);
    }

    const BATCH = 200;
    /** Beispielbausteine je nicht analysiertem Typ (fuer die Analyse, Task 3). */
    const UNBEKANNT_BEISPIELE = 2;
    /**
     * Deckel der gemeldeten Typen. Der Speicher waechst mit der Zahl der
     * TYPEN, nicht der Bausteine - aber auch die ist in einer fremden Datei
     * nicht zugesichert. 500 unbekannte Typen sind bereits das Zehnfache
     * dessen, was eine echte Anlage kennt.
     */
    const UNBEKANNT_TYPEN_MAX = 500;
    /** @var array<string, string[]> Typ => Baustein-UUIDs des letzten Baus in diesem Prozess */
    private static $unbekannte = array();
    /**
     * Harte Obergrenze je Miniserver. Gemessen: 55 600 Zeilen als PHP-Arrays
     * sind 45 MB - bei 128 MB memory_limit (kleinster gemeinsamer Nenner,
     * siehe CLAUDE.md) waere das Sammeln im Speicher der sichere Weg ins
     * Aus. Gebaut wird deshalb streamend, und jenseits dieser Grenze bricht
     * der Bau ab, statt die Datenbank vollzuschreiben.
     */
    const MAX_ZEILEN = 60000;
    /** @var int|null Test-Haken: gesenkte Grenze statt MAX_ZEILEN; null = Konstante. */
    private static $maxZeilen = null;

    /** Nur fuer Tests: senkt die Zeilengrenze; null stellt MAX_ZEILEN wieder her. */
    public static function setzeMaxZeilen(?int $n): void
    {
        self::$maxZeilen = $n;
    }
    /**
     * Grenzen der Suchparameter. Beide kommen aus dem Browser und sind damit
     * frei waehlbar.
     *
     * SUCHE_MAX 190: Die durchsuchten Spalten sind selbst hoechstens so lang
     * (Indexgrenze bei utf8mb4, siehe CLAUDE.md). Ein laengerer Suchtext kann
     * also ohnehin nichts treffen, kostet aber sechs LIKE-Vergleiche je Zeile
     * mit einem beliebig langen Muster.
     *
     * OFFSET_MAX: Ein Katalog hat hoechstens MAX_ZEILEN Zeilen; ein Offset
     * jenseits davon liefert nie etwas. MySQL liest bei "LIMIT x OFFSET n"
     * trotzdem n Zeilen und wirft sie weg - ohne Deckel waere
     * offset=999999999 ein Aufruf, der den Server minutenlang beschaeftigt.
     */
    const SUCHE_MAX  = 190;
    const OFFSET_MAX = 1000000;
    /**
     * "ausgang" und "wert" sind seit der Baumansicht (Nutzerwunsch
     * 2026-09-22) keine Sortierschluessel mehr: Sie sind Kindspalten (siehe
     * ChartsAuswahl::SPALTEN) und ein Baustein kann mehrere Ausgaenge mit
     * unterschiedlichem Wert tragen - "nach Wert sortieren" haette keine
     * eindeutige Bedeutung mehr auf der Bausteinzeile.
     *
     * "aktiv" sortiert NICHT mehr nach der Auswahl DIESER Zeile
     * (s.block_uuid war vorher der Ausgang selbst), sondern danach, ob
     * IRGENDEIN Ausgang des Bausteins gewaehlt ist - dieselbe Bedeutung wie
     * der abgeleitete Haken auf der Bausteinzeile. Ohne diese Aenderung
     * wuerden bei aktivierter Sortierung nach "Aktiv" die Ausgaenge
     * DESSELBEN Bausteins auseinandergerissen (aktive zuerst, inaktive
     * zuletzt) - genau das, was suchen()s Sortierung fuer alle anderen
     * Spalten verhindert (siehe dort, ORDER BY-Reihenfolge).
     */
    const SORT = array(
        'msno' => 'k.msno',
        'bezeichnung' => 'k.block_name', 'beschreibung' => 'k.beschr', 'raum' => 'k.raum', 'kategorie' => 'k.kategorie',
        'typ' => 'k.typ',
        'aktiv' => '(EXISTS (SELECT 1 FROM fm_chart_sel s2 WHERE s2.site_id = k.site_id AND s2.msno = k.msno AND s2.block_uuid = k.block_uuid AND s2.geloescht_at IS NULL))',
        'visu' => 'k.visu',
    );

    private static function kuerzen(string $s, int $n): string
    {
        return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n);
    }

    public static function projektDatei(PDO $pdo, array $cfg, string $siteId, int $msno): ?array
    {
        if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
            return null;
        }
        $row = self::projektZeile($pdo, $siteId, $msno);
        if ($row === null) {
            return null;
        }
        // Lesbar ist eine Klartextdatei (Altbestand) oder eine verschluesselte
        // mit offenem Schluessel (Auswertung laeuft) - dann ist 'pfad' eine
        // fmenc-URI, die alle Leser wie eine Datei behandeln. Versiegelte oder
        // nicht abgelegte Dateien liefern null wie eine fehlende; zustand()
        // unterscheidet den Fall ueber projektZeile().
        $l = ProjektAblage::lesepfad(new BackupStore($cfg['storage_dir']), $siteId, $msno, $row);
        if ($l['pfad'] === '') {
            return null;
        }
        return array('pfad' => $l['pfad'], 'sha256' => (string)$row['sha256'], 'quelle_ts' => (string)$row['quelle_ts'],
                     'aktualisiert_at' => (int)$row['aktualisiert_at']);
    }

    private static function projektZeile(PDO $pdo, string $siteId, int $msno): ?array
    {
        $st = $pdo->prepare('SELECT dateiname, sha256, quelle_ts, aktualisiert_at, schluessel_offen, schluessel_tresor, abgelegt '
            . 'FROM fm_ms_projekt WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? $row : null;
    }

    public static function stand(PDO $pdo, string $siteId, int $msno): ?array
    {
        $st = $pdo->prepare('SELECT * FROM fm_chart_katalog_stand WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $r = $st->fetch();
        return $r ? $r : null;
    }

    /**
     * Ein Marker mit misslungener Zuordnung gilt NICHT als aktuell: Weder die
     * Projektdatei noch der Elementkatalog aendern sich, wenn der Partner die
     * fehlende Seriennummer nachtraegt - ohne diese Bedingung bliebe der
     * Katalog danach fuer immer leer. Ein erneuter Versuch kostet dabei nur
     * den Stammdaten-Durchlauf, die Bausteine werden gar nicht erst gelesen.
     */
    public static function zustand(PDO $pdo, array $cfg, string $siteId, int $msno): string
    {
        Elementkatalog::konfiguriere($cfg);
        $p = self::projektDatei($pdo, $cfg, $siteId, $msno);
        if ($p === null) {
            return self::zustandOhneDatei($pdo, $cfg, $siteId, $msno);
        }
        $s = self::stand($pdo, $siteId, $msno);
        if ($s === null || $s['quelle_sha256'] !== $p['sha256'] || $s['elemente_sha'] !== self::baustand()
            || $s['zuordnung'] !== 'ok') {
            return 'bauen';
        }
        return 'aktuell';
    }

    /**
     * Projektdatei bekannt, aber fuer den Server nicht mehr lesbar
     * (versiegelt fuer den Tresor oder ohne Tresor nicht abgelegt, Spec
     * 2026-10-20, 6.5): Der gebaute Katalog bleibt gueltig, solange er zu
     * genau dieser Datei gehoert - ein neuerer Baustand allein macht ihn
     * nicht unbrauchbar. Fuer den Neubau fordert der Server die Datei beim
     * Gateway neu an (gebremst, siehe ProjektAblage::neuAnfordern).
     */
    private static function zustandOhneDatei(PDO $pdo, array $cfg, string $siteId, int $msno): string
    {
        $row = self::projektZeile($pdo, $siteId, $msno);
        if ($row === null || !isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
            return 'kein_projekt';
        }
        $l = ProjektAblage::lesepfad(new BackupStore($cfg['storage_dir']), $siteId, $msno, $row);
        if ($l['zustand'] !== 'versiegelt' && !((int)$row['abgelegt'] === 0)) {
            return 'kein_projekt';
        }
        $s = self::stand($pdo, $siteId, $msno);
        $passt = $s !== null && $s['quelle_sha256'] === (string)$row['sha256'];
        if (!$passt || $s['elemente_sha'] !== self::baustand()) {
            ProjektAblage::neuAnfordern($pdo, $siteId, $msno, $passt ? self::baustand() : 'katalog', time());
        }
        if (!$passt) {
            return 'kein_projekt';
        }
        return $s['zuordnung'] === 'ok' ? 'aktuell' : 'zuordnung';
    }

    /** Schluessel "block_uuid|out_name" einer gueltigen Zeile, sonst null. */
    private static function schluessel($z): ?string
    {
        if (!is_array($z) || !isset($z['b'], $z['o']) || preg_match(Chart::UUID_MUSTER, (string)$z['b']) !== 1
            || preg_match(Chart::OUT_MUSTER, (string)$z['o']) !== 1) {
            return null;
        }
        return (string)$z['b'] . '|' . (string)$z['o'];
    }

    /** Schreibt einen Stapel bereits gepruefter Zeilen; leerer Stapel = nichts. */
    private static function einfuegen(PDO $pdo, string $siteId, int $msno, array $stapel): void
    {
        if (count($stapel) === 0) {
            return;
        }
        $ph  = implode(',', array_fill(0, count($stapel), '(?,?,?,?,?,?,?,?,?,?,?,?,?)'));
        $arg = array();
        foreach ($stapel as $z) {
            array_push($arg, $siteId, $msno, (string)$z['b'], (string)$z['o'],
                self::kuerzen((string)($z['k'] ?? ''), 64), self::kuerzen((string)($z['ou'] ?? ''), 64),
                self::kuerzen((string)($z['name'] ?? ''), 190), self::kuerzen((string)($z['beschr'] ?? ''), 255),
                self::kuerzen((string)($z['raum'] ?? ''), 190), self::kuerzen((string)($z['kat'] ?? ''), 190),
                self::kuerzen((string)($z['typ'] ?? ''), 64), !empty($z['visu']) ? 1 : 0,
                self::kuerzen((string)($z['einheit'] ?? ''), 32));
        }
        // Upsert: Die Zeilen aktivierter Werte ueberleben den Neubau
        // (leeren()), die neue Datei ueberschreibt ihre Angaben.
        $pdo->prepare('INSERT INTO fm_chart_katalog (site_id,msno,block_uuid,out_name,k_name,out_uuid,block_name,beschr,raum,kategorie,typ,visu,einheit) VALUES ' . $ph
            . ' ON DUPLICATE KEY UPDATE k_name = VALUES(k_name), out_uuid = VALUES(out_uuid), block_name = VALUES(block_name), beschr = VALUES(beschr), '
            . 'raum = VALUES(raum), kategorie = VALUES(kategorie), typ = VALUES(typ), visu = VALUES(visu), einheit = VALUES(einheit)')
            ->execute($arg);
    }

    /**
     * Leert den Katalog eines Miniservers vor dem Neubau - bis auf die Zeilen
     * aktivierter Werte. Fehlt ein solcher Ausgang in der neuen Datei, steht
     * er so weiter mit Raum, Typ und Namen in der Liste, nur als geloescht
     * markiert (auswahlAbgleichen()).
     */
    private static function leeren(PDO $pdo, string $siteId, int $msno): void
    {
        $pdo->prepare('DELETE k FROM fm_chart_katalog k WHERE k.site_id = ? AND k.msno = ? AND NOT EXISTS ('
            . 'SELECT 1 FROM fm_chart_sel s WHERE s.site_id = k.site_id AND s.msno = k.msno AND s.block_uuid = k.block_uuid AND s.out_name = k.out_name)')
            ->execute(array($siteId, $msno));
    }

    /**
     * Gleicht nach einem vollstaendigen Bau die Auswahl ab ($gesehen: die
     * Schluessel "block_uuid|out_name" der neuen Datei). Ein aktivierter Wert,
     * den die Datei nicht mehr hat, wird als geloescht markiert: Das Gateway
     * fragt ihn nicht mehr ab (jede Abfrage waere ein 404 und kostete Punkte
     * bei der Application Firewall), sein Verlauf bleibt. Taucht er wieder
     * auf, ist er wieder aktiv - abgeschaltet hat ihn der Server, also
     * schaltet der Server ihn auch wieder ein.
     *
     * Ein Eintrag ohne Katalogzeile (Neubau vor diesem Stand) bekommt eine mit
     * dem Namen aus seiner Bezeichnung, sonst stuende er in keiner Liste.
     *
     * @param array<string,true> $gesehen
     */
    private static function auswahlAbgleichen(PDO $pdo, string $siteId, int $msno, array $gesehen, int $now): void
    {
        $st = $pdo->prepare('SELECT s.block_uuid, s.out_name, s.label, s.geloescht_at, (k.block_uuid IS NOT NULL) AS hat_zeile FROM fm_chart_sel s '
            . 'LEFT JOIN fm_chart_katalog k ON k.site_id = s.site_id AND k.msno = s.msno AND k.block_uuid = s.block_uuid AND k.out_name = s.out_name '
            . 'WHERE s.site_id = ? AND s.msno = ?');
        $st->execute(array($siteId, $msno));
        $setzen = $pdo->prepare('UPDATE fm_chart_sel SET geloescht_at = ? WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?');
        $zeile  = $pdo->prepare('INSERT IGNORE INTO fm_chart_katalog (site_id,msno,block_uuid,out_name,block_name) VALUES (?,?,?,?,?)');
        foreach ($st->fetchAll() as $r) {
            $b = (string)$r['block_uuid'];
            $o = (string)$r['out_name'];
            $da = isset($gesehen[$b . '|' . $o]);
            if ($da && $r['geloescht_at'] !== null) {
                $setzen->execute(array(null, $siteId, $msno, $b, $o));
            } elseif (!$da && $r['geloescht_at'] === null) {
                $setzen->execute(array($now, $siteId, $msno, $b, $o));
            }
            if (!$da && !(int)$r['hat_zeile']) {
                $label = (string)$r['label'];
                $ende = ' - ' . $o;
                if (strlen($label) > strlen($ende) && substr($label, -strlen($ende)) === $ende) {
                    $label = substr($label, 0, -strlen($ende));
                }
                $zeile->execute(array($siteId, $msno, $b, $o, self::kuerzen($label, 190)));
            }
        }
    }

    /**
     * Ersetzt den Katalog eines Miniservers; ungueltige Zeilen werden
     * verworfen, Doppelte fallen weg (der ERSTE Eintrag eines Schluessels
     * gewinnt). Laeuft schon eine Transaktion, wird sie mitbenutzt statt
     * eine zweite zu versuchen - PDO kennt keine verschachtelten. Zeilen
     * aktivierter Werte bleiben stehen, danach wird die Auswahl abgeglichen
     * wie nach einem Bau aus der Projektdatei (auswahlAbgleichen()).
     *
     * @return int Zahl der gespeicherten Zeilen
     */
    public static function zeilenErsetzen(PDO $pdo, string $siteId, int $msno, array $zeilen, ?int $now = null): int
    {
        $eigene = !$pdo->inTransaction();
        if ($eigene) {
            $pdo->beginTransaction();
        }
        try {
            self::leeren($pdo, $siteId, $msno);
            $gesehen = array();
            $puffer  = array();
            $n = 0;
            foreach ($zeilen as $z) {
                $k = self::schluessel($z);
                if ($k === null || isset($gesehen[$k])) {
                    continue;
                }
                $gesehen[$k] = true;
                $puffer[] = $z;
                $n++;
                if (count($puffer) >= self::BATCH) {
                    self::einfuegen($pdo, $siteId, $msno, $puffer);
                    $puffer = array();
                }
            }
            self::einfuegen($pdo, $siteId, $msno, $puffer);
            if ($n > 0) {
                self::auswahlAbgleichen($pdo, $siteId, $msno, $gesehen, $now === null ? time() : $now);
            }
            if ($eigene) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($eigene && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $n;
    }

    /**
     * Name der Sperre des Katalogbaus. Sie haengt an der DATENBANK, nicht nur
     * am Standort: MySQL-Sperren gelten serverweit, zwei Installationen in
     * derselben Instanz (Shared Hosting, Tabellen-Prefix) wuerden sich sonst
     * gegenseitig blockieren. Gleiches Muster und derselbe Verbindungs-Cache
     * wie FM\Metrics::bgLockName(). Oeffentlich, damit der Test die Sperre
     * von einer zweiten Verbindung aus belegen kann, ohne die Formel zu
     * verdoppeln.
     */
    public static function sperrName(PDO $pdo, string $siteId, int $msno): string
    {
        static $cache = array();
        $id = spl_object_id($pdo);
        if (!isset($cache[$id])) {
            $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
            if ($db === null || $db === false || $db === '') {
                $db = 'no-dsn-database';
            }
            $cache[$id] = (string)$db;
        }
        return 'fm_chartkat_' . substr(sha1($cache[$id] . '|' . $siteId . '|' . $msno), 0, 16);
    }

    private static function sperre(PDO $pdo, string $name): bool
    {
        $st = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $st->execute(array($name));
        return (bool)$st->fetchColumn();
    }

    /**
     * Baut den Katalog, wenn Projektdatei oder Elementkatalog sich geaendert
     * haben.
     *
     * Die Zeilen werden NICHT erst gesammelt: der Sink schreibt sie in
     * Stapeln von BATCH Stueck direkt in die laufende Transaktion. Im
     * Speicher bleibt je Miniserver nur die Schluesselmenge (b|o) fuer die
     * Doppelten-Erkennung - bei 55 600 Ausgaengen rund 5 MB statt 45 MB.
     *
     * ZEILENREGEL (Elementdatei-Modell): Zeilen entstehen nur fuer Bausteine
     * eines Typs mit art = baustein. Ein fester Ausgang (ohne %d) ergibt eine
     * Zeile je Block, auch wenn die Projektdatei keinen Konnektor dafuer
     * nennt - ein nicht verbundener Ausgang ist trotzdem lesbar. Ein
     * Vorlagenausgang (AQ%d) ergibt eine Zeile je Konnektor des Blocks, dessen
     * Live-Name passt. FOLGE: Die Zeilenzahl steigt gegenueber der frueheren
     * Regel (nur Ausgaenge mit Konnektor); der Schutz davor ist MAX_ZEILEN
     * (Abbruch statt vollgeschriebener Datenbank).
     *
     * Bricht der Leser mitten in einer kaputten Datei ab, steht am Ende ein
     * HALBER Katalog (ChartProjekt::lesen liefert, was bis zum Fehler kam).
     * Das ist bewusst hingenommen: Die Datei ist beim Upload gegen ihren
     * sha256 geprueft worden, ein Abbruch ist also kein Uebertragungsfehler,
     * sondern eine Datei, die dieser Parser nicht ganz versteht - und ein
     * halber Katalog ist brauchbarer als gar keiner. Kommt kein einziger
     * Baustein an, wird der Bau verworfen (Status "parse", kein Marker).
     */
    public static function bauen(PDO $pdo, array $cfg, string $siteId, int $msno, int $now): array
    {
        self::$unbekannte = array();
        try {
            $r = self::bauenIntern($pdo, $cfg, $siteId, $msno, $now);
        } catch (\Throwable $e) {
            self::$unbekannte = array();
            throw $e;
        }
        if (!in_array($r['status'], array('gebaut', 'leer', 'zuordnung'), true)) {
            self::$unbekannte = array();
        }
        $r['unbekannte'] = self::$unbekannte;
        return $r;
    }

    /**
     * Merkt einen Beispielbaustein eines nicht analysierten Typs.
     *
     * Nur Knoten mit mindestens einem Konnektor: ChartProjekt::lesen liefert
     * auch Strukturknoten (Document, LoxLIVE, Program, Page, Place ...) -
     * die sind keine Bausteine. Je Typ hoechstens UNBEKANNT_BEISPIELE
     * UUIDs, und hoechstens UNBEKANNT_TYPEN_MAX Typen insgesamt.
     *
     * @param array<string,string> $idx Grossschreibung => zuerst gesehene Schreibweise
     */
    private static function merkeUnbekannt(array &$idx, array &$unb, array $b): void
    {
        if (count($b['co']) === 0) {
            return;
        }
        $typ = $b['typ'];
        // analysiert() deckt 'baustein' UND 'ignorieren' ab - ein ignorierter
        // Typ ist eine Entscheidung, keine offene Frage.
        if (Elementkatalog::analysiert($typ)) {
            return;
        }
        $u = strtoupper($typ);
        if (!isset($idx[$u])) {
            if (count($unb) >= self::UNBEKANNT_TYPEN_MAX) {
                return;
            }
            $idx[$u] = $typ;
            $unb[$typ] = array();
        }
        $ta = $idx[$u];
        if (count($unb[$ta]) < self::UNBEKANNT_BEISPIELE) {
            $unb[$ta][] = $b['u'];
        }
    }

    /**
     * Zuordnung Baustein -> Miniserver (Begruendung im Kommentar von
     * bauen()): genau ein LoxLIVE im Projekt = alle Bausteine darunter
     * (und die ohne Miniserverbezug); sonst entscheidet die Seriennummer.
     *
     * @return array{0:?string,1:bool} erlaubte LoxLIVE-UUID (null = nicht
     *   zuzuordnen), und ob es nur einen Miniserver im Projekt gibt
     */
    private static function zuordnung(PDO $pdo, array $meta, string $siteId, int $msno): array
    {
        $ms = $meta['miniserver'];
        if (count($ms) === 1) {
            return array((string)key($ms), true);
        }
        $st = $pdo->prepare('SELECT serial FROM fm_miniserver WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $serial = strtoupper(trim((string)$st->fetchColumn()));
        $erlaubt = null;
        foreach ($ms as $u => $m) {
            if ($serial !== '' && $m['serial'] === $serial) {
                $erlaubt = (string)$u;
            }
        }
        return array($erlaubt, false);
    }

    /**
     * Liest die gespeicherte Projektdatei NUR nach nicht analysierten Typen
     * durch - kein Katalogbau, keine Datenbankzeile, keine Sperre, kein
     * Marker. Ergebnisform wie bei bauen(): [typ => [block_uuid, ...]].
     *
     * Dafuer gibt es diesen zweiten Leseweg: bauen() meldet seine
     * unbekannten Typen nur direkt nach einem echten Bau. Wer sie spaeter
     * braucht (der Poll, siehe ElementAnalyse::pruefenAnstossen), haette
     * sonst keine Moeglichkeit, sie noch einmal zu erfahren, ohne den
     * Katalog kuenstlich fuer veraltet zu erklaeren.
     *
     * @return array|null null, wenn nichts gelesen werden konnte (keine
     *   Projektdatei, unlesbare Datei, Miniserver nicht zuzuordnen) - das
     *   ist etwas anderes als "gelesen, nichts Unbekanntes gefunden".
     */
    public static function unbekannteScan(PDO $pdo, array $cfg, string $siteId, int $msno): ?array
    {
        Elementkatalog::konfiguriere($cfg);
        $p = self::projektDatei($pdo, $cfg, $siteId, $msno);
        if ($p === null) {
            return null;
        }
        $meta = ChartProjekt::stammdaten($p['pfad']);
        if ($meta === null || count($meta['miniserver']) === 0) {
            return null;
        }
        list($erlaubt, $einzeln) = self::zuordnung($pdo, $meta, $siteId, $msno);
        if ($erlaubt === null) {
            return null;
        }
        $unb = array();
        $idx = array();
        $bausteine = 0;
        ChartProjekt::lesen(
            $p['pfad'],
            function (array $b) use (&$unb, &$idx, &$bausteine, $erlaubt, $einzeln) {
                $bausteine++;
                if ($b['ms'] !== $erlaubt && !($einzeln && $b['ms'] === '')) {
                    return;
                }
                self::merkeUnbekannt($idx, $unb, $b);
            },
            $meta
        );
        return $bausteine === 0 ? null : $unb;
    }

    private static function bauenIntern(PDO $pdo, array $cfg, string $siteId, int $msno, int $now): array
    {
        Elementkatalog::konfiguriere($cfg);
        $z = self::zustand($pdo, $cfg, $siteId, $msno);
        if ($z === 'kein_projekt') {
            return array('ok' => false, 'status' => 'kein_projekt', 'anzahl' => 0);
        }
        if ($z === 'aktuell') {
            $s = self::stand($pdo, $siteId, $msno);
            return array('ok' => true, 'status' => 'aktuell', 'anzahl' => (int)$s['anzahl']);
        }
        $lock = self::sperrName($pdo, $siteId, $msno);
        if (!self::sperre($pdo, $lock)) {
            return array('ok' => false, 'status' => 'laeuft', 'anzahl' => 0);
        }
        try {
            $p    = self::projektDatei($pdo, $cfg, $siteId, $msno);
            $meta = ChartProjekt::stammdaten($p['pfad']);
            // Kein einziger LoxLIVE-Knoten: entweder unlesbar (XMLReader
            // bricht bei kaputtem XML ab und liefert, was er bis dahin hat)
            // oder keine Projektdatei im erwarteten Format. Beides ist
            // "parse" - und es wird KEIN Marker geschrieben, damit der
            // naechste Versuch es erneut probiert.
            if ($meta === null || count($meta['miniserver']) === 0) {
                return array('ok' => false, 'status' => 'parse', 'anzahl' => 0);
            }
            // Zuordnung Baustein -> Miniserver: genau ein LoxLIVE im Projekt = alle
            // Bausteine darunter (auch die UNTER KEINEM Knoten mit
            // Miniserverbezug - der Normalfall, die Bausteine einer echten
            // Datei haengen unter Program/Page, und nicht jedes Program traegt
            // ein Ref auf einen LoxLIVE-Knoten, siehe
            // tests/fixtures/projekt-programm.loxone). Sonst entscheidet die
            // Seriennummer. Lieber leer als der Katalog eines fremden
            // Miniservers.
            list($erlaubt, $einzeln) = self::zuordnung($pdo, $meta, $siteId, $msno);
            $zuordnung = $erlaubt === null ? 'mehrdeutig' : 'ok';
            $eigene = !$pdo->inTransaction();
            if ($eigene) {
                $pdo->beginTransaction();
            }
            $n = 0;
            $bausteine = 0;
            $abbruch = '';
            try {
                self::leeren($pdo, $siteId, $msno);
                if ($erlaubt !== null) {
                    $gesehen = array();
                    $puffer  = array();
                    $unbIndex = array();
                    $unb = array();
                    ChartProjekt::lesen(
                        $p['pfad'],
                        function (array $b) use ($pdo, $siteId, $msno, &$gesehen, &$puffer, &$n, &$bausteine, &$unbIndex, &$unb, $erlaubt, $einzeln, $meta) {
                            $bausteine++;
                            // Bei mehreren Miniservern bleibt es streng: ein
                            // Baustein ohne Zuordnung koennte zu jedem gehoeren,
                            // und der Katalog eines fremden Miniservers waere
                            // schlimmer als keiner.
                            $meiner = $b['ms'] === $erlaubt || ($einzeln && $b['ms'] === '');
                            if (!$meiner) {
                                return;
                            }
                            $typ = $b['typ'];
                            if (Elementkatalog::art($typ) !== 'baustein') {
                                // Nicht analysierte Typen (weder baustein noch
                                // ignorieren) merken: je Typ hoechstens zwei
                                // Beispielbausteine, damit der Speicher mit der
                                // Zahl der TYPEN waechst, nicht der Bausteine.
                                self::merkeUnbekannt($unbIndex, $unb, $b);
                                return;
                            }
                            $ausg = Elementkatalog::ausgaenge($typ);
                            // Live-Name -> [K, out-UUID] der Konnektoren dieses Bausteins.
                            $verb = array();
                            $festLive = array();
                            $vorlage = false;
                            foreach ($ausg as $o) {
                                if (strpos($o['live'], '%d') === false) {
                                    $festLive[$o['live']] = true;
                                } else {
                                    $vorlage = true;
                                }
                            }
                            foreach ($b['co'] as $c) {
                                $lv = Elementkatalog::liveName($typ, $c[0]);
                                if ($lv !== null && !isset($verb[$lv])) {
                                    $verb[$lv] = $c;
                                }
                            }
                            $kandidaten = array();
                            foreach ($festLive as $lv => $_) {
                                $kandidaten[] = array($lv, isset($verb[$lv]) ? $verb[$lv] : array('', ''));
                            }
                            if ($vorlage) {
                                foreach ($verb as $lv => $c) {
                                    if (!isset($festLive[$lv])) {
                                        $kandidaten[] = array($lv, $c);
                                    }
                                }
                            }
                            foreach ($kandidaten as $kd) {
                                $c = $kd[1];
                                $z = array('b' => $b['u'], 'o' => $kd[0], 'k' => $c[0], 'ou' => $c[1], 'name' => $b['title'],
                                    'beschr' => $b['desc'], 'raum' => isset($meta['raeume'][$b['pr']]) ? $meta['raeume'][$b['pr']] : '',
                                    'kat' => isset($meta['kategorien'][$b['cr']]) ? $meta['kategorien'][$b['cr']] : '',
                                    'typ' => $typ, 'visu' => $b['visu'] ? 1 : 0,
                                    'einheit' => isset($b['unit']) ? (string)$b['unit'] : '');
                                $k = self::schluessel($z);
                                if ($k === null || isset($gesehen[$k])) {
                                    continue;
                                }
                                if ($n >= (self::$maxZeilen ?? self::MAX_ZEILEN)) {
                                    // Der Sink darf werfen: ChartProjekt::lesen faengt
                                    // ausdruecklich nur die Fehler des Lesers ab.
                                    throw new \OverflowException('Katalog ueber MAX_ZEILEN');
                                }
                                $gesehen[$k] = true;
                                $puffer[] = $z;
                                $n++;
                                if (count($puffer) >= self::BATCH) {
                                    self::einfuegen($pdo, $siteId, $msno, $puffer);
                                    $puffer = array();
                                }
                            }
                        },
                        $meta
                    );
                    self::einfuegen($pdo, $siteId, $msno, $puffer);
                    // Abgleich nur nach einem Bau, der etwas gefunden hat:
                    // Ein leerer Katalog hiesse "alles geloescht". Bricht der
                    // Leser ab, wird ohnehin alles zurueckgerollt.
                    if ($n > 0) {
                        self::auswahlAbgleichen($pdo, $siteId, $msno, $gesehen, $now);
                    }
                    // Erst NACH dem vollstaendigen Lauf uebernehmen: Bricht
                    // der Leser ab (OverflowException), wird der Bau ohnehin
                    // verworfen - eine halbe Typenliste waere dann eine
                    // Liste, die sich der Aufrufer merkt, ohne dass ein
                    // Katalog dazu entstanden ist.
                    self::$unbekannte = $unb;
                    if ($bausteine === 0) {
                        $abbruch = 'leer';
                    }
                }
            } catch (\OverflowException $e) {
                $abbruch = 'zu_viele';
            } catch (\Throwable $e) {
                if ($eigene && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            if ($abbruch !== '') {
                if ($eigene && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return array('ok' => false, 'status' => 'parse', 'anzahl' => 0);
            }
            if ($eigene) {
                $pdo->commit();
            }
            // Bausteine gelesen, aber keine einzige Zeile daraus: Das ist kein
            // Erfolg. Ein Katalog, der leer ist und trotzdem "aktuell" heisst,
            // bleibt es fuer immer - weder Projektdatei noch Elementkatalog
            // aendern sich davon, und der Partner sieht eine leere Tabelle
            // ohne Grund. Deshalb ein eigener Zustand: Der Marker wird
            // geschrieben (zustand() meldet dadurch weiter "bauen"), die
            // Bau-Drossel verhindert, dass die Datei alle paar Sekunden
            // erneut durchlaufen wird, und die Oberflaeche sagt, was los ist.
            // PREIS: Bleibt ein Projekt dauerhaft ohne auswertbaren Ausgang
            // (alle Bausteintypen unbekannt), wird es beim Oeffnen des
            // Reiters hoechstens alle BAU_PAUSE Sekunden erneut gelesen.
            // Bewusst so: Stillschweigend "aktuell" zu melden, waere der
            // teurere Fehler - er faellt nie auf.
            if ($zuordnung === 'ok' && $bausteine > 0 && $n === 0) {
                $zuordnung = 'leer';
            }
            // Der Marker erst NACH dem Commit: waere er Teil derselben
            // Transaktion und diese schluege fehl, stuende ein "aktuell" ueber
            // einem Katalog, den es nicht gibt.
            $pdo->prepare(
                'INSERT INTO fm_chart_katalog_stand (site_id,msno,quelle_sha256,elemente_sha,quelle_ts,gebaut_at,anzahl,zuordnung) VALUES (?,?,?,?,?,?,?,?) '
                . 'ON DUPLICATE KEY UPDATE quelle_sha256 = VALUES(quelle_sha256), elemente_sha = VALUES(elemente_sha), quelle_ts = VALUES(quelle_ts), '
                . 'gebaut_at = VALUES(gebaut_at), anzahl = VALUES(anzahl), zuordnung = VALUES(zuordnung)'
            )->execute(array($siteId, $msno, $p['sha256'], self::baustand(), $p['quelle_ts'], $now, $n, $zuordnung));
            $status = $zuordnung === 'ok' ? 'gebaut' : ($zuordnung === 'leer' ? 'leer' : 'zuordnung');
            return array('ok' => $zuordnung === 'ok', 'status' => $status, 'anzahl' => $n);
        } finally {
            $pdo->prepare('DO RELEASE_LOCK(?)')->execute(array($lock));
        }
    }

    /** Mindestabstand zwischen zwei gescheiterten Bauversuchen (Sekunden). */
    const BAU_PAUSE = 300;

    /** Schluessel der Bau-Drossel in fm_meta; public, damit Store beim Loeschen dieselbe Formel benutzt. */
    public static function bremseKey(string $siteId, int $msno): string
    {
        return 'chart_bau_' . sha1($siteId . '|' . $msno);
    }

    /**
     * Drosselt wiederholte Bauversuche nach einem Fehlschlag (parse,
     * zuordnung): bauen() schreibt dort keinen brauchbaren Marker, zustand()
     * meldete also bei jedem Aufruf "bauen" und die Suche haette die
     * Projektdatei jedes Mal neu durchlaufen. Gemerkt werden Zeit, Quell-sha256,
     * Elementkatalog-Stand und Status des letzten Fehlschlags in fm_meta
     * (eine Zeile je Standort und Miniserver, keine Schemaaenderung).
     * Aendert sich die Quelle oder der Elementkatalog, wird sofort neu
     * gebaut. Eine neu eingetragene Seriennummer (Zuordnung) fliesst NICHT
     * in den Vergleich ein: dort gilt die Wartezeit von BAU_PAUSE Sekunden
     * (oder "Aktualisieren", das die Drossel aufhebt).
     *
     * @return string|null der zuletzt bekannte Status ('parse'/'zuordnung'/'abbruch'),
     *                     wenn gedrosselt wird, sonst null
     */
    public static function bauGedrosselt(PDO $pdo, array $cfg, string $siteId, int $msno, int $now): ?string
    {
        $v = Meta::get($pdo, self::bremseKey($siteId, $msno));
        $m = is_string($v) ? json_decode($v, true) : null;
        if (!is_array($m) || !isset($m['t'], $m['q'], $m['e'], $m['s']) || !is_int($m['t'])
            || !in_array($m['s'], self::DROSSEL_STATUS, true)) {
            return null;
        }
        $p = self::projektDatei($pdo, $cfg, $siteId, $msno);
        if ($p === null || $m['q'] !== $p['sha256'] || $m['e'] !== self::baustand()) {
            return null;
        }
        if ($now - $m['t'] >= self::BAU_PAUSE || $now < $m['t']) {
            return null;
        }
        return $m['s'];
    }

    /**
     * Status, die eine Drossel begruenden. 'abbruch' ist der VORSORGLICHE
     * Vermerk, den der Aufrufer VOR dem Bau schreibt (siehe
     * Ui\ChartsApi): Wird der Prozess mitten im Bau abgeraeumt -
     * max_execution_time, OOM, abgebrochene Verbindung -, kommt bauen()
     * nie zurueck und kann seinen Fehlschlag deshalb auch nicht vermerken.
     * Ohne den Vorabvermerk gaebe es dann gar keinen Riegel, und JEDER
     * weitere Aufruf von "suche" - auch der jedes anderen Betrachters -
     * liefe die Projektdatei erneut vollstaendig durch, bis wieder die
     * Zeit abliefe. Bei einer grossen Datei ist das genau die Schleife,
     * die einen Shared Host in die Knie zwingt.
     */
    const DROSSEL_STATUS = array('parse', 'zuordnung', 'abbruch', 'leer');

    /** Merkt einen gescheiterten (oder begonnenen) Versuch in einer Anweisung, oder loescht die Drossel. */
    public static function bauVermerken(PDO $pdo, array $cfg, string $siteId, int $msno, string $status, int $now): void
    {
        $key = self::bremseKey($siteId, $msno);
        $p = in_array($status, self::DROSSEL_STATUS, true) ? self::projektDatei($pdo, $cfg, $siteId, $msno) : null;
        if ($p === null) {
            Meta::loeschen($pdo, $key);
            return;
        }
        Meta::set($pdo, $key, (string)json_encode(array('t' => $now, 'q' => $p['sha256'], 'e' => self::baustand(), 's' => $status)));
    }

    /**
     * Baut FROM/JOIN/WHERE fuer einen Filtersatz - der gemeinsame Kern von
     * suchen() und Chart::auswahlSichtbareEntfernen() ("Alle deaktivieren"
     * wirkt nur auf das, was der aktuelle Filter zeigt, siehe dort). EINE
     * Fassung der Filterlogik statt zweier, die sonst auseinanderlaufen
     * koennten - dann deaktivierte der Knopf etwas anderes, als die Tabelle
     * gerade anzeigt.
     *
     * @param array $f q, raum, kat, typ, aktiv, visu, wert, sort, dir, msno
     * @param ?int $msno null = ALLE Miniserver des Standorts (Reiter
     *   "Systemwerte" auf site.php, Nutzerwunsch 2026-09-22) statt eines
     *   einzelnen (miniserver.php). Der WHERE-Teil laesst dann k.msno
     *   offen; $f['msno'] (der MS-No.-Filter der Seite) engt trotzdem auf
     *   EINEN Miniserver ein, wenn gesetzt - beides zusammen deckt "alle"
     *   und "genau diesen" ab, ohne zwei Funktionen zu brauchen.
     * @return array{0:string,1:array} [$von (FROM ... WHERE ...), $arg]
     */
    public static function klausel(string $siteId, ?int $msno, array $f, int $now): array
    {
        $von = 'FROM fm_chart_katalog k '
            . 'LEFT JOIN fm_chart_sel s ON s.site_id = k.site_id AND s.msno = k.msno AND s.block_uuid = k.block_uuid AND s.out_name = k.out_name '
            . 'LEFT JOIN fm_chart_wert w ON w.site_id = k.site_id AND w.msno = k.msno AND w.block_uuid = k.block_uuid AND w.out_name = k.out_name '
            . 'LEFT JOIN fm_chart_anforderung a ON a.site_id = k.site_id AND a.msno = k.msno AND a.block_uuid = k.block_uuid AND a.out_name = k.out_name AND a.angefordert_at > ? '
            . 'WHERE k.site_id = ?';
        $arg = array($now - Chart::ANFORDERUNG_TTL, $siteId);
        if ($msno !== null) {
            $von .= ' AND k.msno = ?';
            $arg[] = $msno;
        } elseif (isset($f['msno']) && is_string($f['msno']) && ctype_digit($f['msno']) && $f['msno'] !== '') {
            $von .= ' AND k.msno = ?';
            $arg[] = (int)$f['msno'];
        }
        if (isset($f['q']) && is_string($f['q']) && trim($f['q']) !== '') {
            // Erst kuerzen, dann escapen: Ein Schnitt NACH addcslashes koennte
            // einen eingefuegten Backslash von seinem Zeichen trennen.
            $like = '%' . addcslashes(self::kuerzen(trim($f['q']), self::SUCHE_MAX), '\\%_') . '%';
            $von .= ' AND (k.block_name LIKE ? OR k.beschr LIKE ? OR k.raum LIKE ? OR k.kategorie LIKE ? OR k.typ LIKE ? OR k.out_name LIKE ?)';
            array_push($arg, $like, $like, $like, $like, $like, $like);
        }
        foreach (array('raum' => 'k.raum', 'kat' => 'k.kategorie', 'typ' => 'k.typ') as $feld => $spalte) {
            if (isset($f[$feld]) && is_string($f[$feld]) && $f[$feld] !== '') {
                $von .= ' AND ' . $spalte . ' = ?';
                $arg[] = $f[$feld];
            }
        }
        // Status: "geloescht" sind aktivierte Werte, die es in der Projektdatei
        // nicht mehr gibt - sie gelten weder als aktiviert noch als nicht
        // aktiviert.
        if (isset($f['aktiv']) && $f['aktiv'] === 'ja') {
            $von .= ' AND s.block_uuid IS NOT NULL AND s.geloescht_at IS NULL';
        } elseif (isset($f['aktiv']) && $f['aktiv'] === 'nein') {
            $von .= ' AND s.block_uuid IS NULL';
        } elseif (isset($f['aktiv']) && $f['aktiv'] === 'geloescht') {
            $von .= ' AND s.geloescht_at IS NOT NULL';
        }
        if (isset($f['visu']) && ($f['visu'] === 'ja' || $f['visu'] === 'nein')) {
            $von .= ' AND k.visu = ' . ($f['visu'] === 'ja' ? '1' : '0');
        }
        // "Wert vorhanden": w.wert ist der zuletzt bekannte Wert (Erfassung
        // oder Einzelanforderung), unabhaengig von "aktiv" - auch ein nicht
        // gewaehlter Ausgang kann einen Wert tragen, wenn er einmal
        // angefordert wurde.
        if (isset($f['wert']) && ($f['wert'] === 'ja' || $f['wert'] === 'nein')) {
            $von .= $f['wert'] === 'ja' ? ' AND w.wert IS NOT NULL' : ' AND w.wert IS NULL';
        }
        return array($von, $arg);
    }

    /** @param array $f q, raum, kat, typ, aktiv, visu, wert, sort, dir, msno */
    public static function suchen(PDO $pdo, string $siteId, ?int $msno, array $f, int $offset, int $limit, ?int $now = null): array
    {
        $now = $now === null ? time() : $now;
        $offset = min(self::OFFSET_MAX, max(0, $offset));
        $limit  = max(1, min(300, $limit));
        list($von, $arg) = self::klausel($siteId, $msno, $f, $now);
        $st = $pdo->prepare('SELECT COUNT(*) ' . $von);
        $st->execute($arg);
        $gesamt = (int)$st->fetchColumn();

        $sortKey = isset($f['sort']) && is_string($f['sort']) && isset(self::SORT[$f['sort']]) ? $f['sort'] : 'bezeichnung';
        $dir     = (isset($f['dir']) && $f['dir'] === 'desc') ? 'DESC' : 'ASC';
        $spalte  = self::SORT[$sortKey];
        if ($sortKey === 'aktiv') {
            // aktive zuerst bei "asc" ist unnatuerlich: aktiv = gewaehlt sortiert wie ein Haken, absteigend zuerst.
            $dir = ($dir === 'ASC') ? 'DESC' : 'ASC';
        }
        $sql = 'SELECT k.msno, k.block_uuid, k.out_name, k.block_name, k.beschr, k.raum, k.kategorie, k.typ, k.visu, '
            . 'k.einheit AS einheit_kat, w.einheit AS einheit_agent, s.einheit AS einheit_sel, '
            . '(s.block_uuid IS NOT NULL AND s.geloescht_at IS NULL) AS gewaehlt, s.geloescht_at, w.wert, w.ts AS wert_ts, w.status AS wert_status, (a.block_uuid IS NOT NULL) AS angefordert '
            // k.msno, dann k.block_uuid VOR out_name als Tiebreak (seit der
            // Baumansicht, Nutzerwunsch 2026-09-22): (msno, block_uuid,
            // out_name) ist der Primaerschluessel der Zeile, macht die
            // Reihenfolge weiterhin eindeutig - und wichtiger noch,
            // garantiert dass alle Ausgaenge DESSELBEN Bausteins in der
            // Ergebnisliste zusammenhaengend stehen. Bei einem Tiebreak ueber
            // block_name zuerst wuerden zwei VERSCHIEDENE Bausteine mit
            // gleichem Namen ihre Ausgaenge alphabetisch nach out_name
            // vermischen (block_name gleich, dann Ct/Mr/Pf ueber beide
            // Bausteine hinweg sortiert) - der Client baut den Baum aus dem
            // flachen Strom rein sequenziell (charts-auswahl.js,
            // baustainZeileErzeugen()) und braucht diese Zusammenhaengigkeit,
            // auch ueber "Mehr laden" hinweg. k.msno an erster Stelle gilt
            // seit dem Reiter "Systemwerte" auf site.php (alle Miniserver
            // eines Standorts in einer Suche, Nutzerwunsch 2026-09-22): ohne
            // sie koennten zwei Bausteine VERSCHIEDENER Miniserver mit
            // gleichem block_uuid (theoretisch moeglich, auch wenn in der
            // Praxis nicht beobachtet) ineinander verschraenkt werden - bei
            // einem festen $msno ist sie ein wirkungsloser Gleichstand.
            . $von . ' ORDER BY ' . $spalte . ' ' . $dir . ', k.msno ASC, k.block_uuid ASC, k.out_name ASC '
            . 'LIMIT ' . $limit . ' OFFSET ' . $offset;
        $st = $pdo->prepare($sql);
        $st->execute($arg);
        $zeilen = array();
        foreach ($st->fetchAll() as $r) {
            $zeilen[] = array(
                'msno' => (int)$r['msno'], 'b' => (string)$r['block_uuid'], 'o' => (string)$r['out_name'], 'name' => (string)$r['block_name'],
                'beschr' => (string)$r['beschr'], 'raum' => (string)$r['raum'], 'kat' => (string)$r['kategorie'],
                'typ' => (string)$r['typ'], 'visu' => (int)$r['visu'], 'gewaehlt' => (bool)(int)$r['gewaehlt'],
                'geloescht' => $r['geloescht_at'] === null ? 0 : (int)$r['geloescht_at'],
                'wert' => $r['wert'] === null ? null : (float)$r['wert'], 'wert_ts' => $r['wert_ts'] === null ? 0 : (int)$r['wert_ts'],
                'wert_status' => $r['wert_status'] === null ? -1 : (int)$r['wert_status'], 'angefordert' => (bool)(int)$r['angefordert'],
                // Bereits aufgeloest: der Reiter zeigt die Einheit hinter dem
                // Wert und hat keinen Grund, die drei Quellen zu kennen.
                'einheit' => Chart::einheitWirksam(
                    $r['einheit_sel'] === null ? null : (string)$r['einheit_sel'],
                    $r['einheit_agent'] === null ? '' : (string)$r['einheit_agent'],
                    (string)$r['einheit_kat']
                ),
            );
        }
        return array('gesamt' => $gesamt, 'zeilen' => $zeilen);
    }

    /**
     * $msno null = ALLE Miniserver des Standorts (Reiter "Systemwerte" auf
     * site.php) - liefert dann zusaetzlich 'msno': die Liste der
     * Miniserver-Nummern, die ueberhaupt einen Katalog haben (fuer den
     * MS-No.-Filter der Seite). Mit festem $msno bleibt das Feld weg wie
     * bisher - miniserver.php kennt seinen Miniserver schon.
     */
    public static function optionen(PDO $pdo, string $siteId, ?int $msno): array
    {
        $aus = array();
        $msKlausel = $msno !== null ? ' AND msno = ?' : '';
        $msArg = $msno !== null ? array($msno) : array();
        foreach (array('raum' => 'raum', 'kat' => 'kategorie', 'typ' => 'typ') as $schluessel => $spalte) {
            $st = $pdo->prepare('SELECT DISTINCT ' . $spalte . ' FROM fm_chart_katalog WHERE site_id = ?' . $msKlausel
                . ' AND ' . $spalte . " <> '' ORDER BY " . $spalte . ' LIMIT 2000');
            $st->execute(array_merge(array($siteId), $msArg));
            $aus[$schluessel] = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($msno === null) {
            $st = $pdo->prepare('SELECT DISTINCT msno FROM fm_chart_katalog WHERE site_id = ? ORDER BY msno LIMIT 1000');
            $st->execute(array($siteId));
            $aus['msno'] = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        return $aus;
    }

    /** @param string[] $schluessel "block_uuid|out_name" @return array<string,true> */
    public static function vorhanden(PDO $pdo, string $siteId, int $msno, array $schluessel): array
    {
        $aus = array();
        // Die Zeile eines geloeschten Werts steht noch im Katalog, gilt hier
        // aber nicht: aktivieren und anfordern lassen sich nur vorhandene.
        $st = $pdo->prepare('SELECT 1 FROM fm_chart_katalog k LEFT JOIN fm_chart_sel s ON s.site_id = k.site_id AND s.msno = k.msno '
            . 'AND s.block_uuid = k.block_uuid AND s.out_name = k.out_name '
            . 'WHERE k.site_id = ? AND k.msno = ? AND k.block_uuid = ? AND k.out_name = ? AND s.geloescht_at IS NULL');
        foreach ($schluessel as $k) {
            $teile = explode('|', (string)$k, 2);
            if (count($teile) !== 2) {
                continue;
            }
            $st->execute(array($siteId, $msno, $teile[0], $teile[1]));
            if ($st->fetchColumn() !== false) {
                $aus[$k] = true;
            }
        }
        return $aus;
    }
}
