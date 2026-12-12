<?php
declare(strict_types=1);

namespace FM;

use PDO;

/**
 * Schluessel-Wert-Ablage fm_meta (Serveroptimierung M31). Vorher hatten
 * sieben Klassen eigene metaGet/metaSet-Paare und fuenf Stellen je einen
 * eigenen Riegel aus INSERT IGNORE + bedingtem UPDATE.
 */
final class Meta
{
    public static function get(PDO $pdo, string $k): ?string
    {
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array($k));
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    }

    /** @param string[] $keys @return array<string,string> nur vorhandene Schluessel */
    public static function viele(PDO $pdo, array $keys): array
    {
        if (count($keys) === 0) {
            return array();
        }
        $st = $pdo->prepare('SELECT k, v FROM fm_meta WHERE k IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
        $st->execute(array_values($keys));
        $aus = array();
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) {
            $aus[(string)$r[0]] = (string)$r[1];
        }
        return $aus;
    }

    public static function set(PDO $pdo, string $k, string $v): void
    {
        $pdo->prepare('INSERT INTO fm_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute(array($k, $v));
    }

    public static function loeschen(PDO $pdo, string $k): void
    {
        $pdo->prepare('DELETE FROM fm_meta WHERE k = ?')->execute(array($k));
    }

    /**
     * Setzt $neu nur, wenn der Wert noch $alt ist (null = Zeile fehlt).
     * true heisst: dieser Aufruf hat gewonnen.
     */
    public static function cas(PDO $pdo, string $k, ?string $alt, string $neu): bool
    {
        if ($alt === null) {
            $st = $pdo->prepare('INSERT IGNORE INTO fm_meta (k, v) VALUES (?, ?)');
            $st->execute(array($k, $neu));
            return $st->rowCount() === 1;
        }
        $st = $pdo->prepare('UPDATE fm_meta SET v = ? WHERE k = ? AND v = ?');
        $st->execute(array($neu, $k, $alt));
        return $st->rowCount() === 1;
    }

    /**
     * Flottenweiter Riegel: true fuer genau einen Aufrufer je $abstand
     * Sekunden. Ein Statement: fehlt die Zeile, legt das INSERT sie an
     * (rowCount 1); sonst setzt das UPDATE den Zeitstempel nur, wenn der
     * alte mindestens $abstand zurueckliegt (rowCount 2). Bleibt der Wert,
     * meldet MySQL/MariaDB ohne CLIENT_FOUND_ROWS 0 betroffene Zeilen - auch
     * fuer einen zweiten Aufrufer in derselben Sekunde.
     */
    public static function riegel(PDO $pdo, string $k, int $now, int $abstand): bool
    {
        $st = $pdo->prepare('INSERT INTO fm_meta (k, v) VALUES (?, ?) '
            . 'ON DUPLICATE KEY UPDATE v = IF(CAST(v AS SIGNED) <= ?, VALUES(v), v)');
        $st->execute(array($k, (string)$now, $now - $abstand));
        return $st->rowCount() > 0;
    }
}
