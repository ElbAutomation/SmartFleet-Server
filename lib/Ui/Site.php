<?php
// Standort-Detail: alle Daten fuer die sieben Reiter eines einzelnen
// Standorts (Live, Verlauf, Inventar, Backups, Meldungen, Auftraege,
// Einstellungen), plus der Job-Katalog, der die Aktionen erlaubt.
//
// Anders als Fleet::rows() (ueber ALLE Standorte, deshalb GENAU VIER
// Abfragen) geht es hier um genau EINEN Standort. Jede Abfrage ist ueber
// site_id indiziert und liefert hoechstens ein paar hundert Zeilen - die
// Zahl der Abfragen bleibt trotzdem fest, nicht von der Menge der Daten
// abhaengig: dreizehn insgesamt (site, inventar, live, drei je Verlaufsstufe -
// siehe verlauf() -, backups, meldungen, auftraege, desired, config,
// tunnel_offen und schwere_je_msno fuer die Kacheln der Uebersicht). Mehr als
// bei Fleet::rows(), aber fuer EINEN indizierten Standort statt fuer alle
// vertretbar (im Review von Task 8 bestaetigt).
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
    /**
     * Offene Fernwartungssitzung eines Gateways am Standort (Spec
     * 2026-10-11-esp32-p4b-fernwartung). Fail-open: ohne Tabelle (Migration
     * noch nicht gelaufen) gibt es keine Sitzung.
     */
    public static function rpcOffen(PDO $pdo, string $siteId, int $now): bool
    {
        require_once __DIR__ . '/../Rpc.php';
        try {
            return \FM\Rpc::offenAmStandort($pdo, $siteId, $now);
        } catch (\PDOException $e) {
            return false;
        }
    }

    /**
     * Job-Katalog aus Spec 5.6 - die einzige Stelle, an der Auftragstypen
     * benannt werden. action.php prueft jeden Typ aus dem Request GEGEN
     * diese Liste; der Typ selbst kommt nie aus dem Request in eine
     * Datenbankanweisung.
     *
     * Schluessel => Beschriftung fuer die Aktionen-Ansicht.
     */
    const JOB_KATALOG = array(
        'ping'             => 'Lebenszeichen anfordern',
        'inventory_now'    => 'Inventar jetzt erheben',
        'backup_now'       => 'Backup jetzt erstellen',
        'telemetry_reload' => 'Telemetrie-Auswahl neu laden',
        'logs_collect'     => 'Diagnosepaket zusammenstellen',
        'tunnel_open'      => 'Fernwartung öffnen',
        'tunnel_close'     => 'Fernwartung beenden',
    );

    /**
     * Ruling V14: JOB_KATALOG (Spec 5.6) ist nicht dasselbe wie das, was der
     * Agent heute ausfuehren kann - abgeglichen mit %HANDLER in
     * agent/bin/fm_sync.pl. Ein Auftrag ohne Handler wuerde dreimal
     * zugestellt und dann als gescheitert enden, ohne dass jemand versteht
     * warum.
     *
     * Deshalb zweistufig: AUSFUEHRBAR reiht wirklich einen Auftrag ein,
     * GEPLANT (der Rest aus JOB_KATALOG) meldet "noch nicht verfuegbar".
     * Waechst der Handler-Katalog im Agent, wandert der betroffene Typ hier
     * von GEPLANT nach AUSFUEHRBAR - nicht umgekehrt.
     *
     * Ruling T1 (Subsystem 5, Task-4-Brief): tunnel_open bekam seinen
     * Handler bereits in Task 5 (agent/bin/fm_sync.pl %HANDLER) - die
     * Ausfuehrung dieses Plans wurde deshalb auf 1,2,3,5,4,6,7 umgestellt,
     * damit die Freischaltung hier NICHT vor dem Handler landet.
     *
     * tunnel_close ist die bewusste Ausnahme: laut Spec 5.6 ist nur
     * tunnel_open "privilegiert: Challenge-Response + lokaler Riegel" -
     * tunnel_close braucht kein Passwort und keinen eigenen Job-Handler,
     * weil FM::Tunnel::durchsetzen() (Task 6) den Tunnel bei jedem Poll
     * ohnehin selbststaendig schliesst, sobald das Zeitlimit ablaeuft oder
     * die PID verschwindet. Der manuelle Auftrag hier ist der schnelle Weg
     * fuer den Partner ("jetzt sofort", nicht "beim naechsten Poll") - bis
     * der Agent dafuer einen eigenen Handler bekommt, endet ein
     * eingereihter tunnel_close-Auftrag als "unbekannter Auftragstyp"
     * (FM::Jobs::run_jobs quittiert das SOFORT als failed, nicht erst nach
     * drei Zustellversuchen wie bei einem Typ ganz ohne Katalogeintrag).
     */
    const AUSFUEHRBAR = array(
        'ping'         => 1,
        'backup_now'   => 1,
        'tunnel_open'  => 1,
        'tunnel_close' => 1,
        // Updates der Geraete (Spec 2026-10-06): Gateway holt und prueft die
        // Firmware selbst, das Plugin startet plugininstall.pl - der Server
        // stoesst nur an.
        'firmware_update' => 1,
        'plugin_update'   => 1,
    );

    /**
     * Erlaubte Dauern fuer das Stummschalten (Spec 7.2: "mit Ablaufdatum").
     *
     * Ein Katalog, keine freie Zahl: Die Dauer kommt aus dem Request, und
     * dieselbe Regel wie bei den Auftragstypen gilt auch hier - hinter
     * stummDauer() traegt keine Variable mehr einen Wert vom Client. Eine
     * freie Zahl waere ein Weg, den Deckel aus AlarmPruefung::STUMM_MAX_S zu
     * umgehen.
     *
     * 'aus' hebt die Stummschaltung auf. Es steht IM Katalog, nicht daneben:
     * Aufheben ist derselbe Vorgang mit derselben Rollenpruefung und
     * demselben Audit-Eintrag, nur mit anderer Dauer.
     */
    const STUMM_DAUERN = array(
        'aus' => 0,
        '1h'  => 3600,
        '4h'  => 4 * 3600,
        '24h' => 86400,
        '7d'  => 7 * 86400,
        '30d' => 30 * 86400,
    );

    /**
     * Sekunden zu einem Dauerschluessel, oder null bei unbekanntem.
     *
     * Liefert den Wert AUS DEM KATALOG, nie den uebergebenen Rohwert -
     * dasselbe Muster wie action_katalog_typ() fuer die Auftragstypen.
     */
    public static function stummDauer(string $schluessel): ?int
    {
        foreach (self::STUMM_DAUERN as $k => $sekunden) {
            if ((string)$k === $schluessel) {
                return (int)$sekunden;
            }
        }
        return null;
    }

    /** JOB_KATALOG minus AUSFUEHRBAR - siehe AUSFUEHRBAR-Kommentar. */
    const GEPLANT = array(
        'inventory_now'    => 1,
        'telemetry_reload' => 1,
        'logs_collect'     => 1,
    );

    /**
     * Auftragstypen, die vor dem Einreihen eine Challenge brauchen (Spec
     * 4.3) - NICHT dieselbe Menge wie AUSFUEHRBAR: ping und backup_now
     * brauchen keine. action.php verbrennt fuer jeden dieser Typen eine
     * Challenge::einloesen(), bevor addJob() laeuft; site.php markiert
     * genau diese Formulare mit einem data-Attribut, damit fm-tunnel-ui.js
     * weiss, welche Aktionen erst eine Challenge holen muessen, bevor sie
     * abgeschickt werden. Eine einzige Stelle fuer diese Zuordnung, statt
     * sie in drei Dateien einzeln aufzuzaehlen.
     */
    const CHALLENGE_TYPEN = array(
        'tunnel_open'  => 1,
        'tunnel_close' => 1,
    );

    const MELDUNGEN_LIMIT  = 100;
    const BACKUPS_LIMIT    = 100;
    // Hoeher als die anderen: der Reiter ist ein Protokoll ueber die ganze
    // Aufbewahrungsfrist (Store::pruneJobs()), gefiltert wird im Browser.
    const AUFTRAEGE_LIMIT  = 500;

    /**
     * Baut alle Daten fuer das Standort-Detail. Liefert ein leeres 'site'
     * (Array), wenn die Kennung unbekannt ist - der Aufrufer (site.php)
     * entscheidet dann ueber 404, hier wird nichts geworfen.
     */
    public static function daten(PDO $pdo, string $siteId, int $now): array
    {
        $store = new Store($pdo);
        $site  = $store->siteById($siteId);
        if (empty($site)) {
            return array('site' => array());
        }

        $lastSeen = ($site['last_seen'] !== null) ? (int)$site['last_seen'] : null;

        // Einmal lesen, zweimal benutzt (Einstellungen und Stummschaltung) -
        // Store::config() ist eine Abfrage, und die Seite laedt ohnehin genug.
        $cfg = $store->config($siteId);

        return array(
            'site' => array(
                'id'            => (string)$site['id'],
                'name'          => (string)$site['name'],
                'state'         => (string)$site['state'],
                'last_seen'     => $lastSeen,
                'alter_s'       => ($lastSeen !== null) ? ($now - $lastSeen) : null,
                'created_at'    => (int)$site['created_at'],
                // Vom Betreiber im LoxBerry selbst vergeben (general.json) -
                // NULL, solange kein Sync-Zyklus damit je gelaufen ist.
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
            // Bis wann dieser Standort keine Alarmmails schickt (Spec 7.2).
            // 0 heisst: nicht stummgeschaltet. Der Schluessel kommt aus
            // AlarmPruefung::STUMM_KEY, damit er nicht an zwei Stellen steht.
            'stumm_bis'     => isset($cfg[\FM\AlarmPruefung::STUMM_KEY]) ? (int)$cfg[\FM\AlarmPruefung::STUMM_KEY] : 0,
            // Fuer die Systemstatus-Kachel der Uebersicht - siehe
            // Events::tunnelOffen() fuer den Grund der eigenen Abfrage.
            // Seit P4b auch eine offene Sitzung eines Gateways.
            'tunnel_offen'  => Events::tunnelOffen($pdo, $siteId) || self::rpcOffen($pdo, $siteId, time()),
            // Fuer die Geraete-Kacheln der Uebersicht (LoxBerry + Miniserver):
            // eine offene error/warn-Meldung soll den sonst rein
            // verbindungsbasierten Zustand des betroffenen Geraets
            // verschlechtern koennen (Nutzerwunsch) - siehe
            // Events::schwereJeMsno() fuer den Grund der eigenen Abfrage.
            'schwere_je_msno' => Events::schwereJeMsno($pdo, $siteId),
            // Fuer den Tooltip auf demselben Zustands-Abzeichen (Nutzerwunsch,
            // wie index.php beim Hover auf "Fehler"/"Warnung") - siehe
            // Events::anzahlJeMsno() fuer den Grund der eigenen Abfrage.
            'anzahl_je_msno'  => Events::anzahlJeMsno($pdo, $siteId),
        );
    }

    /** Juengste Backups eines Standorts, neueste zuerst. */
    private static function backups(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare(
            'SELECT id, msno, ts, scope, sha256, size, files, name, created_at, schluessel_tresor, sha256_klar '
            . 'FROM fm_backup WHERE site_id = ? ORDER BY ts DESC LIMIT ' . self::BACKUPS_LIMIT
        );
        $st->execute(array($siteId));
        return $st->fetchAll();
    }

    /**
     * Juengste Backups EINES Miniservers, neueste zuerst - fuer den Reiter
     * "Backup" auf miniserver.php (Nutzerwunsch: "die gleiche Ansicht auch
     * fuer den Miniserver, nur nach dem Miniserver gefiltert", dasselbe
     * Muster wie Events::recentForMsno() fuer den Systemstatus-Reiter dort).
     * Oeffentlich, anders als backups() (nur von daten() selbst gebraucht).
     */
    public static function backupsForMsno(PDO $pdo, string $siteId, int $msno): array
    {
        $st = $pdo->prepare(
            'SELECT id, msno, ts, scope, sha256, size, files, name, created_at, schluessel_tresor, sha256_klar '
            . 'FROM fm_backup WHERE site_id = ? AND msno = ? ORDER BY ts DESC LIMIT ' . self::BACKUPS_LIMIT
        );
        $st->execute(array($siteId, $msno));
        return $st->fetchAll();
    }

    /**
     * Der aktuelle Programmstand EINES Miniservers, oder null - anders als
     * backupsForMsno() keine Liste: fm_ms_projekt haelt je Standort+
     * Miniserver hoechstens eine Zeile (siehe Projekt.php-
     * Klassenkommentar).
     */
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

    /** Eigene Projektdateien eines Miniservers, neueste zuerst - siehe FM\Ui\Projekt::rendern(). */
    public static function projektCustomForMsno(PDO $pdo, string $siteId, int $msno): array
    {
        $st = $pdo->prepare(
            'SELECT id, anzeigename, bemerkung, size, sha256, config_version, creator, cust, herkunft, '
            . 'hochgeladen_email, hochgeladen_at, aktualisiert_at, '
            . 'ausgecheckt_von, ausgecheckt_email, ausgecheckt_at, schluessel_tresor '
            // Sortiert nach aktualisiert_at, nicht hochgeladen_at (Nutzerwunsch
            // 2026-09-13: "Tabelle soll per Default sortiert sein nach
            // Zeitpunkt") - aktualisiert_at ist genau die Spalte "Zeitpunkt",
            // die FM\Ui\Projekt::customTabelleRendern() anzeigt (Datei-Header,
            // nicht Upload-Zeitpunkt, siehe ProjektCustom::complete()).
            . 'FROM fm_ms_projekt_custom WHERE site_id = ? AND msno = ? ORDER BY aktualisiert_at DESC'
        );
        $st->execute(array($siteId, $msno));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Juengste Auftraege eines Standorts, neueste zuerst, mit dem Namen
     * dessen, der sie ausgeloest hat (von_name; NULL bei alten Auftraegen
     * und geloeschten Nutzern). payload geht mit, aber nur fuer die
     * Geraetenummer (Auftraege::zielText()).
     */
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
