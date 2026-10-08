<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use PDO;

final class Fleet
{

    const STALE_S = 900;

    const VERZOEGERT_S = 120;

    const BACKUP_WARN_S = 172800;

    const SORT_SPALTEN = array(
        'name', 'last_seen', 'alter_s', 'ms_gesamt', 'ms_erreichbar',
        'backup_ts', 'backup_alter_s', 'fehler', 'zustand', 'gateways_anzahl',
    );

    const ZUSTAND_LISTE = array('error', 'warn', 'info', 'ok');

    private static $zustandsRang = array(
        'error' => 0,
        'warn'  => 1,
        'info'  => 2,
        'ok'    => 3,
    );

    public static function koordinaten(PDO $pdo): array
    {
        $rows = $pdo->query(
            'SELECT site_id, AVG(latitude) AS lat, AVG(longitude) AS lon '
            . 'FROM fm_miniserver '
            . 'WHERE latitude IS NOT NULL AND longitude IS NOT NULL '
            . 'GROUP BY site_id'
        )->fetchAll();

        $out = array();
        foreach ($rows as $r) {
            $out[(string)$r['site_id']] = array(
                'lat' => (float)$r['lat'],
                'lon' => (float)$r['lon'],
            );
        }
        return $out;
    }

    public static function rows(PDO $pdo, int $now, ?array $erlaubteStandorte = null): array
    {

        $sites  = $pdo->query(
            "SELECT s.id, s.name, s.last_seen, s.state FROM fm_site s WHERE s.state = 'active' ORDER BY s.name"
        )->fetchAll();

        if ($erlaubteStandorte !== null) {
            $sites = array_values(array_filter($sites, function (array $s) use ($erlaubteStandorte): bool {
                return array_key_exists((string)$s['id'], $erlaubteStandorte);
            }));
        }
        $ms     = $pdo->query('SELECT site_id, msno, reachable, last_seen FROM fm_miniserver')->fetchAll();

        $backup = $pdo->query(
            'SELECT b.site_id, MAX(b.ts) AS letztes FROM fm_backup b WHERE b.msno > 0 AND NOT EXISTS '
            . "(SELECT 1 FROM fm_nummer n WHERE n.site_id = b.site_id AND n.msno = b.msno AND n.art = 'geraet') "
            . 'GROUP BY b.site_id'
        )->fetchAll();

        $geraeteJeStandort = array();
        foreach ($pdo->query('SELECT d.id, d.site_id, COALESCE(NULLIF(d.display_name, \'\'), d.name) AS name, d.typ, d.last_seen, n.msno FROM fm_device d '
            . "LEFT JOIN fm_nummer n ON n.device_id = d.id AND n.art = 'geraet' "
            . "WHERE d.state = 'active' ORDER BY d.created_at, d.id")->fetchAll() as $d) {
            $geraeteJeStandort[(string)$d['site_id']][] = array(
                'id' => (string)$d['id'], 'name' => $d['name'] === null ? '' : (string)$d['name'],
                'typ' => (string)$d['typ'], 'msno' => $d['msno'] === null ? null : (int)$d['msno'],
                'last_seen' => $d['last_seen'] === null ? null : (int)$d['last_seen'],
            );
        }

        $fehler = $pdo->query(
            "SELECT site_id, sev, COUNT(*) AS n FROM fm_event "
            . "WHERE sev IN ('error','warn') AND quittiert = 0 GROUP BY site_id, sev"
        )->fetchAll();

        $msJeStandort = array();
        foreach ($ms as $row) {
            $sid = (string)$row['site_id'];
            if (!isset($msJeStandort[$sid])) {
                $msJeStandort[$sid] = array('gesamt' => 0, 'erreichbar' => 0);
            }
            $msJeStandort[$sid]['gesamt']++;
            $msLastSeen = ($row['last_seen'] !== null) ? (int)$row['last_seen'] : null;
            $msAktuell  = ($msLastSeen !== null) && (($now - $msLastSeen) <= self::STALE_S);
            if ((int)$row['reachable'] === 1 && $msAktuell) {
                $msJeStandort[$sid]['erreichbar']++;
            }
        }

        $backupJeStandort = array();
        foreach ($backup as $row) {
            $backupJeStandort[(string)$row['site_id']] = ($row['letztes'] !== null) ? (int)$row['letztes'] : null;
        }

        $fehlerJeStandort = array();
        $warnMeldungJeStandort = array();
        foreach ($fehler as $row) {
            if ($row['sev'] === 'error') {
                $fehlerJeStandort[(string)$row['site_id']] = (int)$row['n'];
            } else {
                $warnMeldungJeStandort[(string)$row['site_id']] = (int)$row['n'];
            }
        }

        $out = array();
        foreach ($sites as $s) {
            $sid = (string)$s['id'];

            $lastSeen = ($s['last_seen'] !== null) ? (int)$s['last_seen'] : null;

            $geraeteHier = isset($geraeteJeStandort[$sid]) ? $geraeteJeStandort[$sid] : array();
            if (count($geraeteHier) > 1) {
                $min = null;
                foreach ($geraeteHier as $g) {
                    if ($g['last_seen'] !== null && ($min === null || $g['last_seen'] < $min)) {
                        $min = $g['last_seen'];
                    }
                }
                $lastSeen = $min;
            }
            $alterS   = ($lastSeen !== null) ? ($now - $lastSeen) : null;

            $msInfo   = isset($msJeStandort[$sid]) ? $msJeStandort[$sid] : array('gesamt' => 0, 'erreichbar' => 0);
            $backupTs = array_key_exists($sid, $backupJeStandort) ? $backupJeStandort[$sid] : null;
            $backupAlterS = ($backupTs !== null) ? ($now - $backupTs) : null;
            $fehlerN  = isset($fehlerJeStandort[$sid]) ? $fehlerJeStandort[$sid] : 0;
            $warnMeldungN = isset($warnMeldungJeStandort[$sid]) ? $warnMeldungJeStandort[$sid] : 0;

            $zeile = array(
                'last_seen'      => $lastSeen,
                'alter_s'        => $alterS,
                'fehler'         => $fehlerN,
                'warn_meldungen' => $warnMeldungN,
                'backup_alter_s' => $backupAlterS,
                'ms_gesamt'      => $msInfo['gesamt'],
                'ms_erreichbar'  => $msInfo['erreichbar'],
            );
            $gruende = self::gruende($zeile);
            $zustand = self::zustand($lastSeen, $gruende);

            $out[] = array(
                'id'             => $sid,
                'name'           => (string)$s['name'],
                'last_seen'      => $lastSeen,
                'alter_s'        => $alterS,
                'ms_gesamt'      => $msInfo['gesamt'],
                'ms_erreichbar'  => $msInfo['erreichbar'],
                'warn_meldungen' => $warnMeldungN,
                'gruende'        => $gruende,
                'backup_ts'      => $backupTs,
                'backup_alter_s' => $backupAlterS,
                'fehler'         => $fehlerN,
                'zustand'        => $zustand,
                'geraete'        => $geraeteHier,
                'gateways_anzahl' => count($geraeteHier),
            );
        }

        return $out;
    }

    public static function gruende(array $zeile): array
    {
        $lastSeen = array_key_exists('last_seen', $zeile) ? $zeile['last_seen'] : null;
        if ($lastSeen === null) {
            return array();
        }

        $out = array();

        $alterS = array_key_exists('alter_s', $zeile) ? $zeile['alter_s'] : null;
        if ($alterS !== null && $alterS > self::STALE_S) {
            $out[] = array('schluessel' => 'heartbeat', 'schwere' => 'error');
        }

        $fehlerN = isset($zeile['fehler']) ? (int)$zeile['fehler'] : 0;
        if ($fehlerN > 0) {
            $out[] = array('schluessel' => 'fehler', 'schwere' => 'error');
        }

        $backupAlterS = array_key_exists('backup_alter_s', $zeile) ? $zeile['backup_alter_s'] : null;
        if ($backupAlterS !== null && $backupAlterS > self::BACKUP_WARN_S) {
            $out[] = array('schluessel' => 'backup_alt', 'schwere' => 'warn');
        }

        $msGesamt     = isset($zeile['ms_gesamt']) ? (int)$zeile['ms_gesamt'] : 0;
        $msErreichbar = isset($zeile['ms_erreichbar']) ? (int)$zeile['ms_erreichbar'] : 0;
        if ($msErreichbar < $msGesamt) {
            $out[] = array('schluessel' => 'miniserver', 'schwere' => 'warn');
        }

        $warnMeldungN = isset($zeile['warn_meldungen']) ? (int)$zeile['warn_meldungen'] : 0;
        if ($warnMeldungN > 0) {
            $out[] = array('schluessel' => 'warn_meldung', 'schwere' => 'warn');
        }

        return $out;
    }

    private static function zustand(?int $lastSeen, array $gruende): string
    {
        if ($lastSeen === null) {
            return 'info';
        }
        foreach ($gruende as $g) {
            if ($g['schwere'] === 'error') {
                return 'error';
            }
        }
        return empty($gruende) ? 'ok' : 'warn';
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
