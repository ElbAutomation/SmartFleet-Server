<?php
// Welche Version darf eingespielt werden, welche soll automatisch kommen
// (Spec 2026-09-28-server-updates, Abschnitt 9.3). Reine Entscheidung,
// kein Dateisystem, keine Datenbank.
declare(strict_types=1);

namespace FM\Update;

use FM\Version;

final class Wahl
{
    /**
     * Manuell: neuer als installiert, PHP reicht, KEINE Pflichtstufe
     * dazwischen. $m braucht v, php_min, stufen.
     */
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

    /**
     * Automatisch: hoechste Version mit datum <= upd und passender PHP-Version;
     * davor jede Pflichtstufe. Eine Pflichtstufe, die selbst nicht in Frage
     * kommt, begrenzt das Ziel auf die Versionen vor ihr.
     *
     * @return array Eintraege der Versionsliste in Einspielreihenfolge
     */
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

    /** Alle Eintraege neuer als $installiert, aufsteigend. */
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
