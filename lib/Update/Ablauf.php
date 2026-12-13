<?php
// Die Zustandsmaschine eines Server-Updates (Spec 2026-09-28-server-updates,
// Abschnitt 9). Jeder Aufruf von schritt() arbeitet hoechstens $budget
// Sekunden, mindestens aber einen Teilschritt; der Zustand liegt in
// <data_dir>/update/zustand.json, damit der naechste Aufruf - ein Poll oder
// der offene Reiter - an derselben Stelle weitermacht.
//
// Paket ist das Quellarchiv eines GitHub-Releases (Github::paketUrl), alles
// unter einem Oberordner; lib/UPDATE.txt darin nennt PHP-Mindestversion und
// Pflichtstufe. Verwaiste Dateien bleiben liegen.
//
// Schritte: laden -> pruefen -> entpacken -> sichern ->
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
    const MAX_PAKET = 67108864;
    /** Zeitgrenze eines Downloads in Sekunden. */
    const LADE_SEKUNDEN = 20;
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
    /** @var callable */
    private $migrieren;
    /** @var callable laden(url, ziel, max, sekunden) wie Quelle::laden */
    private $laden;
    /** @var string */
    private $flag;
    /** @var string[] absolute Pfade, die nie als verwaist gelten (Datenverzeichnis, Ablage) */
    private $ausnahmen;

    /** @param string[] $ausnahmen weitere Pfade wie storage_dir; das Datenverzeichnis zaehlt immer dazu */
    public function __construct(string $root, string $dataDir, callable $migrieren, callable $laden, ?string $flag = null,
                                array $ausnahmen = array())
    {
        $this->ausnahmen = array_merge(array(rtrim($dataDir, '/')), $ausnahmen);
        $this->root = rtrim($root, '/');
        $this->dir = rtrim($dataDir, '/') . '/update';
        $this->migrieren = $migrieren;
        $this->laden = $laden;
        $this->flag = $flag !== null ? $flag : $this->root . '/lib/wartung.flag';
    }

    /**
     * Fuer die laufende Installation: Migration mit dem (dann neuen) Db, Abruf
     * ueber Quelle. Die Form dieses Aufrufs (drei Argumente) bleibt: Waehrend
     * eines Laufs ruft der neue UpdatePlaner die eingefrorene Fassung des
     * alten Stands auf.
     */
    public static function fuerInstallation(string $root, array $cfg, PDO $pdo, ?callable $laden = null): self
    {
        $data = (isset($cfg['data_dir']) && is_string($cfg['data_dir'])) ? $cfg['data_dir'] : '';
        if ($data === '') {
            throw new RuntimeException('data_dir fehlt');
        }
        $migrieren = function () use ($pdo): array {
            \FM\Db::migrate($pdo, 8);
            return \FM\Db::ausstehend($pdo);
        };
        $ablage = (isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== '')
            ? array($cfg['storage_dir']) : array();
        return new self($root, $data, $migrieren, $laden !== null ? $laden : array(Quelle::class, 'laden'), null, $ablage);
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
        if (in_array($z['schritt'], array('entpacken', 'kopieren'), true) && !empty($z['dateien'])) {
            $teil = $z['pos'] / count($z['dateien']);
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

    /** @param array $ziele ['v' => x.y.z] in Einspielreihenfolge (Wahl::ziele), $repo wie Github::repo */
    public function starteAuto(array $ziele, string $repo, string $installiert, int $now): array
    {
        return $this->starten('auto', $ziele, $repo, $installiert, $now);
    }

    /** "Jetzt aktualisieren" im Reiter: wie automatisch, aber ohne Fenster und ohne Sperre der Version. */
    public function starteManuell(array $ziele, string $repo, string $installiert, int $now): array
    {
        return $this->starten('manuell', $ziele, $repo, $installiert, $now);
    }

    private function starten(string $lauf, array $ziele, string $repo, string $installiert, int $now): array
    {
        if ($this->gesperrt()) {
            return array('ok' => false, 'code' => $this->laeuft() ? 'laeuft' : 'rueckfall_offen');
        }
        if (count($ziele) === 0) {
            return array('ok' => false, 'code' => 'nichts');
        }
        $this->vorbereiten();
        $this->log('Update started (' . ($lauf === 'auto' ? 'automatic' : 'manual') . '). Installed version ' . $installiert . ', installation ' . $this->root);
        $this->log('Versions to install in order: ' . implode(', ', array_column($ziele, 'v')));
        $gesamt = count($ziele);
        $erstes = array_shift($ziele);
        $z = $this->neu($lauf, $installiert, $erstes, $ziele, 'laden', $now);
        $z['repo'] = $repo;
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
            // Ein gescheiterter Download wird erst im naechsten Aufruf wiederholt.
            if (($vorher === 'kopieren' && $z['schritt'] === 'migrieren')
                || ($vorher === 'laden' && $z['schritt'] === 'laden')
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
        if ($z === null || empty($z['dateien'])) {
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
                return $this->laden($z);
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

    private function laden(array $z): array
    {
        $pfad = $this->dir . '/paket.zip';
        $url = Github::paketUrl((string)$z['repo'], (string)$z['ziel_v']);
        $r = call_user_func($this->laden, $url, $pfad, self::MAX_PAKET, self::LADE_SEKUNDEN);
        if (empty($r['ok'])) {
            // Ein Aussetzer (Zeitueberschreitung, kurzer Netzfehler) ist
            // kein Grund, den Lauf zu beenden: Der naechste Aufruf versucht
            // es erneut, erst nach LADE_VERSUCHE am Stueck ist Schluss - noch
            // vor jeder Aenderung an der Installation.
            $z['versuche']++;
            $status = isset($r['status']) ? (int)$r['status'] : 0;
            $this->log('Download ' . $url . ' failed (HTTP ' . $status . '), attempt ' . $z['versuche'] . '/' . self::LADE_VERSUCHE);
            if ($z['versuche'] >= self::LADE_VERSUCHE) {
                throw new RuntimeException('download_http_' . $status);
            }
            return $z;
        }
        $z['versuche'] = 0;
        $this->log('Download ' . $url . ' -> ' . $pfad . ' (' . (int)$r['bytes'] . ' bytes)');
        $z['schritt'] = 'pruefen';
        return $z;
    }

    private function pruefen(array $z): array
    {
        $leser = new ZipLeser($this->dir . '/paket.zip');
        $namen = $leser->namen();
        $praefix = Paketinfo::praefix($namen);
        if ($praefix === null) {
            throw new RuntimeException('paket_aufbau');
        }
        $dateien = Paketinfo::dateien($namen, $praefix);
        foreach ($dateien as $p) {
            if (!Paketinfo::pfadSicher($p)) {
                throw new RuntimeException('pfad:' . $p);
            }
        }
        $version = $leser->lesen($praefix . 'lib/VERSION');
        if ($version === null || trim($version) !== $z['ziel_v']) {
            throw new RuntimeException('version_passt_nicht');
        }
        $text = $leser->lesen($praefix . Paketinfo::PFAD);
        $info = Paketinfo::lesen($text === null ? '' : $text);
        if ($info === null) {
            throw new RuntimeException('paketinfo');
        }
        if (version_compare(PHP_VERSION, $info['php_min'], '<')) {
            throw new RuntimeException('php:' . $info['php_min']);
        }
        $stufe = $info['pflichtstufe'];
        if ($stufe !== '' && Version::vergleiche($z['von'], $stufe) < 0 && Version::vergleiche($stufe, $z['ziel_v']) < 0) {
            // Erst die Pflichtstufe, dann dieses Paket - noch vor jeder
            // Aenderung an der Installation.
            $this->log('Version ' . $z['ziel_v'] . ' requires ' . $stufe . ' first - installing ' . $stufe);
            array_unshift($z['weitere'], $z['ziel']);
            $z['ziel'] = array('v' => $stufe);
            $z['ziel_v'] = $stufe;
            $z['stufen_gesamt'] = (int)($z['stufen_gesamt'] ?? 1) + 1;
            @unlink($this->dir . '/paket.zip');
            $z['versuche'] = 0;
            $z['schritt'] = 'laden';
            return $z;
        }
        $this->datenDirAusserhalb($dateien);
        $this->log('Package checked: version ' . $z['von'] . ' -> ' . $z['ziel_v'] . ', ' . count($dateien)
            . ' files below ' . $praefix . ', required step: ' . ($stufe !== '' ? $stufe : 'none')
            . ', php_min ' . $info['php_min'] . ' (running ' . PHP_VERSION . ')');
        $nicht = Dateien::schreibbar($this->root, $dateien);
        if (count($nicht) > 0) {
            throw new RuntimeException('rechte:' . implode(', ', array_slice($nicht, 0, 10)));
        }
        $this->log('Write permission check: ok (' . count($dateien) . ' paths below ' . $this->root . ')');
        $z['praefix'] = $praefix;
        $z['dateien'] = $dateien;
        $z['hashes'] = array();
        $z['schritt'] = 'entpacken';
        $z['pos'] = 0;
        return $z;
    }

    private function entpacken(array $z, float $bis): array
    {
        $leser = new ZipLeser($this->dir . '/paket.zip');
        $pfade = $z['dateien'];
        $n = count($pfade);
        for ($i = $z['pos']; $i < $n; $i++) {
            if ($i > $z['pos'] && microtime(true) >= $bis) {
                $z['pos'] = $i;
                return $z;
            }
            $p = $pfade[$i];
            $inhalt = $leser->lesen($z['praefix'] . $p);
            if ($inhalt === null) {
                throw new RuntimeException('fehlt_im_paket:' . $p);
            }
            Dateien::schreiben($this->dir . '/neu/' . $p, $inhalt);
            $z['hashes'][$p] = hash('sha256', $inhalt);
            $this->log('Unpack ' . $p . ' (' . strlen($inhalt) . ' bytes) -> ' . $this->dir . '/neu/' . $p);
        }
        $z['gesichert'] = $this->zuSichern($z);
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
        $pfade = $z['dateien'];
        $root = $this->root;
        $protokoll = function (string $p, int $bytes) use ($root) {
            $this->log('Copy ' . $p . ' -> ' . $root . '/' . $p . ' (' . $bytes . ' bytes)');
        };
        $z['pos'] = Dateien::kopieren($this->dir . '/neu', $this->root, $pfade, $z['pos'], $bis, $protokoll);
        if ($z['pos'] < count($pfade)) {
            return $z;
        }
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
        $ab = Dateien::abweichend($this->root, $z['hashes']);
        if (count($ab) > 0) {
            throw new RuntimeException('selbsttest:' . implode(', ', array_slice($ab, 0, 10)));
        }
        if (Version::aktuell($this->root . '/lib/VERSION') !== $z['ziel_v']) {
            throw new RuntimeException('selbsttest:version');
        }
        $this->log('Self-test: ' . count($z['hashes']) . ' files match the package, lib/VERSION = ' . $z['ziel_v']);
        $this->aufraeumen();
        $this->log('Maintenance mode off; temporary files removed (' . $this->dir . '/neu, /lauf, /paket.zip)');
        $this->alteSicherungenLoeschen('alt-' . $z['von']);
        $this->log('Backup of the previous version kept in ' . $this->dir . '/alt-' . $z['von']);
        // Verwaiste Dateien werden gemeldet, nie geloescht: Was nicht im
        // Paket steht, kann auch eine eigene Datei des Betreibers sein.
        $z['verwaist'] = self::verwaist($this->root, $z['dateien'], $this->ausnahmen);
        foreach ($z['verwaist'] as $p) {
            $this->log('Orphaned (not deleted): ' . $p);
        }
        if (count($z['weitere']) > 0) {
            $this->log('Version ' . $z['ziel_v'] . ' installed; continuing with ' . $z['weitere'][0]['v']);
            $z['stufe_nr'] = (int)($z['stufe_nr'] ?? 0) + 1;
            $naechstes = array_shift($z['weitere']);
            $z['von'] = $z['ziel_v'];
            $z['ziel'] = $naechstes;
            $z['ziel_v'] = $naechstes['v'];
            $z['praefix'] = '';
            $z['dateien'] = array();
            $z['hashes'] = array();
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
        // Was das Paket neu angelegt hat, gab es vorher nicht.
        Dateien::loeschen($this->root, array_values(array_diff($z['dateien'], $z['gesichert'])), $geloescht);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    // ------------------------------------------------------------------

    private function neu(string $lauf, string $von, ?array $ziel, array $weitere, string $schritt, int $now): array
    {
        return array(
            'lauf' => $lauf, 'schritt' => $schritt, 'start_v' => $von, 'von' => $von,
            'ziel' => $ziel, 'ziel_v' => $ziel !== null ? $ziel['v'] : '', 'weitere' => $weitere, 'repo' => '',
            'pos' => 0, 'versuche' => 0, 'praefix' => '', 'dateien' => array(), 'hashes' => array(),
            'gesichert' => array(), 'verwaist' => array(), 'fehler' => '', 'fehler_schritt' => '',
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

    /**
     * Dateien unter den obersten Ordnern des Pakets, die nicht im Paket
     * stehen - sortiert, relativ zu $root. Dateien oben in $root (config.php)
     * und alles unter $ausnahmen (absolute Pfade: Datenverzeichnis, Ablage,
     * Laufkopie) zaehlen nie.
     *
     * @param string[] $dateien Pfade des Pakets, relativ
     * @param string[] $ausnahmen absolute Pfade
     */
    public static function verwaist(string $root, array $dateien, array $ausnahmen): array
    {
        $root = rtrim($root, '/');
        $aus = array();
        foreach ($ausnahmen as $a) {
            $echt = realpath((string)$a);
            if ($echt !== false) {
                $aus[] = rtrim($echt, '/');
            }
        }
        $imPaket = array_flip($dateien);
        $ordner = array();
        foreach ($dateien as $p) {
            $i = strpos((string)$p, '/');
            if ($i !== false) {
                $ordner[substr((string)$p, 0, $i)] = true;
            }
        }
        $out = array();
        foreach (array_keys($ordner) as $o) {
            $basis = $root . '/' . $o;
            if (!is_dir($basis) || is_link($basis)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($basis, \FilesystemIterator::SKIP_DOTS),
                function (\SplFileInfo $f) use ($aus): bool {
                    $echt = $f->getRealPath();
                    foreach ($aus as $a) {
                        if ($echt === $a || ($echt !== false && strpos($echt, $a . '/') === 0)) {
                            return false;
                        }
                    }
                    return !$f->isLink() || !$f->isDir();
                }
            ));
            foreach ($it as $f) {
                if (!$f->isFile()) {
                    continue;
                }
                $rel = $o . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($basis) + 1));
                if (!isset($imPaket[$rel])) {
                    $out[] = $rel;
                }
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /** Alles, was das Kopieren trifft und heute existiert. */
    private function zuSichern(array $z): array
    {
        $out = array();
        foreach ($z['dateien'] as $p) {
            if (is_file($this->root . '/' . $p)) {
                $out[] = $p;
            }
        }
        return $out;
    }
}
