<?php
// Miniserver-Uebersicht - die flache Sicht auf alle Miniserver aller
// Standorte zusammen. Gegenstueck zu index.php (eine Zeile je Standort).
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG: kein Autoloader - jede hier benutzte Klasse wird explizit
// geladen (siehe login.php, an dieser Stelle sind in Subsystem 3 schon
// zwei Fatal Errors entstanden).
// 'Dashboard' wegen FM\Dashboard::erlaubt() im Bootstrap unten - die
// Lizenzfrage faellt dort, nicht in ms_geraet_seite_rendern() (reine Funktion).
foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Rollen', 'Events', 'Metrics', 'BackupStore', 'B64', 'Ed', 'Lizenz', 'Audit', 'Vault', 'Chart', 'ChartKatalog', 'ChartFreigabe', 'Dashboard', 'Schema', 'Systemmetriken', 'Nummern', 'ProjektAblage') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Firmware.php';
require_once __DIR__ . '/../lib/Ui/Popup.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Ui/Fleet.php';
require_once __DIR__ . '/../lib/Ui/Site.php';
require_once __DIR__ . '/../lib/Ui/Meldungen.php';
require_once __DIR__ . '/../lib/Ui/Backups.php';
require_once __DIR__ . '/../lib/Ui/Auftraege.php';
require_once __DIR__ . '/../lib/Ui/Projekt.php';
require_once __DIR__ . '/../lib/Ui/ChartsAuswahl.php';
require_once __DIR__ . '/../lib/Ui/Dokumentation.php';
require_once __DIR__ . '/../lib/Ui/VaultApi.php';
require_once __DIR__ . '/../lib/Ui/VaultPanel.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';
require_once __DIR__ . '/../lib/Ui/Geraetebox.php';
require_once __DIR__ . '/../lib/Ui/MsTabs.php';
require_once __DIR__ . '/../lib/Fernwartung.php';
require_once __DIR__ . '/../lib/Ui/FernwartungPopup.php';
require_once __DIR__ . '/../lib/Ui/GeraeteUpdateUi.php';
require_once __DIR__ . '/../lib/Ui/Gateways.php';
require_once __DIR__ . '/../lib/Lang.php';

// Kein "use" - siehe index.php: alle oeffentlichen Skripte schreiben die
// Klassen voll qualifiziert, damit es an jeder Stelle gleich aussieht.

/**
 * Formatiert eine Sekundenzahl menschenlesbar ("vor 5 Min."). Identisch zu
 * index.php's fleet_alter_text() - absichtlich NICHT in eine gemeinsame
 * Datei ausgelagert fuer eine einzelne, trivale Funktion; beide Seiten
 * bleiben damit unabhaengig lesbar.
 */
function ms_alter_text(?int $sekunden): string
{
    if ($sekunden === null) {
        return FM\Lang::t('common.nie');
    }
    if ($sekunden < 0) {
        $sekunden = 0;
    }
    if ($sekunden < 90) {
        return FM\Lang::t('common.vor_sek', $sekunden);
    }
    if ($sekunden < 5400) {
        return FM\Lang::t('common.vor_min', (int)round($sekunden / 60));
    }
    if ($sekunden < 172800) {
        return FM\Lang::t('common.vor_std', (int)round($sekunden / 3600));
    }
    return FM\Lang::t('common.vor_tg', (int)round($sekunden / 86400));
}

/**
 * Normalisiert eine Seriennummer zur reinen Hex-MAC (12 Zeichen, gross,
 * ohne Trenner) - die Form, die die beiden Loxone-Deeplinks erwarten
 * (docs/notes/2026-09-10-loxoneconfig-url-protokoll-links.md,
 * loxoneconfig.document://connect/<MAC> und loxone://ms?mac=<MAC>).
 * Entfernt zunaechst alles, was kein Hex-Zeichen ist - unabhaengig davon, ob
 * die gespeicherte Seriennummer mit oder ohne Doppelpunkte vorliegt. Bleiben
 * danach nicht genau 12 Zeichen uebrig, liefert die Funktion '' statt eines
 * garantiert falschen Deeplinks: leerer String blendet die beiden Knoepfe
 * aus (siehe Aufrufer), statt einen Link zu zeigen, der nie funktionieren
 * kann.
 */
function ms_deep_link_mac(string $serial): string
{
    $hex = strtoupper((string)preg_replace('/[^0-9A-Fa-f]/', '', $serial));
    return (strlen($hex) === 12) ? $hex : '';
}

/**
 * "Oeffnet ein externes Programm"-Symbol vor der Beschriftung der beiden
 * Loxone-Deeplink-Knoepfe (Nutzerwunsch) - derselbe Strich-Stil (stroke,
 * kein fill) wie die Lupe bei ms_verlauf_kachel_rendern()'s Vollbild-Link,
 * damit beide Icon-Sorten der Seite gleich aussehen.
 */
function ms_extern_icon_svg(): string
{
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path>'
        . '<polyline points="15 3 21 3 21 9"></polyline>'
        . '<line x1="10" y1="14" x2="21" y2="3"></line></svg>';
}

/**
 * Baut den Link fuer eine Spaltenueberschrift: sortiert danach, kehrt die
 * Richtung um, wenn schon danach sortiert wird, und behaelt den aktiven
 * Filter bei.
 */
/** Eine Zeile der Tabelle im Reiter "Miniserver". */
function ms_liste_zeile_html(array $r): string
{
    // data-row-href (initClickableRows(), fm.js): die ganze Zeile fuehrt auf
    // die Seite des Miniservers, wie in der Standortuebersicht.
    $h = '<tr data-row-href="' . FM\Ui\Layout::esc(FM\Ui\Miniservers::geraetUrl($r['site_id'], $r['msno'])) . '">' . "\n";
    $h .= '<td><span class="fm-badge ' . ms_badge_klasse($r['zustand']) . '">'
        . FM\Ui\Layout::esc(ms_zustand_label($r['zustand'])) . '</span></td>' . "\n";
    // Standort- UND Miniservername stammen aus der Anmeldung eines
    // Agenten bzw. aus dessen Inventarabruf - fremde Eingabe, deshalb
    // IMMER durch esc(). Miniserver VOR Standort (Nutzerwunsch
    // 2026-09-14) - dieselben zwei Zellen, nur getauscht.
    //
    // Fuehrt auf die Geraete-Detailseite (Nutzerwunsch) - derselbe Modus
    // dieser Datei, ueber site+msno statt der Standort-id allein.
    $h .= '<td><a href="' . FM\Ui\Layout::esc(FM\Ui\Miniservers::geraetUrl($r['site_id'], $r['msno'])) . '">'
        . FM\Ui\Layout::esc($r['name']) . '</a></td>' . "\n";
    // MS-Nr. als eigene Spalte (Nutzerwunsch 2026-09-14) - direkt neben
    // dem Namen, nicht dahinter im selben Feld (dasselbe Muster wie
    // #backups-tabelle, FM\Ui\Backups::rendern()).
    $h .= '<td class="fm-col-msno fm-num">' . (int)$r['msno'] . '</td>' . "\n";
    // Die Standortspalte fuehrt ins Standort-Detail (site.php) - dort
    // steht dieser Miniserver im Inventar-Reiter.
    $h .= '<td><a href="site.php?' . FM\Ui\Layout::esc(http_build_query(array('id' => $r['site_id']))) . '">'
        . FM\Ui\Layout::esc($r['site_name']) . '</a></td>' . "\n";
    $h .= '<td class="fm-col-serial">' . FM\Ui\Layout::esc($r['serial']) . '</td>' . "\n";
    $h .= '<td class="fm-col-firmware">' . FM\Ui\Firmware::html((string)$r['firmware']) . '</td>' . "\n";
    $h .= '<td class="fm-col-projekt">' . FM\Ui\Layout::esc($r['project']) . '</td>' . "\n";
    $h .= '<td>' . FM\Ui\Layout::esc(ms_alter_text($r['alter_s'])) . '</td>' . "\n";
    $h .= '</tr>' . "\n";
    return $h;
}

function ms_sort_link(string $spalte, string $label, string $aktSpalte, string $aktRichtung, string $zustandFilter): string
{
    $neueRichtung = ($aktSpalte === $spalte && $aktRichtung === 'asc') ? 'desc' : 'asc';
    $qs = http_build_query(array('sort' => $spalte, 'dir' => $neueRichtung, 'zustand' => $zustandFilter));
    $pfeil = '';
    if ($aktSpalte === $spalte) {
        $pfeil = ($aktRichtung === 'asc') ? ' &#9650;' : ' &#9660;';
    }
    return '<a href="miniserver.php?' . FM\Ui\Layout::esc($qs) . '">' . FM\Ui\Layout::esc($label) . $pfeil . '</a>';
}

/**
 * Badge-CSS-Klasse und Beschriftung je Zustand - dieselbe Zuordnung wie in
 * index.php (fleet_badge_klasse()/fleet_zustand_label()), damit beide
 * Uebersichten gleich aussehen.
 *
 * Der Koerper liegt seit 2026-09-23 in FM\Ui\Geraetebox (geteilt mit den
 * Dashboard-Kacheln); diese Funktion bleibt als Einstiegspunkt stehen, damit
 * keine Aufrufstelle angefasst werden muss.
 */
function ms_badge_klasse(string $zustand): string
{
    return FM\Ui\Geraetebox::badgeKlasse($zustand);
}

// Der Koerper liegt seit 2026-09-23 in FM\Ui\Geraetebox (geteilt mit den
// Dashboard-Kacheln); diese Funktion bleibt als Einstiegspunkt stehen, damit
// keine Aufrufstelle angefasst werden muss.
function ms_zustand_label(string $zustand): string
{
    return FM\Ui\Geraetebox::zustandLabel($zustand);
}

/**
 * Symbol je Zustand fuer die Kennzahl-Kacheln - identisch zu index.php's
 * fleet_tile_icon(), damit beide Uebersichten dieselbe Bildsprache
 * benutzen.
 *
 * Der Koerper liegt seit 2026-09-23 in FM\Ui\Geraetebox (geteilt mit den
 * Dashboard-Kacheln); diese Funktion bleibt als Einstiegspunkt stehen, damit
 * keine Aufrufstelle angefasst werden muss.
 */
function ms_tile_icon(string $zustand): string
{
    return FM\Ui\Geraetebox::tileIcon($zustand);
}

/**
 * Loest site+msno auf die Identitaet EINES Geraets auf - LoxBerry (msno=0,
 * keine eigene fm_miniserver-Zeile, siehe site.php) oder ein echter
 * Miniserver. null, wenn der Standort nicht existiert oder (bei msno != 0)
 * kein Miniserver mit dieser Nummer zu ihm gehoert.
 *
 * Bewusst schlank: fuer die vorerst leeren Reiter reicht Name/Zugehoerigkeit.
 * Die einzelnen Reiter holen sich ihre eigenen Daten, sobald sie Inhalt
 * bekommen - keine Vorratsdatenhaltung fuer Reiter, die noch gar nichts
 * anzeigen.
 */
function ms_geraet_finden(PDO $pdo, string $siteId, int $msno, int $now): ?array
{
    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return null;
    }

    if (FM\Nummern::istGeraet($pdo, $siteId, $msno)) {
        // Ein Gateway (LoxBerry oder SmartFleet-Gateway, Spec
        // 2026-10-06-mehrere-geraete) - nicht mehr nur msno 0. Die alten
        // Feldnamen kommen aus DIESEM Gateway (Store::siteById($id, $geraet)).
        $geraetId = FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
        $mehrere = count($store->geraete($siteId)) > 1;
        $site = $store->siteById($siteId, $geraetId);
        $geraetZeile = $geraetId !== null ? $store->deviceById($geraetId) : array();
        // Derselbe Ruecksetzwert wie in site.php ($lbName) und systemchart.php -
        // FM\Ui\Miniservers::loxberryName() ist die eine Quelle dafuer.
        $name = FM\Ui\Miniservers::loxberryName($site);
        // "Zuletzt gesehen": bei einem Gateway das des Standorts (derselbe
        // Wert wie site.php's Kopfzeile), bei mehreren das eigene.
        $lastSeen = ($mehrere && isset($geraetZeile['last_seen']))
            ? ($geraetZeile['last_seen'] !== null ? (int)$geraetZeile['last_seen'] : null)
            : (($site['last_seen'] !== null) ? (int)$site['last_seen'] : null);
        return array(
            'site_id'      => $siteId,
            'site_name'    => (string)$site['name'],
            'msno'         => $msno,
            'geraet_id'    => $geraetId !== null ? $geraetId : $siteId,
            'mehrere_gateways' => $mehrere,
            'name'         => (string)$name,
            'ist_loxberry' => true,
            'last_seen'    => $lastSeen,
            'alter_s'      => ($lastSeen !== null) ? ($now - $lastSeen) : null,
            // general.json/Base.Version bzw. loxberryid.cfg, siehe
            // fm_collect.pl - NULL, solange kein Sync-Zyklus mit diesen
            // Feldern je gelaufen ist (derselbe Ruecksetzwert wie $name oben).
            'loxberry_version' => isset($site['loxberry_version']) ? (string)$site['loxberry_version'] : '',
            'loxberry_id'       => isset($site['loxberry_id']) ? (string)$site['loxberry_id'] : '',
            // 'esp32': ein SmartFleet-Gateway steht hier an Stelle des LoxBerry
            // (Spalte seit Migration 060, Vorgabe 'loxberry').
            'agent_typ'         => isset($site['agent_typ']) ? (string)$site['agent_typ'] : 'loxberry',
            // Version des Plugins (Migration 062) - loxberry_version ist die des LoxBerry
            'agent_version'     => isset($site['agent_version']) ? (string)$site['agent_version'] : '',
        );
    }

    foreach ($store->miniservers($siteId, true) as $m) {
        if ((int)$m['msno'] === $msno) {
            $lastSeen = ($m['last_seen'] !== null) ? (int)$m['last_seen'] : null;
            return array(
                'site_id'      => $siteId,
                'site_name'    => (string)$site['name'],
                'msno'         => $msno,
                'name'         => (string)$m['name'],
                'ist_loxberry' => false,
                'last_seen'    => $lastSeen,
                'alter_s'      => ($lastSeen !== null) ? ($now - $lastSeen) : null,
                'firmware'     => (string)$m['firmware'],
                'serial'       => (string)$m['serial'],
                'devicetree'    => isset($m['devicetree']) ? $m['devicetree'] : null,
                'devicetree_at' => isset($m['devicetree_at']) ? (int)$m['devicetree_at'] : null,
            );
        }
    }
    return null;
}

/**
 * Zustandsbegruendung fuer die grosse Status-Box der Geraete-Uebersicht
 * (Nutzerwunsch: Hover zeigt, WARUM der Zustand nicht "ok" ist) - identische
 * Logik wie site_ms_gruende_tooltip() in site.php, dort nicht exportiert.
 *
 * Der Koerper liegt seit 2026-09-23 in FM\Ui\Geraetebox (geteilt mit den
 * Dashboard-Kacheln); diese Funktion bleibt als Einstiegspunkt stehen, damit
 * keine Aufrufstelle angefasst werden muss.
 */
function ms_status_gruende_text(string $zustand, ?int $alterS, bool $reachable, int $fehlerN, int $warnN,
    bool $agent = false): string
{
    return FM\Ui\Geraetebox::gruendeText($zustand, $alterS, $reachable, $fehlerN, $warnN, $agent);
}

/**
 * Duenner Wrapper um FM\Metrics::miniserverWerte() - die eigentliche Logik
 * ist dorthin gewandert (Stand 2026-09-09), weil FM\Metrics::ingest() sie
 * jetzt EBENFALLS braucht (Schwellen-Alarmierung beim Eintreffen der Daten,
 * siehe pruefeGeraeteSchwellen() dort). Bleibt unter diesem Namen stehen,
 * damit an dieser Stelle kein Aufrufer angepasst werden muss.
 */
function ms_werte_aus_live(array $v): array
{
    return FM\Metrics::miniserverWerte($v);
}

/**
 * Sammelt alles, was der Uebersicht-Reiter braucht - Status-Box und die vier
 * Kennzahlen. Getrennt von ms_geraet_finden() (dessen Kommentar: "die
 * einzelnen Reiter holen sich ihre eigenen Daten") und getrennt von der
 * Ausgabe (ms_uebersicht_rendern()), damit Letztere ohne Datenbank testbar
 * bleibt - dasselbe Muster wie Site::daten()/site_seite_rendern() in
 * site.php.
 *
 * Fuer den LoxBerry (ist_loxberry) gilt reachable IMMER true - anders als
 * bei einem Miniserver gibt es kein eigenes "erreichbar"-Flag, ein
 * LoxBerry, der ueberhaupt synct, ist per Definition da (dasselbe Muster
 * wie site.php's eigene Kopfzeile: FM\Ui\Miniservers::zustand($site[...],
 * ..., true)). 'devicetree'/'devicetree_at' bleiben null - der
 * Geraetebaum ist eine Miniserver-Eigenschaft, ein LoxBerry hat keinen.
 *
 * @return array{status: ?array{zustand: string, gruende: string}, werte: ?array}
 */
function ms_uebersicht_daten(PDO $pdo, array $geraet, int $now): array
{
    $siteId = $geraet['site_id'];
    $msno   = $geraet['msno'];

    if ($geraet['ist_loxberry']) {
        $reachable = true;
        $zustand = FM\Ui\Miniservers::zustandAgent($geraet['last_seen'], $geraet['alter_s']);
        // msno=0 ist bereits der etablierte Schluessel fuer Standort-weite
        // Meldungen ohne einen bestimmten Miniserver (z.B. Sync-Fehler,
        // siehe FM\Events::note()'s Vorgabe $msno = 0) - dieselben beiden
        // Abfragen wie im Miniserver-Zweig unten, keine eigene Fassung.
        $schwereJeMsno = FM\Events::schwereJeMsno($pdo, $siteId);
        if (isset($schwereJeMsno[$msno])) {
            $zustand = FM\Ui\Miniservers::schlechterer($zustand, $schwereJeMsno[$msno]);
        }
        $anzahlJeMsno = FM\Events::anzahlJeMsno($pdo, $siteId);
        $anzahl = isset($anzahlJeMsno[$msno]) ? $anzahlJeMsno[$msno] : array('error' => 0, 'warn' => 0);
        $gruende = ms_status_gruende_text($zustand, $geraet['alter_s'], $reachable, $anzahl['error'], $anzahl['warn'], true);

        $live = FM\Metrics::live($pdo, $siteId);
        $v = isset($live['lb'][$msno]) ? $live['lb'][$msno] : array();

        if (esp_ist_gateway($geraet)) {
            return array(
                'status'        => array('zustand' => $zustand, 'gruende' => $gruende),
                'werte'         => esp_werte_aus_live($v),
                'verlauf'       => esp_verlauf_daten($pdo, $siteId, $now, $msno),
                'devicetree'    => null,
                'devicetree_at' => null,
                'reachable'     => $reachable,
            );
        }

        return array(
            'status'        => array('zustand' => $zustand, 'gruende' => $gruende),
            'werte'         => FM\Metrics::loxberryWerte($v),
            'load'          => FM\Metrics::loxberryLoadWerte($v),
            'verlauf'       => lb_verlauf_daten($pdo, $siteId, $now, $msno),
            'devicetree'    => null,
            'devicetree_at' => null,
            'reachable'     => $reachable,
        );
    }

    $reachable = false;
    foreach ((new FM\Store($pdo))->miniservers($siteId) as $m) {
        if ((int)$m['msno'] === $msno) {
            $reachable = ((int)$m['reachable'] === 1);
            break;
        }
    }

    $zustand = FM\Ui\Miniservers::zustand($geraet['last_seen'], $geraet['alter_s'], $reachable);
    $schwereJeMsno = FM\Events::schwereJeMsno($pdo, $siteId);
    if (isset($schwereJeMsno[$msno])) {
        $zustand = FM\Ui\Miniservers::schlechterer($zustand, $schwereJeMsno[$msno]);
    }
    $anzahlJeMsno = FM\Events::anzahlJeMsno($pdo, $siteId);
    $anzahl = isset($anzahlJeMsno[$msno]) ? $anzahlJeMsno[$msno] : array('error' => 0, 'warn' => 0);
    $gruende = ms_status_gruende_text($zustand, $geraet['alter_s'], $reachable, $anzahl['error'], $anzahl['warn']);

    $live = FM\Metrics::live($pdo, $siteId);
    $v = isset($live['ms'][$msno]) ? $live['ms'][$msno] : array();

    // CPU: Grenzen der Generation, und fuer die Farbe der Kacheln der
    // Mittelwert der letzten sechs Stichproben - dieselbe Bewertung, die beim
    // Eintreffen der Daten die Meldungen ausloest (Metrics::mitCpuBewertung()).
    // Angezeigt wird weiter der aktuelle Wert.
    $werte = ms_werte_aus_live($v);
    $werte['cpu_grenzen'] = FM\Metrics::cpuGrenzen(FM\Metrics::mstypeVon($pdo, $siteId, $msno));
    $werte['cpu_zone'] = $werte['cpu'] === null
        ? null : FM\Metrics::cpuMittel($pdo, $siteId, $msno, FM\Metrics::bucket($now, 300));

    return array(
        'status'        => array('zustand' => $zustand, 'gruende' => $gruende),
        'werte'         => $werte,
        'verlauf'       => ms_verlauf_daten($pdo, $siteId, $msno, $now),
        'devicetree'    => $geraet['devicetree'],
        'devicetree_at' => $geraet['devicetree_at'],
        // Fuer die Gerätestatus-Tabelle (ms_devicebaum_rendern()) - derselbe
        // Wert, der schon die grosse Status-Box oben bestimmt, NICHT der
        // (evtl. veraltete) Inhalt des Geraetebaums selbst. Nutzerwunsch
        // 2026-09-10: "der Miniserver soll als Online gesetzt werden,
        // ansonsten koennten wir die Werte gar nicht empfangen" - und ist er
        // es NICHT, gilt das automatisch auch fuer jedes Geraet darunter.
        'reachable'     => $reachable,
    );
}

/**
 * Verlaufsdaten fuer die drei Verlaufs-Kacheln (CPU, Temperatur, Speicher) -
 * die letzten 24 Stunden bei der feinsten Stufe (5 Minuten, siehe
 * FM\Metrics::RETENTION[300]). Jede Reihe eine Liste aus [Zeitstempel in
 * Millisekunden, Wert] - dieselbe Form, die ECharts' xAxis type:'time'
 * erwartet, und robust gegen Luecken (ein fehlender Eimer reisst kein Loch
 * in eine sonst gleichmaessige Kategorie-Achse, er fehlt einfach als Punkt).
 *
 * Speicher kommt als MB (Nutzerwunsch: absolut, nicht Prozent) - dieselbe
 * Umrechnung wie FM\Metrics::miniserverWerte()'s speicher_mb, hier ueber die
 * ganze Reihe statt nur den letzten Wert.
 */
function ms_verlauf_daten(PDO $pdo, string $siteId, int $msno, int $now): array
{
    $von = $now - FM\Metrics::RETENTION[300];
    $reihe = function (string $mkey, ?callable $umrechnen = null) use ($pdo, $siteId, $msno, $von, $now) {
        $rows = FM\Metrics::historie($pdo, $siteId, $msno, $mkey, 300, $von, $now);
        return array_map(function (array $r) use ($umrechnen) {
            $wert = $umrechnen !== null ? $umrechnen($r['wert']) : $r['wert'];
            return array($r['bucket'] * 1000, round($wert, 2));
        }, $rows);
    };
    return array(
        'cpu'        => $reihe('sys_cpu'),
        'temp_cpu'   => $reihe('sys_temperature'),
        'temp_stm32' => $reihe('sys_temperature_stm32'),
        'heap_mb'    => $reihe('sys_heap_used', function (float $v): float { return $v / 1024; }),
    );
}

/** Ein SmartFleet-Gateway (ESP32) auf msno 0 statt eines LoxBerry? */
function esp_ist_gateway(array $geraet): bool
{
    return !empty($geraet['ist_loxberry']) && isset($geraet['agent_typ']) && $geraet['agent_typ'] === 'esp32';
}

/** Wie FM\Metrics::gatewayWerte(); Name bleibt fuer die Aufrufer hier. */
function esp_werte_aus_live(array $v): array
{
    return FM\Metrics::gatewayWerte($v);
}

/** Verlauf der Gateway-Kacheln, Reihen nach FM\Systemmetriken::esp32(). */
function esp_verlauf_daten(PDO $pdo, string $siteId, int $now, int $msno = 0): array
{
    $von = $now - FM\Metrics::RETENTION[300];
    $out = array();
    foreach (FM\Systemmetriken::esp32() as $key => $m) {
        $out[$key] = FM\Systemmetriken::reihenLesen($pdo, $siteId, $msno, $m['reihen'], 300, $von, $now, 'lb');
    }
    return $out;
}

/** Bytes lesbar: "182 KB", "3,9 MB". */
function esp_groesse_text(?float $bytes): string
{
    if ($bytes === null) {
        return '-';
    }
    if ($bytes >= 1048576) {
        return FM\Ui\Layout::dezimal($bytes / 1048576, 1) . "\u{00A0}MB";
    }
    return FM\Ui\Layout::dezimal($bytes / 1024, 0) . "\u{00A0}KB";
}

/** Wie ms_uebersicht_chart_box(), mit einer Zusatzzeile unter der Messuhr. */
function esp_chart_box(string $domId, string $label, ?float $wert, string $zusatz): void
{
    echo '<div class="fm-chart-box">' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc($label) . '</div>' . "\n";
    if ($wert === null) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</p>' . "\n";
    } else {
        echo '<div class="fm-chart" id="' . FM\Ui\Layout::esc($domId) . '"></div>' . "\n";
        if ($zusatz !== '') {
            echo '<div class="fm-chart-zusatz">' . FM\Ui\Layout::esc($zusatz) . '</div>' . "\n";
        }
    }
    echo '</div>' . "\n";
}

/** Kachel an Stelle der WLAN-Messuhr, wenn das Gateway am LAN-Kabel haengt. */
function esp_netz_box(): void
{
    echo '<div class="fm-chart-box">' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc(FM\Lang::t('esp.netz_label')) . '</div>' . "\n";
    echo '<div class="fm-chart-netz">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<rect x="6" y="3" width="12" height="11" rx="1.5"/><path d="M9 14v3h6v-3"/><path d="M12 17v4"/><path d="M9 7v3M12 7v3M15 7v3"/></svg>'
        . '<span class="fm-chart-netz-titel">' . FM\Ui\Layout::esc(FM\Lang::t('esp.netz_lan')) . '</span>'
        . '<span class="fm-chart-netz-unter">' . FM\Ui\Layout::esc(FM\Lang::t('esp.netz_verbunden')) . '</span>'
        . '</div>' . "\n";
    echo '</div>' . "\n";
}

/** Grenzen der Chiptemperatur eines ESP32 (Datenblatt: Betrieb bis 85 °C). */
const ESP_GRENZEN_TEMP = array('min' => 20, 'max' => 100, 'warn' => 70, 'fehler' => 80);

/**
 * Uebersicht-Reiter eines SmartFleet-Gateways (ESP32) - Variante A der
 * Vorlage: Status-Box, Messuhren fuer Chiptemperatur, internen Speicher,
 * PSRAM und WLAN-Signal (am LAN-Kabel eine Netzkachel), darunter die
 * Verlaeufe Temperatur, Speicherbelegung und WLAN-Signal (am LAN-Kabel
 * entfaellt der letzte). Ein ESP32 hat keine CPU-Last und keinen
 * Datentraeger; gezeigt wird, was bei diesem Geraet ausfallen kann.
 */
function ms_uebersicht_esp32_rendern(array $geraet, array $uebersicht): void
{
    $w = $uebersicht['werte'];
    $grenzenRam = FM\Metrics::GERAETE_GRENZEN['speicher'];

    echo '<div class="fm-geraet-uebersicht-grid">' . "\n";
    list($updZeilen, $updKnopf) = ms_geraete_update_zeilen($geraet);
    ms_uebersicht_statusbox_rendern($geraet, $uebersicht['status'], array_merge(array(
        array(FM\Lang::t('ms.spalte_firmware'), $geraet['loxberry_version'] !== '' ? $geraet['loxberry_version'] : '-'),
    ), $updZeilen, array(
        array(FM\Lang::t('esp.geraete_id'), $geraet['loxberry_id'] !== '' ? $geraet['loxberry_id'] : '-'),
        array(FM\Lang::t('common.zuletzt_gesehen'), ms_alter_text($geraet['alter_s'])),
    )), $updKnopf);

    esp_chart_box('fm-chart-temp', FM\Lang::t('ms.chart_temp_label'), $w['temp'], '');
    esp_chart_box('fm-chart-heap', FM\Lang::t('esp.chart_heap'), $w['heap_pct'],
        FM\Lang::t('esp.frei_min', esp_groesse_text($w['heap_frei']), esp_groesse_text($w['heap_min'])));
    esp_chart_box('fm-chart-psram', FM\Lang::t('esp.chart_psram'), $w['psram_pct'],
        FM\Lang::t('esp.frei_von', esp_groesse_text($w['psram_frei']), esp_groesse_text($w['psram_gesamt'])));
    if ($w['lan']) {
        esp_netz_box();
    } else {
        esp_chart_box('fm-chart-rssi', FM\Lang::t('esp.chart_rssi'), $w['rssi'], '');
    }

    $gauges = array();
    if ($w['temp'] !== null) {
        $gauges[] = array('dom' => 'fm-chart-temp', 'typ' => 'temperatur', 'wert' => $w['temp'],
            'min' => ESP_GRENZEN_TEMP['min'], 'max' => ESP_GRENZEN_TEMP['max'],
            'warn' => ESP_GRENZEN_TEMP['warn'], 'fehler' => ESP_GRENZEN_TEMP['fehler']);
    }
    if ($w['heap_pct'] !== null) {
        $gauges[] = array('dom' => 'fm-chart-heap', 'typ' => 'ring', 'wert' => $w['heap_pct'], 'min' => 0, 'max' => 100,
            'warn' => $grenzenRam['warn'], 'fehler' => $grenzenRam['fehler'], 'einheit' => '%');
    }
    if ($w['psram_pct'] !== null) {
        $gauges[] = array('dom' => 'fm-chart-psram', 'typ' => 'ring', 'wert' => $w['psram_pct'], 'min' => 0, 'max' => 100,
            'warn' => $grenzenRam['warn'], 'fehler' => $grenzenRam['fehler'], 'einheit' => '%');
    }
    if (!$w['lan'] && $w['rssi'] !== null) {
        // Beim Signal ist hoeher besser - die Zonenfaerbung der Messuhr (rot ab
        // einem Hoechstwert) passt nicht, deshalb Grenzen ausserhalb der Skala.
        $gauges[] = array('dom' => 'fm-chart-rssi', 'typ' => 'ring', 'wert' => $w['rssi'], 'min' => -90, 'max' => -30,
            'warn' => 1000, 'fehler' => 1000, 'einheit' => 'dBm');
    }
    echo '<script type="application/json" id="fm-uebersicht-gauges">'
        . json_encode($gauges, JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
    echo '</div>' . "\n";

    $verlauf = $uebersicht['verlauf'];
    $urlBasis = 'systemchart.php?' . http_build_query(array('site' => $geraet['site_id'], 'msno' => (int)$geraet['msno']));
    $kacheln = array(
        'temp' => array('fm-verlauf-temp', FM\Lang::t('ms.chart_temp_label'), $w['temp'], 1, "\u{00A0}°C",
            ms_verlauf_zone_klasse($w['temp'], ESP_GRENZEN_TEMP)),
        'speicher' => array('fm-verlauf-speicher', FM\Lang::t('esp.verlauf_speicher_label'), $w['heap_pct'], 0, "\u{00A0}%",
            ms_verlauf_zone_klasse($w['heap_pct'], $grenzenRam)),
    );
    if (!$w['lan']) {
        $kacheln['rssi'] = array('fm-verlauf-rssi', FM\Lang::t('esp.verlauf_rssi_label'), $w['rssi'], 0, "\u{00A0}dBm", '');
    }
    $json = array();
    echo '<div class="fm-verlauf-row">' . "\n";
    foreach ($kacheln as $key => $k) {
        $hatDaten = false;
        foreach ($verlauf[$key] as $reihe) {
            $hatDaten = $hatDaten || !empty($reihe['daten']);
        }
        // Zwei Reihen (intern, PSRAM): Legende wie bei der Temperatur-Kachel
        // des Miniservers.
        $legende = '';
        if ($key === 'speicher' && $hatDaten) {
            $legende = '<div class="fm-verlauf-legende">'
                . '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-primaer"></i>' . FM\Ui\Layout::esc(FM\Lang::t('esp.reihe_intern')) . '</span>'
                . '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-sekundaer"></i>' . FM\Ui\Layout::esc(FM\Lang::t('esp.reihe_psram')) . '</span>'
                . '</div>' . "\n";
        }
        ms_verlauf_kachel_rendern($k[0], $k[1], $k[2], $k[3], $k[4], $k[5], $hatDaten, $urlBasis . '&metrik=' . $key, $legende);
        if ($hatDaten) {
            $json[] = array('dom' => $k[0], 'serien' => $verlauf[$key]);
        }
    }
    echo '</div>' . "\n";
    echo '<script type="application/json" id="fm-uebersicht-verlauf">'
        . json_encode($json, JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
}

/**
 * Wie ms_verlauf_daten(), aber fuer den LoxBerry selbst (scope 'lb', immer
 * msno 0) - nur die drei Reihen, die es dort gibt (CPU/Temperatur/RAM,
 * keine Bus-Fehler, kein zweiter Temperaturfuehler wie beim Miniserver).
 * RAM kommt bereits als Prozentwert (lb_ram_used_percent), keine
 * Umrechnung noetig.
 */
function lb_verlauf_daten(PDO $pdo, string $siteId, int $now, int $msno = 0): array
{
    $von = $now - FM\Metrics::RETENTION[300];
    $reihe = function (string $mkey) use ($pdo, $siteId, $von, $now, $msno) {
        $rows = FM\Metrics::historie($pdo, $siteId, $msno, $mkey, 300, $von, $now, 'lb');
        return array_map(function (array $r) {
            return array($r['bucket'] * 1000, round($r['wert'], 2));
        }, $rows);
    };
    return array(
        'cpu'  => $reihe('lb_cpu_usage'),
        'temp' => $reihe('lb_temp_cpu'),
        'ram'  => $reihe('lb_ram_used_percent'),
    );
}

/**
 * Eine einzelne Kennzahl-Kachel: ein Diagramm, wenn ein Wert da ist, sonst
 * ehrlich "Keine Daten" statt eines Gauges, der einen erfundenen Nullwert
 * zeigen wuerde (dasselbe Prinzip wie bei ms_werte_aus_live()).
 */
function ms_uebersicht_chart_box(string $domId, string $label, ?float $wert): void
{
    echo '<div class="fm-chart-box">' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc($label) . '</div>' . "\n";
    if ($wert === null) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</p>' . "\n";
    } else {
        echo '<div class="fm-chart" id="' . FM\Ui\Layout::esc($domId) . '"></div>' . "\n";
    }
    echo '</div>' . "\n";
}

/**
 * Wie ms_uebersicht_chart_box(), aber fuer die Bus-Fehler-Kachel: VIER
 * unabhaengige Werte statt eines einzelnen - "Keine Daten" deshalb nur,
 * wenn wirklich keiner der vier Zaehler da ist (dasselbe Prinzip: kein
 * erfundener Nullwert fuer einen fehlenden Zaehler).
 *
 * @param ?array{0: float, 1: float, 2: float, 3: float} $werte Reihenfolge
 *   Receive/Frame/Overrun/Parity - dieselbe wie ms_uebersicht_charts_daten()
 *   und FMCharts.busPolar() erwarten.
 */
function ms_uebersicht_bus_chart_box(string $domId, string $label, ?array $werte): void
{
    echo '<div class="fm-chart-box">' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc($label) . '</div>' . "\n";
    if ($werte === null) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</p>' . "\n";
    } else {
        echo '<div class="fm-chart" id="' . FM\Ui\Layout::esc($domId) . '"></div>' . "\n";
    }
    echo '</div>' . "\n";
}

/**
 * Wie ms_uebersicht_bus_chart_box(), aber fuer die Load-Kachel des
 * LoxBerry (ersetzt dort die Bus-Fehler-Kachel, die es bei einem LoxBerry
 * nicht gibt) - drei Werte (1/5/15 Minuten) statt vier, "keine Daten" nur,
 * wenn keiner der drei da ist (FM\Metrics::loxberryLoadWerte()). Unter dem
 * Diagramm eine dreifarbige Legende mit den Zahlenwerten - die drei
 * konzentrischen Ringe tragen anders als bei Bus-Fehler/CPU/Temperatur
 * KEINE eigene Beschriftung (siehe loadGaugeOption() in fm-charts.js fuer
 * den Grund).
 *
 * @param ?array{0: float, 1: float, 2: float} $werte
 * @param array{0: string, 1: string, 2: string} $kategorien
 */
function ms_uebersicht_load_chart_box(string $domId, string $label, ?array $werte, array $kategorien): void
{
    echo '<div class="fm-chart-box">' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc($label) . '</div>' . "\n";
    if ($werte === null) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</p>' . "\n";
        echo '</div>' . "\n";
        return;
    }
    echo '<div class="fm-chart" id="' . FM\Ui\Layout::esc($domId) . '"></div>' . "\n";
    $rollen = array('primaer', 'sekundaer', 'tertiaer');
    echo '<div class="fm-verlauf-legende">' . "\n";
    foreach ($kategorien as $i => $k) {
        echo '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-' . $rollen[$i] . '"></i>'
            . FM\Ui\Layout::esc($k) . ': ' . FM\Ui\Layout::esc(FM\Ui\Layout::dezimal($werte[$i], 2)) . '</span>' . "\n";
    }
    echo '</div>' . "\n";
    echo '</div>' . "\n";
}

/**
 * Zustandsklasse fuer eine Verlaufs-Kachel-Beschriftung ('ok'/'warn'/'err'),
 * dieselben Grenzen wie die Live-Kachel und die Alarmierung
 * (FM\Metrics::GERAETE_GRENZEN/pruefeGeraeteSchwellen()) - EINE Quelle fuer
 * alle drei, aus demselben Grund wie beim Rest dieser Datei. Leerer String
 * (keine Farbe) wenn der Wert oder die Grenzen fehlen.
 */
function ms_verlauf_zone_klasse(?float $wert, ?array $grenzen): string
{
    if ($wert === null || $grenzen === null) {
        return '';
    }
    if ($wert >= $grenzen['fehler']) {
        return 'err';
    }
    if ($wert >= $grenzen['warn']) {
        return 'warn';
    }
    return 'ok';
}

/**
 * Eine einzelne Verlaufs-Kachel: Kopf mit Beschriftung und aktuellem Wert
 * (derselbe Live-Wert wie in der Kachel darueber, in Zustandsfarbe wie bei
 * den Gauges), darunter das Diagramm oder "Keine Daten", optional eine
 * Legende (Temperatur-Kachel: zwei Reihen), oben rechts die Lupe zum
 * Vollbild (systemchart.php, Nutzerwunsch: im selben Tab statt in einem neuen) -
 * ein einfacher Link, kein JS-Fensteraufruf, damit Rechtsklick/Mittelklick/
 * Tastatur normal funktionieren (ein Mittelklick oeffnet trotzdem einen
 * neuen Tab, wenn der Betrachter das ausdruecklich will - das steuert der
 * Browser, nicht target).
 */
/*
 * $einheit kommt MIT ihrem Trennzeichen herein, und das ist ein geschuetztes
 * Leerzeichen (U+00A0, geschrieben als "\u{00A0}%"): Mit einem gewoehnlichen
 * brach die Kopfzeile der Kachel zwischen Wert und Einheit um (Nutzerbefund
 * 2026-09-27). Dieselbe Regel wie in den JS-Anzeigestellen - dort setzt die
 * anfuegende Funktion das Zeichen selbst, weil die Einheit aus der Datenbank
 * kommt und keines mitbringt.
 */
function ms_verlauf_kachel_rendern(
    string $domId, string $label, ?float $badgeWert, int $nachkommastellen, string $einheit,
    string $zoneKlasse, bool $hatDaten, string $vollbildUrl, string $legendeHtml = '',
    bool $freigabeAktiv = false
): void {
    echo '<div class="fm-verlauf-tile">' . "\n";
    echo '<div class="fm-verlauf-kopf">' . "\n";
    echo '<span class="fm-verlauf-label">' . FM\Ui\Layout::esc($label) . '</span>' . "\n";
    if ($badgeWert !== null) {
        $klasseAttr = $zoneKlasse !== '' ? ' fm-verlauf-wert-' . $zoneKlasse : '';
        echo '<span class="fm-verlauf-wert' . $klasseAttr . '">'
            . FM\Ui\Layout::esc(FM\Ui\Layout::dezimal($badgeWert, $nachkommastellen)) . $einheit . '</span>' . "\n";
    }
    echo '</div>' . "\n";
    if ($hatDaten) {
        echo '<div class="fm-verlauf-chart" id="' . FM\Ui\Layout::esc($domId) . '"></div>' . "\n";
    } else {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.chart_keine_daten')) . '</p>' . "\n";
    }
    echo $legendeHtml;
    echo '<a class="fm-verlauf-zoom" href="' . FM\Ui\Layout::esc($vollbildUrl) . '" '
        . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_vollbild')) . '">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">'
        . '<circle cx="11" cy="11" r="7"></circle><line x1="21" y1="21" x2="16.2" y2="16.2"></line></svg></a>' . "\n";
    if ($freigabeAktiv) {
        echo '<span class="fm-verlauf-freigabe" title="' . FM\Ui\Layout::esc(FM\Lang::t('freigabe.aktiv_markierung')) . '">'
            . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><polyline points="16 6 12 2 8 6"/><line x1="12" y1="2" x2="12" y2="15"/></svg></span>' . "\n";
    }
    echo '</div>' . "\n";
}

/**
 * Die drei Verlaufs-Kacheln unter dem Live-Grid eines ECHTEN Miniservers:
 * CPU, CPU/STM32-Temperatur, Speicherauslastung. Fuer den LoxBerry gilt die
 * eigene, kleinere Fassung lb_uebersicht_verlauf_rendern() (kein zweiter
 * Temperaturfuehler, RAM statt Heap-MB).
 */
function ms_uebersicht_verlauf_rendern(array $geraet, ?array $verlauf, ?array $werte, array $freigabeAktiv = array()): void
{
    if ($verlauf === null || $werte === null) {
        return;
    }

    $urlBasis = 'systemchart.php?' . http_build_query(array('site' => $geraet['site_id'], 'msno' => $geraet['msno']));
    $grenzenCpu  = isset($werte['cpu_grenzen']) ? $werte['cpu_grenzen'] : FM\Metrics::GERAETE_GRENZEN['cpu'];
    $grenzenTemp = FM\Metrics::GERAETE_GRENZEN['temp'];
    $grenzenSp   = FM\Metrics::GERAETE_GRENZEN['speicher'];

    echo '<div class="fm-verlauf-row">' . "\n";

    // Farbe nach dem Mittelwert der letzten sechs Stichproben (cpu_zone), der
    // angezeigte Wert bleibt der aktuelle.
    ms_verlauf_kachel_rendern(
        'fm-verlauf-cpu', FM\Lang::t('ms.verlauf_cpu_label'), $werte['cpu'], 0, "\u{00A0}%",
        ms_verlauf_zone_klasse(isset($werte['cpu_zone']) ? $werte['cpu_zone'] : null, $grenzenCpu), !empty($verlauf['cpu']),
        $urlBasis . '&metrik=cpu', '', !empty($freigabeAktiv['cpu'])
    );

    $tempLegende = '<div class="fm-verlauf-legende">'
        . '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-primaer"></i>' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_temp_cpu')) . '</span>'
        . '<span><i class="fm-verlauf-punkt fm-verlauf-punkt-sekundaer"></i>' . FM\Ui\Layout::esc(FM\Lang::t('ms.verlauf_temp_stm32')) . '</span>'
        . '</div>' . "\n";
    ms_verlauf_kachel_rendern(
        'fm-verlauf-temp', FM\Lang::t('ms.verlauf_temp_label'), $werte['temp'], 0, "\u{00A0}°C",
        ms_verlauf_zone_klasse($werte['temp'], $grenzenTemp), (!empty($verlauf['temp_cpu']) || !empty($verlauf['temp_stm32'])),
        $urlBasis . '&metrik=temp', $tempLegende, !empty($freigabeAktiv['temp'])
    );

    ms_verlauf_kachel_rendern(
        'fm-verlauf-heap', FM\Lang::t('ms.verlauf_heap_label'), $werte['speicher_mb'], 1, "\u{00A0}MB",
        ms_verlauf_zone_klasse($werte['speicher_pct'], $grenzenSp), !empty($verlauf['heap_mb']),
        $urlBasis . '&metrik=heap', '', !empty($freigabeAktiv['heap'])
    );

    echo '</div>' . "\n";
}

/**
 * JSON-Daten fuer die drei Verlaufs-Kacheln - eigener Block neben
 * "fm-uebersicht-gauges" (nicht derselbe), weil die Datenform eine andere
 * ist: Zeitreihen statt ein einzelner Momentanwert je Kachel.
 */
function ms_uebersicht_verlauf_json(?array $verlauf): array
{
    if ($verlauf === null) {
        return array();
    }
    $out = array();
    if (!empty($verlauf['cpu'])) {
        $out[] = array('dom' => 'fm-verlauf-cpu', 'serien' => array(
            array('name' => 'CPU', 'rolle' => 'primaer', 'daten' => $verlauf['cpu']),
        ));
    }
    if (!empty($verlauf['temp_cpu']) || !empty($verlauf['temp_stm32'])) {
        $serien = array();
        if (!empty($verlauf['temp_cpu'])) {
            $serien[] = array('name' => 'CPU', 'rolle' => 'primaer', 'daten' => $verlauf['temp_cpu']);
        }
        if (!empty($verlauf['temp_stm32'])) {
            $serien[] = array('name' => 'STM32', 'rolle' => 'sekundaer', 'daten' => $verlauf['temp_stm32']);
        }
        $out[] = array('dom' => 'fm-verlauf-temp', 'serien' => $serien);
    }
    if (!empty($verlauf['heap_mb'])) {
        $out[] = array('dom' => 'fm-verlauf-heap', 'serien' => array(
            array('name' => 'Speicher', 'rolle' => 'primaer', 'daten' => $verlauf['heap_mb']),
        ));
    }
    return $out;
}

/**
 * Wie ms_uebersicht_verlauf_rendern(), aber fuer den LoxBerry: nur drei
 * Kacheln (CPU/Temperatur/RAM), keine zweite Temperaturreihe (STM32 ist
 * eine Miniserver-Eigenheit), RAM in Prozent statt Speicher in MB - lb_
 * ram_used_percent kommt vom Agenten schon als Prozentwert, keine
 * Umrechnung noetig (anders als beim Miniserver-Heap).
 */
function lb_uebersicht_verlauf_rendern(array $geraet, ?array $verlauf, ?array $werte, array $freigabeAktiv = array()): void
{
    if ($verlauf === null || $werte === null) {
        return;
    }

    $urlBasis = 'systemchart.php?' . http_build_query(array('site' => $geraet['site_id'], 'msno' => $geraet['msno']));
    $grenzenCpu  = FM\Metrics::GERAETE_GRENZEN['cpu'];
    $grenzenTemp = FM\Metrics::GERAETE_GRENZEN['temp'];
    $grenzenRam  = FM\Metrics::GERAETE_GRENZEN['speicher'];

    echo '<div class="fm-verlauf-row">' . "\n";

    ms_verlauf_kachel_rendern(
        'fm-verlauf-cpu', FM\Lang::t('ms.verlauf_cpu_label'), $werte['cpu'], 0, "\u{00A0}%",
        ms_verlauf_zone_klasse($werte['cpu'], $grenzenCpu), !empty($verlauf['cpu']),
        $urlBasis . '&metrik=cpu', '', !empty($freigabeAktiv['cpu'])
    );

    // ms.chart_temp_label ("CPU Temperatur"), NICHT ms.verlauf_temp_label
    // ("CPU / STM32 Temperatur") - der LoxBerry hat keinen STM32-Co-
    // Prozessor, dessen Nennung waere hier irrefuehrend.
    ms_verlauf_kachel_rendern(
        'fm-verlauf-temp', FM\Lang::t('ms.chart_temp_label'), $werte['temp'], 0, "\u{00A0}°C",
        ms_verlauf_zone_klasse($werte['temp'], $grenzenTemp), !empty($verlauf['temp']),
        $urlBasis . '&metrik=temp', '', !empty($freigabeAktiv['temp'])
    );

    ms_verlauf_kachel_rendern(
        'fm-verlauf-ram', FM\Lang::t('ms.verlauf_ram_label'), $werte['ram_pct'], 0, "\u{00A0}%",
        ms_verlauf_zone_klasse($werte['ram_pct'], $grenzenRam), !empty($verlauf['ram']),
        $urlBasis . '&metrik=ram', '', !empty($freigabeAktiv['ram'])
    );

    echo '</div>' . "\n";
}

/** Wie ms_uebersicht_verlauf_json(), aber fuer die drei LoxBerry-Kacheln. */
function lb_uebersicht_verlauf_json(?array $verlauf): array
{
    if ($verlauf === null) {
        return array();
    }
    $out = array();
    if (!empty($verlauf['cpu'])) {
        $out[] = array('dom' => 'fm-verlauf-cpu', 'serien' => array(
            array('name' => 'CPU', 'rolle' => 'primaer', 'daten' => $verlauf['cpu']),
        ));
    }
    if (!empty($verlauf['temp'])) {
        $out[] = array('dom' => 'fm-verlauf-temp', 'serien' => array(
            array('name' => 'CPU', 'rolle' => 'primaer', 'daten' => $verlauf['temp']),
        ));
    }
    if (!empty($verlauf['ram'])) {
        $out[] = array('dom' => 'fm-verlauf-ram', 'serien' => array(
            array('name' => 'RAM', 'rolle' => 'primaer', 'daten' => $verlauf['ram']),
        ));
    }
    return $out;
}

/**
 * Kopf der Status-Box (Zustand oben links, Typ-Icon oben rechts, darunter
 * die geraetetypspezifischen Metazeilen) - identisch fuer Miniserver und
 * LoxBerry, nur die Metazeilen unterscheiden sich (Firmware/Seriennummer
 * beim Miniserver, Version/ID beim LoxBerry) - deshalb als Liste von
 * [Label, Wert]-Paaren statt zweier fast identischer Funktionen.
 *
 * Der Koerper liegt seit 2026-09-23 in FM\Ui\Geraetebox (geteilt mit den
 * Dashboard-Kacheln); diese Funktion bleibt als Einstiegspunkt stehen, damit
 * keine Aufrufstelle angefasst werden muss.
 *
 * @param array<int,array{0:string,1:string}> $metaZeilen
 */
function ms_uebersicht_statusbox_rendern(array $geraet, array $status, array $metaZeilen, string $zusatzHtml = ''): void
{
    echo FM\Ui\Geraetebox::statusbox($geraet, $status, $metaZeilen, $zusatzHtml);
}

/**
 * Updates der Geraete (Spec 2026-10-06, 2.4, Variante B): Zeile "Verfuegbar"
 * und - fuer Administratoren - der Button in der Status-Box von Gateway und
 * LoxBerry. $geraet['geraete_update'] setzt der Seitenaufbau
 * (GeraeteUpdateUi::fuerSeite()), null ohne neuere Version.
 *
 * @return array{0: array<int,array{0:string,1:string}>, 1: string} [Zeilen, Button-HTML]
 */
function ms_geraete_update_zeilen(array $geraet): array
{
    $u = isset($geraet['geraete_update']) && is_array($geraet['geraete_update']) ? $geraet['geraete_update'] : null;
    if ($u === null) {
        return array(array(), '');
    }
    return array(
        array(array(FM\Lang::t('geraeteupdate.verfuegbar'), (string)$u['neu'])),
        !empty($u['knopf']) ? FM\Ui\GeraeteUpdateUi::knopf() : '',
    );
}

function ms_uebersicht_miniserver_rendern(array $geraet, array $uebersicht, array $freigabeAktiv = array()): void
{
    $status = $uebersicht['status'];
    $werte  = $uebersicht['werte'];

    echo '<div class="fm-geraet-uebersicht-grid">' . "\n";

    ms_uebersicht_statusbox_rendern($geraet, $status, array(
        array(FM\Lang::t('ms.spalte_firmware'), FM\Ui\Firmware::html((string)$geraet['firmware']), true),
        array(FM\Lang::t('ms.spalte_seriennummer'), $geraet['serial'] !== '' ? $geraet['serial'] : '-'),
        array(FM\Lang::t('common.zuletzt_gesehen'), ms_alter_text($geraet['alter_s'])),
    ));

    // Reihenfolge Nutzerwunsch (2026-09-09): CPU Auslastung, CPU Temperatur,
    // Speicherauslastung, Bus-Fehler.
    ms_uebersicht_chart_box('fm-chart-cpu', FM\Lang::t('ms.chart_cpu_label'), $werte['cpu']);
    ms_uebersicht_chart_box('fm-chart-temp', FM\Lang::t('ms.chart_temp_label'), $werte['temp']);
    ms_uebersicht_chart_box('fm-chart-speicher', FM\Lang::t('ms.chart_speicher_label'), $werte['speicher_pct']);
    ms_uebersicht_bus_chart_box('fm-chart-bus', FM\Lang::t('ms.chart_bus_label'), ms_uebersicht_bus_werte($werte));

    echo '<script type="application/json" id="fm-uebersicht-gauges">'
        . json_encode(ms_uebersicht_charts_daten($werte), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    echo '</div>' . "\n";

    ms_uebersicht_verlauf_rendern($geraet, $uebersicht['verlauf'], $werte, $freigabeAktiv);
    echo '<script type="application/json" id="fm-uebersicht-verlauf">'
        . json_encode(ms_uebersicht_verlauf_json($uebersicht['verlauf']), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    ms_devicebaum_rendern($uebersicht['devicetree'], $uebersicht['devicetree_at'], $uebersicht['reachable']);
}

/**
 * Die LoxBerry-ID mit 12 Zeichen (Nutzerwunsch 2026-10-07): so wird sie auch
 * gespeichert (Store::updateLoxberryId()), dieselbe Regel wie in der Tabelle
 * "Gateways" der Standortseite.
 */
function ms_loxberry_id_kurz(string $id): string
{
    return FM\Ui\Gateways::seriennummer('loxberry', $id);
}

/**
 * Uebersicht-Reiter fuer den LoxBerry selbst (msno=0) - derselbe Aufbau wie
 * beim Miniserver (Status-Box, vier Kennzahl-Kacheln, drei Verlaufs-
 * Kacheln), aber mit den LoxBerry-eigenen Werten: "Version" statt
 * "Firmware", die gekuerzte eindeutige ID statt der Seriennummer, RAM statt
 * Heap-Speicher, und eine Load-Kachel (drei Werte: 1/5/15 Minuten) statt
 * der Bus-Fehler-Kachel, die es bei einem LoxBerry nicht gibt. Kein
 * Geraetestatus-Abschnitt (Nutzerwunsch: "bleibt erst einmal leer" - es
 * gibt fuer den LoxBerry noch keinen Geraetebaum).
 */
function ms_uebersicht_loxberry_rendern(array $geraet, array $uebersicht, array $freigabeAktiv = array()): void
{
    $status = $uebersicht['status'];
    $werte  = $uebersicht['werte'];

    echo '<div class="fm-geraet-uebersicht-grid">' . "\n";

    // Plugin-Version und - wenn neuer - die verfuegbare (Updates der Geraete)
    list($updZeilen, $updKnopf) = ms_geraete_update_zeilen($geraet);
    $pluginZeile = (isset($geraet['agent_version']) && $geraet['agent_version'] !== '')
        ? array(array(FM\Lang::t('geraeteupdate.plugin'), $geraet['agent_version'])) : array();
    ms_uebersicht_statusbox_rendern($geraet, $status, array_merge(array(
        array(FM\Lang::t('ms.spalte_version'), $geraet['loxberry_version'] !== '' ? $geraet['loxberry_version'] : '-'),
    ), $pluginZeile, $updZeilen, array(
        array(FM\Lang::t('ms.spalte_seriennummer'), ms_loxberry_id_kurz($geraet['loxberry_id'])),
        array(FM\Lang::t('common.zuletzt_gesehen'), ms_alter_text($geraet['alter_s'])),
    )), $updKnopf);

    // Reihenfolge wie beim Miniserver: CPU Auslastung, CPU Temperatur,
    // Speicherauslastung (hier: RAM), Load statt Bus-Fehler.
    ms_uebersicht_chart_box('fm-chart-cpu', FM\Lang::t('ms.chart_cpu_label'), $werte['cpu']);
    ms_uebersicht_chart_box('fm-chart-temp', FM\Lang::t('ms.chart_temp_label'), $werte['temp']);
    ms_uebersicht_chart_box('fm-chart-speicher', FM\Lang::t('ms.chart_speicher_label'), $werte['ram_pct']);
    $loadKategorien = array(FM\Lang::t('ms.load_1min'), FM\Lang::t('ms.load_5min'), FM\Lang::t('ms.load_15min'));
    ms_uebersicht_load_chart_box('fm-chart-load', FM\Lang::t('ms.chart_load_label'), $uebersicht['load'], $loadKategorien);

    echo '<script type="application/json" id="fm-uebersicht-gauges">'
        . json_encode(ms_uebersicht_loxberry_charts_daten($werte, $uebersicht['load']), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";

    echo '</div>' . "\n";

    lb_uebersicht_verlauf_rendern($geraet, $uebersicht['verlauf'], $werte, $freigabeAktiv);
    echo '<script type="application/json" id="fm-uebersicht-verlauf">'
        . json_encode(lb_uebersicht_verlauf_json($uebersicht['verlauf']), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
}

/**
 * Weiche Miniserver/LoxBerry (Nutzerwunsch: "die Ansicht unterscheidet sich,
 * je nachdem ob wir uns einen Miniserver anschauen oder einen LoxBerry -
 * beruecksichtige diese Entscheidung gleich beim Aufbau der Datei").
 */
function ms_uebersicht_rendern(array $geraet, array $uebersicht, array $freigabeAktiv = array()): void
{
    if (esp_ist_gateway($geraet)) {
        ms_uebersicht_esp32_rendern($geraet, $uebersicht);
        return;
    }
    if ($geraet['ist_loxberry']) {
        ms_uebersicht_loxberry_rendern($geraet, $uebersicht, $freigabeAktiv);
        return;
    }
    ms_uebersicht_miniserver_rendern($geraet, $uebersicht, $freigabeAktiv);
}

/**
 * Daten fuer die Gauge-Diagramme als JSON-Block statt als eingebettetes
 * <script>: das automatische Neuladen (data-auto-reload, fm.js) ersetzt nur
 * <main> und fuehrt darin enthaltene <script>-Tags NICHT erneut aus (weder
 * inline noch mit src) - ein direkter FMCharts-Aufruf im Markup wuerde die
 * Diagramme deshalb beim ersten Neuladen einfrieren, obwohl es sich um Live-
 * Werte handelt. fm.js liest diesen Block stattdessen aktiv (initCharts(),
 * Teil von initInhalt()) - dieselbe Technik wie fm-karte.js mit
 * "fm-karte-daten". Nur Kennzahlen mit einem Wert kommen mit, siehe
 * ms_uebersicht_chart_box().
 *
 * Die Grenzen kommen aus FM\Metrics::GERAETE_GRENZEN - derselben Quelle, die
 * FM\Metrics::pruefeGeraeteSchwellen() beim Ingest auswertet (siehe dort fuer
 * die Begruendung der Zahlen). Absichtlich NICHT hier eine eigene Kopie:
 * sonst koennte die Kachel rot zeigen, ohne dass je ein Alarm entstuende.
 */
function ms_uebersicht_charts_daten(array $werte): array
{
    $grenzenCpu      = isset($werte['cpu_grenzen']) ? $werte['cpu_grenzen'] : FM\Metrics::GERAETE_GRENZEN['cpu'];
    $grenzenSpeicher = FM\Metrics::GERAETE_GRENZEN['speicher'];
    $grenzenTemp     = FM\Metrics::GERAETE_GRENZEN['temp'];
    $grenzenBus      = FM\Metrics::GERAETE_GRENZEN['bus'];

    // Reihenfolge wie ms_uebersicht_miniserver_rendern(): CPU Auslastung,
    // CPU Temperatur, Speicherauslastung, Bus-Fehler - fuer initCharts() (fm.js)
    // spielt die Reihenfolge im JSON keine Rolle (jeder Eintrag traegt seine
    // eigene dom-Id), hier trotzdem gleich sortiert fuer die Lesbarkeit.
    $out = array();
    if ($werte['cpu'] !== null) {
        // 'zone' = der Wert, nach dem die Farbe bestimmt wird (Mittelwert der
        // letzten sechs Stichproben); fehlt er, faerbt der aktuelle Wert.
        $out[] = array('dom' => 'fm-chart-cpu', 'typ' => 'prozent', 'wert' => $werte['cpu'],
                        'zone' => isset($werte['cpu_zone']) ? $werte['cpu_zone'] : null,
                        'warn' => $grenzenCpu['warn'], 'fehler' => $grenzenCpu['fehler'], 'einheit' => '%');
    }
    if ($werte['temp'] !== null) {
        $out[] = array('dom' => 'fm-chart-temp', 'typ' => 'temperatur', 'wert' => $werte['temp'],
                        'min' => $grenzenTemp['min'], 'max' => $grenzenTemp['max'],
                        'warn' => $grenzenTemp['warn'], 'fehler' => $grenzenTemp['fehler']);
    }
    if ($werte['speicher_pct'] !== null) {
        // Ring-Stil wie bei der Temperatur (Nutzerwunsch: "identisch zum
        // CPU Temperatur Gauge"), nicht der Zeiger-Stil von CPU Auslastung.
        $out[] = array('dom' => 'fm-chart-speicher', 'typ' => 'ring', 'wert' => $werte['speicher_pct'],
                        'min' => 0, 'max' => 100,
                        'warn' => $grenzenSpeicher['warn'], 'fehler' => $grenzenSpeicher['fehler'], 'einheit' => '%');
    }
    $busWerte = ms_uebersicht_bus_werte($werte);
    if ($busWerte !== null) {
        // Kategorienamen englisch (Nutzerentscheidung, siehe pruefeGeraeteSchwellen()
        // im selben Zug in Metrics.php) - kommen von hier statt aus fm-charts.js,
        // damit eine spaetere Uebersetzungsentscheidung an einer Stelle bleibt.
        $out[] = array('dom' => 'fm-chart-bus', 'typ' => 'buspolar', 'werte' => $busWerte,
                        'kategorien' => array('Receive', 'Frame', 'Overrun', 'Parity'),
                        'warn' => $grenzenBus['warn'], 'fehler' => $grenzenBus['fehler']);
    }
    return $out;
}

/**
 * Die vier Bus-Fehlerzaehler als geordnetes Array (Receive/Frame/Overrun/
 * Parity), oder null, wenn auch nur einer fehlt - dieselbe "kein erfundener
 * Wert"-Regel wie bei den anderen drei Kacheln, nur ueber vier Werte statt
 * einem. Gemeinsam von ms_uebersicht_bus_chart_box() (ob ueberhaupt ein
 * Diagramm erscheint) und ms_uebersicht_charts_daten() (die Werte darin)
 * benutzt, damit beide nie auseinanderlaufen.
 *
 * @return ?array{0: float, 1: float, 2: float, 3: float}
 */
function ms_uebersicht_bus_werte(array $werte): ?array
{
    if ($werte['bus_receive'] === null || $werte['bus_frame'] === null
        || $werte['bus_overrun'] === null || $werte['bus_parity'] === null) {
        return null;
    }
    return array($werte['bus_receive'], $werte['bus_frame'], $werte['bus_overrun'], $werte['bus_parity']);
}

/**
 * Wie ms_uebersicht_charts_daten(), aber fuer den LoxBerry: CPU/Temperatur/
 * RAM als Gauges (dieselben drei Stile wie beim Miniserver - Zeiger/Ring-
 * Grenzring/Ring - GERAETE_GRENZEN gilt unveraendert, siehe deren
 * Kommentar), dazu die Load-Kachel als drei konzentrische Ringe ('typ' =>
 * 'load') statt der Bus-Fehler-Kachel. Keine Warn-/Fehler-Faerbung fuer
 * Load: eine sinnvolle Schwelle haengt von der Kernzahl ab, die hier nicht
 * ausgewertet wird (Nutzerentscheidung 2026-09-18) - die drei Ringe
 * bekommen deshalb feste, unterscheidbare Farben statt Zustandsfarben.
 */
function ms_uebersicht_loxberry_charts_daten(array $werte, ?array $load): array
{
    $grenzenCpu  = FM\Metrics::GERAETE_GRENZEN['cpu'];
    $grenzenRam  = FM\Metrics::GERAETE_GRENZEN['speicher'];
    $grenzenTemp = FM\Metrics::GERAETE_GRENZEN['temp'];

    $out = array();
    if ($werte['cpu'] !== null) {
        $out[] = array('dom' => 'fm-chart-cpu', 'typ' => 'prozent', 'wert' => $werte['cpu'],
                        'warn' => $grenzenCpu['warn'], 'fehler' => $grenzenCpu['fehler'], 'einheit' => '%');
    }
    if ($werte['temp'] !== null) {
        $out[] = array('dom' => 'fm-chart-temp', 'typ' => 'temperatur', 'wert' => $werte['temp'],
                        'min' => $grenzenTemp['min'], 'max' => $grenzenTemp['max'],
                        'warn' => $grenzenTemp['warn'], 'fehler' => $grenzenTemp['fehler']);
    }
    if ($werte['ram_pct'] !== null) {
        $out[] = array('dom' => 'fm-chart-speicher', 'typ' => 'ring', 'wert' => $werte['ram_pct'],
                        'min' => 0, 'max' => 100,
                        'warn' => $grenzenRam['warn'], 'fehler' => $grenzenRam['fehler'], 'einheit' => '%');
    }
    if ($load !== null) {
        // Keine 'kategorien' hier - die drei Ringe tragen keine eigene
        // Beschriftung, die Werte stehen in der server-gerenderten Legende
        // unter dem Diagramm (ms_uebersicht_load_chart_box()).
        $out[] = array('dom' => 'fm-chart-load', 'typ' => 'load', 'werte' => $load);
    }
    return $out;
}

/**
 * Geraeteklasse aus dem XML-Tag von /data/status - fuer die schmale
 * Farbspalte der Gerätestatus-Tabelle. Zuordnung nach LoxTools' eigenem
 * Schema (Quelltext geprueft, 2026-09-10: branch/air/device) plus eigener
 * Verfeinerung nach Nutzerwunsch (Bus/Tree/Air/Netzwerk/Tablet/Multimedia
 * statt nur drei Klassen). AirDevice/TreeDevice/GenericNetworkDevice sind
 * aus dem LoxTools-Quelltext bekannt, an der Testanlage aber nie beobachtet
 * worden (kein Tree/Air dort) - die Zuordnung steht trotzdem schon fuer
 * Kunden, die sowas haben.
 */
function ms_devicebaum_kategorie(string $tag): string
{
    switch ($tag) {
        case 'Miniserver':
        case 'Link':
        case 'Extension':
        case 'OneWireDevice':
            return 'bus';
        case 'TreeBranch':
        case 'TreeDevice':
        case 'TreeTurbo':
            return 'tree';
        case 'AirDevice':
            return 'air';
        case 'NetworkDevices':
        case 'GenericNetworkDevice':
            return 'network';
        case 'ManagedTablets':
        case 'ManagedTablet':
            return 'tablet';
        case 'MultiMediaServer':
            return 'multimedia';
        default:
            return 'sonstiges';
    }
}

/**
 * Ab dieser Anzahl Sekunden seit dem letzten empfangenen Wert gilt ein
 * 1-Wire-Sensor als offline - unabhaengig davon, was der Miniserver selbst
 * im Online-Attribut meldet (siehe ms_devicebaum_online() unten).
 * Nutzervorgabe 2026-09-10: "sollen als Offline gesetzt werden, wenn > 1h
 * kein Wert empfangen wurde".
 */
const MS_ONEWIRE_OFFLINE_NACH_S = 3600;

/**
 * Online-Status normalisiert - null, wenn das Attribut fehlt (Gruppenknoten
 * wie Link/NetworkDevices/ManagedTablets/TreeBranch/MultiMediaServer tragen
 * keins, siehe FM::Miniserver::devicetree()) ODER wenn der Knoten ein
 * unbestueckter Kanal-Platzhalter ist: Serial exakt "00000000" UND Version
 * exakt "0.0.0.0" (an einer DMX-Extension real beobachtet, 2026-09-10).
 * Nutzerkorrektur: LoxTools zeigt hier faelschlich einen Offline-Badge -
 * hier bewusst kein erfundener Status fuer einen Kanal ohne dahinter-
 * liegendes Geraet.
 *
 * Sonderfall OneWireDevice: der Miniserver liefert dessen Online-Attribut
 * unzuverlaessig - Nutzerkorrektur 2026-09-10, belegt an einem echten
 * Sensor mit Online="true" bei TimeDiff=33860891 (~391 Tage seit dem
 * letzten empfangenen Wert). TimeDiff (Sekunden seit LastReceived) ist die
 * verlaessliche Angabe und ersetzt hier das Online-Attribut vollstaendig,
 * statt es nur als Rueckfall zu benutzen - der Miniserver irrt sich sonst
 * unbemerkt fuer Monate. Ausnahme davon: iButtons (Seriennummer-Praefix
 * "01.") senden grundsaetzlich nicht regelmaessig, nur beim Kontakt mit
 * dem Bus - fuer sie gibt es GAR KEINEN Online/Offline-Status, auch kein
 * per TimeDiff berechneter (Nutzervorgabe 2026-09-10).
 */
function ms_devicebaum_online(string $tag, array $attrs): ?bool
{
    $serial  = isset($attrs['Serial']) ? (string)$attrs['Serial'] : '';
    $version = isset($attrs['Version']) ? (string)$attrs['Version'] : '';
    if ($serial === '00000000' && $version === '0.0.0.0') {
        return null;
    }
    if ($tag === 'OneWireDevice') {
        // iButtons (Family/Seriennummer-Praefix "01.", z.B. DS1990) melden
        // sich nur an, wenn sie an den Bus gehalten werden - sie senden NIE
        // von sich aus regelmaessig. Ein Online/Offline-Status ist fuer sie
        // grundsaetzlich nicht sinnvoll, egal wie lange TimeDiff schon
        // laeuft (Nutzervorgabe 2026-09-10) - kein Badge, unabhaengig vom
        // Alter.
        if (strpos($serial, '01.') === 0) {
            return null;
        }
        if (isset($attrs['TimeDiff']) && is_numeric($attrs['TimeDiff'])) {
            return ((float)$attrs['TimeDiff']) <= MS_ONEWIRE_OFFLINE_NACH_S;
        }
    }
    if (!isset($attrs['Online']) || $attrs['Online'] === '') {
        return null;
    }
    return ((string)$attrs['Online']) === 'true';
}

/**
 * Anzeige-Label: der Typ-Name, wenn der Knoten einen traegt (Extension.Type
 * ist z.B. "Relay Extension") - sonst der rohe XML-Tag. Bewusst KEINE feste
 * Uebersetzungstabelle je Tag: die Typnamen kommen vom Miniserver selbst
 * (teils schon deutsch, z.B. "Tree Ast" ist bereits so benannt, "Relay
 * Extension" bleibt englisch) - eine zweite, selbst gepflegte Uebersetzung
 * liefe der Anlage des Kunden staendig hinterher.
 */
function ms_devicebaum_label(string $tag, array $attrs): string
{
    if (isset($attrs['Type']) && $attrs['Type'] !== '') {
        return (string)$attrs['Type'];
    }
    return $tag;
}

/**
 * Loest den Wurzel-Wrapper von /data/status auf - real beobachtet (Testmaschine,
 * 2026-09-10): die Wurzel ist <Status Modified="..."> mit GENAU einem
 * <Miniserver>-Kind, kein eigenes Geraet. Ohne diese Funktion erschiene
 * "Status" als erste, informationslose Zeile der Tabelle (kein Name, kein
 * Online-Status, Kategorie "sonstiges") - gefunden erst beim Rendern echter
 * Daten gegen die Testbox, keine der synthetischen Fixtures in
 * t_87_devicetree.php hatte einen Status-Wrapper.
 *
 * Dieselbe Weiche wie LoxTools' eigener Quelltext (api.php, msdevices()):
 * ist die Wurzel selbst schon ein Miniserver (der Fallback-Endpunkt /status
 * liefert das laut Kommentar dort teils direkt so), zaehlt sie selbst als
 * einziger oberster Knoten - sonst werden ihre Kinder zu den obersten
 * Knoten. Mehrere Kinder (theoretisch ein Gateway mit mehreren Miniservern
 * unter derselben Status-Wurzel) werden alle gezeigt, nicht nur das erste.
 *
 * @return array<int, array> Liste roher {tag,attrs,children}-Knoten
 */
function ms_devicebaum_top_knoten(array $baum): array
{
    if (($baum['tag'] ?? '') === 'Miniserver') {
        return array($baum);
    }
    $kinder = (isset($baum['children']) && is_array($baum['children'])) ? $baum['children'] : array();
    return array_values(array_filter($kinder, 'is_array'));
}

/**
 * Baut aus dem verschachtelten {tag,attrs,children}-Baum eine flache Liste
 * in Tiefensuche-Reihenfolge - einfacher zu rendern (eine <tr> je Zeile,
 * Tiefe fuers Einruecken) als rekursives HTML. 'aufgeklappt' markiert die
 * "Hauptgeraete" (Tiefe 0-2: Status/Miniserver -> Link/TreeBranch/
 * NetworkDevices/ManagedTablets/MultiMediaServer -> die eigentlichen
 * Extension-Module/Tablets/der Audioserver) als von Haus aus sichtbar -
 * Nutzerwunsch "Hauptgeraete gezeigt, Baum aufklappbar". Alles ab Tiefe 3
 * (DMX-Kanaele, 1-Wire-Sensoren, Tree Turbo) startet eingeklappt.
 *
 * $erreichbar ist der SCHON BERECHNETE Erreichbarkeits-Wert der grossen
 * Status-Box (ms_uebersicht_daten()), nicht etwas Eigenes: null bedeutet
 * "unbekannt/nicht mitgegeben" (z.B. in isolierten Tests) und veraendert
 * nichts. Nutzerwunsch 2026-09-10: "Der Miniserver soll als Online gesetzt
 * werden, ansonsten koennten wir die Werte gar nicht empfangen" - der
 * Miniserver-Wurzelknoten selbst hat gar kein eigenes Online-Attribut im
 * XML (nur "Offline", das hier bewusst nicht gelesen wird) und zeigt den
 * uebergebenen Wert direkt. Ist der Standort NICHT erreichbar, gilt "wir
 * pruefen das schon" (dieselbe Erreichbarkeitspruefung, die auch den
 * Standort/die grosse Status-Box auf Offline setzt) - jedes Geraet
 * darunter, das sonst true/false gezeigt haette, faellt automatisch auf
 * false zurueck. Ein Knoten, der ohnehin NIE einen Status zeigt (Gruppen-
 * knoten wie Link, oder ein unbestueckter DMX-Kanal), bleibt null - dafuer
 * gibt es keinen erfundenen Wert, erreichbar hin oder her.
 *
 * $aktualisiertAt ist der Fetch-Zeitpunkt des GESAMTEN Baums (fm_miniserver.
 * devicetree_at) - daraus UND aus TimeDiff (Sekunden seit LastReceived, AUS
 * SICHT DES MINISERVERS zum Fetch-Zeitpunkt) ergibt sich ein echter
 * Unix-Zeitstempel fuer "zuletzt gesehen": $aktualisiertAt - TimeDiff. Das
 * ist der TimeDiff-Interpretation von ms_devicebaum_online() *gleich* -
 * kein zweiter, ggf. widersprechender Rundungsfehler. Absichtlich NICHT
 * das rohe LastReceived-Textfeld des Miniservers geparst: dessen Zeitzone
 * ist unbekannt (eigene Wanduhr des Geraets, siehe FM::Miniserver::
 * loxname()), TimeDiff dagegen ist eine reine Dauer und zeitzonenfrei.
 *
 * @return array<int, array{tiefe:int, tag:string, attrs:array, kategorie:string, online:?bool, zuletzt_gesehen:?int, label:string, aufgeklappt:bool}>
 */
function ms_devicebaum_abflachen(array $baum, int $tiefe = 0, ?bool $erreichbar = null, ?int $aktualisiertAt = null): array
{
    $attrs = (isset($baum['attrs']) && is_array($baum['attrs'])) ? $baum['attrs'] : array();
    $tag   = (string)($baum['tag'] ?? '');
    if ($tag === 'Miniserver' && $erreichbar !== null) {
        $online = $erreichbar;
    } else {
        $online = ms_devicebaum_online($tag, $attrs);
        if ($erreichbar === false && $online !== null) {
            $online = false;
        }
    }
    $zuletztGesehen = null;
    if ($aktualisiertAt !== null && isset($attrs['TimeDiff']) && is_numeric($attrs['TimeDiff'])) {
        $zuletztGesehen = $aktualisiertAt - (int)round((float)$attrs['TimeDiff']);
    }
    $zeile = array(
        'tiefe'           => $tiefe,
        'tag'             => $tag,
        'attrs'           => $attrs,
        'kategorie'       => ms_devicebaum_kategorie($tag),
        'online'          => $online,
        'zuletzt_gesehen' => $zuletztGesehen,
        'label'           => ms_devicebaum_label($tag, $attrs),
        'aufgeklappt'     => $tiefe <= 2,
    );
    $out = array($zeile);
    $kinder = (isset($baum['children']) && is_array($baum['children'])) ? $baum['children'] : array();
    foreach ($kinder as $kind) {
        if (!is_array($kind)) {
            continue;
        }
        $out = array_merge($out, ms_devicebaum_abflachen($kind, $tiefe + 1, $erreichbar, $aktualisiertAt));
    }
    return $out;
}

/**
 * Die Gerätestatus-Tabelle unter den Diagrammen - Nutzerwunsch: "unter den
 * diagrammen ... eine Auflistung in Tabellenform ... Gerätestatus". Zeigt
 * "Hauptgeräte" (Tiefe 0-2, siehe ms_devicebaum_abflachen()) offen, alles
 * darunter eingeklappt mit Pfeil zum Aufklappen (fm.js: initDeviceTree()).
 * $baumJson ist die rohe JSON-Spalte aus fm_miniserver.devicetree - null,
 * solange der Agent noch keinen Baum geliefert hat (frisch angemeldeter
 * Standort, oder devicetree serverseitig/lokal abgeschaltet). $erreichbar
 * ist derselbe Wert wie in der grossen Status-Box oben (siehe
 * ms_devicebaum_abflachen() fuer den Grund) - siehe dort.
 */
function ms_devicebaum_rendern(?string $baumJson, ?int $aktualisiertAt, ?bool $erreichbar = null): void
{
    // KEIN eigenes .fm-card: die ganze Uebersicht steckt in EINER Box
    // (ms_geraet_seite_rendern() oeffnet sie einmal fuer alle Tabpanels,
    // siehe dortigen Kommentar) - eine zweite fm-card-Ebene hier wuerde
    // t_85_miniserver_detail.php's Zusicherung "Reiterkopf und Panels
    // liegen in DERSELBEN Box" verletzen. <hr> ist dasselbe Trennmuster,
    // das fm.css fuer Abschnitte INNERHALB einer Karte vorsieht.
    echo '<hr>' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_titel')) . '</div>' . "\n";

    $baum = ($baumJson !== null) ? json_decode($baumJson, true) : null;
    $zeilen = array();
    if (is_array($baum)) {
        foreach (ms_devicebaum_top_knoten($baum) as $top) {
            $zeilen = array_merge($zeilen, ms_devicebaum_abflachen($top, 0, $erreichbar, $aktualisiertAt));
        }
    }
    if (!$zeilen) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_leer')) . '</p>' . "\n";
        return;
    }

    if ($aktualisiertAt !== null) {
        echo '<p class="fm-muted">' . FM\Ui\Layout::esc(
            FM\Lang::t('ms.geraetestatus_stand', ms_alter_text(time() - $aktualisiertAt))
        ) . '</p>' . "\n";
    }

    // Kein eigener overflow-x-Wrapper noetig: .fm-tabpanel-active traegt
    // ihn schon fuer den ganzen Reiter (Sicherheitsnetz gegen eine zu
    // breite Tabelle auf schmalen Bildschirmen, siehe fm.css).
    // data-nosort auf allen Spalten: initSortableTables() (fm.js) macht sonst
    // jede beschriftete Kopfzelle jeder .fm-table klickbar-sortierbar - fuer
    // einen hierarchischen Baum (Einrueckung, versteckte Kind-Zeilen) waere
    // ein Sortierklick zerstoererisch.
    echo '<table class="fm-table fm-devicebaum" id="fm-devicebaum">' . "\n<thead><tr>\n";
    echo '<th></th>' . "\n"; // schmale Farbspalte, keine Ueberschrift noetig
    echo '<th></th>' . "\n"; // Aufklapp-Pfeil
    echo '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_name')) . '</th>' . "\n";
    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_typ')) . '</th>' . "\n";
    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_seriennummer')) . '</th>' . "\n";
    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_version')) . '</th>' . "\n";
    // Akku/Akku-schwach: nur Managed Tablets liefern diese Attribute bisher
    // beobachtet (Nutzervorgabe 2026-09-10), Air-Geraete vermutlich auch -
    // ungeprueft, deshalb generisch aus $z['attrs'] gelesen statt an die
    // Kategorie 'tablet' gebunden. Fehlt das Attribut, bleibt die Zelle leer,
    // dasselbe Muster wie Seriennummer/Version bei Geraeten ohne beides.
    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_akku')) . '</th>' . "\n";
    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_akku_schwach')) . '</th>' . "\n";
    echo '<th data-nosort class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(FM\Lang::t('common.zuletzt_gesehen')) . '</th>' . "\n";
    echo '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_spalte_status')) . '</th>' . "\n";
    echo '</tr></thead>' . "\n<tbody>\n";

    foreach ($zeilen as $i => $z) {
        $hatKinder = false;
        for ($j = $i + 1; $j < count($zeilen); $j++) {
            if ($zeilen[$j]['tiefe'] <= $z['tiefe']) {
                break;
            }
            if ($zeilen[$j]['tiefe'] === $z['tiefe'] + 1) {
                $hatKinder = true;
                break;
            }
        }
        $versteckt = !$z['aufgeklappt'] ? ' hidden' : '';
        // fm-devicebaum-haupt (Nutzerwunsch 2026-09-10: "Hauptgeraete sollen
        // fett gedruckt sein") markiert Tiefe 0-2 - dieselbe Grenze wie
        // 'aufgeklappt' oben, aus demselben Grund: das sind die Hauptgeraete.
        // data-hat-kinder erlaubt fm.js, die GANZE Zeile klickbar zu machen,
        // nicht nur den kleinen Pfeil (Nutzerwunsch: der Baum soll deutlich
        // erkennbar aufklappbar sein).
        $klasse = 'fm-devicebaum-zeile' . ($z['tiefe'] <= 2 ? ' fm-devicebaum-haupt' : '');
        echo '<tr class="' . $klasse . '" data-tiefe="' . $z['tiefe'] . '"'
            . ($hatKinder ? ' data-hat-kinder="1"' : '') . $versteckt . '>' . "\n";
        echo '<td class="fm-devicebaum-farbe fm-devicebaum-kat-' . FM\Ui\Layout::esc($z['kategorie']) . '"></td>' . "\n";
        echo '<td class="fm-devicebaum-pfeil">';
        if ($hatKinder) {
            // Die direkten Kinder stehen auf Tiefe+1 - sind SIE von Haus aus
            // aufgeklappt (Tiefe+1 <= 2, siehe 'aufgeklappt' oben), muss der
            // Pfeil das beim ersten Malen schon zeigen. Vorher stand hier
            // immer "false", auch wenn die Kinder tatsaechlich sichtbar
            // waren (Tiefe 0/1) - Nutzerkorrektur 2026-09-10: "Der Baum ist
            // aufgeklappt, aber der Pfeil zeigt eingeklappt".
            $kinderOffen = ($z['tiefe'] + 1) <= 2;
            echo '<button type="button" class="fm-devicebaum-toggle" aria-expanded="' . ($kinderOffen ? 'true' : 'false') . '" '
                . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_aufklappen')) . '">&#9656;</button>';
        }
        echo '</td>' . "\n";
        // --tiefe als CSS-Variable statt eines festen inline padding-left:
        // ein mobiler Breakpoint (fm.css) braucht einen ANDEREN Einzug pro
        // Ebene, und eine feste inline-Angabe liesse sich von dort aus nicht
        // mehr ueberschreiben (hoehere Spezifitaet als jede Stylesheet-Regel).
        echo '<td class="fm-devicebaum-name" style="--tiefe:' . $z['tiefe'] . '">' . FM\Ui\Layout::esc(
            isset($z['attrs']['Name']) && $z['attrs']['Name'] !== '' ? (string)$z['attrs']['Name'] : $z['label']
        ) . '</td>' . "\n";
        echo '<td class="fm-devicebaum-typ fm-devicebaum-schmal">' . FM\Ui\Layout::esc($z['label']) . '</td>' . "\n";
        // fm-devicebaum-schmal: auf schmalen Bildschirmen ausgeblendet
        // (Nutzerwunsch "nicht responsive") - Seriennummer/Version sind
        // Zusatzinfo, Name/Typ/Status bleiben die entscheidenden Spalten.
        echo '<td class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(isset($z['attrs']['Serial']) ? (string)$z['attrs']['Serial']
            : (isset($z['attrs']['MAC']) ? (string)$z['attrs']['MAC'] : '')) . '</td>' . "\n";
        // Managed Tablets (und vermutlich Air-Geraete) liefern zusaetzlich
        // AppVersion - die App-Versionsnummer, nicht die des Geraets selbst
        // (Nutzerwunsch 2026-09-10: "unter Version die App Versionsnummer
        // angezeigt"). Ohne AppVersion bleibt es bei der bisherigen Version.
        echo '<td class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(
            isset($z['attrs']['AppVersion']) && $z['attrs']['AppVersion'] !== '' ? (string)$z['attrs']['AppVersion']
                : (isset($z['attrs']['Version']) ? (string)$z['attrs']['Version'] : '')
        ) . '</td>' . "\n";
        echo '<td class="fm-devicebaum-schmal">' . FM\Ui\Layout::esc(
            isset($z['attrs']['Battery']) && $z['attrs']['Battery'] !== '' ? (string)$z['attrs']['Battery'] . '%' : ''
        ) . '</td>' . "\n";
        echo '<td class="fm-devicebaum-schmal">';
        if (isset($z['attrs']['BatteryWeak']) && ((string)$z['attrs']['BatteryWeak']) === 'true') {
            echo '<span class="fm-badge fm-badge-warn">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_akku_schwach')) . '</span>';
        }
        echo '</td>' . "\n";
        // Layout::zeit() liefert einen <span data-utc-ts="..."> - fm.js'
        // initLocalTime() rechnet ihn im Browser in die lokale Zeitzone um
        // (Projektregel: Datumsanzeigen nie fest formatieren). Nur gefuellt,
        // wenn der Knoten TimeDiff mitbringt (Nutzerwunsch: "wenn es der
        // Eintrag bietet") - Gruppenknoten und die meisten anderen Tags
        // haben das nicht.
        echo '<td class="fm-devicebaum-schmal">' . ($z['zuletzt_gesehen'] !== null ? FM\Ui\Layout::zeit($z['zuletzt_gesehen']) : '') . '</td>' . "\n";
        echo '<td>';
        if ($z['online'] === true) {
            echo '<span class="fm-badge fm-badge-ok">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_online')) . '</span>';
        } elseif ($z['online'] === false) {
            echo '<span class="fm-badge fm-badge-error">' . FM\Ui\Layout::esc(FM\Lang::t('ms.geraetestatus_offline')) . '</span>';
        }
        echo '</td>' . "\n";
        echo '</tr>' . "\n";
    }

    echo '</tbody></table>' . "\n";
}

/**
 * Geraete-Detailseite: fuenf Reiter, analog zu site_seite_rendern() in
 * site.php. Reine Ausgabefunktion (kein Datenbankzugriff, kein
 * header()/exit) - siehe dortigen Kommentar fuer den Grund (Testbarkeit
 * mit ob_start()). $uebersicht kommt vorberechnet von ms_uebersicht_daten().
 *
 * Zwei der fuenf Panels sind vorerst LEER (Nutzerwunsch: "lass aktuell alle
 * Seiten leer, wir gehen diese dann der Reihe nach durch") - Uebersicht,
 * Systemstatus (seit 2026-09-11, FM\Ui\Meldungen::rendern(), auf
 * $geraet['msno'] gefiltert) und Backup (ebenfalls seit 2026-09-11,
 * FM\Ui\Backups::rendern(), dasselbe Muster) haben inzwischen echten
 * Inhalt.
 *
 * $meldungen/$geraeteNamen/$csrf/$msg/$msgAnzahl gehoeren zum Systemstatus-
 * Reiter, $backups zum Backup-Reiter - dasselbe Muster wie site.php's
 * $daten['meldungen']/$daten['backups']/$geraeteNamen/$csrf/$msg/
 * $msgAnzahl. $backups steht als letzter, optionaler Parameter (statt
 * zwischen $meldungen und $geraeteNamen, wo es inhaltlich hingehoert): ein
 * Einschub dort haette bei jedem bestehenden Aufruf mit weniger als allen
 * Parametern (Tests, siehe t_85_miniserver_detail.php) die nachfolgenden
 * Positionsargumente verschoben - PHP 7.4 kennt noch keine benannten
 * Argumente, die das haetten abgefangen.
 */
function ms_geraet_seite_rendern(
    array $geraet,
    array $uebersicht,
    string $tab,
    array $user,
    array $meldungen,
    array $geraeteNamen,
    string $csrf,
    string $msg = '',
    int $msgAnzahl = 0,
    ?array $kontoFlash = null,
    bool $remoteSupportAktiv = false,
    ?array $securityCfg = null,
    array $backups = array(),
    ?array $projekt = null,
    array $projektCustom = array(),
    ?array $dokuModell = null,
    string $dokuPartnerName = '',
    bool $tresorSichtbar = false,
    bool $dokuErlaubt = true,
    bool $projektErlaubt = true,
    bool $chartsErlaubt = true,
    bool $alarmeErlaubt = true,
    bool $projektEigeneErlaubt = true,
    // Fertiges Markup des Streifens "Neue Bausteindaten"
    // (FM\Ui\ElementBanner::html(), leer = kein Streifen).
    string $elementBanner = '',
    // Aktive systemchart.php-Freigaben je Metrik-Schluessel ('cpu'/'temp'/
    // 'heap' bzw. 'ram' beim LoxBerry) - siehe Bootstrap-Block unten.
    array $freigabeAktiv = array(),
    // Lizenz "dashboards" (FM\Dashboard::erlaubt()). Ans ENDE gehaengt und
    // nicht neben $chartsErlaubt einsortiert - derselbe Grund wie bei
    // $backups oben: PHP 7.4 kennt keine benannten Argumente, ein Einschub
    // haette jeden bestehenden Aufruf mit Positionsargumenten verschoben.
    bool $dashboardsErlaubt = true,
    // Lizenz "schema" (FM\Schema::erlaubt()). Aus demselben Grund wie
    // $dashboardsErlaubt ans ENDE gehaengt.
    bool $schemaErlaubt = true,
    // Warum die Projektdatei nicht lesbar ist (Projektmodell::ausDatei()),
    // null wenn alles gut ging - aus demselben Grund ans ENDE gehaengt.
    ?array $dokuFehler = null
): void {
    // Dieselbe Rollenschranke wie der Reiter "Backups" in site.php - ein
    // Backup traegt die vollstaendige Konfiguration samt recovery.key.
    $reiter = array(
        'uebersicht'   => FM\Lang::t('ms.reiter_uebersicht'),
        'systemstatus' => FM\Lang::t('ms.reiter_systemstatus'),
        'systemwerte'  => FM\Lang::t('ms.reiter_systemwerte'),
        // Rechts neben "Systemwerte"; beim LoxBerry faellt "Systemwerte" weg,
        // dann steht der Reiter rechts neben "Systemstatus".
        'alarme'       => FM\Lang::t('alarm.reiter'),
        'charts'       => FM\Lang::t('ms.reiter_charts'),
        'dashboards'   => FM\Lang::t('ms.reiter_dashboards'),
        'systemschema' => FM\Lang::t('ms.reiter_systemschema'),
        'backup'       => FM\Lang::t('ms.reiter_backup'),
        'projekt'      => FM\Lang::t('ms.reiter_projekt'),
        'dokumentation' => FM\Lang::t('ms.reiter_dokumentation'),
    );
    if (!FM\Rollen::darf($user, 'betrachter_backup')) {
        unset($reiter['backup']);
    }
    // Systemwerte, Charts, Projekt und Dokumentation gibt es fuer den LoxBerry (msno=0) nicht.
    // "Dashboards" dagegen SCHON: system, gauge und zustand gibt es dort,
    // nur Kacheln der Art "wert" kann ein LoxBerry nicht beitragen. Wer
    // diese Zeile spaeter "aufraeumt", nimmt dem LoxBerry seine Dashboards.
    if ($geraet['ist_loxberry']) {
        unset($reiter['systemwerte'], $reiter['charts'], $reiter['projekt'], $reiter['dokumentation']);
    }
    // Ein SmartFleet-Gateway hat dieselben Reiter wie ein LoxBerry
    // (Nutzervorgabe 2026-10-06); Alarme, Dashboards und Systemschema rechnen
    // dort mit FM\Systemmetriken::esp32().
    // Passwort Tresor des Standorts, auch an jedem Miniserver und LoxBerry (ganz rechts).
    $reiter['tresor'] = FM\Lang::t('site.reiter_tresor');
    if (!isset($reiter[$tab])) {
        $tab = 'uebersicht';
    }

    // Der Geraetename traegt seit jeher eine eigene href (zurueck auf den
    // Uebersicht-Reiter dieses Geraets) - GENAU wie der Standortname in
    // site.php's $breadcrumb. Ohne href waere er der einzige unverlinkte
    // Teil, und fm.js' aktualisiereBreadcrumbReiter() haette ihn bei jedem
    // Reiterklick als "den Reiter-Platzhalter" missverstanden und mit dem
    // Reiternamen ueberschrieben - Partner-Rueckmeldung: "es fehlt der
    // Miniserver" (der Gerätename verschwand nach einem Klick auf einen
    // anderen Reiter, z.B. "Backup"). Analog zu site.php bekommt nur der
    // Uebersicht-Reiter selbst KEINEN vierten, unverlinkten Teil (waere
    // redundant, der Geraetename davor IST schon die Uebersicht) - jeder
    // andere Reiter haengt seinen Namen als eigenen, unverlinkten Teil an.
    $geraetHref = 'miniserver.php?' . http_build_query(array('site' => $geraet['site_id'], 'msno' => $geraet['msno']));
    $breadcrumb = array(
        array('label' => FM\Lang::t('nav.standorte'), 'href' => 'index.php'),
        array('label' => $geraet['site_name'], 'href' => 'site.php?' . http_build_query(array('id' => $geraet['site_id']))),
        array('label' => $geraet['name'], 'href' => $geraetHref),
    );
    if ($tab !== 'uebersicht') {
        $breadcrumb[] = array('label' => $reiter[$tab]);
    }
    // msno 0 ist das Gateway selbst: im Hauptmenue "Gateways" markieren.
    echo FM\Ui\Layout::head(
        FM\Lang::t('ms.geraet_seite_titel', $geraet['name']), (int)$geraet['msno'] === 0 ? 'gateways' : 'miniserver', $user, '', $breadcrumb, false,
        $kontoFlash, $remoteSupportAktiv, $securityCfg, false, $elementBanner
    );

    // Eine einzige weisse Box (fm-card) fuer Name, "Zuletzt gesehen", Reiter
    // UND Panels - Nutzerwunsch, dasselbe Muster wie site.php (dort schliesst
    // die Box ebenfalls erst ganz am Ende, siehe site_seite_rendern()).
    // Reiter der Miniserver und Gateways des Standorts (FM\Ui\MsTabs) - ab
    // zwei Eintraegen. Die Liste kommt fertig mit $geraet['ms_tabs'],
    // diese Funktion bleibt rein.
    echo FM\Ui\MsTabs::html(isset($geraet['ms_tabs']) ? $geraet['ms_tabs'] : array(),
        (string)$geraet['site_id'], (int)$geraet['msno'], $tab);
    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-titelzeile">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc($geraet['name']) . '</div>' . "\n";
    // Deep-Links zu LoxoneConfig/Loxone App - nur fuer einen echten Miniserver
    // mit bekannter Seriennummer (der LoxBerry selbst hat keine, siehe
    // ms_geraet_finden()). Siehe docs/notes/2026-09-10-loxoneconfig-url-
    // protokoll-links.md fuer die Herleitung der beiden Schemas.
    if (!empty($geraet['fernwartung'])) {
        echo '<div class="fm-geraet-links">' . $geraet['fernwartung']['knopf'] . '</div>' . "\n";
    }
    if (!$geraet['ist_loxberry']) {
        $mac = ms_deep_link_mac($geraet['serial']);
        if ($mac !== '') {
            $externIcon = ms_extern_icon_svg();
            // Remote Connect abgelaufen (Spec 2026-10-30-loxone-firmware-
            // hinweis): beide Buttons rot, der Hinweis darunter.
            $rcHinweis = FM\Ui\Firmware::rcKopfHinweis((string)($geraet['firmware'] ?? ''));
            $rcKlasse = $rcHinweis !== '' ? ' fm-btn-rc-abgelaufen' : '';
            echo '<div class="fm-geraet-links">' . "\n";
            echo '<a class="fm-btn fm-btn-sekundaer fm-btn-geraet-link' . $rcKlasse . '" href="' . FM\Ui\Layout::esc('loxone://ms?mac=' . $mac) . '">'
                . $externIcon . FM\Ui\Layout::esc(FM\Lang::t('ms.link_loxoneapp')) . '</a>' . "\n";
            echo '<a class="fm-btn fm-btn-sekundaer fm-btn-geraet-link' . $rcKlasse . '" href="' . FM\Ui\Layout::esc('loxoneconfig.document://connect/' . $mac) . '">'
                . $externIcon . FM\Ui\Layout::esc(FM\Lang::t('ms.link_loxoneconfig')) . '</a>' . "\n";
            echo $rcHinweis;
            echo '</div>' . "\n";
        }
    }
    echo '</div>' . "\n"; // .fm-card-titelzeile
    echo '<p>' . FM\Lang::t('common.zuletzt_gesehen') . ': ' . FM\Ui\Layout::esc(ms_alter_text($geraet['alter_s'])) . '</p>' . "\n";

    // Rueckmeldung von action.php (ueber den Sitzungs-Flash, FM\Ui\Layout::
    // flashLesen()) nach einer Meldungs-Aktion im Systemstatus-Reiter -
    // dasselbe Muster wie site.php's site_msg_banner().
    // FM\Ui\Meldungen::banner() kennt einen Code aus dem Projekt-Reiter
    // (projekt-custom.php/-checkout.php) nicht und liefert dann leeren Text
    // zurueck (siehe dortiges default:) - FM\Ui\Projekt::bannerCustom()
    // uebernimmt genau in diesem Fall.
    $banner = FM\Ui\Meldungen::banner($msg, $msgAnzahl);
    if ($banner['text'] === '') {
        $banner = FM\Ui\Projekt::bannerCustom($msg);
    }
    // "Backup erstellen" aus dem Reiter Backup (FM\Ui\Auftraege::backupErstellen()).
    if ($banner['text'] === '') {
        $banner = FM\Ui\Auftraege::banner($msg);
    }
    // Eine Stelle fuer Rueckmeldungen ueber der Reiterleiste (Entwurf
    // 2026-10-18, Punkt 7): das Ergebnis eines Seitenaufbaus steht hier, die
    // Reiter-Skripte legen ihre Meldungen per FMMeldungOben() dazu, fm.js
    // leert sie beim Reiterwechsel.
    echo '<div id="fm-meldung-oben" class="fm-meldung-oben">';
    if ($banner['text'] !== '') {
        echo '<div class="fm-banner ' . $banner['klasse'] . '">' . FM\Ui\Layout::esc($banner['text']) . '</div>';
    }
    echo '</div>' . "\n";

    echo '<div class="fm-tabs">' . "\n";
    foreach ($reiter as $key => $label) {
        $klasse = 'fm-tab' . ($key === $tab ? ' fm-tab-active' : '');
        echo '<button type="button" class="' . $klasse . '" data-tab="' . FM\Ui\Layout::esc($key) . '">'
            . FM\Ui\Layout::esc($label) . '</button>' . "\n";
    }
    echo '</div>' . "\n";

    // Freigabe-Popup und freigabe.js nur einmal je Seite und AUSSERHALB der
    // Reiter: Lag es im Reiter "Dashboards" (so seit E9 der
    // Serveroptimierung), oeffnete "Freigabe" im Reiter "Systemschema" ein
    // Popup in einem ausgeblendeten Reiter - unsichtbar (Sichtpruefung
    // 2026-10-31). VOR den Reitern, weil freigabe.js das Popup beim Laden
    // sucht und vor schema-liste.js stehen muss.
    $freigabeModalDa = false;
    if (FM\Rollen::darf($user, 'administrator')
        && ((isset($reiter['dashboards']) && $dashboardsErlaubt) || (isset($reiter['systemschema']) && $schemaErlaubt))) {
        require_once __DIR__ . '/../lib/Ui/FreigabeModal.php';
        echo FM\Ui\FreigabeModal::html($csrf);
        echo '<script src="assets/freigabe.js?v=' . FM\Ui\Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
        $freigabeModalDa = true;
    }
    foreach (array_keys($reiter) as $key) {
        // Passwort Tresor bringt sein eigenes Tabpanel mit (FM\Ui\VaultPanel).
        if ($key === 'tresor' && !($tresorSichtbar && FM\Rollen::darf($user, 'betrachter_backup'))) {
            echo '<div class="fm-tabpanel' . ($tab === 'tresor' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="tresor">'
                . FM\Ui\Layout::funktionHinweise($tresorSichtbar, FM\Rollen::darf($user, 'betrachter_backup'), 'betrachter_backup')
                . '</div>' . "\n";
            continue;
        }
        if ($key === 'tresor') {
            FM\Ui\VaultPanel::rendern(array('id' => $geraet['site_id']), $user, $csrf, $tab === 'tresor');
            continue;
        }
        // data-auto-reload bei Uebersicht (Live-Werte) UND Systemstatus
        // (dasselbe Muster wie site.php's Meldungen-Reiter) - die uebrigen
        // Panels sind (noch) leer oder haben eigene Formulare, die ein
        // automatisches Ersetzen zerstoeren wuerde.
        $autoReloadAttr = ($key === 'uebersicht' || $key === 'systemstatus') ? ' data-auto-reload="15"' : '';
        echo '<div class="fm-tabpanel' . ($tab === $key ? ' fm-tabpanel-active' : '') . '" data-tabpanel="'
            . FM\Ui\Layout::esc($key) . '"' . $autoReloadAttr . '>';
        if ($key === 'projekt' && !($projektErlaubt && FM\Rollen::darf($user, 'administrator'))) {
            echo FM\Ui\Layout::funktionHinweise($projektErlaubt, FM\Rollen::darf($user, 'administrator'), 'administrator');
        } elseif ($key === 'dokumentation' && !($dokuErlaubt && FM\Rollen::darf($user, 'betrachter_backup'))) {
            echo FM\Ui\Layout::funktionHinweise($dokuErlaubt, FM\Rollen::darf($user, 'betrachter_backup'), 'betrachter_backup');
        } elseif ($key === 'systemwerte' && !$chartsErlaubt && !$alarmeErlaubt) {
            // Der Reiter ist fuer "charts" UND "alarme" noetig und aktiv, sobald
            // EINE der beiden Funktionen lizenziert ist. Ohne beide: nur der
            // Hinweis. Mit nur "alarme" bleibt der Chart-Teil (die Auswahl) weg.
            echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'lizenz.nur_silver');
        } elseif ($key === 'uebersicht') {
            ms_uebersicht_rendern($geraet, $uebersicht, $freigabeAktiv);
        } elseif ($key === 'systemstatus') {
            // rueckseite=miniserver + msno: action.php leitet nach einer
            // Meldungs-Aktion hierher zurueck statt auf site.php (dessen
            // Vorgabe) - siehe FM\Ui\Meldungen::aktionFormular().
            FM\Ui\Meldungen::rendern(
                $meldungen, $geraet['site_id'], $geraeteNamen, $user, $csrf,
                array('seite' => 'miniserver', 'msno' => $geraet['msno'])
            );
        } elseif ($key === 'backup') {
            // Nutzerwunsch: "die gleiche Ansicht auch fuer den Miniserver,
            // nur nach dem Miniserver gefiltert" - dasselbe Muster wie
            // Systemstatus oben. "Backup erstellen" sichert hier nur dieses
            // eine Geraet und fuehrt ueber rueckseite=miniserver hierher
            // zurueck (action.php).
            $backupKnopf = array('knopf' => '', 'popup' => '');
            // Ein SmartFleet-Gateway sichert sich nicht selbst (kein
            // Datenspeicher, Zugangsdaten bleiben im Geraet) - der Reiter
            // zeigt die Liste wie beim LoxBerry, aber ohne "Backup erstellen".
            if (FM\Rollen::darf($user, 'administrator') && !esp_ist_gateway($geraet)) {
                $gMsno = (int)$geraet['msno'];
                $gName = isset($geraeteNamen[$gMsno]) ? (string)$geraeteNamen[$gMsno] : '';
                $backupKnopf = FM\Ui\Auftraege::backupErstellen((string)$geraet['site_id'], $csrf,
                    array($gMsno => $gMsno === 0 ? $gName : FM\Lang::t('auftrag.ziel_ms', $gName, $gMsno)), $gMsno);
            }
            $tAblage = isset($geraet['tresor_ablage']) && is_array($geraet['tresor_ablage']) ? $geraet['tresor_ablage'] : array();
            FM\Ui\Backups::rendern($backups, $geraeteNamen, $backupKnopf['knopf'], array(
                'site' => (string)$geraet['site_id'], 'ort' => isset($tAblage['ort']) ? (string)$tAblage['ort'] : '',
                'vorhanden' => !empty($tAblage['aktiv']), 'inhaber' => FM\Rollen::darf($user, 'inhaber'),
            ));
            echo $backupKnopf['popup'];
        } elseif ($key === 'projekt') {
            FM\Ui\Projekt::rendern($projekt, $geraet['site_id'], $geraet['msno'], $projektCustom, $user['rolle'], $csrf,
                isset($user['id']) && is_numeric($user['id']) ? (int)$user['id'] : 0, $projektEigeneErlaubt,
                isset($geraet['tresor_ablage']) ? $geraet['tresor_ablage'] : array());
            if (FM\Rollen::darf($user, 'administrator') && $projektEigeneErlaubt) {
                ms_projekt_custom_popups_rendern($geraet['site_id'], $geraet['msno'], $csrf);
            }
        } elseif ($key === 'dokumentation') {
            FM\Ui\Dokumentation::rendern($projekt, $dokuModell, $dokuPartnerName, $geraet['site_id'], $geraet['msno'], $dokuFehler,
                array_merge(isset($geraet['tresor_ablage']) ? $geraet['tresor_ablage'] : array(), array(
                    'zustand' => isset($projekt['ablage']) ? (string)$projekt['ablage'] : 'altbestand',
                    'siegel'  => isset($projekt['schluessel_tresor']) ? (string)$projekt['schluessel_tresor'] : '',
                    'inhaber' => FM\Rollen::darf($user, 'inhaber'),
                )));
        } elseif ($key === 'systemwerte' && $chartsErlaubt) {
            echo FM\Ui\ChartsAuswahl::rendern(
                (string)$geraet['site_id'], (int)$geraet['msno'], $csrf, FM\Rollen::darf($user, 'administrator'),
                FM\Rollen::darf($user, 'inhaber')
            );
        } elseif ($key === 'alarme' && !$alarmeErlaubt) {
            echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'lizenz.nur_silver');
        } elseif ($key === 'alarme') {
            require_once __DIR__ . '/../lib/Ui/AlarmReiter.php';
            echo FM\Ui\AlarmReiter::rendern(
                (string)$geraet['site_id'], (int)$geraet['msno'], $csrf, FM\Rollen::darf($user, 'administrator')
            );
        } elseif ($key === 'charts' && !$chartsErlaubt) {
            echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'lizenz.nur_silver');
        } elseif ($key === 'charts' && $chartsErlaubt) {
            require_once __DIR__ . '/../lib/Ui/ChartsView.php';
            echo FM\Ui\ChartsView::rendern(
                (string)$geraet['site_id'], (int)$geraet['msno'], $csrf, FM\Rollen::darf($user, 'administrator')
            );
        } elseif ($key === 'dashboards' && !$dashboardsErlaubt) {
            // Der Reiter steht auch ohne Lizenz in der Leiste - dann nur der
            // Hinweis, wie beim Passwort Tresor.
            echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'lizenz.nur_silver');
        } elseif ($key === 'dashboards') {
            require_once __DIR__ . '/../lib/Ui/DashboardListe.php';
            // (int) und nicht null: msno 0 (LoxBerry) ist eine echte
            // Geraeteebene, kein "kein Geraet".
            echo FM\Ui\DashboardListe::rendern(
                (string)$geraet['site_id'], (int)$geraet['msno'], $csrf, FM\Rollen::darf($user, 'administrator'), !$freigabeModalDa
            );
            $freigabeModalDa = $freigabeModalDa || FM\Rollen::darf($user, 'administrator');
        } elseif ($key === 'systemschema' && !$schemaErlaubt) {
            // lizenz.nicht_freigeschaltet und nicht lizenz.nur_silver: Die
            // Funktion "schema" gilt fuer alle vier Stufen, der Hinweis
            // erscheint nur bei einer alten oder unsignierten Matrix.
            echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'lizenz.nicht_freigeschaltet');
        } elseif ($key === 'systemschema') {
            require_once __DIR__ . '/../lib/Ui/SchemaListe.php';
            echo FM\Ui\SchemaListe::rendern(
                (string)$geraet['site_id'], (int)$geraet['msno'], $csrf, FM\Rollen::darf($user, 'administrator'), !$freigabeModalDa
            );
            $freigabeModalDa = $freigabeModalDa || FM\Rollen::darf($user, 'administrator');
        }
        echo '</div>' . "\n";
    }

    echo '</div>' . "\n"; // .fm-card

    // ECharts (server/ui/assets/, keine CDN-Bindung - dieselbe Unabhaengigkeit
    // wie bei Leaflet) - fuer Miniserver UND LoxBerry noetig, seit die
    // LoxBerry-Uebersicht seit 2026-09-18 ebenfalls Diagramme hat (CPU/RAM/
    // Load), siehe ms_uebersicht_loxberry_rendern(). Bis dahin stand hier
    // "nur fuer einen echten Miniserver" - das war die Ursache eines echten
    // Fundes: die Skript-Tags fehlten fuer den LoxBerry komplett, initCharts()
    // (fm.js) bricht ohne window.FMCharts still ab (kein Fehler, keine
    // Diagramme), der JSON-Datenblock war aber laengst korrekt gefuellt.
    // Die Werte selbst kommen aus dem JSON-Block in ms_uebersicht_miniserver_
    // rendern()/ms_uebersicht_loxberry_rendern() - initCharts() (fm.js) liest ihn.
    echo '<script src="assets/echarts-5.6.0.min.js?v=' . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n";
    echo '<script src="assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";

    // Nur ab Administrator eingebunden - unterhalb davon gibt es weder die
    // Tabelle noch die Popups, an die dieses Skript sich haengen koennte.
    if (FM\Rollen::darf($user, 'administrator') && $projektErlaubt && $projektEigeneErlaubt) {
        echo '<script src="assets/fm-projekt-custom.js?v=' . FM\Ui\Layout::assetVersion('fm-projekt-custom.js') . '" data-fm-neu-binden></script>' . "\n";
    }
    if ($tresorSichtbar && FM\Rollen::darf($user, 'betrachter_backup')) {
        FM\Ui\VaultPanel::skripte();
    }
    // Masterpasswort-Popup fuer verschluesselte Projektdateien (Reiter
    // Projekt und Dokumentation), auch ohne Lizenzfunktion 'tresor' - dort
    // dient der Tresor nur den Projektdateien. vault-krypto.js kommt mit
    // VaultPanel::skripte(), sonst hier.
    if ($projektErlaubt && FM\Rollen::darf($user, 'betrachter_backup')) {
        echo FM\Ui\TresorSchluessel::popup($csrf);
        echo FM\Ui\TresorSchluessel::skripte(!$tresorSichtbar);
    }
    if (!empty($geraet['geraete_update']['popup'])) {
        echo $geraet['geraete_update']['popup'];
    }
    if (!empty($geraet['fernwartung'])) {
        echo $geraet['fernwartung']['popup'];
        echo FM\Ui\FernwartungPopup::skripte();
    }

    echo FM\Ui\Layout::foot();
}

/**
 * Drei Popups fuer den Reiter "Projekt": Datei hochladen/einchecken (Drag&Drop
 * + Dateiauswahl, von fm-projekt-custom.js gesteuert), Umbenennen und Loeschen
 * (beide echte Formulare an projekt-custom.php). Alle drei liegen INNERHALB des Tabpanels -
 * initInhalt() (fm.js) baut es bei jedem automatischen Neuladen neu auf und
 * verdrahtet danach neu, siehe fm-projekt-custom.js::initProjektCustom().
 */
function ms_projekt_custom_popups_rendern(string $siteId, int $msno, string $csrf): void
{
    // Popup-Redesign (Variante "Mit Bezugsdatei"): Titel je Fall
    // (Hochladen/Einchecken, fm-projekt-custom.js schaltet um); beim
    // Einchecken oben die Karte der ausgecheckten Datei, darunter die grosse
    // Ablageflaeche, die beim Laden Dateiname und Balken zeigt. Hochladen
    // startet mit der Dateiwahl, deshalb kein Fussknopf.
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $inhalt = '<input type="hidden" id="fm-pcu-site" value="' . $esc($siteId) . '">'
        . '<input type="hidden" id="fm-pcu-msno" value="' . (string)$msno . '">'
        . '<input type="hidden" id="fm-pcu-checkin-fuer" value="">'
        . '<input type="hidden" id="fm-pcu-csrf" value="' . $esc($csrf) . '">' . "\n"
        . '<div class="fm-pc-bezug" id="fm-pcu-bezug" hidden>' . FM\Ui\Popup::icon('datei')
        . '<div><b data-pcu-bezug="name"></b><small><span data-pcu-bezug="wer"></span> <span data-pcu-bezug="zeit"></span></small></div></div>' . "\n"
        . '<div id="fm-pcu-dropzone" class="fm-dropzone fm-pc-ablage" tabindex="0">'
        . FM\Ui\Layout::iconUpload()
        . '<p>' . $esc(FM\Lang::t('ms.projekt_custom_upload_hinweis')) . '</p>'
        . '<input type="file" id="fm-pcu-datei" accept=".loxone,.LoxPlan,.LxPlan" hidden>'
        . '<button type="button" class="fm-btn fm-btn-sekundaer" id="fm-pcu-datei-knopf">' . $esc(FM\Lang::t('ms.projekt_custom_datei_waehlen')) . '</button>'
        . '<small>.loxone · .LoxPlan</small>'
        . '<b class="fm-pc-name" id="fm-pcu-name" hidden></b>'
        . '<div id="fm-pcu-fortschritt" class="fm-fortschritt" hidden><div class="fm-fortschritt-balken"></div></div>'
        . '</div>' . "\n";
    echo FM\Ui\Popup::karte('fm-projekt-custom-upload-modal', FM\Lang::t('ms.projekt_custom_hochladen'), $inhalt, '', array(
        'titelAttr' => ' id="fm-pcu-titel" data-titel-hochladen="' . $esc(FM\Lang::t('ms.projekt_custom_hochladen')) . '"'
            . ' data-titel-einchecken="' . $esc(FM\Lang::t('ms.projekt_custom_einchecken_titel')) . '"',
        'meldung' => FM\Ui\Popup::meldung(' id="fm-pcu-fehler"'),
    ));

    echo FM\Ui\Popup::formularKlein('fm-projekt-custom-umbenennen-modal', FM\Lang::t('ms.projekt_custom_bearbeiten'),
        array(
            array(FM\Lang::t('ms.projekt_custom_bearbeiten_name_feld'),
                '<input type="text" name="neuer_name" id="fm-pcr-name" maxlength="190" required data-pop-pflicht>', true),
            array(FM\Lang::t('ms.projekt_custom_bearbeiten_bemerkung_feld'),
                '<textarea name="bemerkung" id="fm-pcr-bemerkung" maxlength="2000" rows="3"></textarea>', false),
        ),
        FM\Lang::t('einstellungen.gemeinsam.speichern'), '',
        array(
            'formAttr' => ' method="post" action="projekt-custom.php" id="fm-pcr-form"',
            'versteckt' => '<input type="hidden" name="aktion" value="umbenennen">'
                . '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($siteId) . '">'
                . '<input type="hidden" name="msno" value="' . (string)$msno . '">'
                . '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">'
                . '<input type="hidden" name="id" id="fm-pcr-id" value="">',
            'submit' => 'fm-pcr-form',
            'geaendert' => true,
        ));

    // Loeschen-Popup: dieselbe Sicherheitsabfrage wie beim Miniserver
    // (site.php, fm-ms-loeschen-modal) und beim Standort (settings.php,
    // fm-standort-loeschen-modal) - Text kommt erst per JS (fm-projekt-
    // custom.js), das Formular selbst braucht nur die id.
    echo FM\Ui\Popup::loeschabfrage('fm-projekt-custom-loeschen-modal', array(
        'titel' => FM\Lang::t('ms.projekt_custom_loeschen_titel'),
        'frage' => FM\Lang::t('loeschen.frage_projekt'),
        'knopf' => FM\Lang::t('ms.projekt_custom_endgueltig_loeschen_knopf'),
        'form' => array('action' => 'projekt-custom.php', 'felder' =>
            '<input type="hidden" name="aktion" value="loeschen">'
            . '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($siteId) . '">'
            . '<input type="hidden" name="msno" value="' . (string)$msno . '">'
            . '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">'
            . '<input type="hidden" name="id" id="fm-pcl-id" value="">'),
    ));
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    // Loxone-Firmware-Hinweis (Spec 2026-10-30): Stand einmal je Seite.
    FM\Ui\Firmware::vorbereiten($pdo, $cfg);

    // Session zuerst - bevor irgendetwas gelesen wird.
    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    // Ergebniscode und "Mein Konto"-Flash teilen sich denselben
    // Sitzungs-Slot, EINMAL gelesen (FM\Ui\Layout::flashLesen()) - $msg
    // steht seit Nutzerwunsch nicht mehr in der Adresse (?msg=...). Vor der
    // Verzweigung gelesen, weil jeder der drei folgenden Zweige (404,
    // Detail, Liste) mit eigenem exit endet und sich denselben Flash teilt.
    $flash = FM\Ui\Layout::flashLesen($pdo);

    // Detail-Modus: site+msno beide gesetzt (Nutzerwunsch - ein Klick auf
    // einen Miniserver in der Liste unten oder auf eine Geraetezeile in
    // site.php fuehrt hierher). Ohne beide Parameter bleibt es bei der
    // Liste weiter unten - unveraendertes Verhalten fuer den bisherigen
    // Aufruf ohne Query-String.
    if (isset($_GET['site']) && isset($_GET['msno']) && is_numeric($_GET['msno'])) {
        $jetzt  = time();
        $geraet = ms_geraet_finden($pdo, (string)$_GET['site'], (int)$_GET['msno'], $jetzt);
        $tab    = isset($_GET['tab']) ? (string)$_GET['tab'] : 'uebersicht';

        // Rollen pro Standort (2026-09-17): derselbe Fehlercode wie ein
        // unbekannter Miniserver - kein eigener Code, der die Existenz des
        // Standorts verraten wuerde (dasselbe Prinzip wie in site.php).
        if ($geraet !== null && !FM\Rollen::darfAmStandort($user, (string)$geraet['site_id'], 'betrachter', $pdo)) {
            $geraet = null;
        }

        if ($geraet === null) {
            FM\Ui\Layout::nichtGefunden($pdo, $cfg, $user, 'ms', $flash['konto']);
        }

        $uebersicht = ms_uebersicht_daten($pdo, $geraet, $jetzt);

        // Reiter "Systemstatus" (Nutzerwunsch: "soll den gleichen
        // Systemstatus zeigen wie site.php ... nur nach dem Miniserver
        // gefiltert") - dieselbe Tabelle/Filterleiste/Sammelaktionen wie
        // site.php, aus FM\Ui\Meldungen::rendern() (dort auch von site.php
        // benutzt), nur mit Events::recentForMsno() statt recent(). Nur EIN
        // Eintrag in $geraeteNamen noetig - $meldungen ist bereits auf
        // dieses eine Geraet gefiltert.
        $meldungen = FM\Events::recentForMsno($pdo, $geraet['site_id'], $geraet['msno'], FM\Ui\Site::MELDUNGEN_LIMIT);
        $geraeteNamen = array($geraet['msno'] => $geraet['name']);

        // Reiter "Backup" (Nutzerwunsch: "die gleiche Ansicht auch fuer den
        // Miniserver, nur nach dem Miniserver gefiltert") - dasselbe Prinzip
        // wie eben bei Systemstatus: FM\Ui\Site::backupsForMsno() statt
        // backups(), unabhaengig von der Rolle geladen (die Sichtbarkeit
        // entscheidet erst ms_geraet_seite_rendern() ueber $reiter, genau
        // wie bei site.php's $daten['backups']).
        $backups = FM\Ui\Site::backupsForMsno($pdo, $geraet['site_id'], $geraet['msno']);
        $projekt = FM\Ui\Site::projektForMsno($pdo, $geraet['site_id'], $geraet['msno']);
        $projektCustom = FM\Ui\Site::projektCustomForMsno($pdo, $geraet['site_id'], $geraet['msno']);

        // Rollen pro Standort (2026-09-17): dieselbe Ueberlegung wie in
        // site.php - ms_geraet_seite_rendern() bleibt eine reine Funktion.
        // VOR der Dokumentations-Vorschau berechnet (Review-Fund, finale
        // Pruefrunde): modellFuerAnsicht() prueft die Sichtbarkeit selbst
        // anhand der Rolle - mit dem rohen, noch nicht standortkorrigierten
        // $user waere die Vorschau faelschlich leer, wenn die Pro-Standort-
        // Rolle hoeher ist als die veraltete globale Rolle.
        $userAmStandort = $user;
        $userAmStandort['rolle'] = FM\Rollen::rolleAmStandort($user, (string)$geraet['site_id'], $pdo);

        // Eingebettete Live-Vorschau im Reiter "Dokumentation" (Nutzerwunsch
        // 2026-09-15: "die html ansicht ... soll direkt angezeigt werden
        // beim aufruf der seite", kein separater Tab/Aufruf mehr). Best-
        // effort wie beim Cache selbst: ohne storage_dir bleibt die Vorschau
        // schlicht leer, statt die ganze Seite scheitern zu lassen -
        // dasselbe Prinzip wie beim Download-Endpunkt.
        $dokuModell = null;
        $dokuFehler = null;
        $dokuPartnerName = '';
        if (isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== '') {
            $dokuBs = new FM\BackupStore($cfg['storage_dir']);
            $dokuModell = FM\Ui\Dokumentation::modellFuerAnsicht($pdo, $dokuBs, $userAmStandort, $geraet['site_id'], $geraet['msno'], $dokuFehler);
            if ($dokuModell !== null) {
                $dokuPartnerName = FM\Ui\Dokumentation::partnername($pdo);
            }
        }

        $sid  = FM\Ui\Layout::sid();
        $csrf = FM\Ui\Layout::csrfToken($sid);
        $msg  = $flash['msg'];
        // Nur fuer die Sammelaktionen ausgewertet (Nutzerwunsch "Alle
        // quittieren"/"Alle loeschen") - dasselbe Muster wie site.php.
        $msgAnzahl = $flash['n'];
        // Dateiname fuer "... wurde hochgeladen" (projekt-custom-complete.php).
        FM\Ui\Projekt::$hochgeladenName = $flash['name'];

        // Rote Markierung auf den Verlaufs-Kacheln: dieselbe Abfrage wie bei
        // den uebrigen Uebersichten, hier auf die drei/vier Metrik-Schluessel
        // der Systemwerte-Kacheln gefiltert (Miniserver: cpu/temp/heap,
        // LoxBerry: cpu/temp/ram - siehe ms_uebersicht_verlauf_rendern()/
        // lb_uebersicht_verlauf_rendern()).
        $art = 'system';
        $aktivRoh = FM\ChartFreigabe::aktiveZiele($pdo, $geraet['site_id'], (int)$geraet['msno'], $art);
        $metrikSchluessel = $geraet['ist_loxberry'] ? array('cpu', 'temp', 'ram') : array('cpu', 'temp', 'heap');
        $freigabeAktiv = array();
        foreach ($metrikSchluessel as $mk) {
            $freigabeAktiv[$mk] = isset($aktivRoh[$geraet['msno'] . '|' . $mk]);
        }

        // Knopf "Fernwartung" auf der Seite des LoxBerry (dort, wo beim
        // Miniserver "In Loxone Config oeffnen" steht).
        // Updates der Geraete: verfuegbare Version, Button nur fuer Administratoren
        // Je Gateway (mehrere Gateways je Standort): Angaben, Auftraege und
        // Tunnel dieses Gateways, ueber seine Nummer.
        $geraet['geraete_update'] = $geraet['ist_loxberry']
            ? FM\Ui\GeraeteUpdateUi::fuerSeite($pdo, $user,
                (new FM\Store($pdo))->siteById((string)$geraet['site_id'], (string)$geraet['geraet_id']), $csrf, (int)$geraet['msno'])
            : null;
        // Ablage der Projektdateien (Spec 2026-10-20): Zustand der Zeile und
        // Tresor des Standorts fuer die Reiter Projekt und Dokumentation.
        if ($projekt !== null) {
            $projekt['ablage'] = isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) && $cfg['storage_dir'] !== ''
                ? FM\ProjektAblage::ablage(new FM\BackupStore($cfg['storage_dir']), (string)$geraet['site_id'], (int)$geraet['msno'], $projekt)
                : 'keine';
        }
        // Lizenzstufe einmal je Seite statt je Abfrage (je ein SELECT und
        // Cert::decode, Serveroptimierung M17).
        $stufeSeite = FM\Lizenz::stufeDesPartners($pdo);
        $geraet['tresor_ablage'] = array(
            'aktiv'  => FM\ProjektAblage::tresorAktiv($pdo, (string)$geraet['site_id']),
            // Einrichten geht mit 'tresor' oder, nur fuer Projektdateien, mit 'projekt'.
            'lizenz' => FM\Lizenz::hat($stufeSeite, 'tresor')
                || FM\Lizenz::hat($stufeSeite, 'projekt'),
            'ort'    => (string)$geraet['site_name'],
            'geraet' => (string)$geraet['name'],
        );
        $geraet['ms_tabs'] = FM\Ui\MsTabs::liste($pdo, (string)$geraet['site_id'], $jetzt);
        $geraet['fernwartung'] = $geraet['ist_loxberry']
            ? FM\Ui\FernwartungPopup::fuerSeite($pdo, $user, (string)$geraet['site_id'], $csrf, $jetzt, (int)$geraet['msno']) : null;
        ms_geraet_seite_rendern(
            $geraet, $uebersicht, $tab, $userAmStandort, $meldungen, $geraeteNamen, $csrf, $msg, $msgAnzahl,
            $flash['konto'], FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg),
            $backups, $projekt, $projektCustom, $dokuModell, $dokuPartnerName,
            FM\Lizenz::hat($stufeSeite, 'tresor'),
            FM\Lizenz::hat($stufeSeite, 'dokumentation'),
            FM\Lizenz::hat($stufeSeite, 'projekt'),
            FM\Chart::erlaubt($stufeSeite),
            FM\Lizenz::hat($stufeSeite, 'alarme'),
            FM\Lizenz::hat($stufeSeite, 'projekt_eigene'),
            FM\Ui\ElementBanner::html($pdo, $cfg, $user, $csrf),
            $freigabeAktiv,
            FM\Dashboard::erlaubt($stufeSeite),
            FM\Schema::erlaubt($stufeSeite),
            $dokuFehler
        );
        exit;
    }

    $now  = time();
    $rows = FM\Ui\Miniservers::rows($pdo, $now, FM\Rollen::standorteVon($user, $pdo));

    // Kartenpunkte VOR dem Filtern/Sortieren einsammeln - die Karte zeigt
    // immer ALLE Miniserver (wie index.php es fuer Standorte tut),
    // unabhaengig vom Zustandsfilter der Tabelle darunter. Anders als bei
    // der Standortkarte (Fleet::koordinaten(), gemittelt) traegt hier jede
    // Zeile schon ihre EIGENE Koordinate - ein Miniserver ohne bekannte
    // Position taucht schlicht nicht auf.
    $kartenPunkte = array();
    foreach ($rows as $r) {
        if ($r['lat'] === null || $r['lon'] === null) {
            continue;
        }
        $tooltip = '<strong>' . FM\Ui\Layout::esc($r['name']) . '</strong><br>'
            . FM\Lang::t('fleet.spalte_standort') . ': ' . FM\Ui\Layout::esc($r['site_name']) . '<br>'
            . FM\Lang::t('common.label_zustand') . ': ' . FM\Ui\Layout::esc(ms_zustand_label($r['zustand'])) . '<br>'
            . FM\Lang::t('ms.spalte_seriennummer') . ': ' . FM\Ui\Layout::esc($r['serial']) . '<br>'
            . FM\Lang::t('ms.spalte_firmware') . ': ' . FM\Ui\Firmware::html((string)$r['firmware']) . '<br>'
            . FM\Lang::t('ms.spalte_projekt') . ': ' . FM\Ui\Layout::esc($r['project']) . '<br>'
            . FM\Lang::t('common.zuletzt_gesehen') . ': ' . FM\Ui\Layout::esc(ms_alter_text($r['alter_s']));

        $kartenPunkte[] = array(
            'lat'     => $r['lat'],
            'lon'     => $r['lon'],
            'zustand' => $r['zustand'],
            // Kein eigener Reiter mehr fuer "diesen Miniserver zeigen" -
            // der Standard-Reiter ("Übersicht") listet inzwischen alle
            // Miniserver dieses Standorts, id reicht also allein.
            'href'    => 'site.php?' . http_build_query(array('id' => $r['site_id'])),
            'tooltip' => $tooltip,
        );
    }

    $zustandFilter = isset($_GET['zustand']) ? (string)$_GET['zustand'] : '';
    // Vorgabe: nach Standortname aufsteigend - siehe index.php fuer die
    // Begruendung, warum das an 'dir' haengt und nicht an 'sort'.
    $sortSpalte    = isset($_GET['sort']) ? (string)$_GET['sort'] : 'site_name';
    $sortRichtung  = isset($_GET['dir']) ? ((string)$_GET['dir'] === 'desc' ? 'desc' : 'asc') : 'asc';

    // Zusammenfassung ueber ALLE Miniserver, unabhaengig vom Filter - der
    // Zwei-Sekunden-Ueberblick, der Filter ist nur die Vertiefung.
    $zaehlung = array('ok' => 0, 'warn' => 0, 'error' => 0, 'info' => 0);
    foreach ($rows as $r) {
        $zaehlung[$r['zustand']]++;
    }

    $rows = FM\Ui\Miniservers::filtern($rows, $zustandFilter);
    $rows = FM\Ui\Miniservers::sortieren($rows, $sortSpalte, $sortRichtung);

    // Leaflet ist selbst mitgeliefert (server/ui/assets/leaflet-1.9.4.*),
    // keine CDN-Bindung - dieselbe Unabhaengigkeit wie beim Rest der
    // Oberflaeche. Die Kartenkacheln selbst kommen zwangslaeufig von
    // openstreetmap.org - das ist der Zweck dieser Karte, keine Ausnahme
    // von der Regel.
    $extraHead = '<link rel="stylesheet" href="assets/leaflet-1.9.4.css">' . "\n";
    echo FM\Ui\Layout::head(
        FM\Lang::t('nav.miniserver'), 'miniserver', $user, $extraHead, array(), true, $flash['konto'],
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg), false,
        FM\Ui\ElementBanner::html($pdo, $cfg, $user, FM\Ui\Layout::csrfToken(
            FM\Ui\Layout::sid()
        ))
    );

    // Die Karte steht IMMER, auch ganz ohne einen einzigen Miniserver mit
    // bekannter Position - dann als Weltkarte ohne PINs, siehe index.php
    // fuer dieselbe Begruendung.
    // data-static-block="karte": fm.js laesst dieses Element beim
    // automatischen Neuladen (planeAutoReload()) komplett unangetastet -
    // siehe dessen Kopfkommentar zu uebernehmeStatischeBloecke().
    echo '<div class="fm-card" data-static-block="karte">' . "\n";
    echo '<div id="fm-karte" class="fm-map"></div>' . "\n";
    // JSON_HEX_TAG: Standort- UND Miniservername sind fremde Eingabe und
    // duerfen kein "</script>" enthalten koennen - der HTML-Parser sucht
    // danach unabhaengig vom type-Attribut.
    echo '<script type="application/json" id="fm-karte-daten">'
        . json_encode($kartenPunkte, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . '</script>' . "\n";
    echo '</div>' . "\n";

    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc(FM\Lang::t('ms.uebersicht_titel')) . '</div>' . "\n";

    echo '<div class="fm-tile-grid">' . "\n";
    foreach (array('error' => 'common.zustand_error', 'warn' => 'common.zustand_warn', 'info' => 'common.zustand_info', 'ok' => 'common.zustand_ok') as $z => $schluessel) {
        echo '<div class="fm-tile fm-tile-' . $z . '">'
            . '<div class="fm-tile-head"><div class="fm-tile-label">' . FM\Ui\Layout::esc(FM\Lang::t($schluessel)) . '</div>'
            . '<span class="fm-tile-icon" aria-hidden="true">' . ms_tile_icon($z) . '</span></div>'
            . '<div class="fm-tile-value fm-num">' . (int)$zaehlung[$z] . '</div></div>' . "\n";
    }
    echo '</div>' . "\n";

    // fm-filter-zeile: ohne diese Klasse erbt das Label die 260px-Breite
    // von .fm-form-label-text (fuer die Formulare der Einstellungsseiten
    // gedacht) - bei einem kurzen Wort wie "Zustand" ein sehr grosser,
    // sichtbarer Leerraum vor dem Dropdown (Partner-Rueckmeldung
    // 2026-09-14). Dasselbe Muster wie die Filterzeilen in Backups/
    // Meldungen/Projekt (eigene Projektdateien).
    echo '<form method="get" action="miniserver.php" class="fm-form-row fm-filter-zeile">' . "\n";
    echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('common.label_zustand')) . '</span>' . "\n";
    echo '<span class="fm-form-control"><select name="zustand" onchange="this.form.submit()">' . "\n";
    echo '<option value=""' . ($zustandFilter === '' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('common.alle')) . '</option>' . "\n";
    foreach (FM\Ui\Miniservers::ZUSTAND_LISTE as $z) {
        $sel = ($zustandFilter === $z) ? ' selected' : '';
        echo '<option value="' . FM\Ui\Layout::esc($z) . '"' . $sel . '>'
            . FM\Ui\Layout::esc(ms_zustand_label($z)) . '</option>' . "\n";
    }
    echo '</select></span></label>' . "\n";
    echo '<input type="hidden" name="sort" value="' . FM\Ui\Layout::esc($sortSpalte) . '">' . "\n";
    echo '<input type="hidden" name="dir" value="' . FM\Ui\Layout::esc($sortRichtung) . '">' . "\n";
    echo '</form>' . "\n";

    // Eigener Bildlauf-Container (dasselbe Muster wie #fleet-tabelle in
    // index.php): diese Tabelle steht direkt in .fm-card, nicht in einem
    // Tabpanel mit eigenem overflow-x - ohne .fm-tabelle-wrap schoebe ein
    // Ueberlauf die ganze Seite seitlich statt nur die Tabelle.
    echo '<div class="fm-tabelle-wrap">' . "\n";
    echo '<table class="fm-table" id="miniserver-tabelle">' . "\n<thead><tr>\n";
    echo '<th>' . ms_sort_link('zustand', FM\Lang::t('common.label_zustand'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . ms_sort_link('name', FM\Lang::t('ms.spalte_miniserver'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-msno fm-num">' . ms_sort_link('msno', FM\Lang::t('site.spalte_ms_nummer'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . ms_sort_link('site_name', FM\Lang::t('fleet.spalte_standort'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-serial">' . ms_sort_link('serial', FM\Lang::t('ms.spalte_seriennummer'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-firmware">' . ms_sort_link('firmware', FM\Lang::t('ms.spalte_firmware'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th class="fm-col-projekt">' . ms_sort_link('project', FM\Lang::t('ms.spalte_projekt'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '<th>' . ms_sort_link('last_seen', FM\Lang::t('common.zuletzt_gesehen'), $sortSpalte, $sortRichtung, $zustandFilter) . '</th>' . "\n";
    echo '</tr></thead>' . "\n<tbody>\n";

    if (empty($rows)) {
        $schluessel = ($zustandFilter !== '') ? 'ms.keine_miniserver_gefiltert' : 'ms.keine_miniserver';
        echo '<tr><td colspan="8">' . FM\Ui\Layout::esc(FM\Lang::t($schluessel)) . '</td></tr>' . "\n";
    }

    foreach ($rows as $r) {
        echo ms_liste_zeile_html($r);
    }

    echo '</tbody></table>' . "\n";
    echo '</div>' . "\n"; // .fm-tabelle-wrap
    echo '</div>' . "\n"; // .fm-card

    // fm-karte.js ist dieselbe Datei wie auf index.php - siehe deren
    // Kopfkommentar, warum sie beiden Seiten dient, ohne den Unterschied
    // zwischen Standort und Miniserver selbst zu kennen, und warum fm.js
    // (nicht die Datei selbst) window.FMKarte.init() aufruft.
    echo '<script src="assets/leaflet-1.9.4.js"></script>' . "\n";
    echo '<script src="assets/fm-karte.js?v=' . FM\Ui\Layout::assetVersion('fm-karte.js') . '"></script>' . "\n";

    echo FM\Ui\Layout::foot();
    exit;
}
