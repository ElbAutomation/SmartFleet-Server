<?php
// Einheitliche JSON-Antworten.
//
// Antworten an einen Agent werden signiert, damit der Agent den Server nicht
// nur ueber TLS erkennt, sondern kryptografisch - ein uebernommener
// TLS-Endpunkt allein reicht dann nicht, um Jobs zu erfinden.
declare(strict_types=1);

namespace FM;

final class Reply
{
    public static function json(int $status, array $data, string $signSecret64 = null): void
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            $body = '{"error":"encode"}';
            $status = 500;
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        if ($signSecret64 !== null && $signSecret64 !== '') {
            header('X-FM-Sig: ' . Sig::signResponse($body, $signSecret64));
        }
        echo $body;
    }
}
