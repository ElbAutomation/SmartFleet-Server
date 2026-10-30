<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Api;

require_once __DIR__ . '/../Meta.php';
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
require_once __DIR__ . '/../Statistik.php';
require_once __DIR__ . '/../LoxoneFirmware.php';
require_once __DIR__ . '/../Version.php';
require_once __DIR__ . '/../Geraet.php';
require_once __DIR__ . '/../Nummern.php';
require_once __DIR__ . '/../Uebersetzung.php';
require_once __DIR__ . '/../GeraeteUpdate.php';
require_once __DIR__ . '/../Fernwartung.php';
require_once __DIR__ . '/../AssetCache.php';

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
use FM\LoxoneFirmware;
use FM\Meta;
use FM\UpdatePlaner;
use FM\Metrics;
use FM\AssetCache;
use FM\Projekt;
use FM\ProjektAblage;
use FM\ProjektCustom;
use FM\Request;
use FM\Session;
use FM\Sig;
use FM\SigException;
use FM\Statistik;
use FM\Store;
use FM\Geraet;
use FM\Nummern;
use FM\Uebersetzung;
use FM\GeraeteUpdate;
use FM\Version;
use FM\Wartung;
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

    const SYNC_FRIST = 15.0;
    const ALARM_MIN_REST = 3.0;

    const INGEST_BIS = 6.0;

    const META_ALARM_LAST_RUN = 'alarm_last_run';

    const ALARM_MIN_INTERVAL_S = 60;

    const META_ABLAGE_LAST_RUN = 'ablage_aufraeumen_last_run';

    const META_HAUSMEISTER = 'hausmeister_last_run';

    const META_ASSET_CACHE = 'asset_cache_last_run';
    const HAUSMEISTER_INTERVAL_S = 60;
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

        $geraet['_msno'] = Nummern::geraetMsno($pdo, (string)$geraet['id']);
        $in = Uebersetzung::eingang($pdo, $geraet, $in, $now);

        $geraet['_rueck'] = Nummern::rueckKarte($pdo, $geraet);

        $seq = isset($in['seq']) ? (int)$in['seq'] : 0;
        $store->touchDevice((string)$geraet['id'], $now, $seq);

        $ingest = array('live' => 0, 'hist' => 0, 'skipped' => 0, 'records' => 0);

        $siteCfg = $store->config($siteId);
        if (isset($in['samples']) && is_array($in['samples'])) {
            $ingest = Metrics::ingest($pdo, $siteId, $in['samples'], $now, $siteCfg, $pollStart + self::INGEST_BIS);
        }

        try {
            $stufe = Lizenz::stufeDesPartners($pdo);
        } catch (\Throwable $e) {
            $stufe = '';
        }
        $chartAuswahl = null;
        $chartAnforderungen = null;
        try {
            $chartAuswahl = Chart::syncSchritt($pdo, $siteId, $in, (int)$ingest['records'], $now, $stufe);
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

            $tresorVoll = self::$tresorVoll !== null ? (bool)self::$tresorVoll : Lizenz::hat($stufe, 'tresor');
            if (!empty($in['vault_widerruf'])) {

                if (count($store->geraete($siteId)) <= 1) {
                    Vault::eintraegeLoeschen($pdo, $siteId);
                } else {
                    $gNr = $geraet['_msno'];
                    $schl = array($gNr === 0 ? 'tunnel' : 'tunnel' . $gNr);
                    foreach (array_keys($geraet['_rueck']) as $m) {
                        $schl[] = 'ms' . $m;
                    }
                    Vault::eintraegeLoeschenFuer($pdo, $siteId, $schl);
                }
                $vaultWiderruf = true;
            } elseif ($tresorVoll && isset($in['vault']) && is_array($in['vault'])) {
                $vaultOk = Vault::annehmen($pdo, $siteId, $in['vault'], 'agent', $now);
            }

            $siegelt = !empty($in['backup_siegel']);

            $tresorZeile = Vault::fuerSync($pdo, $siteId);
            $vaultInfo = ($tresorVoll || $siegelt) && $tresorZeile !== null ? $tresorZeile[0] : null;
            Vault::meldungenImSync($pdo, $siteId, $now, $tresorZeile === null ? null : $tresorZeile[1], true);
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
            $alt = function (string $k) use ($geraet): ?string {
                return isset($geraet[$k]) && $geraet[$k] !== null ? (string)$geraet[$k] : null;
            };
            if ($lbName !== null && $lbName !== $alt('name_sync')) {
                $store->updateLoxberryName($geraetId, $lbName);
            }
            if ($lbVersion !== null && $lbVersion !== $alt('version')) {
                $store->updateLoxberryVersion($geraetId, $lbVersion);
            }
            if ($lbId !== null) {
                $store->updateLoxberryId($geraetId, $lbId);
            }
            if ($lbChip !== null && $lbChip !== $alt('chip')) {
                $store->setAgentChip($geraetId, $lbChip);
            }
            if ($agentVersion !== null && $agentVersion !== $alt('agent_version')) {
                $store->setAgentVersion($geraetId, $agentVersion);
            }
            if ($updGemeldet && ($updVerfuegbar !== $alt('update_verfuegbar')
                || ($updStufe === null ? null : (string)$updStufe) !== $alt('update_stufe'))) {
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

        $store->herrenloseJobsUebernehmen((string)$geraet['id'], $siteId);
        $jobs = $store->queuedJobs((string)$geraet['id'], self::JOB_LIMIT);
        $zustellung = Uebersetzung::auftraege($pdo, $geraet, $jobs);
        $store->jobsVerwerfen($zustellung['verwerfen'], 'Miniserver wird nicht mehr von diesem Gateway übertragen', $now);
        $jobs = $zustellung['liefern'];
        if (count($jobs) > 0) {
            $store->markDelivered(array_column($jobs, 'id'), $now);
        }

        try {
            $hausmeister = Meta::riegel($pdo, self::META_HAUSMEISTER, $now, self::HAUSMEISTER_INTERVAL_S);
            if ($hausmeister) {
                $store->pruneNonces($now - self::NONCE_TTL);
            }
            $frist = function (float $budget) use ($pollStart): float {
                return min(microtime(true) + $budget, $pollStart + self::SYNC_FRIST);
            };
            Metrics::rollup($pdo, $now, $frist(self::ROLLUP_BUDGET));
            if ($hausmeister) {
                Metrics::prune($pdo, $now, $frist(self::PRUNE_BUDGET), $cfg);
            }
            try {
                Chart::hintergrund($pdo, $now, $cfg, $stufe, Lizenz::STANDARD_PFAD, null, $pollStart + self::SYNC_FRIST);
            } catch (Throwable $e) {
                error_log('fm sync: Chart-Hintergrundarbeit fehlgeschlagen: ' . $e->getMessage());
            }

            if (isset($in['events']) && is_array($in['events'])) {
                Events::ingest($pdo, $siteId, $in['events'], $now);

                Fernwartung::nachIngest($pdo, $siteId, $in['events'], $now);
            }
            $meldungenTage = Events::keepDaysFor($siteCfg, $cfg);
            Events::prune($pdo, $siteId, $meldungenTage, $now, $frist(self::EVENTS_PRUNE_BUDGET));

            $store->pruneJobs($siteId, $meldungenTage, $now, $frist(self::EVENTS_PRUNE_BUDGET));

            if ($hausmeister) {
                Session::prune($pdo, $now);
            }

            if ($hausmeister) {
                Auth::pruneTries($pdo, $now);
            }

            if ($hausmeister) {
                Audit::prune($pdo, Audit::RETENTION_DAYS, $now);
            }

            if ($hausmeister) {
                Challenge::prune($pdo, $now);
            }

            $alarmRest = $pollStart + self::SYNC_FRIST - microtime(true);
            if ($alarmRest >= self::ALARM_MIN_REST && self::alarmlaufErlaubt($pdo, $now)) {
                $alarmStart = microtime(true);

                $fleetRows = Fleet::rows($pdo, $now);
                AlarmPruefung::laufen($pdo, $now, $fleetRows, $cfg);

                $versandDauer = 0.0;
                if (Lizenz::hat($stufe, 'alarme')) {
                    $ereignisse = AlarmLauf::laufen($pdo, $now, $fleetRows, min(AlarmLauf::BUDGET_S, $alarmRest));
                    $alarmDauer = microtime(true) - $alarmStart;
                    $versandStart = microtime(true);
                    AlarmVersand::senden($pdo, $ereignisse, $cfg, $now);
                    $versandDauer = microtime(true) - $versandStart;
                } else {
                    AlarmLauf::cursorNachziehen($pdo, $now);
                    $alarmDauer = microtime(true) - $alarmStart;
                }
                if ($alarmDauer > self::ALARM_BUDGET) {
                    error_log('fm sync: Alarmlauf (Auswertung) ' . round($alarmDauer, 3)
                        . 's - ueber dem Budget von ' . self::ALARM_BUDGET . 's');
                }
                if ($versandDauer > AlarmVersand::BUDGET_S) {
                    error_log('fm sync: Alarmversand ' . round($versandDauer, 3)
                        . 's - ueber dem Budget von ' . AlarmVersand::BUDGET_S . 's');
                }
            }
        } catch (Throwable $e) {
            error_log('fm sync: Hintergrundarbeit (rollup/prune/events) fehlgeschlagen: ' . $e->getMessage());
            Metrics::recordBgFailure($pdo, $e->getMessage());
        }

        try {
            if (microtime(true) - $pollStart < self::ELEMENTE_START_BIS
                && ElementkatalogUpdate::aktiv($cfg)
                && Chart::erlaubt($stufe)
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

        try {
            if (microtime(true) - $pollStart < UpdatePlaner::POLL_START_BIS && !Wartung::aktiv($now)) {
                Statistik::imPoll($pdo, $cfg, $now);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Statistik fehlgeschlagen: ' . $e->getMessage());
        }

        try {
            if (microtime(true) - $pollStart < UpdatePlaner::POLL_START_BIS && !Wartung::aktiv($now)) {
                LoxoneFirmware::imPoll($pdo, $cfg, $now);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Loxone-Firmware fehlgeschlagen: ' . $e->getMessage());
        }

        $elementPruefung = null;
        try {
            if (Chart::erlaubt($stufe)) {
                if (isset($in['samples']) && is_array($in['samples'])) {
                    ElementAnalyse::ausSamples($pdo, $cfg, $siteId, $in['samples'], $now);
                }
                if (microtime(true) - $pollStart < self::ELEMENTE_START_BIS) {
                    ElementAnalyse::anstossen($pdo, $cfg, $siteId, $now);
                }

                $nurMs = count($store->geraete($siteId)) > 1
                    ? array_keys($geraet['_rueck']) : null;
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
                && Meta::riegel($pdo, self::META_ABLAGE_LAST_RUN, $now, self::ABLAGE_INTERVAL_S)) {
                require_once __DIR__ . '/../ProjektCustom.php';
                $bsAblage = new BackupStore($cfg['storage_dir']);
                Projekt::sweep($pdo, $bsAblage, $now);
                ProjektCustom::sweep($pdo, $bsAblage, $now);
                Backup::sweep($pdo, $bsAblage, $now);
                $bsAblage->waisenRaeumen($pdo, $now, microtime(true) + 1.0);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Ablage aufraeumen uebersprungen: ' . $e->getMessage());
        }

        try {
            if ($pollStart + self::SYNC_FRIST - microtime(true) >= 5.0
                && Meta::riegel($pdo, self::META_ASSET_CACHE, $now, AssetCache::PRUEF_ABSTAND)) {
                AssetCache::pruefen($cfg);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Asset-Cache-Pruefung uebersprungen: ' . $e->getMessage());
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
        return Meta::riegel($pdo, self::META_ALARM_LAST_RUN, $now, self::ALARM_MIN_INTERVAL_S);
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
