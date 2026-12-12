<?php
// Entscheidungslogik des reiteruebergreifenden Freigabe-Popups: Rechte-,
// Lizenz- und Audit-Pruefung, dieselbe Struktur wie FM\Ui\ChartsViewApi.
// ui/freigabe.php ist nur die duenne HTTP-Verkabelung.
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
            // Optionales msno: aufgerufen von der Charts-Uebersicht EINES
            // Miniservers loescht nur dessen Freigaben, aufgerufen von der
            // Standort-weiten Uebersicht (kein msno) alle des Standorts.
            // bereich: nur die Freigaben der Seite, auf der der Button steht
            // (ChartFreigabe::BEREICHE); fehlt er, gilt 'charts' - der
            // einzige Aufrufer bisher.
            $msnoAlle = (isset($daten['msno']) && is_int($daten['msno']) && $daten['msno'] >= 0 && $daten['msno'] <= 999)
                ? $daten['msno'] : null;
            $bereich = isset($daten['bereich']) ? $daten['bereich'] : 'charts';
            if (!is_string($bereich) || !isset(ChartFreigabe::BEREICHE[$bereich])) {
                return $fehl('ungueltig');
            }
            // Dashboards und Systemschemata: genau die ids, die die Liste
            // zeigt (ein Dashboard traegt immer msno 0, msno grenzt hier
            // nichts ab).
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
        // Die erlaubten art-Werte sind die Schluessel des Typkatalogs - EINE
        // Liste fuer Endpunkt und Datenmodell, nicht zwei.
        $art  = isset($daten['art']) && is_string($daten['art']) && isset(ChartFreigabe::TYPEN[$daten['art']])
            ? $daten['art'] : null;
        $zielA = isset($daten['ziel_a']) && is_string($daten['ziel_a']) ? $daten['ziel_a'] : null;
        $zielB = isset($daten['ziel_b']) && is_string($daten['ziel_b']) ? $daten['ziel_b'] : '';
        if ($msno === null || $art === null || $zielA === null) {
            return $fehl('ungueltig');
        }
        $ziel = ChartFreigabe::ziel($art, $zielA, $zielB);

        // Lizenz nur fuer art='wert' (dieselbe Bedingung wie chart_wert_lizenz_ok()) -
        // art='system' (Telemetrie) war nie lizenzgesperrt.
        if ($art === 'wert') {
            $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
            $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
            if (!Chart::erlaubt($tier, $pfad, $signerPub32)) {
                return $fehl('lizenz');
            }
        }

        if ($art === 'dash') {
            // Ein Dashboard haengt nicht an einem Geraet, es traegt seine
            // Geraete in den Kacheln - msno ist deshalb IMMER 0. Eine Zeile
            // mit msno != 0 waere ueber die Oberflaeche nie wieder zu finden
            // (ui/dashboard.php und dashboard.js suchen mit msno 0), share.php
            // wuerde sie aber ausliefern.
            if ($msno !== 0) {
                return $fehl('ungueltig');
            }
            // Das Ziel ist die Dashboard-id, und sie muss zu DIESEM Standort
            // gehoeren. Ohne diese Pruefung koennte ein Administrator ueber
            // seinen eigenen Standort einen Link auf das Dashboard eines
            // fremden Standorts erzeugen - und share.php liefert ihn danach
            // ohne Anmeldung aus. Dieselbe Pruefung steht ein zweites Mal in
            // share_entscheiden(), weil eine Zeile auch von Hand oder aus
            // einer aelteren Fassung stammen kann.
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
            // Wort fuer Wort dieselbe Pruefung wie bei 'dash': Ein
            // Systemschema haengt nicht an einem Geraet, es traegt seine
            // Geraete in den Elementen - msno ist deshalb IMMER 0.
            if ($msno !== 0) {
                return $fehl('ungueltig');
            }
            // Das Ziel ist die Schema-id, und sie muss zu DIESEM Standort
            // gehoeren. Ohne diese Pruefung koennte ein Administrator ueber
            // seinen eigenen Standort einen Link auf das Schema eines
            // fremden Standorts erzeugen - und share.php liefert ihn danach
            // ohne Anmeldung aus, samt Grundriss.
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

        // Freigabelinks selbst sind eine Lizenzfunktion (ab Silver). Lesen
        // meldet sie dem Popup, damit es gesperrt aufgeht; Loeschen bleibt
        // erlaubt, Speichern nicht.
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
                // Ein fehlendes 'theme' ist KEIN Fehler: Es gilt dann die
                // Vorgabe, also genau das Verhalten von vor dieser Aenderung.
                // Ein FALSCHER Wert dagegen schon - sonst entschiede eine
                // Zeichenkette aus dem Request, was share.php in den <body>
                // schreibt.
                $theme = ChartFreigabe::THEME_STANDARD;
                if (array_key_exists('theme', $daten) && $daten['theme'] !== null) {
                    if (!is_string($daten['theme']) || !in_array($daten['theme'], ChartFreigabe::THEMES, true)) {
                        return $fehl('ungueltig');
                    }
                    $theme = $daten['theme'];
                }
                // Stufe und Zoomausschnitt bringt bei einem Dashboard JEDE
                // KACHEL selbst mit (Spec Abschnitt 8) - das Popup sendet die
                // beiden Felder trotzdem, weil es dasselbe fuer alle Arten
                // ist. Sie werden deshalb hier verworfen und auf den
                // Vorgabewert der Spalte gesetzt, statt gespeichert zu
                // werden: ein abgelegter Wert, den niemand liest, wird
                // irgendwann geglaubt.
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
