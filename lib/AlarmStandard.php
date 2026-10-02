<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/AlarmRegel.php';
require_once __DIR__ . '/Audit.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Lizenz.php';
require_once __DIR__ . '/Store.php';

final class AlarmStandard
{
    const KATALOG = array();

    public static function anwenden(PDO $pdo, string $siteId, array $geraetearten, ?int $msno, int $now,
        ?array $katalog = null, ?int $maxRegeln = null, array $cfg = array()): int
    {
        $katalog = $katalog !== null ? $katalog : self::KATALOG;
        if (count($katalog) === 0) {
            return 0;
        }
        if ($maxRegeln === null) {

            $w = AlarmRegel::wirksam($cfg, Lizenz::stufeDesPartners($pdo))['max_regeln'];
            $maxRegeln = $w === null ? 0 : $w;
        }
        $siteCfg = (new Store($pdo))->config($siteId);
        $geloescht = isset($siteCfg[AlarmRegel::STANDARD_GELOESCHT]) && is_array($siteCfg[AlarmRegel::STANDARD_GELOESCHT])
            ? $siteCfg[AlarmRegel::STANDARD_GELOESCHT] : array();

        $angelegt = 0;
        foreach ($katalog as $e) {
            if (!in_array($e['geraet'], $geraetearten, true)) {
                continue;
            }
            $key = $e['geraet'] === 'ms' ? $e['key'] . ':' . (int)$msno : $e['key'];
            if (in_array($key, $geloescht, true)) {
                continue;
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM fm_alarm_regel WHERE site_id = ? AND standard_key = ?');
            $st->execute(array($siteId, $key));
            if ((int)$st->fetchColumn() > 0) {
                continue;
            }
            if ($maxRegeln > 0 && AlarmRegel::anzahl($pdo, $siteId) >= $maxRegeln) {
                Audit::log($pdo, array(), 'alarm_standard_grenze', $siteId, $key, $now);
                continue;
            }
            $regel = array(
                'titel' => Lang::t($e['titel_lang']), 'beschreibung' => '', 'aktiv' => true,
                'geraet' => $e['geraet'], 'msno' => $e['geraet'] === 'ms' ? (int)$msno : null,
                'quelle' => $e['quelle'], 'quelle_key' => $e['quelle_key'], 'operator' => $e['operator'],
                'schwelle' => $e['schwelle'], 'schweregrad' => $e['schweregrad'],
                'dauer_s' => null, 'erinnern_s' => null, 'standard_key' => $key,
            );
            try {
                AlarmRegel::speichern($pdo, $siteId, null, $regel, $e['empfaenger'], 'system', $now);
                $angelegt++;
            } catch (\PDOException $ex) {

                if ($ex->getCode() !== '23000') {
                    throw $ex;
                }
            }
        }
        return $angelegt;
    }
}
