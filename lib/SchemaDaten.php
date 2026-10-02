<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/DashboardDaten.php';
require_once __DIR__ . '/Schema.php';

final class SchemaDaten
{

    const TOLERANZ = 1e-9;

    public static function letzterWert(array $reihen): ?float
    {
        $gewaehlt = null;
        foreach ($reihen as $r) {
            if (!is_array($r) || !isset($r['daten']) || !is_array($r['daten'])) {
                continue;
            }
            if ($gewaehlt === null) {
                $gewaehlt = $r;
            }
            if (isset($r['rolle']) && $r['rolle'] === 'primaer') {
                $gewaehlt = $r;
                break;
            }
        }
        if ($gewaehlt === null) {
            return null;
        }
        for ($i = count($gewaehlt['daten']) - 1; $i >= 0; $i--) {
            $p = $gewaehlt['daten'][$i];
            if (is_array($p) && isset($p[1]) && (is_int($p[1]) || is_float($p[1]))) {
                return (float)$p[1];
            }
        }
        return null;
    }

    public static function anzeige(array $element, $wert, string $einheitAufgeloest): array
    {

        $eigene  = array_key_exists('einheit', $element) ? $element['einheit'] : null;
        $einheit = ($eigene === null) ? $einheitAufgeloest : (string)$eigene;

        $zahl = (is_int($wert) || is_float($wert)) ? (float)$wert : null;
        if ($zahl === null) {
            return array('text' => null, 'wert' => null, 'einheit' => $einheit);
        }

        $zu0 = array_key_exists('zu_0', $element) ? $element['zu_0'] : null;
        $zu1 = array_key_exists('zu_1', $element) ? $element['zu_1'] : null;
        if ($zu0 !== null && abs($zahl) <= self::TOLERANZ) {
            return array('text' => (string)Schema::zuordnungText((string)$zu0), 'wert' => null, 'einheit' => '');
        }
        if ($zu1 !== null && abs($zahl - 1.0) <= self::TOLERANZ) {
            return array('text' => (string)Schema::zuordnungText((string)$zu1), 'wert' => null, 'einheit' => '');
        }
        return array('text' => null, 'wert' => $zahl, 'einheit' => $einheit);
    }

    public static function zustand($wert): ?int
    {
        if (!is_int($wert) && !is_float($wert)) {
            return null;
        }
        $z = (float)$wert;
        if (abs($z) <= self::TOLERANZ) {
            return 0;
        }
        if (abs($z - 1.0) <= self::TOLERANZ) {
            return 1;
        }
        return null;
    }

    private static function alsKachel(array $e): array
    {
        return array(
            'id' => (string)$e['id'], 'art' => (string)$e['art'], 'msno' => (int)$e['msno'],
            'ziel' => (string)$e['ziel'], 'stufe' => (string)$e['stufe'],
            'zoom' => isset($e['zoom']) ? $e['zoom'] : null,
            'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1,
        );
    }

    public static function eineVoll(
        PDO $pdo, array $schema, array $element, int $now, string $tier, array $cfg,
        ?string $pfad = null, ?string $signer = null
    ): ?array {
        if (!in_array($element['art'], Schema::DATEN_ARTEN, true)) {
            return null;
        }
        $geraete = DashboardDaten::geraete($pdo, (string)$schema['site_id']);
        $cache   = array();
        return DashboardDaten::eine(
            $pdo, self::alsKachel($element), (string)$schema['site_id'], $now, $tier, $cfg,
            $geraete, $pfad, $signer, $cache
        );
    }

    public static function alle(
        PDO $pdo, array $schema, array $elemente, int $now, string $tier, array $cfg,
        ?string $pfad = null, ?string $signer = null
    ): array {
        $geraete = null;

        $cache = array();
        $out   = array();
        foreach ($elemente as $e) {
            $basis = array(
                'id' => (string)$e['id'], 'art' => (string)$e['art'],
                'status' => 'ok', 'label' => '', 'geraet' => '',
                'text' => null, 'wert' => null, 'einheit' => '',
                'zustand' => null,
            );
            if (!in_array($e['art'], Schema::DATEN_ARTEN, true)) {
                $out[] = $basis;
                continue;
            }
            if ($geraete === null) {
                $geraete = DashboardDaten::geraete($pdo, (string)$schema['site_id']);
            }
            $d = DashboardDaten::eine(
                $pdo, self::alsKachel($e), (string)$schema['site_id'], $now, $tier, $cfg,
                $geraete, $pfad, $signer, $cache
            );
            $basis['status'] = isset($d['status']) ? (string)$d['status'] : 'fehlt';
            $basis['label']  = isset($d['label']) ? (string)$d['label'] : '';
            $basis['geraet'] = isset($d['geraet']) ? (string)$d['geraet'] : '';
            if ($basis['status'] === 'ok') {
                $wert = self::letzterWert(isset($d['reihen']) && is_array($d['reihen']) ? $d['reihen'] : array());
                $an   = self::anzeige($e, $wert, isset($d['einheit']) ? (string)$d['einheit'] : '');
                $basis['text']    = $an['text'];
                $basis['wert']    = $an['wert'];
                $basis['einheit'] = $an['einheit'];

                $basis['zustand'] = ($e['art'] === 'wert') ? self::zustand($wert) : null;
            } else {

                $an = self::anzeige($e, null, '');
                $basis['einheit'] = $an['einheit'];
            }
            $out[] = $basis;
        }
        return $out;
    }
}
