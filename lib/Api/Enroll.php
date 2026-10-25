<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Api;

require_once __DIR__ . '/../AlarmStandard.php';
require_once __DIR__ . '/../Geraet.php';
require_once __DIR__ . '/../Nummern.php';

use FM\B64;
use FM\Cert;
use FM\Ed;
use FM\Events;
use FM\Request;
use FM\Store;
use FM\StoreException;
use PDO;
use Throwable;

final class Enroll
{

    const GERAETE_SPERRE_S = 3;

    public static function handle(array $req, array $cfg, PDO $pdo): array
    {
        if ($req['method'] !== 'POST') {
            return array('status' => 405, 'data' => array('error' => 'method'));
        }
        if (Request::tooLarge($req)) {
            return array('status' => 413, 'data' => array('error' => 'too_large'));
        }

        $in = json_decode((string)$req['body'], true);
        if (!is_array($in)) {
            return array('status' => 400, 'data' => array('error' => 'bad_json'));
        }
        foreach (array('v', 'token', 'pub', 'name', 'ts', 'selfsig') as $f) {
            if (!isset($in[$f])) {
                return array('status' => 400, 'data' => array('error' => 'missing_field'));
            }
        }

        foreach (array('token', 'pub', 'name', 'selfsig') as $f) {
            if (!is_string($in[$f])) {
                return array('status' => 400, 'data' => array('error' => 'bad_encoding'));
            }
        }
        foreach (array('v', 'ts') as $f) {
            if (!is_int($in[$f]) && !is_float($in[$f])) {
                return array('status' => 400, 'data' => array('error' => 'bad_encoding'));
            }
        }
        if ((int)$in['v'] !== 1) {
            return array('status' => 400, 'data' => array('error' => 'bad_version'));
        }

        try {
            $pub = B64::decode((string)$in['pub']);
            $sig = B64::decode((string)$in['selfsig']);
        } catch (Throwable $e) {
            return array('status' => 400, 'data' => array('error' => 'bad_encoding'));
        }
        if (strlen($pub) !== 32) {
            return array('status' => 400, 'data' => array('error' => 'bad_pubkey'));
        }
        $selfMsg = "enroll\n" . $in['token'] . "\n" . $in['pub'] . "\n" . (int)$in['ts'];
        if (!Ed::verify($pub, $selfMsg, $sig)) {

            return array('status' => 403, 'data' => array('error' => 'enroll_denied'));
        }

        $now   = time();
        $store = new Store($pdo);

        $tok = $store->peekToken((string)$in['token']);
        $modus = ($tok !== null && isset($tok['modus']) && is_string($tok['modus'])) ? $tok['modus'] : '';
        if ($modus === 'hinzufuegen' || $modus === 'ersetzen') {
            return self::geraetKoppeln($in, $cfg, $pdo, $store, $pub, $tok, $now);
        }

        $vorabName = $store->peekTokenSiteName((string)$in['token']);
        $brauchtNeuenStandort = true;
        $vorabSiteId = null;
        if ($vorabName !== null) {
            $vorabName = mb_substr(trim($vorabName), 0, 190);
            if ($vorabName !== '') {
                $vorabSiteId = $store->siteIdByName($vorabName);
                if ($vorabSiteId !== null) {
                    $brauchtNeuenStandort = false;
                }
            }
        }

        if (!$brauchtNeuenStandort && $vorabSiteId !== null) {
            $vorabSite = $store->siteById($vorabSiteId);
            if (count($vorabSite) > 0 && $vorabSite['state'] !== 'active') {
                return array('status' => 403, 'data' => array('error' => 'standort_deaktiviert'));
            }

            if (count($store->geraete($vorabSiteId)) > 1) {
                return array('status' => 403, 'data' => array('error' => 'mehrere_gateways'));
            }
        }

        if ($brauchtNeuenStandort) {
            $lizenzFehler = self::pruefeLizenz($cfg, $pdo, $now);
            if ($lizenzFehler !== '') {
                return array('status' => 403, 'data' => array('error' => $lizenzFehler));
            }
        }

        try {
            $caExp = (int)Cert::decode(self::resolveCaCert($cfg))['exp'];
        } catch (Throwable $e) {
            return array('status' => 403, 'data' => array('error' => 'lizenz_unlesbar'));
        }

        try {
            $tokenRow = $store->takeToken((string)$in['token'], $now);
        } catch (StoreException $e) {
            return array('status' => 403, 'data' => array('error' => 'enroll_denied'));
        }

        $name = mb_substr(trim((string)$tokenRow['site_name']), 0, 190);
        $existingSiteId = $name !== '' ? $store->siteIdByName($name) : null;
        if ($name === '') {
            $name = mb_substr(trim((string)$in['name']), 0, 190);
        }

        $vorgabe = isset($tokenRow['site_id']) && is_string($tokenRow['site_id'])
            && preg_match('/\Asite:[0-9a-f]{16}\z/', $tokenRow['site_id']) === 1
            && empty($store->siteById($tokenRow['site_id'])) ? $tokenRow['site_id'] : null;
        $siteId = $existingSiteId !== null ? $existingSiteId : ($vorgabe !== null ? $vorgabe : $store->newSiteId());
        if ($name === '') {
            $name = $siteId;
        }

        $deviceId = $siteId;
        if ($existingSiteId !== null) {
            $primaer = $store->primaerGeraet($siteId);
            if ($primaer !== null) {
                $deviceId = (string)$primaer['id'];
            }
        }

        $caKp   = Ed::seedKeypair(B64::decode((string)$cfg['ca_seed']));
        $caCert = self::resolveCaCert($cfg);

        $cert = Cert::encode(array(
            'v'   => 1,
            'typ' => 'site',
            'sub' => $deviceId,
            'pub' => (string)$in['pub'],
            'iss' => (string)$cfg['partner_id'],
            'nbf' => $now - 300,
            'exp' => $caExp,
        ), $caKp[1]);
        $chain = $cert . '~' . $caCert;

        if ($existingSiteId !== null) {
            $store->rebindSite($siteId, $pub, $chain);

            Events::note($pdo, $siteId, 'warn', 'enroll_rebind',
                'Standort erneut gekoppelt (Ersatzcode) - das vorherige Gerät kann sich mit seinem alten Schlüssel nicht mehr anmelden.',
                $now, 0, 'standort_neu_gekoppelt');
        } else {
            $store->createSite($siteId, $name, $pub, $chain, $now);

            try {
                \FM\AlarmStandard::anwenden($pdo, $siteId, array('standort', 'alle', 'lb'), null, $now, null, null, $cfg);
            } catch (Throwable $e) {
                error_log('fm enroll: Standardregeln fehlgeschlagen: ' . $e->getMessage());
            }
        }
        $store->bindTokenToSite((string)$in['token'], $siteId);

        $agentTyp = (isset($in['agent']) && is_array($in['agent']) && isset($in['agent']['typ'])
            && $in['agent']['typ'] === 'esp32') ? 'esp32' : 'loxberry';
        $store->setAgentTyp($deviceId, $agentTyp);

        $partnerName = (string)$pdo->query('SELECT name FROM fm_partner LIMIT 1')->fetchColumn();

        return array('status' => 200, 'data' => array(
            'status'      => 'issued',
            'site'        => $deviceId,

            'name'        => $name,
            'partner_name' => $partnerName,
            'chain'       => $chain,
            'server_time' => $now,
        ));
    }

    public static function geraeteSperre(string $siteId): string
    {
        return 'fm_geraete_' . substr(hash('sha256', $siteId), 0, 40);
    }

    private static function geraetKoppeln(array $in, array $cfg, PDO $pdo, Store $store, string $pub, array $tok, int $now): array
    {
        if ($tok['modus'] !== 'hinzufuegen') {
            return self::geraetKoppelnKern($in, $cfg, $pdo, $store, $pub, $tok, $now);
        }
        $sperre = self::geraeteSperre(isset($tok['ziel_site']) ? (string)$tok['ziel_site'] : '');
        $st = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $st->execute(array($sperre, self::GERAETE_SPERRE_S));
        if ((int)$st->fetchColumn() !== 1) {
            return array('status' => 503, 'data' => array('error' => 'beschaeftigt'));
        }
        try {
            return self::geraetKoppelnKern($in, $cfg, $pdo, $store, $pub, $tok, $now);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(array($sperre));
        }
    }

    private static function geraetKoppelnKern(array $in, array $cfg, PDO $pdo, Store $store, string $pub, array $tok, int $now): array
    {
        $hinzu = $tok['modus'] === 'hinzufuegen';
        $deviceId = null;
        if ($hinzu) {
            $siteId = isset($tok['ziel_site']) ? (string)$tok['ziel_site'] : '';
        } else {
            $alt = $store->deviceById(isset($tok['ziel_geraet']) ? (string)$tok['ziel_geraet'] : '');
            if (count($alt) === 0) {
                return array('status' => 403, 'data' => array('error' => 'ziel_unbekannt'));
            }
            $siteId = (string)$alt['site_id'];
            $deviceId = (string)$alt['id'];
        }
        $site = $siteId !== '' ? $store->siteById($siteId) : array();
        if (count($site) === 0) {
            return array('status' => 403, 'data' => array('error' => 'ziel_unbekannt'));
        }
        if ($site['state'] !== 'active') {
            return array('status' => 403, 'data' => array('error' => 'standort_deaktiviert'));
        }
        try {
            $caCert = self::resolveCaCert($cfg);
            $ca = Cert::decode($caCert);
        } catch (Throwable $e) {
            return array('status' => 403, 'data' => array('error' => 'lizenz_unlesbar'));
        }
        if ($hinzu) {
            if ($now < (int)$ca['nbf'] || $now > (int)$ca['exp']) {
                return array('status' => 403, 'data' => array('error' => 'lizenz_abgelaufen'));
            }
            $tier = (isset($ca['tier']) && is_string($ca['tier'])) ? $ca['tier'] : '';
            $max = \FM\Geraet::maxGeraete($tier);
            if ($max > 0 && count($store->geraete($siteId)) >= $max) {
                return array('status' => 403, 'data' => array('error' => 'geraetegrenze_erreicht'));
            }
        }

        try {
            $store->takeToken((string)$in['token'], $now);
        } catch (StoreException $e) {
            return array('status' => 403, 'data' => array('error' => 'enroll_denied'));
        }

        if ($deviceId === null) {
            $deviceId = $store->newSiteId();
        }
        $caKp = Ed::seedKeypair(B64::decode((string)$cfg['ca_seed']));
        $chain = Cert::encode(array(
            'v'   => 1,
            'typ' => 'site',
            'sub' => $deviceId,
            'pub' => (string)$in['pub'],
            'iss' => (string)$cfg['partner_id'],
            'nbf' => $now - 300,
            'exp' => (int)$ca['exp'],
        ), $caKp[1]) . '~' . $caCert;

        $agentTyp = (isset($in['agent']) && is_array($in['agent']) && isset($in['agent']['typ'])
            && $in['agent']['typ'] === 'esp32') ? 'esp32' : 'loxberry';
        if ($hinzu) {
            $store->createDevice($deviceId, $siteId, $pub, $chain, $agentTyp, $now);
            \FM\Nummern::geraetAnlegen($pdo, $siteId, $deviceId);
            Events::note($pdo, $siteId, 'info', 'geraet_hinzugefuegt',
                'Ein weiteres Gateway wurde an diesem Standort gekoppelt.', $now, 0, 'geraet_hinzugefuegt');
        } else {
            $store->rebindDevice($deviceId, $pub, $chain);
            $store->setAgentTyp($deviceId, $agentTyp);
            Events::note($pdo, $siteId, 'warn', 'enroll_rebind',
                'Gateway erneut gekoppelt (Ersatzcode) - das vorherige Gateway kann sich mit seinem alten Schlüssel nicht mehr anmelden.',
                $now, 0, 'gateway_neu_gekoppelt');
        }
        $store->bindTokenToSite((string)$in['token'], $siteId);
        $partnerName = (string)$pdo->query('SELECT name FROM fm_partner LIMIT 1')->fetchColumn();

        return array('status' => 200, 'data' => array(
            'status'       => 'issued',
            'site'         => $deviceId,
            'name'         => (string)$site['name'],
            'partner_name' => $partnerName,
            'chain'        => $chain,
            'server_time'  => $now,
        ));
    }

    public static function caCertFromChain(string $srvChain): string
    {
        $parts = explode('~', $srvChain);
        return isset($parts[1]) ? $parts[1] : '';
    }

    private static function resolveCaCert(array $cfg): string
    {
        return isset($cfg['ca_cert']) && $cfg['ca_cert'] !== ''
            ? (string)$cfg['ca_cert']
            : self::caCertFromChain((string)$cfg['srv_chain']);
    }

    public static function pruefeLizenz(array $cfg, PDO $pdo, int $now): string
    {
        $caCert = self::resolveCaCert($cfg);

        try {
            $payload = Cert::decode($caCert);
        } catch (Throwable $e) {
            return 'lizenz_unlesbar';
        }

        if ($now < (int)$payload['nbf'] || $now > (int)$payload['exp']) {
            return 'lizenz_abgelaufen';
        }

        if (isset($payload['max_standorte'])) {
            $anzahl = (int)$pdo->query('SELECT COUNT(*) FROM fm_site')->fetchColumn();
            if ($anzahl >= (int)$payload['max_standorte']) {
                return 'standortgrenze_erreicht';
            }
        }

        return '';
    }
}
