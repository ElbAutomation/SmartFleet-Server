<?php
// Standort-Detail: die Reiter fuer einen einzelnen Standort, plus die
// Aktionen, die einen Auftrag fuer den Agenten einreihen (siehe action.php).
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG: kein Autoloader - jede hier benutzte Klasse wird explizit
// geladen (siehe login.php, an dieser Stelle sind in Subsystem 3 schon
// zwei Fatal Errors entstanden).
foreach (array('Config', 'Db', 'Auth', 'Session', 'SecurityConfig', 'Store', 'Metrics', 'Events', 'Rollen', 'BackupStore', 'Storage', 'B64', 'Ed', 'Audit', 'Vault', 'Dashboard', 'Schema') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Firmware.php';
require_once __DIR__ . '/../lib/Ui/Popup.php';
require_once __DIR__ . '/../lib/Ui/Loeschfolgen.php';
require_once __DIR__ . '/../lib/Ui/Site.php';
require_once __DIR__ . '/../lib/Ui/Fleet.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Ui/Meldungen.php';
require_once __DIR__ . '/../lib/Ui/Backups.php';
require_once __DIR__ . '/../lib/Ui/Auftraege.php';
require_once __DIR__ . '/../lib/Ui/VaultApi.php';
require_once __DIR__ . '/../lib/Fernwartung.php';
require_once __DIR__ . '/../lib/Ui/Gateways.php';
require_once __DIR__ . '/../lib/Nummern.php';
require_once __DIR__ . '/../lib/Ui/VaultPanel.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';
require_once __DIR__ . '/../lib/Ui/ChartsAuswahl.php';
require_once __DIR__ . '/../lib/Lang.php';

// Kein "use" - siehe login.php: alle oeffentlichen Skripte schreiben die
// Klassen voll qualifiziert, damit es an jeder Stelle gleich aussieht.

/**
 * Formatiert eine Sekundenzahl menschenlesbar - identische Logik wie
 * fleet_alter_text() in index.php, hier unter eigenem Namen, weil beide
 * Skripte unabhaengig voneinander geladen werden (kein gemeinsamer Ort ohne
 * Autoloader ausser Layout, und das ist keine Formatierungsklasse).
 */
function site_alter_text(?int $sekunden): string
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
 * Liest den in desired.backup.cron gespeicherten Cron-String fuer die
 * Formularanzeige zurueck in Uhrzeit + Wochentage - die Umkehrung von
 * backup_zeitplan_wochentagfeld()/dem Zusammenbau in
 * backup_zeitplan_entscheiden() (action.php). Nur ein Cron-String, den DIESES
 * Formular selbst so haette erzeugen koennen (Minute/Stunde als feste Zahl,
 * Tag/Monat als '*', Wochentag als '*' oder eine reine Kommaliste 0-6), wird
 * verstanden - alles andere (von Hand editiert, ein Stern mit Schritt, ein
 * Bereich) liefert 'aktiv' => false: ein Formular, das eine ihm unbekannte
 * Form still verfaelscht anzeigen wuerde, waere schlimmer als eines, das
 * ehrlich "nicht gesetzt" zeigt und beim naechsten Speichern erst dann
 * ueberschreibt, wenn der Partner es dort auch wirklich einschaltet.
 *
 * @return array{aktiv: bool, uhrzeit: string, wochentage: array<string,bool>}
 */
function site_zeitplan_parse(?string $cron): array
{
    $leer = array('aktiv' => false, 'uhrzeit' => '', 'wochentage' => array());
    if ($cron === null || $cron === '') {
        return $leer;
    }
    $teile = preg_split('/\s+/', trim($cron));
    if ($teile === false || count($teile) !== 5) {
        return $leer;
    }
    list($min, $std, $tag, $mon, $wtag) = $teile;
    if (!ctype_digit($min) || (int)$min > 59 || !ctype_digit($std) || (int)$std > 23) {
        return $leer;
    }
    if ($tag !== '*' || $mon !== '*') {
        return $leer;
    }

    $namenNachZahl = array(0 => 'sun', 1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat');
    $wochentage = array();
    if ($wtag !== '*') {
        foreach (explode(',', $wtag) as $w) {
            if (!ctype_digit($w) || !isset($namenNachZahl[(int)$w])) {
                return $leer;
            }
            $wochentage[$namenNachZahl[(int)$w]] = true;
        }
    }

    return array(
        'aktiv'      => true,
        'uhrzeit'    => sprintf('%02d:%02d', (int)$std, (int)$min),
        'wochentage' => $wochentage,
    );
}

/**
 * Bytes-Grenzwert in ein Zahl/Einheit-Paar fuers Vorbelegen des
 * MB/GB-Formulars zurueckrechnen - die Umkehrung der Umrechnung in
 * storage_entscheiden() (action.php). Ohne Grenze (null) ein leeres Feld
 * mit GB als Vorgabe-Einheit.
 *
 * @return array{0: string, 1: string}
 */
function site_storage_vorbelegung(?int $limitBytes): array
{
    if ($limitBytes === null || $limitBytes <= 0) {
        return array('', 'GB');
    }
    $gb = 1024 * 1024 * 1024;
    $mb = 1024 * 1024;
    if ($limitBytes % $gb === 0) {
        return array((string)((int)($limitBytes / $gb)), 'GB');
    }
    return array((string)round($limitBytes / $mb, 3), 'MB');
}

/**
 * Alles, was UNTER dem Speicherplatz-Formelement steht, in dieser
 * Reihenfolge (Nutzerwunsch): optional der "leer lassen"-Hilfetext, dann
 * der Prozentbalken (Farbe nach Schwelle, FM\Storage::WARN_FREI_PROZENT/
 * ERROR_FREI_PROZENT), dann der Belegt-Text. Ohne Grenze entfaellt der
 * Balken - "Prozent frei" ist ohne Nenner nicht definiert -, der Text
 * meldet dann nur die belegte Groesse. Eigene Funktion statt inline an
 * zwei Stellen (Formular UND schreibgeschuetzte Anzeige), damit beide
 * garantiert denselben Aufbau zeigen; $mitLeerHinweis ist nur im Formular
 * wahr - die schreibgeschuetzte Anzeige hat kein Eingabefeld, auf das sich
 * "leer lassen" beziehen koennte.
 */
function site_storage_unterhalb_html(int $belegt, ?int $limitBytes, bool $mitLeerHinweis): string
{
    $html = '';
    if ($mitLeerHinweis) {
        $html .= '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.speicher_leer_hinweis')) . '</span>' . "\n";
    }
    if ($limitBytes === null || $limitBytes <= 0) {
        $html .= '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t(
            'site.speicher_belegt_unbegrenzt', FM\Ui\Layout::groesse($belegt)
        )) . '</span>' . "\n";
        return $html;
    }
    $prozent = min(100.0, max(0.0, ($belegt / $limitBytes) * 100.0));
    $klasse = 'fm-meter-bar';
    if ($prozent >= (100.0 - FM\Storage::ERROR_FREI_PROZENT)) {
        $klasse .= ' fm-meter-danger';
    } elseif ($prozent >= (100.0 - FM\Storage::WARN_FREI_PROZENT)) {
        $klasse .= ' fm-meter-warn';
    }
    $html .= '<div class="fm-meter"><div class="' . $klasse . '" style="width:'
        . FM\Ui\Layout::esc(sprintf('%.1f', $prozent)) . '%"></div></div>' . "\n";
    $html .= '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t(
        'site.speicher_balken_text', FM\Ui\Layout::groesse($belegt), FM\Ui\Layout::groesse($limitBytes)
    )) . '</span>' . "\n";
    return $html;
}

/**
 * Badge-CSS-Klasse und Beschriftung je Miniserver-Zustand - dieselbe
 * Zuordnung wie in miniserver.php (ms_badge_klasse()/ms_zustand_label()).
 * Nicht ausgelagert: eine einzelne triviale Funktion pro Seite haelt beide
 * unabhaengig lesbar (Vorbild: miniserver.php-Kopfkommentar dazu). Ein
 * eigener Name (site_ms_*) statt FM\Ui\Meldungen::sevBadgeKlasse(), weil dort DIESELBEN
 * drei Woerter (error/warn/info) etwas anderes bedeuten und deshalb anders
 * eingefaerbt werden: eine Meldung der Schwere 'info' ist unauffaellig und
 * bekommt Gruen (fm-badge-ok), ein Miniserver im Zustand 'info' ("noch nie
 * gesehen") bleibt neutral Grau (fm-badge-off) - kein Befund, aber auch kein
 * "alles gut".
 */
function site_ms_badge_klasse(string $zustand): string
{
    switch ($zustand) {
        case 'ok':
            return 'fm-badge-ok';
        case 'warn':
            return 'fm-badge-warn';
        case 'error':
            return 'fm-badge-error';
        default:
            return 'fm-badge-off';
    }
}

function site_ms_zustand_label(string $zustand): string
{
    switch ($zustand) {
        case 'ok':
            return FM\Lang::t('common.zustand_ok');
        case 'warn':
            return FM\Lang::t('common.zustand_warn');
        case 'error':
            return FM\Lang::t('common.zustand_error');
        default:
            return FM\Lang::t('common.zustand_info');
    }
}

/** Symbol je Zustand fuer die Kennzahl-Kacheln - siehe index.php/miniserver.php. */
function site_ms_tile_icon(string $zustand): string
{
    switch ($zustand) {
        case 'ok':
            return '&#10003;'; // Haekchen
        case 'warn':
            return '!';
        case 'error':
            return '&#10005;'; // Kreuz
        default:
            return 'i'; // Info
    }
}

/**
 * Tooltip-Text fuer das Zustands-Abzeichen EINES Geraets (LoxBerry oder
 * Miniserver) in der Geraete-Tabelle der Uebersicht - Nutzerwunsch, dasselbe
 * Verhalten wie auf index.php beim Hover ueber "Fehler"/"Warnung"
 * (fleet_gruende_tooltip()), nur je Geraet statt je Standort.
 *
 * $alterS/$reachable werden UNABHAENGIG vom uebergebenen (bereits mit einer
 * offenen Meldung verschlechterten, siehe Miniservers::schlechterer())
 * $zustand ausgewertet: ein Geraet kann verbindungsseitig "ok" sein und
 * trotzdem als "Fehler" angezeigt werden, nur weil eine offene
 * Fehlermeldung vorliegt - in dem Fall waere ein aus $zustand
 * zurueckgerechneter Verbindungsgrund falsch.
 *
 * $zustand === 'info' (kein last_seen) hat in Miniservers::zustand()
 * Vorrang vor jeder Verbindungspruefung - bleibt es nach schlechterer()
 * dabei, gab es auch keine offene Meldung, die etwas hinzuzufuegen haette.
 */
function site_ms_gruende_tooltip(string $zustand, ?int $alterS, bool $reachable, int $fehlerN, int $warnN): string
{
    if ($zustand === 'ok') {
        return '';
    }
    if ($zustand === 'info') {
        return FM\Lang::t('site.grund_info');
    }
    $texte = array();
    if ($alterS !== null && $alterS > FM\Ui\Fleet::STALE_S) {
        $texte[] = FM\Lang::t('site.grund_heartbeat');
    } elseif (!$reachable) {
        $texte[] = FM\Lang::t('site.grund_nicht_erreichbar');
    }
    if ($fehlerN > 0) {
        $texte[] = FM\Lang::tAnzahl('fleet.grund_fehler', (int)$fehlerN);
    }
    if ($warnN > 0) {
        $texte[] = FM\Lang::tAnzahl('fleet.grund_warn_meldung', (int)$warnN);
    }
    return implode("\n", $texte);
}

/**
 * Verbindungszustand fuer die Systemstatus-Kachel der Uebersicht - EIGENE,
 * dreistufige Einteilung (Nutzerwunsch), enger gefasst als
 * Miniservers::zustand() (die kennt nur zwei Schwellen: aktuell/veraltet).
 * Hier zusaetzlich eine "Verbindung verzoegert"-Zwischenstufe zwischen
 * "gerade eben gesehen" und "seit ueber 15 Minuten still" - ein einzelner
 * verpasster Poll (bis zu zwei Minuten) ist noch kein Befund, aber ab da
 * bis zur harten Stille-Schwelle (Fleet::STALE_S, dieselbe wie ueberall
 * sonst in der Oberflaeche) ist es auch noch kein Fehler, sondern eine
 * Vorwarnung.
 *
 * @return array{klasse:string,text:string}
 */
function site_verbindung_zustand(?int $alterS): array
{
    // Kein last_seen (ein Standort, der sich angemeldet, aber noch nie
    // gepollt hat) zaehlt hier wie Offline - fuer den Partner ist "noch nie
    // gemeldet" aus Sicht der Erreichbarkeit dasselbe wie "gerade nicht
    // erreichbar", ganz gleich aus welchem Grund.
    if ($alterS === null || $alterS > FM\Ui\Fleet::STALE_S) {
        return array('klasse' => 'error', 'text' => FM\Lang::t('site.verbindung_offline'));
    }
    if ($alterS <= FM\Ui\Fleet::VERZOEGERT_S) {
        return array('klasse' => 'ok', 'text' => FM\Lang::t('site.verbindung_ok'));
    }
    return array('klasse' => 'warn', 'text' => FM\Lang::t('site.verbindung_verzoegert'));
}

/** Symbol je Verbindungszustand - dieselben Zeichen wie die Kennzahl-Kacheln. */
function site_verbindung_icon(string $klasse): string
{
    switch ($klasse) {
        case 'ok':
            return '&#10003;'; // Haekchen
        case 'warn':
            return '!';
        default:
            return '&#10005;'; // Kreuz
    }
}

/**
 * Rueckmeldung von action.php (ueber den Sitzungs-Flash, FM\Ui\Layout::
 * flashLesen()) in Bannertext und -klasse.
 *
 * Alles rund um eine Meldungs-Aktion (Quittieren/Loeschen, samt der
 * generischen Codes csrf/standort/sitzung/berechtigung/unvollstaendig, die
 * ebenso von anderen Aktionen ausgeloest werden) kommt seit miniserver.php's
 * gefiltertem Systemstatus-Reiter aus FM\Ui\Meldungen::banner() - EINE
 * Quelle fuer beide Seiten, sonst koennten site.php und miniserver.php beim
 * naechsten Textwunsch auseinanderlaufen. Nur was Meldungen::banner() nicht
 * kennt (leerer Text zurueckgibt), faellt auf den Rest dieser Funktion
 * zurueck.
 */
function site_msg_banner(string $code, int $anzahl = 0): array
{
    $banner = FM\Ui\Meldungen::banner($code, $anzahl);
    if ($banner['text'] !== '') {
        return $banner;
    }
    // Auftraege (ok/typ/geplant/miniserver) - gemeinsam mit miniserver.php.
    $banner = FM\Ui\Auftraege::banner($code);
    if ($banner['text'] !== '') {
        return $banner;
    }
    switch ($code) {
        // Subsystem 6: Stummschalten. Ein eigener Text, weil "Auftrag
        // eingereiht" hier falsch waere - es entsteht kein Auftrag.
        case 'stumm_an':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_stumm_an'));
        case 'stumm_aus':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_stumm_aus'));
        case 'dauer':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_dauer'));
        case 'challenge':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_challenge'));
        // Retention (Nutzerwunsch 2026-09-06, Reiter "Einstellungen").
        case 'retention_gespeichert':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_retention_gespeichert'));
        case 'meldungen_retention_gespeichert':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_meldungen_retention_gespeichert'));
        case 'retention_ungueltig':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_retention_ungueltig'));
        case 'retention_reihenfolge':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_retention_reihenfolge'));
        case 'retention_zu_lang':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_retention_zu_lang', FM\Metrics::RETENTION_MAX_TAGE));
        case 'chart_grenzen_gespeichert':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_chart_grenzen_gespeichert'));
        case 'chart_grenzen_ungueltig':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_chart_grenzen_ungueltig', FM\Chart::MAX_TAGE));
        case 'storage_gespeichert':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_storage_gespeichert'));
        case 'storage_ungueltig':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_storage_ungueltig'));
        case 'gesperrt':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_gesperrt'));
        case 'backup_zeitplan_gespeichert':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_zeitplan_gespeichert'));
        case 'zeitplan_ungueltig':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('site.msg_zeitplan_ungueltig'));
        // Miniserver-Verwaltung (Reiter "Einstellungen").
        case 'miniserver_umbenannt':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_miniserver_umbenannt'));
        case 'miniserver_geloescht':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_miniserver_geloescht'));
        // Mehrere Gateways je Standort: Gateway umbenennen und entfernen
        // (Reiter "Einstellungen", Tabelle "Vorhandene Gateways").
        case 'gateway_umbenannt':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_gateway_umbenannt'));
        case 'gateway_entfernt':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('site.msg_gateway_entfernt'));
        case 'letztes_geraet':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('ms.gateway_letztes'));
        default:
            return array('klasse' => '', 'text' => '');
    }
}

/**
 * Abschnitt "Grenzen der Systemwerte" im Reiter Einstellungen (Nutzerwunsch
 * 2026-12-17, Variante A). Im Feld steht nur die EIGENE Grenze des Standorts,
 * die geerbte allein als Platzhalter: Stuende der wirksame Wert im Feld,
 * machte ein Klick auf Speichern aus der Vorgabe eine feste Standortgrenze,
 * die spaeteren Aenderungen der Vorgabe nicht mehr folgt.
 *
 * $g: vorgabe und eigene (je Feld aus FM\Chart::FELDER), wirksam (dazu gesperrt).
 */
function site_chart_grenzen_html(?array $g, string $siteId, string $csrf, bool $istInhaber): string
{
    if ($g === null) {
        return '';
    }
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $felder = array('max_werte' => 'chart.grenze_max', 'detail_tage' => 'chart.grenze_detail', 'stunden_tage' => 'chart.grenze_stunden');
    $gesperrt = !empty($g['wirksam']['gesperrt']);
    $h = '<hr>' . "\n" . '<h3>' . $esc(FM\Lang::t('site.h3_chart_grenzen')) . '</h3>' . "\n";
    if ($gesperrt) {
        $h .= '<p class="fm-form-help">' . $esc(FM\Lang::t('site.retention_gesperrt_hinweis')) . '</p>' . "\n";
    }
    if ($gesperrt || !$istInhaber) {
        $h .= '<p>' . $esc(FM\Lang::t('site.chart_grenzen_hinweis')) . '</p>' . "\n"
            . '<table class="fm-table"><thead><tr><th>' . $esc(FM\Lang::t('site.chart_grenzen_spalte')) . '</th><th>'
            . $esc(FM\Lang::t('site.chart_grenzen_spalte_wert')) . '</th></tr></thead><tbody>' . "\n";
        foreach ($felder as $f => $text) {
            $h .= '<tr><td>' . $esc(FM\Lang::t($text)) . '</td><td>' . (int)$g['wirksam'][$f] . '</td></tr>' . "\n";
        }
        $h .= '</tbody></table>' . "\n";
        if (!$gesperrt) {
            $h .= '<p class="fm-form-help fm-hinweis-abstand">' . $esc(FM\Lang::t('site.chart_grenzen_nur_inhaber')) . '</p>' . "\n";
        }
        return $h;
    }
    $h .= '<p>' . $esc(FM\Lang::t('site.chart_grenzen_hinweis') . ' ' . FM\Lang::t('site.chart_grenzen_hinweis_leer')) . '</p>' . "\n"
        . '<form method="post" action="action.php" class="fm-form-row">' . "\n"
        . '<input type="hidden" name="aktion" value="chart_grenzen_speichern">' . "\n"
        . '<input type="hidden" name="site" value="' . $esc($siteId) . '">' . "\n"
        . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">' . "\n";
    foreach ($felder as $f => $text) {
        $max = $f === 'max_werte' ? FM\Chart::MAX_WERTE_OBERGRENZE : FM\Chart::MAX_TAGE;
        $h .= '<label class="fm-form-label"><span class="fm-form-label-text">' . $esc(FM\Lang::t($text)) . '</span>'
            . '<span class="fm-form-control"><input type="number" class="fm-input-tage" name="' . $f . '" min="1" max="' . $max
            . '" value="' . (isset($g['eigene'][$f]) ? (int)$g['eigene'][$f] : '') . '" placeholder="' . (int)$g['vorgabe'][$f]
            . '"></span></label>' . "\n";
    }
    return $h . '<button type="submit" class="fm-btn" data-speichern>' . $esc(FM\Lang::t('kopf.speichern')) . '</button>' . "\n"
        . '<button type="submit" name="chart_vorgabe" value="1" class="fm-btn fm-btn-sekundaer" formnovalidate data-speichern>'
        . $esc(FM\Lang::t('chart.grenze_vorgabe')) . '</button>' . "\n"
        . '</form>' . "\n";
}

/**
 * Popup "Alarme stummschalten" (Vorlage C, 440 px) im Reiter
 * Alarmmanagement. Oben die Hinweiszeile mit der Folge (keine Alarm-Mails,
 * in der Uebersicht bleibt der Standort sichtbar), bei laufender
 * Stummschaltung ihr Ende, dann die Dauer aus FM\Ui\Site::STUMM_DAUERN.
 * "Aufheben" schickt ein eigenes Formular mit stumm=aus ab - nur, wenn es
 * etwas aufzuheben gibt.
 */
function site_stumm_popup(string $siteId, string $csrf, int $stummBis): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $versteckt = '<input type="hidden" name="site" value="' . $esc($siteId) . '">'
        . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">';
    $optionen = '';
    foreach (array_keys(FM\Ui\Site::STUMM_DAUERN) as $schluessel) {
        if ($schluessel === 'aus') {
            continue;
        }
        $optionen .= '<option value="' . $esc((string)$schluessel) . '"' . ($schluessel === '24h' ? ' selected' : '') . '>'
            . $esc(FM\Lang::t('alarm.stumm_dauer_' . $schluessel)) . '</option>';
    }
    $inhalt = '<div class="fm-banner fm-banner-info fm-pop-hinweis"><span>' . $esc(FM\Lang::t('alarm.stumm_hinweis')) . '</span></div>' . "\n";
    if ($stummBis > 0) {
        $inhalt .= FM\Ui\Popup::wertliste(array(array(FM\Lang::t('alarm.stumm_zurzeit'),
            FM\Lang::t('alarm.stumm_bis', FM\Ui\Layout::zeit($stummBis)))), ' style="max-width: none"') . "\n";
    }
    $inhalt .= '<form class="fm-pop-felder" method="post" action="action.php" id="fm-stumm-form">' . $versteckt
        . '<label class="fm-pop-feld-oben"><span>' . $esc(FM\Lang::t('alarm.stumm_fuer')) . '</span>'
        . '<select name="stumm">' . $optionen . '</select></label></form>' . "\n";
    $knoepfe = array('<button type="submit" form="fm-stumm-form" class="fm-btn">' . FM\Ui\Auftraege::iconStumm()
        . '<span>' . $esc(FM\Lang::t('alarm.stumm_knopf')) . '</span></button>');
    if ($stummBis > 0) {
        $inhalt .= '<form method="post" action="action.php" id="fm-stumm-aus-form" hidden>' . $versteckt
            . '<input type="hidden" name="stumm" value="aus"></form>' . "\n";
        $knoepfe[] = '<button type="submit" form="fm-stumm-aus-form" class="fm-btn fm-btn-danger">'
            . $esc(FM\Lang::t('alarm.stumm_aufheben')) . '</button>';
    }
    return FM\Ui\Popup::karte('fm-stumm-modal', FM\Lang::t('alarm.stumm_titel'), $inhalt,
        FM\Ui\Popup::fuss(...$knoepfe), array('breite' => 'klein', 'untertitel' => ''));
}

/**
 * Passwort Tresor im neuen Tab (?tab=tresor&fenster=1): nur die Box ab der
 * Ueberschrift, weder Kopfzeile mit Menue noch Breadcrumb, Standort-Titel oder
 * Reiterleiste. Der Zustand kommt per postMessage vom oeffnenden Tab (vault-ui.js).
 */
function site_tresor_fenster_rendern(array $daten, array $user, string $csrf, bool $remoteSupportAktiv, ?array $securityCfg): void
{
    $site = $daten['site'];
    echo FM\Ui\Layout::head(
        FM\Lang::t('site.seite_titel', $site['name']), 'fleet', $user, '', array(), false, null,
        $remoteSupportAktiv, $securityCfg, true
    );
    echo '<div class="fm-card">' . "\n";
    FM\Ui\VaultPanel::rendern($site, $user, $csrf, true);
    echo '</div>' . "\n";
    FM\Ui\VaultPanel::skripte();
    echo FM\Ui\Layout::foot();
}

/**
 * Rendert den vollstaendigen Inhalt der Standort-Detailseite (alle
 * Reiter plus die Aktionen-Schaltflaechen) fuer einen bereits geladenen
 * Datensatz aus Site::daten().
 *
 * Reine Ausgabefunktion: kein Datenbankzugriff, kein header()/exit - anders
 * als der HTTP-Hauptteil unten laesst sie sich deshalb direkt aufrufen und
 * mit ob_start()/ob_get_clean() abfangen (Review-Punkt 7: ein Test kann so
 * belegen, dass ein Standortname mit spitzen Klammern oder ein
 * Meldungstext mit HTML tatsaechlich maskiert in der Ausgabe landet - nicht
 * nur, dass Site::daten() den rohen Wert unveraendert durchreicht).
 */
/**
 * Tabelle "Vorhandene Gateways" im Reiter Einstellungen (Nutzerwunsch
 * 2026-10-07), aufgebaut wie "Vorhandene Miniserver": Bearbeiten (Anzeigename)
 * ab Administrator, Loeschen (= Gateway entfernen) nur Inhaber. Das letzte
 * Gateway eines Standorts laesst sich nicht entfernen - der Button ist dann
 * gesperrt und verweist im Tooltip auf "Standort loeschen".
 *
 * @param array $gateways Zeilen aus FM\Ui\Gateways::zeilen()
 */
function site_gateways_verwaltung_html(array $gateways, string $siteId, string $csrf, array $user): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $darfBearbeiten = FM\Rollen::darf($user, 'administrator');
    $darfLoeschen   = FM\Rollen::darf($user, 'inhaber');
    $letztes        = count($gateways) <= 1;
    $aria = array('b' => $esc(FM\Lang::t('einstellungen.gemeinsam.bearbeiten')), 'l' => $esc(FM\Lang::t('einstellungen.gemeinsam.loeschen')));

    $h = '<h3 class="fm-tabellen-titel fm-gateways-kopf">' . $esc(FM\Lang::t('site.h3_gateway_verwaltung')) . '</h3>' . "\n";
    // Suche erst ab mehr als fuenf Gateways (Entwurf 2026-10-18, Punkt 10):
    // bei ein, zwei Gateways waere die Leiste hoeher als die Tabelle.
    if (count($gateways) > 5) {
        $h .= '<div class="fm-filter-block" data-filter-target="gw-verwaltung-tabelle">' . "\n"
            . '<div class="fm-form-row fm-filter-suche-zeile">' . "\n"
            . '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">' . $esc(FM\Lang::t('site.filter_suche')) . '</span>'
            . '<span class="fm-form-control"><input type="search" data-filter="suche" placeholder="'
            . $esc(FM\Lang::t('site.gw_verwaltung_suche_platzhalter')) . '"></span></label>' . "\n"
            . '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . $esc(FM\Lang::t('site.filter_suche_zuruecksetzen')) . '" title="' . $esc(FM\Lang::t('site.filter_suche_zuruecksetzen')) . '">'
            . FM\Ui\Layout::iconZuruecksetzen() . '</button>' . "\n"
            . '</div>' . "\n" . '</div>' . "\n";
    }
    $h .= '<table class="fm-table" id="gw-verwaltung-tabelle"><thead><tr>'
        . '<th class="fm-col-geraet">' . $esc(FM\Lang::t('site.spalte_gateway')) . '</th>'
        . '<th class="fm-col-typ">' . $esc(FM\Lang::t('site.spalte_typ')) . '</th>'
        . '<th class="fm-col-serial">' . $esc(FM\Lang::t('ms.spalte_seriennummer')) . '</th>'
        . '<th class="fm-col-firmware">' . $esc(FM\Lang::t('ms.spalte_version')) . '</th>'
        . '<th class="fm-num">' . $esc(FM\Lang::t('site.spalte_miniserver_anzahl')) . '</th>'
        . '<th class="fm-col-zuletzt">' . $esc(FM\Lang::t('common.zuletzt_gesehen')) . '</th>'
        . ($darfBearbeiten || $darfLoeschen ? '<th data-nosort>' . $esc(FM\Lang::t('einstellungen.gemeinsam.aktionen')) . '</th>' : '')
        . '</tr></thead><tbody>' . "\n";
    foreach ($gateways as $gw) {
        $typ = FM\Lang::t($gw['typ'] === 'esp32' ? 'common.geraetetyp_gateway' : 'common.geraetetyp_loxberry');
        $serial = FM\Ui\Gateways::seriennummer((string)$gw['typ'], (string)$gw['serial']);
        $version = (string)$gw['version'] !== '' ? (string)$gw['version'] : '-';
        $nameSync = isset($gw['name_sync']) && $gw['name_sync'] !== '' ? (string)$gw['name_sync'] : (string)$gw['name'];
        $h .= '<tr data-zustand="' . $esc((string)$gw['zustand']) . '">'
            . '<td class="fm-col-geraet">' . $esc((string)$gw['name']) . '</td>'
            . '<td class="fm-col-typ">' . $esc($typ) . '</td>'
            . '<td class="fm-col-serial">' . $esc($serial) . '</td>'
            . '<td class="fm-col-firmware">' . $esc($version) . '</td>'
            . '<td class="fm-num">' . (int)$gw['miniserver'] . '</td>'
            . '<td class="fm-col-zuletzt">' . $esc(site_alter_text($gw['alter_s'])) . '</td>';
        if ($darfBearbeiten || $darfLoeschen) {
            $h .= '<td>';
            if ($darfBearbeiten) {
                $h .= '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-gw-bearbeiten'
                    . ' data-gw-msno="' . (int)$gw['msno'] . '" data-gw-name="' . $esc((string)$gw['name']) . '"'
                    . ' data-gw-name-sync="' . $esc($nameSync) . '" data-gw-typ="' . $esc($typ) . '"'
                    . ' data-gw-serial="' . $esc($serial) . '" data-gw-version="' . $esc($version) . '"'
                    . ' aria-label="' . $aria['b'] . '" title="' . $aria['b'] . '">' . FM\Ui\Layout::iconEdit() . '</button>' . "\n";
            }
            if ($darfLoeschen) {
                $titel = $letztes ? $esc(FM\Lang::t('ms.gateway_letztes')) : $aria['l'];
                $h .= '<button type="button" class="fm-btn-icon-aktion fm-btn-loeschen" data-gw-loeschen'
                    . ($letztes ? ' disabled' : '')
                    . ' data-gw-msno="' . (int)$gw['msno'] . '" data-gw-name="' . $esc((string)$gw['name']) . '"'
                    . ' aria-label="' . $titel . '" title="' . $titel . '">' . FM\Ui\Layout::iconTrash() . '</button>' . "\n";
            }
            $h .= '</td>';
        }
        $h .= '</tr>' . "\n";
    }
    $h .= '</tbody></table>' . "\n";

    $felder = '<input type="hidden" name="site" value="' . $esc($siteId) . '">'
        . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">';
    if ($darfBearbeiten) {
        // Wie das Popup "Miniserver bearbeiten": Abschnitt Anzeige mit dem
        // Anzeigenamen (der Pfeil setzt den gemeldeten Namen ein, ohne
        // abzuschicken), Abschnitt Gateway mit den gemeldeten Angaben.
        $inhalt = '<form id="fm-gw-form" method="post" action="action.php" class="fm-form-row">' . "\n"
            . '<input type="hidden" name="aktion" value="gateway_umbenennen">' . $felder
            . '<input type="hidden" name="msno" id="fm-gw-msno" value="">' . "\n"
            . '<div class="fm-pop-reiter-inhalt">'
            . FM\Ui\Popup::abschnitt(FM\Lang::t('site.ms_abschnitt_anzeige'), FM\Ui\Popup::icon('server'))
            . FM\Ui\Popup::zeile(FM\Lang::t('site.ms_anzeigename'), '<span class="fm-pop-kombi">'
                . '<input type="text" name="name" id="fm-gw-name" maxlength="190" required data-pop-pflicht>'
                . '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" id="fm-gw-name-reset" '
                . 'aria-label="' . $esc(FM\Lang::t('site.ms_name_zuruecksetzen_knopf')) . '" '
                . 'title="' . $esc(FM\Lang::t('site.ms_name_zuruecksetzen_knopf')) . '">' . FM\Ui\Layout::iconUndo() . '</button></span>',
                array('pflicht' => true))
            . FM\Ui\Popup::abschnitt(FM\Lang::t('site.gw_abschnitt_gateway'), FM\Ui\Popup::icon('status'))
            . FM\Ui\Popup::zeile(FM\Lang::t('site.ms_gemeldet'), FM\Ui\Popup::wertliste(array(
                array(FM\Lang::t('einstellungen.gemeinsam.name'), '<span data-gw-wert="name"></span>'),
                array(FM\Lang::t('site.spalte_typ'), '<span data-gw-wert="typ"></span>'),
                array(FM\Lang::t('site.ms_seriennummer'), '<span data-gw-wert="serial"></span>'),
                array(FM\Lang::t('ms.spalte_version'), '<span data-gw-wert="version"></span>'),
            )), array('tag' => 'div', 'oben' => true))
            . '</div>' . "\n"
            . '</form>' . "\n";
        $fuss = FM\Ui\Popup::fuss(
            '<button type="submit" form="fm-gw-form" class="fm-btn" data-pop-absenden data-speichern>' . $esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>',
            ($darfLoeschen && !$letztes) ? '<button type="button" class="fm-btn fm-btn-danger" id="fm-gw-bearbeiten-loeschen">' . FM\Ui\Layout::iconTrash()
                . $esc(FM\Lang::t('ms.gateway_entfernen_knopf')) . '</button>' : ''
        );
        $h .= FM\Ui\Popup::karte('fm-gw-modal', FM\Lang::t('site.gw_bearbeiten_titel'), $inhalt, $fuss, array('meldung' => ''));
    }
    if ($darfLoeschen && !$letztes) {
        $h .= FM\Ui\Popup::loeschabfrage('fm-gw-loeschen-modal', array(
            'titel' => FM\Lang::t('ms.gateway_entfernen_titel'),
            'frage' => FM\Lang::t('ms.gateway_entfernen_frage'),
            'folgen' => array(
                'miniserver' => FM\Lang::t('ms.gateway_folge_miniserver'),
                'daten' => FM\Lang::t('ms.gateway_folge_daten'),
                'tresor' => FM\Lang::t('ms.gateway_folge_tresor'),
            ),
            'name' => true,
            'knopf' => FM\Lang::t('ms.gateway_entfernen_endgueltig'),
            'form' => array('action' => 'action.php', 'felder' =>
                '<input type="hidden" name="aktion" value="gateway_entfernen">' . $felder
                . '<input type="hidden" name="msno" id="fm-gw-loeschen-msno" value="">'),
        ));
    }
    return $h;
}

function site_seite_rendern(
    array $daten,
    string $tab,
    string $msg,
    string $csrf,
    array $user,
    int $now,
    int $msgAnzahl = 0,
    ?array $kontoFlash = null,
    bool $remoteSupportAktiv = false,
    ?array $securityCfg = null,
    array $cfgFallback = array(),
    bool $tresorSichtbar = false,
    bool $alarmeErlaubt = true,
    bool $chartsErlaubt = true,
    // Fertiges Markup des Streifens "Neue Bausteindaten"
    // (FM\Ui\ElementBanner::html(), leer = kein Streifen). Kommt als
    // Zeichenkette herein, weil diese Funktion eine reine Ausgabefunktion
    // ohne Datenbankzugriff bleibt.
    string $elementBanner = '',
    // Reiter Dashboards zeigen (heute immer true). Steht am ENDE der
    // Parameterliste und nicht neben $chartsErlaubt, wo es inhaltlich
    // hingehoerte: PHP 7.4 kennt keine benannten Argumente, ein Einschub
    // haette jeden bestehenden Aufruf mit Positionsargumenten (Tests,
    // Bootstrap unten) stillschweigend verschoben - dieselbe Ueberlegung
    // wie bei $backups in ms_geraet_seite_rendern().
    bool $dashboardsErlaubt = true,
    // Reiter Systemschema zeigen (heute immer true). Aus demselben Grund wie
    // $dashboardsErlaubt ans ENDE gehaengt: PHP 7.4 kennt keine benannten
    // Argumente, ein Einschub verschoebe jeden bestehenden Aufruf mit
    // Positionsargumenten stillschweigend.
    bool $schemaErlaubt = true
): void
{
    $site = $daten['site'];

    // Inventar ist kein eigener Reiter mehr - sein Inhalt geht in der neuen
    // "Uebersicht" auf (Miniserver-Tabelle dieses Standorts) bzw. wandert
    // kuenftig auf eine eigene Miniserver-Detailseite (noch nicht gebaut -
    // "live"/Uebersicht ist bis dahin das Grundgeruest dafuer). Der
    // Schluessel 'live' bleibt intern unveraendert (u.a. der
    // Vorgabewert unten, miniserver.php-Sprungziele) - nur die Beschriftung
    // aendert sich.
    //
    // "Backups" (Nutzerwunsch 2026-09-07) ist seit heute wieder ein eigener
    // Reiter - server/ui/download.php war seit Subsystem 3 fertig gebaut und
    // getestet, aber an keinen Knopf angeschlossen (Klassenkommentar dort:
    // "der oeffentliche Download-Endpunkt entsteht erst mit der Partner-
    // UI"). Rollen (Rollen.php-Klassenkommentar: "betrachter_backup ist der
    // wichtigste Schnitt der ganzen Rollentabelle" - ein Backup traegt die
    // vollstaendige Konfiguration samt recovery.key): der GESAMTE Reiter ist
    // unterhalb dieser Rolle unsichtbar, nicht nur der Download-Knopf -
    // dasselbe Muster wie beim Reiter "Mail" in settings.php ("ein
    // Administrator soll nicht einmal SEHEN, dass es diesen Reiter gibt").
    $reiter = array(
        'live'          => FM\Lang::t('site.reiter_uebersicht'),
        'meldungen'     => FM\Lang::t('site.reiter_meldungen'),
        'backups'       => FM\Lang::t('site.reiter_backups'),
        'auftraege'     => FM\Lang::t('site.reiter_auftraege'),
        'einstellungen' => FM\Lang::t('site.reiter_einstellungen'),
    );
    if (!FM\Rollen::darf($user, 'betrachter_backup')) {
        unset($reiter['backups']);
    }
    // Reiter "Passwort Tresor" (Standort-Tresor): steht immer in der Leiste;
    // ohne Rolle zeigt das Panel nur die Hinweise.
    // Steht VOR "Einstellungen" (Nutzerwunsch), nicht am Ende der Leiste.
    //
    // Reiter "Systemwerte" (Nutzerwunsch 2026-09-22): alle Miniserver des
    // Standorts in EINER Suche statt nur eines einzelnen (miniserver.php) -
    // ChartsAuswahl::rendern() mit msno=null. Steht NACH "Meldungen"
    // (Nutzerkorrektur: "er muss nach systemstatus sitzen") - "Meldungen" ist
    // auf site.php das Gegenstueck zu "Systemstatus" auf miniserver.php
    // (dort steht "Systemwerte" ebenfalls direkt danach).
    $vorne = array();
    foreach ($reiter as $k => $v) {
        if ($k === 'einstellungen') {
            $vorne['tresor'] = FM\Lang::t('site.reiter_tresor');
        }
        $vorne[$k] = $v;
        if ($k === 'meldungen') {
            $vorne['systemwerte'] = FM\Lang::t('ms.reiter_systemwerte');
        }
        // Reiter "Alarmmanagement" rechts neben "Systemwerte".
        if ($k === 'meldungen') {
            $vorne['alarme'] = FM\Lang::t('alarm.reiter');
        }
        if ($k === 'meldungen') {
            $vorne['charts'] = FM\Lang::t('ms.reiter_charts');
        }
        // Reiter "Dashboards": steht IMMER in der Leiste. Anders als "charts"
        // daneben, das nur bei $chartsErlaubt ueberhaupt erscheint.
        if ($k === 'meldungen') {
            $vorne['dashboards'] = FM\Lang::t('site.reiter_dashboards');
        }
        // Reiter "Systemschema" - wie "Dashboards" IMMER in der Leiste.
        if ($k === 'meldungen') {
            $vorne['systemschema'] = FM\Lang::t('site.reiter_systemschema');
        }
    }
    $reiter = $vorne;
    if (!isset($reiter[$tab])) {
        $tab = 'live';
    }

    // Leaflet ist selbst mitgeliefert (server/ui/assets/leaflet-1.9.4.*),
    // keine CDN-Bindung - siehe index.php/miniserver.php fuer dieselbe
    // Begruendung.
    $extraHead = '<link rel="stylesheet" href="assets/leaflet-1.9.4.css">' . "\n";
    // Breadcrumb: site.php ist ueber einen Klick auf einen Standort oder
    // Miniserver erreichbar, hat aber keinen eigenen Menuepunkt - ohne
    // diesen Wegweiser waere "zurueck zur Uebersicht" nur der Browser-
    // Zurueck-Knopf.
    // Der Standortname bleibt IMMER ein Link auf die Uebersicht dieses
    // Standorts (Nutzerwunsch: aus jedem Reiter dorthin zurueckfinden) -
    // auch dann, wenn man sich schon dort befindet (ein Klick auf die
    // eigene Seite ist harmlos). Nur bei "live" (Uebersicht) selbst gibt es
    // keinen dritten Teil - der waere redundant, die Standortzeile IST
    // schon die Uebersicht.
    $breadcrumb = array(
        array('label' => FM\Lang::t('nav.standorte'), 'href' => 'index.php'),
        array('label' => $site['name'], 'href' => 'site.php?' . http_build_query(array('id' => $site['id']))),
    );
    if ($tab !== 'live') {
        $breadcrumb[] = array('label' => $reiter[$tab]);
    }
    echo FM\Ui\Layout::head(
        FM\Lang::t('site.seite_titel', $site['name']), 'fleet', $user, $extraHead, $breadcrumb, false, $kontoFlash,
        $remoteSupportAktiv, $securityCfg, false, $elementBanner
    );

    echo '<div class="fm-card">' . "\n";
    // Oben rechts neben dem Namen "Gateway hinzufuegen", nur fuer Inhaber
    // (Nutzerwunsch 2026-10-07, statt "Fernwartung" - die steht auf der
    // Seite des Gateways). Fuehrt in das Popup "Neuer Bereitstellungscode"
    // mit diesem Standort vorgewaehlt.
    echo '<div class="fm-card-titelzeile">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc($site['name']) . '</div>' . "\n";
    if (FM\Rollen::darf($user, 'inhaber')) {
        echo '<div class="fm-geraet-links"><a class="fm-btn fm-btn-sekundaer" href="' . FM\Ui\Layout::esc('settings.php?' . http_build_query(array(
                'tab' => 'standort', 'code_weg' => 'hinzufuegen', 'ziel_site' => (string)$site['id']))) . '">'
            . FM\Ui\Layout::iconPlus() . FM\Ui\Layout::esc(FM\Lang::t('site.gateway_hinzufuegen')) . '</a></div>' . "\n";
    }
    echo '</div>' . "\n";
    echo '<p>' . FM\Lang::t('common.zuletzt_gesehen') . ': ' . FM\Ui\Layout::esc(site_alter_text($site['alter_s']))
        . ' &middot; ' . FM\Lang::t('common.label_zustand') . ': '
        . FM\Ui\Layout::esc(FM\Lang::t((string)$site['state'] === 'active' ? 'einstellungen.gemeinsam.aktiv' : 'einstellungen.gemeinsam.deaktiviert'))
        . '</p>' . "\n";

    $banner = site_msg_banner($msg, $msgAnzahl);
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

    // ---------------- Uebersicht (bisher "Live") ------------------------
    //
    // Grundgeruest (weiteres folgt): rechts eine Karte mit den Miniservern
    // DIESES Standorts, links die Zustandskacheln (dieselbe Bildsprache wie
    // index.php/miniserver.php), darunter eine Tabelle aller Miniserver -
    // Zustand aus Miniservers::zustand() (OEFFENTLICH gemacht, siehe dort),
    // aus den ohnehin schon geladenen Inventarzeilen (Site::daten()
    // ['inventar']) berechnet, keine zweite Abfrage. Eine Zeile fuer den
    // LoxBerry selbst kommt dazu - noch ohne eigene Detailseite, die folgt
    // spaeter (ebenso eine Miniserver-Detailseite, wohin Inventar/Backups
    // dann wandern - bis dahin bleibt diese Tabelle ihr Ersatz).
    // Offene error/warn-Meldungen je Geraet (0 = LoxBerry) - siehe
    // Events::schwereJeMsno(). Ein sonst verbindungsbasiert "ok" wirkendes
    // Geraet mit einer offenen Meldung soll das auch als Kachel zeigen
    // (Nutzerwunsch): Miniservers::schlechterer() kombiniert beides, ohne
    // einen bestehenden error-Zustand durch eine bloss offene warn-Meldung
    // wieder herunterzustufen.
    $schwereJeMsno = $daten['schwere_je_msno'];
    // Fuer den Tooltip auf demselben Abzeichen (site_ms_gruende_tooltip()) -
    // siehe Events::anzahlJeMsno() fuer den Grund der eigenen Abfrage.
    $anzahlJeMsno = $daten['anzahl_je_msno'];

    $msZeilen = array();
    foreach ($daten['inventar'] as $m) {
        $lastSeen  = ($m['last_seen'] !== null) ? (int)$m['last_seen'] : null;
        $alterS    = ($lastSeen !== null) ? ($now - $lastSeen) : null;
        $reachable = ((int)$m['reachable'] === 1);
        $msno      = (int)$m['msno'];
        $zustand   = FM\Ui\Miniservers::zustand($lastSeen, $alterS, $reachable);
        if (isset($schwereJeMsno[$msno])) {
            $zustand = FM\Ui\Miniservers::schlechterer($zustand, $schwereJeMsno[$msno]);
        }
        // Projektmodell (60 KB) nur fuer modellName(), erst wenn es einen
        // Miniserver gibt.
        require_once __DIR__ . '/../lib/Projektmodell.php';
        $msZeilen[] = array(
            'msno'      => $msno,
            'name'      => (string)$m['name'],
            // Fuer den Zuruecksetzen-Knopf im Bearbeiten-Popup (Nutzerwunsch
            // 2026-09-13) - isset()-Rueckfall auf 'name', falls $m aus einer
            // aelteren Store::miniservers()-Fassung ohne diese Spalte kaeme.
            'name_sync' => isset($m['name_sync']) ? (string)$m['name_sync'] : (string)$m['name'],
            'serial'    => (string)$m['serial'],
            // Lesbarer Typ fuer "Miniserver bearbeiten"; der LoxBerry (msno 0)
            // hat keinen.
            'mstype'    => ($msno === 0 || !isset($m['mstype'])) ? '' : FM\Projektmodell::modellName((string)$m['mstype']),
            'firmware'  => (string)$m['firmware'],
            'project'   => (string)$m['project'],
            'alter_s'   => $alterS,
            'reachable' => $reachable,
            'zustand'   => $zustand,
            'lat'       => ($m['latitude']  !== null) ? (float)$m['latitude']  : null,
            'lon'       => ($m['longitude'] !== null) ? (float)$m['longitude'] : null,
        );
    }

    // Der LoxBerry zuerst - kein Miniserver, aber Teil des Standorts. Sein
    // Zustand ist der des Standorts selbst (last_seen/alter_s aus
    // Site::daten()): der LoxBerry IST die Verbindung, ueber die der
    // Standort ueberhaupt etwas meldet. Er zaehlt bei den Kacheln MIT -
    // ein Standort mit zwei gesunden Miniservern UND einem gesunden
    // LoxBerry zeigt "3 OK", nicht "2 OK" (Nutzerwunsch).
    $lbZustand = FM\Ui\Miniservers::zustandAgent($site['last_seen'], $site['alter_s']);
    if (isset($schwereJeMsno[0])) {
        $lbZustand = FM\Ui\Miniservers::schlechterer($lbZustand, $schwereJeMsno[0]);
    }
    // Vom Betreiber im LoxBerry selbst vergeben (general.json,
    // Store::updateLoxberryName()) - "LoxBerry" nur als Rueckfall, solange
    // kein Sync-Zyklus mit dieser Funktion je gelaufen ist. Miniservers::
    // loxberryName() ist die eine Quelle dafuer (miniserver.php/systemchart.php
    // brauchen denselben Ruecksetzwert).
    $lbName = FM\Ui\Miniservers::loxberryName($site);

    // Gateways (Spec 2026-10-06-mehrere-geraete, Variante B): eigene Tabelle
    // ueber den Miniservern. Ohne vorbereitete Daten (Aufrufer aus Tests)
    // ein Gateway aus den Angaben des Standorts, wie bisher.
    $gateways = isset($daten['gateways']) ? $daten['gateways'] : array(array(
        'id' => (string)$site['id'], 'msno' => 0, 'name' => $lbName, 'name_sync' => $lbName,
        'typ' => (isset($site['agent_typ']) && $site['agent_typ'] === 'esp32') ? 'esp32' : 'loxberry',
        'serial' => '', 'version' => '', 'miniserver' => count($msZeilen),
        'last_seen' => $site['last_seen'], 'alter_s' => $site['alter_s'], 'zustand' => $lbZustand, 'update' => null,
    ));
    $mehrereGateways = count($gateways) > 1;
    $gatewayNamen = array();
    foreach ($gateways as $gw) {
        $gatewayNamen[$gw['id']] = $gw['name'];
    }
    $msZuordnung = isset($daten['ms_zuordnung']) ? $daten['ms_zuordnung'] : array();

    // Meldungen tragen nur die rohe Miniservernummer (0 = LoxBerry/Plugin
    // selbst, siehe Events::ingest()/Events::note()) - fuer die Anzeige wird
    // daraus der tatsaechliche Name, damit JEDE Meldung sichtbar entweder dem
    // LoxBerry oder einem benannten Miniserver zugeordnet ist, nie einer
    // nackten Zahl (Nutzerwunsch).
    // FM\Events::MSNO_SERVER: eine vom Server selbst ausgeloeste Meldung
    // (z.B. FM\Storage - Speicherplatz auf DIESEM Server), die kein Geraet
    // beim Kunden betrifft - eigener Name, damit sie nicht faelschlich als
    // "Miniserver 9999" oder gar als LoxBerry-Meldung erscheint.
    $geraeteNamen = array(0 => $lbName, FM\Events::MSNO_SERVER => FM\Lang::t('site.geraet_server'));
    foreach ($gateways as $gw) {
        $geraeteNamen[(int)$gw['msno']] = $gw['name'];
    }
    foreach ($msZeilen as $msZeile) {
        $geraeteNamen[$msZeile['msno']] = $msZeile['name'];
    }

    $zaehlung = array('ok' => 0, 'warn' => 0, 'error' => 0, 'info' => 0);
    foreach ($gateways as $gw) {
        $zaehlung[$gw['zustand']]++;
    }
    foreach ($msZeilen as $msZeile) {
        $zaehlung[$msZeile['zustand']]++;
    }

    // Kartenpunkte OHNE Sprungziel (href): eine Miniserver-Detailseite gibt
    // es noch nicht, s.o. - fm-karte.js laesst einen Klick dann einfach
    // wirkungslos (kein href gesetzt).
    $kartenPunkte = array();
    foreach ($msZeilen as $msZeile) {
        if ($msZeile['lat'] === null || $msZeile['lon'] === null) {
            continue;
        }
        $tooltip = '<strong>' . FM\Ui\Layout::esc($msZeile['name']) . '</strong><br>'
            . FM\Lang::t('common.label_zustand') . ': ' . FM\Ui\Layout::esc(site_ms_zustand_label($msZeile['zustand'])) . '<br>'
            . FM\Lang::t('ms.spalte_seriennummer') . ': ' . FM\Ui\Layout::esc($msZeile['serial']) . '<br>'
            . FM\Lang::t('common.zuletzt_gesehen') . ': ' . FM\Ui\Layout::esc(site_alter_text($msZeile['alter_s']));
        $kartenPunkte[] = array(
            'lat'     => $msZeile['lat'],
            'lon'     => $msZeile['lon'],
            'zustand' => $msZeile['zustand'],
            'tooltip' => $tooltip,
        );
    }

    $verbindung = site_verbindung_zustand($site['alter_s']);

    echo '<div class="fm-tabpanel' . ($tab === 'live' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="live" data-auto-reload="15">' . "\n";

    echo '<div class="fm-uebersicht-grid">' . "\n";

    // Systemstatus: eigene Kachel, keine der vier Zustandskacheln - sie
    // zeigt die Erreichbarkeit des STANDORTS selbst (Nutzerwunsch), nicht
    // die eines einzelnen Geraets darin.
    echo '<div class="fm-systemstatus fm-systemstatus-' . $verbindung['klasse'] . '">' . "\n";
    echo '<span class="fm-systemstatus-pin" title="' . FM\Ui\Layout::esc(FM\Lang::t('common.standort')) . '">'
        . FM\Ui\Layout::deviceIconSvg('pin-standort', 31) . '</span>' . "\n";
    echo '<div class="fm-systemstatus-label">' . FM\Ui\Layout::esc(FM\Lang::t('site.systemstatus_label')) . '</div>' . "\n";
    echo '<div class="fm-systemstatus-mitte">' . "\n";
    echo '<span class="fm-systemstatus-icon" aria-hidden="true">' . site_verbindung_icon($verbindung['klasse']) . '</span>' . "\n";
    echo '<span class="fm-systemstatus-text">' . FM\Ui\Layout::esc($verbindung['text']) . '</span>' . "\n";
    if (!empty($daten['tunnel_offen'])) {
        echo '<span class="fm-systemstatus-tunnel">' . FM\Ui\Layout::esc(FM\Lang::t('site.fernwartung_aktiv')) . '</span>' . "\n";
    }
    // Nutzerwunsch 2026-09-06: dasselbe Violett wie die Fernwartung dieses
    // EINEN Standorts (--fm-tunnel) - beides ist "jemand/etwas hat gerade
    // Fernzugriff", nur das eingebaute Support-Konto gilt fuer die GANZE
    // Installation, nicht nur fuer diesen Standort. Deshalb ein eigenes,
    // gleich gefaerbtes Abzeichen statt denselben Text zu verwenden.
    if ($remoteSupportAktiv) {
        echo '<span class="fm-systemstatus-tunnel">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.remote_support_aktiv')) . '</span>' . "\n";
    }
    echo '</div>' . "\n";
    echo '</div>' . "\n";

    // fm-tile-grid-2x2: zwei Reihen zu zwei Kacheln (Nutzerwunsch) - der
    // Systemstatus links und die Karte rechts uebernehmen ueber CSS Grids
    // Stretch-Verhalten automatisch dieselbe Hoehe (fm.css).
    echo '<div class="fm-tile-grid fm-tile-grid-2x2">' . "\n";
    foreach (array('error' => 'common.zustand_error', 'warn' => 'common.zustand_warn', 'info' => 'common.zustand_info', 'ok' => 'common.zustand_ok') as $z => $schluessel) {
        echo '<div class="fm-tile fm-tile-' . $z . '">'
            . '<div class="fm-tile-head"><div class="fm-tile-label">' . FM\Ui\Layout::esc(FM\Lang::t($schluessel)) . '</div>'
            . '<span class="fm-tile-icon" aria-hidden="true">' . site_ms_tile_icon($z) . '</span></div>'
            . '<div class="fm-tile-value fm-num">' . (int)$zaehlung[$z] . '</div></div>' . "\n";
    }
    echo '</div>' . "\n";

    // data-static-block="karte": fm.js laesst dieses Element beim
    // automatischen Neuladen (planeAutoReload()) komplett unangetastet -
    // siehe dessen Kopfkommentar zu uebernehmeStatischeBloecke().
    echo '<div data-static-block="karte">' . "\n";
    // data-zoom-offset=6: drei Zoomstufen naeher heran als die Vorgabe der
    // Flottenkarten (9) - ein einzelner Standort braucht keinen so weiten
    // Ausschnitt wie eine ganze Flotte (fm-karte.js). Die Kartenhoehe selbst
    // ist in diesem Zusammenhang per CSS reduziert (.fm-uebersicht-grid
    // .fm-map), damit sie zum Systemstatus daneben passt.
    echo '<div id="fm-karte" class="fm-map" data-zoom-offset="6"></div>' . "\n";
    // JSON_HEX_TAG: Miniservername ist fremde Eingabe und darf kein
    // "</script>" enthalten koennen - der HTML-Parser sucht danach
    // unabhaengig vom type-Attribut.
    echo '<script type="application/json" id="fm-karte-daten">'
        . json_encode($kartenPunkte, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . '</script>' . "\n";
    echo '</div>' . "\n";

    echo '</div>' . "\n"; // .fm-uebersicht-grid

    echo '<h3 class="fm-tabellen-titel">' . FM\Ui\Layout::esc(FM\Lang::t('site.miniserver_titel')) . '</h3>' . "\n";
    echo '<table class="fm-table" id="inventar-tabelle"><thead><tr>'
        . '<th class="fm-col-zustand">' . FM\Ui\Layout::esc(FM\Lang::t('common.label_zustand')) . '</th>'
        . '<th class="fm-col-geraet">' . FM\Ui\Layout::esc(FM\Lang::t('site.miniserver_titel')) . '</th>'
        // data-sort-dir="asc": Nutzerwunsch, die Tabelle soll per Vorgabe
        // aufsteigend nach MS-Nr. sortiert sein - das ist bereits die
        // tatsaechliche Reihenfolge ($msZeilen aus Site::daten()['inventar'],
        // Store::miniservers() mit ORDER BY msno ASC), das Attribut setzt
        // hier nur den passenden Pfeil von Anfang an (assets/fm.js:
        // initSortableTables()/sortiereNachSpalte()), wie bei der
        // Backup-Tabelle mit ihrem Zeitpunkt weiter unten.
        . '<th class="fm-col-msnr fm-num" data-sort-dir="asc">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_ms_nummer')) . '</th>'
        . '<th class="fm-col-serial">' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_seriennummer')) . '</th>'
        . '<th class="fm-col-firmware">' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_firmware')) . '</th>'
        . '<th class="fm-col-projekt">' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_projekt')) . '</th>'
        . '<th class="fm-col-zuletzt">' . FM\Ui\Layout::esc(FM\Lang::t('common.zuletzt_gesehen')) . '</th>'
        . '</tr></thead><tbody>' . "\n";

    if (empty($msZeilen)) {
        echo '<tr><td colspan="7">' . FM\Ui\Layout::esc(FM\Lang::t('site.kein_miniserver_angemeldet')) . '</td></tr>' . "\n";
    } else {
        foreach ($msZeilen as $msZeile) {
            $msAnzahl = isset($anzahlJeMsno[$msZeile['msno']]) ? $anzahlJeMsno[$msZeile['msno']] : array('error' => 0, 'warn' => 0);
            $msTooltip = site_ms_gruende_tooltip(
                $msZeile['zustand'], $msZeile['alter_s'], $msZeile['reachable'], $msAnzahl['error'], $msAnzahl['warn']
            );
            $msTooltipAttr = ($msTooltip !== '') ? ' title="' . FM\Ui\Layout::esc($msTooltip) . '"' : '';
            // Ganze Zeile klickbar (data-row-href, initClickableRows()).
            echo '<tr data-row-href="' . FM\Ui\Layout::esc(FM\Ui\Miniservers::geraetUrl($site['id'], (int)$msZeile['msno'])) . '">';
            echo '<td class="fm-col-zustand"><span class="fm-badge ' . site_ms_badge_klasse($msZeile['zustand']) . '"' . $msTooltipAttr . '>'
                . FM\Ui\Layout::esc(site_ms_zustand_label($msZeile['zustand'])) . '</span></td>';
            // Vermerk "ueber <Gateway>" (nur bei mehreren), "ohne Gateway"
            // oder Konflikt (FM\Ui\Gateways::vermerk()).
            $vermerk = isset($msZuordnung[(int)$msZeile['msno']])
                ? FM\Ui\Gateways::vermerk($msZuordnung[(int)$msZeile['msno']], $gatewayNamen, $mehrereGateways) : null;
            echo '<td class="fm-col-geraet"><a href="' . FM\Ui\Layout::esc(FM\Ui\Miniservers::geraetUrl($site['id'], (int)$msZeile['msno'])) . '">'
                . FM\Ui\Layout::esc($msZeile['name']) . '</a>'
                . ($vermerk !== null ? '<span class="fm-via ' . $vermerk['klasse'] . '">' . FM\Ui\Layout::esc($vermerk['text']) . '</span>' : '')
                . '</td>';
            echo '<td class="fm-col-msnr fm-num">' . (int)$msZeile['msno'] . '</td>';
            echo '<td class="fm-col-serial">' . FM\Ui\Layout::esc($msZeile['serial']) . '</td>';
            echo '<td class="fm-col-firmware">' . FM\Ui\Firmware::html((string)$msZeile['firmware']) . '</td>';
            echo '<td class="fm-col-projekt">' . FM\Ui\Layout::esc($msZeile['project']) . '</td>';
            echo '<td class="fm-col-zuletzt">' . FM\Ui\Layout::esc(site_alter_text($msZeile['alter_s'])) . '</td>';
            echo '</tr>' . "\n";
        }
    }
    echo '</tbody></table>' . "\n";

    // Gateways (Spec 2026-10-06-mehrere-geraete, Variante B): eigene Tabelle
    // im Stil der Miniserver-Tabelle, darunter (Nutzerwunsch 2026-10-07).
    // Keine Aktionen-Spalte: Fernwartung und Update stehen auf der Seite des
    // Gateways, der Name fuehrt dorthin.
    echo '<h3 class="fm-tabellen-titel fm-gateways-kopf">' . FM\Ui\Layout::esc(FM\Lang::t('site.gateways_titel')) . '</h3>' . "\n";
    echo '<table class="fm-table" id="gateway-tabelle"><thead><tr>'
        . '<th class="fm-col-zustand">' . FM\Ui\Layout::esc(FM\Lang::t('common.label_zustand')) . '</th>'
        . '<th class="fm-col-geraet">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_gateway')) . '</th>'
        . '<th class="fm-col-typ">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_typ')) . '</th>'
        . '<th class="fm-col-serial">' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_seriennummer')) . '</th>'
        . '<th class="fm-col-firmware">' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_version')) . '</th>'
        . '<th class="fm-num">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_miniserver_anzahl')) . '</th>'
        . '<th class="fm-col-zuletzt">' . FM\Ui\Layout::esc(FM\Lang::t('common.zuletzt_gesehen')) . '</th>'
        . '</tr></thead><tbody>' . "\n";
    foreach ($gateways as $gw) {
        $gwAnzahl = isset($anzahlJeMsno[(int)$gw['msno']]) ? $anzahlJeMsno[(int)$gw['msno']] : array('error' => 0, 'warn' => 0);
        $gwTooltip = site_ms_gruende_tooltip($gw['zustand'], $gw['alter_s'], true, $gwAnzahl['error'], $gwAnzahl['warn']);
        $gwUrl = FM\Ui\Miniservers::geraetUrl($site['id'], (int)$gw['msno']);
        // LoxBerry-ID mit 12 Zeichen (Gateways::seriennummer()).
        $gwSerial = FM\Ui\Gateways::seriennummer($gw['typ'], $gw['serial']);
        // Ganze Zeile klickbar (data-row-href, initClickableRows()).
        echo '<tr data-row-href="' . FM\Ui\Layout::esc($gwUrl) . '">'
            . '<td class="fm-col-zustand"><span class="fm-badge ' . site_ms_badge_klasse($gw['zustand']) . '"'
            . ($gwTooltip !== '' ? ' title="' . FM\Ui\Layout::esc($gwTooltip) . '"' : '') . '>'
            . FM\Ui\Layout::esc(site_ms_zustand_label($gw['zustand'])) . '</span></td>'
            . '<td class="fm-col-geraet"><a href="' . FM\Ui\Layout::esc($gwUrl) . '">' . FM\Ui\Layout::esc($gw['name']) . '</a></td>'
            . '<td class="fm-col-typ">' . FM\Ui\Layout::esc(FM\Lang::t($gw['typ'] === 'esp32' ? 'common.geraetetyp_gateway' : 'common.geraetetyp_loxberry')) . '</td>'
            . '<td class="fm-col-serial">' . FM\Ui\Layout::esc($gwSerial) . '</td>'
            . '<td class="fm-col-firmware">' . FM\Ui\Layout::esc($gw['version'] !== '' ? $gw['version'] : '-') . '</td>'
            . '<td class="fm-num">' . (int)$gw['miniserver'] . '</td>'
            . '<td class="fm-col-zuletzt">' . FM\Ui\Layout::esc(site_alter_text($gw['alter_s'])) . '</td>'
            . '</tr>' . "\n";
    }
    echo '</tbody></table>' . "\n";

    echo '</div>' . "\n";

    // ---------------- Meldungen (Systemstatus, ungefiltert) ---------------
    //
    // Der eigentliche Inhalt (Filterleiste, Tabelle, Sammelaktionen, Detail-
    // Popup) steckt in FM\Ui\Meldungen::rendern() - seit 2026-09-11 auch von
    // miniserver.php benutzt (dort auf eine Miniservernummer gefiltert,
    // siehe $rueck dort). $rueck bleibt hier null: action.php leitet nach
    // einer Aktion ohne diese beiden Felder wie bisher auf site.php zurueck.
    echo '<div class="fm-tabpanel' . ($tab === 'meldungen' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="meldungen" data-auto-reload="15">' . "\n";
    FM\Ui\Meldungen::rendern($daten['meldungen'], $site['id'], $geraeteNamen, $user, $csrf);
    echo '</div>' . "\n";

    // ---------------- Systemwerte (Nutzerwunsch 2026-09-22) ----------------
    //
    // Alle Miniserver des Standorts in einer Suche (ChartsAuswahl::rendern()
    // mit msno=null) statt der einzelnen Miniserver-Ansicht (miniserver.php).
    // darfAendern wie dort: mindestens Administrator, um Werte zu
    // aktivieren/deaktivieren.
    if (isset($reiter['systemwerte'])) {
        echo '<div class="fm-tabpanel' . ($tab === 'systemwerte' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="systemwerte">' . "\n";
        echo FM\Ui\ChartsAuswahl::rendern(
            (string)$site['id'], null, $csrf, FM\Rollen::darf($user, 'administrator')
        );
        echo '</div>' . "\n";
    }

    // ---------------- Alarmmanagement --------------------------------------
    //
    // Sehen ab Betrachter, Aendern ab Administrator am Standort ($user traegt
    // hier schon die Rolle an diesem Standort). Die API prueft beides erneut.
    echo '<div class="fm-tabpanel' . ($tab === 'alarme' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="alarme">' . "\n";
    require_once __DIR__ . '/../lib/Ui/AlarmReiter.php';
    // Stummschalten (Spec 7.2) gilt fuer alle Regeln des Standorts und
    // steht deshalb hier (Fassung B des Reiters Auftraege): der Zustand
    // fuer jeden sichtbar, der Button ab Administrator.
    $stummBis = isset($daten['stumm_bis']) && (int)$daten['stumm_bis'] > $now ? (int)$daten['stumm_bis'] : 0;
    $darfStumm = FM\Rollen::darf($user, 'administrator');
    $stummWerkzeug = ($stummBis > 0
            ? '<span class="fm-stumm-chip">' . FM\Ui\Auftraege::iconStumm()
                . '<span>' . FM\Lang::t('alarm.stumm_bis', FM\Ui\Layout::zeit($stummBis)) . '</span></span>'
            : '')
        . ($darfStumm
            ? '<button type="button" class="fm-btn fm-btn-sekundaer" data-modal-oeffnen="fm-stumm-modal">'
                . FM\Ui\Auftraege::iconStumm() . '<span>' . FM\Ui\Layout::esc(FM\Lang::t('alarm.stumm_knopf')) . '</span></button>'
            : '');
    echo FM\Ui\AlarmReiter::rendern((string)$site['id'], null, $csrf, FM\Rollen::darf($user, 'administrator'), $stummWerkzeug);
    if ($darfStumm) {
        echo site_stumm_popup($site['id'], $csrf, $stummBis);
    }
    echo '</div>' . "\n";

    // ---------------- Charts (Phase 2 - Darstellung, Task 10) --------------
    //
    // Anders als "systemwerte" NUR bei chartsErlaubt sichtbar, nicht schon
    // bei alarmeErlaubt allein - dieser Reiter hat keinen Alarm-Anteil.
    if (isset($reiter['charts'])) {
        echo '<div class="fm-tabpanel' . ($tab === 'charts' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="charts">' . "\n";
        require_once __DIR__ . '/../lib/Ui/ChartsView.php';
        echo FM\Ui\ChartsView::rendern((string)$site['id'], null, $csrf, FM\Rollen::darf($user, 'administrator'));
        echo '</div>' . "\n";
    }

    // ---------------- Dashboards ------------------------------------------
    //
    // Sehen ab Betrachter, Anlegen/Aendern ab Administrator.
    // Freigabe-Popup und freigabe.js nur einmal je Seite und AUSSERHALB der
    // Reiter: Lag es im Reiter "Dashboards" (so seit E9 der
    // Serveroptimierung), oeffnete "Freigabe" im Reiter "Systemschema" ein
    // Popup in einem ausgeblendeten Reiter - unsichtbar (Sichtpruefung
    // 2026-10-31). VOR den Reitern, weil freigabe.js das Popup beim Laden
    // sucht und vor schema-liste.js stehen muss.
    $freigabeModalDa = false;
    if (FM\Rollen::darf($user, 'administrator')) {
        require_once __DIR__ . '/../lib/Ui/FreigabeModal.php';
        echo FM\Ui\FreigabeModal::html($csrf);
        echo '<script src="assets/freigabe.js?v=' . FM\Ui\Layout::assetVersion('freigabe.js') . '"></script>' . "\n";
        $freigabeModalDa = true;
    }
    echo '<div class="fm-tabpanel' . ($tab === 'dashboards' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="dashboards">' . "\n";
    require_once __DIR__ . '/../lib/Ui/DashboardListe.php';
    echo FM\Ui\DashboardListe::rendern((string)$site['id'], null, $csrf, FM\Rollen::darf($user, 'administrator'), !$freigabeModalDa);
    $freigabeModalDa = $freigabeModalDa || FM\Rollen::darf($user, 'administrator');
    echo '</div>' . "\n";

    // ---------------- Systemschema ----------------------------------------
    //
    // Sehen ab Betrachter, Anlegen/Aendern ab Administrator - dieselbe
    // Aufteilung wie bei den Dashboards.
    echo '<div class="fm-tabpanel' . ($tab === 'systemschema' ? ' fm-tabpanel-active' : '')
        . '" data-tabpanel="systemschema">' . "\n";
    require_once __DIR__ . '/../lib/Ui/SchemaListe.php';
    echo FM\Ui\SchemaListe::rendern((string)$site['id'], null, $csrf, FM\Rollen::darf($user, 'administrator'), !$freigabeModalDa);
    $freigabeModalDa = $freigabeModalDa || FM\Rollen::darf($user, 'administrator');
    echo '</div>' . "\n";

    // ---------------- Backups (Nutzerwunsch 2026-09-07) -------------------
    //
    // Der Reiter ist bereits oben ($reiter) unterhalb von betrachter_backup
    // entfernt - wer diesen Codepfad erreicht, hat also mindestens diese
    // Rolle. Ein zweiter Rollen-Check je Download-Zeile ist deshalb NICHT
    // noetig (anders als bei "meldungen"/"auftraege", wo der Reiter fuer
    // jede Rolle sichtbar bleibt und nur einzelne Aktionen gesperrt sind).
    // server/ui/download.php selbst prueft die Rolle beim Abruf ohnehin noch
    // einmal nach (Verteidigung in der Tiefe) - ein direkter Aufruf der URL
    // ohne diese Seite greift trotzdem nicht.
    //
    // Der eigentliche Inhalt (Hinweistext, Filterleiste, Tabelle) steckt in
    // FM\Ui\Backups::rendern() - seit 2026-09-11 auch von miniserver.php
    // benutzt (dort auf eine Miniservernummer gefiltert), dasselbe Muster
    // wie beim Meldungen-Reiter.
    if (isset($reiter['backups'])) {
        echo '<div class="fm-tabpanel' . ($tab === 'backups' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="backups">' . "\n";
        // "Backup erstellen" (Fassung B des Reiters Auftraege): ab
        // Administrator, wie jede Aktion ueber action.php. Auswahl: alle
        // Geraete, der LoxBerry selbst oder ein Miniserver.
        $backupKnopf = array('knopf' => '', 'popup' => '');
        if (FM\Rollen::darf($user, 'administrator')) {
            $backupGeraete = array(0 => $geraeteNamen[0]);
            foreach ($msZeilen as $msZeile) {
                $backupGeraete[(int)$msZeile['msno']] = FM\Lang::t('auftrag.ziel_ms', $msZeile['name'], (int)$msZeile['msno']);
            }
            $backupKnopf = FM\Ui\Auftraege::backupErstellen($site['id'], $csrf, $backupGeraete);
        }
        FM\Ui\Backups::rendern($daten['backups'], $geraeteNamen, $backupKnopf['knopf'], array(
            'site' => (string)$site['id'], 'ort' => (string)$site['name'],
            'vorhanden' => !empty($daten['tresor_da']), 'inhaber' => FM\Rollen::darf($user, 'inhaber'),
        ));
        echo $backupKnopf['popup'];
        echo '</div>' . "\n";
    }

    // ---------------- Passwort Tresor (Standort-Tresor) ---------------------
    if (isset($reiter['tresor']) && !($tresorSichtbar && FM\Rollen::darf($user, 'betrachter_backup'))) {
        echo '<div class="fm-tabpanel' . ($tab === 'tresor' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="tresor">'
            . FM\Ui\Layout::funktionHinweise(FM\Rollen::darf($user, 'betrachter_backup'), 'betrachter_backup')
            . '</div>' . "\n";
    } elseif (isset($reiter['tresor'])) {
        FM\Ui\VaultPanel::rendern($site, $user, $csrf, $tab === 'tresor');
    }

    // ---------------- Auftraege (Protokoll, Fassung B) --------------------
    //
    // Das Protokoll aller Auftraege an den LoxBerry - FM\Ui\Auftraege. Die
    // Aktionen stehen dort, wo man ihr Ergebnis sieht: Backup im Reiter
    // Backups, Stummschalten im Alarmmanagement, Fernwartung im Kopf. Neu
    // laden alle 15 s wie der Systemstatus: ein Auftrag wechselt so von
    // selbst von "Wartet" auf "Erledigt". Das einzige Formular hier ist ein
    // Button ohne Eingabe, ein Neuladen zerstoert nichts.
    echo '<div class="fm-tabpanel' . ($tab === 'auftraege' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="auftraege" data-auto-reload="15">' . "\n";
    echo FM\Ui\Auftraege::rendern($daten['auftraege'], $geraeteNamen, $site['id'], $csrf,
        FM\Rollen::darf($user, 'administrator'), FM\Events::keepDaysFor($daten['einstellungen']['config'], $cfgFallback));
    echo '</div>' . "\n";

    // ---------------- Einstellungen ----------------
    echo '<div class="fm-tabpanel' . ($tab === 'einstellungen' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="einstellungen">' . "\n";
    $config = $daten['einstellungen']['config'];
    $desired = $daten['einstellungen']['desired'];

    // ---- Vorhandene Miniserver (Nutzerwunsch 2026-09-13) ----------------
    // Ganz oben im Reiter, vor allen anderen Einstellungen - dieselbe
    // Verwaltungslogik wie "Standort Management" (settings.php), hier aber
    // je EINEM Standort statt global: Umbenennen setzt nur den Anzeigenamen
    // (Store::miniservers()), Loeschen entfernt Datenbankzeilen UND Dateien
    // vollstaendig (Store::deleteMiniserver()/BackupStore::
    // removeMiniserverTree(), siehe action.php). $msZeilen ist bereits
    // weiter oben fuer die Uebersicht berechnet - dieselben Zeilen, keine
    // zweite Abfrage; der LoxBerry selbst (msno 0) ist darin NICHT
    // enthalten, er ist kein fm_miniserver-Datensatz.
    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_miniserver_verwaltung')) . '</h3>' . "\n";
    if (empty($msZeilen)) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.kein_miniserver_angemeldet')) . '</p>' . "\n";
    } else {
        echo '<div class="fm-filter-block" data-filter-target="ms-verwaltung-tabelle">' . "\n";
        echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
        $zustandOptionenMs = array();
        foreach (FM\Ui\Fleet::ZUSTAND_LISTE as $z) {
            $zustandOptionenMs[$z] = site_ms_zustand_label($z);
        }
        echo FM\Ui\Meldungen::filterAuswahl(
            'zustand', FM\Lang::t('common.label_zustand'), $zustandOptionenMs, FM\Lang::t('common.alle')
        );
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
            . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('site.filter_zuruecksetzen')) . '" '
            . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('site.filter_zuruecksetzen')) . '">' . FM\Ui\Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.filter_suche')) . '</span>' . "\n";
        echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
            . 'placeholder="' . FM\Ui\Layout::esc(FM\Lang::t('site.ms_verwaltung_suche_platzhalter')) . '"></span></label>' . "\n";
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('site.filter_suche_zuruecksetzen')) . '" '
            . 'title="' . FM\Ui\Layout::esc(FM\Lang::t('site.filter_suche_zuruecksetzen')) . '">' . FM\Ui\Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";

        // Umbenennen ab Administrator (wie der Rest des Reiters), Loeschen
        // erst ab Inhaber (dieselbe Stufe wie Standort loeschen - genauso
        // unumkehrbar, vernichtet echte Backup-/Projektdateien).
        $msDarfBearbeiten = FM\Rollen::darf($user, 'administrator');
        $msDarfLoeschen   = FM\Rollen::darf($user, 'inhaber');
        $msBearbeitenAria = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.bearbeiten'));
        $msLoeschenAria   = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.loeschen'));

        // Sortierung per Vorgabe aufsteigend nach MS-Nr. (Nutzerwunsch) -
        // data-sort-dir setzt nur den Anfangspfeil, $msZeilen kommt aus
        // Store::miniservers() ohnehin schon in dieser Reihenfolge (ORDER BY
        // msno ASC), dasselbe Muster wie #inventar-tabelle weiter oben.
        echo '<table class="fm-table" id="ms-verwaltung-tabelle"><thead><tr>'
            . '<th class="fm-col-geraet">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_geraet')) . '</th>'
            . '<th class="fm-col-msnr fm-num" data-sort-dir="asc">' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_ms_nummer')) . '</th>'
            . '<th class="fm-col-serial">' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_seriennummer')) . '</th>'
            . '<th class="fm-col-firmware">' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_firmware')) . '</th>'
            . '<th class="fm-col-projekt">' . FM\Ui\Layout::esc(FM\Lang::t('ms.spalte_projekt')) . '</th>'
            . '<th class="fm-col-zuletzt">' . FM\Ui\Layout::esc(FM\Lang::t('common.zuletzt_gesehen')) . '</th>';
        if ($msDarfBearbeiten || $msDarfLoeschen) {
            echo '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.aktionen')) . '</th>';
        }
        echo '</tr></thead><tbody>' . "\n";
        foreach ($msZeilen as $msZeile) {
            // data-zustand bleibt an der Zeile (fuer den Zustand-Filter oben),
            // auch ohne eigene Spalte dafuer (Nutzerwunsch: Spalte ueberfluessig).
            echo '<tr data-zustand="' . FM\Ui\Layout::esc($msZeile['zustand']) . '">';
            echo '<td class="fm-col-geraet">' . FM\Ui\Layout::esc($msZeile['name']) . '</td>';
            echo '<td class="fm-col-msnr fm-num">' . (int)$msZeile['msno'] . '</td>';
            echo '<td class="fm-col-serial">' . FM\Ui\Layout::esc($msZeile['serial']) . '</td>';
            echo '<td class="fm-col-firmware">' . FM\Ui\Firmware::html((string)$msZeile['firmware']) . '</td>';
            echo '<td class="fm-col-projekt">' . FM\Ui\Layout::esc($msZeile['project']) . '</td>';
            echo '<td class="fm-col-zuletzt">' . FM\Ui\Layout::esc(site_alter_text($msZeile['alter_s'])) . '</td>';
            if ($msDarfBearbeiten || $msDarfLoeschen) {
                echo '<td>';
                if ($msDarfBearbeiten) {
                    echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-ms-bearbeiten'
                        . ' data-ms-msno="' . (int)$msZeile['msno'] . '"'
                        . ' data-ms-name="' . FM\Ui\Layout::esc($msZeile['name']) . '"'
                        . ' data-ms-name-sync="' . FM\Ui\Layout::esc($msZeile['name_sync']) . '"'
                        . ' data-ms-typ="' . FM\Ui\Layout::esc($msZeile['mstype']) . '"'
                        . ' data-ms-serial="' . FM\Ui\Layout::esc($msZeile['serial']) . '"'
                        . ' data-ms-firmware="' . FM\Ui\Layout::esc($msZeile['firmware']) . '"'
                        . ' data-ms-firmware-symbol="' . FM\Ui\Layout::esc(FM\Ui\Firmware::nurSymbol((string)$msZeile['firmware'])) . '"'
                        . ' aria-label="' . $msBearbeitenAria . '" title="' . $msBearbeitenAria . '">'
                        . FM\Ui\Layout::iconEdit() . '</button>' . "\n";
                }
                if ($msDarfLoeschen) {
                    $msFolgen = isset($daten['ms_folgen'][(int)$msZeile['msno']]) ? $daten['ms_folgen'][(int)$msZeile['msno']] : array();
                    echo '<button type="button" class="fm-btn-icon-aktion fm-btn-loeschen" data-ms-loeschen'
                        . ' data-ms-msno="' . (int)$msZeile['msno'] . '"'
                        . ' data-pop-zahlen="' . FM\Ui\Layout::esc((string)json_encode($msFolgen)) . '"'
                        . ' data-ms-name="' . FM\Ui\Layout::esc($msZeile['name']) . '"'
                        . ' aria-label="' . $msLoeschenAria . '" title="' . $msLoeschenAria . '">'
                        . FM\Ui\Layout::iconTrash() . '</button>' . "\n";
                }
                echo '</td>';
            }
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";

        if ($msDarfBearbeiten) {
            // Popup-Redesign (Spec 2026-09-29, Variante "Mit Geraetedaten"):
            // Abschnitt Anzeige mit dem Anzeigenamen, Abschnitt Geraet mit
            // den gemeldeten Eckdaten (vom Skript aus data-* der Zeile).
            // Zuruecksetzen (Nutzerwunsch 2026-09-13) setzt nur den
            // synchronisierten Namen ins Feld, ohne abzuschicken.
            $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
            $inhalt = '<form id="fm-ms-form" method="post" action="action.php" class="fm-form-row">' . "\n"
                . '<input type="hidden" name="aktion" value="miniserver_umbenennen">' . "\n"
                . '<input type="hidden" name="site" value="' . $esc($site['id']) . '">' . "\n"
                . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">' . "\n"
                . '<input type="hidden" name="msno" id="fm-ms-msno" value="">' . "\n"
                . '<div class="fm-pop-reiter-inhalt">'
                . FM\Ui\Popup::abschnitt(FM\Lang::t('site.ms_abschnitt_anzeige'), FM\Ui\Popup::icon('server'))
                . FM\Ui\Popup::zeile(FM\Lang::t('site.ms_anzeigename'), '<span class="fm-pop-kombi">'
                    . '<input type="text" name="name" id="fm-ms-name" maxlength="190" required data-pop-pflicht>'
                    . '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" id="fm-ms-name-reset" '
                    . 'aria-label="' . $esc(FM\Lang::t('site.ms_name_zuruecksetzen_knopf')) . '" '
                    . 'title="' . $esc(FM\Lang::t('site.ms_name_zuruecksetzen_knopf')) . '">' . FM\Ui\Layout::iconUndo() . '</button></span>',
                    array('pflicht' => true))
                . FM\Ui\Popup::abschnitt(FM\Lang::t('site.ms_abschnitt_geraet'), FM\Ui\Popup::icon('status'))
                . FM\Ui\Popup::zeile(FM\Lang::t('site.ms_gemeldet'), FM\Ui\Popup::wertliste(array(
                    array(FM\Lang::t('einstellungen.gemeinsam.name'), '<span data-ms-wert="name"></span>'),
                    array(FM\Lang::t('site.spalte_typ'), '<span data-ms-wert="typ"></span>'),
                    array(FM\Lang::t('site.ms_seriennummer'), '<span data-ms-wert="serial"></span>'),
                    array(FM\Lang::t('ms.spalte_firmware'), '<span data-ms-wert="firmware"></span>'),
                )), array('tag' => 'div', 'oben' => true))
                . '</div>' . "\n"
                . '</form>' . "\n";
            $fuss = FM\Ui\Popup::fuss(
                '<button type="submit" form="fm-ms-form" class="fm-btn" data-pop-absenden data-speichern>' . $esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>',
                $msDarfLoeschen ? '<button type="button" class="fm-btn fm-btn-danger" id="fm-ms-bearbeiten-loeschen">' . FM\Ui\Layout::iconTrash()
                    . $esc(FM\Lang::t('site.ms_loeschen_knopf')) . '</button>' : ''
            );
            echo FM\Ui\Popup::karte('fm-ms-modal', FM\Lang::t('site.ms_bearbeiten_titel'), $inhalt, $fuss, array('meldung' => ''));
        }

        if ($msDarfLoeschen) {
            // Vorlage E. Die letzte Folge ist der fruehere Warnhinweis: ein
            // noch angeschlossenes Geraet legt sich beim naechsten Sammellauf
            // wieder an (fslist/fsget zaehlt jedes Mal alle Geraete).
            echo FM\Ui\Popup::loeschabfrage('fm-ms-loeschen-modal', array(
                'titel' => FM\Lang::t('site.ms_loeschen_titel'),
                'frage' => FM\Lang::t('loeschen.frage_miniserver'),
                'folgen' => array(
                    'verlauf' => FM\Lang::t('loeschen.folge_verlauf'),
                    'backups' => FM\Lang::t('loeschen.folge_backups'),
                    'freigaben' => FM\Lang::t('loeschen.folge_freigaben'),
                    'wieder' => FM\Lang::t('loeschen.folge_ms_wieder'),
                ),
                'knopf' => FM\Lang::t('site.ms_endgueltig_loeschen_knopf'),
                'form' => array('action' => 'action.php', 'felder' =>
                    '<input type="hidden" name="aktion" value="miniserver_loeschen">'
                    . '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">'
                    . '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">'
                    . '<input type="hidden" name="msno" id="fm-ms-loeschen-msno" value="">'),
            ));
        }
    }

    // ---- Vorhandene Gateways (Nutzerwunsch 2026-10-07) ----------------
    echo site_gateways_verwaltung_html($gateways, (string)$site['id'], $csrf, $user);

    echo '<hr>' . "\n";

    // ---- Aufbewahrung Messwerte (Telemetrie) --------------------------
    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_aufbewahrung')) . '</h3>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.aufbewahrung_messwerte_hinweis')) . '</p>' . "\n";
    $retentionGesperrt = FM\Metrics::locked($cfgFallback);
    $retention = FM\Metrics::retentionFor($config, $cfgFallback);

    // Nutzerwunsch 2026-09-06: ab Rolle Administrator editierbar, SOFERN
    // nicht ueber config.php[FM\Metrics::CONFIG_KEY] serverweit gesperrt -
    // dieselbe Vorrangregel wie beim Mailversand (FM\MailConfig::locked()):
    // eine Sperre gilt fuer JEDE Rolle, auch den Inhaber, und steht deshalb
    // VOR der Rollenpruefung.
    if ($retentionGesperrt) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_gesperrt_hinweis')) . '</p>' . "\n";
    }
    if ($retentionGesperrt || !FM\Rollen::darf($user, 'administrator')) {
        echo '<table class="fm-table"><thead><tr><th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_verdichtungsstufe'))
            . '</th><th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_aufbewahrung')) . '</th></tr></thead><tbody>' . "\n";
        foreach ($retention as $step => $ttl) {
            echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_sekunden', (int)$step)) . '</td>'
                . '<td>' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_tage', (int)round($ttl / 86400))) . '</td></tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
        if (!$retentionGesperrt) {
            echo '<p class="fm-form-help fm-hinweis-abstand">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_keine_berechtigung')) . '</p>' . "\n";
        }
    } else {
        // Label OHNE Erklaerung (Nutzerwunsch 2026-09-06) - die steht bereits
        // im Hinweistext oben ("5-Minuten-Takt, danach Stundenwert"). Die
        // Einheit "Tage" haengt mit etwas Abstand rechts am Eingabefeld
        // (.fm-input-einheit), statt Teil des Labeltexts zu sein.
        echo '<form method="post" action="action.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="retention_speichern">' . "\n";
        echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_label_fein')) . '</span>'
            . '<span class="fm-form-control"><input type="number" class="fm-input-tage" name="retention_tage_fein" min="1" max="' . FM\Metrics::RETENTION_MAX_TAGE . '" required value="'
            . (int)round($retention[300] / 86400) . '"><span class="fm-input-einheit">' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_tage_kurz')) . '</span></span></label>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_label_grob')) . '</span>'
            . '<span class="fm-form-control"><input type="number" class="fm-input-tage" name="retention_tage_grob" min="1" max="' . FM\Metrics::RETENTION_MAX_TAGE . '" required value="'
            . (int)round($retention[3600] / 86400) . '"><span class="fm-input-einheit">' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_tage_kurz')) . '</span></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn" data-speichern>' . FM\Ui\Layout::esc(FM\Lang::t('kopf.speichern')) . '</button>' . "\n";
        echo '</form>' . "\n";
    }

    // ---- Grenzen der Systemwerte (Charts) ------------------------------
    echo site_chart_grenzen_html(
        isset($daten['chart_grenzen']) ? $daten['chart_grenzen'] : null, (string)$site['id'], $csrf, FM\Rollen::darf($user, 'inhaber')
    );

    // ---- Meldungsaufbewahrung ------------------------------------------
    echo '<hr>' . "\n";
    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_meldungsaufbewahrung')) . '</h3>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.meldungsaufbewahrung_hinweis')) . '</p>' . "\n";
    $meldungenGesperrt = FM\Events::locked($cfgFallback);
    $meldungenTage = FM\Events::keepDaysFor($config, $cfgFallback);
    if ($meldungenGesperrt) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_gesperrt_hinweis')) . '</p>' . "\n";
    }
    if ($meldungenGesperrt || !FM\Rollen::darf($user, 'administrator')) {
        echo '<table class="fm-table"><thead><tr><th>' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_label_meldungen'))
            . '</th><th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_aufbewahrung')) . '</th></tr></thead><tbody>' . "\n";
        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_label_meldungen')) . '</td>'
            . '<td>' . FM\Ui\Layout::esc(FM\Lang::t('site.meldungen_tage', $meldungenTage)) . '</td></tr>' . "\n";
        echo '</tbody></table>' . "\n";
        if (!$meldungenGesperrt) {
            echo '<p class="fm-form-help fm-hinweis-abstand">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_keine_berechtigung')) . '</p>' . "\n";
        }
    } else {
        echo '<form method="post" action="action.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="meldungen_retention_speichern">' . "\n";
        echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_label_meldungen')) . '</span>'
            . '<span class="fm-form-control"><input type="number" class="fm-input-tage" name="meldungen_retention_tage" min="1" required value="'
            . $meldungenTage . '"><span class="fm-input-einheit">' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_tage_kurz')) . '</span></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn" data-speichern>' . FM\Ui\Layout::esc(FM\Lang::t('kopf.speichern')) . '</button>' . "\n";
        echo '</form>' . "\n";
    }

    // ---- Alarmmanagement: Standortvorgaben fuer Mindestdauer/Erinnerung ----
    require_once __DIR__ . '/../lib/Ui/AlarmReiter.php';
    echo FM\Ui\AlarmReiter::vorgabenBlock((string)$site['id'], $csrf, FM\Rollen::darf($user, 'administrator'),
        isset($daten['alarm_vorgaben']) ? $daten['alarm_vorgaben'] : array('dauer_s' => 300, 'erinnern_s' => 0));

    // ---- Miniserver Backups: Zeitplan + Aufbewahrung ----
    // "Backup aktivieren" ist seit 2026-09-06 ERSATZLOS entfallen
    // (Nutzerentscheidung): die Sicherungsfunktion ist je Standort IMMER
    // verfuegbar - "Backup jetzt erstellen" im Reiter "Auftraege" braucht
    // dafuer keine eigene Freigabe. Hier steht deshalb nur noch, WANN
    // automatisch gesichert wird (Zeitplan) und WIE VIELE Generationen dabei
    // aufgehoben werden (Aufbewahrung) - beides EIN Formular, EIN
    // Speichern-Knopf, wie bei "Aufbewahrung Messwerte" oben.
    echo '<hr>' . "\n";
    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_miniserver_backups')) . '</h3>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.miniserver_backups_hinweis')) . '</p>' . "\n";

    // Zeitplan (Wochentage/Uhrzeit wie im LoxBerry-Core-Vorbild
    // webfrontend/htmlauth/system/backup.cgi, Nutzerwunsch 2026-09-06) -
    // AUSDRUECKLICH ohne dessen Tag-des-Monats/Monat-"Wiederholung alle N
    // Wochen": laengster Zyklus ist eine Woche, siehe backup_zeitplan_
    // entscheiden() in action.php. site_zeitplan_parse() liest den
    // gespeicherten Cron-String zurueck; ein von Hand editierter oder sonst
    // vom Formular nicht erzeugbarer String zeigt sich als "nicht gesetzt"
    // statt verfaelscht dargestellt zu werden.
    $zeitplanCron = (isset($desired['backup']['cron']) && is_string($desired['backup']['cron']))
        ? $desired['backup']['cron'] : null;
    $zeitplan = site_zeitplan_parse($zeitplanCron);
    // Aufbewahrung (Backup::keepFor()-Vorgabe 7, server/lib/Backup.php) -
    // gilt UNABHAENGIG vom Zeitplan, weil manuelle Backups jederzeit
    // moeglich sind und genauso mitgezaehlt werden (Nutzerwunsch, im
    // Hilfetext unten erwaehnt).
    $keepAktuell = (isset($desired['backup']['keep']) && is_int($desired['backup']['keep']))
        ? $desired['backup']['keep'] : 7;
    // Statistiken/Logdateien (Nutzerwunsch 2026-09-09): getrennt
    // entscheidbar, Vorgabe fuer beide ist AUS - dieselbe Vorgabe wie
    // FM\Backup\Catalog::DEFAULT_SCOPE im Agenten. Vom Backup ausdruecklich
    // ausgenommen, seit sie 2026-08 wegen ihrer Groesse dort herausflogen -
    // jetzt optional, mit dem Server als Vorgabe.
    $scopeAktuell = (isset($desired['backup']['scope']) && is_array($desired['backup']['scope']))
        ? $desired['backup']['scope'] : array();
    $statsAktuell = !empty($scopeAktuell['stats']);
    $logsAktuell  = !empty($scopeAktuell['logs']);
    if (FM\Rollen::darf($user, 'administrator')) {
        // EIN .fm-form-row auf dem <form> selbst (nicht je Feld ein eigener
        // Wrapper) - dasselbe Muster wie das "Erzwinge 2FA"-Formular in
        // settings.php: nur so greift die CSS-Nachbarschaftsregel
        // .fm-form-label + .fm-form-help (fm.css), die einen Hilfetext direkt
        // UNTER sein Feld setzt. Ein eigener <div class="fm-form-row"> je
        // Feld haette ausserdem JEDEM Feld einen eigenen unteren Rahmen
        // gegeben (.fm-form-row { border-bottom: ... }), sichtbar als
        // Trennlinie vor dem Speichern-Knopf (Partner-Rueckmeldung).
        echo '<form method="post" action="action.php" class="fm-form-row" id="fm-anker-backup-zeitplan">' . "\n";
        echo '<input type="hidden" name="aktion" value="backup_zeitplan_speichern">' . "\n";
        echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label" for="fm-zeitplan-aktiv"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_aktiv_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="zeitplan_aktiv" value="1" id="fm-zeitplan-aktiv"'
            . ($zeitplan['aktiv'] ? ' checked' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '</span></label>' . "\n";
        echo '<label class="fm-form-label" for="fm-zeitplan-uhrzeit"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_uhrzeit_label')) . '</span>'
            . '<span class="fm-form-control"><input type="time" class="fm-input" name="zeitplan_uhrzeit" id="fm-zeitplan-uhrzeit" value="'
            . FM\Ui\Layout::esc($zeitplan['uhrzeit']) . '"></span></label>' . "\n";
        echo '<span class="fm-form-label"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_wochentage_label')) . '</span>' . "\n";
        echo '<span class="fm-form-control fm-zeitplan-wochentage">' . "\n";
        foreach (array('mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun') as $wtag) {
            $checked = isset($zeitplan['wochentage'][$wtag]) ? ' checked' : '';
            echo '<label class="fm-zeitplan-tag"><input type="checkbox" name="zeitplan_wochentag[]" value="'
                . $wtag . '"' . $checked . '> ' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_tag_' . $wtag)) . '</label>' . "\n";
        }
        echo '</span></span>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_hinweis')) . '</span>' . "\n";
        echo '<label class="fm-form-label" for="fm-zeitplan-keep"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_keep_label')) . '</span>'
            . '<span class="fm-form-control"><input type="number" class="fm-input-tage" name="zeitplan_keep" id="fm-zeitplan-keep" min="1" max="100" required value="'
            . (int)$keepAktuell . '"></span></label>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_keep_hinweis')) . '</span>' . "\n";
        echo '<label class="fm-form-label" for="fm-zeitplan-stats"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_stats_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="zeitplan_stats" value="1" id="fm-zeitplan-stats"'
            . ($statsAktuell ? ' checked' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '</span></label>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_stats_hinweis')) . '</span>' . "\n";
        echo '<label class="fm-form-label" for="fm-zeitplan-logs"><span class="fm-form-label-text">'
            . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_logs_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="zeitplan_logs" value="1" id="fm-zeitplan-logs"'
            . ($logsAktuell ? ' checked' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '</span></label>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_logs_hinweis')) . '</span>' . "\n";
        echo '<button type="submit" class="fm-btn" data-speichern>' . FM\Ui\Layout::esc(FM\Lang::t('kopf.speichern')) . '</button>' . "\n";
        echo '</form>' . "\n";
    } else {
        echo '<p class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.backup_zeitplan_label')) . '</p>' . "\n";
        if (!$zeitplan['aktiv']) {
            echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.backup_zeitplan_nicht_gesetzt')) . '</p>' . "\n";
        } else {
            echo '<p>' . FM\Ui\Layout::esc($zeitplan['uhrzeit']) . '</p>' . "\n";
        }
        echo '<p class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_keep_label')) . '</p>' . "\n";
        echo '<p>' . (int)$keepAktuell . '</p>' . "\n";
        echo '<p class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_stats_label')) . '</p>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t($statsAktuell ? 'common.ja' : 'common.nein')) . '</p>' . "\n";
        echo '<p class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.zeitplan_logs_label')) . '</p>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t($logsAktuell ? 'common.ja' : 'common.nein')) . '</p>' . "\n";
        echo '<p class="fm-form-help fm-hinweis-abstand">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_keine_berechtigung')) . '</p>' . "\n";
    }

    // ---- Speicherplatz -------------------------------------------------
    // Gilt fuer die GESAMTE Dateiablage des Standorts, nicht nur Backups -
    // siehe FM\Storage/BackupStore::sizeOf(). Nur das Formular selbst ist
    // ab Rolle Administrator und bei config.php-Sperre eingeschraenkt,
    // dasselbe Muster wie "Aufbewahrung Messwerte" oben.
    //
    // Reihenfolge UNTER dem Formelement (Nutzerwunsch, exakt in dieser
    // Reihenfolge): Hilfetext ("leer lassen ...") direkt darunter, dann mit
    // sichtbarem Abstand der Balken, danach der Belegt-Text ("X von Y
    // belegt"). Alle drei stecken zusammen mit der Eingabe-Zeile in
    // .fm-storage-spalte (display:inline-flex, flex-direction:column) -
    // keins von ihnen hat ein eigenes Breitenmass, "align-items: stretch"
    // (Vorgabe einer Flex-Spalte) zieht sie deshalb auf die Breite des
    // einzigen Geschwisters mit echtem Inhalt (.fm-storage-eingabe), kein
    // geratener Pixelwert noetig.
    echo '<hr>' . "\n";
    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('site.h3_speicher')) . '</h3>' . "\n";
    echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('site.speicher_hinweis')) . '</p>' . "\n";
    $storageGesperrt = FM\Storage::locked($cfgFallback);
    $storageLimit    = FM\Storage::limitFor($config, $cfgFallback);
    $storageBelegt   = isset($daten['einstellungen']['belegt']) ? (int)$daten['einstellungen']['belegt'] : 0;

    if ($storageGesperrt) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_gesperrt_hinweis')) . '</p>' . "\n";
    }
    if ($storageGesperrt || !FM\Rollen::darf($user, 'administrator')) {
        echo '<p class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.speicher_label')) . '</p>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc($storageLimit !== null
            ? FM\Ui\Layout::groesse($storageLimit) : FM\Lang::t('site.speicher_unbegrenzt')) . '</p>' . "\n";
        echo site_storage_unterhalb_html($storageBelegt, $storageLimit, false);
        if (!$storageGesperrt) {
            echo '<p class="fm-form-help fm-hinweis-abstand">' . FM\Ui\Layout::esc(FM\Lang::t('site.retention_keine_berechtigung')) . '</p>' . "\n";
        }
    } else {
        list($storageVorWert, $storageVorEinheit) = site_storage_vorbelegung($storageLimit);
        echo '<form method="post" action="action.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="storage_speichern">' . "\n";
        echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($site['id']) . '">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('site.speicher_label')) . '</span>'
            . '<span class="fm-form-control"><span class="fm-storage-spalte">'
            . '<span class="fm-storage-eingabe"><input type="number" class="fm-input-tage" name="storage_wert" min="0" step="0.001" value="'
            . FM\Ui\Layout::esc($storageVorWert) . '">'
            . '<select name="storage_einheit">'
            . '<option value="MB"' . ($storageVorEinheit === 'MB' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_mb')) . '</option>'
            . '<option value="GB"' . ($storageVorEinheit === 'GB' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('site.einheit_gb')) . '</option>'
            . '</select></span>'
            . site_storage_unterhalb_html($storageBelegt, $storageLimit, true)
            . '</span></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn" data-speichern>' . FM\Ui\Layout::esc(FM\Lang::t('kopf.speichern')) . '</button>' . "\n";
        echo '</form>' . "\n";
    }

    echo '</div>' . "\n";

    echo '</div>' . "\n"; // .fm-card

    // fm-karte.js ist dieselbe Datei wie auf index.php/miniserver.php - fm.js
    // ruft window.FMKarte.init() auf, nicht die Datei selbst (siehe deren
    // Kopfkommentar).
    echo '<script src="assets/leaflet-1.9.4.js"></script>' . "\n";
    echo '<script src="assets/fm-karte.js?v=' . FM\Ui\Layout::assetVersion('fm-karte.js') . '"></script>' . "\n";

    // ECharts (server/ui/assets/, keine CDN-Bindung) - fuer den Reiter
    // "Charts" (charts-view.js ruft window.FMCharts.verlaufMini() je Karte
    // auf). Unbedingt eingebunden, nicht nur wenn $tab==='charts': alle
    // Tabpanels dieser Seite liegen gleichzeitig im DOM, der Reiterwechsel
    // laedt nicht nach - genau der Fund, den miniserver.php schon einmal
    // beim LoxBerry hatte ("initCharts() bricht ohne window.FMCharts still
    // ab, kein Fehler, keine Diagramme"). Hier bricht charts-view.js NICHT
    // still ab (kein try/catch um den Aufruf), sondern faengt den
    // TypeError im umgebenden Promise-catch und zeigt "Keine auswertbare
    // Antwort vom Server" - fachlich derselbe fehlende Import, nur eine
    // andere sichtbare Folge.
    echo '<script src="assets/echarts-5.6.0.min.js?v=' . FM\Ui\Layout::assetVersion('echarts-5.6.0.min.js') . '"></script>' . "\n";
    echo '<script src="assets/fm-charts.js?v=' . FM\Ui\Layout::assetVersion('fm-charts.js') . '"></script>' . "\n";

    if ($tresorSichtbar && FM\Rollen::darf($user, 'betrachter_backup')) {
        FM\Ui\VaultPanel::skripte();
    }
    // Masterpasswort-Popup fuer versiegelte Backups (wie in miniserver.php).
    if (isset($reiter['backups']) && FM\Rollen::darf($user, 'betrachter_backup')) {
        echo FM\Ui\TresorSchluessel::popup($csrf);
        echo FM\Ui\TresorSchluessel::skripte(!$tresorSichtbar);
    }

    echo FM\Ui\Layout::foot();
}

if (!defined('FM_UI_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    // Loxone-Firmware-Hinweis (Spec 2026-10-30): Stand einmal je Seite.
    FM\Ui\Firmware::vorbereiten($pdo, $cfg);

    // Session zuerst - bevor irgendetwas gelesen wird.
    $session = FM\Ui\Layout::requireSession($pdo);
    $user    = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$session['user_id']), $pdo);

    $siteId = isset($_GET['id']) ? (string)$_GET['id'] : '';
    $tab    = isset($_GET['tab']) ? (string)$_GET['tab'] : 'live';
    // Alter Reiterschluessel (Lesezeichen, Verlauf): heisst jetzt 'tresor'.
    if ($tab === 'zugangsdaten') {
        $tab = 'tresor';
    }
    // Ergebniscode und "Mein Konto"-Flash teilen sich denselben
    // Sitzungs-Slot, EINMAL gelesen (FM\Ui\Layout::flashLesen()) - $msg
    // steht seit Nutzerwunsch nicht mehr in der Adresse (?msg=...), $tab/
    // $siteId bleiben dort (reine Navigation, verlinkbar).
    $flash     = FM\Ui\Layout::flashLesen($pdo);
    $msg       = $flash['msg'];
    // Nur fuer die Sammelaktionen ausgewertet (Nutzerwunsch "Alle
    // quittieren"/"Alle loeschen") - site_msg_banner() nennt darueber die
    // tatsaechliche Anzahl statt eines unbestimmten "Meldungen ...".
    $msgAnzahl = $flash['n'];

    $now   = time();
    $daten = FM\Ui\Site::daten($pdo, $siteId, $now);

    // Rollen pro Standort (2026-09-17): derselbe Fehlercode wie ein
    // unbekannter Standort - kein eigener Code, der verraten wuerde, dass
    // es den Standort gibt, nur eben nicht fuer diesen Nutzer (Spec
    // Abschnitt 5). VOR der Speicherplatzberechnung, die sich sonst fuer
    // einen Standort ausfuehren wuerde, den der Nutzer gar nicht sehen darf.
    if (!empty($daten['site']) && !FM\Rollen::darfAmStandort($user, $siteId, 'betrachter', $pdo)) {
        $daten['site'] = null;
    }

    // Belegter Speicherplatz (FM\Storage) - AUSSERHALB Site::daten(), das
    // bleibt eine reine Datenbankfunktion ohne Dateisystem-/config.php-
    // Abhaengigkeit. Ein rekursiver Verzeichnis-Scan lohnt sich nur, wenn es
    // ueberhaupt einen Standort gibt (leeres 'site' unten fuehrt zu 404).
    if (!empty($daten['site'])) {
        $bsGroesse = new FM\BackupStore(isset($cfg['storage_dir']) && is_string($cfg['storage_dir']) ? $cfg['storage_dir'] : '');
        $daten['einstellungen']['belegt'] = FM\Storage::belegt($pdo, $bsGroesse, $siteId, $now);
    }

    if (empty($daten['site'])) {
        FM\Ui\Layout::nichtGefunden($pdo, $cfg, $user, 'site', $flash['konto']);
    }

    $sid  = FM\Ui\Layout::sid();
    $csrf = FM\Ui\Layout::csrfToken($sid);

    // Rollen pro Standort (2026-09-17): site_seite_rendern() bleibt eine
    // reine Funktion ohne Datenbankzugriff (siehe t_47_site.php-Kommentar).
    // Die fuer DIESEN Standort wirksame Rolle wird deshalb hier, VOR dem
    // Aufruf, berechnet und ersetzt 'rolle' in der Kopie, die die
    // Rollenschranken innerhalb der Funktion (Backup-Reiter, Aktionen,
    // Stummschalten, Miniserver-Verwaltung) UND Layout::head()/Meldungen::
    // rendern() (beide werden innerhalb mit demselben $user aufgerufen)
    // auswerten - auf einer Standort-Detailseite ist die "wirksame Rolle
    // fuer diesen Standort" die richtige Kennzahl fuer die Kopfzeile.
    $userAmStandort = $user;
    $userAmStandort['rolle'] = FM\Rollen::rolleAmStandort($user, $siteId, $pdo);

    // Passwort Tresor im neuen Tab: nackte Seite ohne Kopf und Menue.
    $tresorSichtbar = FM\Ui\VaultApi::reiterSichtbar($pdo, $user, $siteId);
    if ($tab === 'tresor' && $tresorSichtbar && isset($_GET['fenster']) && $_GET['fenster'] === '1') {
        site_tresor_fenster_rendern(
            $daten, $userAmStandort, $csrf, FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg)
        );
        exit;
    }

    require_once __DIR__ . '/../lib/AlarmRegel.php';
    $daten['alarm_vorgaben'] = FM\AlarmRegel::vorgaben($pdo, $siteId, $daten['einstellungen']['config']);
    $daten['chart_grenzen'] = array(
        'vorgabe' => FM\Chart::vorgabe($pdo),
        'eigene'  => FM\Chart::standortGrenzen($pdo, $siteId),
        'wirksam' => FM\Chart::wirksam($pdo, $cfg, $siteId),
    );
    // Anzahlen fuer die Folgenliste der Loeschabfrage (Vorlage E).
    $daten['ms_folgen'] = FM\Ui\Loeschfolgen::miniserver($pdo, $siteId);
    // Reiter Backups: versiegelte Backups laden ueber das Masterpasswort
    // (Spec 2026-10-21-backup-tresor, 5), ohne Tresor entsteht keins.
    $daten['tresor_da'] = FM\Vault::oeffentlich($pdo, $siteId) !== null;
    // Gateways des Standorts (Spec 2026-10-06-mehrere-geraete, Variante B)
    // und je Miniserver sein Gateway. Fernwartung nur auf der Seite des
    // Gateways (Nutzerwunsch 2026-10-07).
    // Standortzeile (nur last_seen) und Meldungsschwere stehen schon in $daten.
    $daten['gateways'] = FM\Ui\Gateways::zeilen($pdo, $siteId, $now, FM\Ui\Gateways::vorab(
        $pdo, array($daten['site']), array($siteId => $daten['schwere_je_msno'])
    )[$siteId]);
    $daten['ms_zuordnung'] = FM\Nummern::miniserverZuordnung($pdo, $siteId);

    site_seite_rendern(
        $daten, $tab, $msg, $csrf, $userAmStandort, $now, $msgAnzahl, $flash['konto'],
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg), $cfg,
        true,
        true,
        true,
        FM\Ui\ElementBanner::html($pdo, $cfg, $user, $csrf),
        true,
        true
    );
    exit;
}
