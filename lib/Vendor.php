<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

spl_autoload_register(function (string $klasse): void {
    $karten = array(
        'BaconQrCode\\'  => __DIR__ . '/../vendor/bacon/bacon-qr-code/src/',
        'DASPRiD\\Enum\\' => __DIR__ . '/../vendor/dasprid/enum/src/',
        'PHPMailer\\PHPMailer\\' => __DIR__ . '/../vendor/phpmailer/phpmailer/src/',
        'Shuchkin\\' => __DIR__ . '/../vendor/shuchkin/simplexlsxgen/src/',
        'phpseclib3\\' => __DIR__ . '/../vendor/phpseclib/phpseclib3/',
    );
    foreach ($karten as $praefix => $verzeichnis) {
        $len = strlen($praefix);
        if (substr($klasse, 0, $len) !== $praefix) {
            continue;
        }
        $rest = substr($klasse, $len);
        $pfad = $verzeichnis . str_replace('\\', '/', $rest) . '.php';
        if (is_file($pfad)) {
            require_once $pfad;
        }
        return;
    }
});
