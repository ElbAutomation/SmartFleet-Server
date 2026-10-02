<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Lizenz.php';
require_once __DIR__ . '/ChartFreigabe.php';

final class Dashboard
{
    const CONFIG_KEY = 'dashboards';
    const FELDER     = array('max_dashboards');
    const MAX_OBERGRENZE = 1000;

    const STANDARD = array(
        'free'       => array('max_dashboards' => 2),
        'silver'     => array('max_dashboards' => 2),
        'gold'       => array('max_dashboards' => 0),
        'enterprise' => array('max_dashboards' => 0),
    );

    public static function locked(array $cfg): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfg) && is_array($cfg[self::CONFIG_KEY]);
    }

    public static function gueltigeGrenze($a): bool
    {
        if (!is_array($a)) {
            return false;
        }
        foreach ($a as $k => $v) {
            if (!in_array($k, self::FELDER, true) || !is_int($v)) {
                return false;
            }
            if ($v < 0 || $v > self::MAX_OBERGRENZE) {
                return false;
            }
        }
        return true;
    }

    public static function erlaubt(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): bool
    {
        return Lizenz::hat($tier, 'dashboards', $pfad, $signer);
    }

    public static function stufenGrenzen(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): array
    {
        $basis = isset(self::STANDARD[$tier]) ? self::STANDARD[$tier] : self::STANDARD['silver'];
        $m = Lizenz::grenzen($tier, 'dashboards', $pfad, $signer);
        if ($m !== null && self::gueltigeGrenze($m)) {
            $basis = array_merge($basis, $m);
        }
        return $basis;
    }

    public static function wirksam(
        array $cfg, string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null
    ): array {
        $basis    = self::stufenGrenzen($tier, $pfad, $signer);
        $gesperrt = self::locked($cfg);
        $wert     = (int)$basis['max_dashboards'];
        if ($gesperrt) {
            $c = $cfg[self::CONFIG_KEY];
            if (self::gueltigeGrenze($c) && isset($c['max_dashboards'])) {
                $v = (int)$c['max_dashboards'];
                if ($tier === 'enterprise') {
                    $wert = $v;
                } elseif ($v > 0) {

                    $wert = ($wert > 0) ? min($wert, $v) : $v;
                }
            }
        }
        return array(
            'max_dashboards' => $wert > 0 ? $wert : null,
            'gesperrt'       => $gesperrt,
        );
    }

    const NAME_MAX = 120;

    public static function neueId(string $praefix): string
    {
        return $praefix . ':' . bin2hex(random_bytes(8));
    }

    public static function anzahl(PDO $pdo, string $siteId): int
    {
        $st = $pdo->prepare('SELECT COUNT(*) AS n FROM fm_dashboard WHERE site_id = ?');
        $st->execute(array($siteId));
        $r = $st->fetch();
        return $r ? (int)$r['n'] : 0;
    }

    public static function liste(PDO $pdo, string $siteId, ?int $msno): array
    {
        if ($msno === null) {
            $st = $pdo->prepare('SELECT id, name, msno, updated_at FROM fm_dashboard'
                . ' WHERE site_id = ? AND msno IS NULL ORDER BY name ASC');
            $st->execute(array($siteId));
        } else {
            $st = $pdo->prepare('SELECT id, name, msno, updated_at FROM fm_dashboard'
                . ' WHERE site_id = ? AND msno = ? ORDER BY name ASC');
            $st->execute(array($siteId, $msno));
        }
        $out = array();
        foreach ($st->fetchAll() as $r) {
            $zn = $pdo->prepare('SELECT COUNT(*) AS n FROM fm_dashboard_kachel WHERE dashboard_id = ?');
            $zn->execute(array((string)$r['id']));
            $n = $zn->fetch();
            $out[] = array(
                'id'         => (string)$r['id'],
                'name'       => (string)$r['name'],
                'msno'       => $r['msno'] === null ? null : (int)$r['msno'],
                'updated_at' => (int)$r['updated_at'],
                'kacheln'    => $n ? (int)$n['n'] : 0,
            );
        }
        return $out;
    }

    public static function lesen(PDO $pdo, string $id): ?array
    {
        $st = $pdo->prepare('SELECT id, site_id, msno, name, created_at, updated_at, created_by'
            . ' FROM fm_dashboard WHERE id = ?');
        $st->execute(array($id));
        $r = $st->fetch();
        if (!$r) {
            return null;
        }
        return array(
            'id'         => (string)$r['id'],
            'site_id'    => (string)$r['site_id'],
            'msno'       => $r['msno'] === null ? null : (int)$r['msno'],
            'name'       => (string)$r['name'],
            'created_at' => (int)$r['created_at'],
            'updated_at' => (int)$r['updated_at'],
            'created_by' => $r['created_by'] === null ? null : (int)$r['created_by'],
        );
    }

    private static function nameGueltig(string $name): ?string
    {
        $n = trim($name);
        if ($n === '' || mb_strlen($n) > self::NAME_MAX) {
            return null;
        }
        return $n;
    }

    public static function anlegen(
        PDO $pdo, string $siteId, ?int $msno, string $name, ?int $userId, int $now, ?int $max
    ): array {
        $n = self::nameGueltig($name);
        if ($n === null) {
            return array('ok' => false, 'code' => 'name', 'id' => '');
        }
        if ($max !== null && self::anzahl($pdo, $siteId) >= $max) {
            return array('ok' => false, 'code' => 'grenze', 'id' => '');
        }
        $id = self::neueId('dash');
        $pdo->prepare('INSERT INTO fm_dashboard (id, site_id, msno, name, created_at, updated_at, created_by)'
            . ' VALUES (?,?,?,?,?,?,?)')
            ->execute(array($id, $siteId, $msno, $n, $now, $now, $userId));
        return array('ok' => true, 'code' => '', 'id' => $id);
    }

    public static function umbenennen(PDO $pdo, string $id, string $name, int $now): bool
    {
        $n = self::nameGueltig($name);
        if ($n === null) {
            return false;
        }
        if (self::lesen($pdo, $id) === null) {
            return false;
        }
        $pdo->prepare('UPDATE fm_dashboard SET name = ?, updated_at = ? WHERE id = ?')
            ->execute(array($n, $now, $id));
        return true;
    }

    public static function loeschen(PDO $pdo, string $id): bool
    {
        $dash = self::lesen($pdo, $id);
        if ($dash === null) {
            return false;
        }
        ChartFreigabe::loeschen($pdo, (string)$dash['site_id'], 0, 'dash', $id);
        $pdo->prepare('DELETE FROM fm_dashboard_kachel WHERE dashboard_id = ?')->execute(array($id));
        $pdo->prepare('DELETE FROM fm_dashboard WHERE id = ?')->execute(array($id));
        return true;
    }

    const ARTEN       = array('wert', 'system', 'gauge', 'zustand');
    const SPALTEN     = 12;
    const MAX_KACHELN = 60;
    const ZIEL_MAX    = 190;

    const MIN_GROESSE = array(
        'wert' => array(2, 2), 'system' => array(2, 2), 'gauge' => array(1, 1), 'zustand' => array(2, 2),
    );

    const VORGABE_GROESSE = array(
        'wert' => array(4, 3), 'system' => array(4, 3), 'gauge' => array(2, 2), 'zustand' => array(3, 3),
    );

    public static function kachelGueltig(array $k, ?int $dashMsno): bool
    {
        foreach (array('art', 'ziel', 'stufe') as $f) {
            if (!isset($k[$f]) || !is_string($k[$f])) {
                return false;
            }
        }
        foreach (array('msno', 'x', 'y', 'w', 'h') as $f) {
            if (!isset($k[$f]) || !is_int($k[$f])) {
                return false;
            }
        }
        if (!in_array($k['art'], self::ARTEN, true)) {
            return false;
        }

        if ($k['art'] === 'zustand') {
            if ($k['ziel'] !== '') {
                return false;
            }
        } elseif ($k['ziel'] === '' || strlen($k['ziel']) > self::ZIEL_MAX) {
            return false;
        }
        if ($k['msno'] < 0 || $k['msno'] > 999) {
            return false;
        }
        if ($dashMsno !== null && $k['msno'] !== $dashMsno) {
            return false;
        }
        list($minW, $minH) = self::MIN_GROESSE[$k['art']];
        if ($k['w'] < $minW || $k['h'] < $minH || $k['h'] > 24) {
            return false;
        }
        if ($k['x'] < 0 || $k['y'] < 0 || $k['x'] + $k['w'] > self::SPALTEN) {
            return false;
        }
        if (!in_array($k['stufe'], ChartFreigabe::STUFEN, true)) {
            return false;
        }
        $zoom = array_key_exists('zoom', $k) ? $k['zoom'] : null;
        if ($zoom !== null && (!is_string($zoom) || !isset(ChartFreigabe::ZOOM_KATALOG[$zoom]))) {
            return false;
        }
        return true;
    }

    public static function kacheln(PDO $pdo, string $id): array
    {
        $st = $pdo->prepare('SELECT id, dashboard_id, site_id, art, msno, ziel, x, y, w, h, stufe, zoom'
            . ' FROM fm_dashboard_kachel WHERE dashboard_id = ? ORDER BY y ASC, x ASC');
        $st->execute(array($id));
        $out = array();
        foreach ($st->fetchAll() as $r) {
            $out[] = array(
                'id' => (string)$r['id'], 'site_id' => (string)$r['site_id'], 'art' => (string)$r['art'],
                'msno' => (int)$r['msno'], 'ziel' => (string)$r['ziel'],
                'x' => (int)$r['x'], 'y' => (int)$r['y'], 'w' => (int)$r['w'], 'h' => (int)$r['h'],
                'stufe' => (string)$r['stufe'], 'zoom' => $r['zoom'] === null ? null : (string)$r['zoom'],
            );
        }
        return $out;
    }

    public static function kachelnSpeichern(PDO $pdo, array $dash, array $kacheln, int $now): array
    {
        if (count($kacheln) > self::MAX_KACHELN) {
            return array('ok' => false, 'code' => 'zuviele');
        }
        foreach ($kacheln as $k) {
            if (!is_array($k) || !self::kachelGueltig($k, $dash['msno'])) {
                return array('ok' => false, 'code' => 'kachel');
            }
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM fm_dashboard_kachel WHERE dashboard_id = ?')->execute(array($dash['id']));
            $ins = $pdo->prepare('INSERT INTO fm_dashboard_kachel'
                . ' (id, dashboard_id, site_id, art, msno, ziel, x, y, w, h, stufe, zoom)'
                . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($kacheln as $k) {
                $ins->execute(array(
                    self::neueId('dashk'), $dash['id'], $dash['site_id'], $k['art'], $k['msno'], $k['ziel'],
                    $k['x'], $k['y'], $k['w'], $k['h'], $k['stufe'],
                    (array_key_exists('zoom', $k) && $k['zoom'] !== null) ? $k['zoom'] : null,
                ));
            }
            $pdo->prepare('UPDATE fm_dashboard SET updated_at = ? WHERE id = ?')->execute(array($now, $dash['id']));
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return array('ok' => true, 'code' => '');
    }
}
