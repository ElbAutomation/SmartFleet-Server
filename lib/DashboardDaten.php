<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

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
require_once __DIR__ . '/Ui/Miniservers.php';

final class DashboardDaten
{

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

    public static function geraete(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare('SELECT n.msno, d.typ, d.name, d.last_seen FROM fm_nummer n '
            . "JOIN fm_device d ON d.id = n.device_id WHERE n.site_id = ? AND n.art = 'geraet' ORDER BY n.msno");
        $st->execute(array($siteId));
        $zeilen = $st->fetchAll();
        if (count($zeilen) === 0) {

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

    public static function alle(
        PDO $pdo, array $dash, array $kacheln, int $now, string $tier, array $cfg,
        ?string $pfad = null, ?string $signer = null
    ): array {
        $geraete = self::geraete($pdo, (string)$dash['site_id']);

        $cache = array();
        $out = array();
        foreach ($kacheln as $k) {
            $out[] = self::eine(
                $pdo, $k, (string)$dash['site_id'], $now, $tier, $cfg, $geraete, $pfad, $signer, $cache
            );
        }
        return $out;
    }

    private static function chartsErlaubt(string $tier, ?string $pfad, ?string $signer, ?array &$cache): bool
    {
        return (bool)self::gemerkt($cache, 'charts_erlaubt', function () use ($tier, $pfad, $signer) {
            return Chart::erlaubt($tier, $pfad !== null ? $pfad : Lizenz::STANDARD_PFAD, $signer);
        });
    }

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

        if (!self::chartsErlaubt($tier, $pfad, $signer, $cache)) {
            return array('status' => 'fehlt');
        }
        $teile = explode('|', (string)$k['ziel'], 2);
        if (count($teile) !== 2) {
            return array('status' => 'fehlt');
        }

        $st = $pdo->prepare('SELECT s.skey, s.label, s.chart_typ, s.wert_modus,'
            . ' s.einheit AS einheit_sel, k.einheit AS einheit_kat, w.einheit AS einheit_agent FROM fm_chart_sel s'
            . ' LEFT JOIN fm_chart_katalog k ON k.site_id = s.site_id AND k.msno = s.msno AND k.block_uuid = s.block_uuid AND k.out_name = s.out_name'
            . ' LEFT JOIN fm_chart_wert w ON w.site_id = s.site_id AND w.msno = s.msno AND w.block_uuid = s.block_uuid AND w.out_name = s.out_name'
            . ' WHERE s.site_id = ? AND s.msno = ? AND s.block_uuid = ? AND s.out_name = ?');
        $st->execute(array($siteId, (int)$k['msno'], $teile[0], $teile[1]));
        $row = $st->fetch();
        if (!$row) {

            return array('status' => 'fehlt');
        }
        $stundenTage = self::stundenTage($pdo, $tier, $cfg, $siteId, $cache);
        list($von, $bis, $step) = self::fenster($k, $now, $stundenTage);
        $punkte = Chart::historie($pdo, $siteId, (int)$k['msno'], (string)$row['skey'], $step, $von, $bis);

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

        'esp' => array(
            'temp'      => array('label' => 'ms.chart_temp_label', 'einheit' => '°C'),
            'heap_pct'  => array('label' => 'esp.chart_heap',      'einheit' => '%'),
            'psram_pct' => array('label' => 'esp.chart_psram',     'einheit' => '%'),
            'rssi'      => array('label' => 'esp.chart_rssi',      'einheit' => 'dBm'),
        ),
    );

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

        $antwort = array(
            'status'  => 'ok',
            'label'   => Lang::t($katalog[$key]['label']),
            'wert'    => (isset($werte[$key]) && $werte[$key] !== null) ? (float)$werte[$key] : null,
            'einheit' => (string)$katalog[$key]['einheit'],
        );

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

        $firmware = isset($geraet['firmware']) ? (string)$geraet['firmware'] : '';
        $serial   = isset($geraet['serial']) ? (string)$geraet['serial'] : '';
        $meta = $geraet['ist_loxberry']
            ? array(array(Lang::t('ms.spalte_version'), '-'))
            : array(
                array(Lang::t('ms.spalte_firmware'), $firmware !== '' ? $firmware : '-'),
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
