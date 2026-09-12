<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Api;

use FM\Backup;
use FM\BackupStore;
use FM\Request;
use FM\Sig;
use FM\SigException;
use FM\Store;
use PDO;

final class BackupInit
{
    public static function handle(array $req, array $cfg, PDO $pdo): array
    {
        if ($req['method'] !== 'POST') {
            return array('status' => 405, 'data' => array('error' => 'method'));
        }
        if (Request::tooLarge($req)) {
            return array('status' => 413, 'data' => array('error' => 'too_large'));
        }

        $now    = time();
        $store  = new Store($pdo);
        $siteId = Request::header($req, 'X-FM-Site');

        $deny = array('status' => 401, 'data' => array('error' => 'unauthorized'));

        if ($siteId === '') {
            return $deny;
        }
        $site = $store->siteById($siteId);
        if (count($site) === 0 || $site['state'] !== 'active') {
            return $deny;
        }
        $pub = (string)$site['pub'];
        if (strlen($pub) !== 32) {
            return $deny;
        }

        try {
            Sig::checkRequest(
                array(
                    'method' => $req['method'],
                    'path'   => $req['path'],
                    'time'   => (int)Request::header($req, 'X-FM-Time'),
                    'nonce'  => Request::header($req, 'X-FM-Nonce'),
                    'sig'    => Request::header($req, 'X-FM-Sig'),
                    'body'   => (string)$req['body'],
                ),
                $pub,
                array(
                    'now' => $now,
                    'nonce_seen' => function ($n) use ($store, $siteId, $now) {
                        return !$store->nonceInsert($siteId, $n, $now);
                    },
                )
            );
        } catch (SigException $e) {
            return $deny;
        }

        $in = json_decode((string)$req['body'], true);
        if (!is_array($in)) {
            return array('status' => 400, 'data' => array('error' => 'bad_json'));
        }

        if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
            return array('status' => 500, 'data' => array(
                'error' => 'not_configured', 'message' => 'Keine Backup-Ablage konfiguriert.'));
        }
        $bs = new BackupStore($cfg['storage_dir']);
        $bs->ensure();

        return Backup::init($pdo, $bs, $siteId, $in, $now, $store->config($siteId), $cfg);
    }
}
