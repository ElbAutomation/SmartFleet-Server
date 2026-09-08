<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

final class Roots
{
    const ROOTS_B64 = array(
        'root:a' => 'bePsnrlnd2-UIfqhfpsepdD4V_ZOcWBPy1RM_qF112Y',
        'root:b' => 'GB8RPHDSTd_QZpSosIQVWtI1va6CwmCV2edyv_smkT4',
    );

    public static function all(): array
    {
        $out = array();
        foreach (self::ROOTS_B64 as $id => $b64) {
            if ($b64 === '') {
                continue;
            }
            $out[$id] = B64::decode($b64);
        }
        return $out;
    }
}
