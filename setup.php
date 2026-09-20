<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

const WURZEL = __DIR__;
const CONFIG = WURZEL . '/config.php';

require_once WURZEL . '/lib/Lang.php';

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

function erzeuge_srv_zertifikat(string $partnerId, string $caSeedB64, string $caCert): array
{
    require_once WURZEL . '/lib/B64.php';
    require_once WURZEL . '/lib/Ed.php';
    require_once WURZEL . '/lib/Cert.php';

    $jetzt = time();
    $nbf   = $jetzt - 3600;
    $exp   = $jetzt + (10 * 365 * 86400);

    $caSeed = FM\B64::decode($caSeedB64);
    list(, $caSec) = FM\Ed::seedKeypair($caSeed);

    $srvSeed = random_bytes(32);
    list($srvPub, $srvSec) = FM\Ed::seedKeypair($srvSeed);

    $srvCert = FM\Cert::encode(array(
        'v'   => 1,
        'typ' => 'srv',
        'sub' => $partnerId . '/srv',
        'pub' => FM\B64::encode($srvPub),
        'iss' => $partnerId,
        'nbf' => $nbf,
        'exp' => $exp,
    ), $caSec);

    return array(
        'srv_seed'  => FM\B64::encode($srvSeed),
        'srv_chain' => $srvCert . '~' . $caCert,
    );
}

function config_inhalt(array $e, array $partnerDaten, array $srv): string
{
    $z = static function ($s) { return var_export((string) $s, true); };

    return "<?php\n"
        . "// Erzeugt von setup.php am " . date('Y-m-d H:i') . ".\n"
        . "//\n"
        . "// DIESE DATEI ENTHAELT GEHEIMNISSE: die Zugangsdaten der Datenbank\n"
        . "// und die privaten Schluessel dieser Installation. Sie gehoert nicht\n"
        . "// in ein Repository, nicht in eine Sicherung, die andere lesen\n"
        . "// koennen, und nicht in ein Verzeichnis, das der Webserver\n"
        . "// ausliefert. Die .htaccess daneben sperrt sie zusaetzlich.\n"
        . "//\n"
        . "// srv_seed und ca_seed sind ERSATZLOS. Geht diese Datei verloren,\n"
        . "// muessen alle Standorte neu gekoppelt werden.\n"
        . "return array(\n"
        . "    // table_prefix steht MIT IN diesem Block, nicht daneben: jeder\n"
        . "    // Aufrufer im Server reicht \$cfg['db'] unveraendert an\n"
        . "    // FM\\Db::connect() weiter (siehe dort) - ein Prefix ausserhalb\n"
        . "    // dieses Blocks wuerde nie ankommen.\n"
        . "    'db' => array(\n"
        . "        'dsn'          => " . $z($e['dsn']) . ",\n"
        . "        'user'         => " . $z($e['db_user']) . ",\n"
        . "        'pass'         => " . $z($e['db_pass']) . ",\n"
        . "        'table_prefix' => " . $z($e['table_prefix']) . ",\n"
        . "    ),\n"
        . "    'partner_id'  => " . $z($partnerDaten['partner_id']) . ",\n"
        . "    'srv_chain'   => " . $z($srv['srv_chain']) . ",\n"
        . "    'srv_seed'    => " . $z($srv['srv_seed']) . ",\n"
        . "    'ca_seed'     => " . $z($partnerDaten['ca_seed']) . ",\n"
        . "    'ca_cert'     => " . $z($partnerDaten['ca_cert']) . ",\n"
        . "    'admin_mail'  => " . $z($e['admin_mail']) . ",\n"
        . "    'base_url'    => " . $z($e['base_url']) . ",\n"
        . "    'data_dir'    => __DIR__ . '/fmdata',\n"
        . "    'storage_dir' => __DIR__ . '/fmdata/storage',\n"
        . "    // Notzugang: siehe Handbuch. Auf true gesetzt und diese Datei\n"
        . "    // gespeichert, schaltet er sich ein; auf false wieder aus.\n"
        . "    'notzugang'   => false,\n"
        . ");\n";
}

function verzeichnis_anlegen(string $pfad): bool
{
    if (!is_dir($pfad) && !@mkdir($pfad, 0755, true)) {
        return false;
    }
    @file_put_contents($pfad . '/.htaccess',
        "# Kein Zugriff ueber den Webserver.\n"
        . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    @file_put_contents($pfad . '/index.html', '');
    return true;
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

function partner_code_entpacken(string $code): ?array
{
    require_once WURZEL . '/lib/B64.php';
    require_once WURZEL . '/lib/Ed.php';
    require_once WURZEL . '/lib/Cert.php';

    $code = trim($code);
    if (strpos($code, 'PM1-') !== 0) {
        return null;
    }
    try {
        $json = FM\B64::decode(substr($code, 4));
    } catch (\Throwable $e) {
        return null;
    }
    $daten = json_decode($json, true);
    if (!is_array($daten)) {
        return null;
    }
    foreach (array('partner_id', 'ca_seed', 'ca_cert', 'name') as $f) {
        if (!isset($daten[$f]) || !is_string($daten[$f]) || $daten[$f] === '') {
            return null;
        }
    }

    if (!preg_match('/\Apartner:[a-z0-9][a-z0-9_.-]{1,60}\z/', $daten['partner_id'])
        || strlen($daten['partner_id']) > 190) {
        return null;
    }

    try {
        $caPayload = FM\Cert::decode($daten['ca_cert']);
    } catch (\Throwable $e) {
        return null;
    }

    try {
        $caSeed = FM\B64::decode($daten['ca_seed']);
        if (strlen($caSeed) !== 32) {
            return null;
        }
        list($abgeleiteterPub, ) = FM\Ed::seedKeypair($caSeed);
        $imZertifikat = FM\B64::decode(isset($caPayload['pub']) ? (string)$caPayload['pub'] : '');
    } catch (\Throwable $e) {
        return null;
    }

    if (!hash_equals($imZertifikat, $abgeleiteterPub)) {
        return null;
    }

    if (!isset($caPayload['sub']) || (string)$caPayload['sub'] !== $daten['partner_id']) {
        return null;
    }

    return $daten;
}

const FREE_LIZENZ_URL = 'https://www.smartfleetmanager.de/free_licence/index.php';

function free_lizenz_anfordern(string $kennung, string $name): array
{
    if ($kennung === '') {
        return array('', FM\Lang::t('setup.frei.kennung_fehlt'));
    }
    if ($name === '') {
        return array('', FM\Lang::t('setup.frei.name_fehlt'));
    }

    $body    = http_build_query(array('kennung' => $kennung, 'name' => $name));
    $header  = "Accept: application/json\r\nContent-Type: application/x-www-form-urlencoded\r\n";
    $antwort = null;

    if (function_exists('curl_init')) {
        $ch = curl_init(FREE_LIZENZ_URL);
        curl_setopt_array($ch, array(
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => array('Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,

            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ));
        $ergebnis = curl_exec($ch);
        curl_close($ch);
        $antwort = $ergebnis === false ? null : $ergebnis;
    } elseif ((string)ini_get('allow_url_fopen') !== '') {
        $kontext = stream_context_create(array('http' => array(
            'method'        => 'POST',
            'header'        => $header,
            'content'       => $body,
            'timeout'       => 15,
            'ignore_errors' => true,
        )));
        $ergebnis = @file_get_contents(FREE_LIZENZ_URL, false, $kontext);
        $antwort  = $ergebnis === false ? null : $ergebnis;
    }

    if ($antwort === null) {
        $urlEsc = htmlspecialchars(FREE_LIZENZ_URL, ENT_QUOTES, 'UTF-8');
        return array('', FM\Lang::t('setup.frei.keine_verbindung', $urlEsc, $urlEsc));
    }

    $daten = json_decode($antwort, true);
    if (!is_array($daten)) {
        return array('', FM\Lang::t('setup.frei.antwort_unlesbar'));
    }
    if (isset($daten['code']) && is_string($daten['code']) && strpos($daten['code'], 'PM1-') === 0) {
        return array($daten['code'], '');
    }
    $fehlertext = isset($daten['error']) && is_string($daten['error']) && $daten['error'] !== ''
        ? $daten['error'] : FM\Lang::t('setup.frei.kein_code');
    return array('', $fehlertext);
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

function baue_dsn(string $host, string $port, string $name): string
{
    $dsn = 'mysql:host=' . $host;
    if ($port !== '') {
        $dsn .= ';port=' . $port;
    }
    return $dsn . ';dbname=' . $name . ';charset=utf8mb4';
}

function fehler_der_eingaben(array $e): array
{
    $f = array();

    if ($e['db_host'] === '') {
        $f[] = FM\Lang::t('setup.fehler.db_host');
    }
    if ($e['db_port'] !== '' && !preg_match('/\A[0-9]{1,5}\z/', $e['db_port'])) {
        $f[] = FM\Lang::t('setup.fehler.db_port');
    }
    if ($e['db_name'] === '') {
        $f[] = FM\Lang::t('setup.fehler.db_name');
    }
    if ($e['db_user'] === '') {
        $f[] = FM\Lang::t('setup.fehler.db_user');
    }

    if (!preg_match('/\A[a-z][a-z0-9_]{0,30}_\z/', $e['table_prefix'])) {
        $f[] = FM\Lang::t('setup.fehler.table_prefix');
    }
    if (!filter_var($e['admin_mail'], FILTER_VALIDATE_EMAIL)) {
        $f[] = FM\Lang::t('setup.fehler.admin_mail');
    }
    if ($e['base_url'] === '' || !preg_match('#\Ahttps?://#', $e['base_url'])) {
        $f[] = FM\Lang::t('setup.fehler.base_url');
    }

    return $f;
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
);
$e['dsn'] = baue_dsn($e['db_host'], $e['db_port'], $e['db_name']);

$partnerDaten = null;

if (!$schonInstalliert && $bereit && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once WURZEL . '/lib/B64.php';
    $fehler = fehler_der_eingaben($e);

    if (!$fehler) {

        try {
            require_once WURZEL . '/lib/Db.php';

            $pdo = FM\Db::connect(array(
                'dsn' => $e['dsn'], 'user' => $e['db_user'], 'pass' => $e['db_pass'],
                'table_prefix' => $e['table_prefix'],
            ));
            FM\Db::migrate($pdo);
        } catch (Throwable $ex) {
            $fehler[] = FM\Lang::t('setup.ablauf.db_antwortet_nicht', $ex->getMessage());
        }
    }

    if (!$fehler) {
        if ($e['lizenz_art'] === 'frei') {
            list($freierCode, $freiFehler) = free_lizenz_anfordern($e['frei_kennung'], $e['frei_name']);
            if ($freiFehler !== '') {
                $fehler[] = $freiFehler;
            } else {
                $partnerDaten = partner_code_entpacken($freierCode);
                if ($partnerDaten === null) {

                    $fehler[] = FM\Lang::t('setup.ablauf.frei_fehlgeschlagen');
                }
            }
        } else {
            $partnerDaten = partner_code_entpacken(post('partner_code'));
            if ($partnerDaten === null) {
                $fehler[] = FM\Lang::t('setup.ablauf.code_ungueltig');
            }
        }
    }

    if (!$fehler) {
        $srv = erzeuge_srv_zertifikat(
            $partnerDaten['partner_id'], $partnerDaten['ca_seed'], $partnerDaten['ca_cert']
        );

        if (!verzeichnis_anlegen(WURZEL . '/fmdata')
            || !verzeichnis_anlegen(WURZEL . '/fmdata/storage')) {
            $fehler[] = FM\Lang::t('setup.ablauf.fmdata_fehlgeschlagen');
        }

        $configText = config_inhalt($e, $partnerDaten, $srv);

        $ok1 = @file_put_contents(CONFIG, $configText) !== false;

        if ($ok1) {
            @chmod(CONFIG, 0640);
            $fertig     = true;
            $configText = null;

            require_once WURZEL . '/lib/Db.php';
            try {

                $pdo = FM\Db::connect(array(
                    'dsn' => $e['dsn'], 'user' => $e['db_user'], 'pass' => $e['db_pass'],
                    'table_prefix' => $e['table_prefix'],
                ));
                $pdo->prepare('INSERT INTO fm_partner (id,name,ca_cert,srv_chain,created_at) VALUES (?,?,?,?,?)')
                    ->execute(array(
                        $partnerDaten['partner_id'], $partnerDaten['name'],
                        $partnerDaten['ca_cert'], $srv['srv_chain'], time(),
                    ));
            } catch (\Throwable $e2) {

            }
        } else {

            $fehler[] = FM\Lang::t('setup.ablauf.schreiben_fehlgeschlagen');
        }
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
button{margin-top:26px;padding:11px 22px;border:none;border-radius:8px;
       background:var(--schwarz);color:#fff;font-size:15px;font-weight:600;cursor:pointer}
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
    </table>
  </div>

  <form method="post" action="setup.php">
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

    <button type="submit"><?= h(FM\Lang::t('setup.knopf')) ?></button>
  </form>

<?php endif; ?>

</div>
</body>
</html>
