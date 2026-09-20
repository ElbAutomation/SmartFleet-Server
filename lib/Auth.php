<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;
use PDOException;

require_once __DIR__ . '/Rollen.php';
require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/SecurityConfig.php';

final class Auth
{

    const MAX_TRIES = 5;

    const WINDOW = 900;

    const MIN_LEN = 12;

    const REMOTE_SUPPORT_EMAIL = 'RemoteSupport@smartfleetmanager.de';

    const BLIND_HASH = '$argon2id$v=19$m=65536,t=4,p=1$'
        . 'V3B3TkluR0k0cHdzRHFwbw$aDUv4UifYHELONe2k+yW/2bYpBU9aY86qBfSYjLS5IU';

    public static function createUser(
        PDO $pdo,
        string $email,
        string $passwort,
        string $rolle,
        int $now,
        string $name = '',
        array $cfgFallback = array()
    ): array {
        $email = trim($email);
        $name  = trim($name);
        if (mb_strlen($passwort, 'UTF-8') < self::MIN_LEN) {
            return array('ok' => false, 'id' => 0, 'error' => 'passwort_zu_kurz');
        }

        if (!isset(Rollen::RANG[$rolle])) {
            $rolle = 'betrachter';
        }

        $mfaTyp = !empty(SecurityConfig::loadEffective($pdo, $cfgFallback)['zwei_faktor_erzwingen']) ? 'email' : '';

        $hash = password_hash($passwort, PASSWORD_ARGON2ID);
        $st = $pdo->prepare(
            'INSERT INTO fm_puser (email,name,pw_hash,rolle,mfa_typ,state,created_at) '
            . 'VALUES (?,?,?,?,?,\'active\',?)'
        );
        try {
            $st->execute(array($email, $name, $hash, $rolle, $mfaTyp, $now));
        } catch (PDOException $ex) {
            if ($ex->getCode() === '23000') {
                return array('ok' => false, 'id' => 0, 'error' => 'email_vergeben');
            }
            throw $ex;
        }
        return array('ok' => true, 'id' => (int)$pdo->lastInsertId(), 'error' => '');
    }

    public static function erzwingeEmailFuerBestehende(PDO $pdo): int
    {
        $st = $pdo->prepare("UPDATE fm_puser SET mfa_typ = 'email' WHERE mfa_typ = ''");
        $st->execute();
        return $st->rowCount();
    }

    public static function verify(PDO $pdo, string $email, string $passwort, string $herkunft, int $now): array
    {
        $email    = substr(trim($email), 0, 190);
        $herkunft = substr($herkunft, 0, 64);

        $t = self::throttleCheck($pdo, $email, $herkunft, $now);
        if ($t['blocked']) {
            return array('ok' => false, 'user' => array(), 'reason' => 'throttled', 'wait' => $t['wait']);
        }

        $sel = $pdo->prepare('SELECT * FROM fm_puser WHERE email = ?');
        $sel->execute(array($email));
        $user = $sel->fetch();

        if (!$user) {

            password_verify($passwort, self::BLIND_HASH);
            self::recordTry($pdo, $email, $herkunft, $now);
            return array('ok' => false, 'user' => array(), 'reason' => 'bad_credentials', 'wait' => 0);
        }

        if ((isset($user['state']) ? (string)$user['state'] : 'active') !== 'active') {
            password_verify($passwort, $user['pw_hash']);
            self::recordTry($pdo, $email, $herkunft, $now);
            return array('ok' => false, 'user' => array(), 'reason' => 'bad_credentials', 'wait' => 0);
        }

        if (!password_verify($passwort, $user['pw_hash'])) {
            self::recordTry($pdo, $email, $herkunft, $now);
            return array('ok' => false, 'user' => array(), 'reason' => 'bad_credentials', 'wait' => 0);
        }

        self::clearTries($pdo, $email, $herkunft);

        if (password_needs_rehash($user['pw_hash'], PASSWORD_ARGON2ID)) {
            $newHash = password_hash($passwort, PASSWORD_ARGON2ID);
            $pdo->prepare('UPDATE fm_puser SET pw_hash = ? WHERE id = ?')
                ->execute(array($newHash, (int)$user['id']));
            $user['pw_hash'] = $newHash;
        }

        $pdo->prepare('UPDATE fm_puser SET last_login = ? WHERE id = ?')
            ->execute(array($now, (int)$user['id']));
        $user['last_login'] = $now;

        return array('ok' => true, 'user' => self::sanitize($user), 'reason' => '', 'wait' => 0);
    }

    public static function userById(PDO $pdo, int $id): array
    {
        $st = $pdo->prepare('SELECT * FROM fm_puser WHERE id = ?');
        $st->execute(array($id));
        $row = $st->fetch();
        if (!$row) {
            return array();
        }
        return self::sanitize($row);
    }

    public static function updateStammdaten(PDO $pdo, int $id, string $name, string $email): array
    {
        $email = trim($email);
        $name  = trim($name);
        $st = $pdo->prepare('UPDATE fm_puser SET name = ?, email = ? WHERE id = ?');
        try {
            $st->execute(array($name, $email, $id));
        } catch (PDOException $ex) {
            if ($ex->getCode() === '23000') {
                return array('ok' => false, 'error' => 'email_vergeben');
            }
            throw $ex;
        }
        return array('ok' => true, 'error' => '');
    }

    public static function setPassword(PDO $pdo, int $id, string $neu, int $now): bool
    {
        if (mb_strlen($neu, 'UTF-8') < self::MIN_LEN) {
            return false;
        }
        $hash = password_hash($neu, PASSWORD_ARGON2ID);
        $st = $pdo->prepare('UPDATE fm_puser SET pw_hash = ? WHERE id = ?');
        $st->execute(array($hash, $id));
        return $st->rowCount() === 1;
    }

    public static function aktivieren(PDO $pdo, int $id, array $cfgFallback = array()): string
    {
        if (!self::istRemoteSupport(self::emailFuer($pdo, $id))) {
            $pdo->prepare("UPDATE fm_puser SET state = 'active' WHERE id = ?")->execute(array($id));
            return '';
        }
        $passwort = self::zufallsPasswort();
        $hash = password_hash($passwort, PASSWORD_ARGON2ID);
        $pdo->prepare("UPDATE fm_puser SET pw_hash = ?, state = 'active' WHERE id = ?")
            ->execute(array($hash, $id));

        self::syncRemoteSupportMfa($pdo, !empty(SecurityConfig::loadEffective($pdo, $cfgFallback)['email_2fa_erlaubt']));
        return $passwort;
    }

    public static function syncRemoteSupportMfa(PDO $pdo, bool $emailErlaubt): void
    {
        $pdo->prepare('UPDATE fm_puser SET mfa_typ = ? WHERE email = ?')
            ->execute(array($emailErlaubt ? 'email' : '', self::REMOTE_SUPPORT_EMAIL));
    }

    public static function deaktivieren(PDO $pdo, int $id): void
    {
        if (self::istRemoteSupport(self::emailFuer($pdo, $id))) {
            $hash = password_hash(self::zufallsPasswort(), PASSWORD_ARGON2ID);
            $pdo->prepare("UPDATE fm_puser SET pw_hash = ?, state = 'inactive' WHERE id = ?")
                ->execute(array($hash, $id));
        } else {
            $pdo->prepare("UPDATE fm_puser SET state = 'inactive' WHERE id = ?")->execute(array($id));
        }
        Session::endAllFor($pdo, $id);
    }

    public static function remoteSupportAktiv(PDO $pdo): bool
    {
        $st = $pdo->prepare("SELECT state FROM fm_puser WHERE email = ?");
        $st->execute(array(self::REMOTE_SUPPORT_EMAIL));
        $row = $st->fetch();
        return $row !== false && (string)$row['state'] === 'active';
    }

    public static function istRemoteSupport(string $email): bool
    {
        return strcasecmp($email, self::REMOTE_SUPPORT_EMAIL) === 0;
    }

    private static function emailFuer(PDO $pdo, int $id): string
    {
        $st = $pdo->prepare('SELECT email FROM fm_puser WHERE id = ?');
        $st->execute(array($id));
        $row = $st->fetch();
        return $row ? (string)$row['email'] : '';
    }

    public static function loeschen(PDO $pdo, int $id): bool
    {
        Session::endAllFor($pdo, $id);

        $pdo->prepare('DELETE FROM fm_puser_site_rolle WHERE puser_id = ?')->execute(array($id));
        $st = $pdo->prepare('DELETE FROM fm_puser WHERE id = ?');
        $st->execute(array($id));
        return $st->rowCount() === 1;
    }

    private static function zufallsPasswort(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }

    public static function throttleCheck(PDO $pdo, string $email, string $herkunft, int $now): array
    {
        $email    = substr(trim($email), 0, 190);
        $herkunft = substr($herkunft, 0, 64);

        $since = $now - self::WINDOW;
        $st = $pdo->prepare(
            'SELECT COUNT(*) c, MIN(ts) mn FROM fm_login_try '
            . 'WHERE email = ? AND herkunft = ? AND ts > ?'
        );
        $st->execute(array($email, $herkunft, $since));
        $row = $st->fetch();
        $tries = (int)$row['c'];
        if ($tries >= self::MAX_TRIES) {
            $wait = ((int)$row['mn'] + self::WINDOW) - $now;
            if ($wait < 1) {
                $wait = 1;
            }
            return array('blocked' => true, 'wait' => $wait);
        }
        return array('blocked' => false, 'wait' => 0);
    }

    public static function recordTry(PDO $pdo, string $email, string $herkunft, int $now): void
    {
        $email    = substr(trim($email), 0, 190);
        $herkunft = substr($herkunft, 0, 64);
        $st = $pdo->prepare('INSERT INTO fm_login_try (email,herkunft,ts) VALUES (?,?,?)');
        $st->execute(array($email, $herkunft, $now));
    }

    public static function clearTries(PDO $pdo, string $email, string $herkunft): void
    {
        $email    = substr(trim($email), 0, 190);
        $herkunft = substr($herkunft, 0, 64);
        $pdo->prepare('DELETE FROM fm_login_try WHERE email = ? AND herkunft = ?')
            ->execute(array($email, $herkunft));
    }

    public static function pruneTries(PDO $pdo, int $now, int $limit = 500): int
    {
        $st = $pdo->prepare('DELETE FROM fm_login_try WHERE ts < ? LIMIT ' . (int)$limit);
        $st->execute(array($now - (self::WINDOW * 2)));
        return $st->rowCount();
    }

    private static function sanitize(array $row): array
    {
        unset($row['pw_hash'], $row['totp_secret'], $row['recovery']);
        return $row;
    }
}
