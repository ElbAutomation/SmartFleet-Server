<?php
/**
 * Ersteinrichtung des SmartFleet-Servers auf einem Webhosting-Paket.
 *
 * WAS SIE TUT, UND WARUM ES SIE GEBEN MUSS
 *
 * Der Server braucht vor dem ersten Start vier Dinge, die niemand von Hand
 * zusammenstellen sollte:
 *
 *   1. config.php mit den Zugangsdaten der Datenbank
 *   2. das Datenbankschema (elf Migrationsdateien)
 *   3. ein Serverzertifikat, signiert mit der Partner-CA aus dem
 *      Bereitstellungscode (PM1-...). Wurzel und Partner-CA entstehen NICHT
 *      mehr hier - sie kommen fertig vom Partnerprogramm bzw. von
 *      "fm-pki ca-issue"/"ca-reissue" und sind gegen die eine echte,
 *      geteilte Projektwurzel signiert (Lizenzmodell, Task 7).
 *   4. die Ablageverzeichnisse, jedes mit einer .htaccess davor
 *
 * Punkt 3 ist trotzdem ein Grund, warum es diese Seite gibt und keine
 * Anleitung: Der Serverschluessel muss auf DIESEM Server entstehen und darf
 * ihn nie verlassen. Ein Paket mit vorgefertigtem Serverschluessel waere fuer
 * alle Installationen derselbe - und damit fuer keine sicher.
 *
 * WAS SIE NICHT TUT: den ersten Nutzer anlegen. Das macht die Anmeldeseite,
 * und zwar erst nach einer geglueckten Testmail (Spec 7.0). Ohne erprobten
 * Mailweg gibt es keinen Zugang - sonst steht der Partner nach dem ersten
 * vergessenen Passwort vor einer Tuer ohne Klinke.
 *
 * SELBSTSCHUTZ: Sobald config.php existiert, verweigert diese Seite den
 * Dienst. Sie liegt danach harmlos herum, aber wer sie aufruft, kann nichts
 * mehr ausloesen - dieselbe Loesung wie bei WordPress' install.php.
 *
 * PHP 7.4 ist die Zielversion. Keine Sprachfeatures ab 8.0.
 */

declare(strict_types=1);
require_once __DIR__ . '/lib/Wartung.php';
FM\Wartung::sperre('ui');

// setup.php liegt direkt im Wurzelverzeichnis des Pakets, Seite an Seite
// mit lib/, schema/, icons/ und - nach dem Einrichten - config.php. Der
// Partner darf dieses Verzeichnis an eine beliebige Stelle legen: die
// Domain-Wurzel oder ein selbst gewaehltes Unterverzeichnis. Es gibt keine
// zweite Ebene mehr, die er dabei beachten muesste.
const WURZEL = __DIR__;
const CONFIG = WURZEL . '/config.php';

// Uebersetzung (Nutzerwunsch 2026-09-06: "setup.php ebenfalls
// uebersetzen") - dieselbe Klasse wie im Rest der Partner-UI, braucht
// weder Datenbank noch config.php (nur das Sprachcookie und lang/*.ini),
// funktioniert deshalb auch VOR der Ersteinrichtung.
require_once WURZEL . '/lib/Lang.php';
require_once WURZEL . '/lib/Setup.php';
require_once WURZEL . '/lib/Version.php';

/* ------------------------------------------------------------------ */
/* Umgebung                                                            */
/* ------------------------------------------------------------------ */

/**
 * Erkennt HTTPS - auch hinter einem Reverse-Proxy, der TLS selbst beendet
 * und dem PHP dahinter nur HTTP zeigt (dann steht kein $_SERVER['HTTPS'],
 * dafuer X-Forwarded-Proto). Wird von der Voraussetzungspruefung UND vom
 * Adressvorschlag gebraucht - eine Stelle statt zwei, die auseinanderlaufen
 * koennten.
 */
function ist_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
            && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
}

/**
 * Was der Server braucht, um ueberhaupt zu laufen. Gegen die Vorgaben
 * geprueft, die kein Hoster unterschreitet - alles darueber hinaus wird
 * abgeschaltet statt vorausgesetzt.
 */
function pruefe_umgebung(): array
{
    $p = array();

    // KEINE INSTALLATION OHNE HTTPS: Das Formular schickt Datenbank-Passwort
    // und (nach dem Einrichten) die privaten PKI-Schluessel dieser
    // Installation im Klartext-POST. Ueber HTTP waere beides fuer jeden auf
    // dem Weg mitlesbar - eine Installation, die so beginnt, ist von Anfang
    // an kompromittiert, lange bevor der erste Standort sich anmeldet.
    $p[] = array(
        'name' => FM\Lang::t('setup.umgebung.https_name'),
        'ist'  => ist_https() ? FM\Lang::t('setup.ja') : FM\Lang::t('setup.nein'),
        'ok'   => ist_https(),
        'hilf' => FM\Lang::t('setup.umgebung.https_hilfe'),
    );

    $p[] = array(
        'name' => FM\Lang::t('setup.umgebung.php_name'),
        'ist'  => PHP_VERSION,
        'ok'   => version_compare(PHP_VERSION, '7.4.0', '>='),
        'hilf' => FM\Lang::t('setup.umgebung.php_hilfe'),
    );

    // sodium traegt die gesamte Signaturkette. Ohne die Erweiterung kann der
    // Server weder Zertifikate ausstellen noch Anfragen pruefen.
    foreach (array('sodium', 'json', 'hash', 'pdo_mysql', 'mbstring') as $ext) {
        $p[] = array(
            'name' => FM\Lang::t('setup.umgebung.erweiterung_name', $ext),
            'ist'  => extension_loaded($ext) ? FM\Lang::t('setup.vorhanden') : FM\Lang::t('setup.fehlt'),
            'ok'   => extension_loaded($ext),
            'hilf' => FM\Lang::t('setup.umgebung.erweiterung_hilfe'),
        );
    }

    // Ohne Schreibrecht im Wurzelverzeichnis kann config.php nicht entstehen.
    // Das ist die haeufigste Huerde beim FTP-Upload: Die Dateien gehoeren dem
    // FTP-Nutzer, PHP laeuft unter einem anderen. Deshalb gibt es weiter
    // unten den Ausweg, den Inhalt selbst hochzuladen.
    $p[] = array(
        'name' => FM\Lang::t('setup.umgebung.verzeichnis_name'),
        'ist'  => is_writable(WURZEL) ? FM\Lang::t('setup.ja') : FM\Lang::t('setup.nein'),
        'ok'   => is_writable(WURZEL),
        'hilf' => FM\Lang::t('setup.umgebung.verzeichnis_hilfe'),
    );

    return $p;
}

/* ------------------------------------------------------------------ */
/* Die eigene PKI                                                      */
/* ------------------------------------------------------------------ */


/* ------------------------------------------------------------------ */
/* Schreiben                                                           */
/* ------------------------------------------------------------------ */



/**
 * Name der Probedatei fuer die Pruefung der Zugriffssperre.
 */
const SPERRPROBE = FM\Setup::SPERRPROBE;

/**
 * Die Adressen, an denen der Browser pruefen soll, ob die .htaccess-Sperre
 * greift - relativ zu setup.php.
 *
 * WARUM DER BROWSER PRUEFT UND NICHT DIESE SEITE: Feststellen laesst sich
 * die Sperre nur per HTTP von aussen, und weder curl noch allow_url_fopen
 * gehoeren zum kleinsten gemeinsamen Nenner (dieselbe Grenze wie in
 * BackupStore). Der Browser des Einrichtenden hat diesen Weg immer.
 *
 * ZWEI PROBEN, ZWEI URSACHEN: fmdata/ bekommt seine .htaccess von DIESER
 * Seite - greift dort keine Sperre, beachtet der Webserver .htaccess nicht
 * (AllowOverride aus, reiner nginx). lib/ bringt sie aus dem Paket mit -
 * greift nur dort keine, ist sie beim FTP-Upload liegengeblieben (viele
 * FTP-Programme blenden Punktdateien aus). Ohne beschreibbares
 * Wurzelverzeichnis bleibt nur die zweite Probe.
 *
 * BESTANDEN NUR MIT 403, wie beim Kanarienvogel der Backup-Ablage
 * (Backup::guard()): Ein Hoster, der hier etwas anderes antwortet, bekaeme
 * spaeter auch kein Backup angenommen.
 */
function sperrproben(string $wurzel): array
{
    $proben = array();
    if (FM\Setup::verzeichnisAnlegen($wurzel . '/fmdata')
        && (is_file($wurzel . '/fmdata/' . SPERRPROBE)
            || @file_put_contents($wurzel . '/fmdata/' . SPERRPROBE,
                "SmartFleet: Diese Datei darf ueber das Web NICHT erreichbar sein.\n") !== false)) {
        $proben['fmdata'] = 'fmdata/' . SPERRPROBE;
    }
    $proben['lib'] = 'lib/VERSION';
    return $proben;
}

/* ------------------------------------------------------------------ */
/* Eingaben                                                            */
/* ------------------------------------------------------------------ */

/**
 * $trim=false fuer das Datenbank-Passwort: Der Hoster gibt es vor, nicht
 * dieses Skript, und es darf in KEINER Weise angetastet werden - ein
 * abgeschnittenes Leerzeichen am Rand waere sonst ein Passwort, das nicht
 * mehr das ist, was der Kunde aus dem Kundenmenue kopiert hat, und der
 * Fehler saehe aus wie ein falsches Passwort.
 */
function post(string $k, bool $trim = true): string
{
    if (!isset($_POST[$k])) {
        return '';
    }
    $v = (string) $_POST[$k];
    return $trim ? trim($v) : $v;
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/** Fehlertext escapen, https-Adressen darin als Link (Sprachtexte bleiben ohne HTML). */
function h_mit_links(string $s): string
{
    return (string)preg_replace('~https://[^\s<>"\']+[^\s<>"\'.,;:)]~',
        '<a href="$0" target="_blank" rel="noopener">$0</a>', h($s));
}



/**
 * Die Basis-Adresse aus dem Aufruf ableiten.
 *
 * SIE MUSS STIMMEN, und zwar wegen der Signaturen: Der Agent signiert den
 * Pfad INKLUSIVE Unterverzeichnis. Steht hier die falsche Adresse, scheitert
 * jeder sync mit 401 - und der Fehler sieht aus wie ein Schluesselproblem.
 * Deshalb wird sie vorgeschlagen, aber nicht erzwungen: Hinter einem
 * Reverse-Proxy weiss nur der Betreiber, wie die Adresse von aussen lautet.
 */
function basis_url_vorschlag(): string
{
    $https = ist_https();
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';

    // setup.php liegt direkt im Wurzelverzeichnis - die Basis ist das
    // Verzeichnis, in dem dieses Skript aufgerufen wurde, egal ob das die
    // Domain-Wurzel ist oder ein vom Partner selbst gewaehltes
    // Unterverzeichnis.
    $pfad = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '';
    $pfad = str_replace('\\', '/', dirname($pfad));
    if ($pfad === '/' || $pfad === '.') {
        $pfad = '';
    }

    return ($https ? 'https://' : 'http://') . $host . $pfad;
}



/* ------------------------------------------------------------------ */
/* Ablauf                                                              */
/* ------------------------------------------------------------------ */

// Der Testlaeufer setzt FM_SETUP_TESTMODUS VOR dem Einbinden dieser Datei und
// bekommt dadurch nur die Funktionsdefinitionen - dasselbe Muster wie
// FM_SETTINGS_TESTMODUS in ui/settings.php. Ein "return" auf oberster Ebene
// beendet eine eingebundene Datei, ohne den Rest auszufuehren.
//
// GEPRUEFT WERDEN SOLL VOR ALLEM FM\Setup::partnerCodeEntpacken(): Was dort
// durchrutscht, landet ungeprueft in config.php und faellt erst Monate
// spaeter beim ersten Kunden auf.
if (defined('FM_SETUP_TESTMODUS')) {
    return;
}

$fertig     = false;
$fehler     = array();
$configText = null;          // gesetzt, wenn das Schreiben scheitert
$umgebung   = pruefe_umgebung();
$bereit     = true;
foreach ($umgebung as $u) {
    if (!$u['ok']) { $bereit = false; }
}

// Der Selbstschutz. Erst NACH der Umgebungspruefung, damit die Seite auch
// dann etwas Nuetzliches zeigt, wenn beides zutrifft.
$schonInstalliert = is_file(CONFIG);
$sperrProben      = $schonInstalliert ? array() : sperrproben(WURZEL);

$e = array(
    'db_host'      => post('db_host') !== '' ? post('db_host') : 'localhost',
    'db_port'      => post('db_port'),
    'db_name'      => post('db_name'),
    'db_user'      => post('db_user'),
    'db_pass'      => post('db_pass', false),
    'table_prefix' => post('table_prefix') !== '' ? FM\Setup::prefixNormalisieren(post('table_prefix')) : 'smartfleet_',
    'admin_mail'   => post('admin_mail'),
    'base_url'     => post('base_url') !== '' ? post('base_url') : basis_url_vorschlag(),
    // lizenz_art steuert nur, welches der beiden Formularfelder das
    // Formular ausgefuellt hat ('frei' oder 'partner') - persistiert wie
    // jedes andere Feld, damit nach einem Fehlversuch nicht auf "partner"
    // zurueckgesprungen wird.
    'lizenz_art'   => post('lizenz_art') === 'frei' ? 'frei' : 'partner',
    // Zwangsweise klein und ohne ungueltige Zeichen - auch ohne JavaScript
    // steht nach dem Absenden die bereinigte Form im Feld.
    'frei_kennung' => FM\Setup::kennungNormalisieren(post('frei_kennung')),
    'frei_name'    => post('frei_name'),
    // Installationsstatistik: beim ersten Aufruf vorausgewaehlt, danach wie
    // abgeschickt (Spec 2026-10-30-installationsstatistik).
    'statistik'    => $_SERVER['REQUEST_METHOD'] === 'POST' ? (post('statistik') === '1' ? '1' : '') : '1',
);
if (!$schonInstalliert && $bereit && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Das Ergebnis der Sperrpruefung im Browser (siehe sperrproben()). Ohne
    // greifende Sperre nimmt der Server spaeter kein Backup und keine
    // Projektdatei an - deshalb gar nicht erst einrichten.
    if (post('sperre_ok') !== '1') {
        $fehler = array_merge(FM\Setup::fehlerDerEingaben($e), FM\Setup::fehlerDerLizenz($e, post('partner_code')));
        array_unshift($fehler, FM\Lang::t('setup.ablauf.sperre_fehlt'));
    } else {
        // Der Ablauf selbst (erst Datenbank, dann Lizenz, dann alles andere)
        // steht in FM\Setup::einrichten() - geteilt mit lib/setup-cli.php.
        $ergebnis = FM\Setup::einrichten($e, WURZEL, post('partner_code'),
            array('FM\\Setup', 'freeLizenzAnfordern'));
        $fehler     = $ergebnis['fehler'];
        $configText = $ergebnis['config_text'];
        $fertig     = is_file(CONFIG) && $configText === null;
    }
}
?>
<!doctype html>
<html lang="<?= h(FM\Lang::aktuell()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php
// Data-URI statt <link href="icons/favicon.svg">: derselbe Hoster-Grund wie
// beim Inline-Logo weiter unten (dieser Hoster liefert .svg-Dateien mit
// 404 aus) - ein normaler Dateilink waere dort ein kaputtes Favicon.
// Eigene, vereinfachte Datei statt icon.svg - Begruendung im Kommentar
// von favicon.svg (das volle Marken-Icon wirkt bei 16px wie eine Bluete).
$favicon = @file_get_contents(WURZEL . '/icons/favicon.svg');
if ($favicon !== false) {
    echo '<link rel="icon" type="image/svg+xml" href="data:image/svg+xml;base64,'
        . base64_encode($favicon) . '">' . "\n";
}
?>
<title><?= h(FM\Lang::t('setup.titel')) ?></title>
<style>
:root{
  --grund:#f2f4f2; --flaeche:#fff; --text:#141a15; --gedaempft:#5d6c61;
  --rahmen:#dbe3dc; --gruen:#2e7d4f; --rot:#b3422e; --schwarz:#08120b;
}
*{box-sizing:border-box}
body{margin:0;background:var(--grund);color:var(--text);line-height:1.6;
     font:16px/1.6 "IBM Plex Sans",-apple-system,"Segoe UI",system-ui,sans-serif}
.blatt{max-width:760px;margin:0 auto;padding:48px 20px 80px}
.version{text-align:right;font-size:12px;opacity:.7;margin-top:24px}
.marke{font:12px ui-monospace,monospace;letter-spacing:.14em;text-transform:uppercase;
       color:var(--gedaempft);margin:0 0 12px}
h1{font-size:30px;line-height:1.15;letter-spacing:-.02em;margin:0 0 14px}
h2{font-size:18px;margin:32px 0 10px}
p{margin:0 0 14px}
.gedaempft{color:var(--gedaempft)}
.karte{background:var(--flaeche);border:1px solid var(--rahmen);border-radius:12px;
       padding:22px 24px;margin-bottom:18px}
table.pruef{border-collapse:collapse;width:100%;font-size:14.5px}
table.pruef td{padding:7px 10px 7px 0;border-bottom:1px solid var(--rahmen);vertical-align:top}
table.pruef tr:last-child td{border-bottom:none}
@media (min-width:560px){table.pruef td:first-child{white-space:nowrap;padding-right:24px}}
@media (max-width:559px){
  table.pruef tr{display:flex;flex-wrap:wrap;column-gap:12px;border-bottom:1px solid var(--rahmen)}
  table.pruef tr:last-child{border-bottom:none}
  table.pruef td{border-bottom:none;padding:7px 0}
  table.pruef td:first-child{flex:1 1 auto;min-width:0}
  table.pruef td:nth-child(3){flex:1 1 100%;padding-top:0}
  table.pruef td:nth-child(3):empty{display:none}
}
.ja{color:var(--gruen);font-weight:600;white-space:nowrap}
.nein{color:var(--rot);font-weight:600;white-space:nowrap}
label{display:block;font-weight:600;font-size:14.5px;margin:16px 0 5px}
input[type=text],input[type=password],input[type=email],textarea,select{
  width:100%;padding:9px 11px;border:1px solid var(--rahmen);border-radius:7px;
  font:15px ui-monospace,monospace;background:var(--flaeche);color:var(--text)}
.hinweis{font-size:13.5px;color:var(--gedaempft);margin:5px 0 0}
.fm-lizenzart-auswahl{display:flex;gap:22px;margin:0 0 4px}
.fm-radio{display:inline-flex;align-items:center;gap:7px;font-weight:400;margin:0}
.fm-radio input{width:auto}
.fm-statistik-liste{margin:0 0 14px;padding-left:20px}
.fm-statistik-liste li{margin:2px 0}
.fm-check{display:flex;align-items:flex-start;gap:9px;margin:18px 0 0}
.fm-check input{margin-top:5px;width:auto}
button{margin-top:26px;padding:11px 22px;border:none;border-radius:8px;
       background:var(--schwarz);color:#fff;font-size:15px;font-weight:600}
button:disabled{opacity:.45}
.fehler{background:#fdecea;border:1px solid #f3c0b8;border-radius:10px;padding:14px 18px;
        margin-bottom:18px;color:#7c2b1c}
.fehler ul{margin:6px 0 0;padding-left:20px}
.fm-feldfehler{font-size:13.5px;color:var(--rot);font-weight:600;margin:5px 0 0}
.fm-feldfehler[hidden]{display:none}
input[aria-invalid=true],textarea[aria-invalid=true]{border-color:var(--rot);box-shadow:0 0 0 1px var(--rot)}
.gut{background:#e9f6ee;border:1px solid #b9e0c8;border-radius:10px;padding:16px 20px;
     margin-bottom:18px}
pre{background:#0f130f;color:#dfe8e0;padding:16px;border-radius:9px;overflow-x:auto;
    font:12.5px/1.5 ui-monospace,monospace}
code{font:13.5px ui-monospace,monospace}
a{color:var(--gruen)}
.fm-sprachen{text-align:right;font-size:13px;color:var(--gedaempft);margin:0 0 8px}
.fm-sprachen a{color:var(--gedaempft)}
.fm-sprachen strong{color:var(--text)}
</style>
</head>
<body>
<div class="blatt">

<?php
// Sprachumschalter - dasselbe Cookie/denselben Endpunkt wie im Rest der
// Partner-UI (ui/lang.php), aber von der Wurzel aus verlinkt: setup.php
// liegt dort, nicht unter ui/. "zurueck" zeigt deshalb auf "../setup.php",
// relativ zum Ort von ui/lang.php aus gesehen.
$sprachAktuell = FM\Lang::aktuell();
?>
<p class="fm-sprachen">
<?php foreach (FM\Lang::SPRACHEN as $sprachSchluessel => $sprachName): ?>
  <?php if ($sprachSchluessel === $sprachAktuell): ?>
    <strong><?= h($sprachName) ?></strong>
  <?php else: ?>
    <a href="ui/lang.php?sprache=<?= h($sprachSchluessel) ?>&amp;zurueck=<?= h(rawurlencode('../setup.php')) ?>"><?= h($sprachName) ?></a>
  <?php endif; ?>
<?php endforeach; ?>
</p>

<?php
// Inline statt <img src="icons/...">: dieser Hoster liefert .svg-Dateien mit
// 404 aus (gemessen, betrifft auch das laengst vorhandene icons/icon.svg -
// keine Regression dieser Seite, sondern eine Einschraenkung des Webraums).
// Inline haengt an nichts Externem und funktioniert damit ueberall.
$icon = @file_get_contents(WURZEL . '/icons/icon-transparent.svg');
if ($icon !== false) {
    $icon = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $icon);
    // Die eigenen width/height (512) weichen den hier gewuenschten 128 -
    // sonst stuenden beide doppelt im Tag, und welches Browser nehmen, ist
    // reine Auslegungssache.
    $icon = preg_replace('/ width="512" height="512"/', '', $icon, 1);
    $icon = str_replace('<svg ', '<svg width="128" height="128" style="display:block;margin:0 auto 24px" ', $icon);
}
?>
<?= $icon !== false ? $icon : '' ?>
<p class="marke">SmartFleet Server</p>
<h1><?= h(FM\Lang::t('setup.ueberschrift')) ?></h1>

<?php if ($schonInstalliert): ?>
  <div class="karte">
    <h2 style="margin-top:0"><?= h(FM\Lang::t('setup.schon.titel')) ?></h2>
    <p><?= FM\Lang::t('setup.schon.text') ?></p>
    <p>
      <?= h(FM\Lang::t('setup.schon.anmeldung')) ?>
      <a href="ui/login.php">ui/login.php</a>
    </p>
    <p class="gedaempft"><?= FM\Lang::t('setup.schon.neu_hinweis') ?></p>
  </div>

<?php elseif ($fertig): ?>
  <div class="gut">
    <h2 style="margin-top:0"><?= h(FM\Lang::t('setup.fertig.titel')) ?></h2>
    <p><?= FM\Lang::t('setup.fertig.text') ?></p>
  </div>
  <div class="karte">
    <h2 style="margin-top:0"><?= h(FM\Lang::t('setup.fertig.naechster_schritt_titel')) ?></h2>
    <p><?= FM\Lang::t('setup.fertig.naechster_schritt_text', h($e['admin_mail'])) ?></p>
    <p><a href="ui/login.php"><?= h(FM\Lang::t('setup.fertig.weiter_zur_anmeldung')) ?></a></p>
  </div>
  <div class="karte">
    <h2 style="margin-top:0"><?= h(FM\Lang::t('setup.fertig.handgriffe_titel')) ?></h2>
    <p><?= FM\Lang::t('setup.fertig.handgriff_loeschen') ?></p>
    <p><?= FM\Lang::t('setup.fertig.handgriff_sichern') ?></p>
    <p class="gedaempft"><?= h(FM\Lang::t('setup.fertig.handgriff_ftp')) ?></p>
  </div>

<?php elseif (!$bereit): ?>
  <div class="fehler">
    <strong><?= h(FM\Lang::t('setup.nichtbereit.titel')) ?></strong>
  </div>
  <div class="karte">
    <h2 style="margin-top:0"><?= h(FM\Lang::t('setup.pruefung_titel')) ?></h2>
    <table class="pruef">
      <?php foreach ($umgebung as $u): ?>
      <tr>
        <td><?= h($u['name']) ?></td>
        <td class="<?= $u['ok'] ? 'ja' : 'nein' ?>"><?= h($u['ist']) ?></td>
        <td class="gedaempft"><?= $u['ok'] ? '' : h($u['hilf']) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if ($sperrProben): ?>
      <tr>
        <td><?= h(FM\Lang::t('setup.umgebung.sperre_name')) ?></td>
        <td class="gedaempft" id="fm-sperre-ist"><?= h(FM\Lang::t('setup.umgebung.sperre_laeuft')) ?></td>
        <td class="gedaempft" id="fm-sperre-hilfe"></td>
      </tr>
      <?php endif; ?>
    </table>
  </div>

<?php else: ?>

  <?php if ($fehler): ?>
    <div class="fehler">
      <strong><?= h(FM\Lang::t('setup.fehlerliste_titel')) ?></strong>
      <ul><?php foreach ($fehler as $f): ?><li><?= h_mit_links($f) ?></li><?php endforeach; ?></ul>
    </div>
  <?php endif; ?>

  <?php if ($configText !== null): ?>
    <div class="karte">
      <h2 style="margin-top:0"><?= h(FM\Lang::t('setup.upload.titel')) ?></h2>
      <p><?= FM\Lang::t('setup.upload.text') ?></p>
      <p class="gedaempft"><?= FM\Lang::t('setup.upload.hinweis') ?></p>
      <pre><?= h($configText) ?></pre>
    </div>
  <?php endif; ?>

  <div class="karte">
    <p style="margin-top:0"><?= h(FM\Lang::t('setup.intro')) ?></p>

    <h2><?= h(FM\Lang::t('setup.pruefung_titel')) ?></h2>
    <table class="pruef">
      <?php foreach ($umgebung as $u): ?>
      <tr>
        <td><?= h($u['name']) ?></td>
        <td class="<?= $u['ok'] ? 'ja' : 'nein' ?>"><?= h($u['ist']) ?></td>
      </tr>
      <?php endforeach; ?>
      <tr>
        <td><?= h(FM\Lang::t('setup.umgebung.sperre_name')) ?></td>
        <td class="gedaempft" id="fm-sperre-ist"><?= h(FM\Lang::t('setup.umgebung.sperre_laeuft')) ?></td>
      </tr>
    </table>
    <div class="fehler" id="fm-sperre-hilfe" style="margin:14px 0 0" hidden></div>
    <noscript>
      <div class="fehler" style="margin:14px 0 0"><?= h(FM\Lang::t('setup.umgebung.sperre_ohne_js')) ?></div>
    </noscript>
  </div>

  <form method="post" action="setup.php" id="fm-setup-form" novalidate>
    <input type="hidden" name="sperre_ok" id="fm-sperre-ok" value="">
    <div class="karte">
      <h2 style="margin-top:0"><?= h(FM\Lang::t('setup.db.titel')) ?></h2>
      <p class="gedaempft"><?= h(FM\Lang::t('setup.db.intro')) ?></p>

      <label for="db_host"><?= h(FM\Lang::t('setup.db.host_label')) ?></label>
      <input type="text" id="db_host" name="db_host" value="<?= h($e['db_host']) ?>">
      <p class="hinweis"><?= FM\Lang::t('setup.db.host_hinweis') ?></p>

      <label for="db_port"><?= h(FM\Lang::t('setup.db.port_label')) ?></label>
      <input type="text" id="db_port" name="db_port" value="<?= h($e['db_port']) ?>"
             placeholder="3306">
      <p class="hinweis"><?= h(FM\Lang::t('setup.db.port_hinweis')) ?></p>

      <label for="db_name"><?= h(FM\Lang::t('setup.db.name_label')) ?></label>
      <input type="text" id="db_name" name="db_name" value="<?= h($e['db_name']) ?>">

      <label for="db_user"><?= h(FM\Lang::t('setup.db.user_label')) ?></label>
      <input type="text" id="db_user" name="db_user" value="<?= h($e['db_user']) ?>">

      <label for="db_pass"><?= h(FM\Lang::t('setup.db.pass_label')) ?></label>
      <input type="password" id="db_pass" name="db_pass" autocomplete="new-password" value="<?= h($e['db_pass']) ?>">

      <label for="table_prefix"><?= h(FM\Lang::t('setup.db.prefix_label')) ?></label>
      <input type="text" id="table_prefix" name="table_prefix" maxlength="32" value="<?= h($e['table_prefix']) ?>">
      <p class="hinweis"><?= h(FM\Lang::t('setup.db.prefix_hinweis')) ?></p>
    </div>

    <div class="karte">
      <h2 style="margin-top:0"><?= h(FM\Lang::t('setup.kennung.titel')) ?></h2>

      <label><?= h(FM\Lang::t('setup.kennung.lizenzart_label')) ?></label>
      <p class="fm-lizenzart-auswahl">
        <label class="fm-radio">
          <input type="radio" name="lizenz_art" value="frei" id="fm-lizenzart-frei"
                 <?= $e['lizenz_art'] === 'frei' ? 'checked' : '' ?>>
          <?= h(FM\Lang::t('setup.kennung.frei_radio')) ?>
        </label>
        <label class="fm-radio">
          <input type="radio" name="lizenz_art" value="partner" id="fm-lizenzart-partner"
                 <?= $e['lizenz_art'] === 'partner' ? 'checked' : '' ?>>
          <?= h(FM\Lang::t('setup.kennung.partner_radio')) ?>
        </label>
      </p>

      <div id="fm-frei-feld"<?= $e['lizenz_art'] === 'frei' ? '' : ' hidden' ?>>
        <label for="frei_kennung"><?= h(FM\Lang::t('setup.kennung.frei_kennung_label')) ?></label>
        <input type="text" id="frei_kennung" name="frei_kennung" maxlength="61"
               value="<?= h($e['frei_kennung']) ?>" placeholder="mustermann-elektro">
        <p class="hinweis"><?= FM\Lang::t('setup.kennung.frei_kennung_hinweis1') ?></p>
        <p class="hinweis"><?= h(FM\Lang::t('setup.kennung.frei_kennung_hinweis2')) ?></p>

        <label for="frei_name"><?= h(FM\Lang::t('setup.kennung.frei_name_label')) ?></label>
        <input type="text" id="frei_name" name="frei_name" value="<?= h($e['frei_name']) ?>">
      </div>

      <div id="fm-partner-feld"<?= $e['lizenz_art'] === 'frei' ? ' hidden' : '' ?>>
        <label for="partner_code"><?= h(FM\Lang::t('setup.kennung.partner_code_label')) ?></label>
        <!-- Der Wert bleibt nach einem Fehlversuch stehen, wie bei jedem
             anderen Feld dieses Formulars: Ein mehrere hundert Zeichen langer
             Code, den man nach einem Tippfehler im Datenbankfeld erneut
             heraussuchen muss, ist die Stelle, an der jemand aufgibt. -->
        <textarea id="partner_code" name="partner_code" rows="3"><?= h(post('partner_code')) ?></textarea>
        <p class="hinweis"><?= FM\Lang::t('setup.kennung.partner_code_hinweis') ?></p>
      </div>

      <script>(function () {
        var partner = document.getElementById('fm-lizenzart-partner');
        var frei    = document.getElementById('fm-lizenzart-frei');
        var partnerFeld = document.getElementById('fm-partner-feld');
        var freiFeld     = document.getElementById('fm-frei-feld');
        function aktualisieren() {
          var istFrei = frei.checked;
          partnerFeld.hidden = istFrei;
          freiFeld.hidden = !istFrei;
        }
        partner.addEventListener('change', aktualisieren);
        frei.addEventListener('change', aktualisieren);
        aktualisieren();
      })();</script>

      <label for="admin_mail"><?= h(FM\Lang::t('setup.kennung.admin_mail_label')) ?></label>
      <input type="email" id="admin_mail" name="admin_mail" value="<?= h($e['admin_mail']) ?>">
      <p class="hinweis"><?= h(FM\Lang::t('setup.kennung.admin_mail_hinweis')) ?></p>

      <label for="base_url"><?= h(FM\Lang::t('setup.kennung.base_url_label')) ?></label>
      <input type="text" id="base_url" name="base_url" value="<?= h($e['base_url']) ?>">
      <p class="hinweis"><?= FM\Lang::t('setup.kennung.base_url_hinweis') ?></p>
    </div>

    <div class="karte">
      <h2 style="margin-top:0"><?= h(FM\Lang::t('setup.statistik.titel')) ?></h2>
      <p><?= h(FM\Lang::t('setup.statistik.text')) ?></p>
      <p><?= h(FM\Lang::t('setup.statistik.liste_titel')) ?></p>
      <ul class="fm-statistik-liste">
        <?php foreach (array('id', 'version', 'lizenz', 'anzahl', 'php') as $punkt): ?>
        <li><?= h(FM\Lang::t('setup.statistik.punkt_' . $punkt)) ?></li>
        <?php endforeach; ?>
      </ul>
      <p class="gedaempft"><?= h(FM\Lang::t('setup.statistik.nicht')) ?></p>
      <label class="fm-check">
        <input type="checkbox" id="statistik" name="statistik" value="1"<?= $e['statistik'] === '1' ? ' checked' : '' ?>>
        <?= h(FM\Lang::t('setup.statistik.haken')) ?>
      </label>
      <p class="hinweis"><?= h(FM\Lang::t('setup.statistik.hinweis')) ?></p>
    </div>

    <button type="submit" id="fm-einrichten" disabled><?= h(FM\Lang::t('setup.knopf')) ?></button>
  </form>

  <script>(function () {
    // Pruefung VOR dem Absenden: Falsche Angaben gehen gar nicht erst an den
    // Server - sonst legte ein Versuch mit falscher Kennung schon die
    // Tabellen an (Forumsfund 2026-10-31). Dieselben Regeln wie
    // FM\Setup::fehlerDerEingaben()/fehlerDerLizenz(), die auf dem Server
    // trotzdem gelten (ohne JavaScript, setup-cli). Die Meldung steht am
    // Feld, nicht oben auf der Seite.
    var form = document.getElementById('fm-setup-form');
    if (!form) { return; }
    var t = <?= json_encode(array(
        'db_host'      => FM\Lang::t('setup.fehler.db_host'),
        'db_port'      => FM\Lang::t('setup.fehler.db_port'),
        'db_name'      => FM\Lang::t('setup.fehler.db_name'),
        'db_user'      => FM\Lang::t('setup.fehler.db_user'),
        'table_prefix' => FM\Lang::t('setup.fehler.table_prefix'),
        'kennung_leer' => FM\Lang::t('setup.frei.kennung_fehlt'),
        'kennung_form' => FM\Lang::t('setup.fehler.frei_kennung'),
        'frei_name'    => FM\Lang::t('setup.frei.name_fehlt'),
        'code_leer'    => FM\Lang::t('setup.fehler.partner_code'),
        'code_form'    => FM\Lang::t('setup.ablauf.code_ungueltig'),
        'admin_mail'   => FM\Lang::t('setup.fehler.admin_mail'),
        'base_url'     => FM\Lang::t('setup.fehler.base_url'),
    ), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    function feld(id) { return document.getElementById(id); }
    function wert(id) { var f = feld(id); return f ? f.value.trim() : ''; }
    function istFrei() { var r = feld('fm-lizenzart-frei'); return !!(r && r.checked); }

    // Zwangsweise Form, schon beim Tippen (dieselbe Regel wie
    // FM\Setup::kennungNormalisieren()/prefixNormalisieren()).
    var normal = {
      // Ein Trennzeichen am ENDE bleibt beim Tippen stehen (sonst liesse
      // sich "a-b" nicht eingeben) und faellt beim Verlassen des Feldes weg.
      frei_kennung: function (v) {
        return v.toLowerCase().replace(/[^a-z0-9_.-]/g, '').replace(/([._-])[._-]+/g, '$1').replace(/^[_.-]+/, '');
      },
      table_prefix: function (v) { return v.toLowerCase().replace(/[^a-z0-9_]/g, ''); }
    };

    // Je Feld: Fehlertext oder ''.
    var regeln = {
      db_host: function () { return wert('db_host') === '' ? t.db_host : ''; },
      db_port: function () { var v = wert('db_port'); return v !== '' && !/^[0-9]{1,5}$/.test(v) ? t.db_port : ''; },
      db_name: function () { return wert('db_name') === '' ? t.db_name : ''; },
      db_user: function () { return wert('db_user') === '' ? t.db_user : ''; },
      table_prefix: function () { return /^[a-z][a-z0-9_]{0,30}_$/.test(wert('table_prefix')) ? '' : t.table_prefix; },
      frei_kennung: function () {
        if (!istFrei()) { return ''; }
        var v = wert('frei_kennung');
        if (v === '') { return t.kennung_leer; }
        return v.length >= 2 && v.length <= 61 && /^[a-z0-9]+(?:[._-][a-z0-9]+)*$/.test(v) ? '' : t.kennung_form;
      },
      frei_name: function () { return istFrei() && wert('frei_name') === '' ? t.frei_name : ''; },
      partner_code: function () {
        if (istFrei()) { return ''; }
        var v = wert('partner_code');
        if (v === '') { return t.code_leer; }
        return v.indexOf('PM1-') === 0 ? '' : t.code_form;
      },
      admin_mail: function () { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(wert('admin_mail')) ? '' : t.admin_mail; },
      base_url: function () { return /^https?:\/\//.test(wert('base_url')) ? '' : t.base_url; }
    };

    function zeigen(id, text) {
      var f = feld(id);
      if (!f) { return; }
      var p = feld('fm-fehler-' + id);
      if (!p) {
        p = document.createElement('p');
        p.className = 'fm-feldfehler';
        p.id = 'fm-fehler-' + id;
        f.insertAdjacentElement('afterend', p);
      }
      p.textContent = text;
      p.hidden = text === '';
      if (text === '') { f.removeAttribute('aria-invalid'); } else { f.setAttribute('aria-invalid', 'true'); }
    }

    Object.keys(regeln).forEach(function (id) {
      var f = feld(id);
      if (!f) { return; }
      f.addEventListener('input', function () {
        if (normal[id]) {
          var n = normal[id](f.value);
          if (n !== f.value) { f.value = n; }
        }
        // Ein angezeigter Fehler verschwindet, sobald das Feld stimmt -
        // neue Fehler erst beim Verlassen oder Absenden, nicht beim Tippen.
        if (f.getAttribute('aria-invalid') === 'true') { zeigen(id, regeln[id]()); }
      });
      f.addEventListener('blur', function () {
        if (id === 'frei_kennung') { f.value = f.value.replace(/[_.-]+$/, ''); }
        if (f.value.trim() !== '') { zeigen(id, regeln[id]()); }
      });
    });
    // Beim Wechsel der Lizenzart gelten die Pflichtfelder der anderen Art nicht mehr.
    ['fm-lizenzart-frei', 'fm-lizenzart-partner'].forEach(function (id) {
      var r = feld(id);
      if (r) { r.addEventListener('change', function () { ['frei_kennung', 'frei_name', 'partner_code'].forEach(function (k) { zeigen(k, ''); }); }); }
    });

    form.addEventListener('submit', function (ev) {
      var erstes = null;
      var kf = feld('frei_kennung');
      if (kf) { kf.value = kf.value.replace(/[_.-]+$/, ''); }
      Object.keys(regeln).forEach(function (id) {
        var text = regeln[id]();
        zeigen(id, text);
        if (text !== '' && !erstes) { erstes = feld(id); }
      });
      if (erstes) {
        ev.preventDefault();
        erstes.focus();
        erstes.scrollIntoView({block: 'center'});
      }
    });
  })();</script>

<?php endif; ?>

<?php if ($sperrProben): ?>
<script>(function () {
  // Pruefung der Zugriffssperre - Begruendung an sperrproben() in PHP.
  // Bestanden nur, wenn JEDE Probe mit 403 abgewiesen wird.
  var proben = <?= json_encode($sperrProben, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
  var text = <?= json_encode(array(
      'ok'     => FM\Lang::t('setup.umgebung.sperre_ok'),
      'nein'   => FM\Lang::t('setup.umgebung.sperre_nein'),
      'server' => FM\Lang::t('setup.umgebung.sperre_hilfe_server'),
      'upload' => FM\Lang::t('setup.umgebung.sperre_hilfe_upload'),
  ), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  var ist   = document.getElementById('fm-sperre-ist');
  var hilfe = document.getElementById('fm-sperre-hilfe');
  var ok    = document.getElementById('fm-sperre-ok');
  var knopf = document.getElementById('fm-einrichten');
  if (!ist || !hilfe) { return; }

  function abrufen(url) {
    return fetch(url + '?' + Date.now(), {cache: 'no-store', redirect: 'manual', credentials: 'omit'})
      .then(function (r) { return r.status; }, function () { return 0; });
  }

  var namen = Object.keys(proben);
  Promise.all(namen.map(function (n) { return abrufen(proben[n]); })).then(function (st) {
    var status = {};
    namen.forEach(function (n, i) { status[n] = st[i]; });
    var fehlschlag = namen.filter(function (n) { return status[n] !== 403; });
    if (!fehlschlag.length) {
      ist.textContent = text.ok;
      ist.className = 'ja';
      if (ok) { ok.value = '1'; }
      if (knopf) { knopf.disabled = false; }
      return;
    }
    ist.textContent = text.nein.replace('%s', status[fehlschlag[0]] || '–');
    ist.className = 'nein';
    // Greift die Sperre in fmdata/ (von setup.php selbst geschrieben), aber
    // nicht in lib/, fehlt die .htaccess aus dem Paket. Ohne fmdata-Probe
    // laesst sich das nicht trennen - dann beide Erklaerungen.
    var hinweis;
    if (status.fmdata === 403) {
      hinweis = text.upload;
    } else if (status.fmdata === undefined) {
      hinweis = text.server + ' ' + text.upload;
    } else {
      hinweis = text.server;
    }
    hilfe.textContent = hinweis;
    hilfe.hidden = false;
  });
})();</script>
<?php endif; ?>

<p class="version">SmartFleet <?= h(FM\Version::aktuell()) ?></p>
</div>
</body>
</html>
