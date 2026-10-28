<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/MailConfig.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Ui/MailLayout.php';

final class Mailcode
{

    public static function key(string $sid): string
    {
        return 'mek:' . substr(hash('sha256', $sid), 0, 60);
    }

    public static function senden(PDO $pdo, array $cfg, array $user, string $sid, int $now, ?callable $sender = null): void
    {
        if (empty($user)) {
            return;
        }
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $ziel = (string)$user['email'];

        $wert = json_encode(array(
            'hash'     => hash('sha256', $code),

            'exp'      => $now + 600,
            'versuche' => 0,

            'ziel'     => $ziel,
        ));
        $key = self::key($sid);
        Meta::set($pdo, $key, (string)$wert);

        $effektiv = MailConfig::effective($pdo, $cfg);
        $versand  = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
        $baseUrl  = isset($cfg['base_url']) ? (string)$cfg['base_url'] : '';
        $partner  = MailConfig::partnerName($pdo);

        Lang::mitSprache(Lang::fuerAdresse($pdo, $ziel, Lang::aktuell()),
            function () use ($versand, $effektiv, $ziel, $code, $baseUrl, $partner) {
                $html = Ui\MailLayout::render(
                    Lang::t('login.mail.anmeldecode_titel'),
                    Ui\MailLayout::code($code) . '<p style="margin:18px 0 0;">' . Ui\MailLayout::esc(Lang::t('login.mail.zehn_minuten_gueltig')) . '</p>',
                    $baseUrl,
                    $partner
                );
                call_user_func(
                    $versand,
                    $effektiv,
                    $ziel,
                    Lang::t('login.mail.anmeldecode_betreff'),
                    Lang::t('login.mail.anmeldecode_zeile', $code) . "\n\n" . Lang::t('login.mail.zehn_minuten_gueltig_klartext'),
                    $html
                );
            });
    }

    public static function pruefen(PDO $pdo, string $sid, string $eingabe, int $now): bool
    {
        if (preg_match('/\A[0-9]{6}\z/', $eingabe) !== 1) {
            return false;
        }
        $key = self::key($sid);
        $row = Meta::get($pdo, $key);
        if ($row === null) {
            return false;
        }
        $daten = json_decode((string)$row, true);
        if (!is_array($daten) || !isset($daten['hash'], $daten['exp'], $daten['versuche'])) {
            return false;
        }
        if ((int)$daten['exp'] < $now || (int)$daten['versuche'] >= 3) {
            return false;
        }
        if (hash_equals((string)$daten['hash'], hash('sha256', $eingabe))) {
            Meta::loeschen($pdo, $key);
            return true;
        }
        $daten['versuche'] = (int)$daten['versuche'] + 1;
        $pdo->prepare('UPDATE fm_meta SET v = ? WHERE k = ?')->execute(array(json_encode($daten), $key));
        return false;
    }

    public static function ziel(PDO $pdo, string $sid): string
    {
        $key = self::key($sid);
        $row = Meta::get($pdo, $key);
        if ($row === null) {
            return '';
        }
        $daten = json_decode((string)$row, true);
        return (is_array($daten) && isset($daten['ziel'])) ? (string)$daten['ziel'] : '';
    }
}
