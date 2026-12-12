<?php
// Versionsnummer des Servers (Spec 2026-09-28-server-updates, Abschnitt 3).
//
// Die Nummer steht in lib/VERSION, nicht in einer PHP-Konstante: Das
// Exportskript schreibt sie, und der Updater liest sie einer FREMDEN
// Installation aus (Selbsttest nach dem Kopieren) - beides geht mit einer
// Textdatei ohne PHP-Parser.
declare(strict_types=1);

namespace FM;

use InvalidArgumentException;

final class Version
{
    const DATEI = __DIR__ . '/VERSION';

    /** Installierte Version; '0.0.0', wenn die Datei fehlt oder unbrauchbar ist. */
    public static function aktuell(string $datei = self::DATEI): string
    {
        $v = @file_get_contents($datei);
        $v = ($v === false) ? '' : trim($v);
        return self::gueltig($v) ? $v : '0.0.0';
    }

    public static function gueltig(string $v): bool
    {
        return preg_match('/^(0|[1-9]\d{0,4})\.(0|[1-9]\d{0,4})\.(0|[1-9]\d{0,4})$/', $v) === 1;
    }

    /** Numerisch je Teil - als Text waere 1.10.0 < 1.9.0. */
    public static function vergleiche(string $a, string $b): int
    {
        if (!self::gueltig($a) || !self::gueltig($b)) {
            throw new InvalidArgumentException('ungueltige Version');
        }
        $x = array_map('intval', explode('.', $a));
        $y = array_map('intval', explode('.', $b));
        for ($i = 0; $i < 3; $i++) {
            if ($x[$i] !== $y[$i]) {
                return $x[$i] < $y[$i] ? -1 : 1;
            }
        }
        return 0;
    }
}
