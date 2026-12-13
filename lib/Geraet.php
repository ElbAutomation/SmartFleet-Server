<?php
declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Sig.php';
require_once __DIR__ . '/Request.php';

/**
 * Ein Geraet (LoxBerry mit Plugin oder SmartFleet-Gateway) an einem Standort -
 * Spec 2026-10-06-mehrere-geraete. Die Kennung im Header X-FM-Site ist
 * fm_device.id; der Standort steht in fm_device.site_id. Das erste Geraet
 * eines Standorts traegt dieselbe Kennung wie der Standort.
 */
final class Geraet
{
    /**
     * Prueft Absender und Signatur einer Agent-Anfrage. null heisst
     * "abweisen" - der Aufrufer antwortet einheitlich mit 401, damit ein
     * Aufrufer nicht erfaehrt, ob Geraet, Standort oder Signatur nicht passte.
     */
    public static function authentisieren(array $req, Store $store, int $now): ?array
    {
        $id = Request::header($req, 'X-FM-Site');
        if ($id === '') {
            return null;
        }
        $g = $store->deviceById($id);
        if (count($g) === 0 || $g['state'] !== 'active') {
            return null;
        }
        if ($store->siteState((string)$g['site_id']) !== 'active') {
            return null;
        }
        $pub = (string)$g['pub'];
        if (strlen($pub) !== 32) {
            return null;
        }
        try {
            Sig::checkRequest(
                array(
                    'method' => $req['method'],
                    'path'   => $req['path'],
                    'time'   => (int)Request::header($req, 'X-FM-Time'),
                    'nonce'  => Request::header($req, 'X-FM-Nonce'),
                    'sig'    => Request::header($req, 'X-FM-Sig'),
                    'body'   => (string)$req['body'],
                ),
                $pub,
                array(
                    'now' => $now,
                    // Pruefen und Eintragen in einem Schritt. fm_nonce.site_id
                    // traegt seit 063 die Geraetekennung - fuer das erste Geraet
                    // eines Standorts derselbe Wert wie bisher.
                    'nonce_seen' => function ($n) use ($store, $id, $now) {
                        return !$store->nonceInsert($id, $n, $now);
                    },
                )
            );
        } catch (SigException $e) {
            return null;
        }
        return $g;
    }
}
