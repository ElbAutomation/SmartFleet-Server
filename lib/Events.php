<?php
// Meldungen vom Agent und aus def.log annehmen und ablegen (Spec 5.5).
//
// Ein Agent laeuft unbeaufsichtigt auf einer fremden Anlage. Was dort
// schiefgeht, muss beim Partner ankommen - ein stillschweigend uebergangener
// Fehler ist die teuerste Sorte Fehler in diesem System.
//
// Ein Kanal fuer beides: Meldungen des Agents und Meldungen des Miniservers
// aus def.log reisen im selben events-Feld des Sync-Rumpfs und landen hier
// gleich behandelt in derselben Tabelle - der Partner soll nicht zwei Orte
// durchsehen muessen.
//
// uq_dedup (site_id, bucket, sev, src, msno, msg) faengt einen fehlerhaften
// oder alten Agenten ab: FM::Events::add() drosselt auf dem Agent schon auf
// hoechstens eine Zeile je Stunde und Meldung, aber ein Agent, der sich nicht
// daran haelt, darf die Tabelle trotzdem nicht fluten. INSERT ... ON
// DUPLICATE KEY UPDATE erhoeht dann nur den Zaehler n; ts bleibt auf dem
// ERSTEN Auftreten stehen - wie beim Agent selbst (FM::Events::add()).
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Grenze.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Meldungstext.php';

final class Events
{
    /** Erlaubte Werte fuer sev - alles andere wird verworfen. */
    const VALID_SEV = array('error' => 1, 'warn' => 1, 'info' => 1, 'debug' => 1);

    /** Spaltenbreite von src - ein zu langer Wert wird gekuerzt, nicht verworfen. */
    const SRC_MAX = 32;

    /**
     * Spaltenbreite von msg. VARCHAR(190), nicht 500: indizierte Textspalten
     * duerfen bei utf8mb4 nicht darueber (191 ist die Indexgrenze aelterer
     * MySQL-Fassungen), und msg steht im Eindeutigkeitsschluessel. Der Agent
     * kuerzt selbst schon auf 500 Zeichen - das ist kein Widerspruch, sondern
     * die Grenze der Datenbank. Ein zu langes msg wird hier gekuerzt, nicht
     * verworfen: die Meldung bleibt lesbar, nur eben kuerzer.
     */
    const MSG_MAX = 190;

    /**
     * Obergrenze fuer detail (TEXT-Spalte, kein Index, keine 191-Zeichen-
     * Grenze) - trotzdem nicht unbegrenzt: ein fehlerhafter oder boesartiger
     * Agent soll die Zeile nicht mit beliebig viel Text aufblähen koennen.
     * 2000 Zeichen sind grosszuegig fuer einen Miniserver-Beschreibungstext
     * (der laengste bisher gesehene lag bei rund 300).
     */
    const DETAIL_MAX = 2000;

    /**
     * Breite des Dedup-Eimers in Sekunden. Muss nicht exakt zur Drosselung
     * des Agents (FM::Events::THROTTLE_SECS, gleitendes Fenster) passen -
     * die Tabelle hier ist der Rueckfallschutz gegen einen Agenten, der sich
     * NICHT daran haelt, kein Abbild seiner Logik.
     */
    const BUCKET_STEP = 3600;

    /** Vorgabe fuer die Aufbewahrung, in Tagen - ueberschreibbar je Standort. */
    const RETENTION_DAYS = 90;

    /**
     * Config.php-Schluessel fuer die serverweite Vorgabe, siehe locked() -
     * dasselbe Muster wie FM\Metrics::CONFIG_KEY (dieselbe Nutzeranfrage
     * 2026-09-06: "auch diese Einstellung soll per config.php ueberschreibbar
     * sein wie die Aufbewahrung").
     */
    const CONFIG_KEY = 'event_retention_tage';

    /** Hoechstens so viele Zeilen je Loeschanweisung, damit prune() endlich bleibt. */
    const PRUNE_BATCH = 1000;

    /**
     * src-Werte fuer den Support-Tunnel-Meldungskanal (Spec 5.8, Task 6) -
     * feste, unterscheidbare Zeichenketten, keine aus dem Agent-Code
     * abgeschriebene Kopie: agent/lib/FM/Tunnel.pm::EVENT_SRC_URL/
     * EVENT_SRC_CLOSED tragen dieselben Werte, ein Auseinanderlaufen waere
     * eine URL, die nie geloescht wird. Siehe forgetTunnelUrl().
     */
    const TUNNEL_URL_SRC    = 'tunnel_url';
    const TUNNEL_CLOSED_SRC = 'tunnel_closed';

    /**
     * Reservierte msno fuer eine vom Server selbst ausgeloeste Meldung, die
     * kein Geraet beim Kunden betrifft (z.B. FM\Storage - Speicherplatz auf
     * DIESEM Server, nicht auf dem LoxBerry). msno 0 ist bereits "der
     * LoxBerry" (siehe schwereJeMsno()), ein rohes -1 passt nicht in die
     * Spalte (INT UNSIGNED - schema/081_grundlage.sql) - deshalb ein
     * eigener, kleiner, garantiert kollisionsfreier Wert (kein Standort hat
     * je 9999 Miniserver).
     */
    const MSNO_SERVER = 9999;

    public static function bucket(int $ts): int
    {
        return $ts - ($ts % self::BUCKET_STEP);
    }

    /**
     * Ist die Aufbewahrung serverweit ueber config.php[CONFIG_KEY] vorgegeben
     * und damit fuer JEDEN Standort gesperrt? Dasselbe Muster wie
     * FM\Metrics::locked() - die "richtige Form" ist hier eine positive
     * Ganzzahl statt eines Arrays, deshalb wird sie (anders als bei
     * MailConfig/Metrics, wo nur die AEUSSERE Form gilt) gleich mitgeprueft:
     * es gibt hier keine "aeusserlich richtige, aber leere" Form, die als
     * gesperrt-aber-Vorgabe durchgehen koennte.
     */
    public static function locked(array $cfgFallback): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfgFallback)
            && is_int($cfgFallback[self::CONFIG_KEY])
            && ($cfgFallback[self::CONFIG_KEY] > 0 || $cfgFallback[self::CONFIG_KEY] === Grenze::UNBEGRENZT);
    }

    /**
     * Wirksame Aufbewahrung eines Standorts in Tagen, null = unbegrenzt.
     *
     * Ist config.php[CONFIG_KEY] gesetzt (locked()), gilt AUSSCHLIESSLICH
     * dessen Wert, serverweit fuer jeden Standort - die eigene
     * fm_site_config-Angabe (event_retention_days) wird dann gar nicht erst
     * angesehen. Sonst gilt die Angabe aus $cfg, mit Rueckfall auf
     * RETENTION_DAYS. Analog zu Metrics::retentionFor().
     */
    public static function keepDaysFor(array $cfg, array $cfgFallback = array()): ?int
    {
        if (self::locked($cfgFallback)) {
            $v = $cfgFallback[self::CONFIG_KEY];
        } elseif (isset($cfg['event_retention_days'])) {
            $v = $cfg['event_retention_days'];
        } else {
            return self::RETENTION_DAYS;
        }
        if ($v === Grenze::UNBEGRENZT) {
            return null;
        }
        if (!is_int($v) || $v <= 0) {
            return self::RETENTION_DAYS;
        }
        return $v;
    }

    /**
     * Nimmt Meldungen aus dem events-Feld des Sync-Rumpfs an.
     *
     * Unbrauchbares wird gezaehlt und uebersprungen, nicht zurueckgewiesen:
     * eine einzelne kaputte Meldung darf den ganzen Poll nicht scheitern
     * lassen. Ausnahme ist msg: ein zu langes msg wird gekuerzt und trotzdem
     * gespeichert, siehe MSG_MAX.
     *
     * Jeder Wert aus dem Netz wird geprueft, bevor er in eine Anweisung
     * geht - insbesondere msno (INT-UNSIGNED-Spaltenbereich), ohne diese
     * Pruefung wirft der spaetere INSERT SQLSTATE[22003], ungefangen (siehe
     * der msno-Vorfall in Metrics::ingest).
     *
     * @return array stored, skipped
     */
    public static function ingest(PDO $pdo, string $siteId, array $events, int $now): array
    {
        $stored  = 0;
        $skipped = 0;

        // last_ts = GREATEST(...): ts selbst bleibt beim ERSTEN Auftreten
        // stehen (siehe Klassenkommentar), last_ts traegt zusaetzlich das
        // letzte (Nutzerwunsch). GREATEST() statt blind VALUES(ts): ein
        // verzoegert eingetroffener Poll mit aelterem Zeitstempel darf ein
        // bereits juengeres last_ts nicht zuruecksetzen.
        //
        // quittiert = 0 bei JEDEM Treffer (Nutzerwunsch): eine quittierte
        // Meldung gilt nur, solange sie sich nicht wiederholt - "erneut
        // uebertragen" setzt die Quittierung zurueck, unabhaengig davon, ob
        // dieser Eimer dabei neu entsteht (dann ohnehin 0 per DEFAULT) oder
        // ein bestehender per ON DUPLICATE KEY UPDATE erhoeht wird.
        $up = $pdo->prepare(
            'INSERT INTO fm_event (site_id,ts,last_ts,bucket,sev,src,msno,msg,room,detail,code,args,n,created_at,seen_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE n = n + VALUES(n), last_ts = GREATEST(last_ts, VALUES(last_ts)), quittiert = 0, quittiert_at = NULL, quittiert_von = NULL, '
            // code/args: die juengste Fassung gilt (Gateway aktualisiert).
            . 'code = VALUES(code), args = VALUES(args), '
            // seen_at: wann der SERVER die Meldung (erneut) bekam - nicht
            // die Zeit des Agents. Daran liest der Alarmlauf "neu seit dem
            // letzten Lauf"; last_ts kann bis zu einem Poll (oder nach
            // einem Ausfall Tage) zurueckliegen und fiele durch den Cursor.
            . 'seen_at = VALUES(seen_at)'
        );

        foreach ($events as $e) {
            if (!is_array($e)) {
                $skipped++;
                continue;
            }

            if (!isset($e['sev']) || !is_string($e['sev']) || !isset(self::VALID_SEV[$e['sev']])) {
                $skipped++;
                continue;
            }
            $sev = $e['sev'];

            if (!isset($e['src']) || !is_string($e['src']) || $e['src'] === '') {
                $skipped++;
                continue;
            }
            $src = mb_substr($e['src'], 0, self::SRC_MAX, 'UTF-8');

            if (!isset($e['msg']) || !is_string($e['msg']) || $e['msg'] === '') {
                $skipped++;
                continue;
            }
            // Zu lang wird gekuerzt, nicht verworfen - siehe MSG_MAX.
            $msg = mb_substr($e['msg'], 0, self::MSG_MAX, 'UTF-8');

            // room/detail sind optional (bislang nur Miniserver-
            // Systemmeldungen liefern sie) - ein fehlender oder unbrauchbarer
            // Wert wird NULL, nicht die ganze Meldung verworfen. room teilt
            // sich dieselbe Spaltenbreite wie msg (VARCHAR(190)).
            $room = (isset($e['room']) && is_string($e['room']) && $e['room'] !== '')
                ? mb_substr($e['room'], 0, self::MSG_MAX, 'UTF-8') : null;
            // detail ist TEXT (kein Index, keine 190-Zeichen-Grenze) - der
            // volle, unveraenderte Beschreibungstext des Miniservers.
            $detail = (isset($e['detail']) && is_string($e['detail']) && $e['detail'] !== '')
                ? mb_substr($e['detail'], 0, self::DETAIL_MAX, 'UTF-8') : null;

            // code/args (FM\Meldungstext): optional, ein unbrauchbarer Wert
            // wird NULL - der Text bleibt die Meldung.
            $code = isset($e['code']) ? Meldungstext::code($e['code']) : null;
            $args = ($code !== null && isset($e['args'])) ? Meldungstext::args($e['args']) : null;

            // msno steht in einer INT-UNSIGNED-Spalte. Ausserhalb ihres
            // Bereichs (negativ oder zu gross) wirft der spaetere INSERT
            // SQLSTATE[22003] - also wie jeden anderen kaputten Eingabewert
            // behandeln: zaehlen und die ganze Meldung ueberspringen.
            $msno = 0;
            if (isset($e['msno'])) {
                if (!is_numeric($e['msno'])) {
                    $skipped++;
                    continue;
                }
                $msnoNum = $e['msno'] + 0;
                if ($msnoNum < 0 || $msnoNum > Store::INT_UNSIGNED_MAX) {
                    $skipped++;
                    continue;
                }
                $msno = (int)$msnoNum;
            }

            // Ein unbrauchbarer Zeitstempel wird auf jetzt gezogen, nicht auf
            // 0 - genau wie in Metrics::ingest und Backup::init.
            $ts = (isset($e['ts']) && is_numeric($e['ts'])) ? (int)$e['ts'] : $now;
            if ($ts < $now - 86400 * 7 || $ts > $now + 3600) {
                $ts = $now;
            }

            // n ist nur ein Zaehler (wie oft der Agent dieselbe Meldung
            // gedrosselt hat) - ein unbrauchbarer Wert faellt auf 1 zurueck,
            // statt die Meldung zu verwerfen.
            $n = 1;
            if (isset($e['n']) && is_numeric($e['n'])) {
                $nNum = (int)$e['n'];
                if ($nNum >= 1 && $nNum <= Store::INT_UNSIGNED_MAX) {
                    $n = $nNum;
                }
            }

            $bucket = self::bucket($ts);

            $up->execute(array($siteId, $ts, $ts, $bucket, $sev, $src, $msno, $msg, $room, $detail, $code, $args, $n, $now, $now));
            $stored++;
        }

        return array('stored' => $stored, 'skipped' => $skipped);
    }

    /**
     * Legt eine EINZELNE, vom SERVER selbst ausgeloeste Meldung ab - anders
     * als ingest() (Sammellauf ueber die vom Agent gemeldeten Ereignisse
     * eines Sync-Rumpfs). Fuer Ereignisse, von denen nur der Server weiss,
     * etwa einen Rebind beim Einloesen eines Ersatzcodes (Api\Enroll::
     * handle()) - der Agent selbst kann davon gar nichts wissen, er sieht
     * nur ein frisches Zertifikat.
     *
     * Nutzt denselben Dedup-Schluessel (uq_dedup) wie ingest() - eine exakt
     * wiederholte Meldung innerhalb desselben Eimers zaehlt n hoch statt eine
     * zweite Zeile anzulegen.
     *
     * $msno ist optional (Vorgabe 0 = LoxBerry, wie bisher) - FM\Storage
     * uebergibt hier MSNO_SERVER, weil eine Speicherplatz-Meldung kein
     * Geraet beim Kunden betrifft.
     *
     * $code/$args wie bei ingest() (FM\Meldungstext): $msg ist der deutsche
     * Text, die Anzeige uebersetzt den Code.
     */
    public static function note(PDO $pdo, string $siteId, string $sev, string $src, string $msg, int $now, int $msno = 0,
        ?string $code = null, array $args = array()): void
    {
        $src = mb_substr($src, 0, self::SRC_MAX, 'UTF-8');
        $msg = mb_substr($msg, 0, self::MSG_MAX, 'UTF-8');
        $code = Meldungstext::code($code);
        $argsJson = $code !== null ? Meldungstext::args($args) : null;
        $bucket = self::bucket($now);
        $up = $pdo->prepare(
            'INSERT INTO fm_event (site_id,ts,last_ts,bucket,sev,src,msno,msg,code,args,n,created_at,seen_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,1,?,?) '
            . 'ON DUPLICATE KEY UPDATE n = n + 1, last_ts = GREATEST(last_ts, VALUES(last_ts)), quittiert = 0, quittiert_at = NULL, quittiert_von = NULL, '
            . 'code = VALUES(code), args = VALUES(args), seen_at = VALUES(seen_at)'
        );
        $up->execute(array($siteId, $now, $now, $bucket, $sev, $src, $msno, $msg, $code, $argsJson, $now, $now));
    }

    /**
     * Ist gerade ein Support-Tunnel zu diesem Standort offen? Die
     * zwischengespeicherte Tunnel-URL (TUNNEL_URL_SRC) existiert GENAU
     * DANN - forgetTunnelUrl() loescht sie sofort bei jeder Schliessung
     * (Ablauf, tunnel_close, ein Poll ohne laufenden Tunnel), nicht erst
     * nach der allgemeinen Aufbewahrungsfrist. Fuer die Standort-Uebersicht
     * (Systemstatus-Kachel) - eine eigene, ungebundene Abfrage statt eines
     * Blicks in die (auf MELDUNGEN_LIMIT begrenzte) juengste Meldungsliste:
     * bei viel Meldungsaufkommen im selben Zeitraum koennte eine echte
     * offene Tunnel-URL sonst aus dem Fenster fallen und faelschlich als
     * "kein Tunnel offen" gelten - bei einem sicherheitsrelevanten Hinweis
     * ("jemand ist gerade aufgeschaltet") ist das der falsche Fehler, den
     * man machen kann.
     */
    public static function tunnelOffen(PDO $pdo, string $siteId): bool
    {
        $st = $pdo->prepare('SELECT 1 FROM fm_event WHERE site_id = ? AND src = ? LIMIT 1');
        $st->execute(array($siteId, self::TUNNEL_URL_SRC));
        return $st->fetchColumn() !== false;
    }

    /**
     * Loescht die zwischengespeicherte Support-Tunnel-URL eines Standorts
     * SOFORT (Spec 5.8, Task 6) - sie soll nicht bis zur allgemeinen
     * Aufbewahrungsfrist (RETENTION_DAYS, hier ueber prune()) stehen
     * bleiben: eine URL, die nach dem Schliessen des Tunnels in der
     * Datenbank steht, sieht aus wie ein Zugang und ist keiner.
     *
     * Aufgerufen von Sync::handle(), sobald unter den eingegangenen
     * Meldungen eine mit src = TUNNEL_CLOSED_SRC auftaucht - der Agent
     * schickt diese Meldung bei tunnel_close, beim Ablauf des Zeitlimits,
     * und wenn ein Poll den Tunnel nicht mehr laufen sieht
     * (agent/bin/fm_tunnel.pl --stop bzw. --enforce). Die
     * 'tunnel_closed'-Meldung selbst wird davon NICHT geloescht - sie ist
     * ein gewoehnliches Ereignis, kein Geheimnis wie die URL, und faellt
     * wie jede andere Meldung unter die normale Aufbewahrungsfrist.
     *
     * Unbedingt aufrufbar, auch wenn nie eine Tunnel-URL gespeichert war -
     * liefert dann einfach 0, wirft nicht.
     *
     * @return int Zahl der geloeschten Zeilen
     */
    public static function forgetTunnelUrl(PDO $pdo, string $siteId, ?int $msno = null): int
    {
        // $msno: nur die Adresse dieses Gateways (mehrere Gateways je
        // Standort); null wie bisher alle des Standorts.
        $del = $pdo->prepare('DELETE FROM fm_event WHERE site_id = ? AND src = ?' . ($msno !== null ? ' AND msno = ?' : ''));
        $del->execute($msno !== null ? array($siteId, self::TUNNEL_URL_SRC, $msno) : array($siteId, self::TUNNEL_URL_SRC));
        return $del->rowCount();
    }

    /**
     * Schlechteste offene Meldungs-Schwere je Miniservernummer eines
     * Standorts ('error' vor 'warn', ein Geraet ohne error/warn-Meldung
     * fehlt im Ergebnis). Fuer die Geraete-Kacheln der Standort-Uebersicht
     * (site.php): 0 ist der LoxBerry (siehe Events::ingest()/note()), jede
     * andere Nummer ein Miniserver.
     *
     * EIGENE, ungebundene Abfrage statt eines Blicks in die (auf
     * MELDUNGEN_LIMIT begrenzte) juengste Meldungsliste - dieselbe
     * Begruendung wie bei tunnelOffen(): bei viel Meldungsaufkommen koennte
     * eine echte offene Warnung sonst aus dem Fenster fallen.
     *
     * quittiert = 0 (Nutzerwunsch): eine quittierte Meldung soll das
     * Geraet nicht mehr in die Uebersicht ziehen - bis sie sich wiederholt
     * und Events::ingest()/note() sie zuruecksetzt.
     *
     * @return array<int,string> msno => 'error'|'warn'
     */
    public static function schwereJeMsno(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare(
            "SELECT msno, MIN(CASE sev WHEN 'error' THEN 0 ELSE 1 END) AS rang "
            . "FROM fm_event WHERE site_id = ? AND sev IN ('error','warn') AND quittiert = 0 GROUP BY msno"
        );
        $st->execute(array($siteId));
        $out = array();
        foreach ($st->fetchAll() as $row) {
            $out[(int)$row['msno']] = ((int)$row['rang'] === 0) ? 'error' : 'warn';
        }
        return $out;
    }

    /**
     * Wie schwereJeMsno(), aber ALLE Standorte auf einmal - fuer
     * Miniservers::rows() (die standortuebergreifende Miniserver-
     * Uebersicht), die dieselbe Vier-Abfragen-Disziplin wie Fleet::rows()
     * einhaelt: EINE zusaetzliche Abfrage, unabhaengig von der Zahl der
     * Standorte, statt einer je Standort. Ohne diese Methode blieb die
     * Uebersicht rein verbindungsbasiert (Miniservers::zustand()) und
     * zeigte "OK" fuer ein Geraet mit einer offenen Fehlermeldung, waehrend
     * Standortuebersicht und Detailseiten (die schwereJeMsno() je Standort
     * einmischen) korrekt "Fehler" zeigten.
     *
     * @return array<string,array<int,string>> site_id => (msno => 'error'|'warn')
     */
    public static function schwereAlleStandorte(PDO $pdo): array
    {
        $st = $pdo->query(
            "SELECT site_id, msno, MIN(CASE sev WHEN 'error' THEN 0 ELSE 1 END) AS rang "
            . "FROM fm_event WHERE sev IN ('error','warn') AND quittiert = 0 GROUP BY site_id, msno"
        );
        $out = array();
        foreach ($st->fetchAll() as $row) {
            $sid = (string)$row['site_id'];
            if (!isset($out[$sid])) {
                $out[$sid] = array();
            }
            $out[$sid][(int)$row['msno']] = ((int)$row['rang'] === 0) ? 'error' : 'warn';
        }
        return $out;
    }

    /**
     * Anzahl offener Fehler- und Warnmeldungen je Geraet - fuer den Tooltip
     * auf dem Zustands-Abzeichen der Geraete-Tabelle (site.php), analog zu
     * Fleet::gruende() auf Flottenebene ("X offene Fehlermeldung(en)").
     *
     * EIGENE, ungebundene Abfrage statt eines Blicks in die (auf
     * MELDUNGEN_LIMIT begrenzte) juengste Meldungsliste - dieselbe
     * Begruendung wie bei schwereJeMsno(): bei viel Meldungsaufkommen
     * koennte eine tatsaechlich offene Meldung sonst aus dem Fenster fallen
     * und der Tooltip einen zu kleinen Stand zeigen. Eine eigene Methode
     * statt schwereJeMsno() um die Zaehlung zu erweitern - deren Rueckgabe
     * (ein einzelner 'error'/'warn'-String je Geraet) ist an mehreren
     * Stellen ueber Miniservers::schlechterer() verdrahtet, ein groesseres
     * Ergebnis dort haette diese Aufrufer ohne Grund mitgeaendert.
     *
     * quittiert = 0: dieselbe Regel wie schwereJeMsno() - eine quittierte
     * Meldung zaehlt nicht mehr mit.
     *
     * @return array<int,array{error:int,warn:int}>
     */
    public static function anzahlJeMsno(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare(
            "SELECT msno, sev, COUNT(*) AS n FROM fm_event "
            . "WHERE site_id = ? AND sev IN ('error','warn') AND quittiert = 0 "
            . "GROUP BY msno, sev"
        );
        $st->execute(array($siteId));
        $out = array();
        foreach ($st->fetchAll() as $row) {
            $msno = (int)$row['msno'];
            if (!isset($out[$msno])) {
                $out[$msno] = array('error' => 0, 'warn' => 0);
            }
            $out[$msno][(string)$row['sev']] = (int)$row['n'];
        }
        return $out;
    }

    /**
     * Die juengsten Meldungen eines Standorts, fuer die Standort-Ansicht.
     *
     * Eine anhaltende Stoerung erzeugt ueber die Zeit MEHRERE Zeilen in
     * fm_event - eine je angebrochenem Stunden-Eimer (BUCKET_STEP, siehe
     * Klassenkommentar). Ohne Zusammenfassung erschiene "dieselbe" Meldung
     * mehrfach mit unterschiedlichen, fuer sich unerklaerlichen
     * Zaehlerstaenden (Partner-Rueckmeldung: "einmal 10, dann 2"). Alle
     * Eimer derselben Meldung (gleiche sev/src/msno/msg) werden deshalb zu
     * EINER Zeile zusammengefasst: ts = fruehestes je bekanntes Auftreten,
     * last_ts = spaetestes, n = Gesamtsumme.
     *
     * room/detail kommen von der Zeile mit der HOECHSTEN id (juengste
     * Zeile per Einfuegereihenfolge) - ein Join ueber id statt ueber
     * last_ts: last_ts kann bei sehr alten Zeilen (vor Schema 016) NULL
     * sein, und ein Join zweier NULL-last_ts traefe ALLE derartigen Zeilen
     * einer Gruppe zugleich (SQL-NULL ist nie gleich NULL) - id ist
     * Primaerschluessel, also immer eindeutig und nie NULL.
     *
     * Nimmt in Kauf, dass eine Meldung, die vor sehr langer Zeit (innerhalb
     * der Aufbewahrungsfrist) einmalig auftrat und Wochen spaeter erneut
     * auftritt, als EIN durchgehender Fall statt als zwei getrennte
     * Vorkommnisse erscheint - fuer die kurzfristigen Wiederholungen, um
     * die es hier eigentlich geht, ist das die richtige Lesart.
     *
     * quittiert (Nutzerwunsch): MIN() ueber die Gruppe - eine Meldung gilt
     * nur dann als vollstaendig quittiert, wenn JEDER bekannte Eimer es ist.
     * Ein einzelner frisch wiederaufgetretener Eimer (quittiert=0, siehe
     * ingest()/note()) reicht, um die ganze Gruppe wieder als unquittiert
     * anzuzeigen - genau die geforderte "erneut uebertragen setzt zurueck"-
     * Regel, ohne dass diese Funktion selbst pruefen muss, WELCHER Eimer neu
     * ist.
     */
    public static function recent(PDO $pdo, string $siteId, int $limit): array
    {
        if ($limit <= 0) {
            $limit = 50;
        }
        $st = $pdo->prepare(
            'SELECT agg.ts_min AS ts, agg.last_ts_max AS last_ts, e.sev, e.src, e.msno, e.msg, '
            . 'e.room, e.detail, e.code, e.args, agg.n_summe AS n, agg.quittiert_min AS quittiert, '
            . 'agg.quittiert_at, agg.quittiert_von, COALESCE(NULLIF(u.name, \'\'), u.email) AS quittiert_name '
            . 'FROM fm_event e '
            . 'JOIN ( '
            . '  SELECT sev, src, msno, msg, MIN(ts) AS ts_min, MAX(last_ts) AS last_ts_max, '
            . '         SUM(n) AS n_summe, MAX(id) AS id_max, MIN(quittiert) AS quittiert_min, '
            // Wer und wann nur, solange ALLE Eimer quittiert sind - ein neu
            // aufgetretener Eimer hebt die Quittierung der Meldung auf.
            . '         CASE WHEN MIN(quittiert) = 1 THEN MAX(quittiert_at) END AS quittiert_at, '
            . '         CASE WHEN MIN(quittiert) = 1 THEN MAX(quittiert_von) END AS quittiert_von '
            . '  FROM fm_event WHERE site_id = ? GROUP BY sev, src, msno, msg '
            . ') agg ON agg.id_max = e.id '
            . 'LEFT JOIN fm_puser u ON u.id = agg.quittiert_von '
            . 'WHERE e.site_id = ? '
            . 'ORDER BY agg.last_ts_max DESC, agg.ts_min DESC LIMIT ' . (int)$limit
        );
        $st->execute(array($siteId, $siteId));
        return $st->fetchAll();
    }

    /**
     * Wie recent(), aber auf EINE Miniservernummer gefiltert (miniserver.php,
     * Reiter "Systemstatus", Nutzerwunsch: "soll den gleichen Systemstatus
     * zeigen ... nur nach dem Miniserver gefiltert"). Der Filter steht in
     * SQL, nicht erst in PHP nach recent(): recent()s LIMIT gilt ueber ALLE
     * Geraete eines Standorts zusammen - bei einem meldungsreichen Standort
     * koennten aeltere Meldungen GENAU dieses einen Miniservers sonst schon
     * vor dem Filtern aus dem Ergebnis gefallen sein, obwohl sie innerhalb
     * der Aufbewahrungsfrist liegen.
     */
    public static function recentForMsno(PDO $pdo, string $siteId, int $msno, int $limit): array
    {
        if ($limit <= 0) {
            $limit = 50;
        }
        $st = $pdo->prepare(
            'SELECT agg.ts_min AS ts, agg.last_ts_max AS last_ts, e.sev, e.src, e.msno, e.msg, '
            . 'e.room, e.detail, e.code, e.args, agg.n_summe AS n, agg.quittiert_min AS quittiert, '
            . 'agg.quittiert_at, agg.quittiert_von, COALESCE(NULLIF(u.name, \'\'), u.email) AS quittiert_name '
            . 'FROM fm_event e '
            . 'JOIN ( '
            . '  SELECT sev, src, msno, msg, MIN(ts) AS ts_min, MAX(last_ts) AS last_ts_max, '
            . '         SUM(n) AS n_summe, MAX(id) AS id_max, MIN(quittiert) AS quittiert_min, '
            // Wer und wann nur, solange ALLE Eimer quittiert sind - ein neu
            // aufgetretener Eimer hebt die Quittierung der Meldung auf.
            . '         CASE WHEN MIN(quittiert) = 1 THEN MAX(quittiert_at) END AS quittiert_at, '
            . '         CASE WHEN MIN(quittiert) = 1 THEN MAX(quittiert_von) END AS quittiert_von '
            . '  FROM fm_event WHERE site_id = ? AND msno = ? GROUP BY sev, src, msno, msg '
            . ') agg ON agg.id_max = e.id '
            . 'LEFT JOIN fm_puser u ON u.id = agg.quittiert_von '
            . 'WHERE e.site_id = ? AND e.msno = ? '
            . 'ORDER BY agg.last_ts_max DESC, agg.ts_min DESC LIMIT ' . (int)$limit
        );
        $st->execute(array($siteId, $msno, $siteId, $msno));
        return $st->fetchAll();
    }

    /**
     * Quittiert (oder hebt die Quittierung wieder auf) ALLE Eimer einer
     * Meldung - nicht nur einen einzelnen fm_event.id, weil recent() mehrere
     * Eimer zu einer angezeigten Zeile zusammenfasst (siehe dort) und ein nur
     * teilweise quittierter Fall weiter mitgezaehlt haette.
     */
    public static function quittieren(
        PDO $pdo,
        string $siteId,
        string $sev,
        string $src,
        int $msno,
        string $msg,
        bool $quittiert,
        ?int $von = null,
        ?int $at = null
    ): void {
        // Wer und wann (Popup-Redesign, Zeitleiste im Meldungsdetail) nur
        // beim Quittieren; Aufheben leert beides.
        $up = $pdo->prepare(
            'UPDATE fm_event SET quittiert = ?, quittiert_at = ?, quittiert_von = ? '
            . 'WHERE site_id = ? AND sev = ? AND src = ? AND msno = ? AND msg = ?'
        );
        $up->execute(array($quittiert ? 1 : 0, $quittiert ? $at : null, $quittiert ? $von : null, $siteId, $sev, $src, $msno, $msg));
        // Alarmmanagement (Spec 5.3): eine quittierte Meldung loest bei
        // ihrer Wiederkehr erneut aus - dafuer verschwinden ihre
        // Alarmzustaende. Nur beim Quittieren, nicht beim Zuruecknehmen.
        // Erst hier geladen, damit Events keine harte Abhaengigkeit bekommt.
        if ($quittiert) {
            require_once __DIR__ . '/AlarmLauf.php';
            AlarmLauf::zustaendeZuMeldungLoeschen($pdo, $siteId, $sev, $src, $msno, $msg);
        }
    }

    /** Loescht ALLE Eimer einer Meldung endgueltig - dieselbe Gruppierung wie quittieren(). */
    public static function loeschen(PDO $pdo, string $siteId, string $sev, string $src, int $msno, string $msg): void
    {
        $del = $pdo->prepare(
            'DELETE FROM fm_event WHERE site_id = ? AND sev = ? AND src = ? AND msno = ? AND msg = ?'
        );
        $del->execute(array($siteId, $sev, $src, $msno, $msg));
        require_once __DIR__ . '/AlarmLauf.php';
        AlarmLauf::zustaendeZuMeldungLoeschen($pdo, $siteId, $sev, $src, $msno, $msg);
    }

    /**
     * Entfernt Meldungen eines Standorts, die ihre Aufbewahrungsfrist
     * ueberschritten haben. Angetrieben vom Poll, wie Metrics::prune() -
     * auf Shared Hosting gibt es keinen Cron.
     *
     * Arbeitet in Zeitscheiben (PRUNE_BATCH je Anweisung) und prueft die
     * Frist VOR jeder Scheibe: eine bereits abgelaufene Frist loescht dann
     * nichts mehr, statt noch eine Scheibe ueber das Budget hinaus zu
     * beginnen.
     *
     * Anders als Metrics::prune() (das ueber ALLE Standorte rotiert) ist
     * dieser Aufruf schon auf einen Standort eingeschraenkt - der Sync-Poll,
     * der ihn antreibt, kennt seinen Standort ohnehin.
     */
    public static function prune(PDO $pdo, string $siteId, ?int $keepDays, int $now, float $deadline): int
    {
        if ($keepDays === null) {
            return 0;   // unbegrenzt
        }
        if ($keepDays <= 0) {
            $keepDays = self::RETENTION_DAYS;
        }
        $cutoff = $now - $keepDays * 86400;

        $del = $pdo->prepare(
            'DELETE FROM fm_event WHERE site_id = ? AND ts < ? LIMIT ' . (int)self::PRUNE_BATCH
        );

        $deleted = 0;
        while (microtime(true) < $deadline) {
            $del->execute(array($siteId, $cutoff));
            $n = $del->rowCount();
            $deleted += $n;
            if ($n < self::PRUNE_BATCH) {
                break;
            }
        }
        return $deleted;
    }
}
