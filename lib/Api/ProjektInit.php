<?php
// POST /api/projekt/init.php - einen neuen Programmstand ankuendigen oder
// wiederaufnehmen. Strukturgleich zu Api\BackupInit, siehe dort fuer die
// Begruendung von Ruling S2 (Standort ueber den Header X-FM-Site).
declare(strict_types=1);

namespace FM\Api;

use FM\Projekt;
use FM\BackupStore;
use FM\Request;
use FM\Sig;
use FM\SigException;
use FM\Store;
use FM\Geraet;
use FM\Uebersetzung;
use PDO;

require_once __DIR__ . '/../Geraet.php';
require_once __DIR__ . '/../Uebersetzung.php';

final class ProjektInit
{
    public static function handle(array $req, array $cfg, PDO $pdo): array
    {
        if ($req['method'] !== 'POST') {
            return array('status' => 405, 'data' => array('error' => 'method'));
        }
        if (Request::tooLarge($req)) {
            return array('status' => 413, 'data' => array('error' => 'too_large'));
        }

        $now    = time();
        $store  = new Store($pdo);

        $deny = array('status' => 401, 'data' => array('error' => 'unauthorized'));

        $geraet = Geraet::authentisieren($req, $store, $now);
        if ($geraet === null) {
            return $deny;
        }
        $siteId = (string)$geraet['site_id'];

        $in = json_decode((string)$req['body'], true);
        if (!is_array($in)) {
            return array('status' => 400, 'data' => array('error' => 'bad_json'));
        }
        // Lokale Nummer -> standortweite msno; ein Miniserver, den ein anderes
        // Geraet uebertraegt, wird abgewiesen (Spec 2026-10-06-mehrere-geraete, 5.3).
        if (isset($in['msno']) && is_numeric($in['msno']) && (int)$in['msno'] >= 0) {
            $x = Uebersetzung::msnoEingang($pdo, $geraet, (int)$in['msno'], $now);
            if ($x === null) {
                return array('status' => 409, 'data' => array('error' => 'ms_konflikt',
                    'message' => 'Dieser Miniserver wird von einem anderen Gateway übertragen.'));
            }
            $in['msno'] = $x;
        }

        if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
            return array('status' => 500, 'data' => array(
                'error' => 'not_configured', 'message' => 'Keine Ablage konfiguriert.'));
        }
        $bs = new BackupStore($cfg['storage_dir']);
        $bs->ensure();

        return Projekt::init($pdo, $bs, $siteId, $in, $now, $store->config($siteId), $cfg);
    }
}
