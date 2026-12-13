<?php
// Datenbankzugang und Schemawanderung.
//
// Kurze Verbindungen, keine persistenten: der kleinste gemeinsame Nenner sind
// zehn gleichzeitige Verbindungen, und eine persistente wuerde davon eine
// dauerhaft belegen.
declare(strict_types=1);

namespace FM;

use PDO;
use RuntimeException;

require_once __DIR__ . '/PrefixedPdo.php';

final class Db
{
    /**
     * Verbindet und wendet dabei ELEGANT den Tabellen-Prefix an: statt an
     * jeder der rund 175 Stellen im Server, die "fm_xyz" in SQL schreiben,
     * etwas zu aendern, ersetzt PrefixedPdo den Text "fm_" durch den
     * konfigurierten Prefix, BEVOR er an die Datenbank geht - einmalig, in
     * genau dieser einen Klasse. Jede andere Datei im Projekt schreibt
     * weiter "fm_site" etc., unveraendert.
     *
     * cfg['table_prefix'] fehlt bei jeder Installation vor dieser Aenderung
     * (altes config.php, Testdatenbanken, der E2E-Durchstich) - dort bleibt
     * es beim bisherigen "fm_", keine Migration noetig. Nur eine ueber
     * setup.php NEU eingerichtete Installation traegt einen anderen Wert,
     * typischerweise "smartfleet_" (Voreinstellung dort).
     */
    public static function connect(array $cfg): PDO
    {
        $prefix = (isset($cfg['table_prefix']) && $cfg['table_prefix'] !== '')
            ? $cfg['table_prefix'] : 'fm_';
        $pdo = new PrefixedPdo($cfg['dsn'], (string)$cfg['user'], (string)$cfg['pass'], array(
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_PERSISTENT         => false,
        ), $prefix);
        // Zeit immer UTC, unabhaengig davon, wie der Hoster den Server stellt.
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    /**
     * Zerlegt eine SQL-Datei in einzelne Anweisungen.
     *
     * Kein vollstaendiger SQL-Tokenizer: Kommentare werden entfernt, bevor an
     * Semikolons zerlegt wird, damit weder ein Zeilenkommentar noch ein
     * mehrzeiliger Blockkommentar beeinflusst, wo eine Anweisung endet oder
     * anfaengt. "--"-Kommentare werden nur erkannt, wenn "--" (nach optionalem
     * Whitespace) am Zeilenanfang steht - ein "--" mitten in einem
     * String-Literal bleibt so unangetastet.
     *
     * Verbleibende Einschraenkung: ein Semikolon INNERHALB eines
     * String-Literals wuerde die Anweisung trotzdem an der falschen Stelle
     * zerreissen. Schemadateien duerfen deshalb keine Semikolons in
     * String-Literalen enthalten - fuer DDL (CREATE TABLE etc.) ist das keine
     * praktische Einschraenkung, sollte aber bei kuenftigen Migrationen mit
     * DML-Anweisungen im Kopf behalten werden.
     *
     * Die gleiche Einschraenkung gilt fuer Blockkommentare: einer INNERHALB
     * eines String-Literals wird ebenso kommentarlos entfernt, und das faellt
     * nicht wie beim Semikolon durch einen Fehler auf, sondern verfaelscht
     * den Stringinhalt still (z.B. wird VALUES('a KOMMENTAR c') zu
     * VALUES('a  c'), wobei KOMMENTAR fuer einen Block-Kommentar steht).
     *
     * @return array Liste nicht-leerer Anweisungen, ohne Kommentare/Whitespace
     */
    public static function splitStatements(string $sql): array
    {
        // "--"-Kommentarzeilen entfernen (nur wenn "--" am Zeilenanfang steht).
        $sql = preg_replace('/^[ \t]*--.*$/m', '', $sql);
        // "/* ... */"-Bloecke entfernen, auch ueber mehrere Zeilen hinweg.
        $sql = preg_replace('#/\*.*?\*/#s', '', $sql);

        $out = array();
        foreach (explode(';', $sql) as $frag) {
            $frag = trim($frag);
            if ($frag !== '') {
                $out[] = $frag;
            }
        }
        return $out;
    }

    /**
     * Wendet alle noch nicht angewandten Dateien aus schema/ an - unter einer
     * Datenbanksperre (Spec 2026-09-28-server-updates, Abschnitt 10): Ohne sie
     * konnten zwei gleichzeitige Aufrufe dieselbe Datei anwenden, und das
     * zweite "ALTER TABLE ... ADD" scheiterte. Wer die Sperre binnen $warten
     * Sekunden nicht bekommt, wendet nichts an und liefert array() - ob noch
     * etwas aussteht, sagt ausstehend().
     *
     * Die Buchfuehrung wird nach JEDER Datei geschrieben: Scheitert Datei 3,
     * sind 1 und 2 vermerkt und werden beim naechsten Lauf nicht wiederholt.
     *
     * Die Grundlage (GRUNDLAGE) fasst die Migrationen bis 1.7.3 zusammen. Hat
     * eine Datenbank schon Eintraege, laeuft sie nicht: Stehen alle alten
     * Namen aus schema/alt/namen.txt in der Buchfuehrung, wird sie nur
     * eingetragen; sonst bricht migrate() mit "schema_pflichtstufe:1.7.3" ab,
     * ohne etwas zu veraendern.
     *
     * @return array Namen der angewandten Dateien
     * @throws RuntimeException schema_pflichtstufe:<version>
     */
    public static function migrate(PDO $pdo, int $warten = 2, ?string $schemaDir = null): array
    {
        self::metaTabelle($pdo);
        $name = self::migrationsSperre($pdo);
        $st = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $st->execute(array($name, $warten));
        if ((int)$st->fetchColumn() !== 1) {
            return array();
        }
        try {
            $done = self::angewandt($pdo);
            $applied = array();
            foreach (self::schemaDateien($schemaDir) as $f) {
                $datei = basename($f);
                if (in_array($datei, $done, true)) {
                    continue;
                }
                if ($datei === self::GRUNDLAGE && $done) {
                    self::altstandPruefen($done, dirname($f));
                    $done[] = $datei;
                    self::buchen($pdo, $done);
                    continue;
                }
                $sql = file_get_contents($f);
                if ($sql === false) {
                    throw new RuntimeException('Schemadatei nicht lesbar: ' . $datei);
                }
                // Einzelne Anweisungen: MySQL kann ueber PDO nicht zuverlaessig
                // mehrere auf einmal, wenn Emulation aus ist.
                foreach (self::splitStatements($sql) as $stmt) {
                    $pdo->exec($stmt);
                }
                $done[]    = $datei;
                $applied[] = $datei;
                self::buchen($pdo, $done);
            }
            return $applied;
        } finally {
            $pdo->prepare('DO RELEASE_LOCK(?)')->execute(array($name));
        }
    }

    /**
     * migrate() nur, wenn eine Schemadatei aussteht (Serveroptimierung M18):
     * settings.php rief migrate() bei jedem Aufruf - CREATE TABLE IF NOT
     * EXISTS, SELECT DATABASE(), GET_LOCK bis 2 s, RELEASE_LOCK. Jetzt
     * zuerst eine Abfrage gegen die Buchfuehrung; fehlt fm_meta noch (frische
     * Installation), laeuft migrate() wie bisher.
     *
     * @return array Namen der angewandten Dateien
     */
    public static function migrateWennNoetig(PDO $pdo, int $warten = 2, ?string $schemaDir = null): array
    {
        try {
            $done = self::angewandt($pdo);
        } catch (\PDOException $e) {
            return self::migrate($pdo, $warten, $schemaDir);
        }
        foreach (self::schemaDateien($schemaDir) as $f) {
            if (!in_array(basename($f), $done, true)) {
                return self::migrate($pdo, $warten, $schemaDir);
            }
        }
        return array();
    }

    /** Noch nicht angewandte Schemadateien. */
    public static function ausstehend(PDO $pdo, ?string $schemaDir = null): array
    {
        self::metaTabelle($pdo);
        $done = self::angewandt($pdo);
        $out = array();
        foreach (self::schemaDateien($schemaDir) as $f) {
            if (!in_array(basename($f), $done, true)) {
                $out[] = basename($f);
            }
        }
        return $out;
    }

    /** Die Grundlage, die die Migrationen bis PFLICHTSTUFE zusammenfasst. */
    const GRUNDLAGE = '081_grundlage.sql';

    /** Der Stand, den eine bestehende Installation vor der Grundlage haben muss. */
    const PFLICHTSTUFE = '1.7.3';

    /** Wirft, wenn nicht alle alten Migrationen angewandt sind. */
    private static function altstandPruefen(array $done, string $dir): void
    {
        $namen = @file($dir . '/alt/namen.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($namen) || !$namen || array_diff($namen, $done)) {
            throw new RuntimeException('schema_pflichtstufe:' . self::PFLICHTSTUFE);
        }
    }

    private static function buchen(PDO $pdo, array $done): void
    {
        $ins = $pdo->prepare('INSERT INTO fm_meta (k, v) VALUES (?, ?) '
                           . 'ON DUPLICATE KEY UPDATE v = VALUES(v)');
        $ins->execute(array('schema_applied', json_encode(array_values($done))));
    }

    /** Als gebundener Parameter - PrefixedPdo schreibt ihn nicht um. */
    public static function migrationsSperre(PDO $pdo): string
    {
        $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
        return 'fm_mig_' . substr(sha1((string)$db), 0, 16);
    }

    private static function metaTabelle(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS fm_meta ('
            . 'k VARCHAR(64) NOT NULL PRIMARY KEY, v TEXT NOT NULL'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci');
    }

    private static function angewandt(PDO $pdo): array
    {
        $row = $pdo->query("SELECT v FROM fm_meta WHERE k = 'schema_applied'")->fetch();
        if (!$row || $row['v'] === '') {
            return array();
        }
        $done = json_decode($row['v'], true);
        return is_array($done) ? $done : array();
    }

    private static function schemaDateien(?string $schemaDir): array
    {
        $files = glob(($schemaDir !== null ? rtrim($schemaDir, '/') : __DIR__ . '/../schema') . '/*.sql');
        $files = ($files === false) ? array() : $files;
        sort($files);
        return $files;
    }
}
