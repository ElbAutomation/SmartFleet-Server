<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM\Ui;

use PDO;

final class Loeschfolgen
{
    private const STANDORT = array(
        'miniserver' => 'fm_miniserver',
        'tresor' => 'fm_vault_entry',
        'freigaben' => 'fm_chart_freigabe',
        'dashboards' => 'fm_dashboard',
        'schemas' => 'fm_schema',
    );

    private const TRESOR_DATEIEN = array(
        'tresor_projekt' => 'SELECT site_id, COUNT(*) AS n FROM fm_ms_projekt WHERE abgelegt = 1 AND schluessel_tresor IS NOT NULL GROUP BY site_id',
        'tresor_eigene' => 'SELECT site_id, COUNT(*) AS n FROM fm_ms_projekt_custom WHERE schluessel_tresor IS NOT NULL GROUP BY site_id',

        'tresor_backups' => 'SELECT site_id, COUNT(*) AS n FROM fm_backup WHERE schluessel_tresor IS NOT NULL GROUP BY site_id',
    );

    public static function standorte(PDO $pdo, ?array $siteIds = null): array
    {
        $roh = array();
        foreach (self::STANDORT as $k => $tabelle) {
            foreach ($pdo->query('SELECT site_id, COUNT(*) AS n FROM ' . $tabelle . ' GROUP BY site_id')->fetchAll() as $r) {
                $roh[(string)$r['site_id']][$k] = (int)$r['n'];
            }
        }
        foreach (self::TRESOR_DATEIEN as $k => $sql) {
            foreach ($pdo->query($sql)->fetchAll() as $r) {
                $roh[(string)$r['site_id']][$k] = (int)$r['n'];
            }
        }
        $ids = $siteIds === null ? array_keys($roh) : $siteIds;
        $out = array();
        foreach ($ids as $id) {
            foreach (array_merge(array_keys(self::STANDORT), array_keys(self::TRESOR_DATEIEN)) as $k) {
                $out[$id][$k] = isset($roh[$id][$k]) ? $roh[$id][$k] : 0;
            }
        }
        return $out;
    }

    public static function miniserver(PDO $pdo, string $siteId): array
    {
        $out = array();
        $st = $pdo->prepare('SELECT msno FROM fm_miniserver WHERE site_id = ?');
        $st->execute(array($siteId));
        foreach ($st->fetchAll() as $r) {
            $out[(int)$r['msno']] = array('backups' => 0, 'freigaben' => 0);
        }
        foreach (array('backups' => 'fm_backup', 'freigaben' => 'fm_chart_freigabe') as $k => $tabelle) {
            $st = $pdo->prepare('SELECT msno, COUNT(*) AS n FROM ' . $tabelle . ' WHERE site_id = ? GROUP BY msno');
            $st->execute(array($siteId));
            foreach ($st->fetchAll() as $r) {
                $ms = (int)$r['msno'];
                if (!isset($out[$ms])) {
                    $out[$ms] = array('backups' => 0, 'freigaben' => 0);
                }
                $out[$ms][$k] = (int)$r['n'];
            }
        }
        return $out;
    }

    public static function tresorZuletzt(PDO $pdo): array
    {
        $out = array();
        $sql = "SELECT site_id, MAX(updated_at) AS z FROM fm_vault_entry WHERE entry_key NOT LIKE 'manuell:%' GROUP BY site_id";
        foreach ($pdo->query($sql)->fetchAll() as $r) {
            $out[(string)$r['site_id']] = (int)$r['z'];
        }
        return $out;
    }

    public static function tresorStand(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare("SELECT COUNT(*) AS n, MAX(CASE WHEN entry_key NOT LIKE 'manuell:%' THEN updated_at END) AS z"
            . ' FROM fm_vault_entry WHERE site_id = ?');
        $st->execute(array($siteId));
        $r = $st->fetch();
        return array('eintraege' => $r ? (int)$r['n'] : 0, 'zuletzt' => $r && $r['z'] !== null ? (int)$r['z'] : 0);
    }
}
