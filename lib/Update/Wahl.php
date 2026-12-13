<?php
// Welche Version automatisch kommt (Spec 2026-09-28-server-updates,
// Abschnitt 9.3). Reine Entscheidung, kein Dateisystem, keine Datenbank.
// PHP-Mindestversion und Pflichtstufe stehen im Paket (lib/UPDATE.txt) und
// werden erst im Ablauf geprueft.
declare(strict_types=1);

namespace FM\Update;

use FM\Version;

final class Wahl
{
    /**
     * Die neueste Version, wenn sie neuer ist als die installierte und nicht
     * die zuletzt gescheiterte.
     *
     * @return array ['v' => x.y.z] in Einspielreihenfolge, oder leer
     */
    public static function ziele(string $installiert, ?string $neueste, string $gescheitert): array
    {
        if ($neueste === null || !Version::gueltig($neueste) || $neueste === $gescheitert
            || Version::vergleiche($neueste, $installiert) <= 0) {
            return array();
        }
        return array(array('v' => $neueste));
    }
}
