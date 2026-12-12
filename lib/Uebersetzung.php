<?php
declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/Nummern.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Events.php';

use PDO;

/**
 * Uebersetzung zwischen lokalen Nummern eines Geraets und standortweiten msno
 * an der API-Grenze (Spec 2026-10-06-mehrere-geraete, 5.2-5.5). Fuer das erste
 * Geraet eines Bestandsstandorts ist sie die Identitaet: es behaelt msno 0 und
 * seine Miniserver ihre Nummern (Migration 065).
 *
 * Hinter dieser Grenze kennt der Server nur standortweite msno - Metrics,
 * Events, Charts, Tresor und Elementanalyse bleiben unveraendert.
 */
final class Uebersetzung
{
    /** Listen in einer Probe, deren Eintraege ein Feld msno tragen. */
    const PROBE_LISTEN = array('ch', 'cr', 'ep');
    /** Listen in der Antwort an das Geraet, deren Eintraege ein Feld msno tragen. */
    const ANTWORT_LISTEN = array('charts_auswahl', 'chart_anforderungen', 'element_pruefung');

    public static function eingang(PDO $pdo, array $geraet, array $in, int $now): array
    {
        $dev = (string)$geraet['id'];
        $g = self::nr($pdo, $geraet);
        $karte = array();
        // Ergebnisse von Nummern::lokalAnlegen je lokaler Nummer, auch null:
        // ch-Datensaetze kommen ohne ms-Liste, und jeder Chartwert kostete
        // sonst vier SELECTs - 50 Werte eines Miniservers 200 je Probe.
        // Serveroptimierung M4.
        $merk = array();
        if (isset($in['samples']) && is_array($in['samples'])) {
            // Massgeblich ist die LETZTE Liste eines Syncs: Miniserver, die
            // nur in frueheren Proben stehen, bekommen einen Zeitpunkt vor
            // liste_at und gelten damit nicht mehr als gefuehrt.
            $letzte = null;
            foreach ($in['samples'] as $i => $s) {
                if (is_array($s) && isset($s['ms']) && is_array($s['ms'])) {
                    $letzte = $i;
                }
            }
            foreach ($in['samples'] as $i => $s) {
                if (!is_array($s)) {
                    continue;
                }
                // Werte des Geraets selbst (scope 'lb') landen auf seiner Nummer.
                $s['lb_msno'] = $g;
                if (isset($s['ms']) && is_array($s['ms'])) {
                    $neu = array();
                    foreach ($s['ms'] as $m) {
                        // Kaputte Eintraege unveraendert weiterreichen:
                        // Metrics::ingest zaehlt sie als skipped.
                        if (!is_array($m) || !isset($m['msno']) || !is_numeric($m['msno']) || (int)$m['msno'] < 1) {
                            $neu[] = $m;
                            continue;
                        }
                        $lokal = (int)$m['msno'];
                        $serial = (isset($m['ident']) && is_array($m['ident']) && isset($m['ident']['serial'])
                            && is_string($m['ident']['serial'])) ? $m['ident']['serial'] : '';
                        $r = Nummern::lokalAufloesen($pdo, $geraet, $lokal, $serial, $i === $letzte ? $now : $now - 1);
                        if (!$r['annehmen']) {
                            self::konflikt($pdo, $geraet, $r, $now);
                            continue;
                        }
                        $karte[$lokal] = $r['msno'];
                        $m['msno'] = $r['msno'];
                        $neu[] = $m;
                    }
                    $s['ms'] = $neu;
                    Nummern::listeGemeldet($pdo, $dev, $now);
                }
                foreach (self::PROBE_LISTEN as $f) {
                    if (isset($s[$f]) && is_array($s[$f])) {
                        $s[$f] = self::listeEin($pdo, $geraet, $s[$f], $karte, $merk);
                    }
                }
                $in['samples'][$i] = $s;
            }
        }
        if (isset($in['events']) && is_array($in['events'])) {
            foreach ($in['events'] as $i => $e) {
                if (!is_array($e)) {
                    continue;
                }
                if (!isset($e['msno']) || !is_numeric($e['msno']) || (int)$e['msno'] <= 0) {
                    $e['msno'] = $g;
                } else {
                    $x = self::lokal($pdo, $geraet, (int)$e['msno'], $karte, $merk);
                    // Unbekannt oder nicht im Besitz: die Meldung bleibt
                    // sichtbar, am Geraet.
                    $e['msno'] = $x !== null ? $x : $g;
                }
                $in['events'][$i] = $e;
            }
        }
        if (isset($in['vault']) && is_array($in['vault'])) {
            $neu = array();
            foreach ($in['vault'] as $e) {
                if (!is_array($e) || !isset($e['entry_key']) || !is_string($e['entry_key'])) {
                    $neu[] = $e;
                    continue;
                }
                $k = self::vaultSchluesselEin($g, $e['entry_key'], function (int $lokal) use ($pdo, $geraet, $karte, &$merk) {
                    return self::lokal($pdo, $geraet, $lokal, $karte, $merk);
                });
                if ($k !== null) {
                    $e['entry_key'] = $k;
                    $neu[] = $e;
                }
            }
            $in['vault'] = $neu;
        }
        return $in;
    }

    public static function ausgang(PDO $pdo, array $geraet, array $a): array
    {
        $g = self::nr($pdo, $geraet);
        $siteId = (string)$geraet['site_id'];
        $rueck = self::rueck($pdo, $geraet);
        $zu = function (int $msno) use ($pdo, $siteId, $g, $rueck): ?int {
            return self::zurueck($pdo, $siteId, $g, $rueck, $msno);
        };
        foreach (self::ANTWORT_LISTEN as $f) {
            if (isset($a[$f]) && is_array($a[$f])) {
                $neu = array();
                foreach ($a[$f] as $e) {
                    $x = (is_array($e) && isset($e['msno'])) ? $zu((int)$e['msno']) : null;
                    if ($x !== null) {
                        $e['msno'] = $x;
                        $neu[] = $e;
                    }
                }
                $a[$f] = $neu;
            }
        }
        if (isset($a['vault_ok']) && is_array($a['vault_ok'])) {
            $neu = array();
            foreach ($a['vault_ok'] as $k) {
                $x = is_string($k) ? self::vaultSchluesselAus($g, $k, $zu) : null;
                if ($x !== null) {
                    $neu[] = $x;
                }
            }
            $a['vault_ok'] = $neu;
        }
        if (isset($a['vault_namen'])) {
            $neu = array();
            foreach ((array)$a['vault_namen'] as $k => $name) {
                $x = self::vaultSchluesselAus($g, (string)$k, $zu);
                if ($x !== null && $x !== 'tunnel') {
                    $neu[$x] = $name;
                }
            }
            $a['vault_namen'] = (object)$neu;
        }
        return $a;
    }

    /**
     * Auftraege fuer dieses Geraet: payload.msno in seine lokale Nummer
     * (Geraetenummer -> 0). Gehoert der Miniserver inzwischen einem anderen
     * Geraet, wird der Auftrag nicht geliefert, sondern verworfen.
     *
     * @return array ['liefern' => array, 'verwerfen' => int[]]
     */
    public static function auftraege(PDO $pdo, array $geraet, array $jobs): array
    {
        $g = self::nr($pdo, $geraet);
        $siteId = (string)$geraet['site_id'];
        $rueck = self::rueck($pdo, $geraet);
        $liefern = array();
        $verwerfen = array();
        foreach ($jobs as $j) {
            if (isset($j['payload']['msno']) && is_int($j['payload']['msno'])) {
                $m = $j['payload']['msno'];
                $x = $m === $g ? 0 : self::zurueck($pdo, $siteId, $g, $rueck, $m);
                if ($x === null) {
                    $verwerfen[] = (int)$j['id'];
                    continue;
                }
                $j['payload']['msno'] = $x;
            }
            $liefern[] = $j;
        }
        return array('liefern' => $liefern, 'verwerfen' => $verwerfen);
    }

    /**
     * Nummer des Geraets und Rueckkarte: der Sync liest beide einmal und
     * legt sie als '_msno'/'_rueck' an die Geraetezeile (M9); ohne sie wird
     * nachgeschlagen.
     */
    public static function nr(PDO $pdo, array $geraet): int
    {
        return isset($geraet['_msno']) ? (int)$geraet['_msno'] : Nummern::geraetMsno($pdo, (string)$geraet['id']);
    }

    /** @return array<int,int> wie Nummern::rueckKarte() */
    public static function rueck(PDO $pdo, array $geraet): array
    {
        return isset($geraet['_rueck']) ? $geraet['_rueck'] : Nummern::rueckKarte($pdo, $geraet);
    }

    /** Backup- und Projekt-Upload: lokale 0 ist das Geraet selbst; null = nicht im Besitz. */
    public static function msnoEingang(PDO $pdo, array $geraet, int $lokal, int $now): ?int
    {
        if ($lokal === 0) {
            return Nummern::geraetMsno($pdo, (string)$geraet['id']);
        }
        return Nummern::lokalAnlegen($pdo, $geraet, $lokal);
    }

    /**
     * Tresor-Schluessel vom Geraet: 'tunnel' ist das Tunnel-Passwort DIESES
     * Geraets (gesalzen mit seiner Kennung) - beim ersten Geraet bleibt es
     * 'tunnel', sonst 'tunnel<msno des Geraets>'. 'ms<lokal>' wird zur
     * standortweiten Nummer; nicht im Besitz -> null (verwerfen).
     */
    public static function vaultSchluesselEin(int $g, string $key, callable $lokal): ?string
    {
        if ($key === 'tunnel') {
            return $g === 0 ? 'tunnel' : 'tunnel' . $g;
        }
        // tunnel<n> ist der standortweite Schluessel eines Gateways - ein
        // Geraet, das ihn schickt, ueberschriebe den eines anderen.
        if (preg_match('/^tunnel[0-9]+$/', $key)) {
            return null;
        }
        if (preg_match('/^ms([0-9]{1,3})$/', $key, $m)) {
            $x = $lokal((int)$m[1]);
            return $x !== null ? 'ms' . $x : null;
        }
        return $key;
    }

    /** @param callable $zurueck function(int $msno): ?int */
    public static function vaultSchluesselAus(int $g, string $key, callable $zurueck): ?string
    {
        if ($key === ($g === 0 ? 'tunnel' : 'tunnel' . $g)) {
            return 'tunnel';
        }
        if (preg_match('/^ms([0-9]{1,6})$/', $key, $m)) {
            $x = $zurueck((int)$m[1]);
            return $x !== null ? 'ms' . $x : null;
        }
        return null;
    }

    /** Lokale Nummer -> msno; unbekannte werden angelegt, fremde ergeben null. */
    private static function lokal(PDO $pdo, array $geraet, int $lokal, array $karte, array &$merk): ?int
    {
        if (isset($karte[$lokal])) {
            return $karte[$lokal];
        }
        if (!array_key_exists($lokal, $merk)) {
            $merk[$lokal] = Nummern::lokalAnlegen($pdo, $geraet, $lokal);
        }
        return $merk[$lokal];
    }

    /**
     * Rueckweg msno -> lokale Nummer. Neben den Miniservern im Besitz des
     * Geraets reicht das ERSTE Geraet (msno 0) Nummern unveraendert durch, die
     * die Nummerntabelle gar nicht kennt - Bestand ohne Zuordnung (etwa eine
     * Chartauswahl fuer einen laengst entfernten Miniserver) verhaelt sich
     * damit wie vor den mehreren Geraeten.
     */
    private static function zurueck(PDO $pdo, string $siteId, int $g, array $rueck, int $msno): ?int
    {
        if (isset($rueck[$msno])) {
            return $rueck[$msno];
        }
        if ($g === 0 && $msno > 0 && !Nummern::bekannt($pdo, $siteId, $msno)) {
            return $msno;
        }
        return null;
    }

    private static function listeEin(PDO $pdo, array $geraet, array $liste, array $karte, array &$merk): array
    {
        $neu = array();
        foreach ($liste as $e) {
            if (!is_array($e) || !isset($e['msno']) || !is_numeric($e['msno'])) {
                $neu[] = $e;
                continue;
            }
            // Chartwerte gibt es nur fuer Miniserver (lokal ab 1); eine 0 oder
            // eine negative Nummer legte sonst einen Scheinminiserver an.
            if ((int)$e['msno'] < 1) {
                continue;
            }
            $x = self::lokal($pdo, $geraet, (int)$e['msno'], $karte, $merk);
            if ($x !== null) {
                $e['msno'] = $x;
                $neu[] = $e;
            }
        }
        return $neu;
    }

    private static function konflikt(PDO $pdo, array $geraet, array $r, int $now): void
    {
        $store = new Store($pdo);
        $besitzer = $r['besitzer'] !== null ? $store->deviceById((string)$r['besitzer']) : array();
        $wer = (isset($besitzer['name']) && $besitzer['name'] !== null && $besitzer['name'] !== '')
            ? (string)$besitzer['name'] : (string)$r['besitzer'];
        $ich = (isset($geraet['name']) && $geraet['name'] !== null && $geraet['name'] !== '')
            ? (string)$geraet['name'] : (string)$geraet['id'];
        Events::note($pdo, (string)$geraet['site_id'], 'warn', 'ms_konflikt',
            'Dieser Miniserver wird schon von Gateway ' . $wer . ' übertragen; die Daten von '
            . $ich . ' werden verworfen.', $now, (int)$r['msno'], 'ms_konflikt', array($wer, $ich));
    }
}
