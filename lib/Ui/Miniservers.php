<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use PDO;

require_once __DIR__ . '/Fleet.php';

final class Miniservers
{

    const SORT_SPALTEN = array(
        'site_name', 'msno', 'name', 'serial', 'mstype', 'firmware', 'project',
        'last_seen', 'alter_s', 'zustand',
    );

    const ZUSTAND_LISTE = array('error', 'warn', 'info', 'ok');

    private static $zustandsRang = array(
        'error' => 0,
        'warn'  => 1,
        'info'  => 2,
        'ok'    => 3,
    );

    public static function rows(PDO $pdo, int $now): array
    {
        $ms = $pdo->query(
            'SELECT m.site_id, s.name AS site_name, m.msno, m.name, m.serial, '
            . 'm.mstype, m.firmware, m.project, m.reachable, m.last_seen, m.latitude, m.longitude '
            . 'FROM fm_miniserver m JOIN fm_site s ON s.id = m.site_id '
            . 'ORDER BY s.name, m.msno'
        )->fetchAll();

        $out = array();
        foreach ($ms as $r) {
            $lastSeen  = ($r['last_seen'] !== null) ? (int)$r['last_seen'] : null;
            $alterS    = ($lastSeen !== null) ? ($now - $lastSeen) : null;
            $reachable = (int)$r['reachable'] === 1;

            $out[] = array(
                'site_id'   => (string)$r['site_id'],
                'site_name' => (string)$r['site_name'],
                'msno'      => (int)$r['msno'],
                'name'      => (string)$r['name'],
                'serial'    => (string)$r['serial'],
                'mstype'    => (string)$r['mstype'],
                'firmware'  => (string)$r['firmware'],
                'project'   => (string)$r['project'],
                'reachable' => $reachable,
                'last_seen' => $lastSeen,
                'alter_s'   => $alterS,
                'zustand'   => self::zustand($lastSeen, $alterS, $reachable),
                'lat'       => ($r['latitude']  !== null) ? (float)$r['latitude']  : null,
                'lon'       => ($r['longitude'] !== null) ? (float)$r['longitude'] : null,
            );
        }

        return $out;
    }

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

    public static function schlechterer(string $a, string $b): string
    {
        $ra = isset(self::$zustandsRang[$a]) ? self::$zustandsRang[$a] : 99;
        $rb = isset(self::$zustandsRang[$b]) ? self::$zustandsRang[$b] : 99;
        return ($ra <= $rb) ? $a : $b;
    }

    public static function geraetUrl(string $siteId, int $msno): string
    {
        return 'miniserver.php?' . http_build_query(array('site' => $siteId, 'msno' => $msno));
    }

    public static function filtern(array $rows, string $zustand): array
    {
        if ($zustand === '' || !in_array($zustand, self::ZUSTAND_LISTE, true)) {
            return $rows;
        }
        return array_values(array_filter($rows, function ($r) use ($zustand) {
            return $r['zustand'] === $zustand;
        }));
    }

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

                return PHP_INT_MIN;
            }
            return $v;
        };

        usort($rows, function ($a, $b) use ($wert, $absteigend) {
            $va = $wert($a);
            $vb = $wert($b);
            $cmp = ($va === $vb) ? 0 : (($va < $vb) ? -1 : 1);
            if ($cmp === 0) {
                $cmp = strcmp($a['site_name'], $b['site_name']);
            }
            if ($cmp === 0) {
                $cmp = $a['msno'] <=> $b['msno'];
            }
            return $absteigend ? -$cmp : $cmp;
        });

        return $rows;
    }
}
