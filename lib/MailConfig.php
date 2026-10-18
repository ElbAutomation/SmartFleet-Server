<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

final class MailConfig
{
    const META_KEY = 'mail_cfg';

    const CONFIG_KEY = 'mail';

    private static function vorgabe(): array
    {
        return array(

            'from' => '', 'smtp_host' => '', 'smtp_port' => 587,
            'smtp_user' => '', 'smtp_pass' => '', 'probed_ok' => false,

            'weg' => 'sendmail', 'smtp_verschluesselung' => 'starttls',
        );
    }

    public static function load(PDO $pdo): array
    {
        $vorgabe = self::vorgabe();
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array(self::META_KEY));
        $row = $st->fetch();
        if (!$row) {
            return $vorgabe;
        }
        $daten = json_decode((string)$row['v'], true);
        if (!is_array($daten)) {
            return $vorgabe;
        }
        return array_merge($vorgabe, $daten);
    }

    public static function locked(array $cfgFallback): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfgFallback) && is_array($cfgFallback[self::CONFIG_KEY]);
    }

    public static function loadEffective(PDO $pdo, array $cfgFallback): array
    {
        if (self::locked($cfgFallback)) {
            return array_merge(self::vorgabe(), $cfgFallback[self::CONFIG_KEY]);
        }
        return self::load($pdo);
    }

    public static function persist(PDO $pdo, array $cfg): void
    {
        $pdo->prepare('INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute(array(self::META_KEY, json_encode($cfg)));
    }

    public static function toMailerCfg(array $cfg): array
    {
        $weg = isset($cfg['weg']) ? (string)$cfg['weg'] : '';
        $mailerCfg = array(
            'from' => isset($cfg['from']) ? (string)$cfg['from'] : '',

            'weg'  => ($weg !== '') ? $weg : 'sendmail',
        );
        $host = isset($cfg['smtp_host']) ? (string)$cfg['smtp_host'] : '';
        if ($host !== '') {
            $mailerCfg['smtp'] = array(
                'host' => $host,
                'port' => isset($cfg['smtp_port']) ? (int)$cfg['smtp_port'] : 587,
                'user' => isset($cfg['smtp_user']) ? (string)$cfg['smtp_user'] : '',
                'pass' => isset($cfg['smtp_pass']) ? (string)$cfg['smtp_pass'] : '',
                'from' => $mailerCfg['from'],

                'verschluesselung' => isset($cfg['smtp_verschluesselung'])
                    ? (string)$cfg['smtp_verschluesselung'] : 'starttls',
            );
        }
        return $mailerCfg;
    }

    public static function isConfigured(array $cfg): bool
    {
        $from = isset($cfg['from']) ? (string)$cfg['from'] : '';
        $host = isset($cfg['smtp_host']) ? (string)$cfg['smtp_host'] : '';
        return $from !== '' || $host !== '';
    }

    public static function effective(PDO $pdo, array $cfgFallback): array
    {
        if (self::locked($cfgFallback)) {
            return self::toMailerCfg(array_merge(self::vorgabe(), $cfgFallback[self::CONFIG_KEY]));
        }
        $stored = self::load($pdo);
        if (self::isConfigured($stored)) {
            return self::toMailerCfg($stored);
        }
        return $cfgFallback;
    }

    public static function partnerName(PDO $pdo): string
    {
        $name = $pdo->query('SELECT name FROM fm_partner LIMIT 1')->fetchColumn();
        return $name !== false ? (string)$name : '';
    }
}
