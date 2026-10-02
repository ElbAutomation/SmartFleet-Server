<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Update;

use FM\Version;

final class Wahl
{

    public static function manuell(string $installiert, array $m, string $php): array
    {
        if (Version::vergleiche($m['v'], $installiert) <= 0) {
            return array('ok' => false, 'code' => 'nicht_neuer', 'stufe' => '');
        }
        if (version_compare($php, $m['php_min'], '<')) {
            return array('ok' => false, 'code' => 'php', 'stufe' => $m['php_min']);
        }
        $stufen = $m['stufen'];
        usort($stufen, array(Version::class, 'vergleiche'));
        foreach ($stufen as $s) {
            if (Version::vergleiche($s, $installiert) > 0 && Version::vergleiche($s, $m['v']) < 0) {
                return array('ok' => false, 'code' => 'stufe', 'stufe' => $s);
            }
        }
        return array('ok' => true, 'code' => '', 'stufe' => '');
    }

    public static function auto(string $installiert, array $versionen, ?int $upd, bool $maintenance, string $php): array
    {
        if (!$maintenance || $upd === null) {
            return array();
        }
        $kand = array();
        foreach ($versionen as $e) {
            if (Version::vergleiche($e['v'], $installiert) > 0 && $e['datum'] <= $upd
                && version_compare($php, $e['php_min'], '>=')) {
                $kand[$e['v']] = $e;
            }
        }
        $sperre = null;
        foreach ($versionen as $e) {
            if ($e['stufe'] && Version::vergleiche($e['v'], $installiert) > 0 && !isset($kand[$e['v']])
                && ($sperre === null || Version::vergleiche($e['v'], $sperre) < 0)) {
                $sperre = $e['v'];
            }
        }
        if ($sperre !== null) {
            foreach (array_keys($kand) as $v) {
                if (Version::vergleiche((string)$v, $sperre) > 0) {
                    unset($kand[$v]);
                }
            }
        }
        if (count($kand) === 0) {
            return array();
        }
        uksort($kand, function ($a, $b): int {
            return Version::vergleiche((string)$a, (string)$b);
        });
        $ziel = end($kand);
        $weg = array();
        foreach ($kand as $v => $e) {
            if ($e['stufe'] && Version::vergleiche((string)$v, $ziel['v']) < 0) {
                $weg[] = $e;
            }
        }
        $weg[] = $ziel;
        return $weg;
    }

    public static function neuere(string $installiert, array $versionen): array
    {
        $out = array();
        foreach ($versionen as $e) {
            if (Version::vergleiche($e['v'], $installiert) > 0) {
                $out[] = $e;
            }
        }
        usort($out, function (array $a, array $b): int {
            return Version::vergleiche($a['v'], $b['v']);
        });
        return $out;
    }
}
