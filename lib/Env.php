<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).






declare(strict_types=1);

namespace FM;

final class Env
{
    const REQUIRED = array('sodium', 'json', 'hash', 'pdo_mysql', 'mbstring');
    const OPTIONAL = array('curl', 'zip', 'gmp', 'bcmath', 'redis');

    const CHUNK_MAX = 1048576;
    const SLICE_MAX = 10;

    public static function check(): array
    {
        $missing = array();
        foreach (self::REQUIRED as $x) {
            if (!extension_loaded($x)) {
                $missing[] = $x;
            }
        }
        $optMissing = array();
        foreach (self::OPTIONAL as $x) {
            if (!extension_loaded($x)) {
                $optMissing[] = $x;
            }
        }

        $limits = array();
        foreach (array('max_execution_time', 'max_input_time', 'memory_limit',
                       'post_max_size', 'upload_max_filesize', 'open_basedir',
                       'disable_functions', 'allow_url_fopen') as $k) {
            $v = ini_get($k);
            $limits[$k] = ($v === false) ? '' : (string)$v;
        }

        $post = self::bytes($limits['post_max_size']);

        $chunk = ($post <= 0) ? self::CHUNK_MAX : (int)min(self::CHUNK_MAX, intdiv($post, 4));
        if ($chunk < 65536) {
            $chunk = 65536;
        }

        $maxExec = (int)$limits['max_execution_time'];
        $slice   = ($maxExec <= 0) ? self::SLICE_MAX : (int)min(self::SLICE_MAX, intdiv($maxExec, 3));
        if ($slice < 1) {
            $slice = 1;
        }

        return array(
            'ok'               => count($missing) === 0
                                  && version_compare(PHP_VERSION, '7.4.0', '>='),
            'php'              => PHP_VERSION,
            'missing'          => $missing,
            'optional_missing' => $optMissing,
            'limits'           => $limits,
            'chunk_bytes'      => $chunk,
            'slice_seconds'    => $slice,
        );
    }


    public static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1' || $v === '0') {
            return 0;
        }
        $unit = strtolower(substr($v, -1));
        $num  = (int)$v;
        if ($unit === 'g') {
            return $num * 1024 * 1024 * 1024;
        }
        if ($unit === 'm') {
            return $num * 1024 * 1024;
        }
        if ($unit === 'k') {
            return $num * 1024;
        }
        return $num;
    }
}
