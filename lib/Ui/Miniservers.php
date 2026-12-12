<?php
// Miniserver-Uebersicht: eine Zeile je MINISERVER, ueber alle Standorte
// hinweg - Gegenstueck zu Fleet::rows() (eine Zeile je Standort).
//
// Ein Standort hat genau einen LoxBerry, aber beliebig viele Miniserver -
// diese Ansicht ist die flache Sicht auf alle Miniserver zusammen, was der
// Partner als "die Flotte" versteht. fm_site und fm_miniserver sind beide
// VARCHAR(190) mit derselben Collation (utf8mb4_unicode_ci) - kein Fanout
// wie bei Fleet::rows() (dort verdichten drei der vier Abfragen ueber
// GROUP BY von einer 1:n-Beziehung auf einen Standort; hier ist die Zeile
// bereits die kleinste Einheit). ZWEI Abfragen, unabhaengig von der Zahl
// der Standorte/Miniserver: die Zeilen selbst, plus EINE zusaetzliche fuer
// die Meldungsschwere aller Standorte (Events::schwereAlleStandorte()) -
// dieselbe Vier-Abfragen-Disziplin wie Fleet::rows(), nur mit zwei statt
// vier, weil hier kein Backup-/Erreichbarkeits-Fanout noetig ist.
declare(strict_types=1);

namespace FM\Ui;

use PDO;
use FM\Events;

require_once __DIR__ . '/Fleet.php';
require_once __DIR__ . '/../Events.php';

final class Miniservers
{
    // Erlaubte Sortierspalten. Fest im Code, weil der Parameter aus der
    // Query-Zeichenkette kommt - er landet nie in SQL (sortiert wird ein
    // PHP-Array), aber ohne Weissliste koennte ein unbekannter Schluessel
    // die Sortierung mit einer PHP-Warnung zum Absturz bringen.
    const SORT_SPALTEN = array(
        'site_name', 'msno', 'name', 'serial', 'mstype', 'firmware', 'project',
        'last_seen', 'alter_s', 'zustand',
    );

    // Dieselbe Liste und Rangfolge wie Fleet::ZUSTAND_LISTE - ein Partner,
    // der beide Uebersichten kennt, soll nicht zwei verschiedene
    // Farb-/Wortsysteme lernen muessen.
    const ZUSTAND_LISTE = array('error', 'warn', 'info', 'ok');

    private static $zustandsRang = array(
        'error' => 0,
        'warn'  => 1,
        'info'  => 2,
        'ok'    => 3,
    );

    /**
     * Baut die Miniserver-Uebersicht: eine Zeile je Eintrag aus
     * fm_miniserver, mit dem Namen seines Standorts. ZWEI Abfragen
     * (Klassenkommentar).
     *
     * lat/lon sind die EIGENEN Koordinaten dieses Miniservers (nicht
     * gemittelt wie bei Fleet::koordinaten() fuer die Standortkarte - hier
     * ist die Zeile bereits die kleinste Einheit) und NULL, wenn er keine
     * gemeldet hat.
     *
     * @param ?array $erlaubteStandorte Rollen pro Standort (2026-09-17):
     *   null = alle (Vorgabe) - kein Nutzerkontext, z.B. ein interner
     *   Aufrufer ohne Sitzung. Sonst ein Array site_id => rolle (Rueckgabe
     *   von FM\Rollen::standorteVon()); ein leeres Array filtert alles weg.
     *   Gefiltert wird NACH der Abfrage in PHP (array_filter auf die bereits
     *   geladenen Zeilen), damit die Abfragenzahl (Klassenkommentar)
     *   weiterhin stimmt - dieselbe Technik wie Fleet::rows().
     * @return array Liste von Zeilen mit site_id, site_name, msno, name,
     *   serial, mstype, firmware, project, reachable, last_seen, alter_s,
     *   zustand, lat, lon
     */
    public static function rows(PDO $pdo, int $now, ?array $erlaubteStandorte = null): array
    {
        // name kommt wie in Store::miniservers() als COALESCE(NULLIF(display_name,''),
        // name) - der manuell vergebene Anzeigename (settings_miniserver_umbenennen()
        // in site.php) soll auch hier gelten, nicht nur auf der Standort- und der
        // Geraete-Detailseite (die beide ueber Store::miniservers() laufen). Diese
        // Abfrage ist eine EIGENE, zu Store::miniservers() parallele SQL-Fassung
        // (siehe Klassenkommentar: standortuebergreifend statt je Standort) - dieselbe
        // COALESCE-Formel, keine zweite Fassung mit eigener Semantik.
        $ms = $pdo->query(
            'SELECT m.site_id, s.name AS site_name, m.msno, '
            . 'COALESCE(NULLIF(m.display_name, \'\'), m.name) AS name, m.serial, '
            . 'm.mstype, m.firmware, m.project, m.reachable, m.last_seen, m.latitude, m.longitude '
            . 'FROM fm_miniserver m JOIN fm_site s ON s.id = m.site_id '
            . 'ORDER BY s.name, m.msno'
        )->fetchAll();

        if ($erlaubteStandorte !== null) {
            $ms = array_values(array_filter($ms, function (array $r) use ($erlaubteStandorte): bool {
                return array_key_exists((string)$r['site_id'], $erlaubteStandorte);
            }));
        }

        // Zweite, standortuebergreifende Abfrage (Events::schwereAlleStandorte(),
        // siehe dort) - dieselbe offene Fehler-/Warnmeldung, die site.php und
        // die Geraete-Detailseite je Standort einmischen, sonst zeigte diese
        // Uebersicht "OK" fuer ein Geraet mit einer offenen Fehlermeldung.
        $schwere = Events::schwereAlleStandorte($pdo);

        $out = array();
        foreach ($ms as $r) {
            $sid       = (string)$r['site_id'];
            $msno      = (int)$r['msno'];
            $lastSeen  = ($r['last_seen'] !== null) ? (int)$r['last_seen'] : null;
            $alterS    = ($lastSeen !== null) ? ($now - $lastSeen) : null;
            $reachable = (int)$r['reachable'] === 1;

            $zustand = self::zustand($lastSeen, $alterS, $reachable);
            if (isset($schwere[$sid][$msno])) {
                $zustand = self::schlechterer($zustand, $schwere[$sid][$msno]);
            }

            $out[] = array(
                'site_id'   => $sid,
                'site_name' => (string)$r['site_name'],
                'msno'      => $msno,
                'name'      => (string)$r['name'],
                'serial'    => (string)$r['serial'],
                'mstype'    => (string)$r['mstype'],
                'firmware'  => (string)$r['firmware'],
                'project'   => (string)$r['project'],
                'reachable' => $reachable,
                'last_seen' => $lastSeen,
                'alter_s'   => $alterS,
                'zustand'   => $zustand,
                'lat'       => ($r['latitude']  !== null) ? (float)$r['latitude']  : null,
                'lon'       => ($r['longitude'] !== null) ? (float)$r['longitude'] : null,
            );
        }

        return $out;
    }

    /**
     * Rein VERBINDUNGSbasierter Zustand EINES Miniservers - bewusst enger
     * gefasst als Fleet::zustand() (kein Backup, keine Fehlermeldungen).
     * Wer eine offene Meldung dazu kennt (Events::schwereJeMsno()/
     * schwereAlleStandorte()), mischt sie ueber schlechterer() ein - siehe
     * rows() weiter oben sowie site.php/miniserver.php's Detailseite. Diese
     * Funktion allein liefert deshalb kein vollstaendiges Bild, nur den
     * Verbindungsanteil davon. 'info' und 'error' verwenden dieselbe
     * Schwelle wie Fleet (Fleet::STALE_S), NICHT kopiert, aus genau dem in
     * CLAUDE.md/AlarmPruefung.php begruendeten Grund: zwei Fassungen derselben Zahl
     * laufen sonst auseinander.
     *
     * OEFFENTLICH, damit Ui\Site die Uebersicht EINES Standorts aus seinen
     * bereits geladenen Inventarzeilen (Site::daten()['inventar']) selbst
     * aufbauen kann, ohne eine zweite, redundante Abfrage ueber
     * Miniservers::rows() - dieselbe kanonische Berechnung, keine zweite
     * Fassung, die auseinanderlaufen koennte.
     */
    public static function zustand(?int $lastSeen, ?int $alterS, bool $reachable): string
    {
        if ($lastSeen === null) {
            return 'info';
        }
        if ($alterS !== null && $alterS > Fleet::STALE_S) {
            return 'error';
        }
        if (!$reachable) {
            return 'warn';
        }
        return 'ok';
    }

    /**
     * Zustand des Geraets auf msno 0 (LoxBerry oder SmartFleet-Gateway): es
     * IST die Verbindung des Standorts, deshalb zusaetzlich zu zustand() die
     * Vorwarnung "Verbindung verzoegert" ab Fleet::VERZOEGERT_S - dieselbe
     * Einteilung wie die Verbindungskachel des Standorts.
     */
    public static function zustandAgent(?int $lastSeen, ?int $alterS): string
    {
        $z = self::zustand($lastSeen, $alterS, true);
        if ($z === 'ok' && $alterS !== null && $alterS > Fleet::VERZOEGERT_S) {
            return 'warn';
        }
        return $z;
    }

    /**
     * Liefert den schlechteren zweier Zustaende (Dringlichkeitsreihenfolge
     * wie ZUSTAND_LISTE: error vor warn vor info vor ok). Fuer site.php: der
     * verbindungsbasierte Zustand eines Geraets (zustand()) und eine offene
     * Meldung dazu (Events::schwereJeMsno()) sollen sich gegenseitig nur
     * VERSCHLECHTERN koennen, nie verbessern - eine offene Fehlermeldung darf
     * ein sonst "ok" wirkendes Geraet nicht wieder gruen erscheinen lassen,
     * aber ein error-Zustand aus der Verbindung darf umgekehrt nicht durch
     * eine bloss offene warn-Meldung auf "warn" heruntergestuft werden.
     */
    public static function schlechterer(string $a, string $b): string
    {
        $ra = isset(self::$zustandsRang[$a]) ? self::$zustandsRang[$a] : 99;
        $rb = isset(self::$zustandsRang[$b]) ? self::$zustandsRang[$b] : 99;
        return ($ra <= $rb) ? $a : $b;
    }

    /**
     * URL zur Geraete-Detailseite (miniserver.php im Detail-Modus) - eine
     * einzige Stelle fuer diese Verlinkung, damit die eigene Liste UND
     * site.php's Inventar-Tabelle exakt dieselbe Form erzeugen. msno=0
     * steht fuer den LoxBerry selbst, ueber msno=0 gibt es in fm_miniserver
     * keine eigene Zeile - siehe ms_geraet_finden() in miniserver.php.
     */
    public static function geraetUrl(string $siteId, int $msno): string
    {
        return 'miniserver.php?' . http_build_query(array('site' => $siteId, 'msno' => $msno));
    }

    /**
     * Der Anzeigename des LoxBerry selbst - derselbe Ruecksetzwert an ALLEN
     * drei Stellen, die ihn brauchen (site.php's Kopfzeile, miniserver.php's
     * ms_geraet_finden(), systemchart.php's Breadcrumb): ein Standort, an dem noch
     * kein Sync-Zyklus mit updateLoxberryName() lief, hat keinen eigenen
     * Namen in fm_site.loxberry_name.
     */
    public static function loxberryName(array $site): string
    {
        return (isset($site['loxberry_name']) && $site['loxberry_name'] !== null && $site['loxberry_name'] !== '')
            ? (string)$site['loxberry_name'] : 'LoxBerry';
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
     * Sortiert nach einer Spalte aus der Weissliste. Tie-Break zuerst nach
     * Standortname, dann nach msno - sonst haengt die Reihenfolge mehrerer
     * Miniserver desselben Standorts bei Gleichstand vom Sortieralgorithmus
     * ab (PHP 7.4s usort ist NICHT stabil).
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
                // NULL (last_seen/alter_s bei "noch nie gesehen") gilt als
                // kleinster Wert - wie in Fleet::sortieren().
                return PHP_INT_MIN;
            }
            return $v;
        };

        usort($rows, function ($a, $b) use ($wert, $absteigend) {
            $va = $wert($a);
            $vb = $wert($b);
            $cmp = ($va === $vb) ? 0 : (($va < $vb) ? -1 : 1);
            if ($cmp !== 0) {
                return $absteigend ? -$cmp : $cmp;
            }
            $cmpSite = strcmp($a['site_name'], $b['site_name']);
            if ($cmpSite !== 0) {
                return $absteigend ? -$cmpSite : $cmpSite;
            }
            // Zweite Stufe IMMER aufsteigend nach Miniserver-Nummer
            // (Nutzerwunsch 2026-09-14) - unabhaengig von der Richtung der
            // Hauptspalte: 1, 2, 3 innerhalb eines Standorts bleibt gleich,
            // ob die Standorte selbst A-Z oder Z-A sortiert sind.
            return $a['msno'] <=> $b['msno'];
        });

        return $rows;
    }
}
