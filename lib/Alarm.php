<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).


































declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Cert.php';
require_once __DIR__ . '/Store.php';





require_once __DIR__ . '/Ui/Fleet.php';

final class Alarm
{

    const DEBOUNCE_ZYKLEN = 3;










    const STALE_S       = \FM\Ui\Fleet::STALE_S;
    const BACKUP_WARN_S = \FM\Ui\Fleet::BACKUP_WARN_S;




    const PLATTE_WARN_PROZENT  = 90.0;
    const PLATTE_ERROR_PROZENT = 95.0;


    const ZERT_WARN_S  = 30 * 86400;
    const ZERT_ERROR_S = 7 * 86400;






    const ZERT_CHECK_INTERVAL_S = 3600;





    const GRUENDE_LISTE = array(
        'heartbeat', 'miniserver', 'backup_alt', 'backup_fehlt', 'fehler',
        'platte_voll', 'zert_laeuft_ab',
    );






























    public static function gruende(array $zeile): array
    {
        $out = array();

        $lastSeen = array_key_exists('last_seen', $zeile) ? $zeile['last_seen'] : null;

        if ($lastSeen !== null) {
            $alterS = array_key_exists('alter_s', $zeile) ? $zeile['alter_s'] : null;
            if ($alterS !== null && $alterS > self::STALE_S) {
                $out['heartbeat'] = 'error';
            }

            $fehlerN = isset($zeile['fehler']) ? (int)$zeile['fehler'] : 0;
            if ($fehlerN > 0) {
                $out['fehler'] = 'error';
            }

            $backupErwartet = !empty($zeile['backup_erwartet']);
            $backupAlterS   = array_key_exists('backup_alter_s', $zeile) ? $zeile['backup_alter_s'] : null;
            if ($backupErwartet && $backupAlterS === null) {
                $out['backup_fehlt'] = 'warn';
            } elseif ($backupAlterS !== null && $backupAlterS > self::BACKUP_WARN_S) {
                $out['backup_alt'] = 'warn';
            }

            $msGesamt     = isset($zeile['ms_gesamt']) ? (int)$zeile['ms_gesamt'] : 0;
            $msErreichbar = isset($zeile['ms_erreichbar']) ? (int)$zeile['ms_erreichbar'] : 0;
            if ($msErreichbar < $msGesamt) {
                $out['miniserver'] = 'warn';
            }
        }





        if (array_key_exists('lb_disk_root_percent', $zeile) && $zeile['lb_disk_root_percent'] !== null) {
            $prozent = (float)$zeile['lb_disk_root_percent'];
            if ($prozent >= self::PLATTE_ERROR_PROZENT) {
                $out['platte_voll'] = 'error';
            } elseif ($prozent >= self::PLATTE_WARN_PROZENT) {
                $out['platte_voll'] = 'warn';
            }
        }



        if (array_key_exists('zert_rest_s', $zeile) && $zeile['zert_rest_s'] !== null) {
            $restS = (int)$zeile['zert_rest_s'];
            if ($restS <= self::ZERT_ERROR_S) {
                $out['zert_laeuft_ab'] = 'error';
            } elseif ($restS <= self::ZERT_WARN_S) {
                $out['zert_laeuft_ab'] = 'warn';
            }
        }

        return $out;
    }


















    public static function bewerten(PDO $pdo, array $rows, int $now): array
    {
        $changes = array();

        $selAlarm = $pdo->prepare('SELECT grund, zyklen FROM fm_alarm WHERE site_id = ?');
        $insUp = $pdo->prepare(
            'INSERT INTO fm_alarm (site_id, grund, seit, zyklen) VALUES (?,?,?,1) '
            . 'ON DUPLICATE KEY UPDATE zyklen = zyklen + 1'
        );
        $del = $pdo->prepare('DELETE FROM fm_alarm WHERE site_id = ? AND grund = ?');

        foreach ($rows as $row) {
            if (!isset($row['id'])) {
                continue;
            }
            $siteId = (string)$row['id'];

            $zeile = $row;
            $zeile['lb_disk_root_percent'] = self::diskPercent($pdo, $siteId);
            $zeile['zert_rest_s']          = self::zertRestS($pdo, $siteId, $now);

            $aktuell = self::gruende($zeile);

            $selAlarm->execute(array($siteId));
            $bestehend = array();
            foreach ($selAlarm->fetchAll() as $r) {
                $bestehend[$r['grund']] = (int)$r['zyklen'];
            }

            foreach (self::GRUENDE_LISTE as $grund) {
                $istAktiv  = isset($aktuell[$grund]);
                $warZyklen = isset($bestehend[$grund]) ? $bestehend[$grund] : 0;

                if ($istAktiv) {
                    $insUp->execute(array($siteId, $grund, $now));
                    $neueZyklen = $warZyklen + 1;
                    if ($neueZyklen === self::DEBOUNCE_ZYKLEN) {
                        $changes[] = array(
                            'site_id' => $siteId,
                            'grund'   => $grund,
                            'art'     => 'alarm',
                            'schwere' => $aktuell[$grund],
                            'zyklen'  => $neueZyklen,
                        );
                    }
                } elseif ($warZyklen > 0) {
                    $del->execute(array($siteId, $grund));
                    if ($warZyklen >= self::DEBOUNCE_ZYKLEN) {
                        $changes[] = array(
                            'site_id' => $siteId,
                            'grund'   => $grund,
                            'art'     => 'erholung',
                        );
                    }
                }
            }
        }

        return $changes;
    }





    const STUMM_MAX_S = 30 * 86400;


    const STUMM_KEY = 'stumm_bis';










    public static function stummBis(PDO $pdo, string $siteId): int
    {
        $store = new Store($pdo);
        $cfg   = $store->config($siteId);
        return isset($cfg[self::STUMM_KEY]) ? (int)$cfg[self::STUMM_KEY] : 0;
    }












    public static function stummSetzen(PDO $pdo, string $siteId, int $bis, int $now): int
    {
        $max = $now + self::STUMM_MAX_S;
        if ($bis > $max) {
            $bis = $max;
        }
        if ($bis <= $now) {
            $bis = 0;
        }

        $store = new Store($pdo);
        $cfg   = $store->config($siteId);
        if ($bis === 0) {
            unset($cfg[self::STUMM_KEY]);
        } else {
            $cfg[self::STUMM_KEY] = $bis;
        }
        $store->setConfig($siteId, $cfg, $now);
        return $bis;
    }








    private static function diskPercent(PDO $pdo, string $siteId): ?float
    {
        $st = $pdo->prepare(
            "SELECT val FROM fm_metric_live WHERE site_id = ? AND scope = 'lb' "
            . "AND msno = 0 AND mkey = 'lb_disk_root_percent'"
        );
        $st->execute(array($siteId));
        $val = $st->fetchColumn();
        if ($val === false) {
            return null;
        }
        return (float)$val;
    }











    private static function zertRestS(PDO $pdo, string $siteId, int $now): ?int
    {











        $kurz     = substr(hash('sha256', $siteId), 0, 16);
        $expKey   = 'alarm_zert_exp_' . $kurz;
        $checkKey = 'alarm_zert_checked_' . $kurz;

        $expCached     = self::metaGet($pdo, $expKey);
        $checkedAtRaw  = self::metaGet($pdo, $checkKey);
        $checkedAt     = ($checkedAtRaw !== null) ? (int)$checkedAtRaw : null;

        $brauchtPruefung = ($expCached === null) || ($checkedAt === null)
            || ($now - $checkedAt >= self::ZERT_CHECK_INTERVAL_S);

        if ($brauchtPruefung) {
            $exp = self::liesZertifikatExp($pdo, $siteId);
            if ($exp === null) {
                return null;
            }
            self::metaSet($pdo, $expKey, (string)$exp);
            self::metaSet($pdo, $checkKey, (string)$now);
            return $exp - $now;
        }

        return (int)$expCached - $now;
    }








    private static function liesZertifikatExp(PDO $pdo, string $siteId): ?int
    {
        $st = $pdo->prepare('SELECT chain FROM fm_site WHERE id = ?');
        $st->execute(array($siteId));
        $chain = $st->fetchColumn();
        if ($chain === false || $chain === '') {
            return null;
        }
        $parts = explode('~', (string)$chain);
        if ($parts[0] === '') {
            return null;
        }
        try {
            $leaf = Cert::decode($parts[0]);
        } catch (\Throwable $e) {
            return null;
        }
        return isset($leaf['exp']) ? (int)$leaf['exp'] : null;
    }

    private static function metaGet(PDO $pdo, string $key): ?string
    {
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array($key));
        $row = $st->fetch();
        return $row ? (string)$row['v'] : null;
    }

    private static function metaSet(PDO $pdo, string $key, string $value): void
    {
        $st = $pdo->prepare(
            'INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)'
        );
        $st->execute(array($key, $value));
    }
}
