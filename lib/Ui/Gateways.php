<?php
declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/../Store.php';
require_once __DIR__ . '/../Nummern.php';
require_once __DIR__ . '/../Events.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../GeraeteUpdate.php';
require_once __DIR__ . '/Miniservers.php';

use FM\Events;
use FM\GeraeteUpdate;
use FM\Lang;
use FM\Nummern;
use FM\Store;
use PDO;

/**
 * Gateways eines Standorts fuer die Standortseite (Spec
 * 2026-10-06-mehrere-geraete, 6; gewaehlt: Variante B, eigene Tabelle ueber
 * den Miniservern). "Gateway" ist der sichtbare Begriff fuer LoxBerry mit
 * Plugin und SmartFleet-Gateway, wie auf Website und im Handbuch.
 */
final class Gateways
{
    /**
     * Eine Zeile je Gateway, das primaere zuerst: id, msno, name, name_sync, typ
     * ('loxberry'|'esp32'), serial, version (Plugin beim LoxBerry, Firmware
     * beim Gateway), miniserver (Anzahl), last_seen, alter_s, zustand,
     * update (verfuegbare Version oder null).
     */
    public static function zeilen(PDO $pdo, string $siteId, int $now, ?array $vorab = null): array
    {
        if ($vorab === null) {
            $st = $pdo->prepare('SELECT * FROM fm_site WHERE id = ?');
            $st->execute(array($siteId));
            $row = $st->fetch();
            if (!$row) {
                return array();
            }
            $vorab = self::vorab($pdo, array($row))[$siteId];
        }
        $geraete = $vorab['geraete'];
        $einzeln = count($geraete) <= 1;
        $site = $vorab['site'];
        $schwere = $vorab['schwere'];
        $anzahl = $vorab['anzahl'];
        $aus = array();
        foreach ($geraete as $g) {
            $id = (string)$g['id'];
            // Ohne Zeile in fm_nummer: 0, wie Nummern::geraetMsno() mit Ausnahme.
            $msno = isset($vorab['nummern'][$id]) ? $vorab['nummern'][$id] : 0;
            // Bei einem Gateway gilt wie bisher das last_seen des Standorts.
            $ls = $einzeln
                ? (isset($site['last_seen']) && $site['last_seen'] !== null ? (int)$site['last_seen'] : null)
                : ($g['last_seen'] !== null ? (int)$g['last_seen'] : null);
            $alter = $ls !== null ? $now - $ls : null;
            $zustand = Miniservers::zustandAgent($ls, $alter);
            if (isset($schwere[$msno])) {
                $zustand = Miniservers::schlechterer($zustand, $schwere[$msno]);
            }
            $alias = Store::siteMitGeraet($site, $g);
            $gateway = (string)$g['typ'] === 'esp32';
            $aus[] = array(
                'id' => $id, 'msno' => $msno,
                'name' => Miniservers::loxberryName($alias),
                // Der gemeldete Name (ohne Anzeigenamen), fuer "Zuruecksetzen".
                'name_sync' => isset($g['name_sync']) && $g['name_sync'] !== null ? (string)$g['name_sync'] : '',
                'typ' => $gateway ? 'esp32' : 'loxberry',
                'serial' => $g['serial'] === null ? '' : (string)$g['serial'],
                'version' => $gateway ? (string)$g['version'] : (string)$g['agent_version'],
                'miniserver' => isset($anzahl[$id]) ? $anzahl[$id] : 0,
                'last_seen' => $ls, 'alter_s' => $alter, 'zustand' => $zustand,
                'update' => GeraeteUpdate::verfuegbarFuerSite($pdo, $alias),
            );
        }
        return $aus;
    }

    /**
     * Alles, was zeilen() je Standort braucht, fuer mehrere Standorte mit je
     * einer Abfrage (Serveroptimierung M15: die Gateway-Liste las bis 1.6.3
     * je Standort 5 und je Geraet 3 Mal, bei 50 Standorten rund 410 Abfragen
     * alle 15 s).
     *
     * @param array[] $siteRows Zeilen aus fm_site
     * @return array<string,array> site_id => site, geraete, schwere, anzahl, nummern
     */
    /** $schwere: Events::schwereJeMsno() je Standort, falls schon gelesen (site.php). */
    public static function vorab(PDO $pdo, array $siteRows, ?array $schwere = null): array
    {
        $aus = array();
        foreach ($siteRows as $s) {
            $aus[(string)$s['id']] = array('site' => $s, 'geraete' => array(), 'schwere' => array(),
                                           'anzahl' => array(), 'nummern' => array());
        }
        if (count($aus) === 0) {
            return $aus;
        }
        $ids = array_keys($aus);
        $in = implode(',', array_fill(0, count($ids), '?'));
        foreach ((new Store($pdo))->geraeteVieler($ids) as $sid => $liste) {
            $aus[$sid]['geraete'] = $liste;
        }
        if ($schwere === null) {
            $schwere = count($ids) === 1
                ? array($ids[0] => Events::schwereJeMsno($pdo, $ids[0]))
                : Events::schwereAlleStandorte($pdo);
        }
        foreach ($schwere as $sid => $je) {
            if (isset($aus[$sid])) {
                $aus[$sid]['schwere'] = $je;
            }
        }
        // Nummern der Geraete und Miniserver je Besitzer: wenige Zeilen je
        // Standort, gezaehlt wird in PHP.
        $st = $pdo->prepare('SELECT site_id, device_id, art, msno FROM fm_nummer WHERE site_id IN (' . $in . ') '
            . 'AND device_id IS NOT NULL AND art IN (?, ?)');
        $st->execute(array_merge($ids, array(Nummern::ART_MS, Nummern::ART_GERAET)));
        foreach ($st->fetchAll() as $r) {
            $sid = (string)$r['site_id'];
            $dev = (string)$r['device_id'];
            if ((string)$r['art'] === Nummern::ART_MS) {
                $aus[$sid]['anzahl'][$dev] = (isset($aus[$sid]['anzahl'][$dev]) ? $aus[$sid]['anzahl'][$dev] : 0) + 1;
            } else {
                $aus[$sid]['nummern'][$dev] = (int)$r['msno'];
            }
        }
        return $aus;
    }

    /**
     * Seriennummer fuer die Anzeige: die LoxBerry-ID gilt ueberall nur mit 12
     * Zeichen (Nutzerwunsch 2026-10-07, Store::LOXBERRY_ID_LAENGE) - gespeichert
     * wird ohnehin nicht mehr; die Kuerzung hier faengt einen Bestand vor
     * Migration 068 ab. Die Kennung eines SmartFleet-Gateways bleibt ganz.
     */
    public static function seriennummer(string $typ, string $id): string
    {
        if ($id === '') {
            return '-';
        }
        return $typ !== 'esp32' ? mb_substr($id, 0, \FM\Store::LOXBERRY_ID_LAENGE) : $id;
    }

    /**
     * Vermerk unter dem Namen eines Miniservers: "ueber <Gateway>" (nur bei
     * mehreren Gateways), "ohne Gateway" oder Konflikt. null = kein Vermerk.
     *
     * @param array $zuordnung ein Eintrag aus Nummern::miniserverZuordnung()
     * @param array $namen     Gatewaykennung => Anzeigename
     * @return array|null ['klasse' => string, 'text' => string]
     */
    public static function vermerk(array $zuordnung, array $namen, bool $mehrere): ?array
    {
        $name = function (?string $id) use ($namen): string {
            return ($id !== null && isset($namen[$id])) ? (string)$namen[$id] : (string)$id;
        };
        if ($zuordnung['besitzer'] === null) {
            return array('klasse' => 'fm-via-ohne', 'text' => Lang::t('site.ohne_gateway'));
        }
        if (count($zuordnung['konflikt']) > 0) {
            return array('klasse' => 'fm-via-konflikt', 'text' => Lang::t('site.ueber_gateway', $name($zuordnung['besitzer']))
                . ' · ' . Lang::t('site.auch_gemeldet', implode(', ', array_map($name, $zuordnung['konflikt']))));
        }
        if (!$mehrere) {
            return null;
        }
        return array('klasse' => '', 'text' => Lang::t('site.ueber_gateway', $name($zuordnung['besitzer'])));
    }
}
