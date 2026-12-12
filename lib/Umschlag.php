<?php
// Signierter Umschlag "b64url(json).b64url(sig)" - dasselbe Format wie
// lib/lizenz-matrix.txt, hier fuer Manifest und Versionsliste der
// Server-Updates (Spec 2026-09-28-server-updates, Abschnitte 4 und 5).
//
// Die Signatur deckt den b64url-TEXT ab, nicht das dekodierte JSON: So muss
// niemand JSON zwischen Perl und PHP kanonisch gleich serialisieren.
declare(strict_types=1);

namespace FM;

use Throwable;

// Nur laden, was fehlt: Waehrend eines Updates liegt diese Datei in
// update/lauf/ (Lader), B64 und Ed aber nicht - der Lader hat sie vorher aus
// lib/ geladen. Ein require relativ zu __DIR__ scheiterte dort.
if (!class_exists(B64::class)) {
    require_once __DIR__ . '/B64.php';
}
if (!class_exists(Ed::class)) {
    require_once __DIR__ . '/Ed.php';
}

final class Umschlag
{
    /** Liefert das Dokument oder null bei jeder Unstimmigkeit - nie eine Ausnahme. */
    public static function oeffnen(string $text, string $pub32): ?array
    {
        if (strlen($pub32) !== 32) {
            return null;
        }
        $teile = explode('.', trim($text), 2);
        if (count($teile) !== 2 || $teile[0] === '') {
            return null;
        }
        try {
            $json = B64::decode($teile[0]);
            $sig  = B64::decode($teile[1]);
            if (strlen($sig) !== 64 || !Ed::verify($pub32, $teile[0], $sig)) {
                return null;
            }
        } catch (Throwable $e) {
            return null;
        }
        $doc = json_decode($json, true);
        return is_array($doc) ? $doc : null;
    }

    /** Fuer Tests und den Durchstich - ausgeliefert wird nur mit fm-release signiert. */
    public static function schliessen(array $doc, string $secret64): string
    {
        $b64 = B64::encode((string)json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $b64 . '.' . B64::encode(Ed::sign($secret64, $b64));
    }
}
