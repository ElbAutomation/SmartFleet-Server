<?php
// Alle Datenbankzugriffe an einer Stelle.
//
// Die Handler enthalten kein SQL. Das haelt sie testbar und sorgt dafuer,
// dass jede Abfrage genau einmal formuliert - und einmal geprueft - ist.
declare(strict_types=1);

namespace FM;

use PDO;
use Exception;

class StoreException extends Exception
{
}

final class Store
{
    /** Hoechstens so viele Auftraege je Loeschanweisung (pruneJobs()). */
    const JOB_PRUNE_BATCH = 1000;

    /** Laenge der LoxBerry-ID in der ganzen Systematik (Nutzerwunsch 2026-10-07). */
    const LOXBERRY_ID_LAENGE = 12;

    private $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function newSiteId(): string
    {
        return 'site:' . bin2hex(random_bytes(8));
    }

    /**
     * Loest ein Enrollment-Token ein.
     *
     * Das Markieren als benutzt geschieht in DERSELBEN Anweisung wie die
     * Auswahl. Zwei gleichzeitige Versuche koennen so nicht beide durchkommen:
     * genau einer aendert eine Zeile, der andere aendert null.
     *
     * @throws StoreException
     */
    public function takeToken(string $token, int $now): array
    {
        $hash = hash('sha256', $token);
        // deploy_code wird mitgeraeumt: sobald der Standort gekoppelt ist,
        // hat der volle Bereitstellungscode - der einzige Klartextwert, den
        // die Einstellungen 24 Stunden lang anzeigen - keinen Zweck mehr.
        $st = $this->pdo->prepare(
            'UPDATE fm_enroll_token SET used_at = ?, deploy_code = NULL '
            . 'WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?'
        );
        $st->execute(array($now, $hash, $now));
        if ($st->rowCount() !== 1) {
            throw new StoreException('Token ist unbekannt, verbraucht oder abgelaufen');
        }
        $sel = $this->pdo->prepare('SELECT * FROM fm_enroll_token WHERE token_hash = ?');
        $sel->execute(array($hash));
        $row = $sel->fetch();
        if (!$row) {
            throw new StoreException('Token nach dem Einloesen nicht auffindbar');
        }
        return $row;
    }

    public function bindTokenToSite(string $token, string $siteId): void
    {
        $st = $this->pdo->prepare('UPDATE fm_enroll_token SET site_id = ? WHERE token_hash = ?');
        $st->execute(array($siteId, hash('sha256', $token)));
    }

    /**
     * Liest NUR den Standortnamen eines Tokens, OHNE es einzuloesen - fuer
     * Api\Enroll::handle(), das vor der Lizenzpruefung wissen muss, ob dieser
     * Versuch ueberhaupt einen NEUEN Standort braucht (siehe dortiger
     * Kommentar). Ein unbekanntes Token liefert null; ob es ausserdem
     * verbraucht oder abgelaufen ist, entscheidet weiterhin ausschliesslich
     * takeToken() - diese Methode ist nur eine Vorschau, keine Pruefung.
     */
    /** Tokenzeile ohne sie einzuloesen (site_name, modus, ziel_site, ziel_geraet ...). */
    public function peekToken(string $token): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_enroll_token WHERE token_hash = ?');
        $st->execute(array(hash('sha256', $token)));
        $row = $st->fetch();
        return $row ? $row : null;
    }

    public function peekTokenSiteName(string $token): ?string
    {
        $st = $this->pdo->prepare('SELECT site_name FROM fm_enroll_token WHERE token_hash = ?');
        $st->execute(array(hash('sha256', $token)));
        $row = $st->fetch();
        return $row ? (string)$row['site_name'] : null;
    }

    /*
     * Die Setter fuer Geraeteangaben nehmen seit 2026-10-06 eine
     * Geraetekennung (fm_device.id). Fuer das erste Geraet eines Standorts ist
     * das dieselbe Kennung wie die des Standorts.
     */

    /** Chip des Gateways (Spec 2026-10-06-geraete-updates, 2.5). */
    public function setAgentChip(string $deviceId, string $chip): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET chip = ? WHERE id = ?');
        $st->execute(array($chip, $deviceId));
    }

    /** Version des Agenten selbst (Plugin); beim LoxBerry ist version die des LoxBerry. */
    public function setAgentVersion(string $deviceId, string $version): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET agent_version = ? WHERE id = ?');
        $st->execute(array($version, $deviceId));
    }

    /** Vom Plugin gemeldet: verfuegbare Version laut release.cfg und Auto-Update-Stufe. */
    public function setUpdateMeldung(string $deviceId, ?string $verfuegbar, ?int $stufe): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET update_verfuegbar = ?, update_stufe = ? WHERE id = ?');
        $st->execute(array($verfuegbar, $stufe, $deviceId));
    }

    /** Agenttyp: 'loxberry' (Plugin) oder 'esp32' (Spec 2026-10-05-esp32-p1a-grundgeraet, Abschnitt 8). */
    public function setAgentTyp(string $deviceId, string $typ): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET typ = ? WHERE id = ?');
        $st->execute(array($typ === 'esp32' ? 'esp32' : 'loxberry', $deviceId));
    }

    /**
     * Legt den Standort und sein erstes Geraet an. pub/chain gehoeren dem
     * Geraet; fm_site traegt sie seit 064 nicht mehr.
     */
    public function createSite(string $id, string $name, string $pub32, string $chain, int $now): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO fm_site (id,name,state,last_seen,created_at) '
            . 'VALUES (?,?,\'active\',NULL,?)'
        );
        $st->bindValue(1, $id);
        $st->bindValue(2, $name);
        $st->bindValue(3, $now, PDO::PARAM_INT);
        $st->execute();
        // Das erste Geraet traegt dieselbe Kennung wie der Standort (Spec
        // 2026-10-06-mehrere-geraete, 3.1) - so bleibt fuer jedes Geraet, das
        // sich bisher unter der Standortkennung meldete, alles beim Alten.
        // Eine verwaiste Geraetezeile derselben Kennung (Standort roh
        // geloescht, etwa in Testlaeufen) wird vorher entfernt; im Betrieb ist
        // die Kennung neu und das DELETE trifft nichts.
        $this->pdo->prepare('DELETE l FROM fm_lokal l JOIN fm_device d ON d.id = l.device_id WHERE d.id = ? OR d.site_id = ?')
            ->execute(array($id, $id));
        $this->pdo->prepare('DELETE FROM fm_device WHERE id = ? OR site_id = ?')->execute(array($id, $id));
        $this->pdo->prepare('DELETE FROM fm_nummer WHERE site_id = ?')->execute(array($id));
        $this->createDevice($id, $id, $pub32, $chain, 'loxberry', $now);
        require_once __DIR__ . '/Nummern.php';
        Nummern::geraetAnlegen($this->pdo, $id, $id);
    }

    public function deviceById(string $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_device WHERE id = ?');
        $st->execute(array($id));
        $row = $st->fetch();
        return $row ? self::geraetName($row) : array();
    }

    /**
     * Name eines Geraets: der Anzeigename aus den Einstellungen des Standorts
     * (display_name, Migration 068) hat Vorrang vor dem gemeldeten; der
     * gemeldete steht unveraendert in name_sync (wie bei den Miniservern).
     */
    private static function geraetName(array $row): array
    {
        $row['name_sync'] = isset($row['name']) ? $row['name'] : null;
        if (isset($row['display_name']) && trim((string)$row['display_name']) !== '') {
            $row['name'] = (string)$row['display_name'];
        }
        return $row;
    }

    /** Anzeigename eines Geraets setzen; leer = zurueck zum gemeldeten Namen. */
    public function setGeraetAnzeigename(string $deviceId, string $name): void
    {
        $name = trim($name);
        $this->pdo->prepare('UPDATE fm_device SET display_name = ? WHERE id = ?')
            ->execute(array($name === '' ? null : self::strField($name, 190), $deviceId));
    }

    public function createDevice(string $id, string $siteId, string $pub32, string $chain, string $typ, int $now): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO fm_device (id,site_id,pub,chain,state,seq,typ,created_at) '
            . 'VALUES (?,?,?,?,\'active\',0,?,?)'
        );
        $st->bindValue(1, $id);
        $st->bindValue(2, $siteId);
        $st->bindValue(3, $pub32, PDO::PARAM_LOB);
        $st->bindValue(4, $chain);
        $st->bindValue(5, $typ === 'esp32' ? 'esp32' : 'loxberry');
        $st->bindValue(6, $now, PDO::PARAM_INT);
        $st->execute();
    }

    /** Ersatz je Geraet: neuer Schluessel, Kennung und Historie bleiben (wie rebindSite()). */
    public function rebindDevice(string $id, string $pub32, string $chain): void
    {
        $st = $this->pdo->prepare(
            'UPDATE fm_device SET pub = ?, chain = ?, state = \'active\', seq = 0, last_seen = NULL, liste_at = NULL WHERE id = ?'
        );
        $st->bindValue(1, $pub32, PDO::PARAM_LOB);
        $st->bindValue(2, $chain);
        $st->bindValue(3, $id);
        $st->execute();
    }

    /** Ein Sync des Geraets: last_seen/seq am Geraet, last_seen am Standort (= Maximum ueber die Geraete). */
    public function touchDevice(string $id, int $now, int $seq): void
    {
        // Geraet und Standort in EINEM Statement (Serveroptimierung M9); LEFT
        // JOIN, damit das Geraet auch ohne Standortzeile seinen Stand bekommt.
        $this->pdo->prepare('UPDATE fm_device d LEFT JOIN fm_site s ON s.id = d.site_id '
            . 'SET d.last_seen = ?, d.seq = ?, s.last_seen = ? WHERE d.id = ?')
            ->execute(array($now, $seq, $now, $id));
    }

    /**
     * Entfernt ein Geraet (Spec 2026-10-06-mehrere-geraete, 4.3). Seine
     * Miniserver bleiben mit Historie und Backups am Standort, ohne Geraet,
     * bis ein anderes sie meldet. Weg sind die eigenen Werte und Meldungen
     * des Geraets, seine Auftraege, Nonces und Alarmregeln auf seine Nummer.
     *
     * @return string '' bei Erfolg, sonst 'unbekannt' oder 'letztes_geraet'
     *   (das letzte Geraet eines Standorts bleibt - dafuer gibt es "Standort
     *   loeschen").
     */
    public function deleteDevice(string $deviceId): string
    {
        $d = $this->deviceById($deviceId);
        if (count($d) === 0) {
            return 'unbekannt';
        }
        $siteId = (string)$d['site_id'];
        if (count($this->geraete($siteId)) <= 1) {
            return 'letztes_geraet';
        }
        require_once __DIR__ . '/Nummern.php';
        $g = null;
        try {
            $g = Nummern::geraetMsno($this->pdo, $deviceId);
        } catch (\RuntimeException $e) {
            $g = null;
        }
        if ($g !== null) {
            // Alles unter seiner Nummer wie bei einem geloeschten Miniserver
            // (Werte, Meldungen, Eigenbackups, Dashboards, Schema, Freigaben):
            // beim ersten Geraet kann die Nummer wieder vergeben werden
            // (Nummern::neuerMiniserver), und ein neuer Miniserver darf
            // nichts davon erben - schon gar keinen oeffentlichen Link.
            $this->deleteMiniserver($siteId, $g);
            require_once __DIR__ . '/BackupStore.php';
            BackupStore::miniserverAblageEntfernen($siteId, $g);
            foreach (array('fm_alarm_zustand', 'fm_alarm_empfaenger') as $abh) {
                $this->pdo->prepare('DELETE a FROM ' . $abh . ' a JOIN fm_alarm_regel r ON r.id = a.regel_id WHERE r.site_id = ? AND r.msno = ?')
                    ->execute(array($siteId, $g));
            }
            $this->pdo->prepare('DELETE FROM fm_alarm_regel WHERE site_id = ? AND msno = ?')->execute(array($siteId, $g));
            // Sein Fernwartungs-Passwort (Schluessel wie Uebersetzung::vaultSchluesselEin).
            $this->pdo->prepare('DELETE FROM fm_vault_entry WHERE site_id = ? AND entry_key = ?')
                ->execute(array($siteId, $g === 0 ? 'tunnel' : 'tunnel' . $g));
        }
        $this->pdo->prepare('DELETE FROM fm_job WHERE device_id = ?')->execute(array($deviceId));
        $this->pdo->prepare('DELETE FROM fm_nonce WHERE site_id = ?')->execute(array($deviceId));
        Nummern::geraetEntfernen($this->pdo, $deviceId);
        $this->pdo->prepare('DELETE FROM fm_device WHERE id = ?')->execute(array($deviceId));
        return '';
    }

    /** Geraete eines Standorts, das primaere (aelteste) zuerst. */
    /**
     * geraete() fuer mehrere Standorte in einer Abfrage, gleiche Reihenfolge
     * je Standort. @param string[] $siteIds @return array<string,array[]>
     */
    public function geraeteVieler(array $siteIds): array
    {
        $aus = array();
        foreach ($siteIds as $id) {
            $aus[(string)$id] = array();
        }
        if (count($aus) === 0) {
            return $aus;
        }
        $st = $this->pdo->prepare('SELECT * FROM fm_device WHERE site_id IN (' . implode(',', array_fill(0, count($aus), '?'))
            . ') ORDER BY created_at ASC, id ASC');
        $st->execute(array_keys($aus));
        foreach ($st->fetchAll() as $r) {
            $aus[(string)$r['site_id']][] = self::geraetName($r);
        }
        return $aus;
    }

    public function geraete(string $siteId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_device WHERE site_id = ? ORDER BY created_at ASC, id ASC');
        $st->execute(array($siteId));
        return array_map(array(self::class, 'geraetName'), $st->fetchAll());
    }

    public function primaerGeraet(string $siteId): ?array
    {
        $alle = $this->geraete($siteId);
        return count($alle) > 0 ? $alle[0] : null;
    }

    /**
     * Findet einen Standort anhand seines Namens - fuer die Erkennung, dass
     * ein neu einlaufendes Enrollment in Wahrheit ein Ersatzcode fuer einen
     * schon vorhandenen Standort ist (Api\Enroll::handle()). Standortnamen
     * sind nicht durch eine DB-Eindeutigkeitsbedingung erzwungen (der Partner
     * kann sich vertippen); bei mehreren Treffern zaehlt der aelteste - er
     * war zuerst da und ist am wahrscheinlichsten der gemeinte.
     */
    public function siteIdByName(string $name): ?string
    {
        $st = $this->pdo->prepare(
            'SELECT id FROM fm_site WHERE name = ? ORDER BY created_at ASC LIMIT 1'
        );
        $st->execute(array($name));
        $id = $st->fetchColumn();
        return $id !== false ? (string)$id : null;
    }

    /**
     * Bindet einen bestehenden Standort an ein neues Schluesselpaar - der
     * Ersatzcode-Fall (siehe siteIdByName()): derselbe Standortname wurde
     * erneut gekoppelt, vermutlich weil das urspruengliche Geraet ausgefallen
     * ist oder zurueckgesetzt wurde. id, name UND created_at bleiben
     * unveraendert - die gesamte Historie (fm_metric_*, fm_miniserver,
     * fm_backup) haengt am site_id und bleibt damit erhalten, genau der
     * Punkt der Uebung. last_seen wird auf NULL zurueckgesetzt: ein Rest aus
     * dem alten Geraet saehe sonst so aus, als haette sich das neue schon
     * gemeldet, bevor es das je getan hat.
     */
    public function rebindSite(string $id, string $pub32, string $chain): void
    {
        $this->pdo->prepare('UPDATE fm_site SET state = \'active\', last_seen = NULL WHERE id = ?')
            ->execute(array($id));
        // Seit es mehrere Geraete gibt, meint der Ersatzcode alter Art das
        // primaere Geraet. Fehlt es (Standort vor 063 roh angelegt), wird es
        // mit der Standortkennung nachgelegt.
        $primaer = $this->primaerGeraet($id);
        if ($primaer !== null) {
            $this->rebindDevice((string)$primaer['id'], $pub32, $chain);
        } else {
            $row = $this->siteById($id);
            $this->createDevice($id, $id, $pub32, $chain, 'loxberry', isset($row['created_at']) ? (int)$row['created_at'] : time());
            require_once __DIR__ . '/Nummern.php';
            Nummern::geraetAnlegen($this->pdo, $id, $id);
        }
    }

    /**
     * Die Standortzeile, ergaenzt um die Angaben des primaeren Geraets unter
     * ihren alten Namen (bis 064 Spalten von fm_site): loxberry_name,
     * loxberry_version, loxberry_id, agent_typ, agent_chip, agent_version,
     * update_verfuegbar, update_stufe. So lesen die Seiten, die einen
     * Standort mit genau einem Geraet zeigen, unveraendert weiter.
     * Mit $deviceId kommen die Angaben aus diesem Geraet (Geraeteseite eines
     * weiteren Gateways); gehoert es nicht zum Standort, aus dem primaeren.
     */
    /**
     * Nur der Zustand eines Standorts ('' wenn unbekannt) - fuer die
     * Absenderpruefung jeder Gateway-Anfrage (Geraet::authentisieren). siteById()
     * las dafuer den Standort UND alle seine Geraete mit SELECT *
     * (Serveroptimierung M6).
     */
    public function siteState(string $id): string
    {
        $st = $this->pdo->prepare('SELECT state FROM fm_site WHERE id = ?');
        $st->execute(array($id));
        $v = $st->fetchColumn();
        return $v === false ? '' : (string)$v;
    }

    public function siteById(string $id, ?string $deviceId = null): array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_site WHERE id = ?');
        $st->execute(array($id));
        $row = $st->fetch();
        if (!$row) {
            return array();
        }
        $g = null;
        if ($deviceId !== null) {
            $d = $this->deviceById($deviceId);
            $g = (count($d) > 0 && (string)$d['site_id'] === $id) ? $d : null;
        }
        if ($g === null) {
            $g = $this->primaerGeraet($id);
        }
        return self::siteMitGeraet($row, $g);
    }

    /**
     * Die alten Feldnamen (loxberry_name, agent_typ, ...) aus einer
     * Geraetezeile an eine Standortzeile haengen - der Kern von siteById(),
     * ohne Abfrage, fuer Aufrufer, die beide Zeilen schon haben
     * (Ui\Gateways::zeilen, Serveroptimierung M15).
     */
    public static function siteMitGeraet(array $row, ?array $g): array
    {
        $alt = array(
            'loxberry_name' => 'name', 'loxberry_version' => 'version', 'loxberry_id' => 'serial',
            'agent_typ' => 'typ', 'agent_chip' => 'chip', 'agent_version' => 'agent_version',
            'update_verfuegbar' => 'update_verfuegbar', 'update_stufe' => 'update_stufe',
        );
        foreach ($alt as $feld => $spalte) {
            $row[$feld] = $g !== null ? $g[$spalte] : null;
        }
        if ($row['agent_typ'] === null) {
            $row['agent_typ'] = 'loxberry';
        }
        return $row;
    }

    /**
     * Setzt den Aktivstatus eines Standorts (Nutzerwunsch 2026-09-06: "ein
     * Standort soll wie ein User aktivierbar und deaktivierbar sein" -
     * dieselbe Zwei-Werte-Idee wie fm_puser.state, siehe Auth.php). Ein
     * deaktivierter Standort wird an JEDEM Endpunkt abgewiesen, der ihn
     * prueft - Sync/BackupInit/BackupChunk/BackupComplete lesen state schon
     * seit Subsystem 1/3 (Spec-Vorgriff), Enroll::handle() (Rebind-Zweig),
     * action_ausfuehren() und challenge_entscheiden() ziehen mit dieser
     * Aenderung nach: "sämtliche Verbindungen abgelehnt, ein- wie
     * ausgehend" ist damit an jeder Stelle durchgesetzt, an der der Standort
     * selbst mit dem Server spricht oder der Server ihn anspricht.
     *
     * $state kommt nie ungeprueft aus einem Formular - der Aufrufer
     * (settings.php) bildet ihn aus einem Kontrollkaestchen, nicht aus
     * freiem Text; hier trotzdem defensiv auf genau zwei Werte gezwungen.
     */
    public function setSiteState(string $id, string $state): void
    {
        $state = ($state === 'inactive') ? 'inactive' : 'active';
        $st = $this->pdo->prepare('UPDATE fm_site SET state = ? WHERE id = ?');
        $st->execute(array($state, $id));
    }

    /**
     * Benennt einen Standort um (Nutzerwunsch: "bearbeiten" im Reiter
     * "Standort Management"). Ruehrt id/created_at nicht an - die gesamte
     * Historie haengt am id, nicht am Namen.
     */
    public function renameSite(string $id, string $name): void
    {
        $st = $this->pdo->prepare('UPDATE fm_site SET name = ? WHERE id = ?');
        $st->execute(array(self::strField($name, 190), $id));
    }

    /**
     * Loescht einen Standort ENDGUELTIG - das Gegenstueck zu Auth::loeschen()
     * fuer Nutzer, und die in CLAUDE.md genannte fehlende Oberflaeche fuer
     * genau diesen Vorgang ("Ein verbrauchter Standort-Platz laesst sich
     * nicht zurueckgeben ... nur ein direkter Datenbankzugriff kann einen
     * Standort loeschen"). Ab jetzt gibt es diese Oberflaeche -
     * Enroll::pruefeLizenz() zaehlt COUNT(*) FROM fm_site OHNE Ruecksicht auf
     * state, ein geloeschter Standort gibt seinen Platz deshalb wirklich
     * frei; ein nur DEAKTIVIERTER (setSiteState()) nicht - das ist Absicht,
     * kein Versehen: Deaktivieren und Wiederaktivieren darf keine Standorte
     * "erzeugen", die die Lizenz gar nicht hergibt.
     *
     * Was mitgeloescht wird: alles, was ohne den Standort keinen eigenen
     * Wert mehr hat - Nonces, Auftraege, Sollzustand/Konfiguration,
     * Telemetrie (live und Historie), Miniserver-Inventar, Meldungen, offene
     * Tunnel-Challenges, Alarmzustand, unvollstaendige und fertige
     * Backup-Uebertragungen.
     *
     * Nutzerwunsch 2026-09-06 (Nachbesserung): fm_backup gehoert seit hier
     * MIT dazu - "das Loeschen eines Standortes soll alle Daten loeschen,
     * auch auf dem Laufwerk". Vorher blieb es bewusst stehen (eine
     * Sicherung sollte einen geloeschten Standort ueberleben); das ist mit
     * dieser Entscheidung ausdruecklich aufgehoben. Die eigentlichen
     * ZIP-Dateien loescht diese Funktion NICHT selbst (Store kennt weder
     * `storage_dir` noch eine BackupStore-Instanz, siehe Klassenkommentar
     * der Datei) - das erledigt der Aufrufer VOR diesem Aufruf
     * (settings_standort_loeschen() in settings.php: sammelt die
     * `fm_backup.name`-Werte, ruft danach BackupStore::removeSiteTree() fuer
     * den gesamten Ablagebaum des Standorts).
     *
     * Was WEITERHIN bleibt: fm_audit (Spec 7.1: die Spur bleibt, wie bei
     * einem geloeschten Nutzer - das ist ein Ereignisprotokoll, keine
     * Standort-*Daten*) und fm_enroll_token (der historische Verweis,
     * welcher Bereitstellungscode diesen Standort einst angelegt hat, ist
     * harmlos und wird nirgends mehr ausgewertet, sobald der Standort weg
     * ist).
     *
     * Reihenfolge der Tabellen unwichtig fuers Ergebnis - keine
     * Fremdschluessel in diesem Schema (bewusst, siehe CLAUDE.md "SQL nur im
     * gemeinsamen Kern von MySQL und MariaDB") -, aber fm_site steht
     * absichtlich ZULETZT: ein abgebrochener Lauf (z. B. Verbindungsabbruch
     * mitten in der Schleife) soll lieber verwaiste Nebentabellen-Zeilen
     * hinterlassen als einen bereits verschwundenen Standort, dessen
     * Nebendaten noch dastehen - verwaiste Zeilen sind harmlos, aber ein
     * geloeschter Standort mit weiterhin auf ihn zulaufenden Auftraegen im
     * Job-Zaehler waere es nicht.
     */
    public function deleteSite(string $id): void
    {
        // Die Bau-Drossel des Chart-Katalogs und der Scan-Marker der
        // Elementanalyse liegen in fm_meta unter einem gehashten Schluessel
        // je (Standort, Miniserver); die Nummern muessen deshalb VOR dem
        // Loeschen der Zeilen eingesammelt werden.
        $bremsen = $this->metaSchluesselJeMs($id, null);
        foreach (array(
            'fm_site_desired', 'fm_site_config', 'fm_nonce', 'fm_job',
            'fm_metric_live', 'fm_metric_hist', 'fm_miniserver', 'fm_event',
            'fm_challenge', 'fm_backup_upload', 'fm_backup',
            'fm_ms_projekt_upload', 'fm_ms_projekt',
            // Nachtrag 2026-09-13: fehlten hier bisher komplett (Tabellen
            // kamen mit Migration 031, NACH dem letzten Anfassen dieser
            // Liste) - eine Standort-Loeschung liess ihre Zeilen bis jetzt
            // verwaist zurueck. removeSiteTree() (Aufrufer) deckte die
            // DATEIEN schon immer vollstaendig ab, nur die Datenbankzeilen
            // fehlten.
            'fm_ms_projekt_custom_upload', 'fm_ms_projekt_custom',
            // Nachtrag 2026-09-17 (Rollen pro Standort): eine Standort-
            // Loeschung soll keine verwaisten Zuweisungen zuruecklassen.
            'fm_puser_site_rolle',
            // Nachtrag 2026-09-19 (Passwort-Tresor): Chiffretext und Tresor
            // verschwinden mit dem Standort.
            'fm_vault_entry', 'fm_vault',
            // Nachtrag 2026-09-20 (Charts): Katalog, Auswahl und Werte gehoeren zum Standort.
            // Nachtrag 2026-09-21 (Katalog aus der Projektdatei): dazu der
            // Baustand des Katalogs, die zuletzt gelesenen Einzelwerte und
            // offene Wertanforderungen.
            'fm_chart_data', 'fm_chart_block', 'fm_chart_sel', 'fm_chart_katalog',
            'fm_chart_katalog_stand', 'fm_chart_wert', 'fm_chart_anforderung',
            // Nachtrag 2026-09-22 (Charts Phase 2): die optionale eigene
            // Standort-Reihenfolge gehoert zum Standort wie die Auswahl selbst.
            'fm_chart_site_order',
            // Nachtrag 2026-09-21 (Elementanalyse): offene Pruefauftraege
            // eines geloeschten Standorts haben keinen Empfaenger mehr.
            'fm_element_pruefung',
            // Nachtrag 2026-09-22 (Chart-Freigabe): eine Freigabe ohne
            // Standort dahinter ist ein verwaister Link.
            'fm_chart_freigabe',
            // Nachtrag 2026-09-23 (Dashboards): fm_dashboard_kachel traegt
            // eine eigene site_id-Spalte, genau damit sie hier in dieselbe
            // generische Schleife passt wie alles andere - ohne sie braeuchte
            // es eine Unterabfrage ueber fm_dashboard, also eine
            // Sonderbehandlung in dem Code, dessen Wert darin besteht, dass
            // er fuer jede Tabelle gleich aussieht.
            'fm_dashboard_kachel', 'fm_dashboard',
            // Nachtrag 2026-09-27 (Systemschema): dieselbe Ueberlegung wie
            // bei fm_dashboard_kachel - fm_schema_element traegt eine eigene
            // site_id-Spalte, genau damit es hier ohne Sonderbehandlung
            // mitlaeuft. Die Hintergrundbilder liegen unter dem Standort und
            // fallen mit removeSiteTree(), das der Aufrufer ohnehin ruft.
            'fm_schema_element', 'fm_schema',
            // Nachtrag 2026-09-29 (Alarmmanagement): die Regeln; Empfaenger
            // und Zustaende haengen an der Regel-ID und fallen direkt davor.
            'fm_alarm_regel',
            // Nachtrag 2026-10-11 (Fernwartung des Gateways): Sitzungen und
            // Aufrufe; fm_rpc traegt dafuer eine eigene site_id.
            'fm_rpc', 'fm_rpc_sitzung',
        ) as $tabelle) {
            if ($tabelle === 'fm_alarm_regel') {
                foreach (array('fm_alarm_zustand', 'fm_alarm_empfaenger') as $abh) {
                    $this->pdo->prepare('DELETE a FROM ' . $abh . ' a JOIN fm_alarm_regel r ON r.id = a.regel_id WHERE r.site_id = ?')
                        ->execute(array($id));
                }
            }
            $this->pdo->prepare('DELETE FROM ' . $tabelle . ' WHERE site_id = ?')->execute(array($id));
        }
        // Nachtrag 2026-10-06 (mehrere Geraete): Nonces liegen unter der
        // Geraetekennung - die des ersten Geraets fing die Schleife oben schon
        // (gleiche Kennung), die weiterer Geraete hier.
        $this->pdo->prepare('DELETE n FROM fm_nonce n JOIN fm_device d ON d.id = n.site_id WHERE d.site_id = ?')
            ->execute(array($id));
        $this->pdo->prepare('DELETE l FROM fm_lokal l JOIN fm_device d ON d.id = l.device_id WHERE d.site_id = ?')
            ->execute(array($id));
        $this->pdo->prepare('DELETE FROM fm_nummer WHERE site_id = ?')->execute(array($id));
        $this->pdo->prepare('DELETE FROM fm_device WHERE site_id = ?')->execute(array($id));
        $this->pdo->prepare('DELETE FROM fm_site WHERE id = ?')->execute(array($id));
        $this->metaSchluesselLoeschen($bremsen);
    }

    /**
     * Schluessel der Chart-Bau-Drosseln UND der Scan-Marker der
     * Elementanalyse fuer einen Standort (msno === null: alle ihm bekannten
     * Miniserver) oder genau einen Miniserver. Beide haengen am selben Paar
     * (Standort, Miniserver) und werden gemeinsam eingesammelt - eine
     * zweite, getrennte Liste waere die naechste, die jemand beim Anlegen
     * einer Tabelle vergisst.
     *
     * @return string[]
     */
    private function metaSchluesselJeMs(string $siteId, ?int $msno): array
    {
        require_once __DIR__ . '/ChartKatalog.php';
        require_once __DIR__ . '/ElementAnalyse.php';
        $nummern = array();
        if ($msno !== null) {
            $nummern[$msno] = true;
        } else {
            foreach (array('fm_miniserver', 'fm_chart_sel', 'fm_chart_katalog_stand',
                           'fm_ms_projekt', 'fm_element_pruefung') as $tabelle) {
                $st = $this->pdo->prepare('SELECT DISTINCT msno FROM ' . $tabelle . ' WHERE site_id = ?');
                $st->execute(array($siteId));
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) {
                    $nummern[(int)$n] = true;
                }
            }
        }
        $keys = array();
        foreach (array_keys($nummern) as $n) {
            $keys[] = ChartKatalog::bremseKey($siteId, (int)$n);
            $keys[] = ElementAnalyse::markerKey($siteId, (int)$n);
        }
        return $keys;
    }

    /** @param string[] $keys */
    private function metaSchluesselLoeschen(array $keys): void
    {
        foreach ($keys as $k) {
            $this->pdo->prepare('DELETE FROM fm_meta WHERE k = ?')->execute(array($k));
        }
    }

    /**
     * Traegt eine Nonce ein und meldet, ob sie NEU war.
     *
     * Pruefen und Eintragen sind hier absichtlich EIN Schritt: ein
     * SELECT-dann-INSERT haette ein Zeitfenster, in dem zwei gleichzeitige
     * Wiederholungen beide durchkaemen. Der Primaerschluessel der Tabelle
     * ist die Pruefung.
     */
    public function nonceInsert(string $siteId, string $nonce, int $now): bool
    {
        try {
            $st = $this->pdo->prepare('INSERT INTO fm_nonce (site_id,nonce,seen_at) VALUES (?,?,?)');
            $st->execute(array($siteId, $nonce, $now));
            return true;
        } catch (\PDOException $e) {
            // 23000 = Verletzung einer Eindeutigkeitsbedingung. Jeder andere
            // Fehler ist ein echtes Problem und darf nicht als Wiederholung
            // durchgehen.
            if ($e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }
    }

    public function pruneNonces(int $olderThan): int
    {
        $st = $this->pdo->prepare('DELETE FROM fm_nonce WHERE seen_at < ?');
        $st->execute(array($olderThan));
        return $st->rowCount();
    }

    /**
     * Der vom Betreiber im LoxBerry selbst vergebene Name (general.json,
     * Network.Friendlyname) - fuer die "Geraet"-Spalte der Standort-
     * Uebersicht. Wird bei JEDEM Sync-Zyklus ueberschrieben, in dem der
     * Agent einen Namen mitschickt (Api\Sync.php) - kein Zwischenspeicher
     * wie bei der Miniserver-Identitaet, ein geaenderter Name soll ohne
     * Verzoegerung ankommen.
     */
    public function updateLoxberryName(string $deviceId, string $name): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET name = ? WHERE id = ?');
        $st->execute(array(self::strField($name, 190), $deviceId));
    }

    /**
     * Die LoxBerry-Version (general.json/Base.Version, LoxBerry::System::
     * lbversion() auf dem Agenten) - fuer das Feld "Version" in der
     * LoxBerry-Uebersicht (miniserver.php), dasselbe Muster wie
     * updateLoxberryName() direkt darueber.
     */
    public function updateLoxberryVersion(string $deviceId, string $version): void
    {
        $st = $this->pdo->prepare('UPDATE fm_device SET version = ? WHERE id = ?');
        $st->execute(array(self::strField($version, 190), $deviceId));
    }

    /**
     * Die eindeutige LoxBerry-ID (Datei unter $lbsconfigdir/loxberryid.cfg,
     * 0600 loxberry:loxberry - roher, unstrukturierter Inhalt, siehe
     * fm_collect.pl::lb_id_lesen()) - fuer das Feld "Seriennummer" der
     * LoxBerry-Uebersicht, dort gekuerzt auf 9 Zeichen dargestellt
     * (Nutzerwunsch), aber VOLLSTAENDIG gespeichert.
     */
    public function updateLoxberryId(string $deviceId, string $lbId): void
    {
        $lbId = self::strField($lbId, 190);
        // Die LoxBerry-ID gilt ueberall nur mit 12 Zeichen (Nutzerwunsch
        // 2026-10-07; das Plugin kuerzt selbst) - hier auch fuer aeltere
        // Plugins. Die Kennung eines SmartFleet-Gateways bleibt.
        $vorher = $this->deviceById($deviceId);
        if (!isset($vorher['typ']) || $vorher['typ'] !== 'esp32') {
            $lbId = mb_substr($lbId, 0, self::LOXBERRY_ID_LAENGE);
        }
        $st = $this->pdo->prepare('UPDATE fm_device SET serial = ? WHERE id = ?');
        $st->execute(array($lbId, $deviceId));
        // Zwei Geraete mit derselben Kennung, aber verschiedenen Schluesseln:
        // meist ein kopiertes Speicherabbild (Spec 2026-10-06-mehrere-geraete,
        // Abschnitt 9). Warnung, keine Abweisung. Events::note dedupliziert je
        // Zeitfenster - nicht jeder Sync legt eine neue Meldung an.
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM fm_device WHERE serial = ? AND id <> ?');
        $st->execute(array($lbId, $deviceId));
        if ((int)$st->fetchColumn() > 0) {
            require_once __DIR__ . '/Events.php';
            $eigen = $this->deviceById($deviceId);
            if (count($eigen) > 0) {
                Events::note($this->pdo, (string)$eigen['site_id'], 'warn', 'geraet_doppelt',
                    'Zwei Gateways melden dieselbe Kennung (' . $lbId . ') - vermutlich ein kopiertes Speicherabbild.',
                    time(), 0, 'geraet_doppelt', array((string)$lbId));
            }
        }
    }

    /** fm_puser.id aus dem $wer-Array der Aufrufer, NULL ohne gueltige ID. */
    public static function nutzerId(array $wer): ?int
    {
        return isset($wer['id']) && is_numeric($wer['id']) && (int)$wer['id'] > 0 ? (int)$wer['id'] : null;
    }

    /**
     * $von: fm_puser.id dessen, der den Auftrag ausgeloest hat (Spalte
     * "Ausgeloest von" im Reiter Auftraege), NULL ohne angemeldeten Nutzer.
     *
     * $deviceId: Zielgeraet (Spec 2026-10-06-mehrere-geraete, 5.4). Ohne
     * Angabe entscheidet payload['msno']: eine Geraetenummer meint das Geraet,
     * eine Miniservernummer dessen Besitzer; ohne Nummer das primaere Geraet.
     * Ein Miniserver ohne Besitzer ergibt NULL - der Auftrag bleibt liegen,
     * kein Geraet holt ihn ab. idem ist je Standort eindeutig (uq_idem):
     * wer denselben Auftrag an mehrere Geraete schickt, baut die
     * Geraetekennung ins idem ein.
     */
    public function addJob(string $siteId, string $type, array $payload, string $idem, int $now, ?int $von = null, ?string $deviceId = null): void
    {
        if ($deviceId === null) {
            require_once __DIR__ . '/Nummern.php';
            $msno = (isset($payload['msno']) && is_int($payload['msno'])) ? $payload['msno'] : null;
            if ($msno !== null && Nummern::istGeraet($this->pdo, $siteId, $msno)) {
                $deviceId = Nummern::geraetZuMsno($this->pdo, $siteId, $msno);
            } elseif ($msno !== null && Nummern::bekannt($this->pdo, $siteId, $msno)) {
                $deviceId = Nummern::besitzer($this->pdo, $siteId, $msno);
            } else {
                // Ohne Nummer, oder eine Nummer, die die Nummerntabelle nicht
                // kennt (Bestand): das primaere Geraet, wie vor den mehreren
                // Geraeten.
                $p = $this->primaerGeraet($siteId);
                $deviceId = $p !== null ? (string)$p['id'] : null;
            }
        }
        $st = $this->pdo->prepare(
            'INSERT IGNORE INTO fm_job (site_id,device_id,type,payload,state,idem,created_at,created_by) '
            . 'VALUES (?,?,?,?,\'queued\',?,?,?)'
        );
        $st->execute(array($siteId, $deviceId, $type, json_encode($payload), $idem, $now, $von !== null && $von > 0 ? $von : null));
    }

    /**
     * Wartende Auftraege ohne Ziel (der Miniserver hatte beim Anlegen kein
     * Gateway, etwa nach "Gateway entfernen") an dieses Geraet haengen, wenn
     * es den Miniserver inzwischen fuehrt (Spec 2026-10-06-mehrere-geraete,
     * 5.4). Liefert die Zahl der uebernommenen Auftraege.
     */
    public function herrenloseJobsUebernehmen(string $deviceId, ?string $siteId = null): int
    {
        // $siteId vom Aufrufer, der die Geraetezeile schon hat (Sync, M9).
        if ($siteId === null) {
            $d = $this->deviceById($deviceId);
            if (count($d) === 0) {
                return 0;
            }
            $siteId = (string)$d['site_id'];
        }
        $st = $this->pdo->prepare('SELECT id, payload FROM fm_job WHERE site_id = ? AND device_id IS NULL AND state = \'queued\'');
        $st->execute(array($siteId));
        $zeilen = $st->fetchAll();
        if (count($zeilen) === 0) {
            return 0;
        }
        require_once __DIR__ . '/Nummern.php';
        $up = $this->pdo->prepare('UPDATE fm_job SET device_id = ? WHERE id = ? AND device_id IS NULL');
        $n = 0;
        foreach ($zeilen as $z) {
            $p = json_decode((string)$z['payload'], true);
            if (!is_array($p) || !isset($p['msno']) || !is_int($p['msno'])) {
                continue;
            }
            if (Nummern::besitzer($this->pdo, $siteId, $p['msno']) === $deviceId) {
                $up->execute(array($deviceId, (int)$z['id']));
                $n += $up->rowCount();
            }
        }
        return $n;
    }

    /** Auftraege, die das Geraet nicht mehr ausfuehren kann, als fehlgeschlagen abschliessen. */
    public function jobsVerwerfen(array $jobIds, string $grund, int $now): void
    {
        if (count($jobIds) === 0) {
            return;
        }
        $in = implode(',', array_fill(0, count($jobIds), '?'));
        $this->pdo->prepare('UPDATE fm_job SET state = \'failed\', acked_at = ?, result = ? WHERE id IN (' . $in . ')')
            ->execute(array_merge(array($now, mb_substr($grund, 0, 4000)), array_map('intval', $jobIds)));
    }

    /**
     * Entfernt Auftraege eines Standorts, die aelter sind als die
     * Aufbewahrungsfrist - dieselbe Frist wie beim Systemstatus
     * (Events::keepDaysFor(), Nutzerwunsch). Auch noch wartende: ein
     * Auftrag, der so lange nicht abgeholt wurde, soll nicht Monate spaeter
     * doch noch ausgefuehrt werden. Zeitscheiben wie Events::prune(); ohne
     * gueltige Frist loescht es nichts.
     */
    public function pruneJobs(string $siteId, int $keepDays, int $now, float $deadline): int
    {
        if ($keepDays <= 0) {
            return 0;
        }
        $del = $this->pdo->prepare(
            'DELETE FROM fm_job WHERE site_id = ? AND created_at < ? LIMIT ' . self::JOB_PRUNE_BATCH
        );
        $deleted = 0;
        while (microtime(true) < $deadline) {
            $del->execute(array($siteId, $now - $keepDays * 86400));
            $n = $del->rowCount();
            $deleted += $n;
            if ($n < self::JOB_PRUNE_BATCH) {
                break;
            }
        }
        return $deleted;
    }

    /**
     * Auftraege, die faellig fuer diesen Poll sind.
     *
     * Vor der Auswahl werden haengengebliebene Auftraege - 'delivered', aber
     * seit drei Versuchen nie quittiert - als 'failed' abgeschlossen. Danach
     * bleiben nur Auftraege uebrig, die noch eine Chance verdienen.
     *
     * Je Geraet (fm_job.device_id); fuer das erste Geraet eines Standorts ist
     * die Kennung dieselbe wie die des Standorts.
     */
    public function queuedJobs(string $deviceId, int $limit): array
    {
        $fail = $this->pdo->prepare(
            'UPDATE fm_job SET state = \'failed\', '
            . 'result = \'nicht quittiert nach 3 Auslieferungsversuchen\' '
            . 'WHERE device_id = ? AND state = \'delivered\' AND attempts >= 3'
        );
        $fail->execute(array($deviceId));

        $st = $this->pdo->prepare(
            'SELECT id,type,payload FROM fm_job '
            . 'WHERE device_id = ? AND state IN (\'queued\',\'delivered\') AND attempts < 3 '
            . 'ORDER BY id ASC LIMIT ' . (int)$limit
        );
        $st->execute(array($deviceId));
        $out = array();
        foreach ($st->fetchAll() as $r) {
            $p = json_decode($r['payload'], true);
            $out[] = array('id' => (int)$r['id'], 'type' => $r['type'],
                           'payload' => is_array($p) ? $p : array());
        }
        return $out;
    }

    public function markDelivered(array $jobIds, int $now): void
    {
        if (count($jobIds) === 0) {
            return;
        }
        $in = implode(',', array_fill(0, count($jobIds), '?'));
        $st = $this->pdo->prepare(
            'UPDATE fm_job SET state = \'delivered\', delivered_at = ?, attempts = attempts + 1 '
            . 'WHERE id IN (' . $in . ')'
        );
        $st->execute(array_merge(array($now), array_map('intval', $jobIds)));
    }

    /** @return int Anzahl der quittierten Auftraege */
    public function ackJobs(string $deviceId, array $acks, int $now): int
    {
        $n = 0;
        // Nur eigene Auftraege: ein Geraet quittiert nie die eines anderen
        // Geraets desselben Standorts.
        $st = $this->pdo->prepare(
            'UPDATE fm_job SET state = ?, acked_at = ?, result = ?, result_code = ?, result_args = ? WHERE id = ? AND device_id = ?'
        );
        require_once __DIR__ . '/Meldungstext.php';
        foreach ($acks as $a) {
            if (!is_array($a) || !isset($a['job'])) {
                continue;
            }
            $state  = (isset($a['status']) && $a['status'] === 'ok') ? 'done' : 'failed';
            $result = isset($a['result']) ? mb_substr((string)$a['result'], 0, 4000) : null;
            // code/args (FM\Meldungstext): die Rueckmeldung in der Sprache
            // des Betrachters; result bleibt der Rueckfall.
            $code = isset($a['code']) ? Meldungstext::code($a['code']) : null;
            $args = ($code !== null && isset($a['args'])) ? Meldungstext::args($a['args']) : null;
            $st->execute(array($state, $now, $result, $code, $args, (int)$a['job'], $deviceId));
            $n += $st->rowCount();
        }
        return $n;
    }

    public function desired(string $siteId): array
    {
        $st = $this->pdo->prepare('SELECT json FROM fm_site_desired WHERE site_id = ?');
        $st->execute(array($siteId));
        $row = $st->fetch();
        if (!$row) {
            return array();
        }
        $d = json_decode($row['json'], true);
        return is_array($d) ? $d : array();
    }

    public function setDesired(string $siteId, array $desired, int $now): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO fm_site_desired (site_id,json,updated_at) VALUES (?,?,?) '
            . 'ON DUPLICATE KEY UPDATE json = VALUES(json), updated_at = VALUES(updated_at)'
        );
        $st->execute(array($siteId, json_encode($desired), $now));
    }

    /**
     * Konfiguration eines Standorts, vom Partner am Server gesetzt (Retention,
     * Historien-Teilmenge - siehe Metrics::retentionFor()/histKeysFor()).
     *
     * Kaputtes JSON oder eine fehlende Zeile liefern beide eine leere
     * Konfiguration - die Vorgabewerte greifen dann automatisch, ohne dass
     * hier etwas geprueft werden muss.
     */
    public function config(string $siteId): array
    {
        $st = $this->pdo->prepare('SELECT json FROM fm_site_config WHERE site_id = ?');
        $st->execute(array($siteId));
        $row = $st->fetch();
        if (!$row) {
            return array();
        }
        $c = json_decode($row['json'], true);
        return is_array($c) ? $c : array();
    }

    /**
     * config() fuer mehrere Standorte in einer Abfrage (Alarmlauf: bis 1.6.3
     * zweimal je Standort einzeln, Serveroptimierung M12). Standorte ohne
     * Zeile bekommen array().
     *
     * @param string[] $siteIds @return array<string,array>
     */
    public function configs(array $siteIds): array
    {
        $aus = array();
        foreach ($siteIds as $id) {
            $aus[(string)$id] = array();
        }
        if (count($aus) === 0) {
            return $aus;
        }
        $st = $this->pdo->prepare('SELECT site_id, json FROM fm_site_config WHERE site_id IN ('
            . implode(',', array_fill(0, count($aus), '?')) . ')');
        $st->execute(array_keys($aus));
        foreach ($st->fetchAll() as $row) {
            $c = json_decode((string)$row['json'], true);
            $aus[(string)$row['site_id']] = is_array($c) ? $c : array();
        }
        return $aus;
    }

    public function setConfig(string $siteId, array $cfg, int $now): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO fm_site_config (site_id,json,updated_at) VALUES (?,?,?) '
            . 'ON DUPLICATE KEY UPDATE json = VALUES(json), updated_at = VALUES(updated_at)'
        );
        $st->execute(array($siteId, json_encode($cfg), $now));
    }

    /** Groesster Wert, den eine INT-UNSIGNED-Spalte fassen kann. */
    const INT_UNSIGNED_MAX = 4294967295;

    /**
     * Textfeld aus unzuverlaessiger Quelle: ein Array oder null darf nicht
     * bis zum Bind durchreichen (Array zu String waere nur eine Warnung,
     * aber unnoetig fragil), und die Spaltenbreite wird hart durchgesetzt.
     */
    private static function strField($v, int $max): string
    {
        if (is_array($v) || $v === null) {
            return '';
        }
        return mb_substr((string)$v, 0, $max, 'UTF-8');
    }

    /**
     * Koordinate aus unzuverlaessiger Quelle: NULL statt 0, wenn der Wert
     * fehlt oder ausserhalb des moeglichen Bereichs liegt - 0/0 ist ein
     * echter Punkt (vor der westafrikanischen Kueste) und wuerde eine
     * Position vortaeuschen, die der Miniserver nie gemeldet hat.
     */
    private static function coordField($v, float $min, float $max): ?float
    {
        if (!is_numeric($v)) {
            return null;
        }
        $f = (float)$v;
        return ($f >= $min && $f <= $max) ? $f : null;
    }

    /**
     * Legt die Identitaet eines Miniservers an oder aktualisiert sie.
     *
     * Die Felder werden auf die Spaltenbreiten gekuerzt: sie kommen vom
     * Agent, und ein zu langer Name darf kein SQL-Problem werden. controls
     * wird auf den Bereich einer INT-UNSIGNED-Spalte begrenzt statt einfach
     * gecastet - ein unplausibler Wert aus dem Netz darf den INSERT nicht mit
     * SQLSTATE[22003] scheitern lassen (siehe msno-Vorfall in Task 7).
     * latitude/longitude werden ebenso auf ihren moeglichen Bereich geprueft
     * und sonst NULL statt eines geratenen Werts.
     */
    public function upsertMiniserver(string $siteId, int $msno, array $info, int $now): bool
    {
        $controls = isset($info['controls']) && is_numeric($info['controls'])
            ? (float)$info['controls'] : 0;
        if ($controls < 0) {
            $controls = 0;
        } elseif ($controls > self::INT_UNSIGNED_MAX) {
            $controls = self::INT_UNSIGNED_MAX;
        }

        // devicetree kommt nur mit, wenn der Agent ihn in DIESEM Lauf frisch
        // geholt hat (FM::Collect::devicetree_due(), gedrosselt) - ein
        // fehlender/leerer Wert bedeutet NICHT "loeschen", sondern "diesmal
        // nichts Neues". Anders als die uebrigen Felder oben (die werden
        // IMMER ueberschrieben, auch mit leer - sie kommen aus dem
        // Identitaets-Zwischenspeicher des Agenten und sind dort ohnehin
        // schon "der letzte bekannte Stand"). COALESCE(VALUES(..), ..) laesst
        // die gespeicherte Fassung unangetastet, wenn NULL gebunden wird.
        $devicetree = (isset($info['devicetree']) && is_string($info['devicetree']) && $info['devicetree'] !== '')
            ? $info['devicetree'] : null;
        $devicetreeAt = ($devicetree !== null) ? $now : null;

        // Ohne hinterlegten Ort meldet der Miniserver genau 0/0 - kein Ort,
        // sondern ein Punkt im Golf von Guinea (Karte, Mittelwert je Standort).
        $lat = self::coordField($info['latitude'] ?? null, -90, 90);
        $lon = self::coordField($info['longitude'] ?? null, -180, 180);
        if ($lat === null || $lon === null || ($lat == 0.0 && $lon == 0.0)) {
            $lat = null;
            $lon = null;
        }

        $st = $this->pdo->prepare(
            'INSERT INTO fm_miniserver '
            . '(site_id,msno,name,serial,mstype,firmware,project,location,latitude,longitude,controls,reachable,last_seen,devicetree,devicetree_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE name=VALUES(name), serial=VALUES(serial), '
            . 'mstype=VALUES(mstype), firmware=VALUES(firmware), project=VALUES(project), location=VALUES(location), '
            . 'latitude=VALUES(latitude), longitude=VALUES(longitude), controls=VALUES(controls), '
            . 'reachable=VALUES(reachable), last_seen=VALUES(last_seen), '
            . 'devicetree=COALESCE(VALUES(devicetree), devicetree), '
            . 'devicetree_at=COALESCE(VALUES(devicetree_at), devicetree_at)'
        );
        $st->execute(array(
            $siteId,
            $msno,
            self::strField($info['name'] ?? '', 190),
            self::strField($info['serial'] ?? '', 64),
            self::strField($info['mstype'] ?? '', 16),
            self::strField($info['firmware'] ?? '', 32),
            self::strField($info['project'] ?? '', 190),
            self::strField($info['location'] ?? '', 190),
            $lat,
            $lon,
            (int)$controls,
            !empty($info['reachable']) ? 1 : 0,
            $now,
            $devicetree,
            $devicetreeAt,
        ));
        // MySQL/MariaDB zaehlen bei INSERT ... ON DUPLICATE KEY UPDATE eine
        // eingefuegte Zeile als 1, eine geaenderte als 2, eine unveraenderte
        // als 0. Nur 1 heisst "neu" - daran haengen die Standardregeln
        // (AlarmStandard) fuer einen erstmals auftauchenden Miniserver.
        return $st->rowCount() === 1;
    }

    /**
     * `name` kommt hier bewusst als COALESCE(NULLIF(display_name,''), name) -
     * ein manuell vergebener Anzeigename (settings_miniserver_umbenennen() in
     * site.php) ueberschreibt damit fuer JEDEN Aufrufer (Uebersicht, Karte,
     * Miniserver-Detailseite, systemchart.php) automatisch den vom Geraet
     * gemeldeten Namen, ohne dass eine dieser Stellen selbst etwas dafuer
     * tun muesste. Der rohe, synchronisierte Name bleibt in der Datenbank
     * unberuehrt liegen (Store::upsertMiniserver() schreibt weiterhin nur
     * `name`, nie `display_name`) - NULLIF faengt einen leeren String ab:
     * NULL wie leer fallen beide auf den synchronisierten Namen zurueck.
     *
     * `name_sync` traegt zusaetzlich den rohen, synchronisierten Namen
     * UNVERAENDERT (nie durch display_name ueberschrieben) - der
     * Zuruecksetzen-Knopf im Bearbeiten-Popup (site.php, fm.js) traegt ihn
     * als data-Attribut, um ihn bei Klick ins Namensfeld einzusetzen. Die
     * Reihenfolge der beiden Alias-Spalten ist bindend: `name_sync` steht
     * VOR der `name`-Neubelegung, sonst ueberschriebe eine gleichnamige
     * Spalte aus SELECT * das eine oder andere im assoziativen PHP-Array
     * (doppelte Spaltennamen behalten nur den zuletzt gelesenen Wert).
     */
    /**
     * Alle Miniserver eines Standorts. Der Geraetebaum (devicetree,
     * MEDIUMTEXT, je Miniserver zig KB JSON) kommt nur mit $mitBaum - von
     * rund 15 Aufrufern braucht ihn nur die Geraeteseite; vault_namen im Sync
     * las ihn bis 1.6.3 jede Minute mit (Serveroptimierung M8). Ohne $mitBaum
     * fehlen devicetree/devicetree_at im Ergebnis. Eine neue Spalte von
     * fm_miniserver gehoert in SPALTEN_OHNE_BAUM.
     */
    public function miniservers(string $siteId, bool $mitBaum = false): array
    {
        $spalten = $mitBaum ? '*' : self::SPALTEN_OHNE_BAUM;
        $st = $this->pdo->prepare(
            'SELECT ' . $spalten . ', name AS name_sync, COALESCE(NULLIF(display_name, \'\'), name) AS name '
            . 'FROM fm_miniserver WHERE site_id = ? ORDER BY msno ASC'
        );
        $st->execute(array($siteId));
        return $st->fetchAll();
    }

    const SPALTEN_OHNE_BAUM = 'site_id, msno, display_name, serial, mstype, firmware, project, location, latitude, longitude, '
        . 'controls, reachable, last_seen';

    /** Eine einzelne Miniserver-Zeile - fuer die Existenzpruefung vor Umbenennen/Loeschen. */
    public function miniserverByMsno(string $siteId, int $msno): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM fm_miniserver WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $row = $st->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * Setzt/loescht den manuellen Anzeigenamen. Ein leerer String setzt
     * display_name auf '' - NICHT NULL, aber miniservers() behandelt beides
     * gleich (NULLIF), der Effekt ist identisch: "Zuruecksetzen" braucht
     * damit keinen eigenen SQL-Zweig.
     */
    public function setMiniserverDisplayName(string $siteId, int $msno, string $name): void
    {
        $st = $this->pdo->prepare('UPDATE fm_miniserver SET display_name = ? WHERE site_id = ? AND msno = ?');
        $st->execute(array(self::strField($name, 190), $siteId, $msno));
    }

    /**
     * Loescht EINEN Miniserver endgueltig aus der Datenbank - Nutzerwunsch:
     * "es soll ausnahmslos alles geloescht werden zu diesem Miniserver",
     * dieselbe Vollstaendigkeit wie deleteSite(), nur auf (site_id, msno)
     * statt auf site_id gefiltert. Die eigentlichen Dateien (Backups,
     * Projektdateien) loescht diese Funktion NICHT selbst - das erledigt der
     * Aufrufer VORHER ueber BackupStore::removeMiniserverTree() (settings.php
     * kennt weder storage_dir noch eine BackupStore-Instanz, wie bei
     * deleteSite() schon so gehandhabt).
     *
     * Alarmregeln fuer diesen Miniserver bleiben stehen (er kann wiederkommen);
     * ihre Zustandszeilen raeumt der naechste Alarmlauf ohne Mail ab.
     * fm_challenge/fm_nonce/fm_job sind Standort-, nicht
     * Miniserver-scoped und bleiben deshalb ebenfalls unangetastet.
     *
     * Reihenfolge wie deleteSite(): fm_miniserver zuletzt - ein abgebrochener
     * Lauf soll lieber verwaiste Nebentabellenzeilen hinterlassen als einen
     * bereits verschwundenen Miniserver mit noch darauf zeigenden Daten.
     */
    public function deleteMiniserver(string $siteId, int $msno): void
    {
        foreach (array(
            'fm_metric_live', 'fm_metric_hist', 'fm_event',
            'fm_backup_upload', 'fm_backup', 'fm_ms_projekt_upload', 'fm_ms_projekt',
            'fm_ms_projekt_custom_upload', 'fm_ms_projekt_custom',
            'fm_chart_data', 'fm_chart_block', 'fm_chart_sel', 'fm_chart_katalog',
            'fm_chart_katalog_stand', 'fm_chart_wert', 'fm_chart_anforderung',
            // Nachtrag 2026-09-22 (Charts Phase 2): fm_chart_site_order traegt
            // eine eigene msno-Spalte, ist also miniserver-scoped wie der Rest
            // dieser Liste.
            'fm_chart_site_order',
            'fm_element_pruefung',
            // Nachtrag 2026-09-23 (Chart-Freigabe): fm_chart_freigabe traegt
            // site_id UND msno, gehoert also hierher. Nicht nur wegen der
            // verwaisten Zeile: msno ist der STABILE Miniserver-Platz, der
            // einen Geraeteaustausch ueberlebt (siehe BackupStore). Wer einen
            // Miniserver loescht und unter derselben msno neu anlegt, haette
            // sonst einen zuvor verteilten OEFFENTLICHEN Link unbemerkt wieder
            // scharf gemacht - auf die Daten des neuen Geraets.
            'fm_chart_freigabe',
            // Nachtrag 2026-09-23 (Dashboards): fm_dashboard raeumt das
            // Dashboard DIESES Geraets (msno-Spalte), fm_dashboard_kachel
            // zusaetzlich jede Kachel, die auf dieses Geraet zeigt - auch
            // die auf einem Standort-Dashboard. Ohne den zweiten Teil bliebe
            // eine Kachel stehen, die dauerhaft "Geraet nicht mehr
            // vorhanden" meldet, ohne dass jemand sie wegraeumen kann.
            //
            // Die Reihenfolge ist egal: fm_dashboard.msno ist bei einem
            // Standort-Dashboard NULL und wird von "msno = ?" nie getroffen.
            'fm_dashboard_kachel', 'fm_dashboard',
            // Nachtrag 2026-09-27 (Systemschema): fm_schema raeumt das Schema
            // DIESES Geraets (msno-Spalte), fm_schema_element zusaetzlich
            // jedes Element, das auf dieses Geraet zeigt - auch die auf einem
            // Standort-Schema. Ohne den zweiten Teil bliebe ein Element
            // stehen, das dauerhaft "Quelle nicht verfuegbar" zeigt.
            //
            // Die Reihenfolge ist egal: fm_schema.msno ist bei einem
            // Standort-Schema NULL und wird von "msno = ?" nie getroffen.
            'fm_schema_element', 'fm_schema',
        ) as $tabelle) {
            $this->pdo->prepare('DELETE FROM ' . $tabelle . ' WHERE site_id = ? AND msno = ?')
                ->execute(array($siteId, $msno));
        }
        $this->pdo->prepare('DELETE FROM fm_miniserver WHERE site_id = ? AND msno = ?')
            ->execute(array($siteId, $msno));
        // Nachtrag 2026-10-06 (mehrere Geraete): Nummer und lokale Verweise
        // fallen mit. Meldet ein Geraet den Miniserver weiter, entsteht er
        // neu, ohne Altdaten: bei einem weiteren Geraet unter einer neuen
        // Zaehlernummer, beim ersten Geraet unter seiner lokalen Nummer, wenn
        // sie frei ist (Identitaetsregel, Nummern::neuerMiniserver) - deshalb
        // raeumt diese Funktion alles, was unter der Nummer liegt.
        $this->pdo->prepare('DELETE FROM fm_nummer WHERE site_id = ? AND msno = ? AND art = \'ms\'')
            ->execute(array($siteId, $msno));
        $this->pdo->prepare('DELETE l FROM fm_lokal l JOIN fm_device d ON d.id = l.device_id WHERE d.site_id = ? AND l.msno = ?')
            ->execute(array($siteId, $msno));
        $this->metaSchluesselLoeschen($this->metaSchluesselJeMs($siteId, $msno));
    }
}
