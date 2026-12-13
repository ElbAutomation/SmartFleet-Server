<?php
// Woher Updates kommen: die Releases eines GitHub-Repos. Die neueste Version
// verraet die Weiterleitung von releases/latest auf releases/tag/v<x.y.z>,
// das Paket ist das Quellarchiv des Tags, das GitHub zu jedem Release
// bereitstellt. Kein API-Schluessel, keine Abfragegrenze der REST-API.
declare(strict_types=1);

namespace FM\Update;

use FM\Version;

final class Github
{
    const REPO = 'ElbAutomation/SmartFleet-Server';

    /** Das Repo aus config.php ('update' => ['repo' => 'besitzer/name']), sonst die Vorgabe. */
    public static function repo(array $cfg): string
    {
        $r = (isset($cfg['update']['repo']) && is_string($cfg['update']['repo'])) ? $cfg['update']['repo'] : '';
        return preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $r) === 1 && strpos($r, '..') === false ? $r : self::REPO;
    }

    /**
     * Neueste Version oder null. $kopf($url) liefert ['status' => int,
     * 'location' => string] ohne der Weiterleitung zu folgen (Quelle::kopf).
     */
    public static function neueste(string $repo, callable $kopf): ?string
    {
        $r = $kopf('https://github.com/' . $repo . '/releases/latest');
        if (!is_array($r) || !isset($r['status'], $r['location']) || !in_array((int)$r['status'], array(301, 302, 303, 307, 308), true)) {
            return null;
        }
        $vor = 'https://github.com/' . $repo . '/releases/tag/v';
        $loc = (string)$r['location'];
        if (strpos($loc, $vor) !== 0) {
            return null;
        }
        $v = substr($loc, strlen($vor));
        return Version::gueltig($v) ? $v : null;
    }

    public static function paketUrl(string $repo, string $version): string
    {
        return 'https://github.com/' . $repo . '/archive/refs/tags/v' . $version . '.zip';
    }

    public static function releaseUrl(string $repo): string
    {
        return 'https://github.com/' . $repo . '/releases';
    }
}
