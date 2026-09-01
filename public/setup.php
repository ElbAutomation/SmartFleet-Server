<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).































declare(strict_types=1);

const WURZEL = __DIR__ . '/..';
const CONFIG = WURZEL . '/config.php';










function pruefe_umgebung(): array
{
    $p = array();

    $p[] = array(
        'name' => 'PHP 7.4 oder neuer',
        'ist'  => PHP_VERSION,
        'ok'   => version_compare(PHP_VERSION, '7.4.0', '>='),
        'hilf' => 'Im Kundenmenü des Hosters lässt sich die PHP-Version meist umstellen.',
    );



    foreach (array('sodium', 'json', 'hash', 'pdo_mysql', 'mbstring') as $ext) {
        $p[] = array(
            'name' => 'PHP-Erweiterung ' . $ext,
            'ist'  => extension_loaded($ext) ? 'vorhanden' : 'fehlt',
            'ok'   => extension_loaded($ext),
            'hilf' => 'Diese Erweiterung ist bei nahezu jedem Hoster vorhanden; '
                    . 'notfalls im Kundenmenü aktivieren.',
        );
    }





    $p[] = array(
        'name' => 'Verzeichnis beschreibbar',
        'ist'  => is_writable(WURZEL) ? 'ja' : 'nein',
        'ok'   => is_writable(WURZEL),
        'hilf' => 'Wenn nicht: Am Ende zeigt diese Seite den Inhalt von config.php '
                . 'zum Selbst-Hochladen an. Die Installation gelingt auch so.',
    );

    return $p;
}




















function erzeuge_pki(string $partnerId): array
{




    require_once WURZEL . '/lib/B64.php';
    require_once WURZEL . '/lib/Ed.php';
    require_once WURZEL . '/lib/Cert.php';

    $jetzt = time();
    $nbf   = $jetzt - 3600;
    $exp   = $jetzt + (10 * 365 * 86400);






    $wurzelSeed = random_bytes(32);
    $caSeed     = random_bytes(32);
    $srvSeed    = random_bytes(32);

    list($wurzelPub, $wurzelSec) = FM\Ed::seedKeypair($wurzelSeed);
    list($caPub,     $caSec)     = FM\Ed::seedKeypair($caSeed);
    list($srvPub,    $srvSec)    = FM\Ed::seedKeypair($srvSeed);


    $caCert = FM\Cert::encode(array(
        'v'    => 1,
        'typ'  => 'ca',
        'sub'  => $partnerId,
        'pub'  => FM\B64::encode($caPub),
        'iss'  => 'root:a',
        'tier' => 'team',
        'nbf'  => $nbf,
        'exp'  => $exp,
    ), $wurzelSec);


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
        'root_pub'  => FM\B64::encode($wurzelPub),
        'root_seed' => FM\B64::encode($wurzelSeed),
        'ca_seed'   => FM\B64::encode($caSeed),
        'ca_cert'   => $caCert,
        'srv_seed'  => FM\B64::encode($srvSeed),

        'srv_chain' => $srvCert . '~' . $caCert,
    );
}





function config_inhalt(array $e, array $pki): string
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
        . "    'db' => array(\n"
        . "        'dsn'  => " . $z($e['dsn']) . ",\n"
        . "        'user' => " . $z($e['db_user']) . ",\n"
        . "        'pass' => " . $z($e['db_pass']) . ",\n"
        . "    ),\n"
        . "    'partner_id' => " . $z($e['partner_id']) . ",\n"
        . "    'srv_chain'  => " . $z($pki['srv_chain']) . ",\n"
        . "    'srv_seed'   => " . $z($pki['srv_seed']) . ",\n"
        . "    'ca_seed'    => " . $z($pki['ca_seed']) . ",\n"
        . "    'ca_cert'    => " . $z($pki['ca_cert']) . ",\n"
        . "    'admin_mail' => " . $z($e['admin_mail']) . ",\n"
        . "    'base_url'   => " . $z($e['base_url']) . ",\n"
        . "    'data_dir'   => __DIR__ . '/fmdata',\n"
        . "    'backup_dir' => __DIR__ . '/fmdata/backups',\n"
        . "    // Notzugang: siehe Handbuch. Auf true gesetzt und diese Datei\n"
        . "    // gespeichert, schaltet er sich ein; auf false wieder aus.\n"
        . "    'notzugang'  => false,\n"
        . ");\n";
}

function roots_inhalt(string $rootPub): string
{








    return "<?php\n"
        . "// Die Vertrauenswurzel DIESER Installation, erzeugt von setup.php.\n"
        . "//\n"
        . "// Kein Geheimnis: Der oeffentliche Teil steht ohnehin in jedem\n"
        . "// Bereitstellungscode. Aendern heisst aber, die ganze Flotte\n"
        . "// auszusperren - jeder Standort prueft seine Kette gegen genau\n"
        . "// diesen Wert.\n"
        . "declare(strict_types=1);\n\n"
        . "namespace FM;\n\n"
        . "final class Roots\n"
        . "{\n"
        . "    const ROOTS_B64 = array(\n"
        . "        'root:a' => '" . $rootPub . "',\n"
        . "        // 'root:b' => '',\n"
        . "    );\n\n"
        . "    /** @return array Kennung => roher 32-Byte-Pubkey */\n"
        . "    public static function all(): array\n"
        . "    {\n"
        . "        \$out = array();\n"
        . "        foreach (self::ROOTS_B64 as \$id => \$b64) {\n"
        . "            if (\$b64 === '') {\n"
        . "                continue;\n"
        . "            }\n"
        . "            \$out[\$id] = B64::decode(\$b64);\n"
        . "        }\n"
        . "        return \$out;\n"
        . "    }\n"
        . "}\n";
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





function post(string $k): string
{
    return isset($_POST[$k]) ? trim((string) $_POST[$k]) : '';
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}










function basis_url_vorschlag(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
              && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';


    $pfad = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '';
    $pfad = str_replace('\\', '/', dirname($pfad));
    if ($pfad === '/' || $pfad === '.') {
        $pfad = '';
    }

    return ($https ? 'https://' : 'http://') . $host . $pfad;
}

function fehler_der_eingaben(array $e): array
{
    $f = array();

    if ($e['dsn'] === '' || strpos($e['dsn'], 'mysql:') !== 0) {
        $f[] = 'Die Datenbank-Adresse muss mit "mysql:" beginnen.';
    }
    if ($e['db_user'] === '') {
        $f[] = 'Der Datenbank-Benutzer fehlt.';
    }


    if (!preg_match('/\A[a-z0-9][a-z0-9_.-]{1,60}\z/', $e['partner_kurz'])) {
        $f[] = 'Die Kennung darf nur Kleinbuchstaben, Ziffern, Punkt, '
             . 'Bindestrich und Unterstrich enthalten (2 bis 61 Zeichen).';
    }
    if (!filter_var($e['admin_mail'], FILTER_VALIDATE_EMAIL)) {
        $f[] = 'Die E-Mail-Adresse ist nicht gültig.';
    }
    if ($e['base_url'] === '' || !preg_match('#\Ahttps?://#', $e['base_url'])) {
        $f[] = 'Die Adresse muss mit http:// oder https:// beginnen.';
    }

    return $f;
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
    'dsn'          => post('dsn') !== '' ? post('dsn') : 'mysql:host=localhost;dbname=;charset=utf8mb4',
    'db_user'      => post('db_user'),
    'db_pass'      => post('db_pass'),
    'partner_kurz' => post('partner_kurz'),
    'admin_mail'   => post('admin_mail'),
    'base_url'     => post('base_url') !== '' ? post('base_url') : basis_url_vorschlag(),
);
$e['partner_id'] = 'partner:' . $e['partner_kurz'];

if (!$schonInstalliert && $bereit && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $fehler = fehler_der_eingaben($e);

    if (!$fehler) {



        try {
            require_once WURZEL . '/lib/Db.php';


            $pdo = FM\Db::connect(array(
                'dsn' => $e['dsn'], 'user' => $e['db_user'], 'pass' => $e['db_pass'],
            ));
            FM\Db::migrate($pdo);
        } catch (Throwable $ex) {
            $fehler[] = 'Die Datenbank antwortet nicht: ' . $ex->getMessage();
        }
    }

    if (!$fehler) {
        $pki = erzeuge_pki($e['partner_id']);

        if (!verzeichnis_anlegen(WURZEL . '/fmdata')
            || !verzeichnis_anlegen(WURZEL . '/fmdata/backups')) {
            $fehler[] = 'Das Verzeichnis fmdata liess sich nicht anlegen. '
                      . 'Bitte per FTP anlegen und beschreibbar machen.';
        }

        $rootsDatei = WURZEL . '/lib/Roots.php';
        $configText = config_inhalt($e, $pki);

        $ok1 = @file_put_contents(CONFIG, $configText) !== false;
        $ok2 = @file_put_contents($rootsDatei, roots_inhalt($pki['root_pub'])) !== false;

        if ($ok1 && $ok2) {
            @chmod(CONFIG, 0640);
            $fertig     = true;
            $configText = null;
        } else {





            $fehler[] = 'Die Dateien liessen sich nicht schreiben - siehe unten.';
        }
    }
}
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>SmartFleet Server einrichten</title>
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
p{margin:0 0 14px;max-width:64ch}
.gedaempft{color:var(--gedaempft)}
.karte{background:var(--flaeche);border:1px solid var(--rahmen);border-radius:12px;
       padding:22px 24px;margin-bottom:18px}
table.pruef{border-collapse:collapse;width:100%;font-size:14.5px}
table.pruef td{padding:7px 10px 7px 0;border-bottom:1px solid var(--rahmen);vertical-align:top}
table.pruef tr:last-child td{border-bottom:none}
.ja{color:var(--gruen);font-weight:600;white-space:nowrap}
.nein{color:var(--rot);font-weight:600;white-space:nowrap}
label{display:block;font-weight:600;font-size:14.5px;margin:16px 0 5px}
input[type=text],input[type=password],input[type=email]{
  width:100%;padding:9px 11px;border:1px solid var(--rahmen);border-radius:7px;
  font:15px ui-monospace,monospace;background:var(--flaeche);color:var(--text)}
.hinweis{font-size:13.5px;color:var(--gedaempft);margin:5px 0 0}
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
</style>
</head>
<body>
<div class="blatt">

<p class="marke">SmartFleet Server</p>
<h1>Einrichtung</h1>

<?php if ($schonInstalliert): ?>
  <div class="karte">
    <h2 style="margin-top:0">Dieser Server ist bereits eingerichtet</h2>
    <p>
      Es gibt schon eine <code>config.php</code>. Diese Seite tut nichts mehr —
      sie würde sonst die Schlüssel dieser Installation überschreiben, und
      danach käme kein Standort mehr durch.
    </p>
    <p>
      Zur Anmeldung geht es hier entlang:
      <a href="ui/login.php">ui/login.php</a>
    </p>
    <p class="gedaempft">
      Soll wirklich neu eingerichtet werden, muss <code>config.php</code>
      zuerst von Hand gelöscht werden — mit allem, was daran hängt.
    </p>
  </div>

<?php elseif ($fertig): ?>
  <div class="gut">
    <h2 style="margin-top:0">Eingerichtet</h2>
    <p>
      Datenbank angelegt, Schlüssel erzeugt, <code>config.php</code>
      geschrieben. Der Server ist bereit.
    </p>
  </div>
  <div class="karte">
    <h2 style="margin-top:0">Der nächste Schritt</h2>
    <p>
      Es fehlt noch der erste Zugang. Ihn legt die Anmeldeseite an — aber erst,
      nachdem sie eine Testmail an <code><?= h($e['admin_mail']) ?></code>
      zugestellt hat. <strong>Ohne erprobten Mailweg gibt es keinen Zugang:</strong>
      Sonst stünden Sie nach dem ersten vergessenen Passwort vor einer Tür
      ohne Klinke.
    </p>
    <p><a href="ui/login.php">Weiter zur Anmeldung</a></p>
  </div>
  <div class="karte">
    <h2 style="margin-top:0">Noch zwei Handgriffe</h2>
    <p>
      <strong>Diese Datei löschen.</strong> <code>setup.php</code> verweigert ab
      jetzt zwar den Dienst, aber weg ist besser als wirkungslos.
    </p>
    <p>
      <strong><code>config.php</code> sichern.</strong> Darin stehen die privaten
      Schlüssel dieser Installation, und sie sind ersatzlos: Geht die Datei
      verloren, müssen alle Standorte neu gekoppelt werden.
    </p>
  </div>

<?php elseif (!$bereit): ?>
  <div class="fehler">
    <strong>Dieser Server erfüllt noch nicht alle Voraussetzungen.</strong>
  </div>
  <div class="karte">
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
      <strong>So geht es noch nicht weiter:</strong>
      <ul><?php foreach ($fehler as $f): ?><li><?= h($f) ?></li><?php endforeach; ?></ul>
    </div>
  <?php endif; ?>

  <?php if ($configText !== null): ?>
    <div class="karte">
      <h2 style="margin-top:0">Bitte selbst hochladen</h2>
      <p>
        PHP darf hier nicht schreiben — das ist bei FTP-Installationen normal
        und kein Fehler Ihrerseits. Legen Sie den folgenden Inhalt als
        <code>config.php</code> <strong>eine Ebene über diesem Verzeichnis</strong>
        an und laden Sie ihn per FTP hoch.
      </p>
      <p class="gedaempft">
        Die Datenbank ist bereits eingerichtet; die Schlüssel unten gehören zu
        dieser Installation. Danach rufen Sie
        <a href="ui/login.php">ui/login.php</a> auf.
      </p>
      <pre><?= h($configText) ?></pre>
    </div>
  <?php endif; ?>

  <div class="karte">
    <p style="margin-top:0">
      Diese Seite richtet den Server ein: Sie legt die Datenbank an, erzeugt
      die Schlüssel dieser Installation und schreibt die Konfiguration.
      <strong>Die Schlüssel entstehen hier und verlassen diesen Server nie</strong> —
      deshalb gibt es keine Fertigpackung, die man nur auspacken müsste.
    </p>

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
      <h2 style="margin-top:0">Datenbank</h2>
      <p class="gedaempft">
        Eine leere MySQL- oder MariaDB-Datenbank. Die Zugangsdaten stehen im
        Kundenmenü Ihres Hosters.
      </p>

      <label for="dsn">Adresse der Datenbank</label>
      <input type="text" id="dsn" name="dsn" value="<?= h($e['dsn']) ?>">
      <p class="hinweis">
        Meist genügt es, <code>dbname=</code> um den Namen der Datenbank zu
        ergänzen. <code>localhost</code> stimmt bei fast allen Hostern.
      </p>

      <label for="db_user">Benutzer</label>
      <input type="text" id="db_user" name="db_user" value="<?= h($e['db_user']) ?>">

      <label for="db_pass">Passwort</label>
      <input type="password" id="db_pass" name="db_pass" value="<?= h($e['db_pass']) ?>">
    </div>

    <div class="karte">
      <h2 style="margin-top:0">Ihre Kennung</h2>
      <label for="partner_kurz">Kennung dieses Partners</label>
      <input type="text" id="partner_kurz" name="partner_kurz"
             value="<?= h($e['partner_kurz']) ?>" placeholder="mustermann-elektro">
      <p class="hinweis">
        Sie steht in jedem Zertifikat dieser Installation und
        <strong>lässt sich später nicht mehr ändern</strong>. Kleinbuchstaben,
        Ziffern, Punkt, Bindestrich, Unterstrich.
      </p>

      <label for="admin_mail">E-Mail-Adresse für Warnungen</label>
      <input type="email" id="admin_mail" name="admin_mail" value="<?= h($e['admin_mail']) ?>">
      <p class="hinweis">
        Hierhin gehen Alarme und der Notzugang — und nur hierhin. Nehmen Sie
        eine Adresse, die Sie täglich lesen.
      </p>

      <label for="base_url">Adresse dieses Servers</label>
      <input type="text" id="base_url" name="base_url" value="<?= h($e['base_url']) ?>">
      <p class="hinweis">
        Aus dem Aufruf abgeleitet. <strong>Sie muss genau stimmen</strong>,
        einschließlich Unterverzeichnis: Die Standorte signieren den Pfad mit,
        und eine abweichende Adresse lässt jede Meldung mit Fehler 401
        scheitern.
      </p>
    </div>

    <button type="submit">Jetzt einrichten</button>
    <p class="hinweis" style="margin-top:12px">
      Der erste Zugang wird danach auf der Anmeldeseite angelegt — nach einer
      geglückten Testmail.
    </p>
  </form>

<?php endif; ?>

</div>
</body>
</html>
