<?php
// Werte EINER Dashboard-Kachel. Eine Funktion je Kachelart, alle mit
// derselben Antwortform: ein Eintrag traegt IMMER 'id', 'art', 'msno',
// 'geraet' und 'status'.
//
// status 'fehlt' statt einer fehlenden Kachel: Ein Teil eines Monitors, der
// sich stillschweigend aufloest, ist schlimmer als eine sichtbar leere
// Kachel - und wird der Wert wieder aktiviert, ist das Dashboard sofort
// wieder vollstaendig (Spec 10).
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Chart.php';
require_once __DIR__ . '/ChartFreigabe.php';
require_once __DIR__ . '/Events.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Lizenz.php';
require_once __DIR__ . '/Metrics.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Systemmetriken.php';
require_once __DIR__ . '/Ui/Geraetebox.php';
require_once __DIR__ . '/Ui/Firmware.php';
require_once __DIR__ . '/Ui/Miniservers.php';

final class DashboardDaten
{
    /**
     * Zeitfenster und Verdichtungsstufe einer Kachel.
     *
     * Der Zoom wird beim ANZEIGEN relativ zu "jetzt" gerechnet, nicht beim
     * Speichern eingefroren - dasselbe Muster wie bei der Chart-Freigabe,
     * und die Voraussetzung dafuer, dass ein Monitor mitlaeuft.
     *
     * Ein Zoom kann nur VERKUERZEN: "letzte 30 Tage" auf einer fein-Kachel
     * wuerde sonst 30 Tage Detaildaten anfordern, die es gar nicht gibt.
     *
     * @return array{0:int,1:int,2:int} von, bis, step
     */
    public static function fenster(array $kachel, int $now, int $stundenTage): array
    {
        $grob = isset($kachel['stufe']) && $kachel['stufe'] === 'grob';
        $step = $grob ? Chart::STEP_STUNDE : Chart::STEP_DETAIL;
        $spanne = $grob ? $stundenTage * 86400 : 86400;
        $zoom = isset($kachel['zoom']) ? $kachel['zoom'] : null;
        if (is_string($zoom) && isset(ChartFreigabe::ZOOM_KATALOG[$zoom])) {
            $spanne = min($spanne, ChartFreigabe::ZOOM_KATALOG[$zoom]);
        }
        return array($now - $spanne, $now, $step);
    }

    /**
     * Geraete eines Standorts in der Form, die eine() erwartet: zuerst die
     * Geraete selbst (LoxBerry/Gateway, 'ist_loxberry' => true, je mit ihrer
     * Nummer aus fm_nummer - Spec 2026-10-06-mehrere-geraete), dann die
     * Miniserver. Bei genau einem Geraet heisst es wie bisher nach seinem
     * Typ; bei mehreren nach seinem eigenen Namen, damit sie unterscheidbar
     * sind.
     */
    public static function geraete(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare('SELECT n.msno, d.typ, d.name, d.last_seen FROM fm_nummer n '
            . "JOIN fm_device d ON d.id = n.device_id WHERE n.site_id = ? AND n.art = 'geraet' ORDER BY n.msno");
        $st->execute(array($siteId));
        $zeilen = $st->fetchAll();
        if (count($zeilen) === 0) {
            // Altbestand ohne Nummerntabelle: msno 0 mit dem Stand des Standorts.
            $st = $pdo->prepare('SELECT last_seen FROM fm_site WHERE id = ?');
            $st->execute(array($siteId));
            $ls = $st->fetchColumn();
            $zeilen = array(array('msno' => 0, 'typ' => Systemmetriken::istGateway($pdo, $siteId) ? 'esp32' : 'loxberry',
                'name' => null, 'last_seen' => ($ls === false) ? null : $ls));
        }
        $out = array();
        foreach ($zeilen as $z) {
            $gateway = (string)$z['typ'] === 'esp32';
            $typName = Lang::t($gateway ? 'common.geraetetyp_gateway' : 'common.geraetetyp_loxberry');
            $eigen = ($z['name'] !== null && (string)$z['name'] !== '') ? (string)$z['name'] : '';
            $out[] = array(
                'msno' => (int)$z['msno'], 'ist_loxberry' => true,
                'last_seen' => $z['last_seen'] === null ? null : (int)$z['last_seen'],
                'name' => (count($zeilen) > 1 && $eigen !== '') ? $eigen : $typName,
                'agent_typ' => $gateway ? 'esp32' : 'loxberry',
            );
        }
        foreach ((new Store($pdo))->miniservers($siteId) as $m) {
            $out[] = array(
                'msno'         => (int)$m['msno'],
                'name'         => (string)$m['name'],
                'ist_loxberry' => false,
                'serial'       => isset($m['serial']) ? (string)$m['serial'] : '',
                'firmware'     => isset($m['firmware']) ? (string)$m['firmware'] : '',
                'last_seen'    => isset($m['last_seen']) ? (int)$m['last_seen'] : null,
                'reachable'    => isset($m['reachable']) ? ((int)$m['reachable'] === 1) : false,
            );
        }
        return $out;
    }

    private static function geraetFinden(array $geraete, int $msno): ?array
    {
        foreach ($geraete as $g) {
            if ((int)$g['msno'] === $msno) {
                return $g;
            }
        }
        return null;
    }

    /**
     * Zwischenspeicher fuer alles, was je DASHBOARD gleich ist, aber je
     * KACHEL gebraucht wird: die Lizenzpruefung "charts" (eine Ed25519-
     * Verifikation samt Dateizugriff, FM\Lizenz hat keinen Cache), die
     * wirksamen Chart-Grenzen (eine zweite Verifikation), der Live-Stand und
     * die beiden Ereignis-Aggregationen ueber fm_event.
     *
     * Ohne ihn loeste ein oeffentlich geteiltes Dashboard an der Obergrenze
     * (60 Kacheln) je anonymem Aufruf bis zu ~120 Signaturpruefungen, ~60
     * Live-Abfragen und ~120 GROUP-BY-Aggregationen aus - und share.php hat
     * keine Drossel, die Seite laedt sich jede Minute selbst neu. Der
     * kleinste gemeinsame Nenner dieses Projekts sind 10 Datenbank-
     * verbindungen und 30 s Laufzeit.
     *
     * Der Zwischenspeicher kommt PER REFERENZ herein und ist optional: wird
     * er nicht uebergeben (eine() ist oeffentlich und wird auch einzeln
     * aufgerufen), bleibt er null und jeder Wert wird wie zuvor einzeln
     * gerechnet. Gefuellt wird TRAEGE, erst beim ersten Bedarf - ein
     * Dashboard aus lauter Zustandskacheln loest so keine Lizenzpruefung aus,
     * die es vorher auch nicht hatte.
     *
     * @param mixed $rechnen callable ohne Argumente
     * @return mixed
     */
    private static function gemerkt(?array &$cache, string $schluessel, callable $rechnen)
    {
        if ($cache !== null && array_key_exists($schluessel, $cache)) {
            return $cache[$schluessel];
        }
        $wert = $rechnen();
        if ($cache !== null) {
            $cache[$schluessel] = $wert;
        }
        return $wert;
    }

    /**
     * @param ?string $pfad   Matrixpfad, null = die ausgelieferte, signierte Matrix
     * @param ?string $signer Signaturschluessel, null = die eingebaute Wurzel
     * @param ?array  $cache  Zwischenspeicher je Dashboard, siehe gemerkt()
     * @return array Eintrag mit mindestens id, art, msno, geraet, status.
     */
    public static function eine(
        PDO $pdo, array $kachel, string $siteId, int $now, string $tier, array $cfg, array $geraete,
        ?string $pfad = null, ?string $signer = null, ?array &$cache = null
    ): array {
        $basis = array(
            'id' => isset($kachel['id']) ? (string)$kachel['id'] : '',
            'art' => (string)$kachel['art'], 'msno' => (int)$kachel['msno'],
            'ziel' => (string)$kachel['ziel'], 'geraet' => '',
            'x' => (int)$kachel['x'], 'y' => (int)$kachel['y'],
            'w' => (int)$kachel['w'], 'h' => (int)$kachel['h'],
            'stufe' => (string)$kachel['stufe'],
            'zoom' => isset($kachel['zoom']) ? $kachel['zoom'] : null,
            'status' => 'fehlt',
        );
        $geraet = self::geraetFinden($geraete, (int)$kachel['msno']);
        if ($geraet === null) {
            return $basis;
        }
        $basis['geraet'] = (string)$geraet['name'];

        switch ($kachel['art']) {
            case 'wert':
                return array_merge($basis, self::wert($pdo, $kachel, $siteId, $now, $tier, $cfg, $pfad, $signer, $cache));
            case 'system':
                return array_merge($basis, self::system($pdo, $kachel, $siteId, $now, $tier, $cfg, $cache));
            case 'gauge':
                return array_merge($basis, self::gauge($pdo, $kachel, $siteId, $geraet, $cache));
            case 'zustand':
                return array_merge($basis, self::zustand($pdo, $siteId, $geraet, $now, $cache));
        }
        return $basis;
    }

    /** @return array<int,array> in derselben Reihenfolge wie $kacheln. */
    public static function alle(
        PDO $pdo, array $dash, array $kacheln, int $now, string $tier, array $cfg,
        ?string $pfad = null, ?string $signer = null
    ): array {
        $geraete = self::geraete($pdo, (string)$dash['site_id']);
        // EIN Zwischenspeicher fuer das ganze Dashboard - siehe gemerkt().
        $cache = array();
        $out = array();
        foreach ($kacheln as $k) {
            $out[] = self::eine(
                $pdo, $k, (string)$dash['site_id'], $now, $tier, $cfg, $geraete, $pfad, $signer, $cache
            );
        }
        return $out;
    }

    /** Lizenz "charts", je Dashboard einmal - eine Ed25519-Verifikation. */
    private static function chartsErlaubt(string $tier, ?string $pfad, ?string $signer, ?array &$cache): bool
    {
        return (bool)self::gemerkt($cache, 'charts_erlaubt', function () use ($tier, $pfad, $signer) {
            return Chart::erlaubt($tier, $pfad !== null ? $pfad : Lizenz::STANDARD_PFAD, $signer);
        });
    }

    /** Die wirksame Spanne der groben Stufe - eine zweite Verifikation. */
    private static function stundenTage(
        PDO $pdo, string $tier, array $cfg, string $siteId, ?array &$cache
    ): int {
        return (int)self::gemerkt($cache, 'stunden_tage', function () use ($pdo, $tier, $cfg, $siteId) {
            return Chart::anzeigeTage(Chart::wirksam($pdo, $tier, $cfg, $siteId)['stunden_tage']);
        });
    }

    private static function wert(
        PDO $pdo, array $k, string $siteId, int $now, string $tier, array $cfg,
        ?string $pfad = null, ?string $signer = null, ?array &$cache = null
    ): array {
        // Die Kachelart 'wert' haengt an der Lizenz "charts" (Spec Abschnitt 5),
        // dieselbe Bedingung wie chart_wert_lizenz_ok() in ui/chart.php.
        //
        // HIER ist die einzige Schranke, die wirkt. DashboardApi::quellen()
        // blendet solche Kacheln nur im Auswahlfeld aus - das ist
        // Bequemlichkeit, keine Sperre: 'kacheln_speichern' prueft "charts"
        // nirgends, ein selbst gebauter POST legt die Kachel also an. Sie
        // zeigt danach dauerhaft den Hinweis auf die fehlende Quelle. Und
        // ohne diese Pruefung behielte, wer die Lizenz herabstuft, seine
        // bereits abgelegten Chart-Kacheln weiter - in der Partner-UI wie auf
        // der Freigabe-Seite.
        //
        // 'fehlt' ist bewusst derselbe Status wie bei einer abgewaehlten
        // Quelle: die Kachel bleibt stehen und zeigt ihren vorhandenen
        // Hinweistext, das uebrige Dashboard erscheint unveraendert. Und
        // 'system', 'gauge' und 'zustand' laufen hier gar nicht durch - die
        // drei sind Telemetrie und waren nie lizenzgesperrt.
        if (!self::chartsErlaubt($tier, $pfad, $signer, $cache)) {
            return array('status' => 'fehlt');
        }
        $teile = explode('|', (string)$k['ziel'], 2);
        if (count($teile) !== 2) {
            return array('status' => 'fehlt');
        }
        // Die drei Einheitsquellen kommen mit; aufgeloest wird unten mit
        // Chart::einheitWirksam(), derselben Regel wie in ui/chart.php.
        $st = $pdo->prepare('SELECT s.skey, s.label, s.chart_typ, s.wert_modus,'
            . ' s.einheit AS einheit_sel, k.einheit AS einheit_kat, w.einheit AS einheit_agent FROM fm_chart_sel s'
            . ' ' . Chart::JOIN_KATALOG_WERT
            . 'WHERE s.site_id = ? AND s.msno = ? AND s.block_uuid = ? AND s.out_name = ?');
        $st->execute(array($siteId, (int)$k['msno'], $teile[0], $teile[1]));
        $row = $st->fetch();
        if (!$row) {
            // Der Wert ist in "Systemwerte" abgewaehlt worden.
            return array('status' => 'fehlt');
        }
        $stundenTage = self::stundenTage($pdo, $tier, $cfg, $siteId, $cache);
        list($von, $bis, $step) = self::fenster($k, $now, $stundenTage);
        $punkte = Chart::historie($pdo, $siteId, (int)$k['msno'], (string)$row['skey'], $step, $von, $bis);
        // [Zeit in MILLISEKUNDEN, Wert] - genau die Form, die
        // Systemmetriken::reihenLesen() liefert und die FMCharts.verlaufGross()
        // an echarts weiterreicht. Chart::historie() gibt ihre Punkte als
        // ['t','avg','max','n'] zurueck; unverarbeitet wurde daraus im
        // Browser ein Objekt, aus dem weder die Kurve noch die Zeitspanne
        // (daten[i][0]) etwas lesen konnte. Zwei Reihenformate im selben
        // Antwortfeld sind kein Zustand, den ein Aufrufer sortieren sollte.
        //
        // wert_modus wirkt NUR auf der Stundenstufe, genau wie in ui/chart.php
        // (dort $reiheWert): In einem 5-Minuten-Eimer liegt praktisch immer nur
        // eine Messung, Mittelwert und Maximum fallen dort zusammen. Ohne diese
        // Fallunterscheidung zeigte dieselbe Auswahl auf der Kachel eine andere
        // Kurve als auf der Vollansicht - zwei Fassungen derselben Regel.
        $max   = ((string)$row['wert_modus'] === 'max') && $step === Chart::STEP_STUNDE;
        $daten = array();
        foreach ($punkte as $p) {
            $daten[] = array($p['t'] * 1000, round($max ? $p['max'] : $p['avg'], 2));
        }
        return array(
            'status' => 'ok', 'label' => (string)$row['label'],
            'chart_typ' => (string)$row['chart_typ'], 'wert_modus' => (string)$row['wert_modus'],
            'einheit' => Chart::einheitWirksam(
                $row['einheit_sel'] === null ? null : (string)$row['einheit_sel'],
                $row['einheit_agent'] === null ? '' : (string)$row['einheit_agent'],
                $row['einheit_kat'] === null ? '' : (string)$row['einheit_kat']
            ),
            'reihen' => array(array('name' => (string)$row['label'], 'rolle' => 'primaer', 'daten' => $daten)),
        );
    }

    private static function system(
        PDO $pdo, array $k, string $siteId, int $now, string $tier, array $cfg, ?array &$cache = null
    ): array {
        $msno    = (int)$k['msno'];
        $katalog = Systemmetriken::fuerNummer($pdo, $siteId, $msno);
        $key     = (string)$k['ziel'];
        if (!isset($katalog[$key])) {
            // Der LoxBerry kennt kein 'heap', ein Miniserver kein 'ram'.
            return array('status' => 'fehlt');
        }
        $stundenTage = self::stundenTage($pdo, $tier, $cfg, $siteId, $cache);
        list($von, $bis, $step) = self::fenster($k, $now, $stundenTage);
        $reihen = Systemmetriken::reihenLesen(
            $pdo, $siteId, $msno, $katalog[$key]['reihen'], $step, $von, $bis, Systemmetriken::scopeNummer($pdo, $siteId, $msno)
        );
        return array(
            'status' => 'ok', 'label' => Lang::t($katalog[$key]['label']),
            'chart_typ' => 'linie', 'wert_modus' => 'avg',
            'einheit' => (string)$katalog[$key]['einheit'], 'reihen' => $reihen,
        );
    }

    /**
     * Welche Live-Kennzahlen eine Gauge-Kachel zeigen darf. Ein KATALOG, kein
     * array_key_exists() auf die Rueckgabe von Metrics: die traegt auch
     * Hilfsfelder ('temp_quelle', 'speicher_mb'), die keine Kennzahl sind.
     * Die Schluessel sind die von Metrics::miniserverWerte()/loxberryWerte().
     */
    const GAUGE_KATALOG = array(
        'ms' => array(
            'cpu'          => array('label' => 'ms.chart_cpu_label',      'einheit' => '%'),
            'temp'         => array('label' => 'ms.chart_temp_label',     'einheit' => '°C'),
            'speicher_pct' => array('label' => 'ms.chart_speicher_label', 'einheit' => '%'),
        ),
        'lb' => array(
            'cpu'     => array('label' => 'ms.chart_cpu_label',   'einheit' => '%'),
            'temp'    => array('label' => 'ms.chart_temp_label',  'einheit' => '°C'),
            'ram_pct' => array('label' => 'ms.verlauf_ram_label', 'einheit' => '%'),
        ),
        // SmartFleet-Gateway auf msno 0, Schluessel von Metrics::gatewayWerte()
        'esp' => array(
            'temp'      => array('label' => 'ms.chart_temp_label', 'einheit' => '°C'),
            'heap_pct'  => array('label' => 'esp.chart_heap',      'einheit' => '%'),
            'psram_pct' => array('label' => 'esp.chart_psram',     'einheit' => '%'),
            'rssi'      => array('label' => 'esp.chart_rssi',      'einheit' => 'dBm'),
        ),
    );

    /** Schluessel in GAUGE_KATALOG fuer ein Geraet aus geraete(). */
    public static function gaugeTyp(array $geraet): string
    {
        if (!$geraet['ist_loxberry']) {
            return 'ms';
        }
        return (isset($geraet['agent_typ']) && $geraet['agent_typ'] === 'esp32') ? 'esp' : 'lb';
    }

    private static function gauge(
        PDO $pdo, array $k, string $siteId, array $geraet, ?array &$cache = null
    ): array {
        $msno    = (int)$k['msno'];
        $katalog = self::GAUGE_KATALOG[self::gaugeTyp($geraet)];
        $key     = (string)$k['ziel'];
        if (!isset($katalog[$key])) {
            return array('status' => 'fehlt');
        }
        // Der Live-Stand gilt fuer den ganzen Standort, nicht je Gauge.
        $live = self::gemerkt($cache, 'live', function () use ($pdo, $siteId) {
            return Metrics::live($pdo, $siteId);
        });
        if ($geraet['ist_loxberry']) {
            $v = isset($live['lb'][$msno]) ? $live['lb'][$msno] : array();
            $werte = self::gaugeTyp($geraet) === 'esp' ? Metrics::gatewayWerte($v) : Metrics::loxberryWerte($v);
        } else {
            $v = isset($live['ms'][$msno]) ? $live['ms'][$msno] : array();
            $werte = Metrics::miniserverWerte($v);
        }
        // Metrics liefert je Kennzahl einen Skalar oder null ("noch keine
        // Messung") - null wird zur leeren Kachel, nicht zu status 'fehlt':
        // die Kennzahl gibt es, der Wert steht nur noch aus.
        $antwort = array(
            'status'  => 'ok',
            'label'   => Lang::t($katalog[$key]['label']),
            'wert'    => (isset($werte[$key]) && $werte[$key] !== null) ? (float)$werte[$key] : null,
            'einheit' => (string)$katalog[$key]['einheit'],
        );
        // CPU eines Miniservers: Grenzen der Generation, Farbe nach dem
        // Mittelwert der letzten sechs Stichproben - wie auf der Geraeteseite
        // und bei den Meldungen (Metrics::mitCpuBewertung()).
        if (!$geraet['ist_loxberry'] && $key === 'cpu') {
            $antwort['grenzen'] = Metrics::cpuGrenzen(Metrics::mstypeVon($pdo, $siteId, $msno));
            $antwort['zone'] = $antwort['wert'] === null
                ? null : Metrics::cpuMittel($pdo, $siteId, $msno, Metrics::bucket(time(), 300));
        }
        return $antwort;
    }

    private static function zustand(
        PDO $pdo, string $siteId, array $geraet, int $now, ?array &$cache = null
    ): array {
        $msno      = (int)$geraet['msno'];
        $reachable = $geraet['ist_loxberry'] ? true : !empty($geraet['reachable']);
        $lastSeen  = isset($geraet['last_seen']) ? $geraet['last_seen'] : null;
        $alterS    = ($lastSeen === null) ? null : max(0, $now - (int)$lastSeen);

        $zustand = $geraet['ist_loxberry']
            ? Ui\Miniservers::zustandAgent($lastSeen, $alterS)
            : Ui\Miniservers::zustand($lastSeen, $alterS, $reachable);
        // Beide Aggregationen gehen ueber fm_event des GANZEN Standorts und
        // liefern eine Abbildung msno => Wert - je Kachel neu gerechnet waren
        // sie zweimal 60 GROUP-BY-Abfragen fuer dieselbe Antwort.
        $schwere = self::gemerkt($cache, 'schwere_je_msno', function () use ($pdo, $siteId) {
            return Events::schwereJeMsno($pdo, $siteId);
        });
        if (isset($schwere[$msno])) {
            $zustand = Ui\Miniservers::schlechterer($zustand, $schwere[$msno]);
        }
        $anzahlJe = self::gemerkt($cache, 'anzahl_je_msno', function () use ($pdo, $siteId) {
            return Events::anzahlJeMsno($pdo, $siteId);
        });
        $anzahl   = isset($anzahlJe[$msno]) ? $anzahlJe[$msno] : array('error' => 0, 'warn' => 0);
        $gruende  = Ui\Geraetebox::gruendeText($zustand, $alterS, $reachable, $anzahl['error'], $anzahl['warn'], $geraet['ist_loxberry']);

        // isset() statt direktem Zugriff: geraete() liefert 'firmware'/'serial'
        // immer mit, aber eine() ist oeffentlich und nimmt $geraete als
        // Parameter entgegen - ein Aufrufer (etwa der Test) kann also ein
        // knapperes Array uebergeben, das diese Felder gar nicht fuehrt.
        $firmware = isset($geraet['firmware']) ? (string)$geraet['firmware'] : '';
        $serial   = isset($geraet['serial']) ? (string)$geraet['serial'] : '';
        $meta = $geraet['ist_loxberry']
            ? array(array(Lang::t('ms.spalte_version'), '-'))
            : array(
                array(Lang::t('ms.spalte_firmware'), Ui\Firmware::html($firmware), true),
                array(Lang::t('ms.spalte_seriennummer'), $serial !== '' ? $serial : '-'),
            );
        $html = Ui\Geraetebox::statusbox(
            array('ist_loxberry' => (bool)$geraet['ist_loxberry']),
            array('zustand' => $zustand, 'gruende' => $gruende),
            $meta
        );
        return array('status' => 'ok', 'label' => (string)$geraet['name'], 'zustand' => $zustand, 'html' => $html);
    }
}
