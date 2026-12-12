<?php
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Lizenz.php';

/**
 * Ein Zufalls-Link je Chart (chart.php-Wert oder systemchart.php-Systemkennzahl),
 * ueber share.php erreichbar. Siehe
 * docs/superpowers/specs/2026-09-22-chart-freigabe-design.md.
 */
final class ChartFreigabe
{
    /** Katalogschluessel -> Sekunden. Der Zoomausschnitt wird IMMER ueber
     * diesen Schluessel gespeichert, nie als Zahl aus einem Request - siehe
     * Ui\Site::stummDauer() fuer dasselbe Muster bei der Alarm-Stummschaltung. */
    const ZOOM_KATALOG = array(
        'stunden_6'  => 6 * 3600,
        'stunden_24' => 24 * 3600,
        'tage_2'     => 2 * 86400,
        'tage_7'     => 7 * 86400,
        'tage_30'    => 30 * 86400,
    );

    const STUFEN = array('fein', 'grob');

    /** Katalogschluessel -> Sekunden, wie ZOOM_KATALOG. NULL (kein
     * Schluessel) bedeutet "unbegrenzt", der Vorgabewert (Nutzerwunsch). */
    const GUELTIG_KATALOG = array(
        'stunde_1' => 3600,
        'tag_1'    => 86400,
        'woche_1'  => 7 * 86400,
        'monat_1'  => 30 * 86400,
    );

    /**
     * Die Darstellung, mit der share.php den Link oeffnet (Nutzerwunsch
     * 2026-09-27). Ein Katalog wie ZOOM_KATALOG und GUELTIG_KATALOG, aus
     * demselben Grund: Der Wert kommt aus einem Request, und was nicht in
     * diesem Katalog steht, wird nie gespeichert.
     *
     * Die Schluessel sind bewusst NICHT die CSS-Klasse ('fm-dark'): Was im
     * Markup daraus wird, entscheidet share.php. Zwei Werte, keine dritte
     * Wahl "wie beim Betrachter" - share.php hat keinen Umschalter, ein
     * Betrachter koennte eine geerbte Einstellung also nicht korrigieren.
     */
    const THEMES = array('hell', 'dunkel');

    /**
     * Und die Vorgabe ist 'hell' - nicht, weil hell schoener waere, sondern
     * weil share.php bis zum 2026-09-27 immer hell war. Jede bereits
     * verteilte Freigabe sieht damit unveraendert aus.
     */
    const THEME_STANDARD = 'hell';

    /**
     * Fuehrendes Zeichen jedes Tokens (siehe speichern()) - der Typ dessen,
     * was geteilt wird. share.php verzweigt anhand dieses einen Zeichens,
     * BEVOR es ueberhaupt diese Klasse befragt; ein weiterer Typ braucht
     * dafuer nur einen weiteren Fall dort, keine Aenderung am URL-Format.
     * 'c' ist ein einzelnes Chart, 'd' ein Dashboard, 's' ein Systemschema.
     */
    const TYP_CHART  = 'c';
    const TYP_DASH   = 'd';
    const TYP_SCHEMA = 's';

    /**
     * TYP bleibt als 'c' bestehen: bestehende Aufrufer (chart.php,
     * systemchart.php, t_135) benutzen sie, und ein Token, das schon verteilt
     * ist, darf sich nicht aendern.
     */
    const TYP = self::TYP_CHART;

    /**
     * Welche art welches Typzeichen bekommt - zugleich die Liste der
     * erlaubten art-Werte. Eine unbekannte art wirft, wie bisher.
     */
    const TYPEN = array(
        'wert' => self::TYP_CHART, 'system' => self::TYP_CHART,
        'dash' => self::TYP_DASH, 'schema' => self::TYP_SCHEMA,
    );

    /** Matrix-Merkmal fuer Freigabelinks (seit 2026-10-01 ab Silver). */
    const LIZENZ_FEATURE = 'freigaben';

    /**
     * Darf diese Stufe Freigabelinks anlegen, aendern und ausliefern?
     * Loeschen bleibt immer erlaubt - ein Link aus der Zeit vor einer
     * Rueckstufung soll sich entfernen lassen.
     */
    public static function erlaubt(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): bool
    {
        return Lizenz::hat($tier, self::LIZENZ_FEATURE, $pfad, $signer);
    }

    /**
     * Kanonischer Ziel-Schluessel innerhalb (site_id, msno, art).
     * art='wert': $a=block_uuid, $b=out_name. art='system': $a=metrik, $b=''.
     * art='dash': $a=Dashboard-id, $b='' - das Ziel IST die id, nichts wird
     * angehaengt (ein Dashboard traegt seine Geraete in den Kacheln).
     * art='schema': genauso, $a=Schema-id - ein Systemschema traegt seine
     * Geraete ebenfalls in den Elementen.
     * "|" trennt sonst, weil es in keinem der Bestandteile vorkommt
     * (UUID-Format bzw. Schluessel-Bezeichner ohne Sonderzeichen).
     */
    public static function ziel(string $art, string $a, string $b = ''): string
    {
        if ($art === 'system' || $art === 'dash' || $art === 'schema') {
            return $a;
        }
        return $a . '|' . $b;
    }

    public static function finden(PDO $pdo, string $siteId, int $msno, string $art, string $ziel): ?array
    {
        $st = $pdo->prepare(
            'SELECT * FROM fm_chart_freigabe WHERE site_id = ? AND msno = ? AND art = ? AND ziel = ?'
        );
        $st->execute(array($siteId, $msno, $art, $ziel));
        $row = $st->fetch();
        return $row ? self::normalisieren($row) : null;
    }

    public static function findenPerToken(PDO $pdo, string $token): ?array
    {
        $st = $pdo->prepare('SELECT * FROM fm_chart_freigabe WHERE token = ?');
        $st->execute(array($token));
        $row = $st->fetch();
        return $row ? self::normalisieren($row) : null;
    }

    private static function normalisieren(array $row): array
    {
        return array(
            'id' => (string)$row['id'], 'site_id' => (string)$row['site_id'], 'msno' => (int)$row['msno'],
            'art' => (string)$row['art'], 'ziel' => (string)$row['ziel'], 'token' => (string)$row['token'],
            'login_pflicht' => ((int)$row['login_pflicht']) === 1, 'stufe' => (string)$row['stufe'],
            'zoom' => $row['zoom'] !== null ? (string)$row['zoom'] : null,
            'gueltig_dauer' => isset($row['gueltig_dauer']) && $row['gueltig_dauer'] !== null ? (string)$row['gueltig_dauer'] : null,
            'ablauf_at' => isset($row['ablauf_at']) && $row['ablauf_at'] !== null ? (int)$row['ablauf_at'] : null,
            // Die Spalte ist NOT NULL DEFAULT 'hell', kann also nur fehlen,
            // wenn Migration 051 noch nicht gelaufen ist (Bestandsinstallation
            // vor dem Oeffnen von ui/settings.php). Dann gilt die Vorgabe -
            // dasselbe Verhalten wie vor der Aenderung, statt eines
            // PHP-Abbruchs auf einer oeffentlich erreichbaren Seite.
            'theme' => isset($row['theme']) && $row['theme'] !== null ? (string)$row['theme'] : self::THEME_STANDARD,
            'created_at' => (int)$row['created_at'], 'updated_at' => (int)$row['updated_at'],
        );
    }

    /**
     * Legt eine Freigabe an oder aktualisiert eine bestehende - das TOKEN
     * bleibt beim Aktualisieren unveraendert (Global Constraints). Wirft bei
     * ungueltigem $art/$stufe/$zoom/$gueltigDauer eine InvalidArgumentException -
     * der Aufrufer (FreigabeApi) validiert davor bereits gegen den Katalog,
     * das ist die zweite, harte Absicherung direkt am Datenmodell.
     *
     * $gueltigDauer (Nutzerwunsch, Nachtrag 2026-09-23) ist ein Schluessel aus
     * GUELTIG_KATALOG oder null ("unbegrenzt", die Vorgabe). ablauf_at wird
     * HIER aus "jetzt + Dauer" berechnet und gespeichert - anders als zoom
     * (das beim ANZEIGEN relativ zu "jetzt" bleibt) muss eine Ablauffrist ab
     * dem Speicherzeitpunkt feststehen, sonst verschoebe sie sich bei jedem
     * Bearbeiten der UEBRIGEN Felder mit. Jeder speichern()-Aufruf setzt die
     * Frist deshalb bewusst NEU (kein Vererben eines alten ablauf_at) - wie
     * jedes andere Feld dieser Zeile gilt "was zuletzt gespeichert wurde".
     */
    public static function speichern(
        PDO $pdo, string $siteId, int $msno, string $art, string $ziel,
        bool $loginPflicht, string $stufe, ?string $zoom, ?int $userId, int $now, ?string $gueltigDauer = null,
        string $theme = self::THEME_STANDARD
    ): array {
        if (!in_array($theme, self::THEMES, true)) {
            throw new \InvalidArgumentException('ungueltiges theme: ' . $theme);
        }
        if (!isset(self::TYPEN[$art])) {
            throw new \InvalidArgumentException('ungueltiger art-Wert: ' . $art);
        }
        if (!in_array($stufe, self::STUFEN, true)) {
            throw new \InvalidArgumentException('ungueltige stufe: ' . $stufe);
        }
        if ($zoom !== null && !array_key_exists($zoom, self::ZOOM_KATALOG)) {
            throw new \InvalidArgumentException('ungueltiger zoom-Schluessel: ' . $zoom);
        }
        if ($gueltigDauer !== null && !array_key_exists($gueltigDauer, self::GUELTIG_KATALOG)) {
            throw new \InvalidArgumentException('ungueltiger gueltig_dauer-Schluessel: ' . $gueltigDauer);
        }
        $ablaufAt = $gueltigDauer !== null ? $now + self::GUELTIG_KATALOG[$gueltigDauer] : null;

        $bestehend = self::finden($pdo, $siteId, $msno, $art, $ziel);
        if ($bestehend !== null) {
            $pdo->prepare(
                'UPDATE fm_chart_freigabe SET login_pflicht = ?, stufe = ?, zoom = ?, '
                . 'gueltig_dauer = ?, ablauf_at = ?, theme = ?, updated_at = ? WHERE id = ?'
            )->execute(array($loginPflicht ? 1 : 0, $stufe, $zoom, $gueltigDauer, $ablaufAt, $theme, $now, $bestehend['id']));
            $neu = self::finden($pdo, $siteId, $msno, $art, $ziel);
            return $neu !== null ? $neu : $bestehend;
        }

        $id    = 'freigabe:' . bin2hex(random_bytes(8));
        $token = self::TYPEN[$art] . bin2hex(random_bytes(24));
        $pdo->prepare(
            'INSERT INTO fm_chart_freigabe '
            . '(id, site_id, msno, art, ziel, token, login_pflicht, stufe, zoom, gueltig_dauer, ablauf_at, theme, created_at, updated_at, created_by) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute(array(
            $id, $siteId, $msno, $art, $ziel, $token, $loginPflicht ? 1 : 0, $stufe, $zoom,
            $gueltigDauer, $ablaufAt, $theme, $now, $now, $userId,
        ));
        $neu = self::finden($pdo, $siteId, $msno, $art, $ziel);
        return $neu !== null ? $neu : array(
            'id' => $id, 'site_id' => $siteId, 'msno' => $msno, 'art' => $art, 'ziel' => $ziel, 'token' => $token,
            'login_pflicht' => $loginPflicht, 'stufe' => $stufe, 'zoom' => $zoom,
            'gueltig_dauer' => $gueltigDauer, 'ablauf_at' => $ablaufAt, 'theme' => $theme,
            'created_at' => $now, 'updated_at' => $now,
        );
    }

    public static function loeschen(PDO $pdo, string $siteId, int $msno, string $art, string $ziel): bool
    {
        $st = $pdo->prepare('DELETE FROM fm_chart_freigabe WHERE site_id = ? AND msno = ? AND art = ? AND ziel = ?');
        $st->execute(array($siteId, $msno, $art, $ziel));
        return $st->rowCount() > 0;
    }

    /**
     * Welche art-Werte "Alle Freigaben loeschen" auf welcher Seite erfasst
     * (Nutzervorgabe 2026-11-04): nur die Freigaben der Seite, auf der der
     * Button steht. Der Reiter Charts zeigt nur Bausteinwerte ('wert');
     * Systemkennzahlen ('system') werden in der Uebersicht freigegeben und
     * gehoeren nicht dazu.
     */
    const BEREICHE = array(
        'charts' => array('wert'),
        'dash'   => array('dash'),
        'schema' => array('schema'),
    );

    /** " AND art IN (?, ...)" fuer die art-Werte eines Bereichs. */
    private static function artBedingung(string $bereich, array &$params): string
    {
        if (!isset(self::BEREICHE[$bereich])) {
            throw new \InvalidArgumentException('unbekannter Bereich: ' . $bereich);
        }
        foreach (self::BEREICHE[$bereich] as $art) {
            $params[] = $art;
        }
        return ' AND art IN (' . implode(', ', array_fill(0, count(self::BEREICHE[$bereich]), '?')) . ')';
    }

    /**
     * Die Freigaben genau dieser Dashboards bzw. Systemschemata - "Alle
     * Freigaben loeschen" in deren Listen. Ein Dashboard traegt immer msno 0,
     * auch eines an einem Miniserver; abgegrenzt wird deshalb ueber die ids,
     * die die Liste zeigt, nicht ueber msno. Gibt die Anzahl zurueck.
     */
    public static function alleLoeschenFuerZiele(PDO $pdo, string $siteId, string $bereich, array $ziele): int
    {
        $ziele = array_values(array_unique(array_filter($ziele, 'is_string')));
        if ($ziele === array()) {
            return 0;
        }
        $params = array($siteId);
        $sql = 'DELETE FROM fm_chart_freigabe WHERE site_id = ?' . self::artBedingung($bereich, $params)
            . ' AND ziel IN (' . implode(', ', array_fill(0, count($ziele), '?')) . ')';
        $st = $pdo->prepare($sql);
        $st->execute(array_merge($params, $ziele));
        return $st->rowCount();
    }

    /** Gibt die Anzahl geloeschter Zeilen zurueck (fuer die Audit-Meldung). */
    public static function alleLoeschenFuerStandort(PDO $pdo, string $siteId, string $bereich): int
    {
        $params = array($siteId);
        $st = $pdo->prepare('DELETE FROM fm_chart_freigabe WHERE site_id = ?' . self::artBedingung($bereich, $params));
        $st->execute($params);
        return $st->rowCount();
    }

    /**
     * Wie alleLoeschenFuerStandort(), aber auf EINEN Miniserver eingeschraenkt -
     * "Alle Freigaben loeschen" auf der Charts-Uebersicht eines einzelnen
     * Miniservers (Nutzerwunsch) soll nicht die Freigaben anderer Miniserver
     * desselben Standorts mitreissen.
     */
    public static function alleLoeschenFuerMiniserver(PDO $pdo, string $siteId, int $msno, string $bereich): int
    {
        $params = array($siteId, $msno);
        $st = $pdo->prepare('DELETE FROM fm_chart_freigabe WHERE site_id = ? AND msno = ?' . self::artBedingung($bereich, $params));
        $st->execute($params);
        return $st->rowCount();
    }

    /**
     * Existiert eine Freigabe des Bereichs (site-weit bei $msno=null, sonst
     * nur dieser Miniserver)? Fuer die Sichtbarkeit des Buttons "Alle
     * Freigaben loeschen" - derselbe Bereich, den er loescht.
     */
    public static function gibtEsFreigaben(PDO $pdo, string $siteId, ?int $msno, string $bereich): bool
    {
        $sql = 'SELECT 1 FROM fm_chart_freigabe WHERE site_id = ?';
        $params = array($siteId);
        if ($msno !== null) {
            $sql .= ' AND msno = ?';
            $params[] = $msno;
        }
        $sql .= self::artBedingung($bereich, $params) . ' LIMIT 1';
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetch() !== false;
    }

    /**
     * Loescht alle abgelaufenen Freigaben (ablauf_at gesetzt und erreicht) -
     * server- statt clientweit, EINE Anweisung. Kein Cron auf Shared
     * Hosting verfuegbar (siehe CLAUDE.md), deshalb kein eigener Zeitgeber:
     * die Bereinigung haengt sich stattdessen an ohnehin haeufige,
     * bereits vorhandene Seitenaufrufe (share.php selbst, der Reiter
     * "Charts") - dasselbe traege, "beim naechsten Kontakt"-Muster wie
     * FM\Notzugang::ausloesen()s Marker-Aufraeumen. Gibt die Anzahl
     * geloeschter Zeilen zurueck (fuer Tests/Diagnose, nicht protokolliert -
     * das ist kein Partner-ausgeloestes Ereignis fuer fm_audit).
     */
    public static function abgelaufeneLoeschen(PDO $pdo, int $now): int
    {
        $st = $pdo->prepare('DELETE FROM fm_chart_freigabe WHERE ablauf_at IS NOT NULL AND ablauf_at <= ?');
        $st->execute(array($now));
        return $st->rowCount();
    }

    /**
     * Menge aktiver Freigaben als Set von "msno|ziel" -> true. Composite-
     * Schluessel bewusst IMMER msno-praefigiert (auch wenn $msno gesetzt
     * ist) - dieselbe Rueckgabeform fuer den site-weiten Aufruf (msno=null,
     * Reiter "Charts" in der Standort-Ansicht) UND den miniserver-
     * spezifischen Aufruf (Verlaufs-Kacheln), der Aufrufer muss also nicht
     * zwischen zwei Formen unterscheiden.
     */
    public static function aktiveZiele(PDO $pdo, string $siteId, ?int $msno, string $art): array
    {
        $sql = 'SELECT msno, ziel FROM fm_chart_freigabe WHERE site_id = ? AND art = ?';
        $params = array($siteId, $art);
        if ($msno !== null) {
            $sql .= ' AND msno = ?';
            $params[] = $msno;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $aus = array();
        foreach ($st->fetchAll() as $r) {
            $aus[(int)$r['msno'] . '|' . (string)$r['ziel']] = true;
        }
        return $aus;
    }
}
