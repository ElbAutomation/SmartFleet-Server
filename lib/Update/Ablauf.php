<?php
// Die Zustandsmaschine eines Server-Updates (Spec 2026-09-28-server-updates,
// Abschnitt 9). Jeder Aufruf von schritt() arbeitet hoechstens $budget
// Sekunden, mindestens aber einen Teilschritt; der Zustand liegt in
// <data_dir>/update/zustand.json, damit der naechste Aufruf - ein Poll oder
// der offene Reiter - an derselben Stelle weitermacht.
//
// Schritte: laden (nur automatisch) -> pruefen -> entpacken -> sichern ->
// wartung -> kopieren -> migrieren -> abschluss -> fertig. Bis einschliesslich
// "wartung" ist an der Installation nichts veraendert; ab "kopieren" fuehrt
// ein Fehler zum Zurueckspielen der Sicherung. Die Datenbank wird nie
// zurueckgesetzt - normale Versionen erweitern das Schema nur (Abschnitt 10).
//
// Diese Datei wird waehrend eines Laufs aus update/lauf/ geladen (Lader).
declare(strict_types=1);

namespace FM\Update;

use FM\Version;
use PDO;
use RuntimeException;
use Throwable;

final class Ablauf
{
    const PRAEFIX = 'smartfleet-server/';
    const STUECK = 1048576;
    const ENDE = array('fertig', 'fehler', 'zurueckgespielt');
    const NACH_AENDERUNG = array('kopieren', 'migrieren', 'abschluss');
    const MIGRATION_VERSUCHE = 30;
    /** Aussetzer beim Download, bevor der Lauf aufgibt (je Aufruf ein Versuch). */
    const LADE_VERSUCHE = 5;
    /**
     * Ausfuehrliches Protokoll des letzten Laufs (Nutzerwunsch 2026-09-28):
     * was geschieht, welche Datei wohin. Englisch und technisch wie ein
     * Server-Log - es ist fuer den Support gedacht und wird im Popup
     * angezeigt und zum Herunterladen angeboten. Bleibt bis zum naechsten
     * Lauf liegen.
     */
    const LOG = 'update.log';
    /** Anteil jedes Schritts am Fortschrittsbalken einer Stufe: [von, bis]. */
    const ANTEILE = array(
        'laden' => array(0.0, 0.10), 'pruefen' => array(0.10, 0.12), 'entpacken' => array(0.12, 0.40),
        'sichern' => array(0.40, 0.60), 'wartung' => array(0.60, 0.62), 'kopieren' => array(0.62, 0.90),
        'migrieren' => array(0.90, 0.95), 'abschluss' => array(0.95, 1.0),
    );

    /** @var string */
    private $root;
    /** @var string */
    private $dir;
    /** @var string|null */
    private $pub;
    /** @var callable */
    private $migrieren;
    /** @var callable */
    private $holen;
    /** @var string */
    private $flag;

    public function __construct(string $root, string $dataDir, ?string $pub32, callable $migrieren, callable $holen, ?string $flag = null)
    {
        $this->root = rtrim($root, '/');
        $this->dir = rtrim($dataDir, '/') . '/update';
        $this->pub = $pub32;
        $this->migrieren = $migrieren;
        $this->holen = $holen;
        $this->flag = $flag !== null ? $flag : $this->root . '/lib/wartung.flag';
    }

    /** Fuer die laufende Installation: Migration mit dem (dann neuen) Db, Abruf ueber Quelle. */
    public static function fuerInstallation(string $root, array $cfg, PDO $pdo, ?callable $holen = null): self
    {
        $data = (isset($cfg['data_dir']) && is_string($cfg['data_dir'])) ? $cfg['data_dir'] : '';
        if ($data === '') {
            throw new RuntimeException('data_dir fehlt');
        }
        $migrieren = function () use ($pdo): array {
            \FM\Db::migrate($pdo, 8);
            return \FM\Db::ausstehend($pdo);
        };
        return new self($root, $data, \FM\ReleaseKey::pub(), $migrieren,
                        $holen !== null ? $holen : array(Quelle::class, 'holen'));
    }

    public function verzeichnis(): string
    {
        return $this->dir;
    }

    public function logPfad(): string
    {
        return $this->dir . '/' . self::LOG;
    }

    private function log(string $zeile): void
    {
        @file_put_contents($this->logPfad(), '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $zeile . "\n", FILE_APPEND);
    }

    /**
     * Fortschritt 0..1 ueber alle Stufen eines Laufs - fuer den Balken im
     * Popup. Innerhalb eines Schritts nach erledigten Dateien bzw. geladenen
     * Bytes; ein beendeter Lauf steht auf 1.
     */
    public function fortschritt(): float
    {
        $z = $this->zustand();
        if ($z === null) {
            return 0.0;
        }
        if (in_array($z['schritt'], self::ENDE, true)) {
            return 1.0;
        }
        $teil = 0.0;
        if ($z['schritt'] === 'laden' && !empty($z['ziel']['groesse'])) {
            clearstatcache();
            $ist = is_file($this->dir . '/paket.zip') ? (int)filesize($this->dir . '/paket.zip') : 0;
            $teil = $ist / (int)$z['ziel']['groesse'];
        } elseif (in_array($z['schritt'], array('entpacken', 'kopieren'), true) && !empty($z['manifest_neu']['dateien'])) {
            $teil = $z['pos'] / count($z['manifest_neu']['dateien']);
        } elseif ($z['schritt'] === 'sichern' && count($z['gesichert']) > 0) {
            $teil = $z['pos'] / count($z['gesichert']);
        }
        $a = isset(self::ANTEILE[$z['schritt']]) ? self::ANTEILE[$z['schritt']] : array(0.0, 0.0);
        $stufe = $a[0] + ($a[1] - $a[0]) * min(1.0, max(0.0, $teil));
        $gesamt = max(1, (int)($z['stufen_gesamt'] ?? 1));
        $nr = min($gesamt - 1, (int)($z['stufe_nr'] ?? 0));
        return round(($nr + $stufe) / $gesamt, 4);
    }

    public function zustand(): ?array
    {
        $t = @file_get_contents($this->dir . '/zustand.json');
        if ($t === false) {
            return null;
        }
        $z = json_decode($t, true);
        return is_array($z) ? $z : null;
    }

    public function laeuft(): bool
    {
        $z = $this->zustand();
        return $z !== null && !in_array($z['schritt'], self::ENDE, true);
    }

    /**
     * Ist nach dem Kopieren etwas schiefgegangen und der Rueckfall selbst
     * gescheitert, liegt in alt-<von>/ die einzige gute Sicherung. Ein neuer
     * Lauf wuerde sie in "sichern" loeschen und den gemischten Stand sichern -
     * deshalb erst "Alten Stand wiederherstellen".
     */
    public function rueckfallOffen(): bool
    {
        $z = $this->zustand();
        return $z !== null && $z['schritt'] === 'fehler'
            && in_array((string)($z['fehler_schritt'] ?? ''), self::NACH_AENDERUNG, true);
    }

    /** Laeuft ein Update oder wartet ein Rueckfall - dann startet kein neues. */
    public function gesperrt(): bool
    {
        return $this->laeuft() || $this->rueckfallOffen();
    }

    public function markiereGemeldet(): void
    {
        $z = $this->zustand();
        if ($z !== null) {
            $z['gemeldet'] = true;
            $this->speichern($z);
        }
    }

    public function vorpruefen(string $zip, string $installiert): array
    {
        $m = $this->manifestAus($zip);
        if ($m === null) {
            return array('ok' => false, 'code' => 'signatur', 'stufe' => '', 'v' => '');
        }
        $w = Wahl::manuell($installiert, $m, PHP_VERSION);
        $w['v'] = $m['v'];
        return $w;
    }

    public function starteManuell(string $zip, string $installiert, int $now): array
    {
        if ($this->gesperrt()) {
            return array('ok' => false, 'code' => $this->laeuft() ? 'laeuft' : 'rueckfall_offen');
        }
        $this->vorbereiten();
        if (!@rename($zip, $this->dir . '/paket.zip')) {
            return array('ok' => false, 'code' => 'schreiben');
        }
        $this->log('Update started (manual). Installed version ' . $installiert . ', installation ' . $this->root);
        $this->log('Package ' . $this->dir . '/paket.zip (' . (int)@filesize($this->dir . '/paket.zip') . ' bytes)');
        $this->speichern($this->neu('manuell', $installiert, null, array(), 'pruefen', $now));
        return array('ok' => true, 'code' => '');
    }

    /** @param array $ziele Eintraege der Versionsliste in Einspielreihenfolge (Wahl::auto) */
    public function starteAuto(array $ziele, string $basis, string $installiert, int $now): array
    {
        if ($this->gesperrt()) {
            return array('ok' => false, 'code' => $this->laeuft() ? 'laeuft' : 'rueckfall_offen');
        }
        if (count($ziele) === 0) {
            return array('ok' => false, 'code' => 'nichts');
        }
        $this->vorbereiten();
        $this->log('Update started (automatic). Installed version ' . $installiert . ', installation ' . $this->root);
        $this->log('Versions to install in order: ' . implode(', ', array_column($ziele, 'v')));
        $gesamt = count($ziele);
        $erstes = array_shift($ziele);
        $z = $this->neu('auto', $installiert, $erstes, $ziele, 'laden', $now);
        $z['basis'] = $basis;
        $z['stufen_gesamt'] = $gesamt;
        $this->speichern($z);
        return array('ok' => true, 'code' => '');
    }

    public function schritt(int $now, float $budget): array
    {
        $z = $this->zustand();
        if ($z === null) {
            return array();
        }
        $bis = microtime(true) + $budget;
        do {
            if (in_array($z['schritt'], self::ENDE, true)) {
                break;
            }
            $vorher = $z['schritt'];
            try {
                $z = $this->einSchritt($z, $now, $bis);
            } catch (Throwable $e) {
                $z = $this->scheitern($z, $e->getMessage());
            }
            $z['aktualisiert'] = $now;
            $this->speichern($z);
            // Nach dem Kopieren und vor dem naechsten Paket: neuer Code gehoert
            // in einen neuen Aufruf. Eine belegte Migrationssperre ebenso.
            if (($vorher === 'kopieren' && $z['schritt'] === 'migrieren')
                || ($vorher === 'abschluss' && $z['schritt'] === 'laden')
                || ($vorher === 'migrieren' && $z['schritt'] === 'migrieren')) {
                break;
            }
        } while (microtime(true) < $bis);
        return $z;
    }

    /** Vom Reiter: einen nach dem Kopieren liegengebliebenen Lauf zuruecknehmen. */
    public function zurueckspielen(int $now): array
    {
        $z = $this->zustand();
        if ($z === null || $z['manifest_neu'] === null) {
            return array('ok' => false, 'code' => 'nichts');
        }
        $s = ($z['schritt'] === 'fehler') ? $z['fehler_schritt'] : $z['schritt'];
        if (!in_array($s, self::NACH_AENDERUNG, true)) {
            return array('ok' => false, 'code' => 'nichts');
        }
        $this->log('Manual rollback requested (step ' . $s . ') - restoring ' . $z['von']);
        try {
            $this->zurueck($z);
        } catch (Throwable $e) {
            $this->log('ROLLBACK FAILED: ' . $e->getMessage());
            return array('ok' => false, 'code' => 'rueckfall');
        }
        $this->aufraeumen();
        $this->log('Rolled back to ' . $z['von'] . '; maintenance mode off');
        if ($z['schritt'] !== 'fehler') {
            $z['fehler_schritt'] = $z['schritt'];
            $z['fehler'] = 'abgebrochen';
        }
        $z['schritt'] = 'zurueckgespielt';
        $z['gemeldet'] = false;
        $z['aktualisiert'] = $now;
        $this->speichern($z);
        return array('ok' => true, 'code' => '');
    }

    // ------------------------------------------------------------------

    private function einSchritt(array $z, int $now, float $bis): array
    {
        switch ($z['schritt']) {
            case 'laden':
                return $this->laden($z, $bis);
            case 'pruefen':
                return $this->pruefen($z);
            case 'entpacken':
                return $this->entpacken($z, $bis);
            case 'sichern':
                return $this->sichern($z, $bis);
            case 'wartung':
                return $this->wartungAn($z, $now);
            case 'kopieren':
                return $this->kopieren($z, $now, $bis);
            case 'migrieren':
                return $this->migrierenSchritt($z, $now);
            case 'abschluss':
                return $this->abschluss($z);
        }
        throw new RuntimeException('unbekannter_schritt:' . $z['schritt']);
    }

    private function laden(array $z, float $bis): array
    {
        $ziel = $z['ziel'];
        $pfad = $this->dir . '/paket.zip';
        $url = $z['basis'] . $ziel['datei'];
        clearstatcache();
        $ist = is_file($pfad) ? (int)filesize($pfad) : 0;
        $erster = true;
        while ($ist < $ziel['groesse'] && ($erster || microtime(true) < $bis)) {
            $erster = false;
            $ende = min($ist + self::STUECK, $ziel['groesse']) - 1;
            $r = call_user_func($this->holen, $url, $ist, $ende, self::STUECK + 1);
            if ($r['status'] === 206 && strlen($r['body']) === $ende - $ist + 1) {
                $ok = @file_put_contents($pfad, $r['body'], FILE_APPEND);
            } elseif ($r['status'] === 200 && $ist === 0 && strlen($r['body']) === $ziel['groesse']) {
                $ok = @file_put_contents($pfad, $r['body']);
            } else {
                // Ein Aussetzer (Zeitueberschreitung, kurzer Netzfehler) ist
                // kein Grund, den Lauf zu beenden: Der naechste Aufruf
                // versucht es erneut, erst nach LADE_VERSUCHE am Stueck ist
                // Schluss - noch vor jeder Aenderung an der Installation.
                $z['versuche']++;
                $this->log('Download ' . $url . ' bytes ' . $ist . '-' . $ende . ' failed (HTTP ' . $r['status']
                    . '), attempt ' . $z['versuche'] . '/' . self::LADE_VERSUCHE);
                if ($z['versuche'] >= self::LADE_VERSUCHE) {
                    throw new RuntimeException('download_http_' . $r['status']);
                }
                return $z;
            }
            $z['versuche'] = 0;
            if ($ok === false) {
                throw new RuntimeException('paket_schreiben');
            }
            $this->log('Download ' . $url . ' bytes ' . $ist . '-' . $ende . ' -> ' . $pfad);
            clearstatcache();
            $ist = (int)filesize($pfad);
        }
        if ($ist < $ziel['groesse']) {
            return $z;
        }
        if ($ist !== $ziel['groesse'] || hash_file('sha256', $pfad) !== $ziel['sha256']) {
            @unlink($pfad);
            throw new RuntimeException('download_pruefsumme');
        }
        $this->log('Download complete: ' . $ist . ' bytes, sha256 ok');
        $z['schritt'] = 'pruefen';
        return $z;
    }

    private function pruefen(array $z): array
    {
        $m = $this->manifestAus($this->dir . '/paket.zip');
        if ($m === null) {
            throw new RuntimeException('signatur');
        }
        if ($z['lauf'] === 'auto' && $m['v'] !== $z['ziel_v']) {
            throw new RuntimeException('version_passt_nicht');
        }
        $w = Wahl::manuell($z['von'], $m, PHP_VERSION);
        if (!$w['ok']) {
            throw new RuntimeException($w['code'] . ($w['stufe'] !== '' ? ':' . $w['stufe'] : ''));
        }
        $pfade = array_map('strval', array_keys($m['dateien']));
        $this->datenDirAusserhalb($pfade);
        $alt = $this->installiertesManifest();
        $loeschen = ($alt !== null) ? array_values(array_diff(array_map('strval', array_keys($alt['dateien'])), $pfade)) : array();
        $this->log('Package verified: signature ok, version ' . $z['von'] . ' -> ' . $m['v'] . ', ' . count($pfade)
            . ' files, required step: ' . ($m['stufe'] ? 'yes' : 'no') . ', php_min ' . $m['php_min'] . ' (running ' . PHP_VERSION . ')');
        $this->log($alt !== null ? 'Installed manifest found: version ' . $alt['v'] . ', ' . count($alt['dateien']) . ' files, '
            . count($loeschen) . ' orphaned after update' : 'No installed manifest - orphaned files will not be removed');
        $nicht = Dateien::schreibbar($this->root, array_merge($pfade, $loeschen));
        if (count($nicht) > 0) {
            throw new RuntimeException('rechte:' . implode(', ', array_slice($nicht, 0, 10)));
        }
        $this->log('Write permission check: ok (' . count(array_merge($pfade, $loeschen)) . ' paths below ' . $this->root . ')');
        $z['ziel_v'] = $m['v'];
        $z['manifest_neu'] = $m;
        $z['manifest_alt'] = $alt;
        $z['schritt'] = 'entpacken';
        $z['pos'] = 0;
        return $z;
    }

    private function entpacken(array $z, float $bis): array
    {
        $leser = new ZipLeser($this->dir . '/paket.zip');
        $dateien = $z['manifest_neu']['dateien'];
        $pfade = array_map('strval', array_keys($dateien));
        $n = count($pfade);
        for ($i = $z['pos']; $i < $n; $i++) {
            if ($i > $z['pos'] && microtime(true) >= $bis) {
                $z['pos'] = $i;
                return $z;
            }
            $p = $pfade[$i];
            $inhalt = $leser->lesen(self::PRAEFIX . $p);
            if ($inhalt === null) {
                throw new RuntimeException('fehlt_im_paket:' . $p);
            }
            if (hash('sha256', $inhalt) !== $dateien[$p]) {
                throw new RuntimeException('pruefsumme:' . $p);
            }
            Dateien::schreiben($this->dir . '/neu/' . $p, $inhalt);
            $this->log('Unpack ' . $p . ' (' . strlen($inhalt) . ' bytes, sha256 ok) -> ' . $this->dir . '/neu/' . $p);
        }
        // Das Manifest steht nicht in seiner eigenen Dateiliste (es kann sich
        // nicht selbst hashen) - ohne diese Zeile bliebe in der Installation
        // das ALTE liegen, und das naechste Update bestimmte verwaiste Dateien
        // gegen die falsche Liste. Geprueft wurde es in pruefen().
        $text = $leser->lesen(self::PRAEFIX . Manifest::PFAD);
        if ($text === null) {
            throw new RuntimeException('fehlt_im_paket:' . Manifest::PFAD);
        }
        Dateien::schreiben($this->dir . '/neu/' . Manifest::PFAD, $text);
        $this->log('Unpack ' . Manifest::PFAD . ' -> ' . $this->dir . '/neu/' . Manifest::PFAD);
        $z['gesichert'] = $this->zuSichern($z);
        $z['geaendert'] = array_values(array_unique(array_merge($z['geaendert'], $this->geaendert($z))));
        foreach ($this->geaendert($z) as $p) {
            $this->log('Locally modified, will be overwritten (kept in backup): ' . $this->root . '/' . $p);
        }
        $z['schritt'] = 'sichern';
        $z['pos'] = 0;
        return $z;
    }

    private function sichern(array $z, float $bis): array
    {
        $ziel = $this->dir . '/alt-' . $z['von'];
        if ($z['pos'] === 0) {
            Dateien::entfernen($ziel);
            $this->log('Backup of the current version to ' . $ziel . ' (' . count($z['gesichert']) . ' files)');
        }
        $root = $this->root;
        $z['pos'] = Dateien::kopieren($this->root, $ziel, $z['gesichert'], $z['pos'], $bis,
            function (string $p, int $bytes) use ($root, $ziel) {
                $this->log('Backup ' . $root . '/' . $p . ' -> ' . $ziel . '/' . $p . ' (' . $bytes . ' bytes)');
            });
        if ($z['pos'] < count($z['gesichert'])) {
            return $z;
        }
        $z['schritt'] = 'wartung';
        $z['pos'] = 0;
        return $z;
    }

    private function wartungAn(array $z, int $now): array
    {
        // Eingefroren wird der Code, der GERADE laeuft - das Verzeichnis, aus
        // dem diese Datei geladen wurde (lib/ der Installation), nicht ein
        // aus $this->root abgeleiteter Pfad.
        Lader::einfrieren(dirname(__DIR__), $this->dir . '/lauf');
        $this->log('Updater frozen: ' . dirname(__DIR__) . ' -> ' . $this->dir . '/lauf');
        if (@file_put_contents($this->flag, (string)$now) === false) {
            throw new RuntimeException('wartung_flag');
        }
        $this->log('Maintenance mode on (' . $this->flag . ') - agents get HTTP 503 until the update is done');
        $z['schritt'] = 'kopieren';
        $z['pos'] = 0;
        return $z;
    }

    private function kopieren(array $z, int $now, float $bis): array
    {
        @file_put_contents($this->flag, (string)$now);
        $pfade = array_map('strval', array_keys($z['manifest_neu']['dateien']));
        $root = $this->root;
        $protokoll = function (string $p, int $bytes) use ($root) {
            $this->log('Copy ' . $p . ' -> ' . $root . '/' . $p . ' (' . $bytes . ' bytes)');
        };
        $z['pos'] = Dateien::kopieren($this->dir . '/neu', $this->root, $pfade, $z['pos'], $bis, $protokoll);
        if ($z['pos'] < count($pfade)) {
            return $z;
        }
        if ($z['manifest_alt'] !== null) {
            Dateien::loeschen($this->root, array_values(array_diff(
                array_map('strval', array_keys($z['manifest_alt']['dateien'])), $pfade)),
                function (string $p) use ($root) {
                    $this->log('Delete orphan ' . $root . '/' . $p);
                });
        }
        // Zuletzt das Manifest: Erst wenn alle Dateien liegen, beschreibt es
        // die Installation.
        Dateien::kopieren($this->dir . '/neu', $this->root, array(Manifest::PFAD), 0, 0.0, $protokoll);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        $z['schritt'] = 'migrieren';
        $z['pos'] = 0;
        return $z;
    }

    private function migrierenSchritt(array $z, int $now): array
    {
        @file_put_contents($this->flag, (string)$now);
        if ($z['versuche'] === 0) {
            $this->log('Migrations: applying pending database schema files (new code)');
        }
        $offen = call_user_func($this->migrieren);
        if (count($offen) === 0) {
            $this->log('Migrations: database schema up to date');
            $z['schritt'] = 'abschluss';
            return $z;
        }
        $this->log('Migrations: still pending (lock busy?): ' . implode(', ', $offen));
        $z['versuche']++;
        if ($z['versuche'] >= self::MIGRATION_VERSUCHE) {
            throw new RuntimeException('migration_sperre');
        }
        return $z;
    }

    private function abschluss(array $z): array
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        clearstatcache();
        $ab = Dateien::abweichend($this->root, $z['manifest_neu']['dateien']);
        if (count($ab) > 0) {
            throw new RuntimeException('selbsttest:' . implode(', ', array_slice($ab, 0, 10)));
        }
        if (Version::aktuell($this->root . '/lib/VERSION') !== $z['ziel_v']) {
            throw new RuntimeException('selbsttest:version');
        }
        $this->log('Self-test: ' . count($z['manifest_neu']['dateien']) . ' files match the manifest, lib/VERSION = ' . $z['ziel_v']);
        $this->aufraeumen();
        $this->log('Maintenance mode off; temporary files removed (' . $this->dir . '/neu, /lauf, /paket.zip)');
        $this->alteSicherungenLoeschen('alt-' . $z['von']);
        $this->log('Backup of the previous version kept in ' . $this->dir . '/alt-' . $z['von']);
        if ($z['lauf'] === 'auto' && count($z['weitere']) > 0) {
            $this->log('Version ' . $z['ziel_v'] . ' installed; continuing with ' . $z['weitere'][0]['v']);
            $z['stufe_nr'] = (int)($z['stufe_nr'] ?? 0) + 1;
            $naechstes = array_shift($z['weitere']);
            $z['von'] = $z['ziel_v'];
            $z['ziel'] = $naechstes;
            $z['ziel_v'] = $naechstes['v'];
            $z['manifest_neu'] = null;
            $z['manifest_alt'] = null;
            $z['gesichert'] = array();
            $z['pos'] = 0;
            $z['versuche'] = 0;
            $z['schritt'] = 'laden';
            return $z;
        }
        $this->log('Update finished: ' . $z['start_v'] . ' -> ' . $z['ziel_v']);
        $z['schritt'] = 'fertig';
        return $z;
    }

    private function scheitern(array $z, string $grund): array
    {
        $z['fehler'] = $grund;
        $z['fehler_schritt'] = $z['schritt'];
        $this->log('ERROR in step ' . $z['schritt'] . ': ' . $grund);
        if (in_array($z['schritt'], self::NACH_AENDERUNG, true)) {
            $this->log('Rolling back to ' . $z['von'] . ' from ' . $this->dir . '/alt-' . $z['von']);
            try {
                $this->zurueck($z);
            } catch (Throwable $e) {
                // Das Flag bleibt stehen und verfaellt nach 30 Minuten; der
                // Reiter bietet "Alten Stand wiederherstellen" an.
                $z['fehler'] .= ' / rueckfall: ' . $e->getMessage();
                $z['schritt'] = 'fehler';
                $this->log('ROLLBACK FAILED: ' . $e->getMessage() . ' - maintenance mode stays on');
                return $z;
            }
            $z['schritt'] = 'zurueckgespielt';
            $this->log('Rolled back to ' . $z['von']);
        } else {
            $z['schritt'] = 'fehler';
            $this->log('Update aborted before any change to the installation');
        }
        $this->aufraeumen();
        $this->log('Maintenance mode off; temporary files removed');
        return $z;
    }

    private function zurueck(array $z): void
    {
        $alt = $this->dir . '/alt-' . $z['von'];
        $root = $this->root;
        $geloescht = function (string $p) use ($root) {
            $this->log('Delete new file ' . $root . '/' . $p);
        };
        foreach ($z['gesichert'] as $p) {
            $inhalt = @file_get_contents($alt . '/' . $p);
            if ($inhalt === false) {
                throw new RuntimeException('sicherung_fehlt:' . $p);
            }
            Dateien::schreiben($this->root . '/' . $p, $inhalt);
            $this->log('Restore ' . $this->root . '/' . $p . ' <- ' . $alt . '/' . $p);
        }
        if ($z['manifest_neu'] !== null) {
            Dateien::loeschen($this->root, array_values(array_diff(
                array_map('strval', array_keys($z['manifest_neu']['dateien'])), $z['gesichert'])), $geloescht);
        }
        // Gab es vorher kein Manifest, darf auch keines zurueckbleiben - es
        // beschriebe Dateien, die nach dem Rueckfall nicht mehr da sind.
        if (!in_array(Manifest::PFAD, $z['gesichert'], true)) {
            Dateien::loeschen($this->root, array(Manifest::PFAD), $geloescht);
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    // ------------------------------------------------------------------

    private function neu(string $lauf, string $von, ?array $ziel, array $weitere, string $schritt, int $now): array
    {
        return array(
            'lauf' => $lauf, 'schritt' => $schritt, 'start_v' => $von, 'von' => $von,
            'ziel' => $ziel, 'ziel_v' => $ziel !== null ? $ziel['v'] : '', 'weitere' => $weitere, 'basis' => '',
            'pos' => 0, 'versuche' => 0, 'manifest_neu' => null, 'manifest_alt' => null,
            'gesichert' => array(), 'geaendert' => array(), 'fehler' => '', 'fehler_schritt' => '',
            'gemeldet' => false, 'start' => $now, 'aktualisiert' => $now,
        );
    }

    private function speichern(array $z): void
    {
        Dateien::schreiben($this->dir . '/zustand.json', (string)json_encode($z, JSON_UNESCAPED_SLASHES));
    }

    /** Vor einem neuen Lauf: Reste eines frueheren weg, Sicherungen bleiben. */
    private function vorbereiten(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            throw new RuntimeException('update_verzeichnis');
        }
        $this->aufraeumen();
        @unlink($this->dir . '/zustand.json');
        @unlink($this->logPfad());   // das Protokoll gilt je Lauf
    }

    private function aufraeumen(): void
    {
        @unlink($this->flag);
        Dateien::entfernen($this->dir . '/neu');
        Dateien::entfernen($this->dir . '/lauf');
        @unlink($this->dir . '/paket.zip');
    }

    private function alteSicherungenLoeschen(string $behalten): void
    {
        $alle = glob($this->dir . '/alt-*');
        foreach ($alle === false ? array() : $alle as $d) {
            if (basename($d) !== $behalten) {
                Dateien::entfernen($d);
            }
        }
    }

    private function manifestAus(string $zip): ?array
    {
        try {
            $text = (new ZipLeser($zip))->lesen(self::PRAEFIX . Manifest::PFAD);
        } catch (Throwable $e) {
            return null;
        }
        return $text === null ? null : Manifest::manifest($text, $this->pub);
    }

    private function installiertesManifest(): ?array
    {
        $t = @file_get_contents($this->root . '/' . Manifest::PFAD);
        return $t === false ? null : Manifest::manifest($t, $this->pub);
    }

    private function datenDirAusserhalb(array $pfade): void
    {
        $r = realpath($this->root);
        $d = realpath(dirname($this->dir));
        if ($r === false || $d === false || strpos($d . '/', $r . '/') !== 0) {
            return;
        }
        $rel = substr($d, strlen($r) + 1) . '/';
        foreach ($pfade as $p) {
            if (strpos($p . '/', $rel) === 0) {
                throw new RuntimeException('datenverzeichnis_im_paket');
            }
        }
    }

    /** Alles, was das Kopieren oder Loeschen trifft und heute existiert. */
    private function zuSichern(array $z): array
    {
        $kand = array_map('strval', array_keys($z['manifest_neu']['dateien']));
        if ($z['manifest_alt'] !== null) {
            $kand = array_merge($kand, array_map('strval', array_keys($z['manifest_alt']['dateien'])));
        }
        $kand[] = Manifest::PFAD;
        $out = array();
        foreach (array_unique($kand) as $p) {
            if (is_file($this->root . '/' . $p)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** Paketdateien, die von Hand geaendert wurden, und fremde Dateien, die das neue Paket ueberschreibt. */
    private function geaendert(array $z): array
    {
        if ($z['manifest_alt'] === null) {
            return array();
        }
        $alt = $z['manifest_alt']['dateien'];
        $neu = $z['manifest_neu']['dateien'];
        $out = array();
        foreach ($z['gesichert'] as $p) {
            $ist = Dateien::hash($this->root . '/' . $p);
            if (isset($alt[$p]) ? $ist !== $alt[$p] : (isset($neu[$p]) && $ist !== $neu[$p])) {
                $out[] = $p;
            }
        }
        return $out;
    }
}
