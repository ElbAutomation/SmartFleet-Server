<?php
/**
 * Ersteinrichtung ohne Browser - fuer das LoxBerry-Server-Plugin.
 *
 *   php lib/setup-cli.php <eingaben.json>
 *
 * Dieselben Schritte wie setup.php (FM\Setup::einrichten), aber die Eingaben
 * kommen aus einer JSON-Datei statt aus einem Formular. Die Datei statt
 * Argumenten: Datenbank-Passwort und Lizenzdaten stuenden sonst in der
 * Prozessliste. Der Aufrufer legt sie mit den Rechten 0600 an und loescht
 * sie danach.
 *
 * Felder: db_host db_port db_name db_user db_pass table_prefix admin_mail
 * base_url lizenz_art ('frei'|'partner') frei_kennung frei_name partner_code
 * und optional mail (array, wird als 'mail'-Block in config.php geschrieben)
 * sowie statistik (bool, ohne Angabe aus - die Installationsstatistik).
 *
 * Exitcodes: 0 eingerichtet, 1 Einrichtung gescheitert (Meldungen zeilenweise
 * auf stderr), 2 falscher Aufruf, 3 schon eingerichtet (config.php existiert).
 *
 * KEINE HTTPS-PRUEFUNG wie in setup.php: Die gilt dem Weg Browser -> Server,
 * ueber den dort Datenbank-Passwort und Schluessel gehen. Hier laeuft alles
 * lokal auf derselben Maschine.
 *
 * Liegt in lib/ und ist damit ueber den Webserver gesperrt (lib/.htaccess);
 * zusaetzlich verweigert die Datei jeden Aufruf, der nicht von der
 * Kommandozeile kommt.
 *
 * PHP 7.4 ist die Zielversion. Keine Sprachfeatures ab 8.0.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

date_default_timezone_set('UTC');

require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Setup.php';

$wurzel = dirname(__DIR__);

if (!isset($argv[1]) || $argv[1] === '') {
    fwrite(STDERR, "Aufruf: php lib/setup-cli.php <eingaben.json>\n");
    exit(2);
}
$roh = @file_get_contents($argv[1]);
if ($roh === false) {
    fwrite(STDERR, "Eingabedatei nicht lesbar: {$argv[1]}\n");
    exit(2);
}
$daten = json_decode($roh, true);
if (!is_array($daten)) {
    fwrite(STDERR, "Eingabedatei ist kein JSON-Objekt: {$argv[1]}\n");
    exit(2);
}

// Derselbe Selbstschutz wie in setup.php: Eine bestehende Installation wird
// nie ueberschrieben - ihre Schluessel sind ersatzlos.
if (is_file($wurzel . '/config.php')) {
    fwrite(STDERR, "Schon eingerichtet: config.php existiert.\n");
    exit(3);
}

$s = static function (string $k) use ($daten): string {
    return isset($daten[$k]) && is_scalar($daten[$k]) ? trim((string)$daten[$k]) : '';
};
$e = array(
    'db_host'      => $s('db_host') !== '' ? $s('db_host') : 'localhost',
    'db_port'      => $s('db_port'),
    'db_name'      => $s('db_name'),
    'db_user'      => $s('db_user'),
    // Das Passwort ungetrimmt, wie in setup.php.
    'db_pass'      => isset($daten['db_pass']) && is_scalar($daten['db_pass']) ? (string)$daten['db_pass'] : '',
    'table_prefix' => $s('table_prefix') !== '' ? $s('table_prefix') : 'smartfleet_',
    'admin_mail'   => $s('admin_mail'),
    'base_url'     => $s('base_url'),
    'lizenz_art'   => $s('lizenz_art') === 'frei' ? 'frei' : 'partner',
    'frei_kennung' => $s('frei_kennung'),
    'frei_name'    => $s('frei_name'),
    // Ohne Angabe aus: Hier sieht niemand den Hinweistext der Einrichtung.
    'statistik'    => isset($daten['statistik']) && $daten['statistik'] === true ? '1' : '',
);
if (isset($daten['mail']) && is_array($daten['mail'])) {
    $e['mail'] = $daten['mail'];
}

// Testhaken: Ein gesetztes FM_SETUP_CLI_FREI_CODE ersetzt den Abruf beim
// Free-Aussteller, damit Tests dort keine Kennungen verbrauchen. Im Betrieb
// ist die Variable nie gesetzt.
$freiCode = getenv('FM_SETUP_CLI_FREI_CODE');
$freeLizenz = ($freiCode !== false && $freiCode !== '')
    ? static function (string $k, string $n) use ($freiCode): array { return array($freiCode, ''); }
    : array('FM\\Setup', 'freeLizenzAnfordern');

$ergebnis = FM\Setup::einrichten($e, $wurzel, $s('partner_code'), $freeLizenz);

if ($ergebnis['fehler']) {
    foreach ($ergebnis['fehler'] as $f) {
        // Die Meldungen sind fuer die HTML-Seite gebaut; im Log zaehlt der Text.
        fwrite(STDERR, html_entity_decode(strip_tags($f), ENT_QUOTES, 'UTF-8') . "\n");
    }
    exit(1);
}
echo "Eingerichtet: " . $e['base_url'] . "\n";
exit(0);
