<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

final class ErrorHandler
{
    private static $installed = false;
    private static $modus = 'json';

    public static function install(string $modus = 'json'): void
    {
        if (self::$installed) {
            return;
        }
        self::$installed = true;
        self::$modus     = $modus;

        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
        ini_set('log_errors', '1');

        set_exception_handler(array(__CLASS__, 'onException'));
        register_shutdown_function(array(__CLASS__, 'onShutdown'));
        spl_autoload_register(array(__CLASS__, 'autoload'));
    }

    public static function autoload(string $klasse): void
    {
        if (strpos($klasse, 'FM\\') !== 0 || strpos($klasse, 'FM\\Update\\') === 0 || $klasse === 'FM\\Umschlag') {
            return;
        }
        $rel = str_replace('\\', '/', substr($klasse, 3));
        if (preg_match('#\A[A-Za-z0-9_]+(?:/[A-Za-z0-9_]+)*\z#', $rel) !== 1) {
            return;
        }
        $datei = __DIR__ . '/' . $rel . '.php';
        if (is_file($datei)) {
            error_log('fm autoload: ' . $klasse . ' ohne require_once geladen');
            require_once $datei;
        }
    }

    public static function onException(\Throwable $e): void
    {
        error_log('FM unhandled exception: ' . get_class($e) . ': ' . $e->getMessage()
            . ' in ' . $e->getFile() . ':' . $e->getLine());
        self::respond();
    }

    public static function onShutdown(): void
    {
        $err = error_get_last();
        if ($err === null) {
            return;
        }
        $fatal = array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR);
        if (!in_array($err['type'], $fatal, true)) {
            return;
        }
        error_log('FM fatal error: ' . $err['message'] . ' in ' . $err['file'] . ':' . $err['line']);
        self::respond();
    }

    private static function respond(): void
    {
        if (headers_sent()) {
            return;
        }
        http_response_code(500);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        if (self::$modus === 'html') {
            self::respondHtml();
            return;
        }
        self::respondJson();
    }

    private static function respondJson(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo '{"error":"internal_error","message":"Interner Fehler"}';
    }

    private static function respondHtml(): void
    {
        header('Content-Type: text/html; charset=utf-8');
        $zeit = htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8');
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8">'
           . '<meta name="viewport" content="width=device-width, initial-scale=1">'
           . '<title>Fehler - SmartFleet</title>'
           . '<link rel="stylesheet" href="assets/fm.css?v=' . (int)@filemtime(__DIR__ . '/../ui/assets/fm.css') . '">'
           . '<style>'
           . 'body{margin:0;padding:48px 20px;background:#f2f4f2;color:#141a15;'
           . 'font:16px/1.6 -apple-system,"Segoe UI",system-ui,sans-serif}'
           . '.fm-fehlerseite{max-width:520px;margin:0 auto;background:#fff;'
           . 'border:1px solid #dbe3dc;border-radius:12px;padding:28px 32px}'
           . 'h1{font-size:20px;margin:0 0 12px}p{margin:0 0 10px}'
           . 'code{font:13px ui-monospace,monospace;color:#5d6c61}'
           . '</style></head><body><div class="fm-fehlerseite">'
           . '<h1>Diese Seite hat gerade ein Problem</h1>'
           . '<p>Auf dem Server ist etwas schiefgelaufen - das liegt nicht an einer '
           . 'falschen Eingabe. Bitte versuchen Sie es in ein paar Minuten erneut.</p>'
           . '<p>Hält der Fehler an, hilft dem Betreiber dieser Zeitpunkt weiter: '
           . '<code>' . $zeit . '</code></p>'
           . '</div></body></html>';
    }
}
