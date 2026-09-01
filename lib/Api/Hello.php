<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).





declare(strict_types=1);

namespace FM\Api;

final class Hello
{
    public static function handle(array $req, array $cfg): array
    {
        if ($req['method'] !== 'GET') {
            return array('status' => 405, 'data' => array('error' => 'method'));
        }
        return array('status' => 200, 'data' => array(
            'v'       => 1,
            'partner' => (string)$cfg['partner_id'],
            'chain'   => (string)$cfg['srv_chain'],
            'time'    => time(),
        ));
    }
}
