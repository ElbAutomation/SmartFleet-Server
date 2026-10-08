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

    public static function zeilen(PDO $pdo, string $siteId, int $now): array
    {
        $store = new Store($pdo);
        $geraete = $store->geraete($siteId);
        $einzeln = count($geraete) <= 1;
        $site = $store->siteById($siteId);
        $schwere = Events::schwereJeMsno($pdo, $siteId);
        $anzahl = array();
        $st = $pdo->prepare('SELECT device_id, COUNT(*) AS n FROM fm_nummer WHERE site_id = ? AND art = ? AND device_id IS NOT NULL GROUP BY device_id');
        $st->execute(array($siteId, Nummern::ART_MS));
        foreach ($st->fetchAll() as $r) {
            $anzahl[(string)$r['device_id']] = (int)$r['n'];
        }
        $aus = array();
        foreach ($geraete as $g) {
            $id = (string)$g['id'];
            $msno = 0;
            try {
                $msno = Nummern::geraetMsno($pdo, $id);
            } catch (\RuntimeException $e) {
                $msno = 0;
            }

            $ls = $einzeln
                ? (isset($site['last_seen']) && $site['last_seen'] !== null ? (int)$site['last_seen'] : null)
                : ($g['last_seen'] !== null ? (int)$g['last_seen'] : null);
            $alter = $ls !== null ? $now - $ls : null;
            $zustand = Miniservers::zustandAgent($ls, $alter);
            if (isset($schwere[$msno])) {
                $zustand = Miniservers::schlechterer($zustand, $schwere[$msno]);
            }
            $alias = $store->siteById($siteId, $id);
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
