<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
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

final class Gateways
{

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

            $msno = isset($vorab['nummern'][$id]) ? $vorab['nummern'][$id] : 0;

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

    public static function seriennummer(string $typ, string $id): string
    {
        if ($id === '') {
            return '-';
        }
        return $typ !== 'esp32' ? mb_substr($id, 0, \FM\Store::LOXBERRY_ID_LAENGE) : $id;
    }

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
