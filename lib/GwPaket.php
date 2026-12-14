<?php
// Firmware-Datei (rohes Image .bin aus dem Release) fuer ein SmartFleet-Gateway, hochgeladen in der
// Fernwartung (Spec 2026-10-11-esp32-p4b-fernwartung, 16.3).
//
// Der Tab laedt das Paket in Stuecken hoch (FernwartungApi: paket_start,
// paket_stueck), das Gateway holt es ueber api/gwpaket.php ab und prueft es
// selbst. Der Server prueft Kennung, Chip, Version und Groesse nur, um
// frueh abzulehnen - massgeblich ist die Pruefung im Geraet (Pruefsumme des
// Images). Abgelegt unter
// storage_dir/gwpaket/, gebunden an Standort und Gateway, hoechstens HALTEN
// Sekunden; nach dem letzten abgeholten Stueck geloescht.
declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/B64.php';
require_once __DIR__ . '/Datei.php';
require_once __DIR__ . '/GeraeteUpdate.php';

final class GwPaket
{
    const KOPF = 80;                // Image-Kopf, Segmentkopf, esp_app_desc_t bis zur Version
    const CHIP_ESP32S3 = 9;
    const MAX = 6291456;            // OTA-Partition 6 MB
    const STUECK_HOCH = 524288;     // vom Tab (Base64 passt in 768 KB Rumpf)
    const STUECK_AB = 32768;        // zum Geraet (Antwort bis 64 KB)
    const HALTEN = 7200;

    /** @return array ['ok'=>bool,'code'=>string,'id'=>string] */
    public static function start(array $cfg, string $site, string $geraet, int $groesse, int $now): array
    {
        $dir = self::verzeichnis($cfg);
        if ($dir === null) {
            return array('ok' => false, 'code' => 'speicher', 'id' => '');
        }
        self::aufraeumen($dir, $now);
        if ($groesse <= 0 || $groesse > self::MAX) {
            return array('ok' => false, 'code' => 'paket_form', 'id' => '');
        }
        $id = bin2hex(random_bytes(16));
        $meta = array('site' => $site, 'geraet' => $geraet, 'groesse' => $groesse, 'at' => $now, 'fertig' => false, 'v' => '');
        if (file_put_contents($dir . '/' . $id . '.part', '') === false || !self::metaSchreiben($dir, $id, $meta)) {
            return array('ok' => false, 'code' => 'speicher', 'id' => '');
        }
        return array('ok' => true, 'code' => '', 'id' => $id);
    }

    /**
     * Ein Stueck anhaengen; mit dem letzten wird geprueft.
     *
     * @return array ['ok'=>bool,'code'=>string,'ab'=>int,'fertig'=>bool,'v'=>string]
     */
    public static function stueck(array $cfg, string $site, string $geraet, string $id, int $ab, string $daten, int $now): array
    {
        $nein = function (string $c): array {
            return array('ok' => false, 'code' => $c, 'ab' => 0, 'fertig' => false, 'v' => '');
        };
        $dir = self::verzeichnis($cfg);
        $meta = $dir === null ? null : self::meta($dir, $id);
        if ($meta === null || $meta['site'] !== $site || $meta['geraet'] !== $geraet || $meta['fertig']
            || $now - (int)$meta['at'] > self::HALTEN) {
            return $nein('paket_weg');
        }
        $part = $dir . '/' . $id . '.part';
        clearstatcache(true, $part);
        $ist = (int)filesize($part);
        if ($ab !== $ist || strlen($daten) === 0 || strlen($daten) > self::STUECK_HOCH || $ist + strlen($daten) > (int)$meta['groesse']) {
            return $nein('paket_stueck');
        }
        if (file_put_contents($part, $daten, FILE_APPEND) !== strlen($daten)) {
            return $nein('speicher');
        }
        $ist += strlen($daten);
        if ($ist < (int)$meta['groesse']) {
            return array('ok' => true, 'code' => '', 'ab' => $ist, 'fertig' => false, 'v' => '');
        }
        $p = self::pruefen($cfg, $part);
        if (!$p['ok']) {
            self::loeschen($dir, $id);
            return $nein($p['code']);
        }
        if (!rename($part, $dir . '/' . $id . '.sfw')) {
            self::loeschen($dir, $id);
            return $nein('speicher');
        }
        $meta['fertig'] = true;
        $meta['v'] = $p['v'];
        self::metaSchreiben($dir, $id, $meta);
        return array('ok' => true, 'code' => '', 'ab' => $ist, 'fertig' => true, 'v' => $p['v']);
    }

    /**
     * Stueck fuer das Geraet (api/gwpaket.php). Nach dem letzten Stueck ist
     * das Paket geloescht.
     *
     * @return array ['status'=>int,'data'=>array]
     */
    public static function lesen(array $cfg, string $site, string $geraet, string $id, int $ab, int $now): array
    {
        $dir = self::verzeichnis($cfg);
        $meta = ($dir === null || preg_match('/^[0-9a-f]{32}$/', $id) !== 1) ? null : self::meta($dir, $id);
        if ($meta === null || $meta['site'] !== $site || $meta['geraet'] !== $geraet || !$meta['fertig']
            || $now - (int)$meta['at'] > self::HALTEN) {
            return array('status' => 404, 'data' => array('error' => 'paket_weg'));
        }
        $groesse = (int)$meta['groesse'];
        if ($ab < 0 || $ab >= $groesse) {
            return array('status' => 400, 'data' => array('error' => 'ab'));
        }
        $f = fopen($dir . '/' . $id . '.sfw', 'rb');
        if ($f === false) {
            return array('status' => 404, 'data' => array('error' => 'paket_weg'));
        }
        fseek($f, $ab);
        $d = (string)fread($f, min(self::STUECK_AB, $groesse - $ab));
        fclose($f);
        if ($ab + strlen($d) >= $groesse) {
            self::loeschen($dir, $id);
        }
        return array('status' => 200, 'data' => array('b64' => B64::encode($d), 'ab' => $ab, 'groesse' => $groesse));
    }

    /**
     * Rohes ESP-Image: Kennung 0xE9, Chip ESP32-S3, esp_app_desc_t (Magic
     * 0xABCD5432) mit lesbarer Version, hoechstens MAX Byte. Wie
     * fm_gw_image_kopf() im Gateway.
     *
     * @return array ['ok'=>bool,'code'=>string,'v'=>string]
     */
    public static function pruefen(array $cfg, string $datei): array
    {
        $nein = function (string $c): array {
            return array('ok' => false, 'code' => $c, 'v' => '');
        };
        clearstatcache(true, $datei);
        $groesse = @filesize($datei);
        $f = @fopen($datei, 'rb');
        if ($f === false || $groesse === false) {
            return $nein('speicher');
        }
        $k = (string)fread($f, self::KOPF);
        fclose($f);
        if (strlen($k) < self::KOPF || $k[0] !== "\xE9" || $groesse > self::MAX) {
            return $nein('paket_form');
        }
        if (unpack('v', substr($k, 12, 2))[1] !== self::CHIP_ESP32S3) {
            return $nein('paket_chip');
        }
        $v = substr($k, 48, 32);
        $ende = strpos($v, "\0");
        $v = $ende === false ? '' : substr($v, 0, $ende);
        if (unpack('V', substr($k, 32, 4))[1] !== 0xABCD5432 || $v === '' || preg_match('/^[\x21-\x7e]+$/', $v) !== 1) {
            return $nein('paket_form');
        }
        return array('ok' => true, 'code' => '', 'v' => $v);
    }

    private static function verzeichnis(array $cfg): ?string
    {
        if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
            return null;
        }
        $d = rtrim($cfg['storage_dir'], '/') . '/gwpaket';
        if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
            return null;
        }
        return $d;
    }

    private static function meta(string $dir, string $id): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/', $id) !== 1 || !is_file($dir . '/' . $id . '.json')) {
            return null;
        }
        $m = json_decode((string)file_get_contents($dir . '/' . $id . '.json'), true);
        return is_array($m) && isset($m['site'], $m['geraet'], $m['groesse'], $m['at'], $m['fertig']) ? $m : null;
    }

    private static function metaSchreiben(string $dir, string $id, array $meta): bool
    {
        return Datei::atomar($dir . '/' . $id . '.json', (string)json_encode($meta));
    }

    private static function loeschen(string $dir, string $id): void
    {
        foreach (array('.json', '.part', '.sfw') as $e) {
            if (is_file($dir . '/' . $id . $e)) {
                @unlink($dir . '/' . $id . $e);
            }
        }
    }

    /** Ohne Cron: abgelaufene Pakete beim naechsten Upload entfernen. */
    private static function aufraeumen(string $dir, int $now): void
    {
        foreach ((array)glob($dir . '/*.json') as $j) {
            $id = basename((string)$j, '.json');
            $m = self::meta($dir, $id);
            if ($m === null || $now - (int)$m['at'] > self::HALTEN) {
                self::loeschen($dir, $id);
            }
        }
    }
}
