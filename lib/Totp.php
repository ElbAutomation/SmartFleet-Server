<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM;




class Totp
{

    private static function b32decode(string $s): string
    {
        $al = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split(strtoupper(rtrim($s, '='))) as $c) {
            $p = strpos($al, $c);
            if ($p === false) {
                continue;
            }
            $bits .= str_pad(decbin($p), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $b) {
            if (strlen($b) === 8) {
                $out .= chr(bindec($b));
            }
        }
        return $out;
    }



    private static function b32encode(string $bin): string
    {
        $al = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($bin) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }
            $out .= $al[bindec($chunk)];
        }
        return $out;
    }

    public static function secret(): string
    {
        return self::b32encode(random_bytes(20));
    }

    public static function code(string $secret, int $zeit, int $stellen = 6): string
    {
        $key = self::b32decode($secret);



        $ctr = pack('N*', 0, (int)floor($zeit / 30));
        $h = hash_hmac('sha1', $ctr, $key, true);
        $o = ord($h[19]) & 0xf;
        $v = ((ord($h[$o])     & 0x7f) << 24)
           | ((ord($h[$o + 1]) & 0xff) << 16)
           | ((ord($h[$o + 2]) & 0xff) << 8)
           |  (ord($h[$o + 3]) & 0xff);
        return str_pad((string)($v % (10 ** $stellen)), $stellen, '0', STR_PAD_LEFT);
    }





    public static function check(string $secret, string $eingabe, int $zeit, int $toleranz = 1): bool
    {
        if ($secret === '' || preg_match('/\A[0-9]{6}\z/', $eingabe) !== 1) {
            return false;
        }
        for ($i = -$toleranz; $i <= $toleranz; $i++) {
            if (hash_equals(self::code($secret, $zeit + $i * 30), $eingabe)) {
                return true;
            }
        }
        return false;
    }


    public static function uri(string $secret, string $konto, string $aussteller): string
    {
        $label = rawurlencode($aussteller) . ':' . rawurlencode($konto);
        $params = http_build_query(array(
            'secret'    => $secret,
            'issuer'    => $aussteller,
            'algorithm' => 'SHA1',
            'digits'    => 6,
            'period'    => 30,
        ));
        return 'otpauth://totp/' . $label . '?' . $params;
    }


    public static function gruppen(string $secret): string
    {
        if ($secret === '') {
            return '';
        }
        return trim(chunk_split($secret, 4, ' '));
    }











    public static function qrSvg(string $text, int $groesse = 240): string
    {
        if ($text === '') {
            return '';
        }





        $vendor = __DIR__ . '/Vendor.php';
        if (!is_file($vendor)) {
            return '';
        }
        try {
            require_once $vendor;
            $renderer = new \BaconQrCode\Renderer\ImageRenderer(
                new \BaconQrCode\Renderer\RendererStyle\RendererStyle($groesse, 1),
                new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
            );
            $writer = new \BaconQrCode\Writer($renderer);
            return $writer->writeString($text);
        } catch (\Throwable $e) {
            return '';
        }
    }
}
