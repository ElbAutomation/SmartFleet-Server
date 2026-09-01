<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).








declare(strict_types=1);

namespace FM\Api;

use FM\B64;
use FM\Cert;
use FM\Ed;
use FM\Request;
use FM\Store;
use FM\StoreException;
use PDO;
use Throwable;

final class Enroll
{

    const SITE_DAYS = 400;

    public static function handle(array $req, array $cfg, PDO $pdo): array
    {
        if ($req['method'] !== 'POST') {
            return array('status' => 405, 'data' => array('error' => 'method'));
        }
        if (Request::tooLarge($req)) {
            return array('status' => 413, 'data' => array('error' => 'too_large'));
        }

        $in = json_decode((string)$req['body'], true);
        if (!is_array($in)) {
            return array('status' => 400, 'data' => array('error' => 'bad_json'));
        }
        foreach (array('v', 'token', 'pub', 'name', 'ts', 'selfsig') as $f) {
            if (!isset($in[$f])) {
                return array('status' => 400, 'data' => array('error' => 'missing_field'));
            }
        }



        foreach (array('token', 'pub', 'name', 'selfsig') as $f) {
            if (!is_string($in[$f])) {
                return array('status' => 400, 'data' => array('error' => 'bad_encoding'));
            }
        }
        foreach (array('v', 'ts') as $f) {
            if (!is_int($in[$f]) && !is_float($in[$f])) {
                return array('status' => 400, 'data' => array('error' => 'bad_encoding'));
            }
        }
        if ((int)$in['v'] !== 1) {
            return array('status' => 400, 'data' => array('error' => 'bad_version'));
        }



        try {
            $pub = B64::decode((string)$in['pub']);
            $sig = B64::decode((string)$in['selfsig']);
        } catch (Throwable $e) {
            return array('status' => 400, 'data' => array('error' => 'bad_encoding'));
        }
        if (strlen($pub) !== 32) {
            return array('status' => 400, 'data' => array('error' => 'bad_pubkey'));
        }
        $selfMsg = "enroll\n" . $in['token'] . "\n" . $in['pub'] . "\n" . (int)$in['ts'];
        if (!Ed::verify($pub, $selfMsg, $sig)) {


            return array('status' => 403, 'data' => array('error' => 'enroll_denied'));
        }

        $now   = time();
        $store = new Store($pdo);


        try {
            $store->takeToken((string)$in['token'], $now);
        } catch (StoreException $e) {
            return array('status' => 403, 'data' => array('error' => 'enroll_denied'));
        }


        $caKp   = Ed::seedKeypair(B64::decode((string)$cfg['ca_seed']));
        $caCert = isset($cfg['ca_cert']) && $cfg['ca_cert'] !== ''
            ? (string)$cfg['ca_cert']
            : self::caCertFromChain((string)$cfg['srv_chain']);

        $siteId = $store->newSiteId();
        $cert = Cert::encode(array(
            'v'   => 1,
            'typ' => 'site',
            'sub' => $siteId,
            'pub' => (string)$in['pub'],
            'iss' => (string)$cfg['partner_id'],
            'nbf' => $now - 300,
            'exp' => $now + self::SITE_DAYS * 86400,
        ), $caKp[1]);
        $chain = $cert . '~' . $caCert;


        $name = mb_substr(trim((string)$in['name']), 0, 190);
        if ($name === '') {
            $name = $siteId;
        }
        $store->createSite($siteId, $name, $pub, $chain, $now);
        $store->bindTokenToSite((string)$in['token'], $siteId);

        return array('status' => 200, 'data' => array(
            'status'      => 'issued',
            'site'        => $siteId,
            'chain'       => $chain,
            'server_time' => $now,
        ));
    }







    public static function caCertFromChain(string $srvChain): string
    {
        $parts = explode('~', $srvChain);
        return isset($parts[1]) ? $parts[1] : '';
    }
}
