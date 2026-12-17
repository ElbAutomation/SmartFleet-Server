<?php
// "Unbegrenzt" bei Grenzen und Aufbewahrung (Nutzerwunsch 2026-12-17).
//
// Gespeichert wird UNBEGRENZT, ein eigener Wert neben "leer" (= Vorgabe) und
// 0 (Altwert, ungueltig). Gelesen wird daraus null - wie bei der
// Speichergrenze (FM\Storage), die "unbegrenzt" schon immer so nennt. Wer
// eine Frist auswertet, muss null eigens behandeln: (int)null waeren 0 Tage,
// und das Aufraeumen loeschte alles.
declare(strict_types=1);

namespace FM;

final class Grenze
{
    const UNBEGRENZT = -1;

    /** So reichen die Formulare "unbegrenzt" an die Pruefung weiter. */
    const EINGABE = 'unbegrenzt';

    /**
     * Eingabe eines Grenzfelds (FM\Ui\Grenzfeld) aus dem Formular: EINGABE bei
     * gesetztem Haken, sonst der Text des Felds. Ein Array wird zu 'x' und
     * faellt damit in jeder Pruefung durch.
     */
    public static function eingabe(array $post, string $feld): string
    {
        if (isset($post[$feld . '_unbegrenzt']) && $post[$feld . '_unbegrenzt'] === '1') {
            return self::EINGABE;
        }
        $roh = isset($post[$feld]) ? $post[$feld] : '';
        return is_string($roh) ? trim($roh) : 'x';
    }
}
