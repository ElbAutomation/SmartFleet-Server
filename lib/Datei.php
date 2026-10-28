<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

final class Datei
{

    public static function atomar(string $ziel, string $inhalt, ?int $modus = null): bool
    {
        $tmp = $ziel . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $inhalt) !== strlen($inhalt)) {
            @unlink($tmp);
            return false;
        }
        if ($modus !== null) {
            @chmod($tmp, $modus);
        }
        if (!@rename($tmp, $ziel)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }
}
