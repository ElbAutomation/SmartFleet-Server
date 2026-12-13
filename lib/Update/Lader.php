<?php
// Laedt die Klassen des Updaters - waehrend eines Laufs aus der Kopie unter
// <data_dir>/update/lauf/, sonst aus lib/ (Spec 2026-09-28-server-updates,
// Abschnitt 9.2).
//
// WARUM: Schritt "kopieren" ersetzt lib/. Laese der naechste Aufruf die
// Zustandsmaschine aus lib/, liefe ab dort eine andere Fassung von ihr.
//
// REGEL: Keine andere Datei bindet die Dateien aus DATEIEN direkt ein - sonst
// kaeme es zu "Cannot declare class", sobald die Laufkopie aktiv ist
// (geprueft in t_180_wartung_einstiege.php).
declare(strict_types=1);

namespace FM\Update;

use PDO;
use Throwable;

final class Lader
{
    const DATEIEN = array(
        'Update/Dateien.php', 'Update/Paketinfo.php', 'Update/Github.php', 'Update/Wahl.php',
        'Update/Fenster.php', 'Update/ZipLeser.php', 'Update/Quelle.php', 'Update/Ablauf.php',
    );

    /** Basis und Stand, aus denen dieser Prozess die Klassen geladen hat. */
    private static $geladen = null;

    public static function basis(string $libDir, string $laufDir): string
    {
        return is_file($laufDir . '/Update/Ablauf.php') ? $laufDir : $libDir;
    }

    /**
     * Liegt noch der Code, den dieser Prozess geladen hat? Jeder Poll ist ein
     * eigener Prozess und laedt die Klassen vor der Sperre. Wer sie bekommt,
     * nachdem ein anderer die Laufkopie angelegt oder entfernt hat, faehrt mit
     * einer fremden Fassung weiter - beim Kettenupdate 1.6.1 -> 1.6.2 -> 1.6.3
     * fror er Stufe 2 aus der schon geloeschten Laufkopie von Stufe 1 ein
     * ("lauf_kopie:Umschlag.php", testapp 2026-10-27). Er laesst die Scheibe
     * dem naechsten Aufruf.
     */
    public static function frisch(string $libDir, string $laufDir): bool
    {
        if (self::$geladen === null) {
            return true;
        }
        clearstatcache();
        $basis = self::basis($libDir, $laufDir);
        return self::$geladen === array($basis, self::stand($basis));
    }

    private static function stand(string $dir): string
    {
        // Dateien::schreiben ersetzt per rename - eine neue Datei hat einen
        // neuen Inode, auch in derselben Sekunde.
        $f = $dir . '/Update/Ablauf.php';
        return @filemtime($f) . ':' . @fileinode($f);
    }

    public static function laden(string $libDir, string $laufDir): void
    {
        // Einmal je Prozess: Innerhalb eines Aufrufs kann die Laufkopie
        // entstehen (Schritt "wartung") oder verschwinden (Abschluss). Ein
        // zweites laden() wuerde dieselben Klassen dann aus dem anderen
        // Verzeichnis deklarieren - "Cannot declare class", ein Fatal Error.
        // Wer einmal geladen hat, arbeitet mit dieser Fassung weiter.
        if (class_exists(Ablauf::class, false)) {
            return;
        }
        $basis = self::basis($libDir, $laufDir);
        self::$geladen = array($basis, self::stand($basis));
        require_once $libDir . '/B64.php';
        require_once $libDir . '/Ed.php';
        require_once $libDir . '/Version.php';
        // Nach dem Kopieren ist DIESER Lader der neue, die Laufkopie aber die
        // alte. Massgeblich fuer sie ist deshalb ihre eigene Dateiliste; was
        // der neue Lader zusaetzlich kennt, kommt aus lib/ (Review,
        // Important 5). Die Schnittstelle Ablauf <-> UpdatePlaner/update-api
        // bleibt trotzdem nur abwaertskompatibel aenderbar, siehe
        // docs/projekt/server-updates.md.
        $ausLauf = array();
        if ($basis === $laufDir) {
            $liste = json_decode((string)@file_get_contents($laufDir . '/dateien.json'), true);
            foreach (is_array($liste) ? $liste : self::DATEIEN as $d) {
                if (is_string($d) && is_file($laufDir . '/' . $d)) {
                    require_once $laufDir . '/' . $d;
                    $ausLauf[] = $d;
                }
            }
        }
        foreach (self::DATEIEN as $d) {
            if (!in_array($d, $ausLauf, true)) {
                require_once $libDir . '/' . $d;
            }
        }
    }

    public static function einfrieren(string $libDir, string $laufDir): void
    {
        // Die Liste zuerst: Sobald Update/Ablauf.php (die letzte Datei)
        // liegt, schaltet basis() auf die Laufkopie um.
        Dateien::schreiben($laufDir . '/dateien.json', (string)json_encode(self::DATEIEN));
        foreach (self::DATEIEN as $d) {
            $inhalt = @file_get_contents($libDir . '/' . $d);
            if ($inhalt === false) {
                throw new \RuntimeException('lauf_kopie:' . $d);
            }
            Dateien::schreiben($laufDir . '/' . $d, $inhalt);
        }
    }

    public static function auftauen(string $laufDir): void
    {
        Dateien::entfernen($laufDir);
    }

    public static function sperrName(PDO $pdo): string
    {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        return 'fm_upd_' . substr(sha1((string)$db), 0, 16);
    }

    /** Ohne Warten: Wer die Sperre nicht bekommt, ueberlaesst die Arbeit dem anderen. */
    public static function sperren(PDO $pdo): bool
    {
        $st = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $st->execute(array(self::sperrName($pdo)));
        return (int)$st->fetchColumn() === 1;
    }

    public static function entsperren(PDO $pdo): void
    {
        $st = $pdo->prepare('DO RELEASE_LOCK(?)');
        $st->execute(array(self::sperrName($pdo)));
    }

    /**
     * Fuer api/sync.php im Wartungsmodus: eine Scheibe des laufenden Updates.
     * Erwartet, dass der Aufrufer B64, Ed, Config, Db, Version und ReleaseKey
     * geladen hat.
     */
    public static function weiterInWartung(string $root, array $cfg, PDO $pdo, int $now): void
    {
        if (!isset($cfg['data_dir']) || !is_string($cfg['data_dir']) || $cfg['data_dir'] === '') {
            return;
        }
        if (!self::sperren($pdo)) {
            return;
        }
        try {
            $laufDir = rtrim($cfg['data_dir'], '/') . '/update/lauf';
            self::laden($root . '/lib', $laufDir);
            if (!self::frisch($root . '/lib', $laufDir)) {
                return;
            }
            $ab = Ablauf::fuerInstallation($root, $cfg, $pdo);
            if ($ab->laeuft()) {
                $ab->schritt($now, 8.0);
            }
        } catch (Throwable $e) {
            error_log('fm update: Scheibe im Wartungsmodus gescheitert: ' . $e->getMessage());
        } finally {
            self::entsperren($pdo);
        }
    }
}
