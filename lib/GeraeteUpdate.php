<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Version.php';
require_once __DIR__ . '/ReleaseKey.php';
require_once __DIR__ . '/UpdatePlaner.php';
require_once __DIR__ . '/Lizenz.php';

final class GeraeteUpdate
{
    const INDEX = 'https://smartfleetmanager.de/downloads/gateway/index.txt';
    const MAX_IMAGE = 6291456;

    const VORGABE_FENSTER = '22:00-04:00';

    public static function liste(string $text, ?string $pub32): ?array
    {
        if ($pub32 === null) {
            return null;
        }
        $d = Umschlag::oeffnen($text, $pub32);
        if ($d === null || !isset($d['versionen']) || !is_array($d['versionen'])) {
            return null;
        }
        $out = array();
        foreach ($d['versionen'] as $e) {
            if (!is_array($e) || !isset($e['v'], $e['datum'], $e['chip'], $e['datei'], $e['groesse'], $e['sha256'])
                || !is_string($e['v']) || !Version::gueltig($e['v'])
                || !is_int($e['datum']) || $e['datum'] <= 0
                || !in_array($e['chip'], array('esp32', 'esp32s3'), true)
                || $e['datei'] !== 'smartfleet-gateway-' . $e['chip'] . '-' . $e['v'] . '.bin'
                || !is_int($e['groesse']) || $e['groesse'] <= 0 || $e['groesse'] > self::MAX_IMAGE
                || !is_string($e['sha256']) || preg_match('/^[0-9a-f]{64}$/', $e['sha256']) !== 1) {
                return null;
            }
            $h = (isset($e['hinweis']) && is_array($e['hinweis'])) ? $e['hinweis'] : array();
            $out[] = array('v' => $e['v'], 'datum' => $e['datum'], 'chip' => $e['chip'], 'datei' => $e['datei'],
                'groesse' => $e['groesse'], 'sha256' => $e['sha256'],
                'hinweis' => array('de' => isset($h['de']) && is_string($h['de']) ? $h['de'] : '',
                                   'en' => isset($h['en']) && is_string($h['en']) ? $h['en'] : ''));
        }
        return $out;
    }

    public static function neueste(array $liste, string $chip): ?string
    {
        $best = null;
        foreach ($liste as $e) {
            if ($e['chip'] === $chip && ($best === null || Version::vergleiche($e['v'], $best) > 0)) {
                $best = $e['v'];
            }
        }
        return $best;
    }

    private static function meta(PDO $pdo, string $k, string $vorgabe): string
    {
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array($k));
        $v = $st->fetchColumn();
        return $v === false ? $vorgabe : (string)$v;
    }

    public static function einstellungen(PDO $pdo, array $cfg): array
    {
        UpdatePlaner::laden($cfg);
        $u = (isset($cfg['update']) && is_array($cfg['update'])) ? $cfg['update'] : array();
        $gesperrtAuto = array_key_exists('geraete_auto', $u);
        $auto = $gesperrtAuto ? (bool)$u['geraete_auto'] : self::meta($pdo, 'geraete_update_auto', '0') === '1';
        $f = null;
        $gesperrtF = false;
        if (array_key_exists('geraete_fenster_utc', $u) && is_string($u['geraete_fenster_utc'])) {
            $f = Update\Fenster::parsen($u['geraete_fenster_utc']);
            $gesperrtF = $f !== null;
        }
        if ($f === null) {
            $f = Update\Fenster::parsen(self::meta($pdo, 'geraete_update_fenster', self::VORGABE_FENSTER));
        }
        if ($f === null) {
            $f = Update\Fenster::parsen(self::VORGABE_FENSTER);
        }
        return array('auto' => $auto, 'fenster' => $f, 'gesperrt_auto' => $gesperrtAuto, 'gesperrt_fenster' => $gesperrtF);
    }

    public static function lizenz(PDO $pdo): bool
    {
        return Lizenz::hat(Lizenz::stufeDesPartners($pdo), 'maintenance');
    }

    public static function speichern(PDO $pdo, array $cfg, bool $auto, string $fensterUtc): array
    {
        if (!self::lizenz($pdo)) {
            return array('ok' => false, 'code' => 'lizenz');
        }
        $e = self::einstellungen($pdo, $cfg);
        $f = null;
        if (!$e['gesperrt_fenster']) {
            $f = Update\Fenster::parsen($fensterUtc);
            if ($f === null) {
                return array('ok' => false, 'code' => 'fenster');
            }
        }
        $st = $pdo->prepare('INSERT INTO fm_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
        if (!$e['gesperrt_auto']) {
            $st->execute(array('geraete_update_auto', $auto ? '1' : '0'));
        }
        if ($f !== null) {
            $st->execute(array('geraete_update_fenster', Update\Fenster::text($f)));
        }
        return array('ok' => true, 'code' => '');
    }

    public static function anzeige(PDO $pdo, array $cfg): array
    {
        $e = self::einstellungen($pdo, $cfg);
        return array('auto' => $e['auto'], 'fenster' => Update\Fenster::text($e['fenster']),
            'gesperrt_auto' => $e['gesperrt_auto'], 'gesperrt_fenster' => $e['gesperrt_fenster'],
            'lizenz' => self::lizenz($pdo));
    }

    public static function desiredBlock(PDO $pdo, array $cfg): array
    {
        $e = self::einstellungen($pdo, $cfg);

        return array('auto' => $e['auto'] && self::lizenz($pdo), 'fenster_utc' => array($e['fenster']['von'], $e['fenster']['bis']));
    }

    public static function indexAktualisieren(PDO $pdo, array $cfg, int $now, ?callable $holen = null, ?string $pub32 = null): ?array
    {
        if (isset($cfg['update']['pruefen']) && $cfg['update']['pruefen'] === false) {
            return null;
        }
        UpdatePlaner::laden($cfg);
        $setzen = $pdo->prepare('REPLACE INTO fm_meta (k, v) VALUES (?, ?)');
        $setzen->execute(array('geraete_update_index_zeit', (string)$now));
        $r = call_user_func($holen !== null ? $holen : array(Update\Quelle::class, 'holen'), self::INDEX, -1, -1, 65536);
        if ($r['status'] !== 200) {
            return null;
        }
        $liste = self::liste($r['body'], $pub32 !== null ? $pub32 : ReleaseKey::pub());
        if ($liste === null) {
            error_log('fm geraete-update: Versionsliste verworfen (Signatur oder Form)');
            return null;
        }
        $setzen->execute(array('geraete_update_index', (string)json_encode($liste, JSON_UNESCAPED_SLASHES)));
        return $liste;
    }

    public static function verfuegbarFuerSite(PDO $pdo, array $site): ?string
    {

        $laufend = isset($site['loxberry_version']) ? (string)$site['loxberry_version'] : '';
        if (!isset($site['agent_typ']) || $site['agent_typ'] !== 'esp32') {
            $laufend = isset($site['agent_version']) ? (string)$site['agent_version'] : '';
        }
        if (isset($site['agent_typ']) && $site['agent_typ'] === 'esp32') {
            $l = json_decode(self::meta($pdo, 'geraete_update_index', '[]'), true);
            $chip = isset($site['agent_chip']) ? (string)$site['agent_chip'] : '';
            $neu = (is_array($l) && $chip !== '') ? self::neueste($l, $chip) : null;
        } else {
            $neu = isset($site['update_verfuegbar']) && $site['update_verfuegbar'] !== null ? (string)$site['update_verfuegbar'] : null;
        }
        if ($neu === null || !Version::gueltig($neu)) {
            return null;
        }
        return (!Version::gueltig($laufend) || Version::vergleiche($neu, $laufend) > 0) ? $neu : null;
    }
}
