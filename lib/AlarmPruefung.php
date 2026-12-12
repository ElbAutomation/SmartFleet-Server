<?php
// Alarmmanagement: Standortpruefungen und Stummschaltung.
//
// Die drei Gruende der alten Alarmmail (Subsystem 6), die weder Verbindung
// noch Systemwert sind - Backup veraltet, LoxBerry-Platte voll, Zertifikat
// laeuft ab -, schreibt der Server als Meldungen in den Systemstatus
// (fm_event). Eine Systemstatus-Regel erfasst sie dann wie jede andere
// Meldung (Spec 5.1, Schritt 1). Laeuft auch ohne Lizenz "alarme": die
// Meldungen gehoeren zum Systemstatus, den jeder sieht.
//
// Die Texte sind fest und ohne veraenderliche Zahlen, wie die Meldungen aus
// Metrics und Storage: dieselbe Meldung landet so im selben Stundeneimer von
// fm_event und wird gezaehlt, statt jede Minute eine neue Zeile zu erzeugen -
// und der Alarmlauf erkennt sie als DIESELBE Meldung (Schluessel aus
// src|msno|msg).
//
// Die Schwellen STALE_S und BACKUP_WARN_S werden von Ui\Fleet bezogen, nicht
// kopiert - sonst meldete der Alarm etwas anderes, als die Uebersicht zeigt.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Cert.php';
require_once __DIR__ . '/Events.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/LoxoneFirmware.php';
require_once __DIR__ . '/Meldungstext.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Ui/Fleet.php';

final class AlarmPruefung
{
    const STALE_S       = \FM\Ui\Fleet::STALE_S;
    const BACKUP_WARN_S = \FM\Ui\Fleet::BACKUP_WARN_S;

    const PLATTE_WARN_PROZENT  = 90.0;
    const PLATTE_ERROR_PROZENT = 95.0;

    const ZERT_WARN_S  = 30 * 86400;
    const ZERT_ERROR_S = 7 * 86400;

    /** Das Zertifikat wird hoechstens einmal je Standort und Stunde gelesen. */
    const ZERT_CHECK_INTERVAL_S = 3600;

    const SRC_BACKUP = 'alarm_backup';
    const SRC_PLATTE = 'alarm_platte';
    const SRC_ZERT   = 'alarm_zert';

    /**
     * Prueft alle aktiven Standorte und legt bei Bedarf Meldungen ab.
     * Backup nur fuer Standorte, die schon einmal gepollt haben (dieselbe
     * Rangfolge wie bisher: ein nie gepollter Standort ist ein unbekannter
     * Zustand); Platte nur mit Messwert; Zertifikat unabhaengig vom Poll.
     */
    public static function laufen(PDO $pdo, int $now, ?array $fleetRows = null, array $cfg = array()): void
    {
        $rows = $fleetRows !== null ? $fleetRows : \FM\Ui\Fleet::rows($pdo, $now);
        // Plattenwerte und gemerkte Zertifikatsablaeufe aller Standorte mit
        // je einer Abfrage statt dreier je Standort (Serveroptimierung M12).
        $siteIds = array();
        foreach ($rows as $row) {
            if (isset($row['id'])) {
                $siteIds[] = (string)$row['id'];
            }
        }
        $platten = self::diskPercentAlle($pdo, $siteIds);
        $zertKeys = array();
        foreach ($siteIds as $siteId) {
            list($expKey, $checkKey) = self::zertKeys($siteId);
            $zertKeys[] = $expKey;
            $zertKeys[] = $checkKey;
        }
        $zertMeta = Meta::viele($pdo, $zertKeys);
        // Loxone-Firmware (Spec 2026-10-30-loxone-firmware-hinweis): die
        // Miniserver aller Standorte mit einer Abfrage.
        $fwStand = LoxoneFirmware::stand($pdo, $cfg);
        $fwJeSite = $fwStand !== null ? self::firmwareJeSite($pdo, $siteIds) : array();

        foreach ($rows as $row) {
            if (!isset($row['id'])) {
                continue;
            }
            $siteId = (string)$row['id'];

            $lastSeen = array_key_exists('last_seen', $row) ? $row['last_seen'] : null;
            $backupAlterS = array_key_exists('backup_alter_s', $row) ? $row['backup_alter_s'] : null;
            if ($lastSeen !== null && $backupAlterS !== null && $backupAlterS > self::BACKUP_WARN_S) {
                Events::note($pdo, $siteId, 'warn', self::SRC_BACKUP, self::gespeicherterText(self::SRC_BACKUP, 'warn'),
                    $now, Events::MSNO_SERVER);
            }

            $prozent = isset($platten[$siteId]) ? $platten[$siteId] : null;
            if ($prozent !== null) {
                $sev = $prozent >= self::PLATTE_ERROR_PROZENT ? 'error' : ($prozent >= self::PLATTE_WARN_PROZENT ? 'warn' : '');
                if ($sev !== '') {
                    Events::note($pdo, $siteId, $sev, self::SRC_PLATTE, self::gespeicherterText(self::SRC_PLATTE, $sev), $now, 0);
                }
            }

            $restS = self::zertRestS($pdo, $siteId, $now, $zertMeta);
            if ($restS !== null) {
                $sev = $restS <= self::ZERT_ERROR_S ? 'error' : ($restS <= self::ZERT_WARN_S ? 'warn' : '');
                if ($sev !== '') {
                    Events::note($pdo, $siteId, $sev, self::SRC_ZERT, self::gespeicherterText(self::SRC_ZERT, $sev),
                        $now, Events::MSNO_SERVER);
                }
            }

            foreach (isset($fwJeSite[$siteId]) ? $fwJeSite[$siteId] : array() as $msno => $firmware) {
                $stufe = LoxoneFirmware::stufe($firmware, $fwStand, $now);
                if ($stufe === '') {
                    continue;
                }
                list($code, $args) = LoxoneFirmware::meldung($stufe, $fwStand);
                // Gespeichert die deutsche Fassung (stabiler Schluessel je
                // Release), angezeigt ueber den Code in der Sprache des Lesers.
                $msg = (string)Lang::mitSprache('de', function () use ($code, $args) {
                    return Meldungstext::text($code, $args, '');
                });
                if ($msg !== '') {
                    Events::note($pdo, $siteId, $stufe, LoxoneFirmware::SRC, $msg, $now, (int)$msno, $code, $args);
                }
            }
        }
    }

    /**
     * Text einer Standortpruefung in der AKTUELLEN Sprache, oder null fuer
     * eine andere Quelle. Eine Quelle, ein Level, ein Text: Schluessel und
     * Zahl haengen nur an Quelle und Level, nie am Messwert.
     */
    private static function text(string $src, string $sev): ?string
    {
        switch ($src) {
            case self::SRC_BACKUP:
                return Lang::t('alarm.meldung_backup', (int)round(self::BACKUP_WARN_S / 86400));
            case self::SRC_PLATTE:
                return Lang::t('alarm.meldung_platte', (int)($sev === 'error' ? self::PLATTE_ERROR_PROZENT : self::PLATTE_WARN_PROZENT));
            case self::SRC_ZERT:
                return Lang::t('alarm.meldung_zert', (int)(($sev === 'error' ? self::ZERT_ERROR_S : self::ZERT_WARN_S) / 86400));
        }
        return null;
    }

    /**
     * Gespeichert wird immer die deutsche Fassung - der Meldungsschluessel
     * (sev|src|msno|msg) und der Stundeneimer von fm_event muessen stabil
     * bleiben, egal in welcher Sprache die ausloesende Anfrage lief.
     */
    private static function gespeicherterText(string $src, string $sev): string
    {
        return (string)Lang::mitSprache('de', function () use ($src, $sev) { return self::text($src, $sev); });
    }

    /**
     * Meldungstext fuer Anzeige und Mail: eine Standortpruefung in der
     * aktuellen Sprache, eine Meldung mit Code (FM\Meldungstext) ebenso,
     * jede andere unveraendert.
     *
     * @param string|array|null $args
     */
    public static function anzeigeText(string $src, string $sev, string $msg, ?string $detail = null,
        ?string $code = null, $args = null): string
    {
        // Fernwartung: Codes des Agents, uebersetzt; die Adresse nie.
        require_once __DIR__ . '/Fernwartung.php';
        $fw = Fernwartung::anzeige($src, $msg, $detail);
        if ($fw !== null) {
            return $fw;
        }
        $t = self::text($src, $sev);
        if ($t !== null) {
            return $t;
        }
        return Meldungstext::text($code, $args, $msg);
    }

    // Stummschalten (Spec 7.2 aus Subsystem 6, unveraendert uebernommen).
    // Hoechstens 30 Tage - ein Stummschalten ohne Ablauf ist eines, das man
    // vergisst, dieselbe Ueberlegung wie beim 24-Stunden-Ablauf des
    // Notzugangs.
    const STUMM_MAX_S = 30 * 86400;

    /** Schluessel in fm_site_config - die vorhandene Ablage je Standort. */
    const STUMM_KEY = 'stumm_bis';

    /** Bis wann ist dieser Standort stummgeschaltet? 0 heisst: nicht. */
    /** @param array|null $cfg schon gelesene fm_site_config des Standorts (Store::configs), sonst wird sie gelesen */
    public static function stummBis(PDO $pdo, string $siteId, ?array $cfg = null): int
    {
        $cfg = $cfg !== null ? $cfg : (new Store($pdo))->config($siteId);
        return isset($cfg[self::STUMM_KEY]) ? (int)$cfg[self::STUMM_KEY] : 0;
    }

    /**
     * Setzt oder loescht die Stummschaltung. $bis === 0 hebt sie auf.
     * Liest die vorhandene Konfiguration und schreibt sie vollstaendig
     * zurueck (Store::setConfig ersetzt das ganze JSON).
     *
     * @return int der tatsaechlich gesetzte Zeitpunkt, auf STUMM_MAX_S gedeckelt
     */
    public static function stummSetzen(PDO $pdo, string $siteId, int $bis, int $now): int
    {
        $max = $now + self::STUMM_MAX_S;
        if ($bis > $max) {
            $bis = $max;
        }
        if ($bis <= $now) {
            $bis = 0;
        }
        $store = new Store($pdo);
        $cfg   = $store->config($siteId);
        if ($bis === 0) {
            unset($cfg[self::STUMM_KEY]);
        } else {
            $cfg[self::STUMM_KEY] = $bis;
        }
        $store->setConfig($siteId, $cfg, $now);
        return $bis;
    }

    /**
     * Plattenbelegung des LoxBerry-Root aus fm_metric_live
     * (lb.<msno>.lb_disk_root_percent). Mehrere LoxBerrys am Standort (Spec
     * 2026-10-06-mehrere-geraete): die vollste Platte zaehlt. Alle
     * Standorte in einer Abfrage.
     *
     * @param list<string> $siteIds
     * @return array<string,float> nur Standorte mit Wert
     */
    private static function diskPercentAlle(PDO $pdo, array $siteIds): array
    {
        if ($siteIds === array()) {
            return array();
        }
        $st = $pdo->prepare(
            'SELECT site_id, MAX(val) FROM fm_metric_live WHERE site_id IN (' . implode(',', array_fill(0, count($siteIds), '?')) . ") "
            . "AND scope = 'lb' AND mkey = 'lb_disk_root_percent' GROUP BY site_id"
        );
        $st->execute($siteIds);
        $aus = array();
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) {
            if ($r[1] !== null) {
                $aus[(string)$r[0]] = (float)$r[1];
            }
        }
        return $aus;
    }

    /**
     * Sekunden bis zum Ablauf des Site-Zertifikats, oder null. Der
     * Nachschlag in fm_site.chain geschieht hoechstens einmal je Standort
     * und Stunde; dazwischen gilt das zuletzt gelesene Ablaufdatum aus
     * fm_meta. Der Schluessel ist ein Hash fester Laenge, weil fm_meta.k nur
     * VARCHAR(64) ist (siehe Subsystem 6).
     */
    /** @return array{0:string,1:string} fm_meta-Schluessel fuer Ablauf und letzte Pruefung */
    /** @return array<string, array<int,string>> site_id => msno => Firmware */
    private static function firmwareJeSite(PDO $pdo, array $siteIds): array
    {
        if (!$siteIds) {
            return array();
        }
        $st = $pdo->prepare('SELECT site_id, msno, firmware FROM fm_miniserver WHERE site_id IN ('
            . implode(',', array_fill(0, count($siteIds), '?')) . ') AND firmware IS NOT NULL AND firmware <> \'\'');
        $st->execute(array_values($siteIds));
        $aus = array();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $z) {
            $aus[(string)$z['site_id']][(int)$z['msno']] = (string)$z['firmware'];
        }
        return $aus;
    }

    private static function zertKeys(string $siteId): array
    {
        $kurz = substr(hash('sha256', $siteId), 0, 16);
        return array('alarm_zert_exp_' . $kurz, 'alarm_zert_checked_' . $kurz);
    }

    /** @param array<string,string> $meta vorab gelesene Schluessel (Meta::viele), fehlende gelten als nicht gesetzt */
    private static function zertRestS(PDO $pdo, string $siteId, int $now, array $meta): ?int
    {
        list($expKey, $checkKey) = self::zertKeys($siteId);

        $expCached    = isset($meta[$expKey]) ? $meta[$expKey] : null;
        $checkedAtRaw = isset($meta[$checkKey]) ? $meta[$checkKey] : null;
        $checkedAt    = ($checkedAtRaw !== null) ? (int)$checkedAtRaw : null;

        $brauchtPruefung = ($expCached === null) || ($checkedAt === null)
            || ($now - $checkedAt >= self::ZERT_CHECK_INTERVAL_S);

        if ($brauchtPruefung) {
            $exp = self::liesZertifikatExp($pdo, $siteId);
            if ($exp === null) {
                return null;
            }
            Meta::set($pdo, $expKey, (string)$exp);
            Meta::set($pdo, $checkKey, (string)$now);
            return $exp - $now;
        }
        return (int)$expCached - $now;
    }

    /**
     * Fruehestes Ablaufdatum der Blatt-Zertifikate aller Geraete des
     * Standorts (fm_device.chain seit 063), ohne Signaturpruefung - der
     * Standort ist so gefaehrdet wie sein am fruehesten ablaufendes Geraet.
     */
    private static function liesZertifikatExp(PDO $pdo, string $siteId): ?int
    {
        $st = $pdo->prepare("SELECT chain FROM fm_device WHERE site_id = ? AND state = 'active'");
        $st->execute(array($siteId));
        $frueh = null;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $chain) {
            $parts = explode('~', (string)$chain);
            if ($parts[0] === '') {
                continue;
            }
            try {
                $leaf = Cert::decode($parts[0]);
            } catch (\Throwable $e) {
                continue;
            }
            if (isset($leaf['exp']) && ($frueh === null || (int)$leaf['exp'] < $frueh)) {
                $frueh = (int)$leaf['exp'];
            }
        }
        return $frueh;
    }
}
