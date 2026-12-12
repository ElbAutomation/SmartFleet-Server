<?php
// Annahme von Backups in Stuecken.
//
// Die Stuecke kommen der Reihe nach: angenommen wird Stueck n nur, wenn
// n === received. Wiederaufsetzen heisst dann "weiter bei received". Das
// spart eine Bitkarte, die auf Shared Hosting nichts als Fehlerquellen
// braechte - ein Backup ist ohnehin eine zusammenhaengende Datei.
//
// Angenommen wird ueberhaupt erst, wenn der Schutz der Ablage bestaetigt
// ist. Den Nachweis fuehrt der Agent von aussen (Task 9); dieser Server
// kann ihn nicht selbst fuehren, weil curl und allow_url_fopen nicht zum
// kleinsten gemeinsamen Nenner gehoeren.

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/B64.php';
require_once __DIR__ . '/Chiffrat.php';
require_once __DIR__ . '/Vault.php';

final class Backup
{
    const CHUNK      = 1048576;          // 1 MB roh
    // KEINE feste Hoechstgroesse je Backup (Nutzervorgabe 2026-10-08): Wie
    // viele Statistiken und Logs ein Miniserver traegt, ist nicht bekannt.
    // Die einzige Grenze ist der Speicherplatz, der dem Standort noch
    // zusteht (FM\Storage) - bei init und, im Streaming-Modus, je Stueck an
    // den tatsaechlich empfangenen Bytes.
    /** Abstand erzwungener Vollaeufe im Streaming-Modus (Spec 2026-10-06-esp32-p2-backup, 4.1). */
    const VOLL_TAGE  = 7;
    const GUARD_KEY  = 'default';
    const STALE      = 86400;            // abgebrochene Uebertragungen

    public static function guard(PDO $pdo): array
    {
        $st = $pdo->prepare('SELECT canary, status, checked_at FROM fm_backup_guard WHERE k = ?');
        $st->execute(array(self::GUARD_KEY));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return array('canary' => '', 'status' => 0, 'ok' => false);
        }
        return array(
            'canary' => (string)$r['canary'],
            'status' => (int)$r['status'],
            'ok'     => ((int)$r['status'] === 403),
        );
    }

    public static function setGuard(PDO $pdo, string $canary, int $status, int $now): void
    {
        $st = $pdo->prepare(
            'INSERT INTO fm_backup_guard (k,canary,status,checked_at) VALUES (?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE canary=VALUES(canary), status=VALUES(status), '
            . 'checked_at=VALUES(checked_at)'
        );
        $st->execute(array(self::GUARD_KEY, $canary, $status, $now));
    }

    private static function feld(array $in, string $k, string $muster): string
    {
        if (!isset($in[$k]) || !is_string($in[$k])) {
            return '';
        }
        return preg_match($muster, $in[$k]) === 1 ? $in[$k] : '';
    }

    /**
     * $config/$cfgFallback (Vorgabe je ein leeres Array = unbegrenzt): die
     * Speichergrenze des Standorts, siehe FM\Storage. Optional, damit
     * bestehende Aufrufer (u.a. Tests) unveraendert weiterlaufen - wer die
     * Grenze durchsetzen will (Api\BackupInit), uebergibt
     * Store::config($siteId) und das geladene config.php.
     */
    public static function init(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now, array $config = array(), array $cfgFallback = array()): array
    {
        $g = self::guard($pdo);
        if (!$g['ok']) {
            // 409 statt 403: nicht der Aufrufer ist im Unrecht, sondern der
            // Server ist noch nicht bereit.
            return array('status' => 409, 'data' => array(
                'error' => 'guard_unconfirmed',
                'message' => 'Der Schutz der Ablage ist nicht bestaetigt.',
            ));
        }

        // Nur noch versiegelt (Spec 2026-10-21-backup-tresor, Schritt 4):
        // ohne Siegel kommt ein Gateway vor Plugin 1.3.0 bzw. Firmware 1.1.0,
        // oder eines, das backup_siegel aus dem Sync noch nicht gesehen hat.
        if (empty($in['stream']) || !isset($in['siegel'])) {
            return self::tresorNoetig();
        }
        return self::initStream($pdo, $bs, $siteId, $in, $now, $config, $cfgFallback);
    }

    private static function tresorNoetig(): array
    {
        return array('status' => 409, 'data' => array(
            'error' => 'tresor_noetig',
            'message' => 'Backups nur noch mit dem Passwort Tresor. Gateway aktualisieren.'));
    }

    /** $config/$cfgFallback: siehe init() - die Speichergrenze im Streaming-Modus. */
    public static function chunk(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now = 0, array $config = array(), array $cfgFallback = array()): array
    {
        if ($now <= 0) {
            $now = time();
        }
        $id = self::feld($in, 'upload', '/\A[a-f0-9]{32}\z/');
        $n  = isset($in['n']) && is_numeric($in['n']) ? (int)$in['n'] : -1;
        if ($id === '' || $n < 0) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $st = $pdo->prepare('SELECT * FROM fm_backup_upload WHERE id = ? AND site_id = ?');
        $st->execute(array($id, $siteId));
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            return array('status' => 404, 'data' => array(
                'error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        $received = (int)$u['received'];
        if ($n !== $received) {
            // Der haeufigste Grund ist ein wiederholtes Stueck nach einer
            // verlorenen Antwort. Der Zaehler sagt dem Agenten, wo er
            // wirklich steht - er soll dort weitermachen, nicht scheitern.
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

        $p = $bs->path((string)$u['tmp_name']);
        if ($p === '') {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }
        // PHP haelt fuer jeden Pfad einen Stat-Cache vor: schreibt derselbe
        // Prozess mehrfach auf dieselbe Datei (Testlauf und ein
        // Langlaeufer-Worker gleichermassen betroffen), liefert filesize()
        // sonst noch den Stand von vor dem letzten Schreibzugriff.
        clearstatcache(true, $p);
        $bisher = (int)@filesize($p);
        if ($bisher + strlen($roh) > (int)$u['size']) {
            return array('status' => 413, 'data' => array(
                'error' => 'too_large', 'message' => 'Mehr Bytes als angekuendigt.'));
        }
        // Streaming-Modus: die Speichergrenze an den echten Bytes. Die
        // .part-Datei liegt ausserhalb des Standortbaums und zaehlt deshalb
        // ausdruecklich mit. Reicht der Platz nicht, ist die Uebertragung
        // verloren - Datei und Zeile weg, wie bei einem Abbruch.
        if ((int)($u['stream'] ?? 0) === 1
            && !Storage::hatPlatz($bs, $siteId, $bisher + strlen($roh), $config, $cfgFallback, $pdo, $now)) {
            @unlink($p);
            $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array($id));
            Storage::meldeAbgelehnt($pdo, $siteId, 'Sicherung abgelehnt', $now);
            return array('status' => 507, 'data' => array(
                'error' => 'quota_exceeded', 'message' => 'Speicherlimit erreicht.'));
        }

        $fh = @fopen($p, 'ab');
        if ($fh === false) {
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht beschreibbar.'));
        }
        $ok = fwrite($fh, $roh) === strlen($roh);
        fclose($fh);
        if (!$ok) {
            // Wie Projekt::segmentAnhaengen(): das halb geschriebene Stueck
            // abschneiden, received bleibt stehen, der Agent wiederholt es.
            // Bis 1.6.2 zaehlte received trotzdem weiter, und erst complete()
            // scheiterte an der Pruefsumme - der ganze Lauf war verloren.
            $fh = @fopen($p, 'r+b');
            if ($fh !== false) {
                ftruncate($fh, $bisher);
                fclose($fh);
            }
            return array('status' => 500, 'data' => array(
                'error' => 'store', 'message' => 'Ablage nicht beschreibbar.'));
        }

        $pdo->prepare('UPDATE fm_backup_upload SET received = received + 1, updated_at = ? WHERE id = ?')
            ->execute(array(time(), $id));

        return array('status' => 200, 'data' => array('next' => $received + 1));
    }

    /** $config/$cfgFallback: siehe init() - dieselbe Vorgabe, derselbe Grund. */
    public static function complete(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now, array $config = array(), array $cfgFallback = array()): array
    {
        $id = self::feld($in, 'upload', '/\A[a-f0-9]{32}\z/');
        if ($id === '') {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        $st = $pdo->prepare('SELECT * FROM fm_backup_upload WHERE id = ? AND site_id = ?');
        $st->execute(array($id, $siteId));
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            return array('status' => 404, 'data' => array(
                'error' => 'unknown_upload', 'message' => 'Unbekannte Uebertragung.'));
        }

        $p = $bs->path((string)$u['tmp_name']);
        $weg = function () use ($pdo, $p, $id) {
            if ($p !== '') {
                @unlink($p);
            }
            $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array($id));
        };
        // Eine Uebertragung ohne Siegel, begonnen vor Schritt 4: wie in init().
        if ((int)($u['stream'] ?? 0) !== 1 || !isset($u['schluessel_tresor']) || (string)$u['schluessel_tresor'] === '') {
            $weg();
            return self::tresorNoetig();
        }
        return self::completeVersiegelt($pdo, $bs, $siteId, $u, $in, $now, $config, $cfgFallback, $p, $weg);
    }

    /**
     * Streaming-Modus (Gateway, Spec 2026-10-06-esp32-p2-backup, 4.1): Groesse
     * und Pruefsumme kennt der Absender erst am Ende. size_max ist seine
     * Obergrenze aus der fslist; ob der Stand bekannt ist, entscheidet hier
     * die list_fp der neuesten Generation zusammen mit dem letzten Vollauf -
     * das Gateway muss sich ueber einen Neustart hinweg nichts merken.
     */
    private static function initStream(PDO $pdo, BackupStore $bs, string $siteId, array $in, int $now, array $config, array $cfgFallback): array
    {
        $lfp  = self::feld($in, 'list_fp', '/\A[a-f0-9]{64}\z/');
        $msno = isset($in['msno']) && is_numeric($in['msno']) ? (int)$in['msno'] : -1;
        $max  = isset($in['size_max']) && is_numeric($in['size_max']) ? (int)$in['size_max'] : -1;
        $ts   = isset($in['ts']) && is_numeric($in['ts']) ? (int)$in['ts'] : 0;
        if ($ts <= 0 || $ts > $now + 3600) {
            $ts = $now;
        }
        $scope = self::feld($in, 'scope', '/\A[a-z+]{1,32}\z/');
        if ($scope === '') {
            $scope = 'system';
        }
        // loxname: der Loxone-kompatible Dateiname vom Gateway, optional; ein
        // unpassender Wert wird still verworfen. Streng geprueft, weil er
        // spaeter roh in einem Content-Disposition-Header landet.
        $loxname = self::feld($in, 'loxname',
            '/\ABackup_[0-9]{1,3}(?:\.[0-9]{1,3}){3}_[0-9]{14}_[0-9]{1,12}\z/');
        if ($lfp === '' || $msno < 0 || $msno > 4294967295 || $max < 1) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }
        // Versiegelt fuer den Tresor (Spec 2026-10-21-backup-tresor, 3): K
        // kennt nur das Gateway und der Tresor; der Server prueft nur, dass
        // das Siegel zu einem bestehenden Schluessel des Tresors passen kann.
        $siegel = self::feld($in, 'siegel', '/\A[A-Za-z0-9_-]{100,400}\z/');
        $kv = isset($in['key_version']) && is_numeric($in['key_version']) ? (int)$in['key_version'] : 0;
        $tresor = Vault::oeffentlich($pdo, $siteId);
        if ($tresor === null) {
            return array('status' => 409, 'data' => array(
                'error' => 'kein_tresor', 'message' => 'Kein Passwort Tresor eingerichtet.'));
        }
        if ($siegel === '' || $kv < 1 || $kv > (int)$tresor['key_version']) {
            return array('status' => 400, 'data' => array(
                'error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }

        // Die fslist hat Minutenaufloesung - eine gleich grosse Aenderung in
        // derselben Minute rutschte durch. Deshalb nach VOLL_TAGE ein Lauf,
        // der alle Dateien liest, auch bei gleicher Liste.
        // Liegt die letzte Generation noch mit dem Miniserver-Passwort, ist
        // sie nicht "bekannt": sie wird versiegelt ersetzt
        // (completeVersiegelt), sonst bliebe sie bis zur naechsten Aenderung
        // der Liste stehen.
        $st = $pdo->prepare('SELECT list_fp, voll_at, schluessel_tresor FROM fm_backup WHERE site_id = ? AND msno = ? ORDER BY ts DESC, id DESC LIMIT 1');
        $st->execute(array($siteId, $msno));
        $g = $st->fetch(PDO::FETCH_ASSOC);
        if ($g && (string)$g['list_fp'] === $lfp && $g['voll_at'] !== null
            && (int)$g['voll_at'] > $now - self::VOLL_TAGE * 86400
            && $g['schluessel_tresor'] !== null) {
            return array('status' => 200, 'data' => array('upload' => '', 'next' => 0, 'known' => 1));
        }

        // Kein Wiederaufsetzen im Streaming-Modus: ein offener Upload
        // desselben Miniservers ist ein abgebrochener Lauf.
        $st = $pdo->prepare('SELECT id, tmp_name FROM fm_backup_upload WHERE site_id = ? AND msno = ? AND stream = 1');
        $st->execute(array($siteId, $msno));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $alt) {
            $p = $bs->path((string)$alt['tmp_name']);
            if ($p !== '') {
                @unlink($p);
            }
            $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array($alt['id']));
        }

        // NICHT gegen size_max: Das ist die Rohgroesse aus der fslist, gepackt
        // wird es ein Bruchteil (gemessen 172 MB roh, 46 MB gepackt). Ein
        // Standort mit 100 MB frei bekaeme sonst gar kein Backup mehr. Hier
        // nur: ist ueberhaupt noch Platz? Den Rest prueft chunk() an den
        // echten Bytes.
        if (!Storage::hatPlatz($bs, $siteId, 1, $config, $cfgFallback)) {
            Storage::meldeAbgelehnt($pdo, $siteId, 'Sicherung abgelehnt', $now);
            return array('status' => 507, 'data' => array(
                'error' => 'quota_exceeded', 'message' => 'Speicherlimit erreicht.'));
        }
        self::sweep($pdo, $bs, $now);

        $id  = bin2hex(random_bytes(16));
        $tmp = 'up-' . $id . '.part';
        @file_put_contents($bs->path($tmp), '');
        // fingerprint und sha256 kennt erst complete.
        $st = $pdo->prepare(
            'INSERT INTO fm_backup_upload '
            . '(id,site_id,msno,ts,scope,fingerprint,sha256,size,files,chunks,received,tmp_name,loxname,stream,list_fp,'
            . 'schluessel_tresor,key_version,created_at,updated_at) '
            . "VALUES (?,?,?,?,?,'','',?,0,?,0,?,?,1,?,?,?,?,?)");
        $st->execute(array($id, $siteId, $msno, $ts, $scope, $max, (int)ceil($max / self::CHUNK), $tmp,
                           ($loxname !== '' ? $loxname : null), $lfp, $siegel, $kv, $now, $now));
        return array('status' => 200, 'data' => array(
            'upload' => $id, 'next' => 0, 'chunk' => self::CHUNK, 'known' => 0));
    }

    /**
     * Tresor entfernt (FM\Ui\VaultApi): versiegelte Backups sind danach
     * fuer niemanden mehr lesbar und werden geloescht, ebenso laufende
     * versiegelte Uebertragungen. Altbestand bleibt. Liefert die Zahl der
     * geloeschten Backups.
     */
    public static function nachTresorEntfernt(PDO $pdo, BackupStore $bs, string $siteId): int
    {
        $n = 0;
        $st = $pdo->prepare('SELECT id, name FROM fm_backup WHERE site_id = ? AND schluessel_tresor IS NOT NULL');
        $st->execute(array($siteId));
        $del = $pdo->prepare('DELETE FROM fm_backup WHERE id = ?');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $bs->remove((string)$r['name']);
            $del->execute(array((int)$r['id']));
            $n++;
        }
        $st = $pdo->prepare('SELECT id, tmp_name FROM fm_backup_upload WHERE site_id = ? AND schluessel_tresor IS NOT NULL');
        $st->execute(array($siteId));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $p = $bs->path((string)$r['tmp_name']);
            if ($p !== '') {
                @unlink($p);
            }
            $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array((string)$r['id']));
        }
        return $n;
    }

    /** Zusatzdaten des verschluesselten Startkopfs: bindet ihn an den SFX1-Kopf (Datei-ID) dieses Backups. */
    const KOPF_AD = 'SFK1';
    /** Startkopf eines 7z (Signaturkopf), verschluesselt Nonce + 32 Byte + Tag. */
    const KOPF_KLAR = 32;

    /**
     * complete eines versiegelten Backups (Spec 2026-10-21-backup-tresor, 3):
     * die Datei ist SFX1 ueber das 7z ab Byte 32, der Startkopf kommt mit K
     * verschluesselt als kopf. Geprueft werden Groesse, sha256 ueber die
     * hochgeladenen Bytes und die Form - entschluesseln kann der Server
     * nicht, er kennt K nicht.
     */
    private static function completeVersiegelt(PDO $pdo, BackupStore $bs, string $siteId, array $u, array $in, int $now,
        array $config, array $cfgFallback, string $p, callable $weg): array
    {
        $size  = isset($in['size']) && is_numeric($in['size']) ? (int)$in['size'] : -1;
        $sha   = self::feld($in, 'sha256', '/\A[a-f0-9]{64}\z/');
        $fp    = self::feld($in, 'fingerprint', '/\A[a-f0-9]{64}\z/');
        $kopf  = self::feld($in, 'kopf', '/\A[A-Za-z0-9_-]{96}\z/');
        $files = isset($in['files']) && is_numeric($in['files']) ? (int)$in['files'] : 0;
        $voll  = !isset($in['vollstaendig']) || !empty($in['vollstaendig']);
        $lfp   = $voll ? (string)$u['list_fp'] : null;
        $vat   = $voll ? $now : null;
        if ($sha === '' || $fp === '' || $kopf === '' || $size <= Chiffrat::KOPF || $p === '') {
            $weg();
            return array('status' => 400, 'data' => array('error' => 'bad_request', 'message' => 'Angaben unbrauchbar.'));
        }
        clearstatcache(true, $p);
        if ((int)@filesize($p) !== $size || $size > (int)$u['size'] || hash_file('sha256', $p) !== $sha) {
            $weg();
            return array('status' => 422, 'data' => array(
                'error' => 'checksum', 'message' => 'Pruefsumme oder Groesse stimmt nicht.'));
        }
        // Form: SFX1-Kopf mit einer Segmentgroesse, die der Download lesen
        // kann (hoechstens 1 MiB, Plugin 1 MiB, Firmware 64 KiB).
        $fh = @fopen($p, 'rb');
        $k25 = $fh !== false ? (string)fread($fh, Chiffrat::KOPF) : '';
        if ($fh !== false) {
            fclose($fh);
        }
        $seg = strlen($k25) === Chiffrat::KOPF ? unpack('N', substr($k25, 21, 4))[1] : 0;
        if (substr($k25, 0, strlen(Chiffrat::MAGIC)) !== Chiffrat::MAGIC || $seg < 1024 || $seg > Chiffrat::STUECK) {
            $weg();
            return array('status' => 422, 'data' => array('error' => 'format', 'message' => 'Kein SFX1-Container.'));
        }
        $msno = (int)$u['msno'];
        $siegel = (string)$u['schluessel_tresor'];
        $kv = (int)$u['key_version'];

        $st = $pdo->prepare('SELECT id, name, schluessel_tresor FROM fm_backup WHERE site_id = ? AND msno = ? AND fingerprint = ?');
        $st->execute(array($siteId, $msno, $fp));
        $bekannt = $st->fetch(PDO::FETCH_ASSOC);
        // Derselbe Inhalt, schon versiegelt: wie im Streaming-Modus sonst.
        if ($bekannt && $bekannt['schluessel_tresor'] !== null && $bekannt['schluessel_tresor'] !== '') {
            $weg();
            if ($voll) {
                $pdo->prepare('UPDATE fm_backup SET ts = ?, list_fp = ?, voll_at = ? WHERE id = ?')
                    ->execute(array((int)$u['ts'], $lfp, $vat, (int)$bekannt['id']));
            } else {
                $pdo->prepare('UPDATE fm_backup SET ts = ? WHERE id = ?')->execute(array((int)$u['ts'], (int)$bekannt['id']));
            }
            return array('status' => 200, 'data' => array('ok' => 1, 'known' => 1));
        }

        $name = $bs->neuerPfad($siteId, $msno);
        if (!@rename($p, $bs->path($name))) {
            return array('status' => 500, 'data' => array('error' => 'store', 'message' => 'Ablage nicht nutzbar.'));
        }
        $loxname = (isset($u['loxname']) && $u['loxname'] !== null) ? (string)$u['loxname'] : null;
        if ($bekannt) {
            // Derselbe Inhalt lag noch mit dem Miniserver-Passwort: die
            // Generation wird zur versiegelten, die alte Datei faellt weg.
            $pdo->prepare('UPDATE fm_backup SET ts = ?, sha256 = ?, size = ?, files = ?, name = ?, loxname = ?, list_fp = ?, voll_at = ?, '
                . 'schluessel_tresor = ?, key_version = ?, kopf = ?, sha256_klar = NULL, created_at = ? WHERE id = ?')
                ->execute(array((int)$u['ts'], $sha, $size, $files, $name, $loxname, $lfp, $vat, $siegel, $kv, $kopf, $now, (int)$bekannt['id']));
            $bs->remove((string)$bekannt['name']);
        } else {
            $pdo->prepare(
                'INSERT INTO fm_backup (site_id,msno,ts,scope,fingerprint,sha256,size,files,name,loxname,list_fp,voll_at,'
                . 'schluessel_tresor,key_version,kopf,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute(array($siteId, $msno, (int)$u['ts'], (string)$u['scope'], $fp, $sha, $size, $files, $name,
                                $loxname, $lfp, $vat, $siegel, $kv, $kopf, $now));
        }
        $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array((string)$u['id']));
        $geraeumt = self::prune($pdo, $bs, $siteId, $msno, self::keepFor($pdo, $siteId));
        Storage::pruefeSchwellen($pdo, $bs, $siteId, $config, $cfgFallback, $now);
        return array('status' => 200, 'data' => array('ok' => 1, 'name' => $name, 'pruned' => $geraeumt));
    }

    /**
     * Startkopf eines versiegelten Backups im Klartext, oder null, wenn K
     * nicht passt. Die Zusatzdaten tragen den SFX1-Kopf der Datei, ein
     * Startkopf laesst sich so nicht in ein anderes Backup verpflanzen.
     */
    public static function kopfOeffnen(string $kopfB64, string $pfad, string $k): ?string
    {
        try {
            $roh = B64::decode($kopfB64);
        } catch (\Throwable $e) {
            return null;
        }
        $fh = @fopen($pfad, 'rb');
        if ($fh === false || strlen($roh) !== Chiffrat::NONCE + self::KOPF_KLAR + Chiffrat::TAG || strlen($k) !== Chiffrat::SCHLUESSEL) {
            if ($fh !== false) {
                fclose($fh);
            }
            return null;
        }
        $sfx = (string)fread($fh, Chiffrat::KOPF);
        fclose($fh);
        $klar = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($roh, Chiffrat::NONCE), self::KOPF_AD . $sfx,
            substr($roh, 0, Chiffrat::NONCE), $k);
        return ($klar === false || strlen($klar) !== self::KOPF_KLAR) ? null : $klar;
    }

    /**
     * Gibt das entschluesselte 7z aus (Startkopf, dann die Segmente) und
     * liefert dessen sha256, oder null, wenn die Pruefung mittendrin
     * scheitert. $ausgeben = false rechnet nur die Pruefsumme.
     */
    public static function klartextAusgeben(string $kopfKlar, string $pfad, string $k, bool $ausgeben): ?string
    {
        $h = hash_init('sha256');
        hash_update($h, $kopfKlar);
        if ($ausgeben) {
            echo $kopfKlar;
        }
        try {
            foreach (Chiffrat::segmente($pfad, $k) as $teil) {
                hash_update($h, $teil);
                if ($ausgeben) {
                    echo $teil;
                    if (function_exists('flush')) {
                        flush();
                    }
                }
            }
        } catch (\RuntimeException $e) {
            return null;
        }
        return hash_final($h);
    }

    // Ruling S1: die Zahl der Generationen kommt aus desired(), nicht aus
    // config(). Der Agent bekommt seinen Wert ebenfalls aus desired() -
    // laege der Serverwert woanders, koennten beide auseinanderlaufen, und
    // der Durchstich haette es nicht bemerkt, weil er nur desired() setzt.
    // Eine Quelle, kein Abgleich.
    public static function keepFor(PDO $pdo, string $siteId): int
    {
        $des = (new Store($pdo))->desired($siteId);
        if (isset($des['backup']) && is_array($des['backup']) && isset($des['backup']['keep'])
            && is_int($des['backup']['keep'])
            && $des['backup']['keep'] >= 1 && $des['backup']['keep'] <= 100) {
            return $des['backup']['keep'];
        }
        return 7;
    }

    // Aeltere Generationen wegrollen. Ohne Fensterfunktion und ohne CTE -
    // beides steht im gemeinsamen Kern von MySQL und MariaDB nicht sicher
    // zur Verfuegung.
    public static function prune(PDO $pdo, BackupStore $bs, string $siteId, int $msno, int $keep): int
    {
        $st = $pdo->prepare(
            'SELECT id, name FROM fm_backup WHERE site_id = ? AND msno = ? '
            . 'ORDER BY ts DESC, id DESC');
        $st->execute(array($siteId, $msno));
        $alle = $st->fetchAll(PDO::FETCH_ASSOC);

        $weg = 0;
        for ($i = $keep; $i < count($alle); $i++) {
            $bs->remove((string)$alle[$i]['name']);
            $pdo->prepare('DELETE FROM fm_backup WHERE id = ?')
                ->execute(array($alle[$i]['id']));
            $weg++;
        }
        return $weg;
    }

    // Abgebrochene Uebertragungen aufraeumen. Ohne das bleibt nach jedem
    // Netzabbruch eine .part-Datei liegen, und die Ablage waechst still.
    public static function sweep(PDO $pdo, BackupStore $bs, int $now): int
    {
        $st = $pdo->prepare('SELECT id, tmp_name FROM fm_backup_upload WHERE updated_at < ? LIMIT 50');
        $st->execute(array($now - self::STALE));
        $alt = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($alt as $a) {
            $bs->remove((string)$a['tmp_name']);
            $pdo->prepare('DELETE FROM fm_backup_upload WHERE id = ?')->execute(array($a['id']));
        }
        return count($alt);
    }
}
