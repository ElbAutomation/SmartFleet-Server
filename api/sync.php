<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install();

date_default_timezone_set('UTC');

require_once __DIR__ . '/../lib/Wartung.php';
if (FM\Wartung::aktiv(time())) {
    foreach (array('B64', 'Ed', 'Config', 'Db', 'Version', 'ReleaseKey') as $m) {
        require_once __DIR__ . '/../lib/' . $m . '.php';
    }
    require_once __DIR__ . '/../lib/Update/Lader.php';
    try {
        $cfg = FM\Config::load();
        FM\Update\Lader::weiterInWartung(dirname(__DIR__), $cfg, FM\Db::connect($cfg['db']), time());
    } catch (Throwable $e) {
        error_log('fm sync: Update im Wartungsmodus: ' . $e->getMessage());
    }
    FM\Wartung::sperre('api');
}

foreach (array('B64','Ed','Cert','Roots','Sig','Config','Request','Reply','Db','Store',
               'Metrics','Events','BackupStore','Backup','Session','Audit','Auth','Challenge',
               'AlarmPruefung','AlarmLauf','AlarmVersand','AlarmStandard','MailConfig','Mailer','Vault','Lizenz','Chart','ChartKatalog',
               'ElementkatalogUpdate','ElementAnalyse','Version','GeraeteUpdate','Statistik','LoxoneFirmware') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}

require_once __DIR__ . '/../lib/Ui/Fleet.php';
require_once __DIR__ . '/../lib/Api/Sync.php';

$cfg = FM\Config::load();
$pdo = FM\Db::connect($cfg['db']);
$out = FM\Api\Sync::handle(FM\Request::fromGlobals(), $cfg, $pdo);

$kp = FM\Ed::seedKeypair(FM\B64::decode($cfg['srv_seed']));
FM\Reply::json($out['status'], $out['data'], $kp[1]);
