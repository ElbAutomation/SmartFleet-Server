<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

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

    'db_pass'      => isset($daten['db_pass']) && is_scalar($daten['db_pass']) ? (string)$daten['db_pass'] : '',
    'table_prefix' => $s('table_prefix') !== '' ? $s('table_prefix') : 'smartfleet_',
    'admin_mail'   => $s('admin_mail'),
    'base_url'     => $s('base_url'),
    'lizenz_art'   => $s('lizenz_art') === 'frei' ? 'frei' : 'partner',
    'frei_kennung' => $s('frei_kennung'),
    'frei_name'    => $s('frei_name'),

    'statistik'    => isset($daten['statistik']) && $daten['statistik'] === true ? '1' : '',
);
if (isset($daten['mail']) && is_array($daten['mail'])) {
    $e['mail'] = $daten['mail'];
}

$freiCode = getenv('FM_SETUP_CLI_FREI_CODE');
$freeLizenz = ($freiCode !== false && $freiCode !== '')
    ? static function (string $k, string $n) use ($freiCode): array { return array($freiCode, ''); }
    : array('FM\\Setup', 'freeLizenzAnfordern');

$ergebnis = FM\Setup::einrichten($e, $wurzel, $s('partner_code'), $freeLizenz);

if ($ergebnis['fehler']) {
    foreach ($ergebnis['fehler'] as $f) {

        fwrite(STDERR, html_entity_decode(strip_tags($f), ENT_QUOTES, 'UTF-8') . "\n");
    }
    exit(1);
}
echo "Eingerichtet: " . $e['base_url'] . "\n";
exit(0);
