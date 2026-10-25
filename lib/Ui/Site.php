<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use PDO;
use FM\Store;
use FM\Metrics;
use FM\Events;

require_once __DIR__ . '/../Store.php';
require_once __DIR__ . '/../AlarmPruefung.php';
require_once __DIR__ . '/../Metrics.php';
require_once __DIR__ . '/../Events.php';

final class Site
{

    public static function rpcOffen(PDO $pdo, string $siteId, int $now): bool
    {
        require_once __DIR__ . '/../Rpc.php';
        try {
            return \FM\Rpc::offenAmStandort($pdo, $siteId, $now);
        } catch (\PDOException $e) {
            return false;
        }
    }

    const JOB_KATALOG = array(
        'ping'             => 'Lebenszeichen anfordern',
        'inventory_now'    => 'Inventar jetzt erheben',
        'backup_now'       => 'Backup jetzt erstellen',
        'telemetry_reload' => 'Telemetrie-Auswahl neu laden',
        'logs_collect'     => 'Diagnosepaket zusammenstellen',
        'tunnel_open'      => 'Fernwartung öffnen',
        'tunnel_close'     => 'Fernwartung beenden',
    );

    const AUSFUEHRBAR = array(
        'ping'         => 1,
        'backup_now'   => 1,
        'tunnel_open'  => 1,
        'tunnel_close' => 1,

        'firmware_update' => 1,
        'plugin_update'   => 1,
    );

    const STUMM_DAUERN = array(
        'aus' => 0,
        '1h'  => 3600,
        '4h'  => 4 * 3600,
        '24h' => 86400,
        '7d'  => 7 * 86400,
        '30d' => 30 * 86400,
    );

    public static function stummDauer(string $schluessel): ?int
    {
        foreach (self::STUMM_DAUERN as $k => $sekunden) {
            if ((string)$k === $schluessel) {
                return (int)$sekunden;
            }
        }
        return null;
    }

    const GEPLANT = array(
        'inventory_now'    => 1,
        'telemetry_reload' => 1,
        'logs_collect'     => 1,
    );

    const CHALLENGE_TYPEN = array(
        'tunnel_open'  => 1,
        'tunnel_close' => 1,
    );

    const MELDUNGEN_LIMIT  = 100;
    const BACKUPS_LIMIT    = 100;

    const AUFTRAEGE_LIMIT  = 500;

    public static function daten(PDO $pdo, string $siteId, int $now): array
    {
        $store = new Store($pdo);
        $site  = $store->siteById($siteId);
        if (empty($site)) {
            return array('site' => array());
        }

        $lastSeen = ($site['last_seen'] !== null) ? (int)$site['last_seen'] : null;

        $cfg = $store->config($siteId);

        return array(
            'site' => array(
                'id'            => (string)$site['id'],
                'name'          => (string)$site['name'],
                'state'         => (string)$site['state'],
                'last_seen'     => $lastSeen,
                'alter_s'       => ($lastSeen !== null) ? ($now - $lastSeen) : null,
                'created_at'    => (int)$site['created_at'],

                'loxberry_name' => isset($site['loxberry_name']) && $site['loxberry_name'] !== null
                    ? (string)$site['loxberry_name'] : null,
            ),
            'live'          => Metrics::live($pdo, $siteId),
            'inventar'      => $store->miniservers($siteId),
            'backups'       => self::backups($pdo, $siteId),
            'meldungen'     => Events::recent($pdo, $siteId, self::MELDUNGEN_LIMIT),
            'auftraege'     => self::auftraege($pdo, $siteId),
            'einstellungen' => array(
                'desired' => $store->desired($siteId),
                'config'  => $cfg,
            ),

            'stumm_bis'     => isset($cfg[\FM\AlarmPruefung::STUMM_KEY]) ? (int)$cfg[\FM\AlarmPruefung::STUMM_KEY] : 0,

            'tunnel_offen'  => Events::tunnelOffen($pdo, $siteId) || self::rpcOffen($pdo, $siteId, time()),

            'schwere_je_msno' => Events::schwereJeMsno($pdo, $siteId),

            'anzahl_je_msno'  => Events::anzahlJeMsno($pdo, $siteId),
        );
    }

    private static function backups(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare(
            'SELECT id, msno, ts, scope, sha256, size, files, name, created_at, schluessel_tresor, sha256_klar '
            . 'FROM fm_backup WHERE site_id = ? ORDER BY ts DESC LIMIT ' . self::BACKUPS_LIMIT
        );
        $st->execute(array($siteId));
        return $st->fetchAll();
    }

    public static function backupsForMsno(PDO $pdo, string $siteId, int $msno): array
    {
        $st = $pdo->prepare(
            'SELECT id, msno, ts, scope, sha256, size, files, name, created_at, schluessel_tresor, sha256_klar '
            . 'FROM fm_backup WHERE site_id = ? AND msno = ? ORDER BY ts DESC LIMIT ' . self::BACKUPS_LIMIT
        );
        $st->execute(array($siteId, $msno));
        return $st->fetchAll();
    }

    public static function projektForMsno(PDO $pdo, string $siteId, int $msno): ?array
    {
        $st = $pdo->prepare(
            'SELECT sha256, size, aktualisiert_at, config_version, creator, cust, '
            . 'dateiname, abgelegt, schluessel_tresor, schluessel_offen '
            . 'FROM fm_ms_projekt WHERE site_id = ? AND msno = ?'
        );
        $st->execute(array($siteId, $msno));
        $row = $st->fetch();
        return $row !== false ? $row : null;
    }

    public static function projektCustomForMsno(PDO $pdo, string $siteId, int $msno): array
    {
        $st = $pdo->prepare(
            'SELECT id, anzeigename, bemerkung, size, sha256, config_version, creator, cust, herkunft, '
            . 'hochgeladen_email, hochgeladen_at, aktualisiert_at, '
            . 'ausgecheckt_von, ausgecheckt_email, ausgecheckt_at, schluessel_tresor '

            . 'FROM fm_ms_projekt_custom WHERE site_id = ? AND msno = ? ORDER BY aktualisiert_at DESC'
        );
        $st->execute(array($siteId, $msno));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function auftraege(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare(
            'SELECT j.id, j.type, j.payload, j.state, j.attempts, j.created_at, j.delivered_at, j.acked_at, j.result, j.result_code, j.result_args, j.device_id, '
            . 'j.created_by, COALESCE(NULLIF(u.name, \'\'), u.email) AS von_name '
            . 'FROM fm_job j LEFT JOIN fm_puser u ON u.id = j.created_by '
            . 'WHERE j.site_id = ? ORDER BY j.id DESC LIMIT ' . self::AUFTRAEGE_LIMIT
        );
        $st->execute(array($siteId));
        return $st->fetchAll();
    }
}
