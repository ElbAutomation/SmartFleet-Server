<?php
// Wie weit ein Verlauf zurueckreicht: so weit, wie der Standort seine Werte
// aufbewahrt. Es gibt zwei Einstellungen - "Grenzen der Systemwerte" fuer
// Bausteinwerte ('wert') und "Aufbewahrung Messwerte" fuer CPU, Speicher und
// Temperatur ('system'). Chartseite, Dashboard, Systemschema und Freigabe
// fragen alle hier, damit dieselbe Reihe ueberall gleich lang ist. Ohne
// Frist ("unbegrenzt", null) beginnt ein Verlauf beim aeltesten Wert der Reihe.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Chart.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Metrics.php';
require_once __DIR__ . '/Store.php';

final class Spanne
{
    /** Laenge, die die Oberflaeche ohne Frist bekommt: alle Zoomausschnitte passen hinein. */
    const OFFEN = Chart::MAX_TAGE * 86400;

    /**
     * Laengen in Sekunden, null = unbegrenzt: 'fein' = 5-Minuten-Werte,
     * 'grob' = Stundenwerte.
     *
     * @return array{wert:array{fein:?int,grob:?int},system:array{fein:?int,grob:?int}}
     */
    public static function standort(PDO $pdo, array $cfg, string $siteId): array
    {
        $w = Chart::wirksam($pdo, $cfg, $siteId);
        $m = Metrics::retentionFor((new Store($pdo))->config($siteId), $cfg);
        return array(
            'wert'   => array(
                'fein' => $w['detail_tage'] === null ? null : $w['detail_tage'] * 86400,
                'grob' => $w['stunden_tage'] === null ? null : $w['stunden_tage'] * 86400,
            ),
            'system' => array('fein' => $m[300], 'grob' => $m[3600]),
        );
    }

    /** Fenster einer Reihe in Sekunden: die Frist, ohne Frist ab $aeltester, mindestens ein Tag. */
    public static function laenge(?int $frist, ?int $aeltester, int $now): int
    {
        return $frist !== null ? $frist : max(86400, $aeltester === null ? 0 : $now - $aeltester);
    }

    /**
     * Beide Fenster einer Reihe. $aeltester(int $step) liefert den aeltesten
     * Eimer der Stufe und wird nur ohne Frist gefragt.
     *
     * @param array{fein:?int,grob:?int} $frist
     * @return array{fein:int,grob:int}
     */
    public static function reihe(array $frist, int $now, callable $aeltester): array
    {
        $aus = array();
        foreach (array('fein' => Chart::STEP_DETAIL, 'grob' => Chart::STEP_STUNDE) as $stufe => $step) {
            $aus[$stufe] = self::laenge($frist[$stufe], $frist[$stufe] === null ? $aeltester($step) : null, $now);
        }
        return $aus;
    }

    /** Beschriftung einer Ansicht: bis drei Tage in Stunden, darueber in Tagen, ohne Frist der Takt der Werte. */
    public static function text(?int $sekunden, bool $grob = false): string
    {
        if ($sekunden === null) {
            return Lang::t($grob ? 'ms.verlauf_stunden' : 'chart.spanne_fein_alle');
        }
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
            $aus[$art] = array('sek' => $s['fein'] ?? self::OFFEN, 'text' => self::text($s['fein']));
        }
        return $aus;
    }
}
