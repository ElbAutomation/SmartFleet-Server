<?php
// Upload eines Update-Pakets in Stuecken zu 1 MB (Spec
// 2026-09-28-server-updates, Abschnitt 7) - post_max_size liegt bei vielen
// Hostern bei 8 MB, das Paket darueber. Ablage in <data_dir>/update/.
declare(strict_types=1);

namespace FM;

final class UpdateUpload
{
    const MAX = 67108864;
    const STUECK = 1048576;
    /** Reste eines abgebrochenen oder nie installierten Uploads leben so lange. */
    const MAX_ALTER = 86400;
    const DATEIEN = array('upload.part', 'upload.json', 'upload.zip');

    public static function init(string $dir, int $groesse, string $sha256, string $name = ''): array
    {
        if ($groesse <= 0 || $groesse > self::MAX) {
            return array('ok' => false, 'code' => 'groesse');
        }
        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            return array('ok' => false, 'code' => 'upload');
        }
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return array('ok' => false, 'code' => 'upload');
        }
        @unlink($dir . '/upload.zip');
        // Nur zur Anzeige ("smartfleet-server-1.2.1.zip ist bereit") - ohne
        // Pfadanteile, gekuerzt; gespeichert wird immer unter upload.zip.
        $name = mb_substr(basename(str_replace('\\', '/', $name)), 0, 190);
        $meta = array('groesse' => $groesse, 'sha256' => $sha256, 'name' => $name, 'v' => '');
        if (@file_put_contents($dir . '/upload.part', '') === false
            || @file_put_contents($dir . '/upload.json', (string)json_encode($meta)) === false) {
            return array('ok' => false, 'code' => 'upload');
        }
        return array('ok' => true, 'code' => '');
    }

    public static function chunk(string $dir, int $offset, string $b64): array
    {
        $meta = json_decode((string)@file_get_contents($dir . '/upload.json'), true);
        if (!is_array($meta) || !is_file($dir . '/upload.part')) {
            return array('ok' => false, 'code' => 'upload');
        }
        clearstatcache();
        if ($offset !== (int)filesize($dir . '/upload.part')) {
            return array('ok' => false, 'code' => 'offset');
        }
        $daten = base64_decode($b64, true);
        if ($daten === false || $daten === '' || strlen($daten) > self::STUECK || $offset + strlen($daten) > (int)$meta['groesse']) {
            return array('ok' => false, 'code' => 'stueck');
        }
        if (@file_put_contents($dir . '/upload.part', $daten, FILE_APPEND) !== strlen($daten)) {
            return array('ok' => false, 'code' => 'upload');
        }
        return array('ok' => true, 'code' => '');
    }

    public static function complete(string $dir): array
    {
        $meta = json_decode((string)@file_get_contents($dir . '/upload.json'), true);
        $teil = $dir . '/upload.part';
        clearstatcache();
        if (!is_array($meta) || !is_file($teil) || (int)filesize($teil) !== (int)$meta['groesse']) {
            return array('ok' => false, 'code' => 'upload', 'pfad' => '');
        }
        if (hash_file('sha256', $teil) !== $meta['sha256']) {
            @unlink($teil);
            return array('ok' => false, 'code' => 'pruefsumme', 'pfad' => '');
        }
        if (!@rename($teil, $dir . '/upload.zip')) {
            return array('ok' => false, 'code' => 'upload', 'pfad' => '');
        }
        return array('ok' => true, 'code' => '', 'pfad' => $dir . '/upload.zip');
    }

    /** Nach bestandener Vorpruefung: Version merken - ab jetzt ist das Paket "bereit". */
    public static function geprueft(string $dir, string $v): void
    {
        $meta = json_decode((string)@file_get_contents($dir . '/upload.json'), true);
        if (is_array($meta)) {
            $meta['v'] = $v;
            @file_put_contents($dir . '/upload.json', (string)json_encode($meta));
        }
    }

    /** Ein geprueftes, noch nicht installiertes Paket - oder null. */
    public static function bereit(string $dir): ?array
    {
        $meta = json_decode((string)@file_get_contents($dir . '/upload.json'), true);
        if (!is_array($meta) || empty($meta['v']) || !is_file($dir . '/upload.zip')) {
            return null;
        }
        return array('name' => (string)($meta['name'] ?? ''), 'v' => (string)$meta['v']);
    }

    /** Abbrechen, abgelehntes Paket, nach dem Start des Updates: alles weg. */
    public static function verwerfen(string $dir): void
    {
        foreach (self::DATEIEN as $d) {
            @unlink($dir . '/' . $d);
        }
    }

    /** Verwaiste Reste (abgebrochener Upload, nie installiertes Paket) nach MAX_ALTER entfernen. */
    public static function aufraeumen(string $dir, int $now): void
    {
        foreach (self::DATEIEN as $d) {
            $p = $dir . '/' . $d;
            clearstatcache(true, $p);
            if (is_file($p) && $now - (int)filemtime($p) > self::MAX_ALTER) {
                @unlink($p);
            }
        }
    }
}
