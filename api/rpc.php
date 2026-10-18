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
FM\Wartung::sperre('api');

foreach (array('B64', 'Ed', 'Cert', 'Roots', 'Sig', 'Config', 'Request', 'Reply', 'Db', 'Store', 'Events', 'Lang',
               'Challenge', 'Nummern', 'Uebersetzung', 'Geraet', 'Lizenz', 'Fernwartung', 'Rpc') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Api/Rpc.php';

$cfg = FM\Config::load();
$pdo = FM\Db::connect($cfg['db']);
$out = FM\Api\Rpc::handle(FM\Request::fromGlobals(), $cfg, $pdo);

$kp = FM\Ed::seedKeypair(FM\B64::decode($cfg['srv_seed']));
FM\Reply::json($out['status'], $out['data'], $kp[1]);
