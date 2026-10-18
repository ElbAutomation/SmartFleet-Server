<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM\Ui;

use FM\Audit;
use FM\Challenge;
use FM\Fernwartung;
use FM\Rpc;
use FM\Rollen;
use FM\Store;
use PDO;

final class FernwartungApi
{

    public static function entscheiden(PDO $pdo, array $chk, array $wer, string $siteId, string $aktion, array $daten, int $now, int $msno = 0,
                                       array $cfg = array()): array
    {

        $nein = function (string $code): array {
            return array('ok' => false, 'code' => $code, 'data' => array());
        };

        if (!Layout::sessionOk($chk)) {
            return $nein('sitzung');
        }
        $store = new Store($pdo);
        $site  = $store->siteById($siteId);
        if (empty($site)) {
            return $nein('unbekannt');
        }

        require_once __DIR__ . '/../Nummern.php';
        require_once __DIR__ . '/../Rpc.php';
        $geraet = \FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
        if ($geraet === null && $msno !== 0) {
            return $nein('unbekannt');
        }
        $g = $geraet !== null ? $geraet : $siteId;
        $gs = $store->siteById($siteId, $g);
        $gateway = isset($gs['agent_typ']) && $gs['agent_typ'] === 'esp32';

        $typ = null;
        $auditAktion = null;
        $auditDetail = '';
        if ($aktion === 'oeffnen') {
            $typ = $gateway ? 'rpc_open' : 'tunnel_open';
        } elseif ($aktion === 'schliessen') {
            $typ = $gateway ? 'rpc_close' : 'tunnel_close';
        } elseif ($aktion === 'aufruf' || $aktion === 'ergebnisse' || $aktion === 'netzstand') {
            if (!$gateway) {
                return $nein('ungueltig');
            }

            $wp = isset($daten['params']) && is_array($daten['params']) ? $daten['params'] : array();
            if ($aktion === 'aufruf' && isset($daten['methode']) && $daten['methode'] === 'web' && isset($wp['m']) && $wp['m'] === 'POST') {
                $auditAktion = 'rpc_web';
                $auditDetail = isset($wp['pfad']) && is_string($wp['pfad']) ? mb_substr($wp['pfad'], 0, 40, 'UTF-8') : '';
            }
        } elseif ($aktion === 'paket_start' || $aktion === 'paket_stueck') {

            if (!$gateway) {
                return $nein('ungueltig');
            }
            if ($aktion === 'paket_start') {
                $auditAktion = 'rpc_paket';
                $auditDetail = isset($daten['groesse']) && is_int($daten['groesse']) ? (string)$daten['groesse'] : '';
            }
        } elseif ($aktion !== 'zustand' && $aktion !== 'challenge') {
            return $nein('ungueltig');
        }
        if ($typ !== null) {
            $auditAktion = 'aktion_' . $typ;
        }

        if ($auditAktion !== null) {
            Audit::log($pdo, $wer, $auditAktion, $siteId, $auditDetail, $now);
        }
        if (!Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
            return $nein('berechtigung');
        }

        if ($aktion === 'zustand') {

            if ($gateway && !empty($daten['zuschauer'])) {
                Rpc::zuschauen($pdo, $siteId, $g, $now);
            }
            return array('ok' => true, 'code' => '', 'data' => $gateway
                ? Rpc::zustand($pdo, $siteId, $g, $now) : Fernwartung::zustand($pdo, $siteId, $now, $msno));
        }

        if ($aktion === 'netzstand') {
            $seit = isset($daten['seit']) && is_int($daten['seit']) ? $daten['seit'] : $now;
            return array('ok' => true, 'code' => '', 'data' => array('ergebnis' => Rpc::netzstand($pdo, $siteId, $seit), 'jetzt' => $now));
        }
        if ($aktion === 'ergebnisse') {
            $seit = isset($daten['seit']) && is_int($daten['seit']) ? $daten['seit'] : 0;
            return array('ok' => true, 'code' => '', 'data' => array(
                'aufrufe' => Rpc::ergebnisse($pdo, $siteId, $g, $seit, $now),
                'zustand' => Rpc::zustand($pdo, $siteId, $g, $now),
            ));
        }

        if ($site['state'] !== 'active') {
            return $nein('deaktiviert');
        }

        if ($aktion === 'challenge') {
            $c = Challenge::erzeugen($pdo, $siteId, $now);
            return array('ok' => true, 'code' => '', 'data' => array('nonce' => $c['nonce'], 'expires' => $c['expires']));
        }

        if ($aktion === 'paket_start' || $aktion === 'paket_stueck') {
            require_once __DIR__ . '/../GwPaket.php';
            if (Rpc::zustand($pdo, $siteId, $g, $now)['zustand'] !== 'offen') {
                return $nein('fern_beendet');
            }
            if ($aktion === 'paket_start') {
                $gr = isset($daten['groesse']) && is_int($daten['groesse']) ? $daten['groesse'] : 0;
                $p = \FM\GwPaket::start($cfg, $siteId, $g, $gr, $now);
                return $p['ok'] ? array('ok' => true, 'code' => '', 'data' => array('id' => $p['id'])) : $nein($p['code']);
            }
            $id = isset($daten['id']) && is_string($daten['id']) ? $daten['id'] : '';
            $ab = isset($daten['ab']) && is_int($daten['ab']) ? $daten['ab'] : -1;
            $roh = isset($daten['b64']) && is_string($daten['b64']) ? base64_decode($daten['b64'], true) : false;
            if ($roh === false) {
                return $nein('paket_stueck');
            }
            $p = \FM\GwPaket::stueck($cfg, $siteId, $g, $id, $ab, $roh, $now);
            return $p['ok'] ? array('ok' => true, 'code' => '', 'data' => array('ab' => $p['ab'], 'fertig' => $p['fertig'], 'v' => $p['v']))
                : $nein($p['code']);
        }

        if ($aktion === 'aufruf') {
            $methode = isset($daten['methode']) && is_string($daten['methode']) ? $daten['methode'] : '';
            $params = isset($daten['params']) && is_array($daten['params']) ? $daten['params'] : array();
            $a = Rpc::aufruf($pdo, $siteId, $g, $methode, $params, Store::nutzerId($wer), $now);
            return $a['ok'] ? array('ok' => true, 'code' => '', 'data' => array('id' => $a['id'])) : $nein($a['code']);
        }
        if ($gateway && $typ === 'rpc_close') {
            Rpc::beenden($pdo, $siteId, $g, 'manuell', $now);
            return array('ok' => true, 'code' => '', 'data' => Rpc::zustand($pdo, $siteId, $g, $now));
        }

        $erg = Fernwartung::auftrag($pdo, $store, $siteId, $typ, $daten, $now, Store::nutzerId($wer), $geraet);
        if (!$erg['ok']) {
            return $nein($erg['code']);
        }
        return array('ok' => true, 'code' => '', 'data' => $gateway
            ? Rpc::zustand($pdo, $siteId, $g, $now) : Fernwartung::zustand($pdo, $siteId, $now, $msno));
    }
}
