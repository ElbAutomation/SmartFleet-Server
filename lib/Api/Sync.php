<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Api;

require_once __DIR__ . '/../Lizenz.php';
require_once __DIR__ . '/../AlarmPruefung.php';
require_once __DIR__ . '/../AlarmLauf.php';
require_once __DIR__ . '/../AlarmVersand.php';
require_once __DIR__ . '/../AlarmStandard.php';
require_once __DIR__ . '/../Chart.php';
require_once __DIR__ . '/../ElementkatalogUpdate.php';
require_once __DIR__ . '/../ElementAnalyse.php';
require_once __DIR__ . '/../ProjektAblage.php';
require_once __DIR__ . '/../UpdatePlaner.php';
require_once __DIR__ . '/../Version.php';
require_once __DIR__ . '/../Geraet.php';
require_once __DIR__ . '/../Nummern.php';
require_once __DIR__ . '/../Uebersetzung.php';
require_once __DIR__ . '/../GeraeteUpdate.php';
require_once __DIR__ . '/../Fernwartung.php';

use FM\AlarmLauf;
use FM\AlarmPruefung;
use FM\AlarmVersand;
use FM\Audit;
use FM\Auth;
use FM\Fernwartung;
use FM\B64;
use FM\Backup;
use FM\BackupStore;
use FM\Challenge;
use FM\Chart;
use FM\Ed;
use FM\ElementAnalyse;
use FM\ElementkatalogUpdate;
use FM\Events;
use FM\Lizenz;
use FM\UpdatePlaner;
use FM\Metrics;
use FM\Projekt;
use FM\ProjektAblage;
use FM\ProjektCustom;
use FM\Request;
use FM\Session;
use FM\Sig;
use FM\SigException;
use FM\Store;
use FM\Geraet;
use FM\Nummern;
use FM\Uebersetzung;
use FM\GeraeteUpdate;
use FM\Version;
use FM\Ui\Fleet;
use FM\Vault;
use PDO;
use Throwable;

final class Sync
{

    const JOB_LIMIT = 20;

    public static $tresorVoll = null;

    const NONCE_TTL = 900;

    const ELEMENTE_START_BIS = 10.0;
    const ROLLUP_BUDGET = 2.0;
    const PRUNE_BUDGET  = 1.0;

    const EVENTS_PRUNE_BUDGET = 0.5;

    const ALARM_BUDGET = 1.0;

    const META_ALARM_LAST_RUN = 'alarm_last_run';

    const ALARM_MIN_INTERVAL_S = 60;

    const META_ABLAGE_LAST_RUN = 'ablage_aufraeumen_last_run';
    const ABLAGE_INTERVAL_S = 3600;

    public static function handle(array $req, array $cfg, PDO $pdo): array
    {
        $pollStart = microtime(true);
        if ($req['method'] !== 'POST') {
            return array('status' => 405, 'data' => array('error' => 'method'));
        }
        if (Request::tooLarge($req)) {
            return array('status' => 413, 'data' => array('error' => 'too_large'));
        }

        $now    = time();
        $store  = new Store($pdo);

        $deny = array('status' => 401, 'data' => array('error' => 'unauthorized'));
        $geraet = Geraet::authentisieren($req, $store, $now);
        if ($geraet === null) {
            return $deny;
        }
        $siteId = (string)$geraet['site_id'];

        $in = json_decode((string)$req['body'], true);
        if (!is_array($in)) {
            return array('status' => 400, 'data' => array('error' => 'bad_json'));
        }

        $in = Uebersetzung::eingang($pdo, $geraet, $in, $now);

        $seq = isset($in['seq']) ? (int)$in['seq'] : 0;
        $store->touchDevice((string)$geraet['id'], $now, $seq);

        $ingest = array('live' => 0, 'hist' => 0, 'skipped' => 0, 'records' => 0);
        if (isset($in['samples']) && is_array($in['samples'])) {
            $ingest = Metrics::ingest($pdo, $siteId, $in['samples'], $now);
        }

        $chartAuswahl = null;
        $chartAnforderungen = null;
        try {
            $chartAuswahl = Chart::syncSchritt($pdo, $siteId, $in, (int)$ingest['records'], $now, Lizenz::stufeDesPartners($pdo));
        } catch (\Throwable $e) {
            error_log('FM Sync: Charts uebersprungen: ' . $e->getMessage());
            $chartAuswahl = null;
        }
        if ($chartAuswahl !== null) {
            try {
                $chartAnforderungen = Chart::anforderungenFuerAgent($pdo, $siteId, $now);
            } catch (\Throwable $e) {
                error_log('FM Sync: Chart-Anforderungen uebersprungen: ' . $e->getMessage());
                $chartAnforderungen = null;
            }
        }

        $vaultOk = array();
        $vaultWiderruf = false;
        $vaultInfo = null;
        $tresorVoll = false;
        try {

            $tresorVoll = self::$tresorVoll !== null ? (bool)self::$tresorVoll : Lizenz::hat(Lizenz::stufeDesPartners($pdo), 'tresor');
            if (!empty($in['vault_widerruf'])) {

                if (count($store->geraete($siteId)) <= 1) {
                    Vault::eintraegeLoeschen($pdo, $siteId);
                } else {
                    $gNr = Nummern::geraetMsno($pdo, (string)$geraet['id']);
                    $schl = array($gNr === 0 ? 'tunnel' : 'tunnel' . $gNr);
                    foreach (array_keys(Nummern::rueckKarte($pdo, $geraet)) as $m) {
                        $schl[] = 'ms' . $m;
                    }
                    Vault::eintraegeLoeschenFuer($pdo, $siteId, $schl);
                }
                $vaultWiderruf = true;
            } elseif ($tresorVoll && isset($in['vault']) && is_array($in['vault'])) {
                $vaultOk = Vault::annehmen($pdo, $siteId, $in['vault'], 'agent', $now);
            }

            $siegelt = !empty($in['backup_siegel']);
            $vaultInfo = ($tresorVoll || $siegelt) ? Vault::oeffentlich($pdo, $siteId) : null;
            Vault::meldungenImSync($pdo, $siteId, $now);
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
                    if ($store->upsertMiniserver($siteId, (int)$msnoNum, $info, $now)) {

                        try {
                            \FM\AlarmStandard::anwenden($pdo, $siteId, array('ms'), (int)$msnoNum, $now, null, null, $cfg);
                        } catch (Throwable $e) {
                            error_log('fm sync: Standardregeln fehlgeschlagen: ' . $e->getMessage());
                        }
                    }
                }
            }
        }

        if (isset($in['samples']) && is_array($in['samples'])) {
            $lbName = null;
            $lbVersion = null;
            $lbId = null;

            $lbChip = null;
            $updVerfuegbar = null;
            $updStufe = null;
            $updGemeldet = false;
            $agentVersion = null;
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
                if (is_array($s) && isset($s['lb_plugin_version']) && is_string($s['lb_plugin_version'])
                    && Version::gueltig($s['lb_plugin_version'])) {
                    $agentVersion = $s['lb_plugin_version'];
                }
                if (is_array($s) && isset($s['lb_chip']) && in_array($s['lb_chip'], array('esp32', 'esp32s3'), true)) {
                    $lbChip = $s['lb_chip'];
                }
                if (is_array($s) && array_key_exists('lb_update_stufe', $s)) {
                    $updGemeldet = true;
                    $updStufe = (is_int($s['lb_update_stufe']) && $s['lb_update_stufe'] >= 0 && $s['lb_update_stufe'] <= 4)
                        ? $s['lb_update_stufe'] : null;
                    $updVerfuegbar = (isset($s['lb_update_verfuegbar']) && is_string($s['lb_update_verfuegbar'])
                        && Version::gueltig($s['lb_update_verfuegbar'])) ? $s['lb_update_verfuegbar'] : null;
                }
            }

            $geraetId = (string)$geraet['id'];
            if ($lbName !== null) {
                $store->updateLoxberryName($geraetId, $lbName);
            }
            if ($lbVersion !== null) {
                $store->updateLoxberryVersion($geraetId, $lbVersion);
            }
            if ($lbId !== null) {
                $store->updateLoxberryId($geraetId, $lbId);
            }
            if ($lbChip !== null) {
                $store->setAgentChip($geraetId, $lbChip);
            }
            if ($agentVersion !== null) {
                $store->setAgentVersion($geraetId, $agentVersion);
            }
            if ($updGemeldet) {
                $store->setUpdateMeldung($geraetId, $updVerfuegbar, $updStufe);
            }
        }

        if (isset($in['ack']) && is_array($in['ack'])) {
            $store->ackJobs((string)$geraet['id'], $in['ack'], $now);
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

        $store->herrenloseJobsUebernehmen((string)$geraet['id']);
        $jobs = $store->queuedJobs((string)$geraet['id'], self::JOB_LIMIT);
        $zustellung = Uebersetzung::auftraege($pdo, $geraet, $jobs);
        $store->jobsVerwerfen($zustellung['verwerfen'], 'Miniserver wird nicht mehr von diesem Gateway übertragen', $now);
        $jobs = $zustellung['liefern'];
        if (count($jobs) > 0) {
            $store->markDelivered(array_column($jobs, 'id'), $now);
        }

        $store->pruneNonces($now - self::NONCE_TTL);
        try {
            Metrics::rollup($pdo, $now, microtime(true) + self::ROLLUP_BUDGET);
            Metrics::prune($pdo, $now, microtime(true) + self::PRUNE_BUDGET, $cfg);
            try {
                Chart::hintergrund($pdo, $now, $cfg, Lizenz::stufeDesPartners($pdo));
            } catch (Throwable $e) {
                error_log('fm sync: Chart-Hintergrundarbeit fehlgeschlagen: ' . $e->getMessage());
            }

            if (isset($in['events']) && is_array($in['events'])) {
                Events::ingest($pdo, $siteId, $in['events'], $now);

                Fernwartung::nachIngest($pdo, $siteId, $in['events'], $now);
            }
            $meldungenTage = Events::keepDaysFor($store->config($siteId), $cfg);
            Events::prune($pdo, $siteId, $meldungenTage, $now, microtime(true) + self::EVENTS_PRUNE_BUDGET);

            $store->pruneJobs($siteId, $meldungenTage, $now, microtime(true) + self::EVENTS_PRUNE_BUDGET);

            Session::prune($pdo, $now);

            Auth::pruneTries($pdo, $now);

            Audit::prune($pdo, Audit::RETENTION_DAYS, $now);

            Challenge::prune($pdo, $now);

            if (self::alarmlaufErlaubt($pdo, $now)) {
                $alarmStart = microtime(true);

                $fleetRows = Fleet::rows($pdo, $now);
                AlarmPruefung::laufen($pdo, $now, $fleetRows);
                if (Lizenz::hat(Lizenz::stufeDesPartners($pdo), 'alarme')) {
                    AlarmVersand::senden($pdo, AlarmLauf::laufen($pdo, $now, $fleetRows), $cfg, $now);
                } else {
                    AlarmLauf::cursorNachziehen($pdo, $now);
                }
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

        try {
            if (microtime(true) - $pollStart < self::ELEMENTE_START_BIS
                && ElementkatalogUpdate::aktiv($cfg)
                && Chart::erlaubt(Lizenz::stufeDesPartners($pdo))
                && ElementkatalogUpdate::faellig($pdo, $now)) {
                ElementkatalogUpdate::pruefen($pdo, $cfg, $now);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Elementkatalog-Aktualisierung fehlgeschlagen: ' . $e->getMessage());
        }

        try {
            UpdatePlaner::imPoll($pdo, $cfg, $now, $pollStart);
        } catch (Throwable $e) {
            error_log('fm sync: Update-Planer fehlgeschlagen: ' . $e->getMessage());
        }

        $elementPruefung = null;
        try {
            if (Chart::erlaubt(Lizenz::stufeDesPartners($pdo))) {
                if (isset($in['samples']) && is_array($in['samples'])) {
                    ElementAnalyse::ausSamples($pdo, $cfg, $siteId, $in['samples'], $now);
                }
                if (microtime(true) - $pollStart < self::ELEMENTE_START_BIS) {
                    ElementAnalyse::anstossen($pdo, $cfg, $siteId, $now);
                }

                $nurMs = count($store->geraete($siteId)) > 1
                    ? array_keys(Nummern::rueckKarte($pdo, $geraet)) : null;
                $elementPruefung = ElementAnalyse::fuerAgent($pdo, $cfg, $siteId, $now, ElementAnalyse::AGENT_MAX, $nurMs);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Elementanalyse uebersprungen: ' . $e->getMessage());
            $elementPruefung = null;
        }

        try {
            if (microtime(true) - $pollStart < self::ELEMENTE_START_BIS) {
                ProjektAblage::imPoll($pdo, $cfg, $siteId, $now);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Projektauswertung uebersprungen: ' . $e->getMessage());
        }

        try {
            if (isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== ''
                && self::riegel($pdo, self::META_ABLAGE_LAST_RUN, $now, self::ABLAGE_INTERVAL_S)) {
                require_once __DIR__ . '/../ProjektCustom.php';
                $bsAblage = new BackupStore($cfg['storage_dir']);
                Projekt::sweep($pdo, $bsAblage, $now);
                ProjektCustom::sweep($pdo, $bsAblage, $now);
                Backup::sweep($pdo, $bsAblage, $now);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Ablage aufraeumen uebersprungen: ' . $e->getMessage());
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

        $desired['update'] = GeraeteUpdate::desiredBlock($pdo, $cfg);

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
        if ($chartAuswahl !== null) {
            $antwort['charts_auswahl'] = $chartAuswahl;
        }
        if ($chartAnforderungen !== null) {
            $antwort['chart_anforderungen'] = $chartAnforderungen;
        }

        if ($elementPruefung !== null) {
            $antwort['element_pruefung'] = $elementPruefung;
        }

        if (!empty($in['backup_siegel'])) {
            $antwort['backup_siegel'] = 1;
        }
        if ($vaultInfo !== null && !$tresorVoll) {
            $antwort['vault'] = $vaultInfo;
            $antwort['vault_eintraege'] = 0;
        } elseif ($vaultInfo !== null) {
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

        $antwort = Uebersetzung::ausgang($pdo, $geraet, $antwort);
        return array('status' => 200, 'data' => $antwort);
    }

    private static function alarmlaufErlaubt(PDO $pdo, int $now): bool
    {
        return self::riegel($pdo, self::META_ALARM_LAST_RUN, $now, self::ALARM_MIN_INTERVAL_S);
    }

    private static function riegel(PDO $pdo, string $k, int $now, int $abstand): bool
    {

        $pdo->prepare('INSERT IGNORE INTO fm_meta (k, v) VALUES (?, ?)')
            ->execute(array($k, '0'));

        $st = $pdo->prepare(
            'UPDATE fm_meta SET v = ? WHERE k = ? AND CAST(v AS SIGNED) <= ?'
        );
        $st->execute(array((string)$now, $k, $now - $abstand));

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
