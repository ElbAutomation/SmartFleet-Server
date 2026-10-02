<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

final class AlarmLogik
{

    const GERAETE = array('standort', 'lb', 'ms', 'alle');
    const QUELLEN = array('status', 'verbindung', 'wert');
    const OPERATOREN_WERT     = array('eq', 'ne', 'gt', 'lt', 'ge', 'le');
    const OPERATOREN_STATUS   = array('eq', 'ne', 'ge', 'le');
    const OPERATOR_VERBINDUNG = 'getrennt';
    const LEVEL_RANG   = array('info' => 0, 'warn' => 1, 'error' => 2);
    const SCHWEREGRADE = array('niedrig', 'mittel', 'hoch', 'kritisch');
    const DAUERN       = array(0, 300, 900, 1800, 3600);
    const ERINNERUNGEN = array(0, 3600, 21600, 86400);
    const RUHEZEITEN   = array(0, 900, 3600, 21600, 86400);
    const DAUER_VORGABE_S    = 300;
    const ERINNERN_VORGABE_S = 0;
    const RUHE_VORGABE_S     = 0;

    public static function wertErfuellt(string $op, float $wert, float $schwelle): bool
    {
        switch ($op) {
            case 'eq':
                return round($wert, 6) === round($schwelle, 6);
            case 'ne':
                return round($wert, 6) !== round($schwelle, 6);
            case 'gt':
                return $wert > $schwelle;
            case 'lt':
                return $wert < $schwelle;
            case 'ge':
                return $wert >= $schwelle;
            case 'le':
                return $wert <= $schwelle;
        }
        return false;
    }

    public static function levelErfuellt(string $op, string $level, string $schwelle): bool
    {
        if (!isset(self::LEVEL_RANG[$level], self::LEVEL_RANG[$schwelle])
            || !in_array($op, self::OPERATOREN_STATUS, true)) {
            return false;
        }
        return self::wertErfuellt($op, (float)self::LEVEL_RANG[$level], (float)self::LEVEL_RANG[$schwelle]);
    }

    public static function schritt(?array $z, ?bool $erfuellt, int $now, int $dauerS, int $erinnernS,
        bool $erholungMelden = true, int $ruheS = 0): array
    {
        $phase = $z === null ? '' : (string)$z['phase'];
        $sperrt = function (?int $gemeldet) use ($now, $ruheS, $erholungMelden): bool {
            return !$erholungMelden && $ruheS > 0 && $gemeldet !== null && $now - $gemeldet < $ruheS;
        };
        $merker = function (?int $gemeldet) use ($now, $sperrt): ?array {
            return $sperrt($gemeldet)
                ? array('phase' => 'erholt', 'seit' => $now, 'alarm_seit' => null, 'gemeldet_at' => $gemeldet)
                : null;
        };

        $letzteMail = (($phase === 'erholt' || $phase === 'schwebend') && isset($z['gemeldet_at']) && $z['gemeldet_at'] !== null)
            ? (int)$z['gemeldet_at'] : null;

        if ($erfuellt === null) {
            if ($phase === 'schwebend') {
                return array('zustand' => $merker($letzteMail), 'ereignis' => null);
            }
            if ($phase === 'erholend') {
                $seit = isset($z['alarm_seit']) && $z['alarm_seit'] !== null ? (int)$z['alarm_seit'] : (int)$z['seit'];
                return array('zustand' => array('phase' => 'aktiv', 'seit' => $seit, 'alarm_seit' => $seit,
                    'gemeldet_at' => $z['gemeldet_at']), 'ereignis' => null);
            }
            return array('zustand' => $z, 'ereignis' => null);
        }

        if ($phase === '' || $phase === 'schwebend' || $phase === 'erholt') {
            if (!$erfuellt) {
                return array('zustand' => $merker($letzteMail), 'ereignis' => null);
            }
            $beginn = $phase === 'schwebend' ? (int)$z['seit'] : $now;
            if ($now - $beginn >= $dauerS) {
                if ($sperrt($letzteMail)) {

                    return array('zustand' => array('phase' => 'aktiv', 'seit' => $now, 'alarm_seit' => $now,
                        'gemeldet_at' => $letzteMail), 'ereignis' => null);
                }
                return array('zustand' => array('phase' => 'aktiv', 'seit' => $now, 'alarm_seit' => $now,
                    'gemeldet_at' => $now), 'ereignis' => 'ausgeloest');
            }
            return array('zustand' => array('phase' => 'schwebend', 'seit' => $beginn, 'alarm_seit' => null,
                'gemeldet_at' => $letzteMail), 'ereignis' => null);
        }

        $alarmSeit = isset($z['alarm_seit']) && $z['alarm_seit'] !== null ? (int)$z['alarm_seit'] : (int)$z['seit'];
        $gemeldet  = isset($z['gemeldet_at']) && $z['gemeldet_at'] !== null ? (int)$z['gemeldet_at'] : $alarmSeit;

        if ($phase === 'aktiv') {
            if ($erfuellt) {
                if ($erinnernS > 0 && $now - $gemeldet >= $erinnernS) {
                    return array('zustand' => array('phase' => 'aktiv', 'seit' => (int)$z['seit'],
                        'alarm_seit' => $alarmSeit, 'gemeldet_at' => $now), 'ereignis' => 'erinnerung');
                }
                return array('zustand' => $z, 'ereignis' => null);
            }
            if ($dauerS <= 0) {
                return array('zustand' => $merker($gemeldet), 'ereignis' => 'erholt');
            }
            return array('zustand' => array('phase' => 'erholend', 'seit' => $now, 'alarm_seit' => $alarmSeit,
                'gemeldet_at' => $z['gemeldet_at']), 'ereignis' => null);
        }

        if ($erfuellt) {
            return array('zustand' => array('phase' => 'aktiv', 'seit' => $alarmSeit, 'alarm_seit' => $alarmSeit,
                'gemeldet_at' => $z['gemeldet_at']), 'ereignis' => null);
        }
        if ($now - (int)$z['seit'] >= $dauerS) {
            return array('zustand' => $merker($gemeldet), 'ereignis' => 'erholt');
        }
        return array('zustand' => $z, 'ereignis' => null);
    }

    public static function meldungSchritt(?array $z, int $now, int $erinnernS, int $ruheS = 0): array
    {
        $frisch = array('zustand' => array('phase' => 'aktiv', 'seit' => $now, 'alarm_seit' => $now,
            'gemeldet_at' => $now), 'ereignis' => 'ausgeloest');
        if ($z === null) {
            return $frisch;
        }
        $gemeldet = isset($z['gemeldet_at']) && $z['gemeldet_at'] !== null ? (int)$z['gemeldet_at'] : (int)$z['seit'];
        if ($z['phase'] === 'erholt') {
            if ($ruheS > 0 && $now - $gemeldet < $ruheS) {
                return array('zustand' => array('phase' => 'aktiv', 'seit' => $now, 'alarm_seit' => $now,
                    'gemeldet_at' => $gemeldet), 'ereignis' => null);
            }
            return $frisch;
        }
        if ($erinnernS > 0 && $now - $gemeldet >= $erinnernS) {
            $z['gemeldet_at'] = $now;
            return array('zustand' => $z, 'ereignis' => 'erinnerung');
        }
        return array('zustand' => $z, 'ereignis' => null);
    }
}
