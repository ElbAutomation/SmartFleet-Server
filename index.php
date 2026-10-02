<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);
require_once __DIR__ . '/lib/Wartung.php';
FM\Wartung::sperre('ui');

$ziel = is_file(__DIR__ . '/config.php') ? 'ui/login.php' : 'setup.php';

header('Location: ' . $ziel, true, 302);
header('Cache-Control: no-store');

echo '<!doctype html><meta charset="utf-8">'
   . '<title>SmartFleet Server</title>'
   . '<p><a href="' . htmlspecialchars($ziel, ENT_QUOTES, 'UTF-8') . '">Weiter</a></p>';
