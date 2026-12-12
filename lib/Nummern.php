<?php
declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/Store.php';

use PDO;

/**
 * Standortweite Nummern fuer Geraete und Miniserver - Spec
 * 2026-10-06-mehrere-geraete, Abschnitte 3.2, 5.2, 5.3. Die einzige Stelle, die
 * lokale Nummern der Geraete kennt; hinter der API-Grenze (FM\Uebersetzung)
 * gibt es nur noch standortweite msno.
 *
 * Besitz: Daten zu einem Miniserver nimmt der Server nur vom Besitzer
 * (fm_nummer.device_id) an. Ein anderes Geraet uebernimmt ihn, wenn der
 * Besitzer ihn in seiner letzten gemeldeten Liste nicht mehr fuehrt
 * (Umzug) oder entfernt wurde - sonst ist es ein Konflikt.
 */
final class Nummern
{
    const ART_GERAET = 'geraet';
    const ART_MS     = 'ms';
    const SERIAL_MAX = 190;

    /** @var array<string,array<int,string>> site_id => [msno => device_id] der Geraete */
    private static $geraete = array();

    public static function cacheLeeren(): void
    {
        self::$geraete = array();
    }

    /** Nummer fuer ein neues Geraet: 0 fuer das erste eines Standorts, sonst die naechste freie. */
    public static function geraetAnlegen(PDO $pdo, string $siteId, string $deviceId): int
    {
        $msno = self::mitZaehlerEinfuegen($pdo, $siteId, self::ART_GERAET, '', $deviceId);
        unset(self::$geraete[$siteId]);
        return $msno;
    }

    public static function geraetMsno(PDO $pdo, string $deviceId): int
    {
        $st = $pdo->prepare('SELECT msno FROM fm_nummer WHERE device_id = ? AND art = ?');
        $st->execute(array($deviceId, self::ART_GERAET));
        $m = $st->fetchColumn();
        if ($m === false) {
            throw new \RuntimeException('Geraet ohne Nummer: ' . $deviceId);
        }
        return (int)$m;
    }

    /**
     * Ist diese msno ein Geraet (LoxBerry oder Gateway) statt eines
     * Miniservers? Ein Standort ganz ohne Nummerntabelle (roh angelegter
     * Altbestand) behaelt die alte Regel: 0 ist das Geraet.
     */
    public static function istGeraet(PDO $pdo, string $siteId, int $msno): bool
    {
        $g = self::geraeteDes($pdo, $siteId);
        if (count($g) === 0) {
            return $msno === 0;
        }
        return isset($g[$msno]);
    }

    /** @return int[] msno aller Geraete des Standorts (Altbestand ohne Tabelle: [0]) */
    public static function geraeteNummern(PDO $pdo, string $siteId): array
    {
        $g = array_keys(self::geraeteDes($pdo, $siteId));
        sort($g);
        return count($g) > 0 ? $g : array(0);
    }

    public static function geraetZuMsno(PDO $pdo, string $siteId, int $msno): ?string
    {
        $g = self::geraeteDes($pdo, $siteId);
        return isset($g[$msno]) ? $g[$msno] : null;
    }

    /** @return array<int,string> */
    private static function geraeteDes(PDO $pdo, string $siteId): array
    {
        if (!isset(self::$geraete[$siteId])) {
            $st = $pdo->prepare('SELECT msno, device_id FROM fm_nummer WHERE site_id = ? AND art = ?');
            $st->execute(array($siteId, self::ART_GERAET));
            $m = array();
            foreach ($st->fetchAll() as $r) {
                $m[(int)$r['msno']] = (string)$r['device_id'];
            }
            self::$geraete[$siteId] = $m;
        }
        return self::$geraete[$siteId];
    }

    /**
     * Zaehler statt MAX()+1: atomar (LAST_INSERT_ID(expr) gibt es in MySQL und
     * MariaDB) und ohne Wiederverwendung geloeschter Nummern.
     */
    private static function naechste(PDO $pdo, string $siteId): int
    {
        $st = $pdo->prepare('UPDATE fm_site SET msno_next = LAST_INSERT_ID(msno_next + 1) WHERE id = ?');
        $st->execute(array($siteId));
        if ($st->rowCount() !== 1) {
            throw new \RuntimeException('Standort unbekannt: ' . $siteId);
        }
        return (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn() - 1;
    }

    /**
     * Lokale Nummer eines Geraets -> standortweite msno, mit Besitzpruefung.
     * $serial leer = nicht bekannt (ident kam in dieser Probe nicht mit).
     *
     * @return array ['msno' => int, 'annehmen' => bool, 'besitzer' => ?string]
     */
    public static function lokalAufloesen(PDO $pdo, array $geraet, int $lokal, string $serial, int $now): array
    {
        $siteId = (string)$geraet['site_id'];
        $dev    = (string)$geraet['id'];
        $serial = mb_substr($serial, 0, self::SERIAL_MAX);
        $msno   = null;

        $l = self::lokalZeile($pdo, $dev, $lokal);
        $n = $l !== null ? self::nummerZeile($pdo, $siteId, (int)$l['msno']) : null;
        if ($n !== null && $serial !== '') {
            if ((string)$n['serial'] === '') {
                $andere = self::nachSerial($pdo, $siteId, $serial);
                if ($andere !== null && (int)$andere['msno'] !== (int)$n['msno']) {
                    // Schritt 4: den vorlaeufigen Eintrag in den bekannten
                    // zusammenfuehren. Seine Daten (hoechstens die seit dem
                    // Erstkontakt) fallen weg - umschreiben ueber alle Tabellen
                    // lohnt fuer einen Sammellauf nicht.
                    (new Store($pdo))->deleteMiniserver($siteId, (int)$n['msno']);
                    require_once __DIR__ . '/BackupStore.php';
                    BackupStore::miniserverAblageEntfernen($siteId, (int)$n['msno']);
                    $msno = (int)$andere['msno'];
                } else {
                    $pdo->prepare('UPDATE fm_nummer SET serial = ? WHERE site_id = ? AND msno = ?')
                        ->execute(array($serial, $siteId, (int)$n['msno']));
                    $msno = (int)$n['msno'];
                }
            } elseif ((string)$n['serial'] === $serial) {
                $msno = (int)$n['msno'];
            }
            // sonst Schritt 5: ein anderer Miniserver auf derselben lokalen
            // Nummer - unten neu aufloesen.
        } elseif ($n !== null) {
            $msno = (int)$n['msno'];
        }

        if ($msno === null) {
            $bekannt = $serial !== '' ? self::nachSerial($pdo, $siteId, $serial) : null;
            $msno = $bekannt !== null ? (int)$bekannt['msno'] : self::neuerMiniserver($pdo, $siteId, $serial, $dev, $lokal);
        }
        $pdo->prepare('INSERT INTO fm_lokal (device_id,lokal_no,msno,zuletzt) VALUES (?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE msno = VALUES(msno), zuletzt = VALUES(zuletzt)')
            ->execute(array($dev, $lokal, $msno, $now));
        return self::besitzPruefen($pdo, $siteId, $msno, $dev);
    }

    /** Nur nachschlagen, nichts anlegen; null = unbekannt oder nicht im Besitz des Geraets. */
    public static function lokalNachschlagen(PDO $pdo, array $geraet, int $lokal): ?int
    {
        $l = self::lokalZeile($pdo, (string)$geraet['id'], $lokal);
        if ($l === null) {
            return null;
        }
        $b = self::besitzer($pdo, (string)$geraet['site_id'], (int)$l['msno']);
        return $b === (string)$geraet['id'] ? (int)$l['msno'] : null;
    }

    /**
     * Fuer Verweise ausserhalb der Miniserver-Liste (Uploads, Meldungen,
     * Tresor, Chartwerte): eine bekannte lokale Nummer nachschlagen, eine
     * unbekannte anlegen - OHNE "zuletzt" zu setzen. Nur die Liste selbst
     * sagt, dass das Geraet einen Miniserver fuehrt; ein Tresoreintrag fuer
     * einen abgewaehlten Miniserver darf ihn nicht zurueckholen.
     * null = die lokale Nummer zeigt auf einen Miniserver eines anderen Geraets.
     */
    public static function lokalAnlegen(PDO $pdo, array $geraet, int $lokal): ?int
    {
        $dev = (string)$geraet['id'];
        $siteId = (string)$geraet['site_id'];
        $l = self::lokalZeile($pdo, $dev, $lokal);
        if ($l !== null && self::nummerZeile($pdo, $siteId, (int)$l['msno']) !== null) {
            return self::lokalNachschlagen($pdo, $geraet, $lokal);
        }
        $msno = self::neuerMiniserver($pdo, $siteId, '', $dev, $lokal);
        $pdo->prepare('INSERT INTO fm_lokal (device_id,lokal_no,msno,zuletzt) VALUES (?,?,?,NULL) '
            . 'ON DUPLICATE KEY UPDATE msno = VALUES(msno), zuletzt = NULL')
            ->execute(array($dev, $lokal, $msno));
        return $msno;
    }

    /** Kennt die Nummerntabelle diese msno? (Bestand ohne Zuordnung: nein) */
    public static function bekannt(PDO $pdo, string $siteId, int $msno): bool
    {
        return self::nummerZeile($pdo, $siteId, $msno) !== null;
    }

    /** @return array<int,int> msno => lokale Nummer, nur Miniserver im Besitz des Geraets */
    public static function rueckKarte(PDO $pdo, array $geraet): array
    {
        $st = $pdo->prepare('SELECT l.msno, l.lokal_no FROM fm_lokal l '
            . 'JOIN fm_nummer n ON n.site_id = ? AND n.msno = l.msno AND n.device_id = l.device_id AND n.art = ? '
            . 'WHERE l.device_id = ?');
        $st->execute(array((string)$geraet['site_id'], self::ART_MS, (string)$geraet['id']));
        $k = array();
        foreach ($st->fetchAll() as $r) {
            $k[(int)$r['msno']] = (int)$r['lokal_no'];
        }
        return $k;
    }

    /**
     * Fuer die Standortseite: je Miniserver der Besitzer und die anderen
     * Geraete, die ihn ebenfalls in ihrer aktuellen Liste fuehren (Konflikt,
     * Spec 5.3) - dieselbe Regel wie fuehrtNoch(), fuer alle auf einmal.
     *
     * @return array<int,array{besitzer:?string,konflikt:string[]}>
     */
    public static function miniserverZuordnung(PDO $pdo, string $siteId): array
    {
        $aus = array();
        $st = $pdo->prepare('SELECT msno, device_id FROM fm_nummer WHERE site_id = ? AND art = ?');
        $st->execute(array($siteId, self::ART_MS));
        foreach ($st->fetchAll() as $r) {
            $aus[(int)$r['msno']] = array('besitzer' => $r['device_id'] === null ? null : (string)$r['device_id'], 'konflikt' => array());
        }
        $st = $pdo->prepare('SELECT l.msno, l.device_id, l.zuletzt, d.liste_at FROM fm_lokal l '
            . 'JOIN fm_device d ON d.id = l.device_id WHERE d.site_id = ?');
        $st->execute(array($siteId));
        foreach ($st->fetchAll() as $r) {
            $n = (int)$r['msno'];
            $dev = (string)$r['device_id'];
            if (!isset($aus[$n]) || $aus[$n]['besitzer'] === $dev || $r['zuletzt'] === null) {
                continue;
            }
            if ($r['liste_at'] === null || (int)$r['zuletzt'] >= (int)$r['liste_at']) {
                $aus[$n]['konflikt'][] = $dev;
            }
        }
        return $aus;
    }

    /** Das Geraet hat eine vollstaendige Miniserver-Liste gemeldet (Probe mit 'ms'). */
    public static function listeGemeldet(PDO $pdo, string $deviceId, int $now): void
    {
        $pdo->prepare('UPDATE fm_device SET liste_at = ? WHERE id = ?')->execute(array($now, $deviceId));
    }

    public static function besitzer(PDO $pdo, string $siteId, int $msno): ?string
    {
        $n = self::nummerZeile($pdo, $siteId, $msno);
        return ($n === null || $n['device_id'] === null) ? null : (string)$n['device_id'];
    }

    /** Spec 4.3: Miniserver bleiben ohne Besitzer, Verweise und die Geraetenummer fallen weg. */
    public static function geraetEntfernen(PDO $pdo, string $deviceId): void
    {
        $pdo->prepare('UPDATE fm_nummer SET device_id = NULL WHERE device_id = ? AND art = ?')
            ->execute(array($deviceId, self::ART_MS));
        $pdo->prepare('DELETE FROM fm_nummer WHERE device_id = ? AND art = ?')
            ->execute(array($deviceId, self::ART_GERAET));
        $pdo->prepare('DELETE FROM fm_lokal WHERE device_id = ?')->execute(array($deviceId));
        self::cacheLeeren();
    }

    private static function besitzPruefen(PDO $pdo, string $siteId, int $msno, string $dev): array
    {
        $b = self::besitzer($pdo, $siteId, $msno);
        if ($b === $dev) {
            return array('msno' => $msno, 'annehmen' => true, 'besitzer' => $dev);
        }
        if ($b === null || !self::fuehrtNoch($pdo, $b, $msno)) {
            $pdo->prepare('UPDATE fm_nummer SET device_id = ? WHERE site_id = ? AND msno = ?')
                ->execute(array($dev, $siteId, $msno));
            return array('msno' => $msno, 'annehmen' => true, 'besitzer' => $dev);
        }
        return array('msno' => $msno, 'annehmen' => false, 'besitzer' => $b);
    }

    /**
     * Fuehrt das Geraet den Miniserver in seiner letzten gemeldeten Liste?
     * Massgeblich ist liste_at (letzte Probe MIT ms-Liste), nicht last_seen:
     * ein Sync ohne Probe darf dem Geraet nichts wegnehmen. liste_at NULL
     * (Bestandsgeraet vor seinem ersten Sync nach dem Update) gilt als fuehrend.
     */
    private static function fuehrtNoch(PDO $pdo, string $dev, int $msno): bool
    {
        $st = $pdo->prepare('SELECT MAX(l.zuletzt) AS z, MAX(d.liste_at) AS liste FROM fm_lokal l '
            . 'JOIN fm_device d ON d.id = l.device_id WHERE l.device_id = ? AND l.msno = ?');
        $st->execute(array($dev, $msno));
        $r = $st->fetch();
        if (!$r || $r['z'] === null) {
            return false;
        }
        return $r['liste'] === null || (int)$r['z'] >= (int)$r['liste'];
    }

    /**
     * Neue Nummer fuer einen Miniserver. Das ERSTE Geraet eines Standorts
     * (msno 0) behaelt seine lokale Nummer, solange sie frei ist: ein Standort
     * mit genau einem LoxBerry nummeriert damit weiter wie general.json, so
     * wie vor den mehreren Geraeten. Der Zaehler wird dabei ueber die Nummer
     * gehoben. Alle anderen Geraete bekommen die naechste Zaehlernummer.
     */
    private static function neuerMiniserver(PDO $pdo, string $siteId, string $serial, string $dev, int $lokal = 0): int
    {
        if ($lokal > 0 && self::geraetZuMsno($pdo, $siteId, 0) === $dev && self::nummerZeile($pdo, $siteId, $lokal) === null) {
            $pdo->prepare('UPDATE fm_site SET msno_next = GREATEST(msno_next, ?) WHERE id = ?')
                ->execute(array($lokal + 1, $siteId));
            try {
                $pdo->prepare('INSERT INTO fm_nummer (site_id,msno,art,serial,device_id) VALUES (?,?,?,?,?)')
                    ->execute(array($siteId, $lokal, self::ART_MS, $serial, $dev));
                return $lokal;
            } catch (\PDOException $e) {
                // Ein gleichzeitiger Lauf hat die Nummer eben belegt: dann
                // eben eine Zaehlernummer.
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
            }
        }
        return self::mitZaehlerEinfuegen($pdo, $siteId, self::ART_MS, $serial, $dev);
    }

    /**
     * Naechste Zaehlernummer einfuegen. Die Identitaetsregel (oben) belegt
     * Nummern ausserhalb des Zaehlers und hebt ihn erst danach - ein
     * gleichzeitiger Lauf kann den Zaehler also auf einer schon vergebenen
     * Nummer finden. Dann die naechste; ein Duplicate-Key ist in MySQL und
     * MariaDB SQLSTATE 23000.
     */
    private static function mitZaehlerEinfuegen(PDO $pdo, string $siteId, string $art, string $serial, string $dev): int
    {
        for ($versuch = 0; ; $versuch++) {
            $msno = self::naechste($pdo, $siteId);
            try {
                $pdo->prepare('INSERT INTO fm_nummer (site_id,msno,art,serial,device_id) VALUES (?,?,?,?,?)')
                    ->execute(array($siteId, $msno, $art, $serial, $dev));
                return $msno;
            } catch (\PDOException $e) {
                if ($e->getCode() !== '23000' || $versuch >= 20) {
                    throw $e;
                }
            }
        }
    }

    private static function lokalZeile(PDO $pdo, string $dev, int $lokal): ?array
    {
        $st = $pdo->prepare('SELECT * FROM fm_lokal WHERE device_id = ? AND lokal_no = ?');
        $st->execute(array($dev, $lokal));
        $r = $st->fetch();
        return $r ? $r : null;
    }

    private static function nummerZeile(PDO $pdo, string $siteId, int $msno): ?array
    {
        $st = $pdo->prepare('SELECT * FROM fm_nummer WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $r = $st->fetch();
        return $r ? $r : null;
    }

    private static function nachSerial(PDO $pdo, string $siteId, string $serial): ?array
    {
        $st = $pdo->prepare('SELECT * FROM fm_nummer WHERE site_id = ? AND art = ? AND serial = ? ORDER BY msno LIMIT 1');
        $st->execute(array($siteId, self::ART_MS, $serial));
        $r = $st->fetch();
        return $r ? $r : null;
    }
}
