<?php
// Katalog der Systemkennzahlen (welche Kennzahl besteht aus welchen Reihen)
// und ihr Leser - geteilt zwischen der Vollansicht (ui/systemchart.php), der
// Geraeteseite und den Dashboard-Kacheln der Arten "system" und "gauge".
//
// Umgezogen am 2026-09-23 aus ui/systemchart.php, zeichengetreu. Die alten
// Funktionsnamen dort stehen weiter und rufen hierher durch.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Metrics.php';
require_once __DIR__ . '/Lang.php';

final class Systemmetriken
{
    /** Kennzahlen eines echten Miniservers. Die Label sind Sprachschluessel, nicht Text. */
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

    /** Wie miniserver(), aber fuer den LoxBerry selbst (msno=0): drei statt vier Kennzahlen, scope 'lb'. */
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

    /**
     * Wie loxberry(), aber fuer ein SmartFleet-Gateway (ESP32, fm_site.agent_typ
     * 'esp32') an Stelle des LoxBerry: Chiptemperatur, Speicherbelegung
     * (intern und PSRAM in Prozent, wie die Messuhren) und WLAN-Signal. Ein
     * ESP32 hat keine CPU-Last und keinen Datentraeger.
     */
    public static function esp32(): array
    {
        return array(
            // Chiptemperatur des ESP32-S3 (einziger unterstuetzter Chip)
            'temp' => array(
                'label' => 'ms.chart_temp_label', 'einheit' => '°C',
                'reihen' => array(
                    array('mkey' => 'esp_temp', 'name' => 'ms.chart_temp_label', 'rolle' => 'primaer'),
                ),
            ),
            // Gespeichert wird der freie Speicher; die Gesamtgroesse aendert
            // sich nicht und kommt aus dem Live-Wert (belegt_von).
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

    /**
     * Katalog fuer ein Geraet: msno 0 ist der LoxBerry, an einem Standort mit
     * SmartFleet-Gateway (istGateway()) das Gateway.
     */
    public static function fuer(int $msno, bool $gateway = false): array
    {
        if ($msno === 0) {
            return $gateway ? self::esp32() : self::loxberry();
        }
        return self::miniserver();
    }

    /**
     * Ist das Geraet ein SmartFleet-Gateway (ESP32) statt eines LoxBerry?
     * Mit $msno das Geraet auf dieser Nummer, ohne das primaere Geraet des
     * Standorts (fm_device.typ seit 063).
     */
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

    /**
     * Katalog fuer eine standortweite Nummer (Spec 2026-10-06-mehrere-
     * geraete): ein Geraet bekommt den Katalog seines Typs, ein Miniserver
     * den der Miniserver. Ersetzt fuer Aufrufer mit Datenbank die alte
     * Deutung "msno 0 ist das Geraet" in fuer().
     */
    public static function fuerNummer(PDO $pdo, string $siteId, int $msno): array
    {
        require_once __DIR__ . '/Nummern.php';
        if (Nummern::istGeraet($pdo, $siteId, $msno)) {
            return self::istGateway($pdo, $siteId, $msno) ? self::esp32() : self::loxberry();
        }
        return self::miniserver();
    }

    /** Der zu Metrics::historie() passende scope einer standortweiten Nummer. */
    public static function scopeNummer(PDO $pdo, string $siteId, int $msno): string
    {
        require_once __DIR__ . '/Nummern.php';
        return Nummern::istGeraet($pdo, $siteId, $msno) ? 'lb' : 'ms';
    }

    /** Katalog, wenn der Aufrufer schon weiss, ob Geraet und welcher Typ. */
    public static function katalog(bool $istGeraet, bool $gateway): array
    {
        if ($istGeraet) {
            return $gateway ? self::esp32() : self::loxberry();
        }
        return self::miniserver();
    }

    /**
     * Momentanwert einer Kennzahl aus dem Live-Stand EINES Geraets: die erste
     * Reihe mit der Rolle 'primaer', umgerechnet wie im Verlauf (umrechnen:
     * KB, belegt_von: Prozent der Gesamtgroesse).
     *
     * @param array $def   Eintrag aus einem Katalog dieser Klasse
     * @param array $live  mkey => [wert, ts] des Geraets
     * @return ?array{0:?float,1:int} [wert, ts] oder null ohne Messung
     */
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

    /** Der zu Metrics::historie() passende scope: 'lb' beim LoxBerry, sonst 'ms'. */
    public static function scope(int $msno): string
    {
        return $msno === 0 ? 'lb' : 'ms';
    }

    /**
     * Liest die Reihen EINER Kennzahl fuer EINE Stufe.
     *
     * @return array<int,array{name:string,rolle:string,daten:array<int,array{0:int,1:float}>}>
     */
    public static function reihenLesen(
        PDO $pdo, string $siteId, int $msno, array $reihenDef, int $step, int $von, int $bis, string $scope = 'ms', int $max = 0
    ): array {
        $out = array();
        foreach ($reihenDef as $r) {
            $rows = Metrics::historie($pdo, $siteId, $msno, $r['mkey'], $step, $von, $bis, $scope, $max);
            $umrechnen = !empty($r['umrechnen']);
            // belegt_von: die Reihe ist freier Speicher, angezeigt wird die
            // Belegung in Prozent der (festen) Gesamtgroesse aus dem Live-Wert.
            // Ohne Gesamtgroesse bleibt die Reihe leer statt falsch.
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
