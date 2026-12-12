<?php
// Firmwarepaket (.sfw) fuer ein SmartFleet-Gateway, hochgeladen in der
// Fernwartung (Spec 2026-10-11-esp32-p4b-fernwartung, 16.3).
//
// Der Tab laedt das Paket in Stuecken hoch (FernwartungApi: paket_start,
// paket_stueck), das Gateway holt es ueber api/gwpaket.php ab und prueft es
// selbst. Der Server prueft Kopf, Signatur, Groesse und SHA-256 nur, um
// frueh abzulehnen - massgeblich ist die Pruefung im Geraet. Abgelegt unter
// storage_dir/gwpaket/, gebunden an Standort und Gateway, hoechstens HALTEN
// Sekunden; nach dem letzten abgeholten Stueck geloescht.
declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/B64.php';
require_once __DIR__ . '/Datei.php';
require_once __DIR__ . '/ReleaseKey.php';
require_once __DIR__ . '/GeraeteUpdate.php';

final class GwPaket
{
    const KOPF_MAX = 4096;
    const MAX = 6295552;            // OTA-Partition 6 MB + Kopf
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
     * Kopf "SFGW1", Umschlag mit genau einem Eintrag (Signatur mit einem der
     * Schluessel), Groesse und SHA-256 des Images.
     *
     * @return array ['ok'=>bool,'code'=>string,'v'=>string]
     */
    public static function pruefen(array $cfg, string $datei): array
    {
        $nein = function (string $c): array {
            return array('ok' => false, 'code' => $c, 'v' => '');
        };
        $f = fopen($datei, 'rb');
        if ($f === false) {
            return $nein('speicher');
        }
        $kopf = (string)fread($f, self::KOPF_MAX);
        $teile = explode("\n", $kopf, 3);
        if (count($teile) < 3 || $teile[0] !== 'SFGW1') {
            fclose($f);
            return $nein('paket_form');
        }
        $k = strlen($teile[0]) + strlen($teile[1]) + 2;
        UpdatePlaner::laden($cfg);
        $liste = null;
        foreach (self::schluessel($cfg) as $pub) {
            $liste = GeraeteUpdate::liste($teile[1], $pub);
            if ($liste !== null) {
                break;
            }
        }
        if ($liste === null) {
            fclose($f);
            return $nein('paket_signatur');
        }
        // stueck() hat die Groesse vor dem Anhaengen gelesen - nicht die alte nehmen
        clearstatcache(true, $datei);
        $groesse = (int)filesize($datei);
        if (count($liste) !== 1 || $liste[0]['groesse'] !== $groesse - $k) {
            fclose($f);
            return $nein('paket_form');
        }
        fseek($f, $k);
        $h = hash_init('sha256');
        hash_update_stream($h, $f);
        fclose($f);
        if (!hash_equals($liste[0]['sha256'], hash_final($h))) {
            return $nein('paket_form');
        }
        return array('ok' => true, 'code' => '', 'v' => $liste[0]['v']);
    }

    /**
     * Release-Schluessel, dazu fuer Testinstallationen die aus config.php
     * (gateway_testschluessel, b64url, einzeln oder als Liste).
     *
     * @return string[] rohe 32-Byte-Schluessel
     */
    public static function schluessel(array $cfg): array
    {
        $aus = array();
        $r = ReleaseKey::pub();
        if ($r !== null) {
            $aus[] = $r;
        }
        $t = isset($cfg['gateway_testschluessel']) ? $cfg['gateway_testschluessel'] : array();
        foreach (is_array($t) ? $t : array($t) as $b) {
            if (!is_string($b) || $b === '') {
                continue;
            }
            try {
                $p = B64::decode($b);
            } catch (\Throwable $e) {
                continue;
            }
            if (strlen($p) === 32) {
                $aus[] = $p;
            }
        }
        return $aus;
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
