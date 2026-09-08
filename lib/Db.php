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

    public static function migrate(PDO $pdo): array
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS fm_meta ('
            . 'k VARCHAR(64) NOT NULL PRIMARY KEY, v TEXT NOT NULL'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci');

        $done = array();
        $st = $pdo->query("SELECT v FROM fm_meta WHERE k = 'schema_applied'");
        $row = $st->fetch();
        if ($row && $row['v'] !== '') {
            $done = json_decode($row['v'], true);
            if (!is_array($done)) {
                $done = array();
            }
        }

        $files = glob(__DIR__ . '/../schema/*.sql');
        sort($files);
        $applied = array();
        foreach ($files as $f) {
            $name = basename($f);
            if (in_array($name, $done, true)) {
                continue;
            }
            $sql = file_get_contents($f);
            if ($sql === false) {
                throw new RuntimeException('Schemadatei nicht lesbar: ' . $name);
            }

            foreach (self::splitStatements($sql) as $stmt) {
                $pdo->exec($stmt);
            }
            $done[]    = $name;
            $applied[] = $name;
        }

        $ins = $pdo->prepare('INSERT INTO fm_meta (k, v) VALUES (?, ?) '
                           . 'ON DUPLICATE KEY UPDATE v = VALUES(v)');
        $ins->execute(array('schema_applied', json_encode(array_values($done))));
        return $applied;
    }
}
