<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use FM\Audit;
use FM\Chart;
use FM\Dashboard;
use FM\DashboardDaten;
use FM\Lizenz;
use FM\Rollen;
use FM\Store;
use FM\Systemmetriken;
use PDO;

require_once __DIR__ . '/../Audit.php';
require_once __DIR__ . '/../Chart.php';
require_once __DIR__ . '/../Dashboard.php';
require_once __DIR__ . '/../DashboardDaten.php';

require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Lizenz.php';
require_once __DIR__ . '/../Rollen.php';
require_once __DIR__ . '/../Store.php';
require_once __DIR__ . '/../Systemmetriken.php';
require_once __DIR__ . '/../Nummern.php';
require_once __DIR__ . '/Layout.php';

final class DashboardApi
{

    const MIN = array(
        'liste' => 'betrachter', 'lesen' => 'betrachter', 'daten' => 'betrachter', 'seite' => 'betrachter',
        'quellen' => 'administrator', 'vorschau' => 'administrator',
        'anlegen' => 'administrator', 'umbenennen' => 'administrator', 'loeschen' => 'administrator',
        'kacheln_speichern' => 'administrator',
    );

    public static function entscheiden(
        PDO $pdo, array $chk, array $wer, string $siteId, string $aktion, array $daten, int $now,
        ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null, array $cfg = array()
    ): array {
        $fehl = function (string $code): array { return array('ok' => false, 'code' => $code, 'data' => array()); };
        $gut  = function (array $data = array()): array { return array('ok' => true, 'code' => '', 'data' => $data); };

        if (!Layout::sessionOk($chk)) {
            return $fehl('sitzung');
        }
        if (!isset(self::MIN[$aktion])) {
            return $fehl('ungueltig');
        }
        $store = new Store($pdo);
        $site  = $store->siteById($siteId);

        if (empty($site) || !isset($site['state']) || $site['state'] !== 'active'
            || !Rollen::darfAmStandort($wer, $siteId, 'betrachter', $pdo)) {
            return $fehl('unbekannt');
        }
        if (!Rollen::darfAmStandort($wer, $siteId, self::MIN[$aktion], $pdo)) {
            return $fehl('berechtigung');
        }
        $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
        if (!Dashboard::erlaubt($tier, $pfad, $signerPub32)) {
            return $fehl('lizenz');
        }

        $msno = null;
        if (isset($daten['msno'])) {
            if (!is_int($daten['msno']) || $daten['msno'] < 0 || $daten['msno'] > 999) {
                return $fehl('ungueltig');
            }
            $msno = $daten['msno'];
        }

        $dash = null;
        if (in_array($aktion, array('lesen', 'daten', 'seite', 'umbenennen', 'loeschen', 'kacheln_speichern'), true)) {
            if (!isset($daten['id']) || !is_string($daten['id'])) {
                return $fehl('ungueltig');
            }
            $dash = Dashboard::lesen($pdo, $daten['id']);
            if ($dash === null || $dash['site_id'] !== $siteId) {
                return $fehl('unbekannt');
            }
        }

        switch ($aktion) {
            case 'liste':
                $grenze = Dashboard::wirksam($cfg, $tier, $pfad, $signerPub32);
                return $gut(array(
                    'zeilen' => self::mitFreigabe($pdo, $siteId, Dashboard::liste($pdo, $siteId, $msno)),
                    'anzahl' => Dashboard::anzahl($pdo, $siteId),
                    'max'    => $grenze['max_dashboards'],
                ));

            case 'lesen':
                return $gut(array(
                    'dashboard' => $dash,
                    'kacheln'   => Dashboard::kacheln($pdo, $dash['id']),
                ));

            case 'daten':

                return $gut(array('kacheln' => DashboardDaten::alle(
                    $pdo, $dash, Dashboard::kacheln($pdo, $dash['id']), $now, $tier, $cfg,
                    $pfad, $signerPub32
                )));

            case 'seite':

                $kacheln = Dashboard::kacheln($pdo, $dash['id']);
                return $gut(array(
                    'dashboard' => $dash,
                    'kacheln'   => $kacheln,
                    'werte'     => DashboardDaten::alle($pdo, $dash, $kacheln, $now, $tier, $cfg, $pfad, $signerPub32),
                    'site_name' => (string)$site['name'],
                ));

            case 'quellen':
                return $gut(self::quellen($pdo, $siteId, $msno, $tier, $pfad, $signerPub32));

            case 'vorschau':

                if ($msno === null || !isset($daten['art']) || !is_string($daten['art'])
                    || !isset(Dashboard::MIN_GROESSE[$daten['art']])) {
                    return $fehl('ungueltig');
                }
                list($w, $h) = Dashboard::MIN_GROESSE[$daten['art']];
                $k = array(
                    'msno' => $msno, 'art' => $daten['art'],
                    'ziel' => isset($daten['ziel']) && is_string($daten['ziel']) ? $daten['ziel'] : '',
                    'stufe' => isset($daten['stufe']) && is_string($daten['stufe']) ? $daten['stufe'] : 'fein',
                    'x' => 0, 'y' => 0, 'w' => $w, 'h' => $h, 'zoom' => null,
                );
                if (!Dashboard::kachelGueltig($k, null)) {
                    return $fehl('ungueltig');
                }
                return $gut(array('kachel' => DashboardDaten::eine(
                    $pdo, $k, $siteId, $now, $tier, $cfg, DashboardDaten::geraete($pdo, $siteId), $pfad, $signerPub32
                )));

            case 'anlegen':
                if (!isset($daten['name']) || !is_string($daten['name'])) {
                    return $fehl('ungueltig');
                }

                if ($msno !== null && !self::geraetGibtEs($pdo, $store, $siteId, $msno)) {
                    return $fehl('ungueltig');
                }
                $grenze = Dashboard::wirksam($cfg, $tier, $pfad, $signerPub32);
                Audit::log($pdo, $wer, 'dashboard_anlegen', $siteId,
                    ($msno === null ? 'standort' : 'ms' . $msno) . ': ' . $daten['name'], $now);
                $erg = Dashboard::anlegen($pdo, $siteId, $msno, $daten['name'],
                    isset($wer['id']) ? (int)$wer['id'] : null, $now, $grenze['max_dashboards']);
                return $erg['ok'] ? $gut(array('id' => $erg['id'])) : $fehl($erg['code']);

            case 'umbenennen':
                if (!isset($daten['name']) || !is_string($daten['name'])) {
                    return $fehl('ungueltig');
                }
                Audit::log($pdo, $wer, 'dashboard_umbenennen', $siteId, $dash['id'], $now);
                return Dashboard::umbenennen($pdo, $dash['id'], $daten['name'], $now)
                    ? $gut() : $fehl('name');

            case 'loeschen':
                Audit::log($pdo, $wer, 'dashboard_loeschen', $siteId, $dash['id'] . ': ' . $dash['name'], $now);
                return Dashboard::loeschen($pdo, $dash['id']) ? $gut() : $fehl('unbekannt');

            case 'kacheln_speichern':
                if (!isset($daten['kacheln']) || !is_array($daten['kacheln'])) {
                    return $fehl('ungueltig');
                }
                Audit::log($pdo, $wer, 'dashboard_kacheln', $siteId,
                    $dash['id'] . ': ' . count($daten['kacheln']), $now);
                $erg = Dashboard::kachelnSpeichern($pdo, $dash, $daten['kacheln'], $now);
                return $erg['ok'] ? $gut() : $fehl($erg['code']);
        }
        return $fehl('ungueltig');
    }

    private static function geraetGibtEs(PDO $pdo, Store $store, string $siteId, int $msno): bool
    {

        if (\FM\Nummern::istGeraet($pdo, $siteId, $msno)) {
            return true;
        }
        foreach ($store->miniservers($siteId) as $m) {
            if ((int)$m['msno'] === $msno) {
                return true;
            }
        }
        return false;
    }

    private static function quellen(
        PDO $pdo, string $siteId, ?int $msno, string $tier, string $pfad, ?string $signer
    ): array {
        $chartsOk = Chart::erlaubt($tier, $pfad, $signer);
        $geraete  = array();
        foreach (DashboardDaten::geraete($pdo, $siteId) as $g) {
            $nr = (int)$g['msno'];
            if ($msno !== null && $nr !== $msno) {
                continue;
            }
            $werte = array();
            if ($chartsOk && empty($g['ist_loxberry'])) {
                foreach (Chart::darstellungListe($pdo, $siteId, $nr) as $z) {
                    $werte[] = array(
                        'ziel'  => (string)$z['block_uuid'] . '|' . (string)$z['out_name'],
                        'label' => (string)$z['label'],
                    );
                }
            }
            $system = array();
            $gateway = isset($g['agent_typ']) && $g['agent_typ'] === 'esp32';
            foreach (Systemmetriken::katalog(!empty($g['ist_loxberry']), $gateway) as $k => $def) {
                $system[] = array('ziel' => $k, 'label' => \FM\Lang::t($def['label']));
            }
            $gauges = array();
            foreach (DashboardDaten::GAUGE_KATALOG[DashboardDaten::gaugeTyp($g)] as $k => $def) {
                $gauges[] = array('ziel' => $k, 'label' => \FM\Lang::t($def['label']));
            }
            $geraete[] = array(
                'msno' => $nr, 'name' => (string)$g['name'],
                'wert' => $werte, 'system' => $system, 'gauge' => $gauges,
            );
        }
        return array('geraete' => $geraete, 'charts_lizenz' => $chartsOk);
    }

    private static function mitFreigabe(PDO $pdo, string $siteId, array $zeilen): array
    {
        $aktiv = \FM\ChartFreigabe::aktiveZiele($pdo, $siteId, 0, 'dash');
        foreach ($zeilen as &$z) {
            $z['freigabe_aktiv'] = isset($aktiv['0|' . \FM\ChartFreigabe::ziel('dash', (string)$z['id'])]);
        }
        unset($z);
        return $zeilen;
    }
}
