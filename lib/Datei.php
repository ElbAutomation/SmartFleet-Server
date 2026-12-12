<?php
// Dateizugriffe, die mehrere Stellen gleich brauchen (Serveroptimierung M33).
declare(strict_types=1);

namespace FM;

final class Datei
{
    /**
     * Schreibt ueber eine Zwischendatei und rename(): Ein paralleler Leser
     * sieht die alte oder die neue Fassung, nie eine halb geschriebene.
     * Die Zwischendatei liegt im selben Verzeichnis, sonst waere rename()
     * kein atomarer Tausch.
     */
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
