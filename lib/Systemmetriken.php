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

    public static function esp32(): array
    {
        return array(

            'temp' => array(
                'label' => 'ms.chart_temp_label', 'einheit' => '°C',
                'reihen' => array(
                    array('mkey' => 'esp_temp', 'name' => 'ms.chart_temp_label', 'rolle' => 'primaer'),
                ),
            ),

            'speicher' => array(
                'label' => 'esp.verlauf_speicher_label', 'einheit' => '%',
                'reihen' => array(
                    array('mkey' => 'esp_heap_free', 'name' => 'esp.reihe_intern', 'rolle' => 'primaer', 'belegt_von' => 'esp_heap_total'),
                    array('mkey' => 'esp_psram_free', 'name' => 'esp.reihe_psram', 'rolle' => 'sekundaer', 'belegt_von' => 'esp_psram_total'),
                ),
            ),
            'rssi' => array(
                'label' => 'esp.verlauf_rssi_label', 'einheit' => 'dBm',
                'reihen' => array(
                    array('mkey' => 'esp_rssi', 'name' => 'esp.verlauf_rssi_label', 'rolle' => 'primaer'),
                ),
            ),
        );
    }

    public static function fuer(int $msno, bool $gateway = false): array
    {
        if ($msno === 0) {
            return $gateway ? self::esp32() : self::loxberry();
        }
        return self::miniserver();
    }

    public static function istGateway(PDO $pdo, string $siteId, ?int $msno = null): bool
    {
        if ($msno !== null) {
            require_once __DIR__ . '/Nummern.php';
            $id = Nummern::geraetZuMsno($pdo, $siteId, $msno);
            if ($id !== null) {
                $st = $pdo->prepare('SELECT typ FROM fm_device WHERE id = ?');
                $st->execute(array($id));
                return $st->fetchColumn() === 'esp32';
            }
        }
        $st = $pdo->prepare('SELECT typ FROM fm_device WHERE site_id = ? ORDER BY created_at ASC, id ASC LIMIT 1');
        $st->execute(array($siteId));
        return $st->fetchColumn() === 'esp32';
    }

    public static function fuerNummer(PDO $pdo, string $siteId, int $msno): array
    {
        require_once __DIR__ . '/Nummern.php';
        if (Nummern::istGeraet($pdo, $siteId, $msno)) {
            return self::istGateway($pdo, $siteId, $msno) ? self::esp32() : self::loxberry();
        }
        return self::miniserver();
    }

    public static function scopeNummer(PDO $pdo, string $siteId, int $msno): string
    {
        require_once __DIR__ . '/Nummern.php';
        return Nummern::istGeraet($pdo, $siteId, $msno) ? 'lb' : 'ms';
    }

    public static function katalog(bool $istGeraet, bool $gateway): array
    {
        if ($istGeraet) {
            return $gateway ? self::esp32() : self::loxberry();
        }
        return self::miniserver();
    }

    public static function primaerAusLive(array $def, array $live): ?array
    {
        foreach ($def['reihen'] as $reihe) {
            if ($reihe['rolle'] !== 'primaer') {
                continue;
            }
            if (!isset($live[$reihe['mkey']])) {
                return null;
            }
            list($wert, $ts) = $live[$reihe['mkey']];
            if ($wert !== null && !empty($reihe['umrechnen'])) {
                $wert = $wert / 1024;
            }
            if ($wert !== null && !empty($reihe['belegt_von'])) {
                $gesamt = isset($live[$reihe['belegt_von']]) ? $live[$reihe['belegt_von']][0] : null;
                $wert = ($gesamt !== null && $gesamt > 0)
                    ? max(0.0, min(100.0, ($gesamt - $wert) / $gesamt * 100)) : null;
            }
            return array($wert === null ? null : (float)$wert, (int)$ts);
        }
        return null;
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

            $gesamt = null;
            if (!empty($r['belegt_von'])) {
                $live = Metrics::live($pdo, $siteId);
                $v = isset($live[$scope][$msno][$r['belegt_von']]) ? $live[$scope][$msno][$r['belegt_von']] : null;
                if (!is_numeric($v) || (float)$v <= 0) {
                    $rows = array();
                } else {
                    $gesamt = (float)$v;
                }
            }
            $daten = array_map(function (array $row) use ($umrechnen, $gesamt) {
                $wert = $umrechnen ? $row['wert'] / 1024 : $row['wert'];
                if ($gesamt !== null) {
                    $wert = max(0.0, min(100.0, ($gesamt - $row['wert']) / $gesamt * 100));
                }
                return array($row['bucket'] * 1000, round($wert, 2));
            }, $rows);
            $out[] = array('name' => Lang::t($r['name']), 'rolle' => $r['rolle'], 'daten' => $daten);
        }
        return $out;
    }
}
