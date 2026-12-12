<?php
// Speichergrenze je Standort - fuer die GESAMTE Dateiablage eines Standorts
// (BackupStore::siteRoot()), nicht nur fuer Backups: "Backups heute,
// Projektdateien kuenftig" (Nutzerwunsch, siehe BackupStore-Klassenkommentar).
// Kein Code hier kennt "Backup" - der heutige einzige Schreibpfad
// (FM\Backup::init()/complete()) ist nur EINER von kuenftig mehreren
// Aufrufern von hatPlatz()/pruefeSchwellen().
//
// Dasselbe Muster wie FM\Events::locked()/keepDaysFor() (ein Skalar, nicht
// ein Array wie bei FM\Metrics): config.php[CONFIG_KEY] gesetzt und positiv
// sperrt die Einstellung serverweit fuer JEDEN Standort - siehe locked().

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';

final class Storage
{
    /**
     * Config.php-/fm_site_config-Schluessel, dasselbe Muster wie
     * FM\Events::CONFIG_KEY. Bytes, nicht MB/GB - keine Rundungsverluste,
     * die Oberflaeche rechnet die Dropdown-Eingabe (MB/GB) selbst um.
     */
    const CONFIG_KEY = 'storage_limit_bytes';

    /** Ab wieviel Prozent FREIEM Speicher eine Warnmeldung entsteht. */
    const WARN_FREI_PROZENT = 15.0;

    /** Ab wieviel Prozent FREIEM Speicher eine Fehlermeldung entsteht. */
    const ERROR_FREI_PROZENT = 5.0;

    /** src-Wert fuer alle Meldungen dieser Klasse (fm_event.src). */
    const EVENT_SRC = 'storage';

    /**
     * Ist die Speichergrenze serverweit ueber config.php[CONFIG_KEY]
     * vorgegeben und damit fuer JEDEN Standort gesperrt? Wie bei
     * FM\Events::locked(): nur ein positiver Wert sperrt - config.php kann
     * damit NICHT auf "unbegrenzt" sperren, nur auf eine konkrete Grenze
     * (fehlt der Schluessel, bleibt die Einstellung je Standort editierbar,
     * mit "unbegrenzt" als Vorgabe).
     */
    public static function locked(array $cfgFallback): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfgFallback)
            && is_int($cfgFallback[self::CONFIG_KEY]) && $cfgFallback[self::CONFIG_KEY] > 0;
    }

    /**
     * Wirksame Speichergrenze eines Standorts in Bytes, oder null fuer
     * "unbegrenzt". Ist config.php[CONFIG_KEY] gesetzt (locked()), gilt
     * AUSSCHLIESSLICH dessen Wert, serverweit - die eigene
     * fm_site_config-Angabe wird dann gar nicht erst angesehen. Sonst gilt
     * die Angabe aus $config, mit Rueckfall auf "unbegrenzt". Analog zu
     * FM\Events::keepDaysFor().
     */
    public static function limitFor(array $config, array $cfgFallback = array()): ?int
    {
        if (self::locked($cfgFallback)) {
            return (int)$cfgFallback[self::CONFIG_KEY];
        }
        if (!isset($config[self::CONFIG_KEY])) {
            return null;
        }
        $v = $config[self::CONFIG_KEY];
        if (!is_int($v) || $v <= 0) {
            return null;
        }
        return $v;
    }

    /**
     * Passt eine weitere Datei von $zusaetzlicheBytes noch in die Grenze?
     * Ohne Grenze (limitFor() === null) immer true - "unbegrenzt" heisst
     * unbegrenzt, kein Fall extra.
     */
    public static function hatPlatz(BackupStore $bs, string $siteId, int $zusaetzlicheBytes, array $config, array $cfgFallback = array(),
                                    ?PDO $pdo = null, int $now = 0): bool
    {
        $limit = self::limitFor($config, $cfgFallback);
        if ($limit === null) {
            return true;
        }
        $belegt = $pdo !== null ? self::belegt($pdo, $bs, $siteId, $now) : $bs->sizeOf($siteId);
        return ($belegt + $zusaetzlicheBytes) <= $limit;
    }

    /** Wie lange belegt() einen Verzeichnisscan wiederverwendet (Sekunden). */
    const BELEGT_TTL = 60;

    /**
     * BackupStore::sizeOf() mit Merker in fm_meta (Serveroptimierung M16):
     * der rekursive Scan des Standortbaums lief bis 1.6.3 bei jedem Aufruf
     * der Standortseite (auch im 15-s-Auto-Reload) und je 1-MB-Stueck eines
     * Backups. Jetzt hoechstens einmal je BELEGT_TTL und Standort; die
     * Anzeige darf so lange alt sein, und die Kontingentpruefung zaehlt das
     * laufende Stueck ohnehin dazu.
     */
    public static function belegt(PDO $pdo, BackupStore $bs, string $siteId, int $now = 0): int
    {
        $now = $now > 0 ? $now : time();
        $k = 'belegt_' . substr(hash('sha256', $siteId), 0, 16);
        $v = Meta::get($pdo, $k);
        if ($v !== null) {
            $teile = explode('|', (string)$v, 2);
            if (count($teile) === 2 && (int)$teile[0] > $now - self::BELEGT_TTL && (int)$teile[0] <= $now) {
                return (int)$teile[1];
            }
        }
        $belegt = $bs->sizeOf($siteId);
        Meta::set($pdo, $k, $now . '|' . $belegt);
        return $belegt;
    }

    /**
     * Prueft den aktuellen Belegungsstand gegen die beiden Schwellen und
     * legt bei Bedarf eine Meldung ab (Events::note(), Geraet=Server -
     * MSNO_SERVER, weil kein Geraet beim Kunden betroffen ist). Ohne Grenze
     * geschieht nichts - ohne Nenner ist "Prozent frei" nicht definiert.
     *
     * Aufgerufen NACH jeder Aenderung, die die Belegung veraendern kann
     * (ein abgeschlossenes Backup, ein neu gesetzter/geaenderter
     * Grenzwert) - nicht bei jedem Poll: die Dateigroesse kommt aus einem
     * rekursiven Verzeichnis-Scan (BackupStore::sizeOf()), der sich nicht
     * lohnt, wenn sich seit dem letzten Aufruf nichts geaendert hat.
     *
     * Drosselung uebernimmt der bestehende Dedup-Schluessel von fm_event
     * (site_id,bucket,sev,src,msno,msg) - eine identische Meldung im
     * selben Stunden-Eimer zaehlt nur den Zaehler hoch, siehe
     * Events::note().
     */
    public static function pruefeSchwellen(PDO $pdo, BackupStore $bs, string $siteId, array $config, array $cfgFallback, int $now): void
    {
        $limit = self::limitFor($config, $cfgFallback);
        if ($limit === null || $limit <= 0) {
            return;
        }
        $belegt = $bs->sizeOf($siteId);
        $freiProzent = 100.0 - (($belegt / $limit) * 100.0);

        $frei = max(0.0, $freiProzent);
        $args = array((int)round(100.0 - $frei), round($frei, 1), $belegt, $limit);
        if ($freiProzent < self::ERROR_FREI_PROZENT) {
            Events::note($pdo, $siteId, 'error', self::EVENT_SRC,
                self::meldungstext($belegt, $limit, $freiProzent), $now, Events::MSNO_SERVER, 'speicher_belegt', $args);
        } elseif ($freiProzent < self::WARN_FREI_PROZENT) {
            Events::note($pdo, $siteId, 'warn', self::EVENT_SRC,
                self::meldungstext($belegt, $limit, $freiProzent), $now, Events::MSNO_SERVER, 'speicher_belegt', $args);
        }
    }

    /**
     * Legt eine eigene Fehlermeldung ab, wenn eine Datei ABGELEHNT wurde,
     * weil kein Platz mehr frei war - eigenstaendig neben pruefeSchwellen()
     * (dessen <5%-Fehlermeldung denselben Zustand aus einer anderen
     * Perspektive beschreibt: "wird knapp" statt "wurde gerade abgelehnt").
     * $kontext ist der Klartext des Aufrufers (z.B. "Sicherung abgelehnt") -
     * diese Klasse kennt selbst keine Anlaesse.
     */
    public static function meldeAbgelehnt(PDO $pdo, string $siteId, string $kontext, int $now): void
    {
        $args = isset(self::KONTEXT_CODES[$kontext]) ? array(array('code' => self::KONTEXT_CODES[$kontext])) : array($kontext);
        Events::note($pdo, $siteId, 'error', self::EVENT_SRC,
            $kontext . ' - Speicherlimit erreicht.', $now, Events::MSNO_SERVER, 'speicher_abgelehnt', $args);
    }

    /** Code (FM\Meldungstext) je Klartext der Aufrufer von meldeAbgelehnt(). */
    const KONTEXT_CODES = array(
        'Sicherung abgelehnt'           => 'abgelehnt_sicherung',
        'Programmsicherung abgelehnt'   => 'abgelehnt_programmsicherung',
        'Eigene Projektdatei abgelehnt' => 'abgelehnt_projekt_eigen',
        'Hintergrundbild abgelehnt'     => 'abgelehnt_hintergrundbild',
    );

    private static function meldungstext(int $belegt, int $limit, float $freiProzent): string
    {
        $freiProzent = max(0.0, $freiProzent);
        return sprintf(
            'Speicher zu %.0f%% belegt (noch %.1f%% frei, %d von %d Bytes).',
            100.0 - $freiProzent,
            $freiProzent,
            $belegt,
            $limit
        );
    }
}
