<?php
declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Gateways.php';
require_once __DIR__ . '/Miniservers.php';

use PDO;

/**
 * Hauptreiter "Gateways" (Nutzerwunsch 2026-10-07): alle Gateways aller
 * Standorte, analog zum Reiter "Miniserver" (FM\Ui\Miniservers::rows()).
 * Je Zeile dieselben Werte wie in der Tabelle "Gateways" der Standortseite
 * (Gateways::zeilen()), dazu Standortkennung und -name.
 */
final class GatewayListe
{
    const SORT_SPALTEN = array('zustand', 'name', 'site_name', 'typ', 'serial', 'version', 'miniserver', 'last_seen');

    private static $zustandsRang = array('error' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3);

    /**
     * @param array|null $standorte site_id => rolle der Standorte, die der
     *   Nutzer sehen darf (Rollen::standorteVon()); null = alle
     */
    public static function rows(PDO $pdo, int $now, ?array $standorte): array
    {
        $aus = array();
        // Wie die Flottenuebersicht: nur aktive Standorte.
        $sites = array();
        foreach ($pdo->query("SELECT * FROM fm_site WHERE state = 'active' ORDER BY name, id")->fetchAll() as $s) {
            if ($standorte === null || array_key_exists((string)$s['id'], $standorte)) {
                $sites[] = $s;
            }
        }
        $vorab = Gateways::vorab($pdo, $sites);
        foreach ($sites as $s) {
            $siteId = (string)$s['id'];
            foreach (Gateways::zeilen($pdo, $siteId, $now, $vorab[$siteId]) as $z) {
                $z['site_id'] = $siteId;
                $z['site_name'] = (string)$s['name'];
                $aus[] = $z;
            }
        }
        return $aus;
    }

    public static function filtern(array $rows, string $zustand): array
    {
        return Miniservers::filtern($rows, $zustand);
    }

    /** Unbekannte Spalte: nach Zustand (schlechtester zuerst). */
    public static function sortieren(array $rows, string $spalte, string $richtung): array
    {
        if (!in_array($spalte, self::SORT_SPALTEN, true)) {
            $spalte = 'zustand';
        }
        $absteigend = ($richtung === 'desc');
        $wert = function (array $r) use ($spalte) {
            if ($spalte === 'zustand') {
                return isset(self::$zustandsRang[$r['zustand']]) ? self::$zustandsRang[$r['zustand']] : 9;
            }
            if ($spalte === 'miniserver' || $spalte === 'last_seen') {
                return $r[$spalte] === null ? -1 : (int)$r[$spalte];
            }
            return mb_strtolower((string)$r[$spalte]);
        };
        usort($rows, function (array $a, array $b) use ($wert, $absteigend) {
            $va = $wert($a);
            $vb = $wert($b);
            $c = $va <=> $vb;
            if ($c === 0) {
                $c = strcmp(mb_strtolower((string)$a['name']), mb_strtolower((string)$b['name']));
            }
            return $absteigend ? -$c : $c;
        });
        return $rows;
    }
}
