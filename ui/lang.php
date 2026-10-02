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

require_once __DIR__ . '/../lib/Lang.php';
foreach (array('Config', 'Db', 'Session') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

function lang_profil_speichern(PDO $pdo, string $sid, string $sprache, int $now): bool
{
    $chk = FM\Session::check($pdo, $sid, $now);
    if (empty($chk['ok']) || empty($chk['user_id'])) {
        return false;
    }
    return FM\Lang::spracheSetzen($pdo, (int)$chk['user_id'], $sprache);
}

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
        FM\Ui\Layout::spracheCookie($sprache);

        try {
            $sid = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
            if ($sid !== '') {
                lang_profil_speichern(FM\Db::connect(FM\Config::load()['db']), $sid, $sprache, time());
            }
        } catch (Throwable $e) {
            error_log('fm lang: Sprache nicht im Profil gespeichert: ' . $e->getMessage());
        }
    }

    $zurueck = isset($_GET['zurueck']) ? (string)$_GET['zurueck'] : 'index.php';
    header('Location: ' . lang_sicherer_rueckweg($zurueck));
    exit;
}
