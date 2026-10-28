<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;
use RuntimeException;

require_once __DIR__ . '/PrefixedPdo.php';

final class Db
{

    public static function connect(array $cfg): PDO
    {
        $prefix = (isset($cfg['table_prefix']) && $cfg['table_prefix'] !== '')
            ? $cfg['table_prefix'] : 'fm_';
        $pdo = new PrefixedPdo($cfg['dsn'], (string)$cfg['user'], (string)$cfg['pass'], array(
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_PERSISTENT         => false,
        ), $prefix);

        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    public static function splitStatements(string $sql): array
    {

        $sql = preg_replace('/^[ \t]*--.*$/m', '', $sql);

        $sql = preg_replace('#/\*.*?\*/#s', '', $sql);

        $out = array();
        foreach (explode(';', $sql) as $frag) {
            $frag = trim($frag);
            if ($frag !== '') {
                $out[] = $frag;
            }
        }
        return $out;
    }

    public static function migrate(PDO $pdo, int $warten = 2, ?string $schemaDir = null): array
    {
        self::metaTabelle($pdo);
        $name = self::migrationsSperre($pdo);
        $st = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $st->execute(array($name, $warten));
        if ((int)$st->fetchColumn() !== 1) {
            return array();
        }
        try {
            $done = self::angewandt($pdo);
            $applied = array();
            foreach (self::schemaDateien($schemaDir) as $f) {
                $datei = basename($f);
                if (in_array($datei, $done, true)) {
                    continue;
                }
                $sql = file_get_contents($f);
                if ($sql === false) {
                    throw new RuntimeException('Schemadatei nicht lesbar: ' . $datei);
                }

                foreach (self::splitStatements($sql) as $stmt) {
                    $pdo->exec($stmt);
                }
                $done[]    = $datei;
                $applied[] = $datei;
                $ins = $pdo->prepare('INSERT INTO fm_meta (k, v) VALUES (?, ?) '
                                   . 'ON DUPLICATE KEY UPDATE v = VALUES(v)');
                $ins->execute(array('schema_applied', json_encode(array_values($done))));
            }
            return $applied;
        } finally {
            $pdo->prepare('DO RELEASE_LOCK(?)')->execute(array($name));
        }
    }

    public static function migrateWennNoetig(PDO $pdo, int $warten = 2, ?string $schemaDir = null): array
    {
        try {
            $done = self::angewandt($pdo);
        } catch (\PDOException $e) {
            return self::migrate($pdo, $warten, $schemaDir);
        }
        foreach (self::schemaDateien($schemaDir) as $f) {
            if (!in_array(basename($f), $done, true)) {
                return self::migrate($pdo, $warten, $schemaDir);
            }
        }
        return array();
    }

    public static function ausstehend(PDO $pdo, ?string $schemaDir = null): array
    {
        self::metaTabelle($pdo);
        $done = self::angewandt($pdo);
        $out = array();
        foreach (self::schemaDateien($schemaDir) as $f) {
            if (!in_array(basename($f), $done, true)) {
                $out[] = basename($f);
            }
        }
        return $out;
    }

    public static function migrationsSperre(PDO $pdo): string
    {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        return 'fm_mig_' . substr(sha1((string)$db), 0, 16);
    }

    private static function metaTabelle(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS fm_meta ('
            . 'k VARCHAR(64) NOT NULL PRIMARY KEY, v TEXT NOT NULL'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci');
    }

    private static function angewandt(PDO $pdo): array
    {
        $row = $pdo->query("SELECT v FROM fm_meta WHERE k = 'schema_applied'")->fetch();
        if (!$row || $row['v'] === '') {
            return array();
        }
        $done = json_decode($row['v'], true);
        return is_array($done) ? $done : array();
    }

    private static function schemaDateien(?string $schemaDir): array
    {
        $files = glob(($schemaDir !== null ? rtrim($schemaDir, '/') : __DIR__ . '/../schema') . '/*.sql');
        $files = ($files === false) ? array() : $files;
        sort($files);
        return $files;
    }
}
