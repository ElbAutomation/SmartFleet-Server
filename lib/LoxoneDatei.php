<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

final class LoxoneDatei
{
    const LOXONE_EPOCH = 1230768000;
    const PRAEFIX_BYTES = 8192;

    const ENDUNGEN = array('loxone', 'loxplan', 'lxplan');

    public static function endungErlaubt(string $dateiname): bool
    {
        $punkt = strrpos($dateiname, '.');
        if ($punkt === false) {
            return false;
        }
        $ext = strtolower(substr($dateiname, $punkt + 1));
        return in_array($ext, self::ENDUNGEN, true);
    }

    public static function metadaten(string $pfad): ?array
    {
        $fh = @fopen($pfad, 'rb');
        if ($fh === false) {
            return null;
        }
        $praefix = fread($fh, self::PRAEFIX_BYTES);
        fclose($fh);
        if ($praefix === false) {
            return null;
        }

        if (preg_match('/<C\s+Type="Document"([^>]*)>/', $praefix, $m) !== 1) {
            return null;
        }
        $attrs = $m[1];

        $werte = array();
        if (preg_match_all('/(\w+)="([^"]*)"/', $attrs, $treffer, PREG_SET_ORDER) !== false) {
            foreach ($treffer as $t) {
                $werte[$t[1]] = self::xmlEntdekodieren($t[2]);
            }
        }

        $configTs = null;
        if (isset($werte['DateS']) && preg_match('/\A\d+\z/', $werte['DateS']) === 1) {
            $configTs = self::LOXONE_EPOCH + (int)$werte['DateS'];
        }

        return array(
            'config_version' => isset($werte['ConfigVersion']) ? self::firmwareFormatieren($werte['ConfigVersion']) : null,
            'creator'        => isset($werte['Creator']) ? $werte['Creator'] : null,
            'cust'           => isset($werte['Cust']) ? $werte['Cust'] : null,
            'config_ts'      => $configTs,
        );
    }

    private static function firmwareFormatieren(string $s): string
    {
        if (preg_match('/\A\d{8}\z/', $s) !== 1) {
            return $s;
        }
        $teile = array();
        foreach (str_split($s, 2) as $paar) {
            $teile[] = (string)(int)$paar;
        }
        return implode('.', $teile);
    }

    private static function xmlEntdekodieren(string $s): string
    {
        if ($s === '') {
            return $s;
        }
        $s = str_replace(array('&lt;', '&gt;', '&quot;', '&apos;'), array('<', '>', '"', "'"), $s);
        return str_replace('&amp;', '&', $s);
    }
}
