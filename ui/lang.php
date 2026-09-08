<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');

require_once __DIR__ . '/../lib/Lang.php';

function lang_sicherer_rueckweg(string $ziel): string
{
    if ($ziel === '' || strpos($ziel, '://') !== false
        || substr($ziel, 0, 2) === '//' || preg_match('/[\r\n]/', $ziel)) {
        return 'index.php';
    }
    return $ziel;
}

if (!defined('FM_UI_TESTMODUS')) {
    $sprache = isset($_GET['sprache']) ? (string)$_GET['sprache'] : '';
    if (isset(FM\Lang::SPRACHEN[$sprache])) {

        $secure = isset($_SERVER['HTTPS']);
        setcookie(FM\Lang::COOKIE, $sprache, array(

            'expires'  => time() + 31536000,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => $secure,
        ));
    }

    $zurueck = isset($_GET['zurueck']) ? (string)$_GET['zurueck'] : 'index.php';
    header('Location: ' . lang_sicherer_rueckweg($zurueck));
    exit;
}
