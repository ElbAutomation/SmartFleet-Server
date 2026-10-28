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
require_once __DIR__ . '/Lang.php';

final class Schema
{
    const CONFIG_KEY = 'schemas';
    const FELDER     = array('max_schemas');
    const MAX_OBERGRENZE = 1000;

    const STANDARD = array(
        'free'       => array('max_schemas' => 2),
        'silver'     => array('max_schemas' => 2),
        'gold'       => array('max_schemas' => 0),
        'enterprise' => array('max_schemas' => 0),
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
        return Lizenz::hat($tier, 'schema', $pfad, $signer);
    }

    public static function stufenGrenzen(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): array
    {
        $basis = isset(self::STANDARD[$tier]) ? self::STANDARD[$tier] : self::STANDARD['silver'];
        $m = Lizenz::grenzen($tier, 'schema', $pfad, $signer);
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
        $wert     = (int)$basis['max_schemas'];
        if ($gesperrt) {
            $c = $cfg[self::CONFIG_KEY];
            if (self::gueltigeGrenze($c) && isset($c['max_schemas'])) {
                $v = (int)$c['max_schemas'];
                if ($tier === 'enterprise') {
                    $wert = $v;
                } elseif ($v > 0) {

                    $wert = ($wert > 0) ? min($wert, $v) : $v;
                }
            }
        }
        return array(
            'max_schemas' => $wert > 0 ? $wert : null,
            'gesperrt'    => $gesperrt,
        );
    }

    const BILD_MODI = array('original', 'passend', 'verzerrt');

    const BILD_MODUS_STANDARD = 'passend';

    const NAME_MAX = 120;

    public static function neueId(string $praefix): string
    {
        return $praefix . ':' . bin2hex(random_bytes(8));
    }

    public static function anzahl(PDO $pdo, string $siteId): int
    {
        $st = $pdo->prepare('SELECT COUNT(*) AS n FROM fm_schema WHERE site_id = ?');
        $st->execute(array($siteId));
        $r = $st->fetch();
        return $r ? (int)$r['n'] : 0;
    }

    public static function liste(PDO $pdo, string $siteId, ?int $msno): array
    {
        if ($msno === null) {
            $st = $pdo->prepare('SELECT id, name, msno, bild_datei, updated_at FROM fm_schema'
                . ' WHERE site_id = ? AND msno IS NULL ORDER BY name ASC');
            $st->execute(array($siteId));
        } else {
            $st = $pdo->prepare('SELECT id, name, msno, bild_datei, updated_at FROM fm_schema'
                . ' WHERE site_id = ? AND msno = ? ORDER BY name ASC');
            $st->execute(array($siteId, $msno));
        }
        $out = array();
        foreach ($st->fetchAll() as $r) {
            $zn = $pdo->prepare('SELECT COUNT(*) AS n FROM fm_schema_element WHERE schema_id = ?');
            $zn->execute(array((string)$r['id']));
            $n = $zn->fetch();
            $out[] = array(
                'id'         => (string)$r['id'],
                'name'       => (string)$r['name'],
                'msno'       => $r['msno'] === null ? null : (int)$r['msno'],
                'updated_at' => (int)$r['updated_at'],
                'elemente'   => $n ? (int)$n['n'] : 0,
                'hat_bild'   => $r['bild_datei'] !== null && $r['bild_datei'] !== '',
            );
        }
        return $out;
    }

    public static function lesen(PDO $pdo, string $id): ?array
    {
        $st = $pdo->prepare('SELECT id, site_id, msno, name, bild_datei, bild_typ, bild_w, bild_h,'
            . ' bild_bytes, bild_modus, created_at, updated_at, created_by FROM fm_schema WHERE id = ?');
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
            'bild_datei' => $r['bild_datei'] === null ? null : (string)$r['bild_datei'],
            'bild_typ'   => $r['bild_typ'] === null ? null : (string)$r['bild_typ'],
            'bild_w'     => $r['bild_w'] === null ? null : (int)$r['bild_w'],
            'bild_h'     => $r['bild_h'] === null ? null : (int)$r['bild_h'],
            'bild_bytes' => $r['bild_bytes'] === null ? null : (int)$r['bild_bytes'],

            'bild_modus' => self::bildModusGueltig((string)$r['bild_modus']),
            'created_at' => (int)$r['created_at'],
            'updated_at' => (int)$r['updated_at'],
            'created_by' => $r['created_by'] === null ? null : (int)$r['created_by'],
        );
    }

    public static function bildModusGueltig(string $modus): string
    {
        return in_array($modus, self::BILD_MODI, true) ? $modus : self::BILD_MODUS_STANDARD;
    }

    public static function bildModusSetzen(PDO $pdo, string $id, string $modus, int $now): bool
    {
        if (!in_array($modus, self::BILD_MODI, true)) {
            return false;
        }
        if (self::lesen($pdo, $id) === null) {
            return false;
        }
        $pdo->prepare('UPDATE fm_schema SET bild_modus = ?, updated_at = ? WHERE id = ?')
            ->execute(array($modus, $now, $id));
        return true;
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
        $id = self::neueId('schema');
        $pdo->prepare('INSERT INTO fm_schema (id, site_id, msno, name, created_at, updated_at, created_by)'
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
        $pdo->prepare('UPDATE fm_schema SET name = ?, updated_at = ? WHERE id = ?')
            ->execute(array($n, $now, $id));
        return true;
    }

    public static function loeschen(PDO $pdo, string $id, ?callable $bildWeg = null): bool
    {
        $s = self::lesen($pdo, $id);
        if ($s === null) {
            return false;
        }
        if ($bildWeg !== null && $s['bild_datei'] !== null && $s['bild_datei'] !== '') {
            $bildWeg((string)$s['site_id'], (string)$s['bild_datei']);
        }
        ChartFreigabe::loeschen($pdo, (string)$s['site_id'], 0, 'schema', $id);
        $pdo->prepare('DELETE FROM fm_schema_element WHERE schema_id = ?')->execute(array($id));
        $pdo->prepare('DELETE FROM fm_schema WHERE id = ?')->execute(array($id));
        return true;
    }

    const ARTEN = array('wert', 'system', 'text', 'weblink', 'schemalink', 'dashlink', 'form');

    const DATEN_ARTEN = array('wert', 'system');

    const MAX_ELEMENTE = 200;

    const BEZUG_BREITE = 1600;

    const ZIEL_MAX = array(
        'wert' => 190, 'system' => 190, 'text' => 200, 'weblink' => 500,
        'schemalink' => 190, 'dashlink' => 190, 'form' => 0,
    );

    const ICON_POS = array('vorn', 'hinten');

    const ICON_ZUSTAENDE = array('0', '1');

    const BESCHRIFTUNG_MAX = 120;
    const EINHEIT_MAX      = 24;
    const ZUORDNUNG_MAX    = 40;

    const ZUORDNUNG_WOERTER = array(
        'zu_aus', 'zu_ein', 'zu_zu', 'zu_auf', 'zu_geschlossen', 'zu_offen',
        'zu_inaktiv', 'zu_aktiv', 'zu_nein', 'zu_ja', 'zu_normal', 'zu_stoerung',
        'zu_gesperrt', 'zu_frei',
    );

    private static $zuordnungIndex = null;

    public static function zuordnungText(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }
        if (self::$zuordnungIndex === null) {
            self::$zuordnungIndex = array();
            foreach (array_keys(Lang::SPRACHEN) as $sprache) {
                foreach (self::ZUORDNUNG_WOERTER as $k) {
                    $wort = Lang::tIn($sprache, 'schema.' . $k);
                    if (!isset(self::$zuordnungIndex[$wort])) {
                        self::$zuordnungIndex[$wort] = $k;
                    }
                }
            }
        }
        return isset(self::$zuordnungIndex[$text]) ? Lang::t('schema.' . self::$zuordnungIndex[$text]) : $text;
    }

    const Z_MIN = -10;
    const Z_MAX = 10;
    const Z_OFFSET = 11;

    const PT_MIN = 6.0;
    const PT_MAX = 200.0;

    const POS_MIN = -50.0;
    const POS_MAX = 200.0;
    const GROESSE_MAX = 200.0;

    private static function farbeGueltig($v): bool
    {
        return $v === null || (is_string($v) && preg_match('/^#[0-9A-Fa-f]{6}$/', $v) === 1);
    }

    private static function linkGueltig(string $u): bool
    {
        $k = strtolower($u);
        return strpos($k, 'http://') === 0 || strpos($k, 'https://') === 0;
    }

    public static function iconBekannt($name): bool
    {

        require_once __DIR__ . '/SchemaIconKatalog.php';
        return is_string($name) && isset(SchemaIconKatalog::ICONS[$name]);
    }

    private static function iconFelderGueltig(array $e, string $art): bool
    {
        $icon = array_key_exists('icon', $e) ? $e['icon'] : null;
        if ($icon !== null && !self::iconBekannt($icon)) {
            return false;
        }
        $pos = array_key_exists('icon_pos', $e) ? $e['icon_pos'] : 'vorn';
        if (!in_array($pos, self::ICON_POS, true)) {
            return false;
        }
        $fill = array_key_exists('icon_fill', $e) ? $e['icon_fill'] : false;
        if (!is_bool($fill)) {
            return false;
        }
        if (!self::farbeGueltig(array_key_exists('icon_farbe', $e) ? $e['icon_farbe'] : null)) {
            return false;
        }
        $zustand = array_key_exists('icon_zustand', $e) ? $e['icon_zustand'] : null;
        if ($zustand !== null && !self::iconZustandGueltig($zustand)) {
            return false;
        }
        if ($art === 'form' && $icon !== null) {
            return false;
        }
        if ($art !== 'wert' && $zustand !== null) {
            return false;
        }
        return true;
    }

    private static function iconZustandGueltig($z): bool
    {
        if (!is_array($z) || count($z) === 0) {
            return false;
        }
        foreach ($z as $k => $v) {
            if (!in_array((string)$k, self::ICON_ZUSTAENDE, true) || !is_array($v)) {
                return false;
            }
            foreach (array_keys($v) as $f) {
                if (!in_array($f, array('icon', 'fill', 'farbe'), true)) {
                    return false;
                }
            }
            if (!isset($v['icon']) || !self::iconBekannt($v['icon'])) {
                return false;
            }
            if (isset($v['fill']) && !is_bool($v['fill'])) {
                return false;
            }
            if (!self::farbeGueltig(array_key_exists('farbe', $v) ? $v['farbe'] : null)) {
                return false;
            }
        }
        return true;
    }

    public static function iconZustandLesen($json): ?array
    {
        if (!is_string($json) || $json === '') {
            return null;
        }
        $d = json_decode($json, true);
        if (!is_array($d)) {
            return null;
        }
        $out = array();
        foreach (self::ICON_ZUSTAENDE as $k) {
            if (isset($d[$k]) && is_array($d[$k]) && self::iconBekannt(isset($d[$k]['icon']) ? $d[$k]['icon'] : null)) {
                $farbe = isset($d[$k]['farbe']) ? $d[$k]['farbe'] : null;
                $out[$k] = array(
                    'icon' => (string)$d[$k]['icon'],
                    'fill' => !empty($d[$k]['fill']),
                    'farbe' => self::farbeGueltig($farbe) ? $farbe : null,
                );
            }
        }
        return count($out) > 0 ? $out : null;
    }

    private static function iconZustandSchreiben($z): ?string
    {
        if (!is_array($z) || count($z) === 0) {
            return null;
        }
        $out = array();
        foreach (self::ICON_ZUSTAENDE as $k) {
            if (isset($z[$k])) {
                $out[$k] = array(
                    'icon' => (string)$z[$k]['icon'],
                    'fill' => !empty($z[$k]['fill']),
                    'farbe' => isset($z[$k]['farbe']) ? $z[$k]['farbe'] : null,
                );
            }
        }

        $json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT);
        return $json === false ? null : $json;
    }

    private static function zahlIm($v, float $min, float $max): bool
    {
        if (!is_int($v) && !is_float($v)) {
            return false;
        }
        $f = (float)$v;
        return $f >= $min && $f <= $max;
    }

    public static function elementGueltig(array $e, ?int $schemaMsno): bool
    {
        foreach (array('art', 'ziel', 'stufe') as $f) {
            if (!isset($e[$f]) || !is_string($e[$f])) {
                return false;
            }
        }
        foreach (array('msno', 'rot', 'z') as $f) {
            if (!isset($e[$f]) || !is_int($e[$f])) {
                return false;
            }
        }
        if (!in_array($e['art'], self::ARTEN, true)) {
            return false;
        }
        $art = $e['art'];

        if ($art === 'form') {
            if ($e['ziel'] !== '') {
                return false;
            }
        } else {
            if ($e['ziel'] === '' || mb_strlen($e['ziel']) > self::ZIEL_MAX[$art]) {
                return false;
            }
            if ($art === 'weblink' && !self::linkGueltig($e['ziel'])) {
                return false;
            }
        }

        if ($e['msno'] < 0 || $e['msno'] > 999) {
            return false;
        }
        if ($schemaMsno !== null && $e['msno'] !== $schemaMsno) {
            return false;
        }

        if (!self::zahlIm(isset($e['x']) ? $e['x'] : null, self::POS_MIN, self::POS_MAX)
            || !self::zahlIm(isset($e['y']) ? $e['y'] : null, self::POS_MIN, self::POS_MAX)) {
            return false;
        }
        foreach (array('w', 'h') as $f) {
            if (!self::zahlIm(isset($e[$f]) ? $e[$f] : null, 0.0, self::GROESSE_MAX) || (float)$e[$f] <= 0.0) {
                return false;
            }
        }

        if ($e['rot'] < 0 || $e['rot'] > 359) {
            return false;
        }
        if ($e['z'] < self::Z_MIN || $e['z'] > self::Z_MAX) {
            return false;
        }
        if (!self::zahlIm(isset($e['schrift_pt']) ? $e['schrift_pt'] : null, self::PT_MIN, self::PT_MAX)) {
            return false;
        }

        foreach (array('fett', 'kursiv', 'rahmen') as $f) {
            if (!isset($e[$f]) || !is_bool($e[$f])) {
                return false;
            }
        }
        foreach (array('schrift_farbe', 'bg_farbe', 'rahmen_farbe') as $f) {
            if (!self::farbeGueltig(array_key_exists($f, $e) ? $e[$f] : null)) {
                return false;
            }
        }

        $alpha = array_key_exists('bg_alpha', $e) ? $e['bg_alpha'] : 100;
        if (!is_int($alpha) || $alpha < 0 || $alpha > 100) {
            return false;
        }

        $besch = array_key_exists('beschriftung', $e) ? $e['beschriftung'] : null;
        if ($besch !== null && (!is_string($besch) || mb_strlen($besch) > self::BESCHRIFTUNG_MAX)) {
            return false;
        }

        if (!self::iconFelderGueltig($e, $art)) {
            return false;
        }

        $einheit = array_key_exists('einheit', $e) ? $e['einheit'] : null;
        $zu0     = array_key_exists('zu_0', $e) ? $e['zu_0'] : null;
        $zu1     = array_key_exists('zu_1', $e) ? $e['zu_1'] : null;
        $datenArt = in_array($art, self::DATEN_ARTEN, true);
        if (!$datenArt && ($einheit !== null || $zu0 !== null || $zu1 !== null)) {
            return false;
        }

        if ($einheit !== null && (!is_string($einheit) || mb_strlen($einheit) > self::EINHEIT_MAX)) {
            return false;
        }
        foreach (array($zu0, $zu1) as $z) {
            if ($z !== null && (!is_string($z) || $z === '' || mb_strlen($z) > self::ZUORDNUNG_MAX)) {
                return false;
            }
        }

        if (!in_array($e['stufe'], ChartFreigabe::STUFEN, true)) {
            return false;
        }
        $zoom = array_key_exists('zoom', $e) ? $e['zoom'] : null;
        if ($zoom !== null && (!is_string($zoom) || !isset(ChartFreigabe::ZOOM_KATALOG[$zoom]))) {
            return false;
        }
        return true;
    }

    public static function elemente(PDO $pdo, string $id): array
    {
        $st = $pdo->prepare('SELECT id, schema_id, site_id, art, msno, ziel, x, y, w, h, rot, z,'
            . ' schrift_pt, fett, kursiv, rahmen, schrift_farbe, bg_farbe, bg_alpha, rahmen_farbe,'
            . ' beschriftung, einheit, zu_0, zu_1, stufe, zoom,'
            . ' icon, icon_pos, icon_fill, icon_farbe, icon_zustand'
            . ' FROM fm_schema_element WHERE schema_id = ? ORDER BY z ASC, id ASC');
        $st->execute(array($id));
        $out = array();
        foreach ($st->fetchAll() as $r) {
            $out[] = array(
                'id' => (string)$r['id'], 'site_id' => (string)$r['site_id'],
                'art' => (string)$r['art'], 'msno' => (int)$r['msno'], 'ziel' => (string)$r['ziel'],
                'x' => (float)$r['x'], 'y' => (float)$r['y'],
                'w' => (float)$r['w'], 'h' => (float)$r['h'],
                'rot' => (int)$r['rot'], 'z' => (int)$r['z'],
                'schrift_pt' => (float)$r['schrift_pt'],
                'fett' => (bool)(int)$r['fett'], 'kursiv' => (bool)(int)$r['kursiv'],
                'rahmen' => (bool)(int)$r['rahmen'],
                'schrift_farbe' => $r['schrift_farbe'] === null ? null : (string)$r['schrift_farbe'],
                'bg_farbe' => $r['bg_farbe'] === null ? null : (string)$r['bg_farbe'],
                'bg_alpha' => (int)$r['bg_alpha'],
                'rahmen_farbe' => $r['rahmen_farbe'] === null ? null : (string)$r['rahmen_farbe'],
                'beschriftung' => $r['beschriftung'] === null ? null : (string)$r['beschriftung'],
                'einheit' => $r['einheit'] === null ? null : (string)$r['einheit'],
                'zu_0' => $r['zu_0'] === null ? null : (string)$r['zu_0'],
                'zu_1' => $r['zu_1'] === null ? null : (string)$r['zu_1'],
                'stufe' => (string)$r['stufe'],
                'zoom' => $r['zoom'] === null ? null : (string)$r['zoom'],

                'icon' => self::iconBekannt($r['icon']) ? (string)$r['icon'] : null,
                'icon_pos' => in_array($r['icon_pos'], self::ICON_POS, true) ? (string)$r['icon_pos'] : 'vorn',
                'icon_fill' => (bool)(int)$r['icon_fill'],
                'icon_farbe' => $r['icon_farbe'] === null ? null : (string)$r['icon_farbe'],
                'icon_zustand' => self::iconZustandLesen($r['icon_zustand']),
            );
        }
        return $out;
    }

    public static function elementeSpeichern(PDO $pdo, array $schema, array $elemente, int $now): array
    {
        if (count($elemente) > self::MAX_ELEMENTE) {
            return array('ok' => false, 'code' => 'zuviele', 'ids' => array());
        }
        foreach ($elemente as $e) {
            if (!is_array($e) || !self::elementGueltig($e, $schema['msno'])) {
                return array('ok' => false, 'code' => 'element', 'ids' => array());
            }
        }
        $ids = array();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM fm_schema_element WHERE schema_id = ?')->execute(array($schema['id']));
            $ins = $pdo->prepare('INSERT INTO fm_schema_element'
                . ' (id, schema_id, site_id, art, msno, ziel, x, y, w, h, rot, z, schrift_pt,'
                . '  fett, kursiv, rahmen, schrift_farbe, bg_farbe, bg_alpha, rahmen_farbe,'
                . '  beschriftung, einheit, zu_0, zu_1, stufe, zoom,'
                . '  icon, icon_pos, icon_fill, icon_farbe, icon_zustand)'
                . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($elemente as $e) {
                $hol = function (string $f) use ($e) {
                    return array_key_exists($f, $e) ? $e[$f] : null;
                };
                $neueId = self::neueId('schemael');
                $ids[] = $neueId;
                $ins->execute(array(
                    $neueId, $schema['id'], $schema['site_id'],
                    $e['art'], $e['msno'], $e['ziel'],
                    (float)$e['x'], (float)$e['y'], (float)$e['w'], (float)$e['h'],
                    $e['rot'], $e['z'], (float)$e['schrift_pt'],
                    $e['fett'] ? 1 : 0, $e['kursiv'] ? 1 : 0, $e['rahmen'] ? 1 : 0,
                    $hol('schrift_farbe'), $hol('bg_farbe'),
                    (int)(array_key_exists('bg_alpha', $e) ? $e['bg_alpha'] : 100),
                    $hol('rahmen_farbe'),
                    $hol('beschriftung'), $hol('einheit'), $hol('zu_0'), $hol('zu_1'),
                    $e['stufe'], $hol('zoom'),
                    $hol('icon'),
                    array_key_exists('icon_pos', $e) ? $e['icon_pos'] : 'vorn',
                    !empty($e['icon_fill']) ? 1 : 0,
                    $hol('icon_farbe'),
                    self::iconZustandSchreiben($hol('icon_zustand')),
                ));
            }
            $pdo->prepare('UPDATE fm_schema SET updated_at = ? WHERE id = ?')
                ->execute(array($now, $schema['id']));
            $pdo->commit();
        } catch (\Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        return array('ok' => true, 'code' => '', 'ids' => $ids);
    }
}
