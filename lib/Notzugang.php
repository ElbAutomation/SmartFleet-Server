<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;
use PDOException;

require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/MailConfig.php';
require_once __DIR__ . '/Audit.php';
require_once __DIR__ . '/Ui/MailLayout.php';

final class Notzugang
{

    const GUELTIGKEIT = 86400;

    const MAIL_RATE = 3600;

    const META_MAIL_LAST = 'notzugang_mail_last';

    public static function aktiv(PDO $pdo, int $now, array $cfg = array()): bool
    {
        if (array_key_exists('notzugang', $cfg) && $cfg['notzugang'] === false) {
            return false;
        }
        return self::aktiveZeile($pdo, $now) !== null;
    }

    public static function ausloesen(PDO $pdo, array $cfg, int $now, ?callable $sender = null): array
    {
        $leer = array('url' => '', 'expires' => 0, 'gesendet' => false, 'fehlercode' => '');

        $adminMail = isset($cfg['admin_mail']) ? trim((string)$cfg['admin_mail']) : '';
        if ($adminMail === '' || filter_var($adminMail, FILTER_VALIDATE_EMAIL) === false) {
            $leer['fehlercode'] = 'kein_admin_mail';
            return $leer;
        }

        $baseUrl = isset($cfg['base_url']) ? rtrim((string)$cfg['base_url'], '/') : '';
        if ($baseUrl === '') {
            $leer['fehlercode'] = 'keine_base_url';
            return $leer;
        }

        $aktive = self::aktiveZeile($pdo, $now);
        if ($aktive !== null) {

            $leer['expires'] = (int)$aktive['expires_at'];
            return $leer;
        }

        if ($now - self::letzterMailVersuch($pdo) < self::MAIL_RATE) {
            return $leer;
        }

        $key     = bin2hex(random_bytes(32));
        $hash    = hash('sha256', $key);
        $expires = $now + self::GUELTIGKEIT;

        $pdo->prepare('UPDATE fm_notzugang SET aktiv_marker = NULL WHERE aktiv_marker = 1 AND expires_at <= ?')
            ->execute(array($now));

        try {
            $pdo->prepare(
                'INSERT INTO fm_notzugang (key_hash,created_at,expires_at,mail_last,used_at,ended_by,aktiv_marker) '
                . 'VALUES (?,?,?,?,NULL,NULL,1)'
            )->execute(array($hash, $now, $expires, $now));
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            return $leer;
        }
        $id = (int)$pdo->lastInsertId();

        self::mailVersuchMerken($pdo, $now);

        Audit::log($pdo, array(), 'notzugang_ausloesen', '', '', $now);

        $url = $baseUrl . '/ui/notzugang.php?k=' . $key;
        $text = 'Die Anmeldung an SmartFleet ist derzeit nur ueber den folgenden Notzugang erreichbar:'
            . "\n\n" . $url . "\n\n"
            . 'Der Link ist 24 Stunden gueltig. Passwort und zweiter Faktor werden weiterhin verlangt - '
            . 'die URL ersetzt die Anmeldung nicht, sie macht sie nur wieder erreichbar.';
        $html = \FM\Ui\MailLayout::render(
            'Notzugang aktiviert',
            '<p style="margin:0;">Die Anmeldung an SmartFleet ist derzeit nur über den folgenden '
                . 'Notzugang erreichbar:</p>'
                . \FM\Ui\MailLayout::button('Zum Notzugang', $url)
                . '<p style="margin:22px 0 0;">Der Link ist 24 Stunden gültig. Passwort und zweiter '
                . 'Faktor werden weiterhin verlangt – die URL ersetzt die Anmeldung nicht, sie macht '
                . 'sie nur wieder erreichbar.</p>',
            $baseUrl,
            MailConfig::partnerName($pdo)
        );

        $mailerCfg = MailConfig::effective($pdo, $cfg);
        $versand   = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
        $res       = call_user_func($versand, $mailerCfg, $adminMail, 'SmartFleet: Notzugang', $text, $html);
        $gesendet  = !empty($res['ok']);

        Audit::log($pdo, array(), 'notzugang_mail', '', $gesendet ? 'ok' : 'fehler', $now);

        if (!$gesendet) {

            $pdo->prepare('DELETE FROM fm_notzugang WHERE id = ?')->execute(array($id));
            $leer['fehlercode'] = 'versand_fehlgeschlagen';
            return $leer;
        }

        return array('url' => $url, 'expires' => $expires, 'gesendet' => true, 'fehlercode' => '');
    }

    public static function pruefen(PDO $pdo, string $key, int $now): bool
    {
        if ($key === '') {
            return false;
        }
        $row = self::aktiveZeile($pdo, $now);
        if ($row === null) {
            return false;
        }
        $ok = hash_equals((string)$row['key_hash'], hash('sha256', $key));
        if ($ok && $row['used_at'] === null) {

            $pdo->prepare('UPDATE fm_notzugang SET used_at = ? WHERE id = ? AND used_at IS NULL')
                ->execute(array($now, (int)$row['id']));
        }
        return $ok;
    }

    public static function beenden(PDO $pdo, int $userId, int $now): void
    {
        $pdo->prepare('UPDATE fm_notzugang SET ended_by = ?, aktiv_marker = NULL WHERE ended_by IS NULL AND expires_at > ?')
            ->execute(array($userId, $now));
    }

    private static function aktiveZeile(PDO $pdo, int $now): ?array
    {
        $st = $pdo->prepare(
            'SELECT * FROM fm_notzugang WHERE ended_by IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1'
        );
        $st->execute(array($now));
        $row = $st->fetch();
        return $row ? $row : null;
    }

    private static function letzterMailVersuch(PDO $pdo): int
    {
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array(self::META_MAIL_LAST));
        $row = $st->fetch();
        return $row ? (int)$row['v'] : 0;
    }

    private static function mailVersuchMerken(PDO $pdo, int $now): void
    {
        $pdo->prepare('INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute(array(self::META_MAIL_LAST, (string)$now));
    }
}
