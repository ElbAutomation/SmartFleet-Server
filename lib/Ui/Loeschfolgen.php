<?php
declare(strict_types=1);

namespace FM\Ui;

use PDO;

/**
 * Anzahlen fuer die Folgenliste der Loeschabfragen (Vorlage E): was mit
 * einem Standort, Miniserver oder Passwort Tresor verschwindet. Je Tabelle
 * EINE gruppierte Abfrage fuer alle Zeilen einer Seite, nicht eine je Zeile.
 */
final class Loeschfolgen
{
    private const STANDORT = array(
        'miniserver' => 'fm_miniserver',
        'tresor' => 'fm_vault_entry',
        'freigaben' => 'fm_chart_freigabe',
        'dashboards' => 'fm_dashboard',
        'schemas' => 'fm_schema',
    );

    /**
     * Projektdateien, die nur der Tresor oeffnet ("Tresor entfernen" loescht
     * sie, FM\ProjektAblage::nachTresorEntfernt).
     */
    private const TRESOR_DATEIEN = array(
        'tresor_projekt' => 'SELECT site_id, COUNT(*) AS n FROM fm_ms_projekt WHERE abgelegt = 1 AND schluessel_tresor IS NOT NULL GROUP BY site_id',
        'tresor_eigene' => 'SELECT site_id, COUNT(*) AS n FROM fm_ms_projekt_custom WHERE schluessel_tresor IS NOT NULL GROUP BY site_id',
        // Versiegelte Backups (Spec 2026-10-21-backup-tresor, 5): ohne den
        // Tresor unlesbar, FM\Backup::nachTresorEntfernt loescht sie.
        'tresor_backups' => 'SELECT site_id, COUNT(*) AS n FROM fm_backup WHERE schluessel_tresor IS NOT NULL GROUP BY site_id',
    );

    /**
     * Anzahlen je Standort. $siteIds legt fest, welche Standorte im Ergebnis
     * stehen (auch mit lauter Nullen); ohne Angabe alle, die irgendwo
     * vorkommen.
     *
     * @param list<string>|null $siteIds
     * @return array<string, array<string, int>>
     */
    public static function standorte(PDO $pdo, ?array $siteIds = null): array
    {
        $roh = array();
        foreach (self::STANDORT as $k => $tabelle) {
            foreach ($pdo->query('SELECT site_id, COUNT(*) AS n FROM ' . $tabelle . ' GROUP BY site_id')->fetchAll() as $r) {
                $roh[(string)$r['site_id']][$k] = (int)$r['n'];
            }
        }
        foreach (self::TRESOR_DATEIEN as $k => $sql) {
            foreach ($pdo->query($sql)->fetchAll() as $r) {
                $roh[(string)$r['site_id']][$k] = (int)$r['n'];
            }
        }
        $ids = $siteIds === null ? array_keys($roh) : $siteIds;
        $out = array();
        foreach ($ids as $id) {
            foreach (array_merge(array_keys(self::STANDORT), array_keys(self::TRESOR_DATEIEN)) as $k) {
                $out[$id][$k] = isset($roh[$id][$k]) ? $roh[$id][$k] : 0;
            }
        }
        return $out;
    }

    /**
     * Anzahlen je Miniserver eines Standorts: Backups und Freigaben.
     *
     * @return array<int, array{backups:int, freigaben:int}>
     */
    public static function miniserver(PDO $pdo, string $siteId): array
    {
        $out = array();
        $st = $pdo->prepare('SELECT msno FROM fm_miniserver WHERE site_id = ?');
        $st->execute(array($siteId));
        foreach ($st->fetchAll() as $r) {
            $out[(int)$r['msno']] = array('backups' => 0, 'freigaben' => 0);
        }
        foreach (array('backups' => 'fm_backup', 'freigaben' => 'fm_chart_freigabe') as $k => $tabelle) {
            $st = $pdo->prepare('SELECT msno, COUNT(*) AS n FROM ' . $tabelle . ' WHERE site_id = ? GROUP BY msno');
            $st->execute(array($siteId));
            foreach ($st->fetchAll() as $r) {
                $ms = (int)$r['msno'];
                if (!isset($out[$ms])) {
                    $out[$ms] = array('backups' => 0, 'freigaben' => 0);
                }
                $out[$ms][$k] = (int)$r['n'];
            }
        }
        return $out;
    }

    /**
     * Juengste Aenderung eines automatischen (vom Client uebermittelten)
     * Tresor-Eintrags je Standort - eine gruppierte Abfrage fuer alle.
     *
     * @return array<string, int>
     */
    public static function tresorZuletzt(PDO $pdo): array
    {
        $out = array();
        $sql = "SELECT site_id, MAX(updated_at) AS z FROM fm_vault_entry WHERE entry_key NOT LIKE 'manuell:%' GROUP BY site_id";
        foreach ($pdo->query($sql)->fetchAll() as $r) {
            $out[(string)$r['site_id']] = (int)$r['z'];
        }
        return $out;
    }
}
