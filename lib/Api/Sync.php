<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Api;

require_once __DIR__ . '/../Lizenz.php';

use FM\Alarm;
use FM\AlarmMail;
use FM\Audit;
use FM\Auth;
use FM\B64;
use FM\Backup;
use FM\BackupStore;
use FM\Challenge;
use FM\Ed;
use FM\Events;
use FM\Lizenz;
use FM\Metrics;
use FM\Request;
use FM\Session;
use FM\Sig;
use FM\SigException;
use FM\Store;
use FM\Ui\Fleet;
use FM\Vault;
use PDO;
use Throwable;

final class Sync
{

    const JOB_LIMIT = 20;

    const NONCE_TTL = 900;

    const ROLLUP_BUDGET = 2.0;
    const PRUNE_BUDGET  = 1.0;

    const EVENTS_PRUNE_BUDGET = 0.5;

    const ALARM_BUDGET = 1.0;

    const META_ALARM_LAST_RUN = 'alarm_last_run';

    const ALARM_MIN_INTERVAL_S = 60;

    public static function handle(array $req, array $cfg, PDO $pdo): array
    {
        if ($req['method'] !== 'POST') {
            return array('status' => 405, 'data' => array('error' => 'method'));
        }
        if (Request::tooLarge($req)) {
            return array('status' => 413, 'data' => array('error' => 'too_large'));
        }

        $now    = time();
        $store  = new Store($pdo);
        $siteId = Request::header($req, 'X-FM-Site');

        $deny = array('status' => 401, 'data' => array('error' => 'unauthorized'));

        if ($siteId === '') {
            return $deny;
        }
        $site = $store->siteById($siteId);
        if (count($site) === 0 || $site['state'] !== 'active') {
            return $deny;
        }
        $pub = (string)$site['pub'];
        if (strlen($pub) !== 32) {
            return $deny;
        }

        try {
            Sig::checkRequest(
                array(
                    'method' => $req['method'],
                    'path'   => $req['path'],
                    'time'   => (int)Request::header($req, 'X-FM-Time'),
                    'nonce'  => Request::header($req, 'X-FM-Nonce'),
                    'sig'    => Request::header($req, 'X-FM-Sig'),
                    'body'   => (string)$req['body'],
                ),
                $pub,
                array(
                    'now' => $now,

                    'nonce_seen' => function ($n) use ($store, $siteId, $now) {
                        return !$store->nonceInsert($siteId, $n, $now);
                    },
                )
            );
        } catch (SigException $e) {
            return $deny;
        }

        $in = json_decode((string)$req['body'], true);
        if (!is_array($in)) {
            return array('status' => 400, 'data' => array('error' => 'bad_json'));
        }

        $seq = isset($in['seq']) ? (int)$in['seq'] : 0;
        $store->touchSite($siteId, $now, $seq);

        $ingest = array('live' => 0, 'hist' => 0, 'skipped' => 0, 'records' => 0);
        if (isset($in['samples']) && is_array($in['samples'])) {
            $ingest = Metrics::ingest($pdo, $siteId, $in['samples'], $now);
        }

        $vaultOk = array();
        $vaultWiderruf = false;
        $vaultInfo = null;
        try {
            if (!empty($in['vault_widerruf'])) {
                Vault::eintraegeLoeschen($pdo, $siteId);
                $vaultWiderruf = true;
            } elseif (isset($in['vault']) && is_array($in['vault'])) {
                $vaultOk = Vault::annehmen($pdo, $siteId, $in['vault'], 'agent', $now);
            }
            $vaultInfo = Vault::oeffentlich($pdo, $siteId);
        } catch (\Throwable $e) {
            error_log('FM Sync: Tresor uebersprungen: ' . $e->getMessage());
            $vaultOk = array();
            $vaultWiderruf = false;
            $vaultInfo = null;
        }

        if (isset($in['samples']) && is_array($in['samples'])) {
            foreach ($in['samples'] as $s) {
                if (!is_array($s) || !isset($s['ms']) || !is_array($s['ms'])) {
                    continue;
                }
                foreach ($s['ms'] as $m) {
                    if (!is_array($m) || !isset($m['msno']) || !is_numeric($m['msno'])) {
                        continue;
                    }

                    $msnoNum = $m['msno'] + 0;
                    if ($msnoNum < 0 || $msnoNum > Metrics::MSNO_MAX) {
                        continue;
                    }
                    $info = (isset($m['ident']) && is_array($m['ident'])) ? $m['ident'] : array();
                    $info['reachable'] = !empty($m['reachable']) ? 1 : 0;

                    if (isset($m['devtree']) && is_array($m['devtree'])) {
                        $info['devicetree'] = json_encode($m['devtree']);
                    }
                    $store->upsertMiniserver($siteId, (int)$msnoNum, $info, $now);
                }
            }
        }

        if (isset($in['samples']) && is_array($in['samples'])) {
            $lbName = null;
            $lbVersion = null;
            $lbId = null;
            foreach ($in['samples'] as $s) {
                if (is_array($s) && isset($s['lb_name']) && is_string($s['lb_name']) && $s['lb_name'] !== '') {
                    $lbName = $s['lb_name'];
                }

                if (is_array($s) && isset($s['lb_version']) && is_string($s['lb_version']) && $s['lb_version'] !== '') {
                    $lbVersion = $s['lb_version'];
                }
                if (is_array($s) && isset($s['lb_id']) && is_string($s['lb_id']) && $s['lb_id'] !== '') {
                    $lbId = $s['lb_id'];
                }
            }
            if ($lbName !== null) {
                $store->updateLoxberryName($siteId, $lbName);
            }
            if ($lbVersion !== null) {
                $store->updateLoxberryVersion($siteId, $lbVersion);
            }
            if ($lbId !== null) {
                $store->updateLoxberryId($siteId, $lbId);
            }
        }

        if (isset($in['ack']) && is_array($in['ack'])) {
            $store->ackJobs($siteId, $in['ack'], $now);
        }

        if (isset($in['selftest']) && is_array($in['selftest'])) {
            $u = isset($in['selftest']['url']) && is_string($in['selftest']['url'])
               ? $in['selftest']['url'] : '';
            $s = isset($in['selftest']['status']) && is_numeric($in['selftest']['status'])
               ? (int)$in['selftest']['status'] : 0;

            if ($u !== '' && isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== '') {
                $aktuell = (new BackupStore($cfg['storage_dir']))->ensure();
                if ($aktuell['canary'] !== '' && substr($u, -strlen($aktuell['canary'])) === $aktuell['canary']) {
                    Backup::setGuard($pdo, $aktuell['canary'], $s, $now);
                }
            }
        }

        $jobs = $store->queuedJobs($siteId, self::JOB_LIMIT);
        if (count($jobs) > 0) {
            $store->markDelivered(array_column($jobs, 'id'), $now);
        }

        $store->pruneNonces($now - self::NONCE_TTL);
        try {
            Metrics::rollup($pdo, $now, microtime(true) + self::ROLLUP_BUDGET);
            Metrics::prune($pdo, $now, microtime(true) + self::PRUNE_BUDGET, $cfg);

            if (isset($in['events']) && is_array($in['events'])) {
                Events::ingest($pdo, $siteId, $in['events'], $now);

                foreach ($in['events'] as $e) {
                    if (is_array($e) && isset($e['src']) && $e['src'] === Events::TUNNEL_CLOSED_SRC) {
                        Events::forgetTunnelUrl($pdo, $siteId);
                        break;
                    }
                }
            }
            Events::prune(
                $pdo, $siteId, Events::keepDaysFor($store->config($siteId), $cfg),
                $now, microtime(true) + self::EVENTS_PRUNE_BUDGET
            );

            Session::prune($pdo, $now);

            Auth::pruneTries($pdo, $now);

            Audit::prune($pdo, Audit::RETENTION_DAYS, $now);

            Challenge::prune($pdo, $now);

            if (Lizenz::hat(Lizenz::stufeDesPartners($pdo), 'alarme') && self::alarmlaufErlaubt($pdo, $now)) {
                $alarmStart = microtime(true);
                $changes = Alarm::bewerten($pdo, Fleet::rows($pdo, $now), $now);
                AlarmMail::melden($pdo, $changes, $cfg, $now);

                $alarmDauer = microtime(true) - $alarmStart;
                if ($alarmDauer > self::ALARM_BUDGET) {
                    error_log('fm sync: Alarmlauf ' . round($alarmDauer, 3)
                        . 's - ueber dem Budget von ' . self::ALARM_BUDGET . 's');
                }
            }
        } catch (Throwable $e) {
            error_log('fm sync: Hintergrundarbeit (rollup/prune/events) fehlgeschlagen: ' . $e->getMessage());
            Metrics::recordBgFailure($pdo, $e->getMessage());
        }

        $desired = $store->desired($siteId);
        $selftestUrl = '';
        if (isset($cfg['base_url']) && is_string($cfg['base_url']) && $cfg['base_url'] !== ''
            && isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== '') {
            $bs = new BackupStore($cfg['storage_dir']);
            $g  = $bs->ensure();
            $relPfad = ($g['canary'] !== '') ? self::relativerWebpfad($cfg['storage_dir']) : null;
            if ($relPfad !== null) {
                $selftestUrl = rtrim($cfg['base_url'], '/') . '/' . $relPfad . '/' . $g['canary'];
            }
        }
        $desired['selftest'] = array('url' => $selftestUrl);

        $antwort = array(
            'v'                 => 1,
            'server_time'       => $now,
            'desired'           => $desired,
            'jobs'              => $jobs,
            'accepted'          => $ingest['live'],
            'records'           => $ingest['records'],
            'vault_ok'          => $vaultOk,
            'vault_widerruf_ok' => $vaultWiderruf,
        );
        if ($vaultInfo !== null) {
            $antwort['vault'] = $vaultInfo;

            try {
                $namen = array();
                foreach ($store->miniservers($siteId) as $m) {
                    $msno = (int)$m['msno'];
                    $n = isset($m['name']) ? trim((string)$m['name']) : '';
                    if ($msno >= 1 && $msno <= 999 && $n !== '' && count($namen) < 200) {
                        $namen['ms' . $msno] = function_exists('mb_substr') ? mb_substr($n, 0, 190, 'UTF-8') : substr($n, 0, 190);
                    }
                }
                $antwort['vault_namen'] = (object)$namen;
            } catch (\Throwable $e) {
                error_log('FM Sync: Tresornamen uebersprungen: ' . $e->getMessage());
            }
        }
        return array('status' => 200, 'data' => $antwort);
    }

    private static function alarmlaufErlaubt(PDO $pdo, int $now): bool
    {

        $pdo->prepare('INSERT IGNORE INTO fm_meta (k, v) VALUES (?, ?)')
            ->execute(array(self::META_ALARM_LAST_RUN, '0'));

        $st = $pdo->prepare(
            'UPDATE fm_meta SET v = ? WHERE k = ? AND CAST(v AS SIGNED) <= ?'
        );
        $st->execute(array((string)$now, self::META_ALARM_LAST_RUN, $now - self::ALARM_MIN_INTERVAL_S));

        return $st->rowCount() === 1;
    }

    private static function relativerWebpfad(string $backupDir): ?string
    {
        $wurzel = realpath(dirname(__DIR__, 2));
        $ziel   = realpath($backupDir);
        if ($wurzel === false || $ziel === false) {
            return null;
        }
        $wurzel = str_replace('\\', '/', $wurzel);
        $ziel   = str_replace('\\', '/', $ziel);
        if (strpos($ziel, $wurzel . '/') !== 0) {
            return null;
        }
        return substr($ziel, strlen($wurzel) + 1);
    }
}
