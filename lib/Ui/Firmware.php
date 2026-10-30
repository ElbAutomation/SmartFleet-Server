<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM\Ui;

use FM\Lang;
use FM\LoxoneFirmware;

require_once __DIR__ . '/../LoxoneFirmware.php';
require_once __DIR__ . '/Layout.php';

final class Firmware
{

    private static $stand = null;

    private static $now = 0;

    public static function vorbereiten(\PDO $pdo, array $cfg, ?int $now = null): void
    {
        self::$stand = LoxoneFirmware::stand($pdo, $cfg);
        self::$now = $now !== null ? $now : time();
    }

    public static function html(string $firmware): string
    {
        return self::anzeige($firmware, self::$stand, self::$now);
    }

    public static function nurSymbol(string $firmware): string
    {
        return self::symbol($firmware, self::$stand, self::$now);
    }

    public static function rcKopfHinweis(string $firmware): string
    {
        return (self::$stand !== null && self::rcAbgelaufen($firmware, self::$stand, self::$now))
            ? self::rcHinweis(self::$stand) : '';
    }

    public static function anzeige(string $firmware, ?array $stand, int $now): string
    {
        if ($firmware === '') {
            return '-';
        }
        $stufe = LoxoneFirmware::stufe($firmware, $stand, $now);
        return '<span class="fm-firmware' . ($stufe === 'error' ? ' fm-firmware-abgelaufen' : '') . '">'
            . '<span>' . Layout::esc($firmware) . '</span>' . self::symbolFuerStufe($stufe, $stand) . '</span>';
    }

    public static function symbol(string $firmware, ?array $stand, int $now): string
    {
        return self::symbolFuerStufe(LoxoneFirmware::stufe($firmware, $stand, $now), $stand);
    }

    public static function rcAbgelaufen(string $firmware, ?array $stand, int $now): bool
    {
        return LoxoneFirmware::stufe($firmware, $stand, $now) === 'error';
    }

    public static function rcHinweis(array $stand): string
    {
        return '<p class="fm-rc-hinweis">'
            . Layout::esc(Lang::t('firmware.rc_hinweis', LoxoneFirmware::fristText($stand), (string)$stand['rc_min']))
            . ' <a href="' . Layout::esc(LoxoneFirmware::downloadSeite()) . '" target="_blank" rel="noopener">'
            . Layout::esc(Lang::t('firmware.rc_link')) . '</a></p>';
    }

    private static function symbolFuerStufe(string $stufe, ?array $stand): string
    {
        if ($stufe === '' || $stand === null) {
            return '';
        }
        $frist = LoxoneFirmware::fristText($stand);
        if ($stufe === 'error') {
            $tipp = Lang::t('firmware.tipp_error', $frist, (string)$stand['rc_min']);
        } elseif ($stufe === 'warn') {
            $tipp = Lang::t('firmware.tipp_warn', (string)$stand['version'], $frist, (string)$stand['rc_min']);
        } else {
            $tipp = Lang::t('firmware.tipp_info', (string)$stand['version']);
        }
        return '<a class="fm-firmware-update fm-firmware-' . $stufe . '" href="' . Layout::esc(LoxoneFirmware::downloadSeite())
            . '" target="_blank" rel="noopener" title="' . Layout::esc($tipp) . '" aria-label="' . Layout::esc($tipp) . '">'
            . Layout::iconUpdate() . '</a>';
    }
}
