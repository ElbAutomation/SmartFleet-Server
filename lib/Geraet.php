<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Sig.php';
require_once __DIR__ . '/Request.php';
require_once __DIR__ . '/Lizenz.php';

final class Geraet
{

    const STANDARD_MAX = array('free' => 1, 'silver' => 0, 'gold' => 0, 'enterprise' => 0);

    public static function maxGeraete(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): int
    {
        $g = Lizenz::grenzen($tier, 'geraete', $pfad, $signer);
        if (is_array($g) && isset($g['max_geraete']) && is_int($g['max_geraete']) && $g['max_geraete'] >= 0) {
            return $g['max_geraete'];
        }

        return isset(self::STANDARD_MAX[$tier]) ? self::STANDARD_MAX[$tier] : 1;
    }

    public static function authentisieren(array $req, Store $store, int $now): ?array
    {
        $id = Request::header($req, 'X-FM-Site');
        if ($id === '') {
            return null;
        }
        $g = $store->deviceById($id);
        if (count($g) === 0 || $g['state'] !== 'active') {
            return null;
        }
        $site = $store->siteById((string)$g['site_id']);
        if (count($site) === 0 || $site['state'] !== 'active') {
            return null;
        }
        $pub = (string)$g['pub'];
        if (strlen($pub) !== 32) {
            return null;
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

                    'nonce_seen' => function ($n) use ($store, $id, $now) {
                        return !$store->nonceInsert($id, $n, $now);
                    },
                )
            );
        } catch (SigException $e) {
            return null;
        }
        return $g;
    }
}
