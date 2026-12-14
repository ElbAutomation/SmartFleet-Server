<?php
// Updates der Geraete (Spec 2026-10-06-geraete-updates): Einstellung,
// Sollzustand, neueste Gateway-Firmware aus den Releases des Gateway-Repos
// auf GitHub (Open Source, Teil 4). Der Server laedt KEIN Image - er
// erlaubt, haelt zurueck oder stoesst an (Spec 1).
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Version.php';
require_once __DIR__ . '/UpdatePlaner.php';

// Update\\* wird NIE direkt eingebunden (t_180): Waehrend eines
// Server-Updates muss dieselbe Fassung geladen sein wie im Ablauf - deshalb
// ueber UpdatePlaner::laden($cfg), das Lader::laden() mit der Laufkopie ruft.
final class GeraeteUpdate
{
    const REPO = 'ElbAutomation/SmartFleet-Gateway';
    const MAX_IMAGE = 6291456;   // OTA-Partition des Gateways: 6 MB seit P4a (zxcvbn im Image)
    /** Erstes der vier Fenster der Oberflaeche (0-6 Uhr Sommerzeit), wie bei den Server-Updates. */
    const VORGABE_FENSTER = '22:00-04:00';

    /** Repo der Firmware aus config.php ('update' => ['gateway_repo' => 'besitzer/name']), sonst die Vorgabe. */
    public static function repo(array $cfg): string
    {
        $r = (isset($cfg['update']['gateway_repo']) && is_string($cfg['update']['gateway_repo'])) ? $cfg['update']['gateway_repo'] : '';
        return preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $r) === 1 && strpos($r, '..') === false ? $r : self::REPO;
    }

    public static function einstellungen(PDO $pdo, array $cfg): array
    {
        UpdatePlaner::laden($cfg);
        $u = (isset($cfg['update']) && is_array($cfg['update'])) ? $cfg['update'] : array();
        $gesperrtAuto = array_key_exists('geraete_auto', $u);
        $auto = $gesperrtAuto ? (bool)$u['geraete_auto'] : (Meta::get($pdo, 'geraete_update_auto') ?? '0') === '1';
        $f = null;
        $gesperrtF = false;
        if (array_key_exists('geraete_fenster_utc', $u) && is_string($u['geraete_fenster_utc'])) {
            $f = Update\Fenster::parsen($u['geraete_fenster_utc']);
            $gesperrtF = $f !== null;
        }
        if ($f === null) {
            $f = Update\Fenster::parsen(Meta::get($pdo, 'geraete_update_fenster') ?? self::VORGABE_FENSTER);
        }
        if ($f === null) {
            $f = Update\Fenster::parsen(self::VORGABE_FENSTER);
        }
        return array('auto' => $auto, 'fenster' => $f, 'gesperrt_auto' => $gesperrtAuto, 'gesperrt_fenster' => $gesperrtF);
    }

    /** Speichert die Einstellung; von config.php gesperrte Werte bleiben unberuehrt. */
    public static function speichern(PDO $pdo, array $cfg, bool $auto, string $fensterUtc): array
    {
        $e = self::einstellungen($pdo, $cfg);
        $f = null;
        if (!$e['gesperrt_fenster']) {
            $f = Update\Fenster::parsen($fensterUtc);
            if ($f === null) {
                return array('ok' => false, 'code' => 'fenster');
            }
        }
        if (!$e['gesperrt_auto']) {
            Meta::set($pdo, 'geraete_update_auto', $auto ? '1' : '0');
        }
        if ($f !== null) {
            Meta::set($pdo, 'geraete_update_fenster', Update\Fenster::text($f));
        }
        return array('ok' => true, 'code' => '');
    }

    /** Fuer den Reiter: Fenster als Text "HH:MM-HH:MM" (UTC). */
    public static function anzeige(PDO $pdo, array $cfg): array
    {
        $e = self::einstellungen($pdo, $cfg);
        return array('auto' => $e['auto'], 'fenster' => Update\Fenster::text($e['fenster']),
            'gesperrt_auto' => $e['gesperrt_auto'], 'gesperrt_fenster' => $e['gesperrt_fenster']);
    }

    public static function desiredBlock(PDO $pdo, array $cfg): array
    {
        $e = self::einstellungen($pdo, $cfg);
        return array('auto' => $e['auto'], 'fenster_utc' => array($e['fenster']['von'], $e['fenster']['bis']));
    }

    /**
     * Neueste Firmware-Version (Weiterleitung von releases/latest des
     * Gateway-Repos), gemerkt in fm_meta. $kopf wie bei Update\\Github::neueste.
     */
    public static function indexAktualisieren(PDO $pdo, array $cfg, int $now, ?callable $kopf = null): ?string
    {
        if (isset($cfg['update']['pruefen']) && $cfg['update']['pruefen'] === false) {
            return null;
        }
        UpdatePlaner::laden($cfg);
        Meta::set($pdo, 'geraete_update_index_zeit', (string)$now);
        $v = Update\Github::neueste(self::repo($cfg), $kopf !== null ? $kopf : array(Update\Quelle::class, 'kopf'));
        if ($v === null) {
            error_log('fm geraete-update: neueste Firmware-Version nicht lesbar');
            return null;
        }
        Meta::set($pdo, 'geraete_update_neueste', $v);
        return $v;
    }

    public static function verfuegbarFuerSite(PDO $pdo, array $site): ?string
    {
        // Gateway: lb_version IST die Firmware-Version. LoxBerry: lb_version ist die
        // des LoxBerry - verglichen wird mit der gemeldeten Plugin-Version.
        $laufend = isset($site['loxberry_version']) ? (string)$site['loxberry_version'] : '';
        if (!isset($site['agent_typ']) || $site['agent_typ'] !== 'esp32') {
            $laufend = isset($site['agent_version']) ? (string)$site['agent_version'] : '';
        }
        if (isset($site['agent_typ']) && $site['agent_typ'] === 'esp32') {
            $neu = Meta::get($pdo, 'geraete_update_neueste');
        } else {
            $neu = isset($site['update_verfuegbar']) && $site['update_verfuegbar'] !== null ? (string)$site['update_verfuegbar'] : null;
        }
        if ($neu === null || !Version::gueltig($neu)) {
            return null;
        }
        return (!Version::gueltig($laufend) || Version::vergleiche($neu, $laufend) > 0) ? $neu : null;
    }
}
