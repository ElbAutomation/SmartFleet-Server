<?php
// Auswahl der Chart-Werte in der Partner-UI. Die gesamte Rechte-, Lizenz-
// und Audit-Logik steht hier; ui/charts-auswahl.php ist nur die
// HTTP-Verkabelung. Wie VaultApi::entscheiden(): reine Entscheidung, gibt
// {ok, code, data} zurueck.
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
// msno_namen (Aktion 'optionen', site-weite Ansicht) braucht Lang::t() fuer
// den Fallback-Namen eines Miniservers ohne eigenen Namen - anders als
// Chart/ChartKatalog/... bisher nicht garantiert vorgeladen (auch nicht von
// Testdateien, die ChartsApi direkt aufrufen).
require_once __DIR__ . '/../Lang.php';

final class ChartsApi
{
    const MIN = array(
        'suche' => 'betrachter', 'optionen' => 'betrachter', 'werte' => 'betrachter',
        'speichern' => 'administrator', 'alle_abwaehlen' => 'administrator', 'wert_anfordern' => 'administrator',
        'werte_aktualisieren' => 'administrator', 'aktualisieren' => 'administrator', 'grenzen' => 'inhaber',
    );
    /**
     * Aktionen, die ohne msno ("alle Miniserver des Standorts") auskommen -
     * siehe Kommentar an der Pruefstelle. "grenzen" stand schon vorher
     * ohne msno da (Enterprise-Grenzen sind Standort-, nicht Miniserver-
     * Eigenschaft); "suche", "optionen", "alle_abwaehlen",
     * "werte_aktualisieren" und "werte" seit dem Reiter "Systemwerte" auf
     * site.php (Nutzerwunsch 2026-09-22).
     */
    const MSNO_OPTIONAL = array('suche', 'optionen', 'alle_abwaehlen', 'werte_aktualisieren', 'werte', 'grenzen');
    /** Seitengroesse der Suche (ChartKatalog::suchen begrenzt ebenfalls auf 300). */
    const SEITE = 300;
    /** Hoechstzahl der Eintraege je Liste hinzu/weg in einem Aufruf (= Chart::AGENT_MAX). */
    const LISTE_MAX = 2000;
    /** Hoechstzahl der Schluessel je Aufruf von "werte". */
    const WERTE_MAX = 100;

    /**
     * Die Filterfelder aus dem Request, wie sie ChartKatalog::klausel()
     * erwartet - EINE Fassung statt dreier (suche, alle_abwaehlen,
     * werte_aktualisieren), sonst laufen sie irgendwann auseinander und
     * ein Knopf wirkt auf andere Zeilen, als die Tabelle gerade zeigt.
     */
    private static function filterAusDaten(array $daten): array
    {
        $f = array();
        foreach (array('q', 'raum', 'kat', 'typ', 'aktiv', 'visu', 'wert', 'sort', 'dir') as $k) {
            if (isset($daten[$k]) && is_string($daten[$k])) {
                $f[$k] = $daten[$k];
            }
        }
        // msno_filter: der MS-No.-Filter des Reiters "Systemwerte" auf
        // site.php (Nutzerwunsch 2026-09-22) - nur wirksam, wenn die
        // Aktion selbst site-weit laeuft ($msno === null, siehe
        // ChartKatalog::klausel()); bei einer festen $msno (miniserver.php)
        // ignoriert klausel() dieses Feld. Eigener Schluessel als
        // 'msno_filter', NICHT 'msno' - dieser String kaeme sonst mit
        // filterAusDaten() unter demselben Namen an wie das top-level
        // $daten['msno'] (die eigentliche Aktions-Reichweite), obwohl
        // beides Verschiedenes ist (ein String-Filter vs. ein geprueftes int).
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
        // Fehlt msno, ist das seit dem Reiter "Systemwerte" auf site.php
        // (Nutzerwunsch 2026-09-22, alle Miniserver eines Standorts in
        // einer Suche) nicht mehr automatisch ein Fehler - nur noch fuer
        // Aktionen, die zwingend EINEN Miniserver brauchen: "speichern" und
        // "wert_anfordern" aendern/erfragen eine bestimmte Zeile (der
        // Client schickt dafuer die ECHTE msno dieser Zeile, nie "alle"),
        // "aktualisieren" reiht einen Auftrag fuer genau einen Miniserver
        // ein. Die uebrigen (siehe self::MSNO_OPTIONAL) lesen/aendern eine
        // ganze, ggf. site-weite Menge - ChartKatalog::klausel() haelt
        // dafuer bereits "kein msno = alle Miniserver" bereit.
        if ($msno === null && !in_array($aktion, self::MSNO_OPTIONAL, true)) {
            return $fehl('ungueltig');
        }
        $g = Chart::wirksam($pdo, $tier, $cfg, $siteId, $pfad, $signerPub32);

        switch ($aktion) {
            case 'suche':
                Elementkatalog::konfiguriere($cfg);
                // Site-weit (Reiter "Systemwerte" auf site.php, msno===null,
                // Nutzerwunsch 2026-09-22): kein einzelner "Zustand" ist hier
                // sinnvoll - jeder Miniserver des Standorts hat seinen
                // EIGENEN Katalog-Baustand (aktuell/bauen/kein_projekt/...).
                // Diese Ansicht baut deshalb NICHTS an (kein zustand===
                // 'bauen'-Zweig, kein bauVermerken()/bauen()) und liest nur,
                // was je Miniserver schon vorliegt - fehlt einem Miniserver
                // sein Katalog noch, erscheinen seine Zeilen einfach nicht,
                // bis der Partner einmal dessen EIGENEN Reiter
                // "Systemwerte" auf miniserver.php geoeffnet hat (der baut
                // wie gehabt). 'aktuell' ist hier keine echte Aussage ueber
                // einen Baustand, sondern nur "die Tabelle wird angezeigt" -
                // dieselbe Bedeutung, die das Skript (charts-auswahl.js)
                // schon fuer 'aktuell' kennt.
                $zustand = $msno === null ? 'aktuell' : ChartKatalog::zustand($pdo, $cfg, $siteId, $msno);
                if ($zustand === 'bauen') {
                    $gedrosselt = ChartKatalog::bauGedrosselt($pdo, $cfg, $siteId, $msno, $now);
                    if ($gedrosselt !== null) {
                        // 'abbruch' ist kein Fehler der Projektdatei, sondern ein
                        // Bau, der nicht zurueckgekommen ist (Zeitlimit) oder
                        // gerade laeuft. Fuer den Betrachter ist beides dasselbe:
                        // gleich nochmal nachsehen.
                        $zustand = $gedrosselt === 'abbruch' ? 'bauen_laeuft' : $gedrosselt;
                    } else {
                        // Der Riegel wird VOR dem Bau gesetzt, nicht erst danach.
                        // Raeumt max_execution_time den Prozess mitten im Parsen
                        // ab, kommt bauen() nie zurueck - ohne Vorabvermerk
                        // stuende dann kein Riegel, und der naechste Aufruf von
                        // "suche" (auch der eines anderen Betrachters) liefe
                        // dieselbe grosse Datei erneut bis zum naechsten
                        // Zeitlimit durch. Der Vermerk danach ueberschreibt ihn
                        // mit dem echten Ergebnis oder loescht ihn.
                        ChartKatalog::bauVermerken($pdo, $cfg, $siteId, $msno, 'abbruch', $now);
                        $bau = ChartKatalog::bauen($pdo, $cfg, $siteId, $msno, $now);
                        // Bei 'laeuft' bleibt der Vorabvermerk stehen: Gebaut wird
                        // in einem ANDEREN Prozess, und dessen Riegel duerfen wir
                        // nicht wegnehmen - stirbt jener, stuende sonst wieder
                        // keiner da.
                        if ($bau['status'] !== 'laeuft') {
                            ChartKatalog::bauVermerken($pdo, $cfg, $siteId, $msno, $bau['status'], $now);
                        }
                        // Der Bau hat die Projektdatei gerade gelesen und
                        // kennt ihre nicht analysierten Typen - die gehen in
                        // die Warteschlange, bevor die Liste mit dem naechsten
                        // bauen() ueberschrieben wird. Fail-open: Eine nicht
                        // schreibbare elements_custom.json oder eine fehlende
                        // Tabelle darf die Suche nicht scheitern lassen.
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
                    // Nutzerwunsch 2026-09-22: die Spalte "Typ" soll den
                    // Klartextnamen aus dem Elementkatalog zeigen (wie
                    // schon der Ausgang), nicht die rohe LoxPLAN-Typkennung
                    // (z.B. "MeterPUni") - die bleibt als typ erhalten,
                    // falls es keine Uebersetzung gibt oder der Typ selbst
                    // gebraucht wird (Filter, Tooltip).
                    $s['zeilen'][$i]['typ_name'] = Elementkatalog::name((string)$z['typ'], $sprache);
                }
                // Kein einzelner Katalog-Stand/keine einzelne Projektdatei
                // in der site-weiten Ansicht (siehe oben) - katalog_stand
                // bleibt leer, katalog_epoch 0; das Skript zeigt dann keine
                // Datumsangabe im Einleitungstext (standEpoch(), dieselbe
                // Regel wie bei einer neu angelegten Anlage ohne Katalog).
                $stand = $msno !== null ? ChartKatalog::stand($pdo, $siteId, $msno) : null;
                $p     = $msno !== null ? ChartKatalog::projektDatei($pdo, $cfg, $siteId, $msno) : null;
                $data  = array(
                    'zustand' => $zustand, 'zeilen' => $s['zeilen'], 'gesamt' => $s['gesamt'], 'offset' => $offset,
                    // anzahl = ganzer Standort (daran haengt die Lizenzgrenze),
                    // aktiv_anzahl = die Rueckfrage von "Alle deaktivieren":
                    // seit 2026-09-22 nur noch aktive Zeilen, die der
                    // AKTUELLE Filter zeigt, nicht mehr die gesamte Auswahl
                    // dieses Miniservers. Der Browser kann das nicht
                    // zaehlen: er kennt immer nur die geladenen Zeilen.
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
                // Nutzerwunsch 2026-09-22: Die Tabellenspalte "Typ" zeigt
                // seit heute den Klartext - das Filter-Dropdown zeigte
                // weiterhin die rohe LoxPLAN-Kennung. typ_namen liefert die
                // Uebersetzung je rohem Wert dazu (Wert bleibt der Filter-
                // schluessel, der im Katalog steht); ohne Uebersetzung
                // bleibt die rohe Kennung als Anzeige.
                $typNamen = array();
                foreach ($opt['typ'] as $typ) {
                    $name = Elementkatalog::name($typ, $sprache);
                    $typNamen[$typ] = $name !== null && $name !== '' ? $name : $typ;
                }
                $opt['typ_namen'] = $typNamen;
                // msno_namen: Anzeigename je Miniserver-Nummer fuer den
                // MS-No.-Filter der site-weiten Ansicht (Nutzerwunsch
                // 2026-09-22) - dasselbe Muster wie Meldungen::geraetName()
                // auf site.php (dort mit dem Standort-eigenen
                // $geraeteNamen), hier direkt aus fm_miniserver, weil
                // ChartsApi keine Seiten-Vorbereitung mit vorgeladenen
                // Geraetenamen bekommt.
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
                // Wirkt nur auf das, was der aktuelle Filter zeigt (Nutzer-
                // korrektur 2026-09-22, "Alle deaktivieren") - derselbe
                // Filter, den "suche" schon bekommt.
                return array('ok' => true, 'code' => '', 'data' => array(
                    'entfernt' => Chart::auswahlSichtbareEntfernen($pdo, $siteId, $msno, self::filterAusDaten($daten), $wer, $now),
                ));
            case 'werte_aktualisieren':
                // Fordert fuer alle sichtbaren (gefilterten) Zeilen mit
                // bereits bekanntem Wert eine neue Messung an - derselbe
                // Knopf hiess bis 2026-09-22 "Aktualisieren" und las
                // stattdessen die Projektdatei neu ein (Auftrag
                // projekt_neu); das bleibt dem Knopf im leeren Zustand
                // vorbehalten (Aktion "aktualisieren" unten).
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
                    // Versiegelt oder nicht abgelegt: Der Server kann nicht neu
                    // bauen und laesst das Gateway trotz gleichem sha256 neu
                    // senden (neu_noetig, Spec 2026-10-20, 6.5).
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
