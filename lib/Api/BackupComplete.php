<?php
// POST /api/backup/complete.php - eine Uebertragung abschliessen.
// Nicht /api/v1/backup/complete - Grund siehe Klassenkommentar von Hello.php.
//
// Ruling S2: der Standort wird genau wie in Sync.php ermittelt, ueber den
// Header X-FM-Site.
declare(strict_types=1);

namespace FM\Api;

use FM\Backup;
use FM\BackupStore;
use FM\Request;
use FM\Sig;
use FM\SigException;
use FM\Store;
use FM\Geraet;
use PDO;

require_once __DIR__ . '/../Geraet.php';

final class BackupComplete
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

        if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
            return array('status' => 500, 'data' => array(
                'error' => 'not_configured', 'message' => 'Keine Backup-Ablage konfiguriert.'));
        }
        $bs = new BackupStore($cfg['storage_dir']);

        return Backup::complete($pdo, $bs, $siteId, $in, $now, $store->config($siteId), $cfg);
    }
}
