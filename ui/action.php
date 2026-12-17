<?php
// Aktionen des Standort-Details: reiht einen Auftrag fuer den Agenten ein.
// Sicherheitskritischer Teil der Partner-UI - siehe Task-8-Brief.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG: kein Autoloader - jede hier benutzte Klasse wird explizit
// geladen (siehe login.php: in Subsystem 3 sind an dieser Stelle schon
// zwei Fatal Errors entstanden).
foreach (array('Config', 'Db', 'Auth', 'Session', 'Store', 'Audit', 'Rollen', 'Challenge',
               'AlarmPruefung', 'Events', 'Metrics', 'BackupStore', 'Storage', 'SchemaBild', 'Fernwartung', 'Nummern') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Chart.php';
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Site.php';

// Kein "use" - siehe login.php: alle oeffentlichen Skripte schreiben die
// Klassen voll qualifiziert, damit es an jeder Stelle gleich aussieht.

/**
 * Entscheidet ueber eine Aktion und fuehrt sie aus. Reine
 * Entscheidungsfunktion ohne header()/exit, deshalb ohne HTTP testbar -
 * gleiches Muster wie Layout::sessionOk() neben Layout::requireSession().
 *
 * Reihenfolge bindend (Task-8-Brief, Punkte 6-7 dazugekommen mit
 * Task-14-Brief/Rollen, Punkt 8 mit Subsystem-5-Task-4-Brief/Challenge):
 *  1. Sitzung - $chk kommt von Session::check() bzw. Layout::requireSession()
 *     und wird VOR jedem weiteren Schritt geprueft.
 *  2. CSRF-Merkzeichen, verglichen mit hash_equals (Timing-sicher).
 *  3. Standort muss bekannt sein.
 *  4. Auftragstyp nur aus dem Katalog (FM\Ui\Site::AUSFUEHRBAR bzw.
 *     ::GEPLANT) - der Typ kommt aus dem Request, geht aber nie ungeprueft
 *     in eine Anweisung. Ruling V14: ein Typ aus GEPLANT (im Katalog der
 *     Spec, aber ohne Handler im Agent - siehe Site::GEPLANT) meldet "noch
 *     nicht verfuegbar", statt einen Auftrag einzureihen, den kein Agent
 *     ausfuehrt.
 *  5. Audit::log VOR Store::addJob (U3): ein abstuerzender addJob() darf die
 *     Spur nicht verhindern. Audit::log() wirft nie (siehe dortiger
 *     Klassenkommentar) - genau deshalb steht es hier zuerst. Ruling V14:
 *     der Audit-Eintrag entsteht AUCH bei GEPLANT (kein addJob) - dass der
 *     Partner einen Tunnel oeffnen wollte, ist die interessantere Zeile in
 *     der Spur als ein gegluecktes Backup. Der Eintrag nennt den Standort,
 *     NIE die Tunnel-Antwort - sie ist ein Einmalwert und hat in einer lange
 *     aufbewahrten Spur nichts zu suchen (Subsystem-5-Task-4-Brief Punkt 4).
 *  6. Rollen (Spec 7.0.2): mindestens Administrator, NACH dem Audit-Eintrag - ein
 *     Versuch mit zu kleiner Rolle ist ein realer Vorgang und gehoert in die
 *     Spur, auch wenn er abgewiesen wird.
 *  7. GEPLANT meldet "noch nicht verfuegbar" statt eines Auftrags.
 *  8. Fuer einen Typ aus FM\Ui\Site::CHALLENGE_TYPEN (tunnel_open,
 *     tunnel_close): FM\Challenge::einloesen() BEVOR Store::addJob() laeuft
 *     (Subsystem-5-Task-4-Brief Punkt 3). Schlaegt das Einloesen fehl -
 *     abgelaufen, schon benutzt, fremder Standort, keine Nonce mitgeschickt
 *     - entsteht KEIN Auftrag. Sonst laege eine Antwort mit verbrauchter
 *     Challenge in der Warteschlange, die der Agent ohnehin verwirft - drei
 *     Zustellversuche fuer nichts.
 *
 * @param array $chk         Rueckgabe von Session::check()/Layout::requireSession()
 * @param array $wer         id/email/herkunft fuer Audit::log() - leer, wenn $chk
 *                            nicht ok ist (dann wird ohnehin vorher abgewiesen)
 * @param array $tunnelDaten nur fuer FM\Ui\Site::CHALLENGE_TYPEN ausgewertet:
 *                            'nonce' (string), 'ts' (int|string), 'antwort'
 *                            (string, nur tunnel_open). Der Server prueft
 *                            'antwort' NICHT inhaltlich (er hat K nicht,
 *                            Spec 4.3) - er reicht sie unveraendert in
 *                            fm_job.payload durch und vergisst sie.
 * @return array ['ok'=>bool,'code'=>string,'meldung'=>string]
 */
/**
 * Sucht einen Auftragstyp in einem Katalog und liefert den Schluessel AUS DEM
 * KATALOG zurueck - nie den uebergebenen Rohwert. Unbekannt: null.
 *
 * Der Umweg ueber array_keys() statt eines schlichten isset() ist Absicht
 * (Review-Punkt 4): Danach traegt keine Variable mehr einen Wert aus dem
 * Request, und die Regel "der Typ kommt nie aus dem Request in eine
 * Anweisung" laesst sich am Code ablesen. Beide Kataloge haben zusammen
 * sieben Eintraege - die Schleife kostet nichts.
 */
function action_katalog_typ(array $katalog, string $gesucht): ?string
{
    foreach (array_keys($katalog) as $schluessel) {
        // Beide Seiten sind Zeichenketten: PHP wandelt einen rein
        // numerischen Array-Schluessel in int um, aber kein Auftragstyp ist
        // numerisch. (string) haelt den Vergleich trotzdem typstrikt, falls
        // der Katalog spaeter einen solchen Schluessel bekommt.
        if ((string)$schluessel === $gesucht) {
            return (string)$schluessel;
        }
    }
    return null;
}

function action_ausfuehren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $typ,
    int $now,
    array $tunnelDaten = array(),
    ?int $msno = null
): array {
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return array('ok' => false, 'code' => 'sitzung', 'meldung' => 'Bitte erneut anmelden.');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return array('ok' => false, 'code' => 'csrf', 'meldung' => 'Die Sitzung ist abgelaufen - bitte die Seite neu laden.');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return array('ok' => false, 'code' => 'standort', 'meldung' => 'Unbekannter Standort.');
    }

    // Review-Punkt 4: ab hier NIE mehr $typ (der Rohwert aus dem Request)
    // verwenden, sondern den Katalogschluessel $typErlaubt. isset() vergleicht
    // Array-Schluessel zwar ohnehin exakt (kein Ausnutzen moeglich), aber die
    // Regel "der Typ kommt nie aus dem Request in eine Anweisung" soll sich
    // am Code ablesen lassen, nicht erst nach einer Ueberlegung zu PHPs
    // Schluesselvergleich. action_katalog_typ() liefert den Schluessel AUS
    // dem jeweiligen Katalog-Array zurueck, nie den durchgereichten Parameter.
    $typErlaubt = action_katalog_typ(FM\Ui\Site::AUSFUEHRBAR, $typ);
    $geplant    = false;
    if ($typErlaubt === null) {
        $typErlaubt = action_katalog_typ(FM\Ui\Site::GEPLANT, $typ);
        $geplant    = ($typErlaubt !== null);
    }
    if ($typErlaubt === null) {
        return array('ok' => false, 'code' => 'typ', 'meldung' => 'Unbekannter Auftragstyp.');
    }

    // Audit VOR dem Auftrag - siehe Funktionskommentar Punkt 5. Der
    // Audit-Eintrag haelt fest, DASS der Partner geklickt hat, unabhaengig
    // davon, ob gleich ein Auftrag entsteht (siehe Ruling V14 oben).
    FM\Audit::log($pdo, $wer, 'aktion_' . $typErlaubt, $siteId, '', $now);

    // Rollen (Spec 7.0.2, Task-14-Brief): Aktionen ausloesen verlangt
    // mindestens Administrator. Die Pruefung steht ABSICHTLICH NACH dem
    // Audit-Eintrag - ein Versuch mit einer zu niedrigen Rolle ist ein
    // realer, identifizierbarer Vorgang gegen einen bekannten Standort und
    // einen bekannten Auftragstyp und gehoert deshalb in die Spur, auch wenn
    // er abgewiesen wird ("kein Auftrag, aber ein Audit-Eintrag").
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return array('ok' => false, 'code' => 'berechtigung', 'meldung' => 'Dafür fehlt die Berechtigung.');
    }

    // Nutzerwunsch 2026-09-06: ein deaktivierter Standort nimmt keine
    // Aktionen mehr an ("sämtliche Verbindungen abgelehnt, ein- wie
    // ausgehend"). Verteidigung in der Tiefe - Sync.php/BackupInit.php
    // weisen den AGENTEN ohnehin schon ab (er koennte den Auftrag nie
    // abholen), diese Pruefung verhindert zusaetzlich, dass ueberhaupt erst
    // eine fm_job-Zeile fuer ihn entsteht. Steht NACH der Rollenpruefung wie
    // 'geplant' unten: ein Versuch mit zu niedriger Rolle bleibt an DER
    // Stelle abgewiesen, unabhaengig vom Standortstatus.
    if ($site['state'] !== 'active') {
        return array('ok' => false, 'code' => 'standort_deaktiviert', 'meldung' => 'Dieser Standort ist deaktiviert.');
    }

    if ($geplant) {
        // GEPLANT: im Katalog der Spec, aber (noch) ohne Handler im Agent -
        // ehrliche Meldung statt eines Auftrags, den kein Agent ausfuehrt.
        return array('ok' => false, 'code' => 'geplant', 'meldung' => 'Diese Aktion ist noch nicht verfügbar.');
    }

    // Fernwartung (tunnel_open, tunnel_close): Nonce einloesen, Nutzlast,
    // idem aus der Nonce - eine Stelle fuer dieses Formular und
    // fernwartung-api.php, siehe FM\Fernwartung::auftrag().
    if (isset(FM\Ui\Site::CHALLENGE_TYPEN[$typErlaubt])) {
        return FM\Fernwartung::auftrag($pdo, $store, $siteId, $typErlaubt, $tunnelDaten, $now, FM\Store::nutzerId($wer));
    }

    // Backup eines einzelnen Geraets (Popup "Backup erstellen"): 0 ist der
    // LoxBerry selbst (fm_backup.pl --msno 0), jede andere Nummer muss ein
    // Miniserver dieses Standorts sein. null = alle. Die Nummer geht als
    // einziges Feld in die Nutzlast; der Agent prueft sie noch einmal.
    // Nur backup_now traegt eine Nummer - bei jedem anderen Typ faellt sie weg.
    $payload = array();
    if ($typErlaubt === 'backup_now' && $msno !== null) {
        // Geraetenummern (seit 2026-10-06 nicht nur 0) sind ebenso gueltig.
        if ($msno < 0 || ($msno > 0 && $store->miniserverByMsno($siteId, $msno) === null
                && !FM\Nummern::istGeraet($pdo, $siteId, $msno))) {
            return array('ok' => false, 'code' => 'miniserver', 'meldung' => 'Unbekannter Miniserver.');
        }
        $payload['msno'] = $msno;
    }

    // idem NICHT aus einem frischen Zufallswert je Klick: addJob() benutzt
    // INSERT IGNORE mit UNIQUE KEY (site_id, idem) - genau das ist der
    // Schutz gegen einen ungeduldigen Doppelklick. Ein Zufallswert wuerde
    // diesen Schutz wirkungslos machen. Stattdessen Standort, Auftragstyp
    // und ein Fuenf-Minuten-Fenster: ein zweiter gleicher Klick innerhalb
    // des Fensters faellt still weg, danach ist derselbe Auftragstyp wieder
    // ausloesbar - das braucht der Partner, wenn der erste Versuch
    // scheiterte. substr(...,0,32) ist keine zufaellige Kuerzung, sondern
    // passt exakt auf die Spaltenbreite CHAR(32) von fm_job.idem (siehe
    // schema/081_grundlage.sql) - ein sha256-Hash waere mit 64 Zeichen zu lang.
    //
    // Dieses Fenster passt NICHT fuer tunnel_open/tunnel_close - siehe der
    // eigene Zweig oben, der stattdessen die Challenge-Nonce benutzt
    // (Subsystem-5-Task-4-Brief Punkt 1). Beide Begruendungen loesen
    // dasselbe Problem (Doppelklick-Schutz) mit verschiedenen Mitteln, weil
    // ping/backup_now keine Einmal-Nonce haben und tunnel_open/tunnel_close
    // eine ohnehin schon brauchen.
    //
    // Die Geraetenummer gehoert ins idem: ein Backup von Miniserver 1 und
    // gleich danach eines von Miniserver 2 sind zwei Auftraege, kein
    // Doppelklick.
    $idem = substr(hash('sha256', $siteId . '|' . $typErlaubt . '|' . intdiv($now, 300)
        . (isset($payload['msno']) ? '|ms' . $payload['msno'] : '')), 0, 32);
    if ($typErlaubt === 'backup_now' && !isset($payload['msno'])) {
        // "Alle" heisst seit es mehrere Geraete gibt: jedes Geraet sichert
        // seine Miniserver und sich selbst. Je Geraet ein Auftrag; die
        // Geraetekennung gehoert ins idem, sonst schluckte uq_idem (site_id,
        // idem) alle bis auf den ersten.
        foreach ($store->geraete($siteId) as $g) {
            $idemG = substr(hash('sha256', $siteId . '|' . $typErlaubt . '|' . intdiv($now, 300) . '|g' . $g['id']), 0, 32);
            $store->addJob($siteId, $typErlaubt, $payload, $idemG, $now, FM\Store::nutzerId($wer), (string)$g['id']);
        }
    } elseif ($typErlaubt !== 'backup_now' && $msno !== null && $msno > 0 && FM\Nummern::istGeraet($pdo, $siteId, $msno)) {
        // Aufträge an ein Gateway (Update, Ping) von der Seite eines weiteren
        // Gateways: die Nummer bestimmt das Ziel und gehoert ins idem.
        $ziel = FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
        $idemG = substr(hash('sha256', $siteId . '|' . $typErlaubt . '|' . intdiv($now, 300) . '|g' . (string)$ziel), 0, 32);
        $store->addJob($siteId, $typErlaubt, $payload, $idemG, $now, FM\Store::nutzerId($wer), $ziel);
    } else {
        $store->addJob($siteId, $typErlaubt, $payload, $idem, $now, FM\Store::nutzerId($wer));
    }

    // Neutrale Rueckmeldung: addJob() hat Rueckgabetyp void und sagt nicht,
    // ob wirklich eine neue Zeile entstanden ist (INSERT IGNORE koennte den
    // Auftrag als Dublette verschluckt haben) - "eingereiht" behauptet
    // nichts, was hier nicht geprueft wurde.
    return array('ok' => true, 'code' => '', 'meldung' => 'Auftrag eingereiht.');
}

/**
 * Stummschalten eines Standorts (Spec 7.2, Subsystem 6 Task 4; seit dem
 * Alarmmanagement in AlarmPruefung). Die Stummschaltung liegt in
 * fm_site_config (AlarmPruefung::stummSetzen()) und unterdrueckt die Mails
 * aller Regeln des Standorts; die Zustaende laufen weiter.
 *
 * Reihenfolge wie in action_ausfuehren(), aus denselben Gruenden:
 *   1. Sitzung   2. CSRF   3. Standort   4. Dauer aus dem Katalog
 *   5. Audit VOR der Wirkung   6. Rolle   7. schreiben
 *
 * Der Ablauf ist Pflicht, nicht Wahl: AlarmPruefung::stummSetzen() deckelt auf
 * STUMM_MAX_S. Ein Stummschalten ohne Ablaufdatum ist eines, das man
 * vergisst - dieselbe Ueberlegung wie beim 24-Stunden-Ablauf des Notzugangs.
 *
 * @return array ['ok'=>bool,'code'=>string,'meldung'=>string,'bis'=>int]
 */
function alarm_stumm_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $dauer,
    int $now
): array {
    $nein = function (string $code, string $meldung): array {
        return array('ok' => false, 'code' => $code, 'meldung' => $meldung, 'bis' => 0);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung', 'Bitte erneut anmelden.');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf', 'Die Sitzung ist abgelaufen - bitte die Seite neu laden.');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort', 'Unbekannter Standort.');
    }

    // Die Dauer kommt NIE als Zahl aus dem Request, sondern nur als
    // Katalogschluessel - dieselbe Regel wie bei den Auftragstypen
    // (Review-Punkt 4 zu action_ausfuehren): keine Variable traegt hinter
    // dieser Stelle noch einen Wert vom Client. Sonst koennte jemand
    // stumm=99999999999 schicken und den Deckel umgehen.
    $sekunden = FM\Ui\Site::stummDauer($dauer);
    if ($sekunden === null) {
        return $nein('dauer', 'Unbekannte Dauer.');
    }

    // Audit VOR der Wirkung und VOR der Rollenpruefung - gleiche Begruendung
    // wie bei den Aktionen: Ein Versuch mit zu niedriger Rolle ist ein
    // realer, identifizierbarer Vorgang gegen einen bekannten Standort und
    // gehoert in die Spur, auch wenn er abgewiesen wird.
    FM\Audit::log($pdo, $wer, ($sekunden === 0 ? 'alarm_stumm_aus' : 'alarm_stumm'), $siteId, $dauer, $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung', 'Dafür fehlt die Berechtigung.');
    }

    $bis = FM\AlarmPruefung::stummSetzen($pdo, $siteId, ($sekunden === 0 ? 0 : $now + $sekunden), $now);

    return array(
        'ok'      => true,
        'code'    => '',
        'meldung' => ($bis === 0 ? 'Stummschaltung aufgehoben.' : 'Stummgeschaltet.'),
        'bis'     => $bis,
    );
}

/**
 * Setzt die Aufbewahrung der Telemetrie-Historie eines Standorts
 * (Nutzerwunsch 2026-09-06, Reiter "Einstellungen", ab Rolle Administrator).
 *
 * Reihenfolge wie alarm_stumm_entscheiden()/meldung_entscheiden(), mit einer
 * zusaetzlichen Stufe: 1. Sitzung 2. CSRF 3. Standort 4. gesperrte
 * Konfiguration (config.php[FM\Metrics::CONFIG_KEY]) - VOR der
 * Rollenpruefung, dasselbe Vorrangmuster wie FM\MailConfig::locked() in
 * settings_mail_config_speichern(): eine Sperre, die eine hoehere Rolle
 * umgehen koennte, waere keine. 5. Eingabe (Tage, ganzzahlig positiv)
 * 6. Audit VOR der Wirkung 7. Rolle 8. schreiben.
 *
 * Eingabe in TAGEN, nicht Sekunden - die Oberflaeche zeigt und erfragt Tage
 * (site.php), die Umrechnung in Sekunden geschieht erst hier. Die eigentliche
 * Alles-oder-nichts-Validierung der Stufen selbst (unbekannte Stufe, nicht
 * positiv-ganzzahlige Dauer) uebernimmt FM\Metrics::retentionFor() beim
 * naechsten Lesen ohnehin schon - hier wird nur verhindert, dass ein
 * offensichtlich unbrauchbarer Wert (leer, negativ, keine Zahl) ueberhaupt
 * erst gespeichert wird.
 *
 * @return array ['ok'=>bool,'code'=>string]
 */
function retention_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $tageFein,
    string $tageGrob,
    array $cfgFallback,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }

    if (FM\Metrics::locked($cfgFallback)) {
        return $nein('gesperrt');
    }

    if (!ctype_digit($tageFein) || (int)$tageFein <= 0 || !ctype_digit($tageGrob) || (int)$tageGrob <= 0) {
        return $nein('retention_ungueltig');
    }
    // Feinaufloesung laenger als die grobe ergaebe Luecken in der Mitte;
    // Obergrenze Metrics::RETENTION_MAX_TAGE.
    if ((int)$tageFein > (int)$tageGrob) {
        return $nein('retention_reihenfolge');
    }
    if ((int)$tageGrob > FM\Metrics::RETENTION_MAX_TAGE) {
        return $nein('retention_zu_lang');
    }

    FM\Audit::log($pdo, $wer, 'retention_config', $siteId, "$tageFein/$tageGrob", $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }

    // Vorhandene Konfiguration MERGEN, nicht ersetzen - andere dort stehende
    // Schluessel (z.B. backup_erwartet, stumm_bis) bleiben unangetastet.
    $config = $store->config($siteId);
    $config['retention'] = array(
        300  => (int)$tageFein * 86400,
        3600 => (int)$tageGrob * 86400,
    );
    $store->setConfig($siteId, $config, $now);

    return array('ok' => true, 'code' => '');
}

/**
 * Setzt die Aufbewahrung der MELDUNGEN eines Standorts (Nutzerwunsch
 * 2026-09-06, Reiter "Einstellungen", ab Rolle Administrator) - eine
 * eigenstaendige Einstellung neben retention_entscheiden() (Telemetrie),
 * mit einer eigenen config.php-Sperre (FM\Events::CONFIG_KEY), unabhaengig
 * von FM\Metrics::CONFIG_KEY: eine Installation kann die eine sperren und
 * die andere weiterhin je Standort editierbar lassen.
 *
 * Reihenfolge wie retention_entscheiden(): 1. Sitzung 2. CSRF 3. Standort
 * 4. gesperrte Konfiguration - VOR der Rollenpruefung 5. Eingabe (Tage,
 * ganzzahlig positiv) 6. Audit VOR der Wirkung 7. Rolle 8. schreiben.
 *
 * @return array ['ok'=>bool,'code'=>string]
 */
function meldungen_retention_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $tage,
    array $cfgFallback,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }

    if (FM\Events::locked($cfgFallback)) {
        return $nein('gesperrt');
    }

    if (!ctype_digit($tage) || (int)$tage <= 0) {
        return $nein('retention_ungueltig');
    }

    FM\Audit::log($pdo, $wer, 'meldungen_retention_config', $siteId, $tage, $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }

    $config = $store->config($siteId);
    $config['event_retention_days'] = (int)$tage;
    $store->setConfig($siteId, $config, $now);

    return array('ok' => true, 'code' => '');
}

/**
 * Setzt die Speichergrenze eines Standorts (Nutzerwunsch: "eine Einstellung
 * pro Site, die die maximale Storage-Groesse festlegt"). Gilt fuer die
 * GESAMTE Dateiablage des Standorts (Backups heute, Projektdateien
 * kuenftig), nicht nur Backups - siehe FM\Storage-Klassenkommentar.
 *
 * Reihenfolge wie retention_entscheiden(): 1. Sitzung 2. CSRF 3. Standort
 * 4. gesperrte Konfiguration - VOR der Rollenpruefung 5. Eingabe 6. Audit
 * VOR der Wirkung 7. Rolle 8. schreiben.
 *
 * $wert leer laesst die Grenze weg (= unbegrenzt, kein Fehler) - das ist
 * die einzige Form, in der "unbegrenzt" hier vorkommt: config.php kann NUR
 * auf eine konkrete Grenze sperren, nie auf "unbegrenzt" (FM\Storage::
 * locked()), sonst gaebe es zwei verschiedene Bedeutungen von "fehlender
 * Schluessel".
 *
 * @return array ['ok'=>bool,'code'=>string]
 */
function storage_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $wert,
    string $einheit,
    array $cfgFallback,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }

    if (FM\Storage::locked($cfgFallback)) {
        return $nein('gesperrt');
    }

    $bytes = null;
    if ($wert !== '') {
        if (!is_numeric($wert) || ($einheit !== 'MB' && $einheit !== 'GB')) {
            return $nein('storage_ungueltig');
        }
        $faktor = ($einheit === 'GB') ? (1024 * 1024 * 1024) : (1024 * 1024);
        $bytes = (int)round((float)$wert * $faktor);
        if ($bytes <= 0) {
            return $nein('storage_ungueltig');
        }
    }

    FM\Audit::log($pdo, $wer, 'storage_config', $siteId, ($bytes !== null ? (string)$bytes : 'unbegrenzt'), $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }

    // Vorhandene Konfiguration MERGEN, nicht ersetzen (siehe
    // retention_entscheiden()). "unbegrenzt" heisst: der Schluessel fehlt.
    $config = $store->config($siteId);
    if ($bytes === null) {
        unset($config[FM\Storage::CONFIG_KEY]);
    } else {
        $config[FM\Storage::CONFIG_KEY] = $bytes;
    }
    $store->setConfig($siteId, $config, $now);

    // Die Grenze hat sich gerade geaendert - jetzt (nicht erst beim
    // naechsten Backup) ist der richtige Moment fuer die Schwellenpruefung:
    // eine verkleinerte Grenze kann die bestehende Belegung sofort ueber
    // 15%/5% frei druecken.
    $bsStorage = new FM\BackupStore(
        isset($cfgFallback['storage_dir']) && is_string($cfgFallback['storage_dir']) ? $cfgFallback['storage_dir'] : ''
    );
    FM\Storage::pruefeSchwellen($pdo, $bsStorage, $siteId, $config, $cfgFallback, $now);

    return array('ok' => true, 'code' => '');
}

/**
 * Quittiert/hebt die Quittierung auf/loescht eine einzelne Meldung im
 * Systemstatus-Reiter (Nutzerwunsch). Die Meldung wird ueber ihre
 * Dedup-Kennung (sev, src, msno, msg) identifiziert, nicht ueber eine
 * einzelne fm_event.id - Events::recent() fasst mehrere Stunden-Eimer zu
 * EINER angezeigten Zeile zusammen (siehe dort), und die Aktion muss ALLE
 * betreffen, sonst zaehlte ein uebersehener Eimer weiter mit bzw. bliebe
 * nach "Loeschen" sichtbar stehen.
 *
 * Reihenfolge wie action_ausfuehren()/alarm_stumm_entscheiden(), aus
 * denselben Gruenden: 1. Sitzung 2. CSRF 3. Standort 4. Aktion aus dem
 * Katalog 5. Audit VOR der Wirkung 6. Rolle 7. schreiben.
 *
 * @return array ['ok'=>bool,'code'=>string,'meldung'=>string]
 */
function meldung_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $aktion,
    string $sev,
    string $src,
    int $msno,
    string $msg,
    int $now
): array {
    $nein = function (string $code, string $meldung): array {
        return array('ok' => false, 'code' => $code, 'meldung' => $meldung);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung', 'Bitte erneut anmelden.');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf', 'Die Sitzung ist abgelaufen - bitte die Seite neu laden.');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort', 'Unbekannter Standort.');
    }

    // Katalog statt freier Aktion - dieselbe Regel wie bei Auftragstypen
    // und der Stummschalt-Dauer (Review-Punkt 4): eine unbekannte Aktion
    // geht nie in eine Anweisung.
    $katalog = array(
        'quittieren'          => 'meldung_quittiert',
        'quittierung_aufheben' => 'meldung_quittierung_aufgehoben',
        'loeschen'            => 'meldung_geloescht',
    );
    if (!isset($katalog[$aktion])) {
        return $nein('meldung_aktion', 'Unbekannte Aktion.');
    }
    if (!isset(FM\Events::VALID_SEV[$sev])) {
        return $nein('meldung_sev', 'Unbekannte Schwere.');
    }
    if ($src === '' || $msg === '') {
        return $nein('unvollstaendig', 'Die Anfrage war unvollständig - bitte erneut versuchen.');
    }

    // Audit VOR der Wirkung und VOR der Rollenpruefung - dieselbe
    // Begruendung wie bei den anderen Aktionen: ein Versuch mit zu
    // niedriger Rolle ist ein realer Vorgang und gehoert in die Spur.
    FM\Audit::log($pdo, $wer, $katalog[$aktion], $siteId, $src . '|' . $msno . '|' . $msg, $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung', 'Dafür fehlt die Berechtigung.');
    }

    switch ($aktion) {
        case 'quittieren':
            FM\Events::quittieren($pdo, $siteId, $sev, $src, $msno, $msg, true, isset($wer['id']) ? (int)$wer['id'] : null, $now);
            $text = 'Meldung quittiert.';
            break;
        case 'quittierung_aufheben':
            FM\Events::quittieren($pdo, $siteId, $sev, $src, $msno, $msg, false);
            $text = 'Quittierung aufgehoben.';
            break;
        default:
            FM\Events::loeschen($pdo, $siteId, $sev, $src, $msno, $msg);
            $text = 'Meldung gelöscht.';
            break;
    }

    return array('ok' => true, 'code' => '', 'meldung' => $text);
}

/**
 * Sammelaktion ueber mehrere Meldungen zugleich (Nutzerwunsch: "Alle
 * quittieren"/"Alle loeschen"). $liste kommt von fm.js aus den GERADE
 * SICHTBAREN Tabellenzeilen (also unter Beruecksichtigung der aktiven
 * Filter/Suche) - der Server prueft trotzdem jeden Eintrag einzeln, genau
 * wie bei der Einzel-Aktion, statt der Liste blind zu vertrauen.
 *
 * EIN Audit-Eintrag fuer den ganzen Vorgang (mit der Anzahl im Detailtext),
 * nicht einer je Meldung - sonst flutete ein einzelner Klick die Spur.
 *
 * Reihenfolge wie meldung_entscheiden(): 1. Sitzung 2. CSRF 3. Standort
 * 4. Aktion aus dem Katalog 5. Liste validieren 6. Audit VOR der Wirkung
 * 7. Rolle 8. schreiben.
 *
 * @param array $liste Rohe, unvalidierte Eintraege aus dem JSON-Feld
 *   meldung_liste: je Eintrag ['sev'=>mixed,'src'=>mixed,'msno'=>mixed,'msg'=>mixed]
 * @return array ['ok'=>bool,'code'=>string,'meldung'=>string,'anzahl'=>int]
 */
function meldung_sammel_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $aktion,
    array $liste,
    int $now
): array {
    $nein = function (string $code, string $meldung): array {
        return array('ok' => false, 'code' => $code, 'meldung' => $meldung, 'anzahl' => 0);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung', 'Bitte erneut anmelden.');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf', 'Die Sitzung ist abgelaufen - bitte die Seite neu laden.');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort', 'Unbekannter Standort.');
    }

    if ($aktion !== 'quittieren_alle' && $aktion !== 'loeschen_alle') {
        return $nein('meldung_aktion', 'Unbekannte Aktion.');
    }

    // Obergrenze gegen eine manipulierte, unnoetig grosse Liste - die
    // Tabelle selbst liefert ohnehin hoechstens Ui\Site::MELDUNGEN_LIMIT
    // Zeilen.
    if (count($liste) > 500) {
        $liste = array_slice($liste, 0, 500);
    }

    $gueltig = array();
    foreach ($liste as $eintrag) {
        if (!is_array($eintrag)) {
            continue;
        }
        $sev  = isset($eintrag['sev']) && is_string($eintrag['sev']) ? $eintrag['sev'] : '';
        $src  = isset($eintrag['src']) && is_string($eintrag['src']) ? $eintrag['src'] : '';
        $msg  = isset($eintrag['msg']) && is_string($eintrag['msg']) ? $eintrag['msg'] : '';
        $msno = isset($eintrag['msno']) && is_numeric($eintrag['msno']) ? (int)$eintrag['msno'] : -1;
        if (!isset(FM\Events::VALID_SEV[$sev]) || $src === '' || $msg === '' || $msno < 0) {
            continue;
        }
        $gueltig[] = array('sev' => $sev, 'src' => $src, 'msno' => $msno, 'msg' => $msg);
    }

    if (empty($gueltig)) {
        return $nein('meldung_leer', 'Keine Meldungen ausgewählt.');
    }

    FM\Audit::log($pdo, $wer, 'meldung_' . $aktion, $siteId, (string)count($gueltig) . ' Meldung(en)', $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung', 'Dafür fehlt die Berechtigung.');
    }

    foreach ($gueltig as $eintrag) {
        if ($aktion === 'quittieren_alle') {
            FM\Events::quittieren($pdo, $siteId, $eintrag['sev'], $eintrag['src'], $eintrag['msno'], $eintrag['msg'], true,
                isset($wer['id']) ? (int)$wer['id'] : null, $now);
        } else {
            FM\Events::loeschen($pdo, $siteId, $eintrag['sev'], $eintrag['src'], $eintrag['msno'], $eintrag['msg']);
        }
    }

    return array('ok' => true, 'code' => '', 'meldung' => '', 'anzahl' => count($gueltig));
}

/**
 * Baut das Wochentag-Feld des Cron-Strings aus einer Liste ausgewaehlter
 * Tagesnamen ('mon' .. 'sun', so liefert sie das Formular als Checkboxen) -
 * leere Auswahl heisst "jeder Tag" ('*'), wie bei einem frisch installierten
 * Standort ohne Zeitplan. Ein unbekannter Name verwirft das GANZE Feld
 * (null) statt ihn nur zu ignorieren - alles-oder-nichts wie bei
 * Metrics::pruefeRetention(), damit eine defekte Eingabe nie zu einem enger
 * als beabsichtigt gemeinten Zeitplan fuehrt.
 *
 * Die Abbildung auf die Cron-Zahlen (0 = Sonntag) folgt FM::Cron.pm auf dem
 * Client (agent/lib/FM/Cron.pm: 0..7, 0 und 7 sind beide Sonntag) - hier
 * wird ausschliesslich 0 benutzt, 7 kommt aus dieser Oberflaeche nie.
 *
 * Nutzerentscheidung 2026-09-06: NUR Wochentage, kein Tag-des-Monats/Monat-
 * Feld wie im ersten Entwurf - laengster Zyklus damit eine Woche. Tag und
 * Monat bleiben deshalb im gebauten Cron-String immer '*'.
 *
 * @param string[] $namen
 */
function backup_zeitplan_wochentagfeld(array $namen): ?string
{
    $zuordnung = array('sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6);
    if (count($namen) === 0) {
        return '*';
    }
    $zahlen = array();
    foreach ($namen as $n) {
        if (!is_string($n) || !isset($zuordnung[$n])) {
            return null;
        }
        $zahlen[$zuordnung[$n]] = true;
    }
    $liste = array_keys($zahlen);
    sort($liste, SORT_NUMERIC);
    return implode(',', $liste);
}

/**
 * Setzt Zeitplan UND Aufbewahrung der Backups eines Standorts
 * (desired.backup.cron / .keep) - Wochentage/Uhrzeit wie im LoxBerry-Core-
 * Vorbild (webfrontend/htmlauth/system/backup.cgi), aber ohne dessen
 * "Wiederholung alle N Wochen" und ohne Tag-des-Monats/Monat
 * (Nutzerentscheidung 2026-09-06): laengster moeglicher Zyklus ist damit
 * eine Woche (taeglich bis woechentlich, ueber die Wochentagsauswahl) - fuer
 * Backups der richtige Rahmen, und FM::Cron.pm auf dem Client (agent/lib/
 * FM/Cron.pm) braucht dafuer keine Aenderung: Tag und Monat stehen im
 * gebauten Cron-String immer als '*'.
 *
 * Ein manuell angestossenes Backup ("Backup jetzt erstellen" im Reiter
 * "Auftraege") braucht KEINE eigene Freigabe mehr (Nutzerentscheidung
 * 2026-09-06: die fruehere "Backup aktivieren"-Option entfaellt ersatzlos -
 * die Funktion selbst ist je Standort immer verfuegbar, nur der AUTOMATISCHE
 * Zeitplan ist an/abschaltbar). Backup::prune() (server/lib/Backup.php)
 * zaehlt manuelle und geplante Generationen ohnehin gleich - die
 * Aufbewahrungsgrenze ($keep, dort Backup::keepFor()) gilt fuer ALLE
 * Generationen eines Miniservers, unabhaengig davon, wie sie entstanden sind.
 *
 * desired ist EIN Dokument je Standort - Store::setDesired() ersetzt es
 * komplett (siehe dortigen Kommentar). Deshalb wird das bestehende desired()
 * zuerst gelesen und nur der Schluessel 'backup' darin veraendert, sonst
 * ginge z.B. 'telemetry' verloren.
 *
 * $aktiv=false loescht NUR den Cron-Schluessel (nicht auf '' setzen) -
 * fm_backup.pl prueft ohnehin "!defined || eq ''", ein geloeschter Schluessel
 * ist aber unzweideutig "kein Zeitplan gesetzt" statt eines aktiv leer
 * gespeicherten Werts. 'keep' wird UNABHAENGIG von $aktiv gesetzt - die
 * Aufbewahrung gilt auch ohne aktiven Zeitplan, weil manuelle Backups
 * jederzeit moeglich sind.
 *
 * Reihenfolge wie retention_entscheiden(): 1. Sitzung 2. CSRF 3. Standort
 * 4. Eingabe 5. Audit VOR der Wirkung 6. Rolle 7. schreiben.
 *
 * @param string[] $wochentage
 * @return array ['ok'=>bool,'code'=>string]
 */
function backup_zeitplan_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    bool $aktiv,
    string $uhrzeit,
    array $wochentage,
    string $keepRoh,
    bool $stats,
    bool $logs,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }

    // Dieselben Grenzen wie Backup::keepFor() (server/lib/Backup.php) -
    // eine Zahl ausserhalb 1..100 wuerde dort ohnehin verworfen und still
    // auf die Vorgabe (7) zurueckfallen; hier wird sie stattdessen
    // zurueckgewiesen, damit der Partner sieht, dass sein Wert nicht
    // angekommen ist.
    if (!ctype_digit($keepRoh) || (int)$keepRoh < 1 || (int)$keepRoh > 100) {
        return $nein('zeitplan_ungueltig');
    }
    $keep = (int)$keepRoh;

    $cron = '';
    if ($aktiv) {
        if (preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])\z/', $uhrzeit, $m) !== 1) {
            return $nein('zeitplan_ungueltig');
        }
        $stunde = (int)$m[1];
        $minute = (int)$m[2];

        $wFeld = backup_zeitplan_wochentagfeld($wochentage);
        if ($wFeld === null) {
            return $nein('zeitplan_ungueltig');
        }

        $cron = $minute . ' ' . $stunde . ' * * ' . $wFeld;
    }

    FM\Audit::log($pdo, $wer, 'backup_zeitplan', $siteId,
        ($cron !== '' ? $cron : 'aus') . '|keep=' . $keep . '|stats=' . ($stats ? 1 : 0) . '|logs=' . ($logs ? 1 : 0),
        $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }

    $desired = $store->desired($siteId);
    $bcfg = isset($desired['backup']) && is_array($desired['backup']) ? $desired['backup'] : array();
    if ($cron === '') {
        unset($bcfg['cron']);
    } else {
        $bcfg['cron'] = $cron;
    }
    $bcfg['keep'] = $keep;
    // Statistiken/Logdateien (Nutzerwunsch 2026-09-09): getrennt
    // entscheidbar, Vorgabe fuer beide ist AUS. 'system' ist KEINE
    // Nutzerwahl - ein Backup ohne die Systemkonfiguration waere sinnlos,
    // deshalb steht es hier fest auf 1, unabhaengig vom Formular.
    // FM::Backup::Catalog::scope_dirs() im Agenten liest genau diese Form.
    $bcfg['scope'] = array('system' => 1, 'stats' => $stats ? 1 : 0, 'logs' => $logs ? 1 : 0);
    $desired['backup'] = $bcfg;
    $store->setDesired($siteId, $desired, $now);

    return array('ok' => true, 'code' => '');
}

/**
 * Setzt/loescht den manuellen Anzeigenamen eines Miniservers (Reiter
 * "Einstellungen", Tabelle "Vorhandene Miniserver"). Ein leerer $name setzt
 * ihn zurueck auf den vom Geraet synchronisierten Namen (Store::
 * setMiniserverDisplayName()s NULLIF-Logik) - dasselbe Formular bedient
 * damit sowohl "Speichern" (Feld gefuellt) als auch den eigenen
 * "Zuruecksetzen"-Knopf im Bearbeiten-Popup (Feld dafuer per JavaScript
 * geleert, siehe fm.js initMiniserverModal()).
 *
 * Rolle: Administrator, wie der Rest des Reiters "Einstellungen"
 * (retention_entscheiden() u.a.) - eine reine Umbenennung ist keine
 * destruktive Aktion wie das Loeschen unten.
 *
 * Reihenfolge wie retention_entscheiden(): 1. Sitzung 2. CSRF 3. Standort
 * 4. Miniserver-Existenz 5. Audit VOR der Wirkung 6. Rolle 7. schreiben.
 *
 * @return array ['ok'=>bool,'code'=>string]
 */
function miniserver_umbenennen_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    int $msno,
    string $name,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }
    if ($store->miniserverByMsno($siteId, $msno) === null) {
        return $nein('miniserver');
    }

    FM\Audit::log($pdo, $wer, 'miniserver_umbenennen', $siteId, 'ms' . $msno . ': ' . $name, $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }

    $store->setMiniserverDisplayName($siteId, $msno, trim($name));

    return array('ok' => true, 'code' => '');
}

/**
 * Loescht EINEN Miniserver endgueltig - Nutzerwunsch: "es soll ausnahmslos
 * alles geloescht werden zu diesem Miniserver" (Datenbank UND Dateien,
 * dieselbe Vollstaendigkeit wie settings_standort_loeschen() beim ganzen
 * Standort). Ein noch angeschlossenes Geraet legt sich beim naechsten
 * Sammellauf automatisch wieder an (fslist/fsget zaehlt jedes Mal alle
 * lokal angebundenen Geraete) - das Loeschen-Popup in site.php weist
 * darauf ausdruecklich hin, diese Funktion selbst unterscheidet nicht
 * danach.
 *
 * Rolle: Inhaber - dieselbe Stufe wie settings_standort_loeschen(), aus
 * demselben Grund (unumkehrbar, vernichtet echte Backup-/Projektdateien).
 *
 * Reihenfolge wie miniserver_umbenennen_entscheiden(), zusaetzlich: die
 * bekannten fm_backup.name-Werte (alte, FLACH abgelegte Backups dieses
 * Miniservers) werden VOR Store::deleteMiniserver() eingesammelt - danach
 * sind die Zeilen weg, siehe settings_standort_loeschen() fuer denselben
 * Grund.
 *
 * @return array ['ok'=>bool,'code'=>string]
 */
function miniserver_loeschen_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    int $msno,
    string $backupDir,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }
    if ($store->miniserverByMsno($siteId, $msno) === null) {
        return $nein('miniserver');
    }

    $alteBackupNamen = $pdo->prepare('SELECT name FROM fm_backup WHERE site_id = ? AND msno = ?');
    $alteBackupNamen->execute(array($siteId, $msno));
    $alteDateien = $alteBackupNamen->fetchAll(PDO::FETCH_COLUMN);
    $laufendeUploads = $pdo->prepare('SELECT tmp_name FROM fm_backup_upload WHERE site_id = ? AND msno = ?');
    $laufendeUploads->execute(array($siteId, $msno));
    $alteDateien = array_merge($alteDateien, $laufendeUploads->fetchAll(PDO::FETCH_COLUMN));

    // Die Hintergrundbilder der Systemschemata DIESES Geraets. Sie liegen
    // unter dem Standort (<site>/schema/), nicht unter ms<n>/ - ein Bild soll
    // einen Geraetetausch ueberleben, derselbe Grund wie fuer msno statt
    // Seriennummer im Backup-Zweig. removeMiniserverTree() unten erwischt sie
    // deshalb NICHT; sie werden hier einzeln eingesammelt, VOR dem Loeschen
    // der Zeilen, und weiter unten entfernt.
    $schemaBilder = $pdo->prepare(
        'SELECT bild_datei FROM fm_schema WHERE site_id = ? AND msno = ? AND bild_datei IS NOT NULL'
    );
    $schemaBilder->execute(array($siteId, $msno));
    $alteSchemaBilder = $schemaBilder->fetchAll(PDO::FETCH_COLUMN);

    FM\Audit::log($pdo, $wer, 'miniserver_loeschen', $siteId, 'ms' . $msno, $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'inhaber', $pdo)) {
        return $nein('berechtigung');
    }

    $store->deleteMiniserver($siteId, $msno);

    if ($backupDir !== '') {
        $bs = new FM\BackupStore($backupDir);
        foreach ($alteDateien as $n) {
            $bs->remove((string)$n);
        }
        foreach ($alteSchemaBilder as $n) {
            FM\SchemaBild::loeschen($bs, $siteId, (string)$n);
        }
        $bs->removeMiniserverTree($siteId, $msno);
    }

    return array('ok' => true, 'code' => '');
}

/**
 * Gateway entfernen (Spec 2026-10-06-mehrere-geraete, 4.3): trennt das
 * Gateway auf $msno vom Standort, seine Miniserver bleiben ohne Gateway
 * (FM\Store::deleteDevice()). Reihenfolge wie miniserver_loeschen_
 * entscheiden(): Sitzung, CSRF, Standort, Eingabe, Audit vor der Wirkung,
 * Rolle Inhaber am Standort, schreiben. Das letzte Gateway bleibt
 * ('letztes_geraet') - dafuer gibt es "Standort loeschen".
 *
 * @return array ['ok' => bool, 'code' => string]
 */
function gateway_entfernen_entscheiden(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, int $msno, int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }
    $store = new FM\Store($pdo);
    if (empty($store->siteById($siteId))) {
        return $nein('standort');
    }
    $geraet = FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
    if ($geraet === null) {
        return $nein('unbekannt');
    }
    FM\Audit::log($pdo, $wer, 'gateway_entfernen', $siteId, $geraet, $now);
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'inhaber', $pdo)) {
        return $nein('berechtigung');
    }
    $code = $store->deleteDevice($geraet);
    return $code === '' ? array('ok' => true, 'code' => '') : $nein($code);
}

/**
 * Gateway umbenennen (Einstellungen des Standorts, Nutzerwunsch 2026-10-07):
 * setzt den Anzeigenamen, der Vorrang vor dem gemeldeten Namen hat; leer =
 * zurueck zum gemeldeten. Ab Administrator, wie bei den Miniservern.
 */
function gateway_umbenennen_entscheiden(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, int $msno, string $name, int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }
    $store = new FM\Store($pdo);
    if (empty($store->siteById($siteId))) {
        return $nein('standort');
    }
    $geraet = FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
    if ($geraet === null) {
        return $nein('unbekannt');
    }
    FM\Audit::log($pdo, $wer, 'gateway_umbenennen', $siteId, $geraet . ': ' . $name, $now);
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }
    $store->setGeraetAnzeigename($geraet, $name);
    return array('ok' => true, 'code' => '');
}

/**
 * Grenzen der Systemwerte eines Standorts (FM\Chart), Reiter "Einstellungen"
 * (Nutzerwunsch 2026-12-17; bis 1.7.3 unter der Tabelle im Reiter
 * "Systemwerte"). Nur der Inhaber. Gespeichert werden allein die eigenen
 * Grenzen: Ein leeres Feld faellt weg und folgt weiter der Vorgabe. Der Knopf
 * "Vorgabe verwenden" (chart_vorgabe=1) hebt alle eigenen Grenzen auf, egal
 * was in den Feldern steht.
 *
 * Reihenfolge wie retention_entscheiden().
 *
 * @return array ['ok' => bool, 'code' => string]
 */
function chart_grenzen_entscheiden(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, array $post, array $cfg, int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }
    if (empty((new FM\Store($pdo))->siteById($siteId))) {
        return $nein('standort');
    }
    if (FM\Chart::locked($cfg)) {
        return $nein('gesperrt');
    }
    $werte = array();
    if (!isset($post['chart_vorgabe'])) {
        foreach (FM\Chart::FELDER as $f) {
            $roh = isset($post[$f]) ? $post[$f] : '';
            $roh = is_string($roh) ? trim($roh) : 'x';
            if ($roh === '') {
                continue;
            }
            // Keine Ziffernfolge: als Text durchreichen, gueltig() lehnt ab.
            $werte[$f] = (ctype_digit($roh) && strlen($roh) <= 9) ? (int)$roh : $roh;
        }
    }
    if (!FM\Chart::gueltig($werte)) {
        return $nein('chart_grenzen_ungueltig');
    }
    FM\Audit::log($pdo, $wer, 'chart_grenzen', $siteId, (string)json_encode($werte), $now);
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'inhaber', $pdo)) {
        return $nein('berechtigung');
    }
    FM\Chart::standortSetzen($pdo, $siteId, $werte, $now);
    return array('ok' => true, 'code' => '');
}

if (!defined('FM_ACTION_TESTMODUS')) {
    // Nur POST - eine Aktion darf nicht durch das blosse Aufrufen einer URL
    // entstehen, sonst loest ein Bild-Tag auf einer fremden Seite einen
    // Auftrag aus.
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit;
    }

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    // Regel 1: Sitzung zuerst, bevor irgendetwas anderes geschieht.
    // requireSession() leitet bei fehlender/ausstehender Sitzung selbst um
    // und beendet das Skript.
    $chk = FM\Ui\Layout::requireSession($pdo);

    $now    = time();
    $sid    = FM\Ui\Layout::sid();
    $siteId = isset($_POST['site']) ? (string)$_POST['site'] : '';
    $typ    = isset($_POST['typ']) ? (string)$_POST['typ'] : '';
    $csrf   = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';
    // Nur fuer meldung_aktion ausgewertet (siehe meldung_entscheiden()).
    $meldungAktion = isset($_POST['meldung_aktion']) ? (string)$_POST['meldung_aktion'] : '';
    $meldungSev    = isset($_POST['meldung_sev']) ? (string)$_POST['meldung_sev'] : '';
    $meldungSrc    = isset($_POST['meldung_src']) ? (string)$_POST['meldung_src'] : '';
    $meldungMsno   = isset($_POST['meldung_msno']) && is_numeric($_POST['meldung_msno']) ? (int)$_POST['meldung_msno'] : 0;
    $meldungMsg    = isset($_POST['meldung_msg']) ? (string)$_POST['meldung_msg'] : '';
    // Nur gesetzt, wenn eine Meldungs-Aktion aus miniserver.php's gefiltertem
    // Systemstatus-Reiter kam (FM\Ui\Meldungen::aktionFormular()/rendern()) -
    // ohne diese beiden Felder bleibt es beim Vorgabe-Rueckweg auf site.php.
    $rueckseite    = isset($_POST['rueckseite']) ? (string)$_POST['rueckseite'] : '';
    $rueckMsno     = isset($_POST['msno']) && is_numeric($_POST['msno']) ? (int)$_POST['msno'] : 0;
    // Nur fuer backup_now (Popup "Backup erstellen"): leer = alle Geraete,
    // sonst eine Geraetenummer (0 = der LoxBerry), gepruefte in
    // action_ausfuehren().
    $backupMsno = isset($_POST['backup_msno']) && is_string($_POST['backup_msno']) && ctype_digit($_POST['backup_msno'])
        ? (int)$_POST['backup_msno'] : null;
    // Nur fuer retention_speichern ausgewertet (siehe retention_entscheiden()).
    $retentionSpeichern = isset($_POST['aktion']) && $_POST['aktion'] === 'retention_speichern';
    $retentionTageFein  = isset($_POST['retention_tage_fein']) ? (string)$_POST['retention_tage_fein'] : '';
    $retentionTageGrob  = isset($_POST['retention_tage_grob']) ? (string)$_POST['retention_tage_grob'] : '';
    // Nur fuer meldungen_retention_speichern ausgewertet (siehe
    // meldungen_retention_entscheiden()) - eigene Aktion, eigene Sperre
    // (FM\Events::CONFIG_KEY), unabhaengig von retention_speichern oben.
    $meldungenRetentionSpeichern = isset($_POST['aktion']) && $_POST['aktion'] === 'meldungen_retention_speichern';
    $meldungenRetentionTage      = isset($_POST['meldungen_retention_tage']) ? (string)$_POST['meldungen_retention_tage'] : '';
    // Nur fuer storage_speichern ausgewertet (siehe storage_entscheiden()).
    $storageSpeichern = isset($_POST['aktion']) && $_POST['aktion'] === 'storage_speichern';
    $storageWert       = isset($_POST['storage_wert']) ? (string)$_POST['storage_wert'] : '';
    $storageEinheit    = isset($_POST['storage_einheit']) ? (string)$_POST['storage_einheit'] : '';
    // Nur fuer backup_zeitplan_speichern ausgewertet (siehe
    // backup_zeitplan_entscheiden()). array_filter mit 'is_string' statt
    // einer blossen Typumwandlung: ein manipuliertes Formular koennte
    // zeitplan_wochentag[] als verschachteltes Array schicken statt als
    // Liste von Strings - is_string() faellt so still auf "nicht
    // ausgewaehlt" zurueck, statt einen TypeError weiter unten auszuloesen.
    $backupZeitplanSpeichern = isset($_POST['aktion']) && $_POST['aktion'] === 'backup_zeitplan_speichern';
    $backupZeitplanAktiv     = isset($_POST['zeitplan_aktiv']) && $_POST['zeitplan_aktiv'] === '1';
    $backupZeitplanUhrzeit   = isset($_POST['zeitplan_uhrzeit']) ? (string)$_POST['zeitplan_uhrzeit'] : '';
    $backupZeitplanWochentage = isset($_POST['zeitplan_wochentag']) && is_array($_POST['zeitplan_wochentag'])
        ? array_values(array_filter($_POST['zeitplan_wochentag'], 'is_string')) : array();
    $backupZeitplanKeep = isset($_POST['zeitplan_keep']) ? (string)$_POST['zeitplan_keep'] : '';
    // Statistiken/Logdateien (Nutzerwunsch 2026-09-09): getrennt entscheidbar,
    // Vorgabe beider ist AUS (dieselbe Vorgabe wie FM\Backup\Catalog::
    // DEFAULT_SCOPE im Agenten) - vom Backup ausdruecklich ausgenommen,
    // seit sie 2026-08 wegen ihrer Groesse dort herausflogen.
    $backupZeitplanStats = isset($_POST['zeitplan_stats']) && $_POST['zeitplan_stats'] === '1';
    $backupZeitplanLogs  = isset($_POST['zeitplan_logs']) && $_POST['zeitplan_logs'] === '1';
    // Nur fuer miniserver_umbenennen/miniserver_loeschen ausgewertet (Reiter
    // "Einstellungen", Tabelle "Vorhandene Miniserver") - dieselbe
    // Miniservernummer wie $rueckMsno oben, ueber dasselbe Feld 'msno'.
    $miniserverUmbenennen = isset($_POST['aktion']) && $_POST['aktion'] === 'miniserver_umbenennen';
    $miniserverLoeschen   = isset($_POST['aktion']) && $_POST['aktion'] === 'miniserver_loeschen';
    $gatewayEntfernen     = isset($_POST['aktion']) && $_POST['aktion'] === 'gateway_entfernen';
    $gatewayUmbenennen    = isset($_POST['aktion']) && $_POST['aktion'] === 'gateway_umbenennen';
    $miniserverName = isset($_POST['name']) ? (string)$_POST['name'] : '';
    // Nur fuer die Sammelaktionen (quittieren_alle/loeschen_alle) ausgewertet
    // - fm.js liefert hier ein JSON-Feld statt einzelner Werte, siehe
    // meldung_sammel_entscheiden(). Ungueltiges JSON wird zu einer leeren
    // Liste (dieselbe Behandlung wie "keine Meldungen ausgewaehlt"), nicht
    // zu einem Fatal Error.
    $meldungListeRaw = isset($_POST['meldung_liste']) ? (string)$_POST['meldung_liste'] : '';
    $meldungListe = array();
    if ($meldungListeRaw !== '') {
        $dekodiert = json_decode($meldungListeRaw, true);
        if (is_array($dekodiert)) {
            $meldungListe = $dekodiert;
        }
    }
    // Nur fuer tunnel_open/tunnel_close ausgewertet (FM\Ui\Site::CHALLENGE_TYPEN,
    // siehe action_ausfuehren()) - fuer jede andere Aktion bleiben diese drei
    // Felder unbenutzt, auch wenn sie im Request staenden.
    $tunnelDaten = array(
        'nonce'   => isset($_POST['nonce']) ? (string)$_POST['nonce'] : '',
        'ts'      => isset($_POST['ts']) ? (string)$_POST['ts'] : '',
        'antwort' => isset($_POST['antwort']) ? (string)$_POST['antwort'] : '',
    );

    $user     = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $wer = array(
        'id'          => (int)$chk['user_id'],
        'email'       => isset($user['email']) ? (string)$user['email'] : '',
        'herkunft'    => $herkunft,
        'rolle'       => isset($user['rolle']) ? (string)$user['rolle'] : '',
        'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global',
    );

    // Zwei Wege durch dasselbe Skript, unterschieden am Feld 'stumm'.
    // Getrennte Entscheidungsfunktionen, kein gemeinsamer Katalog: Das
    // Stummschalten reiht keinen Auftrag ein, braucht keine Challenge und hat
    // eine eigene Wirkung - es in action_ausfuehren() zu falten hiesse, zwei
    // Dinge in eine Funktion zu legen, deren Zweige nichts teilen ausser den
    // ersten drei Pruefungen.
    $stumm = isset($_POST['stumm']) ? (string)$_POST['stumm'] : '';
    $zielTab = '';
    $anzahl  = 0;
    if ($meldungAktion === 'quittieren_alle' || $meldungAktion === 'loeschen_alle') {
        $ergebnis = meldung_sammel_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId,
            $meldungAktion, $meldungListe, $now
        );
        $erfolgCode = 'meldung_' . $meldungAktion;
        $anzahl     = $ergebnis['anzahl'];
        $zielTab    = 'meldungen';
    } elseif ($meldungAktion !== '') {
        $ergebnis = meldung_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId,
            $meldungAktion, $meldungSev, $meldungSrc, $meldungMsno, $meldungMsg, $now
        );
        $erfolgCode = 'meldung_' . $meldungAktion;
        // Die Aktion lebt ausschliesslich im Systemstatus-Reiter - ohne
        // diesen Parameter fiele der Redirect auf die Uebersicht zurueck
        // (Nutzerwunsch aus der Tab-Persistenz-Aenderung: ein Klick soll
        // nicht den Reiter verlieren).
        $zielTab = 'meldungen';
    } elseif ($stumm !== '') {
        $ergebnis = alarm_stumm_entscheiden($pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $stumm, $now);
        // Eigener Erfolgs-Code, weil site_msg_banner() sonst "Auftrag
        // eingereiht" meldet - es wurde aber keiner eingereiht. Der Code
        // steht HIER und nicht in der Entscheidungsfunktion, damit deren
        // Zusicherung "code ist leer bei Erfolg" gilt wie bei
        // action_ausfuehren().
        $erfolgCode = ($ergebnis['bis'] === 0) ? 'stumm_aus' : 'stumm_an';
        // Das Popup "Alarme stummschalten" lebt im Reiter Alarmmanagement.
        $zielTab    = 'alarme';
    } elseif ($retentionSpeichern) {
        $ergebnis = retention_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId,
            $retentionTageFein, $retentionTageGrob, $cfg, $now
        );
        $erfolgCode = 'retention_gespeichert';
        $zielTab    = 'einstellungen';
    } elseif ($meldungenRetentionSpeichern) {
        $ergebnis = meldungen_retention_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId,
            $meldungenRetentionTage, $cfg, $now
        );
        $erfolgCode = 'meldungen_retention_gespeichert';
        $zielTab    = 'einstellungen';
    } elseif (isset($_POST['aktion']) && $_POST['aktion'] === 'chart_grenzen_speichern') {
        $ergebnis = chart_grenzen_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $_POST, $cfg, $now
        );
        $erfolgCode = 'chart_grenzen_gespeichert';
        $zielTab    = 'einstellungen';
    } elseif ($storageSpeichern) {
        $ergebnis = storage_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId,
            $storageWert, $storageEinheit, $cfg, $now
        );
        $erfolgCode = 'storage_gespeichert';
        $zielTab    = 'einstellungen';
    } elseif ($backupZeitplanSpeichern) {
        $ergebnis = backup_zeitplan_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $backupZeitplanAktiv,
            $backupZeitplanUhrzeit, $backupZeitplanWochentage, $backupZeitplanKeep,
            $backupZeitplanStats, $backupZeitplanLogs, $now
        );
        $erfolgCode = 'backup_zeitplan_gespeichert';
        $zielTab    = 'einstellungen';
    } elseif ($miniserverUmbenennen) {
        $ergebnis = miniserver_umbenennen_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $rueckMsno, $miniserverName, $now
        );
        $erfolgCode = 'miniserver_umbenannt';
        $zielTab    = 'einstellungen';
    } elseif ($miniserverLoeschen) {
        $ergebnis = miniserver_loeschen_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $rueckMsno,
            isset($cfg['storage_dir']) ? (string)$cfg['storage_dir'] : '', $now
        );
        $erfolgCode = 'miniserver_geloescht';
        $zielTab    = 'einstellungen';
    } elseif ($gatewayEntfernen) {
        // Zurueck in die Einstellungen des Standorts, dort steht die Tabelle
        // "Vorhandene Gateways".
        $ergebnis = gateway_entfernen_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $rueckMsno, $now
        );
        $erfolgCode = 'gateway_entfernt';
        $zielTab    = 'einstellungen';
    } elseif ($gatewayUmbenennen) {
        $ergebnis = gateway_umbenennen_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $rueckMsno, $miniserverName, $now
        );
        $erfolgCode = 'gateway_umbenannt';
        $zielTab    = 'einstellungen';
    } else {
        $ergebnis   = action_ausfuehren($pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $typ, $now, $tunnelDaten, $backupMsno);
        $erfolgCode = 'ok';
        // Zurueck in den Reiter, in dem der Button steht: "Backup erstellen"
        // im Reiter Backups, "Lebenszeichen anfordern" im Reiter Auftraege.
        // Reiner Navigationswert aus festen Zeichenketten, nie der Rohwert.
        $zielTab    = $typ === 'backup_now' ? 'backups' : ($typ === 'ping' ? 'auftraege' : '');
    }

    $msgCode = ($ergebnis['code'] !== '' ? $ergebnis['code'] : $erfolgCode);

    // Zurueck auf miniserver.php's Systemstatus-Reiter, wenn die Aktion von
    // dort kam (rueckseite=miniserver, siehe oben) - nur bei einer
    // Meldungs-Aktion moeglich ($meldungAktion !== ''), jede andere Aktion
    // (Auftraege, Einstellungen, ...) kennt diese beiden Felder nicht und
    // faellt auf den bisherigen Rueckweg zurueck.
    // Ergebniscode (und bei einer Sammelaktion die Anzahl) gehen seit
    // Nutzerwunsch nicht mehr als ?msg=/?n=... in die Adresse (Klartext in
    // URL, Browserverlauf, Server-Log) - stattdessen ueber denselben
    // kurzlebigen Sitzungs-Flash wie das "Mein Konto"-Popup, gelesen und
    // sofort geloescht von FM\Ui\Layout::flashLesen() beim naechsten
    // Aufruf. Die Adresse bleibt reine Navigation (id/site/msno/tab).
    $bannerFlash = array('banner_msg' => $msgCode);
    // Nur bei Erfolg einer Sammelaktion gesetzt (siehe site.php:
    // site_msg_banner() nennt darueber die tatsaechliche Anzahl).
    if ($anzahl > 0 && $ergebnis['code'] === '') {
        $bannerFlash['banner_n'] = $anzahl;
    }
    FM\Session::setFlash($pdo, $sid, $bannerFlash);

    // Ebenso "Backup erstellen" aus dem Reiter Backup einer Miniserver-Seite.
    if (($meldungAktion !== '' || $typ === 'backup_now') && $rueckseite === 'miniserver') {
        $redirect = array(
            'site' => $siteId,
            'msno' => $rueckMsno,
            'tab'  => $meldungAktion !== '' ? 'systemstatus' : 'backup',
        );
        header('Location: miniserver.php?' . http_build_query($redirect));
        exit;
    }

    $redirect = array('id' => $siteId);
    if ($zielTab !== '') {
        $redirect['tab'] = $zielTab;
    }
    header('Location: site.php?' . http_build_query($redirect));
    exit;
}
