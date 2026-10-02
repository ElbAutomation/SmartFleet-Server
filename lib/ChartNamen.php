<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/Elementkatalog.php';

final class ChartNamen
{
    public static function text(string $typ, string $out, string $sprache): ?string
    {
        return Elementkatalog::text($typ, $out, $sprache);
    }
}
