<?php
declare(strict_types=1);

/**
 * Reiter der Miniserver und Gateways eines Standorts ueber der Karte der
 * Geraeteseite (miniserver.php, Entwurf "Miniserver-Tabs" Variante B,
 * Gateways dahinter mit Trennstrich, Entwurf Variante A, beide 2026-11-04).
 *
 * Immer genau eine Reihe. Was nicht passt, kuerzt assets/ms-tabs.js: erst die
 * laengsten Namen mit "...", hoechstens bis auf drei Buchstaben, danach
 * blaettert die Leiste mit zwei Pfeilen. Ohne JavaScript bleibt die Leiste
 * eine waagerecht scrollbare Reihe.
 *
 * Erst die Miniserver, dann die Gateways (LoxBerry, SmartFleet-Gateway) in
 * der Reihenfolge der Gateway-Liste, getrennt durch einen senkrechten Strich.
 * Erscheint ab zwei Eintraegen, auf Miniserver- und auf Gateway-Seiten.
 */

namespace FM\Ui;

use PDO;
use FM\Events;
use FM\Lang;
use FM\Nummern;
use FM\Store;

require_once __DIR__ . '/Miniservers.php';
require_once __DIR__ . '/Gateways.php';
require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/../Events.php';
require_once __DIR__ . '/../Nummern.php';
require_once __DIR__ . '/../Store.php';
require_once __DIR__ . '/../Lang.php';

final class MsTabs
{
    /**
     * Die Miniserver des Standorts in der Reihenfolge der Geraeteliste
     * (msno aufsteigend), je mit Anzeigename und Zustand - derselbe Zustand
     * wie in der Statusbox der Uebersicht (Verbindung, dazu offene Fehler
     * und Warnungen ueber Events::schwereJeMsno()). Dahinter die Gateways
     * mit Name und Zustand aus Gateways::zeilen() (wie die Gateway-Liste).
     *
     * @return array Liste von array('msno' => int, 'name' => string,
     *   'zustand' => string, 'gateway' => bool)
     */
    public static function liste(PDO $pdo, string $siteId, int $now): array
    {
        $geraete = array_flip(Nummern::geraeteNummern($pdo, $siteId));
        $schwere = null;
        $out = array();
        foreach ((new Store($pdo))->miniservers($siteId) as $m) {
            $msno = (int)$m['msno'];
            if (isset($geraete[$msno])) {
                continue;
            }
            if ($schwere === null) {
                $schwere = Events::schwereJeMsno($pdo, $siteId);
            }
            $lastSeen = $m['last_seen'] !== null ? (int)$m['last_seen'] : null;
            $zustand = Miniservers::zustand($lastSeen, $lastSeen !== null ? $now - $lastSeen : null, (int)$m['reachable'] === 1);
            if (isset($schwere[$msno])) {
                $zustand = Miniservers::schlechterer($zustand, $schwere[$msno]);
            }
            $out[] = array('msno' => $msno, 'name' => (string)$m['name'], 'zustand' => $zustand, 'gateway' => false);
        }
        foreach (Gateways::zeilen($pdo, $siteId, $now) as $g) {
            $out[] = array('msno' => (int)$g['msno'], 'name' => (string)$g['name'], 'zustand' => (string)$g['zustand'], 'gateway' => true);
        }
        return $out;
    }

    /**
     * Markup der Leiste, '' bei weniger als zwei Eintraegen oder wenn die
     * Seite keinen davon zeigt. Jeder Reiter verlinkt auf das andere Geraet
     * mit dem aktuellen Reiter der Seite; ms-tabs.js zieht den Link nach,
     * wenn der Reiter ohne Neuladen wechselt. Hat das Ziel den Reiter nicht
     * (Gateway: keine Systemwerte, Charts, ...), faellt miniserver.php auf
     * "Uebersicht" zurueck.
     */
    public static function html(array $liste, string $siteId, int $aktMsno, string $tab): string
    {
        if (count($liste) < 2 || !in_array($aktMsno, array_column($liste, 'msno'), true)) {
            return '';
        }
        $h = '<nav class="fm-ms-tabs" aria-label="' . Layout::esc(Lang::t('ms.tabs_label')) . '">' . "\n"
            . '<div class="fm-ms-tabs-leiste">' . "\n";
        $vorher = null;
        foreach ($liste as $m) {
            $gw = !empty($m['gateway']);
            if ($gw && $vorher === false) {
                $h .= '<span class="fm-ms-tabs-trenner" aria-hidden="true"></span>' . "\n";
            }
            $vorher = $gw;
            $q = array('site' => $siteId, 'msno' => (int)$m['msno']);
            if ($tab !== '' && $tab !== 'uebersicht') {
                $q['tab'] = $tab;
            }
            $aktiv = (int)$m['msno'] === $aktMsno;
            $h .= '<a class="fm-ms-tab' . ($aktiv ? ' fm-ms-tab-aktiv' : '') . '" href="miniserver.php?'
                . Layout::esc(http_build_query($q)) . '"' . ($aktiv ? ' aria-current="page"' : '') . '>'
                . '<i class="fm-ms-tab-punkt fm-ms-tab-punkt-' . Layout::esc((string)$m['zustand']) . '" aria-hidden="true"></i>'
                . '<span class="fm-ms-tab-name">' . Layout::esc((string)$m['name']) . '</span></a>' . "\n";
        }
        $h .= '</div>' . "\n"
            . '<div class="fm-ms-tabs-pfeile">'
            . '<button type="button" class="fm-ms-tabs-pfeil" data-ms-blaettern="-1" aria-label="'
            . Layout::esc(Lang::t('ms.tabs_links')) . '">' . Layout::iconChevronLinks() . '</button>'
            . '<button type="button" class="fm-ms-tabs-pfeil" data-ms-blaettern="1" aria-label="'
            . Layout::esc(Lang::t('ms.tabs_rechts')) . '">' . Layout::iconChevronRechts() . '</button>'
            . '</div>' . "\n"
            . '</nav>' . "\n"
            . '<script src="assets/ms-tabs.js?v=' . Layout::assetVersion('ms-tabs.js') . '" defer></script>' . "\n";
        return $h;
    }
}
