<?php
// Dateisystem-Arbeit des Updaters (Spec 2026-09-28-server-updates,
// Abschnitt 9). Jede Datei wird ueber eine Zwischendatei + rename
// geschrieben: Ein paralleler Aufruf liest dann entweder die alte oder die
// neue Fassung, nie eine halbe.
declare(strict_types=1);

namespace FM\Update;

use RuntimeException;

final class Dateien
{
    public static function hash(string $pfad): ?string
    {
        if (!is_file($pfad)) {
            return null;
        }
        $h = @hash_file('sha256', $pfad);
        return $h === false ? null : $h;
    }

    public static function schreiben(string $ziel, string $inhalt): void
    {
        $dir = dirname($ziel);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('verzeichnis:' . $dir);
        }
        $tmp = $ziel . '.fmupd';
        if (@file_put_contents($tmp, $inhalt) !== strlen($inhalt)) {
            @unlink($tmp);
            throw new RuntimeException('schreiben:' . $ziel);
        }
        if (!@rename($tmp, $ziel)) {
            @unlink($tmp);
            throw new RuntimeException('umbenennen:' . $ziel);
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($ziel, true);
        }
    }

    /**
     * Kopiert ab $pos, bis $bis erreicht ist - mindestens eine Datei. Liefert
     * die naechste Position. $jeDatei(string $pfad, int $bytes) meldet jede
     * geschriebene Datei (Update-Protokoll).
     */
    public static function kopieren(string $von, string $nach, array $pfade, int $pos, float $bis, ?callable $jeDatei = null): int
    {
        $n = count($pfade);
        for ($i = $pos; $i < $n; $i++) {
            if ($i > $pos && microtime(true) >= $bis) {
                return $i;
            }
            $p = (string)$pfade[$i];
            $inhalt = @file_get_contents($von . '/' . $p);
            if ($inhalt === false) {
                throw new RuntimeException('lesen:' . $p);
            }
            self::schreiben($nach . '/' . $p, $inhalt);
            if ($jeDatei !== null) {
                $jeDatei($p, strlen($inhalt));
            }
        }
        return $n;
    }

    public static function loeschen(string $root, array $pfade, ?callable $jeDatei = null): void
    {
        foreach ($pfade as $p) {
            $z = $root . '/' . $p;
            if (is_file($z)) {
                if (!@unlink($z)) {
                    throw new RuntimeException('loeschen:' . $p);
                }
                if ($jeDatei !== null) {
                    $jeDatei((string)$p);
                }
            }
        }
    }

    /**
     * Pfade, deren naechstes vorhandenes Verzeichnis nicht beschreibbar ist.
     * Geprueft wird das VERZEICHNIS, nicht die Datei: schreiben() legt dort
     * eine Zwischendatei an und benennt sie um.
     */
    public static function schreibbar(string $root, array $pfade): array
    {
        $nicht = array();
        foreach ($pfade as $p) {
            $d = dirname($root . '/' . $p);
            while (!is_dir($d) && $d !== dirname($d)) {
                $d = dirname($d);
            }
            if (!is_writable($d)) {
                $nicht[] = (string)$p;
            }
        }
        return $nicht;
    }

    /** Pfade, deren Inhalt nicht zum erwarteten Hash passt (oder die fehlen). */
    public static function abweichend(string $root, array $dateien): array
    {
        $out = array();
        foreach ($dateien as $p => $h) {
            if (self::hash($root . '/' . $p) !== $h) {
                $out[] = (string)$p;
            }
        }
        return $out;
    }

    public static function entfernen(string $pfad): void
    {
        if (is_link($pfad) || is_file($pfad)) {
            @unlink($pfad);
            return;
        }
        if (!is_dir($pfad)) {
            return;
        }
        $eintraege = scandir($pfad);
        foreach ($eintraege === false ? array() : $eintraege as $e) {
            if ($e !== '.' && $e !== '..') {
                self::entfernen($pfad . '/' . $e);
            }
        }
        @rmdir($pfad);
    }
}
