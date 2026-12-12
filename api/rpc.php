<?php
declare(strict_types=1);

// POST /api/rpc.php - Fernwartungssitzung eines SmartFleet-Gateways (Spec
// 2026-10-11-esp32-p4b-fernwartung). Verkabelung wie api/sync.php; die
// Entscheidungen stehen in FM\Api\Rpc und FM\Rpc.

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install();

date_default_timezone_set('UTC');

// Waehrend eines Server-Updates keine Fernwartung - der Code wird gerade
// ausgetauscht. Das Geraet versucht es im naechsten Takt wieder.
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('api');

// Kein Autoloader: jede benutzte Klasse hier laden.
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
