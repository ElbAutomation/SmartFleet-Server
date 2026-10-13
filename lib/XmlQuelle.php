<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

final class XmlQuelle
{
    const FILTER = 'fm.utf8reparatur';

    public static function uri(string $pfad): string
    {
        if (!in_array(self::FILTER, stream_get_filters(), true)) {
            stream_filter_register(self::FILTER, Utf8ReparaturFilter::class);
        }
        return 'php://filter/read=' . self::FILTER . '/resource=' . $pfad;
    }

    public static function reparieren(string $s): string
    {
        if (mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }
        $r = preg_replace_callback(
            '/((?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
            . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})+)|(.)/s',
            function (array $m): string {
                if (isset($m[2]) && $m[2] !== '') {
                    return self::cp1252($m[2]);
                }
                return $m[1];
            },
            $s
        );
        return $r === null ? $s : $r;
    }

    private static function cp1252(string $byte): string
    {
        if (in_array(ord($byte), array(0x81, 0x8D, 0x8F, 0x90, 0x9D), true)) {
            return "\u{FFFD}";
        }
        $u = mb_convert_encoding($byte, 'UTF-8', 'Windows-1252');
        return is_string($u) && $u !== '' ? $u : "\u{FFFD}";
    }

    public static function offenesEnde(string $s): int
    {
        $n = strlen($s);
        for ($i = 1; $i <= 3 && $i <= $n; $i++) {
            $b = ord($s[$n - $i]);
            if ($b < 0x80) {
                return 0;
            }
            if ($b >= 0xC0) {
                $laenge = $b >= 0xF0 ? 4 : ($b >= 0xE0 ? 3 : 2);
                return $laenge > $i ? $i : 0;
            }
        }
        return 0;
    }
}

final class Utf8ReparaturFilter extends \php_user_filter
{

    private $rest = '';

    public function filter($in, $out, &$consumed, $closing): int
    {
        $daten = $this->rest;
        while ($bucket = stream_bucket_make_writeable($in)) {
            $daten .= $bucket->data;
            $consumed += $bucket->datalen;
        }
        $offen = $closing ? 0 : XmlQuelle::offenesEnde($daten);
        $this->rest = $offen > 0 ? substr($daten, -$offen) : '';
        $fertig = $offen > 0 ? substr($daten, 0, -$offen) : $daten;
        if ($fertig !== '') {
            $bucket = stream_bucket_new($this->stream, XmlQuelle::reparieren($fertig));
            stream_bucket_append($out, $bucket);
        }
        return PSFS_PASS_ON;
    }
}
