<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use FM\Audit;
use FM\Chart;
use FM\ChartKatalog;
use FM\ChartNamen;
use FM\ElementAnalyse;
use FM\Elementkatalog;
use FM\Lang;
use FM\Lizenz;
use FM\Rollen;
use FM\Store;
use PDO;

require_once __DIR__ . '/../Chart.php';
require_once __DIR__ . '/../ChartKatalog.php';
require_once __DIR__ . '/../ChartNamen.php';
require_once __DIR__ . '/../Elementkatalog.php';
require_once __DIR__ . '/../ElementAnalyse.php';
require_once __DIR__ . '/../ChartProjekt.php';
require_once __DIR__ . '/../BackupStore.php';

require_once __DIR__ . '/../Lang.php';

final class ChartsApi
{
    const MIN = array(
        'suche' => 'betrachter', 'optionen' => 'betrachter', 'werte' => 'betrachter',
        'speichern' => 'administrator', 'alle_abwaehlen' => 'administrator', 'wert_anfordern' => 'administrator',
        'werte_aktualisieren' => 'administrator', 'aktualisieren' => 'administrator', 'grenzen' => 'inhaber',
    );

    const MSNO_OPTIONAL = array('suche', 'optionen', 'alle_abwaehlen', 'werte_aktualisieren', 'werte', 'grenzen');

    const SEITE = 300;

    const LISTE_MAX = 2000;

    const WERTE_MAX = 100;

    private static function filterAusDaten(array $daten): array
    {
        $f = array();
        foreach (array('q', 'raum', 'kat', 'typ', 'aktiv', 'visu', 'wert', 'sort', 'dir') as $k) {
            if (isset($daten[$k]) && is_string($daten[$k])) {
                $f[$k] = $daten[$k];
            }
        }

        if (isset($daten['msno_filter']) && is_string($daten['msno_filter'])) {
            $f['msno'] = $daten['msno_filter'];
        }
        return $f;
    }

    public static function entscheiden(
        PDO $pdo, array $chk, array $wer, string $siteId, string $aktion, array $daten, int $now,
        ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null,
        array $cfg = array(), string $sprache = 'de'
    ): array {
        $fehl = function (string $code): array { return array('ok' => false, 'code' => $code, 'data' => array()); };

        if (!Layout::sessionOk($chk)) {
            return $fehl('sitzung');
        }
        if (!isset(self::MIN[$aktion])) {
            return $fehl('ungueltig');
        }
        $store = new Store($pdo);
        $site  = $store->siteById($siteId);
        if (empty($site) || !Rollen::darfAmStandort($wer, $siteId, 'betrachter', $pdo)) {
            return $fehl('unbekannt');
        }
        if (!Rollen::darfAmStandort($wer, $siteId, self::MIN[$aktion], $pdo)) {
            return $fehl('berechtigung');
        }
        $tier  = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        $pfad  = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
        if (!Chart::erlaubt($tier, $pfad, $signerPub32)) {
            return $fehl('lizenz');
        }
        $msno = (isset($daten['msno']) && is_int($daten['msno']) && $daten['msno'] >= 1 && $daten['msno'] <= 999)
            ? $daten['msno'] : null;

        if ($msno === null && !in_array($aktion, self::MSNO_OPTIONAL, true)) {
            return $fehl('ungueltig');
        }
        $g = Chart::wirksam($pdo, $tier, $cfg, $siteId, $pfad, $signerPub32);

        switch ($aktion) {
            case 'suche':
                Elementkatalog::konfiguriere($cfg);

                $zustand = $msno === null ? 'aktuell' : ChartKatalog::zustand($pdo, $cfg, $siteId, $msno);
                if ($zustand === 'bauen') {
                    $gedrosselt = ChartKatalog::bauGedrosselt($pdo, $cfg, $siteId, $msno, $now);
                    if ($gedrosselt !== null) {

                        $zustand = $gedrosselt === 'abbruch' ? 'bauen_laeuft' : $gedrosselt;
                    } else {

                        ChartKatalog::bauVermerken($pdo, $cfg, $siteId, $msno, 'abbruch', $now);
                        $bau = ChartKatalog::bauen($pdo, $cfg, $siteId, $msno, $now);

                        if ($bau['status'] !== 'laeuft') {
                            ChartKatalog::bauVermerken($pdo, $cfg, $siteId, $msno, $bau['status'], $now);
                        }

                        try {
                            ElementAnalyse::nachBau($pdo, $cfg, $siteId, $msno, $bau, $now);
                        } catch (\Throwable $e) {
                            error_log('FM ChartsApi: Elementanalyse nach dem Bau uebersprungen: ' . $e->getMessage());
                        }
                        $zustand = $bau['status'] === 'laeuft' ? 'bauen_laeuft'
                            : ($bau['status'] === 'parse' ? 'parse'
                            : ($bau['status'] === 'zuordnung' ? 'zuordnung'
                            : ($bau['status'] === 'leer' ? 'leer'
                            : ($bau['status'] === 'kein_projekt' ? 'kein_projekt' : 'aktuell'))));
                    }
                }
                $f = self::filterAusDaten($daten);
                $offset = isset($daten['offset']) && is_int($daten['offset']) ? max(0, $daten['offset']) : 0;
                $limit  = isset($daten['limit']) && is_int($daten['limit']) ? $daten['limit'] : self::SEITE;
                $s = ($zustand === 'aktuell' || $zustand === 'zuordnung')
                    ? ChartKatalog::suchen($pdo, $siteId, $msno, $f, $offset, $limit, $now)
                    : array('gesamt' => 0, 'zeilen' => array());
                foreach ($s['zeilen'] as $i => $z) {
                    $s['zeilen'][$i]['text'] = ChartNamen::text((string)$z['typ'], (string)$z['o'], $sprache);

                    $s['zeilen'][$i]['typ_name'] = Elementkatalog::name((string)$z['typ'], $sprache);
                }

                $stand = $msno !== null ? ChartKatalog::stand($pdo, $siteId, $msno) : null;
                $p     = $msno !== null ? ChartKatalog::projektDatei($pdo, $cfg, $siteId, $msno) : null;
                $data  = array(
                    'zustand' => $zustand, 'zeilen' => $s['zeilen'], 'gesamt' => $s['gesamt'], 'offset' => $offset,

                    'anzahl' => Chart::auswahlAnzahl($pdo, $siteId),
                    'aktiv_anzahl' => Chart::auswahlAnzahlSichtbar($pdo, $siteId, $msno, $f, $now),
                    'max_werte' => $g['max_werte'], 'gesperrt' => $g['gesperrt'],
                    'enterprise' => $tier === 'enterprise',
                    'grenzen' => array('max_werte' => $g['max_werte'], 'detail_tage' => $g['detail_tage'], 'stunden_tage' => $g['stunden_tage']),
                    'standort_grenzen' => Chart::standortGrenzen($pdo, $siteId),
                    'katalog_stand' => $stand !== null ? (string)$stand['quelle_ts'] : '',
                    'katalog_epoch' => $p !== null ? (int)$p['aktualisiert_at'] : 0,
                );
                if ($offset === 0) {
                    $data['nicht_mehr_da'] = $zustand === 'aktuell' ? Chart::nichtMehrDa($pdo, $siteId, $msno) : array();
                }
                return array('ok' => true, 'code' => '', 'data' => $data);
            case 'optionen':
                $opt = ChartKatalog::optionen($pdo, $siteId, $msno);

                $typNamen = array();
                foreach ($opt['typ'] as $typ) {
                    $name = Elementkatalog::name($typ, $sprache);
                    $typNamen[$typ] = $name !== null && $name !== '' ? $name : $typ;
                }
                $opt['typ_namen'] = $typNamen;

                if ($msno === null && isset($opt['msno'])) {
                    $namen = array();
                    foreach ($store->miniservers($siteId) as $m) {
                        $namen[(int)$m['msno']] = (string)$m['name'];
                    }
                    $msnoNamen = array();
                    foreach ($opt['msno'] as $n) {
                        $msnoNamen[$n] = isset($namen[$n]) && $namen[$n] !== '' ? $namen[$n] : Lang::t('site.geraet_unbekannt', $n);
                    }
                    $opt['msno_namen'] = $msnoNamen;
                }
                return array('ok' => true, 'code' => '', 'data' => $opt);
            case 'speichern':
                if (!isset($daten['hinzu']) && !isset($daten['weg'])) {
                    return $fehl('ungueltig');
                }
                $hinzu = isset($daten['hinzu']) ? $daten['hinzu'] : array();
                $weg   = isset($daten['weg']) ? $daten['weg'] : array();
                if (!is_array($hinzu) || !is_array($weg) || count($hinzu) > self::LISTE_MAX || count($weg) > self::LISTE_MAX) {
                    return $fehl('ungueltig');
                }
                $r = Chart::auswahlAendern($pdo, $siteId, $msno, $hinzu, $weg, $g['max_werte'], $wer, $now);
                return array('ok' => $r['ok'], 'code' => $r['fehler'], 'data' => array());
            case 'alle_abwaehlen':

                return array('ok' => true, 'code' => '', 'data' => array(
                    'entfernt' => Chart::auswahlSichtbareEntfernen($pdo, $siteId, $msno, self::filterAusDaten($daten), $wer, $now),
                ));
            case 'werte_aktualisieren':

                Audit::log($pdo, $wer, 'chart_wert_anfordern', $siteId, 'ms' . $msno . ': Werte aktualisieren', $now);
                $ra = Chart::werteAktualisieren($pdo, $siteId, $msno, self::filterAusDaten($daten), $now);
                return array('ok' => true, 'code' => '', 'data' => $ra);
            case 'wert_anfordern':
                if (!isset($daten['b'], $daten['o']) || !is_string($daten['b']) || !is_string($daten['o'])) {
                    return $fehl('ungueltig');
                }
                Audit::log($pdo, $wer, 'chart_wert_anfordern', $siteId, 'ms' . $msno, $now);
                $r = Chart::wertAnfordern($pdo, $siteId, $msno, $daten['b'], $daten['o'], $now);
                return array('ok' => $r['ok'], 'code' => $r['fehler'], 'data' => array());
            case 'werte':
                $sl = isset($daten['schluessel']) ? $daten['schluessel'] : null;
                if (!is_array($sl) || count($sl) > self::WERTE_MAX) {
                    return $fehl('ungueltig');
                }
                foreach ($sl as $k) {
                    if (!is_string($k)) {
                        return $fehl('ungueltig');
                    }
                }
                return array('ok' => true, 'code' => '', 'data' => array('werte' => Chart::werteAbfragen($pdo, $siteId, $msno, $sl, $now)));
            case 'grenzen':
                if ($tier !== 'enterprise') {
                    return $fehl('lizenz');
                }
                if (Chart::locked($cfg)) {
                    return $fehl('gesperrt');
                }
                $w = isset($daten['werte']) && is_array($daten['werte']) ? $daten['werte'] : null;
                if ($w === null || !Chart::gueltig($w)) {
                    return $fehl('ungueltig');
                }
                Audit::log($pdo, $wer, 'chart_grenzen', $siteId, json_encode($w), $now);
                Chart::standortSetzen($pdo, $siteId, $w, $now);
                return array('ok' => true, 'code' => '', 'data' => array());
            case 'aktualisieren':
                Audit::log($pdo, $wer, 'chart_projekt_neu', $siteId, 'ms' . $msno, $now);
                ChartKatalog::bauVermerken($pdo, $cfg, $siteId, $msno, 'aufgehoben', $now);
                if (ChartKatalog::projektDatei($pdo, $cfg, $siteId, $msno) === null
                    && \FM\ProjektAblage::zeile($pdo, $siteId, $msno) !== null) {

                    \FM\ProjektAblage::neuAnfordern($pdo, $siteId, $msno, 'nutzer', $now, true, Store::nutzerId($wer));
                } else {
                    $idem = substr(hash('sha256', $siteId . '|projekt_neu|' . $msno . '|' . intdiv($now, 60)), 0, 32);
                    $store->addJob($siteId, 'projekt_neu', array('msno' => $msno), $idem, $now, Store::nutzerId($wer));
                }
                return array('ok' => true, 'code' => '', 'data' => array());
        }
        return $fehl('ungueltig');
    }
}
