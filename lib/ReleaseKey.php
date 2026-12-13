<?php
// Oeffentlicher Release-Schluessel (Spec 2026-09-28-server-updates, Abschnitt 4).
// Signiert die Versionsliste der Gateway-Firmware und die Pakete fuer die
// Geraete; der Server selbst aktualisiert sich ohne Signatur von GitHub.
//
// DIESE DATEI SCHREIBT tools/pki/fm-release init.
declare(strict_types=1);

namespace FM;

final class ReleaseKey
{
    const PUB_B64 = 'pebaqCrwt0_QtXwmWCmC7YpjSHV2wshQabHmJeC0R2E';

    /** Roher 32-Byte-Schluessel; null, solange keiner eingetragen ist. */
    public static function pub(): ?string
    {
        if (self::PUB_B64 === '') {
            return null;
        }
        require_once __DIR__ . '/B64.php';
        try {
            $p = B64::decode(self::PUB_B64);
        } catch (\Throwable $e) {
            return null;
        }
        return strlen($p) === 32 ? $p : null;
    }
}
