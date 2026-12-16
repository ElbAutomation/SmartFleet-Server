<?php
// Seitengeruest der Partner-UI: Kopf, Navigation, Fuss, und die
// HTML-Maskierung, die von jeder Seite benutzt wird.
//
// Diese Oberflaeche ist von LoxBerry vollstaendig unabhaengig (Spec 7.0):
// kein lbheader, keine /system/css/-Dateien, keine LoxBerry-Bibliothek. Der
// Servercode ist beim Hoster und auf einem LoxBerry identisch.
declare(strict_types=1);

namespace FM\Ui;

use PDO;
use FM\Lang;
use FM\Session;
use FM\Rollen;
use FM\Auth;
use FM\Totp;

require_once __DIR__ . '/Popup.php';
require_once __DIR__ . '/../Session.php';
require_once __DIR__ . '/../Rollen.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Version.php';
require_once __DIR__ . '/../Auth.php';
require_once __DIR__ . '/../Totp.php';

final class Layout
{
    // Name des Cookies mit der Sitzungs-ID (Klartext, siehe FM\Session).
    const SID_COOKIE = 'fm_sid';

    /**
     * Hinweis "neue Version" (UpdateHinweis): requireSession() merkt die
     * Verbindung, head() rendert ihn mit der Rolle aus $user - ohne eigene
     * Abfrage der Rolle und nicht auf Seiten ohne Kopf (M17).
     */
    private static $updatePdo = null;
    // Name des Cookies mit der Farbwahl - gesetzt von fm.js, gelesen hier,
    // damit die Seite nicht erst hell aufblitzt und dann dunkel wird.
    const THEME_COOKIE = 'fm_theme';

    // Eintraege der oberen Navigation: Schluessel => ['lang' =>
    // Uebersetzungsschluessel der Beschriftung (Lang::t()), 'mindestrolle' =>
    // kleinste Rolle, die den Punkt ueberhaupt SIEHT, oder null fuer "jede
    // Rolle"]. Der Schluessel selbst ist der Wert, den eine Seite als $aktiv
    // uebergibt.
    //
    // 'fleet' zeigt Standorte (ein Standort = ein Kunde, ein LoxBerry,
    // beliebig viele Miniserver), 'miniserver' die flache Sicht auf alle
    // Miniserver zusammen - das ist es, was der Partner als "die Flotte"
    // versteht, auch wenn der interne Klassenname Ui\Fleet historisch beim
    // Standort geblieben ist. Weitere Funktionen ergaenzen diese Liste
    // spaeter.
    //
    // Nutzerwunsch 2026-09-06: 'mindestrolle' ist bewusst nur die eine
    // Haelfte einer groesseren, spaeter zu bauenden Unterscheidung
    // ("sichtbar, aber nicht editierbar" vs. "unsichtbar" je Rolle) - fuer
    // die Navigation selbst gibt es nur die zweite Stufe (ein Menuepunkt
    // steht ganz oder gar nicht da), die erste (sichtbar, aber gesperrt)
    // ist bereits das bestehende Muster einzelner Formulare/Schaltflaechen
    // INNERHALB einer Seite (FM\Rollen::darf() an jeder Aktion, z.B.
    // settings.php). "Systemadministration" braucht die staerkere Stufe:
    // ein Administrator soll nicht einmal SEHEN, dass es diesen Reiter gibt.
    private static $navItems = array(
        'fleet'      => array('lang' => 'nav.standorte', 'mindestrolle' => null),
        'miniserver' => array('lang' => 'nav.miniserver', 'mindestrolle' => null),
        'gateways'   => array('lang' => 'nav.gateways', 'mindestrolle' => null),
        'settings'   => array('lang' => 'nav.einstellungen', 'mindestrolle' => 'inhaber'),
    );

    /**
     * Hinweis, wenn eine Funktion fuer die Rolle nicht benutzbar ist - der
     * Reiter bleibt immer sichtbar. Leer, wenn die Rolle passt.
     *
     * fm-banner-fest: kein Schliessen-Kreuz (fm.js). Die Box beschreibt den
     * Zustand des Reiters, keine Meldung; geschlossen blieb ein leerer Reiter
     * zurueck (Test 2026-10-19).
     */
    public static function funktionHinweise(bool $rolleOk, string $mindestRolle): string
    {
        $html = '';
        if (!$rolleOk) {
            $html .= '<div class="fm-banner fm-banner-info fm-banner-fest">'
                . self::esc(\FM\Lang::t('funktion.ab_rolle', \FM\Lang::t('rolle.' . $mindestRolle))) . '</div>' . "\n";
        }
        return $html;
    }

    /**
     * HTML-Maskierung. Sicherheitsfunktion, keine Formatierung - wird fuer
     * JEDEN Wert benutzt, der in die Seite geht (Nutzername, Standortname,
     * Meldungstext). Diese Werte stammen von aussen: der Standortname aus
     * der Anmeldung eines Agenten, Meldungstexte aus def.log eines
     * Miniservers.
     */
    /**
     * Sprachumschalter fuer eine unangemeldete Seite (login.php, notzugang.php,
     * passwort-vergessen.php) - alle drei liegen in ui/, deshalb der relative
     * Pfad "lang.php" statt "ui/lang.php" wie in setup.php (das an der Wurzel
     * liegt). Gemeinsame Stelle, damit die drei Seiten nicht je eine eigene
     * Kopie des Umschalter-Markups pflegen (setup.php bleibt eigenstaendig,
     * weil es ausserhalb von ui/ liegt und sein eigenes <style> mitbringt).
     *
     * $rueckweg: wohin lang.php nach dem Setzen des Cookies zurueckfuehrt -
     * derselbe Wert wie $formAction in login_seite_ausgeben() (z.B.
     * 'notzugang.php?k=...'), damit ein Sprachwechsel mitten in einem
     * mehrstufigen Ablauf nicht den Kontext verliert (Schluessel/Token in der
     * URL bleiben erhalten).
     *
     * FM\Lang wird hier NICHT per require_once nachgeladen - wie ueberall in
     * diesem Projekt (kein Autoloader) traegt der Aufrufer die Verantwortung,
     * es vorher geladen zu haben (login.php/notzugang.php tun das bereits).
     *
     * Beschriftung als Kuerzel (DE/EN, aus dem Sprachschluessel selbst,
     * GROSS geschrieben) statt des vollen Namens aus FM\Lang::SPRACHEN -
     * Nutzerwunsch, ausdruecklich nur an dieser Stelle (setup.php hat seinen
     * eigenen, unabhaengigen Umschalter und zeigt weiterhin die vollen
     * Namen). Der volle Name bleibt als title-Attribut erhalten.
     */
    public static function sprachumschalter(string $rueckweg): string
    {
        $aktuell = \FM\Lang::aktuell();
        $teile   = array();
        foreach (\FM\Lang::SPRACHEN as $schluessel => $name) {
            $kuerzel = self::esc(strtoupper($schluessel));
            $titel   = self::esc($name);
            $teile[] = ($schluessel === $aktuell)
                ? '<strong title="' . $titel . '">' . $kuerzel . '</strong>'
                : '<a href="lang.php?sprache=' . self::esc($schluessel) . '&amp;zurueck=' . self::esc(rawurlencode($rueckweg)) . '" title="' . $titel . '">' . $kuerzel . '</a>';
        }
        return '<p class="fm-sprachen">' . implode(' ', $teile) . '</p>' . "\n";
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Zeitangabe fuer die Anzeige. Der Server rechnet und speichert
     * ausschliesslich in UTC (harte Regel: die Zeitzone eines Webhosters ist
     * unbekannt) - der Partner soll aber seine eigene Ortszeit sehen, und die
     * kennt nur der Browser. Ausgeliefert wird deshalb der rohe
     * Unix-Zeitstempel als data-Attribut, mit einer lesbaren UTC-Fassung als
     * Erstanzeige; initLocalTime() (fm.js) ersetzt den Text unmittelbar nach
     * dem Laden durch die Lokalzeit. Ohne JavaScript bleibt die UTC-Fassung
     * stehen - lesbar, nur ohne Umrechnung, kein Ausfall.
     *
     * $format 'date' liefert nur den Tag (z.B. Ablauf eines Zertifikats),
     * 'datetime' (Vorgabe) Tag und Uhrzeit.
     */
    public static function zeit(int $ts, string $format = 'datetime'): string
    {
        $istDatum = ($format === 'date');
        $text = $istDatum ? gmdate('Y-m-d', $ts) : (gmdate('Y-m-d H:i', $ts) . ' UTC');
        $fmtAttr = $istDatum ? ' data-utc-fmt="date"' : '';
        return '<span data-utc-ts="' . $ts . '"' . $fmtAttr . '>' . self::esc($text) . '</span>';
    }

    /**
     * Wie zeit(), aber fuer ein title-Attribut, in dem kein Markup stehen
     * kann: $vorlage traegt {zeit}; geliefert werden die drei Attribute
     * (mit fuehrendem Leerzeichen). Erstanzeige in UTC, initLocalTime()
     * setzt die Ortszeit ein.
     */
    public static function zeitTitel(string $vorlage, int $ts): string
    {
        return ' title="' . self::esc(str_replace('{zeit}', gmdate('Y-m-d H:i', $ts) . ' UTC', $vorlage)) . '"'
            . ' data-utc-title-ts="' . $ts . '" data-utc-title="' . self::esc($vorlage) . '"';
    }

    /**
     * Dezimalzahl fuer die Anzeige, mit dem Trennzeichen der aktuellen
     * Sprache (Nutzerwunsch: "Dezimaltrennzeichen im gesamten Projekt durch
     * die Locale-Einstellung ersetzen") - Komma bei de, Punkt bei en. Anders
     * als zeit() (Zeitzone, nur im Browser bekannt) ist das reine
     * Textformatierung ohne Rueckgriff auf initLocalTime() - eine Bytezahl
     * haengt nicht vom Browser ab, nur von der Sprache, und die kennt der
     * Server bereits (FM\Lang::aktuell()).
     *
     * $sprache ist optional (Vorgabe: FM\Lang::aktuell()) - ausschliesslich
     * fuer Tests: FM\Lang::aktuell() cacht sein Ergebnis fuer die Dauer des
     * gesamten PHP-Prozesses (erster Aufruf gewinnt), und der Testlaeufer
     * (tests/php/run.php) laedt ALLE t_*.php-Dateien in EINEM Prozess - ein
     * Test, der hier auf 'en' umschaltete, wuerde jeden spaeteren Test in
     * der Sammlung ebenfalls auf Englisch umstellen, siehe t_78_lang.php.
     */
    public static function dezimal(float $wert, int $nachkommastellen = 1, ?string $sprache = null): string
    {
        $sprache = $sprache ?? Lang::aktuell();
        $dezimalpunkt   = $sprache === 'de' ? ',' : '.';
        $tausenderpunkt = $sprache === 'de' ? '.' : ',';
        return number_format($wert, $nachkommastellen, $dezimalpunkt, $tausenderpunkt);
    }

    /**
     * Bytes menschenlesbar (ersetzt die frühere site_groesse_menschlich()) -
     * mit demselben Dezimaltrennzeichen wie dezimal() ($sprache: siehe dort).
     * Unter 1024 Bytes keine Nachkommastelle: "512 B" statt "512,0 B".
     */
    public static function groesse(int $bytes, int $nachkommastellen = 1, ?string $sprache = null): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        $einheiten = array('KB', 'MB', 'GB', 'TB');
        $wert = (float)$bytes;
        $i = -1;
        do {
            $wert /= 1024;
            $i++;
        } while ($wert >= 1024 && $i < count($einheiten) - 1);
        return self::dezimal($wert, $nachkommastellen, $sprache) . ' ' . $einheiten[$i];
    }

    /**
     * Cache-Bruch fuer ein Asset unter ui/assets/: die letzte Aenderungszeit
     * als Querystring. Ohne das haelt ein Browser (oder ein davorliegender
     * Proxy) fm.css/fm.js unter derselben Adresse beliebig lange fuer
     * frisch, obwohl die Datei sich per FTP-Deploy geaendert hat - genau das
     * hat dazu gefuehrt, dass ein CSS-Fix beim Nachpruefen unsichtbar blieb.
     * Kein `filemtime()` erreichbar (Datei fehlt, Rechte) faellt auf '0'
     * zurueck statt zu werfen - eine falsch gecachte Datei ist kein Grund,
     * die ganze Seite abzuschiessen.
     *
     * Public, weil index.php/miniserver.php/site.php sie auch fuer
     * fm-karte.js brauchen - dessen <script>-Tag steht ausserhalb von
     * head(), im von der jeweiligen Seite selbst gebauten Markup.
     */
    public static function assetVersion(string $datei): string
    {
        $pfad = __DIR__ . '/../../ui/assets/' . $datei;
        $mtime = @filemtime($pfad);
        return $mtime !== false ? (string)$mtime : '0';
    }

    /**
     * Liefert den Kopf der Seite bis zum Beginn des Inhaltsbereichs
     * (<main> ist offen). $aktiv waehlt den hervorgehobenen Navigationspunkt,
     * $user traegt mindestens 'email'.
     *
     * $extraHead: rohes HTML fuer zusaetzliche <link>/<style>-Elemente einer
     * einzelnen Seite (z.B. das Stylesheet einer eingebundenen Bibliothek) -
     * OHNE eigenen esc(), der Aufrufer liefert fertiges Markup, keine
     * Fremdeingabe. Vorgabe leer: jede andere Seite bleibt unveraendert.
     *
     * $breadcrumb: NUR fuer Seiten, die nicht direkt ueber $aktiv/self::nav()
     * erreichbar sind (z.B. site.php - erreicht ueber einen Klick auf einen
     * Standort oder Miniserver, nicht ueber einen eigenen Menuepunkt).
     * Vorgabe leer: keine Breadcrumb-Zeile, wie bei jeder Hauptmenue-Seite.
     * Liste von ['label' => string, 'href' => string|null] - href fehlt oder
     * ist null fuer die aktuelle Seite (letzter Teil, kein Link). Werte
     * werden HIER maskiert, der Aufrufer liefert rohen Text.
     *
     * $autoReload (Nutzerwunsch): Seiten mit reinen Anzeigedaten (Standort-
     * und Miniserver-Uebersicht, die meisten Reiter von site.php) sollen
     * sich von selbst aktuell halten. Setzt data-auto-reload am body -
     * fm.js liest es (initAutoReload()) und laedt die Seite alle 15s neu.
     * NICHT fuer Seiten mit Formularen, deren Zwischenzustand ein Reload
     * zerstoeren wuerde (Einstellungen, Auftraege-Reiter, Login, ...) -
     * dort bleibt der Aufrufer bei der Vorgabe false.
     *
     * $kontoFlash (Nutzerwunsch): der Rueckweg aus settings_eigenes_konto_
     * bearbeiten() darf weder Meldungscode noch Name/E-Mail ueber die
     * Adresse transportieren (Klartext in URL, Browserverlauf, Server-Log).
     * Der Aufrufer (das jeweilige UI-Skript, NICHT diese reine
     * Ausgabefunktion) loest ihn ueber FM\Session::takeFlash() auf einen
     * kurzlebigen Zustand in der Sitzung auf und reicht ihn hier als reine
     * Daten durch - null heisst "kein Flash" (Vorgabe, deckt jeden noch
     * nicht angepassten Aufrufer ab).
     *
     * $remoteSupportAktiv (Nutzerwunsch): ein rotes Abzeichen links neben
     * der eigenen Mailadresse, solange das eingebaute Support-Konto aktiv
     * ist - gut sichtbar auf JEDER Seite, damit es niemand vergisst wieder
     * zu deaktivieren. Der Aufrufer loest das ueber FM\Auth::
     * remoteSupportAktiv($pdo) auf, aus demselben Grund wie bei $kontoFlash.
     *
     * $securityCfg (Reiter "Sicherheit", Nutzerwunsch 2026-09-06): steuert,
     * ob das "Mein Konto"-Popup TOTP/E-Mail als zweiten Faktor ueberhaupt
     * anbietet - der Aufrufer loest das ueber FM\SecurityConfig::load($pdo)
     * auf. null (Vorgabe) heisst "nichts erlaubt", nicht "alles" - im
     * Zweifel keine Option anbieten, die serverseitig ohnehin abgelehnt wird.
     */
    /**
     * Setzt das Sprach-Cookie (ein Jahr, wie die Farbwahl). Secure nur bei
     * TLS - sonst kommt es ueber eine Testinstallation per HTTP nicht an.
     * Ohne Wirkung, wenn schon Ausgabe gesendet wurde (Testlaeufer).
     */
    public static function spracheCookie(string $sprache): void
    {
        if (!isset(Lang::SPRACHEN[$sprache]) || headers_sent()) {
            return;
        }
        setcookie(Lang::COOKIE, $sprache, array(
            'expires'  => time() + 31536000,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => isset($_SERVER['HTTPS']),
        ));
        $_COOKIE[Lang::COOKIE] = $sprache;
    }

    public static function head(
        string $titel,
        string $aktiv,
        array $user,
        string $extraHead = '',
        array $breadcrumb = array(),
        bool $autoReload = false,
        ?array $kontoFlash = null,
        bool $remoteSupportAktiv = false,
        ?array $securityCfg = null,
        bool $ohneKopf = false,
        string $elementBanner = '',
        string $eigenerKopf = ''
    ): string {
        $theme = self::currentTheme();
        $bodyClass = ($theme === 'dark') ? ' class="fm-dark"' : '';
        $bodyAttrs = $bodyClass . ($autoReload ? ' data-auto-reload="15"' : '');
        $email = isset($user['email']) ? (string)$user['email'] : '';
        $eigeneId = isset($user['id']) ? (int)$user['id'] : 0;
        // Die Sprache im Profil geht dem Cookie vor (Nutzerwunsch
        // 2026-09-29) - auf jedem Geraet, auf dem sich der Nutzer anmeldet.
        // Das Cookie wird angeglichen, damit auch Seiten ohne Kopfzeile
        // (Anmeldung, Freigaben) in dieser Sprache erscheinen.
        if (isset($user['sprache']) && is_string($user['sprache']) && isset(Lang::SPRACHEN[$user['sprache']])) {
            Lang::fuerAnfrage($user['sprache']);
            $cookie = isset($_COOKIE[Lang::COOKIE]) ? (string)$_COOKIE[Lang::COOKIE] : '';
            if ($cookie !== $user['sprache']) {
                self::spracheCookie($user['sprache']);
            }
        }
        $sprache = Lang::aktuell();

        $html = '<!DOCTYPE html>' . "\n";
        $html .= '<html lang="' . self::esc($sprache) . '">' . "\n";
        $html .= '<head>' . "\n";
        $html .= '<meta charset="utf-8">' . "\n";
        $html .= '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
        $html .= self::faviconLink();
        $html .= '<title>' . self::esc($titel) . ' - SmartFleet</title>' . "\n";
        $html .= '<link rel="stylesheet" href="assets/fm.css?v=' . self::assetVersion('fm.css') . '">' . "\n";
        // Ohne defer: Seitenskripte am Ende von <body> laufen vor allen
        // defer-Skripten und brauchen FMApi schon dann.
        $html .= '<script src="assets/fm-api.js?v=' . self::assetVersion('fm-api.js') . '"></script>' . "\n";
        $html .= '<script src="assets/fm.js?v=' . self::assetVersion('fm.js') . '" defer></script>' . "\n";
        $html .= '<script src="assets/popup.js?v=' . self::assetVersion('popup.js') . '" defer></script>' . "\n";
        $html .= '<script src="assets/speichern.js?v=' . self::assetVersion('speichern.js') . '" defer></script>' . "\n";
        // FMMeldungOben(el): legt die Meldungsflaeche eines Reiter-Skripts in
        // die Stelle ueber der Reiterleiste (#fm-meldung-oben, Entwurf
        // 2026-10-18, Punkt 7). Inline im Kopf, weil die Reiter-Skripte beim
        // Parsen starten, fm.js aber erst danach (defer). Ohne Stelle oder
        // ausserhalb eines Reiters bleibt das Element, wo es ist.
        $html .= '<script>window.FMMeldungOben=function(el){if(!el||!el.closest){return el;}'
            . 'var s=document.getElementById("fm-meldung-oben"),p=el.closest("[data-tabpanel]");'
            . 'if(!s||!p){return el;}el.setAttribute("data-meldung-reiter",p.getAttribute("data-tabpanel"));'
            . 's.appendChild(el);return el;};</script>' . "\n";
        $html .= $extraHead;
        $html .= '</head>' . "\n";
        $html .= '<body' . $bodyAttrs . '>' . "\n";

        // Das Schliessen-Kreuz jeder Meldung, als gezeichnetes SVG und an
        // EINER Stelle. Die Skripte bauen ihre Meldungen erst zur Laufzeit
        // und koennen deshalb kein serverseitig gerendertes Symbol
        // mitbekommen - ausser ueber ein <template>. Steht ausserhalb von
        // $ohneKopf: eine nackte Seite zeigt genauso Meldungen.
        $html .= '<template id="fm-filter-leer" data-text="' . self::esc(\FM\Lang::t('common.filter_leer')) . '" data-reset="' . self::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '"></template>' . "\n";
        // Rueckmeldung am Speichern-Button (speichern.js): Texte und Symbole.
        $html .= '<template id="fm-speichern" data-laeuft="' . self::esc(\FM\Lang::t('kopf.speichern_laeuft'))
            . '" data-ok="' . self::esc(\FM\Lang::t('kopf.speichern_ok')) . '">'
            . '<span data-symbol="laeuft">' . self::iconLaeuft() . '</span>'
            . '<span data-symbol="ok">' . self::iconCheck() . '</span>'
            . '<span data-symbol="fehler">' . self::iconX() . '</span></template>' . "\n";
        $html .= '<template id="fm-icon-x" data-label="' . self::esc(\FM\Lang::t('common.meldung_schliessen')) . '">' . self::iconX() . '</template>' . "\n";

        // $ohneKopf: nackte Seite (z. B. Passwort Tresor im neuen Tab) - weder Kopfzeile
        // mit Menue noch "Mein Konto"-Popup, Meldungen oder Breadcrumb.
        $kontoOffen = ($kontoFlash !== null) && !empty($kontoFlash['offen']);
        if (!$ohneKopf) {
        $html .= '<header class="fm-head">' . "\n";
        $html .= '<div class="fm-head-brand">' . self::iconSvg() . 'SmartFleet</div>' . "\n";
        // Bis 1080 px (Entwurf 2026-10-18, Punkt 8): Rolle und Menue-Knopf
        // bleiben in der Kopfzeile, Menue und Nutzerbereich klappen als
        // Liste auf (fm.js initKopfMenue()). Breiter loest sich
        // .fm-head-menue per display: contents auf - die Zeile wie bisher.
        $rolleLabelsKopf = Rollen::labels();
        $rolleKopf = (isset($user['rolle']) && is_string($user['rolle'])) ? $user['rolle'] : '';
        if (isset($rolleLabelsKopf[$rolleKopf])) {
            $html .= '<span class="fm-user-rolle fm-user-rolle-' . self::esc($rolleKopf) . ' fm-head-rolle-mobil">'
                . self::esc(Lang::t('rolle.' . $rolleKopf)) . '</span>' . "\n";
        }
        $html .= '<button type="button" class="fm-head-menue-knopf" aria-expanded="false" aria-controls="fm-head-menue" '
            . 'aria-label="' . self::esc(Lang::t('kopf.menue')) . '" title="' . self::esc(Lang::t('kopf.menue')) . '">'
            . self::aktionIconSvg('<path d="M4 7h16M4 12h16M4 17h16"/>') . '</button>' . "\n";
        $html .= '<div class="fm-head-menue" id="fm-head-menue">' . "\n";
        $html .= '<nav class="fm-nav">' . self::nav($aktiv, $user) . '</nav>' . "\n";
        $html .= '<div class="fm-head-user">' . "\n";
        // Nutzerwunsch 2026-09-06: gut sichtbar, solange das eingebaute
        // Support-Konto aktiv ist - links neben der eigenen Mailadresse,
        // damit es bei jedem Blick in den Kopf auffaellt.
        if ($remoteSupportAktiv) {
            $html .= '<span class="fm-badge fm-badge-error">' . self::esc(Lang::t('kopf.remote_support_aktiv')) . '</span>' . "\n";
        }
        // Nutzerwunsch 2026-09-05: ein Klick auf die eigene Mailadresse
        // oeffnet das "Mein Konto"-Popup (weiter unten) - dasselbe Design wie
        // das Bearbeiten-Popup der Nutzerverwaltung (settings.php), aber ein
        // EIGENSTAENDIGES Formular: es zeigt weder Rolle noch Aktiv/Inaktiv
        // (das bleibt dem Inhaber vorbehalten) und verlangt beim
        // Passwortwechsel das aktuelle Passwort (Reviewbefund 10, wie
        // settings_passwort_aendern()). Global in head(), weil der Klick von
        // JEDER Seite aus funktionieren soll, nicht nur von settings.php.
        if ($eigeneId > 0) {
            $html .= '<button type="button" id="fm-eigenes-konto-oeffnen" class="fm-user-email-knopf" '
                . 'data-modal-oeffnen="fm-eigenes-konto-modal">' . self::esc($email) . '</button>' . "\n";
        } else {
            // Ohne gueltige Nutzerkennung gibt es kein Popup zum Verlinken
            // (siehe eigenesKontoModal()) - reiner Text wie vor dieser
            // Aenderung, kein Knopf, der ins Leere zeigt.
            $html .= '<span class="fm-user-email">' . self::esc($email) . '</span>' . "\n";
        }
        // Rollen (Spec 7.0.2, Task-14-Brief): die eigene Rolle gut sichtbar -
        // sie erklaert, warum anderswo Schaltflaechen fehlen. Eine
        // unbekannte/fehlende Rolle (siehe Rollen::rang()) zeigt bewusst
        // KEIN Abzeichen statt eines falschen - lieber nichts als Rang 0
        // faelschlich als "Betrachter" zu beschriften.
        $rolleLabels = Rollen::labels();
        $rolleWert   = (isset($user['rolle']) && is_string($user['rolle'])) ? $user['rolle'] : '';
        if (isset($rolleLabels[$rolleWert])) {
            // Rollen::labels() liefert weiterhin die GUELTIGEN Schluessel (fuer
            // die isset()-Pruefung oben) - der angezeigte Text kommt aus Lang,
            // nicht mehr aus dem festen deutschen Wert dort.
            //
            // Nutzerwunsch 2026-09-06: farblich nach Rang - Inhaber rot, mit
            // sinkendem Rang absteigend abgestuft (dieselbe Farbfolge wie die
            // Statusabzeichen: --fm-danger/--fm-warn/--fm-info, Betrachter
            // bleibt neutral). Der Rollenschluessel selbst ist die
            // Klassenkennung (fm-user-rolle-<rolle>) statt einer eigenen
            // Rang-zu-Farbe-Zuordnung hier im Code - die Zuordnung steht
            // einmalig in fm.css.
            $html .= '<span class="fm-user-rolle fm-user-rolle-' . self::esc($rolleWert) . '">'
                . self::esc(Lang::t('rolle.' . $rolleWert)) . '</span>' . "\n";
        }
        $html .= self::spracheSwitch($sprache);
        // Hell/Dunkel (Entwurf B "Hell/Dunkel-Button", 2026-10-18): das
        // Symbol zeigt, wohin der Klick fuehrt - hell ein Mond, dunkel eine
        // Sonne. Beide stehen im Markup, fm.css blendet je nach body.fm-dark
        // eines aus; so stimmt das Symbol schon beim ersten Zeichnen und nach
        // dem Umschalten, ohne dass fm.js es tauschen muss.
        $html .= '<button type="button" id="fm-theme-toggle" class="fm-btn-ghost fm-icon-btn" '
            . 'aria-label="' . self::esc(Lang::t('kopf.hell_dunkel')) . '" '
            . 'title="' . self::esc(Lang::t('kopf.hell_dunkel')) . '">'
            . '<span class="fm-theme-mond">' . self::iconMond() . '</span>'
            . '<span class="fm-theme-sonne">' . self::iconSonne() . '</span></button>' . "\n";
        // Nutzerwunsch: Symbol statt Text (spart Platz in der Kopfzeile,
        // dieselbe Zeile traegt schon Sprachumschalter, Hell/Dunkel-Knopf,
        // Rolle und Mailadresse). Die Beschriftung bleibt ueber aria-label
        // UND title erhalten - title fuer den Tooltip bei der Maus,
        // aria-label fuer Screenreader, da die sichtbare Flaeche selbst
        // keinen Text mehr traegt. Das SVG ist aria-hidden, die
        // Zugaenglichkeit haengt allein am Link.
        $html .= '<a class="fm-btn-ghost fm-icon-btn" id="fm-logout-btn" href="logout.php" '
            . 'aria-label="' . self::esc(Lang::t('kopf.abmelden')) . '" '
            . 'title="' . self::esc(Lang::t('kopf.abmelden')) . '">'
            . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
            . 'stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
            . '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>'
            . '<polyline points="16 17 21 12 16 7"></polyline>'
            . '<line x1="21" y1="12" x2="9" y2="12"></line>'
            . '</svg></a>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '</header>' . "\n";
        // Der Streifen "Neue Bausteindaten" (FM\Ui\ElementBanner) steht
        // ZWISCHEN </header> und <main> - und das ist keine Geschmacksfrage:
        // fm.js tauscht beim automatischen Neuladen (alle 15 s) das ganze
        // <main> aus (siehe ersetzeMainAusHtml()). Innerhalb von <main>
        // verlore der Streifen dabei seine Ereignisbehandlung, und ein
        // gerade angezeigter Fehlertext waere weg. Hier draussen ueberlebt
        // er den Tausch unveraendert, und sein Skript wird genau einmal
        // gebunden (initElementBanner(), nicht Teil von initInhalt()).
        //
        // Fertiges, bereits maskiertes Markup - der Aufrufer baut es mit
        // ElementBanner::html(), weil dafuer $pdo und $cfg noetig sind, die
        // das Seitengeruest selbst nicht kennt. Leerer String = kein
        // Banner, der Normalfall.
        if ($elementBanner !== '') {
            $html .= $elementBanner;
        }
        // Nutzerwunsch: der Rueckweg aus settings_eigenes_konto_bearbeiten()
        // (Erfolg wie Fehler) laeuft ueber $kontoFlash, NICHT ueber die
        // Adresse - die URL zeigt danach wieder genau die aufgerufene Seite
        // (z.B. "?tab=nutzer"), ohne Meldungscode oder Nutzerdaten darin.
        // Ein Fehler bleibt IM Popup sichtbar, das Popup bleibt offen - der
        // Banner oben auf der Seite entfaellt dann (sonst stuende derselbe
        // Fehler zweimal da).
        $html .= self::eigenesKontoModal($user, $kontoOffen ? $kontoFlash : null, $securityCfg);
        }

        // Eine eigene Kopfzeile ANSTELLE der Navigation - fertiges, bereits
        // maskiertes Markup, gebaut mit shareKopf(). Sie steht ausserhalb des
        // $ohneKopf-Blocks und damit VOR <main>, wo die normale Kopfzeile
        // auch steht: Nur dort geht sie ueber die volle Fensterbreite. Die
        // Dashboard-Vollansicht bekommt darueber denselben Kopf wie die
        // oeffentliche Freigabe-Seite.
        if ($eigenerKopf !== '') {
            $html .= $eigenerKopf;
        }

        $html .= '<main class="fm-main">' . "\n";
        if (!$ohneKopf) {
            $html .= self::updateHinweis($user);
        }
        if (!$ohneKopf && $kontoFlash !== null && !$kontoOffen) {
            $banner = self::kontoMsgBanner(isset($kontoFlash['msg']) ? (string)$kontoFlash['msg'] : '');
            if ($banner['text'] !== '') {
                $html .= '<div class="fm-banner ' . $banner['klasse'] . '">' . self::esc($banner['text']) . '</div>' . "\n";
            }
        }
        if (!$ohneKopf && !empty($breadcrumb)) {
            $html .= self::breadcrumb($breadcrumb);
        }

        return $html;
    }

    /**
     * Baut die Breadcrumb-Zeile - siehe head() fuer die Datenform. Ein Teil
     * ohne href (oder mit href===null) ist die aktuelle Seite: reiner Text,
     * kein Link, unabhaengig davon, an welcher Position er steht.
     */
    private static function breadcrumb(array $teile): string
    {
        $stuecke = array();
        foreach ($teile as $teil) {
            $label = self::esc((string)($teil['label'] ?? ''));
            $href  = isset($teil['href']) ? $teil['href'] : null;
            $stuecke[] = ($href !== null)
                ? '<a href="' . self::esc((string)$href) . '">' . $label . '</a>'
                : '<span class="fm-breadcrumb-current">' . $label . '</span>';
        }
        return '<nav class="fm-breadcrumb" aria-label="' . self::esc(Lang::t('kopf.breadcrumb')) . '">'
            . implode('<span class="fm-breadcrumb-sep" aria-hidden="true">&rsaquo;</span>', $stuecke)
            . '</nav>' . "\n";
    }

    /**
     * Der Sprachumschalter oben rechts: ein Link je unterstuetzter Sprache
     * (Lang::SPRACHEN), der aktuelle als reiner Text hervorgehoben.
     * lang.php setzt das Cookie und fuehrt zur selben Seite zurueck ($back)
     * - eine Cookie-Aenderung mitten in head() waere zu spaet, der Kopf
     * dieser Antwort ist zu diesem Zeitpunkt schon gerendert.
     */
    private static function spracheSwitch(string $aktuelleSprache): string
    {
        $rueckweg = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : 'index.php';
        $html = '<div class="fm-lang-switch">' . "\n";
        foreach (Lang::SPRACHEN as $code => $name) {
            if ($code === $aktuelleSprache) {
                $html .= '<span class="fm-lang-current" title="' . self::esc($name) . '">'
                    . self::esc(strtoupper($code)) . '</span>' . "\n";
                continue;
            }
            $ziel = 'lang.php?' . http_build_query(array('sprache' => $code, 'zurueck' => $rueckweg));
            $html .= '<a class="fm-lang-link" href="' . self::esc($ziel) . '" title="' . self::esc($name) . '">'
                . self::esc(strtoupper($code)) . '</a>' . "\n";
        }
        $html .= '</div>' . "\n";
        return $html;
    }

    /**
     * "Mein Konto"-Popup: Name, E-Mail, Passwort und zweiter Faktor - jeder
     * Nutzer verwaltet das ausschliesslich selbst (Spec 7.0.2), deshalb GLOBAL
     * in head() statt nur in settings.php, damit der Klick auf die eigene
     * Mailadresse von JEDER Seite aus funktioniert.
     *
     * Bewusst ein EIGENES Formular, keine Wiederverwendung des Bearbeiten-
     * Popups aus settings.php (das existiert nur dort und zeigt Rolle/
     * Aktiv-Schalter) - Nutzerwunsch: "alles bis auf die Rolle und
     * Aktivieren/Deaktivieren ... das soll der User gar nicht erst sehen".
     *
     * Ohne gueltige Nutzerkennung (z.B. eine Seite, die head() vor einer
     * vollstaendigen Sitzungspruefung aufruft) wird nichts ausgegeben - ein
     * Popup zum Bearbeiten von niemandem ergibt keinen Sinn.
     *
     * $flash (Nutzerwunsch): nach einem gescheiterten Speichern bleibt das
     * Popup offen, mit den eingegebenen Werten (ausser Passwoertern) und dem
     * Fehler darin - non-null bedeutet "offen", die Werte kommen dann aus
     * $flash['name']/['email'] (dem zuletzt versuchten Formularinhalt),
     * nicht aus $user. head() liest $flash ueber FM\Session::takeFlash()
     * (ein kurzlebiger Zustand in der Sitzung, nicht in der URL).
     */
    private static function eigenesKontoModal(array $user, ?array $flash = null, ?array $securityCfg = null): string
    {
        $eigeneId = isset($user['id']) ? (int)$user['id'] : 0;
        if ($eigeneId <= 0) {
            return '';
        }
        $email = isset($user['email']) ? (string)$user['email'] : '';
        $name  = isset($user['name']) ? (string)$user['name'] : '';
        $mfa   = isset($user['mfa_typ']) ? (string)$user['mfa_typ'] : '';
        $fehlertext = '';
        $fehlerKlasse = 'fm-banner-danger';
        if ($flash !== null) {
            $name  = isset($flash['name']) ? (string)$flash['name'] : $name;
            $email = isset($flash['email']) ? (string)$flash['email'] : $email;
            $flashBanner = self::kontoMsgBanner(isset($flash['msg']) ? (string)$flash['msg'] : '');
            $fehlertext = $flashBanner['text'];
            $fehlerKlasse = ($flashBanner['klasse'] !== '') ? $flashBanner['klasse'] : 'fm-banner-danger';
        }
        $istRemoteSupport = Auth::istRemoteSupport($email);

        $sid  = self::sid();
        $csrf = self::csrfToken($sid);

        // Nutzerwunsch 2026-09-06 (Nachtrag): der zweite Faktor wird nicht
        // mehr auf settings.php eingerichtet, sondern direkt in diesem
        // Popup, gleich WELCHE Seite gerade offen ist - ein mehrstufiger
        // Ablauf (Methode waehlen, Code/QR anzeigen, bestaetigen), der sich
        // ueber denselben Flash-Mechanismus wie ein Speicherfehler durch den
        // Redirect traegt ($flash['schritt']). Aendert sich nichts an einem
        // Schritt, faellt er auf '' zurueck - der normale Anzeigezustand.
        $schritt = isset($flash['schritt']) ? (string)$flash['schritt'] : '';
        $totpUri = isset($flash['uri']) ? (string)$flash['uri'] : '';
        $totpGruppen = isset($flash['gruppen']) ? (string)$flash['gruppen'] : '';
        $sec = $securityCfg ?? array();
        $emailErlaubt = !empty($sec['email_2fa_erlaubt']);
        $totpErlaubt  = !empty($sec['totp_2fa_erlaubt']);
        $erzwungen    = !empty($sec['zwei_faktor_erzwingen']);

        // Nutzerwunsch 2026-09-06 (Nachtrag, korrigiert): das Popup bleibt
        // ueber X/Hintergrund/Escape IMMER schliessbar, auch waehrend eines
        // aktiven Zwei-Faktor-Schritts (Code-Eingabe) - das Sperren des X
        // war ein Missverstaendnis einer frueheren Fassung dieses Wunsches
        // und wurde revidiert. Was tatsaechlich gewuenscht ist: ein
        // FALSCHER Code darf die Box nicht von selbst verschwinden lassen.
        // Die Fehlermeldung erscheint deshalb NICHT im Banner unten am
        // Popup, sondern IN der blauen Box selbst - die Box bleibt dabei
        // stehen (settings.php haelt schritt beim naechsten Redirect bewusst
        // auf demselben Wert), statt beim ersten Fehlversuch zurueck auf die
        // Einrichten-Knoepfe zu springen. Schliessen (X/Hintergrund/Escape
        // oder Speichern) setzt weiterhin alles zurueck, siehe fm.js.
        $fehlerImSchritt = ($schritt !== '' && $fehlertext !== '');

        // Popup-Redesign (Spec 2026-09-29): Reiter Profil, Passwort,
        // Zwei-Faktor auf den Popup-Bausteinen. Waehrend eines Zwei-Faktor-
        // Schritts gibt es keine Reiter, dann steht nur der Schritt im
        // Popup. Ein Fehler beim Passwort oeffnet den Reiter Passwort.
        $pwFehler = $flash !== null && isset($flash['msg'])
            && in_array((string)$flash['msg'], array('passwort_zu_kurz', 'passwort_wiederholung', 'aktuelles_passwort'), true);
        $aktiv = $pwFehler ? 'passwort' : 'profil';
        $gespeicherteAdresse = isset($user['email']) ? (string)$user['email'] : '';
        // Die Meldung (Erfolg wie Fehler) steht OBEN unter dem Titel.
        $meldung = ($fehlertext !== '' && !$fehlerImSchritt)
            ? '<div class="fm-banner ' . $fehlerKlasse . '" id="fm-ek-fehler">' . self::esc($fehlertext) . '</div>'
            : '';
        $html = '';

        // Waehrend eines aktiven Zwei-Faktor-Schritts bleibt vom
        // Hauptformular NICHTS sichtbar - rein serverseitig entschieden.
        if ($schritt === '') {
            $html .= Popup::reiter('konto', array(
                'profil' => array(Lang::t('kopf.reiter_profil'), Popup::icon('person')),
                'passwort' => array(Lang::t('kopf.reiter_passwort'), Popup::icon('schluessel')),
                'zweifaktor' => array(Lang::t('kopf.reiter_zweifaktor'), Popup::icon('schild')),
            ), $aktiv);
            // Eigene id, weil der Speichern-Knopf ausserhalb dieses <form>
            // steht (form="fm-ek-form") - der Reiter Zwei-Faktor hat sein
            // eigenes <form>, und zwei <form> lassen sich nicht schachteln.
            $html .= '<form id="fm-ek-form" method="post" action="settings.php" class="fm-form-row">' . "\n";
            $html .= '<input type="hidden" name="aktion" value="eigenes_konto_bearbeiten">' . "\n";
            $html .= '<input type="hidden" name="csrf" value="' . self::esc($csrf) . '">' . "\n";
            $html .= '<input type="hidden" name="zurueck" class="fm-ek-zurueck" value="">' . "\n";
            $profil = Popup::zeile(Lang::t('kopf.name'), '<input type="text" name="name" value="' . self::esc($name) . '">');
            $profil .= Popup::zeile('E-Mail', '<input type="email" name="email" id="fm-ek-email" value="' . self::esc($email) . '"'
                . ($istRemoteSupport ? ' readonly' : '') . ' required data-pop-pflicht>', array('pflicht' => true));
            // Sprache im Profil (Nutzerwunsch 2026-09-29): Oberflaeche nach
            // dem Anmelden und alle Mails an diesen Nutzer.
            $spracheWahl = (isset($user['sprache']) && is_string($user['sprache']) && isset(Lang::SPRACHEN[$user['sprache']]))
                ? $user['sprache'] : Lang::aktuell();
            $optionen = '';
            foreach (Lang::SPRACHEN as $code => $anzeige) {
                $optionen .= '<option value="' . self::esc($code) . '"' . ($code === $spracheWahl ? ' selected' : '') . '>'
                    . self::esc($anzeige) . '</option>';
            }
            $profil .= Popup::zeile(Lang::t('kopf.sprache'), '<select name="sprache">' . $optionen . '</select>');
            // Eine Aenderung der Anmeldeadresse verlangt bei aktivem TOTP den
            // aktuellen App-Code (settings_eigenes_konto_bearbeiten() prueft
            // ihn nur bei tatsaechlich geaenderter Adresse) - die Zeile
            // erscheint deshalb erst, wenn die Adresse von der gespeicherten
            // abweicht. E-Mail-2FA laeuft als eigener Schritt nach Speichern.
            if ($mfa === 'totp') {
                $profil .= Popup::zeile(Lang::t('kopf.zwei_faktor_code'),
                    '<input type="text" name="zwei_faktor_code" autocomplete="one-time-code">',
                    array('attr' => ' data-pop-wenn="fm-ek-email!=' . self::esc($gespeicherteAdresse) . '"'));
            }
            $pw = Popup::zeile(Lang::t('kopf.neues_passwort'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
                . '<input type="password" name="neues_passwort" id="fm-ek-pw" autocomplete="new-password" placeholder="'
                . self::esc(Lang::t('kopf.passwort_mindestens', Auth::MIN_LEN)) . '">'
                . '<span class="fm-status-icon" aria-hidden="true"></span></span>'
                . Popup::passwortKnoepfe('fm-ek-pw', 'fm-ek-pw-wdh') . '</span>');
            $pw .= Popup::zeile(Lang::t('kopf.passwort_wiederholen'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
                . '<input type="password" name="neues_passwort_wdh" id="fm-ek-pw-wdh" autocomplete="new-password">'
                . '<span class="fm-status-icon" aria-hidden="true"></span></span>' . Popup::knopfPlatz(2) . '</span>',
                array('attr' => ' data-pop-sperre="fm-ek-pw="'));
            // Nur fuer einen Passwortwechsel noetig - erscheint deshalb erst,
            // wenn ein neues Passwort eingegeben wird, und ist dann Pflicht.
            $pw .= Popup::zeile(Lang::t('kopf.aktuelles_passwort'),
                '<input type="password" name="aktuelles" autocomplete="current-password" data-pop-pflicht>',
                array('pflicht' => true, 'attr' => ' data-pop-wenn="fm-ek-pw"'));
            $html .= Popup::reiterInhalt('konto', 'profil', $profil, $aktiv === 'profil');
            $html .= Popup::reiterInhalt('konto', 'passwort', $pw, $aktiv === 'passwort');
            $html .= '</form>' . "\n";
        }

        // Nutzerwunsch 2026-09-06 (Nachtrag): der zweite Faktor wird direkt
        // unter "Passwort wiederholen" eingerichtet, im selben Popup, egal
        // von welcher Seite aus es geoeffnet wurde - vorher fuehrte jeder
        // Einrichtungsknopf auf settings.php und riss den Nutzer aus seiner
        // aktuellen Seite. $schritt fuehrt durch den Ablauf: '' zeigt die
        // Zeile mit Status/Einrichten-Knoepfen, 'totp_code'/'email_code'
        // den jeweiligen Bestaetigungsschritt.
        // Nutzerwunsch 2026-09-06 (Nachtrag): kein eigener blauer Kasten mehr
        // fuer die Code-Eingabe - sieht jetzt aus wie jedes andere Formular
        // hier (weisser Hintergrund, .fm-form-row), der Bestaetigen-Knopf
        // haengt dafuer wie "Speichern" per form="..." AUSSERHALB des
        // eigentlichen <form> und ist dadurch genauso zentriert (geerbtes
        // text-align:center von .fm-modal-karte, das .fm-form-row selbst
        // wieder auf links setzt - ein Knopf ausserhalb des Formulars bleibt
        // davon unberuehrt).
        if ($schritt === 'totp_code') {
            $qr = Totp::qrSvg($totpUri);
            if ($qr !== '') {
                $html .= $qr . "\n";
            }
            // Nutzerwunsch 2026-09-06 (Nachtrag): der Code steht UNTER dem
            // QR-Code (statt davor), mit Kopieren-Knopf daneben - fuer den
            // Fall, dass Scannen nicht klappt oder die App das Abtippen
            // erlaubt.
            $html .= '<p>' . self::esc(Lang::t('kopf.totp_code_label')) . ' <code id="fm-ek-totp-geheimnis">' . self::esc($totpGruppen) . '</code>'
                . self::kopierenKnopf('fm-ek-totp-geheimnis') . '</p>' . "\n";
            if ($fehlerImSchritt) {
                $html .= '<p class="fm-schritt-fehler">' . self::esc($fehlertext) . '</p>' . "\n";
            }
            $html .= '<form id="fm-ek-schritt-form" method="post" action="settings.php" class="fm-form-row">' . "\n";
            $html .= '<input type="hidden" name="aktion" value="zwei_faktor_totp_bestaetigen">' . "\n";
            $html .= '<input type="hidden" name="csrf" value="' . self::esc($csrf) . '">' . "\n";
            $html .= '<input type="hidden" name="user_id" value="' . $eigeneId . '">' . "\n";
            $html .= '<input type="hidden" name="zurueck" class="fm-ek-zurueck" value="">' . "\n";
            $html .= '<label class="fm-form-label"><span class="fm-form-label-text">' . self::esc(Lang::t('kopf.zwei_faktor_code_app')) . '</span>'
                . '<span class="fm-form-control"><input type="text" name="code" autocomplete="one-time-code" required></span></label>' . "\n";
            $html .= '</form>' . "\n";
            $html .= Popup::fuss('<button type="submit" form="fm-ek-schritt-form" class="fm-btn">' . self::esc(Lang::t('kopf.bestaetigen')) . '</button>');
        } elseif ($schritt === 'email_code') {
            $html .= '<p>' . self::esc(Lang::t('kopf.zwei_faktor_code_gesendet')) . '</p>' . "\n";
            if ($fehlerImSchritt) {
                $html .= '<p class="fm-schritt-fehler">' . self::esc($fehlertext) . '</p>' . "\n";
            }
            $html .= '<form id="fm-ek-schritt-form" method="post" action="settings.php" class="fm-form-row">' . "\n";
            $html .= '<input type="hidden" name="aktion" value="zwei_faktor_email_bestaetigen">' . "\n";
            $html .= '<input type="hidden" name="csrf" value="' . self::esc($csrf) . '">' . "\n";
            $html .= '<input type="hidden" name="user_id" value="' . $eigeneId . '">' . "\n";
            $html .= '<input type="hidden" name="zurueck" class="fm-ek-zurueck" value="">' . "\n";
            $html .= '<label class="fm-form-label"><span class="fm-form-label-text">' . self::esc(Lang::t('kopf.zwei_faktor_code_mail')) . '</span>'
                . '<span class="fm-form-control"><input type="text" name="code" autocomplete="one-time-code" required></span></label>' . "\n";
            $html .= '</form>' . "\n";
            $html .= Popup::fuss('<button type="submit" form="fm-ek-schritt-form" class="fm-btn">' . self::esc(Lang::t('kopf.bestaetigen')) . '</button>');
        } elseif ($schritt === 'email_aendern_code') {
            // Nutzerwunsch 2026-09-06 (Nachtrag): eine geaenderte Adresse bei
            // aktivem E-Mail-2FA wird erst NACH dieser Bestaetigung wirksam -
            // der Code ging an die NEUE Adresse, nicht die alte (das war
            // vorher umgekehrt und brauchte einen eigenen "Code senden"-
            // Knopf, der damit entfaellt).
            $html .= '<p>' . self::esc(Lang::t('kopf.email_aendern_code_gesendet')) . '</p>' . "\n";
            if ($fehlerImSchritt) {
                $html .= '<p class="fm-schritt-fehler">' . self::esc($fehlertext) . '</p>' . "\n";
            }
            $html .= '<form id="fm-ek-schritt-form" method="post" action="settings.php" class="fm-form-row">' . "\n";
            $html .= '<input type="hidden" name="aktion" value="zwei_faktor_email_aendern_bestaetigen">' . "\n";
            $html .= '<input type="hidden" name="csrf" value="' . self::esc($csrf) . '">' . "\n";
            $html .= '<input type="hidden" name="zurueck" class="fm-ek-zurueck" value="">' . "\n";
            $html .= '<label class="fm-form-label"><span class="fm-form-label-text">' . self::esc(Lang::t('kopf.zwei_faktor_code_mail')) . '</span>'
                . '<span class="fm-form-control"><input type="text" name="code" autocomplete="one-time-code" required></span></label>' . "\n";
            $html .= '</form>' . "\n";
            $html .= Popup::fuss('<button type="submit" form="fm-ek-schritt-form" class="fm-btn">' . self::esc(Lang::t('kopf.bestaetigen')) . '</button>');
        } else {
            $zfAnfang = strlen($html);
            // Genau EIN <form>, weil in jedem der drei sich ausschliessenden
            // Zustaende (kein Faktor / erzwungen / abschaltbar) hoechstens
            // eine Aktion zur Auswahl steht. Zwei Einrichten-Knoepfe teilen
            // sich dieses eine <form> ueber ihren jeweils eigenen
            // name="aktion"-Wert am <button> selbst (Standard-HTML, kein
            // verstecktes Konfliktfeld wie beim "Code senden"-Formular oben)
            // - es wird nur das Namen/Wert-Paar des tatsaechlich geklickten
            // Knopfes mitgeschickt.
            $html .= '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
            $html .= '<input type="hidden" name="csrf" value="' . self::esc($csrf) . '">' . "\n";
            $html .= '<input type="hidden" name="user_id" value="' . $eigeneId . '">' . "\n";
            $html .= '<input type="hidden" name="zurueck" class="fm-ek-zurueck" value="">' . "\n";
            $html .= '<label class="fm-form-label"><span class="fm-form-label-text">' . self::esc(Lang::t('kopf.zweiter_faktor')) . '</span>'
                . '<span class="fm-form-control">';
            if ($mfa === '') {
                if ($totpErlaubt) {
                    $html .= '<button type="submit" name="aktion" value="zwei_faktor_totp_start" class="fm-btn-ghost">'
                        . self::esc(Lang::t('kopf.totp_einrichten')) . '</button> ';
                }
                if ($emailErlaubt) {
                    $html .= '<button type="submit" name="aktion" value="zwei_faktor_email_start" class="fm-btn-ghost">'
                        . self::esc(Lang::t('kopf.email_als_zweiten_faktor')) . '</button>';
                }
                if (!$totpErlaubt && !$emailErlaubt) {
                    $html .= '<span>' . self::esc(Lang::t('kopf.zwei_faktor_keine_option')) . '</span>';
                }
            } elseif ($mfa === 'email' && $erzwungen) {
                // Reiter "Sicherheit", "Erzwinge 2FA": der Nutzer kann sein
                // per Vorgabe eingeschaltetes E-Mail-2FA dann nicht selbst
                // abschalten - kein Knopf statt eines, der in eine
                // Fehlermeldung liefe.
                // Statt eines Hilfetexts unter der Zeile steht der Grund
                // direkt im Status: Pflicht, nicht abschaltbar.
                $html .= '<span>' . self::esc(Lang::t('kopf.status_aktiv_email_pflicht')) . '</span>';
            } else {
                $html .= '<span>' . self::esc($mfa === 'email' ? Lang::t('kopf.status_aktiv_email') : Lang::t('kopf.status_aktiv_totp')) . '</span> '
                    . '<button type="submit" name="aktion" value="mfa_deaktivieren" class="fm-btn-ghost">'
                    . self::esc(Lang::t('kopf.zweiten_faktor_abschalten')) . '</button>';
            }
            $html .= '</span></label>' . "\n";
            $html .= '</form>' . "\n";
            $html = substr($html, 0, $zfAnfang)
                . Popup::reiterInhalt('konto', 'zweifaktor', substr($html, $zfAnfang), $aktiv === 'zweifaktor');
        }

        // Nutzerwunsch 2026-09-06 (Nachtrag): waehrend eines aktiven
        // Zwei-Faktor-Schritts ist "Speichern" gesperrt - es wuerde sonst
        // das Hauptformular (Name/E-Mail/Passwort) absenden, waehrend eine
        // Code-Bestaetigung noch aussteht, was keinen Sinn ergibt.
        if ($schritt === '') {
            $html .= '<div class="fm-modal-speichern-zeile" data-pop-nur-reiter="konto:profil,konto:passwort"'
                . ($aktiv === 'zweifaktor' ? ' hidden' : '') . '>'
                . '<button type="submit" form="fm-ek-form" class="fm-btn" data-pop-absenden data-speichern>' . self::esc(Lang::t('kopf.speichern')) . '</button></div>' . "\n";
        }
        $html .= self::passwortPruefungSkript('fm-ek-pw', 'fm-ek-pw-wdh', Auth::MIN_LEN, true);

        return Popup::karte('fm-eigenes-konto-modal', Lang::t('kopf.mein_konto'), $html, '', array(
            'offen' => $flash !== null,
            'meldung' => $meldung,
        ));
    }

    /**
     * Kleiner Knopf, der den Text von $zielId in die Zwischenablage kopiert
     * (initCopyButtons() in fm.js) - dieselbe Interaktion wie settings.php
     * (settings_kopieren_knopf(), z.B. beim Bereitstellungscode), hier als
     * eigene Fassung, weil settings.php ihrerseits Layout.php einbindet und
     * nicht umgekehrt.
     */
    public static function kopierenKnopf(string $zielId): string
    {
        return '<button type="button" class="fm-btn-icon" data-copy-target="' . self::esc($zielId) . '" '
            . 'title="Kopieren" aria-label="In die Zwischenablage kopieren">'
            . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
            . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<rect x="9" y="9" width="13" height="13" rx="2"></rect>'
            . '<path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>'
            . '</svg></button>';
    }

    /**
     * Bannertexte fuer den Rueckweg aus settings_eigenes_konto_bearbeiten()
     * (?konto_msg=...) - dasselbe Muster wie settings_msg_banner() in
     * settings.php, hier eigenstaendig: dieser Banner erscheint auf JEDER
     * Seite, nicht nur auf settings.php, und die dortige Funktion ist nicht
     * ohne Autoloader von hier aus erreichbar.
     */
    private static function kontoMsgBanner(string $code): array
    {
        switch ($code) {
            case 'ok':
                return array('klasse' => 'fm-banner-info', 'text' => Lang::t('kopf.konto_gespeichert'));
            case 'csrf':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_csrf'));
            case 'sitzung':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_sitzung'));
            case 'email_vergeben':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_email_vergeben'));
            case 'passwort_zu_kurz':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_passwort_zu_kurz'));
            case 'passwort_wiederholung':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_passwort_wiederholung'));
            case 'aktuelles_passwort':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_aktuelles_passwort'));
            case 'nutzer':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_nutzer'));
            case 'zwei_faktor_noetig':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_zwei_faktor_noetig'));
            case 'code':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_code'));
            case 'totp_gesperrt':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_totp_gesperrt'));
            case 'email_2fa_gesperrt':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_email_2fa_gesperrt'));
            case 'mail_nicht_geprueft':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_mail_nicht_geprueft'));
            case 'mfa_aktiviert':
                return array('klasse' => 'fm-banner-info', 'text' => Lang::t('kopf.konto_mfa_aktiviert'));
            case 'mfa_deaktiviert':
                return array('klasse' => 'fm-banner-info', 'text' => Lang::t('kopf.konto_mfa_deaktiviert'));
            case 'zwei_faktor_erzwungen':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_zwei_faktor_erzwungen'));
            case '':
                return array('klasse' => '', 'text' => '');
            default:
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_fehler'));
        }
    }

    /**
     * Reine Anzeige-Hilfe: faerbt das Statussymbol neben Passwort und
     * Wiederholung live um, waehrend getippt wird - rot mit Kreuz, bis das
     * Passwort die Mindestlaenge erreicht bzw. die Wiederholung exakt
     * uebereinstimmt, danach gruen mit Haken. Reines Feedback, KEINE
     * Sicherheitsentscheidung - die Laenge und der Abgleich pruefen
     * serverseitig ohnehin (FM\Auth::MIN_LEN, settings_nutzer_bearbeiten()/
     * settings_eigenes_konto_bearbeiten()). Ohne JavaScript bleiben die
     * Symbole schlicht leer, das Formular funktioniert trotzdem.
     *
     * Frueher eine lokale Funktion in login.php (login_passwort_pruefung_
     * skript()) - hierher verschoben, weil das Bearbeiten-Popup der
     * Nutzerverwaltung UND das "Mein Konto"-Popup (beide ausserhalb von
     * login.php) dasselbe Verhalten brauchen; login.php ruft jetzt ebenfalls
     * diese Fassung auf.
     *
     * $leerGiltAlsUnveraendert (Partner-Rueckmeldung): in den beiden
     * Bearbeiten-Popups ist ein LEERES Passwortfeld gueltig - es heisst
     * "unveraendert lassen", kein Fehler. Ein rotes Kreuz auf einem noch gar
     * nicht beruehrten Feld waere dort irrefuehrend. login.php's
     * Kontoerstellung dagegen VERLANGT ein Passwort - dort bleibt die
     * bisherige sofortige rot/gruen-Bewertung (Vorgabe false).
     */
    public static function passwortPruefungSkript(
        string $passwortId,
        string $wiederholenId,
        int $minLaenge,
        bool $leerGiltAlsUnveraendert = false
    ): string {
        $js = '<script>(function () {' . "\n"
            . '  var minLaenge = ' . $minLaenge . ';' . "\n"
            . '  var leerOk = ' . ($leerGiltAlsUnveraendert ? 'true' : 'false') . ';' . "\n"
            . '  var pw  = document.getElementById(' . json_encode($passwortId) . ');' . "\n"
            . '  var wdh = document.getElementById(' . json_encode($wiederholenId) . ');' . "\n"
            . '  if (!pw || !wdh) { return; }' . "\n"
            . '  function status(feld, zustand) {' . "\n"
            . '    var icon = feld.parentNode.querySelector(".fm-status-icon");' . "\n"
            . '    if (icon) { icon.setAttribute("data-status", zustand); }' . "\n"
            . '  }' . "\n"
            . '  function pruefen() {' . "\n"
            . '    if (leerOk && pw.value === "") {' . "\n"
            . '      status(pw, "leer");' . "\n"
            . '      status(wdh, "leer");' . "\n"
            . '      return;' . "\n"
            . '    }' . "\n"
            . '    status(pw, pw.value.length >= minLaenge ? "gueltig" : "ungueltig");' . "\n"
            . '    status(wdh, (wdh.value !== "" && wdh.value === pw.value) ? "gueltig" : "ungueltig");' . "\n"
            . '  }' . "\n"
            . '  pw.addEventListener("input", pruefen);' . "\n"
            . '  wdh.addEventListener("input", pruefen);' . "\n"
            . '  pruefen();' . "\n"
            . '})();</script>' . "\n";
        return $js;
    }

    /**
     * Schliesst, was head() oeffnet.
     */
    /**
     * Seite "nicht gefunden" mit 404 und Ende des Aufrufs. $art 'site' oder
     * 'ms' waehlt Texte und Breadcrumb; dieselbe Seite auch, wenn es das Ziel
     * gibt, nur nicht fuer diesen Nutzer. Braucht FM\SecurityConfig.
     */
    public static function nichtGefunden(PDO $pdo, array $cfg, array $user, string $art, ?array $kontoFlash, bool $zurueck = true): void
    {
        $site = $art === 'site';
        $start = $site ? 'index.php' : 'miniserver.php';
        http_response_code(404);
        echo self::head(Lang::t($art . '.nicht_gefunden_titel'), $site ? 'fleet' : 'miniserver', $user, '', array(
            array('label' => Lang::t($site ? 'nav.standorte' : 'nav.miniserver'), 'href' => $start),
            array('label' => Lang::t($art . '.unbekannt')),
        ), false, $kontoFlash, Auth::remoteSupportAktiv($pdo), \FM\SecurityConfig::loadEffective($pdo, $cfg));
        echo '<div class="fm-card"><div class="fm-banner fm-banner-danger">' . self::esc(Lang::t($art . '.ist_unbekannt')) . '</div>'
            . ($zurueck ? '<p><a href="' . $start . '">' . self::esc(Lang::t($art . '.zurueck_zur_uebersicht')) . '</a></p>' : '')
            . '</div>' . "\n";
        echo self::foot();
        exit;
    }

    public static function foot(): string
    {
        $html = '</main>' . "\n";
        // Versionszeile unter der Hauptbox (Spec 2026-09-28-server-updates,
        // Abschnitt 3) - ausserhalb von <main>, rechtsbuendig.
        $html .= '<footer class="fm-version">SmartFleet ' . self::esc(\FM\Version::aktuell()) . '</footer>' . "\n";
        $html .= '</body>' . "\n";
        $html .= '</html>' . "\n";
        return $html;
    }

    /**
     * Prueft die Sitzung anhand des Cookies und leitet auf die Anmeldung
     * um, wenn keine gueltige Sitzung vorliegt. Eine Sitzung mit
     * pending=1 (Passwort richtig, zweiter Faktor fehlt) zaehlt hier wie
     * "nicht angemeldet" - sie darf nur die Code-Eingabe der Anmeldeseite
     * sehen, sonst nichts. Bei Umleitung endet das Skript hier.
     *
     * @return array ['ok'=>true,'user_id'=>int,'pending'=>false]
     */
    // Darf diese Sitzung eine geschuetzte Seite sehen?
    //
    // Herausgezogen aus requireSession, damit die ENTSCHEIDUNG pruefbar ist:
    // requireSession selbst ruft header() und exit auf und laesst sich in einem
    // Testlaeufer nicht aufrufen, ohne ihn zu beenden. Diese Funktion ist die
    // eigentliche Sicherheitsregel und hat eigene Tests.
    //
    // pending zaehlt wie NICHT angemeldet: Passwort richtig, zweiter Faktor
    // fehlt noch. So eine Sitzung darf ausschliesslich die Code-Eingabe sehen -
    // wuerde sie hier durchgelassen, haette der zweite Faktor keine Wirkung.
    public static function sessionOk(array $chk): bool
    {
        if (!isset($chk['ok']) || !$chk['ok']) {
            return false;
        }
        return empty($chk['pending']);
    }

    /**
     * Liest (und loescht) den "Mein Konto"-Flash der aktuellen Sitzung fuer
     * head()s $kontoFlash-Parameter - der duenne, unvermeidbar unreine Teil
     * (Cookie + Datenbank), den jedes UI-Skript vor seinem sonst reinen
     * Rendern einmal aufruft, statt die Cookie-Lese-Logik viermal zu
     * wiederholen (index.php/site.php/miniserver.php/settings.php).
     */
    public static function kontoFlashLesen(PDO $pdo): ?array
    {
        $sid = self::sid();
        return Session::takeFlash($pdo, $sid);
    }

    /**
     * Liest denselben Sitzungs-Flash EINMAL und trennt ihn in den
     * Ergebnisbanner einer Aktion (z.B. "nutzer_bearbeitet") und den
     * "Mein Konto"-Flash - beide teilen sich denselben Sitzungs-Slot
     * (FM\Session::setFlash() haelt hoechstens einen), nie gleichzeitig
     * gesetzt. Ersetzt in settings.php/site.php/miniserver.php den
     * frueheren Weg ueber ?msg=... in der Adresse (Nutzerwunsch: auch der
     * Ergebniscode einer Aktion soll nicht in der URL/im Browserverlauf/im
     * Server-Log stehen, wie schon beim "Mein Konto"-Popup) - die
     * schreibende Seite legt dafuer statt ?msg=... einen Flash mit
     * 'banner_msg' (und optional 'banner_n' fuer die Anzahl einer
     * Sammelaktion) an.
     *
     * @return array{msg: string, n: int, konto: ?array}
     */
    public static function flashLesen(PDO $pdo): array
    {
        $flash = self::kontoFlashLesen($pdo);
        if (is_array($flash) && array_key_exists('banner_msg', $flash)) {
            return array(
                'msg'   => (string)$flash['banner_msg'],
                'n'     => isset($flash['banner_n']) ? (int)$flash['banner_n'] : 0,
                'name'  => isset($flash['banner_name']) ? (string)$flash['banner_name'] : '',
                'konto' => null,
            );
        }
        return array('msg' => '', 'n' => 0, 'name' => '', 'konto' => $flash);
    }

    public static function requireSession(PDO $pdo): array
    {
        $sid = self::sid();
        $chk = Session::check($pdo, $sid, time());
        if (!self::sessionOk($chk)) {
            header('Location: login.php');
            exit;
        }
        self::$updatePdo = $pdo;
        return $chk;
    }

    /**
     * Hinweis auf eine neue Server-Version (Spec 2026-09-28-server-updates,
     * Abschnitt 7) - fail-open: ein Fehler hier darf keine Seite verhindern.
     */
    private static function updateHinweis(array $user): string
    {
        if (self::$updatePdo === null || !isset($user['id'])) {
            return '';
        }
        try {
            require_once __DIR__ . '/UpdateHinweis.php';
            return UpdateHinweis::html(self::$updatePdo, (int)$user['id'],
                isset($_COOKIE['fm_upd_weg']) ? (string)$_COOKIE['fm_upd_weg'] : '',
                isset($user['rolle']) ? (string)$user['rolle'] : null);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Leitet ein CSRF-Merkzeichen aus der Sitzungs-ID ab.
     *
     * Bewusst KEINE eigene Ablage (Datenbankspalte oder zweites Cookie) -
     * das Merkzeichen gehoert in die Sitzung, sonst entstehen zwei
     * Zustaende, die auseinanderlaufen koennen (Task 8). Die Sitzungs-ID
     * selbst ist ein 32 Byte langer Zufallswert (siehe Session::start()) und
     * steht nur im HttpOnly-Cookie - eine fremde Seite kennt sie nicht und
     * kann dieses Merkzeichen deshalb nicht berechnen, auch wenn sie den
     * angemeldeten Partner zu einem Formularversand verleitet.
     */
    public static function csrfToken(string $sid): string
    {
        return hash('sha256', 'fm-csrf|' . $sid);
    }

    /** Merkzeichen aus Formular oder Kopf gegen das erwartete; leer ist nie gleich. */
    public static function csrfGleich(string $soll, string $ist): bool
    {
        return $ist !== '' && hash_equals($soll, $ist);
    }

    /** Sitzungs-ID aus dem Cookie, leer ohne Cookie. */
    public static function sid(): string
    {
        return isset($_COOKIE[self::SID_COOKIE]) ? (string)$_COOKIE[self::SID_COOKIE] : '';
    }

    /**
     * Liest die Farbwahl aus dem Cookie. Alles ausser dem Wert 'dark' gilt
     * als hell - eine unbekannte oder fehlende Wahl fuehrt nicht zu einem
     * Fehler.
     */
    private static function currentTheme(): string
    {
        if (isset($_COOKIE[self::THEME_COOKIE]) && $_COOKIE[self::THEME_COOKIE] === 'dark') {
            return 'dark';
        }
        return 'light';
    }

    /**
     * Das Server-Icon vor "SmartFleet" im Kopf, inline statt <img src=...> -
     * derselbe Grund wie in setup.php: dieser Hoster liefert .svg-Dateien
     * per HTTP mit 404 aus (gemessen), inline haengt an keiner
     * Hoster-Eigenheit. icon-transparent.svg (ohne den gruenen Quadrat-
     * Hintergrund), nicht icon.svg - der Kopf ist schmal, ein eigener
     * Kachel-Hintergrund waere hier ein zweites, unpassendes Element.
     */
    /**
     * $groesse/$farbe parametrisiert (Nutzerwunsch 2026-09-06: dasselbe Logo
     * gross auf der Anmeldeseite, siehe login.php) - Vorgabe 44/currentColor
     * bleibt exakt der bisherige, einzige Aufrufer (Kopf-Marke) unveraendert.
     * Der Cache ist deshalb nach Groesse+Farbe geschluesselt, nicht mehr ein
     * einzelner Wert.
     */
    public static function iconSvg(int $groesse = 44, string $farbe = 'currentColor'): string
    {
        static $cache = array();
        $schluessel = $groesse . ':' . $farbe;
        if (isset($cache[$schluessel])) {
            return $cache[$schluessel];
        }
        $inhalt = @file_get_contents(__DIR__ . '/../../icons/icon-transparent.svg');
        if ($inhalt === false) {
            $cache[$schluessel] = '';
            return $cache[$schluessel];
        }
        $inhalt = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $inhalt);
        $inhalt = preg_replace('/ width="512" height="512"/', '', $inhalt, 1);
        $inhalt = str_replace(
            '<svg ',
            '<svg width="' . $groesse . '" height="' . $groesse . '" style="display:block;flex:none" ',
            $inhalt
        );
        // Die "Wolke" (Ringe, Diagonalen, vier Punkte) ist fest schwarz
        // (#08120B) - auf dem dunklen Kopf ginge sie sonst unter. Nur diese
        // Linien wechseln auf currentColor (folgt automatisch der Text-
        // farbe des Kopfes, hell wie dunkel); die eigenen Farben der
        // Geraete-Zeichnung darunter (orange/tuerkis/grau) bleiben unberuehrt
        // - die stellen ein echtes Geraet dar, keinen Text.
        $inhalt = str_replace('#08120B', $farbe, $inhalt);
        $cache[$schluessel] = $inhalt;
        return $cache[$schluessel];
    }

    /**
     * Favicon als Data-URI statt <link href="icons/favicon.svg"> - derselbe
     * Grund wie bei iconSvg()/deviceIconSvg(): dieser Hoster liefert .svg-
     * Dateien per HTTP mit 404 aus, unabhaengig von eigener .htaccess. Ein
     * <link>, der auf eine echte Datei zeigt, waere dort ein kaputtes
     * Favicon; eine Data-URI haengt an nichts Externem und funktioniert
     * damit auf jedem Hoster.
     *
     * Eigene Datei favicon.svg, NICHT icon.svg (Partner-Rueckmeldung
     * 2026-09-18): Das volle Marken-Icon (vier Ringe, Diagonalen,
     * Mittelgeraet) verliert bei 16px jede Kontur und wirkt wie eine Bluete.
     * favicon.svg traegt eine eigens dafuer vereinfachte, bei 16px noch
     * lesbare Zeichnung - Begruendung dort im Dateikommentar.
     */
    public static function faviconLink(): string
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $inhalt = @file_get_contents(__DIR__ . '/../../icons/favicon.svg');
        if ($inhalt === false) {
            $cache = '';
            return $cache;
        }
        $cache = '<link rel="icon" type="image/svg+xml" href="data:image/svg+xml;base64,'
            . base64_encode($inhalt) . '">' . "\n";
        return $cache;
    }

    /**
     * Inline-SVG fuer eine kleine Geraete-/Typ-Markierung (Miniserver,
     * LoxBerry, Standort-Pin) - derselbe Grund wie bei iconSvg(): dieser
     * Hoster liefert .svg-Dateien per HTTP mit 404 aus, inline haengt an
     * keiner Hoster-Eigenheit. Anders als iconSvg() wird keine Farbe
     * ersetzt - diese Zeichnungen tragen ihre eigenen Farben, keinen an den
     * Seitenhintergrund angepassten "Wolken"-Umriss.
     */
    public static function deviceIconSvg(string $datei, int $groesse = 20): string
    {
        static $cache = array();
        $schluessel = $datei . ':' . $groesse;
        if (isset($cache[$schluessel])) {
            return $cache[$schluessel];
        }
        $inhalt = @file_get_contents(__DIR__ . '/../../icons/' . $datei . '.svg');
        if ($inhalt === false) {
            $cache[$schluessel] = '';
            return $cache[$schluessel];
        }
        $inhalt = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $inhalt);
        $inhalt = str_replace(
            '<svg ',
            '<svg width="' . $groesse . '" height="' . $groesse . '" style="display:block" ',
            $inhalt
        );
        $cache[$schluessel] = $inhalt;
        return $cache[$schluessel];
    }

    /**
     * Rohes SVG-Asset aus server/icons/ (Phase 4: SVG-Anschlussskizzen) -
     * $datei traegt hier die Endung (anders als deviceIconSvg(), das sie
     * selbst anhaengt), weil diese Methode fuer beliebige Dateien in der
     * Ablage gedacht ist, nicht nur fuer kleine, nach Konvention benannte
     * Symbole. Entfernt NUR die <?xml ... ?>-Prolog-Zeile (mehrere
     * eingebettete SVGs im selben HTML-Dokument duerfen sie nicht mehrfach
     * mitbringen, sonst ist das HTML ungueltig) - anders als
     * deviceIconSvg() KEINE erzwungene width/height: diese Zeichnungen
     * sollen ueber ihre eigene viewBox plus umgebendes CSS skalieren.
     */
    public static function assetSvgRoh(string $datei): string
    {
        static $cache = array();
        if (isset($cache[$datei])) {
            return $cache[$datei];
        }
        $inhalt = @file_get_contents(__DIR__ . '/../../icons/' . $datei);
        if ($inhalt === false) {
            $cache[$datei] = '';
            return $cache[$datei];
        }
        $cache[$datei] = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $inhalt);
        return $cache[$datei];
    }

    /**
     * Kleines Strichzeichnungs-Icon (Feather-Icons-Stil, 24x24-Raster,
     * 2px-Strich) fuer Aktions-Knoepfe - stroke="currentColor" uebernimmt
     * automatisch die Textfarbe des umgebenden Knopfes, anders als
     * iconSvg()/deviceIconSvg() oben keine Datei, sondern eingebettete
     * Pfaddaten (die Symbole sind zu klein, um eine eigene .svg-Datei je
     * Symbol zu rechtfertigen).
     */
    public static function aktionIconSvg(string $pfade): string
    {
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
            . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
            . $pfade . '</svg>';
    }

    /**
     * Pfeil in eine Ablage - Download. Ein einziger Ort statt einer Kopie je
     * Reiter (Backup, Projekt, ...): zwei Fassungen desselben Symbols
     * liefen sonst beim naechsten Icon-Wechsel auseinander.
     */
    public static function iconDownload(): string
    {
        return self::aktionIconSvg('<path d="M12 3v12"/><path d="M7 10l5 5 5-5"/><path d="M4 19h16"/>');
    }

    /** Pfeil aus einer Ablage heraus, nach oben - Einchecken. Der senkrechte Spiegel von iconDownload(). */
    public static function iconUpload(): string
    {
        return self::aktionIconSvg('<path d="M12 21V9"/><path d="M7 14l5-5 5 5"/><path d="M4 5h16"/>');
    }

    /** Kamera - "Als Bild speichern" (chart.php/systemchart.php, Vollbild-Verlauf). */
    public static function iconKamera(): string
    {
        return self::aktionIconSvg(
            '<path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>'
            . '<circle cx="12" cy="13" r="4"/>'
        );
    }

    /** Gestricheltes Rechteck - "Bereich zoomen" (chart.php/systemchart.php, Bereich-Zoom-Knopf). */
    public static function iconBereichZoom(): string
    {
        return self::aktionIconSvg('<rect x="3" y="3" width="18" height="18" rx="1" stroke-dasharray="3 3"/>');
    }

    /**
     * Kreispfeil gegen den Uhrzeigersinn - Filter oder Suche zuruecksetzen
     * (vorher das Schriftzeichen &#8634;), gespiegelt auch "Werteliste
     * anfordern" in den Systemwerten. Eigenes Symbol, weil iconUndo() fuer
     * "Auscheckung zurueckziehen" steht.
     */
    public static function iconZuruecksetzen(): string
    {
        return self::aktionIconSvg('<path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/>');
    }

    /** Kreisfoermiger Ruecksetzpfeil - Auscheckung zurueckziehen. */
    public static function iconUndo(): string
    {
        return self::aktionIconSvg('<path d="M3 4v6h6"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L3 10"/>');
    }

    /**
     * Doppelter Kreispfeil - automatische Aktualisierung (chart.php/
     * systemchart.php, Ein/Aus-Schalter fuer die Daueranzeige). Bewusst ein
     * eigenes Symbol statt iconUndo(): dessen einzelner Ruecksetzpfeil steht
     * an anderer Stelle bereits fuer "rueckgaengig machen", ein Doppelpfeil
     * ist das ueblichere Zeichen fuer "aktualisieren".
     */
    public static function iconAktualisieren(): string
    {
        return self::aktionIconSvg(
            '<path d="M23 4v6h-6"/><path d="M1 20v-6h6"/>'
            . '<path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10"/>'
            . '<path d="M20.49 15a9 9 0 0 1-14.85 3.36L1 14"/>'
        );
    }

    /**
     * Kreis aus zwei Pfeilen - "Update verfuegbar" neben der Miniserver-
     * Firmware (Ui\Firmware). Dieselbe Form wie iconAktualisieren(), eigene
     * Methode, damit ein spaeterer Wechsel des einen das andere nicht mitzieht.
     */
    public static function iconUpdate(): string
    {
        return self::aktionIconSvg(
            '<path d="M23 4v6h-6"/><path d="M1 20v-6h6"/>'
            . '<path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10"/>'
            . '<path d="M20.49 15a9 9 0 0 1-14.85 3.36L1 14"/>'
        );
    }

    /**
     * Button "Alle Freigaben loeschen" (Reiter Charts, Listen Dashboards und
     * Systemschemata; Entwurf Variante B, 2026-11-04): Text-Button in
     * Gefahrfarbe, zunaechst verborgen - das Seitenskript zeigt ihn, sobald
     * die Liste eine Freigabe enthaelt. $attr ist der Hook des Skripts.
     */
    public static function alleFreigabenKnopf(string $attr): string
    {
        return '<button type="button" class="fm-btn-alle-freigaben"' . $attr . ' hidden>'
            . self::iconTeilen() . '<span>' . self::esc(Lang::t('freigabe.alle_loeschen')) . '</span></button>' . "\n";
    }

    /** Box mit Pfeil nach oben - "Freigabe" (chart.php/systemchart.php, Freigabe-Knopf). */
    public static function iconTeilen(): string
    {
        return self::aktionIconSvg(
            '<path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/>'
            . '<polyline points="16 6 12 2 8 6"/><line x1="12" y1="2" x2="12" y2="15"/>'
        );
    }

    /**
     * Sanduhr - eine angestossene Aktion laeuft noch (Systemwerte: der Wert
     * wurde angefordert, die Antwort des Miniservers steht noch aus).
     * Nutzerkorrektur 2026-09-22: eine erste Fassung mit geraden Diagonalen
     * traf sich in der Mitte in einem einzigen Punkt und sah bei 18px
     * Kantenlaenge (runde Linienenden, siehe aktionIconSvg()) eher nach
     * einem Ventilsymbol aus. Jetzt zwei geschwungene Linien je Seite mit
     * einem kurzen, sichtbaren Steg in der Mitte statt eines Punktes -
     * dadurch bleibt die Wespentaille des Glases auch klein erkennbar.
     */
    public static function iconSanduhr(): string
    {
        return self::aktionIconSvg(
            '<path d="M6 3h12"/><path d="M6 21h12"/>'
            . '<path d="M6 3c0 5 5 5 5 9c0 4-5 4-5 9"/>'
            . '<path d="M18 3c0 5-5 5-5 9c0 4 5 4 5 9"/>'
        );
    }

    /** Papierkorb - Loeschen. */
    public static function iconTrash(): string
    {
        return self::aktionIconSvg(
            '<path d="M3 6h18"/>'
            . '<path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>'
            . '<path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>'
            . '<path d="M10 11v6"/><path d="M14 11v6"/>'
        );
    }

    /** Stift - Umbenennen/Bearbeiten. */
    public static function iconEdit(): string
    {
        return self::aktionIconSvg(
            '<path d="M12 20h9"/>'
            . '<path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"/>'
        );
    }

    /** Zwei ueberlappende Blaetter - Als Kopie speichern. */
    public static function iconCopy(): string
    {
        return self::aktionIconSvg(
            '<path d="M11 9h9a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-9a2 2 0 0 1-2-2v-9a2 2 0 0 1 2-2z"/>'
            . '<path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>'
        );
    }

    /**
     * Diskette - "Programm herunterladen" im Projekt-Reiter (Nutzerwunsch
     * 2026-09-13: das Download-Symbol dort war identisch zum Auschecken-
     * Pfeil der eigenen Projektdateien direkt darunter). iconDownload()
     * bleibt fuer Auschecken und die Backup-Downloads unveraendert - nur
     * dieser eine Aufrufer wechselt.
     */
    public static function iconSave(): string
    {
        return self::aktionIconSvg(
            '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>'
            . '<path d="M17 21v-8H7v8"/>'
            . '<path d="M7 3v5h8"/>'
        );
    }

    /** Auge - etwas sichtbar machen (Kennwort anzeigen). */
    public static function iconEye(): string
    {
        return self::aktionIconSvg(
            '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>'
            . '<circle cx="12" cy="12" r="3"/>'
        );
    }

    /**
     * Pfeil nach unten - oeffnet eine Auswahlliste (Schriftgroesse im
     * Systemschema). Eigenes Symbol statt des Pfeils, den ein <select>
     * mitbringt: Hier steht ein Eingabefeld daneben, in das man auch
     * tippen kann, und der Pfeil gehoert zum Knopf, nicht zum Feld.
     */
    public static function iconChevronUnten(): string
    {
        return self::aktionIconSvg('<path d="M6 9l6 6 6-6"/>');
    }

    /** Winkel nach links/rechts - Blaettern in der Miniserver-Leiste (FM\Ui\MsTabs). */
    public static function iconChevronLinks(): string
    {
        return self::aktionIconSvg('<path d="M15 6l-6 6 6 6"/>');
    }

    public static function iconChevronRechts(): string
    {
        return self::aktionIconSvg('<path d="M9 6l6 6-6 6"/>');
    }

    /** Pluszeichen - etwas hinzufuegen (Knopf "Kachel hinzufuegen"). */
    public static function iconPlus(): string
    {
        return self::aktionIconSvg('<path d="M12 5v14"/><path d="M5 12h14"/>');
    }

    /**
     * Bild - der Knopf "Hintergrundbild" in der Vollansicht eines
     * Systemschemas. Rahmen, Sonne und ein angedeuteter Berg: dasselbe
     * Zeichenvokabular wie die uebrigen Symbole (nur Striche, kein
     * Flaechenfueller), damit es neben Stift und Teilen nicht aus der Reihe
     * faellt.
     */
    public static function iconBild(): string
    {
        return self::aktionIconSvg(
            '<rect x="3" y="4" width="18" height="16" rx="2"/>'
            . '<circle cx="8.5" cy="9.5" r="1.5"/>'
            . '<path d="M21 16l-5-5-6 6-3-3-4 4"/>'
        );
    }

    /**
     * Die Kopfzeile einer reinen ANZEIGESEITE: Marke links, rechts der Name
     * dessen, was gezeigt wird, und die Werkzeuge dazu.
     *
     * Eine Stelle fuer beide Seiten, die es gibt - die oeffentliche Freigabe
     * (share.php, Chart und Dashboard) und die Dashboard-Vollansicht. Sie
     * sollen zeichengleich aussehen, damit ein Dashboard auf einem Monitor
     * dieselbe Flaeche hat, egal ueber welchen der beiden Wege es dort
     * hinkam (Nutzerwunsch 2026-09-24). Zwei Fassungen desselben Kopfes
     * liefen beim naechsten Umbau auseinander.
     *
     * $titel und $unter stehen in EINER Zeile, durch "·" getrennt, rechts -
     * nicht untereinander: Jede Zeile Kopf ist eine Zeile weniger Diagramm.
     *
     * $werkzeug ist fertiges, bereits maskiertes Markup (die Icon-Knoepfe der
     * Vollansicht); leer auf der Freigabe-Seite, die nichts zu bedienen hat.
     */
    public static function shareKopf(
        string $partnerName, string $titel, string $unter, string $werkzeug = '', string $mitte = ''
    ): string {
        $html = '<header class="fm-share-kopf">' . "\n";
        $html .= '<div class="fm-share-marke">' . self::iconSvg(28) . '<span>SmartFleet</span></div>' . "\n";
        // Fertiges, bereits maskiertes Markup fuer die MITTE des Kopfes -
        // bisher nur der Warnhinweis "noch nicht gespeichert" der
        // Dashboard-Vollansicht. Absolut positioniert (fm.css), damit er
        // wirklich mittig steht und nicht zwischen Marke und Werkzeugen
        // eingeklemmt wird.
        if ($mitte !== '') {
            $html .= $mitte;
        }
        if ($partnerName !== '') {
            $html .= '<div class="fm-share-partner">' . self::esc($partnerName) . '</div>' . "\n";
        }
        $html .= '<div class="fm-share-kopf-rechts">' . "\n";
        $teile = array();
        if ($titel !== '') { $teile[] = $titel; }
        if ($unter !== '') { $teile[] = $unter; }
        if (count($teile) > 0) {
            $html .= '<h1 class="fm-share-titel">' . self::esc(implode(' · ', $teile)) . '</h1>' . "\n";
        }
        if ($werkzeug !== '') {
            $html .= '<div class="fm-share-werkzeug">' . $werkzeug . '</div>' . "\n";
        }
        $html .= '</div>' . "\n";
        $html .= '</header>' . "\n";
        return $html;
    }

    /**
     * Kreuz - Meldung schliessen. Steht als <template id="fm-icon-x"> auf
     * JEDER Seite (siehe head()), damit die Skripte es nehmen koennen:
     * fm.js, charts-auswahl.js und dashboard.js bauen ihr Schliessen-Kreuz
     * erst zur Laufzeit und hatten dort bis 2026-09-24 ein Schriftzeichen
     * (&times;) - genau das, was die Projektregel "Symbole sind gezeichnet"
     * ausschliesst.
     */
    public static function iconX(): string
    {
        return self::aktionIconSvg('<path d="M6 6l12 12"/><path d="M18 6L6 18"/>');
    }

    /** Stift - Bearbeitungsmodus ein- und ausschalten (Dashboard-Vollansicht). */
    public static function iconStift(): string
    {
        return self::aktionIconSvg(
            '<path d="M12 20h9"/>'
            . '<path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>'
        );
    }

    /** Offenes Schloss - Entsperren (nur Rolle Inhaber). */
    public static function iconUnlock(): string
    {
        return self::aktionIconSvg(
            '<path d="M5 11h14a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2z"/>'
            . '<path d="M7 11V7a5 5 0 0 1 9.9-1"/>'
        );
    }

    /** Mond - in den dunklen Modus wechseln (Kopfzeile, Hell/Dunkel-Button). */
    public static function iconMond(): string
    {
        return self::aktionIconSvg('<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9z"/>');
    }

    /** Sonne - in den hellen Modus wechseln (Kopfzeile, Hell/Dunkel-Button). */
    public static function iconSonne(): string
    {
        return self::aktionIconSvg(
            '<circle cx="12" cy="12" r="4"/>'
            . '<path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2'
            . 'M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>'
        );
    }

    /** Haken - "ja" (z. B. Passwort Tresor: automatisch uebermittelt). */
    /** Offener Kreis, dreht sich per CSS - ein Speichern laeuft (speichern.js). */
    public static function iconLaeuft(): string
    {
        return self::aktionIconSvg('<path d="M21 12a9 9 0 1 1-6.2-8.56"/>');
    }

    public static function iconCheck(): string
    {
        return self::aktionIconSvg('<path d="M20 6 9 17l-5-5"/>');
    }

    /** Geschlossenes Schloss - ein Tresor ist eingerichtet (Standortliste, Reiter "Standort Management"). */
    public static function iconLock(): string
    {
        return self::aktionIconSvg(
            '<path d="M5 11h14a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2z"/>'
            . '<path d="M7 11V7a5 5 0 0 1 10 0v4"/>'
        );
    }

    /** Raute/Hash - Pruefsummen-Download. Ein einziger Ort statt einer Kopie je Seite. */
    public static function iconHash(): string
    {
        return self::aktionIconSvg('<path d="M9 3 7 21"/><path d="M17 3l-2 18"/><path d="M4 9h16"/><path d="M3 15h16"/>');
    }

    /** Zahnrad (Konfigurations-Knopf) - 24x24, dasselbe Muster wie iconSanduhr(). */
    public static function iconZahnrad(): string
    {
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
            . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<circle cx="12" cy="12" r="3"></circle>'
            . '<path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 '
            . '1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 '
            . '1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>'
            . '</svg>';
    }

    /**
     * Baut die obere Navigation. self::$navItems traegt Uebersetzungs-
     * schluessel, keine fertigen Texte mehr (siehe Lang) - trotzdem ueber
     * esc(), damit diese Stelle nicht die eine Ausnahme von der Regel ist.
     */
    private static function nav(string $aktiv, array $user): string
    {
        $out = '';
        foreach (self::$navItems as $key => $eintrag) {
            // Nutzerwunsch: "Systemadministration" existiert fuer eine Rolle
            // unterhalb der geforderten Mindestrolle nicht einmal sichtbar -
            // kein ausgegrauter oder gesperrter Punkt, er fehlt komplett.
            if ($eintrag['mindestrolle'] !== null && !Rollen::darf($user, $eintrag['mindestrolle'])) {
                continue;
            }
            $cls = 'fm-nav-item' . ($key === $aktiv ? ' fm-nav-item-active' : '');
            $href = ($key === 'fleet') ? 'index.php' : ($key . '.php');
            $out .= '<a class="' . $cls . '" href="' . self::esc($href) . '">'
                . self::esc(Lang::t($eintrag['lang'])) . '</a>' . "\n";
        }
        return $out;
    }
}
