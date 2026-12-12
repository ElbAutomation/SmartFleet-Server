<?php
// POST /api/gwpaket.php - Stueck eines Firmwarepakets fuer ein
// SmartFleet-Gateway (Spec 2026-10-11-esp32-p4b-fernwartung, 16.3).
//
// Pruefung wie api/rpc.php (Absender, Zeitfenster, Nonce, Signatur, erst
// danach parsen). Rumpf {"id": "<32 hex>", "ab": <Byte>}.
declare(strict_types=1);

namespace FM\Api;

require_once __DIR__ . '/../Geraet.php';
require_once __DIR__ . '/../GwPaket.php';

use FM\Geraet;
use FM\GwPaket as Paket;
use FM\Request;
use FM\Store;
use PDO;

final class GwPaket
{
    /** @return array ['status'=>int,'data'=>array] */
    public static function handle(array $req, array $cfg, PDO $pdo): array
    {
        if ($req['method'] !== 'POST') {
            return array('status' => 405, 'data' => array('error' => 'method'));
        }
        if (Request::tooLarge($req)) {
            return array('status' => 413, 'data' => array('error' => 'too_large'));
        }
        $now = time();
        $geraet = Geraet::authentisieren($req, new Store($pdo), $now);
        if ($geraet === null) {
            return array('status' => 401, 'data' => array('error' => 'unauthorized'));
        }
        $in = json_decode((string)$req['body'], true);
        if (!is_array($in) || !isset($in['id'], $in['ab']) || !is_string($in['id']) || !is_int($in['ab'])) {
            return array('status' => 400, 'data' => array('error' => 'bad_json'));
        }
        return Paket::lesen($cfg, (string)$geraet['site_id'], (string)$geraet['id'], $in['id'], $in['ab'], $now);
    }
}
