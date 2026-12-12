<?php
// Einstellungen: Standort anlegen (Bereitstellungscode), Nutzer, Mailversand,
// Lizenz (Anzeige und Aktivierung einer neuen).
//
// Sicherheitskritischer Teil der Partner-UI wie action.php/download.php
// (Task-10-Brief): Sitzung zuerst, CSRF mit hash_equals bei jeder
// veraendernden Aktion, nur POST fuer alles, was etwas aendert,
// Audit::log VOR der Wirkung.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG: kein Autoloader - jede hier benutzte Klasse wird explizit
// geladen (siehe login.php: in Subsystem 3 sind an dieser Stelle schon
// zwei Fatal Errors entstanden).
foreach (array('Config', 'Db', 'Auth', 'Session', 'Totp', 'Mailer', 'MailConfig', 'SecurityConfig', 'Audit', 'Store', 'B64', 'Cert', 'Notzugang', 'Rollen', 'Roots', 'BackupStore', 'Lizenz', 'Chart', 'ChartKatalog', 'Version', 'ReleaseKey', 'UpdatePlaner', 'Geraet', 'Nummern', 'Ed', 'Vault') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/UpdatesReiter.php';
require_once __DIR__ . '/../lib/Api/Enroll.php';
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Popup.php';
require_once __DIR__ . '/../lib/Ui/Loeschfolgen.php';
require_once __DIR__ . '/../lib/Ui/Enroll.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Ui/VaultApi.php';
require_once __DIR__ . '/../lib/Ui/ChartsEinstellungen.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';

// Fuer die Testmail beim Aktivieren von E-Mail-2FA (Nutzerwunsch
// 2026-09-06) und die Aenderung der Anmeldeadresse: derselbe
// Einmalcode-Mechanismus wie beim echten Anmeldevorgang (FM\Mailcode).
require_once __DIR__ . '/../lib/Mailcode.php';

// Kein "use" - siehe login.php: alle oeffentlichen Skripte schreiben die
// Klassen voll qualifiziert, damit es an jeder Stelle gleich aussieht.

// Reiterschluessel der Seite - eine Weissliste, von Dispatcher UND
// Ausgabefunktion benutzt, damit ein Query-Parameter niemals einen
// beliebigen Wert in data-tab/data-tabpanel eintragen kann.
const SETTINGS_REITER = array('standort', 'nutzer', 'mail', 'lizenz', 'sicherheit', 'updates');

// ============================================================
// Kleine Bausteine, mehrfach gebraucht.
// ============================================================

/**
 * Acht Wiederherstellungscodes - dieselbe Form wie login.php sie beim
 * Pruefen erwartet (fm_puser.recovery: Hashes, durch Komma getrennt, ein
 * verbrauchter wird geleert statt entfernt). Reine Funktion, kein
 * Datenbankzugriff - die Codes selbst sind Zufall, nichts an ihrer Bildung
 * haengt von der Datenbank ab.
 *
 * @return array ['raw'=>string[8], 'hash_csv'=>string]
 */
function settings_recovery_erzeugen(): array
{
    $raw = array();
    for ($i = 0; $i < 8; $i++) {
        // 5 Byte = 10 Hex-Zeichen je Code - kurz genug zum Abtippen, lang
        // genug (40 Bit) um bei acht Codes und einer Drossel (Auth::
        // throttleCheck, siehe login.php login_schritt_mfa) nicht praktisch
        // erratbar zu sein.
        $raw[] = bin2hex(random_bytes(5));
    }
    $hashes = array_map(function ($c) {
        return hash('sha256', $c);
    }, $raw);
    return array('raw' => $raw, 'hash_csv' => implode(',', $hashes));
}

/**
 * Laeuft dieser Server auf einem LoxBerry? Erkennbar an der
 * Systemkonfiguration des LoxBerry unter <LBHOMEDIR>/config/system/. Den
 * Basispfad liefert die Umgebung (Apache exportiert ihn in envvars), nie ein
 * fest eingetragener Pfad - der ist auf einem LoxBerry nur die Vorgabe.
 */
function settings_auf_loxberry(): bool
{
    $basis = getenv('LBHOMEDIR');
    if ($basis === false || $basis === '') {
        $basis = isset($_SERVER['LBHOMEDIR']) ? (string)$_SERVER['LBHOMEDIR'] : '';
    }
    return $basis !== '' && is_file($basis . '/config/system/general.json');
}

/**
 * Baut den vollstaendigen, ins Plugin einzufuegenden Bereitstellungscode
 * (Spec 4.1: Server-URL, Einmal-Token, CA-Fingerprint) aus dem rohen Token
 * von FM\Ui\Enroll::createCode() und einem bereits aufgeloesten CA-Zertifikat
 * (siehe settings_ca_cert_ermitteln()).
 *
 * Reine Funktion (kein Datenbankzugriff, kein header()/exit). Liefert eine
 * leere Zeichenkette bei fehlenden/kaputten Eingaben statt zu werfen - der
 * AUFRUFER (settings_standort_anlegen()) muss das VOR jeder Wirkung pruefen
 * (Reviewbefund 2/3): ein leeres Ergebnis hier darf nicht erst nach dem
 * Anlegen des Tokens auffallen, weil der Bereitstellungscode nur EINMAL
 * gezeigt wird - ein dann unvollstaendig angezeigter Code waere der Standort
 * unwiederbringlich los.
 */
function settings_bereitstellungscode_bauen(string $baseUrl, string $caCert, string $token): string
{
    if ($baseUrl === '' || $caCert === '' || $token === '') {
        return '';
    }
    try {
        $ca  = FM\Cert::decode($caCert);
        $pub = FM\B64::decode((string)$ca['pub']);
    } catch (\Throwable $e) {
        return '';
    }
    $fingerprint = FM\B64::encode(hash('sha256', $pub, true));
    $felder = array('u' => $baseUrl, 't' => $token, 'f' => $fingerprint);
    // "l":1 - der Server laeuft auf einem LoxBerry (LoxBerry-Server-Plugin,
    // nur fuer interne Tests) mit selbst signiertem Zertifikat. Der Client
    // prueft das Zertifikat dann nicht; die Signaturen der Requests bleiben
    // davon unberuehrt. Fehlt das Feld, gilt alles wie bisher.
    if (settings_auf_loxberry()) {
        $felder['l'] = 1;
    }
    $json = json_encode($felder);
    if ($json === false) {
        return '';
    }
    return 'FM1-' . FM\B64::encode($json);
}

/**
 * CA-Zertifikat fuer den Bereitstellungscode: config.php's ca_cert, wenn
 * gesetzt, sonst aus srv_chain herausgeloest (<site-zertifikat>~<ca-
 * zertifikat>) - EXAKT derselbe Ausweg wie FM\Api\Enroll::caCertFromChain()
 * (Reviewbefund 2). srv_chain ist im Gegensatz zu ca_cert ein von
 * Config::load() erzwungenes Pflichtfeld, deshalb fast immer verfuegbar;
 * eine leere oder kaputte srv_chain liefert trotzdem nur eine leere
 * Zeichenkette statt zu werfen - settings_standort_anlegen() prueft das VOR
 * jeder Wirkung.
 */
function settings_ca_cert_ermitteln(string $caCert, string $srvChain): string
{
    if ($caCert !== '') {
        return $caCert;
    }
    // Die Zerlegung der Kette macht Api\Enroll - sie war hier nachgebaut, und
    // zwei Fassungen derselben Regel driften irgendwann auseinander
    // (Abschluss-Review Subsystem 4). Diese Funktion bleibt als duenne Huelle
    // bestehen, weil sie zusaetzlich den Vorrang von ca_cert entscheidet.
    return FM\Api\Enroll::caCertFromChain($srvChain);
}

// ============================================================
// Entscheidungsfunktionen - jede pruefbar ohne HTTP, gleiches Muster wie
// action_ausfuehren() (action.php) und download_entscheiden() (download.php):
// Sitzung zuerst, dann CSRF (hash_equals), dann die eigentliche Pruefung,
// Audit::log VOR jeder Wirkung.
// ============================================================

/**
 * Ein <select> der Filterleiste der Nutzertabelle - dasselbe Muster wie
 * site_filter_auswahl() (site.php), hier unter eigenem Namen, weil beide
 * Skripte ohne Autoloader keine Funktionen teilen.
 */
function settings_filter_auswahl(string $feld, string $label, array $optionen, string $alleLabel): string
{
    $html = '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc($label) . '</span>' . "\n";
    $html .= '<span class="fm-form-control"><select data-filter="' . FM\Ui\Layout::esc($feld) . '">' . "\n";
    $html .= '<option value="">' . FM\Ui\Layout::esc($alleLabel) . '</option>' . "\n";
    foreach ($optionen as $wert => $beschriftung) {
        $html .= '<option value="' . FM\Ui\Layout::esc((string)$wert) . '">'
            . FM\Ui\Layout::esc((string)$beschriftung) . '</option>' . "\n";
    }
    $html .= '</select></span></label>' . "\n";
    return $html;
}

/** Gemeinsame Vorpruefung: Sitzung und CSRF. Leerer Fehlercode heisst "weiter". */
function settings_vorpruefung(array $chk, string $csrfSoll, string $csrfIst): string
{
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return 'sitzung';
    }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) {
        return 'csrf';
    }
    return '';
}

/**
 * Chart-Grenzen fuer alle Standorte (Reiter "Lizenz", nur Enterprise, nur
 * Inhaber). Duenner Wrapper: Rechte, Lizenz, Sperre durch config.php und
 * Wertepruefung stehen in FM\Ui\ChartsEinstellungen::globalSpeichern(). Ein
 * leeres Feld wird nicht gesetzt.
 *
 * @return string Meldungscode fuer settings_msg_banner()
 */
function settings_charts_speichern(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer, array $cfg, array $post, int $now
): string {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return $vor;
    }
    $werte = array();
    foreach (FM\Chart::FELDER as $f) {
        $roh = trim((string)($post[$f] ?? ''));
        if ($roh === '') {
            continue;
        }
        // Keine Ziffernfolge: bewusst als String durchreichen, gueltig() lehnt ab.
        $werte[$f] = (ctype_digit($roh) && strlen($roh) <= 9) ? (int)$roh : $roh;
    }
    $r = FM\Ui\ChartsEinstellungen::globalSpeichern($pdo, $chk, $wer, $cfg, $werte, $now);
    if ($r['ok']) {
        return 'charts_ok';
    }
    return in_array($r['code'], array('ungueltig', 'lizenz'), true) ? 'charts_' . $r['code'] : $r['code'];
}

/**
 * Vorpruefung fuer die vier Aktionen am ZWEITEN FAKTOR (TOTP einrichten und
 * bestaetigen, E-Mail-Faktor einschalten, Faktor abschalten). Liefert '' bei
 * Erfolg, sonst den Fehlercode.
 *
 * Spec 7.0.2: "Das eigene Konto verwaltet jeder selbst - eigenes Passwort,
 * zweiter Faktor, Wiederherstellungscodes." Der zweite Faktor gehoert also
 * AUSSCHLIESSLICH dem Nutzer selbst, und zwar auch fuer einen Inhaber: Der
 * darf ein fremdes PASSWORT zuruecksetzen (das ist der Sinn dieser Aktion,
 * er kennt es naturgemaess nicht), aber einen fremden zweiten Faktor NEU
 * EINRICHTEN hiesse, ihn auf ein eigenes Geheimnis umzustellen - und damit
 * das fremde Konto zu uebernehmen.
 *
 * Ohne diese Pruefung genuegte ein Betrachter (Rang 0), um den zweiten
 * Faktor des Inhabers zu loeschen, ihn auf ein eigenes Geheimnis neu
 * einzurichten und die acht Wiederherstellungscodes angezeigt zu bekommen.
 * Der Inhaber waere danach ausgesperrt. Auf der Testmaschine nachgestellt
 * (Reviewbefund Task 14).
 *
 * Die user_id kommt aus dem POST - sie wird deshalb gegen die SITZUNG
 * geprueft, nicht gegen sich selbst.
 */
function settings_vorpruefung_eigenes_konto(
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId
): string {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return $vor;
    }
    $eigene = isset($wer['id']) ? (int)$wer['id'] : 0;
    if ($eigene <= 0 || $eigene !== $userId) {
        return 'fremdes_konto';
    }
    return '';
}

/**
 * Standort anlegen: erzeugt das Enrollment-Token (Store::takeToken()-
 * kompatibel gehasht, siehe Enroll::createCode()) und liefert SOFORT den
 * vollstaendigen, einmalig gezeigten Bereitstellungscode zurueck.
 *
 * Reviewbefund 2/3: der Code enthaelt die Basis-URL und ein CA-Zertifikat aus
 * config.php - fehlen beide oder lassen sie sich nicht aufloesen, waere ein
 * trotzdem angelegtes Token fuer den Partner verloren (der Agent lehnt einen
 * unvollstaendigen Code ab, agent/lib/FM/Config.pm:53, und der Code laesst
 * sich nicht ein zweites Mal anzeigen). Deshalb werden BEIDE Werte GEPRUEFT,
 * BEVOR Audit::log()/Enroll::createCode() ueberhaupt laufen - die billige
 * Pruefung zuerst, damit im Fehlerfall gar nichts in der Datenbank entsteht.
 *
 * $baseUrl/$caCert/$srvChain kommen aus config.php (Aufrufer laedt sie).
 *
 * @return array ['ok'=>bool,'fehlercode'=>string,'meldung'=>string,
 *   'deploy_code'=>string,'expires'=>int]
 */
/**
 * Darf ein NEUER Standort entstehen? Dieselbe Pruefung wie
 * Api\Enroll::pruefeLizenz() beim Koppeln, hier schon fuer das Popup und
 * beim Erzeugen des Codes: Bis zum Lizenztest 2026-10-19 entstand der Code
 * auch bei voller Lizenz, und erst das Gateway scheiterte beim Koppeln.
 * $belegt zaehlt wie dort ALLE Standorte, auch deaktivierte.
 *
 * @param array|null $ca Nutzlast des Lizenzzertifikats; null = nicht lesbar
 *   (entscheidet hier nicht - kein_ca_cert bzw. das Koppeln greifen)
 * @return string '' frei, sonst 'standort_lizenz_abgelaufen' oder 'standortgrenze'
 */
function settings_standort_sperre(?array $ca, int $belegt, int $now): string
{
    if ($ca === null) {
        return '';
    }
    if ((isset($ca['nbf']) && $now < (int)$ca['nbf']) || (isset($ca['exp']) && $now > (int)$ca['exp'])) {
        return 'standort_lizenz_abgelaufen';
    }
    if (isset($ca['max_standorte']) && $belegt >= (int)$ca['max_standorte']) {
        return 'standortgrenze';
    }
    return '';
}

function settings_standort_anlegen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $name,
    string $baseUrl,
    string $caCert,
    string $srvChain,
    int $now,
    string $tresorJson = '',
    string $siteIdVorgabe = ''
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'meldung' => '', 'deploy_code' => '', 'expires' => 0, 'name_vergeben' => false);

    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }

    // Rollen: der gesamte Reiter "Standort Management" ist seit dem
    // Nutzerwunsch 2026-09-06 Inhaber-only (vorher Administrator, Task-14-
    // Brief/Spec 7.0.2) - Standorte aktivieren/deaktivieren beeinflusst, ob
    // ein Geraet ueberhaupt noch Daten senden darf, das ist dieselbe
    // Tragweite wie Nutzerverwaltung und Lizenz.
    if (!FM\Rollen::darf($wer, 'inhaber')) {
        $leer['fehlercode'] = 'berechtigung';
        $leer['meldung']    = 'Dafür fehlt die Berechtigung.';
        return $leer;
    }

    $name = trim($name);
    if ($name === '') {
        $leer['fehlercode'] = 'name';
        $leer['meldung']    = 'Bitte einen Namen fuer den Standort angeben.';
        return $leer;
    }

    // Standortnamen sind nicht durch eine DB-Eindeutigkeitsbedingung
    // erzwungen (Api\Enroll::handle() erkennt einen Namensvergleich als
    // Ersatzcode und bindet ihn an den bestehenden Standort - das ist
    // genau der Zweck, keine Ausnahme). Trotzdem: eine ZWEITE Verwendung
    // desselben Namens ist meistens Absicht (Kunde bekommt einen frischen
    // Code fuers selbe Geraet), manchmal aber ein Vertipper, der still
    // einen neuen, gleichnamigen Standort erzeugt haette - vor dem Umbau in
    // Api\Enroll::handle() sogar einen doppelt zaehlenden. Die Erzeugung
    // wird deshalb NICHT blockiert (das wuerde den eigentlichen Zweck
    // verhindern), aber der Partner bekommt es unten als Hinweis angezeigt.
    $vergebenAn = (new FM\Store($pdo))->siteIdByName($name);
    $nameVergeben = $vergebenAn !== null;
    // Bei mehreren Gateways waere der Ersatzcode nicht eindeutig - Api\Enroll
    // weist ihn ab, also gar nicht erst erzeugen.
    if ($vergebenAn !== null && count((new FM\Store($pdo))->geraete($vergebenAn)) > 1) {
        $leer['fehlercode'] = 'mehrere_gateways';
        return $leer;
    }

    // agent/lib/FM/Config.pm:53 verlangt das Feld 'u' nicht-leer (und https://
    // ausser im E2E-Durchstich) - ohne base_url waere jeder gebaute Code
    // fuer den Agent unbrauchbar.
    $baseUrlTrim = trim($baseUrl);
    if ($baseUrlTrim === '') {
        $leer['fehlercode'] = 'keine_base_url';
        $leer['meldung']    = 'In config.php ist keine base_url gesetzt - ohne sie lässt sich kein brauchbarer Bereitstellungscode bauen.';
        return $leer;
    }

    $caCertAufgeloest = settings_ca_cert_ermitteln($caCert, $srvChain);
    if ($caCertAufgeloest === '') {
        $leer['fehlercode'] = 'kein_ca_cert';
        $leer['meldung']    = 'Weder ca_cert noch eine lesbare srv_chain in config.php - der Agent würde den Code ablehnen.';
        return $leer;
    }

    // Nur ein wirklich neuer Name belegt einen Standort; ein vergebener ist
    // ein Ersatzcode (siehe oben), den Api\Enroll ebenfalls nicht zaehlt.
    if (!$nameVergeben) {
        try {
            $caPayload = FM\Cert::decode($caCertAufgeloest);
        } catch (\Throwable $e) {
            $caPayload = null;
        }
        $sperre = settings_standort_sperre($caPayload, (int)$pdo->query('SELECT COUNT(*) FROM fm_site')->fetchColumn(), $now);
        if ($sperre !== '') {
            $leer['fehlercode'] = $sperre;
            return $leer;
        }
    }

    // Audit VOR der Wirkung (U3) - siehe action.php/download.php.
    FM\Audit::log($pdo, $wer, 'standort_erstellen', '', $name, $now);

    // Neuer Standort mit Passwort Tresor (Spec 2026-10-21-backup-tresor, 8):
    // der Browser hat Tresor und Wiederherstellungscode fuer eine Kennung
    // erzeugt, die der Code mitnimmt. Ein Ersatzcode (vergebener Name)
    // nimmt keinen Tresor an, der Standort hat seinen schon.
    $siteIdNeu = null;
    if (!$nameVergeben && $tresorJson !== '') {
        FM\Vault::verwaisteEntfernen($pdo, $now);
        $tresor = json_decode($tresorJson, true);
        if (!is_array($tresor) || !FM\Vault::kennungFrei($pdo, $siteIdVorgabe)) {
            $leer['fehlercode'] = 'tresor_ungueltig';
            return $leer;
        }
        FM\Audit::log($pdo, $wer, 'vault_einrichten', $siteIdVorgabe, $name, $now);
        $rt = FM\Vault::einrichten($pdo, $siteIdVorgabe, $tresor, $now);
        if (!$rt['ok']) {
            $leer['fehlercode'] = 'tresor_ungueltig';
            return $leer;
        }
        $siteIdNeu = $siteIdVorgabe;
    }

    $erg = settings_bereitstellungscode_erzeugen($pdo, $name, $baseUrlTrim, $caCertAufgeloest, $now, 'standort', null, null, $siteIdNeu);
    if ($erg['fehlercode'] !== '') {
        if ($siteIdNeu !== null) {
            FM\Vault::entfernen($pdo, $siteIdNeu);
        }
        $leer['fehlercode'] = $erg['fehlercode'];
        $leer['meldung']    = $erg['meldung'];
        return $leer;
    }

    return array(
        'ok' => true, 'fehlercode' => '', 'meldung' => '',
        'deploy_code' => $erg['deploy_code'], 'expires' => $erg['expires'],
        'name_vergeben' => $nameVergeben,
    );
}

/**
 * Bereitstellungscode fuer ein weiteres Gateway an einem bestehenden
 * Standort ($weg 'hinzufuegen', Ziel $zielSite) oder den Ersatz eines
 * Gateways ($weg 'ersetzen', Ziel $zielGeraet) - Spec
 * 2026-10-06-mehrere-geraete, 4.1. Dieselben Pruefungen wie
 * settings_standort_anlegen(); "hinzufuegen" prueft zusaetzlich vorab die
 * Gatewaygrenze der Lizenzstufe (Geraet::maxGeraete, Stufe aus demselben
 * CA-Zertifikat, das Api\Enroll beim Einloesen liest) - der Code soll gar
 * nicht erst entstehen, wenn er beim Koppeln abgewiesen wuerde.
 *
 * @return array ok, fehlercode, meldung, deploy_code, expires, name (Standort
 *   bzw. Gateway fuer das Ergebnis-Popup)
 */
function settings_gateway_code(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer,
    string $weg, string $zielSite, string $zielGeraet,
    string $baseUrl, string $caCert, string $srvChain, int $now
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'meldung' => '', 'deploy_code' => '', 'expires' => 0, 'name' => '');
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }
    if (!FM\Rollen::darf($wer, 'inhaber')) {
        $leer['fehlercode'] = 'berechtigung';
        return $leer;
    }
    $store = new FM\Store($pdo);
    $anzeige = '';
    if ($weg === 'ersetzen') {
        $g = $store->deviceById($zielGeraet);
        if (count($g) === 0) {
            $leer['fehlercode'] = 'gateway';
            return $leer;
        }
        $zielSite = (string)$g['site_id'];
        $anzeige = FM\Ui\Miniservers::loxberryName($store->siteById($zielSite, $zielGeraet));
    } elseif ($weg !== 'hinzufuegen') {
        $leer['fehlercode'] = 'fehler';
        return $leer;
    }
    $site = $store->siteById($zielSite);
    if (empty($site)) {
        $leer['fehlercode'] = 'standort';
        return $leer;
    }
    $baseUrlTrim = trim($baseUrl);
    if ($baseUrlTrim === '') {
        $leer['fehlercode'] = 'keine_base_url';
        return $leer;
    }
    $caCertAufgeloest = settings_ca_cert_ermitteln($caCert, $srvChain);
    if ($caCertAufgeloest === '') {
        $leer['fehlercode'] = 'kein_ca_cert';
        return $leer;
    }
    if ($weg === 'hinzufuegen') {
        try {
            $ca = FM\Cert::decode($caCertAufgeloest);
        } catch (\Throwable $e) {
            $leer['fehlercode'] = 'kein_ca_cert';
            return $leer;
        }
        $max = FM\Geraet::maxGeraete((isset($ca['tier']) && is_string($ca['tier'])) ? $ca['tier'] : '');
        if ($max > 0 && count($store->geraete($zielSite)) >= $max) {
            $leer['fehlercode'] = 'geraetegrenze';
            return $leer;
        }
        $anzeige = (string)$site['name'];
    }

    FM\Audit::log($pdo, $wer, 'gateway_code_' . $weg, $zielSite, $anzeige, $now);

    $erg = settings_bereitstellungscode_erzeugen($pdo, (string)$site['name'], $baseUrlTrim, $caCertAufgeloest, $now,
        $weg, $zielSite, $weg === 'ersetzen' ? $zielGeraet : null);
    if ($erg['fehlercode'] !== '') {
        $leer['fehlercode'] = $erg['fehlercode'];
        $leer['meldung']    = $erg['meldung'];
        return $leer;
    }
    return array('ok' => true, 'fehlercode' => '', 'meldung' => '',
        'deploy_code' => $erg['deploy_code'], 'expires' => $erg['expires'], 'name' => $anzeige);
}

/**
 * Erzeugt einen neuen Bereitstellungscode fuer einen Standortnamen und legt
 * ihn ab - der gemeinsame Kern von settings_standort_anlegen() (neuer oder
 * noch nicht gekoppelter Name, aus dem Anlegen-Formular) und
 * settings_standort_code_erneuern() (Name eines BEREITS gekoppelten
 * Standorts, aus dem Bearbeiten-Popup). Beide Aufrufer pruefen base_url und
 * ein aufloesbares ca_cert (settings_ca_cert_ermitteln()) VORHER selbst und
 * reichen das Ergebnis fertig herein - diese Funktion prueft es nicht
 * erneut, damit Fehlerreihenfolge und Audit-Zeitpunkt bei beiden Aufrufern
 * unveraendert bleiben (der eine loggt vor der leeren-Name-Pruefung nicht
 * moeglich, der andere nach der Standort-Existenzpruefung).
 *
 * @return array ['fehlercode'=>string,'meldung'=>string,'deploy_code'=>string,'expires'=>int]
 */
function settings_bereitstellungscode_erzeugen(
    PDO $pdo, string $name, string $baseUrlTrim, string $caCertAufgeloest, int $now,
    string $modus = 'standort', ?string $zielSite = null, ?string $zielGeraet = null, ?string $siteId = null
): array {
    // Spec 4.1: 24 Stunden gueltig. $modus/$zielSite/$zielGeraet: Weg des
    // Codes (mehrere Gateways je Standort, Ui\Enroll::createCode()).
    $gueltigBis = $now + 86400;
    $erg = FM\Ui\Enroll::createCode($pdo, $name, $gueltigBis, $now, $modus, $zielSite, $zielGeraet, $siteId);

    $deploy = settings_bereitstellungscode_bauen($baseUrlTrim, $caCertAufgeloest, $erg['code']);
    if ($deploy === '') {
        // Nach den obigen Pruefungen praktisch unerreichbar - trotzdem
        // verteidigt: eine leere Anzeige waere schlimmer als eine ehrliche
        // Fehlermeldung, auch wenn das bereits angelegte Token damit
        // ungenutzt verfaellt (24 h, Store::takeToken() lehnt es danach
        // ohnehin ab).
        return array('fehlercode' => 'code_unvollstaendig',
            'meldung' => 'Der Bereitstellungscode ließ sich nicht vollständig bauen.',
            'deploy_code' => '', 'expires' => 0);
    }

    // Klartext zusaetzlich zum Hash ablegen (auf Nutzerwunsch, gegen Spec 4.1
    // "einmalig gezeigt"): damit lassen sich mehrere Codes auf einmal
    // erzeugen und binnen der 24 Stunden nochmal nachlesen. Store::takeToken()
    // loescht ihn wieder, sobald der Standort gekoppelt ist.
    $pdo->prepare('UPDATE fm_enroll_token SET deploy_code = ? WHERE token_hash = ?')
        ->execute(array($deploy, hash('sha256', $erg['code'])));

    return array('fehlercode' => '', 'meldung' => '', 'deploy_code' => $deploy, 'expires' => $erg['expires']);
}

/**
 * Erzeugt einen frischen Bereitstellungscode fuer einen BEREITS gekoppelten
 * Standort (Bearbeiten-Popup). Nutzerwunsch 2026-09-06: "das Zertifikat des
 * Standortes anzeigen, um es im Client-Plugin (erneut) eingeben zu koennen"
 * - was der Agent dafuer tatsaechlich entgegennimmt, ist aber NIE das rohe
 * Zertifikat/die Kette (fm_site.chain, eine JWS-Kompaktform):
 * FM::Config::parse_bereitstellungscode() (agent/lib/FM/Config.pm) verlangt
 * zwingend eine Zeichenkette "FM1-<b64url von {u,t,f}>" (siehe dortiger
 * Kommentar und agent/templates/settings.html) - ein Fund NACH dem ersten
 * Ausliefern dieses Reiters, als der Partner den angezeigten Rohwert im
 * Client-Plugin eintrug und dort "beginnt nicht mit FM1-" zurueckbekam.
 *
 * Ein neuer Code fuer denselben Standortnamen loest beim Einloesen KEIN
 * neues Enrollment aus, sondern einen Rebind (Api\Enroll::handle() erkennt
 * den Namen ueber fm_enroll_token.site_name wieder, siehe dortiger
 * Kommentar) - die Historie (Metriken, Inventar, Backups) bleibt unter
 * demselben site_id erhalten, nur das Schluesselpaar wechselt, und es
 * kostet KEINEN zusaetzlichen Lizenzplatz (Api\Enroll::pruefeLizenz() wird
 * fuer einen Rebind gar nicht erst aufgerufen).
 *
 * @return array ['ok'=>bool,'fehlercode'=>string,'meldung'=>string,'deploy_code'=>string,'expires'=>int]
 */
function settings_standort_code_erneuern(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $baseUrl,
    string $caCert,
    string $srvChain,
    int $now
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'meldung' => '', 'deploy_code' => '', 'expires' => 0);

    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }
    if (!FM\Rollen::darf($wer, 'inhaber')) {
        $leer['fehlercode'] = 'berechtigung';
        $leer['meldung']    = 'Dafür fehlt die Berechtigung.';
        return $leer;
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        $leer['fehlercode'] = 'standort';
        return $leer;
    }
    // Mehrere Gateways: "Code erneuern" ersetzte stillschweigend das erste -
    // welches gemeint ist, waehlt man unter "Neuer Bereitstellungscode" ->
    // "Gateway ersetzen" (Spec 2026-10-06-mehrere-geraete, 4.1).
    if (count($store->geraete($siteId)) > 1) {
        $leer['fehlercode'] = 'mehrere_gateways';
        return $leer;
    }
    // renameSite() weist einen leeren Namen schon ab - dieser Fall ist hier
    // nur Verteidigung in der Tiefe: ein leerer site_name faende beim
    // Einloesen ueber Api\Enroll::handle() niemals den bestehenden Standort
    // (siteIdByName('') gibt es nicht) und legte still einen ZWEITEN an.
    $name = trim((string)$site['name']);
    if ($name === '') {
        $leer['fehlercode'] = 'name';
        return $leer;
    }

    $baseUrlTrim = trim($baseUrl);
    if ($baseUrlTrim === '') {
        $leer['fehlercode'] = 'keine_base_url';
        $leer['meldung']    = 'In config.php ist keine base_url gesetzt - ohne sie lässt sich kein brauchbarer Bereitstellungscode bauen.';
        return $leer;
    }
    $caCertAufgeloest = settings_ca_cert_ermitteln($caCert, $srvChain);
    if ($caCertAufgeloest === '') {
        $leer['fehlercode'] = 'kein_ca_cert';
        $leer['meldung']    = 'Weder ca_cert noch eine lesbare srv_chain in config.php - der Agent würde den Code ablehnen.';
        return $leer;
    }

    // Audit VOR der Wirkung (U3), wie bei jeder anderen Standort-Aktion.
    FM\Audit::log($pdo, $wer, 'standort_code_erneuern', $siteId, $name, $now);

    $erg = settings_bereitstellungscode_erzeugen($pdo, $name, $baseUrlTrim, $caCertAufgeloest, $now);
    if ($erg['fehlercode'] !== '') {
        $leer['fehlercode'] = $erg['fehlercode'];
        $leer['meldung']    = $erg['meldung'];
        return $leer;
    }

    return array('ok' => true, 'fehlercode' => '', 'meldung' => '', 'deploy_code' => $erg['deploy_code'], 'expires' => $erg['expires']);
}

/**
 * Nutzer anlegen, mit Rollenauswahl (Spec 7.0.2, Task-14-Brief) - nur
 * Inhaber duerfen das. $rolle kommt roh aus dem Formular; Auth::createUser()
 * normalisiert eine unbekannte Angabe selbst auf die kleinste Berechtigung
 * (Verteidigung an der Stelle, die tatsaechlich schreibt) - hier keine
 * zweite Pruefung, die auseinanderlaufen koennte.
 *
 * Nutzerwunsch 2026-09-06: das Formular bekommt ein Wiederholungsfeld, das
 * genauso geprueft wird wie beim eigenen Passwort aendern
 * (settings_eigenes_konto_bearbeiten()) und beim Bearbeiten-Popup fuer
 * fremde Nutzer (settings_nutzer_bearbeiten()) - dieselbe Reihenfolge
 * (zuerst Laenge, dann Uebereinstimmung), dieselben Fehlercodes
 * (passwort_zu_kurz/passwort_wiederholung), damit sich alle drei Formulare
 * gleich verhalten. Die Laengenpruefung hier ist eine VORWEGNAHME der
 * gleichlautenden Pruefung in Auth::createUser() (Verteidigung in der
 * Tiefe) - noetig, damit "zu kurz UND stimmt nicht ueberein" denselben
 * Fehlercode liefert wie bei den anderen beiden Formularen (Laenge zuerst),
 * statt vom Wiederholungsabgleich verdeckt zu werden.
 */
/**
 * Rollen pro Standort (2026-09-18): der Schreibteil aus settings_nutzer_
 * bearbeiten() ausgelagert, damit settings_nutzer_anlegen() ihn ohne
 * Kopie mitbenutzen kann - Nutzerwunsch: das Anlegen-Formular bietet
 * dieselben Rollen-Felder wie das Bearbeiten-Popup. 'pro_standort' gilt
 * nur, wenn die Lizenzstufe das Merkmal 'rollen' hat - fail-closed wie
 * ueberall bei FM\Lizenz, ein Formular-POST mit manipuliertem Feldwert
 * darf den Modus nicht gegen die Lizenz erzwingen.
 */
function settings_standort_rollen_speichern(PDO $pdo, int $userId, string $rolleModus, array $standortRollen): void
{
    $modusNeu = 'global';
    if ($rolleModus === 'pro_standort' && FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), FM\Rollen::LIZENZ_FEATURE)) {
        $modusNeu = 'pro_standort';
    }
    $pdo->prepare('UPDATE fm_puser SET rolle_modus = ? WHERE id = ?')->execute(array($modusNeu, $userId));

    // Die Zuweisungstabelle wird komplett ersetzt (DELETE, dann INSERT je
    // gueltiger Zeile) - einfacher und weniger fehleranfaellig als ein
    // Diff gegen den vorherigen Bestand, und die Tabelle ist je Nutzer
    // klein (eine Zeile pro Standort). Bei 'global' bleibt sie leer - kein
    // Bestand, den ein spaeteres Zuruecklesen faelschlich anwenden koennte.
    // Fuer einen gerade erst angelegten Nutzer ist das DELETE ein No-Op -
    // dieselbe Funktion fuer Anlegen UND Bearbeiten zu benutzen ist
    // einfacher als einen Sonderfall fuer "garantiert keine Zeilen da".
    $pdo->prepare('DELETE FROM fm_puser_site_rolle WHERE puser_id = ?')->execute(array($userId));
    if ($modusNeu === 'pro_standort') {
        $insertZuweisung = $pdo->prepare(
            'INSERT INTO fm_puser_site_rolle (puser_id, site_id, rolle) VALUES (?,?,?)'
        );
        foreach ($standortRollen as $sid => $rolleJeStandort) {
            if (!is_string($sid) || $sid === '' || !in_array($rolleJeStandort, array('betrachter', 'betrachter_backup', 'administrator'), true)) {
                continue;
            }
            $insertZuweisung->execute(array($userId, $sid, $rolleJeStandort));
        }
    }
}

function settings_nutzer_anlegen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $email,
    string $passwort,
    string $passwortWdh,
    string $rolle,
    int $now,
    string $name = '',
    array $cfg = array(),
    string $rolleModus = 'global',
    array $standortRollen = array()
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor, 'meldung' => '');
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'meldung' => 'Dafür fehlt die Berechtigung.');
    }

    // Audit VOR der Wirkung, wie bei jeder anderen Aktion hier - auch ein
    // gescheiterter Versuch (E-Mail vergeben, Passwort zu kurz/stimmt nicht
    // ueberein) soll in der Spur stehen.
    FM\Audit::log($pdo, $wer, 'nutzer_anlegen', '', $email, $now);

    if (mb_strlen($passwort, 'UTF-8') < FM\Auth::MIN_LEN) {
        return array('ok' => false, 'fehlercode' => 'passwort_zu_kurz',
            'meldung' => 'Das Passwort muss mindestens ' . FM\Auth::MIN_LEN . ' Zeichen lang sein.');
    }
    if ($passwort !== $passwortWdh) {
        return array('ok' => false, 'fehlercode' => 'passwort_wiederholung',
            'meldung' => 'Die Wiederholung stimmt nicht mit dem Passwort überein.');
    }

    $r = FM\Auth::createUser($pdo, $email, $passwort, $rolle, $now, $name, $cfg);
    if (!$r['ok']) {
        $meldung = ($r['error'] === 'passwort_zu_kurz')
            ? 'Das Passwort muss mindestens ' . FM\Auth::MIN_LEN . ' Zeichen lang sein.'
            : 'Diese E-Mail-Adresse ist bereits vergeben.';
        return array('ok' => false, 'fehlercode' => $r['error'], 'meldung' => $meldung);
    }
    settings_standort_rollen_speichern($pdo, (int)$r['id'], $rolleModus, $standortRollen);
    return array('ok' => true, 'fehlercode' => '', 'meldung' => '');
}

/**
 * Passwort aendern. Reviewbefund 10: wer eine fremde Sitzung uebernimmt
 * (geliehener Rechner, gestohlenes Cookie), soll daraus keinen dauerhaften
 * Zugang machen koennen - beim Aendern des EIGENEN Passworts wird deshalb das
 * aktuelle Passwort verlangt (ueber FM\Auth::verify(), wie bei der Anmeldung).
 *
 * Ausnahme bewusst NICHT eingebaut: ein Admin, der das Passwort eines
 * ANDEREN Nutzers zuruecksetzt, kennt dessen aktuelles Passwort naturgemaess
 * nicht - genau das ist der Sinn dieser Aktion (Vollzugriff, siehe Brief).
 * $istSelbst unterscheidet die beiden Faelle. Eine Ausnahme fuer die
 * Ersteinrichtung ist hier nicht noetig: die laeuft ausschliesslich ueber
 * login.php (login_schritt_setup()), das noch gar keine Sitzung kennt - ein
 * Weg, der diese Funktion nie erreicht.
 */
function settings_passwort_aendern(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    string $aktuelles,
    string $neu,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor, 'meldung' => '');
    }

    $istSelbst = isset($wer['id']) && (int)$wer['id'] === $userId;

    // Rollen (Spec 7.0.2, Task-14-Brief): das EIGENE Passwort verwaltet
    // jede Rolle selbst (siehe Klassenkommentar oben), ein FREMDES nur der
    // Inhaber.
    if (!$istSelbst && !FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'meldung' => 'Dafür fehlt die Berechtigung.');
    }

    if ($istSelbst) {
        $email    = isset($wer['email']) ? (string)$wer['email'] : '';
        $herkunft = isset($wer['herkunft']) ? (string)$wer['herkunft'] : '';
        $pruef    = FM\Auth::verify($pdo, $email, $aktuelles, $herkunft, $now);
        if (!$pruef['ok']) {
            return array(
                'ok' => false, 'fehlercode' => 'aktuelles_passwort',
                'meldung' => 'Das aktuelle Passwort ist falsch.',
            );
        }
    }

    FM\Audit::log($pdo, $wer, 'passwort_aendern', '', 'user:' . $userId, $now);

    if (!FM\Auth::setPassword($pdo, $userId, $neu, $now)) {
        return array(
            'ok' => false, 'fehlercode' => 'passwort_zu_kurz',
            'meldung' => 'Das Passwort muss mindestens ' . FM\Auth::MIN_LEN . ' Zeichen lang sein.',
        );
    }
    return array('ok' => true, 'fehlercode' => '', 'meldung' => '');
}

/**
 * Nur ein PFAD dieser Installation ist ein gueltiges Rueckziel - niemals ein
 * fremder Host (Open-Redirect). Das "Mein Konto"-Popup (FM\Ui\Layout::
 * eigenesKontoModal()) fuellt das Feld per JavaScript mit
 * location.pathname + location.search, was diese Form garantiert erfuellt;
 * geprueft wird trotzdem, falls jemand von Hand ein anderes "zurueck"
 * mitschickt. Ohne gueltigen Wert (fehlendes JavaScript eingeschlossen)
 * bleibt 'index.php' die Vorgabe.
 */
function settings_zurueck_pfad(string $zurueck): string
{
    if ($zurueck === '' || $zurueck[0] !== '/' || strpos($zurueck, '//') === 0 || strpos($zurueck, '://') !== false) {
        return 'index.php';
    }
    return $zurueck;
}

/**
 * "Mein Konto"-Popup (FM\Ui\Layout::head(), Nutzerwunsch 2026-09-05): jeder
 * Nutzer aendert Name, E-Mail und Passwort selbst - KEINE Rolle, KEIN
 * Aktiv/Inaktiv, das bleibt dem Inhaber vorbehalten (settings_nutzer_
 * bearbeiten()). Deshalb keine Rollenpruefung: jede angemeldete Sitzung darf
 * ihr EIGENES Konto so bearbeiten, die Nutzerkennung kommt ausschliesslich
 * aus der Sitzung ($wer['id']), niemals aus dem Formular.
 *
 * Ein neues Passwort verlangt das aktuelle (Reviewbefund 10, wie
 * settings_passwort_aendern()) - eine uebernommene Sitzung soll daraus
 * keinen dauerhaften Zugang machen koennen.
 *
 * Nutzerwunsch 2026-09-06 (Nachtrag): bei aktivem E-Mail-2FA wird eine
 * geaenderte Adresse NICHT mehr sofort gespeichert - Name (und ein
 * gleichzeitiger Passwortwechsel) uebernimmt diese Funktion trotzdem sofort,
 * NUR die neue Adresse wartet auf einen Bestaetigungscode, der an SIE
 * (nicht die alte) geschickt wird (siehe zwei_faktor_email_aendern_
 * bestaetigen() in der HTTP-Verkabelung). Ein Vertipper in der neuen Adresse
 * bekommt so nie einen gueltigen Code und bleibt folgenlos - die Adresse
 * wird ja gerade erst dadurch bestaetigt. Bei TOTP bleibt es beim
 * bisherigen Weg (der aktuelle App-Code ist immer sofort abrufbar, dafuer
 * braucht es keinen eigenen Zwischenschritt).
 *
 * @return array ['ok'=>bool,'fehlercode'=>string,'email_bestaetigung_noetig'=>string]
 */
/**
 * Sprache im eigenen Profil (Nutzerwunsch 2026-09-29) - aus dem Konto-Popup,
 * nur nach einem erfolgreichen Speichern des uebrigen Formulars. Setzt auch
 * das Cookie, damit die naechste Seite schon in der neuen Sprache erscheint.
 */
function settings_sprache_speichern(PDO $pdo, array $wer, string $sprache): bool
{
    $userId = isset($wer['id']) ? (int)$wer['id'] : 0;
    if ($userId <= 0 || !FM\Lang::spracheSetzen($pdo, $userId, $sprache)) {
        return false;
    }
    FM\Ui\Layout::spracheCookie($sprache);
    return true;
}

function settings_eigenes_konto_bearbeiten(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $name,
    string $email,
    string $aktuelles,
    string $neuesPasswort,
    string $neuesPasswortWdh,
    string $zweiFaktorCode,
    string $sid,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    $userId = isset($wer['id']) ? (int)$wer['id'] : 0;
    if ($userId <= 0) {
        return array('ok' => false, 'fehlercode' => 'sitzung');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }
    $istRemoteSupport = FM\Auth::istRemoteSupport((string)$ziel['email']);

    if ($neuesPasswort !== '') {
        if (mb_strlen($neuesPasswort, 'UTF-8') < FM\Auth::MIN_LEN) {
            return array('ok' => false, 'fehlercode' => 'passwort_zu_kurz');
        }
        if ($neuesPasswort !== $neuesPasswortWdh) {
            return array('ok' => false, 'fehlercode' => 'passwort_wiederholung');
        }
        $herkunft = isset($wer['herkunft']) ? (string)$wer['herkunft'] : '';
        $pruef = FM\Auth::verify($pdo, (string)$ziel['email'], $aktuelles, $herkunft, $now);
        if (!$pruef['ok']) {
            return array('ok' => false, 'fehlercode' => 'aktuelles_passwort');
        }
    }

    // Wie beim Bearbeiten-Popup fuer FREMDE Nutzer (settings_nutzer_
    // bearbeiten()): die Mailadresse des Support-Kontos ist seine Identitaet
    // und bleibt unveraendert, auch wenn jemand mit dessen einmalig gezeigtem
    // Passwort selbst angemeldet ist und dieses Formular erreicht.
    $emailNeu = $istRemoteSupport ? (string)$ziel['email'] : trim($email);
    $emailAendertSich = ($emailNeu !== (string)$ziel['email']);
    $aktuellerMfaTyp = (string)$ziel['mfa_typ'];

    if ($emailAendertSich && $aktuellerMfaTyp === 'totp') {
        if ($zweiFaktorCode === '') {
            return array('ok' => false, 'fehlercode' => 'zwei_faktor_noetig');
        }
        $codeOk = !empty($ziel['totp_secret']) && FM\Totp::check((string)$ziel['totp_secret'], $zweiFaktorCode, $now);
        if (!$codeOk) {
            return array('ok' => false, 'fehlercode' => 'code');
        }
    } elseif ($emailAendertSich && $aktuellerMfaTyp === 'email') {
        FM\Audit::log($pdo, $wer, 'eigenes_konto_bearbeiten', '', 'user:' . $userId, $now);
        $r = FM\Auth::updateStammdaten($pdo, $userId, $name, (string)$ziel['email']);
        if (!$r['ok']) {
            return array('ok' => false, 'fehlercode' => $r['error']);
        }
        if ($neuesPasswort !== '') {
            FM\Auth::setPassword($pdo, $userId, $neuesPasswort, $now);
        }
        return array('ok' => true, 'fehlercode' => '', 'email_bestaetigung_noetig' => $emailNeu);
    }

    FM\Audit::log($pdo, $wer, 'eigenes_konto_bearbeiten', '', 'user:' . $userId, $now);

    $r = FM\Auth::updateStammdaten($pdo, $userId, $name, $emailNeu);
    if (!$r['ok']) {
        return array('ok' => false, 'fehlercode' => $r['error']);
    }

    if ($neuesPasswort !== '') {
        FM\Auth::setPassword($pdo, $userId, $neuesPasswort, $now);
    }

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Schritt 2 einer E-Mail-Aenderung bei aktivem E-Mail-2FA (Nutzerwunsch
 * 2026-09-06, Nachtrag): bestaetigt den an die NEUE Adresse geschickten
 * Code und uebernimmt ERST DANACH diese Adresse. FM\Mailcode::ziel()
 * liest die tatsaechlich zugestellte Adresse aus dem Codedatensatz selbst
 * (nicht aus einem mitgeschickten Formularfeld) - sonst koennte ein
 * manipuliertes Feld eine ANDERE als die tatsaechlich bestaetigte Adresse
 * uebernehmen lassen, obwohl deren Erreichbarkeit nie nachgewiesen wurde.
 *
 * @return array ['ok'=>bool,'fehlercode'=>string]
 */
function settings_eigenes_konto_email_aendern_bestaetigen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $sid,
    string $code,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    $userId = isset($wer['id']) ? (int)$wer['id'] : 0;
    if ($userId <= 0) {
        return array('ok' => false, 'fehlercode' => 'sitzung');
    }

    // ERST lesen, DANN pruefen - FM\Mailcode::pruefen() loescht den
    // Datensatz bei Erfolg sofort, danach waere das Ziel nicht mehr
    // auslesbar.
    $zielAdresse = FM\Mailcode::ziel($pdo, $sid);
    if ($zielAdresse === '' || !FM\Mailcode::pruefen($pdo, $sid, $code, $now)) {
        return array('ok' => false, 'fehlercode' => 'code');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }

    FM\Audit::log($pdo, $wer, 'eigenes_konto_email_geaendert', '', 'user:' . $userId, $now);
    $r = FM\Auth::updateStammdaten($pdo, $userId, (string)$ziel['name'], $zielAdresse);
    if (!$r['ok']) {
        return array('ok' => false, 'fehlercode' => $r['error']);
    }

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Speichert die Sicherheitseinstellungen (Reiter "Sicherheit", Nutzerwunsch
 * 2026-09-06) - mindestens Inhaber, wie der gesamte Reiter
 * "Systemadministration". "Erzwinge 2FA" zieht "E-Mail-2FA verfügbar" IMMER
 * mit (siehe FM\SecurityConfig::persist()) - ein deaktiviertes
 * Kontrollkaestchen im Formular schickt seinen Wert gar nicht erst mit,
 * die Oberflaeche legt bei "erzwingen" deshalb zusaetzlich ein verstecktes
 * Feld an; diese Ableitung ist die serverseitige Verteidigung in der Tiefe
 * dazu, unabhaengig vom eingegangenen Formularinhalt.
 *
 * @return array ['ok'=>bool,'fehlercode'=>string]
 */
function settings_security_config_speichern(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    array $eingabe,
    array $cfgFallback,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    // Die Sperre steht VOR der Rollenpruefung, nicht dahinter: eine Sperre,
    // die eine hoehere Rolle (Inhaber) umgehen koennte, waere keine - siehe
    // FM\MailConfig::locked() und settings_mail_config_speichern(), dasselbe
    // Muster.
    if (FM\SecurityConfig::locked($cfgFallback)) {
        return array('ok' => false, 'fehlercode' => 'gesperrt');
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    FM\Audit::log($pdo, $wer, 'security_config', '', '', $now);

    $erzwingen = (string)($eingabe['zwei_faktor_erzwingen'] ?? '') === '1';
    FM\SecurityConfig::persist($pdo, array(
        'email_2fa_erlaubt'      => (string)($eingabe['email_2fa_erlaubt'] ?? '') === '1',
        'totp_2fa_erlaubt'       => (string)($eingabe['totp_2fa_erlaubt'] ?? '') === '1',
        'zwei_faktor_erzwingen'  => $erzwingen,
    ));

    // Nutzerwunsch 2026-09-06: das eingebaute Support-Konto haelt IMMER
    // E-Mail-2FA, sofern die Option gerade erlaubt ist - hier neu ausgewertet,
    // falls sich die Option AENDERT, waehrend das Konto bereits aktiv oder
    // inaktiv ist (die zweite Stelle, die das prueft, ist FM\Auth::
    // aktivieren() selbst). load() statt des rohen $eingabe-Werts: "Erzwinge
    // 2FA" zieht email_2fa_erlaubt in SecurityConfig::ableiten() automatisch
    // mit - der tatsaechlich gespeicherte Wert kann von der reinen
    // Formulareingabe abweichen.
    FM\Auth::syncRemoteSupportMfa($pdo, !empty(FM\SecurityConfig::load($pdo)['email_2fa_erlaubt']));

    // Nutzerwunsch 2026-09-06 (Nachtrag): "Erzwinge 2FA" gilt RUECKWIRKEND
    // fuer jeden bereits bestehenden Nutzer ohne zweiten Faktor, nicht nur
    // fuer kuenftig neu angelegte (FM\Auth::createUser()). Idempotent - ein
    // erneutes Speichern mit weiterhin aktivem "Erzwinge 2FA" aendert nichts
    // mehr, siehe FM\Auth::erzwingeEmailFuerBestehende().
    if ($erzwingen) {
        $betroffen = FM\Auth::erzwingeEmailFuerBestehende($pdo);
        if ($betroffen > 0) {
            FM\Audit::log($pdo, $wer, 'mfa_erzwingen_rueckwirkend', '', (string)$betroffen . ' Nutzer', $now);
        }
    }

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Setzt die Rolle eines BESTEHENDEN Nutzers neu (Spec 7.0.2, Task-14-Brief).
 * Nur Inhaber duerfen das - zwei eingebaute Sperren gehen darueber hinaus:
 *
 *  - Niemand aendert die EIGENE Rolle, auch ein Inhaber nicht. Ein Inhaber
 *    ist schon oben und "gewinnt" dadurch nichts - die Sperre steht trotzdem
 *    im Code, sonst ist sie beim naechsten Umbau weg, und genau HIER waere
 *    die Stelle, an der ein Administrator sich selbst zum Inhaber machen
 *    koennte, wenn die Berechtigungspruefung darueber je eine Luecke
 *    bekommt (Verteidigung in der Tiefe).
 *  - Der LETZTE Inhaber laesst sich nicht herabstufen - sonst sperrt sich
 *    der Partner mit einem Klick aus seinem eigenen Server aus, und der
 *    Notzugang (der Dateizugriff voraussetzt) waere der einzige Weg zurueck.
 *    Geprueft wird VOR der Aenderung, ob danach noch ein Inhaber mit
 *    state='active' uebrig bliebe.
 *
 * $neueRolle kommt roh aus dem Formular; eine unbekannte Angabe faellt auf
 * die kleinste Berechtigung zurueck (wie bei Auth::createUser()).
 *
 * @return array ['ok'=>bool,'fehlercode'=>string]
 */
function settings_nutzer_rolle_setzen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    string $neueRolle,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    if (isset($wer['id']) && (int)$wer['id'] === $userId) {
        return array('ok' => false, 'fehlercode' => 'selbst');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }

    $rolleNeu = isset(FM\Rollen::RANG[$neueRolle]) ? $neueRolle : 'betrachter';

    if ((string)$ziel['rolle'] === 'inhaber' && $rolleNeu !== 'inhaber') {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM fm_puser WHERE rolle = 'inhaber' AND state = 'active' AND id != ?"
        );
        $st->execute(array($userId));
        if ((int)$st->fetchColumn() < 1) {
            return array('ok' => false, 'fehlercode' => 'letzter_inhaber');
        }
    }

    FM\Audit::log($pdo, $wer, 'nutzer_rolle', '', 'user:' . $userId . ' -> ' . $rolleNeu, $now);

    $pdo->prepare('UPDATE fm_puser SET rolle = ? WHERE id = ?')->execute(array($rolleNeu, $userId));

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Aktiviert ein Konto - nur Inhaber (Nutzerwunsch 2026-09-05: das gesamte
 * Nutzerverwaltung ist Inhaber-only). FM\Auth::aktivieren() setzt dabei
 * IMMER ein frisches Zufallspasswort; es kommt hier zurueck, damit die
 * Einstellungsseite es EINMALIG anzeigen kann ($einmalig, wie beim
 * Bereitstellungscode/den Wiederherstellungscodes).
 *
 * @return array ['ok'=>bool,'fehlercode'=>string,'passwort'=>string]
 */
function settings_nutzer_aktivieren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    int $now,
    array $cfg = array()
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor, 'passwort' => '');
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'passwort' => '');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer', 'passwort' => '');
    }

    FM\Audit::log($pdo, $wer, 'nutzer_aktivieren', '', 'user:' . $userId, $now);
    $passwort = FM\Auth::aktivieren($pdo, $userId, $cfg);

    return array('ok' => true, 'fehlercode' => '', 'passwort' => $passwort);
}

/**
 * Deaktiviert ein Konto - nur Inhaber, nie das eigene (dieselbe Sperre wie
 * bei einem Rollenwechsel: "Niemand aendert/entzieht sich selbst etwas").
 * Der letzte aktive Inhaber laesst sich ebenfalls nicht deaktivieren - sonst
 * sperrt sich der Partner mit einem Klick aus seinem eigenen Server aus,
 * dieselbe Ueberlegung wie bei settings_nutzer_rolle_setzen().
 */
function settings_nutzer_deaktivieren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    if (isset($wer['id']) && (int)$wer['id'] === $userId) {
        return array('ok' => false, 'fehlercode' => 'selbst');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }

    if ((string)$ziel['rolle'] === 'inhaber' && (string)$ziel['state'] === 'active') {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM fm_puser WHERE rolle = 'inhaber' AND state = 'active' AND id != ?"
        );
        $st->execute(array($userId));
        if ((int)$st->fetchColumn() < 1) {
            return array('ok' => false, 'fehlercode' => 'letzter_inhaber');
        }
    }

    FM\Audit::log($pdo, $wer, 'nutzer_deaktivieren', '', 'user:' . $userId, $now);
    FM\Auth::deaktivieren($pdo, $userId);

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Loescht ein Konto vollstaendig - nur Inhaber, nie das eigene, nie den
 * letzten aktiven Inhaber (dieselben drei Sperren wie beim Deaktivieren)
 * und NIE das eingebaute Support-Konto (FM\Auth::REMOTE_SUPPORT_EMAIL,
 * Nutzerwunsch: "er ist nicht loeschbar") - case-insensitiver Vergleich,
 * weil E-Mail-Adressen es in fm_puser (utf8mb4_unicode_ci) ebenfalls sind.
 */
function settings_nutzer_loeschen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    if (isset($wer['id']) && (int)$wer['id'] === $userId) {
        return array('ok' => false, 'fehlercode' => 'selbst');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }

    if (FM\Auth::istRemoteSupport((string)$ziel['email'])) {
        return array('ok' => false, 'fehlercode' => 'remotesupport');
    }

    if ((string)$ziel['rolle'] === 'inhaber' && (string)$ziel['state'] === 'active') {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM fm_puser WHERE rolle = 'inhaber' AND state = 'active' AND id != ?"
        );
        $st->execute(array($userId));
        if ((int)$st->fetchColumn() < 1) {
            return array('ok' => false, 'fehlercode' => 'letzter_inhaber');
        }
    }

    FM\Audit::log($pdo, $wer, 'nutzer_loeschen', '', 'user:' . $userId . ' ' . (string)$ziel['email'], $now);
    FM\Auth::loeschen($pdo, $userId);

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Konsolidiertes Bearbeiten-Popup (Nutzerwunsch 2026-09-05: "beim Editieren
 * soll ein Popup aufgehen ... mit allen Eingabemoeglichkeiten"): Name,
 * E-Mail, Rolle, Aktiv/Inaktiv und optional ein neues Passwort in EINEM
 * Formular statt der bisherigen einzelnen Zeilen-Formulare. Nur Inhaber,
 * nie fuer sich selbst - dieselben Sperren wie bei den einzelnen Aktionen
 * (settings_nutzer_rolle_setzen()/-aktivieren()/-deaktivieren()), hier auf
 * EINE kombinierte Pruefung gezogen, weil Rolle und Status gleichzeitig
 * wechseln koennen: der letzte aktive Inhaber darf durch keine Kombination
 * aus Rollenwechsel und Deaktivieren verloren gehen.
 *
 * @return array ['ok'=>bool,'fehlercode'=>string,'passwort'=>string] -
 *   'passwort' ist wie bei settings_nutzer_aktivieren() nur beim eingebauten
 *   Support-Konto nicht-leer (FM\Auth::aktivieren()).
 */
function settings_nutzer_bearbeiten(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    string $name,
    string $email,
    string $neueRolle,
    bool $neuAktiv,
    string $neuesPasswort,
    string $neuesPasswortWdh,
    int $now,
    array $cfg = array(),
    string $rolleModus = 'global',
    array $standortRollen = array()
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'passwort' => '');

    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        $leer['fehlercode'] = 'berechtigung';
        return $leer;
    }

    if (isset($wer['id']) && (int)$wer['id'] === $userId) {
        $leer['fehlercode'] = 'selbst';
        return $leer;
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        $leer['fehlercode'] = 'nutzer';
        return $leer;
    }

    $istRemoteSupport = FM\Auth::istRemoteSupport((string)$ziel['email']);
    $rolleNeu = isset(FM\Rollen::RANG[$neueRolle]) ? $neueRolle : 'betrachter';
    $warAktiv = (isset($ziel['state']) ? (string)$ziel['state'] : 'active') === 'active';

    // Kombinierte Sperre (s.o.): der letzte aktive Inhaber verliert seinen
    // Status weder durch einen Rollenwechsel NOCH durch ein Deaktivieren -
    // hier koennte das Formular BEIDES gleichzeitig versuchen.
    $verliertInhaberstatus = ((string)$ziel['rolle'] === 'inhaber' && $warAktiv)
        && ($rolleNeu !== 'inhaber' || !$neuAktiv);
    if ($verliertInhaberstatus) {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM fm_puser WHERE rolle = 'inhaber' AND state = 'active' AND id != ?"
        );
        $st->execute(array($userId));
        if ((int)$st->fetchColumn() < 1) {
            $leer['fehlercode'] = 'letzter_inhaber';
            return $leer;
        }
    }

    // Das eingebaute Support-Konto verwaltet sein Passwort ausschliesslich
    // ueber Aktivieren/Deaktivieren (FM\Auth::aktivieren()/deaktivieren()) -
    // ein manuell eingegebenes wuerde entweder sofort wieder ueberschrieben
    // (bei gleichzeitigem Aktivieren) oder eines setzen, das nie angezeigt
    // wird (das Support-Konto hat sonst NIE ein bekanntes Passwort).
    if ($istRemoteSupport) {
        $neuesPasswort = '';
    }
    if ($neuesPasswort !== '') {
        if (mb_strlen($neuesPasswort, 'UTF-8') < FM\Auth::MIN_LEN) {
            $leer['fehlercode'] = 'passwort_zu_kurz';
            return $leer;
        }
        if ($neuesPasswort !== $neuesPasswortWdh) {
            $leer['fehlercode'] = 'passwort_wiederholung';
            return $leer;
        }
    }

    FM\Audit::log($pdo, $wer, 'nutzer_bearbeiten', '', 'user:' . $userId, $now);

    // Die Mailadresse des Support-Kontos IST seine Identitaet (FM\Auth::
    // istRemoteSupport() vergleicht exakt dagegen) - eine Aenderung wuerde es
    // faktisch zu einem gewoehnlichen Konto machen und ein zweites, nie
    // erreichbares Support-Konto zuruecklassen. Serverseitig ignoriert, auch
    // wenn das Formularfeld in der Oberflaeche schon schreibgeschuetzt ist.
    $emailNeu = $istRemoteSupport ? (string)$ziel['email'] : $email;
    $r = FM\Auth::updateStammdaten($pdo, $userId, $name, $emailNeu);
    if (!$r['ok']) {
        $leer['fehlercode'] = $r['error'];
        return $leer;
    }

    if ($rolleNeu !== (string)$ziel['rolle']) {
        $pdo->prepare('UPDATE fm_puser SET rolle = ? WHERE id = ?')->execute(array($rolleNeu, $userId));
    }

    // Rollen pro Standort (2026-09-17, ausgelagert 2026-09-18 - siehe
    // settings_standort_rollen_speichern()): erst NACH updateStammdaten()
    // (Review-Fund, finale Pruefrunde): scheitert der Aufruf (z.B. E-Mail
    // vergeben), darf Modus/Zuweisung nicht schon geschrieben sein - sonst
    // uebersteht eine ABGELEHNTE Bearbeitung trotzdem als stille Aenderung.
    settings_standort_rollen_speichern($pdo, $userId, $rolleModus, $standortRollen);

    $neuesKlartextPasswort = '';
    if ($neuAktiv !== $warAktiv) {
        if ($neuAktiv) {
            $neuesKlartextPasswort = FM\Auth::aktivieren($pdo, $userId, $cfg);
        } else {
            FM\Auth::deaktivieren($pdo, $userId);
        }
    }

    if ($neuesPasswort !== '') {
        FM\Auth::setPassword($pdo, $userId, $neuesPasswort, $now);
    }

    return array('ok' => true, 'fehlercode' => '', 'passwort' => $neuesKlartextPasswort);
}

/**
 * Vollstaendige Nutzerzeile inklusive der geheimen Felder - wie
 * login_user_roh() in login.php, hier unter eigenem Namen (kein
 * gemeinsamer Ort ohne Autoloader).
 */
function settings_nutzer_roh(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT * FROM fm_puser WHERE id = ?');
    $st->execute(array($id));
    $row = $st->fetch();
    return $row ? $row : array();
}

/**
 * Schritt 1 der TOTP-Einrichtung: legt ein NEUES Geheimnis ab, aber schaltet
 * mfa_typ noch nicht um - das geschieht erst nach bestandener Probe in
 * settings_totp_bestaetigen(). Ein Geheimnis, das nie bestaetigt wird,
 * bleibt einfach ungenutzt liegen und wird beim naechsten Start
 * ueberschrieben.
 *
 * @return array ['ok'=>bool,'fehlercode'=>string,'secret'=>string,
 *   'uri'=>string,'gruppen'=>string]
 */
function settings_totp_start(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    int $now,
    array $cfg = array()
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'secret' => '', 'uri' => '', 'gruppen' => '');

    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }

    // Reiter "Sicherheit" (Nutzerwunsch 2026-09-06): Authenticator-2FA muss
    // ein Inhaber erst fuer die Installation freigeben.
    if (empty(FM\SecurityConfig::loadEffective($pdo, $cfg)['totp_2fa_erlaubt'])) {
        $leer['fehlercode'] = 'totp_gesperrt';
        return $leer;
    }

    $user = settings_nutzer_roh($pdo, $userId);
    if (empty($user)) {
        $leer['fehlercode'] = 'nutzer';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, 'mfa_totp_start', '', 'user:' . $userId, $now);

    $secret = FM\Totp::secret();
    $pdo->prepare('UPDATE fm_puser SET totp_secret = ? WHERE id = ?')->execute(array($secret, $userId));

    return array(
        'ok' => true, 'fehlercode' => '', 'secret' => $secret,
        'uri' => FM\Totp::uri($secret, (string)$user['email'], 'SmartFleet'),
        'gruppen' => FM\Totp::gruppen($secret),
    );
}

/**
 * Schritt 2: bestaetigt das in Schritt 1 abgelegte Geheimnis mit einem
 * echten Code aus der Authenticator-App und schaltet erst dann mfa_typ um.
 * Erzeugt bei Erfolg die acht Wiederherstellungscodes (Spec 7.0.1) - sie
 * werden NUR hier, im Rueckgabewert, im Klartext sichtbar.
 *
 * @return array ['ok'=>bool,'fehlercode'=>string,'recovery'=>string[]]
 */
function settings_totp_bestaetigen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    string $code,
    int $now,
    array $cfg = array()
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'recovery' => array());

    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }

    if (empty(FM\SecurityConfig::loadEffective($pdo, $cfg)['totp_2fa_erlaubt'])) {
        $leer['fehlercode'] = 'totp_gesperrt';
        return $leer;
    }

    $user = settings_nutzer_roh($pdo, $userId);
    if (empty($user) || empty($user['totp_secret'])) {
        $leer['fehlercode'] = 'kein_secret';
        return $leer;
    }

    if (!FM\Totp::check((string)$user['totp_secret'], $code, $now)) {
        $leer['fehlercode'] = 'code';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, 'mfa_enable', '', 'totp user:' . $userId, $now);

    $rec = settings_recovery_erzeugen();
    $pdo->prepare('UPDATE fm_puser SET mfa_typ = \'totp\', recovery = ? WHERE id = ?')
        ->execute(array($rec['hash_csv'], $userId));

    return array('ok' => true, 'fehlercode' => '', 'recovery' => $rec['raw']);
}

/**
 * Schaltet E-Mail als zweiten Faktor ein - NUR wenn eine Versandprobe
 * (settings_mail_probe()) fuer die aktuell wirksame Konfiguration schon
 * geglueckt ist (FM\MailConfig, probed_ok). Ohne diese Sperre waere ein
 * zweiter Faktor auf eine Adresse, die der Server nicht erreicht, eine
 * Falltuer statt eines Schutzes (Task-10-Brief).
 *
 * @return array ['ok'=>bool,'fehlercode'=>string,'recovery'=>string[]]
 */
/**
 * Schritt 1 der E-Mail-2FA-Einrichtung (Nutzerwunsch 2026-09-06, analog zu
 * TOTP): schickt einen Testcode an die EIGENE Anmeldeadresse - eine frei
 * waehlbare Zieladresse gibt es nicht mehr ("es ist immer die Adresse fuer
 * den Login"). Aktiviert noch NICHTS, das geschieht erst nach richtigem
 * Code in settings_email_mfa_bestaetigen(). Derselbe Einmalcode-Mechanismus
 * wie beim echten Anmeldevorgang (FM\Mailcode::senden(), an die
 * Sitzungs-ID gebunden), damit hier kein zweiter gebaut werden muss.
 *
 * @return array ['ok'=>bool,'fehlercode'=>string]
 */
function settings_email_mfa_start(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    array $cfg,
    string $sid,
    int $now,
    ?callable $sender = null
): array {
    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    // Reiter "Sicherheit" (Nutzerwunsch): E-Mail-2FA muss ein Inhaber erst
    // fuer die Installation freigeben, bevor irgendein Nutzer sie waehlen
    // kann.
    if (empty(FM\SecurityConfig::loadEffective($pdo, $cfg)['email_2fa_erlaubt'])) {
        return array('ok' => false, 'fehlercode' => 'email_2fa_gesperrt');
    }

    $user = settings_nutzer_roh($pdo, $userId);
    if (empty($user)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }

    $mailCfg = FM\MailConfig::load($pdo);
    if (empty($mailCfg['probed_ok'])) {
        return array('ok' => false, 'fehlercode' => 'mail_nicht_geprueft');
    }

    FM\Audit::log($pdo, $wer, 'mfa_email_start', '', 'user:' . $userId, $now);

    FM\Mailcode::senden($pdo, $cfg, $user, $sid, $now, $sender);

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Schritt 2: bestaetigt den Testcode und schaltet ERST DANN mfa_typ auf
 * 'email' um - derselbe Beweis, dass die Adresse erreichbar ist, den
 * Nutzerwunsch 2026-09-06 verlangt ("hier muss auch ein Test erfolgen").
 * mfa_mail bleibt leer: die Zieladresse ist ab jetzt IMMER fm_puser.email,
 * kein eigenes, frei eingegebenes Feld mehr.
 *
 * @return array ['ok'=>bool,'fehlercode'=>string,'recovery'=>string[]]
 */
function settings_email_mfa_bestaetigen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    string $sid,
    string $code,
    int $now,
    array $cfg = array()
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'recovery' => array());

    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }

    if (empty(FM\SecurityConfig::loadEffective($pdo, $cfg)['email_2fa_erlaubt'])) {
        $leer['fehlercode'] = 'email_2fa_gesperrt';
        return $leer;
    }

    $user = settings_nutzer_roh($pdo, $userId);
    if (empty($user)) {
        $leer['fehlercode'] = 'nutzer';
        return $leer;
    }

    if (!FM\Mailcode::pruefen($pdo, $sid, $code, $now)) {
        $leer['fehlercode'] = 'code';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, 'mfa_enable', '', 'email user:' . $userId, $now);

    $rec = settings_recovery_erzeugen();
    $pdo->prepare("UPDATE fm_puser SET mfa_typ = 'email', mfa_mail = NULL, recovery = ? WHERE id = ?")
        ->execute(array($rec['hash_csv'], $userId));

    return array('ok' => true, 'fehlercode' => '', 'recovery' => $rec['raw']);
}

/** Schaltet den zweiten Faktor eines Nutzers vollstaendig ab. */
function settings_mfa_deaktivieren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    int $now,
    array $cfg = array()
): array {
    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    // Reiter "Sicherheit", "Erzwinge 2FA" (Nutzerwunsch 2026-09-06): dann
    // ist E-Mail-2FA fuer jeden Nutzer Pflicht - er kann sie nicht selbst
    // abschalten (nur ein Inhaber kann sie ueber das Bearbeiten-Popup
    // zuruecksetzen). TOTP bleibt davon unberuehrt: "erzwungen" gilt
    // ausdruecklich nur fuer die automatisch vergebene E-Mail-2FA, ein
    // Nutzer mit Authenticator-2FA darf jederzeit zurueck auf E-Mail
    // wechseln (Auth::setPassword()-Prinzip: die Datenbank speichert immer
    // den echten Zustand, nur die erzwungene UNTERGRENZE ist E-Mail).
    $ziel = settings_nutzer_roh($pdo, $userId);
    if (!empty($ziel) && (string)$ziel['mfa_typ'] === 'email'
        && !empty(FM\SecurityConfig::loadEffective($pdo, $cfg)['zwei_faktor_erzwingen'])
    ) {
        return array('ok' => false, 'fehlercode' => 'zwei_faktor_erzwungen');
    }

    FM\Audit::log($pdo, $wer, 'mfa_disable', '', 'user:' . $userId, $now);

    $pdo->prepare('UPDATE fm_puser SET mfa_typ = \'\', totp_secret = NULL, mfa_mail = NULL, recovery = NULL WHERE id = ?')
        ->execute(array($userId));

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Speichert die Mailversand-Konfiguration. Eine geaenderte Konfiguration
 * macht eine fruehere Probe wertlos - probed_ok wird deshalb IMMER
 * zurueckgesetzt, unabhaengig davon, welche Felder sich tatsaechlich
 * geaendert haben (das herauszufinden waere fehleranfaelliger als es
 * einfach neu zu verlangen).
 *
 * Reviewbefund 4 (Task 10): das SMTP-Passwort-Feld zeigt den bestehenden
 * Wert nie im Klartext (es rendert immer leer) - ein LEER GELASSENES Feld
 * heisst deshalb "unveraendert", nicht "loeschen". Nur ein tatsaechlich
 * eingegebener Wert ueberschreibt das gespeicherte Passwort; sonst wuerde
 * jede Aenderung der Absenderadresse unbemerkt das SMTP-Passwort mitloeschen
 * und der Versand still sterben.
 *
 * Review-Befund 7 (Task 11, Nachbesserung derselben Regel): "unveraendert"
 * gilt nur, wenn Host UND Benutzer weiterhin gesetzt sind. Blieb bisher nur
 * der Host geprueft, haette ein Partner, der ausschliesslich den Benutzer
 * leert, das Klartextpasswort zu einem gar nicht mehr benutzten Benutzer
 * behalten - ohne Benutzer gibt es kein AUTH LOGIN (FM\Mailer::sendSmtp()),
 * also braucht es auch kein Passwort mehr.
 */
function settings_mail_config_speichern(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    array $eingabe,
    array $cfgFallback,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    // Die Sperre steht VOR der Rollenpruefung, nicht dahinter: eine Sperre,
    // die eine hoehere Rolle (Inhaber) umgehen koennte, waere keine - siehe
    // FM\MailConfig::locked(). Ein direkter POST an diese Aktion greift
    // damit genauso wenig wie ein deaktiviertes Formularfeld in der
    // Oberflaeche.
    if (FM\MailConfig::locked($cfgFallback)) {
        return array('ok' => false, 'fehlercode' => 'gesperrt');
    }

    // Rollen (Spec 7.0.2, Task-14-Brief): Servereinstellungen (Mailversand)
    // verlangen mindestens Inhaber.
    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    FM\Audit::log($pdo, $wer, 'mail_config', '', '', $now);

    $bisher        = FM\MailConfig::load($pdo);
    $neuesPasswort = isset($eingabe['smtp_pass']) ? (string)$eingabe['smtp_pass'] : '';
    $neuerHost     = isset($eingabe['smtp_host']) ? trim((string)$eingabe['smtp_host']) : '';
    $neuerUser     = isset($eingabe['smtp_user']) ? trim((string)$eingabe['smtp_user']) : '';

    // Ein leeres Passwortfeld heisst "unveraendert" - sonst loeschte jede
    // Aenderung der Absenderadresse das gespeicherte SMTP-Passwort, weil das
    // Feld aus Sicherheitsgruenden immer leer gerendert wird.
    //
    // Damit gaebe es aber keinen Weg mehr, es wieder LOSZUWERDEN, und ein
    // Klartextgeheimnis (siehe MailConfig-Klassenkommentar) soll nicht ohne
    // Zweck in der Datenbank liegenbleiben. "Unveraendert" gilt deshalb nur,
    // wenn Host UND Benutzer beide weiterhin gesetzt sind (Review-Befund 7) -
    // ein leerer smtp_host bedeutet "kein SMTP, sondern der mail()-Weg", ein
    // leerer smtp_user bedeutet "kein AUTH LOGIN"; in beiden Faellen braucht
    // es kein Passwort mehr, und ein liegen gebliebenes waere ein unbemerktes
    // Datenrisiko. Kein zusaetzliches Kontrollkaestchen noetig: Wer Host oder
    // Benutzer leert, verliert damit automatisch auch das alte Passwort.
    $passwort = '';
    if ($neuerHost !== '' && $neuerUser !== '') {
        $passwort = ($neuesPasswort !== '')
            ? $neuesPasswort
            : (isset($bisher['smtp_pass']) ? (string)$bisher['smtp_pass'] : '');
    }

    // Die AUSDRUECKLICHE Wahl des Wegs und die Verschluesselung muessen mit
    // gespeichert werden. persist() schreibt das Array vollstaendig - fehlt ein
    // Feld hier, ist es danach WEG, und load() setzt seine Vorgabe ein.
    //
    // Genau das war der Fehler: Nach einer Aenderung im Mail-Reiter stand
    // wieder weg='sendmail', obwohl der Partner in der Einrichtung SMTP gewaehlt
    // hatte - jeder spaetere Anmeldecode und jeder Notzugang waeren still auf
    // mail() zurueckgefallen. Auf der Testmaschine belegt: weg=smtp/vers=ssl vor
    // dem Speichern, weg=sendmail/vers=starttls danach.
    $weg = (isset($eingabe['weg']) && $eingabe['weg'] === 'smtp') ? 'smtp' : 'sendmail';
    $vers = isset($eingabe['smtp_verschluesselung']) ? (string)$eingabe['smtp_verschluesselung'] : '';
    if (!in_array($vers, array('keine', 'starttls', 'ssl'), true)) {
        $vers = 'starttls';
    }

    $cfg = array(
        'from'      => isset($eingabe['from']) ? trim((string)$eingabe['from']) : '',
        'weg'       => $weg,
        'smtp_host' => $neuerHost,
        'smtp_port' => isset($eingabe['smtp_port']) && is_numeric($eingabe['smtp_port']) ? (int)$eingabe['smtp_port'] : 587,
        'smtp_user' => $neuerUser,
        'smtp_pass' => $passwort,
        'smtp_verschluesselung' => $vers,
        'probed_ok' => false,
    );
    FM\MailConfig::persist($pdo, $cfg);

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Versandprobe - das Ergebnis sieht der Partner sofort (Task-10-Brief:
 * "beim Einrichten geprueft, nicht beim ersten Anmeldeversuch"). Bei Erfolg
 * wird probed_ok dauerhaft vermerkt; das ist die Voraussetzung, um E-Mail
 * als zweiten Faktor einzuschalten (settings_email_mfa_start()).
 *
 * Reviewbefund 1: geprueft wird die WIRKSAME Konfiguration
 * (FM\MailConfig::effective()) - dieselbe Aufloesung, die login.php beim
 * echten Codeversand benutzt (FM\Mailcode::senden()). Eine Probe gegen
 * einen anderen Weg waere kein Nachweis.
 *
 * $cfgFallback ist die komplette config.php-Struktur (Ruecklauf, falls in
 * den Einstellungen nichts eingerichtet ist - siehe MailConfig::effective()).
 *
 * $prober ist austauschbar (Vorgabe: FM\Mailer::probe()) - fuer einen Test,
 * der den geglueckten Fall braucht, ohne einen echten Mailversand
 * vorauszusetzen. Der gescheiterte Fall laesst sich dagegen auf der
 * Testmaschine mit dem echten Mailer pruefen (msmtp ist dort nicht
 * eingerichtet - siehe Mailer-Klassenkommentar).
 *
 * @return array ['ok'=>bool,'fehlercode'=>string,'error'=>string]
 */
function settings_mail_probe(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    array $cfgFallback,
    string $an,
    int $now,
    ?callable $prober = null
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor, 'error' => '');
    }

    // Rollen (Spec 7.0.2, Task-14-Brief): "settings_mail_*" verlangt
    // mindestens Inhaber, die Probe eingeschlossen - sie ist Teil derselben
    // Servereinstellung.
    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'error' => '');
    }

    $an = trim($an);
    if ($an === '' || filter_var($an, FILTER_VALIDATE_EMAIL) === false) {
        return array('ok' => false, 'fehlercode' => 'mail', 'error' => '');
    }

    $mailerCfg = FM\MailConfig::effective($pdo, $cfgFallback);

    // Audit VOR dem eigentlichen Versand (U3) - ein Mailversand, der
    // scheitert oder haengt, darf die Spur nicht verhindern.
    FM\Audit::log($pdo, $wer, 'mail_probe', '', $an, $now);

    $lauf = ($prober !== null) ? $prober : array('FM\\Mailer', 'probe');
    $baseUrl = isset($cfgFallback['base_url']) ? (string)$cfgFallback['base_url'] : '';
    $partner = FM\MailConfig::partnerName($pdo);
    $res  = FM\Lang::mitSprache(FM\Lang::fuerAdresse($pdo, $an, FM\Lang::aktuell()), function () use ($lauf, $mailerCfg, $an, $baseUrl, $partner) {
        return call_user_func($lauf, $mailerCfg, $an, '', $baseUrl, $partner);
    });

    if (!empty($res['ok'])) {
        $cfg = FM\MailConfig::load($pdo);
        $cfg['probed_ok'] = true;
        FM\MailConfig::persist($pdo, $cfg);
        return array('ok' => true, 'fehlercode' => '', 'error' => '');
    }
    return array('ok' => false, 'fehlercode' => 'versand', 'error' => isset($res['error']) ? (string)$res['error'] : '');
}

/**
 * "Testmail"-Knopf im Mail-Reiter (Nutzerwunsch 2026-09-06): speichert
 * zuerst die eingegebene Konfiguration (wie settings_mail_config_speichern())
 * und probt danach GENAU DIE gerade gespeicherte Absenderadresse - keine
 * frei waehlbare Zieladresse mehr, kein eigenes Formular.
 *
 * Ist der Mailversand ueber config.php gesperrt (FM\MailConfig::locked()),
 * wird das Speichern UEBERSPRUNGEN (die schreibgeschuetzte Ansicht hat gar
 * kein Eingabefeld, $eingabe waere hier ohnehin leer) und stattdessen die
 * WIRKSAME (aus config.php stammende) Absenderadresse getestet - dieselbe
 * Ausnahme, die die Probe schon immer hatte: "sie AENDERT keine Einstellung,
 * deshalb bleibt sie auch bei gesperrter Konfiguration verfuegbar" (siehe
 * settings_mail_probe()).
 *
 * @return array ['ok'=>bool,'fehlercode'=>string,'error'=>string]
 */
function settings_mail_speichern_und_testen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    array $eingabe,
    array $cfgFallback,
    int $now,
    ?callable $prober = null
): array {
    if (!FM\MailConfig::locked($cfgFallback)) {
        $gespeichert = settings_mail_config_speichern($pdo, $chk, $csrfSoll, $csrfIst, $wer, $eingabe, $cfgFallback, $now);
        if (!$gespeichert['ok']) {
            return array('ok' => false, 'fehlercode' => $gespeichert['fehlercode'], 'error' => '');
        }
    }

    $effektiv = FM\MailConfig::effective($pdo, $cfgFallback);
    $an = isset($effektiv['from']) ? (string)$effektiv['from'] : '';
    return settings_mail_probe($pdo, $chk, $csrfSoll, $csrfIst, $wer, $cfgFallback, $an, $now, $prober);
}

/**
 * Nimmt einen noch offenen Bereitstellungscode vorzeitig zurueck (Nutzerwunsch:
 * ein aus Versehen erzeugter oder inzwischen ueberholter Code soll aus der
 * Liste verschwinden, ohne 24 Stunden auf den Ablauf zu warten).
 *
 * DELETE statt UPDATE deploy_code=NULL: ein geloeschter Code soll auch als
 * Zeile weg sein, nicht nur unsichtbar in der Liste - er belegt sonst ohne
 * Grund eine Zeile in fm_enroll_token. WHERE used_at IS NULL schuetzt einen
 * inzwischen gekoppelten Standort: dessen Zeile bleibt (Referenz fuer
 * Store::bindTokenToSite()), ein knapp verpasster Doppelklick loescht dann
 * nichts mehr, statt eine bereits verwendete Kopplung zu zerstoeren.
 */
function settings_bereitstellungscode_loeschen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $tokenHash,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    // Rollen: wer einen Standort anlegen darf, darf den dabei erzeugten Code
    // auch wieder zurueckziehen - dieselbe Schwelle wie
    // settings_standort_anlegen() (seit 2026-09-06: Inhaber).
    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    FM\Audit::log($pdo, $wer, 'bereitstellungscode_loeschen', '', $tokenHash, $now);

    $pdo->prepare('DELETE FROM fm_enroll_token WHERE token_hash = ? AND used_at IS NULL')
        ->execute(array($tokenHash));
    // Ein neuer Standort mit Tresor, der nie gekoppelt wurde: der Tresor
    // hing nur an diesem Code (Spec 2026-10-21-backup-tresor, 8).
    FM\Vault::verwaisteEntfernen($pdo, $now);

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Liste aller Standorte fuer den Reiter "Standort Management" - id, name,
 * state, die Zertifikatskette (fuer den Bereitstellungscode-Knopf im
 * Bearbeiten-Popup) und die Anzahl der eingebundenen Miniserver
 * (Nutzerwunsch 2026-09-06: eine eigene Spalte dafuer). Eine eigene, kleine
 * Abfrage - keine Vier-Abfragen-Regel wie bei Fleet::rows(), das ist eine
 * andere Seite mit anderer Groessenordnung. ANDERS als Fleet::rows(): OHNE
 * state-Filter - ein deaktivierter Standort muss hier sichtbar bleiben,
 * sonst liesse er sich nie wieder aktivieren.
 *
 * Die Miniserver-Zahl kommt als korrelierte Unterabfrage, nicht als JOIN +
 * GROUP BY - bei wenigen Standorten (die Groessenordnung dieser Tabelle,
 * anders als z.B. fm_metric_hist) ist das genauso schnell und deutlich
 * einfacher zu lesen als ein LEFT JOIN mit COUNT(DISTINCT ...).
 */
function settings_standorte_liste(PDO $pdo): array
{
    $zeilen = $pdo->query(
        'SELECT s.id, s.name, s.state, '
        . '(SELECT COUNT(*) FROM fm_miniserver m WHERE m.site_id = s.id) AS miniserver_anzahl, '
        . '(SELECT COUNT(*) FROM fm_vault v WHERE v.site_id = s.id) AS tresor_vorhanden '
        . 'FROM fm_site s ORDER BY s.name'
    )->fetchAll();
    // Anzahlen fuer die Folgenliste der Loeschabfrage (Vorlage E) - je
    // Tabelle EINE gruppierte Abfrage fuer alle Standorte.
    $folgen = FM\Ui\Loeschfolgen::standorte($pdo, array_map(function (array $z): string { return (string)$z['id']; }, $zeilen));
    $tresorZuletzt = FM\Ui\Loeschfolgen::tresorZuletzt($pdo);
    // Gateways je Standort (mehrere Gateways): fuer "Gateway ersetzen" im
    // Popup "Neuer Bereitstellungscode", eine Abfrage fuer alle (der Name
    // kommt aus der Geraetezeile, frueher zwei Abfragen je Gateway, M17).
    $gateways = array();
    foreach ($pdo->query('SELECT id, site_id, name FROM fm_device ORDER BY created_at, id')->fetchAll() as $g) {
        $gateways[(string)$g['site_id']][] = array('id' => (string)$g['id'],
            'name' => FM\Ui\Miniservers::loxberryName(array('loxberry_name' => $g['name'])));
    }
    foreach ($zeilen as $i => $z) {
        $zeilen[$i]['folgen'] = $folgen[(string)$z['id']];
        $zeilen[$i]['tresor_zuletzt'] = isset($tresorZuletzt[(string)$z['id']]) ? $tresorZuletzt[(string)$z['id']] : 0;
        $zeilen[$i]['gateways'] = isset($gateways[(string)$z['id']]) ? $gateways[(string)$z['id']] : array();
    }
    return $zeilen;
}

/**
 * Bearbeitet einen Standort: Name UND Aktivstatus in EINEM Formular, wie
 * settings_nutzer_bearbeiten() fuer Nutzer - dieselbe Ueberlegung: beide
 * Felder gehoeren fachlich zusammen (die Kombination "welcher Standort ist
 * gerade wie erreichbar"), ein gemeinsames Popup vermeidet zwei fast
 * identische Formulare.
 *
 * Rollen: Inhaber-only, wie der gesamte Reiter "Standort Management"
 * (Nutzerwunsch 2026-09-06).
 *
 * @return array ['ok'=>bool,'fehlercode'=>string]
 */
function settings_standort_bearbeiten(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $name,
    bool $neuAktiv,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return array('ok' => false, 'fehlercode' => 'standort');
    }

    $name = trim($name);
    if ($name === '') {
        return array('ok' => false, 'fehlercode' => 'name');
    }

    FM\Audit::log($pdo, $wer, 'standort_bearbeiten', $siteId, ($neuAktiv ? 'aktiv' : 'deaktiviert'), $now);

    $store->renameSite($siteId, $name);
    $store->setSiteState($siteId, $neuAktiv ? 'active' : 'inactive');

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Loescht einen Standort ENDGUELTIG (Store::deleteSite() - siehe dort fuer
 * die genaue Abgrenzung, was mitgeloescht wird und was bleibt) UND alle
 * seine Dateien auf dem Laufwerk (Nutzerwunsch 2026-09-06: "alle Daten
 * aller Miniserver, des Standortes in der Datenbank, und auch alle Daten
 * des Standortes auf dem Laufwerk des Servers"). Rollen: Inhaber-only, wie
 * der gesamte Reiter.
 *
 * Reihenfolge bindend: die `fm_backup.name`-Werte werden VOR
 * Store::deleteSite() eingesammelt (die Zeilen sind danach weg) - fuer
 * Backups aus der Zeit vor der Ablagehierarchie (flacher, zufaelliger Name
 * statt Standort/Miniserver-Pfad, siehe BackupStore-Klassenkommentar) ist
 * das der einzige Weg, ihre Dateien ueberhaupt wiederzufinden;
 * BackupStore::removeSiteTree() kennt nur den NEUEN, hierarchischen Pfad.
 *
 * $backupDir leer (keine Ablage konfiguriert): die Datenbankseite laeuft
 * trotzdem vollstaendig durch, nur die Dateisystem-Aufraeumung entfaellt -
 * eine fehlende Konfiguration darf das Loeschen selbst nicht verhindern.
 *
 * @return array ['ok'=>bool,'fehlercode'=>string]
 */
function settings_standort_loeschen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $backupDir,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return array('ok' => false, 'fehlercode' => 'standort');
    }

    // Bekannte Dateinamen VOR dem Loeschen der Datenbankzeilen einsammeln -
    // siehe Funktionskommentar. fm_backup_upload.tmp_name zusaetzlich: eine
    // gerade laufende, noch unvollstaendige Uebertragung dieses Standorts
    // soll ebenfalls nicht liegen bleiben.
    $alteBackupNamen = $pdo->prepare('SELECT name FROM fm_backup WHERE site_id = ?');
    $alteBackupNamen->execute(array($siteId));
    $alteDateien = $alteBackupNamen->fetchAll(PDO::FETCH_COLUMN);
    $laufendeUploads = $pdo->prepare('SELECT tmp_name FROM fm_backup_upload WHERE site_id = ?');
    $laufendeUploads->execute(array($siteId));
    $alteDateien = array_merge($alteDateien, $laufendeUploads->fetchAll(PDO::FETCH_COLUMN));

    FM\Audit::log($pdo, $wer, 'standort_loeschen', $siteId, (string)$site['name'], $now);
    $store->deleteSite($siteId);

    if ($backupDir !== '') {
        $bs = new FM\BackupStore($backupDir);
        foreach ($alteDateien as $n) {
            $bs->remove((string)$n);
        }
        // Der gesamte Ablagebaum dieses Standorts (alle Miniserver, alle
        // Inhaltsarten - kuenftig auch Projektdateien) verschwindet
        // rekursiv. Deckt zusaetzlich Dateien ab, die NIE eine
        // Datenbankzeile hatten.
        $bs->removeSiteTree($siteId);
    }

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Noch nicht eingeloeste Bereitstellungscodes, jeweils samt Klartext -
 * fuer die Liste unter dem Formular "Standort anlegen". used_at IS NULL
 * schliesst bereits gekoppelte Standorte aus (Store::takeToken() setzt es),
 * expires_at > $now die abgelaufenen; beides zusammen ist genau "aktiv in
 * den letzten 24 Stunden", weil ein Code nie laenger als 24 Stunden gilt
 * (settings_standort_anlegen()). deploy_code IS NOT NULL blendet ausserdem
 * Zeilen aus, die von VOR dieser Funktion stammen (Migration 012 legt die
 * Spalte NULL an) oder deren Code aus einem anderen Grund fehlt.
 */
function settings_offene_bereitstellungscodes(PDO $pdo, int $now): array
{
    $st = $pdo->prepare(
        'SELECT token_hash, site_name, deploy_code, expires_at, modus, ziel_geraet FROM fm_enroll_token '
        . 'WHERE used_at IS NULL AND expires_at > ? AND deploy_code IS NOT NULL '
        . 'ORDER BY created_at DESC'
    );
    $st->execute(array($now));
    // Spalte "Gateway" (Nutzerwunsch 2026-10-07, Variante A): beim Ersatz der
    // Name des Gateways, beim Hinzufuegen "neu", beim neuen Standort leer.
    // Ein Code alter Art fuer den Namen eines bestehenden Standorts ersetzt
    // dessen einziges Gateway (Api\Enroll) und nennt es deshalb ebenso.
    $store = new FM\Store($pdo);
    $aus = array();
    foreach ($st->fetchAll() as $oc) {
        $modus = isset($oc['modus']) ? (string)$oc['modus'] : '';
        $gateway = '';
        if ($modus === 'ersetzen') {
            $d = $store->deviceById((string)$oc['ziel_geraet']);
            $gateway = count($d) > 0 ? (string)$d['name'] : '';
        } elseif ($modus === 'hinzufuegen') {
            $gateway = FM\Lang::t('einstellungen.standort.gateway_neu');
        } else {
            $vorhanden = $store->siteIdByName(trim((string)$oc['site_name']));
            $primaer = $vorhanden !== null ? $store->primaerGeraet($vorhanden) : null;
            $gateway = $primaer !== null ? (string)$primaer['name'] : '';
        }
        $oc['gateway'] = $gateway;
        $aus[] = $oc;
    }
    return $aus;
}

/**
 * Der einzige Partner-Datensatz dieses Servers - fuer den Reiter "Lizenz".
 *
 * Die belegte Standortzahl reist als Zusatzfeld mit ('_standorte'), weil die
 * Anzeigefunktion kein PDO bekommt und auch keines bekommen soll - sie
 * rendert, sie fragt nicht ab. Der Unterstrich sagt: nicht aus fm_partner,
 * sondern hier drangehaengt.
 */
function settings_partner_laden(PDO $pdo): array
{
    $row = $pdo->query('SELECT * FROM fm_partner LIMIT 1')->fetch();
    if (!$row) {
        return array();
    }
    $row['_standorte'] = (int)$pdo->query('SELECT COUNT(*) FROM fm_site')->fetchColumn();
    return $row;
}

/**
 * Beendet eine laufende Notzugang-Episode vorzeitig (Task-11-Brief: "ein
 * Sicherheitsschalter, den man versehentlich anlaesst, ist die haeufigste
 * Ursache dafuer, dass Schutzmassnahmen wirkungslos werden" - der Partner
 * soll nicht auf den 24-Stunden-Ablauf oder eine Korrektur in config.php
 * warten muessen).
 *
 * Anders als FM\Notzugang::ausloesen() (system-ausgeloest, kein angemeldeter
 * Nutzer) hat diese Aktion einen konkreten Aufrufer - Audit::log() bekommt
 * deshalb den vollen $wer, wie jede andere Aktion in dieser Datei.
 */
function settings_notzugang_beenden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    // Rollen (Spec 7.0.2, Task-14-Brief): der Notzugang ist die eine
    // Ausnahme von der Vererbung - er gehoert ausschliesslich dem Inhaber,
    // auch wenn ein Administrator sonst "fast alles" darf. Wer ihn beenden kann,
    // kann ihn auch offen lassen.
    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    FM\Audit::log($pdo, $wer, 'notzugang_beenden', '', '', $now);

    $userId = isset($wer['id']) ? (int)$wer['id'] : 0;
    FM\Notzugang::beenden($pdo, $userId, $now);

    return array('ok' => true, 'fehlercode' => '');
}

/**
 * Baut aus der bestehenden srv_chain (<srv-zertifikat>~<ca-zertifikat>) und
 * einem neu aktivierten CA-Zertifikat die neue Kette - das Server-Zertifikat
 * bleibt unveraendert, nur die Huelle der Lizenz dahinter wechselt
 * (Spec Lizenzmodell, Abschnitt 7: "ein Upgrade erzeugt niemals ein neues
 * Schluesselpaar"). Liefert null bei einer nicht in zwei Teile zerlegbaren
 * Kette - dann ist config.php bereits vorher kaputt, kein Fall fuer diese
 * Aktion.
 */
function settings_lizenz_neue_srv_chain(string $srvChainAlt, string $caCertNeu): ?string
{
    $teile = explode('~', $srvChainAlt, 2);
    if (count($teile) !== 2 || $teile[0] === '') {
        return null;
    }
    return $teile[0] . '~' . $caCertNeu;
}

/**
 * Ersetzt in einer bereits geladenen config.php NUR die Werte von 'ca_cert'
 * und 'srv_chain' - textuell, nicht durch eine komplette Neuerzeugung wie
 * config_inhalt() in setup.php. Grund: Ein Partner kann seit der
 * Ersteinrichtung von Hand Zusatzfelder eingetragen haben (gesperrter
 * Mailversand, Sicherheitseinstellungen, table_prefix) - eine Neuerzeugung
 * nach demselben festen Schema wie setup.php wuerde die stillschweigend
 * verwerfen.
 *
 * preg_replace_callback statt preg_replace: die Ersetzung wird aus den
 * Teilen selbst zusammengesetzt, damit ein "$" oder "\" im Wert (kommt bei
 * einem b64u-Zertifikat ohnehin nie vor, siehe B64::decode()) nicht als
 * Ruecksubstitution missverstanden werden kann.
 *
 * Liefert null, wenn ein Feld nicht GENAU EINMAL gefunden wurde - lieber gar
 * nichts schreiben als eine Datei mit zwei Treffern (zweimal vorhanden) oder
 * keinem (Schema veraendert) blind anfassen.
 */
function settings_lizenz_config_patchen(string $inhalt, string $caCertNeu, string $srvChainNeu): ?string
{
    foreach (array('ca_cert' => $caCertNeu, 'srv_chain' => $srvChainNeu) as $feld => $wert) {
        $muster = '/([\'"])' . preg_quote($feld, '/') . '\1(\s*=>\s*)\'(?:[^\'\\\\]|\\\\.)*\'/';
        // ERST zaehlen, DANN ersetzen: preg_replace_callback()s eigener
        // $count-Rueckgabewert waere mit einem limit von 1 IMMER hoechstens
        // 1 - ein zweites Vorkommen bliebe unbemerkt stehen, genau der Fall,
        // den diese Pruefung abfangen soll.
        if (preg_match_all($muster, $inhalt) !== 1) {
            return null;
        }
        $ersatzWert = var_export($wert, true);
        $inhalt = preg_replace_callback(
            $muster,
            function (array $treffer) use ($feld, $ersatzWert) {
                return "'" . $feld . "'" . $treffer[2] . $ersatzWert;
            },
            $inhalt
        );
        if ($inhalt === null) {
            return null;
        }
    }
    return $inhalt;
}

/**
 * Entpackt einen kompletten Bereitstellungscode (PM1-...) auf das darin
 * enthaltene ca_cert - dieselbe Verpackung wie partner_code_entpacken() in
 * setup.php (und tools/free-issuer), hier bewusst NICHT dieselbe Funktion
 * aufgerufen: sie liegt in setup.php (ohne Autoloader von hier aus nicht
 * erreichbar) und verlangt zusaetzlich partner_id/ca_seed/name - hier wird
 * ausschliesslich ca_cert gebraucht, der Rest (insbesondere ca_seed, das
 * private Schluesselmaterial) bleibt unangetastet und wird nicht einmal
 * gelesen.
 *
 * Liefert null bei jedem Fehler (kaputtes Base64, kein JSON-Objekt, kein
 * nicht-leeres String-Feld ca_cert) - der Aufrufer behandelt das wie ein
 * unlesbares Zertifikat.
 */
function settings_lizenz_aus_bereitstellungscode(string $code): ?string
{
    try {
        $json = FM\B64::decode(substr($code, 4));
    } catch (\Throwable $e) {
        return null;
    }
    $daten = json_decode($json, true);
    if (!is_array($daten) || !isset($daten['ca_cert']) || !is_string($daten['ca_cert']) || $daten['ca_cert'] === '') {
        return null;
    }
    return $daten['ca_cert'];
}

/**
 * Prueft ein von Hand eingefuegtes Lizenz-Zertifikat, bevor es irgendetwas
 * veraendert - reine Funktion, kein Datenbank- oder Dateizugriff.
 *
 * Reihenfolge wie ueberall sonst bei einer Kette (Cert.php-Kopfkommentar):
 * erst Struktur/Typ, dann Signatur gegen eine bekannte Wurzel, dann Zeit,
 * erst danach die inhaltlichen Erwartungen (Partner, Schluessel) - ein
 * abgelaufenes echtes Zertifikat soll sich von einem gefaelschten
 * unterscheiden lassen.
 *
 * $pubAlt ist der pub-Wert des BISHERIGEN CA-Zertifikats: eine Lizenz-
 * aenderung ist laut Spec (Lizenzmodell, Abschnitt 7) niemals ein neues
 * Schluesselpaar, nur eine neue Huelle darum - ein Zertifikat mit
 * abweichendem pub wird deshalb abgelehnt, auch wenn Signatur und Partner
 * an sich stimmen.
 *
 * $roots ueberschreibt die eingebauten Vertrauenswurzeln (Vorgabe null =
 * FM\Roots::all()) - dasselbe Testausweich-Muster wie Lizenz::hat()s
 * $signerPub32 und Cert::verifyChain()s 'roots'-Option: die echten privaten
 * Wurzelschluessel liegen nur beim Projekt, ein Test braucht ein eigenes,
 * unbedeutendes Schluesselpaar.
 */
function settings_lizenz_pruefen(
    string $eingefuegt, string $partnerId, string $pubAlt, int $now, ?array $roots = null
): array {
    // Alle Leerzeichen entfernen, nicht nur an den Raendern trimmen: eine
    // b64u-Zeichenkette enthaelt nie Leerraum, ein Zeilenumbruch beim
    // Einfuegen aus einer umgebrochenen Mail waere sonst ein Formfehler statt
    // eines harmlosen Kopiervorgangs.
    $cert = preg_replace('/\s+/', '', $eingefuegt) ?? '';
    if ($cert === '') {
        return array('ok' => false, 'fehlercode' => 'lizenz_leer', 'cert' => '', 'stufe' => '');
    }

    // Nutzerwunsch 2026-09-06: ein kompletter Bereitstellungscode (PM1-...)
    // statt nur des Zertifikats ist ein naheliegender Irrtum - es ist das
    // EINZIGE, was ein Partner bisher je bekommen hat (Ersteinrichtung,
    // Free-Selbstbedienung ueber tools/free-issuer). "PM1-" ist dabei ein
    // eindeutiges Erkennungszeichen (ein echtes Zertifikat beginnt als
    // b64u(JSON, sortierte Schluessel ab "exp") immer mit "eyJ" - siehe
    // Cert::encode()), deshalb keine Verwechslungsgefahr mit einem echten
    // Zertifikat, das zufaellig so anfinge.
    if (strpos($cert, 'PM1-') === 0) {
        $entpackt = settings_lizenz_aus_bereitstellungscode($cert);
        if ($entpackt === null) {
            return array('ok' => false, 'fehlercode' => 'lizenz_ungueltig', 'cert' => $cert, 'stufe' => '');
        }
        $cert = $entpackt;
    }

    try {
        $payload = FM\Cert::decode($cert);
    } catch (\Throwable $e) {
        return array('ok' => false, 'fehlercode' => 'lizenz_ungueltig', 'cert' => $cert, 'stufe' => '');
    }
    if ($payload['typ'] !== 'ca') {
        return array('ok' => false, 'fehlercode' => 'lizenz_ungueltig', 'cert' => $cert, 'stufe' => '');
    }
    $roots = $roots ?? FM\Roots::all();
    if (!isset($roots[$payload['iss']]) || !FM\Cert::verifyOne($cert, $roots[$payload['iss']])) {
        return array('ok' => false, 'fehlercode' => 'lizenz_signatur', 'cert' => $cert, 'stufe' => '');
    }
    if ($now < (int)$payload['nbf']) {
        return array('ok' => false, 'fehlercode' => 'lizenz_noch_nicht_gueltig', 'cert' => $cert, 'stufe' => '');
    }
    if ($now > (int)$payload['exp']) {
        return array('ok' => false, 'fehlercode' => 'lizenz_abgelaufen', 'cert' => $cert, 'stufe' => '');
    }
    if ($payload['sub'] !== $partnerId) {
        return array('ok' => false, 'fehlercode' => 'lizenz_partner', 'cert' => $cert, 'stufe' => '');
    }
    if ($payload['pub'] !== $pubAlt) {
        return array('ok' => false, 'fehlercode' => 'lizenz_schluessel', 'cert' => $cert, 'stufe' => '');
    }
    return array(
        'ok' => true, 'fehlercode' => '', 'cert' => $cert,
        'stufe' => isset($payload['tier']) ? (string)$payload['tier'] : '',
    );
}

/**
 * Aktiviert eine neu eingefuegte Lizenz: prueft sie (settings_lizenz_pruefen),
 * schreibt config.php (nur ca_cert/srv_chain, settings_lizenz_config_patchen)
 * und zieht fm_partner nach - in dieser Reihenfolge, weil config.php die
 * tatsaechlich wirksame Kette ist (Enroll/Hello lesen von dort, nie aus der
 * Datenbank) und fm_partner nur die Anzeige speist (siehe
 * settings_partner_laden()).
 *
 * Schreibt ueber eine Temp-Datei im selben Verzeichnis und laedt sie testweise
 * mit FM\Config::load() (wirft bei jeder Strukturverletzung), bevor sie an die
 * Stelle von config.php rueckt - eine kaputt geschriebene config.php legt die
 * GANZE Installation lahm, nicht nur diese eine Aktion. Eine Sicherungskopie
 * (config.bak-<zeitstempel>.php) entsteht daneben, best effort.
 *
 * Lässt sich config.php nicht schreiben (FTP-Installation ohne Schreibrecht,
 * derselbe Fall wie in setup.php), kommt im Rueckgabewert 'manuell' der
 * Text der zwei zu ersetzenden Zeilen zum Selbst-Einfuegen - die bereits
 * geprüfte Lizenz geht dabei NICHT verloren, der Partner muss die Pruefung
 * nicht wiederholen.
 */
function settings_lizenz_aktivieren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $eingefuegt,
    array $cfg,
    string $configPfad,
    int $now,
    ?array $roots = null
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor, 'manuell' => null);
    }
    // Rollen (Spec 7.0.2): eine Lizenzaenderung wirkt auf die ganze
    // Installation, nicht auf einen einzelnen Standort - dieselbe Stufe wie
    // Nutzerverwaltung und Servereinstellungen (CLAUDE.md-Rollentabelle).
    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'manuell' => null);
    }

    $srvChainAlt = isset($cfg['srv_chain']) ? (string)$cfg['srv_chain'] : '';
    $caCertAlt   = settings_ca_cert_ermitteln(
        isset($cfg['ca_cert']) ? (string)$cfg['ca_cert'] : '', $srvChainAlt
    );
    $partnerId = isset($cfg['partner_id']) ? (string)$cfg['partner_id'] : '';
    $pubAlt    = '';
    try {
        $altPayload = FM\Cert::decode($caCertAlt);
        $pubAlt     = isset($altPayload['pub']) ? (string)$altPayload['pub'] : '';
    } catch (\Throwable $e) {
        // bleibt leer - settings_lizenz_pruefen() weist dann jedes neue
        // Zertifikat ab (kein bekannter Schluessel zum Vergleich vorhanden).
    }

    $pruef = settings_lizenz_pruefen($eingefuegt, $partnerId, $pubAlt, $now, $roots);
    if (!$pruef['ok']) {
        return array('ok' => false, 'fehlercode' => $pruef['fehlercode'], 'manuell' => null);
    }
    $caCertNeu = $pruef['cert'];

    $srvChainNeu = settings_lizenz_neue_srv_chain($srvChainAlt, $caCertNeu);
    if ($srvChainNeu === null) {
        return array('ok' => false, 'fehlercode' => 'lizenz_kette', 'manuell' => null);
    }

    $inhaltAlt = @file_get_contents($configPfad);
    if ($inhaltAlt === false) {
        return array('ok' => false, 'fehlercode' => 'lizenz_datei_lesen', 'manuell' => null);
    }
    $inhaltNeu = settings_lizenz_config_patchen($inhaltAlt, $caCertNeu, $srvChainNeu);
    if ($inhaltNeu === null) {
        return array('ok' => false, 'fehlercode' => 'lizenz_datei_muster', 'manuell' => null);
    }

    $manuellText = "    'ca_cert'    => " . var_export($caCertNeu, true) . ",\n"
                 . "    'srv_chain'  => " . var_export($srvChainNeu, true) . ",\n";

    FM\Audit::log(
        $pdo, $wer, 'lizenz_aktivieren', '',
        $pruef['stufe'] !== '' ? ('neue Stufe: ' . $pruef['stufe']) : '', $now
    );

    // Temp- und Sicherungsdatei enden auf .php: Sie liegen in der Web-Wurzel
    // und tragen Datenbankpasswort und Schluessel. "config.php.bak-<zeit>"
    // lieferte ein Server, der nur Namen auf .php ausfuehrt, als Klartext aus,
    // und htaccess.root sperrte nur genau config.php (Befund 2026-10-19).
    $basisPfad = preg_replace('/\.php$/', '', $configPfad);
    $tmpPfad   = $basisPfad . '.tmp-' . bin2hex(random_bytes(4)) . '.php';
    if (@file_put_contents($tmpPfad, $inhaltNeu) === false) {
        return array('ok' => false, 'fehlercode' => 'lizenz_nicht_schreibbar', 'manuell' => $manuellText);
    }
    try {
        FM\Config::load($tmpPfad);
    } catch (\Throwable $e) {
        @unlink($tmpPfad);
        return array('ok' => false, 'fehlercode' => 'lizenz_datei_ungueltig', 'manuell' => $manuellText);
    }
    // Sicherungskopie der bisherigen Datei, best effort - ein Fehlschlag hier
    // darf die eigentliche Aktivierung nicht verhindern.
    @copy($configPfad, $basisPfad . '.bak-' . date('YmdHis') . '.php');
    if (!@rename($tmpPfad, $configPfad)) {
        @unlink($tmpPfad);
        return array('ok' => false, 'fehlercode' => 'lizenz_nicht_schreibbar', 'manuell' => $manuellText);
    }
    @chmod($configPfad, 0640);

    try {
        $st = $pdo->prepare('UPDATE fm_partner SET ca_cert = ?, srv_chain = ? WHERE id = ?');
        $st->execute(array($caCertNeu, $srvChainNeu, $partnerId));
    } catch (\Throwable $e) {
        // best effort wie beim INSERT in setup.php - fm_partner ist nur die
        // Anzeige, kein Sicherheitsmerkmal. Die wirksame Kette steht bereits
        // in config.php.
    }

    return array('ok' => true, 'fehlercode' => '', 'manuell' => null);
}

// ============================================================
// Ausgabe. Reine Funktion (kein Datenbankzugriff, kein header()/exit) - wie
// site_seite_rendern() in site.php, deshalb mit ob_start() testbar
// (Task-10-Brief: Maskierung wird geprueft, nicht HTML-Zeichenketten).
// ============================================================

function settings_msg_banner(string $code, string $zusatz = ''): array
{
    // Gescheiterte Testmail mit Ursache aus FM\Mailer (mail.fehler.*), ueber
    // den Flash mitgegeben - ohne sie stuende im Banner nur "konnte nicht
    // versendet werden", die Ursache hatte vorher nur die Ersteinrichtung.
    if ($code === 'versand' && $zusatz !== '') {
        return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('einstellungen.banner.versand_grund', $zusatz));
    }
    // Text NICHT mehr hier fest kodiert (Nutzerwunsch 2026-09-06: "System
    // Administration" war komplett unuebersetzt) - der Schluessel
    // "einstellungen.banner.<code>" ist derselbe Name wie der jeweilige
    // Fehlercode, die Texte selbst stehen in lang/de.ini und lang/en.ini.
    switch ($code) {
        case 'ok':
        case 'nutzer_angelegt':
        case 'rolle_gesetzt':
        case 'nutzer_aktiviert':
        case 'nutzer_deaktiviert':
        case 'nutzer_geloescht':
        case 'nutzer_bearbeitet':
        case 'passwort_geaendert':
        case 'mfa_deaktiviert':
        case 'mail_config_gespeichert':
        case 'notzugang_beendet':
        case 'bereitstellungscode_geloescht':
        case 'mail_ok':
        case 'security_config_gespeichert':
        case 'lizenz_aktiviert':
        case 'charts_ok':
        case 'standort_bearbeitet':
        case 'standort_geloescht':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('einstellungen.banner.' . $code));
        case 'standort_name_vergeben':
        case 'lizenz_nicht_schreibbar':
            return array('klasse' => 'fm-banner-warn', 'text' => FM\Lang::t('einstellungen.banner.' . $code));
        case 'passwort_wiederholung':
        case 'remotesupport':
        case 'csrf':
        case 'sitzung':
        case 'fehler':
        case 'name':
        case 'keine_base_url':
        case 'kein_ca_cert':
        case 'code_unvollstaendig':
        case 'tresor_ungueltig':
        case 'email_vergeben':
        case 'passwort_zu_kurz':
        case 'aktuelles_passwort':
        case 'nutzer':
        case 'kein_secret':
        case 'mfacode':
        case 'mail':
        case 'mail_nicht_geprueft':
        case 'versand':
        case 'standort':
        case 'gateway':
        case 'geraetegrenze':
        case 'standortgrenze':
        case 'standort_lizenz_abgelaufen':
        case 'mehrere_gateways':
        case 'berechtigung':
        case 'gesperrt':
        case 'charts_ungueltig':
        case 'charts_lizenz':
        case 'selbst':
        case 'fremdes_konto':
        case 'letzter_inhaber':
        case 'email_2fa_gesperrt':
        case 'totp_gesperrt':
        case 'zwei_faktor_erzwungen':
        case 'zwei_faktor_noetig':
        case 'code':
        case 'lizenz_leer':
        case 'lizenz_ungueltig':
        case 'lizenz_signatur':
        case 'lizenz_noch_nicht_gueltig':
        case 'lizenz_abgelaufen':
        case 'lizenz_partner':
        case 'lizenz_schluessel':
        case 'lizenz_kette':
        case 'lizenz_datei_lesen':
        case 'lizenz_datei_muster':
        case 'lizenz_datei_ungueltig':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('einstellungen.banner.' . $code));
        default:
            return array('klasse' => '', 'text' => '');
    }
}

/**
 * Popup "Nutzer aktiviert" (Popup-Redesign, Variante Wertzeilen): das neue
 * Klartextpasswort EINMALIG, verdeckt mit Auge und Kopieren, dazu die
 * Adresse. Wird offen gerendert; die Warnzeile ist Inhalt, keine Meldung.
 */
function settings_nutzer_aktiviert_popup(string $passwort, string $email): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $inhalt = '<div class="fm-banner fm-banner-warn">' . $esc(FM\Lang::t('einstellungen.nutzer.aktiviert_warnung')) . '</div>' . "\n"
        . '<div class="fm-form-row">'
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.email'), '<input type="email" value="' . $esc($email) . '" readonly>')
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.nutzer.neues_passwort_label'), '<span class="fm-pop-kombi">'
            . '<input type="password" id="fm-nutzer-passwort-modal" autocomplete="new-password" value="' . $esc($passwort) . '" readonly class="fm-pop-ergebnis">'
            . '<button type="button" class="fm-btn-icon" data-pop-auge="fm-nutzer-passwort-modal" title="' . $esc(FM\Lang::t('site.vault_anzeigen')) . '" aria-label="'
            . $esc(FM\Lang::t('site.vault_anzeigen')) . '">' . FM\Ui\Layout::iconEye() . '</button>'
            . settings_kopieren_knopf('fm-nutzer-passwort-modal') . '</span>', array('tag' => 'div'))
        . '</div>' . "\n";
    return FM\Ui\Popup::karte('fm-nutzer-aktiviert-modal', FM\Lang::t('einstellungen.nutzer.aktiviert_titel'), $inhalt,
        FM\Ui\Popup::fuss('<button type="button" class="fm-btn" data-modal-schliessen>' . $esc(FM\Lang::t('kopf.schliessen')) . '</button>'),
        array('offen' => true, 'meldung' => ''));
}

/**
 * Popup "Neuer Bereitstellungscode" (Vorlage C, 440 px) mit drei Wegen
 * (Spec 2026-10-06-mehrere-geraete, 4.1; gewaehlt Variante B): neuer
 * Standort (Standortname), Gateway zu einem Standort hinzufuegen (Standort),
 * Gateway ersetzen (Gateway, nach Standort gruppiert - der Standort ergibt
 * sich daraus). Nach einem Fehler ($fehler: art code_neu_fehler, weg, name,
 * ziel_site, ziel_geraet, fehler) geht es mit den Eingaben und der Meldung
 * wieder auf, mit $vorwahl (Link "Gateway hinzufuegen" der Standortseite)
 * offen mit vorgewaehltem Weg und Standort.
 *
 * Kein "required" an den Feldern: sie stehen in Zeilen, die je nach Weg
 * ausgeblendet sind, und der Browser verweigerte das Absenden wegen eines
 * unsichtbaren Pflichtfelds. data-pop-pflicht wertet nur sichtbare aus;
 * der Server prueft ohnehin.
 *
 * $sperre (settings_standort_sperre() mit Satz): Laesst die Lizenz keinen
 * neuen Standort zu, ist dieser Weg gesperrt und nennt statt seines
 * Hinweises den Grund; das Popup oeffnet dann auf "Gateway hinzufuegen"
 * (Lizenztest 2026-10-19, Variante A). Die beiden anderen Wege belegen
 * keinen Standort.
 *
 * @param array $standorte site_id => Name (aktive Standorte)
 * @param array $gateways  site_id => [['id' => ..., 'name' => ...], ...]
 */
function settings_code_neu_popup(string $csrf, ?array $fehler, array $standorte = array(), array $gateways = array(), ?array $vorwahl = null, string $sperre = '',
    ?array $alleNamen = null): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $t = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.' . $k)); };
    $quelle = $fehler !== null ? $fehler : ($vorwahl !== null ? $vorwahl : array());
    $weg = isset($quelle['weg']) && in_array($quelle['weg'], array('standort', 'hinzufuegen', 'ersetzen'), true) ? (string)$quelle['weg'] : 'standort';
    if ($sperre !== '' && $weg === 'standort') {
        $weg = 'hinzufuegen';
    }
    $name = isset($quelle['name']) ? (string)$quelle['name'] : '';
    $zielSite = isset($quelle['ziel_site']) ? (string)$quelle['ziel_site'] : '';
    $zielGeraet = isset($quelle['ziel_geraet']) ? (string)$quelle['ziel_geraet'] : '';

    $wege = '<div class="fm-code-wege" role="group" aria-label="' . $t('weg_label') . '">'
        . '<input type="hidden" id="fm-code-weg" name="weg" value="' . $esc($weg) . '">';
    foreach (array('standort' => 'neu', 'hinzufuegen' => 'hinzufuegen', 'ersetzen' => 'ersetzen') as $w => $k) {
        $gesperrt = $w === 'standort' && $sperre !== '';
        $wege .= '<button type="button" data-pop-segment="fm-code-weg" data-wert="' . $w . '" aria-pressed="' . ($w === $weg ? 'true' : 'false') . '"'
            . ($gesperrt ? ' disabled' : '') . '>'
            . '<strong>' . $t('weg_' . $k) . '</strong><span>' . ($gesperrt ? $esc($sperre) : $t('weg_' . $k . '_hinweis')) . '</span></button>';
    }
    $wege .= '</div>';

    $optStandorte = '<option value=""></option>';
    foreach ($standorte as $sid => $sname) {
        $optStandorte .= '<option value="' . $esc((string)$sid) . '"' . ((string)$sid === $zielSite ? ' selected' : '') . '>' . $esc((string)$sname) . '</option>';
    }
    $optGateways = '<option value=""></option>';
    foreach ($gateways as $sid => $liste) {
        $optGateways .= '<optgroup label="' . $esc(isset($standorte[$sid]) ? (string)$standorte[$sid] : (string)$sid) . '">';
        foreach ($liste as $g) {
            $optGateways .= '<option value="' . $esc((string)$g['id']) . '"' . ((string)$g['id'] === $zielGeraet ? ' selected' : '') . '>'
                . $esc((string)$g['name']) . '</option>';
        }
        $optGateways .= '</optgroup>';
    }
    $pflicht = ' ' . FM\Ui\Popup::pflicht();
    // Neuer Standort mit Passwort Tresor (Spec 2026-10-21-backup-tresor, 8):
    // mit $alleNamen (alle Standortnamen; ein bekannter Name ist ein
    // Ersatzcode ohne Tresor) folgen im selben Popup Masterpasswort und
    // Wiederherstellungscode, bevor der Code entsteht (vault-standort.js).
    $mitTresor = $alleNamen !== null;
    $tresorTeil = '';
    if ($mitTresor) {
        $tv = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_' . $k)); };
        $tresorTeil = '<input type="hidden" name="tresor" value="" data-np-tresor>'
            . '<input type="hidden" name="site_id" value="" data-np-site>'
            . '<div data-np-schritt="pw" hidden><p class="fm-pop-untertitel"><strong data-np-name></strong></p>'
            . '<div class="fm-banner fm-banner-info fm-pop-hinweis">' . $tv('weitergabe_kurz') . '</div>'
            . '<div class="fm-form-row">'
            . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_masterpasswort'), 'data-vault-pw', 'fm-np-pw', 'new-password',
                array('pflicht' => true, 'wuerfel' => true, 'kopieren' => true))
            . settings_vault_staerke()
            . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_masterpasswort_wdh'), 'data-vault-pw2', 'fm-np-pw2', 'new-password',
                array('pflicht' => true, 'platz' => 2, 'attr' => ' data-pop-sperre="fm-np-pw="'))
            . '</div></div>'
            . settings_vault_code_schritt('fm-np-wh');
    }
    $inhalt = '<form class="fm-pop-felder" method="post" action="settings.php" id="fm-code-neu-form">'
        . '<input type="hidden" name="aktion" value="standort_anlegen">'
        . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">'
        . '<div data-np-schritt="name">'
        . $wege
        . '<label class="fm-pop-feld-oben" data-pop-wenn="fm-code-weg=standort"><span>' . $t('name_label') . $pflicht . '</span>'
        . '<input type="text" name="name" maxlength="190" value="' . $esc($name) . '" data-pop-pflicht></label>'
        . '<label class="fm-pop-feld-oben" data-pop-wenn="fm-code-weg=hinzufuegen"><span>' . $t('ziel_standort_label') . $pflicht . '</span>'
        . '<select name="ziel_site" data-pop-pflicht>' . $optStandorte . '</select></label>'
        . '<label class="fm-pop-feld-oben" data-pop-wenn="fm-code-weg=ersetzen"><span>' . $t('ziel_gateway_label') . $pflicht . '</span>'
        . '<select name="ziel_geraet" data-pop-pflicht>' . $optGateways . '</select></label>'
        . '</div>' . $tresorTeil
        . '</form>' . "\n";
    $fuss = FM\Ui\Popup::fuss('<button type="submit" form="fm-code-neu-form" class="fm-btn" data-pop-absenden data-np-knopf>'
        . $t('erzeugen_knopf') . '</button>'
        . ($mitTresor ? '<button type="submit" form="fm-code-neu-form" class="fm-btn" data-np-fertig hidden disabled>' . $t('weiter_knopf') . '</button>' : ''));
    $overlay = '';
    if ($mitTresor) {
        $namenJson = json_encode(array_values(array_map('strval', $alleNamen)), JSON_UNESCAPED_UNICODE);
        $overlay = ' data-np-namen="' . $esc($namenJson === false ? '[]' : $namenJson) . '" data-csrf="' . $esc($csrf) . '"';
        foreach (array('erzeugen' => 'einstellungen.standort.erzeugen_knopf', 'weiter' => 'einstellungen.standort.weiter_knopf',
                       'ok' => 'einstellungen.vault_wh_ok_standort', 'arbeitet' => 'einstellungen.vault_arbeitet',
                       'fehler' => 'einstellungen.banner.tresor_ungueltig',
                       'pw-leer' => 'einstellungen.vault_pw_leer', 'pw-ungleich' => 'einstellungen.vault_pw_ungleich',
                       'pw-schwach' => 'einstellungen.vault_pw_schwach', 'pw-pruefung-fehlt' => 'einstellungen.vault_pw_pruefung_fehlt',
                       'staerke-stark' => 'einstellungen.vault_staerke_stark', 'staerke-schwach' => 'einstellungen.vault_staerke_schwach') as $a => $k) {
            $overlay .= ' data-l-' . $a . '="' . $esc($a === 'ok' ? FM\Lang::t($k, '%s') : FM\Lang::t($k)) . '"';
        }
    }
    $karte = FM\Ui\Popup::karte('fm-code-neu-modal', FM\Lang::t('einstellungen.standort.neu_titel'), $inhalt, $fuss, array(
        'breite' => 'klein',
        'klasse' => 'fm-pop-kleinform',
        'meldung' => FM\Ui\Popup::meldung(' id="fm-code-neu-fehler"', 'danger', $fehler !== null ? (string)$fehler['fehler'] : ''),
        'offen' => $fehler !== null || $vorwahl !== null,
        'overlayAttr' => $overlay,
    ));
    // Feste Hoehe wie bei Popup::formularKlein(): drei Wege plus ein Feld
    // (470 px) plus eine zweizeilige Meldung oben (70 px) - so lang sind
    // Lizenzgrenze und fehlender Name. Mit 470 bekam die Karte bei der
    // Gateway-Grenze eine Bildlaufleiste (gemessen 540/470, 2026-10-19).
    return str_replace('fm-pop-kleinform" role="dialog" aria-modal="true">',
        'fm-pop-kleinform" role="dialog" aria-modal="true" style="height: 540px">', $karte);
}

/**
 * Ergebnis zu "Neuer Bereitstellungscode" (Variante "Mit Ergebnis im
 * Popup"): offen, mit Code, Kopierknopf und Ablauf. Der Code steht danach
 * auch in der Tabelle der aktiven Codes. $e: code, optional name, expires
 * und hinweis (etwa "Name schon vergeben", als sichtbare Meldung oben).
 */
function settings_code_ergebnis_popup(array $e): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $name = isset($e['name']) ? (string)$e['name'] : '';
    $ok = $name !== '' ? FM\Lang::t('einstellungen.standort.code_erzeugt', $name) : FM\Lang::t('einstellungen.standort.code_erzeugt_ohne_name');
    // Weg des Codes (mehrere Gateways je Standort): weiteres Gateway oder Ersatz.
    if ($name !== '' && isset($e['weg']) && ($e['weg'] === 'hinzufuegen' || $e['weg'] === 'ersetzen')) {
        $ok = FM\Lang::t('einstellungen.standort.code_erzeugt_' . $e['weg'], $name);
    }
    $meta = !empty($e['expires'])
        ? $esc(FM\Lang::t('einstellungen.standort.spalte_laeuft_ab')) . ': ' . FM\Ui\Layout::zeit((int)$e['expires'])
            . ' · ' . $esc(FM\Lang::t('einstellungen.standort.einmal_verwendbar'))
        : $esc(FM\Lang::t('einstellungen.standort.einmal_verwendbar'));
    $inhalt = '<p class="fm-code-ergebnis-ok">' . FM\Ui\Layout::iconCheck() . $esc($ok) . '</p>' . "\n"
        . '<div class="fm-code-ergebnis">'
        . '<pre class="fm-code" id="fm-deploy-code">' . $esc((string)$e['code']) . '</pre>'
        . '<div class="fm-code-ergebnis-meta"><span>' . $meta . '</span>' . settings_kopieren_knopf('fm-deploy-code') . '</div>'
        . '</div>' . "\n";
    $hinweis = isset($e['hinweis']) ? (string)$e['hinweis'] : '';
    return FM\Ui\Popup::karte('fm-code-ergebnis-modal', FM\Lang::t('einstellungen.standort.neu_titel'), $inhalt,
        FM\Ui\Popup::fuss('<button type="button" class="fm-btn" data-modal-schliessen>' . $esc(FM\Lang::t('einstellungen.standort.fertig')) . '</button>'),
        array('breite' => 'klein', 'offen' => true, 'meldung' => FM\Ui\Popup::meldung(' id="fm-code-ergebnis-hinweis"', 'warn', $hinweis)));
}

/**
 * Popup "Neuer Nutzer" (Variante Reiter wie "Nutzer bearbeiten"): Konto,
 * Rolle, Passwort in EINEM Formular, ohne Status (ein neuer Nutzer ist
 * aktiv). Die Rollenfelder tragen den Praefix fm-na- und laufen ueber
 * standortRollenFeldEinrichten() (fm.js) wie die des Bearbeiten-Popups.
 * $fehler (art nutzer_neu_fehler): Eingaben und Meldung nach einem
 * gescheiterten Anlegen, das Popup geht damit wieder auf.
 *
 * @param array<string,string> $rollenAuswahl Wert => Anzeigename
 */
function settings_nutzer_neu_popup(string $csrf, array $rollenAuswahl, ?array $fehler): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $w = function (string $k) use ($fehler): string { return $fehler !== null && isset($fehler[$k]) ? (string)$fehler[$k] : ''; };
    $rolleWahl = isset($rollenAuswahl[$w('rolle')]) ? $w('rolle') : (string)array_key_first($rollenAuswahl);

    $konto = FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.name'),
        '<input type="text" name="name" id="fm-na-name" value="' . $esc($w('name')) . '">');
    $konto .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.email'),
        '<input type="email" name="email" id="fm-na-email" value="' . $esc($w('email')) . '" required data-pop-pflicht>', array('pflicht' => true));

    $rolle = '';
    if (count($rollenAuswahl) > 2) {
        $rolle .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.nutzer.rolle_modus_label'),
            FM\Ui\Popup::segment('fm-na-rolle-modus', array(
                'global' => array(FM\Lang::t('einstellungen.nutzer.rolle_modus_global'), FM\Ui\Popup::icon('rolle')),
                'pro_standort' => array(FM\Lang::t('einstellungen.nutzer.rolle_modus_pro_standort'), FM\Ui\Popup::icon('pin')),
            ), $w('rolle_modus') === 'pro_standort' ? 'pro_standort' : 'global', ' name="rolle_modus"'), array('tag' => 'div'));
    }
    $optionen = '';
    foreach ($rollenAuswahl as $rWert => $rLabel) {
        $optionen .= '<option value="' . $esc((string)$rWert) . '"' . ((string)$rWert === $rolleWahl ? ' selected' : '') . '>' . $esc($rLabel) . '</option>' . "\n";
    }
    $rolle .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.rolle'),
        '<select name="rolle" id="fm-na-rolle">' . "\n" . $optionen . '</select>'
        . '<input type="hidden" name="rolle" id="fm-na-rolle-versteckt" value="' . $esc($rolleWahl) . '" disabled>',
        array('attr' => ' id="fm-na-rolle-zeile"', 'pflicht' => true));
    if (count($rollenAuswahl) > 2) {
        $rolle .= '<div id="fm-na-standort-rollen" class="fm-standort-rollen-box" hidden>' . "\n"
            . '<div id="fm-na-standort-zeilen"></div>' . "\n"
            . '<label class="fm-form-label"><span class="fm-form-label-text fm-nb-standort-zeile-label">' . FM\Ui\Popup::icon('pin')
            . $esc(FM\Lang::t('einstellungen.nutzer.standort_hinzufuegen_label')) . '</span>'
            . '<span class="fm-form-control fm-nb-standort-suche-feld">'
            . '<input type="text" id="fm-na-standort-suche" autocomplete="off" data-weitere="' . $esc(FM\Lang::t('einstellungen.nutzer.standort_weitere')) . '" placeholder="'
            . $esc(FM\Lang::t('einstellungen.nutzer.standort_hinzufuegen_platzhalter')) . '">'
            . '<div id="fm-na-standort-vorschlaege" class="fm-nb-standort-vorschlaege" hidden></div>'
            . '</span></label>' . "\n" . '</div>' . "\n";
    }

    $pw = FM\Ui\Popup::zeile(FM\Lang::t('kopf.reiter_passwort'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
        . '<input type="password" name="passwort" id="fm-na-pw" autocomplete="new-password" required data-pop-pflicht placeholder="'
        . $esc(FM\Lang::t('kopf.passwort_mindestens', FM\Auth::MIN_LEN)) . '">'
        . '<span class="fm-status-icon" aria-hidden="true"></span></span>'
        . FM\Ui\Popup::passwortKnoepfe('fm-na-pw', 'fm-na-pw-wdh') . '</span>', array('pflicht' => true));
    $pw .= FM\Ui\Popup::zeile(FM\Lang::t('kopf.passwort_wiederholen'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
        . '<input type="password" name="passwort_wdh" id="fm-na-pw-wdh" autocomplete="new-password" required data-pop-pflicht>'
        . '<span class="fm-status-icon" aria-hidden="true"></span></span>' . FM\Ui\Popup::knopfPlatz(2) . '</span>', array('pflicht' => true));

    $inhalt = FM\Ui\Popup::reiter('na', array(
        'konto' => array(FM\Lang::t('einstellungen.nutzer.reiter_konto'), FM\Ui\Popup::icon('person')),
        'rolle' => array(FM\Lang::t('einstellungen.gemeinsam.rolle'), FM\Ui\Popup::icon('rolle')),
        'passwort' => array(FM\Lang::t('kopf.reiter_passwort'), FM\Ui\Popup::icon('schluessel')),
    ));
    $inhalt .= '<form id="fm-na-form" method="post" action="settings.php" class="fm-form-row">' . "\n"
        . '<input type="hidden" name="aktion" value="nutzer_anlegen">' . "\n"
        . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">' . "\n"
        . FM\Ui\Popup::reiterInhalt('na', 'konto', $konto, true)
        . FM\Ui\Popup::reiterInhalt('na', 'rolle', $rolle, false)
        . FM\Ui\Popup::reiterInhalt('na', 'passwort', $pw, false)
        // Staerke-/Uebereinstimmungsanzeige; ein neuer Nutzer hat keinen
        // Bestand, ein leeres Feld gilt deshalb nicht als "unveraendert".
        . FM\Ui\Layout::passwortPruefungSkript('fm-na-pw', 'fm-na-pw-wdh', FM\Auth::MIN_LEN, false)
        . '</form>' . "\n";
    $fuss = FM\Ui\Popup::fuss('<button type="submit" form="fm-na-form" class="fm-btn" data-pop-absenden>'
        . FM\Ui\Layout::iconPlus() . $esc(FM\Lang::t('einstellungen.nutzer.anlegen_knopf')) . '</button>');
    // Standort-Zuweisungen eines gescheiterten Anlegens baut fm.js aus
    // data-standort-rollen wieder auf.
    $sr = $fehler !== null && isset($fehler['standort_rollen']) && is_array($fehler['standort_rollen']) ? $fehler['standort_rollen'] : array();
    return FM\Ui\Popup::karte('fm-nutzer-neu-modal', FM\Lang::t('einstellungen.nutzer.neu_titel'), $inhalt, $fuss, array(
        'offen' => $fehler !== null,
        'overlayAttr' => ' data-standort-rollen="' . $esc((string)json_encode((object)$sr)) . '"',
        'meldung' => FM\Ui\Popup::meldung(' id="fm-na-fehler"', 'danger', $w('fehler')),
    ));
}

/**
 * Kleiner Knopf, der den Text des Elements mit der uebergebenen ID in die
 * Zwischenablage kopiert (initCopyButtons() in fm.js). Reine Ausgabe, keine
 * eigene Logik - dieselbe Interaktion wie in tools/free-issuer, hier als
 * wiederverwendbarer Baustein statt inline HTML an jeder Aufrufstelle.
 */
function settings_kopieren_knopf(string $zielId, string $attr = 'data-copy-target'): string
{
    $titel = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.kopieren'));
    $aria  = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.kopieren_aria'));
    return '<button type="button" class="fm-btn-icon" ' . $attr . '="' . FM\Ui\Layout::esc($zielId) . '" '
        . 'title="' . $titel . '" aria-label="' . $aria . '">'
        . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<rect x="9" y="9" width="13" height="13" rx="2"></rect>'
        . '<path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>'
        . '</svg></button>' . "\n";
}

/**
 * Dekodiert fm_partner.ca_cert - eine Stelle statt der drei bisherigen
 * Kopien (Reiter Nutzer, fuer die Stufe/Rollenauswahl; Reiter Lizenz, fuer
 * die volle Anzeige; Reiter Standort Management, fuer die Standortzahl).
 * Liefert null bei fehlendem/kaputtem Zertifikat - reine Anzeige, kein
 * Sicherheitsentscheid (der laeuft ausschliesslich ueber FM\Lizenz, siehe
 * dortigen Klassenkommentar), deshalb genuegt "null" als Fehlerfall statt
 * einer Ausnahme.
 */
function settings_partner_ca_payload(array $partner): ?array
{
    if (empty($partner['ca_cert'])) {
        return null;
    }
    try {
        return FM\Cert::decode((string)$partner['ca_cert']);
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * CSS-Klasse fuer das Stufen-Abzeichen im Reiter "Lizenz" - dieselbe
 * Weissliste wie fm-pki (_need_tier: free|silver|gold|enterprise). Eine
 * unbekannte oder fehlende Stufe bekommt dieselbe neutrale Klasse wie
 * "Free": reine Anzeige, keine Berechtigungspruefung, deshalb kein
 * Abbruch noetig, aber trotzdem keine ausgezeichnete Farbe fuer etwas
 * Unbekanntes.
 */
function settings_lizenz_stufe_badge_klasse(string $stufe): string
{
    switch ($stufe) {
        case 'silver':
            return 'fm-badge-tier-silver';
        case 'gold':
            return 'fm-badge-tier-gold';
        case 'enterprise':
            return 'fm-badge-tier-enterprise';
        case 'free':
        default:
            return 'fm-badge-tier-free';
    }
}

/**
 * Passwortzeile der Tresor-Popups (Popup-Redesign): Feld mit Statussymbol,
 * optional Wuerfel (Zufallspasswort), Auge und Kopieren direkt im Feld.
 * Die Felder tragen bewusst KEIN name-Attribut - das Passwort verlaesst den
 * Browser nie. $o: wuerfel, auge, kopieren (bool), pflicht (bool), attr
 * (roh, an der Zeile), feldAttr (roh, am Eingabefeld), platz (int: so
 * viele unsichtbare Knopf-Platzhalter, damit das Feld so lang wird wie
 * ein Feld mit Knoepfen darueber).
 */
function settings_vault_pw_feld(string $label, string $dataAttr, string $id, string $auto, array $o = array()): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $feld = '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
        . '<input type="password" id="' . $esc($id) . '" ' . $dataAttr . ' autocomplete="' . $esc($auto) . '"'
        . (empty($o['pflicht']) ? '' : ' data-pop-pflicht') . (isset($o['feldAttr']) ? $o['feldAttr'] : '') . '>'
        . '<span class="fm-status-icon" aria-hidden="true"></span></span>';
    if (!empty($o['auge'])) {
        $feld .= '<button type="button" class="fm-btn-icon" data-pop-auge="' . $esc($id) . '" title="' . $esc(FM\Lang::t('site.vault_anzeigen'))
            . '" aria-label="' . $esc(FM\Lang::t('site.vault_anzeigen')) . '">' . FM\Ui\Layout::iconEye() . '</button>';
    }
    if (!empty($o['wuerfel'])) {
        $feld .= '<button type="button" class="fm-btn-icon" data-vault-vorschlag title="' . $esc(FM\Lang::t('einstellungen.vault_vorschlag'))
            . '" aria-label="' . $esc(FM\Lang::t('einstellungen.vault_vorschlag')) . '">' . FM\Ui\Popup::icon('wuerfel') . '</button>';
    }
    if (!empty($o['kopieren'])) {
        $feld .= trim(settings_kopieren_knopf('', 'data-vault-kopieren'));
    }
    $feld .= FM\Ui\Popup::knopfPlatz(isset($o['platz']) ? (int)$o['platz'] : 0) . '</span>';
    return FM\Ui\Popup::zeile($label, $feld, array('pflicht' => !empty($o['pflicht']), 'attr' => isset($o['attr']) ? $o['attr'] : ''));
}

/** Staerkebalken unter einem Passwortfeld (vault-einrichten.js fuellt ihn). */
function settings_vault_staerke(): string
{
    return '<p class="fm-form-help fm-pop-wert fm-staerke" data-vault-staerke data-stufe="leer">'
        . '<span class="fm-staerke-spur"><i data-vault-staerke-balken></i></span><span data-vault-staerke-text></span></p>' . "\n";
}

/**
 * Bibliotheken der Tresor-Popups: Staerkepruefung,
 * Wortliste, Kryptografie, QR-Code und Notfallblatt (vault-wh.js). Die
 * Popup-Skripte selbst binden sich danach mit data-fm-neu-binden.
 */
function settings_vault_bibliotheken(): void
{
    // async fuer die Staerkepruefung (2,6 MB) und den QR-Code: beide werden
    // erst beim Tippen bzw. Drucken aufgerufen, nicht beim Laden - der
    // Seitenaufbau wartete sonst auf jedem Reiter auf sie (Serveroptimierung
    // M22). Fehlt FMZxcvbn noch, lehnt staerke() fail-closed ab ('fehlt').
    $async = array('vault-zxcvbn.js' => true, 'qrcode-generator-1.4.4.js' => true);
    foreach (array('vault-zxcvbn.js', 'vault-wortliste.js', 'vault-krypto.js', 'qrcode-generator-1.4.4.js', 'vault-wh.js') as $js) {
        echo '<script' . (isset($async[$js]) ? ' async' : '') . ' src="assets/' . $js . '?v=' . FM\Ui\Layout::assetVersion($js) . '"></script>' . "\n";
    }
}

/**
 * Schritt "Wiederherstellungscode" (Spec 2026-10-21-backup-tresor, 6) in
 * einem Tresor-Popup: Code, Kopieren, Notfallblatt drucken, Haken. Erst mit
 * dem Haken wird der Fussknopf frei (vault-wh.js). $praefix macht die IDs
 * je Popup eindeutig.
 */
function settings_vault_code_schritt(string $praefix): string
{
    $t = function (string $k): string {
        return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_wh_' . $k));
    };
    return '<div data-wh-schritt hidden>'
        . '<p class="fm-code-ergebnis-ok">' . FM\Ui\Layout::iconCheck() . '<span data-wh-ok></span></p>'
        . '<p class="fm-pop-untertitel">' . $t('code_label') . '</p>'
        . '<div class="fm-code-ergebnis"><pre class="fm-code" id="' . FM\Ui\Layout::esc($praefix) . '-code" data-wh-code></pre>'
        . '<div class="fm-code-ergebnis-meta"><span>' . $t('meta') . '</span>' . settings_kopieren_knopf($praefix . '-code') . '</div></div>'
        . '<div class="fm-form-row"><button type="button" class="fm-btn fm-btn-sekundaer" data-wh-drucken>' . $t('drucken') . '</button></div>'
        . '<div class="fm-wh-haken"><label class="fm-switch"><input type="checkbox" data-wh-haken>'
        . '<span class="fm-switch-track"></span></label><span class="fm-switch-label">' . $t('haken') . '</span></div>'
        . '</div>' . "\n";
}

/**
 * Vorlage des Notfallblatts, einmal je Seite (Reiter Standorte). vault-wh.js fuellt Standort,
 * Datum, Code und QR-Code und druckt nur dieses Blatt; der Code geht nie an
 * den Server.
 */
function settings_vault_notfallblatt(string $partnerName): string
{
    $t = function (string $k, ...$a): string {
        return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_nb_' . $k, ...$a));
    };
    $weg = FM\Lang::t('nav.einstellungen') . ' → ' . FM\Lang::t('einstellungen.reiter.standort') . ' → '
        . FM\Lang::t('einstellungen.vault_verwalten') . ' → ' . FM\Lang::t('einstellungen.vault_wh_vergessen');
    return '<template id="fm-notfallblatt-vorlage" data-partner="' . FM\Ui\Layout::esc($partnerName) . '"'
        . ' data-l-erstellt="' . $t('erstellt', '%s') . '">'
        . '<div class="fm-notfallblatt"><div class="fm-nb-kopf"><strong>SmartFleet</strong><span>' . $t('titel') . '</span></div>'
        . '<h3 data-nb-ort></h3><p class="fm-nb-meta" data-nb-meta></p>'
        . '<div class="fm-nb-code"><div><p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_wh_code_label')) . '</p><pre data-nb-code></pre></div>'
        . '<div class="fm-nb-qr" data-nb-qr></div></div>'
        . '<p>' . $t('text') . '</p>'
        . '<ul><li>' . $t('aufbewahren') . '</li><li>' . $t('einloesen', $weg) . '</li><li>' . $t('neu') . '</li></ul>'
        . '<p class="fm-nb-fuss">' . $t('fuss') . '</p></div></template>' . "\n";
}

/**
 * Popup "Tresor einrichten" (Reiter "Standort Management", nur Inhaber mit
 * Lizenz). Reines Geruest: die Logik steht in assets/vault-einrichten.js,
 * die Staerkepruefung in assets/vault-zxcvbn.js (lokal gebuendelt). Die
 * Passwortfelder tragen bewusst KEIN name-Attribut - das Formular wird nie
 * abgeschickt, das Passwort verlaesst den Browser nicht. Beschriftungen
 * kommen als data-l-*-Attribute.
 */
function settings_tresor_einrichten_popup(string $csrf, bool $voll = true): void
{
    $t = function (string $k): string {
        return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_' . $k));
    };
    $attr = '';
    foreach (array('pw-leer' => 'pw_leer', 'pw-ungleich' => 'pw_ungleich', 'pw-schwach' => 'pw_schwach',
                   'pw-pruefung-fehlt' => 'pw_pruefung_fehlt', 'arbeitet' => 'arbeitet',
                   'eingerichtet' => 'eingerichtet', 'fehlgeschlagen' => 'einrichten_fehlgeschlagen',
                   'staerke-stark' => 'staerke_stark', 'staerke-schwach' => 'staerke_schwach',
                   'wh-ok' => 'wh_ok_eingerichtet', 'wh-fehler' => 'wh_fehler') as $a => $k) {
        $attr .= ' data-l-' . $a . '="' . $t($k) . '"';
    }
    // Popup-Redesign (Variante "Mit Weitergabe-Zeile"): eine Zeile zur
    // Weitergabe, Masterpasswort mit Wuerfel und Kopieren im Feld, Staerke
    // darunter, Wiederholen gesperrt bis das Masterpasswort gefuellt ist.
    // Feste Hoehe statt Meldungsreserve; Einrichten im Fuss.
    // Lizenz ohne 'tresor' (S1, Wahl 2026-10-20): derselbe Tresor, nur fuer
    // Projektdateien, ohne eigene Hinweiszeile (Nutzerwunsch 2026-10-21:
    // weniger Hinweise, das erklaert das Handbuch). $voll bleibt fuer die
    // Aufrufer gleich.
    // Nach dem Einrichten folgt im selben Popup der Schritt
    // "Wiederherstellungscode" (Spec 2026-10-21-backup-tresor, 6); "Fertig"
    // erst mit dem Haken.
    $inhalt = '<p class="fm-pop-untertitel"><strong data-vault-standort-name></strong></p>' . "\n"
        . '<div data-ve-eingabe>'
        . '<div class="fm-banner fm-banner-info fm-pop-hinweis">' . $t('weitergabe_kurz') . '</div>' . "\n"
        . '<form id="fm-ve-form" class="fm-form-row" autocomplete="off">' . "\n"
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_masterpasswort'), 'data-vault-pw', 'fm-ve-pw', 'new-password',
            array('pflicht' => true, 'wuerfel' => true, 'kopieren' => true))
        . settings_vault_staerke()
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_masterpasswort_wdh'), 'data-vault-pw2', 'fm-ve-pw2', 'new-password',
            array('pflicht' => true, 'platz' => 2, 'attr' => ' data-pop-sperre="fm-ve-pw="'))
        . '</form></div>' . "\n"
        . settings_vault_code_schritt('fm-ve-wh');
    echo FM\Ui\Popup::karte('fm-vault-einrichten', FM\Lang::t('einstellungen.vault_einrichten'), $inhalt,
        FM\Ui\Popup::fuss('<button type="submit" form="fm-ve-form" class="fm-btn" data-pop-absenden data-vault-senden>' . $t('einrichten') . '</button>'
            . '<button type="button" class="fm-btn" data-wh-fertig hidden disabled>' . $t('wh_fertig') . '</button>'),
        array(
            'overlayAttr' => ' data-csrf="' . FM\Ui\Layout::esc($csrf) . '"' . $attr,
            'meldung' => FM\Ui\Popup::meldung(' data-vault-status', 'info'),
        ));
    // data-fm-neu-binden: vault-einrichten.js bindet sich beim Laden an das
    // Popup und laeuft nach einem Tausch von <main> erneut (fm.js,
    // seiteAusHtml()); die Bibliotheken davor bleiben geladen.
    settings_vault_bibliotheken();
    echo '<script src="assets/vault-einrichten.js?v=' . FM\Ui\Layout::assetVersion('vault-einrichten.js') . '" data-fm-neu-binden></script>' . "\n";
}

/**
 * Popup "Tresor verwalten" (Reiter "Standort Management", nur Inhaber mit
 * Lizenz): Masterpasswort neu setzen und Tresor loeschen - ausschliesslich
 * hier, nicht mehr im Standort. Reines Geruest; die Logik steht in
 * assets/vault-verwalten.js. Die Passwortfelder tragen kein name-Attribut,
 * das Formular wird nie abgeschickt.
 */
function settings_tresor_verwalten_popup(string $csrf, bool $voll = true): void
{
    $t = function (string $k): string {
        return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_' . $k));
    };
    $attr = '';
    foreach (array('pw-leer' => 'pw_leer', 'pw-ungleich' => 'pw_ungleich', 'pw-schwach' => 'pw_schwach',
                   'pw-pruefung-fehlt' => 'pw_pruefung_fehlt', 'arbeitet' => 'verwalten_arbeitet',
                   'pw-geaendert' => 'pw_geaendert', 'pw-falsch' => 'pw_falsch',
                   'manipuliert' => 'manipuliert', 'fehler' => 'verwalten_fehler',
                   'frage' => 'loeschen_frage', 'angefordert' => 'anfordern_erledigt',
                   'staerke-stark' => 'staerke_stark', 'staerke-schwach' => 'staerke_schwach') as $a => $k) {
        $attr .= ' data-l-' . $a . '="' . $t($k) . '"';
    }
    // Popup-Redesign (Variante Reiter): "Masterpasswort" aendert das
    // Passwort (Fussknopf nur dort), "Wartung" zeigt den Stand, Neu
    // anfordern und in der Gefahrenzone das Loeschen. Hilfetexte entfallen.
    $vv = FM\Ui\Popup::reiter('vv', array(
        'masterpasswort' => array(FM\Lang::t('einstellungen.vault_masterpasswort'), FM\Ui\Popup::icon('schluessel')),
        'wartung' => array(FM\Lang::t('einstellungen.vault_reiter_wartung'), FM\Ui\Popup::icon('sync')),
    ));
    $pwTeil = '<form id="fm-vv-form" class="fm-form-row" autocomplete="off" data-vault-pw-form>' . "\n"
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_pw_alt'), '<span class="fm-pop-kombi"><input type="password" id="fm-vv-alt" data-vault-alt'
            . ' autocomplete="new-password" data-pop-pflicht>'
            . '<button type="button" class="fm-btn-icon" data-pop-auge="fm-vv-alt" title="' . FM\Ui\Layout::esc(FM\Lang::t('site.vault_anzeigen'))
            . '" aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('site.vault_anzeigen')) . '">' . FM\Ui\Layout::iconEye() . '</button></span>',
            array('pflicht' => true))
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_pw_neu'), 'data-vault-pw', 'fm-vv-pw', 'new-password',
            array('pflicht' => true, 'wuerfel' => true, 'kopieren' => true, 'attr' => ' data-pop-sperre="fm-vv-alt="'))
        . settings_vault_staerke()
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_pw_neu_wdh'), 'data-vault-pw2', 'fm-vv-pw2', 'new-password',
            array('pflicht' => true, 'platz' => 2, 'attr' => ' data-pop-sperre="fm-vv-pw="'))
        . '</form>' . "\n"
        // Wiederherstellung mit dem Code (Spec 2026-10-21-backup-tresor, 6).
        . '<p class="fm-form-help"><a href="#" role="button" class="fm-link-knopf" data-vault-vergessen>' . $t('wh_vergessen') . '</a></p>' . "\n";
    // Ohne Lizenzfunktion 'tresor' keine Eintraege: weder Stand noch Neu
    // anfordern, nur das Loeschen bleibt.
    $wartung = ($voll ? '<div class="fm-form-row">'
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_stand'), FM\Ui\Popup::wertliste(array(
            array(FM\Lang::t('einstellungen.vault_stand_eintraege'), '<span data-vv-wert="eintraege"></span>'),
            array(FM\Lang::t('einstellungen.vault_stand_zuletzt'), '<span data-vv-wert="zuletzt"></span>'),
        )), array('tag' => 'div', 'oben' => true))
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_anfordern_label'),
            '<button type="button" class="fm-btn fm-btn-sekundaer" data-vault-anfordern>' . FM\Ui\Popup::icon('sync')
            . $t('anfordern_kurz') . '</button>', array('tag' => 'div'))
        . '</div>' . "\n"
        : '')
        . '<div class="fm-form-row">' . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_wh_code_label'),
            '<button type="button" class="fm-btn fm-btn-sekundaer" data-vault-wh-neu>' . FM\Ui\Popup::icon('sync')
            . $t('wh_neu_knopf') . '</button>', array('tag' => 'div')) . '</div>' . "\n"
        . FM\Ui\Popup::gefahrenzone(FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_passwort_tresor'),
            '<button type="button" class="fm-btn fm-btn-danger" data-vault-loeschen-frage>' . FM\Ui\Layout::iconTrash()
            . $t('loeschen_knopf') . '</button>', array('tag' => 'div')));
    $inhalt = '<p class="fm-pop-untertitel"><strong data-vault-standort-name></strong></p>' . "\n" . $vv
        . FM\Ui\Popup::reiterInhalt('vv', 'masterpasswort', $pwTeil, true)
        . FM\Ui\Popup::reiterInhalt('vv', 'wartung', $wartung, false);
    $fuss = '<div class="fm-modal-speichern-zeile" data-pop-nur-reiter="vv:masterpasswort">'
        . '<button type="submit" form="fm-vv-form" class="fm-btn" data-pop-absenden data-vault-senden>' . $t('pw_neu_speichern') . '</button></div>' . "\n";
    echo FM\Ui\Popup::karte('fm-vault-verwalten', FM\Lang::t('einstellungen.vault_verwalten'), $inhalt, $fuss, array(
        'overlayAttr' => ' data-csrf="' . FM\Ui\Layout::esc($csrf) . '"' . $attr,
        'meldung' => FM\Ui\Popup::meldung(' data-vault-status', 'info'),
    ));

    // Loeschabfrage (Vorlage E) mit Namenspruefung: der Standortname muss
    // eingetippt werden, bevor der Tresor mit allen Eintraegen verschwindet.
    echo FM\Ui\Popup::loeschabfrage('fm-vault-loeschen-modal', array(
        'titel' => FM\Lang::t('einstellungen.vault_loeschen_titel'),
        'frage' => FM\Lang::t('loeschen.frage_tresor'),
        'folgen' => array('eintraege' => FM\Lang::t('loeschen.folge_eintraege'),
                          'projekt' => FM\Lang::t('loeschen.folge_projekt_versiegelt'),
                          'eigene' => FM\Lang::t('loeschen.folge_projekt_eigene'),
                          'backups' => FM\Lang::t('loeschen.folge_backups_versiegelt')),
        'name' => true,
        'knopf' => FM\Lang::t('einstellungen.vault_loeschen_bestaetigen'),
        'knopfAttr' => ' data-vault-loeschen-ja',
    ));
    settings_tresor_wh_popup($csrf);
    echo '<script src="assets/vault-verwalten.js?v=' . FM\Ui\Layout::assetVersion('vault-verwalten.js') . '" data-fm-neu-binden></script>' . "\n";
}

/**
 * Popup "Passwort Tresor wiederherstellen" bzw. "Neuer
 * Wiederherstellungscode" (Spec 2026-10-21-backup-tresor, 6), geoeffnet aus
 * "Passwort Tresor verwalten". data-modus am Overlay: 'wiederherstellen'
 * (Code und neues Masterpasswort) oder 'neu' (Masterpasswort). Danach der
 * Schritt mit dem neuen Code. Logik in assets/vault-verwalten.js; kein Feld
 * traegt ein name-Attribut.
 */
function settings_tresor_wh_popup(string $csrf): void
{
    $t = function (string $k): string {
        return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_' . $k));
    };
    $attr = ' data-csrf="' . FM\Ui\Layout::esc($csrf) . '"';
    foreach (array('titel-wiederherstellen' => 'wh_wiederherstellen_titel', 'titel-neu' => 'wh_neu_titel',
                   'knopf-wiederherstellen' => 'wh_wiederherstellen_knopf', 'knopf-neu' => 'wh_erzeugen_knopf',
                   'ok-wiederherstellen' => 'wh_ok_wiederhergestellt', 'ok-neu' => 'wh_ok_neu',
                   'falsch' => 'wh_falsch', 'kein-code' => 'wh_kein_code', 'fehler' => 'wh_fehler',
                   'pw-falsch' => 'pw_falsch', 'pw-leer' => 'pw_leer', 'pw-ungleich' => 'pw_ungleich', 'pw-schwach' => 'pw_schwach',
                   'pw-pruefung-fehlt' => 'pw_pruefung_fehlt', 'manipuliert' => 'manipuliert', 'arbeitet' => 'verwalten_arbeitet',
                   'staerke-stark' => 'staerke_stark', 'staerke-schwach' => 'staerke_schwach') as $a => $k) {
        $attr .= ' data-l-' . $a . '="' . $t($k) . '"';
    }
    $auge = FM\Ui\Layout::esc(FM\Lang::t('site.vault_anzeigen'));
    $inhalt = '<p class="fm-pop-untertitel"><strong data-vault-standort-name></strong></p>' . "\n"
        . '<div data-vw-eingabe><form id="fm-vw-form" class="fm-form-row" autocomplete="off">' . "\n"
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_wh_code_label'),
            '<input type="text" id="fm-vw-code" class="fm-wh-eingabe" autocomplete="off" autocapitalize="characters" spellcheck="false"'
            . ' placeholder="XXXXX-XXXXX-XXXXX-XXXXX-XXXXX" data-vw-code data-pop-pflicht>',
            array('pflicht' => true, 'attr' => ' data-vw-nur="wiederherstellen"'))
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_masterpasswort'), '<span class="fm-pop-kombi"><input type="password" id="fm-vw-alt" data-vw-alt'
            . ' autocomplete="new-password" data-pop-pflicht>'
            . '<button type="button" class="fm-btn-icon" data-pop-auge="fm-vw-alt" title="' . $auge . '" aria-label="' . $auge . '">'
            . FM\Ui\Layout::iconEye() . '</button></span>', array('pflicht' => true, 'attr' => ' data-vw-nur="neu"'))
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_pw_neu'), 'data-vault-pw', 'fm-vw-pw', 'new-password',
            array('pflicht' => true, 'wuerfel' => true, 'kopieren' => true, 'attr' => ' data-vw-nur="wiederherstellen"'))
        . str_replace('<p class="fm-form-help fm-pop-wert fm-staerke"', '<p data-vw-nur="wiederherstellen" class="fm-form-help fm-pop-wert fm-staerke"', settings_vault_staerke())
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_pw_neu_wdh'), 'data-vault-pw2', 'fm-vw-pw2', 'new-password',
            array('pflicht' => true, 'platz' => 2, 'attr' => ' data-vw-nur="wiederherstellen" data-pop-sperre="fm-vw-pw="'))
        . '</form></div>' . "\n"
        . settings_vault_code_schritt('fm-vw-wh');
    echo FM\Ui\Popup::karte('fm-vault-wh', '', $inhalt,
        FM\Ui\Popup::fuss('<button type="submit" form="fm-vw-form" class="fm-btn" data-pop-absenden data-vw-senden></button>'
            . '<button type="button" class="fm-btn" data-wh-fertig hidden disabled>' . $t('wh_fertig') . '</button>'),
        array(
            'titelAttr' => ' data-vw-titel',
            'overlayAttr' => $attr,
            'meldung' => FM\Ui\Popup::meldung(' data-vw-status', 'info'),
        ));
}

/**
 * $tab waehlt den beim Laden aktiven Reiter - eine unbekannte Angabe faellt
 * auf 'standort' zurueck (SETTINGS_REITER ist die Weissliste). Reviewbefund
 * 5: der Reiter war frueher fest auf 'standort' verdrahtet - nach dem Start
 * der TOTP-Einrichtung (Reiter 'nutzer') landete das QR-Code-Formular in
 * einem unsichtbaren Tabpanel (assets/fm.css: nur .fm-tabpanel-active ist
 * sichtbar). Der Aufrufer (HTTP-Hauptteil) waehlt den Reiter passend zur
 * ausgefuehrten Aktion.
 */
function settings_seite_rendern(
    array $user,
    array $nutzerListe,
    array $mailCfg,
    array $standorte,
    array $partner,
    string $msg,
    string $csrf,
    ?array $einmalig,
    bool $notzugangAktiv = false,
    string $tab = 'standort',
    array $offeneCodes = array(),
    bool $mailGesperrt = false,
    ?array $bearbeitenOffen = null,
    ?array $kontoFlash = null,
    bool $remoteSupportAktiv = false,
    ?array $securityCfg = null,
    bool $securityGesperrt = false,
    string $aktivesZertifikat = '',
    array $standorteListe = array(),
    bool $tresorErlaubt = false,
    ?array $chartsAnzeige = null,
    // Fertiges Markup des Streifens "Neue Bausteindaten"
    // (FM\Ui\ElementBanner::html(), leer = kein Streifen).
    string $elementBanner = '',
    // FM\UpdatePlaner::uebersicht() fuer den Reiter "Updates" - null, wenn
    // der Nutzer kein Inhaber ist oder die Uebersicht scheiterte.
    ?array $updatesAnzeige = null,
    // Lizenzfunktion 'tresor'; ohne sie dient der Tresor nur den
    // Projektdateien (Hinweiszeile, Wartung ohne Stand und Neu anfordern).
    bool $tresorVoll = true,
    // Ursache zum Banner $msg (bisher nur bei 'versand', siehe
    // settings_msg_banner()).
    string $msgZusatz = ''
): void {
    echo FM\Ui\Layout::head(
        FM\Lang::t('einstellungen.titel'), 'settings', $user, '', array(), false,
        $kontoFlash, $remoteSupportAktiv, $securityCfg, false, $elementBanner
    );
    // Vorgabe, falls der Aufrufer (theoretisch) nichts mitgibt - "nichts
    // erlaubt" ist die sichere Seite, siehe FM\SecurityConfig::vorgabe().
    $securityCfgAnzeige = $securityCfg ?? array(
        'email_2fa_erlaubt' => false, 'totp_2fa_erlaubt' => false, 'zwei_faktor_erzwingen' => false,
    );

    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.titel')) . '</div>' . "\n";

    $banner = settings_msg_banner($msg, $msgZusatz);
    // Eine Stelle fuer Rueckmeldungen ueber der Reiterleiste (Entwurf
    // 2026-10-18, Punkt 7): das Ergebnis eines Seitenaufbaus steht hier, die
    // Reiter-Skripte legen ihre Meldungen per FMMeldungOben() dazu, fm.js
    // leert sie beim Reiterwechsel.
    echo '<div id="fm-meldung-oben" class="fm-meldung-oben">';
    if ($banner['text'] !== '') {
        echo '<div class="fm-banner ' . $banner['klasse'] . '">' . FM\Ui\Layout::esc($banner['text']) . '</div>';
    }
    echo '</div>' . "\n";

    // Einmalige Anzeige: Bereitstellungscode oder Wiederherstellungscodes.
    // Beides existiert nur genau hier, im Rueckgabewert der Aktion - ein
    // Neuladen der Seite kann es nicht wiederholen.
    if ($einmalig !== null && $einmalig['art'] === 'bereitstellungscode') {
        // Popup-Redesign 2026-09-30 (Variante "Mit Ergebnis im Popup"):
        // der Code erscheint im offenen Popup statt im Hinweis oben.
        echo settings_code_ergebnis_popup($einmalig);
    } elseif ($einmalig !== null && $einmalig['art'] === 'recovery') {
        echo '<div class="fm-banner fm-banner-info">' . "\n";
        echo '<p>' . FM\Lang::t('einstellungen.einmalig.recovery') . '</p>' . "\n";
        echo '<pre>' . FM\Ui\Layout::esc(implode("\n", $einmalig['codes'])) . '</pre>' . "\n";
        echo '</div>' . "\n";
    } elseif ($einmalig !== null && $einmalig['art'] === 'nutzer_aktiviert') {
        // Klartextpasswort, EINMALIG (Nutzerwunsch 2026-09-05) - wie beim
        // Bereitstellungscode wird es NICHT gespeichert, nur hier gezeigt.
        // Ein Neuladen der Seite zeigt es kein zweites Mal. Oben auf der
        // Seite statt im Nutzer-Reiter (Nutzerwunsch): sonst uebersieht ein
        // Inhaber es, wenn er das Support-Konto ueber das Bearbeiten-Popup
        // aktiviert hat und ein anderer Reiter aktiv war.
        //
        // Zusaetzlich (Nutzerwunsch 2026-09-18) sofort als Popup, damit das
        // Passwort nicht in der blauen Leiste uebersehen wird - das Banner
        // selbst bleibt "hidden", bis das Popup geschlossen wird
        // (initNutzerAktiviertModal() in fm.js deckt dabei jeden Schliessweg
        // ab, auch die generische Escape-Behandlung, per MutationObserver auf
        // das hidden-Attribut statt eigener Klick-Logik).
        echo '<div class="fm-banner fm-banner-info" id="fm-nutzer-aktiviert-banner" hidden>' . "\n";
        echo '<p>' . FM\Lang::t('einstellungen.einmalig.nutzer_aktiviert') . '</p>' . "\n";
        echo '<div class="fm-code-zeile">' . "\n";
        echo '<pre class="fm-code" id="fm-nutzer-passwort">' . FM\Ui\Layout::esc($einmalig['passwort']) . '</pre>' . "\n";
        echo settings_kopieren_knopf('fm-nutzer-passwort');
        echo '</div>' . "\n";
        echo '</div>' . "\n";

        $aktEmail = '';
        foreach ($nutzerListe as $nz) {
            if ((int)$nz['id'] === (int)($einmalig['user_id'] ?? 0)) {
                $aktEmail = (string)$nz['email'];
            }
        }
        echo settings_nutzer_aktiviert_popup((string)$einmalig['passwort'], $aktEmail);
    } elseif ($einmalig !== null && $einmalig['art'] === 'lizenz_manuell') {
        // Derselbe Ausweg wie beim FTP-Fall in setup.php: PHP darf config.php
        // nicht schreiben, die beiden neuen Zeilen werden zum Selbst-
        // Einfuegen gezeigt - die Pruefung der Lizenz ist bereits gelungen,
        // nur das Schreiben nicht. Ein Neuladen der Seite zeigt es kein
        // zweites Mal, wie bei jedem anderen $einmalig-Fall.
        echo '<div class="fm-banner fm-banner-warn">' . "\n";
        echo '<p>' . FM\Lang::t('einstellungen.einmalig.lizenz_manuell') . '</p>' . "\n";
        echo '<pre class="fm-code">' . FM\Ui\Layout::esc($einmalig['text']) . '</pre>' . "\n";
        echo '</div>' . "\n";
    }

    // Notzugang aktiv: gut sichtbar, unabhaengig vom gewaehlten Reiter -
    // der Partner soll das nicht erst in einem Untermenue suchen muessen
    // (Task-11-Brief).
    if ($notzugangAktiv) {
        echo '<div class="fm-banner fm-banner-danger">' . "\n";
        echo '<p>' . FM\Lang::t('einstellungen.notzugang.hinweis') . '</p>' . "\n";
        // Rollen (Spec 7.0.2): den Notzugang beenden darf ausschliesslich
        // der Inhaber - die Schaltflaeche erscheint deshalb nur fuer ihn.
        // Eine Schaltflaeche, die in eine Fehlermeldung liefe, ist schlechter
        // als keine.
        if (FM\Rollen::darf($user, 'inhaber')) {
            echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
            echo '<input type="hidden" name="aktion" value="notzugang_beenden">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
            echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.notzugang.beenden_knopf')) . '</button>' . "\n";
            echo '</form>' . "\n";
        } else {
            echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.notzugang.nur_inhaber')) . '</p>' . "\n";
        }
        echo '</div>' . "\n";
    }

    // Reiter-Beschriftungen. Der Reiterschluessel 'standort' bleibt
    // unveraendert (URL-Parameter tab=standort, interne Kennung ueberall
    // sonst im Code) - nur die sichtbare Beschriftung aendert sich
    // (Nutzerwunsch 2026-09-06: "Standort anlegen" -> "Standort
    // Management", weil der Reiter jetzt weit mehr als das Anlegen kann).
    $reiter = array(
        'standort'   => FM\Lang::t('einstellungen.reiter.standort'),
        'nutzer'     => FM\Lang::t('einstellungen.reiter.nutzer'),
        'sicherheit' => FM\Lang::t('einstellungen.reiter.sicherheit'),
        'mail'       => FM\Lang::t('einstellungen.reiter.mail'),
        'lizenz'     => FM\Lang::t('einstellungen.reiter.lizenz'),
        'updates'    => FM\Lang::t('einstellungen.reiter.updates'),
    );
    // Nutzerwunsch 2026-09-06: "Mail" existiert fuer eine Rolle unterhalb
    // Inhaber nicht einmal SICHTBAR - dieselbe staerkere Stufe wie beim
    // Systemadministrations-Menuepunkt selbst (FM\Ui\Layout::nav(), "ein
    // Administrator soll nicht einmal SEHEN, dass es diesen Reiter gibt"),
    // nicht nur eine gesperrte Anzeige INNERHALB des Reiters wie bisher bei
    // "Standort Management"/"Nutzer"/"Lizenz". $tab faellt automatisch auf
    // 'standort' zurueck, wenn 'mail' hier fehlt (siehe die Pruefung direkt
    // darunter) - kein separater Sonderfall noetig.
    if (!FM\Rollen::darf($user, 'inhaber')) {
        unset($reiter['mail'], $reiter['updates']);
    }
    if (!isset($reiter[$tab])) {
        $tab = 'standort';
    }

    echo '<div class="fm-tabs">' . "\n";
    foreach ($reiter as $key => $label) {
        $klasse = 'fm-tab' . ($key === $tab ? ' fm-tab-active' : '');
        echo '<button type="button" class="' . $klasse . '" data-tab="' . FM\Ui\Layout::esc($key) . '">'
            . FM\Ui\Layout::esc($label) . '</button>' . "\n";
    }
    echo '</div>' . "\n";

    // ---------------- Standort Management ----------------
    settings_reiter_standort($user, $csrf, $tab, $einmalig, $offeneCodes, $partner, $standorteListe, $tresorErlaubt, $tresorVoll);

    // ---------------- Nutzer ----------------
    settings_reiter_nutzer($user, $csrf, $tab, $einmalig, $nutzerListe, $partner, $standorteListe, $bearbeitenOffen);

    // ---------------- Sicherheit ----------------
    settings_reiter_sicherheit($user, $csrf, $tab, $securityCfgAnzeige, $securityGesperrt);

    // ---------------- Mailversand ----------------
    settings_reiter_mail($user, $csrf, $tab, $mailCfg, $mailGesperrt, $reiter);

    // ---------------- Lizenz ----------------
    settings_reiter_lizenz($user, $csrf, $tab, $partner, $aktivesZertifikat, $chartsAnzeige);

    // ---------------- Updates (Spec 2026-09-28-server-updates, Abschnitt 7) ----------------
    settings_reiter_updates($csrf, $tab, $reiter, $updatesAnzeige);

    echo '</div>' . "\n"; // .fm-card

    echo FM\Ui\Layout::foot();
}

/** Reiter "Standort Management" der Einstellungsseite, aus settings_seite_rendern(). */
function settings_reiter_standort(
    array $user, string $csrf, string $tab, ?array $einmalig, array $offeneCodes, array $partner, array $standorteListe, bool $tresorErlaubt, bool $tresorVoll
): void
{
    echo '<div class="fm-tabpanel' . ($tab === 'standort' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="standort">' . "\n";
    // Nutzerwunsch 2026-09-06: der GESAMTE Reiter ist Inhaber-only (vorher
    // durfte ein Administrator einen Standort anlegen) - Standorte
    // aktivieren/deaktivieren entscheidet, ob ein Geraet ueberhaupt noch
    // Daten senden darf, dieselbe Tragweite wie Nutzerverwaltung und
    // Lizenz. settings_standort_anlegen()/-bearbeiten()/-loeschen() pruefen
    // dieselbe Rolle serverseitig noch einmal nach (Verteidigung in der
    // Tiefe).
    if (!FM\Rollen::darf($user, 'inhaber')) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.berechtigung')) . '</p>' . "\n";
    } else {
        // Werkzeugzeile wie bei "Neues Dashboard" (Popup-Redesign,
        // 2026-09-30): Einleitung und Lizenzstand links, der Knopf rechts
        // oeffnet das Popup zum Anlegen (settings_code_neu_popup()).
        echo '<div class="fm-charts-werkzeug">' . "\n" . '<div class="fm-charts-werkzeug-links"><div>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.hinweis')) . '</p>' . "\n";

        // Nutzerwunsch 2026-09-06 (Nachbesserung: Position UND Formulierung):
        // wie viele Standorte die aktuelle Lizenz noch hergibt, direkt hinter
        // der Einleitung und VOR dem Anlegen-Formular (vorher stand der
        // Hinweis danach) - dieselbe Berechnung wie im Reiter "Lizenz"
        // (settings_partner_ca_payload()), hier als einzelner Hinweissatz
        // statt einer Tabellenzeile. $belegt zaehlt ALLE Standorte (aktive
        // UND deaktivierte) - genau wie Api\Enroll::pruefeLizenz(), ein
        // deaktivierter Standort gibt seinen Platz nicht zurueck (nur eine
        // echte Loeschung tut das, siehe Store::deleteSite()).
        $caStandort = settings_partner_ca_payload($partner);
        $standortSperre = '';
        if ($caStandort !== null) {
            $belegtStandort = isset($partner['_standorte']) ? (int)$partner['_standorte'] : 0;
            $standorteText = isset($caStandort['max_standorte'])
                ? FM\Lang::t('einstellungen.standort.lizenz_aktuell_begrenzt', $belegtStandort, (int)$caStandort['max_standorte'])
                : FM\Lang::t('einstellungen.standort.lizenz_aktuell_unbegrenzt', $belegtStandort);
            // Kein neuer Standort mehr moeglich: der Satz sagt es, und im
            // Popup ist der Weg "Neuer Standort" mit demselben Grund gesperrt.
            $sperreCode = settings_standort_sperre($caStandort, $belegtStandort, time());
            if ($sperreCode === 'standortgrenze') {
                $standorteText .= ' ' . FM\Lang::t('einstellungen.standort.lizenz_voll');
                $standortSperre = FM\Lang::t('einstellungen.standort.weg_neu_voll', $belegtStandort, (int)$caStandort['max_standorte']);
            } elseif ($sperreCode !== '') {
                $standortSperre = FM\Lang::t('einstellungen.banner.standort_lizenz_abgelaufen');
                $standorteText .= ' ' . $standortSperre;
            }
            echo '<p class="fm-form-help">' . FM\Ui\Layout::esc($standorteText) . '</p>' . "\n";
        }

        echo '</div></div>' . "\n";
        echo '<div class="fm-charts-werkzeug-rechts">' . "\n"
            . '<button type="button" class="fm-btn" data-modal-oeffnen="fm-code-neu-modal">'
            . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.neu_titel')) . '</button>' . "\n" . '</div>' . "\n";
        echo '</div>' . "\n";
        // Standorte und Gateways fuer die drei Wege (mehrere Gateways je
        // Standort); nur aktive Standorte nehmen ein Gateway an.
        $codeStandorte = array();
        $codeGateways = array();
        foreach ($standorteListe as $sz) {
            if ((string)$sz['state'] !== 'active') {
                continue;
            }
            $codeStandorte[(string)$sz['id']] = (string)$sz['name'];
            if (!empty($sz['gateways'])) {
                $codeGateways[(string)$sz['id']] = $sz['gateways'];
            }
        }
        // Mit Tresor-Schritten, sobald der Tresor einrichtbar ist (Spec
        // 2026-10-21-backup-tresor, 8); alle Namen, auch deaktivierter
        // Standorte - ein bekannter Name ist ein Ersatzcode.
        $alleNamen = null;
        if ($tresorErlaubt) {
            $alleNamen = array();
            foreach ($standorteListe as $sz) {
                $alleNamen[] = trim((string)$sz['name']);
            }
        }
        echo settings_code_neu_popup($csrf, ($einmalig !== null && $einmalig['art'] === 'code_neu_fehler') ? $einmalig : null,
            $codeStandorte, $codeGateways, ($einmalig !== null && $einmalig['art'] === 'code_vorwahl') ? $einmalig : null, $standortSperre,
            $alleNamen);
        // Vorlage des Notfallblatts fuer alle Tresor-Popups dieses Reiters.
        if ($tresorErlaubt) {
            echo settings_vault_notfallblatt(isset($partner['name']) ? (string)$partner['name'] : '');
        }

        // Noch offene Codes der letzten 24 Stunden - mehrere lassen sich so
        // nacheinander erzeugen, ohne jeden sofort weitergeben zu muessen.
        // Die Tabelle steht immer da, ohne Codes mit einer Leerzeile.
        {
            echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.aktive_codes_titel')) . '</h3>' . "\n";
            echo '<table class="fm-table"><thead><tr>'
                . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('fleet.spalte_standort')) . '</th>'
                . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_gateway')) . '</th>'
                . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.spalte_code')) . '</th>'
                . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.spalte_laeuft_ab')) . '</th>'
                . '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.aktionen')) . '</th>'
                . '</tr></thead><tbody>' . "\n";
            foreach ($offeneCodes as $i => $oc) {
                $zielId = 'fm-code-' . $i;
                echo '<tr>';
                echo '<td>' . FM\Ui\Layout::esc((string)$oc['site_name']) . '</td>';
                echo '<td>' . FM\Ui\Layout::esc(isset($oc['gateway']) && $oc['gateway'] !== '' ? (string)$oc['gateway'] : '-') . '</td>';
                echo '<td><pre class="fm-code" id="' . FM\Ui\Layout::esc($zielId) . '">'
                    . FM\Ui\Layout::esc((string)$oc['deploy_code']) . '</pre></td>';
                echo '<td data-sort="' . (int)$oc['expires_at'] . '">'
                    . FM\Ui\Layout::zeit((int)$oc['expires_at']) . '</td>';
                echo '<td><div class="fm-aktion-form">' . "\n";
                echo settings_kopieren_knopf($zielId);
                echo '<form method="post" action="settings.php" class="fm-form-inline">' . "\n";
                echo '<input type="hidden" name="aktion" value="bereitstellungscode_loeschen">' . "\n";
                echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
                echo '<input type="hidden" name="token_hash" value="' . FM\Ui\Layout::esc((string)$oc['token_hash']) . '">' . "\n";
                // Rueckfrage wie bei allen anderen Loeschungen (Entwurf
                // 2026-10-18, Punkt 4) - Vorlage E ohne Namenspruefung.
                echo '<button type="submit" class="fm-btn-icon fm-btn-icon-danger" title="' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.loeschen')) . '" '
                    . 'data-pop-bestaetigen="fm-code-loeschen-modal" data-pop-bestaetigen-name="' . FM\Ui\Layout::esc((string)$oc['site_name']) . '" '
                    . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.code_loeschen_aria')) . '">'
                    . FM\Ui\Layout::iconTrash() . '</button>' . "\n";
                echo '</form>' . "\n";
                echo '</div></td>';
                echo '</tr>' . "\n";
            }
            if (empty($offeneCodes)) {
                echo '<tr><td colspan="5">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.keine_codes')) . '</td></tr>' . "\n";
            }
            echo '</tbody></table>' . "\n";
            if (!empty($offeneCodes)) {
                echo FM\Ui\Popup::loeschabfrage('fm-code-loeschen-modal', array(
                    'titel'  => FM\Lang::t('einstellungen.standort.code_loeschen_aria'),
                    'frage'  => FM\Lang::t('loeschen.frage_code'),
                    'folgen' => array('koppeln' => FM\Lang::t('loeschen.folge_code_koppeln')),
                    'knopf'  => FM\Lang::t('einstellungen.gemeinsam.loeschen'),
                ));
            }
        }

        echo '<h3 class="fm-titel-abstand">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.vorhandene_titel')) . '</h3>' . "\n";
        if (empty($standorteListe)) {
            echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.kein_standort_vorhanden')) . '</p>' . "\n";
        } else {
            // Filterleiste genauso wie bei der Nutzertabelle (Nutzerwunsch
            // "genau so wie die User im User Management") - initFilter()
            // (fm.js) ist bereits vollstaendig generisch.
            $statusOptionenStandort = array('active' => $aktivWortStandort = FM\Lang::t('einstellungen.gemeinsam.aktiv'),
                'inactive' => $deaktiviertWortStandort = FM\Lang::t('einstellungen.gemeinsam.deaktiviert'));
            $alleWortStandort = FM\Lang::t('einstellungen.gemeinsam.alle');
            $filterZuruecksetzenAriaStandort = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.filter_zuruecksetzen_aria'));
            echo '<div class="fm-filter-block" data-filter-target="standort-tabelle">' . "\n";
            echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
            echo settings_filter_auswahl('status', FM\Lang::t('einstellungen.gemeinsam.status'), $statusOptionenStandort, $alleWortStandort);
            echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
                . 'aria-label="' . $filterZuruecksetzenAriaStandort . '" title="' . $filterZuruecksetzenAriaStandort . '">' . FM\Ui\Layout::iconZuruecksetzen() . '</button>' . "\n";
            echo '</div>' . "\n";
            echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
            echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.suche_label')) . '</span>' . "\n";
            echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
                . 'placeholder="' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.suche_platzhalter')) . '"></span></label>' . "\n";
            $sucheZuruecksetzenAriaStandort = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.suche_zuruecksetzen_aria'));
            echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
                . 'aria-label="' . $sucheZuruecksetzenAriaStandort . '" title="' . $sucheZuruecksetzenAriaStandort . '">' . FM\Ui\Layout::iconZuruecksetzen() . '</button>' . "\n";
            echo '</div>' . "\n";
            echo '</div>' . "\n";

            $bearbeitenAriaStandort = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.bearbeiten'));
            $loeschenAriaStandort   = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.loeschen'));
            $tresorAriaStandort     = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_einrichten'));
            $tresorAriaVerwalten    = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_verwalten'));

            // fm-col-status/-miniserver: ab 640px ausgeblendet (dasselbe
            // Muster wie #nutzer-tabelle) - der Zustand bleibt trotzdem
            // ablesbar, ueber die Zeilenfarbe (fm-row-error) wie bisher.
            echo '<table class="fm-table" id="standort-tabelle"><thead><tr>'
                . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.name')) . '</th>'
                . '<th class="fm-col-status">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.status')) . '</th>'
                . '<th class="fm-col-miniserver">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.spalte_miniserver')) . '</th>'
                . '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.aktionen')) . '</th></tr></thead><tbody>' . "\n";
            foreach ($standorteListe as $s) {
                $sAktiv = ((string)$s['state'] === 'active');
                // fm-row-error: dieselbe rote Zeilenfarbe wie ein
                // deaktiviertes Nutzerkonto - ein deaktivierter Standort
                // faellt damit auf den ersten Blick auf.
                echo '<tr class="' . ($sAktiv ? '' : 'fm-row-error') . '" data-status="' . FM\Ui\Layout::esc((string)$s['state']) . '">';
                // Ohne Tresor keine Backups und keine Projektdatei (Spec
                // 2026-10-21-backup-tresor, 8): die Marke faellt auf, bis
                // jemand ueber das Schloss den Tresor einrichtet.
                echo '<td>' . FM\Ui\Layout::esc((string)$s['name'])
                    . (($tresorErlaubt && empty($s['tresor_vorhanden']))
                        ? ' <span class="fm-badge fm-badge-error">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.kein_tresor')) . '</span>' : '')
                    . '</td>';
                $sStatusWort = $sAktiv ? $aktivWortStandort : $deaktiviertWortStandort;
                echo '<td class="fm-col-status"><span class="fm-status-punkt" data-status="' . ($sAktiv ? 'aktiv' : 'inaktiv') . '"'
                    . ' role="img" aria-label="' . FM\Ui\Layout::esc($sStatusWort) . '" title="' . FM\Ui\Layout::esc($sStatusWort) . '"></span></td>';
                echo '<td class="fm-col-miniserver">' . (int)$s['miniserver_anzahl'] . '</td>';
                echo '<td>';
                // Das Schloss steht bei JEDEM Standort (nur Inhaber mit
                // Lizenz): offen und ohne Farbe = kein Tresor, ein Klick
                // richtet ihn ein; geschlossen und gruen = Tresor
                // eingerichtet, ein Klick oeffnet die Verwaltung
                // (Masterpasswort neu setzen, Tresor loeschen).
                if ($tresorErlaubt) {
                    $tresorDa = !empty($s['tresor_vorhanden']);
                    echo '<button type="button" class="fm-btn-icon-aktion ' . ($tresorDa ? 'fm-btn-erfolg' : 'fm-btn-sekundaer') . '" '
                        . ($tresorDa ? 'data-vault-verwalten' : 'data-vault-einrichten')
                        . ' data-standort-id="' . FM\Ui\Layout::esc((string)$s['id']) . '"'
                        . ' data-pop-zahlen="' . FM\Ui\Layout::esc((string)json_encode(array(
                            'eintraege' => isset($s['folgen']['tresor']) ? $s['folgen']['tresor'] : 0,
                            'projekt' => isset($s['folgen']['tresor_projekt']) ? $s['folgen']['tresor_projekt'] : 0,
                            'eigene' => isset($s['folgen']['tresor_eigene']) ? $s['folgen']['tresor_eigene'] : 0,
                            'backups' => isset($s['folgen']['tresor_backups']) ? $s['folgen']['tresor_backups'] : 0))) . '"'
                        . ' data-vault-zuletzt="' . (int)(isset($s['tresor_zuletzt']) ? $s['tresor_zuletzt'] : 0) . '"'
                        . ' data-standort-name="' . FM\Ui\Layout::esc((string)$s['name']) . '"'
                        . ' aria-label="' . ($tresorDa ? $tresorAriaVerwalten : $tresorAriaStandort) . '"'
                        . ' title="' . ($tresorDa ? $tresorAriaVerwalten : $tresorAriaStandort) . '">'
                        . ($tresorDa ? FM\Ui\Layout::iconLock() : FM\Ui\Layout::iconUnlock()) . '</button>' . "\n";
                }
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-standort-bearbeiten'
                    . ' data-standort-id="' . FM\Ui\Layout::esc((string)$s['id']) . '"'
                    . ' data-standort-name="' . FM\Ui\Layout::esc((string)$s['name']) . '"'
                    . ' data-standort-aktiv="' . ($sAktiv ? '1' : '0') . '"'
                    . ' aria-label="' . $bearbeitenAriaStandort . '" title="' . $bearbeitenAriaStandort . '">'
                    . FM\Ui\Layout::iconEdit() . '</button>' . "\n";
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-loeschen" data-standort-loeschen'
                    . ' data-standort-id="' . FM\Ui\Layout::esc((string)$s['id']) . '"'
                    . ' data-standort-name="' . FM\Ui\Layout::esc((string)$s['name']) . '"'
                    . ' data-pop-zahlen="' . FM\Ui\Layout::esc((string)json_encode(isset($s['folgen']) ? $s['folgen'] : array())) . '"'
                    . ' aria-label="' . $loeschenAriaStandort . '" title="' . $loeschenAriaStandort . '">'
                    . FM\Ui\Layout::iconTrash() . '</button>' . "\n";
                echo '</td>';
                echo '</tr>' . "\n";
            }
            echo '</tbody></table>' . "\n";

            // Bearbeiten-Popup: EIN gemeinsames, wiederverwendbares Formular
            // fuer alle Zeilen (initStandortModal() in fm.js befuellt es
            // beim Oeffnen) - echtes <form>, kein JavaScript-Versand, damit
            // settings_standort_bearbeiten() die einzige Stelle bleibt, die
            // tatsaechlich entscheidet.
            // Popup-Redesign (Spec 2026-09-29, Variante Gefahrenzone): Name
            // und Status, darunter in einem roten Bereich die beiden
            // Aktionen, die den Standort vom LoxBerry trennen. Speichern im
            // Fuss (form="fm-sb-form").
            $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
            $inhalt = '<form id="fm-sb-form" method="post" action="settings.php" class="fm-form-row">' . "\n"
                . '<input type="hidden" name="aktion" value="standort_bearbeiten">' . "\n"
                . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">' . "\n"
                . '<input type="hidden" name="site" id="fm-sb-id" value="">' . "\n"
                . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.name'),
                    '<input type="text" name="name" id="fm-sb-name" required data-pop-pflicht>', array('pflicht' => true))
                . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.status'),
                    '<label class="fm-switch"><input type="checkbox" name="aktiv" value="1" id="fm-sb-aktiv">'
                    . '<span class="fm-switch-track"></span></label>'
                    . '<span id="fm-sb-aktiv-label" class="fm-switch-label"></span>', array('tag' => 'div'))
                . '</form>' . "\n";
            // Frischer Bereitstellungscode fuer GENAU diesen Standort (Rebind
            // beim naechsten Enrollment, kein neuer Lizenzplatz) - eigenes
            // <form>, der Knopf in der Gefahrenzone schickt es per form= ab.
            $inhalt .= '<form id="fm-sb-code-form" method="post" action="settings.php">'
                . '<input type="hidden" name="aktion" value="standort_code_neu">'
                . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">'
                . '<input type="hidden" name="site" id="fm-sb-code-site" value="">'
                . '</form>' . "\n";
            $inhalt .= '<hr>' . "\n" . FM\Ui\Popup::gefahrenzone(FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.standort.kritische_aktionen'),
                '<button type="submit" form="fm-sb-code-form" class="fm-btn fm-btn-danger">'
                . $esc(FM\Lang::t('einstellungen.standort.code_erneuern_kurz')) . '</button>'
                . '<button type="button" class="fm-btn fm-btn-danger" id="fm-sb-loeschen">' . FM\Ui\Layout::iconTrash()
                . $esc(FM\Lang::t('einstellungen.standort.loeschen_knopf')) . '</button>',
                array('tag' => 'div')));
            echo FM\Ui\Popup::karte('fm-standort-modal', FM\Lang::t('einstellungen.standort.bearbeiten_titel'), $inhalt,
                FM\Ui\Popup::fuss('<button type="submit" form="fm-sb-form" class="fm-btn" data-pop-absenden>'
                    . $esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>'),
                array('meldung' => ''));

            // Loeschen-Popup: dieselbe Sicherheitsabfrage wie bei einem
            // Nutzer.
            echo FM\Ui\Popup::loeschabfrage('fm-standort-loeschen-modal', array(
                'titel' => FM\Lang::t('einstellungen.standort.loeschen_titel'),
                'frage' => FM\Lang::t('loeschen.frage_standort'),
                'folgen' => array(
                    'miniserver' => FM\Lang::t('loeschen.folge_miniserver'),
                    'tresor' => FM\Lang::t('loeschen.folge_tresor'),
                    'freigaben' => FM\Lang::t('loeschen.folge_freigaben'),
                    'dashboards' => FM\Lang::t('loeschen.folge_dashboards'),
                    'schemas' => FM\Lang::t('loeschen.folge_schemas'),
                ),
                'name' => true,
                'knopf' => FM\Lang::t('einstellungen.standort.endgueltig_loeschen_knopf'),
                'form' => array('action' => 'settings.php', 'felder' =>
                    '<input type="hidden" name="aktion" value="standort_loeschen">'
                    . '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">'
                    . '<input type="hidden" name="site" id="fm-sl-id" value="">'),
            ));

            if ($tresorErlaubt) {
                settings_tresor_einrichten_popup($csrf, $tresorVoll);
                settings_tresor_verwalten_popup($csrf, $tresorVoll);
            }
        }
        // "Neuer Standort" mit Tresor: braucht die Bibliotheken und
        // FMVaultEinrichten, die sonst das Einrichten-Popup mitbringt -
        // ohne Standorte gibt es das nicht.
        if ($tresorErlaubt) {
            if (empty($standorteListe)) {
                settings_vault_bibliotheken();
                echo '<script src="assets/vault-einrichten.js?v=' . FM\Ui\Layout::assetVersion('vault-einrichten.js') . '" data-fm-neu-binden></script>' . "\n";
            }
            echo '<script src="assets/vault-standort.js?v=' . FM\Ui\Layout::assetVersion('vault-standort.js') . '" data-fm-neu-binden></script>' . "\n";
        }
    }
    echo '</div>' . "\n";
}

/** Reiter "Nutzer" der Einstellungsseite, aus settings_seite_rendern(). */
function settings_reiter_nutzer(
    array $user, string $csrf, string $tab, ?array $einmalig, array $nutzerListe, array $partner, array $standorteListe, ?array $bearbeitenOffen
): void
{
    echo '<div class="fm-tabpanel' . ($tab === 'nutzer' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="nutzer">' . "\n";

    // Das volle Rechtemanagement (Betrachter/Betrachter Plus
    // als eigene Stufen) ist eine Gold-Funktion (FM\Rollen::LIZENZ_FEATURE) -
    // die Stufe kommt aus fm_partner.ca_cert, wie im Reiter "Lizenz" weiter
    // unten. Fehlt sie oder laesst sie sich nicht lesen, bleibt $tier leer -
    // Rollen::verfuegbareRollen('') liefert dann bewusst nur die zwei Rollen
    // (fail-closed wie ueberall bei FM\Lizenz).
    $tierCert = settings_partner_ca_payload($partner);
    $tier = ($tierCert !== null && isset($tierCert['tier'])) ? (string)$tierCert['tier'] : '';
    // Rollen::verfuegbareRollen()/labels() liefern feste deutsche Anzeigetexte
    // (Anzeigename-Konstanten in Rollen.php) - fuer die Auswahl/Schluessel
    // massgeblich, fuer die ANZEIGE aber durch die uebersetzten rolle.*-
    // Schluessel ersetzt, dasselbe Muster wie Layout::head()s Rollenabzeichen
    // (Fund 2026-09-17: die Rollennamen im Nutzer-Tab blieben bisher immer
    // Deutsch, auch mit Sprache=Englisch).
    $rollenAuswahl = FM\Rollen::verfuegbareRollen($tier);
    foreach ($rollenAuswahl as $rWertUebers => $rLabelRoh) {
        $rollenAuswahl[$rWertUebers] = FM\Lang::t('rolle.' . $rWertUebers);
    }
    $istInhaber = FM\Rollen::darf($user, 'inhaber');

    // Nutzerwunsch 2026-09-06: die BENUTZERVERWALTUNG selbst (Rollen-Hinweis,
    // Anlegen-Formular, Tabelle der vorhandenen Nutzer samt Bearbeiten-/
    // Loeschen-Popups) ist Inhaber-only, dasselbe Muster wie die Reiter
    // "Lizenz" und "Standort Management". settings_nutzer_anlegen() und die
    // uebrigen settings_nutzer_*()-Funktionen pruefen dieselbe Rolle
    // serverseitig ohnehin schon (Verteidigung in der Tiefe) - das war also
    // nie eine Luecke, mit der sich fremde Konten anlegen/aendern liessen,
    // nur die ANZEIGE der Tabelle war bisher nicht gesperrt.
    //
    // AUSSERHALB dieses Gatters bleiben absichtlich die beiden Banner fuer
    // totp_start/email_mfa_start weiter unten (Zeile ~2988ff.): Das sind
    // KEINE Verwaltungsfunktionen fuer fremde Konten, sondern der zweite
    // Schritt der EIGENEN Zwei-Faktor-Einrichtung ueber das globale "Mein
    // Konto"-Popup im Kopf - $tab wird fuer diesen Ablauf zwar ebenfalls auf
    // 'nutzer' gesetzt (kein eigener Reiter dafuer), aber jede Rolle darf ihr
    // eigenes Konto verwalten (settings_eigenes_konto_bearbeiten() u.a. haben
    // ausdruecklich KEINE Rollenpruefung, siehe dortiger Kommentar). Eine
    // Sperre hier wuerde die Einrichtung des zweiten Faktors fuer jede Rolle
    // unterhalb Inhaber unmoeglich machen.
    if (!$istInhaber) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.berechtigung')) . '</p>' . "\n";
    } else {
    // Ohne Lizenzfunktion 'rollen' (Free, Silver) die blaue Lizenzbox wie
    // bei Tresor und Dokumentation (Lizenztest 2026-10-19, Variante A);
    // vorher stand der Hinweis nur im grauen Satz darunter.
    if (count($rollenAuswahl) <= 2) {
        echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'einstellungen.nutzer.rollen_lizenz');
    }
    // Werkzeugzeile wie bei "Neues Dashboard": Rollenhinweis links, der
    // Knopf rechts oeffnet das Popup "Neuer Nutzer".
    echo '<div class="fm-charts-werkzeug">' . "\n" . '<div class="fm-charts-werkzeug-links">' . "\n";
    echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t(count($rollenAuswahl) > 2
        ? 'einstellungen.nutzer.rollen_hinweis_vier' : 'einstellungen.nutzer.rollen_hinweis_zwei')) . '</p>' . "\n";
    echo '</div>' . "\n" . '<div class="fm-charts-werkzeug-rechts">' . "\n"
        . '<button type="button" class="fm-btn" data-modal-oeffnen="fm-nutzer-neu-modal">'
        . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.neu_titel')) . '</button>' . "\n" . '</div>' . "\n" . '</div>' . "\n";

    // Labels() bleibt fuer die ANZEIGE bestehender Nutzer (Tabelle unten)
    // massgeblich - ein Konto, das noch auf einer Rolle steht, die die
    // aktuelle Stufe nicht mehr anbietet (nach einer Rueckstufung), soll
    // trotzdem einen verstaendlichen Namen zeigen. verfuegbareRollen() gilt
    // nur fuer die AUSWAHL bei einer NEUEN Zuweisung.
    $rollenLabels = FM\Rollen::labels();
    foreach ($rollenLabels as $rWertUebers => $rLabelRoh) {
        $rollenLabels[$rWertUebers] = FM\Lang::t('rolle.' . $rWertUebers);
    }

    // Anlegen im Popup (Popup-Redesign 2026-09-30, Variante Reiter wie
    // "Nutzer bearbeiten"); nach einem Fehler geht es wieder auf.
    echo settings_nutzer_neu_popup($csrf, $rollenAuswahl,
        ($einmalig !== null && $einmalig['art'] === 'nutzer_neu_fehler') ? $einmalig : null);

    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.vorhandene_titel')) . '</h3>' . "\n";
    if (empty($nutzerListe)) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.kein_nutzer')) . '</p>' . "\n";
    } else {
        $eigeneId = isset($user['id']) ? (int)$user['id'] : 0;

        // Filterleiste genauso wie bei der Meldungen-Tabelle in site.php
        // (Nutzerwunsch "genauso wie bei sites.php") - initFilter() (fm.js)
        // ist bereits vollstaendig generisch (data-filter-target/data-filter/
        // data-filter-reset), es braucht hier nur dasselbe Markup, keine
        // eigene JavaScript-Logik.
        $aktivWort      = FM\Lang::t('einstellungen.gemeinsam.aktiv');
        $deaktiviertWort = FM\Lang::t('einstellungen.gemeinsam.deaktiviert');
        $ausWort        = FM\Lang::t('einstellungen.gemeinsam.aus');
        $alleWort       = FM\Lang::t('einstellungen.gemeinsam.alle');
        $bearbeitenAria = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.bearbeiten'));
        $loeschenAria   = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.loeschen'));
        $statusOptionen = array('active' => $aktivWort, 'inactive' => $deaktiviertWort);
        // 'aus' statt '' als Wert: initFilter() (fm.js) behandelt einen leeren
        // Auswahlwert als "kein Filter" - waere "aus" ebenfalls leer, liesse
        // es sich nicht von "Alle" unterscheiden.
        $mfaOptionen = array('aus' => $ausWort, 'totp' => 'TOTP', 'email' => FM\Lang::t('einstellungen.gemeinsam.email'));
        $filterZuruecksetzenAria = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.filter_zuruecksetzen_aria'));
        echo '<div class="fm-filter-block" data-filter-target="nutzer-tabelle">' . "\n";
        echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
        echo settings_filter_auswahl('rolle', FM\Lang::t('einstellungen.gemeinsam.rolle'), $rollenLabels, $alleWort);
        echo settings_filter_auswahl('status', FM\Lang::t('einstellungen.gemeinsam.status'), $statusOptionen, $alleWort);
        echo settings_filter_auswahl('mfa', FM\Lang::t('einstellungen.nutzer.zweiter_faktor_spalte'), $mfaOptionen, $alleWort);
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
            . 'aria-label="' . $filterZuruecksetzenAria . '" title="' . $filterZuruecksetzenAria . '">' . FM\Ui\Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.suche_label')) . '</span>' . "\n";
        echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
            . 'placeholder="' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.suche_platzhalter')) . '"></span></label>' . "\n";
        $sucheZuruecksetzenAria = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.suche_zuruecksetzen_aria'));
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . $sucheZuruecksetzenAria . '" title="' . $sucheZuruecksetzenAria . '">' . FM\Ui\Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";

        // Fuer das Bearbeiten-Popup: die aktuell gespeicherte Rolle einer
        // Zeile bleibt IMMER waehlbar, auch wenn die Lizenzstufe sie fuer
        // eine NEUE Zuweisung nicht mehr anbietet (Ruckstufungsfall) - das
        // Popup ist EIN gemeinsames Formular fuer alle Zeilen, deshalb
        // ergaenzt initNutzerModal() (fm.js) die fehlende Option bei Bedarf
        // aus dieser Beschriftungstabelle.
        echo '<script type="application/json" id="fm-rollen-labels">'
            . json_encode($rollenLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
            . '</script>' . "\n";

        // Nutzerwunsch 2026-09-17: bei vielen Standorten waere eine Zeile mit
        // Dropdown PRO STANDORT im Bearbeiten-Popup unbrauchbar (1000 Standorte
        // = 1000 Zeilen). Das Popup zeigt deshalb nur noch Zeilen fuer bereits
        // zugewiesene Standorte (initNutzerModal() baut sie aus data-nutzer-
        // standort-rollen); ein neuer wird ueber ein Suchfeld hinzugefuegt, das
        // clientseitig gegen diese EINE JSON-Tabelle (alle Standorte, einmal
        // pro Seitenaufruf, nicht pro Nutzerzeile) filtert - ein paar KB Text
        // auch bei 1000 Standorten, aber eben keine 1000 DOM-Auswahlfelder.
        if (count($rollenAuswahl) > 2) {
            $standorteFuerJs = array();
            foreach ($standorteListe as $st) {
                $standorteFuerJs[(string)$st['id']] = (string)$st['name'];
            }
            echo '<script type="application/json" id="fm-standorte-alle">'
                . json_encode($standorteFuerJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
                . '</script>' . "\n";
            // <template> wird nie gerendert, aber ganz normal geparst - so
            // bleibt der Entfernen-Knopf einer per JS erzeugten Zeile beim
            // gezeichneten SVG-Icon (Layout::iconTrash()) statt eines
            // Schriftzeichens, obwohl die Zeile selbst nie vom Server kommt.
            echo '<template id="fm-nb-icon-entfernen">' . FM\Ui\Layout::iconTrash() . '</template>' . "\n";
            // Stecknadel wie im Umschalter "pro Standort" - der Pfeil davor sah
            // wie ein Aufklapper aus und tat nichts (Entwurf 2026-10-18, Punkt 3).
            echo '<template id="fm-nb-icon-zugehoerigkeit">' . FM\Ui\Popup::icon('pin') . '</template>' . "\n";
        }

        // fm-col-rolle/-status/-mfa: von fm.css ab 640px ausgeblendet
        // (dasselbe Muster wie #meldungen-tabelle), damit auf dem Handy
        // wenigstens Name, E-Mail und die Aktionen-Spalte ohne Bildlauf
        // sichtbar bleiben - dieselbe Klasse an th UND td, unabhaengig von
        // der Spaltenreihenfolge.
        echo '<table class="fm-table" id="nutzer-tabelle"><thead><tr>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.name')) . '</th>'
            . '<th class="fm-col-email">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.email')) . '</th>'
            . '<th class="fm-col-rolle">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.rolle')) . '</th>'
            . '<th class="fm-col-status">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.status')) . '</th>'
            . '<th class="fm-col-mfa">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.zweiter_faktor_spalte')) . '</th>'
            . '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.aktionen')) . '</th></tr></thead><tbody>' . "\n";
        // Namen fuer den Tooltip "pro Standort" (Entwurf 2026-10-18, Punkt 2).
        $standortNamenNutzer = array();
        foreach ($standorteListe as $stN) {
            $standortNamenNutzer[(string)$stN['id']] = (string)$stN['name'];
        }
        foreach ($nutzerListe as $n) {
            $uid = (int)$n['id'];
            $istSelbst = ($uid === $eigeneId);
            $nName  = isset($n['name']) ? (string)$n['name'] : '';
            $nRolle = isset($n['rolle']) ? (string)$n['rolle'] : '';
            $nState = isset($n['state']) ? (string)$n['state'] : 'active';
            $nAktiv = ($nState === 'active');
            $istRemoteSupport = strcasecmp((string)$n['email'], FM\Auth::REMOTE_SUPPORT_EMAIL) === 0;
            $mfa = (string)$n['mfa_typ'];
            $mfaFilterWert = ($mfa !== '') ? $mfa : 'aus';

            // data-rolle/data-status/data-mfa: von initFilter() (fm.js)
            // gelesen, wie data-sev/-quelle in site.php. Passwort und
            // zweiter Faktor sind seit der Verlagerung ins "Mein Konto"-
            // Popup im Kopf (Nutzerwunsch) nicht mehr Teil dieser Tabelle -
            // die Spalte "Zweiter Faktor" bleibt als reine Statusanzeige.
            // fm-row-error: dieselbe rote Zeilenfarbe wie eine "error"-
            // Meldung in site.php (Nutzerwunsch) - ein deaktiviertes Konto
            // faellt damit auf den ersten Blick auf.
            // Rollen pro Standort: Spalte und Filter zeigten die Grundrolle,
            // die dort gar nicht gilt. Jetzt "pro Standort (N)" mit allen
            // Zuordnungen im Tooltip; der Filter trifft jede Rolle, die der
            // Nutzer an mindestens einem Standort hat (data-rolle mit |).
            $nZuordnung = (isset($n['rolle_modus']) && $n['rolle_modus'] === 'pro_standort' && isset($n['_standort_rollen']) && is_array($n['_standort_rollen']))
                ? $n['_standort_rollen'] : null;
            $nRolleFilter = $nRolle;
            $nRolleZelle = FM\Ui\Layout::esc(isset($rollenLabels[$nRolle]) ? $rollenLabels[$nRolle] : $nRolle);
            if ($nZuordnung !== null) {
                $nRolleFilter = implode('|', array_values(array_unique(array_values($nZuordnung))));
                $nTipp = array();
                foreach ($nZuordnung as $zSite => $zRolle) {
                    $nTipp[] = (isset($standortNamenNutzer[$zSite]) ? $standortNamenNutzer[$zSite] : $zSite) . ': '
                        . (isset($rollenLabels[$zRolle]) ? $rollenLabels[$zRolle] : $zRolle);
                }
                $nRolleZelle = '<span class="fm-badge fm-badge-ok" title="' . FM\Ui\Layout::esc(implode(' · ', $nTipp)) . '">'
                    . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.rolle_pro_standort_n', count($nZuordnung))) . '</span>';
            }
            echo '<tr class="' . ($nAktiv ? '' : 'fm-row-error') . '" data-rolle="' . FM\Ui\Layout::esc($nRolleFilter)
                . '" data-status="' . FM\Ui\Layout::esc($nState) . '" data-mfa="' . FM\Ui\Layout::esc($mfaFilterWert) . '">';
            echo '<td>' . FM\Ui\Layout::esc($nName !== '' ? $nName : '-') . '</td>';
            echo '<td class="fm-col-email">' . FM\Ui\Layout::esc((string)$n['email']) . '</td>';
            echo '<td class="fm-col-rolle">' . $nRolleZelle . '</td>';
            $nStatusWort = $nAktiv ? $aktivWort : $deaktiviertWort;
            echo '<td class="fm-col-status"><span class="fm-status-punkt" data-status="' . ($nAktiv ? 'aktiv' : 'inaktiv') . '"'
                . ' role="img" aria-label="' . FM\Ui\Layout::esc($nStatusWort) . '" title="' . FM\Ui\Layout::esc($nStatusWort) . '"></span></td>';
            // Dieselben Anzeigenamen wie im Filter, nicht die Kennung ("email").
            echo '<td class="fm-col-mfa">' . FM\Ui\Layout::esc(isset($mfaOptionen[$mfaFilterWert]) ? $mfaOptionen[$mfaFilterWert] : $mfa) . '</td>';

            // Aktionen: nur der Inhaber - zwei kleine Icon-Schaltflaechen
            // statt der bisherigen einzelnen Formulare (Nutzerwunsch
            // 2026-09-05: "nur kleine Icons fuer Editieren und Loeschen").
            // Editieren bleibt AUCH fuer die eigene Zeile moeglich
            // (Nutzerwunsch), oeffnet dort aber das globale "Mein Konto"-
            // Popup (Ui\Layout::head()) statt des admin-seitigen Bearbeiten-
            // Popups - das eigene Konto verwaltet jeder selbst (Spec 7.0.2),
            // Rolle/Status/ein fremdes Passwort gehoeren dort nicht hin, und
            // settings_nutzer_bearbeiten() weist einen Selbstversuch ohnehin
            // serverseitig ab (Verteidigung in der Tiefe). Loeschen bleibt
            // fuer die eigene Zeile weiterhin verboten.
            echo '<td>';
            if ($istInhaber && $istSelbst) {
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" '
                    . 'data-modal-oeffnen="fm-eigenes-konto-modal" '
                    . 'aria-label="' . $bearbeitenAria . '" title="' . $bearbeitenAria . '">'
                    . FM\Ui\Layout::iconEdit() . '</button>' . "\n";
            } elseif ($istInhaber) {
                $nStandortRollen = isset($n['_standort_rollen']) ? $n['_standort_rollen'] : null;
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-nutzer-bearbeiten'
                    . ' data-nutzer-id="' . $uid . '"'
                    . ' data-nutzer-name="' . FM\Ui\Layout::esc($nName) . '"'
                    . ' data-nutzer-email="' . FM\Ui\Layout::esc((string)$n['email']) . '"'
                    . ' data-nutzer-rolle="' . FM\Ui\Layout::esc($nRolle) . '"'
                    . ' data-nutzer-rolle-modus="' . FM\Ui\Layout::esc((string)($n['rolle_modus'] ?? 'global')) . '"'
                    . ' data-nutzer-standort-rollen="' . FM\Ui\Layout::esc(json_encode($nStandortRollen !== null ? $nStandortRollen : array())) . '"'
                    . ' data-nutzer-aktiv="' . ($nAktiv ? '1' : '0') . '"'
                    . ' data-nutzer-remotesupport="' . ($istRemoteSupport ? '1' : '0') . '"'
                    . ' aria-label="' . $bearbeitenAria . '" title="' . $bearbeitenAria . '">'
                    . FM\Ui\Layout::iconEdit() . '</button>' . "\n";

                // Das eingebaute Support-Konto ist bewusst nicht loeschbar
                // (Nutzerwunsch) - der Loeschen-Knopf fehlt hier komplett
                // (Nutzerwunsch: kein Hinweistext mehr, einfach nichts
                // anzeigen). settings_nutzer_loeschen() sperrt es zusaetzlich
                // serverseitig (Verteidigung in der Tiefe).
                if (!$istRemoteSupport) {
                    echo '<button type="button" class="fm-btn-icon-aktion fm-btn-loeschen" data-nutzer-loeschen'
                        . ' data-nutzer-id="' . $uid . '"'
                        . ' data-nutzer-email="' . FM\Ui\Layout::esc((string)$n['email']) . '"'
                        . ' aria-label="' . $loeschenAria . '" title="' . $loeschenAria . '">'
                        . FM\Ui\Layout::iconTrash() . '</button>' . "\n";
                }
            } else {
                echo '-';
            }
            echo '</td>';

            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";

        // Bearbeiten-Popup: EIN gemeinsames, wiederverwendbares Formular fuer
        // alle Zeilen (initNutzerModal() befuellt es beim Oeffnen) - echtes
        // <form>, kein JavaScript-Versand, damit settings_nutzer_bearbeiten()
        // die einzige Stelle bleibt, die tatsaechlich entscheidet.
        if ($istInhaber) {
            // Nutzerwunsch: nach einem gescheiterten Speichern bleibt das
            // Popup offen, mit den eingegebenen Werten (ausser Passwoertern)
            // und dem Fehler darin - kein leeres, frisch geoeffnetes Popup.
            $vbUserId   = ($bearbeitenOffen !== null) ? (int)$bearbeitenOffen['user_id'] : 0;
            $vbName     = ($bearbeitenOffen !== null) ? (string)$bearbeitenOffen['name'] : '';
            $vbEmail    = ($bearbeitenOffen !== null) ? (string)$bearbeitenOffen['email'] : '';
            $vbRolle    = ($bearbeitenOffen !== null) ? (string)$bearbeitenOffen['rolle'] : '';
            $vbAktiv    = ($bearbeitenOffen !== null) && !empty($bearbeitenOffen['aktiv']);
            $vbFehler   = ($bearbeitenOffen !== null) ? (string)$bearbeitenOffen['fehler'] : '';
            // Beim eingebauten Support-Konto sind Name/E-Mail/Rolle fest
            // (Nutzerwunsch) - seine Identitaet haengt an REMOTE_SUPPORT_EMAIL
            // (FM\Auth::istRemoteSupport()), und sein Passwort wird
            // ausschliesslich beim Aktivieren neu erzeugt (FM\Auth::
            // aktivieren()), nie hier eingegeben. readonly statt disabled bei
            // Text-/E-Mail-Feldern, damit der Wert trotzdem mit abgeschickt
            // wird (ein disabled-Feld faehrt der Browser aus der Anfrage
            // heraus) - beim Rolle-<select> uebernimmt ein verstecktes Feld
            // dieselbe Aufgabe, initNutzerModal() (fm.js) spiegelt dasselbe
            // Verhalten beim Oeffnen ueber einen Zeilenklick.
            $vbIstRemoteSupport = ($bearbeitenOffen !== null) && FM\Auth::istRemoteSupport($vbEmail);

            // Popup-Redesign (Spec 2026-09-29): Reiter Konto, Rolle, Passwort
            // in EINEM Formular (fm-nb-form), Speichern und Loeschen im Fuss.
            $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
            $konto = FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.name'),
                '<input type="text" name="name" id="fm-nb-name" value="' . $esc($vbName) . '"' . ($vbIstRemoteSupport ? ' readonly' : '') . '>');
            $konto .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.email'),
                '<input type="email" name="email" id="fm-nb-email" value="' . $esc($vbEmail) . '"' . ($vbIstRemoteSupport ? ' readonly' : '')
                . ' required data-pop-pflicht>', array('pflicht' => true));
            $konto .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.status'),
                '<label class="fm-switch"><input type="checkbox" name="aktiv" value="1" id="fm-nb-aktiv"' . ($vbAktiv ? ' checked' : '') . '>'
                . '<span class="fm-switch-track"></span></label>'
                . '<span id="fm-nb-aktiv-label" class="fm-switch-label">' . $esc($vbAktiv ? FM\Lang::t('einstellungen.gemeinsam.aktiv') : FM\Lang::t('einstellungen.gemeinsam.deaktiviert')) . '</span>',
                array('tag' => 'div'));

            // "Rolle gilt" steht VOR "Rolle" (Nutzerwunsch 2026-09-18) - bei
            // "je Standort" verschwindet "Rolle" und die Standort-Zuweisungen
            // erscheinen an ihrer Stelle (initNutzerModal() in fm.js).
            $rolle = '';
            if (count($rollenAuswahl) > 2) {
                $vbModus = ($bearbeitenOffen !== null && isset($bearbeitenOffen['rolle_modus']) && $bearbeitenOffen['rolle_modus'] === 'pro_standort')
                    ? 'pro_standort' : 'global';
                $rolle .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.nutzer.rolle_modus_label'),
                    FM\Ui\Popup::segment('fm-nb-rolle-modus', array(
                        'global' => array(FM\Lang::t('einstellungen.nutzer.rolle_modus_global'), FM\Ui\Popup::icon('rolle')),
                        'pro_standort' => array(FM\Lang::t('einstellungen.nutzer.rolle_modus_pro_standort'), FM\Ui\Popup::icon('pin')),
                    ), $vbModus, ' name="rolle_modus"'), array('tag' => 'div'));
            }
            $rollenOptionen = '';
            foreach ($rollenAuswahl as $rWert => $rLabel) {
                $rollenOptionen .= '<option value="' . $esc($rWert) . '"' . (($rWert === $vbRolle) ? ' selected' : '') . '>' . $esc($rLabel) . '</option>' . "\n";
            }
            $rolle .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.rolle'),
                '<select name="rolle" id="fm-nb-rolle"' . ($vbIstRemoteSupport ? ' disabled' : '') . '>' . "\n" . $rollenOptionen . '</select>'
                . '<input type="hidden" name="rolle" id="fm-nb-rolle-versteckt" value="' . $esc($vbRolle) . '"' . ($vbIstRemoteSupport ? '' : ' disabled') . '>',
                array('attr' => ' id="fm-nb-rolle-zeile"', 'pflicht' => true));
            if (count($rollenAuswahl) > 2) {
                // Nur Zeilen fuer bereits zugewiesene Standorte - initNutzerModal()
                // (fm.js) baut sie beim Oeffnen aus data-nutzer-standort-rollen neu
                // auf. Abwesenheit einer Zeile IST kein Zugriff.
                $rolle .= '<div id="fm-nb-standort-rollen" class="fm-standort-rollen-box" hidden>' . "\n"
                    . '<div id="fm-nb-standort-zeilen"></div>' . "\n"
                    . '<label class="fm-form-label"><span class="fm-form-label-text fm-nb-standort-zeile-label">' . FM\Ui\Popup::icon('pin')
                    . $esc(FM\Lang::t('einstellungen.nutzer.standort_hinzufuegen_label')) . '</span>'
                    . '<span class="fm-form-control fm-nb-standort-suche-feld">'
                    . '<input type="text" id="fm-nb-standort-suche" autocomplete="off" data-weitere="' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.standort_weitere')) . '" placeholder="'
                    . $esc(FM\Lang::t('einstellungen.nutzer.standort_hinzufuegen_platzhalter')) . '">'
                    . '<div id="fm-nb-standort-vorschlaege" class="fm-nb-standort-vorschlaege" hidden></div>'
                    . '</span></label>' . "\n" . '</div>' . "\n";
            }

            // Das Support-Konto verwaltet sein Passwort nur ueber Aktivieren -
            // statt der Felder steht dann der Hinweis im Reiter.
            $pw = FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.nutzer.neues_passwort_label'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
                . '<input type="password" name="neues_passwort" id="fm-nb-pw" autocomplete="new-password" placeholder="'
                . $esc(FM\Lang::t('kopf.passwort_mindestens', FM\Auth::MIN_LEN)) . '">'
                . '<span class="fm-status-icon" aria-hidden="true"></span></span>'
                . FM\Ui\Popup::passwortKnoepfe('fm-nb-pw', 'fm-nb-pw-wdh') . '</span>',
                array('attr' => ' id="fm-nb-pw-zeile"' . ($vbIstRemoteSupport ? ' hidden' : '')));
            $pw .= FM\Ui\Popup::zeile(FM\Lang::t('kopf.passwort_wiederholen'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
                . '<input type="password" name="neues_passwort_wdh" id="fm-nb-pw-wdh" autocomplete="new-password">'
                . '<span class="fm-status-icon" aria-hidden="true"></span></span>' . FM\Ui\Popup::knopfPlatz(2) . '</span>',
                array('attr' => ' id="fm-nb-pw-wdh-zeile" data-pop-sperre="fm-nb-pw="' . ($vbIstRemoteSupport ? ' hidden' : '')));
            $pw .= '<p class="fm-form-help" id="fm-nb-pw-hinweis"' . ($vbIstRemoteSupport ? '' : ' hidden') . '>'
                . $esc(FM\Lang::t('einstellungen.nutzer.pw_hinweis_aktivierung')) . '</p>' . "\n";

            $inhalt = FM\Ui\Popup::reiter('nb', array(
                'konto' => array(FM\Lang::t('einstellungen.nutzer.reiter_konto'), FM\Ui\Popup::icon('person')),
                'rolle' => array(FM\Lang::t('einstellungen.gemeinsam.rolle'), FM\Ui\Popup::icon('rolle')),
                'passwort' => array(FM\Lang::t('kopf.reiter_passwort'), FM\Ui\Popup::icon('schluessel')),
            ));
            $inhalt .= '<form id="fm-nb-form" method="post" action="settings.php" class="fm-form-row">' . "\n"
                . '<input type="hidden" name="aktion" value="nutzer_bearbeiten">' . "\n"
                . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">' . "\n"
                . '<input type="hidden" name="user_id" id="fm-nb-user-id" value="' . $vbUserId . '">' . "\n"
                . FM\Ui\Popup::reiterInhalt('nb', 'konto', $konto, true)
                . FM\Ui\Popup::reiterInhalt('nb', 'rolle', $rolle, false)
                . FM\Ui\Popup::reiterInhalt('nb', 'passwort', $pw, false)
                . '</form>' . "\n";
            // Loeschen oeffnet die Loeschabfrage (Vorlage E) fuer den Nutzer
            // im Popup; fm.js setzt beim Oeffnen Id und Adresse. Das
            // Support-Konto ist nicht loeschbar - der Knopf fehlt dort.
            $fuss = FM\Ui\Popup::fuss(
                '<button type="submit" form="fm-nb-form" class="fm-btn" data-pop-absenden>' . $esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>',
                '<button type="button" class="fm-btn fm-btn-danger" id="fm-nb-loeschen"' . ($vbIstRemoteSupport ? ' hidden' : '') . '>'
                . FM\Ui\Layout::iconTrash() . $esc(FM\Lang::t('einstellungen.nutzer.loeschen_knopf')) . '</button>'
            );
            echo FM\Ui\Popup::karte('fm-nutzer-modal', FM\Lang::t('einstellungen.nutzer.bearbeiten_titel'), $inhalt, $fuss, array(
                'offen' => $bearbeitenOffen !== null,
                'meldung' => $vbFehler !== '' ? '<div class="fm-banner fm-banner-danger" id="fm-nb-fehler">' . $esc($vbFehler) . '</div>' : '',
            ));
            // Die Laenge/Wiederholungspruefung selbst ist reines Feedback
            // (FM\Ui\Layout::passwortPruefungSkript()) - Auth::MIN_LEN und
            // der tatsaechliche Abgleich pruefen serverseitig in
            // settings_nutzer_bearbeiten(). Ein leeres Passwortfeld gilt hier
            // wie ueberall in diesem Formular als "unveraendert" - die
            // Symbole zeigen deshalb erst nach dem ersten Zeichen etwas an
            // (dieselbe Funktion wie bei setup.php, kein Sonderfall noetig:
            // eine Laenge von 0 ist immer "ungueltig", das Formular verlangt
            // das Feld aber nicht).
            echo FM\Ui\Layout::passwortPruefungSkript('fm-nb-pw', 'fm-nb-pw-wdh', FM\Auth::MIN_LEN, true);

            // Loeschen-Popup: Sicherheitsabfrage als Popup statt des
            // bisherigen inline confirm() (Nutzerwunsch).
            echo FM\Ui\Popup::loeschabfrage('fm-nutzer-loeschen-modal', array(
                'titel' => FM\Lang::t('einstellungen.nutzer.loeschen_titel'),
                'frage' => FM\Lang::t('loeschen.frage_nutzer'),
                'folgen' => array('anmeldung' => FM\Lang::t('loeschen.folge_anmeldung')),
                'name' => true,
                'knopf' => FM\Lang::t('einstellungen.nutzer.endgueltig_loeschen_knopf'),
                'form' => array('action' => 'settings.php', 'felder' =>
                    '<input type="hidden" name="aktion" value="nutzer_loeschen">'
                    . '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">'
                    . '<input type="hidden" name="user_id" id="fm-nl-user-id" value="">'),
            ));
        }
    }
    } // Ende des Inhaber-Gatters (siehe Kommentar oben an "$istInhaber = ...")


    if ($einmalig !== null && $einmalig['art'] === 'totp_start') {
        echo '<div class="fm-banner fm-banner-info">' . "\n";
        echo '<p>' . FM\Lang::t('einstellungen.nutzer.totp_geheimnis', FM\Ui\Layout::esc($einmalig['gruppen'])) . '</p>' . "\n";
        $qr = FM\Totp::qrSvg($einmalig['uri']);
        if ($qr !== '') {
            echo $qr . "\n";
        }
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="totp_bestaetigen">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<input type="hidden" name="user_id" value="' . (int)$einmalig['user_id'] . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.zwei_faktor_code_app')) . '</span>'
            . '<span class="fm-form-control"><input type="text" name="code" autocomplete="one-time-code" required></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.bestaetigen')) . '</button>' . "\n";
        echo '</form>' . "\n";
        echo '</div>' . "\n";
    }

    if ($einmalig !== null && $einmalig['art'] === 'email_mfa_start') {
        echo '<div class="fm-banner fm-banner-info">' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('kopf.zwei_faktor_code_gesendet')) . '</p>' . "\n";
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="email_mfa_bestaetigen">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<input type="hidden" name="user_id" value="' . (int)$einmalig['user_id'] . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.zwei_faktor_code_mail')) . '</span>'
            . '<span class="fm-form-control"><input type="text" name="code" autocomplete="one-time-code" required></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.bestaetigen')) . '</button>' . "\n";
        echo '</form>' . "\n";
        echo '</div>' . "\n";
    }

    echo '</div>' . "\n"; // .fm-tabpanel nutzer
}

/** Reiter "Sicherheit" der Einstellungsseite, aus settings_seite_rendern(). */
function settings_reiter_sicherheit(
    array $user, string $csrf, string $tab, array $securityCfgAnzeige, bool $securityGesperrt
): void
{
    // Nutzerwunsch 2026-09-06: Sicherheitseinstellungen der Installation,
    // mindestens Inhaber (wie der gesamte Reiter "Systemadministration" seit
    // der Menuepunkt-Sichtbarkeit).
    echo '<div class="fm-tabpanel' . ($tab === 'sicherheit' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="sicherheit">' . "\n";
    if (!FM\Rollen::darf($user, 'inhaber')) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.berechtigung')) . '</p>' . "\n";
    } elseif ($securityGesperrt) {
        // Eigene Ueberschrift statt eines impliziten "der ganze Reiter ist
        // 2FA" (Nutzerwunsch 2026-09-06): der Reiter "Sicherheit" soll
        // kuenftig auch NICHT-2FA-Einstellungen aufnehmen koennen, ohne dass
        // die Gruppierung nachtraeglich unklar wird.
        echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.titel')) . '</h3>' . "\n";
        // Sichtbar, aber schreibgeschuetzt (Nutzerwunsch, wie beim
        // Mailversand): kein Formular, sondern eine reine Anzeige der
        // wirksamen, aus config.php stammenden Werte - auch dem Inhaber,
        // siehe FM\SecurityConfig::locked() und die Sperre in
        // settings_security_config_speichern().
        echo '<p class="fm-form-help">' . FM\Lang::t('einstellungen.sicherheit.gesperrt_hinweis') . '</p>' . "\n";
        $aktivWort = FM\Lang::t('einstellungen.gemeinsam.aktiv');
        $ausWort   = FM\Lang::t('einstellungen.gemeinsam.aus');
        echo '<table class="fm-table fm-table-eigenschaften"><tbody>' . "\n";
        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.email_verfuegbar_label')) . '</td><td>'
            . FM\Ui\Layout::esc(!empty($securityCfgAnzeige['email_2fa_erlaubt']) ? $aktivWort : $ausWort) . '</td></tr>' . "\n";
        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.totp_verfuegbar_label')) . '</td><td>'
            . FM\Ui\Layout::esc(!empty($securityCfgAnzeige['totp_2fa_erlaubt']) ? $aktivWort : $ausWort) . '</td></tr>' . "\n";
        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.erzwingen_label')) . '</td><td>'
            . FM\Ui\Layout::esc(!empty($securityCfgAnzeige['zwei_faktor_erzwingen']) ? $aktivWort : $ausWort) . '</td></tr>' . "\n";
        echo '</tbody></table>' . "\n";
    } else {
        $secEmail = !empty($securityCfgAnzeige['email_2fa_erlaubt']);
        $secTotp  = !empty($securityCfgAnzeige['totp_2fa_erlaubt']);
        $secForce = !empty($securityCfgAnzeige['zwei_faktor_erzwingen']);
        $aktivWort = FM\Lang::t('einstellungen.gemeinsam.aktiv');
        $ausWort   = FM\Lang::t('einstellungen.gemeinsam.aus');
        echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.titel')) . '</h3>' . "\n";
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="security_config_speichern">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        // Generelle Regel (Nutzerwunsch 2026-09-05): genau EIN Hilfetext je
        // Feld, unmittelbar nach dessen .fm-form-label (siehe fm.css,
        // .fm-form-label + .fm-form-help) - ein verstecktes Zusatzfeld
        // gehoert deshalb IN .fm-form-control statt als eigenes Geschwister
        // dazwischen, sonst bricht die CSS-Nachbarschaft und der Text
        // rutscht optisch nicht mehr unter das Formelement.
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.email_verfuegbar_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="email_2fa_erlaubt" value="1" id="fm-sec-email"'
            . ($secEmail ? ' checked' : '') . ($secForce ? ' disabled' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '<span class="fm-switch-label">' . FM\Ui\Layout::esc($secEmail ? $aktivWort : $ausWort) . '</span>'
            // Ein disabled Kontrollkaestchen schickt seinen Wert nicht mit -
            // dieses versteckte Feld traegt ihn stattdessen, damit
            // "erzwingen" das Kaestchen sichtbar UND wirksam auf an haelt.
            . ($secForce ? '<input type="hidden" name="email_2fa_erlaubt" value="1">' : '')
            . '</span></label>' . "\n";
        $secEmailHilfe = FM\Lang::t('einstellungen.sicherheit.email_hilfe')
            . ($secForce ? (' ' . FM\Lang::t('einstellungen.sicherheit.email_hilfe_erzwungen_zusatz')) : '');
        echo '<span class="fm-form-help">' . $secEmailHilfe . '</span>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.totp_verfuegbar_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="totp_2fa_erlaubt" value="1" id="fm-sec-totp"'
            . ($secTotp ? ' checked' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '<span class="fm-switch-label">' . FM\Ui\Layout::esc($secTotp ? $aktivWort : $ausWort) . '</span>'
            . '</span></label>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.totp_hilfe')) . '</span>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.erzwingen_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="zwei_faktor_erzwingen" value="1" id="fm-sec-erzwingen"'
            . ($secForce ? ' checked' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '<span class="fm-switch-label">' . FM\Ui\Layout::esc($secForce ? $aktivWort : $ausWort) . '</span>'
            . '</span></label>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.erzwingen_hilfe')) . '</span>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>' . "\n";
        echo '</form>' . "\n";
        echo '<script>(function () {' . "\n"
            . '  var erzwingen = document.getElementById("fm-sec-erzwingen");' . "\n"
            . '  var email = document.getElementById("fm-sec-email");' . "\n"
            . '  if (!erzwingen || !email) { return; }' . "\n"
            . '  erzwingen.addEventListener("change", function () {' . "\n"
            . '    if (erzwingen.checked) { email.checked = true; }' . "\n"
            . '    email.disabled = erzwingen.checked;' . "\n"
            . '  });' . "\n"
            . '})();</script>' . "\n";
    }
    echo '</div>' . "\n"; // .fm-tabpanel sicherheit
}

/** Reiter "Mailversand" der Einstellungsseite, aus settings_seite_rendern(). */
function settings_reiter_mail(
    array $user, string $csrf, string $tab, array $mailCfg, bool $mailGesperrt, array $reiter
): void
{
    // Nutzerwunsch 2026-09-06: der GESAMTE Reiter ist Inhaber-only, in der
    // staerkeren Stufe des Systemadministrations-Menuepunkts selbst (siehe
    // die Filterung von $reiter weiter oben) - der Reiterkopf fehlt fuer
    // jede andere Rolle bereits komplett, dieser Block wird fuer sie also gar
    // nicht erst erreicht. settings_mail_config_speichern()/-probe() pruefen
    // dieselbe Rolle serverseitig noch einmal nach (Verteidigung in der
    // Tiefe) - ein direkter POST ohne die Oberflaeche greift trotzdem nicht.
    if (FM\Rollen::darf($user, 'inhaber')) {
        echo '<div class="fm-tabpanel' . ($tab === 'mail' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="mail">' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.hinweis')) . '</p>' . "\n";
        $mailBadgeKlasse = !empty($mailCfg['probed_ok']) ? 'fm-badge-ok' : 'fm-badge-warn';
        $mailBadgeText   = !empty($mailCfg['probed_ok'])
            ? FM\Lang::t('einstellungen.mail.status_ok')
            : FM\Lang::t('einstellungen.mail.status_nicht_geprueft');
        echo '<p><span class="fm-badge ' . $mailBadgeKlasse . '">' . FM\Ui\Layout::esc($mailBadgeText) . '</span></p>' . "\n";

        if ($mailGesperrt) {
            // Sichtbar, aber schreibgeschuetzt (Nutzerwunsch): kein Formular,
            // sondern eine reine Anzeige der wirksamen, aus config.php
            // stammenden Werte, siehe FM\MailConfig::locked() und die Sperre
            // in settings_mail_config_speichern(). Das SMTP-Passwort wird
            // hier so wenig gezeigt wie im Formular selbst.
            echo '<p class="fm-form-help">' . FM\Lang::t('einstellungen.mail.gesperrt_hinweis') . '</p>' . "\n";
            echo '<table class="fm-table fm-table-eigenschaften"><tbody>' . "\n";
            echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.absenderadresse_label')) . '</td><td>' . FM\Ui\Layout::esc((string)$mailCfg['from']) . '</td></tr>' . "\n";
            $wegJetzt = (isset($mailCfg['weg']) && $mailCfg['weg'] === 'smtp') ? 'smtp' : 'sendmail';
            echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.versandweg_label')) . '</td><td>'
                . FM\Ui\Layout::esc($wegJetzt === 'smtp' ? FM\Lang::t('einstellungen.mail.versandweg_smtp') : FM\Lang::t('einstellungen.mail.versandweg_sendmail')) . '</td></tr>' . "\n";
            if ($wegJetzt === 'smtp') {
                echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_host_label')) . '</td><td>' . FM\Ui\Layout::esc((string)$mailCfg['smtp_host']) . '</td></tr>' . "\n";
                echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_port_label')) . '</td><td>' . (int)$mailCfg['smtp_port'] . '</td></tr>' . "\n";
                echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_nutzer_label')) . '</td><td>' . FM\Ui\Layout::esc((string)$mailCfg['smtp_user']) . '</td></tr>' . "\n";
                $versJetzt = isset($mailCfg['smtp_verschluesselung']) ? (string)$mailCfg['smtp_verschluesselung'] : 'starttls';
                echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.verschluesselung_label')) . '</td><td>' . FM\Ui\Layout::esc($versJetzt) . '</td></tr>' . "\n";
            }
            echo '</tbody></table>' . "\n";

            // Die Probe testet nur den Versand, sie AENDERT keine Einstellung -
            // deshalb bleibt sie auch bei gesperrter Konfiguration verfuegbar
            // (sonst liesse sich E-Mail als zweiter Faktor mit einer per
            // config.php fest verdrahteten Konfiguration nie einschalten,
            // siehe settings_email_mfa_start()). Kein Eingabefeld noetig -
            // die Zieladresse ist immer die wirksame Absenderadresse
            // (settings_mail_speichern_und_testen() ueberspringt das
            // Speichern bei gesperrter Konfiguration von selbst).
            echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
            echo '<button type="submit" name="aktion" value="mail_testen" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.testmail_knopf')) . '</button>' . "\n";
            echo '</form>' . "\n";
        } else {
            echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
            echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.absenderadresse_label')) . '</span>'
                . '<span class="fm-form-control"><input type="email" name="from" value="' . FM\Ui\Layout::esc((string)$mailCfg['from']) . '"></span></label>' . "\n";
            // Die Wahl des Wegs ist ein eigenes Feld, nicht aus dem Host
            // erschlossen (Task 12): Ein Server, auf dem sendmail
            // funktionieren SOLL, aber nicht funktioniert, muss eine
            // Fehlermeldung geben duerfen, statt still auf einen anderen Weg
            // zu rutschen.
            $wegJetzt = (isset($mailCfg['weg']) && $mailCfg['weg'] === 'smtp') ? 'smtp' : 'sendmail';
            echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.versandweg_label')) . '</span>'
                . '<span class="fm-form-control"><select name="weg" id="fm-mail-weg">'
                . '<option value="sendmail"' . ($wegJetzt === 'sendmail' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.versandweg_sendmail')) . '</option>'
                . '<option value="smtp"' . ($wegJetzt === 'smtp' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.versandweg_smtp')) . '</option>'
                . '</select></span></label>' . "\n";

            // Nur bei "SMTP-Server" gebraucht - eingeblendet per JavaScript
            // weiter unten (fm-mail-smtp-feld); ohne JavaScript bleibt alles
            // sichtbar, dasselbe Prinzip wie der sendmail/SMTP-Umschalter in
            // login.php.
            echo '<label class="fm-form-label fm-mail-smtp-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_host_label')) . '</span>'
                . '<span class="fm-form-control"><input type="text" name="smtp_host" value="' . FM\Ui\Layout::esc((string)$mailCfg['smtp_host']) . '"></span></label>' . "\n";
            echo '<label class="fm-form-label fm-mail-smtp-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_port_label')) . '</span>'
                . '<span class="fm-form-control"><input type="number" name="smtp_port" value="' . (int)$mailCfg['smtp_port'] . '"></span></label>' . "\n";
            echo '<label class="fm-form-label fm-mail-smtp-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_nutzer_label')) . '</span>'
                . '<span class="fm-form-control"><input type="text" name="smtp_user" value="' . FM\Ui\Layout::esc((string)$mailCfg['smtp_user']) . '"></span></label>' . "\n";
            echo '<label class="fm-form-label fm-mail-smtp-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_passwort_label')) . '</span>'
                . '<span class="fm-form-control"><input type="password" name="smtp_pass" value="" autocomplete="new-password"></span></label>' . "\n";
            echo '<p class="fm-form-help fm-mail-smtp-feld">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.passwort_hinweis')) . '</p>' . "\n";
            $versJetzt = isset($mailCfg['smtp_verschluesselung']) ? (string)$mailCfg['smtp_verschluesselung'] : 'starttls';
            echo '<label class="fm-form-label fm-mail-smtp-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.verschluesselung_label')) . '</span>'
                . '<span class="fm-form-control"><select name="smtp_verschluesselung">';
            foreach (array(
                'starttls' => FM\Lang::t('einstellungen.mail.verschluesselung_starttls'),
                'ssl'      => FM\Lang::t('einstellungen.mail.verschluesselung_ssl'),
                'keine'    => FM\Lang::t('einstellungen.mail.verschluesselung_keine'),
            ) as $wert => $text) {
                echo '<option value="' . FM\Ui\Layout::esc($wert) . '"' . ($versJetzt === $wert ? ' selected' : '') . '>'
                    . FM\Ui\Layout::esc($text) . '</option>';
            }
            echo '</select></span></label>' . "\n";

            // "Testmail" speichert zuerst die eingegebene Konfiguration und
            // probt danach GENAU DIE gerade gespeicherte Absenderadresse
            // (settings_mail_speichern_und_testen()) - keine frei waehlbare
            // Zieladresse, kein eigenes Formular mehr.
            echo '<button type="submit" name="aktion" value="mail_config_speichern" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>' . "\n";
            echo '<button type="submit" name="aktion" value="mail_testen" class="fm-btn fm-btn-ghost">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.testmail_knopf')) . '</button>' . "\n";
            echo '</form>' . "\n";

            echo '<script>(function () {' . "\n";
            echo '  var auswahl = document.getElementById("fm-mail-weg");' . "\n";
            echo '  var felder = document.querySelectorAll(".fm-mail-smtp-feld");' . "\n";
            echo '  if (!auswahl) { return; }' . "\n";
            echo '  function aktualisieren() {' . "\n";
            echo '    var istSmtp = auswahl.value === "smtp";' . "\n";
            echo '    felder.forEach(function (f) { f.hidden = !istSmtp; });' . "\n";
            echo '  }' . "\n";
            echo '  auswahl.addEventListener("change", aktualisieren);' . "\n";
            echo '  aktualisieren();' . "\n";
            echo '})();</script>' . "\n";
        }
        echo '</div>' . "\n";
    }
}

/** Reiter "Lizenz" der Einstellungsseite, aus settings_seite_rendern(). */
function settings_reiter_lizenz(
    array $user, string $csrf, string $tab, array $partner, string $aktivesZertifikat, ?array $chartsAnzeige
): void
{
    echo '<div class="fm-tabpanel' . ($tab === 'lizenz' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="lizenz">' . "\n";
    // Nutzerwunsch 2026-09-06: der GESAMTE Reiter ist Inhaber-only, nicht
    // nur das Aktivieren-Formular - unterhalb dieser Rolle ist er komplett
    // gesperrt (dasselbe Muster wie der Reiter "Sicherheit"), auch die
    // reine ANZEIGE (Stufe, Standortzahl, aktueller Schluessel) bleibt sonst
    // fuer jede angemeldete Rolle sichtbar, obwohl eine Lizenzaenderung
    // Schluesselmaterial der ganzen Installation betrifft.
    // settings_lizenz_aktivieren() prueft dieselbe Rolle serverseitig noch
    // einmal nach (Verteidigung in der Tiefe).
    if (!FM\Rollen::darf($user, 'inhaber')) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.berechtigung')) . '</p>' . "\n";
    } else {
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="lizenz_aktivieren">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.einfuegen_label')) . '</span>'
            . '<span class="fm-form-control"><textarea class="fm-code fm-textarea-breit" name="lizenz_zertifikat" rows="3" required></textarea></span></label>' . "\n";
        // Hilfetext statt Platzhalter (Nutzerwunsch) - derselbe Ansatz wie
        // beim Bereitstellungscode in setup.php: ein Platzhalter verschwindet
        // beim Tippen, ein Hilfetext bleibt stehen.
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.hilfetext')) . '</span>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.aktivieren_knopf')) . '</button>' . "\n";
        echo '</form>' . "\n";

        // <hr> vor der Anzeigetabelle, dasselbe Muster wie beim Reiter
        // "Standort Management" vor der Liste aktiver Bereitstellungscodes
        // (fm.css) - ohne sie klebte die Tabelle direkt am Formular.
        echo '<hr>' . "\n";
        if (empty($partner)) {
            echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.kein_partner')) . '</p>' . "\n";
        } else {
            echo '<table class="fm-table fm-table-eigenschaften"><tbody>' . "\n";
            echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.partner_kennung_label')) . '</td><td>' . FM\Ui\Layout::esc((string)$partner['id']) . '</td></tr>' . "\n";
            echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.name')) . '</td><td>' . FM\Ui\Layout::esc((string)$partner['name']) . '</td></tr>' . "\n";
            if (!empty($partner['ca_cert'])) {
                $ca = settings_partner_ca_payload($partner);
                if ($ca === null) {
                    echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.reiter.lizenz')) . '</td><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.nicht_lesbar')) . '</td></tr>' . "\n";
                } else {
                    // OHNE DIESE DREI ZEILEN GIBT ES KEINEN WEG, EIN
                    // "standortgrenze_erreicht" ZU VERSTEHEN: Der Standort
                    // bekommt beim Koppeln nur diesen Fehlercode, und der
                    // Partner sah hier bisher ausschliesslich das Ablaufdatum.
                    // Er haette anrufen muessen, um zu erfahren, dass seine
                    // Stufe schlicht voll ist.
                    $stufe = isset($ca['tier']) ? (string)$ca['tier'] : 'unbekannt';
                    echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.stufe_label')) . '</td><td><span class="fm-badge ' . settings_lizenz_stufe_badge_klasse($stufe) . '">'
                       . FM\Ui\Layout::esc($stufe === 'free' ? FM\Lang::t('einstellungen.lizenz.stufe_free') : ucfirst($stufe)) . '</span></td></tr>' . "\n";

                    $belegt = isset($partner['_standorte']) ? (int)$partner['_standorte'] : 0;
                    if (isset($ca['max_standorte'])) {
                        $max = (int)$ca['max_standorte'];
                        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.standorte_label')) . '</td><td>'
                           . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.standorte_genutzt', $belegt, $max))
                           . '</td></tr>' . "\n";
                    } else {
                        // Ein fehlendes max_standorte heisst UNBEGRENZT, nicht
                        // null (Spec, Abschnitt 1). "0 von 0" waere die
                        // schlechteste denkbare Anzeige fuer genau die Stufe,
                        // die gar keine Grenze hat.
                        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.standorte_label')) . '</td><td>'
                           . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.standorte_unbegrenzt', $belegt))
                           . '</td></tr>' . "\n";
                    }

                    // Unbefristet = exp im Jahr 9999 (fm-cert-manager); als
                    // Datum in Ortszeit stand dort sonst "01.01.10000".
                    $lizenzBis = (int)$ca['exp'] >= 253370764800
                        ? FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.unbefristet'))
                        : FM\Ui\Layout::zeit((int)$ca['exp'], 'date');
                    echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.gueltig_bis_label')) . '</td><td>' . $lizenzBis . '</td></tr>' . "\n";
                    // Automatische Updates (Spec 2026-09-28-server-updates, Abschnitt 6).
                    $updBis = (isset($ca['upd']) && (is_int($ca['upd']) || is_float($ca['upd']))) ? (int)$ca['upd'] : null;
                    echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('update.lizenz_bis')) . '</td><td>'
                        . ($updBis !== null ? FM\Ui\Layout::zeit($updBis, 'date') : FM\Ui\Layout::esc(FM\Lang::t('update.lizenz_nur_manuell')))
                        . '</td></tr>' . "\n";
                }
            }
            // Nutzerwunsch 2026-09-06: derselbe Tabellenzeile wie die uebrigen
            // Lizenzdaten, nicht ein eigener Block darunter. Zeigt den
            // WIRKSAMEN Schluessel (aus config.php, nicht die Datenbank-Kopie in
            // fm_partner - beide sollten zwar uebereinstimmen, aber config.php
            // ist die tatsaechlich von Enroll/Hello benutzte Quelle), damit der
            // Partner ihn leicht an den eigenen Ansprechpartner weitergeben
            // kann, wenn ein Upgrade gewuenscht ist - fm-cert-manager (Reissue)
            // braucht dafuer nur diesen einen Wert. Unabhaengig vom
            // Ergebnis der Zertifikatsdekodierung oben: gilt auch, wenn sich
            // die Datenbank-Kopie einmal nicht lesen liesse.
            if ($aktivesZertifikat !== '') {
                echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.aktueller_schluessel_label')) . '</td><td>'
                    . '<div class="fm-code-zeile">'
                    . '<pre class="fm-code" id="fm-aktueller-schluessel">' . FM\Ui\Layout::esc($aktivesZertifikat) . '</pre>'
                    . settings_kopieren_knopf('fm-aktueller-schluessel')
                    . '</div>'
                    . '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.aktueller_schluessel_hilfetext')) . '</span>'
                    . '</td></tr>' . "\n";
            }
            echo '</tbody></table>' . "\n";
        }
        // Chart-Grenzen (nur Enterprise; $chartsAnzeige ist sonst null).
        if ($chartsAnzeige !== null) {
            $cGesperrt = !empty($chartsAnzeige['gesperrt']);
            $cW = isset($chartsAnzeige['werte']) && is_array($chartsAnzeige['werte']) ? $chartsAnzeige['werte'] : array();
            echo '<hr>' . "\n";
            echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.charts_titel')) . '</h3>' . "\n";
            if ($cGesperrt) {
                echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('chart.gesperrt')) . '</p>' . "\n";
            }
            echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
            echo '<input type="hidden" name="aktion" value="charts_speichern">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
            foreach (array('max_werte' => 'chart.grenze_max', 'detail_tage' => 'chart.grenze_detail', 'stunden_tage' => 'chart.grenze_stunden') as $f => $lk) {
                $v = $cW[$f] ?? null;
                echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t($lk)) . '</span>'
                    . '<span class="fm-form-control"><input type="number" name="' . $f . '" min="0" value="'
                    . FM\Ui\Layout::esc($v === null ? '0' : (string)(int)$v) . '"' . ($cGesperrt ? ' disabled' : '') . '></span></label>' . "\n";
            }
            if (!$cGesperrt) {
                echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>' . "\n";
            }
            echo '</form>' . "\n";
        }
    }
    echo '</div>' . "\n";
}

/** Reiter "Updates" der Einstellungsseite, aus settings_seite_rendern(). */
function settings_reiter_updates(string $csrf, string $tab, array $reiter, ?array $updatesAnzeige): void
{
    // Wie "Mail": unterhalb von Inhaber gibt es den Reiter nicht einmal.
    if (isset($reiter['updates'])) {
        echo '<div class="fm-tabpanel' . ($tab === 'updates' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="updates">' . "\n";
        if ($updatesAnzeige !== null) {
            echo FM\Ui\UpdatesReiter::html($updatesAnzeige, $csrf);
        } else {
            echo '<div class="fm-banner fm-banner-danger">' . FM\Ui\Layout::esc(FM\Lang::t('update.code.intern')) . '</div>' . "\n";
        }
        echo '<script src="assets/updates.js?v=' . FM\Ui\Layout::assetVersion('updates.js') . '" defer data-fm-neu-binden></script>' . "\n";
        echo '</div>' . "\n";
    }
}

/**
 * Abschluss einer Aktion nach Post/Redirect/Get: Meldung als Flash, Weiter
 * auf den Reiter, Ende des Aufrufs. Ohne Fehlercode gilt 'fehler'.
 */
function settings_prg(PDO $pdo, string $sid, array $r, string $okMsg, string $tab): void
{
    $msg = $r['ok'] ? $okMsg : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
    $flash = array('banner_msg' => $msg);
    // Ursache einer gescheiterten Testmail (Text aus FM\Mailer) im Platz
    // banner_name, den FM\Ui\Layout::flashLesen() schon zurueckgibt.
    if (!$r['ok'] && $msg === 'versand' && isset($r['error']) && (string)$r['error'] !== '') {
        $flash['banner_name'] = (string)$r['error'];
    }
    FM\Session::setFlash($pdo, $sid, $flash);
    header('Location: settings.php?tab=' . rawurlencode($tab));
    exit;
}

// ============================================================
// HTTP-Hauptteil. FM_SETTINGS_TESTMODUS wird vom Testlaeufer VOR dem Laden
// dieser Datei gesetzt, damit er nur die Funktionsdefinitionen bekommt.
// ============================================================
if (!defined('FM_SETTINGS_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    // Wendet neue schema/*.sql-Dateien an, falls noch nicht geschehen (siehe
    // 012_deploy_code.sql) - ausserhalb von setup.php gibt es sonst keinen
    // Weg, eine bereits eingerichtete Installation nachzuziehen (kein Cron
    // auf Shared Hosting). Ohne ausstehende Datei nur eine Abfrage gegen
    // fm_meta, erst dann Sperre und DDL (FM\Db::migrateWennNoetig()).
    FM\Db::migrateWennNoetig($pdo);

    // Regel 1: Sitzung zuerst.
    $chk  = FM\Ui\Layout::requireSession($pdo);
    $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);

    $sid  = FM\Ui\Layout::sid();
    $csrf = FM\Ui\Layout::csrfToken($sid);
    $now  = time();

    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $wer = array(
        'id' => (int)$chk['user_id'], 'email' => isset($user['email']) ? (string)$user['email'] : '',
        'herkunft' => $herkunft, 'rolle' => isset($user['rolle']) ? (string)$user['rolle'] : '',
    );

    $einmalig = null;
    // Nutzerwunsch: bei einem Fehler im Bearbeiten-Popup bleibt das Popup
    // offen und zeigt den Fehler selbst - siehe 'nutzer_bearbeiten' unten.
    $bearbeitenOffen = null;
    // Ergebniscode und "Mein Konto"-Flash teilen sich denselben
    // Sitzungs-Slot, EINMAL gelesen (FM\Ui\Layout::flashLesen()) - $msg
    // steht seit Nutzerwunsch nicht mehr in der Adresse (?msg=...), $tab
    // bleibt dort (reine Navigation, verlinkbar).
    $flash    = FM\Ui\Layout::flashLesen($pdo);
    $msg      = $flash['msg'];
    $tab      = (isset($_GET['tab']) && in_array($_GET['tab'], SETTINGS_REITER, true)) ? (string)$_GET['tab'] : 'standort';

    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $aktion   = isset($_POST['aktion']) ? (string)$_POST['aktion'] : '';
        $csrfIst  = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';

        switch ($aktion) {
            case 'standort_anlegen':
                $baseUrl  = isset($cfg['base_url']) ? (string)$cfg['base_url'] : '';
                $caCert   = isset($cfg['ca_cert']) ? (string)$cfg['ca_cert'] : '';
                $srvChain = isset($cfg['srv_chain']) ? (string)$cfg['srv_chain'] : '';
                // Drei Wege (mehrere Gateways je Standort): neuer Standort,
                // Gateway hinzufuegen, Gateway ersetzen.
                $weg = (string)($_POST['weg'] ?? 'standort');
                if ($weg === 'hinzufuegen' || $weg === 'ersetzen') {
                    $r = settings_gateway_code(
                        $pdo, $chk, $csrf, $csrfIst, $wer, $weg, (string)($_POST['ziel_site'] ?? ''),
                        (string)($_POST['ziel_geraet'] ?? ''), $baseUrl, $caCert, $srvChain, $now
                    );
                } else {
                    $weg = 'standort';
                    $r = settings_standort_anlegen(
                        $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['name'] ?? ''),
                        $baseUrl, $caCert, $srvChain, $now,
                        (string)($_POST['tresor'] ?? ''), (string)($_POST['site_id'] ?? '')
                    );
                }
                $tab = 'standort';
                // Ergebnis und Fehler bleiben im Popup (Popup-Redesign
                // 2026-09-30): der Code im offenen Ergebnis-Popup, ein
                // Fehler oben im wieder geoeffneten Anlegen-Popup.
                if ($r['ok']) {
                    $einmalig = array(
                        'art' => 'bereitstellungscode', 'code' => $r['deploy_code'],
                        'name' => $weg === 'standort' ? trim((string)($_POST['name'] ?? '')) : (string)$r['name'],
                        'weg' => $weg, 'expires' => (int)$r['expires'],
                        'hinweis' => !empty($r['name_vergeben']) ? settings_msg_banner('standort_name_vergeben')['text'] : '',
                    );
                } else {
                    $einmalig = array(
                        'art' => 'code_neu_fehler', 'weg' => $weg, 'name' => (string)($_POST['name'] ?? ''),
                        'ziel_site' => (string)($_POST['ziel_site'] ?? ''), 'ziel_geraet' => (string)($_POST['ziel_geraet'] ?? ''),
                        'fehler' => settings_msg_banner(($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler')['text'],
                    );
                }
                break;

            case 'nutzer_anlegen':
                $standortRollenNeuPost = array();
                if (isset($_POST['standort_rolle']) && is_array($_POST['standort_rolle'])) {
                    foreach ($_POST['standort_rolle'] as $sidNeu => $rolleWertNeu) {
                        if (is_string($sidNeu) && is_string($rolleWertNeu) && $rolleWertNeu !== '') {
                            $standortRollenNeuPost[$sidNeu] = $rolleWertNeu;
                        }
                    }
                }
                $r = settings_nutzer_anlegen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['email'] ?? ''),
                    (string)($_POST['passwort'] ?? ''), (string)($_POST['passwort_wdh'] ?? ''),
                    (string)($_POST['rolle'] ?? ''), $now, (string)($_POST['name'] ?? ''), $cfg,
                    (string)($_POST['rolle_modus'] ?? 'global'), $standortRollenNeuPost
                );
                if ($r['ok']) {
                    FM\Session::setFlash($pdo, $sid, array('banner_msg' => 'nutzer_angelegt'));
                    header('Location: settings.php?tab=nutzer');
                    exit;
                }
                // Wie bei "Nutzer bearbeiten": ein Fehler bleibt im Popup,
                // das mit den Eingaben (ausser Passwoertern) wieder aufgeht.
                $tab = 'nutzer';
                $einmalig = array(
                    'art' => 'nutzer_neu_fehler', 'name' => (string)($_POST['name'] ?? ''),
                    'email' => (string)($_POST['email'] ?? ''), 'rolle' => (string)($_POST['rolle'] ?? ''),
                    'rolle_modus' => (string)($_POST['rolle_modus'] ?? 'global'), 'standort_rollen' => $standortRollenNeuPost,
                    'fehler' => settings_msg_banner(($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler')['text'],
                );
                break;

            case 'nutzer_bearbeiten':
                $standortRollenPost = array();
                if (isset($_POST['standort_rolle']) && is_array($_POST['standort_rolle'])) {
                    // Nicht $sid: das ist die Sitzungs-ID fuer setFlash() unten.
                    foreach ($_POST['standort_rolle'] as $siteIdPost => $rolleWert) {
                        if (is_string($siteIdPost) && is_string($rolleWert) && $rolleWert !== '') {
                            $standortRollenPost[$siteIdPost] = $rolleWert;
                        }
                    }
                }
                $r = settings_nutzer_bearbeiten(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0),
                    (string)($_POST['name'] ?? ''), (string)($_POST['email'] ?? ''),
                    (string)($_POST['rolle'] ?? ''), (string)($_POST['aktiv'] ?? '') === '1',
                    (string)($_POST['neues_passwort'] ?? ''), (string)($_POST['neues_passwort_wdh'] ?? ''), $now, $cfg,
                    (string)($_POST['rolle_modus'] ?? 'global'), $standortRollenPost
                );
                $tab = 'nutzer';
                if ($r['ok'] && $r['passwort'] !== '') {
                    // Wie nutzer_aktivieren(): kein Redirect, das eingebaute
                    // Support-Konto bekommt sein neues Klartextpasswort nur
                    // genau jetzt zu sehen.
                    $einmalig = array(
                        'art' => 'nutzer_aktiviert', 'passwort' => $r['passwort'],
                        'user_id' => (int)($_POST['user_id'] ?? 0),
                    );
                    $msg = 'nutzer_bearbeitet';
                } elseif ($r['ok']) {
                    FM\Session::setFlash($pdo, $sid, array('banner_msg' => 'nutzer_bearbeitet'));
                    header('Location: settings.php?tab=nutzer');
                    exit;
                } else {
                    // Nutzerwunsch: ein Fehler bleibt IM Popup sichtbar, das
                    // Popup bleibt offen und die eingegebenen Werte (ausser
                    // Passwoertern) bleiben erhalten - kein Redirect, sondern
                    // direktes Rendern derselben Anfrage.
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                    $bearbeitenOffen = array(
                        'user_id' => (int)($_POST['user_id'] ?? 0),
                        'name'    => (string)($_POST['name'] ?? ''),
                        'email'   => (string)($_POST['email'] ?? ''),
                        'rolle'   => (string)($_POST['rolle'] ?? ''),
                        'aktiv'   => (string)($_POST['aktiv'] ?? '') === '1',
                        'fehler'  => settings_msg_banner($msg)['text'],
                    );
                    $msg = '';
                }
                break;

            case 'eigenes_konto_bearbeiten':
                // Erreichbar von JEDER Seite aus (Ui\Layout::head()), nicht
                // nur von settings.php - der Rueckweg kommt deshalb aus dem
                // Formular selbst (settings_zurueck_pfad() validiert ihn
                // gegen einen Open-Redirect), nicht aus einem festen Ziel.
                $rEigen = settings_eigenes_konto_bearbeiten(
                    $pdo, $chk, $csrf, $csrfIst, $wer,
                    (string)($_POST['name'] ?? ''), (string)($_POST['email'] ?? ''),
                    (string)($_POST['aktuelles'] ?? ''), (string)($_POST['neues_passwort'] ?? ''),
                    (string)($_POST['neues_passwort_wdh'] ?? ''), (string)($_POST['zwei_faktor_code'] ?? ''),
                    $sid, $now
                );
                $zurueckZiel = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));
                // Nutzerwunsch 2026-09-06 (Nachtrag): eine geaenderte Adresse
                // bei aktivem E-Mail-2FA wird NICHT sofort gespeichert - erst
                // ein Code an die NEUE Adresse, Bestaetigung im selben Popup
                // (schritt), genau wie bei der Zwei-Faktor-Einrichtung selbst.
                if (!empty($rEigen['email_bestaetigung_noetig'])) {
                    FM\Mailcode::senden($pdo, $cfg, array('email' => $rEigen['email_bestaetigung_noetig']), $sid, $now);
                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'schritt' => 'email_aendern_code'));
                    header('Location: ' . $zurueckZiel);
                    exit;
                }
                if ($rEigen['ok'] && isset($_POST['sprache'])) {
                    settings_sprache_speichern($pdo, $wer, (string)$_POST['sprache']);
                }
                $msgEigen = $rEigen['ok'] ? 'ok' : (($rEigen['fehlercode'] !== '') ? $rEigen['fehlercode'] : 'fehler');
                // Nutzerwunsch: weder der Meldungscode noch die eingegebenen
                // Werte duerfen ueber die Adresse laufen (Klartext in URL,
                // Browserverlauf, Server-Log) - stattdessen ein kurzlebiger
                // Flash in der Sitzung (FM\Session::setFlash(), gelesen und
                // sofort geloescht von Ui\Layout::kontoFlashLesen() beim
                // naechsten Aufruf). Die Adresse bleibt exakt $zurueckZiel,
                // z.B. weiterhin "?tab=nutzer" - verlinkbar, reload-fest.
                // Passwoerter gehen NIE in den Flash, nur Name/E-Mail.
                FM\Session::setFlash($pdo, $sid, array(
                    'offen' => !$rEigen['ok'],
                    'msg'   => $msgEigen,
                    'name'  => (string)($_POST['name'] ?? ''),
                    'email' => (string)($_POST['email'] ?? ''),
                ));
                header('Location: ' . $zurueckZiel);
                exit;

            case 'zwei_faktor_email_aendern_bestaetigen':
                // Schritt 2 der E-Mail-Aenderung bei aktivem E-Mail-2FA (s.o.)
                // - die Zieladresse kommt NICHT aus dem Formular, sondern aus
                // dem Codedatensatz selbst (FM\Mailcode::ziel(), innerhalb
                // der Funktion aufgerufen).
                $rEmailAendern = settings_eigenes_konto_email_aendern_bestaetigen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, $sid, (string)($_POST['code'] ?? ''), $now
                );
                $zurueckEmailAendern = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));
                if ($rEmailAendern['ok']) {
                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'msg' => 'ok'));
                } else {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'schritt' => 'email_aendern_code',
                        'msg' => ($rEmailAendern['fehlercode'] !== '') ? $rEmailAendern['fehlercode'] : 'fehler',
                    ));
                }
                header('Location: ' . $zurueckEmailAendern);
                exit;

            case 'nutzer_rolle_setzen':
                $r = settings_nutzer_rolle_setzen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0),
                    (string)($_POST['rolle'] ?? ''), $now
                );
                settings_prg($pdo, $sid, $r, 'rolle_gesetzt', 'nutzer');

            case 'nutzer_aktivieren':
                $r = settings_nutzer_aktivieren($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now, $cfg);
                if ($r['ok'] && $r['passwort'] !== '') {
                    // Kein Redirect (wie totp_start/standort_anlegen): das
                    // Klartextpasswort gibt es nur genau jetzt (ausschliesslich
                    // beim eingebauten Support-Konto, siehe FM\Auth::
                    // aktivieren()) - ein Redirect wuerde es verwerfen, bevor
                    // es je gezeigt wurde.
                    $tab = 'nutzer';
                    $einmalig = array(
                        'art' => 'nutzer_aktiviert', 'passwort' => $r['passwort'],
                        'user_id' => (int)($_POST['user_id'] ?? 0),
                    );
                } elseif ($r['ok']) {
                    // Ein gewoehnliches Konto: nur state wechselt, kein neues
                    // Passwort - ganz normaler Redirect wie bei
                    // nutzer_deaktivieren/nutzer_rolle_setzen.
                    FM\Session::setFlash($pdo, $sid, array('banner_msg' => 'nutzer_aktiviert'));
                    header('Location: settings.php?tab=nutzer');
                    exit;
                } else {
                    $tab = 'nutzer';
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                }
                break;

            case 'nutzer_deaktivieren':
                $r = settings_nutzer_deaktivieren($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now);
                settings_prg($pdo, $sid, $r, 'nutzer_deaktiviert', 'nutzer');

            case 'nutzer_loeschen':
                $r = settings_nutzer_loeschen($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now);
                settings_prg($pdo, $sid, $r, 'nutzer_geloescht', 'nutzer');

            case 'passwort_aendern':
                $r = settings_passwort_aendern(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0),
                    (string)($_POST['aktuelles'] ?? ''), (string)($_POST['neu'] ?? ''), $now
                );
                settings_prg($pdo, $sid, $r, 'passwort_geaendert', 'nutzer');

            case 'totp_start':
                $r = settings_totp_start($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now, $cfg);
                $tab = 'nutzer';
                if ($r['ok']) {
                    $einmalig = array(
                        'art' => 'totp_start', 'secret' => $r['secret'], 'uri' => $r['uri'],
                        'gruppen' => $r['gruppen'], 'user_id' => (int)($_POST['user_id'] ?? 0),
                    );
                } else {
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                }
                break;

            case 'totp_bestaetigen':
                $r = settings_totp_bestaetigen($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), (string)($_POST['code'] ?? ''), $now, $cfg);
                $tab = 'nutzer';
                if ($r['ok']) {
                    $einmalig = array('art' => 'recovery', 'codes' => $r['recovery']);
                } else {
                    $msg = ($r['fehlercode'] === 'code') ? 'mfacode' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                }
                break;

            case 'email_mfa_start':
                $r = settings_email_mfa_start($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $cfg, $sid, $now);
                $tab = 'nutzer';
                if ($r['ok']) {
                    $einmalig = array('art' => 'email_mfa_start', 'user_id' => (int)($_POST['user_id'] ?? 0));
                } else {
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                }
                break;

            case 'email_mfa_bestaetigen':
                $r = settings_email_mfa_bestaetigen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $sid,
                    (string)($_POST['code'] ?? ''), $now, $cfg
                );
                $tab = 'nutzer';
                if ($r['ok']) {
                    $einmalig = array('art' => 'recovery', 'codes' => $r['recovery']);
                } else {
                    $msg = ($r['fehlercode'] === 'code') ? 'mfacode' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                }
                break;

            case 'mfa_deaktivieren':
                // Einziger Aufrufer ist Ui\Layout::eigenesKontoModal() (das
                // globale Kopf-Popup, von JEDER Seite aus erreichbar) - der
                // Rueckweg fuehrt deshalb ueber "zurueck", nicht fest nach
                // settings.php: sonst risse "Abschalten" den Nutzer von
                // seiner aktuellen Seite (z.B. index.php) weg.
                $r = settings_mfa_deaktivieren($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now, $cfg);
                $msgMfaAus = $r['ok'] ? 'mfa_deaktiviert' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('offen' => true, 'msg' => $msgMfaAus));
                header('Location: ' . settings_zurueck_pfad((string)($_POST['zurueck'] ?? '')));
                exit;

            // Die vier folgenden Aktionen fuehren den zweiten Faktor direkt
            // im "Mein Konto"-Popup ein (Nutzerwunsch 2026-09-06, Nachtrag) -
            // dieselbe Geschaeftslogik wie totp_start()/totp_bestaetigen()/
            // email_mfa_start()/email_mfa_bestaetigen() (Reiter "Nutzer",
            // fuer einen Inhaber, der einen ANDEREN Nutzer einrichtet - siehe
            // dortige Handhabung mit $tab/$einmalig), nur mit einem anderen
            // Rueckweg: ueber "zurueck" + Flash zurueck zur AKTUELLEN Seite,
            // statt fest nach settings.php?tab=nutzer.
            case 'zwei_faktor_totp_start':
                $r = settings_totp_start($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now, $cfg);
                $zurueck2fa = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));
                if ($r['ok']) {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'schritt' => 'totp_code', 'uri' => $r['uri'], 'gruppen' => $r['gruppen'],
                    ));
                } else {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'msg' => ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler',
                    ));
                }
                header('Location: ' . $zurueck2fa);
                exit;

            case 'zwei_faktor_totp_bestaetigen':
                $r = settings_totp_bestaetigen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), (string)($_POST['code'] ?? ''), $now, $cfg
                );
                $zurueck2fa = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));
                if ($r['ok']) {
                    // Nutzerwunsch 2026-09-06 (Nachtrag): keine Wiederherstellungscodes
                    // in diesem Popup - "nicht noetig". Die Nutzer-Tab-Aktion
                    // (settings_totp_bestaetigen()/-email_mfa_bestaetigen()) erzeugt
                    // sie weiterhin (Spec 7.0.1), nur $einmalig zeigt sie dort noch.
                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'msg' => 'mfa_aktiviert'));
                } elseif ($r['fehlercode'] === 'code') {
                    // Nutzerwunsch 2026-09-06 (Nachtrag): ein falscher Code
                    // schliesst die Box NICHT, sie bleibt mit einer
                    // Fehlermeldung DARIN stehen - das bereits gespeicherte
                    // Geheimnis wird dafuer erneut zu URI/Gruppen aufbereitet,
                    // NICHT neu erzeugt (das wuerde den schon gescannten
                    // QR-Code entwerten).
                    $userRoh2fa = settings_nutzer_roh($pdo, (int)($_POST['user_id'] ?? 0));
                    $secretRoh2fa = (!empty($userRoh2fa) && !empty($userRoh2fa['totp_secret'])) ? (string)$userRoh2fa['totp_secret'] : '';
                    if ($secretRoh2fa !== '') {
                        FM\Session::setFlash($pdo, $sid, array(
                            'offen' => true, 'schritt' => 'totp_code', 'msg' => 'code',
                            'uri' => FM\Totp::uri($secretRoh2fa, (string)$userRoh2fa['email'], 'SmartFleet'),
                            'gruppen' => FM\Totp::gruppen($secretRoh2fa),
                        ));
                    } else {
                        FM\Session::setFlash($pdo, $sid, array('offen' => true, 'msg' => 'code'));
                    }
                } else {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'msg' => ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler',
                    ));
                }
                header('Location: ' . $zurueck2fa);
                exit;

            case 'zwei_faktor_email_start':
                $r = settings_email_mfa_start($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $cfg, $sid, $now);
                $zurueck2fa = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));
                if ($r['ok']) {
                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'schritt' => 'email_code'));
                } else {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'msg' => ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler',
                    ));
                }
                header('Location: ' . $zurueck2fa);
                exit;

            case 'zwei_faktor_email_bestaetigen':
                $r = settings_email_mfa_bestaetigen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $sid, (string)($_POST['code'] ?? ''), $now, $cfg
                );
                $zurueck2fa = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));
                if ($r['ok']) {
                    // Nutzerwunsch 2026-09-06 (Nachtrag): keine Wiederherstellungscodes
                    // in diesem Popup - "nicht noetig". Die Nutzer-Tab-Aktion
                    // (settings_totp_bestaetigen()/-email_mfa_bestaetigen()) erzeugt
                    // sie weiterhin (Spec 7.0.1), nur $einmalig zeigt sie dort noch.
                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'msg' => 'mfa_aktiviert'));
                } elseif ($r['fehlercode'] === 'code') {
                    // Wie beim TOTP-Pendant (s.o.): ein falscher Code
                    // schliesst die Box nicht, sondern zeigt die
                    // Fehlermeldung DARIN.
                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'schritt' => 'email_code', 'msg' => 'code'));
                } else {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'msg' => ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler',
                    ));
                }
                header('Location: ' . $zurueck2fa);
                exit;

            case 'security_config_speichern':
                $r = settings_security_config_speichern($pdo, $chk, $csrf, $csrfIst, $wer, $_POST, $cfg, $now);
                settings_prg($pdo, $sid, $r, 'security_config_gespeichert', 'sicherheit');

            case 'charts_speichern':
                $msg = settings_charts_speichern($pdo, $chk, $csrf, $csrfIst, $wer, $cfg, $_POST, $now);
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=lizenz');
                exit;

            case 'mail_config_speichern':
                $r = settings_mail_config_speichern($pdo, $chk, $csrf, $csrfIst, $wer, $_POST, $cfg, $now);
                settings_prg($pdo, $sid, $r, 'mail_config_gespeichert', 'mail');

            case 'mail_testen':
                $r = settings_mail_speichern_und_testen($pdo, $chk, $csrf, $csrfIst, $wer, $_POST, $cfg, $now);
                settings_prg($pdo, $sid, $r, 'mail_ok', 'mail');

            case 'notzugang_beenden':
                $r = settings_notzugang_beenden($pdo, $chk, $csrf, $csrfIst, $wer, $now);
                settings_prg($pdo, $sid, $r, 'notzugang_beendet', $tab);

            case 'bereitstellungscode_loeschen':
                $r = settings_bereitstellungscode_loeschen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['token_hash'] ?? ''), $now
                );
                settings_prg($pdo, $sid, $r, 'bereitstellungscode_geloescht', 'standort');

            case 'standort_bearbeiten':
                $r = settings_standort_bearbeiten(
                    $pdo, $chk, $csrf, $csrfIst, $wer,
                    (string)($_POST['site'] ?? ''), (string)($_POST['name'] ?? ''),
                    (string)($_POST['aktiv'] ?? '') === '1', $now
                );
                settings_prg($pdo, $sid, $r, 'standort_bearbeitet', 'standort');

            case 'standort_loeschen':
                $r = settings_standort_loeschen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['site'] ?? ''),
                    isset($cfg['storage_dir']) ? (string)$cfg['storage_dir'] : '', $now
                );
                settings_prg($pdo, $sid, $r, 'standort_geloescht', 'standort');

            case 'standort_code_neu':
                // KEIN Redirect (wie standort_anlegen/lizenz_aktivieren): der
                // frische Bereitstellungscode ist einmalig gezeigt ($einmalig)
                // und ginge bei einem Redirect verloren.
                $baseUrl  = isset($cfg['base_url']) ? (string)$cfg['base_url'] : '';
                $caCert   = isset($cfg['ca_cert']) ? (string)$cfg['ca_cert'] : '';
                $srvChain = isset($cfg['srv_chain']) ? (string)$cfg['srv_chain'] : '';
                $r = settings_standort_code_erneuern(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['site'] ?? ''),
                    $baseUrl, $caCert, $srvChain, $now
                );
                $tab = 'standort';
                if ($r['ok']) {
                    $siteNeu = (new FM\Store($pdo))->siteById((string)($_POST['site'] ?? ''));
                    $einmalig = array(
                        'art' => 'bereitstellungscode', 'code' => $r['deploy_code'],
                        'name' => is_array($siteNeu) && isset($siteNeu['name']) ? (string)$siteNeu['name'] : '',
                        'expires' => (int)$r['expires'],
                    );
                } else {
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                }
                break;

            case 'lizenz_aktivieren':
                // KEIN Redirect (Post-Redirect-Get) hier, anders als bei den
                // Aktionen oben: schlaegt das Schreiben von config.php fehl,
                // muss der Partner die zwei Ersatzzeilen zum Selbst-Einfuegen
                // sehen ($einmalig, dasselbe Muster wie beim
                // Bereitstellungscode) - ein Redirect wuerde sie verlieren.
                $r = settings_lizenz_aktivieren(
                    $pdo, $chk, $csrf, $csrfIst, $wer,
                    (string)($_POST['lizenz_zertifikat'] ?? ''), $cfg, __DIR__ . '/../config.php', $now
                );
                $tab = 'lizenz';
                if ($r['ok']) {
                    $msg = 'lizenz_aktiviert';
                } else {
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                    if (!empty($r['manuell'])) {
                        $einmalig = array('art' => 'lizenz_manuell', 'text' => $r['manuell']);
                    }
                }
                break;

            default:
                $msg = 'fehler';
        }
    }

    // rolle MUSS mit: Ohne die Spalte bliebe die Rollenanzeige leer, und das
    // Auswahlfeld haette keine Vorbelegung - ein Klick auf "Rolle setzen", ohne
    // es anzufassen, stufte den Nutzer auf die erste Option herab. Gefunden im
    // Abschluss-Review, unbemerkt geblieben, weil auch die Testdaten kein
    // rolle-Feld trugen.
    $nutzerListe     = $pdo->query('SELECT id, name, email, mfa_typ, rolle, rolle_modus, state FROM fm_puser ORDER BY name')->fetchAll();
    // Rollen pro Standort (2026-09-17): settings_seite_rendern() bekommt
    // KEIN $pdo (reine Renderfunktion, wie der Rest dieser Datei) - die
    // Standort-Zuweisungen fuer das Bearbeiten-Popup werden deshalb HIER,
    // wo $pdo noch verfuegbar ist, je Nutzer vorab ermittelt und der Zeile
    // beigelegt, statt sie erst beim Rendern nachzuschlagen.
    // Lizenzstufe einmal fuer die Anzeige, erst nach den Aktionen
    // ('lizenz_aktivieren' rendert ohne Redirect weiter, M17).
    $stufeSeite = FM\Lizenz::stufeDesPartners($pdo);
    foreach (FM\Rollen::standorteVieler($nutzerListe, $pdo, $stufeSeite) as $k => $rollen) {
        $nutzerListe[$k]['_standort_rollen'] = $rollen;
    }
    // loadEffective() statt load(): bei gesperrter Konfiguration (config.php)
    // zeigt die Seite sonst einen veralteten fm_meta-Wert an, der gar nicht
    // mehr wirkt - siehe FM\MailConfig::loadEffective().
    $mailCfg         = FM\MailConfig::loadEffective($pdo, $cfg);
    $mailGesperrt    = FM\MailConfig::locked($cfg);
    // $standorte: der Reiter "Backup-Erwartung", der diesen Parameter
    // fuellte, ist seit 2026-09-06 komplett entfallen (Backup ist je
    // Standort immer verfuegbar, siehe site.php). Der Parameter selbst
    // bleibt aus Vorsicht bestehen (siehe t_49_settings.php) statt jeden
    // Aufrufer von settings_seite_rendern() umzunummerieren.
    $standorte       = array();
    $standorteListe  = settings_standorte_liste($pdo);
    $offeneCodes     = settings_offene_bereitstellungscodes($pdo, $now);
    $partner         = settings_partner_laden($pdo);
    // $cfg mitgeben (Review-Befund 1a): steht in config.php ausdruecklich
    // notzugang => false, verschwindet der Banner sofort, unabhaengig vom
    // Datenbankzustand - konsistent mit login_haupt()s Sperrentscheidung.
    $notzugangAktiv  = FM\Notzugang::aktiv($pdo, $now, $cfg);

    // Frisch von der Platte, NICHT das zu Beginn dieser Anfrage geladene
    // (und seither zwischengespeicherte) $cfg: 'lizenz_aktivieren' schreibt
    // config.php und rendert die Seite danach OHNE Redirect (siehe dortigen
    // Fallkommentar) - mit dem alten $cfg zeigte die Anzeige direkt nach
    // einer erfolgreichen Aktivierung noch den VORHERIGEN Schluessel.
    $aktivesZertifikat = '';
    try {
        $cfgFrisch = FM\Config::load(__DIR__ . '/../config.php');
        $aktivesZertifikat = settings_ca_cert_ermitteln(
            isset($cfgFrisch['ca_cert']) ? (string)$cfgFrisch['ca_cert'] : '',
            isset($cfgFrisch['srv_chain']) ? (string)$cfgFrisch['srv_chain'] : ''
        );
    } catch (\Throwable $e) {
        // Anzeige bleibt leer - eine kaputte config.php darf die
        // Einstellungsseite nicht mitreissen, das waere schlimmer als ein
        // fehlendes Anzeigefeld.
    }

    // Chart-Grenzen: nur fuer den Inhaber und nur mit Enterprise-Lizenz.
    $chartsAnzeige = null;
    try {
        $cStufe = $stufeSeite;
        if ($cStufe === 'enterprise' && FM\Rollen::darf($user, 'inhaber')) {
            $chartsAnzeige = array(
                'werte'    => FM\Chart::wirksam($pdo, $cStufe, $cfg, ''),
                'gesperrt' => FM\Chart::locked($cfg),
            );
        }
    } catch (\Throwable $e) {
        $chartsAnzeige = null;
    }

    // Reiter "Updates" (Spec 2026-09-28-server-updates, Abschnitt 7) - nur
    // fuer Inhaber, fail-open: eine gescheiterte Uebersicht darf die
    // Systemadministration nicht verhindern.
    $updatesAnzeige = null;
    if (FM\Rollen::darf($user, 'inhaber')) {
        try {
            $updatesAnzeige = FM\UpdatePlaner::uebersicht($pdo, $cfg, $now);
        } catch (\Throwable $e) {
            error_log('fm settings: Reiter Updates: ' . $e->getMessage());
        }
    }

    // Link "Gateway hinzufuegen" der Standortseite: Popup "Neuer
    // Bereitstellungscode" geht mit Weg und Standort vorgewaehlt auf.
    if ($einmalig === null && isset($_GET['code_weg']) && in_array($_GET['code_weg'], array('hinzufuegen', 'ersetzen'), true)) {
        $tab = 'standort';
        $einmalig = array('art' => 'code_vorwahl', 'weg' => (string)$_GET['code_weg'],
            'ziel_site' => isset($_GET['ziel_site']) && is_string($_GET['ziel_site']) ? $_GET['ziel_site'] : '',
            'ziel_geraet' => isset($_GET['ziel_geraet']) && is_string($_GET['ziel_geraet']) ? $_GET['ziel_geraet'] : '');
    }

    settings_seite_rendern(
        $user, $nutzerListe, $mailCfg, $standorte, $partner, $msg, $csrf, $einmalig, $notzugangAktiv, $tab,
        $offeneCodes, $mailGesperrt, $bearbeitenOffen, $flash['konto'],
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg),
        FM\SecurityConfig::locked($cfg), $aktivesZertifikat, $standorteListe,
        FM\Ui\VaultApi::einrichtenSichtbar($pdo, $user, $stufeSeite),
        $chartsAnzeige,
        FM\Ui\ElementBanner::html($pdo, $cfg, $user, $csrf),
        $updatesAnzeige,
        FM\Lizenz::hat($stufeSeite, 'tresor'),
        $msg === 'versand' ? $flash['name'] : ''
    );
    exit;
}
