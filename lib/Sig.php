<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).







declare(strict_types=1);

namespace FM;

use Exception;

class SigException extends Exception
{
}

final class Sig
{
    const WINDOW    = 300;
    const NONCE_LEN = 22;

    public static function signingString(string $method, string $path, int $time, string $nonce, string $body): string
    {
        return $method . "\n" . $path . "\n" . $time . "\n" . $nonce . "\n" . hash('sha256', $body);
    }















    public static function checkRequest(array $req, string $pub32, array $opts): void
    {
        foreach (array('method', 'path', 'time', 'nonce', 'sig', 'body') as $f) {
            if (!array_key_exists($f, $req)) {
                throw new SigException('Feld fehlt: ' . $f);
            }
        }
        $now    = isset($opts['now']) ? (int)$opts['now'] : time();
        $window = isset($opts['window']) ? (int)$opts['window'] : self::WINDOW;


        $t = (int)$req['time'];
        if ($t <= 0 || abs($now - $t) > $window) {
            throw new SigException('ausserhalb des Zeitfensters');
        }



        $nonce = (string)$req['nonce'];
        if (strlen($nonce) !== self::NONCE_LEN || preg_match('/[^A-Za-z0-9_-]/', $nonce)) {
            throw new SigException('Nonce hat die falsche Form');
        }
        if (isset($opts['nonce_seen']) && call_user_func($opts['nonce_seen'], $nonce)) {
            throw new SigException('Nonce wurde schon benutzt');
        }


        try {
            $sig = B64::decode((string)$req['sig']);
        } catch (\Throwable $e) {
            throw new SigException('Signatur ist nicht dekodierbar');
        }
        $expect = self::signingString(
            (string)$req['method'], (string)$req['path'], $t, $nonce, (string)$req['body']
        );
        if (!Ed::verify($pub32, $expect, $sig)) {
            throw new SigException('Signatur stimmt nicht');
        }
    }

    public static function signResponse(string $body, string $secret64): string
    {
        return B64::encode(Ed::sign($secret64, $body));
    }
}
