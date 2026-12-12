<?php
// POST /api/enroll.php - der Bereitstellungscode wird eingeloest.
// Nicht /api/v1/enroll - Grund siehe Klassenkommentar von Hello.php.
//
// Dies ist der EINZIGE Endpunkt ohne Site-Signatur - es gibt ja noch keinen
// Standort. Deshalb wird hier zuerst geparst, und deshalb ist die
// Groessenbegrenzung des Rumpfs hier besonders wichtig.
//
// Die Selbstsignatur ersetzt den CSR aus einer X.509-Welt: sie beweist, dass
// der Absender den privaten Schluessel zum mitgeschickten Pubkey besitzt.
declare(strict_types=1);

namespace FM\Api;

require_once __DIR__ . '/../AlarmStandard.php';
require_once __DIR__ . '/../Geraet.php';
require_once __DIR__ . '/../Nummern.php';

use FM\B64;
use FM\Cert;
use FM\Ed;
use FM\Events;
use FM\Request;
use FM\Store;
use FM\StoreException;
use PDO;
use Throwable;

final class Enroll
{
    /** Sekunden, die "Gateway hinzufuegen" auf die Sperre des Standorts wartet. */
    const GERAETE_SPERRE_S = 3;

    public static function handle(array $req, array $cfg, PDO $pdo): array
    {
        if ($req['method'] !== 'POST') {
            return array('status' => 405, 'data' => array('error' => 'method'));
        }
        if (Request::tooLarge($req)) {
            return array('status' => 413, 'data' => array('error' => 'too_large'));
        }

        $in = json_decode((string)$req['body'], true);
        if (!is_array($in)) {
            return array('status' => 400, 'data' => array('error' => 'bad_json'));
        }
        foreach (array('v', 'token', 'pub', 'name', 'ts', 'selfsig') as $f) {
            if (!isset($in[$f])) {
                return array('status' => 400, 'data' => array('error' => 'missing_field'));
            }
        }
        // Feldtypen streng pruefen, wie bei Cert::decode(): ohne das geraet
        // z.B. ein Array statt eines Strings in Stringkontext (stille PHP-
        // Notice, aber Perl und PHP wuerden am Ende unterschiedlich urteilen).
        foreach (array('token', 'pub', 'name', 'selfsig') as $f) {
            if (!is_string($in[$f])) {
                return array('status' => 400, 'data' => array('error' => 'bad_encoding'));
            }
        }
        foreach (array('v', 'ts') as $f) {
            if (!is_int($in[$f]) && !is_float($in[$f])) {
                return array('status' => 400, 'data' => array('error' => 'bad_encoding'));
            }
        }
        if ((int)$in['v'] !== 1) {
            return array('status' => 400, 'data' => array('error' => 'bad_version'));
        }

        // 1. Besitz des privaten Schluessels nachweisen - noch bevor die
        //    Datenbank angefasst wird.
        try {
            $pub = B64::decode((string)$in['pub']);
            $sig = B64::decode((string)$in['selfsig']);
        } catch (Throwable $e) {
            return array('status' => 400, 'data' => array('error' => 'bad_encoding'));
        }
        if (strlen($pub) !== 32) {
            return array('status' => 400, 'data' => array('error' => 'bad_pubkey'));
        }
        $selfMsg = "enroll\n" . $in['token'] . "\n" . $in['pub'] . "\n" . (int)$in['ts'];
        if (!Ed::verify($pub, $selfMsg, $sig)) {
            // Bewusst dieselbe Antwort wie bei einem schlechten Token: einem
            // Aufrufer wird nicht verraten, an welcher Pruefung er scheiterte.
            return array('status' => 403, 'data' => array('error' => 'enroll_denied'));
        }

        $now   = time();
        $store = new Store($pdo);

        // 1b. Weiteres Geraet an einem bestehenden Standort oder Ersatz eines
        // bestimmten Geraets (Spec 2026-10-06-mehrere-geraete, 4.1) - ein
        // eigener Weg, der weder einen Standort anlegt noch ueber den Namen
        // sucht. Codes ohne Modus (vor 067) laufen unten weiter wie bisher.
        $tok = $store->peekToken((string)$in['token']);
        $modus = ($tok !== null && isset($tok['modus']) && is_string($tok['modus'])) ? $tok['modus'] : '';
        if ($modus === 'hinzufuegen' || $modus === 'ersetzen') {
            return self::geraetKoppeln($in, $cfg, $pdo, $store, $pub, $tok, $now);
        }

        // 2. Vorschau: braucht dieser Versuch ueberhaupt einen NEUEN
        //    Standort, oder ist es ein Ersatzcode fuer einen schon
        //    vorhandenen Standortnamen (Rebind, siehe Schritt 5)?
        //
        // NUR der beim Erzeugen des Codes vom Partner eingegebene Name
        // (fm_enroll_token.site_name) darf einen Rebind ausloesen - niemals
        // $in['name'] (der vom Agent selbst gemeldete LoxBerry-Hostname).
        // Waere Letzteres erlaubt, koennte ein x-beliebiges Enrollment einen
        // FREMDEN Standort uebernehmen, sofern sein Hostname zufaellig
        // dessen Namen traegt - der Partner hat diesen Namen nie bestaetigt.
        // Das Token selbst wird hier NICHT angefasst: ist es unbekannt,
        // verbraucht oder abgelaufen, faellt das unveraendert erst bei
        // takeToken() in Schritt 4 auf.
        $vorabName = $store->peekTokenSiteName((string)$in['token']);
        $brauchtNeuenStandort = true;
        $vorabSiteId = null;
        if ($vorabName !== null) {
            $vorabName = mb_substr(trim($vorabName), 0, 190);
            if ($vorabName !== '') {
                $vorabSiteId = $store->siteIdByName($vorabName);
                if ($vorabSiteId !== null) {
                    $brauchtNeuenStandort = false;
                }
            }
        }

        // 2b. Ein Rebind auf einen DEAKTIVIERTEN Standort wird abgewiesen
        // (Nutzerwunsch: "sämtliche Verbindungen zum Standort abgelehnt,
        // ein- wie ausgehend" - eine Neuanmeldung unter demselben Namen ist
        // ebenfalls eine Verbindung des Standorts). Nur relevant, wenn
        // ueberhaupt ein Bestand gefunden wurde - ein wirklich NEUER
        // Standort hat noch keinen Zustand, den man pruefen koennte.
        //
        // Steht bewusst VOR Schritt 3 (Lizenzpruefung) und VOR dem Einloesen
        // des Tokens: derselbe Grund wie dort - ein Versuch, der ohnehin
        // abgewiesen wird, soll keinen gueltigen Bereitstellungscode
        // verbrauchen.
        if (!$brauchtNeuenStandort && $vorabSiteId !== null) {
            $vorabSite = $store->siteById($vorabSiteId);
            if (count($vorabSite) > 0 && $vorabSite['state'] !== 'active') {
                return array('status' => 403, 'data' => array('error' => 'standort_deaktiviert'));
            }
            // Mehrere Geraete: welches ein Ersatzcode alter Art meint, ist
            // nicht zu entscheiden - dafuer gibt es "Gateway ersetzen"
            // (Spec 2026-10-06-mehrere-geraete, 4.1). Ebenfalls vor dem
            // Einloesen, der Code bleibt gueltig.
            if (count($store->geraete($vorabSiteId)) > 1) {
                return array('status' => 403, 'data' => array('error' => 'mehrere_gateways'));
            }
        }

        // 3. Eigene Lizenz pruefen - VOR dem Einloesen des Tokens, aber NUR,
        //    wenn dieser Versuch tatsaechlich eine neue Zeile in fm_site
        //    anlegen wuerde. Ein Rebind verbraucht keinen zusaetzlichen
        //    Platz und darf deshalb nicht an einer erreichten
        //    Standortgrenze scheitern (Fehlersuche 2026-09-03: genau das
        //    geschah real - ein zweiter Code fuer einen bereits
        //    vorhandenen Standortnamen wurde als 'standortgrenze_erreicht'
        //    abgewiesen, obwohl er gar keinen neuen Platz gebraucht haette).
        //
        // DIE REIHENFOLGE IST SONST DER PUNKT: takeToken() verbraucht den
        // Bereitstellungscode endgueltig. Lief die Lizenzpruefung danach,
        // verbrannte ein Standort, der auf eine abgelaufene Lizenz oder eine
        // volle Standortzahl trifft, sein Einmal-Token fuer nichts - und
        // braeuchte danach ein voellig neues, ohne dass die Fehlermeldung
        // das auch nur andeutete. Die Pruefung ist billig (rein lokal, eine
        // COUNT-Abfrage) und hat keinen Grund, hinten zu stehen.
        //
        // Sie steht trotzdem NACH der Selbstsignatur: Wer den privaten
        // Schluessel nicht besitzt, soll nicht erfahren, wie es um die
        // Lizenz dieses Servers steht.
        if ($brauchtNeuenStandort) {
            $lizenzFehler = self::pruefeLizenz($cfg, $pdo, $now);
            if ($lizenzFehler !== '') {
                return array('status' => 403, 'data' => array('error' => $lizenzFehler));
            }
        }
        // Das Standortzertifikat laeuft mit der Partner-Lizenz ab (Schritt 6).
        // Gelesen wird hier, vor dem Einloesen des Tokens: Auch ein Rebind,
        // der die Lizenz sonst nicht prueft, soll bei unlesbarem ca_cert
        // seinen Code behalten.
        try {
            $caExp = (int)Cert::decode(self::resolveCaCert($cfg))['exp'];
        } catch (Throwable $e) {
            return array('status' => 403, 'data' => array('error' => 'lizenz_unlesbar'));
        }

        // 4. Token einloesen, atomar.
        try {
            $tokenRow = $store->takeToken((string)$in['token'], $now);
        } catch (StoreException $e) {
            return array('status' => 403, 'data' => array('error' => 'enroll_denied'));
        }

        // 5. Standort ermitteln: bestehender (Rebind) oder neuer.
        //
        // Der Name des Partners (site_name, beim Erzeugen des Codes in den
        // Einstellungen eingegeben - settings_standort_anlegen() verlangt
        // ihn als Pflichtfeld) hat IMMER Vorrang vor dem, was der Agent
        // selbst meldet: Der Agent kennt nur seinen lokalen LoxBerry-
        // Hostnamen (agent/bin/fm_enroll.pl:_sitename()) - "loxberry",
        // "raspberrypi" oder was auch immer beim Kunden ab Werk oder per
        // Zufall dort steht, nie eine bewusst gewaehlte Bezeichnung.
        //
        // Traegt ein bereits vorhandener Standort exakt diesen Namen, ist
        // das der Ersatzcode-Fall: derselbe site_id wird weiterverwendet
        // (siteIdByName() findet ihn ueber denselben Namen, den auch die
        // Vorschau in Schritt 2 schon benutzt hat - dazwischen aendert
        // niemand fm_enroll_token.site_name). $in['name'] fliesst auch hier
        // NICHT in die Rebind-Erkennung ein, s.o. - nur als Namensvorgabe
        // fuer einen NEUEN Standort, falls site_name leer sein sollte (kann
        // bei einem ueber die Oberflaeche erzeugten Code nicht vorkommen).
        $name = mb_substr(trim((string)$tokenRow['site_name']), 0, 190);
        $existingSiteId = $name !== '' ? $store->siteIdByName($name) : null;
        if ($name === '') {
            $name = mb_substr(trim((string)$in['name']), 0, 190);
        }
        // Neuer Standort mit Tresor (Spec 2026-10-21-backup-tresor, 8): die
        // Kennung steht schon im Code, der Tresor ist an sie gebunden.
        $vorgabe = isset($tokenRow['site_id']) && is_string($tokenRow['site_id'])
            && preg_match('/\Asite:[0-9a-f]{16}\z/', $tokenRow['site_id']) === 1
            && empty($store->siteById($tokenRow['site_id'])) ? $tokenRow['site_id'] : null;
        $siteId = $existingSiteId !== null ? $existingSiteId : ($vorgabe !== null ? $vorgabe : $store->newSiteId());
        if ($name === '') {
            $name = $siteId;
        }
        // Kennung des Geraets, auf das Zertifikat und Antwort lauten: beim
        // Rebind das (einzige) vorhandene Geraet - nach "Gateway entfernen"
        // traegt es nicht unbedingt die Standortkennung -, sonst die neue
        // Standortkennung (das erste Geraet eines Standorts).
        $deviceId = $siteId;
        if ($existingSiteId !== null) {
            $primaer = $store->primaerGeraet($siteId);
            if ($primaer !== null) {
                $deviceId = (string)$primaer['id'];
            }
        }

        // 6. Site-Zertifikat ausstellen. Es laeuft mit der Partner-Lizenz
        //    ab (bei einer unbefristeten also nie): Der Abgleich prueft das
        //    Datum nicht - gesperrt wird ueber den Status des Standorts, und
        //    das wirkt sofort. Ein eigenes, kuerzeres Ablaufdatum liesse nur
        //    den Alarm zert_laeuft_ab grundlos ausloesen.
        $caKp   = Ed::seedKeypair(B64::decode((string)$cfg['ca_seed']));
        $caCert = self::resolveCaCert($cfg);

        $cert = Cert::encode(array(
            'v'   => 1,
            'typ' => 'site',
            'sub' => $deviceId,
            'pub' => (string)$in['pub'],
            'iss' => (string)$cfg['partner_id'],
            'nbf' => $now - 300,
            'exp' => $caExp,
        ), $caKp[1]);
        $chain = $cert . '~' . $caCert;

        // 7. Anlegen oder Rebind.
        if ($existingSiteId !== null) {
            $store->rebindSite($siteId, $pub, $chain);
            // Die Historie (Metriken, Inventar, Backups) bleibt unter
            // demselben site_id erhalten - nur das Schluesselpaar wechselt.
            // Das ALTE Geraet kann sich ab sofort nicht mehr anmelden (sein
            // Pubkey steht nicht mehr in fm_site), ohne dass der Agent
            // selbst je davon erfaehrt - deshalb steht es hier, wo nur der
            // Server es wissen kann.
            Events::note($pdo, $siteId, 'warn', 'enroll_rebind',
                'Standort erneut gekoppelt (Ersatzcode) - das vorherige Gerät kann sich mit seinem alten Schlüssel nicht mehr anmelden.',
                $now, 0, 'standort_neu_gekoppelt');
        } else {
            $store->createSite($siteId, $name, $pub, $chain, $now);
            // Standardregeln fuer den neuen Standort und seinen LoxBerry
            // (Alarmmanagement). Scheitert das, bleibt die Kopplung gueltig -
            // Regeln lassen sich jederzeit von Hand anlegen.
            try {
                \FM\AlarmStandard::anwenden($pdo, $siteId, array('standort', 'alle', 'lb'), null, $now, null, null, $cfg);
            } catch (Throwable $e) {
                error_log('fm enroll: Standardregeln fehlgeschlagen: ' . $e->getMessage());
            }
        }
        $store->bindTokenToSite((string)$in['token'], $siteId);

        // Agenttyp (Spec 2026-10-05-esp32-p1a-grundgeraet, Abschnitt 8): der
        // ESP32-Client meldet agent.typ "esp32", das Plugin schickt kein
        // agent-Feld. Alles andere gilt als LoxBerry - auch beim Ersatzcode,
        // denn dort kann das neue Geraet ein anderer Typ sein als das alte.
        $agentTyp = (isset($in['agent']) && is_array($in['agent']) && isset($in['agent']['typ'])
            && $in['agent']['typ'] === 'esp32') ? 'esp32' : 'loxberry';
        $store->setAgentTyp($deviceId, $agentTyp);

        // Der Name DES PARTNERS (fm_partner.name, z.B. "ElbAutomation" - beim
        // Ausstellen der Partner-CA eingegeben, NICHT die Kennung wie
        // "partner:e2e") steht nur in der Datenbank dieses Servers, nirgends
        // im Zertifikat. Ohne ihn in der Antwort kennt der Agent nur seine
        // eigene Kennung aus dem CA-Zertifikat (partner:...) - nicht
        // vorzeigbar auf der Statusseite eines Kunden.
        $partnerName = (string)$pdo->query('SELECT name FROM fm_partner LIMIT 1')->fetchColumn();

        return array('status' => 200, 'data' => array(
            'status'      => 'issued',
            'site'        => $deviceId,
            // Der Agent uebernimmt Standort- UND Partnername fuer seine
            // eigene lokale Anzeige (fm_enroll.pl) - sonst zeigte die
            // Partner-UI die vom Partner gewaehlten Namen, waehrend der
            // LoxBerry selbst weiterhin seinen eigenen Hostnamen bzw. die
            // technische Partnerkennung anzeigt, und beide Oberflaechen
            // sprechen vom selben Standort mit unterschiedlichen Namen.
            'name'        => $name,
            'partner_name' => $partnerName,
            'chain'       => $chain,
            'server_time' => $now,
        ));
    }

    /** Name der Sperre je Standort (GET_LOCK, hoechstens 64 Zeichen). */
    public static function geraeteSperre(string $siteId): string
    {
        return 'fm_geraete_' . substr(hash('sha256', $siteId), 0, 40);
    }

    /**
     * "Gateway hinzufuegen" prueft die Geraetegrenze und legt das Geraet
     * unter einer Sperre je Standort an - zwei gleichzeitige Kopplungen
     * kaemen sonst beide unter der Grenze durch (Free: 1). GET_LOCK gibt es
     * in MySQL und MariaDB. Ist die Sperre belegt, wird abgewiesen, ohne den
     * Code zu verbrauchen.
     */
    private static function geraetKoppeln(array $in, array $cfg, PDO $pdo, Store $store, string $pub, array $tok, int $now): array
    {
        if ($tok['modus'] !== 'hinzufuegen') {
            return self::geraetKoppelnKern($in, $cfg, $pdo, $store, $pub, $tok, $now);
        }
        $sperre = self::geraeteSperre(isset($tok['ziel_site']) ? (string)$tok['ziel_site'] : '');
        $st = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $st->execute(array($sperre, self::GERAETE_SPERRE_S));
        if ((int)$st->fetchColumn() !== 1) {
            return array('status' => 503, 'data' => array('error' => 'beschaeftigt'));
        }
        try {
            return self::geraetKoppelnKern($in, $cfg, $pdo, $store, $pub, $tok, $now);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(array($sperre));
        }
    }

    /**
     * Code "Geraet hinzufuegen" oder "Geraet ersetzen". Reihenfolge wie im
     * Hauptweg: alles, was abweisen kann, VOR dem Einloesen des Tokens -
     * ein abgewiesener Versuch verbraucht den Code nicht.
     *
     * Hinzufuegen verbraucht keinen Standortplatz, zaehlt aber gegen
     * max_geraete der Lizenzstufe und verlangt eine gueltige Lizenz (wie ein
     * neuer Standort). Ersetzen zaehlt nie und prueft die Lizenz nicht (wie
     * der Ersatzcode alter Art).
     */
    private static function geraetKoppelnKern(array $in, array $cfg, PDO $pdo, Store $store, string $pub, array $tok, int $now): array
    {
        $hinzu = $tok['modus'] === 'hinzufuegen';
        $deviceId = null;
        if ($hinzu) {
            $siteId = isset($tok['ziel_site']) ? (string)$tok['ziel_site'] : '';
        } else {
            $alt = $store->deviceById(isset($tok['ziel_geraet']) ? (string)$tok['ziel_geraet'] : '');
            if (count($alt) === 0) {
                return array('status' => 403, 'data' => array('error' => 'ziel_unbekannt'));
            }
            $siteId = (string)$alt['site_id'];
            $deviceId = (string)$alt['id'];
        }
        $site = $siteId !== '' ? $store->siteById($siteId) : array();
        if (count($site) === 0) {
            return array('status' => 403, 'data' => array('error' => 'ziel_unbekannt'));
        }
        if ($site['state'] !== 'active') {
            return array('status' => 403, 'data' => array('error' => 'standort_deaktiviert'));
        }
        try {
            $caCert = self::resolveCaCert($cfg);
            $ca = Cert::decode($caCert);
        } catch (Throwable $e) {
            return array('status' => 403, 'data' => array('error' => 'lizenz_unlesbar'));
        }
        if ($hinzu) {
            if ($now < (int)$ca['nbf'] || $now > (int)$ca['exp']) {
                return array('status' => 403, 'data' => array('error' => 'lizenz_abgelaufen'));
            }
            $tier = (isset($ca['tier']) && is_string($ca['tier'])) ? $ca['tier'] : '';
            $max = \FM\Geraet::maxGeraete($tier);
            if ($max > 0 && count($store->geraete($siteId)) >= $max) {
                return array('status' => 403, 'data' => array('error' => 'geraetegrenze_erreicht'));
            }
        }

        try {
            $store->takeToken((string)$in['token'], $now);
        } catch (StoreException $e) {
            return array('status' => 403, 'data' => array('error' => 'enroll_denied'));
        }

        if ($deviceId === null) {
            $deviceId = $store->newSiteId();
        }
        $caKp = Ed::seedKeypair(B64::decode((string)$cfg['ca_seed']));
        $chain = Cert::encode(array(
            'v'   => 1,
            'typ' => 'site',
            'sub' => $deviceId,
            'pub' => (string)$in['pub'],
            'iss' => (string)$cfg['partner_id'],
            'nbf' => $now - 300,
            'exp' => (int)$ca['exp'],
        ), $caKp[1]) . '~' . $caCert;

        $agentTyp = (isset($in['agent']) && is_array($in['agent']) && isset($in['agent']['typ'])
            && $in['agent']['typ'] === 'esp32') ? 'esp32' : 'loxberry';
        if ($hinzu) {
            $store->createDevice($deviceId, $siteId, $pub, $chain, $agentTyp, $now);
            \FM\Nummern::geraetAnlegen($pdo, $siteId, $deviceId);
            Events::note($pdo, $siteId, 'info', 'geraet_hinzugefuegt',
                'Ein weiteres Gateway wurde an diesem Standort gekoppelt.', $now, 0, 'geraet_hinzugefuegt');
        } else {
            $store->rebindDevice($deviceId, $pub, $chain);
            $store->setAgentTyp($deviceId, $agentTyp);
            Events::note($pdo, $siteId, 'warn', 'enroll_rebind',
                'Gateway erneut gekoppelt (Ersatzcode) - das vorherige Gateway kann sich mit seinem alten Schlüssel nicht mehr anmelden.',
                $now, 0, 'gateway_neu_gekoppelt');
        }
        $store->bindTokenToSite((string)$in['token'], $siteId);
        $partnerName = (string)$pdo->query('SELECT name FROM fm_partner LIMIT 1')->fetchColumn();

        return array('status' => 200, 'data' => array(
            'status'       => 'issued',
            'site'         => $deviceId,
            'name'         => (string)$site['name'],
            'partner_name' => $partnerName,
            'chain'        => $chain,
            'server_time'  => $now,
        ));
    }

    /**
     * Loest das CA-Zertifikat aus einer srv_chain (<srv>~<ca>). Oeffentlich,
     * weil settings.php dieselbe Aufloesung fuer den Bereitstellungscode
     * braucht - sie war dort nachgebaut, und zwei Fassungen derselben Regel
     * driften irgendwann auseinander (Abschluss-Review Subsystem 4).
     */
    public static function caCertFromChain(string $srvChain): string
    {
        $parts = explode('~', $srvChain);
        return isset($parts[1]) ? $parts[1] : '';
    }

    /**
     * Loest das eigene CA-Zertifikat dieses Servers aus der Konfiguration -
     * entweder direkt aus `ca_cert`, sonst aus `srv_chain`. Eine einzige
     * Stelle fuer diese Berechnung, benutzt von `handle()` und von
     * `pruefeLizenz()`, damit die beiden nicht auseinanderdriften.
     */
    private static function resolveCaCert(array $cfg): string
    {
        return isset($cfg['ca_cert']) && $cfg['ca_cert'] !== ''
            ? (string)$cfg['ca_cert']
            : self::caCertFromChain((string)$cfg['srv_chain']);
    }

    /**
     * Prueft VOR jeder Zertifikatsausstellung, ob dieser Server (anhand
     * seiner eigenen, in config.php liegenden Kette) ueberhaupt noch neue
     * Standorte anlegen darf. Rein lokal - keine Kettenverifikation gegen
     * eine fremde Wurzel, der Server prueft nur sich selbst.
     *
     * Drei getrennte Gruende, drei Fehlercodes - ein Partner soll sehen,
     * WARUM es nicht geht (Lizenz abgelaufen vs. Standortzahl voll vs.
     * Zertifikat unlesbar), nicht nur DASS es nicht geht.
     *
     * @return string '' bei Erfolg, sonst 'lizenz_unlesbar',
     *   'lizenz_abgelaufen' oder 'standortgrenze_erreicht'
     */
    public static function pruefeLizenz(array $cfg, PDO $pdo, int $now): string
    {
        $caCert = self::resolveCaCert($cfg);

        // Cert::decode() wirft bei allem, was kein wohlgeformtes Zertifikat
        // ist - eine leere, abgeschnittene oder von Hand verunstaltete
        // config.php eingeschlossen. Ungefangen kaeme das als nackter 500
        // beim Standort an, und der Betreiber suchte den Fehler beim Agent
        // statt bei sich. Ein eigener Code sagt, wo er wirklich liegt.
        try {
            $payload = Cert::decode($caCert);
        } catch (Throwable $e) {
            return 'lizenz_unlesbar';
        }

        if ($now < (int)$payload['nbf'] || $now > (int)$payload['exp']) {
            return 'lizenz_abgelaufen';
        }

        if (isset($payload['max_standorte'])) {
            $anzahl = (int)$pdo->query('SELECT COUNT(*) FROM fm_site')->fetchColumn();
            if ($anzahl >= (int)$payload['max_standorte']) {
                return 'standortgrenze_erreicht';
            }
        }

        return '';
    }
}
