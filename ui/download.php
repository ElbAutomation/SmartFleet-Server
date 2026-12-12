<?php
// Backup-Download: liefert eine Datei aus der Ablage nur nach gueltiger
// Sitzung aus, und nur wenn die angeforderte Kennung wirklich in fm_backup
// steht. Sicherheitskritischer Teil der Partner-UI - siehe Task-9-Brief.
//
// Genau dieser Endpunkt war der Grund, warum es ihn in Subsystem 3 noch
// nicht gab: die Ablage enthaelt die vollstaendige Konfiguration jedes
// Standorts samt recovery.key (Spec 6.5, "ein Ziel von hohem Wert"). Drei
// Schutzmassnahmen greifen ineinander - .htaccess auf dem Verzeichnis,
// zufaellige Dateinamen (BackupStore::newName()) und diese Sitzungspruefung.
// Faellt eine davon aus, sollen die anderen beiden noch tragen; darum
// prueft dieses Skript die Sitzung SELBST und nimmt den Dateinamen NIE aus
// dem Request entgegen, sondern immer aus der Datenbank.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG: kein Autoloader - jede hier benutzte Klasse wird explizit
// geladen (siehe login.php: in Subsystem 3 sind an dieser Stelle schon zwei
// Fatal Errors entstanden, die kein Test fand, weil die Testlaeufer
// ohnehin alles laden).
foreach (array('Config', 'Db', 'Auth', 'Session', 'Audit', 'BackupStore', 'Rollen', 'Backup') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

// Kein "use" - siehe login.php: alle oeffentlichen Skripte schreiben die
// Klassen voll qualifiziert, damit es an jeder Stelle gleich aussieht.

/**
 * Baut aus einem Standortnamen und einem Zeitstempel einen sprechenden
 * Dateinamen fuer den Content-Disposition-Header. Der Name in der Ablage
 * selbst ist eine Zufallszeichenkette (Absicht, Spec 6.5) - der Partner
 * braucht trotzdem etwas Lesbares, und das wird aus Datenbankfeldern
 * zusammengesetzt, nie aus dem Request uebernommen.
 *
 * Anfuehrungszeichen, Semikolon (trennt Content-Disposition-Parameter) und
 * Rueckwaertsschraegstrich wuerden den Header verlassen bzw. verwirren,
 * CR/LF sind eine Response-Splitting-Luecke - alle fuenf kommen zuerst weg,
 * danach saemtliche uebrigen Steuerzeichen. Gilt fuer BEIDE Formen des
 * Headers (filename= und filename*=, siehe download_dateiname_ascii()) -
 * rawurlencode() faengt es fuer filename*= zusaetzlich ab, aber die
 * Bereinigung selbst soll fuer beide identisch sein, nicht nur "irgendwie
 * durch die Kodierung entschaerft".
 */
function download_dateiname(string $standort, int $ts, string $endung): string
{
    $ohneKritisch = str_replace(array("\r", "\n", '"', ';', '\\'), '', $standort);
    $sauber = preg_replace('/[\x00-\x1F\x7F]/', '', $ohneKritisch);
    if ($sauber === null) {
        $sauber = '';
    }
    $sauber = trim($sauber);
    if ($sauber === '') {
        $sauber = 'standort';
    }
    return $sauber . '_' . gmdate('Ymd-His', $ts) . '.' . $endung;
}

/**
 * ASCII-Rueckfallebene fuer Content-Disposition (RFC 6266): Browser, die
 * filename*= nicht auswerten, fallen auf filename= zurueck - rohes UTF-8
 * darin zeigt sich dort als Mojibake ("MÃ¼ller"), nicht als "Müller". Die
 * haeufigen deutschen Sonderzeichen werden transliteriert, alles danach
 * noch jenseits von ASCII wird ersetzt statt roh durchgelassen.
 *
 * $name kommt bereits aus download_dateiname() und ist damit schon von
 * Anfuehrungszeichen/Semikolon/Rueckwaertsschraegstrich/CR/LF befreit -
 * diese Funktion muss sich nur noch um Nicht-ASCII kuemmern.
 */
function download_dateiname_ascii(string $name): string
{
    $ersatz = array(
        'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue',
        'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue',
        'ß' => 'ss',
    );
    $t = strtr($name, $ersatz);
    // /u behandelt den Rest als UTF-8-Codepunkte, damit ein einzelnes
    // Nicht-ASCII-Zeichen genau ein "_" ergibt statt eines je Byte. Ist die
    // Zeichenkette kein gueltiges UTF-8 (z.B. ein verstuemmelter
    // Standortname), liefert preg_replace() mit /u null - dann faellt die
    // Funktion auf die bytebasierte Variante zurueck. Die produziert zwar
    // mehr "_" je Zeichen, aber sie scheitert nie.
    $mitU = preg_replace('/[^\x20-\x7E]/u', '_', $t);
    $t = ($mitU !== null) ? $mitU : preg_replace('/[^\x20-\x7E]/', '_', $t);
    if ($t === null) {
        $t = '';
    }
    $t = trim($t);
    if ($t === '') {
        $t = 'standort';
    }
    return $t;
}

/**
 * Entscheidet, ob und WAS ausgeliefert werden darf, und traegt bei Erfolg
 * den Audit-Eintrag ein. Reine Entscheidungsfunktion ohne header()/exit und
 * ohne den eigentlichen Dateitransfer, deshalb ohne HTTP testbar - gleiches
 * Muster wie action_ausfuehren() in action.php.
 *
 * Reihenfolge bindend (Task-9-Brief):
 *  1. Sitzung - ohne gueltige Sitzung sofort ablehnen, bevor irgendetwas
 *     aus fm_backup gelesen wird.
 *  2. Die angeforderte Kennung gegen fm_backup pruefen. Der Ablage-Dateiname
 *     kommt AUSSCHLIESSLICH aus dieser Zeile, nie aus dem Parameter $id
 *     hinaus und nie aus $_GET. Eine Zeile ohne zugehoerige Datei in der
 *     Ablage (z.B. nach manuellem Aufraeumen) zaehlt wie eine unbekannte
 *     Kennung - von aussen ist das nicht zu unterscheiden.
 *  3. Audit::log mit Standort und Backup-Kennung - VOR der eigentlichen
 *     Auslieferung (Task-8-Muster/Regel U3): Audit::log() wirft nie, ein
 *     abstuerzendes Streaming darf die Spur nicht verhindern.
 *  4. BackupStore::stream() ruft der Aufrufer selbst auf, ausserhalb dieser
 *     Funktion - das schreibt direkt in die Ausgabe und laesst sich in
 *     einem CLI-Testlaeufer schlecht pruefen.
 *
 * @return array ['ok'=>bool,'code'=>string,'site_id'=>string,
 *                'backup_name'=>string,'dateiname'=>string,'pfad'=>string]
 */
/**
 * $pruefsumme (Nutzerwunsch 2026-09-08: eine .sha256-Datei zum Backup
 * anbieten, wie bei ueblichen Downloadseiten - siehe download_pruefsummeDatei())
 * unterscheidet nur den Audit-Eintrag ('download' vs. 'download_pruefsumme')
 * und ob die Ablagedatei selbst vorhanden sein muss: eine Pruefsumme ohne
 * zugehoerige Datei waere nutzlos, deshalb gilt dieselbe "unbekannt"-Regel
 * fuer beide Faelle.
 */
function download_entscheiden(PDO $pdo, FM\BackupStore $bs, array $chk, array $wer, int $id, int $now, bool $pruefsumme = false, ?string $k = null): array
{
    $leer = array('ok' => false, 'code' => '', 'site_id' => '', 'backup_name' => '', 'dateiname' => '', 'pfad' => '', 'sha256' => '',
                  'versiegelt' => false, 'k' => '', 'kopf_klar' => '', 'sha256_klar' => '');

    if (!FM\Ui\Layout::sessionOk($chk)) {
        $leer['code'] = 'sitzung';
        return $leer;
    }

    $st = $pdo->prepare(
        'SELECT b.site_id AS site_id, b.name AS backup_name, b.ts AS ts, b.sha256 AS sha256, '
        . 'b.loxname AS loxname, b.schluessel_tresor AS schluessel_tresor, b.kopf AS kopf, b.sha256_klar AS sha256_klar, '
        . 's.name AS site_name '
        . 'FROM fm_backup b LEFT JOIN fm_site s ON s.id = b.site_id '
        . 'WHERE b.id = ?'
    );
    $st->execute(array($id));
    $row = $st->fetch();
    if (!$row) {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    $backupName = (string)$row['backup_name'];
    $pfad = $bs->path($backupName);
    if ($pfad === '' || !is_file($pfad)) {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    $siteId = (string)$row['site_id'];
    $siteName = ($row['site_name'] !== null && $row['site_name'] !== '')
        ? (string)$row['site_name']
        : $siteId;

    // Rollen (Spec 7.0.2, Task-14-Brief): ein Backup enthaelt die
    // vollstaendige Konfiguration samt recovery.key - der Herunterladen-
    // Schnitt zwischen Betrachter und Betrachter Plus ist der
    // wichtigste der ganzen Rollentabelle. Geprueft wird ERST NACHDEM die
    // Kennung als echt erkannt wurde (sonst liesse sich ueber den
    // Antwortcode zwischen "unbekannt" und "bekannt, aber verboten"
    // unterscheiden - beides bleibt fuer den Aufrufer ein Fehlschlag ohne
    // Byte im Rumpf), aber VOR dem Audit-Eintrag fuer einen erfolgreichen
    // Download: ein abgewiesener Versuch soll nicht wie ein ausgelieferter
    // Download in der Spur stehen. Gilt gleichermassen fuer die reine
    // Pruefsumme - sie verraet, DASS und mit welchem Hash ein Backup
    // existiert, dieselbe Rolle wie beim Inhalt selbst.
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'betrachter_backup', $pdo)) {
        $leer['code'] = 'berechtigung';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, $pruefsumme ? 'download_pruefsumme' : 'download', $siteId, $backupName, $now);

    // loxname (Nutzerwunsch 2026-09-09): der vom Agenten gebaute, Loxone-
    // kompatible Dateiname - Loxone Config erkennt ein entpacktes Backup nur,
    // wenn es genau so heisst wie beim LoxBerry-eigenen Backup-Plugin. Fehlt
    // er (aeltere Firmware ohne die noetigen API-Endpunkte, siehe
    // FM::Miniserver::loxname()), faellt es auf das bisherige, standortname-
    // basierte Schema zurueck - fuer jedes Backup, das vor dieser Aenderung
    // entstand, ist das ohnehin der einzige verfuegbare Name.
    $loxname = (isset($row['loxname']) && is_string($row['loxname']) && $row['loxname'] !== '')
        ? $row['loxname'] : '';
    // Die Endung folgt der TATSAECHLICH gespeicherten Datei - seit der
    // Umstellung von zip auf 7z (2026-09-18) enden neue Backups auf .7z,
    // aeltere bestehende weiterhin auf .zip (keine Zwangsmigration).
    $endung = pathinfo($backupName, PATHINFO_EXTENSION);
    if ($endung === '') {
        $endung = 'zip';
    }
    $dateiname = ($loxname !== '') ? ($loxname . '.' . $endung) : download_dateiname($siteName, (int)$row['ts'], $endung);

    // Versiegelt fuer den Tresor (Spec 2026-10-21-backup-tresor, 5): den
    // Dateischluessel gibt der Browser frei, nachdem er den Tresor mit dem
    // Masterpasswort geoeffnet hat. Die Pruefsumme des 7z kennt der Server
    // erst nach dem ersten Entschluesseln; bis dahin braucht auch sie K.
    $versiegelt = isset($row['schluessel_tresor']) && $row['schluessel_tresor'] !== null && $row['schluessel_tresor'] !== '';
    $klarSha = $versiegelt && isset($row['sha256_klar']) && is_string($row['sha256_klar']) ? $row['sha256_klar'] : '';
    $kopfKlar = '';
    if ($versiegelt && !($pruefsumme && $klarSha !== '')) {
        if ($k === null) {
            $leer['code'] = 'schluessel';
            return $leer;
        }
        $kopfKlar = FM\Backup::kopfOeffnen((string)$row['kopf'], $pfad, $k);
        if ($kopfKlar === null || !FM\Chiffrat::schluesselPasst($pfad, $k)) {
            $leer['code'] = 'schluessel_falsch';
            return $leer;
        }
    }

    return array(
        'ok'          => true,
        'code'        => '',
        'site_id'     => $siteId,
        'backup_name' => $backupName,
        'dateiname'   => $dateiname,
        'pfad'        => $pfad,
        'sha256'      => $versiegelt ? $klarSha : (string)$row['sha256'],
        'versiegelt'  => $versiegelt,
        'k'           => $versiegelt && $k !== null ? $k : '',
        'kopf_klar'   => (string)$kopfKlar,
        'sha256_klar' => $klarSha,
        'id'          => $id,
    );
}

/**
 * Inhalt der .sha256-Datei - dasselbe Format wie `sha256sum` erzeugt
 * (Hash, zwei Leerzeichen, Dateiname), damit sich der Download direkt mit
 * `sha256sum -c` gegenpruefen laesst. Vorbild (Nutzerwunsch): die .sha256-
 * Begleitdatei, wie sie z.B. Apache OpenOffice neben seinem Installer
 * anbietet.
 */
function download_pruefsummeDatei(string $sha256, string $dateiname): string
{
    return $sha256 . '  ' . $dateiname . "\n";
}

if (!defined('FM_DOWNLOAD_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $sid = FM\Ui\Layout::sid();
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);

    // Regel 1: Sitzung zuerst - sofort 401, BEVOR irgendetwas gelesen wird.
    // Bewusst KEIN Layout::requireSession(): das leitet auf login.php um,
    // und ein Browser, der der Umleitung folgt, laedt die Anmeldeseite als
    // vermeintliches ZIP herunter (Task-9-Brief). Ausserdem gar kein
    // Antwortkoerper - keine Information, die ein Angreifer auswerten
    // koennte.
    if (!FM\Ui\Layout::sessionOk($chk)) {
        http_response_code(401);
        exit;
    }

    // Versiegeltes Backup: POST mit CSRF und dem vom Browser freigegebenen
    // Dateischluessel k (nie in der URL), wie projekt-download.php.
    // Altbestand weiter per GET.
    $post = isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
    $ein = $post ? $_POST : $_GET;
    $k = null;
    if ($post) {
        $csrf = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';
        if (!FM\Ui\Layout::csrfGleich(FM\Ui\Layout::csrfToken($sid), $csrf)) {
            http_response_code(403);
            exit;
        }
        try {
            $kRoh = FM\B64::decode(isset($_POST['k']) ? (string)$_POST['k'] : '');
        } catch (\Throwable $e) {
            $kRoh = '';
        }
        $k = strlen($kRoh) === FM\Chiffrat::SCHLUESSEL ? $kRoh : '';
    }
    $id = isset($ein['id']) ? (int)$ein['id'] : 0;
    // Nutzerwunsch 2026-09-08: eine .sha256-Datei zum Backup anbieten, wie
    // bei ueblichen Downloadseiten - sha256=1 bleibt derselbe Endpunkt,
    // dieselbe Sitzungs-/Rollenpruefung, nur die Auslieferung am Ende
    // unterscheidet sich.
    $pruefsumme = isset($ein['sha256']) && $ein['sha256'] === '1';

    $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $wer = array(
        'id'          => (int)$chk['user_id'],
        'email'       => isset($user['email']) ? (string)$user['email'] : '',
        'herkunft'    => $herkunft,
        'rolle'       => isset($user['rolle']) ? (string)$user['rolle'] : '',
        'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global',
    );

    if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
        http_response_code(500);
        exit;
    }
    $bs = new FM\BackupStore($cfg['storage_dir']);

    $ergebnis = download_entscheiden($pdo, $bs, $chk, $wer, $id, $now, $pruefsumme, $k);
    if (!$ergebnis['ok']) {
        // 'sitzung' ist an dieser Stelle heute unerreichbar (die Sitzung
        // wurde oben schon geprueft) - aber die Zuordnung muss trotzdem
        // stimmen, sonst wird aus einer harmlosen Umstellung der Reihenfolge
        // eine falsche Antwort: eine fehlende Sitzung ist 401, keine 404.
        // 'berechtigung' (Rollen, Task-14-Brief): angemeldet, aber ohne
        // mindestens betrachter_backup - das ist 403, nicht 404 (die
        // Kennung IST bekannt, nur nicht fuer diesen Nutzer freigegeben).
        $code = 404;
        if ($ergebnis['code'] === 'sitzung') {
            $code = 401;
        } elseif ($ergebnis['code'] === 'berechtigung') {
            $code = 403;
        } elseif ($ergebnis['code'] === 'schluessel' || $ergebnis['code'] === 'schluessel_falsch') {
            // Das Popup liest den Code und meldet "Masterpasswort pruefen".
            $code = 409;
        }
        http_response_code($code);
        exit;
    }

    // Die Pruefsumme ist eine einzelne kurze Zeile - keine der Vorkehrungen
    // fuer die (potenziell grosse) ZIP-Datei weiter unten ist hier noetig
    // (Pufferung, Streaming in 64-KB-Haeppchen). Eigener, kurzer Pfad statt
    // ihn in die ZIP-Auslieferung zu verschachteln.
    if ($pruefsumme) {
        // Versiegelt und noch nie entschluesselt: einmal durchrechnen und
        // merken, die naechste Anfrage braucht K dann nicht mehr.
        if ($ergebnis['versiegelt'] && $ergebnis['sha256'] === '') {
            @set_time_limit(0);
            $h = FM\Backup::klartextAusgeben($ergebnis['kopf_klar'], $ergebnis['pfad'], $ergebnis['k'], false);
            if ($h === null) {
                http_response_code(409);
                exit;
            }
            $pdo->prepare('UPDATE fm_backup SET sha256_klar = ? WHERE id = ?')->execute(array($h, (int)$ergebnis['id']));
            $ergebnis['sha256'] = $h;
        }
        $inhalt = download_pruefsummeDatei($ergebnis['sha256'], $ergebnis['dateiname']);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Length: ' . (string)strlen($inhalt));
        $pruefsummeDateiname = $ergebnis['dateiname'] . '.sha256';
        header('Content-Disposition: attachment; filename="' . download_dateiname_ascii($pruefsummeDateiname) . '"'
            . "; filename*=UTF-8''" . rawurlencode($pruefsummeDateiname));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $inhalt;
        exit;
    }

    // Ausgabepufferung UND Kompression abschalten, bevor das erste Byte
    // fliesst (Task-9-Brief Punkt 1) - sonst sammelt sich die Datei trotz
    // der 64-KB-Haeppchen aus BackupStore::stream() im Speicher, und
    // Content-Length passt nicht mehr zu den tatsaechlich gesendeten Bytes.
    // ob_end_flush() liefert false, wenn sich ein Puffer nicht entfernen
    // laesst (kein REMOVABLE-Flag, z.B. durch zlib.output_compression oder
    // eine auto_prepend_file-Vorkehrung beim Hoster) - ohne den Abbruch
    // haengt der Request bis zum max_execution_time-Limit, weil
    // ob_get_level() dann nie sinkt.
    @ini_set('zlib.output_compression', '0');
    while (ob_get_level() > 0) {
        if (!@ob_end_flush()) {
            break;
        }
    }

    header('Content-Type: application/zip');
    // filesize() auf die tatsaechliche Datei, nicht fm_backup.size - die
    // gemeldete Laenge muss zu den Bytes passen, die wirklich kommen
    // (Task-9-Brief Punkt 2). filesize() kann false liefern (Datei zwischen
    // is_file() in download_entscheiden() und hier verschwunden, oder
    // Stat-Fehler) - dann lieber KEIN Content-Length-Header als einer ohne
    // Wert.
    $groesse = $ergebnis['versiegelt']
        ? FM\Backup::KOPF_KLAR + FM\Chiffrat::klartextGroesse($ergebnis['pfad'])
        : @filesize($ergebnis['pfad']);
    if ($groesse !== false && $groesse < FM\Backup::KOPF_KLAR) {
        $groesse = false;
    }
    if ($groesse !== false) {
        header('Content-Length: ' . (string)$groesse);
    }
    // RFC 6266: filename= als ASCII-Rueckfallebene fuer Browser ohne
    // filename*=-Unterstuetzung, filename*=UTF-8''<prozentkodiert> fuer
    // alles mit Umlauten. Ohne die zweite Form zeigt ein Standort "Müller"
    // im Header rohes UTF-8, das der Browser als Mojibake darstellt.
    $dateinameAscii = download_dateiname_ascii($ergebnis['dateiname']);
    header('Content-Disposition: attachment; filename="' . $dateinameAscii . '"'
        . "; filename*=UTF-8''" . rawurlencode($ergebnis['dateiname']));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    // Ab hier ist bereits Ausgabe unterwegs - ErrorHandler::respond() steigt
    // bei headers_sent() aus, sodass mitten im Strom kein JSON-Fehlerobjekt
    // mehr ins ZIP geraet (Task-9-Brief Punkt 4, am Code geprueft).
    if ($ergebnis['versiegelt']) {
        // Entschluesselt im Datenstrom; das erste Segment und der Startkopf
        // sind oben geprueft, eine spaetere Manipulation bricht die Ausgabe
        // ab, bevor das betroffene Segment herausgeht. Die Pruefsumme des
        // 7z faellt dabei mit ab.
        @set_time_limit(0);
        $h = FM\Backup::klartextAusgeben($ergebnis['kopf_klar'], $ergebnis['pfad'], $ergebnis['k'], true);
        if ($h !== null && $ergebnis['sha256_klar'] === '') {
            $pdo->prepare('UPDATE fm_backup SET sha256_klar = ? WHERE id = ?')->execute(array($h, (int)$ergebnis['id']));
        }
        exit;
    }
    $bs->stream($ergebnis['backup_name']);
    exit;
}
