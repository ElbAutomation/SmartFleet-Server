<?php
// Was ein Paket ueber sich sagt: lib/UPDATE.txt (PHP-Mindestversion und
// Pflichtstufe) und der Aufbau des Archivs - GitHub packt alles in genau
// einen Oberordner <repo>-<version>/.
declare(strict_types=1);

namespace FM\Update;

use FM\Version;

final class Paketinfo
{
    const PFAD = 'lib/UPDATE.txt';

    /**
     * Zeilen "schluessel=wert", # leitet einen Kommentar ein. Bekannt sind
     * php_min (Vorgabe 7.4) und pflichtstufe (Vorgabe leer: keine). Null bei
     * einem unbekannten Schluessel oder einem Wert falscher Form - ein Paket,
     * das etwas verlangt, was diese Version nicht versteht, wird nicht
     * eingespielt.
     */
    public static function lesen(string $text): ?array
    {
        $out = array('php_min' => '7.4', 'pflichtstufe' => '');
        foreach (preg_split('/\r?\n/', $text) as $zeile) {
            $zeile = trim($zeile);
            if ($zeile === '' || $zeile[0] === '#') {
                continue;
            }
            $teile = explode('=', $zeile, 2);
            if (count($teile) !== 2) {
                return null;
            }
            $k = trim($teile[0]);
            $v = trim($teile[1]);
            if ($k === 'php_min' && preg_match('/^\d+\.\d+(\.\d+)?$/', $v) === 1) {
                $out['php_min'] = $v;
            } elseif ($k === 'pflichtstufe' && ($v === '' || Version::gueltig($v))) {
                $out['pflichtstufe'] = $v;
            } else {
                return null;
            }
        }
        return $out;
    }

    /** Der einzige Oberordner aller Eintraege ("<x>/") oder null. */
    public static function praefix(array $namen): ?string
    {
        $praefix = null;
        foreach ($namen as $n) {
            $n = (string)$n;
            if ($n === '' || $n[0] === '/' || strpos($n, '\\') !== false || in_array('..', explode('/', $n), true)) {
                return null;
            }
            $pos = strpos($n, '/');
            if ($pos === false || $pos === 0) {
                return null;
            }
            $oben = substr($n, 0, $pos + 1);
            if ($praefix !== null && $praefix !== $oben) {
                return null;
            }
            $praefix = $oben;
        }
        return $praefix;
    }

    /** Dateien unterhalb des Praefixes, ohne Ordnereintraege, sortiert. */
    public static function dateien(array $namen, string $praefix): array
    {
        $out = array();
        foreach ($namen as $n) {
            $n = (string)$n;
            if (strpos($n, $praefix) === 0 && substr($n, -1) !== '/' && strlen($n) > strlen($praefix)) {
                $out[] = substr($n, strlen($praefix));
            }
        }
        sort($out);
        return $out;
    }

    /** Relativ, ohne ".."/"."/leere Teile, nie config.php, fmdata/ oder das Wartungsflag. */
    public static function pfadSicher(string $p): bool
    {
        if ($p === '' || strlen($p) > 255 || $p[0] === '/' || preg_match('#^[A-Za-z0-9._/@+-]+$#', $p) !== 1) {
            return false;
        }
        foreach (explode('/', $p) as $teil) {
            if ($teil === '' || $teil === '.' || $teil === '..') {
                return false;
            }
        }
        if ($p === 'config.php' || $p === 'lib/wartung.flag') {
            return false;
        }
        return strpos($p, 'fmdata/') !== 0;
    }
}
