<?php
// Klartextnamen der Bausteinausgaenge (Kurzname wie ihn der Miniserver ueber
// /all meldet); die Daten liefert FM\Elementkatalog.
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
