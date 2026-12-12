<?php
// Banner "Neue Bausteindaten" (Spec 2026-09-21-elementdatei, Abschnitt 6).
//
// Sobald die Analyse der Kundenanlage abgeschlossen ist (keine offene Zeile
// mehr in fm_element_pruefung) und elements_custom.json ungemeldete
// Eintraege enthaelt, bekommt ein Administrator einen Streifen unter dem
// Seitenkopf: "N neue Bausteintypen ermittelt - senden?" mit Ja und Nein.
//
// DIESE KLASSE IST DER EINZIGE ORT, AN DEM DATEN DIESES SERVERS FREIWILLIG
// NACH DRAUSSEN GEHEN. Der Bericht wird deshalb ueber eine POSITIVLISTE
// gebaut (typ, art, live, am) statt die Eintraege der Datei durchzureichen:
// Was spaeter einmal zusaetzlich in einem Eintrag landet - eine
// Standortkennung, ein Bausteinname, eine Seriennummer -, kommt so gar
// nicht erst in die Naehe der Mail. Eine Durchreiche mit Schwarzliste waere
// die Sorte Entscheidung, die genau einmal falsch sein muss.
//
// Die Typnamen aus dem woechentlichen Import erreichen hier zum ersten Mal
// eine Ausgabe (Task-5-Bericht, I1): sie duerfen HTML-Zeichen enthalten,
// und sie werden nicht gefiltert. Deshalb gilt im Markup Layout::esc(), im
// JSON JSON_HEX_TAG und in der Adresse rawurlencode() - jeweils am
// Ausgabeort, nicht an der Quelle.
declare(strict_types=1);

namespace FM\Ui;

use PDO;
use FM\Lang;
use FM\Rollen;
use FM\ElementAnalyse;

require_once __DIR__ . '/../Meta.php';
require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Rollen.php';
require_once __DIR__ . '/../ElementAnalyse.php';
require_once __DIR__ . '/../Version.php';

final class ElementBanner
{
    /** Schluessel in fm_meta, unter dem ein "Nein" festgehalten wird. */
    const META_KEY = 'elemente_hinweis';

    /** Kleinste Rolle, die den Banner ueberhaupt sieht (Spec 6). */
    const MINDESTROLLE = 'administrator';

    /**
     * Grenze fuer die fertige mailto:-Adresse. Die Spec nennt "ca. 1800
     * Zeichen": Ein mailto: laeuft durch Browser, Betriebssystem und
     * Mailprogramm, und jedes davon hat eine eigene, nirgends zugesicherte
     * Obergrenze (der kleinste verbreitete Wert liegt bei rund 2000). Wer
     * darueber kommt, bekommt keinen Fehler, sondern eine stillschweigend
     * abgeschnittene Mail - deshalb ist die Grenze bewusst niedrig, und
     * oberhalb gibt es die Datei zum Anhaengen statt eines Versuchs.
     */
    const MAILTO_MAX = 1800;

    /** Vorgabe-Empfaenger (Spec Abschnitt 9), ueberschreibbar in config.php. */
    const STANDARD_MAIL = 'info@smartfleetmanager.de';

    /** Version des Berichts - damit der Autor spaeter eine Form unterscheiden kann. */
    const BERICHT_VERSION = 1;

    /** Mindestabstand zwischen zwei Eintraegen ins Fehlerlog, siehe meldeEinmal(). */
    const LOG_PAUSE = 60;

    /** @var int Zeitpunkt des letzten Logeintrags dieses Prozesses (0 = noch keiner). */
    private static $logZeit = 0;

    /** @var string Text des letzten Logeintrags dieses Prozesses. */
    private static $logText = '';

    /**
     * Alle Sprachschluessel dieser Funktion, ohne das Praefix "elemente.".
     * Die Fehlertexte heissen "fehler_<code>", damit das Skript aus dem
     * Antwortcode ohne eine zweite Zuordnungstabelle den Text findet.
     */
    const TEXTE = array(
        'banner_text', 'banner_ziel', 'ja', 'nein', 'inhalt_anzeigen', 'inhalt_ausblenden',
        'sendet', 'gesendet', 'rueckfall', 'rueckfall_ohne_grund', 'vorschau_an', 'vorschau_betreff',
        'mail_betreff', 'mail_text', 'mail_text_server', 'mail_hinweis',
        'fehler', 'fehler_methode', 'fehler_sitzung', 'fehler_csrf',
        'fehler_berechtigung', 'fehler_ungueltig', 'fehler_leer', 'fehler_schreibfehler',
        'fehler_nicht_abgeschlossen', 'fehler_bereits_gemeldet',
    );

    /** Antwortcodes der Endpunkte, in derselben Reihenfolge wie die Texte oben. */
    const CODES = array(
        'methode', 'sitzung', 'csrf', 'berechtigung', 'ungueltig', 'leer',
        'schreibfehler', 'nicht_abgeschlossen', 'bereits_gemeldet',
    );

    /**
     * Empfaengeradresse. Alles, was keine klar gueltige Adresse ist, faellt
     * auf die Vorgabe zurueck - eine kaputte Angabe in config.php soll den
     * Knopf nicht unbrauchbar machen, und eine Adresse mit Zeilenumbruch
     * darin waere der Weg, einem mailto: einen zweiten Kopf unterzuschieben.
     */
    public static function empfaenger(array $cfg): string
    {
        if (!isset($cfg['elemente_mail']) || !is_string($cfg['elemente_mail'])) {
            return self::STANDARD_MAIL;
        }
        $a = trim($cfg['elemente_mail']);
        if ($a === '' || strlen($a) > 190) {
            return self::STANDARD_MAIL;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $a) === 1) {
            return self::STANDARD_MAIL;
        }
        if (filter_var($a, FILTER_VALIDATE_EMAIL) === false) {
            return self::STANDARD_MAIL;
        }
        return $a;
    }

    /** Dateiname des Downloads - auch in der Kurzmail genannt, damit beide zusammenpassen. */
    public static function dateiname(int $now): string
    {
        return 'elements_custom_' . gmdate('Y-m-d', $now) . '.json';
    }

    private static function modus(array $user): string
    {
        return (isset($user['rolle_modus']) && is_string($user['rolle_modus'])) ? $user['rolle_modus'] : 'global';
    }

    /**
     * Billige Vorpruefung OHNE Datenbank: Kann diese Rolle den Banner
     * ueberhaupt sehen? Im Modus 'pro_standort' laesst sich das ohne
     * Abfrage nicht entscheiden, dort gilt "vielleicht" - die endgueltige
     * Antwort gibt rolleReicht(). Der Zweck ist allein, dass ein
     * angemeldeter Betrachter auf JEDER Seite ohne einen einzigen
     * Datei- oder Datenbankzugriff davonkommt.
     */
    public static function rolleMoeglich(array $user): bool
    {
        if (self::modus($user) === 'pro_standort' && !Rollen::istInhaber($user)) {
            return true;
        }
        return Rollen::darf($user, self::MINDESTROLLE);
    }

    /**
     * Die eigentliche Rollenfrage. Der Banner haengt an KEINEM Standort -
     * elements_custom.json gehoert der Installation, nicht einem Standort
     * (siehe ElementAnalyse) -, also zaehlt die hoechste Rolle, die der
     * Nutzer irgendwo hat. Ein Administrator an einem einzigen Standort
     * darf melden; ein Betrachter an zwanzig nicht.
     */
    public static function rolleReicht(array $user, PDO $pdo): bool
    {
        if (self::modus($user) !== 'pro_standort' || Rollen::istInhaber($user)) {
            return Rollen::darf($user, self::MINDESTROLLE);
        }
        $standorte = Rollen::standorteVon($user, $pdo);
        if ($standorte === null) {
            return Rollen::darf($user, self::MINDESTROLLE);
        }
        foreach ($standorte as $rolle) {
            if (Rollen::darf(array('rolle' => $rolle), self::MINDESTROLLE)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Die Eintraege, die in Mail und Export gehoeren: alles Ungemeldete
     * PLUS alles, was HEUTE gemeldet wurde.
     *
     * Das "plus heute" ist kein Komfort, sondern der Grund, warum beide
     * Wege dieselbe Datei sehen: "Ja" vermerkt die Eintraege sofort als
     * gemeldet und erst danach laedt der Browser elemente-export.php - ohne
     * diese Regel waere die heruntergeladene Datei leer, also genau in dem
     * Fall wertlos, fuer den es sie gibt (Bericht zu lang fuer mailto:).
     */
    public static function auswahl(array $cfg, int $now): array
    {
        $heute = gmdate('Y-m-d', $now);
        $aus   = array();
        foreach (ElementAnalyse::custom($cfg) as $typ => $e) {
            // Dieselbe Schranke wie in ElementAnalyse::ungemeldet(): Was
            // kein Ergebnis ist (nie geantwortet, blankes "unbekannt"),
            // gehoert weder in den Banner noch in den Bericht - sonst
            // enthielte die Mail Zeilen ohne jeden Inhalt.
            if (!is_array($e) || !ElementAnalyse::meldenswert($e)) {
                continue;
            }
            $g = isset($e['gemeldet']) ? $e['gemeldet'] : false;
            if ($g !== false && $g !== '' && $g !== $heute) {
                continue;
            }
            $aus[(string)$typ] = $e;
        }
        return $aus;
    }

    /**
     * Der Bericht - POSITIVLISTE, siehe Klassenkommentar. Je Typ genau
     * vier Felder: Typkennung, Art, die gelieferten Live-Namen und das
     * Messdatum. Kein Anzeigename (der steht ohnehin beim Autor), kein
     * Vermerk, keine Ausgangsbeschreibung, nichts aus der Anlage.
     *
     * Das Messdatum bleibt ISO-Text: Es ist hier Nutzlast, keine Anzeige -
     * Layout::zeit() waere an dieser Stelle falsch.
     */
    public static function bericht(array $eintraege): array
    {
        $typen = array();
        foreach ($eintraege as $typ => $e) {
            $live = array();
            if (is_array($e) && isset($e['ausgaenge']) && is_array($e['ausgaenge'])) {
                foreach ($e['ausgaenge'] as $a) {
                    if (is_array($a) && isset($a['live']) && is_string($a['live']) && $a['live'] !== '') {
                        $live[] = $a['live'];
                    }
                }
            }
            $typen[] = array(
                'typ'  => (string)$typ,
                'art'  => (is_array($e) && isset($e['art']) && is_string($e['art'])) ? $e['art'] : '',
                'live' => $live,
                'am'   => (is_array($e) && isset($e['gemessen_am']) && is_string($e['gemessen_am'])) ? $e['gemessen_am'] : '',
            );
        }
        usort($typen, function (array $a, array $b): int {
            return strcmp($a['typ'], $b['typ']);
        });
        return array('v' => self::BERICHT_VERSION, 'typen' => $typen);
    }

    /**
     * EINE Kodierung fuer beide Wege (Mailtext und Downloaddatei), damit
     * der Anhang und die Mail nie verschiedene Staende zeigen.
     *
     * JSON_HEX_*: Ein Typname darf HTML-Zeichen tragen. Der Text landet in
     * einer Adresse, in einem Mailprogramm und moeglicherweise irgendwann
     * in einer Webansicht des Autors - kodierte spitze Klammern kosten
     * nichts und nehmen der Frage die Schaerfe.
     */
    public static function berichtJson(array $bericht): string
    {
        $j = json_encode($bericht, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return ($j === false) ? '{"v":' . self::BERICHT_VERSION . ',"typen":[]}' : $j;
    }

    /**
     * Fingerabdruck einer Typmenge - der Merker hinter "Nein". Gespeichert
     * wird der Hash, nicht die Liste: Die Liste kann 2000 Namen lang sein
     * und stuende dann in einer TEXT-Spalte, die bei jedem Seitenaufbau
     * gelesen wird.
     */
    public static function hash(array $eintraege): string
    {
        $menge = array();
        foreach ($eintraege as $typ => $e) {
            $t = strtoupper(trim((string)$typ));
            if ($t === '') {
                continue;
            }
            // Der INHALT gehoert dazu, nicht nur der Name: Ein Typ, der
            // beim Ablehnen nur als "nicht erreichbar" dastand und spaeter
            // wirklich gemessen wird, ist etwas anderes - und muss den
            // Banner zurueckbringen. Ueber die blossen Namen gebildet,
            // haette derselbe Hash die echte Messung fuer immer
            // verschluckt.
            $menge[$t] = $t . '=' . (is_array($e) ? ElementAnalyse::inhaltsMerkmal($e) : '');
        }
        ksort($menge);
        return sha1(implode("\n", $menge));
    }

    /** Der zuletzt abgelehnte Stand, oder '' (nie abgelehnt / unlesbar). */
    public static function abgelehnt(PDO $pdo): string
    {
        $v = \FM\Meta::get($pdo, self::META_KEY);
        if (!is_string($v) || $v === '') {
            return '';
        }
        $a = json_decode($v, true);
        return (is_array($a) && isset($a['h']) && is_string($a['h'])) ? $a['h'] : '';
    }

    /**
     * Haelt ein "Nein" fest. Gespeichert werden Hash, Anzahl und Zeitpunkt -
     * keine Typnamen (der Merker soll so wenig wissen wie moeglich).
     */
    public static function abgelehntSetzen(PDO $pdo, string $hash, int $anzahl, int $now): bool
    {
        $v = json_encode(array('h' => $hash, 'n' => $anzahl, 'at' => $now));
        if ($v === false) {
            return false;
        }
        \FM\Meta::set($pdo, self::META_KEY, $v);
        return true;
    }

    /**
     * Soll der Banner erscheinen, und mit welcher Zahl?
     *
     * Die Reihenfolge der Pruefungen ist eine Leistungsentscheidung: Diese
     * Funktion laeuft bei JEDEM Seitenaufbau. Zuerst die reine
     * Rollenpruefung (kein Zugriff), dann die Datei (eine Installation ohne
     * elements_custom.json ist damit fertig, ohne die Datenbank zu
     * belasten), dann erst die beiden Abfragen.
     *
     * @return array{zeigen:bool,n:int,typen:array}
     */
    public static function zustand(PDO $pdo, array $cfg, array $user): array
    {
        $leer = array('zeigen' => false, 'n' => 0, 'typen' => array());
        if (!self::rolleMoeglich($user)) {
            return $leer;
        }
        $offen = ElementAnalyse::ungemeldet($cfg);
        if (count($offen) === 0) {
            return $leer;
        }
        if (!self::rolleReicht($user, $pdo)) {
            return $leer;
        }
        if (!ElementAnalyse::abgeschlossen($pdo)) {
            return $leer;
        }
        $typen = array();
        foreach (array_keys($offen) as $t) {
            $typen[] = (string)$t;
        }
        sort($typen);
        // Der Merker haengt an den EINTRAEGEN, nicht an der Namensliste
        // (siehe hash()) - die Namen daneben sind nur die Anzeige.
        if (self::abgelehnt($pdo) === self::hash($offen)) {
            return $leer;
        }
        return array('zeigen' => true, 'n' => count($typen), 'typen' => $typen);
    }

    /**
     * Das Markup des Streifens - leer, wenn er nicht gezeigt wird.
     *
     * FAIL-OPEN, und das ist der Punkt: Diese Funktion haengt in jedem
     * Seitenkopf. Eine fehlende Tabelle (Bestandsinstallation vor der
     * Migration), eine nicht lesbare Datei, ein kaputtes JSON - nichts
     * davon darf eine Seite unbenutzbar machen. Im Zweifel steht kein
     * Banner da, und der Server laeuft weiter.
     *
     * KEINE Klasse fm-banner: initDismissableBanners() in fm.js haengt an
     * jede .fm-banner ein X, das sie ersatzlos entfernt. Hier waere das ein
     * drittes, stilles "Nein", das nichts vermerkt - beim naechsten
     * Seitenaufruf stuende der Banner wieder da.
     */
    public static function html(PDO $pdo, array $cfg, array $user, string $csrf): string
    {
        try {
            $z = self::zustand($pdo, $cfg, $user);
            if (!$z['zeigen']) {
                return '';
            }
            // Fehlertexte nach ANTWORTCODE, damit das Skript
            // texte[antwort.code] nachschlagen kann (siehe TEXTE).
            $texte = array('fehler' => Lang::t('elemente.fehler'));
            foreach (self::CODES as $c) {
                $texte[$c] = Lang::t('elemente.fehler_' . $c);
            }
            foreach (array('inhalt_anzeigen', 'inhalt_ausblenden', 'sendet', 'gesendet', 'rueckfall',
                           'rueckfall_ohne_grund') as $k) {
                $texte[$k] = Lang::t('elemente.' . $k);
            }
            $json = json_encode($texte, JSON_UNESCAPED_UNICODE);

            $html  = '<div class="fm-elemente-streifen">' . "\n";
            $html .= '<div class="fm-elemente-banner" id="fm-elemente-banner" role="status"'
                . ' data-csrf="' . Layout::esc($csrf) . '"'
                . ' data-texte="' . Layout::esc($json === false ? '{}' : $json) . '">' . "\n";
            $html .= '<div class="fm-elemente-banner-text" data-elemente="text">'
                . '<p>' . Layout::esc(Lang::t('elemente.banner_text', $z['n'])) . '</p>'
                . '<p class="fm-elemente-banner-ziel">' . Layout::esc(Lang::t('elemente.banner_ziel', self::empfaenger($cfg))) . '</p>'
                . '</div>' . "\n";
            // Reihenfolge Ja, Nein, Inhalt anzeigen (Nutzerwunsch 2026-10-31).
            $html .= '<div class="fm-elemente-banner-knoepfe" data-elemente="knoepfe">' . "\n";
            $html .= '<button type="button" class="fm-btn" data-elemente="ja">'
                . Layout::esc(Lang::t('elemente.ja')) . '</button>' . "\n";
            $html .= '<button type="button" class="fm-btn fm-btn-sekundaer" data-elemente="nein">'
                . Layout::esc(Lang::t('elemente.nein')) . '</button>' . "\n";
            $html .= '<button type="button" class="fm-btn fm-btn-sekundaer" data-elemente="inhalt" aria-expanded="false">'
                . Layout::esc(Lang::t('elemente.inhalt_anzeigen')) . '</button>' . "\n";
            $html .= '</div>' . "\n";
            $html .= '<p class="fm-elemente-banner-meldung" data-elemente="meldung" hidden></p>' . "\n";
            $html .= '<pre class="fm-elemente-banner-inhalt" data-elemente="inhalt-text" hidden></pre>' . "\n";
            $html .= '</div>' . "\n";
            $html .= '</div>' . "\n";
            return $html;
        } catch (\Throwable $e) {
            self::meldeEinmal($e->getMessage());
            return '';
        }
    }

    /**
     * Fehlerlog mit Riegel. Diese Funktion haengt in JEDEM Seitenkopf: Ist
     * die Ursache dauerhaft (fehlende Tabelle auf einer Bestandsinstallation,
     * unlesbare Datei), schriebe ein ungebremstes error_log() bei jedem
     * Seitenaufruf eine Zeile - bei einem Partner mit offener Uebersicht
     * alle 15 Sekunden eine, rund um die Uhr. Ein volllaufendes Fehlerlog
     * ist auf Shared Hosting ein groesserer Schaden als der Fehler, den es
     * meldet (dieselbe Ueberlegung wie beim 256-KB-Riegel des Agent-Logs).
     *
     * Zwei Regeln: DIESELBE Meldung kommt je Prozess genau einmal, und
     * ueberhaupt hoechstens eine Meldung je LOG_PAUSE. Ein Prozess lebt auf
     * Shared Hosting nur einen Seitenaufbau lang - die Sperre wirkt also
     * vor allem gegen mehrfache Aufrufe innerhalb einer Anfrage; gegen
     * Dauerfeuer ueber viele Anfragen hilft sie nicht, und das ist bewusst
     * so: ein zweiter Zustand in fm_meta waere genau der Fehler, den
     * Metrics::recordBgFailure() einmal gemacht hat (ein Schreibversuch als
     * Antwort auf einen fehlgeschlagenen Schreibversuch).
     */
    private static function meldeEinmal(string $text): void
    {
        $now = time();
        if (self::$logZeit > 0 && self::$logText === $text) {
            return;
        }
        if (self::$logZeit > 0 && ($now - self::$logZeit) < self::LOG_PAUSE) {
            return;
        }
        self::$logZeit = $now;
        self::$logText = $text;
        error_log('FM ElementBanner: ' . $text);
    }

    /**
     * Text der Mail: erklaerender Vorspann, Leerzeile, dann der Bericht
     * (oder der Hinweis auf die Datei zum Anhaengen).
     *
     * Ohne den Vorspann bestand die Mail nur aus JSON: Der Absender wusste
     * nicht, was er schickt, und der Empfaenger nicht, was er bekommt
     * (Nutzerfund 2026-10-30). Der Bericht steht danach in einem Stueck;
     * tools/build-elemente.pl --bericht sucht ihn ab '{"v":' und vertraegt
     * den Vorspann, Zitatzeichen und Umbrueche des Mailprogramms.
     */
    public static function mailText(string $version, string $nutzlast): string
    {
        return Lang::t('elemente.mail_text', $version) . "\n\n" . $nutzlast;
    }

    /**
     * Die Mail, die der Server selbst verschickt ("Ja", seit 2026-10-31),
     * und ihre Vorschau ("Inhalt anzeigen"): Vorspann ohne "bitte
     * absenden", Leerzeile, der vollstaendige Bericht - ohne Laengengrenze.
     * Der Vorspann enthaelt wie mail_text keine "{" (Suche des Werkzeugs).
     *
     * @return array{an:string,betreff:string,text:string}
     */
    public static function serverMail(array $cfg, array $eintraege): array
    {
        return array(
            'an'      => self::empfaenger($cfg),
            'betreff' => Lang::t('elemente.mail_betreff'),
            'text'    => Lang::t('elemente.mail_text_server', \FM\Version::aktuell()) . "\n\n"
                . self::berichtJson(self::bericht($eintraege)),
        );
    }

    /**
     * Baut die mailto:-Adresse (RFC 6068). Das "@" bleibt unkodiert - es
     * ist dort erlaubt und jedes Mailprogramm zeigt die Adresse damit
     * lesbar an -, alles andere geht durch rawurlencode(), auch die
     * Adresse selbst: FILTER_VALIDATE_EMAIL laesst im lokalen Teil
     * Zeichen zu ("&", "?", "%"), die sonst die Adresse zerlegten.
     */
    public static function mailto(string $to, string $betreff, string $text): string
    {
        return 'mailto:' . str_replace('%40', '@', rawurlencode($to))
            . '?subject=' . rawurlencode($betreff)
            . '&body=' . rawurlencode($text);
    }
}
