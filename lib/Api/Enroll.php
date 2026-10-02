<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Api;

require_once __DIR__ . '/../AlarmStandard.php';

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
        $siteId = $existingSiteId !== null ? $existingSiteId : $store->newSiteId();
        if ($name === '') {
            $name = $siteId;
        }

        $caKp   = Ed::seedKeypair(B64::decode((string)$cfg['ca_seed']));
        $caCert = self::resolveCaCert($cfg);

        $cert = Cert::encode(array(
            'v'   => 1,
            'typ' => 'site',
            'sub' => $siteId,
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
                $now);
        } else {
            $store->createSite($siteId, $name, $pub, $chain, $now);

            try {
                \FM\AlarmStandard::anwenden($pdo, $siteId, array('standort', 'alle', 'lb'), null, $now, null, null, $cfg);
            } catch (Throwable $e) {
                error_log('fm enroll: Standardregeln fehlgeschlagen: ' . $e->getMessage());
            }
        }
        $store->bindTokenToSite((string)$in['token'], $siteId);

        $partnerName = (string)$pdo->query('SELECT name FROM fm_partner LIMIT 1')->fetchColumn();

        return array('status' => 200, 'data' => array(
            'status'      => 'issued',
            'site'        => $siteId,

            'name'        => $name,
            'partner_name' => $partnerName,
            'chain'       => $chain,
            'server_time' => $now,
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
