<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

require_once __DIR__ . '/../../lib/ErrorHandler.php';
FM\ErrorHandler::install();

date_default_timezone_set('UTC');












foreach (array('B64','Ed','Cert','Roots','Sig','Config','Request','Reply','Db','Store',
               'Metrics','Events','BackupStore','Backup','Session','Audit','Auth','Challenge',
               'Alarm','MailConfig','Mailer','AlarmMail') as $m) {
    require_once __DIR__ . '/../../lib/' . $m . '.php';
}






require_once __DIR__ . '/../../lib/Ui/Fleet.php';
require_once __DIR__ . '/../../lib/Api/Sync.php';

$cfg = FM\Config::load();
$pdo = FM\Db::connect($cfg['db']);
$out = FM\Api\Sync::handle(FM\Request::fromGlobals(), $cfg, $pdo);

$kp = FM\Ed::seedKeypair(FM\B64::decode($cfg['srv_seed']));
FM\Reply::json($out['status'], $out['data'], $kp[1]);
