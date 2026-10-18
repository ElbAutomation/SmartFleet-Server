<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/Lang.php';

final class Meldungstext
{

    const CODE_MUSTER = '/\A[a-z][a-z0-9_]{0,63}\z/';

    const TIEFE_MAX = 3;

    const ARGS_MAX = 8;

    const WERT_MAX = 190;

    const JSON_MAX = 2000;

    public static function code($v): ?string
    {
        return (is_string($v) && preg_match(self::CODE_MUSTER, $v)) ? $v : null;
    }

    public static function args($v): ?string
    {
        if (!is_array($v) || count($v) === 0) {
            return null;
        }
        $n = self::argsPruefen($v, 1);
        if ($n === null) {
            return null;
        }
        $json = json_encode($n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return ($json !== false && strlen($json) <= self::JSON_MAX) ? $json : null;
    }

    private static function argsPruefen(array $liste, int $tiefe): ?array
    {
        if ($tiefe > self::TIEFE_MAX || count($liste) > self::ARGS_MAX || array_values($liste) !== $liste) {
            return null;
        }
        $aus = array();
        foreach ($liste as $a) {
            if (is_int($a) || is_float($a)) {
                $aus[] = $a;
            } elseif (is_string($a)) {
                $aus[] = mb_substr($a, 0, self::WERT_MAX, 'UTF-8');
            } elseif (is_array($a)) {
                $code = isset($a['code']) ? self::code($a['code']) : null;
                if ($code === null) {
                    return null;
                }
                $innen = array('code' => $code);
                if (isset($a['args'])) {
                    if (!is_array($a['args'])) {
                        return null;
                    }
                    $unter = self::argsPruefen($a['args'], $tiefe + 1);
                    if ($unter === null) {
                        return null;
                    }
                    if (count($unter) > 0) {
                        $innen['args'] = $unter;
                    }
                }
                $aus[] = $innen;
            } else {
                return null;
            }
        }
        return $aus;
    }

    public static function text(?string $code, $args, string $rueckfall): string
    {
        if ($code === null || $code === '') {
            return $rueckfall;
        }
        if (is_string($args)) {
            $args = json_decode($args, true);
            if (!is_array($args)) {
                return $rueckfall;
            }
        }
        $t = self::bauen($code, is_array($args) ? $args : array(), 1);
        return $t === null ? $rueckfall : $t;
    }

    public static function bekannt(string $code): bool
    {
        return self::code($code) !== null && Lang::hat('meldung.' . $code);
    }

    private static function bauen(string $code, array $args, int $tiefe): ?string
    {
        if ($tiefe > self::TIEFE_MAX || !self::bekannt($code)) {
            return null;
        }
        $ersetzen = array();
        $i = 1;
        foreach (array_values($args) as $a) {
            if (is_array($a)) {
                if (!isset($a['code']) || !is_string($a['code'])) {
                    return null;
                }
                $s = self::bauen($a['code'], (isset($a['args']) && is_array($a['args'])) ? $a['args'] : array(), $tiefe + 1);
                if ($s === null) {
                    return null;
                }
            } elseif (is_float($a)) {
                $s = self::zahl($a);
            } elseif (is_int($a) || is_string($a)) {
                $s = (string)$a;
            } else {
                return null;
            }
            $ersetzen['{' . $i . '}'] = $s;
            $i++;
        }
        $vorlage = Lang::t('meldung.' . $code);

        if (preg_match_all('/\{([1-9])\}/', $vorlage, $m) && max(array_map('intval', $m[1])) > count($ersetzen)) {
            return null;
        }
        return strtr($vorlage, $ersetzen);
    }

    private static function zahl(float $v): string
    {
        return number_format($v, 1, Lang::aktuell() === 'de' ? ',' : '.', '');
    }
}
