<?php
// Flottenuebersicht: eine Zeile je Standort.
//
// Der teure Teil ist nicht die Laufzeit (beide Wege liegen weit unter den
// geforderten zwei Sekunden, siehe Spec 7.1), sondern die Zahl der
// gleichzeitig offenen Datenbankverbindungen - auf Shared Hosting stehen nur
// zehn zur Verfuegung, die sich alle Requests teilen (Agenten-Polls
// eingeschlossen). Deshalb GENAU VIER Abfragen, unabhaengig von der Zahl der
// Standorte. Der Zusammenbau je Standort passiert in PHP statt per JOIN -
// das umgeht die Collation-Falle zwischen Tabellen.
declare(strict_types=1);

namespace FM\Ui;

use PDO;

final class Fleet
{
    // Stumm: der Agent pollt jede Minute - 15 Minuten sind zwoelf verpasste
    // Polls und damit ein handfester Befund, kein Zufallsrauschen.
    const STALE_S = 900;

    // Verzoegert: ein einzelner verpasster Poll (bis zu zwei Minuten) ist
    // noch kein Befund, danach bis STALE_S eine Vorwarnung - fuer den
    // Standort (site.php, Verbindungskachel) und fuer das Geraet, das die
    // Verbindung haelt (LoxBerry bzw. SmartFleet-Gateway, msno 0).
    const VERZOEGERT_S = 120;

    // Ein taegliches Backup ist die Vorgabe (Spec 5.4) - zwei Tage Toleranz,
    // bevor die Uebersicht warnt statt nur zu vermerken.
    const BACKUP_WARN_S = 172800;

    // Erlaubte Sortierspalten. Fest im Code, weil der Parameter aus der
    // Query-Zeichenkette kommt - er landet nie in SQL (sortiert wird ein
    // PHP-Array), aber ohne Weissliste koennte ein unbekannter Schluessel
    // die Sortierung mit einer PHP-Warnung zum Absturz bringen.
    const SORT_SPALTEN = array(
        'name', 'last_seen', 'alter_s', 'ms_gesamt', 'ms_erreichbar',
        'backup_ts', 'backup_alter_s', 'fehler', 'zustand', 'gateways_anzahl',
    );

    // Gueltige Zustaende, in Dringlichkeitsreihenfolge - dieselbe Liste
    // bedient die Weissliste des Filters und die Sortierung nach 'zustand'
    // (dort NICHT alphabetisch: das staffelt 'warn' ans Ende, hinter 'ok').
    const ZUSTAND_LISTE = array('error', 'warn', 'info', 'ok');

    private static $zustandsRang = array(
        'error' => 0,
        'warn'  => 1,
        'info'  => 2,
        'ok'    => 3,
    );

    /**
     * Koordinate je Standort, fuer die Karte oberhalb der Standortuebersicht:
     * der Durchschnitt aus den Positionen ALLER seiner Miniserver, die eine
     * melden (fm_miniserver.latitude/longitude, siehe Migration 013 - ein
     * Standort ohne einen einzigen Miniserver mit bekannter Position taucht
     * schlicht nicht in dieser Liste auf, statt mit 0/0 vor der westafrika-
     * nischen Kueste zu landen). EIGENE, separate Abfrage statt Teil von
     * rows(): die vier dort sind mit einem Test verriegelt (t_46_fleet.php),
     * und diese Kachel wird nur auf der Standortuebersicht gebraucht, nicht
     * ueberall, wo rows() sonst noch aufgerufen wird.
     *
     * @return array site_id => ['lat'=>float,'lon'=>float]
     */
    public static function koordinaten(PDO $pdo): array
    {
        $rows = $pdo->query(
            'SELECT site_id, AVG(latitude) AS lat, AVG(longitude) AS lon '
            . 'FROM fm_miniserver '
            . 'WHERE latitude IS NOT NULL AND longitude IS NOT NULL '
            . 'GROUP BY site_id'
        )->fetchAll();

        $out = array();
        foreach ($rows as $r) {
            $out[(string)$r['site_id']] = array(
                'lat' => (float)$r['lat'],
                'lon' => (float)$r['lon'],
            );
        }
        return $out;
    }

    /**
     * Baut die Flottenuebersicht: eine Zeile je Standort aus fm_site, mit
     * Miniserver-Zahlen, dem juengsten Backup und offenen Fehlermeldungen.
     * GENAU VIER Abfragen - siehe Klassenkommentar.
     *
     * @return array Liste von Zeilen mit id, name, last_seen, alter_s,
     *   ms_gesamt, ms_erreichbar, warn_meldungen, gruende, backup_ts,
     *   backup_alter_s, fehler, zustand - gruende ist die Liste aus
     *   gruende(), fuer den Tooltip der Uebersicht (Nutzerwunsch)
     */
    public static function rows(PDO $pdo, int $now, ?array $erlaubteStandorte = null): array
    {
        // WHERE state='active' (Nutzerwunsch 2026-09-06, Standort-
        // Aktivierung): ein deaktivierter Standort soll weder in der
        // Standortuebersicht auftauchen noch vom Alarmlauf bewertet werden
        // (AlarmPruefung und AlarmLauf lesen rows()) - ohne
        // diesen Filter wuerde ein Standort, der bewusst abgeschaltet wurde
        // und erwartungsgemaess aufhoert zu pollen, kurz darauf einen
        // "Standort meldet sich nicht mehr"-Alarm ausloesen. Ein
        // deaktivierter Standort bleibt trotzdem sichtbar - im Reiter
        // "Standort Management" der Einstellungen (settings.php), der
        // direkt gegen fm_site liest, ohne diesen Filter.
        $sites  = $pdo->query(
            "SELECT s.id, s.name, s.last_seen, s.state FROM fm_site s WHERE s.state = 'active' ORDER BY s.name"
        )->fetchAll();
        // Rollen pro Standort (2026-09-17): null = alle (Vorgabe, auch fuer
        // Api\Sync::handle()'s Alarmlauf ohne Nutzerkontext - siehe dortiger
        // Aufruf, unveraendert). Ein Array - auch ein leeres - filtert VOR
        // den drei weiteren Abfragen, damit die Vier-Abfragen-Zusicherung
        // dieser Funktion unangetastet bleibt.
        if ($erlaubteStandorte !== null) {
            $sites = array_values(array_filter($sites, function (array $s) use ($erlaubteStandorte): bool {
                return array_key_exists((string)$s['id'], $erlaubteStandorte);
            }));
        }
        $ms     = $pdo->query('SELECT site_id, msno, reachable, last_seen FROM fm_miniserver')->fetchAll();
        // msno > 0: NUR echte Miniserver-Backups zaehlen fuer "wie alt ist
        // das Backup dieses Standorts". Seit 2026-09-18 sichert der Agent
        // auch sich selbst (msno = 0, das LoxBerry-Eigenbackup), und das
        // laeuft nach demselben Zeitplan - ohne diesen Filter setzte jedes
        // routinemaessige Eigenbackup die Uhr fuer den ganzen Standort
        // zurueck, waehrend die Sicherung der eigentlichen Anlage seit Tagen
        // scheitert. Der Alarm "Backup veraltet" waere damit still
        // ausgeschaltet worden, ohne dass jemand ihn abgeschaltet hat.
        //
        // Diese EINE Abfrage versorgt die Flottenuebersicht und, ueber
        // rows(), die Standortpruefungen des Alarmlaufs - dieselbe Zahl fuer beide, genau wie
        // bei STALE_S und BACKUP_WARN_S. Eine gelbe Zeile ohne Mail oder
        // eine Mail ohne gelbe Zeile entsteht so nicht.
        // Nachtrag 2026-10-06 (mehrere Geraete): Eigenbackups gibt es nicht
        // mehr nur auf msno 0, sondern auf jeder Geraetenummer.
        $backup = $pdo->query(
            'SELECT b.site_id, MAX(b.ts) AS letztes FROM fm_backup b WHERE b.msno > 0 AND NOT EXISTS '
            . "(SELECT 1 FROM fm_nummer n WHERE n.site_id = b.site_id AND n.msno = b.msno AND n.art = 'geraet') "
            . 'GROUP BY b.site_id'
        )->fetchAll();
        // Geraete je Standort fuer die Zeile und fuer last_seen.
        $geraeteJeStandort = array();
        foreach ($pdo->query('SELECT d.id, d.site_id, COALESCE(NULLIF(d.display_name, \'\'), d.name) AS name, d.typ, d.last_seen, n.msno FROM fm_device d '
            . "LEFT JOIN fm_nummer n ON n.device_id = d.id AND n.art = 'geraet' "
            . "WHERE d.state = 'active' ORDER BY d.created_at, d.id")->fetchAll() as $d) {
            $geraeteJeStandort[(string)$d['site_id']][] = array(
                'id' => (string)$d['id'], 'name' => $d['name'] === null ? '' : (string)$d['name'],
                'typ' => (string)$d['typ'], 'msno' => $d['msno'] === null ? null : (int)$d['msno'],
                'last_seen' => $d['last_seen'] === null ? null : (int)$d['last_seen'],
            );
        }
        // Beide Schweren in einer Abfrage, nach sev getrennt gezaehlt - haelt
        // die Vier-Abfragen-Zusicherung, obwohl jetzt auch 'warn' zaehlt
        // (siehe zustand(): 'error' entscheidet ueber den Fehlerzustand,
        // 'warn' ist ein weiterer Warngrund neben Backup/Miniserver).
        // quittiert = 0 (Nutzerwunsch): eine quittierte Meldung soll den
        // Standort nicht mehr in die Uebersicht ziehen, bis sie sich
        // wiederholt (Events::ingest()/note() setzt sie dann zurueck).
        $fehler = $pdo->query(
            "SELECT site_id, sev, COUNT(*) AS n FROM fm_event "
            . "WHERE sev IN ('error','warn') AND quittiert = 0 GROUP BY site_id, sev"
        )->fetchAll();

        // Miniserver je Standort zusammenzaehlen. reachable=1 allein reicht
        // NICHT - das Feld steht seit dem letzten erfolgreichen Sammellauf
        // fest und aendert sich nicht mehr, sobald der Standort selbst gar
        // nicht mehr pollt. Ohne die zusaetzliche Alterspruefung zeigte ein
        // seit Stunden stummer Standort weiterhin "1 von 1 erreichbar" -
        // ein Wert, von dem niemand mehr weiss, ob er noch stimmt. Dieselbe
        // Schwelle (STALE_S) wie fuer den Standort selbst und wie in
        // Miniservers::zustand().
        $msJeStandort = array();
        foreach ($ms as $row) {
            $sid = (string)$row['site_id'];
            if (!isset($msJeStandort[$sid])) {
                $msJeStandort[$sid] = array('gesamt' => 0, 'erreichbar' => 0);
            }
            $msJeStandort[$sid]['gesamt']++;
            $msLastSeen = ($row['last_seen'] !== null) ? (int)$row['last_seen'] : null;
            $msAktuell  = ($msLastSeen !== null) && (($now - $msLastSeen) <= self::STALE_S);
            if ((int)$row['reachable'] === 1 && $msAktuell) {
                $msJeStandort[$sid]['erreichbar']++;
            }
        }

        // MAX(ts) liefert bei GROUP BY nie NULL fuer einen vorhandenen
        // site_id - trotzdem defensiv (int)-gecastet statt blind.
        $backupJeStandort = array();
        foreach ($backup as $row) {
            $backupJeStandort[(string)$row['site_id']] = ($row['letztes'] !== null) ? (int)$row['letztes'] : null;
        }

        $fehlerJeStandort = array();
        $warnMeldungJeStandort = array();
        foreach ($fehler as $row) {
            if ($row['sev'] === 'error') {
                $fehlerJeStandort[(string)$row['site_id']] = (int)$row['n'];
            } else {
                $warnMeldungJeStandort[(string)$row['site_id']] = (int)$row['n'];
            }
        }

        $out = array();
        foreach ($sites as $s) {
            $sid = (string)$s['id'];

            // last_seen ist NULL bei einem frisch angemeldeten Standort, der
            // noch nie gepollt hat - NIE blind $now - $wert rechnen, sonst
            // steht dort das Alter seit 1970 statt "noch nie".
            $lastSeen = ($s['last_seen'] !== null) ? (int)$s['last_seen'] : null;
            // Mehrere Geraete: der Standort ist so alt wie sein stillstes
            // Geraet (Spec 2026-10-06-mehrere-geraete, 6). Ein noch nie
            // gesehenes Geraet zaehlt hier nicht - es steht in der
            // Geraeteliste und in der Verbindungsregel je Geraet.
            $geraeteHier = isset($geraeteJeStandort[$sid]) ? $geraeteJeStandort[$sid] : array();
            if (count($geraeteHier) > 1) {
                $min = null;
                foreach ($geraeteHier as $g) {
                    if ($g['last_seen'] !== null && ($min === null || $g['last_seen'] < $min)) {
                        $min = $g['last_seen'];
                    }
                }
                $lastSeen = $min;
            }
            $alterS   = ($lastSeen !== null) ? ($now - $lastSeen) : null;

            $msInfo   = isset($msJeStandort[$sid]) ? $msJeStandort[$sid] : array('gesamt' => 0, 'erreichbar' => 0);
            $backupTs = array_key_exists($sid, $backupJeStandort) ? $backupJeStandort[$sid] : null;
            $backupAlterS = ($backupTs !== null) ? ($now - $backupTs) : null;
            $fehlerN  = isset($fehlerJeStandort[$sid]) ? $fehlerJeStandort[$sid] : 0;
            $warnMeldungN = isset($warnMeldungJeStandort[$sid]) ? $warnMeldungJeStandort[$sid] : 0;

            $zeile = array(
                'last_seen'      => $lastSeen,
                'alter_s'        => $alterS,
                'fehler'         => $fehlerN,
                'warn_meldungen' => $warnMeldungN,
                'backup_alter_s' => $backupAlterS,
                'ms_gesamt'      => $msInfo['gesamt'],
                'ms_erreichbar'  => $msInfo['erreichbar'],
            );
            $gruende = self::gruende($zeile);
            $zustand = self::zustand($lastSeen, $gruende);

            $out[] = array(
                'id'             => $sid,
                'name'           => (string)$s['name'],
                'last_seen'      => $lastSeen,
                'alter_s'        => $alterS,
                'ms_gesamt'      => $msInfo['gesamt'],
                'ms_erreichbar'  => $msInfo['erreichbar'],
                'warn_meldungen' => $warnMeldungN,
                'gruende'        => $gruende,
                'backup_ts'      => $backupTs,
                'backup_alter_s' => $backupAlterS,
                'fehler'         => $fehlerN,
                'zustand'        => $zustand,
                'geraete'        => $geraeteHier,
                'gateways_anzahl' => count($geraeteHier),
            );
        }

        return $out;
    }

    /**
     * Die einzelnen Gruende, warum eine Standortzeile NICHT 'ok' ist - fuer
     * den Tooltip auf dem Zustands-Abzeichen der Uebersicht (Nutzerwunsch:
     * beim Ueberfahren mit der Maus soll sichtbar sein, WARUM ein Standort
     * nicht OK ist). zustand() leitet die Gesamtnote AUS DIESER Liste ab -
     * EINE Quelle der Wahrheit statt zweier Fassungen derselben
     * Bedingungen, die auseinanderlaufen koennten (siehe AlarmPruefung.php fuer
     * eine Mahnung, wohin das fuehrt).
     *
     * Erwartete Schluessel in $zeile (alle bis auf last_seen optional - ein
     * fehlender Schluessel gilt als "liegt nicht vor"): last_seen, alter_s,
     * fehler, warn_meldungen, backup_alter_s, ms_gesamt, ms_erreichbar -
     * siehe rows() fuer die genaue Herkunft jedes Werts.
     *
     * Liefert eine LEERE Liste, wenn last_seen NULL ist (frisch angemeldet,
     * noch nie gepollt) - das ist der eigene Zustand 'info', kein Fehlen
     * von Gruenden im Sinne von 'ok'. Ein Standort, der noch nie gepollt
     * hat, hat weder Miniserver noch ein Backup - ohne diese Ausnahme fiele
     * er unter 'error' ("meldet sich nicht mehr") und stuende rot in der
     * Uebersicht, obwohl nichts kaputt ist. Ein Bildschirm, der bei jedem
     * neuen Standort Alarm schlaegt, erzieht den Partner dazu, Rot zu
     * uebersehen.
     *
     * Ein FEHLENDES Backup (nie eines empfangen) ist bewusst KEIN Grund
     * (Nutzer-Rueckmeldung 2026-09-04, kehrt Task 10 / Ruling V13 wieder
     * um): ein frisch gekoppelter oder testweise betriebener Standort ohne
     * jemals gelaufenes Backup ist kein Fehlerfall - er hat schlicht noch
     * keins gebraucht oder bekommen. Eine Warnung soll erst entstehen, wenn
     * ein AKTIVIERTES Backup faellig war und nicht entstand oder
     * fehlschlug - das ist eine eigene, noch zu bauende Pruefung (auf einem
     * Soll-Zeitplan, nicht auf blossem NULL-Sein), kein Nachziehen dieser
     * Funktion. Ein VORHANDENES, aber altes Backup bleibt unveraendert ein
     * Grund.
     *
     * @return array<int,array{schluessel:string,schwere:string}>
     */
    public static function gruende(array $zeile): array
    {
        $lastSeen = array_key_exists('last_seen', $zeile) ? $zeile['last_seen'] : null;
        if ($lastSeen === null) {
            return array();
        }

        $out = array();

        $alterS = array_key_exists('alter_s', $zeile) ? $zeile['alter_s'] : null;
        if ($alterS !== null && $alterS > self::STALE_S) {
            $out[] = array('schluessel' => 'heartbeat', 'schwere' => 'error');
        }

        $fehlerN = isset($zeile['fehler']) ? (int)$zeile['fehler'] : 0;
        if ($fehlerN > 0) {
            $out[] = array('schluessel' => 'fehler', 'schwere' => 'error');
        }

        $backupAlterS = array_key_exists('backup_alter_s', $zeile) ? $zeile['backup_alter_s'] : null;
        if ($backupAlterS !== null && $backupAlterS > self::BACKUP_WARN_S) {
            $out[] = array('schluessel' => 'backup_alt', 'schwere' => 'warn');
        }

        $msGesamt     = isset($zeile['ms_gesamt']) ? (int)$zeile['ms_gesamt'] : 0;
        $msErreichbar = isset($zeile['ms_erreichbar']) ? (int)$zeile['ms_erreichbar'] : 0;
        if ($msErreichbar < $msGesamt) {
            $out[] = array('schluessel' => 'miniserver', 'schwere' => 'warn');
        }

        $warnMeldungN = isset($zeile['warn_meldungen']) ? (int)$zeile['warn_meldungen'] : 0;
        if ($warnMeldungN > 0) {
            $out[] = array('schluessel' => 'warn_meldung', 'schwere' => 'warn');
        }

        return $out;
    }

    /**
     * Fasst die Gruende (siehe gruende()) zu einer Gesamtnote zusammen:
     * 'info' ohne jede weitere Pruefung (last_seen NULL), sonst 'error'
     * sobald auch nur ein Grund dieser Schwere dabei ist, sonst 'warn' bei
     * mindestens einem verbleibenden Grund, sonst 'ok'.
     */
    private static function zustand(?int $lastSeen, array $gruende): string
    {
        if ($lastSeen === null) {
            return 'info';
        }
        foreach ($gruende as $g) {
            if ($g['schwere'] === 'error') {
                return 'error';
            }
        }
        return empty($gruende) ? 'ok' : 'warn';
    }

    /**
     * Filtert nach Zustand. Ein leerer oder unbekannter Wert liefert alle
     * Zeilen unveraendert zurueck - das ist die Vorgabe "alle anzeigen".
     */
    public static function filtern(array $rows, string $zustand): array
    {
        if ($zustand === '' || !in_array($zustand, self::ZUSTAND_LISTE, true)) {
            return $rows;
        }
        return array_values(array_filter($rows, function ($r) use ($zustand) {
            return $r['zustand'] === $zustand;
        }));
    }

    /**
     * Sortiert nach einer Spalte aus der Weissliste. Ein Spaltenname
     * ausserhalb von SORT_SPALTEN faellt auf die Vorgabe zurueck: nach
     * Dringlichkeit (zustand), dann nach Name - genau das, was der
     * Bildschirm in zwei Sekunden zeigen soll.
     *
     * Der Parameter landet nie in SQL - sortiert wird ein bereits
     * geladenes PHP-Array.
     */
    public static function sortieren(array $rows, string $spalte, string $richtung): array
    {
        if (!in_array($spalte, self::SORT_SPALTEN, true)) {
            $spalte = 'zustand';
        }
        $absteigend = ($richtung === 'desc');

        $wert = function (array $r) use ($spalte) {
            if ($spalte === 'zustand') {
                return isset(self::$zustandsRang[$r['zustand']]) ? self::$zustandsRang[$r['zustand']] : 99;
            }
            $v = $r[$spalte];
            if ($v === null) {
                // NULL (z.B. "noch nie gepollt") gilt als der kleinste Wert -
                // so stehen "info"/"noch nie" konsistent an einem Ende,
                // statt sich per Zufall (implizite PHP-Vergleichsregeln)
                // irgendwo einzusortieren. Alle nullbaren Spalten
                // (last_seen, alter_s, backup_ts, backup_alter_s) sind
                // numerisch - 'name' ist nie NULL.
                return PHP_INT_MIN;
            }
            return $v;
        };

        usort($rows, function ($a, $b) use ($wert, $spalte, $absteigend) {
            $va = $wert($a);
            $vb = $wert($b);
            $cmp = ($va === $vb) ? 0 : (($va < $vb) ? -1 : 1);
            if ($cmp === 0) {
                // Stabiler Zweitschluessel, damit die Reihenfolge bei
                // Gleichstand nicht vom Sortieralgorithmus abhaengt.
                $cmp = strcmp($a['name'], $b['name']);
            }
            return $absteigend ? -$cmp : $cmp;
        });

        return $rows;
    }
}
