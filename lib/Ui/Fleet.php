<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).












declare(strict_types=1);

namespace FM\Ui;

use PDO;
use FM\Store;



require_once __DIR__ . '/../Store.php';

final class Fleet
{


    const STALE_S = 900;



    const BACKUP_WARN_S = 172800;





    const SORT_SPALTEN = array(
        'name', 'last_seen', 'alter_s', 'ms_gesamt', 'ms_erreichbar',
        'backup_ts', 'backup_alter_s', 'fehler', 'zustand',
    );




    const ZUSTAND_LISTE = array('error', 'warn', 'neu', 'ok');

    private static $zustandsRang = array(
        'error' => 0,
        'warn'  => 1,
        'neu'   => 2,
        'ok'    => 3,
    );









    public static function rows(PDO $pdo, int $now): array
    {









        $sites  = $pdo->query(
            'SELECT s.id, s.name, s.last_seen, s.state, c.json AS config_json '
            . 'FROM fm_site s LEFT JOIN fm_site_config c ON c.site_id = s.id '
            . 'ORDER BY s.name'
        )->fetchAll();
        $ms     = $pdo->query('SELECT site_id, msno, reachable, last_seen FROM fm_miniserver')->fetchAll();
        $backup = $pdo->query('SELECT site_id, MAX(ts) AS letztes FROM fm_backup GROUP BY site_id')->fetchAll();
        $fehler = $pdo->query("SELECT site_id, COUNT(*) AS n FROM fm_event WHERE sev = 'error' GROUP BY site_id")->fetchAll();


        $msJeStandort = array();
        foreach ($ms as $row) {
            $sid = (string)$row['site_id'];
            if (!isset($msJeStandort[$sid])) {
                $msJeStandort[$sid] = array('gesamt' => 0, 'erreichbar' => 0);
            }
            $msJeStandort[$sid]['gesamt']++;
            if ((int)$row['reachable'] === 1) {
                $msJeStandort[$sid]['erreichbar']++;
            }
        }



        $backupJeStandort = array();
        foreach ($backup as $row) {
            $backupJeStandort[(string)$row['site_id']] = ($row['letztes'] !== null) ? (int)$row['letztes'] : null;
        }

        $fehlerJeStandort = array();
        foreach ($fehler as $row) {
            $fehlerJeStandort[(string)$row['site_id']] = (int)$row['n'];
        }

        $out = array();
        foreach ($sites as $s) {
            $sid = (string)$s['id'];




            $lastSeen = ($s['last_seen'] !== null) ? (int)$s['last_seen'] : null;
            $alterS   = ($lastSeen !== null) ? ($now - $lastSeen) : null;

            $msInfo   = isset($msJeStandort[$sid]) ? $msJeStandort[$sid] : array('gesamt' => 0, 'erreichbar' => 0);
            $backupTs = array_key_exists($sid, $backupJeStandort) ? $backupJeStandort[$sid] : null;
            $backupAlterS = ($backupTs !== null) ? ($now - $backupTs) : null;
            $fehlerN  = isset($fehlerJeStandort[$sid]) ? $fehlerJeStandort[$sid] : 0;





            $siteCfg = array();
            if ($s['config_json'] !== null) {
                $decoded = json_decode((string)$s['config_json'], true);
                if (is_array($decoded)) {
                    $siteCfg = $decoded;
                }
            }
            $backupErwartet = Store::backupErwartet($siteCfg);

            $zustand = self::zustand($lastSeen, $alterS, $fehlerN, $backupAlterS, $msInfo['gesamt'], $msInfo['erreichbar'], $backupErwartet);

            $out[] = array(
                'id'             => $sid,
                'name'           => (string)$s['name'],
                'last_seen'      => $lastSeen,
                'alter_s'        => $alterS,
                'ms_gesamt'      => $msInfo['gesamt'],
                'ms_erreichbar'  => $msInfo['erreichbar'],
                'backup_ts'      => $backupTs,
                'backup_alter_s' => $backupAlterS,
                'fehler'         => $fehlerN,
                'zustand'        => $zustand,
            );
        }

        return $out;
    }


















    private static function zustand(
        ?int $lastSeen,
        ?int $alterS,
        int $fehlerN,
        ?int $backupAlterS,
        int $msGesamt,
        int $msErreichbar,
        bool $backupErwartet
    ): string {
        if ($lastSeen === null) {
            return 'neu';
        }
        if (($alterS !== null && $alterS > self::STALE_S) || $fehlerN > 0) {
            return 'error';
        }




        if (($backupErwartet && $backupAlterS === null)
            || ($backupAlterS !== null && $backupAlterS > self::BACKUP_WARN_S)
            || $msErreichbar < $msGesamt
        ) {
            return 'warn';
        }
        return 'ok';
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

        usort($rows, function ($a, $b) use ($wert, $spalte, $absteigend) {
            $va = $wert($a);
            $vb = $wert($b);
            $cmp = ($va === $vb) ? 0 : (($va < $vb) ? -1 : 1);
            if ($cmp === 0) {


                $cmp = strcmp($a['name'], $b['name']);
            }
            return $absteigend ? -$cmp : $cmp;
        });

        return $rows;
    }
}
