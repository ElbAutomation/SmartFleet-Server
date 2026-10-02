<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/BackupStore.php';

final class SchemaBild
{

    const MAX_BYTES = 4194304;

    const MIN_KANTE = 100;
    const MAX_KANTE = 8000;

    const TYPEN = array(
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_JPEG => 'jpeg',
    );

    const MIME = array('png' => 'image/png', 'jpeg' => 'image/jpeg');

    const ENDUNG = array('png' => 'png', 'jpeg' => 'jpg');

    public static function pruefen(string $tmpPfad, int $groesse): array
    {
        $fehl = function (string $code): array {
            return array('ok' => false, 'code' => $code, 'typ' => '', 'w' => 0, 'h' => 0);
        };

        if ($groesse <= 0 || $groesse > self::MAX_BYTES) {
            return $fehl('gross');
        }
        if (!is_file($tmpPfad) || !is_readable($tmpPfad)) {
            return $fehl('lesen');
        }

        $info = @getimagesize($tmpPfad);
        if (!is_array($info) || !isset($info[0], $info[1], $info[2])) {
            return $fehl('typ');
        }
        if (!isset(self::TYPEN[$info[2]])) {
            return $fehl('typ');
        }
        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w < self::MIN_KANTE || $h < self::MIN_KANTE
            || $w > self::MAX_KANTE || $h > self::MAX_KANTE) {
            return $fehl('masse');
        }
        return array('ok' => true, 'code' => '', 'typ' => self::TYPEN[$info[2]], 'w' => $w, 'h' => $h);
    }

    public static function ablegen(BackupStore $bs, string $siteId, string $tmpPfad, string $typ): ?string
    {
        if (!isset(self::ENDUNG[$typ])) {
            return null;
        }
        $name = $bs->neuerSchemaBildName($siteId, self::ENDUNG[$typ]);
        $rel  = $bs->pfadSchemaBild($siteId, $name);
        if ($rel === '') {
            return null;
        }
        $voll = $bs->path($rel);
        if ($voll === '' || !@copy($tmpPfad, $voll)) {
            return null;
        }
        @chmod($voll, 0640);
        return $name;
    }

    public static function loeschen(BackupStore $bs, string $siteId, string $datei): bool
    {
        $rel = $bs->pfadSchemaBild($siteId, $datei);
        if ($rel === '') {
            return false;
        }
        $voll = $bs->path($rel);
        if ($voll === '' || !is_file($voll)) {
            return false;
        }
        return @unlink($voll);
    }
}
