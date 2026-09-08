<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM;

use RuntimeException;

final class Config
{
    private static $cache = null;

    public static function load(string $path = null): array
    {
        if (self::$cache !== null && $path === null) {
            return self::$cache;
        }
        $p = ($path === null) ? __DIR__ . '/../config.php' : $path;
        if (!is_file($p)) {
            throw new RuntimeException('config.php fehlt - config.sample.php kopieren und ausfuellen');
        }
        $cfg = require $p;
        if (!is_array($cfg)) {
            throw new RuntimeException('config.php liefert kein Array');
        }
        foreach (array('db', 'partner_id', 'srv_chain', 'srv_seed', 'ca_seed') as $k) {
            if (!isset($cfg[$k]) || $cfg[$k] === '' || $cfg[$k] === array()) {
                throw new RuntimeException('config.php: Schluessel fehlt oder ist leer: ' . $k);
            }
        }

        foreach (array('dsn', 'user') as $k) {
            if (!isset($cfg['db'][$k]) || $cfg['db'][$k] === '') {
                throw new RuntimeException('config.php: Schluessel fehlt oder ist leer: db.' . $k);
            }
        }
        if (!array_key_exists('pass', $cfg['db'])) {
            throw new RuntimeException('config.php: Schluessel fehlt oder ist leer: db.pass');
        }
        if ($path === null) {
            self::$cache = $cfg;
        }
        return $cfg;
    }
}
