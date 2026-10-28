<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

final class Lang
{
    const COOKIE = 'fm_lang';

    const STANDARD = 'de';

    const SPRACHEN = array(
        'de' => 'Deutsch',
        'en' => 'English',
    );

    private static $cache = null;
    private static $aktuelleSprache = null;

    public static function aktuell(): string
    {
        if (self::$aktuelleSprache !== null) {
            return self::$aktuelleSprache;
        }
        $wahl = isset($_COOKIE[self::COOKIE]) ? (string)$_COOKIE[self::COOKIE] : '';
        self::$aktuelleSprache = isset(self::SPRACHEN[$wahl]) ? $wahl : self::STANDARD;
        return self::$aktuelleSprache;
    }

    public static function t(string $schluessel, ...$args): string
    {
        $text = self::laden(self::aktuell())[$schluessel]
            ?? self::laden(self::STANDARD)[$schluessel]
            ?? $schluessel;
        return $args ? vsprintf($text, $args) : $text;
    }

    public static function hat(string $schluessel): bool
    {
        return isset(self::laden(self::aktuell())[$schluessel])
            || isset(self::laden(self::STANDARD)[$schluessel]);
    }

    public static function tAnzahl(string $schluessel, int $anzahl, ...$args): string
    {
        $text = self::t($schluessel);
        $teile = explode('|', $text, 2);
        if (count($teile) === 2) {
            $text = $anzahl === 1 ? $teile[0] : $teile[1];
        }
        return vsprintf($text, array_merge(array($anzahl), $args));
    }

    public static function fuerAnfrage(string $sprache): void
    {
        if (isset(self::SPRACHEN[$sprache])) {
            self::$aktuelleSprache = $sprache;
        }
    }

    public static function mitSprache(string $sprache, callable $fn)
    {
        $vorher = self::$aktuelleSprache;
        self::$aktuelleSprache = isset(self::SPRACHEN[$sprache]) ? $sprache : self::STANDARD;
        try {
            return $fn();
        } finally {
            self::$aktuelleSprache = $vorher;
        }
    }

    public static function fuerAdresse(\PDO $pdo, string $email, ?string $rueckfall = null): string
    {
        $rueckfall = ($rueckfall !== null && isset(self::SPRACHEN[$rueckfall])) ? $rueckfall : self::STANDARD;
        $st = $pdo->prepare('SELECT sprache FROM fm_puser WHERE LOWER(email) = ? AND sprache IS NOT NULL ORDER BY id LIMIT 1');
        $st->execute(array(mb_strtolower(trim($email), 'UTF-8')));
        $s = $st->fetchColumn();
        return ($s !== false && isset(self::SPRACHEN[(string)$s])) ? (string)$s : $rueckfall;
    }

    public static function ausBrowser(string $kopf, string $rueckfall = 'en'): string
    {
        $beste = null;
        $besteQ = 0.0;
        foreach (explode(',', $kopf) as $teil) {
            $stuecke = explode(';', trim($teil));
            $tag = strtolower(trim($stuecke[0]));
            $code = substr($tag, 0, 2);
            if ($tag === '' || !isset(self::SPRACHEN[$code]) || (strlen($tag) > 2 && $tag[2] !== '-')) {
                continue;
            }
            $q = 1.0;
            for ($i = 1; $i < count($stuecke); $i++) {
                if (preg_match('/^\s*q\s*=\s*([01](?:\.\d{0,3})?)\s*$/i', $stuecke[$i], $m) === 1) {
                    $q = (float)$m[1];
                }
            }
            if ($q > $besteQ) {
                $beste = $code;
                $besteQ = $q;
            }
        }
        return $beste !== null ? $beste : (isset(self::SPRACHEN[$rueckfall]) ? $rueckfall : self::STANDARD);
    }

    public static function tIn(string $sprache, string $schluessel): string
    {
        return self::mitSprache($sprache, function () use ($schluessel) {
            return self::t($schluessel);
        });
    }

    public static function spracheSetzen(\PDO $pdo, int $userId, string $sprache): bool
    {
        if (!isset(self::SPRACHEN[$sprache])) {
            return false;
        }
        $pdo->prepare('UPDATE fm_puser SET sprache = ? WHERE id = ?')->execute(array($sprache, $userId));
        return true;
    }

    private static function laden(string $sprache): array
    {
        if (isset(self::$cache[$sprache])) {
            return self::$cache[$sprache];
        }
        $pfad = __DIR__ . '/../lang/' . $sprache . '.ini';

        $php = __DIR__ . '/../lang/' . $sprache . '.php';
        if (is_file($php)) {
            $vorab = @include $php;
            if (is_array($vorab) && isset($vorab['quelle'], $vorab['daten']) && is_array($vorab['daten'])
                && $vorab['quelle'] === @sha1_file($pfad)) {
                self::$cache[$sprache] = $vorab['daten'];
                return self::$cache[$sprache];
            }
        }

        $daten = @parse_ini_file($pfad);
        self::$cache[$sprache] = is_array($daten) ? $daten : array();
        return self::$cache[$sprache];
    }
}
