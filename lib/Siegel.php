<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use RuntimeException;

final class Siegel
{
    const INFO = 'smartfleet-vault-v1';

    public static $phpseclib = null;

    public static function versiegeln(string $encPubB64u, string $klartext): string
    {
        $pub = B64::decode($encPubB64u);
        if (strlen($pub) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new RuntimeException('siegel: Schluessel ungueltig');
        }
        $eph = sodium_crypto_box_keypair();
        $shared = sodium_crypto_scalarmult(sodium_crypto_box_secretkey($eph), $pub);
        $okm = hash_hkdf('sha256', $shared, 64, self::INFO, '');
        $iv = random_bytes(16);
        $ct = self::aesCtr(substr($okm, 0, 32), $iv, $klartext);
        $kopf = "\x01" . sodium_crypto_box_publickey($eph) . $iv . $ct;
        return B64::encode($kopf . hash_hmac('sha256', $kopf, substr($okm, 32, 32), true));
    }

    public static function verfuegbar(): bool
    {
        return self::opensslTauglich() || self::phpseclibLaden();
    }

    private static function opensslTauglich(): bool
    {
        return function_exists('openssl_encrypt') && function_exists('openssl_get_cipher_methods')
            && in_array('aes-256-ctr', openssl_get_cipher_methods(), true);
    }

    private static function aesCtr(string $k, string $iv, string $klar): string
    {
        $phpseclib = self::$phpseclib !== null ? self::$phpseclib : !self::opensslTauglich();
        if (!$phpseclib) {
            $c = openssl_encrypt($klar, 'aes-256-ctr', $k, OPENSSL_RAW_DATA, $iv);
            if ($c === false) {
                throw new RuntimeException('siegel: openssl');
            }
            return $c;
        }
        if (!self::phpseclibLaden()) {
            throw new RuntimeException('siegel: weder openssl noch phpseclib');
        }
        $aes = new \phpseclib3\Crypt\AES('ctr');
        $aes->setKey($k);
        $aes->setIV($iv);

        $aes->setPreferredEngine('PHP');
        return $aes->encrypt($klar);
    }

    private static function phpseclibLaden(): bool
    {
        require_once __DIR__ . '/Vendor.php';
        return class_exists('\\phpseclib3\\Crypt\\AES');
    }
}
