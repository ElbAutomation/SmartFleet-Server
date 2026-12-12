<?php
// Entscheidungslogik des Reiters "Charts": Rechte-, Lizenz- und
// Audit-Pruefung, dieselbe Struktur wie FM\Ui\ChartsApi (Auswahl in
// "Systemwerte"). ui/charts-view.php ist nur die duenne HTTP-Verkabelung.
declare(strict_types=1);

namespace FM\Ui;

use FM\Audit;
use FM\Chart;
use FM\ChartFreigabe;
use FM\Lizenz;
use FM\Rollen;
use FM\Store;
use PDO;

require_once __DIR__ . '/../Chart.php';
require_once __DIR__ . '/../ChartFreigabe.php';

final class ChartsViewApi
{
    const MIN = array(
        'karten' => 'betrachter', 'verlauf' => 'betrachter', 'reihenfolge_lesen' => 'betrachter',
        'konfig_speichern' => 'administrator', 'reihenfolge_speichern' => 'administrator',
    );
    /** Wie ChartsApi::MSNO_OPTIONAL: diese Aktionen kennen auch die site-weite Ansicht (msno=null). */
    const MSNO_OPTIONAL = array('karten', 'reihenfolge_lesen', 'reihenfolge_speichern');
    /** Kartenblock-Groesse (Nutzerwunsch: 25er Bloecke). */
    const SEITE = 25;
    /** Hoechstzahl Schluessel je "verlauf"-Aufruf - ein Kartenblock. */
    const VERLAUF_MAX = self::SEITE;
    /** Hoechstzahl Zeilen je "reihenfolge_speichern"-Aufruf (= Chart::AGENT_MAX). */
    const REIHENFOLGE_MAX = 2000;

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
        $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
        if (!Chart::erlaubt($tier, $pfad, $signerPub32)) {
            return $fehl('lizenz');
        }
        $msno = (isset($daten['msno']) && is_int($daten['msno']) && $daten['msno'] >= 1 && $daten['msno'] <= 999)
            ? $daten['msno'] : null;
        if ($msno === null && !in_array($aktion, self::MSNO_OPTIONAL, true)) {
            return $fehl('ungueltig');
        }

        switch ($aktion) {
            case 'karten':
                // Selber Aufraeum-Zeitpunkt wie share.php (kein Cron
                // verfuegbar) - der Reiter "Charts" wird oft genug geoeffnet,
                // um abgelaufene Freigaben zeitnah verschwinden zu lassen.
                ChartFreigabe::abgelaufeneLoeschen($pdo, $now);
                $alle = Chart::darstellungListe($pdo, $siteId, $msno);
                $aktiv = ChartFreigabe::aktiveZiele($pdo, $siteId, $msno, 'wert');
                foreach ($alle as &$z) {
                    $z['freigabe_aktiv'] = isset($aktiv[$z['msno'] . '|' . ChartFreigabe::ziel('wert', $z['block_uuid'], $z['out_name'])]);
                }
                unset($z);
                $offset = isset($daten['offset']) && is_int($daten['offset']) ? max(0, $daten['offset']) : 0;
                $seite = array_slice($alle, $offset, self::SEITE);
                $antwort = array(
                    'zeilen' => $seite, 'gesamt' => count($alle), 'offset' => $offset,
                    // Derselbe Bereich, den "Alle Freigaben loeschen" hier
                    // loescht: nur Chart-Freigaben (Nutzervorgabe 2026-11-04).
                    'hat_aktive_freigaben' => ChartFreigabe::gibtEsFreigaben($pdo, $siteId, $msno, 'charts'),
                );
                // Belegte und freie Plaetze des Standorts fuer den Satz ueber
                // dem Raster (Nutzerwunsch 2026-10-01) - nur mit dem ersten
                // Block, "Mehr laden" aendert daran nichts. Gezaehlt werden
                // die aktivierten Werte des ganzen Standorts, an denen die
                // Lizenzgrenze haengt (wie 'anzahl' in ChartsApi); max null
                // heisst unbegrenzt.
                if ($offset === 0) {
                    $antwort['anzahl'] = Chart::auswahlAnzahl($pdo, $siteId);
                    $antwort['max'] = Chart::wirksam($pdo, $tier, $cfg, $siteId, $pfad, $signerPub32)['max_werte'];
                }
                return array('ok' => true, 'code' => '', 'data' => $antwort);
            case 'verlauf':
                if ($msno === null) {
                    return $fehl('ungueltig');
                }
                $sk = isset($daten['skeys']) ? $daten['skeys'] : null;
                if (!is_array($sk) || count($sk) > self::VERLAUF_MAX) {
                    return $fehl('ungueltig');
                }
                foreach ($sk as $k) {
                    if (!is_string($k)) {
                        return $fehl('ungueltig');
                    }
                }
                $bis = $now;
                $von = $bis - 86400;
                $verlauf = Chart::historieBatch($pdo, $siteId, $msno, $sk, Chart::STEP_DETAIL, $von, $bis);
                return array('ok' => true, 'code' => '', 'data' => array('verlauf' => $verlauf));
            case 'reihenfolge_lesen':
                $alle = Chart::darstellungListe($pdo, $siteId, $msno);
                $aktiv = ChartFreigabe::aktiveZiele($pdo, $siteId, $msno, 'wert');
                foreach ($alle as &$z) {
                    $z['freigabe_aktiv'] = isset($aktiv[$z['msno'] . '|' . ChartFreigabe::ziel('wert', $z['block_uuid'], $z['out_name'])]);
                }
                unset($z);
                return array('ok' => true, 'code' => '', 'data' => array('zeilen' => $alle));
            case 'reihenfolge_speichern':
                $liste = isset($daten['reihenfolge']) ? $daten['reihenfolge'] : null;
                if (!is_array($liste) || count($liste) > self::REIHENFOLGE_MAX) {
                    return $fehl('ungueltig');
                }
                if ($msno !== null) {
                    Audit::log($pdo, $wer, 'chart_reihenfolge', $siteId, 'ms' . $msno, $now);
                    Chart::layoutSpeichern($pdo, $siteId, $msno, $liste);
                } else {
                    $geprueft = array();
                    foreach ($liste as $w) {
                        if (!is_array($w) || !isset($w['b'], $w['o'], $w['msno'])
                            || !is_string($w['b']) || !is_string($w['o']) || !is_int($w['msno'])) {
                            return $fehl('ungueltig');
                        }
                        $geprueft[] = $w;
                    }
                    Audit::log($pdo, $wer, 'chart_reihenfolge', $siteId, 'standort', $now);
                    Chart::siteOrderSpeichern($pdo, $siteId, $geprueft, $now);
                }
                return array('ok' => true, 'code' => '', 'data' => array());
            case 'konfig_speichern':
                if ($msno === null || !isset($daten['b'], $daten['o'], $daten['typ'], $daten['wert_modus'])
                    || !is_string($daten['b']) || !is_string($daten['o'])
                    || !is_string($daten['typ']) || !is_string($daten['wert_modus'])) {
                    return $fehl('ungueltig');
                }
                // Fehlendes Feld heisst "automatisch" (null), eine leere
                // Zeichenkette dagegen "ausdruecklich keine Einheit". Ein
                // aelterer Browser-Stand, der das Feld nicht schickt, aendert
                // die Einheit also nicht.
                $einheit = null;
                if (array_key_exists('einheit', $daten) && $daten['einheit'] !== null) {
                    if (!is_string($daten['einheit'])) {
                        return $fehl('ungueltig');
                    }
                    $einheit = $daten['einheit'];
                }
                Audit::log($pdo, $wer, 'chart_konfig', $siteId, 'ms' . $msno . ': ' . $daten['b'] . '|' . $daten['o'], $now);
                $ok = Chart::konfigSpeichern($pdo, $siteId, $msno, $daten['b'], $daten['o'], $daten['typ'], $daten['wert_modus'], $einheit);
                return $ok ? array('ok' => true, 'code' => '', 'data' => array()) : $fehl('ungueltig');
        }
        return $fehl('ungueltig');
    }
}
