<?php
// Wie weit ein Verlauf zurueckreicht: so weit, wie der Standort seine Werte
// aufbewahrt. Es gibt zwei Einstellungen - "Grenzen der Systemwerte" fuer
// Bausteinwerte ('wert') und "Aufbewahrung Messwerte" fuer CPU, Speicher und
// Temperatur ('system'). Chartseite, Dashboard, Systemschema und Freigabe
// fragen alle hier, damit dieselbe Reihe ueberall gleich lang ist.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Chart.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Metrics.php';
require_once __DIR__ . '/Store.php';

final class Spanne
{
    /**
     * Laengen in Sekunden: 'fein' = 5-Minuten-Werte, 'grob' = Stundenwerte.
     *
     * @return array{wert:array{fein:int,grob:int},system:array{fein:int,grob:int}}
     */
    public static function standort(PDO $pdo, array $cfg, string $siteId): array
    {
        $w = Chart::wirksam($pdo, $cfg, $siteId);
        $m = Metrics::retentionFor((new Store($pdo))->config($siteId), $cfg);
        return array(
            'wert'   => array('fein' => $w['detail_tage'] * 86400, 'grob' => $w['stunden_tage'] * 86400),
            'system' => array('fein' => $m[300], 'grob' => $m[3600]),
        );
    }

    /** Beschriftung der feinen Ansicht: bis drei Tage in Stunden, darueber in Tagen. */
    public static function text(int $sekunden): string
    {
        return $sekunden <= 3 * 86400
            ? Lang::t('chart.spanne_stunden', (int)round($sekunden / 3600))
            : Lang::t('chart.spanne_tage', (int)round($sekunden / 86400));
    }

    /**
     * Die feine Ansicht je Art, wie dashboard.js und schema.js sie brauchen
     * (Attribut data-spannen).
     *
     * @return array<string,array{sek:int,text:string}>
     */
    public static function fuerOberflaeche(PDO $pdo, array $cfg, string $siteId): array
    {
        $aus = array();
        foreach (self::standort($pdo, $cfg, $siteId) as $art => $s) {
            $aus[$art] = array('sek' => $s['fein'], 'text' => self::text($s['fein']));
        }
        return $aus;
    }
}
