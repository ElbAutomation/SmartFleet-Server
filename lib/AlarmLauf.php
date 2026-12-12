<?php
// Alarmmanagement: der Alarmlauf (Spec 5). Laeuft hoechstens einmal je
// Minute im Riegel von Api\Sync, fuer die ganze Flotte in einem Zug.
//
// Jede Quelle wird mit EINER Sammelabfrage gelesen, nicht je Regel:
// Verbindungen aus Ui\Fleet::rows() und fm_miniserver, Kennzahlen aus
// fm_metric_live, Bausteinausgaenge aus fm_chart_sel/fm_chart_wert, neue und
// wiederkehrende Meldungen aus fm_event ueber seen_at seit dem letzten Lauf.
// Die Zustandsuebergaenge selbst stehen rein in AlarmLogik.
//
// Zustandszeilen werden nur geschrieben, wenn sich etwas aendert - bei 20
// Standorten mit je 25 Regeln waeren es sonst Tausende Schreibzugriffe je
// Minute fuer "nichts passiert".
//
// Der Riegel sitzt VOR dem Versand: gemeldet_at steht in der Zustandszeile,
// bevor AlarmVersand eine Mail verschickt (Spec 5.6).
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/AlarmLogik.php';
require_once __DIR__ . '/AlarmRegel.php';
require_once __DIR__ . '/AlarmPruefung.php';
require_once __DIR__ . '/Events.php';
require_once __DIR__ . '/Metrics.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Systemmetriken.php';
require_once __DIR__ . '/Chart.php';
require_once __DIR__ . '/Ui/Fleet.php';

final class AlarmLauf
{
    const META_CURSOR     = 'alarm_event_cursor';
    const META_AUFRAEUMEN = 'alarm_aufraeumen_at';
    /** Eigener Zeitstempel: setzte verwaisteAufraeumen() den obigen, liefe meldungszustaendeAufraeumen() danach nie. */
    const META_VERWAIST = 'alarm_verwaist_at';
    const AUFRAEUMEN_S    = 3600;

    /**
     * Festes Kennzeichen der Miniserver-Systemmeldungen (agent/lib/FM/
     * Collect.pm, ms_message_events()): aktiv (nok) bzw. behoben (ok). Die
     * Erholung traegt denselben Titel wie die Meldung.
     */
    const SRC_MELDUNG_NOK = 'ms_message';
    const SRC_MELDUNG_OK  = 'ms_message_ok';

    /** Rueckgriff des Meldungs-Cursors, siehe laufen(). */
    const UEBERLAPPUNG_S  = 5;

    /** Harte Grenze je Lauf; bricht zwischen zwei Standorten ab (Zeitscheibe 10 s). */
    const BUDGET_S = 8.0;

    /** Standort, bei dem ein abgebrochener Lauf weitermacht. */
    const META_FORTSETZEN = 'alarm_fortsetzen';

    /**
     * Schluessel einer Meldung - dieselbe Gruppierung wie Events::quittieren()
     * (sev, src, msno, msg): Quittieren der Warnung laesst den Alarm derselben
     * Meldung als Fehler stehen.
     */
    public static function meldungsZiel(string $sev, string $src, int $msno, string $msg): string
    {
        return 'm:' . sha1($sev . '|' . $src . '|' . $msno . '|' . $msg);
    }

    /**
     * Beim Quittieren oder Loeschen einer Meldung (Events::quittieren()/
     * loeschen()): ihre Zustandszeilen am Standort verschwinden, eine
     * Wiederkehr loest danach erneut aus (Spec 5.3).
     *
     * Erst die Regel-IDs lesen (nicht sperrend), dann nur fm_alarm_zustand
     * loeschen: ein DELETE mit JOIN auf fm_alarm_regel saesse sonst
     * gegen die Zeilensperre des Alarmlaufs (Lauf: Regel, dann Zustand -
     * hier: Zustand, dann Regel) und koennte sich mit ihm verklemmen.
     */
    public static function zustaendeZuMeldungLoeschen(PDO $pdo, string $siteId, string $sev, string $src, int $msno, string $msg): void
    {
        $st = $pdo->prepare('SELECT id FROM fm_alarm_regel WHERE site_id = ?');
        $st->execute(array($siteId));
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (count($ids) === 0) {
            return;
        }
        $pdo->prepare('DELETE FROM fm_alarm_zustand WHERE ziel = ? AND regel_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
            ->execute(array_merge(array(self::meldungsZiel($sev, $src, $msno, $msg)), $ids));
    }

    /**
     * Ohne Lizenz "alarme" laeuft keine Auswertung - der Cursor wird trotzdem
     * nachgezogen. Sonst werteten die Regeln nach einer Lizenzpause jede
     * Meldung seit dem Ende der letzten Auswertung auf einmal aus.
     */
    public static function cursorNachziehen(PDO $pdo, int $now): void
    {
        Meta::set($pdo, self::META_CURSOR, (string)$now);
    }

    /**
     * @return array<int,array{regel:array, site_id:string, msno:?int, ziel:string,
     *   art:string, wert:string, stumm:bool}>
     */
    /**
     * @param ?array $fleetRows Ui\Fleet::rows() dieses Laufs, falls der
     *   Aufrufer sie schon hat (Sync reicht sie an AlarmPruefung und hierher)
     * @param ?float $budgetS Zeitbudget, Vorgabe BUDGET_S (nur fuer Tests gesetzt)
     */
    public static function laufen(PDO $pdo, int $now, ?array $fleetRows = null, ?float $budgetS = null): array
    {
        $start = microtime(true);
        $budgetS = $budgetS !== null ? $budgetS : self::BUDGET_S;
        $cursorRoh = Meta::get($pdo, self::META_CURSOR);
        $ersterLauf = ($cursorRoh === null);
        $cursor = $ersterLauf ? $now : (int)$cursorRoh;

        // Alles in EINER Transaktion: einzeln committet kostete jede
        // Zustandszeile ein Sync auf die Platte (gemessen 600 ms fuer 160
        // Ereignisse). Die Regeln werden gesperrt gelesen (FOR UPDATE): ein
        // Bearbeiten, Schalten oder Loeschen ueber die API wartet die
        // Laufzeit ab, statt dass der Lauf danach die gerade geloeschten
        // Zustaende wieder anlegt oder zur alten Fassung einer Regel mailt.
        $pdo->beginTransaction();
        try {
            $ergebnis = self::auswerten($pdo, $now, $start, $budgetS, $cursor, $ersterLauf, $fleetRows);
            $pdo->commit();
        } catch (\Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        if (!$ergebnis['abgebrochen']) {
            Meta::set($pdo, self::META_CURSOR, (string)$now);
        }
        return $ergebnis['ereignisse'];
    }

    /** @return array{ereignisse: array, abgebrochen: bool} */
    private static function auswerten(PDO $pdo, int $now, float $start, float $budgetS, int $cursor, bool $ersterLauf,
        ?array $fleetRows): array
    {
        $aktiveStandorte = array();
        foreach ($pdo->query("SELECT id FROM fm_site WHERE state = 'active'")->fetchAll() as $r) {
            $aktiveStandorte[(string)$r['id']] = true;
        }
        $regelnJeStandort = array();
        $st = $pdo->query('SELECT * FROM fm_alarm_regel WHERE aktiv = 1 ORDER BY site_id, id FOR UPDATE');
        foreach ($st->fetchAll() as $r) {
            if (isset($aktiveStandorte[(string)$r['site_id']])) {
                $regelnJeStandort[(string)$r['site_id']][] = AlarmRegel::zeile($r);
            }
        }
        self::verwaisteAufraeumen($pdo, $now);
        if (count($regelnJeStandort) === 0) {
            return array('ereignisse' => array(), 'abgebrochen' => false);
        }
        // Nach einem Abbruch beginnt der naechste Lauf bei dem Standort, an
        // dem der letzte aufgehoert hat - sonst kaemen bei wiederholtem
        // Abbruch spaetere Standorte nie dran.
        $fortsetzen = Meta::get($pdo, self::META_FORTSETZEN);
        if ($fortsetzen !== null && isset($regelnJeStandort[$fortsetzen])) {
            $vorne = array();
            $hinten = array();
            $erreicht = false;
            foreach ($regelnJeStandort as $sid => $liste) {
                if ((string)$sid === $fortsetzen) {
                    $erreicht = true;
                }
                if ($erreicht) {
                    $vorne[$sid] = $liste;
                } else {
                    $hinten[$sid] = $liste;
                }
            }
            $regelnJeStandort = $vorne + $hinten;
        }
        $siteIds = array_keys($regelnJeStandort);
        $in = implode(',', array_fill(0, count($siteIds), '?'));

        $regelIds = array();
        foreach ($regelnJeStandort as $liste) {
            foreach ($liste as $r) {
                $regelIds[] = $r['id'];
            }
        }
        $zustaende = self::zustaendeLesen($pdo, $regelIds);
        // fm_site_config aller Standorte mit Regeln in einer Abfrage - Vorgaben
        // und Stummschaltung lasen sie bis 1.6.3 je Standort zweimal (M12).
        $configs = (new Store($pdo))->configs($siteIds);

        $online = array();
        foreach ($fleetRows !== null ? $fleetRows : \FM\Ui\Fleet::rows($pdo, $now) as $row) {
            $alter = array_key_exists('alter_s', $row) ? $row['alter_s'] : null;
            $lastSeen = array_key_exists('last_seen', $row) ? $row['last_seen'] : null;
            $online[(string)$row['id']] = ($lastSeen === null || $alter === null) ? null : ($alter <= AlarmPruefung::STALE_S);
        }

        $ms = array();
        $st = $pdo->prepare('SELECT site_id, msno, reachable FROM fm_miniserver WHERE site_id IN (' . $in . ')');
        $st->execute($siteIds);
        foreach ($st->fetchAll() as $r) {
            $ms[(string)$r['site_id']][(int)$r['msno']] = (int)$r['reachable'] === 1;
        }

        $metrik = array();
        $st = $pdo->prepare('SELECT site_id, scope, msno, mkey, val, ts FROM fm_metric_live WHERE site_id IN (' . $in . ')');
        $st->execute($siteIds);
        foreach ($st->fetchAll() as $r) {
            $metrik[(string)$r['site_id']][(string)$r['scope']][(int)$r['msno']][(string)$r['mkey']] =
                array($r['val'] === null ? null : (float)$r['val'], (int)$r['ts']);
        }

        // Geraete je Standort (Spec 2026-10-06-mehrere-geraete): msno ->
        // online (eigenes last_seen) und Typ, dazu fuer jeden Miniserver der
        // Zustand des Geraets, das ihn uebertraegt. Ein Standort ohne
        // Nummerntabelle (Altbestand) faellt unten auf msno 0 mit dem Zustand
        // des Standorts zurueck.
        $geraete = array();
        $geraetOnline = array();
        $st = $pdo->prepare('SELECT n.site_id, n.msno, d.id, d.typ, d.last_seen FROM fm_nummer n '
            . "JOIN fm_device d ON d.id = n.device_id WHERE n.art = 'geraet' AND d.state = 'active' "
            . 'AND n.site_id IN (' . $in . ')');
        $st->execute($siteIds);
        foreach ($st->fetchAll() as $r) {
            $ls = $r['last_seen'] === null ? null : (int)$r['last_seen'];
            $o = $ls === null ? null : ($now - $ls <= AlarmPruefung::STALE_S);
            $geraete[(string)$r['site_id']][(int)$r['msno']] = array('online' => $o, 'gateway' => (string)$r['typ'] === 'esp32');
            $geraetOnline[(string)$r['id']] = $o;
        }
        $msOnline = array();
        $st = $pdo->prepare("SELECT site_id, msno, device_id FROM fm_nummer WHERE art = 'ms' AND site_id IN (" . $in . ')');
        $st->execute($siteIds);
        foreach ($st->fetchAll() as $r) {
            $d = $r['device_id'] === null ? null : (string)$r['device_id'];
            $msOnline[(string)$r['site_id']][(int)$r['msno']] = ($d !== null && array_key_exists($d, $geraetOnline)) ? $geraetOnline[$d] : null;
        }

        $chart = array();
        $st = $pdo->prepare('SELECT s.site_id, s.msno, s.skey, s.einheit AS e_sel, w.wert, w.ts, w.einheit AS e_agent, '
            . 'k.einheit AS e_kat FROM fm_chart_sel s '
            . Chart::JOIN_KATALOG_WERT
            . 'WHERE s.site_id IN (' . $in . ')');
        $st->execute($siteIds);
        foreach ($st->fetchAll() as $r) {
            $chart[(string)$r['site_id']][(int)$r['msno']][(string)$r['skey']] = array(
                $r['wert'] === null ? null : (float)$r['wert'], $r['ts'] === null ? 0 : (int)$r['ts'],
                Chart::einheitWirksam($r['e_sel'] === null ? null : (string)$r['e_sel'],
                    (string)$r['e_agent'], (string)$r['e_kat']),
            );
        }

        // Neue und wiederkehrende Meldungen seit dem letzten Lauf, je
        // Meldung (sev, src, msno, msg) - dieselbe Gruppierung wie beim
        // Quittieren.
        $meldungen = array();
        $erholungen = array();
        if (!$ersterLauf) {
            // Ueber seen_at (Empfangszeit beim Server), nicht last_ts (Zeit
            // des Agents). UEBERLAPPUNG_S faengt einen Poll ab, dessen
            // Transaktion waehrend dieses Laufs noch nicht committet war;
            // doppelt gelesene Meldungen haben schon eine Zustandszeile und
            // melden nicht erneut.
            $st = $pdo->prepare('SELECT site_id, sev, src, msno, msg, code, args FROM fm_event '
                . 'WHERE seen_at > ? AND seen_at <= ? AND site_id IN (' . $in . ')');
            $st->execute(array_merge(array($cursor - self::UEBERLAPPUNG_S, $now), $siteIds));
            foreach ($st->fetchAll() as $r) {
                $sev = (string)$r['sev'];
                // debug und andere Level ausserhalb von info/warn/error
                // erfuellen nie eine Bedingung - gar nicht erst sammeln.
                if (!isset(AlarmLogik::LEVEL_RANG[$sev])) {
                    continue;
                }
                // Erholung einer Miniserver-Meldung: beendet den Alarm der
                // zugehoerigen Meldung, loest selbst nie einen aus.
                if ((string)$r['src'] === self::SRC_MELDUNG_OK) {
                    $erholungen[(string)$r['site_id']][] = array('msno' => (int)$r['msno'], 'titel' => (string)$r['msg']);
                    continue;
                }
                $k = self::meldungsZiel($sev, (string)$r['src'], (int)$r['msno'], (string)$r['msg']);
                $meldungen[(string)$r['site_id']][$k] = array('sev' => $sev, 'src' => (string)$r['src'], 'msno' => (int)$r['msno'], 'msg' => (string)$r['msg'],
                    'code' => $r['code'] !== null ? (string)$r['code'] : null, 'args' => $r['args']);
            }
        }

        $ereignisse = array();
        $abgebrochen = false;
        $bearbeitet = 0;
        $cpuCache = array();
        foreach ($regelnJeStandort as $siteId => $regeln) {
            // Mindestens ein Standort je Lauf, damit auch ein zu knappes
            // Budget vorankommt.
            if ($bearbeitet > 0 && microtime(true) - $start > $budgetS) {
                $abgebrochen = true;
                Meta::set($pdo, self::META_FORTSETZEN, (string)$siteId);
                error_log('fm alarm: Lauf nach ' . $budgetS . ' s abgebrochen, Rest im naechsten Lauf');
                break;
            }
            $bearbeitet++;
            $geraeteHier = isset($geraete[$siteId]) ? $geraete[$siteId]
                : array(0 => array('online' => null, 'gateway' => Systemmetriken::istGateway($pdo, (string)$siteId)));
            $geraeteNr = array_keys($geraeteHier);
            $cfgHier = isset($configs[$siteId]) ? $configs[$siteId] : null;
            $vorgaben = AlarmRegel::vorgaben($pdo, $siteId, $cfgHier);
            $stumm = AlarmPruefung::stummBis($pdo, $siteId, $cfgHier) > $now;
            foreach ($regeln as $regel) {
                $dauer    = AlarmRegel::wirksameDauer($regel, $vorgaben);
                $erinnern = AlarmRegel::wirksameErinnerung($regel, $vorgaben);
                $ruhe     = AlarmRegel::wirksameRuhe($regel, $vorgaben);
                $alt = isset($zustaende[$regel['id']]) ? $zustaende[$regel['id']] : array();

                if ($regel['quelle'] === 'status') {
                    $liste = isset($meldungen[$siteId]) ? $meldungen[$siteId] : array();
                    foreach ($liste as $ziel => $m) {
                        if (!self::meldungPasst($regel, $m, $geraeteNr)) {
                            continue;
                        }
                        $z = isset($alt[$ziel]) ? $alt[$ziel] : null;
                        $res = AlarmLogik::meldungSchritt($z, $now, $erinnern, $ruhe);
                        self::schreiben($pdo, $regel['id'], $ziel, $z, $res['zustand'], mb_substr($m['msg'], 0, 190, 'UTF-8'));
                        if ($res['ereignis'] !== null) {
                            $ev = self::ereignis($pdo, $regel, $siteId,
                                $m['msno'] === Events::MSNO_SERVER ? null : $m['msno'], $ziel, $res['ereignis'], $m['msg'], $stumm, $now);
                            // Fuer die Uebersetzung des Meldungstexts in der Mail.
                            $ev['src'] = $m['src'];
                            $ev['sev'] = $m['sev'];
                            $ev['code'] = $m['code'];
                            $ev['args'] = $m['args'];
                            $ereignisse[] = $ev;
                        }
                    }
                    // Erholung: die Meldung ist beim Miniserver verschwunden.
                    // Ihr Level kennt die Behoben-Meldung nicht - jeder der
                    // drei moeglichen Schluessel wird geprueft.
                    $erholt = isset($erholungen[$siteId]) ? $erholungen[$siteId] : array();
                    foreach ($erholt as $b) {
                        if (!self::geraetPasst($regel, $b['msno'], $geraeteNr)) {
                            continue;
                        }
                        foreach (array_keys(AlarmLogik::LEVEL_RANG) as $lvl) {
                            $ziel = self::meldungsZiel($lvl, self::SRC_MELDUNG_NOK, $b['msno'], $b['titel']);
                            if (!isset($alt[$ziel])) {
                                continue;
                            }
                            // Ohne "Erholung melden" bleibt ein Merker stehen:
                            // ein neues Auftreten in der Ruhezeit bleibt stumm
                            // (AlarmLogik::meldungSchritt()).
                            $gem = $alt[$ziel]['gemeldet_at'];
                            $merker = (empty($regel['erholung_melden']) && $ruhe > 0 && $gem !== null && $now - (int)$gem < $ruhe)
                                ? array('phase' => 'erholt', 'seit' => $now, 'alarm_seit' => null, 'gemeldet_at' => (int)$gem)
                                : null;
                            self::schreiben($pdo, $regel['id'], $ziel, $alt[$ziel], $merker, $b['titel']);
                            unset($alt[$ziel]);
                            if (!empty($regel['erholung_melden'])) {
                                $ereignisse[] = self::ereignis($pdo, $regel, $siteId, $b['msno'], $ziel, 'erholt', $b['titel'], $stumm, $now);
                            }
                        }
                    }
                    continue;
                }

                $ziele = self::zustandsZiele($regel, $siteId, $now,
                    isset($online[$siteId]) ? $online[$siteId] : null,
                    isset($ms[$siteId]) ? $ms[$siteId] : array(),
                    isset($metrik[$siteId]) ? $metrik[$siteId] : array(),
                    isset($chart[$siteId]) ? $chart[$siteId] : array(),
                    function (int $n) use ($pdo, $siteId, $now, &$cpuCache) {
                        if (!isset($cpuCache[$siteId]) || !array_key_exists($n, $cpuCache[$siteId])) {
                            $cpuCache[$siteId][$n] = Metrics::cpuMittel($pdo, $siteId, $n, intdiv($now, 300) * 300);
                        }
                        return $cpuCache[$siteId][$n];
                    },
                    $geraeteHier,
                    isset($msOnline[$siteId]) ? $msOnline[$siteId] : array());
                foreach ($ziele as $ziel => $info) {
                    $z = isset($alt[$ziel]) ? $alt[$ziel] : null;
                    $res = AlarmLogik::schritt($z, $info['erfuellt'], $now, $dauer, $erinnern, !empty($regel['erholung_melden']), $ruhe);
                    self::schreiben($pdo, $regel['id'], $ziel, $z, $res['zustand'], $info['wert']);
                    // Erholungsmail nur, wenn die Regel sie ausdruecklich
                    // will (Nutzerwunsch 2026-09-29); der Zustand erholt
                    // sich trotzdem.
                    if ($res['ereignis'] === 'erholt' && empty($regel['erholung_melden'])) {
                        continue;
                    }
                    if ($res['ereignis'] !== null) {
                        $ereignisse[] = self::ereignis($pdo, $regel, $siteId, $info['msno'], $ziel, $res['ereignis'], $info['wert'], $stumm, $now);
                    }
                }
                // Ein Ziel, das es nicht mehr gibt (Miniserver entfernt):
                // Zeile weg, ohne Mail.
                foreach ($alt as $ziel => $z) {
                    if (!isset($ziele[$ziel])) {
                        self::schreiben($pdo, $regel['id'], $ziel, $z, null, '');
                    }
                }
            }
        }

        if (!$abgebrochen) {
            Meta::loeschen($pdo, self::META_FORTSETZEN);
        }
        $zuletzt = $pdo->prepare('UPDATE fm_alarm_regel SET zuletzt_at = ? WHERE id = ?');
        $gesehen = array();
        foreach ($ereignisse as $e) {
            if (($e['art'] === 'ausgeloest' || $e['art'] === 'erinnerung') && !isset($gesehen[$e['regel']['id']])) {
                $gesehen[$e['regel']['id']] = true;
                $zuletzt->execute(array($now, $e['regel']['id']));
            }
        }
        self::meldungszustaendeAufraeumen($pdo, $now);
        return array('ereignisse' => $ereignisse, 'abgebrochen' => $abgebrochen);
    }

    /**
     * Zustandszeilen ohne Regel oder einer ausgeschalteten Regel. Entstehen
     * koennen sie nur noch auf Umwegen (Regel von Hand geloescht, frueherer
     * Stand) - einmal je Stunde mit dem uebrigen Aufraeumen.
     */
    private static function verwaisteAufraeumen(PDO $pdo, int $now): void
    {
        // Bis 1.6.2 las die Funktion META_AUFRAEUMEN, setzte aber nichts - ohne
        // aktive Regeln (dann laeuft meldungszustaendeAufraeumen nie) lief das
        // DELETE jede Minute.
        $zuletzt = Meta::get($pdo, self::META_VERWAIST);
        if ($zuletzt !== null && $now - (int)$zuletzt < self::AUFRAEUMEN_S) {
            return;
        }
        Meta::set($pdo, self::META_VERWAIST, (string)$now);
        $pdo->exec('DELETE z FROM fm_alarm_zustand z LEFT JOIN fm_alarm_regel r ON r.id = z.regel_id '
            . 'WHERE r.id IS NULL OR r.aktiv = 0');
    }

    /** Passt eine Meldung zu Geraet und Bedingung einer Status-Regel? */
    private static function meldungPasst(array $regel, array $m, array $geraeteNr): bool
    {
        return self::geraetPasst($regel, $m['msno'], $geraeteNr)
            && AlarmLogik::levelErfuellt($regel['operator'], $m['sev'], $regel['schwelle']);
    }

    /**
     * Gehoert eine Meldung dieses Geraets (msno) zur Regel? Eine lb-Regel
     * gilt fuer jedes Geraet des Standorts ($geraeteNr, Spec
     * 2026-10-06-mehrere-geraete) - bis dahin hiess das "msno 0".
     *
     * @param int[] $geraeteNr
     */
    public static function geraetPasst(array $regel, int $msno, array $geraeteNr = array(0)): bool
    {
        switch ($regel['geraet']) {
            case 'standort':
                return $msno === Events::MSNO_SERVER;
            case 'lb':
                return in_array($msno, $geraeteNr, true);
            case 'ms':
                return $msno === $regel['msno'];
        }
        return true;
    }

    /**
     * Ziele einer Zustandsregel mit ihrem Ergebnis: ziel => {msno, erfuellt
     * (null = unbekannt), wert (Text fuer Mail und Tabelle)}.
     *
     * $geraete: msno => {online (?bool, eigenes last_seen), gateway (bool)}
     * je Geraet des Standorts. $msOnline: msno => online des Geraets, das den
     * Miniserver uebertraegt; fehlt ein Eintrag, gilt $online des Standorts.
     */
    public static function zustandsZiele(array $regel, string $siteId, int $now, ?bool $online,
        array $ms, array $metrik, array $chart, ?callable $cpuMittel = null,
        array $geraete = array(0 => array('online' => null, 'gateway' => false)), array $msOnline = array()): array
    {
        $ziele = array();
        if ($regel['quelle'] === 'verbindung') {
            $getrennt = ($online === null) ? null : !$online;
            if ($regel['geraet'] === 'standort' || $regel['geraet'] === 'alle') {
                $ziele['g:standort'] = array('msno' => null, 'erfuellt' => $getrennt, 'wert' => '');
            }
            if ($regel['geraet'] === 'lb') {
                foreach ($geraete as $n => $g) {
                    $o = array_key_exists('online', $g) && $g['online'] !== null ? $g['online'] : $online;
                    $ziele['g:' . $n] = array('msno' => $n, 'erfuellt' => ($o === null) ? null : !$o, 'wert' => '');
                }
            }
            $msListe = $regel['geraet'] === 'alle' ? array_keys($ms)
                : ($regel['geraet'] === 'ms' ? array($regel['msno']) : array());
            foreach ($msListe as $n) {
                if (!isset($ms[$n])) {
                    continue;
                }
                // Ohne erreichbares Geraet weiss niemand, wie es dem
                // Miniserver geht - unbekannt, nicht "getrennt".
                $o = array_key_exists($n, $msOnline) ? $msOnline[$n] : $online;
                $ziele['g:' . $n] = array('msno' => $n, 'erfuellt' => ($o === true) ? !$ms[$n] : null, 'wert' => '');
            }
            return $ziele;
        }

        // wert
        $nummern = array();
        if ($regel['geraet'] === 'lb') {
            $nummern = array_keys($geraete);
        } elseif ($regel['geraet'] === 'ms') {
            $nummern = isset($ms[$regel['msno']]) ? array($regel['msno']) : array();
        } elseif ($regel['geraet'] === 'alle') {
            $nummern = array_merge(array_keys($geraete), array_keys($ms));
        }
        $key = $regel['quelle_key'];
        foreach ($nummern as $n) {
            $wert = null;
            $ts = 0;
            $einheit = '';
            $istGeraet = isset($geraete[$n]);
            if (strpos($key, 'k:') === 0) {
                $katalog = Systemmetriken::katalog($istGeraet, $istGeraet && !empty($geraete[$n]['gateway']));
                $k = substr($key, 2);
                if (!isset($katalog[$k])) {
                    continue;
                }
                $einheit = (string)$katalog[$k]['einheit'];
                $scope = $istGeraet ? 'lb' : 'ms';
                $gemessen = Systemmetriken::primaerAusLive($katalog[$k], isset($metrik[$scope][$n]) ? $metrik[$scope][$n] : array());
                if ($gemessen !== null) {
                    list($wert, $ts) = $gemessen;
                    // Die CPU eines Miniservers springt je Stichprobe;
                    // bewertet wird sie wie in Meldungen und Kacheln als
                    // Mittel der letzten sechs Stichproben (Metrics::
                    // cpuMittel(), Subsystem 6). Ohne sechs Stichproben:
                    // unbekannt. Die Frische bleibt am Live-Wert.
                    if ($k === 'cpu' && !$istGeraet && $cpuMittel !== null) {
                        $wert = $cpuMittel($n);
                    }
                }
            } elseif (isset($chart[$n][$key])) {
                list($wert, $ts, $einheit) = $chart[$n][$key];
            }
            $bekannt = ($wert !== null && $ts >= $now - AlarmPruefung::STALE_S);
            $ziele['g:' . $n] = array(
                'msno' => $n,
                'erfuellt' => $bekannt ? AlarmLogik::wertErfuellt($regel['operator'], $wert, (float)$regel['schwelle']) : null,
                'wert' => $wert === null ? '' : self::zahl($wert) . ($einheit !== '' ? ' ' . $einheit : ''),
            );
        }
        return $ziele;
    }

    /** Zahl ohne ueberfluessige Nachkommastellen: 21 statt 21.00, 21.46 statt 21.456. */
    public static function zahl(float $v): string
    {
        $s = number_format($v, 2, '.', '');
        return rtrim(rtrim($s, '0'), '.');
    }

    private static function ereignis(PDO $pdo, array $regel, string $siteId, ?int $msno, string $ziel,
        string $art, string $wert, bool $stumm, int $now): array
    {
        return array('regel' => $regel, 'site_id' => $siteId, 'msno' => $msno, 'ziel' => $ziel,
            'art' => $art, 'wert' => $wert, 'stumm' => $stumm);
    }

    /** regel_id => ziel => Zustand */
    private static function zustaendeLesen(PDO $pdo, array $regelIds): array
    {
        $aus = array();
        foreach (array_chunk($regelIds, 500) as $teil) {
            $st = $pdo->prepare('SELECT * FROM fm_alarm_zustand WHERE regel_id IN ('
                . implode(',', array_fill(0, count($teil), '?')) . ')');
            $st->execute($teil);
            foreach ($st->fetchAll() as $r) {
                $aus[(int)$r['regel_id']][(string)$r['ziel']] = array(
                    'phase' => (string)$r['phase'], 'seit' => (int)$r['seit'],
                    'alarm_seit' => $r['alarm_seit'] === null ? null : (int)$r['alarm_seit'],
                    'gemeldet_at' => $r['gemeldet_at'] === null ? null : (int)$r['gemeldet_at'],
                    'wert' => (string)$r['wert'],
                );
            }
        }
        return $aus;
    }

    /** Schreibt nur, wenn sich der Zustand geaendert hat. */
    private static function schreiben(PDO $pdo, int $regelId, string $ziel, ?array $alt, ?array $neu, string $wert): void
    {
        if ($neu === null) {
            if ($alt !== null) {
                $pdo->prepare('DELETE FROM fm_alarm_zustand WHERE regel_id = ? AND ziel = ?')->execute(array($regelId, $ziel));
            }
            return;
        }
        $gleich = $alt !== null && $alt['phase'] === $neu['phase'] && $alt['seit'] === (int)$neu['seit']
            && $alt['alarm_seit'] === ($neu['alarm_seit'] === null ? null : (int)$neu['alarm_seit'])
            && $alt['gemeldet_at'] === ($neu['gemeldet_at'] === null ? null : (int)$neu['gemeldet_at'])
            && $alt['wert'] === mb_substr($wert, 0, 190, 'UTF-8');
        if ($gleich) {
            return;
        }
        $pdo->prepare('INSERT INTO fm_alarm_zustand (regel_id, ziel, phase, seit, alarm_seit, gemeldet_at, wert) '
            . 'VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE phase = VALUES(phase), seit = VALUES(seit), '
            . 'alarm_seit = VALUES(alarm_seit), gemeldet_at = VALUES(gemeldet_at), wert = VALUES(wert)')
            ->execute(array($regelId, $ziel, $neu['phase'], (int)$neu['seit'], $neu['alarm_seit'], $neu['gemeldet_at'],
                mb_substr($wert, 0, 190, 'UTF-8')));
    }

    /**
     * Einmal je Stunde: Meldungszustaende, deren Meldung nicht mehr in
     * fm_event steht (Events::prune()), verschwinden. Sonst meldete eine
     * Meldung bei "Erinnerung nie" nach ihrem Aufraeumen nie wieder.
     */
    private static function meldungszustaendeAufraeumen(PDO $pdo, int $now): void
    {
        $zuletzt = Meta::get($pdo, self::META_AUFRAEUMEN);
        if ($zuletzt !== null && $now - (int)$zuletzt < self::AUFRAEUMEN_S) {
            return;
        }
        Meta::set($pdo, self::META_AUFRAEUMEN, (string)$now);
        $st = $pdo->query("SELECT z.regel_id, z.ziel, r.site_id FROM fm_alarm_zustand z "
            . "JOIN fm_alarm_regel r ON r.id = z.regel_id WHERE z.ziel LIKE 'm:%'");
        $jeStandort = array();
        foreach ($st->fetchAll() as $r) {
            $jeStandort[(string)$r['site_id']][] = array((int)$r['regel_id'], (string)$r['ziel']);
        }
        $sel = $pdo->prepare('SELECT DISTINCT sev, src, msno, msg FROM fm_event WHERE site_id = ?');
        $del = $pdo->prepare('DELETE FROM fm_alarm_zustand WHERE regel_id = ? AND ziel = ?');
        foreach ($jeStandort as $siteId => $zeilen) {
            $sel->execute(array($siteId));
            $vorhanden = array();
            foreach ($sel->fetchAll() as $m) {
                $vorhanden[self::meldungsZiel((string)$m['sev'], (string)$m['src'], (int)$m['msno'], (string)$m['msg'])] = true;
            }
            foreach ($zeilen as $z) {
                if (!isset($vorhanden[$z[1]])) {
                    $del->execute($z);
                }
            }
        }
    }
}
