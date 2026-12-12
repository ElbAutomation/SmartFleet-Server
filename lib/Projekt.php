<?php
// Annahme des aktuellen Programmstands (LoxPlan) in Stuecken -
// strukturgleich zu FM\Backup, aber bewusst NICHT dieselbe Tabelle:
// fm_backup.prune() behandelt jede Zeile eines Standort+Miniservers als
// Teil EINER Generationenreihe, unabhaengig vom scope-Feld. Ein "nur die
// aktuellste Version"-Programmstand wuerde dort um Ablageplaetze mit den
// System-Backups konkurrieren. Siehe docs/superpowers/specs/2026-09-11-
// programmsicherung-loxplan-design.md.
//
// Der Schutznachweis (fm_backup_guard, Backup::guard()) wird MITBENUTZT -
// er gilt fuer die gesamte Ablage unter storage_dir, nicht nur fuer
// Backups, ein eigener Canary waere doppelte Buchhaltung fuer denselben
// Zustand.

//
// Seit Migration 073 (Spec 2026-10-20-projektdatei-verschluesselung-design.md)
// liegt jedes Stueck schon in der Zwischendatei verschluesselt (FM\Chiffrat,
// ein Segment je Stueck) - Klartext erreicht die Platte nie. Was danach mit
// der Datei geschieht (Auswertung, Versiegeln fuer den Tresor oder Loeschen),
// regelt FM\ProjektAblage.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/ProjektAblage.php';

final class Projekt
{
    const CHUNK           = 1048576;
    const MAX_SIZE        = 67108864;   // 64 MB - grosszuegig ueber jedem gemessenen Programmstand
    const STALE           = 86400;
    const MAX_LOXAPP3_SIZE = 4194304;   // 4 MB - gemessen rund 277 KB, reichlich Puffer nach oben

    private static function feld(array $in, string $k, string $muster): string
    {
        if (!isset($in[$k]) || !is_string($in[$k])) {
            return '';
        }
        return preg_match($muster, $in[$k]) === 1 ? $in[$k] : '';
    }

    /**
     * Freier Text aus der Projektdatei (Creator/Cust/ConfigVersion,
     * Nutzerwunsch 2026-09-12) - anders als feld() KEINE Byte-Bereichs-
     * pruefung: ein Name kann jedes Unicode-Zeichen tragen (Umlaute,
     * Akzente, ...), eine Pruefung wie bei quelle_ts/sha256 wuerde jeden
     * Nicht-ASCII-Namen ablehnen. Nur Steuerzeichen raus und auf eine
     * vernuenftige Laenge kappen (mb-sicher) - dieselbe Haltung wie bei
     * einem Standortnamen im Content-Disposition-Header (download.php).
     * Liefert null bei fehlendem/leerem Feld, nie einen leeren String -
     * so bleibt in der Datenbank ein klares NULL statt einer leeren
     * Zeichenkette, wenn das Feld nie geliefert wurde.
     */
    private static function freitext(array $in, string $k, int $maxLen): ?string
    {
        if (!isset($in[$k]) || !is_string($in[$k]) || $in[$k] === '') {
            return null;
        }
        $ohneSteuerzeichen = preg_replace('/[\x00-\x1F\x7F]/u', '', $in[$k]);
        $wert = trim((string)$ohneSteuerzeichen);
        if ($wert === '') {
            return null;
        }
        return mb_substr($wert, 0, $maxLen, 'UTF-8');
    }

    /**
     * LoxAPP3.json ablegen, sofern mitgeschickt - von init() bei JEDEM
     * Aufruf angestossen, unabhaengig davon, ob sich das .Loxone-Programm
     * selbst geaendert hat: LoxAPP3.json aendert sich naemlich JEDES MAL,
     * wenn LoxAPPversion3 sich aendert (Nutzerwunsch 2026-09-12, am echten
     * Geraet nachgewiesen: eine reine App-Aenderung ohne neue
     * Projektversion hat LoxAPPversion3/lastModified trotzdem
     * weitergeschaltet - init() haette dafuer sonst nie einen Anlass, sie
     * zu speichern, weil complete() bei einem unveraenderten Programm nie
     * laeuft). Rein bestes Bemuehen: ein Fehlschlag hier darf die
     * eigentliche Programmsicherung nicht scheitern lassen.
     */
    private static function loxapp3Speichern(BackupStore $bs, string $siteId, int $msno, array $in): void
    {
        if (!isset($in['loxapp3']) || !is_string($in['loxapp3']) || $in['loxapp3'] === '') {
            return;
        }
        $roh = base64_decode($in['loxapp3'], true);
        if ($roh === false || strlen($roh) < 1 || strlen($roh) > self::MAX_LOXAPP3_SIZE) {
            return;
        }
        $ziel = $bs->path($bs->pfadProjektJson($siteId, $msno));
        if ($ziel === '') {
            return;
        }
        @mkdir(dirname($ziel), 0750, true);
        Datei::atomar($ziel, $roh);
    }

    /** $config/$cfgFallback: siehe FM\Backup::init() - dieselbe Vorgabe, derselbe Grund. */
    public static function init(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now, array $config = array(), array $cfgFallback = array()): array
    {
        $g = Backup::guard($pdo);
        if (!$g['ok']) {
            return array('status' => 409, 'data' => array(
                'error' => 'guard_unconfirmed',
                'message' => 'Der Schutz der Ablage ist nicht bestaetigt.',
            ));
        }

        // quelle_ts ist der rohe LoxAPPversion3-Wert des Miniservers - ein
        // Zeitstempel als Zeichenkette, kein geparstes Datum. Druckbares
        // ASCII genuegt, er wird nie interpretiert, nur verglichen.
        //
        // MIT Leerzeichen (\x20, nicht erst \x21): am echten Geraet (Testmaschine)
        // gemessen liefert LoxAPPversion3 "2026-09-10 20:50:07" -
        // ein lesbares Datum mit Leerzeichen, keine reine Ziffernfolge wie
        // urspruenglich angenommen. Ohne \x20 wies feld() jeden echten Wert
        // als leer zurueck, init() lehnte jede Uebertragung mit 400 ab -
        // gefunden beim ersten echten Durchstich, nicht durch Code-Lesen.
        $quelle_ts = self::feld($in, 'quelle_ts', '/\A[\x20-\x7E]{1,64}\z/');
        $sha  = self::feld($in, 'sha256', '/\A[a-f0-9]{64}\z/');
        $msno = isset($in['msno']) && is_numeric($in['msno']) ? (int)$in['msno'] : -1;
        $size = isset($in['size']) && is_numeric($in['size']) ? (int)$in['size'] : -1;

        // Zusatzangaben aus der Projektdatei (Nutzerwunsch 2026-09-12) - rein
        // optional, ein fehlendes/unlesbares Feld lehnt die Uebertragung
        // NICHT ab (anders als quelle_ts/sha256/msno/size oben).
        $configVersion = self::freitext($in, 'config_version', 32);
        $creator       = self::freitext($in, 'creator', 190);
        $cust          = self::freitext($in, 'cust', 190);

        // config_ts: der echte Zeitpunkt der Programmversion, aus DateS im
        // .Loxone-Kopf berechnet (siehe Migration 029) - optional wie die
        // drei Felder oben, ein fehlender/unplausibler Wert faellt in
        // complete() auf quelle_ts zurueck.
        $configTs = isset($in['config_ts']) && is_numeric($in['config_ts']) && (int)$in['config_ts'] > 0
            ? (int)$in['config_ts'] : null;

        if ($quelle_ts === '' || $sha === '' || $msno < 0 || $msno > 4294967295
            || $size < 1 || $size > self::MAX_SIZE) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        // LoxAPP3.json unabhaengig vom weiteren Ausgang dieses Aufrufs
        // speichern (bekannt/fortgesetzt/frisch) - siehe loxapp3Speichern()-
        // Kommentar: sie ist bei JEDEM init()-Aufruf schon neuer als die
        // gespeicherte, unabhaengig davon, ob das .Loxone-Programm selbst
        // sich geaendert hat.
        self::loxapp3Speichern($bs, $siteId, $msno, $in);

        // Unveraendert? Der Vergleich laeuft ueber sha256, NICHT ueber
        // quelle_ts (Nutzerwunsch 2026-09-12, am echten Geraet
        // nachgewiesen): LoxAPPversion3 aendert sich auch bei rein
        // App-seitigen Aenderungen ohne neue Projektversion - ein
        // Vergleich darueber wuerde das eigentlich unveraenderte .Loxone
        // unnoetig komplett neu hochladen. sha256 hat der Agent ohnehin
        // schon berechnet, keine zusaetzliche Arbeit.
        $st = $pdo->prepare('SELECT sha256, dateiname, abgelegt, neu_noetig FROM fm_ms_projekt WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $bekannteZeile = $st->fetch(PDO::FETCH_ASSOC);
        if ($bekannteZeile !== false && (string)$bekannteZeile['sha256'] === $sha && (int)$bekannteZeile['neu_noetig'] === 0) {
            // Ausgewertet und bewusst nicht abgelegt (kein Tresor): bekannt.
            // Ohne diesen Fall saehe die fehlende Datei aus wie eine
            // geloeschte, und das Gateway schickte die ganze Datei bei jeder
            // Aenderung von LoxAPPversion3 neu.
            if ((int)$bekannteZeile['abgelegt'] === 0) {
                return array('status' => 200, 'data' => array(
                    'upload' => '', 'next' => 0, 'known' => 1));
            }
            // dateiname: siehe BackupStore::pfadProjekt()-Kommentar - eine
            // Zeile von vor der Zufallsnamen-Umstellung (2026-09-13) hat
            // hier NULL, dann gilt der alte feste Name.
            $bekannterName = isset($bekannteZeile['dateiname']) && $bekannteZeile['dateiname'] !== null && $bekannteZeile['dateiname'] !== ''
                ? (string)$bekannteZeile['dateiname'] : $bs->pfadProjekt($siteId, $msno);
            $vorhandenerPfad = $bs->path($bekannterName);
            if ($vorhandenerPfad !== '' && is_file($vorhandenerPfad)) {
                return array('status' => 200, 'data' => array(
                    'upload' => '', 'next' => 0, 'known' => 1));
            }
            // Zeile vorhanden, Datei nicht (aussenstehend geloescht) - weiter
            // unten wie ein frischer Upload behandeln, nicht als Fehler: es
            // fehlt nur eine Datei, keine Anfrage ist unbrauchbar.
        }
        // neu_noetig (ProjektAblage::neuAnfordern): Der Server braucht die
        // Datei fuer eine Neuauswertung, kann die abgelegte aber nicht mehr
        // lesen - also trotz gleichem sha256 neu hochladen lassen.

        $st = $pdo->prepare(
            'SELECT id, received, chunks, schluessel, tmp_name FROM fm_ms_projekt_upload '
            . 'WHERE site_id = ? AND msno = ? AND quelle_ts = ?');
        $st->execute(array($siteId, $msno, $quelle_ts));
        $l = $st->fetch(PDO::FETCH_ASSOC);
        if ($l && ProjektAblage::schluessel($l['schluessel']) === null) {
            // Begonnen vor Migration 073: die Zwischendatei ist Klartext,
            // daran duerfen keine verschluesselten Segmente haengen. Neu
            // beginnen.
            $bs->remove((string)$l['tmp_name']);
            $pdo->prepare('DELETE FROM fm_ms_projekt_upload WHERE id = ?')->execute(array($l['id']));
            $l = false;
        }
        if ($l) {
            $pdo->prepare('UPDATE fm_ms_projekt_upload SET updated_at = ? WHERE id = ?')
                ->execute(array($now, $l['id']));
            return array('status' => 200, 'data' => array(
                'upload' => (string)$l['id'],
                'next'   => (int)$l['received'],
                'known'  => 0));
        }

        if (!Storage::hatPlatz($bs, $siteId, $size, $config, $cfgFallback)) {
            Storage::meldeAbgelehnt($pdo, $siteId, 'Programmsicherung abgelehnt', $now);
            return array('status' => 507, 'data' => array(
                'error' => 'quota_exceeded', 'message' => 'Speicherlimit erreicht.'));
        }

        self::sweep($pdo, $bs, $now);

        $id  = bin2hex(random_bytes(16));
        $tmp = 'up-projekt-' . $id . '.part';
        @file_put_contents($bs->path($tmp), '');

        $chunks = (int)ceil($size / self::CHUNK);
        $st = $pdo->prepare(
            'INSERT INTO fm_ms_projekt_upload '
            . '(id,site_id,msno,quelle_ts,sha256,size,config_version,creator,cust,config_ts,chunks,received,tmp_name,schluessel,created_at,updated_at) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?)');
        $st->execute(array($id, $siteId, $msno, $quelle_ts, $sha, $size,
                           $configVersion, $creator, $cust, $configTs, $chunks, $tmp,
                           B64::encode(Chiffrat::neuerSchluessel()), $now, $now));

        return array('status' => 200, 'data' => array(
            'upload' => $id, 'next' => 0, 'chunk' => self::CHUNK, 'known' => 0));
    }

    public static function chunk(PDO $pdo, BackupStore $bs, string $siteId, array $in): array
    {
        return self::stueck($pdo, $bs, $siteId, $in, 'fm_ms_projekt_upload');
    }

    /**
     * Ein Stueck einer laufenden Uebertragung anhaengen - gemeinsam fuer die
     * Projektdatei des Gateways und die eigene Projektdatei
     * (ProjektCustom::chunk); beide Upload-Tabellen haben dieselbe Form.
     */
    public static function stueck(PDO $pdo, BackupStore $bs, string $siteId, array $in, string $tabelle): array
    {
        $id = self::feld($in, 'upload', '/\A[a-f0-9]{32}\z/');
        $n  = isset($in['n']) && is_numeric($in['n']) ? (int)$in['n'] : -1;
        if ($id === '' || $n < 0) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $st = $pdo->prepare('SELECT * FROM ' . $tabelle . ' WHERE id = ? AND site_id = ?');
        $st->execute(array($id, $siteId));
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            return array('status' => 404, 'data' => array(
                'error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        $received = (int)$u['received'];
        if ($n !== $received) {
            return array('status' => 409, 'data' => array(
                'error' => 'out_of_order', 'next' => $received));
        }

        $roh = isset($in['data']) && is_string($in['data'])
             ? base64_decode($in['data'], true) : false;
        if ($roh === false) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_data', 'message' => 'Nutzdaten nicht lesbar.'));
        }
        if (strlen($roh) > self::CHUNK) {
            return array('status' => 413, 'data' => array(
                'error' => 'too_large', 'message' => 'Stueck zu gross.'));
        }
        if ($roh === '') {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_data', 'message' => 'Nutzdaten nicht lesbar.'));
        }
        $k = ProjektAblage::schluessel($u['schluessel'] ?? null);
        if ($k === null) {
            // Begonnen vor Migration 073 (Klartext-Zwischendatei): verwerfen,
            // das Gateway beginnt beim naechsten init neu.
            $bs->remove((string)$u['tmp_name']);
            $pdo->prepare('DELETE FROM ' . $tabelle . ' WHERE id = ?')->execute(array($id));
            return array('status' => 404, 'data' => array(
                'error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        $p = $bs->path((string)$u['tmp_name']);
        if ($p === '') {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }
        $r = self::segmentAnhaengen($p, $k, $received, (int)$u['size'], $roh);
        if ($r !== null) {
            return $r;
        }

        $pdo->prepare('UPDATE ' . $tabelle . ' SET received = received + 1, updated_at = ? WHERE id = ?')
            ->execute(array(time(), $id));

        return array('status' => 200, 'data' => array('next' => $received + 1));
    }

    /**
     * Haengt ein Upload-Stueck als verschluesseltes Segment an die
     * Zwischendatei (gemeinsam mit FM\ProjektCustom). Das erste Stueck
     * schreibt den Kopf; das Stueck, mit dem die angekuendigte Groesse
     * erreicht ist, traegt das Ende-Flag. Liefert null bei Erfolg, sonst
     * die Fehlerantwort.
     */
    public static function segmentAnhaengen(string $p, string $k, int $nr, int $size, string $roh): ?array
    {
        clearstatcache(true, $p);
        $vorher = (int)@filesize($p);
        $bisher = Chiffrat::klartextBisher($vorher, $nr);
        if ($bisher < 0 || $bisher + strlen($roh) > $size) {
            return array('status' => 413, 'data' => array(
                'error' => 'too_large', 'message' => 'Mehr Bytes als angekuendigt.'));
        }
        if ($vorher === 0) {
            $kopf = Chiffrat::kopf(self::CHUNK);
            $neu = $kopf;
        } else {
            $kopf = (string)@file_get_contents($p, false, null, 0, Chiffrat::KOPF);
            $neu = '';
        }
        if (strlen($kopf) !== Chiffrat::KOPF) {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }
        $neu .= Chiffrat::segment($k, $kopf, $nr, $bisher + strlen($roh) === $size, $roh);
        $fh = @fopen($p, 'ab');
        if ($fh === false) {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht beschreibbar.'));
        }
        $ok = fwrite($fh, $neu) === strlen($neu);
        fclose($fh);
        if (!$ok) {
            // Halb geschriebenes Segment wieder abschneiden, sonst passte die
            // Zaehlung von received nicht mehr zur Datei.
            $fh = @fopen($p, 'r+b');
            if ($fh !== false) {
                ftruncate($fh, $vorher);
                fclose($fh);
            }
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht beschreibbar.'));
        }
        return null;
    }

    public static function complete(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now, array $config = array(), array $cfgFallback = array()): array
    {
        $id = self::feld($in, 'upload', '/\A[a-f0-9]{32}\z/');
        if ($id === '') {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $st = $pdo->prepare('SELECT * FROM fm_ms_projekt_upload WHERE id = ? AND site_id = ?');
        $st->execute(array($id, $siteId));
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            return array('status' => 404, 'data' => array(
                'error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        $p = $bs->path((string)$u['tmp_name']);
        if ($p !== '') {
            clearstatcache(true, $p);
        }
        $k = ProjektAblage::schluessel($u['schluessel'] ?? null);
        $ist = $p === '' ? -1 : Chiffrat::klartextBisher((int)@filesize($p), (int)$u['received']);

        // sha256 ueber den entschluesselten Strom: HashContext laesst sich in
        // PHP 7.4 nicht zwischen den Anfragen der Stuecke aufheben, also ein
        // Durchgang hier (64 MB unter einer Sekunde, auf testapp gemessen).
        if ($k === null || $ist !== (int)$u['size'] || Chiffrat::sha256($p, $k) !== (string)$u['sha256']) {
            @unlink($p);
            $pdo->prepare('DELETE FROM fm_ms_projekt_upload WHERE id = ?')->execute(array($id));
            return array('status' => 422, 'data' => array(
                'error' => 'checksum', 'message' => 'Pruefsumme oder Groesse stimmt nicht.'));
        }

        // Zufallsname statt eines festen ("so wie die Backups auch",
        // Nutzerwunsch 2026-09-13) - neuerProjektName() legt das
        // Zielverzeichnis gleich mit an. Anders als bei Backups gibt es
        // hier aber KEINE Generationen: die vorherige Datei dieses
        // Standort+Miniservers wird gleich im Anschluss aufgeraeumt, sonst
        // bliebe sie unter ihrem alten Zufallsnamen fuer immer verwaist
        // liegen. Der alte Name wird deshalb VOR dem Ersetzen ermittelt.
        $stAlt = $pdo->prepare('SELECT dateiname FROM fm_ms_projekt WHERE site_id = ? AND msno = ?');
        $stAlt->execute(array($siteId, (int)$u['msno']));
        $alteZeile = $stAlt->fetch(PDO::FETCH_ASSOC);
        $alterName = null;
        if ($alteZeile !== false) {
            $alterName = isset($alteZeile['dateiname']) && $alteZeile['dateiname'] !== null && $alteZeile['dateiname'] !== ''
                ? (string)$alteZeile['dateiname'] : $bs->pfadProjekt($siteId, (int)$u['msno']);
        }

        $name = $bs->neuerProjektName($siteId, (int)$u['msno']);
        $ziel = $bs->path($name);
        if ($ziel === '') {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }
        if (!@rename($p, $ziel)) {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }

        // aktualisiert_at traegt den Zeitpunkt des PROGRAMMS, nicht den
        // Uploadzeitpunkt (Nutzerwunsch 2026-09-12: "das File soll das
        // Datum der Version haben, nicht das des Uploads/Speicherns").
        //
        // Bevorzugte Quelle: config_ts, vom Agenten aus DateS im
        // .Loxone-Kopf berechnet (Loxone-eigene Epoche, siehe Migration
        // 029) - ein echter UTC-Zeitstempel, keine Zeitzonen-Unsicherheit.
        // Rueckfall auf quelle_ts (LoxAPPversion3) nur, wenn config_ts
        // fehlt (aeltere Firmware, ein unerwartetes .Loxone-Format) -
        // dort GILT weiterhin die Zeitzonen-Einschraenkung: quelle_ts ist
        // die Wanduhrzeit DES MINISERVERS, strtotime() interpretiert sie
        // aber in der Zeitzone des Servers (UTC), was bei einem
        // Miniserver in einer anderen Zeitzone zu einer abweichenden
        // Anzeige fuehrt. $now bleibt der letzte Rueckfall, falls auch das
        // scheitert - eine unlesbare Zeitangabe darf die Annahme nicht
        // scheitern lassen.
        $programm_ts = isset($u['config_ts']) && $u['config_ts'] !== null ? (int)$u['config_ts'] : 0;
        if ($programm_ts <= 0) {
            $programm_ts = strtotime((string)$u['quelle_ts']);
            if ($programm_ts === false || $programm_ts <= 0) {
                $programm_ts = $now;
            }
        }

        // Mit Tresor sofort versiegeln, nicht erst nach der Auswertung: Scheitert
        // die, ist die Datei trotzdem fuer den Tresor lesbar. K bleibt offen,
        // bis ProjektAblage::abschliessen() die Auswertung beendet.
        $siegel = ProjektAblage::versiegeln($pdo, $siteId, $k);
        $st = $pdo->prepare(
            'INSERT INTO fm_ms_projekt (site_id,msno,quelle_ts,sha256,dateiname,size,config_version,creator,cust,aktualisiert_at,'
            . 'schluessel_offen,schluessel_tresor,key_version,auswertung,auswertung_seit,auswertung_fehler,neu_noetig,abgelegt) '
            . "VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'offen',?,NULL,0,1) "
            . 'ON DUPLICATE KEY UPDATE quelle_ts=VALUES(quelle_ts), sha256=VALUES(sha256), '
            . 'dateiname=VALUES(dateiname), size=VALUES(size), config_version=VALUES(config_version), '
            . 'creator=VALUES(creator), cust=VALUES(cust), aktualisiert_at=VALUES(aktualisiert_at), '
            . 'schluessel_offen=VALUES(schluessel_offen), schluessel_tresor=VALUES(schluessel_tresor), '
            . 'key_version=VALUES(key_version), auswertung=VALUES(auswertung), auswertung_seit=VALUES(auswertung_seit), '
            . 'auswertung_fehler=NULL, neu_noetig=0, abgelegt=1');
        $st->execute(array($siteId, (int)$u['msno'], (string)$u['quelle_ts'],
                           (string)$u['sha256'], $name, (int)$u['size'],
                           $u['config_version'] ?? null, $u['creator'] ?? null, $u['cust'] ?? null,
                           $programm_ts, B64::encode($k),
                           $siegel !== null ? $siegel[0] : null, $siegel !== null ? $siegel[1] : null, $now));

        // Die alte Datei ist jetzt verwaist - es gibt nur EINE Version,
        // anders als bei fm_backup.prune() also kein Aufheben mehrerer
        // Generationen. Erst NACH der erfolgreichen Umbenennung und dem
        // Datenbank-Schreiben aufraeumen, best effort wie bei
        // Backup::prune(): ein Fehlschlag hier soll die bereits
        // abgeschlossene Programmsicherung nicht ungueltig machen.
        if ($alterName !== null && $alterName !== $name) {
            $bs->remove($alterName);
        }

        // LoxAPP3.json: siehe loxapp3Speichern() - der Agent schickt sie mit
        // JEDEM init()-Aufruf mit, nicht erst hier bei complete(). Grund:
        // Sie aendert sich immer schon, wenn LoxAPPversion3 sich aendert -
        // auch dann, wenn init() den Kurzschluss "unveraendert" nimmt und
        // complete() fuer diesen Poll gar nicht laeuft.

        $pdo->prepare('DELETE FROM fm_ms_projekt_upload WHERE id = ?')->execute(array($id));

        Storage::pruefeSchwellen($pdo, $bs, $siteId, $config, $cfgFallback, $now);

        return array('status' => 200, 'data' => array('ok' => 1, 'name' => $name));
    }

    public static function sweep(PDO $pdo, BackupStore $bs, int $now): int
    {
        $st = $pdo->prepare('SELECT id, tmp_name FROM fm_ms_projekt_upload WHERE updated_at < ? LIMIT 50');
        $st->execute(array($now - self::STALE));
        $alt = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($alt as $a) {
            $bs->remove((string)$a['tmp_name']);
            $pdo->prepare('DELETE FROM fm_ms_projekt_upload WHERE id = ?')->execute(array($a['id']));
        }
        // Auswertungen, deren Gateway nicht mehr pollt: K nicht laenger als
        // einen Tag offen halten.
        ProjektAblage::aufraeumen($pdo, $bs, $now);
        return count($alt);
    }
}
