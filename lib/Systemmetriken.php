<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Metrics.php';
require_once __DIR__ . '/Lang.php';

final class Systemmetriken
{

    public static function miniserver(): array
    {
        return array(
            'cpu' => array(
                'label' => 'ms.verlauf_cpu_label', 'einheit' => '%',
                'reihen' => array(
                    array('mkey' => 'sys_cpu', 'name' => 'ms.verlauf_cpu_label', 'rolle' => 'primaer'),
                ),
            ),
            'temp' => array(
                'label' => 'ms.verlauf_temp_label', 'einheit' => '°C',
                'reihen' => array(
                    array('mkey' => 'sys_temperature', 'name' => 'ms.verlauf_temp_cpu', 'rolle' => 'primaer'),
                    array('mkey' => 'sys_temperature_stm32', 'name' => 'ms.verlauf_temp_stm32', 'rolle' => 'sekundaer'),
                ),
            ),
            'heap' => array(
                'label' => 'ms.verlauf_heap_label', 'einheit' => 'MB',
                'reihen' => array(
                    array('mkey' => 'sys_heap_used', 'name' => 'ms.verlauf_heap_label', 'rolle' => 'primaer', 'umrechnen' => true),
                ),
            ),
        );
    }

    public static function loxberry(): array
    {
        return array(
            'cpu' => array(
                'label' => 'ms.verlauf_cpu_label', 'einheit' => '%',
                'reihen' => array(
                    array('mkey' => 'lb_cpu_usage', 'name' => 'ms.verlauf_cpu_label', 'rolle' => 'primaer'),
                ),
            ),
            'temp' => array(
                'label' => 'ms.chart_temp_label', 'einheit' => '°C',
                'reihen' => array(
                    array('mkey' => 'lb_temp_cpu', 'name' => 'ms.chart_temp_label', 'rolle' => 'primaer'),
                ),
            ),
            'ram' => array(
                'label' => 'ms.verlauf_ram_label', 'einheit' => '%',
                'reihen' => array(
                    array('mkey' => 'lb_ram_used_percent', 'name' => 'ms.verlauf_ram_label', 'rolle' => 'primaer'),
                ),
            ),
        );
    }

    public static function fuer(int $msno): array
    {
        return $msno === 0 ? self::loxberry() : self::miniserver();
    }

    public static function scope(int $msno): string
    {
        return $msno === 0 ? 'lb' : 'ms';
    }

    public static function reihenLesen(
        PDO $pdo, string $siteId, int $msno, array $reihenDef, int $step, int $von, int $bis, string $scope = 'ms'
    ): array {
        $out = array();
        foreach ($reihenDef as $r) {
            $rows = Metrics::historie($pdo, $siteId, $msno, $r['mkey'], $step, $von, $bis, $scope);
            $umrechnen = !empty($r['umrechnen']);
            $daten = array_map(function (array $row) use ($umrechnen) {
                $wert = $umrechnen ? $row['wert'] / 1024 : $row['wert'];
                return array($row['bucket'] * 1000, round($wert, 2));
            }, $rows);
            $out[] = array('name' => Lang::t($r['name']), 'rolle' => $r['rolle'], 'daten' => $daten);
        }
        return $out;
    }
}
