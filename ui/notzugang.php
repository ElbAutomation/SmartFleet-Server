<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Session', 'Notzugang', 'Audit', 'Lizenz') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

if (!defined('FM_LOGIN_NUR_FUNKTIONEN')) {
    define('FM_LOGIN_NUR_FUNKTIONEN', true);
}
require_once __DIR__ . '/login.php';

function notzugang_unbekannte_seite(): string
{
    return "<!DOCTYPE html>\n<html><head><title>404 Not Found</title></head>"
        . "<body><h1>Not Found</h1><p>The requested URL was not found on this server.</p></body></html>\n";
}

function notzugang_schritt(
    PDO $pdo,
    array $post,
    array $cfg,
    ?string $sid,
    string $herkunft,
    int $now,
    string $lizenzPfad = FM\Lizenz::STANDARD_PFAD,
    ?string $lizenzSignerPub32 = null
): array {
    $email = isset($post['email']) ? (string)$post['email'] : '';
    FM\Audit::log($pdo, array('email' => $email, 'herkunft' => $herkunft), 'notzugang_zugriff', '', '', $now);

    if (!FM\Lizenz::gueltig($lizenzPfad, $lizenzSignerPub32)) {
        return array('weiter' => 'lizenz_ungueltig', 'fehler' => '', 'sid' => null);
    }

    return login_schritt($pdo, $post, $cfg, $sid, $now);
}

if (!defined('FM_NOTZUGANG_TESTMODUS')) {

    header('Referrer-Policy: no-referrer');

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $now = time();

    $key = isset($_GET['k']) ? (string)$_GET['k'] : '';

    if (!FM\Notzugang::pruefen($pdo, $key, $now)) {
        http_response_code(404);
        echo notzugang_unbekannte_seite();
        exit;
    }

    $formAction = 'notzugang.php?k=' . rawurlencode($key);
    $herkunft   = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';

    $sidCookie = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : null;

    $ergebnis = notzugang_schritt($pdo, $_POST, $cfg, $sidCookie, $herkunft, $now);

    login_abschliessen($ergebnis);

    login_seite_ausgeben($ergebnis, $_POST, $formAction);
    exit;
}
