<?php
// Telemetrie annehmen und ablegen.
//
// Zwei Ziele je Messwert: der Live-Stand wird ueberschrieben, die Historie
// sammelt an - letztere aber nur fuer eine Teilmenge. Welche, steht in
// HIST_KEYS und folgt der Spec: CPU, Heap, Temperatur, RAM, Disk, Bus-Fehler.
// Die LAN-Zaehler sind Betriebszahlen, die niemand ueber Monate zurueckverfolgt.
//
// Der Agent schickt zwar mit, welche Metriken er fuer die Historie haelt - das
// ist aber seine Sicht. Massgeblich ist diese Liste hier: sonst entscheidet
// ein aelterer oder manipulierter Agent, wie viel Platz er in der Datenbank
// belegt.
//
// Ruling P8: HIST_KEYS ist nur die Vorgabe. Ein Standort kann sie ueber
// fm_site_config (Schluessel "hist_keys") auf eine engere Teilmenge
// einschraenken - dort setzt sie der Partner am Server, nie der Agent. Siehe
// histKeysFor(). Dasselbe gilt fuer die Aufbewahrungsdauer: RETENTION ist die
// Vorgabe, fm_site_config (Schluessel "retention") kann sie je Standort
// verkuerzen oder verlaengern, siehe retentionFor().
//
// Ruling P5: rt_ms (die gemessene Antwortzeit eines Miniservers) wird nicht
// verworfen, sondern als normale Metrik ms_rt_ms im ms-Scope mitgefuehrt -
// reachable dagegen nicht, das gehoert in fm_miniserver (Task 9). Die
// Antwortzeit ist eine Kernkennzahl fuer ein Flottenmanagement und steht
// deshalb in HIST_KEYS: nur so nehmen Verdichtung und Retention aus Task 8
// sie mit, denn beide arbeiten ueber fm_metric_hist, ohne nach mkey zu
// unterscheiden.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Grenze.php';
require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Events.php';

final class Metrics
{
    const HIST_KEYS = array(
        'sys_cpu' => 1, 'sys_heap_used' => 1,
        // Beide Temperaturen: die Spec nennt fuer die Historie "Temperatur",
        // und der Agentenkatalog fuehrt sys_temperature_stm32 gleichwertig
        // neben sys_temperature. Ohne den Eintrag hier begruendete der
        // Katalog eine Verdichtung, die nie stattfand.
        //
        // Seit 2026-09-09 beide default => 1 im Katalog (vorher Opt-in ohne
        // Oberflaeche, siehe agent/lib/FM/Catalog.pm) - kostet also ab jetzt
        // wirklich zwei zusaetzliche Zeitreihen je Miniserver in
        // fm_metric_hist, nicht nur auf dem Papier.
        'sys_temperature' => 1, 'sys_temperature_stm32' => 1,
        'bus_receiveerrors' => 1, 'bus_frameerrors' => 1,
        'bus_overruns' => 1, 'bus_parityerrors' => 1,
        'device_monitor' => 1,
        'ms_rt_ms' => 1,
        'lb_load_1' => 1, 'lb_cpu_usage' => 1, 'lb_ram_free' => 1,
        'lb_ram_used_percent' => 1, 'lb_swap_used_percent' => 1,
        'lb_proc_zombie' => 1, 'lb_disk_root_percent' => 1,
        // Nur auf einem Raspberry/Einplatinenrechner mit Board-Sensor
        // vorhanden - siehe agent/lib/FM/Catalog.pm. Fehlt der Wert (VM),
        // ingest() schreibt schlicht nichts fuer diesen mkey.
        'lb_temp_cpu' => 1,
        // ESP32-Client (Spec 2026-10-05-esp32-p1a-grundgeraet, 6.3): kommt
        // wie der LoxBerry im Feld 'lb'. Laufzeit, Reset-Grund und Link nur
        // live; esp_temp gibt es nur beim S3.
        'esp_heap_free' => 1, 'esp_heap_min' => 1, 'esp_psram_free' => 1,
        'esp_rssi' => 1, 'esp_temp' => 1,
    );

    /**
     * Hoechstens so viele Messwerte je Aufruf - schuetzt vor einem Fluten.
     *
     * Die Grenze wirkt an DATENSATZGRENZEN, nie mitten in einem Datensatz:
     * ingest() meldet in 'records' zurueck, wie viele Datensaetze es
     * vollstaendig verarbeitet hat, und nur so weit darf der Agent seinen
     * Spool kuerzen. Frueher brach die Schleife mitten im Stapel ab, der
     * Endpunkt antwortete trotzdem mit 200, und der Agent kuerzte um den
     * vollen Versatz - ab fuenf Miniservern gingen so bei jedem Poll
     * Messwerte still verloren.
     *
     * Der Agent begrenzt seinerseits auf FM::Sync::SYNC_MAX_VALUES (4000),
     * also mit Sicherheitsabstand darunter. Im Normalbetrieb greift diese
     * Grenze hier deshalb gar nicht - sie ist der Schutz gegen einen Agenten,
     * der sich nicht daran haelt.
     */
    const MAX_VALUES = 5000;

    const KEY_MAX = 64;

    /**
     * Groesster gueltige Wert der Spalte msno (INT UNSIGNED). Ohne diese
     * Pruefung wirft der INSERT bei einem negativen oder zu grossen msno ein
     * SQLSTATE[22003] ("Out of range value"), das nirgends abgefangen wird -
     * ein einzelner kaputter Datensatz wuerde damit den ganzen sync-Aufruf
     * scheitern lassen.
     */
    const MSNO_MAX = 4294967295;

    /** Von welcher Stufe in welche verdichtet wird. */
    const STEPS = array(300 => 3600);

    /**
     * Config.php-Schluessel fuer die serverweite Vorgabe, siehe locked() -
     * dasselbe Muster wie FM\MailConfig::CONFIG_KEY/FM\SecurityConfig::CONFIG_KEY.
     */
    const CONFIG_KEY = 'metrik_retention';

    /**
     * Wie lange jede Stufe aufbewahrt wird, in Sekunden - die Vorgabe.
     *
     * Nutzerwunsch 2026-09-06: nur noch zwei Stufen. Vorher gab es eine
     * dritte (3600 => 86400, Tagesverdichtung, 5 Jahre Aufbewahrung) - die
     * entfaellt ersatzlos, aeltere Daten werden geloescht statt weiter
     * verdichtet. Die Stundenwerte laufen von Anfang an mit (rollup()
     * verdichtet, sobald eine Stunde abgeschlossen ist, nicht erst nach
     * Ablauf der 5-Minuten-Retention) - "1 Tag fein, 7 weitere Tage grob"
     * ergibt sich daraus, dass nach einem Tag nur noch die laengst
     * mitlaufenden Stundenwerte uebrig sind, nicht daraus, dass die
     * Stundenstufe erst dann beginnt.
     *
     * "1 Tag fein" ist seit Fix-Runde 3 in rollup() (Spalte
     * fm_metric_hist.verdichtet, Migration 025) auch tatsaechlich einlösbar:
     * vorher loeschte rollup() eine 5-Minuten-Zeile im selben Schritt, in dem
     * sie verdichtet wurde - sie ueberlebte damit hoechstens bis zum Ende
     * ihrer eigenen Stunde, nie 24 Stunden. Fein UND grob liegen fuer den
     * ersten Tag jetzt gleichzeitig vor (siehe rollup()-Kommentar fuer den
     * Mechanismus) - kostet fuer diesen Tag den doppelten Speicher, genau
     * wie in Spec 6.3 urspruenglich kalkuliert.
     *
     * Ruling P8: pro Standort ueberschreibbar ueber fm_site_config
     * (Schluessel "retention"), gesetzt vom Partner am Server - siehe
     * retentionFor(). Serverweit UEBERSCHREIBBAR UND SPERRBAR ueber
     * config.php[CONFIG_KEY] (siehe locked()); ist das gesetzt, gilt es fuer
     * ALLE Standorte und die eigene fm_site_config-Angabe eines Standorts
     * wird ignoriert - dasselbe Vorrangmuster wie FM\MailConfig. Diese
     * Konstante bleibt in jedem Fall der Rueckfall, wenn weder config.php
     * noch der Standort eine brauchbare Angabe haben.
     */
    const RETENTION = array(
        300  => 86400,     // 1 Tag
        3600 => 691200,    // 8 Tage (siehe Klassenkommentar oben)
    );

    /** Obergrenze der Aufbewahrung im Reiter Einstellungen (wie Chart::MAX_TAGE). */
    const RETENTION_MAX_TAGE = 3650;

    /** Hoechstens so viele Eimer je Aufruf, damit eine Scheibe endlich bleibt. */
    const ROLLUP_BATCH = 200;

    /**
     * Fix-Runde 1, Ruling P9: Schluessel in fm_meta fuer die Hintergrundarbeit.
     *
     * META_PRUNE_CURSOR merkt sich den zuletzt bearbeiteten Standort von
     * prune(), damit der naechste Poll im Rundlauf dahinter weitermacht -
     * sonst haelt ein Standort mit grossem Rueckstand alle folgenden
     * dauerhaft fern (er steht ja alphabetisch immer zuerst).
     *
     * META_BG_FAILURES zaehlt, wie oft rollup()/prune() mit einer Ausnahme
     * abgebrochen sind - ein dauerhaft scheiternder Hintergrundprozess soll
     * bemerkbar sein, auch wenn der Poll trotzdem normal antwortet.
     */
    const META_PRUNE_CURSOR = 'metrics_prune_cursor';
    const META_BG_FAILURES  = 'metrics_bg_failures';

    /**
     * Name der MySQL-Advisory-Sperre fuer die Hintergrundarbeit, mit dem
     * Datenbanknamen darin - sonst sperren sich zwei Installationen auf
     * demselben MySQL-Server (mit unterschiedlichen Datenbanken) gegenseitig
     * aus. Dieselbe Sperre wird von rollup() und prune() verwendet: beide
     * zaehlen als "die Hintergrundarbeit" im Sinne von Ruling P9.
     *
     * Fix-Runde 2: MySQL begrenzt Sperrnamen ab Version 5.7 auf 64 Zeichen
     * und wirft sonst ER_USER_LOCK_WRONG_NAME - gemessen auf der Testmaschine
     * nimmt MariaDB selbst 66 Zeichen klaglos an, aber "gemeinsamer Kern von
     * MySQL und MariaDB" heisst, gegen das engere Limit zu bauen. Ein Hash
     * statt des Klarnamens haelt die Laenge unabhaengig von der Laenge des
     * Datenbanknamens konstant kurz. Liefert DATABASE() NULL (DSN ohne
     * dbname), waere der Name sonst immer derselbe entartete Rest - hier
     * stattdessen ein klar als Sonderfall markierter Ersatzwert.
     *
     * Der Wert ist je Verbindung konstant; ein kleiner, mit der Objekt-ID
     * des PDO-Handles geschluesselter Cache erspart die zweite
     * SELECT DATABASE() je Poll (rollup() UND prune() riefen das bisher
     * beide unabhaengig ab). Der Cache waechst hoechstens mit der Zahl der
     * in diesem PHP-Worker eroeffneten Verbindungen - bei kurzlebigen,
     * nicht-persistenten Verbindungen (siehe Db::connect()) unerheblich.
     */
    private static function bgLockName(PDO $pdo): string
    {
        static $cache = array();
        $id = spl_object_id($pdo);
        if (isset($cache[$id])) {
            return $cache[$id];
        }
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($db === null || $db === false || $db === '') {
            $db = 'no-dsn-database';
        }
        $name = 'fm_bg_' . substr(sha1((string)$db), 0, 16);
        $cache[$id] = $name;
        return $name;
    }

    /**
     * Versucht, die Sperre zu bekommen - ohne zu warten (Timeout 0). Bekommt
     * dieser Poll sie nicht, macht gerade ein anderer die Arbeit: dann wird
     * kommentarlos uebersprungen, statt zu blockieren. Das ist die
     * Poll-als-Uhr-Semantik - der Agent soll nie auf Hintergrundarbeit warten.
     */
    private static function tryLock(PDO $pdo, string $name): bool
    {
        $st = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $st->execute(array($name));
        return (bool)$st->fetchColumn();
    }

    private static function unlock(PDO $pdo, string $name): void
    {
        $st = $pdo->prepare('DO RELEASE_LOCK(?)');
        $st->execute(array($name));
    }

    /**
     * Fix-Runde 1, Critical 2: rollup()/prune() duerfen einen bereits
     * angenommenen sync-Request nicht mehr scheitern lassen. Der Aufrufer
     * (Sync::handle) faengt jede Ausnahme um diese beiden Aufrufe ab - hier
     * wird sie nur gezaehlt, damit ein dauerhaft scheiternder Hintergrund-
     * prozess ueberhaupt bemerkbar ist, statt nur einmal im Fehlerprotokoll
     * des Hosters zu verschwinden.
     *
     * Fix-Runde 2: das war nur die Haelfte des Fixes. recordBgFailure()
     * selbst war ungesichert - mit einer wirklich gekappten Verbindung
     * gemessen: rollup() wirft "MySQL server has gone away", und derselbe
     * Fehler wirft ERNEUT, sobald recordBgFailure() versucht, in fm_meta zu
     * schreiben. Diese zweite Ausnahme verliess den catch-Block in
     * Sync::handle() ungefangen - Fatal, HTTP 500, keine signierte Antwort,
     * genau das, was der urspruengliche Fix verhindern sollte. Der
     * Datenbankfehler ist dabei sogar der WAHRSCHEINLICHSTE Ausloeser
     * ueberhaupt, weil rollup()/prune() ausschliesslich Datenbankarbeit tun.
     * Deshalb hier der komplette Rumpf in einem eigenen try/catch, das
     * nichts weiterwirft: kann nicht einmal der Zaehler geschrieben werden,
     * ist das hinzunehmen - der Request muss trotzdem sauber antworten.
     */
    public static function recordBgFailure(PDO $pdo, string $message): void
    {
        try {
            $n = (int)(Meta::get($pdo, self::META_BG_FAILURES) ?? '0');
            Meta::set($pdo, self::META_BG_FAILURES, (string)($n + 1));
            Meta::set($pdo, self::META_BG_FAILURES . '_last', substr($message, 0, 500) . ' @ ' . time());
        } catch (\Throwable $e) {
            // Absichtlich verschluckt - siehe oben. Ein Zaehler, der nicht
            // geschrieben werden kann, darf den Request nicht mit sich reissen.
        }
    }

    /**
     * Ist die Retention serverweit ueber config.php[CONFIG_KEY] vorgegeben
     * und damit fuer JEDEN Standort gesperrt? Dasselbe Muster wie
     * FM\MailConfig::locked() - array_key_exists() statt isset(), damit ein
     * ausdruecklich leeres Array (alle Stufen auf Vorgabe, aber gesperrt)
     * nicht mit "nicht gesetzt" verwechselt wird.
     */
    public static function locked(array $cfgFallback): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfgFallback) && is_array($cfgFallback[self::CONFIG_KEY]);
    }

    /**
     * Wirksame Retention eines Standorts.
     *
     * Ist config.php[CONFIG_KEY] gesetzt (locked()), gilt AUSSCHLIESSLICH
     * dessen Inhalt, serverweit fuer jeden Standort - die eigene
     * fm_site_config-Angabe des Standorts (uebergeben in $cfg) wird dann gar
     * nicht erst angesehen. Sonst gilt die Angabe aus $cfg (Schluessel
     * "retention"), mit Rueckfall auf RETENTION.
     *
     * Validierung ist in BEIDEN Faellen ALLES-ODER-NICHTS: sobald eine Stufe
     * unbekannt ist, eine Dauer nicht positiv-ganzzahlig ist, oder die
     * Angabe gar kein Array ist, gilt die Vorgabe RETENTION - nicht nur fuer
     * die kaputte Stufe. So kann prune() nie mehr loeschen, als die Vorgabe
     * erlaubt; der umgekehrte Fehler waere Datenverlust.
     *
     * Einzelne, gueltig benannte Stufen ueberschreiben die Vorgabe gezielt;
     * nicht genannte Stufen bleiben bei der Vorgabe.
     *
     * Grenze::UNBEGRENZT als Dauer wird zu null: diese Stufe wird nie
     * geloescht.
     *
     * @return array<int,?int>
     */
    public static function retentionFor(array $cfg, array $cfgFallback = array()): array
    {
        if (self::locked($cfgFallback)) {
            return self::pruefeRetention($cfgFallback[self::CONFIG_KEY]) ?? self::RETENTION;
        }
        $raw = isset($cfg['retention']) ? $cfg['retention'] : null;
        return self::pruefeRetention($raw) ?? self::RETENTION;
    }

    /**
     * @param mixed $raw
     * @return array<int,?int>|null null, wenn $raw kein brauchbares
     *   Retention-Array ist (siehe retentionFor()) - der Aufrufer faellt
     *   dann auf RETENTION zurueck.
     */
    private static function pruefeRetention($raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $out = self::RETENTION;
        foreach ($raw as $step => $ttl) {
            if (!is_int($step) || !isset(self::RETENTION[$step])) {
                return null;
            }
            if (!is_int($ttl) || ($ttl <= 0 && $ttl !== Grenze::UNBEGRENZT)) {
                return null;
            }
            $out[$step] = $ttl === Grenze::UNBEGRENZT ? null : $ttl;
        }
        return $out;
    }

    /**
     * Wirksame Historien-Teilmenge eines Standorts: die Konfiguration aus
     * fm_site_config, validiert, mit Rueckfall auf HIST_KEYS.
     *
     * Gleiche Alles-oder-nichts-Regel wie bei retentionFor(): ein einzelner
     * Nicht-String in der Liste verwirft die ganze Liste, nicht nur den
     * einen Eintrag. Eine leere Liste ist dagegen eine gueltige, bewusste
     * Angabe - sie schaltet die Historie fuer den Standort vollstaendig ab.
     *
     * Massgeblich bleibt in jedem Fall der Server: die Liste kommt aus
     * fm_site_config, niemals aus dem, was der Agent mitschickt.
     */
    public static function histKeysFor(array $cfg): array
    {
        if (!isset($cfg['hist_keys']) || !is_array($cfg['hist_keys']) || !self::isList($cfg['hist_keys'])) {
            return self::HIST_KEYS;
        }
        $out = array();
        foreach ($cfg['hist_keys'] as $k) {
            if (!is_string($k) || $k === '') {
                return self::HIST_KEYS;
            }
            $out[$k] = 1;
        }
        return $out;
    }

    /**
     * Fix-Runde 1, Minor: hist_keys muss eine JSON-Liste sein, kein Objekt.
     * Ohne diese Pruefung wuerde json_decode(..., true) ein Objekt wie
     * {"a":"sys_cpu"} als Array(['a' => 'sys_cpu']) liefern, und die
     * foreach-Schleife in histKeysFor() haette klaglos die WERTE als
     * Metriknamen genommen - ein Objekt waere damit still akzeptiert worden,
     * obwohl es keine Liste ist. Das durchbricht die sonst konsequente
     * Alles-oder-nichts-Regel. PHP 7.4 hat kein array_is_list(), daher hier
     * von Hand: eine Liste hat genau die Schluessel 0..n-1 in dieser Reihenfolge.
     */
    private static function isList(array $a): bool
    {
        $i = 0;
        foreach ($a as $k => $v) {
            if ($k !== $i) {
                return false;
            }
            $i++;
        }
        return true;
    }

    public static function bucket(int $ts, int $step): int
    {
        if ($step < 1) {
            $step = 300;
        }
        return $ts - ($ts % $step);
    }

    /**
     * Nimmt die Datensaetze aus dem Spool des Agents an.
     *
     * Unbrauchbares wird gezaehlt und uebersprungen, nicht zurueckgewiesen:
     * ein einzelner kaputter Messwert darf einen ganzen Poll nicht scheitern
     * lassen - der Agent kann ihn nicht reparieren und wuerde ihn ewig
     * erneut schicken.
     *
     * Die Wertgrenze (MAX_VALUES) wirkt an DATENSATZGRENZEN: vor jedem
     * Datensatz wird geschaetzt, wie viele Werte er beisteuert, und wuerde er
     * die Grenze reissen, hoert die Schleife VOR ihm auf. 'records' sagt
     * dann, wie viele Datensaetze vollstaendig verarbeitet wurden - der Agent
     * kuerzt seinen Spool nur so weit. Ein Abbruch mitten im Datensatz (so
     * war es frueher) ist damit ausgeschlossen.
     *
     * Der ERSTE Datensatz wird immer vollstaendig verarbeitet, auch wenn er
     * allein schon ueber der Grenze liegt. Sonst waere records = 0, der Agent
     * duerfte nie kuerzen, und derselbe zu grosse Datensatz kaeme in jedem
     * Poll erneut - eine Endlosschleife. Dieselbe Regel gilt auf der
     * Agentenseite in FM::Sync::take_samples.
     *
     * Dieselbe Grenze gilt fuer die Zeit (Serveroptimierung M10): ist $bis
     * (microtime) erreicht, hoert die Schleife vor dem naechsten Datensatz
     * auf. Ein grosser Rueckstau nach einem Ausfall laeuft so ueber mehrere
     * Polls ab, statt einen einzelnen ueber die 30 s von max_execution_time
     * zu treiben - dann wiederholte der Agent den ganzen Stapel.
     *
     * @param array|null $siteCfg schon gelesene fm_site_config des Standorts (Api\Sync), sonst wird sie gelesen
     * @param float|null $bis Zeitpunkt (microtime), ab dem kein weiterer Datensatz beginnt
     * @return array live, hist, skipped, records
     */
    public static function ingest(PDO $pdo, string $siteId, array $samples, int $now, ?array $siteCfg = null, ?float $bis = null): array
    {
        $live = 0;
        $hist = 0;
        $skipped = 0;
        $count = 0;
        $records = 0;

        // Ruling P8: die Historien-Teilmenge des Standorts geht vor, wenn
        // eine gesetzt ist - massgeblich bleibt fm_site_config auf dem
        // Server, nie das, was der Agent mitschickt.
        $histKeys = self::histKeysFor($siteCfg !== null ? $siteCfg : (new Store($pdo))->config($siteId));

        $upLive = $pdo->prepare(
            'INSERT INTO fm_metric_live (site_id,scope,msno,mkey,val,ts) VALUES (?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE val = VALUES(val), ts = VALUES(ts)'
        );
        $upHist = $pdo->prepare(
            'INSERT INTO fm_metric_hist (site_id,scope,msno,mkey,step,bucket,vmin,vmax,vsum,n) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,1) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'vmin = LEAST(vmin, VALUES(vmin)), vmax = GREATEST(vmax, VALUES(vmax)), '
            . 'vsum = vsum + VALUES(vsum), n = n + 1'
        );

        foreach ($samples as $s) {
            // Vor dem Datensatz entscheiden, nicht mittendrin - siehe oben.
            $need = self::countValues($s);
            if ($records > 0 && ($count + $need > self::MAX_VALUES || ($bis !== null && microtime(true) >= $bis))) {
                break;
            }
            // Auch ein uebersprungener Datensatz ist verarbeitet: der Agent
            // kann ihn nicht reparieren und muss ihn loswerden duerfen.
            $records++;

            if (!is_array($s) || !isset($s['ts']) || !is_numeric($s['ts'])) {
                $skipped++;
                continue;
            }
            // Ein Datensatz = eine Transaktion (Serveroptimierung M5): im
            // Autocommit kostete jeder Upsert einen eigenen Commit, gemessen
            // 116 ms fuer 60 Werte statt 12 ms. Bricht ein Datensatz ab, faellt
            // er ganz weg statt halb - der Agent wiederholt den Stapel, und
            // nichts ist doppelt gezaehlt. Laeuft der Aufrufer schon in einer
            // Transaktion, bleibt es bei ihr.
            $eigeneTx = !$pdo->inTransaction();
            if ($eigeneTx) {
                $pdo->beginTransaction();
            }
            try {
                self::datensatz($pdo, $s, $siteId, $now, $upLive, $upHist, $count, $histKeys, $live, $hist, $skipped);
                if ($eigeneTx) {
                    $pdo->commit();
                }
            } catch (\Throwable $e) {
                if ($eigeneTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }

        return array('live' => $live, 'hist' => $hist, 'skipped' => $skipped,
                     'records' => $records);
    }

    /** Ein Datensatz von ingest() - Zaehler per Referenz. */
    private static function datensatz(PDO $pdo, array $s, string $siteId, int $now, \PDOStatement $upLive, \PDOStatement $upHist,
                                      int &$count, array $histKeys, int &$live, int &$hist, int &$skipped): void
    {
        $ts = (int)$s['ts'];
        // Ein Zeitstempel weit ausserhalb des Plausiblen deutet auf eine
        // falsch gestellte Uhr. Er wird auf jetzt gezogen, statt die
        // Historie zu verschmutzen.
        if ($ts < $now - 86400 * 7 || $ts > $now + 3600) {
            $ts = $now;
        }
        $b = self::bucket($ts, 300);

        // Das Geraet selbst (LoxBerry oder Gateway). lb_msno setzt
        // Uebersetzung::eingang() auf die Nummer des sendenden Geraets
        // (Spec 2026-10-06-mehrere-geraete, 5.2); ohne sie 0 wie bisher.
        $lbMsno = (isset($s['lb_msno']) && is_int($s['lb_msno']) && $s['lb_msno'] >= 0) ? $s['lb_msno'] : 0;
        if (isset($s['lb']) && is_array($s['lb'])) {
            foreach ($s['lb'] as $k => $v) {
                $r = self::one($upLive, $upHist, $siteId, 'lb', $lbMsno, $k, $v, $ts, $b, $count, $histKeys);
                $live += $r[0]; $hist += $r[1]; $skipped += $r[2];
            }
        } elseif (isset($s['lb'])) {
            $skipped++;
        }

        // Miniserver
        if (isset($s['ms']) && is_array($s['ms'])) {
            foreach ($s['ms'] as $m) {
                if (!is_array($m) || !isset($m['msno']) || !is_numeric($m['msno'])) {
                    $skipped++;
                    continue;
                }
                // msno steht in einer INT-UNSIGNED-Spalte. Ausserhalb
                // ihres Bereichs (negativ oder zu gross) wirft der
                // spaetere INSERT SQLSTATE[22003], das hier nirgends
                // abgefangen wird - also wie jeden anderen kaputten
                // Eingabewert behandeln: zaehlen und ueberspringen.
                $msnoNum = $m['msno'] + 0;
                if ($msnoNum < 0 || $msnoNum > self::MSNO_MAX) {
                    $skipped++;
                    continue;
                }
                $msno = (int)$msnoNum;

                // Ruling P5: rt_ms ist eine normale Metrik im ms-Scope,
                // mkey ms_rt_ms - reachable wird hier bewusst nicht
                // ausgewertet, das erledigt Task 9 in fm_miniserver.
                if (isset($m['rt_ms']) && is_numeric($m['rt_ms'])) {
                    $r = self::one(
                        $upLive, $upHist, $siteId, 'ms', $msno,
                        'ms_rt_ms', $m['rt_ms'], $ts, $b, $count, $histKeys
                    );
                    $live += $r[0]; $hist += $r[1]; $skipped += $r[2];
                }

                if (!isset($m['v']) || !is_array($m['v'])) {
                    $skipped++;
                    continue;
                }
                foreach ($m['v'] as $k => $v) {
                    $r = self::one($upLive, $upHist, $siteId, 'ms', $msno, $k, $v, $ts, $b, $count, $histKeys);
                    $live += $r[0]; $hist += $r[1]; $skipped += $r[2];
                }

                // Nutzerwunsch 2026-09-09: ein Systemereignis, SOBALD ein
                // Wert ausserhalb der Grenzen ankommt - nicht erst, wenn
                // jemand die Uebersicht-Kachel oeffnet. $now (der Zeitpunkt
                // dieses Aufrufs), nicht $ts (der Zeitstempel der Probe,
                // bei einem nachgelieferten Spool-Eintrag in der
                // Vergangenheit) - siehe Storage::pruefeSchwellen() fuer
                // dasselbe Muster.
                // Die CPU-Auslastung zaehlt hier nicht als Einzelwert: sie wird
                // als Mittelwert der letzten sechs Stichproben mit den
                // Grenzen der Generation bewertet (mitCpuBewertung()).
                $werteMs = self::mitCpuBewertung(
                    $pdo, $siteId, $msno, $b, self::miniserverWerte($m['v']), self::mstypeVon($pdo, $siteId, $msno)
                );
                self::pruefeGeraeteSchwellen($pdo, $siteId, $msno, $werteMs, $now);
            }
        } elseif (isset($s['ms'])) {
            $skipped++;
        }
    }

    /**
     * Schwellen der Geraete-Uebersicht (Nutzerwunsch, miniserver.php) UND
     * der Alarmierung beim Ingest (pruefeGeraeteSchwellen()) - EINE Quelle
     * fuer beide. Waeren es zwei Fassungen, koennte die Kachel rot zeigen,
     * ohne dass je ein Ereignis entsteht, oder umgekehrt.
     *
     * PLATZHALTER (Stand 2026-09-09): Gelb-/Rot-Grenzen sind Arbeitswerte.
     * CPU (60/80) ist bereits Nutzervorgabe. Speicher ist noch ungeprueft.
     * Temperatur (0-100 °C, warn ab 65, Fehler ab 80) folgt DietPis eigener
     * G_OBTAIN_CPU_TEMP-Einteilung (ab 70 °C "reducing the life of your
     * device", ab 60 °C "running hot") mit etwas mehr Spielraum nach oben,
     * weil 52-53 °C am echten Miniserver bereits der normale Ruhewert ist
     * und WEIT im gruenen Bereich bleiben soll.
     *
     * 'bus' (Stand 2026-09-09, ebenfalls PLATZHALTER, unverifiziert): gilt
     * gleich fuer alle vier Bus-Fehlerzaehler (receive/frame/overrun/
     * parity) - es gibt keine offizielle Loxone-Schwelle dafuer, die Zaehler
     * laufen roh seit dem letzten Miniserver-Neustart. Ueberlegung: ueber
     * eine lange Laufzeit sind vereinzelte Fehler (elektrisches Rauschen,
     * EMV) normal, warn ab 5 markiert "im Blick behalten", fehler ab 20 ist
     * bei der ueblichen langsamen Akkumulation kaum noch Zufall. Weil die
     * Kachel nur den Momentanwert zeigt (keine Rate), bleibt das ein grober
     * Naeherungswert - siehe fm-charts.js/busPolarOption() fuer denselben
     * Vorbehalt.
     */
    const GERAETE_GRENZEN = array(
        'cpu'      => array('warn' => 60, 'fehler' => 80),
        // Gen 1 (Miniserver und Miniserver Go der ersten Generation, siehe
        // istGen1()): Atmel AT91SAM9G20 mit 400 MHz. Die CPU-Anzeige steht dort
        // auch ohne Projekt im Mittel bei 65 % (gemessen 2026-09-28, 27
        // Stichproben im 5-Minuten-Takt, Streuung ca. 25 Punkte) und springt
        // in wenigen Sekunden auf 100 %. Die Gen-2-Grenzen waeren damit
        // Dauerzustand. Ausgewertet wird wie bei Gen 2 der Mittelwert der
        // letzten sechs Stichproben (cpuMittel()).
        'cpu_gen1' => array('warn' => 85, 'fehler' => 95),
        'speicher' => array('warn' => 80, 'fehler' => 95),
        'temp'     => array('min' => 0, 'max' => 100, 'warn' => 65, 'fehler' => 80),
        // Link-Fehler: warn 25 (vorher 5), fehler 100. Nutzerwunsch
        // 2026-09-28: "Alle Link-Fehlergrenzen von 5 auf 25". Ein Gen 1
        // meldet auch ohne Busgeraete elf Receive-/Frame-Fehler, die Zaehler
        // laufen roh seit dem Neustart. Die Fehlergrenze musste mit hoch
        // (vorher 20, also unter der neuen Warngrenze); 100 haelt das alte
        // Verhaeltnis 1:4 zwischen warn und fehler.
        'bus'      => array('warn' => 25, 'fehler' => 100),
    );

    /**
     * Wie viele Stichproben die CPU-Auslastung bewerten: der Mittelwert der
     * letzten sechs (bei 5 Minuten Sammeltakt also 30 Minuten). Eine einzelne
     * Stichprobe ist zufaellig - am Gen 1 traf sie gemessen in 26 % der Faelle
     * auf eine Spitze von 80 % und mehr, ohne dass etwas los war.
     */
    const CPU_STICHPROBEN = 6;

    /**
     * Aelter als so viele Sekunden darf die aelteste der sechs Stichproben
     * nicht sein. Faellt ein Miniserver stundenlang aus, soll der Mittelwert
     * nicht Werte von vor dem Ausfall mit denen danach mischen. Sechs Stunden
     * reichen fuer Sammeltakte bis zu einer Stunde.
     */
    const CPU_FENSTER_MAX_S = 21600;

    /** Code (FM\Meldungstext) je Bezeichnung einer Geraete-Schwelle. */
    const BEZEICHNUNG_CODES = array(
        'CPU-Auslastung'  => 'wert_cpu',
        'Speicherbelegung' => 'wert_speicher',
        'CPU-Temperatur'  => 'wert_temp',
        'Receive Errors'  => 'wert_bus_receive',
        'Frame Errors'    => 'wert_bus_frame',
        'Overrun Errors'  => 'wert_bus_overrun',
        'Parity Errors'   => 'wert_bus_parity',
    );

    /** fm_event.src fuer die Geraete-Schwellen (Metrics::pruefeGeraeteSchwellen()). */
    const EVENT_SRC_CPU          = 'ms_cpu';
    const EVENT_SRC_SPEICHER     = 'ms_speicher';
    const EVENT_SRC_TEMP         = 'ms_temp';
    const EVENT_SRC_BUS_RECEIVE  = 'ms_bus_receive';
    const EVENT_SRC_BUS_FRAME    = 'ms_bus_frame';
    const EVENT_SRC_BUS_OVERRUN  = 'ms_bus_overrun';
    const EVENT_SRC_BUS_PARITY   = 'ms_bus_parity';

    /**
     * Liest CPU, Speicher-Prozent und Temperatur aus einem fm_metric_live-
     * Ausschnitt (scope 'ms', EIN Miniserver, die 'v'-Werte eines einzelnen
     * Sync-Datensatzes ODER schon aus Metrics::live()) - reine Funktion,
     * kein Datenbankzugriff. Gemeinsame Quelle fuer die Uebersicht-Kachel
     * (miniserver.php) und die Alarmierung beim Ingest (unten): beide sollen
     * exakt denselben Wert sehen, nicht zwei unabhaengig berechnete.
     *
     * Speicher-Prozent ist BELEGTER Anteil genutzt/gesamt*100, dieselbe
     * Definition wie lb_ram_used_percent (FM::Linfo::_pct() auf der
     * Agentenseite) - eine zweite, abweichende Definition fuer dieselbe
     * Sache waere eine Falle.
     *
     * Bis 2026-09-09 stand hier (gesamt-frei)/gesamt*100 mit sys_heap_free -
     * das war falsch herum. Gemessen an einem echten Gen-2-Miniserver (siehe
     * FM::Miniserver::parse_value im Agenten): die erste Zahl in
     * /jdev/sys/heaps Antwort "belegt/gesamt" ist bereits der belegte Anteil,
     * keine Subtraktion noetig. Die alte Formel lieferte den freien statt des
     * belegten Prozentsatzes - sichtbar an einer realen Anlage als 63,6 %
     * Speichernutzung auf unserer Kachel gegen 36 % in Loxones eigener
     * Systemleistung-Anzeige (100 % minus 63,6 % = 36,4 %, die Umkehrung).
     *
     * Temperatur: sys_temperature (Haupt-CPU) hat Vorrang, sys_temperature_
     * stm32 ist der Rueckfall, wenn ein Geraet nur diesen sendet
     * (Nutzerentscheidung 2026-09-09, nach Recherche zur STM32-Rolle als
     * Bus-Co-Prozessor - die Haupt-CPU-Temperatur ist die aussagekraeftigere
     * Kennzahl fuer den Gesamtzustand). temp_quelle nennt, welcher der
     * beiden es tatsaechlich war.
     *
     * Die vier Bus-Fehlerzaehler (bus_receive/frame/overrun/parity) sind
     * rohe LL-Zaehlwerte seit dem letzten Miniserver-Neustart, ohne
     * Umrechnung - anders als Speicher (Prozent) oder Temperatur-Fallback
     * gibt es hier nichts zu berechnen, nur durchzureichen.
     *
     * @return array{cpu: ?float, speicher_pct: ?float, speicher_mb: ?float, temp: ?float, temp_quelle: ?string,
     *               bus_receive: ?float, bus_frame: ?float, bus_overrun: ?float, bus_parity: ?float}
     */
    public static function miniserverWerte(array $v): array
    {
        $cpu = isset($v['sys_cpu']) && is_numeric($v['sys_cpu']) ? (float)$v['sys_cpu'] : null;

        $genutzt = isset($v['sys_heap_used'])  && is_numeric($v['sys_heap_used'])  ? (float)$v['sys_heap_used']  : null;
        $gesamt  = isset($v['sys_heap_total']) && is_numeric($v['sys_heap_total']) ? (float)$v['sys_heap_total'] : null;
        // gesamt > 0: eine 0 waere eine unmoegliche Groesse und keine Messung -
        // lieber null als eine Division durch Null oder ein unsinniger Wert
        // (dasselbe Prinzip wie FM::Linfo::_pct() auf der Agentenseite).
        $speicher = ($genutzt !== null && $gesamt !== null && $gesamt > 0)
            ? round(($genutzt / $gesamt) * 100, 1) : null;
        // MB fuer den Verlauf (Nutzerwunsch: absolut, nicht Prozent) - haengt
        // NICHT an sys_heap_total, anders als speicher_pct: sys_heap_used
        // allein reicht, ein Standort ohne den (optionalen) Gesamtwert zeigt
        // hier trotzdem etwas an. sys_heap_used kommt in kB, /1024 fuer MB.
        $speicherMb = ($genutzt !== null) ? round($genutzt / 1024, 1) : null;

        $temp = null;
        $tempQuelle = null;
        if (isset($v['sys_temperature']) && is_numeric($v['sys_temperature'])) {
            $temp = (float)$v['sys_temperature'];
            $tempQuelle = 'sys_temperature';
        } elseif (isset($v['sys_temperature_stm32']) && is_numeric($v['sys_temperature_stm32'])) {
            $temp = (float)$v['sys_temperature_stm32'];
            $tempQuelle = 'sys_temperature_stm32';
        }

        $busReceive = isset($v['bus_receiveerrors']) && is_numeric($v['bus_receiveerrors']) ? (float)$v['bus_receiveerrors'] : null;
        $busFrame   = isset($v['bus_frameerrors'])   && is_numeric($v['bus_frameerrors'])   ? (float)$v['bus_frameerrors']   : null;
        $busOverrun = isset($v['bus_overruns'])      && is_numeric($v['bus_overruns'])      ? (float)$v['bus_overruns']      : null;
        $busParity  = isset($v['bus_parityerrors'])  && is_numeric($v['bus_parityerrors'])  ? (float)$v['bus_parityerrors']  : null;

        return array(
            'cpu' => $cpu, 'speicher_pct' => $speicher, 'speicher_mb' => $speicherMb, 'temp' => $temp, 'temp_quelle' => $tempQuelle,
            'bus_receive' => $busReceive, 'bus_frame' => $busFrame, 'bus_overrun' => $busOverrun, 'bus_parity' => $busParity,
        );
    }

    /**
     * Wie miniserverWerte(), aber fuer den LoxBerry selbst (scope 'lb',
     * msno 0) - deutlich schlanker, weil es hier weder einen Heap-Gesamtwert
     * noch einen Temperatur-Rueckfall noch Bus-Fehler gibt. RAM kommt schon
     * als Prozentwert vom Agenten (FM::Linfo::_pct(), 'usedpct' auf 'RAM'),
     * keine eigene Umrechnung noetig - anders als sys_heap_used/_total beim
     * Miniserver. lb_load_1/5/15 stehen bewusst NICHT hier: die Load-Kachel
     * (drei Werte auf einmal) liest sie direkt aus $v, ohne dieselbe
     * Aufbereitung wie ein Einzelwert zu brauchen.
     *
     * @return array{cpu: ?float, ram_pct: ?float, temp: ?float}
     */
    public static function loxberryWerte(array $v): array
    {
        $cpu = isset($v['lb_cpu_usage']) && is_numeric($v['lb_cpu_usage']) ? (float)$v['lb_cpu_usage'] : null;
        $ram = isset($v['lb_ram_used_percent']) && is_numeric($v['lb_ram_used_percent']) ? (float)$v['lb_ram_used_percent'] : null;
        // Nur auf einem Raspberry/Einplatinenrechner mit Board-Sensor
        // vorhanden - auf einer VM liefert der Agent diesen Schluessel gar
        // nicht erst (FM::Linfo 'firsttemp' auf einer leeren 'Temps'-Liste).
        $temp = isset($v['lb_temp_cpu']) && is_numeric($v['lb_temp_cpu']) ? (float)$v['lb_temp_cpu'] : null;

        return array('cpu' => $cpu, 'ram_pct' => $ram, 'temp' => $temp);
    }

    /**
     * Live-Werte eines SmartFleet-Gateways (ESP32) auf msno 0, Schluessel
     * esp_* aus esp32/firmware/components/fm_agent/fm_collect.c. Fehlt ein
     * Wert, bleibt er null; belegt in Prozent nur, wenn das Gateway auch die
     * Gesamtgroesse meldet. 'lan': Betrieb am LAN-Kabel (esp_lan = 1).
     */
    public static function gatewayWerte(array $v): array
    {
        $zahl = function (string $k) use ($v): ?float {
            return (isset($v[$k]) && is_numeric($v[$k])) ? (float)$v[$k] : null;
        };
        $belegt = function (?float $frei, ?float $gesamt): ?float {
            return ($frei !== null && $gesamt !== null && $gesamt > 0)
                ? round(max(0.0, min(100.0, ($gesamt - $frei) / $gesamt * 100)), 1) : null;
        };
        $w = array(
            'heap_frei'    => $zahl('esp_heap_free'),
            'heap_min'     => $zahl('esp_heap_min'),
            'heap_gesamt'  => $zahl('esp_heap_total'),
            'psram_frei'   => $zahl('esp_psram_free'),
            'psram_gesamt' => $zahl('esp_psram_total'),
            'rssi'         => $zahl('esp_rssi'),
            'temp'         => $zahl('esp_temp'),
            'lan'          => $zahl('esp_lan') === 1.0,
        );
        $w['heap_pct']  = $belegt($w['heap_frei'], $w['heap_gesamt']);
        $w['psram_pct'] = $belegt($w['psram_frei'], $w['psram_gesamt']);
        return $w;
    }

    /**
     * Die drei Load-Durchschnitte (1/5/15 Minuten) fuer die vierte Kachel
     * der LoxBerry-Uebersicht (ersetzt dort die Bus-Fehler-Kachel des
     * Miniservers, die es beim LoxBerry nicht gibt) - eigene, kleine
     * Funktion statt Teil von loxberryWerte(): drei zusammengehoerige Werte
     * fuer EIN Diagramm, keine einzelnen Kennzahlen wie cpu/ram_pct/temp.
     *
     * @return ?array{0: float, 1: float, 2: float} null, wenn auch nur einer
     *   der drei fehlt - dieselbe "kein erfundener Wert"-Regel wie bei den
     *   vier Bus-Fehlerzaehlern des Miniservers (ms_uebersicht_bus_werte()).
     */
    public static function loxberryLoadWerte(array $v): ?array
    {
        if (!isset($v['lb_load_1'], $v['lb_load_5'], $v['lb_load_15'])
            || !is_numeric($v['lb_load_1']) || !is_numeric($v['lb_load_5']) || !is_numeric($v['lb_load_15'])) {
            return null;
        }
        return array((float)$v['lb_load_1'], (float)$v['lb_load_5'], (float)$v['lb_load_15']);
    }

    /**
     * Prueft CPU/Speicher/Temperatur EINES Miniservers gegen GERAETE_GRENZEN
     * und legt bei Bedarf ein Systemereignis ab (Nutzerwunsch: "das Event
     * muss beim Eintreffen von Daten ausgeloest werden, nicht erst wenn das
     * Diagramm angezeigt wird") - aufgerufen aus ingest(), fuer JEDEN
     * Miniserver-Datensatz, nicht nur beim Anzeigen der Uebersicht.
     *
     * Drosselung uebernimmt der bestehende Dedup-Schluessel von fm_event
     * (site_id,bucket,sev,src,msno,msg) - eine identische Meldung im
     * selben Stunden-Eimer zaehlt nur den Zaehler hoch, siehe Events::note()
     * und (dasselbe Muster) Storage::pruefeSchwellen().
     *
     * WICHTIG, gemessen: der Meldungstext nennt die ueberschrittene SCHWELLE,
     * NICHT den schwankenden Live-Messwert. msg ist Teil des Dedup-
     * Schluessels - ein Text mit dem exakten Messwert waere bei jedem Poll
     * (CPU aendert sich staendig) eine ANDERE Zeichenkette und erzeugte trotz
     * gleicher Zone jedes Mal eine neue fm_event-Zeile statt eine hochzuzaehlen.
     * Storage::pruefeSchwellen() darf den Live-Wert in den Text schreiben,
     * weil sich die Belegung typischerweise nicht bei jedem Aufruf aendert -
     * bei einer Kennzahl, die effektiv bei jedem Poll einen neuen Wert hat,
     * ist das die falsche Wahl.
     *
     * Kein Ereignis, wenn der Wert unbekannt ist (null) - eine fehlende
     * Messung ist kein Grenzwertverstoss.
     */
    public static function pruefeGeraeteSchwellen(PDO $pdo, string $siteId, int $msno, array $werte, int $now): void
    {
        if ($werte['cpu'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_CPU, $werte['cpu'],
                isset($werte['cpu_grenzen']) ? $werte['cpu_grenzen'] : self::GERAETE_GRENZEN['cpu'], 'CPU-Auslastung', '%', $now
            );
        }
        if ($werte['speicher_pct'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_SPEICHER, $werte['speicher_pct'], self::GERAETE_GRENZEN['speicher'], 'Speicherbelegung', '%', $now
            );
        }
        if ($werte['temp'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_TEMP, $werte['temp'], self::GERAETE_GRENZEN['temp'], 'CPU-Temperatur', ' °C', $now
            );
        }
        // Vier unabhaengige Pruefungen, dieselbe Grenze (GERAETE_GRENZEN['bus']) -
        // Begruendung fuer "alle vier gleich" steht dort. Bezeichnung bewusst
        // englisch (Nutzerentscheidung): "Frame" meint den Bus-Frame, eine
        // deutsche Uebersetzung waere irrefuehrend (Bilderrahmen) - und eine
        // gemischte Uebersetzung (drei deutsch, eine englisch) waere inkonsistent.
        if ($werte['bus_receive'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_BUS_RECEIVE, $werte['bus_receive'], self::GERAETE_GRENZEN['bus'], 'Receive Errors', '', $now
            );
        }
        if ($werte['bus_frame'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_BUS_FRAME, $werte['bus_frame'], self::GERAETE_GRENZEN['bus'], 'Frame Errors', '', $now
            );
        }
        if ($werte['bus_overrun'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_BUS_OVERRUN, $werte['bus_overrun'], self::GERAETE_GRENZEN['bus'], 'Overrun Errors', '', $now
            );
        }
        if ($werte['bus_parity'] !== null) {
            self::pruefeEinzelneSchwelle(
                $pdo, $siteId, $msno, self::EVENT_SRC_BUS_PARITY, $werte['bus_parity'], self::GERAETE_GRENZEN['bus'], 'Parity Errors', '', $now
            );
        }
    }

    private static function pruefeEinzelneSchwelle(
        PDO $pdo, string $siteId, int $msno, string $src, float $wert, array $grenzen, string $bezeichnung, string $einheit, int $now
    ): void {
        // Code (FM\Meldungstext): die Bezeichnung als eigener Code, damit
        // sie in der Sprache des Betrachters erscheint.
        $bez = isset(self::BEZEICHNUNG_CODES[$bezeichnung])
            ? array('code' => self::BEZEICHNUNG_CODES[$bezeichnung]) : $bezeichnung;
        if ($wert >= $grenzen['fehler']) {
            $text = $bezeichnung . ' mindestens ' . $grenzen['fehler'] . $einheit . ' erreicht.';
            Events::note($pdo, $siteId, 'error', $src, $text, $now, $msno, 'schwelle_erreicht',
                array($bez, (string)$grenzen['fehler'], $einheit));
        } elseif ($wert >= $grenzen['warn']) {
            $text = $bezeichnung . ' mindestens ' . $grenzen['warn'] . $einheit . ' erreicht.';
            Events::note($pdo, $siteId, 'warn', $src, $text, $now, $msno, 'schwelle_erreicht',
                array($bez, (string)$grenzen['warn'], $einheit));
        }
    }

    /**
     * Gehoert dieser Miniserver zur ersten Generation? Loxone beschreibt
     * msInfo.miniserverType (Strukturdatei): 0 = Miniserver (Gen 1),
     * 1 = Miniserver Go (Gen 1), 2 = Miniserver (Gen 2), 3 = Miniserver Go
     * (Gen 2), 4 = Miniserver Compact. Der Go der ersten Generation hat
     * dieselbe Hardware wie der Miniserver, deshalb gelten fuer beide
     * dieselben Grenzen. Alles andere - auch ein noch unbekannter Typ - zaehlt
     * als Gen 2.
     *
     * @param mixed $mstype fm_miniserver.mstype (Text, vom Agenten aus miniserverType)
     */
    public static function istGen1($mstype): bool
    {
        return is_scalar($mstype) && in_array(trim((string)$mstype), array('0', '1'), true);
    }

    /** Die CPU-Grenzen (warn/fehler) fuer diesen Miniservertyp. */
    public static function cpuGrenzen($mstype): array
    {
        return self::istGen1($mstype) ? self::GERAETE_GRENZEN['cpu_gen1'] : self::GERAETE_GRENZEN['cpu'];
    }

    /** Der Typ eines Miniservers aus fm_miniserver, '' wenn noch nicht bekannt. */
    public static function mstypeVon(PDO $pdo, string $siteId, int $msno): string
    {
        $st = $pdo->prepare('SELECT mstype FROM fm_miniserver WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $v = $st->fetchColumn();
        return $v === false || $v === null ? '' : (string)$v;
    }

    /**
     * Mittelwert der letzten CPU_STICHPROBEN Stichproben von sys_cpu, die bis
     * einschliesslich des Eimers $bucket (Stufe 300 s) vorliegen - oder null,
     * wenn es weniger als sechs gibt oder die aelteste mehr als
     * CPU_FENSTER_MAX_S zurueckliegt. Die Werte kommen aus fm_metric_hist,
     * jeder Eimer zaehlt einmal (sein eigener Durchschnitt).
     *
     * Ohne volle sechs Stichproben gibt es keine Bewertung - ein neuer
     * Standort bekommt seine erste CPU-Meldung fruehestens nach einer halben
     * Stunde. Das setzt voraus, dass sys_cpu in der Historie steht (Vorgabe
     * in HIST_KEYS); hat ein Standort es per hist_keys abgewaehlt, gibt es
     * keine CPU-Meldung.
     */
    public static function cpuMittel(PDO $pdo, string $siteId, int $msno, int $bucket): ?float
    {
        $st = $pdo->prepare(
            'SELECT bucket, vsum, n FROM fm_metric_hist '
            . "WHERE site_id = ? AND scope = 'ms' AND msno = ? AND mkey = 'sys_cpu' AND step = 300 "
            . 'AND bucket <= ? AND bucket > ? ORDER BY bucket DESC LIMIT ' . (int)self::CPU_STICHPROBEN
        );
        $st->execute(array($siteId, $msno, $bucket, $bucket - self::CPU_FENSTER_MAX_S));
        $summe = 0.0;
        $anzahl = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $n = (int)$row['n'];
            if ($n <= 0) {
                continue;
            }
            $summe += (float)$row['vsum'] / $n;
            $anzahl++;
        }
        return $anzahl === self::CPU_STICHPROBEN ? round($summe / $anzahl, 1) : null;
    }

    /**
     * Setzt in den Werten eines Miniservers die CPU-Bewertung: 'cpu' wird zum
     * Mittelwert der letzten sechs Stichproben (null, solange es keine sechs
     * gibt), 'cpu_grenzen' sind die Grenzen der Generation. Die Bewertung
     * gilt fuer die Ereignisse UND - ueber dieselbe Funktion - fuer die
     * Farbe der Kacheln, damit eine Kachel nie rot zeigt, ohne dass eine
     * Meldung entsteht.
     *
     * @param array $werte aus miniserverWerte()
     */
    public static function mitCpuBewertung(PDO $pdo, string $siteId, int $msno, int $bucket, array $werte, string $mstype): array
    {
        $werte['cpu_grenzen'] = self::cpuGrenzen($mstype);
        $werte['cpu'] = $werte['cpu'] === null ? null : self::cpuMittel($pdo, $siteId, $msno, $bucket);
        return $werte;
    }

    /**
     * Wie viele Einzelwerte ein Datensatz hoechstens beisteuert - dieselbe
     * Zaehlweise wie FM::Sync::count_values auf der Agentenseite: die
     * LoxBerry-Schluessel, je Miniserver dessen 'v'-Schluessel und rt_ms.
     *
     * Eine Obergrenze genuegt: Unbrauchbares wird spaeter uebersprungen und
     * nicht gezaehlt, die Schaetzung liegt dann also zu hoch. Zu hoch heisst
     * "hoert eher auf", und das ist die sichere Richtung.
     */
    private static function countValues($s): int
    {
        if (!is_array($s)) {
            return 0;
        }
        $n = 0;
        if (isset($s['lb']) && is_array($s['lb'])) {
            $n += count($s['lb']);
        }
        if (isset($s['ms']) && is_array($s['ms'])) {
            foreach ($s['ms'] as $m) {
                if (!is_array($m)) {
                    continue;
                }
                if (isset($m['rt_ms'])) {
                    $n++;
                }
                if (isset($m['v']) && is_array($m['v'])) {
                    $n += count($m['v']);
                }
            }
        }
        return $n;
    }

    /** @return array [live, hist, skipped] */
    private static function one($upLive, $upHist, string $siteId, string $scope, int $msno,
                                $k, $v, int $ts, int $b, int &$count, array $histKeys): array
    {
        if (!is_string($k) || $k === '' || strlen($k) > self::KEY_MAX
            || preg_match('/[^a-z0-9_]/', $k)) {
            return array(0, 0, 1);
        }
        if (!is_numeric($v)) {
            return array(0, 0, 1);
        }
        $val = (float)$v;
        if (!is_finite($val)) {
            return array(0, 0, 1);
        }
        $count++;

        $upLive->execute(array($siteId, $scope, $msno, $k, $val, $ts));
        $h = 0;
        if (isset($histKeys[$k])) {
            $upHist->execute(array($siteId, $scope, $msno, $k, 300, $b, $val, $val, $val));
            $h = 1;
        }
        return array(1, $h, 0);
    }

    /** Live-Stand eines Standorts, gruppiert nach Bereich und Miniserver. */
    public static function live(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare(
            'SELECT scope, msno, mkey, val, ts FROM fm_metric_live WHERE site_id = ?'
        );
        $st->execute(array($siteId));
        $out = array('lb' => array(), 'ms' => array());
        foreach ($st->fetchAll() as $r) {
            $scope = $r['scope'] === 'ms' ? 'ms' : 'lb';
            $msno  = (int)$r['msno'];
            if (!isset($out[$scope][$msno])) {
                $out[$scope][$msno] = array();
            }
            $out[$scope][$msno][$r['mkey']] = $r['val'];
        }
        return $out;
    }

    /**
     * Liest eine Zeitreihe EINER Metrik EINES Geraets aus fm_metric_hist,
     * aufsteigend sortiert. Fuer die Verlaufsdiagramme (miniserver.php,
     * systemchart.php) - nicht fuer die Live-Kacheln, die lesen
     * weiterhin live().
     *
     * Verdichtungswert je Eimer ist der MITTELWERT (vsum/n) - fuer stetige
     * Groessen wie CPU, Temperatur oder Speicher die naheliegende Lesart
     * eines Verlaufs. vmin/vmax kommen bewusst nicht mit: kein aktueller
     * Aufrufer braucht sie, und ein drittes Feld je Punkt waere Ballast.
     *
     * $step muss einer der Schluessel aus RETENTION sein (300 oder 3600) -
     * ein anderer Wert liefert schlicht keine Zeilen, weil kein Datensatz
     * mit diesem step existiert. Kein eigener Validierungsfehler: dieselbe
     * "leer statt Fehler"-Haltung wie beim Rest dieser Klasse.
     *
     * n <= 0 kommt in der Praxis nicht vor (jeder Eimer entsteht aus
     * mindestens einem Messwert) - trotzdem uebersprungen statt durch Null
     * zu teilen, falls doch einmal eine kaputte Zeile in der Tabelle steht.
     *
     * $scope ist 'ms' (Vorgabe, ein Miniserver) oder 'lb' (der LoxBerry
     * selbst, immer mit $msno = 0) - bis 2026-09-18 stand hier 'ms' fest
     * verdrahtet im SQL, ein echter Fund beim Bau der LoxBerry-Uebersicht:
     * ohne den Parameter kam fuer scope='lb' NIE eine Zeile zurueck, egal
     * wie viel Historie der Agent schon gesammelt hatte.
     *
     * $max > 0 begrenzt die Punktzahl (Dashboard-Kachel): Dann fasst SQL je
     * w Sekunden zusammen, der neueste Eimer bleibt ein eigener Punkt - wie
     * Chart::historie(). Alte Tage liest sie dann aus den Stundenwerten
     * (stundenTeil()).
     *
     * @return array<int,array{bucket:int,wert:float}>
     */
    public static function historie(
        PDO $pdo, string $siteId, int $msno, string $mkey, int $step, int $von, int $bis, string $scope = 'ms', int $max = 0
    ): array
    {
        $wo  = 'WHERE site_id = ? AND scope = ? AND msno = ? AND mkey = ? AND step = ? AND bucket BETWEEN ? AND ? ';
        $arg = array($siteId, $scope, $msno, $mkey, $step, $von, $bis);
        $eimer = $step > 0 ? intdiv(max(0, $bis - $von), $step) + 1 : 0;
        if ($max > 0 && $eimer > $max) {
            $w  = $step * (int)ceil($eimer / max(1, $max - 2));
            $rand = $pdo->prepare('SELECT MIN(bucket) AS a, MAX(bucket) AS z FROM fm_metric_hist ' . $wo);
            $rand->execute($arg);
            $detail = $rand->fetch(PDO::FETCH_ASSOC);
            $rand->closeCursor();
            $letzter = (int)$detail['z'];
            if ($step === 300 && $w >= self::STUNDEN_AB && $detail['a'] !== null) {
                $rand->execute(array($siteId, $scope, $msno, $mkey, 3600, $von - $von % 3600, $bis));
                $stunde = $rand->fetch(PDO::FETCH_ASSOC);
                $rand->closeCursor();
                $teil = $stunde['a'] === null ? null
                    : self::stundenTeil((int)$stunde['a'], (int)$stunde['z'], (int)$detail['a'], $letzter, $von, $bis);
                if ($teil !== null) {
                    $w   = 3600 * (int)ceil($w / 3600);
                    $wo  = 'WHERE site_id = ? AND scope = ? AND msno = ? AND mkey = ? AND ((step = 3600 AND bucket >= ? AND bucket < ?) '
                        . 'OR (step = 300 AND bucket >= ? AND bucket < ?) OR (step = 300 AND bucket BETWEEN ? AND ?)) ';
                    $arg = array($siteId, $scope, $msno, $mkey, $teil[0], $teil[1], $von, $teil[0], $teil[1], $bis);
                }
            }
            $st = $pdo->prepare(
                'SELECT MIN(bucket) AS b, SUM(vsum) AS s, SUM(n) AS z FROM fm_metric_hist ' . $wo
                . 'GROUP BY (bucket = ' . $letzter . '), (bucket DIV ' . $w . ') ORDER BY b ASC'
            );
        } else {
            $st = $pdo->prepare('SELECT bucket AS b, vsum AS s, n AS z FROM fm_metric_hist ' . $wo . 'ORDER BY bucket ASC');
        }
        $st->execute($arg);
        $out = array();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $n = (int)$row['z'];
            if ($n <= 0) {
                continue;
            }
            $out[] = array('bucket' => (int)$row['b'], 'wert' => (float)$row['s'] / $n);
        }
        return $out;
    }

    /**
     * Ab dieser Gruppenbreite liest historie() alte Tage aus den Stundenwerten.
     * Die Breite wird dafuer auf volle Stunden aufgerundet; ab vier Stunden macht
     * das hoechstens ein Viertel aus, darunter saehe man es.
     */
    const STUNDEN_AB = 4 * 3600;

    /**
     * Der Teil [a, b) eines Fensters von 5-Minuten-Werten, fuer den die
     * Stundenwerte genuegen - gefragt nur ab STUNDEN_AB. Summe, Anzahl und Maximum einer Stunde sind dieselben,
     * es ist ein Zwoelftel der Zeilen: Ohne Frist sind es sonst 105 000 je Jahr
     * und Kachel. Heute, gestern und der neueste Messwert bleiben
     * 5-Minuten-Werte, dort kann eine Stunde noch unfertig sein.
     *
     * @return array{0:int,1:int}|null null, wenn die Stundenwerte weniger weit
     *         zurueckreichen als die 5-Minuten-Werte oder nichts zu holen ist
     */
    public static function stundenTeil(int $ersteStunde, int $letzteStunde, int $ersterWert, int $letzterWert, int $von, int $bis): ?array
    {
        if ($ersteStunde > $ersterWert) {
            return null;
        }
        $a = 3600 * (int)ceil($von / 3600);
        $b = min($bis - $bis % 86400 - 86400, $letzteStunde + 3600, $letzterWert - $letzterWert % 3600);
        return $b > $a ? array($a, $b) : null;
    }

    /**
     * Aeltester Eimer ueber mehrere Kennzahlen eines Geraets, null ohne Werte.
     *
     * @param string[] $mkeys
     */
    public static function aeltester(PDO $pdo, string $siteId, string $scope, int $msno, array $mkeys, int $step): ?int
    {
        $aus = null;
        $st = $pdo->prepare('SELECT MIN(bucket) FROM fm_metric_hist WHERE site_id = ? AND scope = ? AND msno = ? AND mkey = ? AND step = ?');
        foreach ($mkeys as $mkey) {
            $st->execute(array($siteId, $scope, $msno, $mkey, $step));
            $b = $st->fetchColumn();
            $st->closeCursor();
            if ($b !== null && $b !== false && ($aus === null || (int)$b < $aus)) {
                $aus = (int)$b;
            }
        }
        return $aus;
    }

    /**
     * Verdichtet abgeschlossene Zeitraeume in die naechstgroebere Stufe.
     *
     * Nur ABGESCHLOSSENE: ein 5-Minuten-Eimer wird erst zur Stunde
     * zusammengefasst, wenn diese Stunde vorbei ist. Sonst entstuende ein
     * halber Stundenwert, der spaeter falsch bliebe.
     *
     * Die Frist ist Pflicht, nicht Kosmetik: die Funktion laeuft im Poll eines
     * Agents mit, und auf Shared Hosting gilt max_execution_time 30 s.
     *
     * Standortuebergreifend und unabhaengig von jeder Standort-Konfiguration:
     * rollup() verdichtet nur, was bereits in fm_metric_hist liegt - welche
     * Metriken das sind, hat schon ingest() ueber histKeysFor() entschieden.
     *
     * Fix-Runde 1, Ruling P9 (Critical 1): zwei gleichzeitige Polls lasen
     * frueher dieselben Feineimer, addierten beide in denselben Grobeimer und
     * loeschten beide die Feineimer - gemessen: aus einem Soll von n=200
     * wurde n=800. Deshalb jetzt zuerst eine nicht wartende Advisory-Sperre
     * (siehe tryLock()): bekommt dieser Poll sie nicht, macht gerade ein
     * anderer dieselbe Arbeit, und dieser Aufruf gibt sofort und
     * kommentarlos auf. Und je Zeile INSERT+UPDATE in einer Transaktion,
     * damit ein harter Abbruch (max_execution_time, Verbindungsabbruch)
     * zwischen den beiden nichts verdoppelt - MySQL rollt eine offene
     * Transaktion beim Verbindungsende von selbst zurueck.
     *
     * Fix-Runde 3 (Nutzerfund 2026-09-09, ueber die neuen Verlaufsdiagramme
     * entdeckt): bis hierhin wurde die 5-Minuten-Zeile beim Verdichten sofort
     * GELOESCHT - "1 Tag fein" aus dem RETENTION-Klassenkommentar war damit
     * nie erreichbar, denn eine Zeile ueberlebte hoechstens bis zum Ende
     * ihrer eigenen Stunde (0-59 Minuten), nie ein rollierendes 24-Stunden-
     * Fenster. Die Spalte fm_metric_hist.verdichtet (Migration 025) ersetzt
     * die Loeschung durch eine Markierung - rollup() liest nur noch
     * unverdichtete Zeilen (verdichtet=0) und setzt sie danach auf 1, statt
     * sie zu entfernen. Das Entfernen selbst bleibt ALLEIN Aufgabe von
     * prune() anhand der eigenen Retention der Stufe (RETENTION[300] =
     * 86400 s) - unabhaengig vom Verdichtungsstand. Der erste Tag Historie
     * kostet dadurch tatsaechlich den doppelten Speicher (fein UND grob
     * gleichzeitig vorhanden) - genau die Kalkulation, mit der Spec 6.3
     * urspruenglich gerechnet hatte.
     *
     * Bewusste Grenze: ein Sample, das erst eintrifft, NACHDEM sein Eimer
     * bereits verdichtet wurde (verdichtet=1), aktualisiert ueber ingest()
     * weiterhin die 5-Minuten-Zeile (vsum/n wachsen), OHNE dass verdichtet
     * zurueckgesetzt wird - der Zuwachs erreicht die Stunden-Stufe dann
     * nicht mehr rueckwirkend. Ein Zuruecksetzen auf verdichtet=0 wuerde die
     * Zeile beim naechsten rollup()-Lauf ein zweites Mal EINRECHNEN (vsum/n
     * addieren sich, ohne den ersten Beitrag abzuziehen) und den Stunden-
     * wert nach oben verfaelschen - das waere schlimmer als der seltene,
     * kleine Verlust eines sehr spaet eintreffenden Werts in der groben
     * Stufe. Setzt einen Agenten voraus, der laenger als eine Stunde
     * rueckwirkend nachliefert - in der Praxis selten.
     *
     * @return array rolled, done, locked
     */
    public static function rollup(PDO $pdo, int $now, float $deadline): array
    {
        $lock = self::bgLockName($pdo);
        if (!self::tryLock($pdo, $lock)) {
            // Fix-Runde 2, Kleinigkeit: "done" heisst "nichts blieb liegen",
            // nicht "wir haben aufgegeben". Ohne die Sperre wurde nichts
            // erledigt - false ist die ehrliche Auskunft.
            return array('rolled' => 0, 'done' => false, 'locked' => false);
        }
        try {
            $rolled = 0;
            foreach (self::STEPS as $from => $to) {
                if (microtime(true) >= $deadline) {
                    return array('rolled' => $rolled, 'done' => false, 'locked' => true);
                }
                // Grenze: alles, was vor dem aktuell laufenden groben Eimer liegt.
                $grenze = self::bucket($now, $to);

                // Mengenweise je grobem Eimer (Serveroptimierung M25), wie
                // Chart::rollup: die aelteste offene Stunde fuer alle Reihen in
                // einer Transaktion statt eine Zeile je Commit.
                $aelteste = $pdo->prepare(
                    'SELECT bucket FROM fm_metric_hist WHERE step = ? AND verdichtet = 0 AND bucket < ? ORDER BY bucket ASC LIMIT 1'
                );
                $summe = $pdo->prepare(
                    'INSERT INTO fm_metric_hist (site_id,scope,msno,mkey,step,bucket,vmin,vmax,vsum,n) '
                    . 'SELECT site_id, scope, msno, mkey, ?, ?, MIN(vmin), MAX(vmax), SUM(vsum), SUM(n) FROM fm_metric_hist '
                    . 'WHERE step = ? AND verdichtet = 0 AND bucket >= ? AND bucket < ? GROUP BY site_id, scope, msno, mkey '
                    . 'ON DUPLICATE KEY UPDATE '
                    . 'vmin = LEAST(vmin, VALUES(vmin)), vmax = GREATEST(vmax, VALUES(vmax)), '
                    . 'vsum = vsum + VALUES(vsum), n = n + VALUES(n)'
                );
                $markiere = $pdo->prepare(
                    'UPDATE fm_metric_hist SET verdichtet = 1 WHERE step = ? AND verdichtet = 0 AND bucket >= ? AND bucket < ?'
                );
                while (true) {
                    $aelteste->execute(array($from, $grenze));
                    $b = $aelteste->fetchColumn();
                    $aelteste->closeCursor();
                    if ($b === false) {
                        break;
                    }
                    $ziel = self::bucket((int)$b, $to);
                    $pdo->beginTransaction();
                    try {
                        $summe->execute(array($to, $ziel, $from, $ziel, $ziel + $to));
                        $markiere->execute(array($from, $ziel, $ziel + $to));
                        $rolled += $markiere->rowCount();
                        $pdo->commit();
                    } catch (\Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        throw $e;
                    }
                    if (microtime(true) >= $deadline) {
                        return array('rolled' => $rolled, 'done' => false, 'locked' => true);
                    }
                }
            }
            return array('rolled' => $rolled, 'done' => true, 'locked' => true);
        } finally {
            self::unlock($pdo, $lock);
        }
    }

    /**
     * Entfernt, was seine Aufbewahrungsfrist ueberschritten hat.
     *
     * Ruling P8: laeuft je Standort statt global - jeder Standort kann seine
     * eigene Retention in fm_site_config hinterlegt haben (retentionFor()
     * validiert und faellt sonst auf RETENTION zurueck). Bei den rund 20
     * Standorten, mit denen die Spec rechnet, ist die zusaetzliche Schleife
     * unerheblich, und die Frist begrenzt die Arbeit ohnehin.
     *
     * Fix-Runde 1, Ruling P9: dieselbe nicht wartende Sperre wie rollup() -
     * beide zaehlen als "die Hintergrundarbeit". Und ein Rundlauf statt einer
     * festen alphabetischen Reihenfolge: der zuletzt bearbeitete Standort
     * steht in fm_meta (META_PRUNE_CURSOR), der naechste Poll faengt dahinter
     * an. Ohne das haelt ein Standort mit grossem Rueckstand alle
     * alphabetisch folgenden dauerhaft von ihrer Retention fern.
     *
     * Fix-Runde 2: der Rundlauf-Cursor wurde erst NACH der Arbeit an einem
     * Standort fortgeschrieben. Lief das Budget ab, WAEHREND noch am ersten
     * Standort gearbeitet wurde (bei genuegend Rueckstand der Normalfall,
     * nicht die Ausnahme), blieb der Cursor auf '' stehen - der naechste
     * Poll fing wieder ganz vorne an. Gemessen mit einem Standort mit
     * grossem Rueckstand und zwei kleinen: die beiden kleinen wurden nie
     * erreicht. Deshalb jetzt: der Cursor rueckt auf den Standort vor, BEVOR
     * dessen Arbeit beginnt - nicht erst, wenn sie fertig ist oder das
     * Budget dabei ausgeht. Ein Standort mit grossem Rueckstand bekommt pro
     * Runde nur ein Stueck abgearbeitet, aber der naechste Poll faengt hinter
     * ihm an und gibt den folgenden Standorten ihre Runde - Fairness vor
     * Durchsatz. Ueber genuegend Runden wird auch der grosse Standort fertig,
     * weil der Rundlauf irgendwann wieder bei ihm ankommt.
     *
     * $cfgFallback: die komplette config.php-Struktur, fuer retentionFor()s
     * locked()-Pruefung - Vorgabe array() (kein Standort ist dann gesperrt),
     * damit bestehende Aufrufer/Tests ohne Aenderung weiterlaufen.
     *
     * @return array deleted, done, locked
     */
    public static function prune(PDO $pdo, int $now, float $deadline, array $cfgFallback = array()): array
    {
        $lock = self::bgLockName($pdo);
        if (!self::tryLock($pdo, $lock)) {
            return array('deleted' => 0, 'done' => false, 'locked' => false);
        }
        try {
            $deleted = 0;
            $store = new Store($pdo);
            $sites = $pdo->query('SELECT DISTINCT site_id FROM fm_metric_hist ORDER BY site_id')
                         ->fetchAll(PDO::FETCH_COLUMN);
            $sites = self::rotateSites($sites, (Meta::get($pdo, self::META_PRUNE_CURSOR) ?? ''));

            foreach ($sites as $siteId) {
                if (microtime(true) >= $deadline) {
                    return array('deleted' => $deleted, 'done' => false, 'locked' => true);
                }
                // Cursor VOR der Arbeit an diesem Standort vorruecken - siehe
                // Klassenkommentar oben. Ein Fristabbruch mitten in diesem
                // Standort (unten) hinterlaesst den Cursor trotzdem hier.
                Meta::set($pdo, self::META_PRUNE_CURSOR, $siteId);

                $retention = self::retentionFor($store->config($siteId), $cfgFallback);
                foreach ($retention as $step => $ttl) {
                    if ($ttl === null) {
                        continue;   // unbegrenzt
                    }
                    if (microtime(true) >= $deadline) {
                        return array('deleted' => $deleted, 'done' => false, 'locked' => true);
                    }
                    $st = $pdo->prepare(
                        'DELETE FROM fm_metric_hist WHERE site_id = ? AND step = ? AND bucket < ? LIMIT 1000'
                    );
                    $st->execute(array($siteId, $step, $now - $ttl));
                    $deleted += $st->rowCount();
                }

                if (microtime(true) >= $deadline) {
                    return array('deleted' => $deleted, 'done' => false, 'locked' => true);
                }
                // Nutzerwunsch 2026-09-06: die dritte Stufe (86400, Tages-
                // verdichtung) ist ersatzlos entfallen (siehe RETENTION-
                // Klassenkommentar) - eine Zeile mit einem Schritt, der in
                // $retention gar nicht mehr vorkommt (heute nur noch 86400,
                // aus einer aelteren Installation oder einem frueheren
                // STEPS-Stand), wuerde von der Schleife oben NIE mehr
                // beruehrt und bliebe fuer immer liegen. Diese Sicherung
                // entfernt sie trotzdem, unabhaengig vom Alter - fuer einen
                // Schritt ohne Retention-Eintrag gibt es keine Regel, unter
                // der er aufbewahrt werden sollte.
                $bekannteSteps = array_keys($retention);
                $platzhalter = implode(',', array_fill(0, count($bekannteSteps), '?'));
                $stVerwaist = $pdo->prepare(
                    "DELETE FROM fm_metric_hist WHERE site_id = ? AND step NOT IN ($platzhalter) LIMIT 1000"
                );
                $stVerwaist->execute(array_merge(array($siteId), $bekannteSteps));
                $deleted += $stVerwaist->rowCount();
            }
            return array('deleted' => $deleted, 'done' => true, 'locked' => true);
        } finally {
            self::unlock($pdo, $lock);
        }
    }

    /**
     * Dreht die Standortliste so, dass sie direkt HINTER dem Cursor beginnt
     * (Rundlauf). Kein Standort mit dem Cursor gefunden oder Cursor leer:
     * von vorne, wie bisher.
     */
    private static function rotateSites(array $sites, string $cursor): array
    {
        if ($cursor === '' || count($sites) === 0) {
            return $sites;
        }
        $idx = 0;
        foreach ($sites as $i => $siteId) {
            if ($siteId > $cursor) {
                $idx = $i;
                return array_merge(array_slice($sites, $idx), array_slice($sites, 0, $idx));
            }
        }
        // Kein Standort mehr hinter dem Cursor - Rundlauf von vorne.
        return $sites;
    }
}
