<?php
// GET /api/hello.php - oeffentlich und unsigniert.
//
// Nicht /api/v1/hello wie in der urspruenglichen Spec (2026-08-23): auf der
// ersten echten Installation scheiterte die saubere Adresse an einer
// Apache/.htaccess-Eigenheit (Require-all-denied prueft nach einem
// Same-Directory-Rewrite offenbar gegen den urspruenglich angefragten
// Namen, nicht gegen das Rewrite-Ziel) - nicht zuverlaessig hosterunabhaengig
// zu loesen, siehe agent/bin/fm_enroll.pl.
//
// Liefert die Kette dieses Servers, damit der Agent den Server pruefen kann,
// BEVOR er beim Enrollment irgendetwas sendet. Ein untergeschobener Server
// scheitert damit, bevor ein Token die Leitung verlaesst.
declare(strict_types=1);

namespace FM\Api;

final class Hello
{
    public static function handle(array $req, array $cfg): array
    {
        if ($req['method'] !== 'GET') {
            return array('status' => 405, 'data' => array('error' => 'method'));
        }
        return array('status' => 200, 'data' => array(
            'v'       => 1,
            'partner' => (string)$cfg['partner_id'],
            'chain'   => (string)$cfg['srv_chain'],
            'time'    => time(),
        ));
    }
}
