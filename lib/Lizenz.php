<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;
use Throwable;

final class Lizenz
{

    public static function stufeDesPartners(PDO $pdo): string
    {
        $row = $pdo->query('SELECT ca_cert FROM fm_partner LIMIT 1')->fetch();
        if (!$row || empty($row['ca_cert'])) {
            return '';
        }
        require_once __DIR__ . '/Cert.php';
        try {
            $ca = Cert::decode((string)$row['ca_cert']);
        } catch (Throwable $e) {
            return '';
        }
        return isset($ca['tier']) && is_string($ca['tier']) ? $ca['tier'] : '';
    }

    public static function updatesBis(PDO $pdo): ?int
    {
        $row = $pdo->query('SELECT ca_cert FROM fm_partner LIMIT 1')->fetch();
        return ($row && !empty($row['ca_cert'])) ? self::updatesBisAus((string)$row['ca_cert']) : null;
    }

    public static function updatesBisAus(string $caCert): ?int
    {
        if ($caCert === '') {
            return null;
        }
        require_once __DIR__ . '/Cert.php';
        try {
            $ca = Cert::decode($caCert);
        } catch (Throwable $e) {
            return null;
        }
        return (isset($ca['upd']) && (is_int($ca['upd']) || is_float($ca['upd']))) ? (int)$ca['upd'] : null;
    }

    const STANDARD_PFAD = __DIR__ . '/lizenz-matrix.txt';

    private static function geladeneMatrix(string $pfad, ?string $signerPub32): ?array
    {
        $doc = self::geladenesDokument($pfad, $signerPub32);
        return $doc === null ? null : $doc['features'];
    }

    private static function geladenesDokument(string $pfad, ?string $signerPub32): ?array
    {

        require_once __DIR__ . '/B64.php';
        if ($signerPub32 === null) {
            require_once __DIR__ . '/Roots.php';
            $roots = Roots::all();
            if (!isset($roots['root:a'])) {
                return null;
            }
            $signerPub32 = $roots['root:a'];
        }

        $inhalt = @file_get_contents($pfad);
        if ($inhalt === false) {
            return null;
        }

        $inhalt = trim((string)$inhalt);

        $merkKey = $signerPub32 . '|' . sha1($inhalt);
        if (array_key_exists($merkKey, self::$gemerkt)) {
            return self::$gemerkt[$merkKey];
        }
        $doc = self::dokumentPruefen($inhalt, $signerPub32);
        if (count(self::$gemerkt) >= 8) {
            self::$gemerkt = array();
        }
        self::$gemerkt[$merkKey] = $doc;
        return $doc;
    }

    private static $gemerkt = array();

    private static function dokumentPruefen(string $inhalt, string $signerPub32): ?array
    {
        $teile = explode('.', $inhalt, 2);
        if (count($teile) !== 2) {
            return null;
        }

        require_once __DIR__ . '/Ed.php';
        try {
            $json = B64::decode($teile[0]);
            $sig  = B64::decode($teile[1]);
        } catch (Throwable $e) {
            return null;
        }
        if (!Ed::verify($signerPub32, $teile[0], $sig)) {
            return null;
        }

        $matrix = json_decode($json, true);
        if (!is_array($matrix) || !isset($matrix['features']) || !is_array($matrix['features'])) {
            return null;
        }
        return $matrix;
    }

    public static function hat(
        string $tier,
        string $feature,
        string $pfad = self::STANDARD_PFAD,
        ?string $signerPub32 = null
    ): bool {
        $features = self::geladeneMatrix($pfad, $signerPub32);
        if ($features === null || !isset($features[$feature]) || !is_array($features[$feature])) {
            return false;
        }
        return in_array($tier, $features[$feature], true);
    }

    public static function grenzen(
        string $tier,
        string $feature,
        string $pfad = self::STANDARD_PFAD,
        ?string $signerPub32 = null
    ): ?array {
        $doc = self::geladenesDokument($pfad, $signerPub32);
        if ($doc === null || !isset($doc['limits']) || !is_array($doc['limits'])) {
            return null;
        }
        if (!isset($doc['limits'][$feature][$tier]) || !is_array($doc['limits'][$feature][$tier])) {
            return null;
        }
        return $doc['limits'][$feature][$tier];
    }

    public static function gueltig(string $pfad = self::STANDARD_PFAD, ?string $signerPub32 = null): bool
    {
        return self::geladeneMatrix($pfad, $signerPub32) !== null;
    }
}
