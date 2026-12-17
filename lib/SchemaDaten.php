<?php
// Die Anzeigewerte der Elemente EINES Systemschemas.
//
// Diese Klasse rechnet NICHT selbst: Woher ein Chart-Wert kommt, wie die
// Einheit aufgeloest wird und wie weit die
// Historie reicht, steht in FM\DashboardDaten - und genau dort wird es
// gelesen. Eine zweite Fassung liefe mit der ersten geaenderten Regel
// auseinander (dieselbe Ueberlegung wie bei STALE_S zwischen Alarm und
// Uebersicht, und wie bei FM\Ui\Geraetebox).
//
// Was hier steht, ist die ANZEIGE: welcher Punkt einer Reihe der aktuelle
// ist, welche Einheit gilt, und ob statt der Zahl ein zugeordneter Text
// erscheint.
//
// Ausdruecklich NICHT hier: das Formatieren der Zahl. Dieses Projekt
// formatiert Zahlen im Browser (FMCharts.zahlLokal), weil die Formatierung
// an der Sprache des Betrachters haengt, nicht an der des Servers -
// dieselbe Regel wie beim Datum (Layout::zeit()/initLocalTime()).
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/DashboardDaten.php';
require_once __DIR__ . '/Schema.php';

final class SchemaDaten
{
    /**
     * Wie nah an 0 bzw. 1 ein Wert liegen muss, damit die Wertzuordnung
     * greift. Die Werte kommen als Gleitkommazahlen und entstehen teils aus
     * einer Mittelung - ein exakter Vergleich auf 0.0 verfehlte genau die
     * Faelle, um die es geht.
     */
    const TOLERANZ = 1e-9;

    /**
     * Der jüngste Messwert einer Reihenliste, wie DashboardDaten sie
     * liefert: [['name'=>…, 'rolle'=>…, 'daten'=>[[ms, wert], …]], …].
     *
     * Die Reihe mit der Rolle 'primaer' gewinnt - bei einer Kennzahl mit
     * Soll- und Istwert steht der Istwert nicht zwangslaeufig vorn. Ein
     * null-Punkt am Ende ist eine Luecke, kein Messwert, und wird
     * uebersprungen.
     */
    public static function letzterWert(array $reihen): ?float
    {
        $gewaehlt = null;
        foreach ($reihen as $r) {
            if (!is_array($r) || !isset($r['daten']) || !is_array($r['daten'])) {
                continue;
            }
            if ($gewaehlt === null) {
                $gewaehlt = $r;
            }
            if (isset($r['rolle']) && $r['rolle'] === 'primaer') {
                $gewaehlt = $r;
                break;
            }
        }
        if ($gewaehlt === null) {
            return null;
        }
        for ($i = count($gewaehlt['daten']) - 1; $i >= 0; $i--) {
            $p = $gewaehlt['daten'][$i];
            if (is_array($p) && isset($p[1]) && (is_int($p[1]) || is_float($p[1]))) {
                return (float)$p[1];
            }
        }
        return null;
    }

    /**
     * Was ein Element anzeigt: entweder einen zugeordneten Text ODER eine
     * Zahl mit Einheit.
     *
     * $einheitAufgeloest ist das Ergebnis von Chart::einheitWirksam() bzw.
     * die Einheit der Systemkennzahl - also die Einheit, die ohne
     * Ueberschreibung gaelte.
     *
     * Ohne Messwert greift KEINE Zuordnung: Sonst hiesse "nicht erreichbar"
     * dasselbe wie "geschlossen", und ein Ausfall saehe aus wie ein
     * Betriebszustand.
     *
     * Eine Zuordnung traegt keine Einheit - "Zu °C" waere Unsinn.
     *
     * @return array{text: ?string, wert: ?float, einheit: string}
     */
    public static function anzeige(array $element, $wert, string $einheitAufgeloest): array
    {
        // NULL heisst "keine Ueberschreibung", '' heisst "ausdruecklich
        // keine Einheit anzeigen" - derselbe Kniff wie fm_chart_sel.einheit.
        // Ein Sentinel-Wert in derselben Spalte waere der naheliegende Weg
        // und ist verworfen: jede Zeichenkette, die als Sperrwert dient,
        // kann jemand als Einheit eintippen.
        $eigene  = array_key_exists('einheit', $element) ? $element['einheit'] : null;
        $einheit = ($eigene === null) ? $einheitAufgeloest : (string)$eigene;

        $zahl = (is_int($wert) || is_float($wert)) ? (float)$wert : null;
        if ($zahl === null) {
            return array('text' => null, 'wert' => null, 'einheit' => $einheit);
        }

        $zu0 = array_key_exists('zu_0', $element) ? $element['zu_0'] : null;
        $zu1 = array_key_exists('zu_1', $element) ? $element['zu_1'] : null;
        if ($zu0 !== null && abs($zahl) <= self::TOLERANZ) {
            return array('text' => (string)Schema::zuordnungText((string)$zu0), 'wert' => null, 'einheit' => '');
        }
        if ($zu1 !== null && abs($zahl - 1.0) <= self::TOLERANZ) {
            return array('text' => (string)Schema::zuordnungText((string)$zu1), 'wert' => null, 'einheit' => '');
        }
        return array('text' => null, 'wert' => $zahl, 'einheit' => $einheit);
    }

    /**
     * Der Schaltzustand eines Messwerts fuer das Symbol je Zustand: 0 oder
     * 1 mit derselben Toleranz wie die Wertzuordnung, sonst null. Ohne
     * Messwert ebenfalls null - dann gilt das Standardsymbol, nie das fuer
     * 0, sonst saehe "nicht erreichbar" aus wie "geschlossen".
     *
     * Unabhaengig von zu_0/zu_1: Ein Element kann das Symbol wechseln und
     * trotzdem die Zahl zeigen.
     */
    public static function zustand($wert): ?int
    {
        if (!is_int($wert) && !is_float($wert)) {
            return null;
        }
        $z = (float)$wert;
        if (abs($z) <= self::TOLERANZ) {
            return 0;
        }
        if (abs($z - 1.0) <= self::TOLERANZ) {
            return 1;
        }
        return null;
    }

    /**
     * Baut aus einem Element die kachelfoermige Struktur, die
     * DashboardDaten::eine() erwartet. x/y/w/h sind dort Pflichtfelder und
     * stehen hier als Platzhalter - die echten Prozentwerte des Elements
     * gehen einen anderen Weg (sie stehen im Markup, nicht in den Daten).
     */
    private static function alsKachel(array $e): array
    {
        return array(
            'id' => (string)$e['id'], 'art' => (string)$e['art'], 'msno' => (int)$e['msno'],
            'ziel' => (string)$e['ziel'], 'stufe' => (string)$e['stufe'],
            'zoom' => isset($e['zoom']) ? $e['zoom'] : null,
            'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1,
        );
    }

    /**
     * Der volle Eintrag EINES Elements, einschliesslich der Reihen - das
     * braucht das Verlaufs-Popup. Die Flaeche selbst bekommt ihn nie: 200
     * Elemente mal einer vollen Historie waeren ein Vielfaches dessen, was
     * eine Anzeige braucht, die eine Zahl zeigt.
     *
     * @return array|null null, wenn das Element gar keine Datenquelle hat.
     */
    public static function eineVoll(
        PDO $pdo, array $schema, array $element, int $now, array $cfg
    ): ?array {
        if (!in_array($element['art'], Schema::DATEN_ARTEN, true)) {
            return null;
        }
        $geraete = DashboardDaten::geraete($pdo, (string)$schema['site_id']);
        $cache   = array();
        return DashboardDaten::eine(
            $pdo, self::alsKachel($element), (string)$schema['site_id'], $now, $cfg,
            $geraete, $cache, Chart::HISTORIE_MAX_EINZEL
        );
    }

    /**
     * Der Anzeigestand ALLER Elemente, in der Reihenfolge der Eingabe.
     *
     * Die Arten ohne Datenquelle (text, weblink, schemalink, dashlink,
     * form) laufen gar nicht erst durch DashboardDaten - sie haben nichts
     * abzufragen, und ein Durchlauf kostete je Element eine Geraetesuche.
     *
     * @return array<int,array{id:string,art:string,status:string,label:string,
     *                         text:?string,wert:?float,einheit:string,
     *                         zustand:?int}>
     */
    public static function alle(
        PDO $pdo, array $schema, array $elemente, int $now, array $cfg
    ): array {
        $geraete = null;
        // EIN Zwischenspeicher fuer die ganze Flaeche - siehe
        // DashboardDaten::gemerkt().
        $cache = array();
        $out   = array();
        foreach ($elemente as $e) {
            $basis = array(
                'id' => (string)$e['id'], 'art' => (string)$e['art'],
                'status' => 'ok', 'label' => '', 'geraet' => '',
                'text' => null, 'wert' => null, 'einheit' => '',
                'zustand' => null,
            );
            if (!in_array($e['art'], Schema::DATEN_ARTEN, true)) {
                $out[] = $basis;
                continue;
            }
            if ($geraete === null) {
                $geraete = DashboardDaten::geraete($pdo, (string)$schema['site_id']);
            }
            $k = self::alsKachel($e);
            // Die Flaeche zeigt nur den letzten Wert: Bei 200 Elementen je
            // Minute die ganze Aufbewahrung zu lesen, waere umsonst - und was
            // aelter ist als ein Tag, gilt hier nicht als aktuell.
            if ($k['stufe'] !== 'grob' && $k['zoom'] !== 'stunden_6') {
                $k['zoom'] = 'stunden_24';
            }
            $d = DashboardDaten::eine(
                $pdo, $k, (string)$schema['site_id'], $now, $cfg,
                $geraete, $cache
            );
            $basis['status'] = isset($d['status']) ? (string)$d['status'] : 'fehlt';
            $basis['label']  = isset($d['label']) ? (string)$d['label'] : '';
            $basis['geraet'] = isset($d['geraet']) ? (string)$d['geraet'] : '';
            if ($basis['status'] === 'ok') {
                $wert = self::letzterWert(isset($d['reihen']) && is_array($d['reihen']) ? $d['reihen'] : array());
                $an   = self::anzeige($e, $wert, isset($d['einheit']) ? (string)$d['einheit'] : '');
                $basis['text']    = $an['text'];
                $basis['wert']    = $an['wert'];
                $basis['einheit'] = $an['einheit'];
                // Nur der Systemwert hat Symbole je Zustand (Schema::
                // iconFelderGueltig) - beim Geraetewert gaebe es nichts, was
                // der Zustand umschalten koennte.
                $basis['zustand'] = ($e['art'] === 'wert') ? self::zustand($wert) : null;
            } else {
                // Auch ohne Messwert gilt die eigene Einheit des Elements -
                // sonst wechselte die Beschriftung, sobald eine Quelle
                // einmal nicht antwortet.
                $an = self::anzeige($e, null, '');
                $basis['einheit'] = $an['einheit'];
            }
            $out[] = $basis;
        }
        return $out;
    }
}
