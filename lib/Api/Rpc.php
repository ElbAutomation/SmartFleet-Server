<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Api;

require_once __DIR__ . '/../Geraet.php';
require_once __DIR__ . '/../Nummern.php';
require_once __DIR__ . '/../Uebersetzung.php';
require_once __DIR__ . '/../Fernwartung.php';
require_once __DIR__ . '/../Rpc.php';

use FM\Geraet;
use FM\Request;
use FM\Rpc as RpcLogik;
use FM\Store;
use PDO;

final class Rpc
{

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
        if (!is_array($in)) {
            return array('status' => 400, 'data' => array('error' => 'bad_json'));
        }
        try {
            return RpcLogik::poll($pdo, $geraet, $in, $now);
        } catch (\PDOException $e) {

            if ($e->getCode() === '42S02') {
                return array('status' => 503, 'data' => array('error' => 'nicht_bereit'));
            }
            throw $e;
        }
    }
}
