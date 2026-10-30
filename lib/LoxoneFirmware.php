<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Lang.php';

final class LoxoneFirmware
{
    const URL          = 'https://update.loxone.com/updatecheck.xml';
    const KNOWN_ISSUES = 'https://www.loxone.com/enen/support/changelog-config/';
    const SRC          = 'alarm_firmware';

    private static $stand = false;

    public static function aus(array $cfg): bool
    {
        return array_key_exists('loxone_firmware', $cfg) && $cfg['loxone_firmware'] === false;
    }

    public static function lesen(string $xml): ?array
    {
        if (strpos($xml, '<Miniserversoftware') === false) {
            return null;
        }
        if (!preg_match('#<Release\s[^>]*Path="(?:https?://[^"]*)?/LoxConfig/LoxoneConfigSetup_\d+\.zip"[^>]*>#', $xml, $m)) {
            return null;
        }
        $rel = self::attribute($m[0]);
        if (!isset($rel['Version'], $rel['Path']) || self::teile($rel['Version']) === null) {
            return null;
        }
        $download = preg_replace('#^http://#', 'https://', $rel['Path']);
        if (!preg_match('#^https://[A-Za-z0-9.-]+/[A-Za-z0-9._/-]+$#', (string)$download)) {
            return null;
        }
        $rcMin = '';
        $rcFrist = '';
        if (preg_match('#<RemoteConnect\s[^>]*>#', $xml, $r)) {
            $rc = self::attribute($r[0]);
            if (isset($rc['MinVersion'], $rc['Deadline']) && self::teile($rc['MinVersion']) !== null
                && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rc['Deadline'])) {
                $rcMin = $rc['MinVersion'];
                $rcFrist = $rc['Deadline'];
            }
        }
        return array('version' => $rel['Version'], 'download' => (string)$download, 'rc_min' => $rcMin, 'rc_frist' => $rcFrist);
    }

    public static function stufe(string $installiert, ?array $stand, int $now): string
    {
        $ist = self::teile($installiert);
        if ($ist === null || $stand === null) {
            return '';
        }
        $rel = self::teile((string)$stand['version']);
        $min = $stand['rc_min'] !== '' ? self::teile((string)$stand['rc_min']) : null;
        $minFehlt = $min !== null && $ist < $min;
        if ($minFehlt && $now >= self::fristTs($stand)) {
            return 'error';
        }
        if ($rel === null || !($ist < $rel)) {
            return '';
        }
        return $minFehlt ? 'warn' : 'info';
    }

    public static function fristTs(array $stand): int
    {
        if (($stand['rc_frist'] ?? '') === '') {
            return PHP_INT_MAX;
        }
        $t = strtotime($stand['rc_frist'] . ' 00:00:00 UTC');
        return $t === false ? PHP_INT_MAX : $t;
    }

    public static function fristText(array $stand): string
    {
        $t = self::fristTs($stand);
        return $t === PHP_INT_MAX ? '' : gmdate('d.m.Y', $t);
    }

    public static function downloadSeite(): string
    {
        return 'https://www.loxone.com/' . (Lang::aktuell() === 'de' ? 'dede' : 'enen') . '/support/downloads/';
    }

    public static function stand(PDO $pdo, array $cfg): ?array
    {
        if (self::aus($cfg)) {
            return null;
        }
        if (self::$stand === false) {
            $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
            $st->execute(array('loxone_fw'));
            $j = json_decode((string)$st->fetchColumn(), true);
            self::$stand = (is_array($j) && isset($j['version'], $j['download'], $j['rc_min'], $j['rc_frist'])) ? $j : null;
        }
        return self::$stand;
    }

    public static function vergessen(): void
    {
        self::$stand = false;
    }

    public static function imPoll(PDO $pdo, array $cfg, int $now, ?callable $holen = null): void
    {
        if (self::aus($cfg)) {
            return;
        }

        if ($holen === null && PHP_SAPI === 'cli') {
            return;
        }
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array('loxone_fw_termin'));
        if ($now < (int)$st->fetchColumn()) {
            return;
        }
        $tag = $now - ($now % 86400);
        self::metaSetzen($pdo, 'loxone_fw_termin', (string)random_int($tag + 86400, $tag + 2 * 86400 - 1));
        if ($holen === null) {

            require_once __DIR__ . '/UpdatePlaner.php';
            UpdatePlaner::laden($cfg);
        }
        $antwort = $holen !== null ? $holen(self::URL) : Update\Quelle::holen(self::URL);
        if ((int)($antwort['status'] ?? 0) !== 200) {
            return;
        }
        $neu = self::lesen((string)($antwort['body'] ?? ''));
        if ($neu === null) {
            return;
        }
        $neu['abruf'] = $now;
        self::metaSetzen($pdo, 'loxone_fw', (string)json_encode($neu, JSON_UNESCAPED_SLASHES));
        self::$stand = false;
    }

    public static function meldung(string $stufe, array $stand): array
    {
        return array('loxone_fw_' . $stufe, array(
            (string)$stand['version'], (string)$stand['rc_min'], self::fristText($stand),
            (string)$stand['download'], self::KNOWN_ISSUES,
        ));
    }

    private static function teile(string $v): ?array
    {
        if (!preg_match('/^(\d{1,4})\.(\d{1,4})\.(\d{1,4})\.(\d{1,4})$/', trim($v), $m)) {
            return null;
        }
        return array((int)$m[1], (int)$m[2], (int)$m[3], (int)$m[4]);
    }

    private static function attribute(string $tag): array
    {
        preg_match_all('/([A-Za-z]+)="([^"]*)"/', $tag, $m, PREG_SET_ORDER);
        $a = array();
        foreach ($m as $x) {
            $a[$x[1]] = html_entity_decode($x[2], ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        return $a;
    }

    private static function metaSetzen(PDO $pdo, string $k, string $v): void
    {
        $pdo->prepare('INSERT INTO fm_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute(array($k, $v));
    }
}
