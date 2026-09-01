<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).




declare(strict_types=1);

namespace FM;

final class Request
{

    const BODY_MAX = 2097152;

    public static function fromGlobals(): array
    {
        $headers = array();
        foreach ($_SERVER as $k => $v) {
            if (strpos($k, 'HTTP_') === 0) {
                $name = str_replace('_', '-', substr($k, 5));
                $headers[$name] = (string)$v;
            }
        }



        $body = '';
        $in = fopen('php://input', 'rb');
        if ($in !== false) {
            while (!feof($in) && strlen($body) <= self::BODY_MAX) {
                $chunk = fread($in, 65536);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $body .= $chunk;
            }
            fclose($in);
        }

        $path = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '';
        $q = strpos($path, '?');
        if ($q !== false) {
            $path = substr($path, 0, $q);
        }

        return array(
            'method'  => isset($_SERVER['REQUEST_METHOD']) ? (string)$_SERVER['REQUEST_METHOD'] : 'GET',
            'path'    => $path,
            'headers' => $headers,
            'body'    => $body,
        );
    }


    public static function header(array $req, string $name): string
    {
        if (!isset($req['headers']) || !is_array($req['headers'])) {
            return '';
        }
        $want = strtolower($name);
        foreach ($req['headers'] as $k => $v) {
            if (strtolower((string)$k) === $want) {
                return (string)$v;
            }
        }
        return '';
    }

    public static function tooLarge(array $req): bool
    {
        return strlen((string)$req['body']) > self::BODY_MAX;
    }
}
