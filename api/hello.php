<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install();
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('api');

date_default_timezone_set('UTC');

require_once __DIR__ . '/../lib/B64.php';
require_once __DIR__ . '/../lib/Ed.php';
require_once __DIR__ . '/../lib/Sig.php';
require_once __DIR__ . '/../lib/Config.php';
require_once __DIR__ . '/../lib/Request.php';
require_once __DIR__ . '/../lib/Reply.php';
require_once __DIR__ . '/../lib/Api/Hello.php';

$cfg = FM\Config::load();
$out = FM\Api\Hello::handle(FM\Request::fromGlobals(), $cfg);
FM\Reply::json($out['status'], $out['data']);
