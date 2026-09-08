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

    private static function laden(string $sprache): array
    {
        if (isset(self::$cache[$sprache])) {
            return self::$cache[$sprache];
        }
        $pfad = __DIR__ . '/../lang/' . $sprache . '.ini';

        $daten = @parse_ini_file($pfad);
        self::$cache[$sprache] = is_array($daten) ? $daten : array();
        return self::$cache[$sprache];
    }
}
