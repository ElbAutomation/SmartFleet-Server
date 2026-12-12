<?php
// Ein Request als schlichtes Array.
//
// Damit sind alle Handler ohne Webserver testbar: die Tests bauen sich das
// Array selbst. Kein Test in diesem Projekt muss einen HTTP-Server starten.
declare(strict_types=1);

namespace FM;

final class Request
{
    /** Obergrenze fuer den Rumpf, damit ein Fluten nicht den Speicher sprengt. */
    const BODY_MAX = 2097152;   // 2 MB

    public static function fromGlobals(): array
    {
        $headers = array();
        foreach ($_SERVER as $k => $v) {
            if (strpos($k, 'HTTP_') === 0) {
                $name = str_replace('_', '-', substr($k, 5));
                $headers[$name] = (string)$v;
            }
        }
        // Der Rumpf wird gestreamt und hart begrenzt gelesen. Er darf nie
        // unbesehen komplett in den Speicher - memory_limit ist im kleinsten
        // gemeinsamen Nenner 128 MB, und die teilen sich alle Requests.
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

    /** Header-Zugriff unabhaengig von der Schreibweise. */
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
