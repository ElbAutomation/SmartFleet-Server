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
use FM\Rollen;
use FM\Store;
use PDO;

final class FernwartungApi
{

    public static function entscheiden(PDO $pdo, array $chk, array $wer, string $siteId, string $aktion, array $daten, int $now, int $msno = 0): array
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

        $typ = null;
        if ($aktion === 'oeffnen') {
            $typ = 'tunnel_open';
        } elseif ($aktion === 'schliessen') {
            $typ = 'tunnel_close';
        } elseif ($aktion !== 'zustand' && $aktion !== 'challenge') {
            return $nein('ungueltig');
        }

        if ($typ !== null) {
            Audit::log($pdo, $wer, 'aktion_' . $typ, $siteId, '', $now);
        }
        if (!Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
            return $nein('berechtigung');
        }

        require_once __DIR__ . '/../Nummern.php';
        $geraet = \FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
        if ($geraet === null && $msno !== 0) {
            return $nein('unbekannt');
        }

        if ($aktion === 'zustand') {
            return array('ok' => true, 'code' => '', 'data' => Fernwartung::zustand($pdo, $siteId, $now, $msno));
        }

        if ($site['state'] !== 'active') {
            return $nein('deaktiviert');
        }

        if ($aktion === 'challenge') {
            $c = Challenge::erzeugen($pdo, $siteId, $now);
            return array('ok' => true, 'code' => '', 'data' => array('nonce' => $c['nonce'], 'expires' => $c['expires']));
        }

        $erg = Fernwartung::auftrag($pdo, $store, $siteId, $typ, $daten, $now, Store::nutzerId($wer), $geraet);
        if (!$erg['ok']) {
            return $nein($erg['code']);
        }
        return array('ok' => true, 'code' => '', 'data' => Fernwartung::zustand($pdo, $siteId, $now, $msno));
    }
}
