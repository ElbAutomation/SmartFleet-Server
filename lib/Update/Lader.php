<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Update;

use PDO;
use Throwable;

final class Lader
{
    const DATEIEN = array(
        'Umschlag.php', 'Update/Dateien.php', 'Update/Manifest.php', 'Update/Wahl.php',
        'Update/Fenster.php', 'Update/ZipLeser.php', 'Update/Quelle.php', 'Update/Ablauf.php',
    );

    private static $geladen = null;

    public static function basis(string $libDir, string $laufDir): string
    {
        return is_file($laufDir . '/Update/Ablauf.php') ? $laufDir : $libDir;
    }

    public static function frisch(string $libDir, string $laufDir): bool
    {
        if (self::$geladen === null) {
            return true;
        }
        clearstatcache();
        $basis = self::basis($libDir, $laufDir);
        return self::$geladen === array($basis, self::stand($basis));
    }

    private static function stand(string $dir): string
    {

        $f = $dir . '/Update/Ablauf.php';
        return @filemtime($f) . ':' . @fileinode($f);
    }

    public static function laden(string $libDir, string $laufDir): void
    {

        if (class_exists(Ablauf::class, false)) {
            return;
        }
        $basis = self::basis($libDir, $laufDir);
        self::$geladen = array($basis, self::stand($basis));
        require_once $libDir . '/B64.php';
        require_once $libDir . '/Ed.php';
        require_once $libDir . '/Version.php';

        $ausLauf = array();
        if ($basis === $laufDir) {
            $liste = json_decode((string)@file_get_contents($laufDir . '/dateien.json'), true);
            foreach (is_array($liste) ? $liste : self::DATEIEN as $d) {
                if (is_string($d) && is_file($laufDir . '/' . $d)) {
                    require_once $laufDir . '/' . $d;
                    $ausLauf[] = $d;
                }
            }
        }
        foreach (self::DATEIEN as $d) {
            if (!in_array($d, $ausLauf, true)) {
                require_once $libDir . '/' . $d;
            }
        }
    }

    public static function einfrieren(string $libDir, string $laufDir): void
    {

        Dateien::schreiben($laufDir . '/dateien.json', (string)json_encode(self::DATEIEN));
        foreach (self::DATEIEN as $d) {
            $inhalt = @file_get_contents($libDir . '/' . $d);
            if ($inhalt === false) {
                throw new \RuntimeException('lauf_kopie:' . $d);
            }
            Dateien::schreiben($laufDir . '/' . $d, $inhalt);
        }
    }

    public static function auftauen(string $laufDir): void
    {
        Dateien::entfernen($laufDir);
    }

    public static function sperrName(PDO $pdo): string
    {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        return 'fm_upd_' . substr(sha1((string)$db), 0, 16);
    }

    public static function sperren(PDO $pdo): bool
    {
        $st = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $st->execute(array(self::sperrName($pdo)));
        return (int)$st->fetchColumn() === 1;
    }

    public static function entsperren(PDO $pdo): void
    {
        $st = $pdo->prepare('DO RELEASE_LOCK(?)');
        $st->execute(array(self::sperrName($pdo)));
    }

    public static function weiterInWartung(string $root, array $cfg, PDO $pdo, int $now): void
    {
        if (!isset($cfg['data_dir']) || !is_string($cfg['data_dir']) || $cfg['data_dir'] === '') {
            return;
        }
        if (!self::sperren($pdo)) {
            return;
        }
        try {
            $laufDir = rtrim($cfg['data_dir'], '/') . '/update/lauf';
            self::laden($root . '/lib', $laufDir);
            if (!self::frisch($root . '/lib', $laufDir)) {
                return;
            }
            $ab = Ablauf::fuerInstallation($root, $cfg, $pdo);
            if ($ab->laeuft()) {
                $ab->schritt($now, 8.0);
            }
        } catch (Throwable $e) {
            error_log('fm update: Scheibe im Wartungsmodus gescheitert: ' . $e->getMessage());
        } finally {
            self::entsperren($pdo);
        }
    }
}
