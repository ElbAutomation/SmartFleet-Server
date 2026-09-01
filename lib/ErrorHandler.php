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

    public static function install(): void
    {
        if (self::$installed) {
            return;
        }
        self::$installed = true;


        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
        ini_set('log_errors', '1');

        set_exception_handler(array(__CLASS__, 'onException'));
        register_shutdown_function(array(__CLASS__, 'onShutdown'));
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
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo '{"error":"internal_error","message":"Interner Fehler"}';
    }
}
