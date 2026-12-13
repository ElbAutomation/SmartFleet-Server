<?php
// Wartungsmodus waehrend eines Updates (Spec 2026-09-28-server-updates,
// Abschnitt 9.4).
//
// DAS FLAG LIEGT IN lib/, nicht im Datenverzeichnis: Jeder Einstiegspunkt
// muss es pruefen koennen, BEVOR er config.php liest oder weitere Klassen
// laedt - die werden ja gerade ausgetauscht. lib/ ist per .htaccess gesperrt,
// und kein Paket darf das Flag enthalten (Paketinfo::pfadSicher), das
// Kopieren fasst es also nie an.
//
// Die Wartungsseite ist bewusst zweisprachig fest im Code und nutzt weder
// FM\Lang noch Layout: Beide koennen in diesem Moment halb ausgetauscht sein.
declare(strict_types=1);

namespace FM;

use RuntimeException;

final class Wartung
{
    const FLAG = __DIR__ . '/wartung.flag';
    /** Ein Flag, das so lange nicht erneuert wurde, gilt als verwaist. */
    const DAUER = 1800;

    public static function an(int $now, string $flag = self::FLAG): void
    {
        if (@file_put_contents($flag, (string)$now) === false) {
            throw new RuntimeException('wartung_flag');
        }
    }

    public static function aus(string $flag = self::FLAG): void
    {
        if (is_file($flag)) {
            @unlink($flag);
        }
    }

    public static function aktiv(int $now, string $flag = self::FLAG): bool
    {
        $t = @file_get_contents($flag);
        if ($t === false) {
            return false;
        }
        $seit = (int)trim($t);
        return $seit > 0 && $now - $seit < self::DAUER;
    }

    /** Beendet die Anfrage mit 503, solange gewartet wird. $art: 'api' oder 'ui'. */
    public static function sperre(string $art, ?int $now = null, string $flag = self::FLAG): void
    {
        if (!self::aktiv($now === null ? time() : $now, $flag)) {
            return;
        }
        http_response_code(503);
        header('Retry-After: 60');
        header('Cache-Control: no-store');
        if ($art === 'api') {
            header('Content-Type: application/json; charset=utf-8');
            echo '{"error":"wartung"}';
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo self::seite(self::standLink(isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : ''));
        exit;
    }

    /**
     * Pfad zum Update-Stand (ui/update-api.php, von der Sperre ausgenommen)
     * relativ zur gesperrten Seite - sie kann in ui/ oder an der Wurzel liegen.
     */
    public static function standLink(string $scriptName): string
    {
        return basename(dirname($scriptName)) === 'ui' ? 'update-api.php' : 'ui/update-api.php';
    }

    public static function seite(string $standLink = ''): string
    {
        $link = $standLink === '' ? ''
            : '<p><a href="' . htmlspecialchars($standLink, ENT_QUOTES, 'UTF-8') . '">Update-Stand &middot; Update status</a></p>';
        return '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta http-equiv="refresh" content="30"><title>SmartFleet</title><style>'
            . 'body{margin:0;font-family:system-ui,sans-serif;background:#f4f7f5;color:#1d2a24;'
            . 'display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px;box-sizing:border-box}'
            . 'main{max-width:480px;text-align:center}h1{font-size:20px;margin:0 0 12px}p{margin:0 0 8px;color:#5c6d65}a{color:#1f7a4d}'
            . '@media (prefers-color-scheme: dark){body{background:#101814;color:#e4ede8}p{color:#90a89b}a{color:#6fd39b}}'
            . '</style></head><body><main>'
            . '<h1>Wartung &middot; Maintenance</h1>'
            . '<p>SmartFleet wird gerade aktualisiert. Diese Seite l&auml;dt sich von selbst neu.</p>'
            . '<p>SmartFleet is being updated. This page reloads automatically.</p>'
            . $link
            . '</main></body></html>';
    }
}
