<?php
declare(strict_types=1);

// POST /api/gwpaket.php - ein SmartFleet-Gateway holt ein in der Fernwartung
// hochgeladenes Firmwarepaket ab (Spec 2026-10-11-esp32-p4b-fernwartung,
// 16.3). Verkabelung wie api/rpc.php; die Entscheidungen stehen in
// FM\Api\GwPaket und FM\GwPaket.

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install();

date_default_timezone_set('UTC');

require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('api');

// Kein Autoloader: jede benutzte Klasse hier laden.
foreach (array('B64', 'Ed', 'Cert', 'Roots', 'Sig', 'Config', 'Request', 'Reply', 'Db', 'Store', 'Events', 'Lang',
               'Challenge', 'Nummern', 'Uebersetzung', 'Geraet', 'Lizenz', 'GwPaket') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Api/GwPaket.php';

$cfg = FM\Config::load();
$pdo = FM\Db::connect($cfg['db']);
$out = FM\Api\GwPaket::handle(FM\Request::fromGlobals(), $cfg, $pdo);

$kp = FM\Ed::seedKeypair(FM\B64::decode($cfg['srv_seed']));
FM\Reply::json($out['status'], $out['data'], $kp[1]);
