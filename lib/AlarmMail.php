<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).







































declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/MailConfig.php';
require_once __DIR__ . '/Alarm.php';

final class AlarmMail
{

    const TEXTE = array(
        'heartbeat'      => 'meldet sich nicht mehr',
        'miniserver'     => 'Miniserver nicht erreichbar',
        'backup_alt'     => 'Backup ist veraltet',
        'backup_fehlt'   => 'kein Backup vorhanden',
        'fehler'         => 'offene Fehlermeldungen',
        'platte_voll'    => 'Dateisystem laeuft voll',
        'zert_laeuft_ab' => 'Zertifikat laeuft ab',
    );































    public static function melden(PDO $pdo, array $changes, array $cfg, int $now, ?callable $sender = null): array
    {
        $leer = array('gesendet' => false, 'gemeldet' => 0, 'fehlercode' => '');

        if (count($changes) === 0) {
            return $leer;
        }






        $adminMail = isset($cfg['admin_mail']) ? trim((string)$cfg['admin_mail']) : '';
        if ($adminMail === '' || filter_var($adminMail, FILTER_VALIDATE_EMAIL) === false) {
            $leer['fehlercode'] = 'kein_admin_mail';
            return $leer;
        }






        $riegel = $pdo->prepare(
            'UPDATE fm_alarm SET gemeldet_at = ? '
            . 'WHERE site_id = ? AND grund = ? AND gemeldet_at IS NULL'
        );

        $zuMelden = array();
        $stumm    = array();
        foreach ($changes as $c) {
            if (!isset($c['site_id'], $c['grund'], $c['art'])) {
                continue;
            }
            $sid = (string)$c['site_id'];

            if ($c['art'] === 'alarm') {
                $riegel->execute(array($now, $sid, (string)$c['grund']));
                if ($riegel->rowCount() !== 1) {
                    continue;
                }
            }







            if (!isset($stumm[$sid])) {
                $stumm[$sid] = Alarm::stummBis($pdo, $sid);
            }
            if ($stumm[$sid] > $now) {
                continue;
            }

            $zuMelden[] = $c;
        }

        if (count($zuMelden) === 0) {
            return $leer;
        }

        $namen = self::namen($pdo, $zuMelden);
        $mailerCfg = MailConfig::effective($pdo, $cfg);
        $versand   = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
        $res = call_user_func(
            $versand, $mailerCfg, $adminMail,
            self::betreff($zuMelden), self::text($zuMelden, $namen, $now)
        );

        $gesendet = !empty($res['ok']);








        return array(
            'gesendet'   => $gesendet,
            'gemeldet'   => count($zuMelden),
            'fehlercode' => $gesendet ? '' : 'versand_fehlgeschlagen',
        );
    }






    private static function namen(PDO $pdo, array $changes): array
    {
        $ids = array();
        foreach ($changes as $c) {
            $ids[(string)$c['site_id']] = true;
        }
        $ids = array_keys($ids);





        $frage = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare('SELECT id, name FROM fm_site WHERE id IN (' . $frage . ')');
        $st->execute($ids);

        $out = array();
        foreach ($st->fetchAll() as $r) {
            $out[(string)$r['id']] = (string)$r['name'];
        }
        return $out;
    }






    private static function betreff(array $changes): string
    {
        $alarme    = 0;
        $erholt    = 0;
        $hatFehler = false;
        foreach ($changes as $c) {
            if ($c['art'] === 'alarm') {
                $alarme++;
                if (isset($c['schwere']) && $c['schwere'] === 'error') {
                    $hatFehler = true;
                }
            } else {
                $erholt++;
            }
        }




        $teile = array();
        if ($alarme > 0) {
            if ($hatFehler) {
                $wort = 'Fehler';
            } else {
                $wort = ($alarme > 1) ? 'Warnungen' : 'Warnung';
            }
            $teile[] = $alarme . ' ' . $wort;
        }
        if ($erholt > 0) {
            $teile[] = $erholt . ' behoben';
        }
        return 'SmartFleet: ' . implode(', ', $teile);
    }







    private static function text(array $changes, array $namen, int $now): string
    {
        $alarme = array();
        $erholt = array();
        foreach ($changes as $c) {
            $sid   = (string)$c['site_id'];
            $name  = isset($namen[$sid]) ? $namen[$sid] : $sid;
            $grund = (string)$c['grund'];
            $klar  = isset(self::TEXTE[$grund]) ? self::TEXTE[$grund] : $grund;

            if ($c['art'] === 'alarm') {
                $schwere = (isset($c['schwere']) && $c['schwere'] === 'error') ? 'FEHLER ' : 'Warnung';
                $alarme[] = '  ' . $schwere . ' ' . $name . ': ' . $klar;
            } else {
                $erholt[] = '  ' . $name . ': ' . $klar;
            }
        }

        $z = array();
        if (count($alarme) > 0) {
            $z[] = 'Neue Meldungen:';
            $z = array_merge($z, $alarme);
            $z[] = '';
        }
        if (count($erholt) > 0) {




            $z[] = 'Wieder in Ordnung:';
            $z = array_merge($z, $erholt);
            $z[] = '';
        }





        $z[] = 'Stand: ' . gmdate('Y-m-d H:i', $now) . ' UTC';
        $z[] = '';
        $z[] = 'Diese Nachricht kommt von Ihrer SmartFleet-Installation.';

        return implode("\n", $z) . "\n";
    }
}
