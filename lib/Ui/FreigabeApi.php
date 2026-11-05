<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use FM\Audit;
use FM\Chart;
use FM\ChartFreigabe;
use FM\Dashboard;
use FM\Schema;
use FM\Lizenz;
use FM\Rollen;
use FM\Store;
use PDO;

require_once __DIR__ . '/../ChartFreigabe.php';
require_once __DIR__ . '/../Chart.php';
require_once __DIR__ . '/../Dashboard.php';
require_once __DIR__ . '/../Schema.php';

final class FreigabeApi
{
    const MIN = array(
        'lesen' => 'administrator', 'speichern' => 'administrator',
        'loeschen' => 'administrator', 'alle_loeschen' => 'administrator',
    );

    public static function entscheiden(
        PDO $pdo, array $chk, array $wer, string $siteId, string $aktion, array $daten, int $now,
        ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null, array $cfg = array()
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

        if ($aktion === 'alle_loeschen') {

            $msnoAlle = (isset($daten['msno']) && is_int($daten['msno']) && $daten['msno'] >= 0 && $daten['msno'] <= 999)
                ? $daten['msno'] : null;
            $bereich = isset($daten['bereich']) ? $daten['bereich'] : 'charts';
            if (!is_string($bereich) || !isset(ChartFreigabe::BEREICHE[$bereich])) {
                return $fehl('ungueltig');
            }

            if ($bereich !== 'charts') {
                $ziele = isset($daten['ziele']) ? $daten['ziele'] : null;
                if (!is_array($ziele) || count($ziele) > 1000) {
                    return $fehl('ungueltig');
                }
                foreach ($ziele as $z) {
                    if (!is_string($z) || $z === '' || strlen($z) > 190) {
                        return $fehl('ungueltig');
                    }
                }
                Audit::log($pdo, $wer, 'freigabe_alle_loeschen', $siteId, $bereich . ' ' . count($ziele), $now);
                $n = ChartFreigabe::alleLoeschenFuerZiele($pdo, $siteId, $bereich, $ziele);
                return array('ok' => true, 'code' => '', 'data' => array('anzahl' => $n));
            }
            if ($msnoAlle !== null) {
                Audit::log($pdo, $wer, 'freigabe_alle_loeschen', $siteId, $bereich . ' ms' . $msnoAlle, $now);
                $n = ChartFreigabe::alleLoeschenFuerMiniserver($pdo, $siteId, $msnoAlle, $bereich);
            } else {
                Audit::log($pdo, $wer, 'freigabe_alle_loeschen', $siteId, $bereich . ' standort', $now);
                $n = ChartFreigabe::alleLoeschenFuerStandort($pdo, $siteId, $bereich);
            }
            return array('ok' => true, 'code' => '', 'data' => array('anzahl' => $n));
        }

        $msno = (isset($daten['msno']) && is_int($daten['msno']) && $daten['msno'] >= 0 && $daten['msno'] <= 999)
            ? $daten['msno'] : null;

        $art  = isset($daten['art']) && is_string($daten['art']) && isset(ChartFreigabe::TYPEN[$daten['art']])
            ? $daten['art'] : null;
        $zielA = isset($daten['ziel_a']) && is_string($daten['ziel_a']) ? $daten['ziel_a'] : null;
        $zielB = isset($daten['ziel_b']) && is_string($daten['ziel_b']) ? $daten['ziel_b'] : '';
        if ($msno === null || $art === null || $zielA === null) {
            return $fehl('ungueltig');
        }
        $ziel = ChartFreigabe::ziel($art, $zielA, $zielB);

        if ($art === 'wert') {
            $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
            $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
            if (!Chart::erlaubt($tier, $pfad, $signerPub32)) {
                return $fehl('lizenz');
            }
        }

        if ($art === 'dash') {

            if ($msno !== 0) {
                return $fehl('ungueltig');
            }

            $dash = Dashboard::lesen($pdo, $ziel);
            if ($dash === null || $dash['site_id'] !== $siteId) {
                return $fehl('unbekannt');
            }
            $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
            $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
            if (!Dashboard::erlaubt($tier, $pfad, $signerPub32)) {
                return $fehl('lizenz');
            }
        }

        if ($art === 'schema') {

            if ($msno !== 0) {
                return $fehl('ungueltig');
            }

            $schema = Schema::lesen($pdo, $ziel);
            if ($schema === null || $schema['site_id'] !== $siteId) {
                return $fehl('unbekannt');
            }
            $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
            $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
            if (!Schema::erlaubt($tier, $pfad, $signerPub32)) {
                return $fehl('lizenz');
            }
        }

        $tierF = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        $freigabenErlaubt = ChartFreigabe::erlaubt(
            $tierF, $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD, $signerPub32
        );

        switch ($aktion) {
            case 'lesen':
                $zeile = ChartFreigabe::finden($pdo, $siteId, $msno, $art, $ziel);
                return array('ok' => true, 'code' => '', 'data' => array(
                    'zeile' => $zeile, 'link' => $zeile !== null ? self::link($cfg, $zeile['token']) : null,
                    'erlaubt' => $freigabenErlaubt,
                ));
            case 'speichern':
                if (!$freigabenErlaubt) {
                    return $fehl('lizenz');
                }
                if (!isset($daten['login_pflicht'], $daten['stufe']) || !is_bool($daten['login_pflicht'])
                    || !is_string($daten['stufe']) || !in_array($daten['stufe'], ChartFreigabe::STUFEN, true)) {
                    return $fehl('ungueltig');
                }
                $zoom = null;
                if (array_key_exists('zoom', $daten) && $daten['zoom'] !== null) {
                    if (!is_string($daten['zoom']) || !array_key_exists($daten['zoom'], ChartFreigabe::ZOOM_KATALOG)) {
                        return $fehl('ungueltig');
                    }
                    $zoom = $daten['zoom'];
                }
                $gueltigDauer = null;
                if (array_key_exists('gueltig_dauer', $daten) && $daten['gueltig_dauer'] !== null) {
                    if (!is_string($daten['gueltig_dauer']) || !array_key_exists($daten['gueltig_dauer'], ChartFreigabe::GUELTIG_KATALOG)) {
                        return $fehl('ungueltig');
                    }
                    $gueltigDauer = $daten['gueltig_dauer'];
                }

                $theme = ChartFreigabe::THEME_STANDARD;
                if (array_key_exists('theme', $daten) && $daten['theme'] !== null) {
                    if (!is_string($daten['theme']) || !in_array($daten['theme'], ChartFreigabe::THEMES, true)) {
                        return $fehl('ungueltig');
                    }
                    $theme = $daten['theme'];
                }

                $stufeWert = (string)$daten['stufe'];
                if ($art === 'dash' || $art === 'schema') {
                    $stufeWert = 'fein';
                    $zoom      = null;
                }
                $warBestehend = ChartFreigabe::finden($pdo, $siteId, $msno, $art, $ziel) !== null;
                $userId = isset($wer['id']) && is_numeric($wer['id']) ? (int)$wer['id'] : null;
                Audit::log(
                    $pdo, $wer, $warBestehend ? 'freigabe_aendern' : 'freigabe_anlegen',
                    $siteId, 'ms' . $msno . ': ' . $art . '|' . $ziel, $now
                );
                $zeile = ChartFreigabe::speichern(
                    $pdo, $siteId, $msno, $art, $ziel, (bool)$daten['login_pflicht'], $stufeWert, $zoom, $userId, $now,
                    $gueltigDauer, $theme
                );
                return array('ok' => true, 'code' => '', 'data' => array(
                    'zeile' => $zeile, 'link' => self::link($cfg, $zeile['token']),
                ));
            case 'loeschen':
                Audit::log($pdo, $wer, 'freigabe_loeschen', $siteId, 'ms' . $msno . ': ' . $art . '|' . $ziel, $now);
                ChartFreigabe::loeschen($pdo, $siteId, $msno, $art, $ziel);
                return array('ok' => true, 'code' => '', 'data' => array());
            default:
                return $fehl('ungueltig');
        }
    }

    private static function link(array $cfg, string $token): string
    {
        $baseUrl = isset($cfg['base_url']) ? rtrim((string)$cfg['base_url'], '/') : '';
        return $baseUrl . '/share.php?t=' . $token;
    }
}
