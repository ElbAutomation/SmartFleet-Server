<?php
declare(strict_types=1);

namespace FM\Ui;

use FM\Lang;
use FM\LoxoneFirmware;

require_once __DIR__ . '/../LoxoneFirmware.php';
require_once __DIR__ . '/Layout.php';

/**
 * Anzeige der Miniserver-Firmware mit dem Update-Symbol (Spec
 * 2026-10-30-loxone-firmware-hinweis, Abschnitt 5). Ein einziger Ort fuer
 * alle Stellen, an denen die Firmware steht - sonst liefen Text, Farbe und
 * Link beim naechsten Wechsel auseinander.
 *
 * Klassen fm-firmware-*, nicht fm-fw-*: das Praefix gehoert der Fernwartung
 * (.fm-fw ist dort eine Flex-Spalte und brach das Symbol unter die Nummer).
 */
final class Firmware
{
    /** @var array|null Stand fuer diese Anfrage (vorbereiten()) */
    private static $stand = null;
    /** @var int */
    private static $now = 0;

    /**
     * Einmal je Seitenaufruf, nach Config::load(): danach zeigt html() an jeder
     * Stelle dasselbe, ohne dass Datenbank und Konfiguration durch alle
     * Renderfunktionen gereicht werden muessen. Ohne Aufruf bleibt es bei der
     * blossen Nummer.
     */
    public static function vorbereiten(\PDO $pdo, array $cfg, ?int $now = null): void
    {
        self::$stand = LoxoneFirmware::stand($pdo, $cfg);
        self::$now = $now !== null ? $now : time();
    }

    /** anzeige() mit dem vorbereiteten Stand. */
    public static function html(string $firmware): string
    {
        return self::anzeige($firmware, self::$stand, self::$now);
    }

    /** symbol() mit dem vorbereiteten Stand. */
    public static function nurSymbol(string $firmware): string
    {
        return self::symbol($firmware, self::$stand, self::$now);
    }

    /** Remote Connect abgelaufen: Hinweis-HTML fuer den Kopf, sonst ''. */
    public static function rcKopfHinweis(string $firmware): string
    {
        return (self::$stand !== null && self::rcAbgelaufen($firmware, self::$stand, self::$now))
            ? self::rcHinweis(self::$stand) : '';
    }

    /** Firmware-Nummer mit Symbol, ohne Umbruch dazwischen; '-' ohne Firmware. */
    public static function anzeige(string $firmware, ?array $stand, int $now): string
    {
        if ($firmware === '') {
            return '-';
        }
        $stufe = LoxoneFirmware::stufe($firmware, $stand, $now);
        return '<span class="fm-firmware' . ($stufe === 'error' ? ' fm-firmware-abgelaufen' : '') . '">'
            . '<span>' . Layout::esc($firmware) . '</span>' . self::symbolFuerStufe($stufe, $stand) . '</span>';
    }

    /** Nur das Symbol ('' ohne Stufe), etwa fuer das Popup "Miniserver bearbeiten". */
    public static function symbol(string $firmware, ?array $stand, int $now): string
    {
        return self::symbolFuerStufe(LoxoneFirmware::stufe($firmware, $stand, $now), $stand);
    }

    /** Ist Remote Connect fuer diese Firmware abgelaufen? (rote Buttons im Kopf) */
    public static function rcAbgelaufen(string $firmware, ?array $stand, int $now): bool
    {
        return LoxoneFirmware::stufe($firmware, $stand, $now) === 'error';
    }

    /** Hinweis unter den Buttons "In Loxone App/Config oeffnen". */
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
