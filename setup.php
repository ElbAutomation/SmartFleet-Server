<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);
require_once __DIR__ . '/lib/Wartung.php';
FM\Wartung::sperre('ui');

const WURZEL = __DIR__;
const CONFIG = WURZEL . '/config.php';

require_once WURZEL . '/lib/Lang.php';
require_once WURZEL . '/lib/Setup.php';
require_once WURZEL . '/lib/Version.php';

function ist_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
            && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
}

function pruefe_umgebung(): array
{
    $p = array();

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

    foreach (array('sodium', 'json', 'hash', 'pdo_mysql', 'mbstring') as $ext) {
        $p[] = array(
            'name' => FM\Lang::t('setup.umgebung.erweiterung_name', $ext),
            'ist'  => extension_loaded($ext) ? FM\Lang::t('setup.vorhanden') : FM\Lang::t('setup.fehlt'),
            'ok'   => extension_loaded($ext),
            'hilf' => FM\Lang::t('setup.umgebung.erweiterung_hilfe'),
        );
    }

    $p[] = array(
        'name' => FM\Lang::t('setup.umgebung.verzeichnis_name'),
        'ist'  => is_writable(WURZEL) ? FM\Lang::t('setup.ja') : FM\Lang::t('setup.nein'),
        'ok'   => is_writable(WURZEL),
        'hilf' => FM\Lang::t('setup.umgebung.verzeichnis_hilfe'),
    );

    return $p;
}

const SPERRPROBE = FM\Setup::SPERRPROBE;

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

function basis_url_vorschlag(): string
{
    $https = ist_https();
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';

    $pfad = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '';
    $pfad = str_replace('\\', '/', dirname($pfad));
    if ($pfad === '/' || $pfad === '.') {
        $pfad = '';
    }

    return ($https ? 'https://' : 'http://') . $host . $pfad;
}

if (defined('FM_SETUP_TESTMODUS')) {
    return;
}

$fertig     = false;
$fehler     = array();
$configText = null;
$umgebung   = pruefe_umgebung();
$bereit     = true;
foreach ($umgebung as $u) {
    if (!$u['ok']) { $bereit = false; }
}

$schonInstalliert = is_file(CONFIG);
$sperrProben      = $schonInstalliert ? array() : sperrproben(WURZEL);

$e = array(
    'db_host'      => post('db_host') !== '' ? post('db_host') : 'localhost',
    'db_port'      => post('db_port'),
    'db_name'      => post('db_name'),
    'db_user'      => post('db_user'),
    'db_pass'      => post('db_pass', false),
    'table_prefix' => post('table_prefix') !== '' ? post('table_prefix') : 'smartfleet_',
    'admin_mail'   => post('admin_mail'),
    'base_url'     => post('base_url') !== '' ? post('base_url') : basis_url_vorschlag(),

    'lizenz_art'   => post('lizenz_art') === 'frei' ? 'frei' : 'partner',
    'frei_kennung' => post('frei_kennung'),
    'frei_name'    => post('frei_name'),

    'statistik'    => $_SERVER['REQUEST_METHOD'] === 'POST' ? (post('statistik') === '1' ? '1' : '') : '1',
);
if (!$schonInstalliert && $bereit && $_SERVER['REQUEST_METHOD'] === 'POST') {

    if (post('sperre_ok') !== '1') {
        $fehler = FM\Setup::fehlerDerEingaben($e);
        array_unshift($fehler, FM\Lang::t('setup.ablauf.sperre_fehlt'));
    } else {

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

$icon = @file_get_contents(WURZEL . '/icons/icon-transparent.svg');
if ($icon !== false) {
    $icon = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $icon);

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
      <ul><?php foreach ($fehler as $f): ?><li><?= h($f) ?></li><?php endforeach; ?></ul>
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

  <form method="post" action="setup.php">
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
      <input type="password" id="db_pass" name="db_pass" value="<?= h($e['db_pass']) ?>">

      <label for="table_prefix"><?= h(FM\Lang::t('setup.db.prefix_label')) ?></label>
      <input type="text" id="table_prefix" name="table_prefix" value="<?= h($e['table_prefix']) ?>">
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
        <input type="text" id="frei_kennung" name="frei_kennung"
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
