<?php
// POST /api/sync.php - der Minutentakt.
// Nicht /api/v1/sync - Grund siehe Klassenkommentar von Hello.php.
//
// Reihenfolge, aus der Spec: Zeitfenster, Nonce, Signatur, Sperrstatus - und
// ERST DANACH wird der Rumpf geparst. Ein unsignierter Request loest damit
// weder JSON-Verarbeitung noch nennenswerte Arbeit aus.
//
// Sollzustand und Auftraege sind verschiedene Dinge: der Sollzustand geht bei
// jedem Poll vollstaendig mit und braucht keine Quittung, weil der naechste
// Poll ihn ohnehin wiederholt. Auftraege sind einmalig und werden quittiert.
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
    /** Hoechstens so viele Auftraege je Poll - haelt die Antwort klein. */
    const JOB_LIMIT = 20;

    /** Testhaken: Lizenzfunktion 'tresor' vorgeben (null = Lizenz des Partners). */
    public static $tresorVoll = null;

    /** Nonces aelter als das koennen weg: das Zeitfenster ist laengst zu. */
    const NONCE_TTL = 900;

    /**
     * Fix-Runde 1, Important 1: getrennte Budgets statt einer gemeinsamen
     * Frist. Vorher teilten sich rollup() und prune() dieselben 3s in fester
     * Reihenfolge - im Rueckstandsfall (Agent eine Woche still) legt rollup()
     * dann bei jedem Poll den vollen Stapel vor, und prune() kommt gar nicht
     * mehr zum Zug, gerade dann, wenn die Tabelle am groessten ist. Jetzt hat
     * jede Arbeit ihr eigenes Budget, gemessen ab ihrem jeweiligen Beginn.
     */
    const ELEMENTE_START_BIS = 10.0;
    const ROLLUP_BUDGET = 2.0;
    const PRUNE_BUDGET  = 1.0;

    /** Eigenes, kleines Budget fuer Events::prune() - dieselbe Begruendung wie oben. */
    const EVENTS_PRUNE_BUDGET = 0.5;

    /**
     * Der Alarmlauf (Alarmmanagement). ALARM_BUDGET ist keine harte
     * Abbruchgrenze (die hat AlarmLauf::BUDGET_S selbst), sondern die
     * Schwelle, ab der ein Lauf ins Fehlerprotokoll geht - eine wachsende
     * Flotte soll bemerkbar werden, bevor sie den Poll spuerbar verlangsamt.
     */
    const ALARM_BUDGET = 1.0;

    /**
     * Gesamtfrist der Hintergrundarbeit, gemessen ab Pollbeginn
     * (Serveroptimierung M10). Die Einzelbudgets oben liefen jeweils ab
     * "jetzt" und addierten sich; zusammen mit einem grossen Eingang kam ein
     * Sync so an die 30 s des Agenten heran - der wiederholt dann seinen
     * Stapel, und Metrics::ingest zaehlt doppelt. Jede Arbeit bekommt jetzt
     * min(eigenes Budget, Rest bis zur Frist); der Alarmlauf startet nur mit
     * mindestens ALARM_MIN_REST Sekunden Rest (sonst im naechsten Poll).
     */
    const SYNC_FRIST = 15.0;
    const ALARM_MIN_REST = 3.0;
    /**
     * Ab hier (Sekunden nach Pollbeginn) beginnt Metrics::ingest keinen
     * weiteren Datensatz mehr (M10); 'records' sagt dem Agenten, wie weit er
     * seinen Spool kuerzen darf. Danach kommen noch Charts mit denselben
     * Datensaetzen, Meldungen, Tresor und Auftraege.
     */
    const INGEST_BIS = 6.0;

    /**
     * Schluessel in fm_meta: Zeitpunkt (Unix-Sekunden) des letzten
     * tatsaechlich durchgefuehrten, flottenweiten Alarmlaufs.
     */
    const META_ALARM_LAST_RUN = 'alarm_last_run';

    /**
     * Mindestabstand zwischen zwei Alarmlaeufen - der Polltakt selbst (eine
     * Minute). Bis zu 20 Standorte pollen unabhaengig voneinander; ohne den
     * Riegel liefe die Auswertung mehrmals je Minute, und die Standort-
     * pruefungen zaehlten ihre Meldungen mehrfach.
     */
    const ALARM_MIN_INTERVAL_S = 60;

    /**
     * Liegengebliebene Uploads (.part) und offene Projektschluessel K: Die
     * sweep()-Funktionen liefen bisher nur, wenn ein neuer Upload derselben
     * Art begann - ein offenes K konnte so laenger als einen Tag stehen
     * bleiben (Spec 2026-10-20-projektdatei-verschluesselung). Jetzt
     * flottenweit hoechstens stuendlich aus dem Poll.
     */
    const META_ABLAGE_LAST_RUN = 'ablage_aufraeumen_last_run';

    /**
     * Hausmeister: flottenweite Aufraeumarbeit, die nicht an diesem Standort
     * haengt - Nonces, Retention der Systemwerte ueber ALLE Standorte
     * (Metrics::prune, 5 Statements je Standort), Partner-Sitzungen,
     * Login-Versuche, Audit, Challenges. Lief bis 1.6.3 in JEDEM Sync jedes
     * Gateways (Metrics::prune damit quadratisch mit der Flotte); einmal je
     * Minute reicht, die Fristen sind Stunden bis Tage. Die Verdichtung
     * (Metrics::rollup) bleibt je Sync: seit Migration 077 kostet sie ohne
     * Arbeit zwei Indexabfragen, und ihr Durchsatz haengt an der Zahl der
     * Laeufe. Serveroptimierung M2.
     */
    const META_HAUSMEISTER = 'hausmeister_last_run';

    /** Taegliche Pruefung, ob Cache-Header fuer ui/assets ohne 500 laufen (AssetCache, M21). */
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
        // Jede Ablehnung ab hier antwortet gleich: einem Aufrufer wird nicht
        // verraten, ob Geraet oder Standort unbekannt, gesperrt oder die
        // Signatur falsch war. Absender ist das Geraet (fm_device), der
        // Standort folgt aus ihm (Spec 2026-10-06-mehrere-geraete, 5.1).
        $deny = array('status' => 401, 'data' => array('error' => 'unauthorized'));
        $geraet = Geraet::authentisieren($req, $store, $now);
        if ($geraet === null) {
            return $deny;
        }
        $siteId = (string)$geraet['site_id'];

        // Ab hier ist der Absender bewiesen. Erst jetzt wird geparst.
        $in = json_decode((string)$req['body'], true);
        if (!is_array($in)) {
            return array('status' => 400, 'data' => array('error' => 'bad_json'));
        }
        // Lokale Nummern des Geraets -> standortweite msno (Spec
        // 2026-10-06-mehrere-geraete, 5.2). Ab hier kennt der Sync nur noch
        // standortweite Nummern; fuer das erste Geraet ist das die Identitaet.
        $geraet['_msno'] = Nummern::geraetMsno($pdo, (string)$geraet['id']);
        $in = Uebersetzung::eingang($pdo, $geraet, $in, $now);
        // Ab hier aendert der Sync keine Zuordnung mehr: die Rueckkarte
        // einmal statt bis zu viermal (Tresor, Auftraege, Elemente, Antwort; M9).
        $geraet['_rueck'] = Nummern::rueckKarte($pdo, $geraet);

        $seq = isset($in['seq']) ? (int)$in['seq'] : 0;
        $store->touchDevice((string)$geraet['id'], $now, $seq);

        // Telemetrie annehmen. Erst hier, nachdem der Absender bewiesen ist.
        $ingest = array('live' => 0, 'hist' => 0, 'skipped' => 0, 'records' => 0);
        // fm_site_config einmal je Sync (Telemetrie-Historie und Meldungsfrist
        // lasen sie bis 1.6.3 je einzeln, Serveroptimierung M9).
        $siteCfg = $store->config($siteId);
        if (isset($in['samples']) && is_array($in['samples'])) {
            $ingest = Metrics::ingest($pdo, $siteId, $in['samples'], $now, $siteCfg, $pollStart + self::INGEST_BIS);
        }

        // Charts: fail-open fuer den Sync (Bestandsinstallation ohne Tabelle,
        // Migration laeuft nur beim Oeffnen der Einstellungen). Nur die
        // Datensaetze, die Metrics::ingest vollstaendig verarbeitet hat -
        // sonst zaehlte ein gekuerzter, wiederholter Stapel doppelt.
        // Lizenzstufe einmal je Sync statt bei jeder Verwendung neu (je ein
        // SELECT auf fm_partner plus Cert::decode, bis 1.6.3 sechsmal hier).
        // Ein Fehler beim Lesen heisst '' - fail-closed wie in
        // Lizenz::stufeDesPartners() selbst. Serveroptimierung M3.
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

        // Standort-Tresor: Eintraege des Agenten annehmen bzw. auf Widerruf
        // alle Eintraege loeschen (der Tresor selbst bleibt bestehen).
        //
        // Fail-open fuer den Sync, fail-closed fuer den Tresor: Fehlt die
        // Tabelle noch (Bestandsinstallation, Migration laeuft nur beim
        // Oeffnen der Einstellungen), darf das nicht den ganzen Poll mit 500
        // scheitern lassen - Telemetrie, Backups und Auftraege muessen
        // weiterlaufen. Der Agent bekommt dann weder Bestaetigung noch
        // Tresorsicht und sendet seine Eintraege beim naechsten Poll erneut.
        $vaultOk = array();
        $vaultWiderruf = false;
        $vaultInfo = null;
        $tresorVoll = false;
        try {
            // Ohne Lizenzfunktion 'tresor' verschluesselt der Tresor nur die
            // Projektdateien: keine Passwoerter annehmen und dem Gateway den
            // Tresor nicht nennen - ohne seinen Schluessel versiegelt es
            // nichts. Ein Widerruf (Eintraege loeschen) gilt weiter.
            $tresorVoll = self::$tresorVoll !== null ? (bool)self::$tresorVoll : Lizenz::hat($stufe, 'tresor');
            if (!empty($in['vault_widerruf'])) {
                // Ein Geraet allein: alles wie bisher. Mehrere Geraete: nur die
                // Eintraege dieses Geraets (sein Tunnel, seine Miniserver).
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
            // Backups mit dem Passwort Tresor (Spec 2026-10-21-backup-tresor,
            // 4.3): ein Gateway, das Backups versiegelt (backup_siegel),
            // braucht den oeffentlichen Teil in jeder Stufe. Ohne 'tresor'
            // sagt vault_eintraege = 0, dass es keine Passwoerter schicken soll.
            $siegelt = !empty($in['backup_siegel']);
            // fm_vault einmal fuer beides (Serveroptimierung M9).
            $tresorZeile = Vault::fuerSync($pdo, $siteId);
            $vaultInfo = ($tresorVoll || $siegelt) && $tresorZeile !== null ? $tresorZeile[0] : null;
            Vault::meldungenImSync($pdo, $siteId, $now, $tresorZeile === null ? null : $tresorZeile[1], true);
        } catch (\Throwable $e) {
            error_log('FM Sync: Tresor uebersprungen: ' . $e->getMessage());
            $vaultOk = array();
            $vaultWiderruf = false;
            $vaultInfo = null;
        }

        // Inventar mitschreiben. Es kommt nur mit, wenn der Agent es geholt hat -
        // die Strukturdatei ist 277 KB gross und wird nur bei Aenderung gezogen.
        if (isset($in['samples']) && is_array($in['samples'])) {
            foreach ($in['samples'] as $s) {
                if (!is_array($s) || !isset($s['ms']) || !is_array($s['ms'])) {
                    continue;
                }
                foreach ($s['ms'] as $m) {
                    if (!is_array($m) || !isset($m['msno']) || !is_numeric($m['msno'])) {
                        continue;
                    }
                    // msno steht in einer INT-UNSIGNED-Spalte - wie in
                    // Metrics::ingest() ausserhalb ihres Bereichs ueberspringen,
                    // statt den INSERT mit SQLSTATE[22003] scheitern zu lassen.
                    $msnoNum = $m['msno'] + 0;
                    if ($msnoNum < 0 || $msnoNum > Metrics::MSNO_MAX) {
                        continue;
                    }
                    $info = (isset($m['ident']) && is_array($m['ident'])) ? $m['ident'] : array();
                    $info['reachable'] = !empty($m['reachable']) ? 1 : 0;
                    // devtree kommt nur mit, wenn der Agent ihn in diesem
                    // Lauf frisch geholt hat (FM::Collect::devicetree_due(),
                    // gedrosselt) - Store::upsertMiniserver() laesst die
                    // Spalte sonst unangetastet (COALESCE). json_encode()
                    // statt des rohen Werts: die Spalte ist TEXT, kein
                    // nativer JSON-Typ (Projektregel).
                    if (isset($m['devtree']) && is_array($m['devtree'])) {
                        $info['devicetree'] = json_encode($m['devtree']);
                    }
                    if ($store->upsertMiniserver($siteId, (int)$msnoNum, $info, $now)) {
                        // Erstmals aufgetaucht: Standardregeln fuer diesen
                        // Miniserver. Ein Fehler hier darf die Telemetrie
                        // nicht kosten.
                        try {
                            \FM\AlarmStandard::anwenden($pdo, $siteId, array('ms'), (int)$msnoNum, $now, null, null, $cfg);
                        } catch (Throwable $e) {
                            error_log('fm sync: Standardregeln fehlgeschlagen: ' . $e->getMessage());
                        }
                    }
                }
            }
        }

        // LoxBerry-Name mitschreiben (fuer die "Geraet"-Spalte in der
        // Standort-Uebersicht) - kommt nur mit, wenn der Agent
        // lbfriendlyname() ausgelesen hat (leer/undef wird auf dem Agenten
        // selbst schon nicht gesendet, siehe FM::Collect::build_record()).
        // Der letzte Wert in diesem Stapel gewinnt - die Samples stehen in
        // der Reihenfolge, in der der Agent sie gesammelt hat.
        if (isset($in['samples']) && is_array($in['samples'])) {
            $lbName = null;
            $lbVersion = null;
            $lbId = null;
            // Updates der Geraete (Spec 2026-10-06, 2.5/4.3): Chip des Gateways,
            // vom Plugin gemeldete verfuegbare Version und Auto-Update-Stufe.
            $lbChip = null;
            $updVerfuegbar = null;
            $updStufe = null;
            $updGemeldet = false;
            $agentVersion = null;
            foreach ($in['samples'] as $s) {
                if (is_array($s) && isset($s['lb_name']) && is_string($s['lb_name']) && $s['lb_name'] !== '') {
                    $lbName = $s['lb_name'];
                }
                // Version/ID kommen mit demselben Muster wie der Name -
                // letzter Wert im Stapel gewinnt (siehe Kommentar oben).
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
            // Geraeteangaben gehoeren dem sendenden Geraet, nicht dem Standort.
            // Geschrieben wird nur, was sich gegenueber der Zeile aus der
            // Absenderpruefung ($geraet) geaendert hat - bis 1.6.3 bis zu fuenf
            // UPDATEs je Probe ohne Aenderung (Serveroptimierung M9). Die
            // LoxBerry-ID bleibt bei jedem Mal: updateLoxberryId() prueft dabei
            // auch auf doppelte Kennungen und haelt diese Warnung frisch.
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

        // Der Nachweis, dass die Backup-Ablage gesperrt ist. Der Agent prueft von
        // aussen und meldet den Statuscode; hier wird er nur festgehalten. Ohne
        // bestaetigte 403 weist backup/init ab.
        if (isset($in['selftest']) && is_array($in['selftest'])) {
            $u = isset($in['selftest']['url']) && is_string($in['selftest']['url'])
               ? $in['selftest']['url'] : '';
            $s = isset($in['selftest']['status']) && is_numeric($in['selftest']['status'])
               ? (int)$in['selftest']['status'] : 0;
            // Nur der aktuelle Kanarienvogel zaehlt. Sonst haelt ein alter Bericht
            // eine laengst ausgetauschte Datei fuer bestaetigt. Massgeblich ist
            // dafuer die ABLAGE (BackupStore::ensure(), dieselbe Quelle, aus der
            // auch die Selbsttest-URL weiter unten gebaut wird) - NICHT die
            // bereits gespeicherte fm_backup_guard-Zeile: Die faengt bei einem
            // neuen Standort mit canary='' an und wuerde von diesem Vergleich
            // erst befuellt. Ein Abgleich gegen sich selbst haette den
            // allerersten Bericht (und jeden nach einem geloeschten Kanarienvogel)
            // fuer immer verworfen.
            if ($u !== '' && isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== '') {
                $aktuell = (new BackupStore($cfg['storage_dir']))->ensure();
                if ($aktuell['canary'] !== '' && substr($u, -strlen($aktuell['canary'])) === $aktuell['canary']) {
                    Backup::setGuard($pdo, $aktuell['canary'], $s, $now);
                }
            }
        }

        // Auftraege dieses Geraets, Nutzlast in seinen lokalen Nummern; ein
        // Auftrag fuer einen inzwischen fremden Miniserver wird abgeschlossen
        // statt geliefert (Spec 2026-10-06-mehrere-geraete, 5.4).
        $store->herrenloseJobsUebernehmen((string)$geraet['id'], $siteId);
        $jobs = $store->queuedJobs((string)$geraet['id'], self::JOB_LIMIT);
        $zustellung = Uebersetzung::auftraege($pdo, $geraet, $jobs);
        $store->jobsVerwerfen($zustellung['verwerfen'], 'Miniserver wird nicht mehr von diesem Gateway übertragen', $now);
        $jobs = $zustellung['liefern'];
        if (count($jobs) > 0) {
            $store->markDelivered(array_column($jobs, 'id'), $now);
        }

        // Ein kleines Stueck Hintergrundarbeit je Poll: der Ersatz fuer Cron
        // auf Hostern, die keinen verlaesslichen haben. Getrennte Budgets
        // fuer rollup() und prune() (siehe ROLLUP_BUDGET/PRUNE_BUDGET) statt
        // einer gemeinsamen Frist - zusammen 3s, nicht zehn: der Poll soll
        // den Agent nicht warten lassen, und bei einem Standort im
        // Minutentakt sind 1440 Scheiben am Tag reichlich.
        //
        // Fix-Runde 1, Critical 2: die Telemetrie ist an dieser Stelle
        // bereits angenommen - ein Fehler in der Hintergrundarbeit darf den
        // Request nicht mehr scheitern lassen. Der Agent wuerde sonst nie
        // eine gueltige Antwort sehen, seinen Spool behalten und dieselben
        // Samples immer wieder schicken - bei einem dauerhaften Fehler eine
        // Endlosschleife, die ingest() (nicht idempotent: vsum=vsum+...) bei
        // jeder Wiederholung weiter verfaelscht. Der Fehler wird trotzdem
        // sichtbar gemacht (error_log + Zaehler in fm_meta), nicht still
        // geschluckt - ein unsichtbar scheiternder Hintergrundprozess waere
        // der naechste Fehler dieser Sorte.
        //
        // Events::ingest() steht bewusst im selben try/catch: eine Ausnahme
        // beim Ablegen einer Meldung darf den sync-Aufruf ebenfalls nicht
        // scheitern lassen - sonst wiederholt der Agent seinen ganzen
        // Stapel, und Metrics::ingest() (weiter oben, unideompotent) zaehlt
        // dabei doppelt.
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

                // Fernwartung: gespeicherte Adresse nachfuehren (die LETZTE
                // Tunnel-Meldung des Stapels entscheidet - seit dem Nachpoll
                // des Agents koennen Schliessen und neues Oeffnen im selben
                // Stapel stehen) und offene Fernwartungsfehler quittieren,
                // sobald eine Adresse kommt. Die Adresse soll nach dem
                // Schliessen nicht bis zur Aufbewahrungsfrist stehen bleiben:
                // eine URL in der Datenbank sieht aus wie ein Zugang.
                Fernwartung::nachIngest($pdo, $siteId, $in['events'], $now);
            }
            $meldungenTage = Events::keepDaysFor($siteCfg, $cfg);
            Events::prune($pdo, $siteId, $meldungenTage, $now, $frist(self::EVENTS_PRUNE_BUDGET));
            // Auftraege mit derselben Frist wie der Systemstatus (Nutzerwunsch).
            $store->pruneJobs($siteId, $meldungenTage, $now, $frist(self::EVENTS_PRUNE_BUDGET));

            // Session::prune() steht im selben try/catch wie rollup/prune/
            // Events::prune - dieselbe Begruendung: eine Ausnahme beim
            // Aufraeumen der Partner-Sitzungen darf den sync-Aufruf nicht
            // scheitern lassen, sonst wiederholt der Agent seinen Stapel und
            // Metrics::ingest() (weiter oben, nicht idempotent) zaehlt dabei
            // doppelt.
            if ($hausmeister) {
                Session::prune($pdo, $now);
            }

            // Auth::pruneTries() im selben Zug: clearTries() greift nur nach
            // einer GEGLUECKTEN Anmeldung, die Versuche eines Rateangriffs
            // blieben also fuer immer stehen - und das ist genau der Fall, in
            // dem fm_login_try waechst (Abschluss-Review Subsystem 4).
            if ($hausmeister) {
                Auth::pruneTries($pdo, $now);
            }

            // Audit::prune() ebenso: kein eigener Aufraeumpfad (Spec 7.1) -
            // derselbe Poll, der schon Verdichtung, Retention, Nonces und
            // Sitzungen aufraeumt, nimmt auch alte Audit-Eintraege mit.
            if ($hausmeister) {
                Audit::prune($pdo, Audit::RETENTION_DAYS, $now);
            }

            // Challenge::prune() im selben Zug: eine ungenutzte Challenge
            // (Partner klickt "Tunnel oeffnen", bricht dann ab) hat sonst
            // keinen eigenen Aufraeumpfad - genau wie fm_login_try oben.
            if ($hausmeister) {
                Challenge::prune($pdo, $now);
            }

            // Der Alarmlauf, im selben try/catch wie alles oben - dieselbe
            // Begruendung: die Telemetrie ist an dieser Stelle schon
            // angenommen, ein Fehler im Alarmlauf darf den Poll nicht
            // scheitern lassen, sonst wiederholt der Agent seinen ganzen
            // Stapel und Metrics::ingest() (nicht idempotent) zaehlt doppelt.
            //
            // alarmlaufErlaubt() ist der Riegel gegen Gleichzeitigkeit - erst
            // wenn er zustimmt, wird die ganze Flotte bewertet. Er laeuft
            // unabhaengig von der Lizenz: die Standortpruefungen (Backup,
            // Platte, Zertifikat) fuellen den Systemstatus fuer alle. Nur die
            // Regeln und ihre Mails haengen an "alarme". EINE Mail je
            // Empfaenger und Lauf, nicht je Standort (AlarmVersand).
            $alarmRest = $pollStart + self::SYNC_FRIST - microtime(true);
            if ($alarmRest >= self::ALARM_MIN_REST && self::alarmlaufErlaubt($pdo, $now)) {
                $alarmStart = microtime(true);
                // Fleet::rows() einmal je Lauf - die Backup-Abfrage darin ist
                // die teuerste des Laufs.
                $fleetRows = Fleet::rows($pdo, $now);
                AlarmPruefung::laufen($pdo, $now, $fleetRows, $cfg);
                // Auswertung und Mailversand getrennt messen: bis 1.6.3 lag
                // der SMTP-Versand im Budget der Auswertung, und "Alarmlauf
                // ueber dem Budget" (auf testapp bis 2,99 s) zeigte in Wahrheit
                // die Mail, nicht die Datenbank (Serveroptimierung M11).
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

        // Elementkatalog-Import (Netzabruf, EINE Quelldatei je Poll, also
        // hoechstens rund 5 s): erst am Ende der Hintergrundarbeit und nur,
        // wenn der Poll bisher unter 10 s gebraucht hat. Die Reihenfolge der
        // Bedingungen ist Absicht: faellig() verbraucht die 7-Tage-Sperre und
        // steht deshalb ganz hinten - ein uebersprungener Lauf kostet nichts.
        // Ein Zyklus braucht drei Aufrufe (de, en, ini); zwischen ihnen stellt
        // pruefen() die Sperre selbst auf eine Minute zurueck, damit der
        // naechste Poll weitermacht.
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

        // Server-Updates (Spec 2026-09-28-server-updates, Abschnitt 8): Der
        // Poll ist die Uhr. imPoll() prueft selbst, ob noch Zeit ist (5 s ab
        // Pollbeginn), und arbeitet hoechstens 8 s - der Agent wartet 30 s.
        // Fail-open wie oben: Die Telemetrie ist laengst angenommen.
        try {
            UpdatePlaner::imPoll($pdo, $cfg, $now, $pollStart);
        } catch (Throwable $e) {
            error_log('fm sync: Update-Planer fehlgeschlagen: ' . $e->getMessage());
        }

        // Installationsstatistik (Spec 2026-10-30-installationsstatistik):
        // einmal am Tag, nur mit Zeit im Poll und nicht waehrend eines
        // Updates. Fail-open wie oben, das Senden wartet hoechstens 5 s.
        try {
            if (microtime(true) - $pollStart < UpdatePlaner::POLL_START_BIS && !Wartung::aktiv($now)) {
                Statistik::imPoll($pdo, $cfg, $now);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Statistik fehlgeschlagen: ' . $e->getMessage());
        }

        // Loxone-Firmware (Spec 2026-10-30-loxone-firmware-hinweis): die
        // Update-Liste von Loxone einmal am Tag, gleiche Bedingungen.
        try {
            if (microtime(true) - $pollStart < UpdatePlaner::POLL_START_BIS && !Wartung::aktiv($now)) {
                LoxoneFirmware::imPoll($pdo, $cfg, $now);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Loxone-Firmware fehlgeschlagen: ' . $e->getMessage());
        }

        // Analyse unbekannter Bausteintypen (Spec 2026-09-21-elementdatei,
        // Abschnitt 5). Drei Dinge in EINEM fail-open-Zweig, weil sie
        // dieselbe Voraussetzung haben (Lizenz 'charts') und keines davon
        // den Poll scheitern lassen darf: Die Telemetrie ist laengst
        // angenommen, ein Fehler hier duerfte 'records' nicht verhindern -
        // sonst schickte der Agent denselben Stapel erneut, und
        // Metrics::ingest (nicht idempotent) zaehlte doppelt.
        //
        // Ein DEAKTIVIERTER Standort kommt hier gar nicht an: handle()
        // weist ihn schon vor der Signaturpruefung mit 401 ab.
        //
        // Der Scan steht unter derselben Zeitbedingung wie die
        // Elementkatalog-Aktualisierung darueber: Das Lesen einer grossen
        // Projektdatei kostet Sekunden, und er laeuft ohnehin nur, wenn
        // sich Projektdatei oder Elementkatalog geaendert haben.
        $elementPruefung = null;
        try {
            if (Chart::erlaubt($stufe)) {
                if (isset($in['samples']) && is_array($in['samples'])) {
                    ElementAnalyse::ausSamples($pdo, $cfg, $siteId, $in['samples'], $now);
                }
                if (microtime(true) - $pollStart < self::ELEMENTE_START_BIS) {
                    ElementAnalyse::anstossen($pdo, $cfg, $siteId, $now);
                }
                // Mehrere Gateways: nur die Miniserver dieses Gateways - ein
                // anderes verbraucht sonst ihre Zustellversuche.
                $nurMs = count($store->geraete($siteId)) > 1
                    ? array_keys($geraet['_rueck']) : null;
                $elementPruefung = ElementAnalyse::fuerAgent($pdo, $cfg, $siteId, $now, ElementAnalyse::AGENT_MAX, $nurMs);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Elementanalyse uebersprungen: ' . $e->getMessage());
            $elementPruefung = null;
        }

        // Auswertung einer neu angekommenen Projektdatei (Katalog, Elemente,
        // Dokumentations-Vorschau), danach versiegeln oder loeschen (Spec
        // 2026-10-20-projektdatei-verschluesselung-design.md, 6.4). Ein
        // schwerer Schritt je Poll, unter derselben Zeitbedingung wie der
        // Scan darueber; fail-open wie dort.
        try {
            if (microtime(true) - $pollStart < self::ELEMENTE_START_BIS) {
                ProjektAblage::imPoll($pdo, $cfg, $siteId, $now);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Projektauswertung uebersprungen: ' . $e->getMessage());
        }

        // Abgebrochene Uploads und Auswertungen, deren Gateway nicht mehr
        // pollt (siehe META_ABLAGE_LAST_RUN). Je sweep() hoechstens 50 Zeilen.
        try {
            if (isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== ''
                && Meta::riegel($pdo, self::META_ABLAGE_LAST_RUN, $now, self::ABLAGE_INTERVAL_S)) {
                require_once __DIR__ . '/../ProjektCustom.php';
                $bsAblage = new BackupStore($cfg['storage_dir']);
                Projekt::sweep($pdo, $bsAblage, $now);   // samt ProjektAblage::aufraeumen (K hoechstens einen Tag)
                ProjektCustom::sweep($pdo, $bsAblage, $now);
                Backup::sweep($pdo, $bsAblage, $now);
                $bsAblage->waisenRaeumen($pdo, $now, microtime(true) + 1.0);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Ablage aufraeumen uebersprungen: ' . $e->getMessage());
        }

        // Browser-Cache der Assets: einmal am Tag, nur mit genug Rest der
        // Frist (der Abruf ueber base_url wartet hoechstens 3 s).
        try {
            if ($pollStart + self::SYNC_FRIST - microtime(true) >= 5.0
                && Meta::riegel($pdo, self::META_ASSET_CACHE, $now, AssetCache::PRUEF_ABSTAND)) {
                AssetCache::pruefen($cfg);
            }
        } catch (Throwable $e) {
            error_log('fm sync: Asset-Cache-Pruefung uebersprungen: ' . $e->getMessage());
        }

        // Der Sollzustand bekommt die Pruef-URL fuer den taeglichen Selbsttest
        // der Backup-Ablage HINEINGEMISCHT, statt ihn zu ueberschreiben - sonst
        // verliert der Agent bei jedem Poll seinen Backup-Zeitplan und die
        // Telemetrie-Auswahl. Die Basis-URL steht in config.php als base_url;
        // fehlt sie (oder storage_dir), bleibt url leer und der Agent prueft
        // nichts.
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
        // Updates der Geraete (Spec 2026-10-06, 2.2): Erlaubnis und Fenster in UTC.
        // Die Versionsliste der Gateway-Firmware holt UpdatePlaner::imPoll() im
        // selben Rhythmus wie die Server-Liste; der Server laedt kein Image.
        $desired['update'] = GeraeteUpdate::desiredBlock($pdo, $cfg);

        // 'records' ist die Zahl der VOLLSTAENDIG verarbeiteten Datensaetze -
        // nicht der Einzelwerte. Nur so weit darf der Agent seinen Spool
        // kuerzen (FM::Sync::may_truncate). 'accepted' bleibt daneben
        // bestehen, es zaehlt Einzelwerte und ist reine Auskunft; es taugt
        // NICHT als Kuerzungsmarke, weil der Server unbrauchbare Werte
        // ueberspringt und dann weniger meldet, als der Agent gesendet hat.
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
        // Fehlendes Feld heisst "unveraendert" (keine Lizenz, oder der Zweig
        // ist ausgefallen), die leere Liste heisst "nichts zu tun" - wie bei
        // charts_auswahl.
        if ($elementPruefung !== null) {
            $antwort['element_pruefung'] = $elementPruefung;
        }
        // Dieser Server nimmt versiegelte Backups an (Spec 2026-10-21-
        // backup-tresor, 4.3); ein Gateway ohne das Kennzeichen sichert
        // weiter mit dem Miniserver-Passwort.
        if (!empty($in['backup_siegel'])) {
            $antwort['backup_siegel'] = 1;
        }
        if ($vaultInfo !== null && !$tresorVoll) {
            $antwort['vault'] = $vaultInfo;
            $antwort['vault_eintraege'] = 0;
        } elseif ($vaultInfo !== null) {
            $antwort['vault'] = $vaultInfo;
            // Anzeigenamen der Miniserver (die in der WebUI stehen, auch benutzerdefinierte):
            // der Agent traegt sie beim Uebertragen in die automatischen Tresoreintraege ein.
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
        // Standortweite msno -> lokale Nummern dieses Geraets, Fremdes
        // herausgefiltert (Spec 2026-10-06-mehrere-geraete, 5.4).
        $antwort = Uebersetzung::ausgang($pdo, $geraet, $antwort);
        return array('status' => 200, 'data' => $antwort);
    }

    /**
     * Erlaubt hoechstens einen Alarmlauf je ALARM_MIN_INTERVAL_S, ueber
     * alle Standorte hinweg - nicht je Standort. Pruefen und Schreiben in
     * EINER Anweisung, wie Challenge::einloesen(): die WHERE-Bedingung UND
     * rowCount() ZUSAMMEN sind die Pruefung. Ein SELECT gefolgt von einem
     * UPDATE haette ein Zeitfenster, in das ein zweiter, gleichzeitiger
     * Poll denselben (noch alten) Stand liest und ebenfalls durchkommt -
     * zwei Polls in derselben Sekunde duerfen aber nicht beide einen Zyklus
     * zaehlen. Das UPDATE selbst entscheidet ueber die Zeilensperre in
     * MySQL/MariaDB: der zweite, wartende Aufrufer sieht nach dem Commit des
     * ersten den bereits aktualisierten Wert und dessen WHERE-Bedingung
     * schlaegt fehl.
     */
    private static function alarmlaufErlaubt(PDO $pdo, int $now): bool
    {
        return Meta::riegel($pdo, self::META_ALARM_LAST_RUN, $now, self::ALARM_MIN_INTERVAL_S);
    }

    /**
     * Web-relativer Pfad von storage_dir, von der Installationswurzel aus
     * gesehen (dort liegt config.php, unter derselben Wurzel wie index.php/
     * api/lib/ - "flaches Layout", siehe CLAUDE.md). Diese Datei liegt unter
     * lib/Api/, die Wurzel ist deshalb zwei Ebenen hoeher.
     *
     * NICHT basename($backupDir): setup.php legt die Ablage unter
     * fmdata/storage an (zwei Ebenen tief, ausserhalb des sichtbaren
     * Webroots als Positivliste). Ein basename() lieferte dort nur
     * "storage" - die Selbsttest-URL zeigte am echten Ort vorbei, der Agent
     * saehe von aussen 404 statt 403, und /api/backup/init.php wiese wegen
     * "Schutz nicht bestaetigt" dauerhaft mit HTTP 409 ab. Gefunden
     * 2026-09-06 auf testapp.smartfleetmanager.de: zwei fertig erzeugte,
     * lokale Backups blieben deshalb unendlich in der Warteschlange haengen,
     * ohne dass jemals ein Fehler beim Erzeugen selbst auftrat.
     *
     * @return string|null null, wenn $backupDir nicht unterhalb der
     *   Installationswurzel liegt (oder einer der beiden Pfade nicht
     *   aufloesbar ist) - dann laesst sich keine gueltige oeffentliche URL
     *   bilden, und der Aufrufer muss ohne Selbsttest-URL auskommen.
     */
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
