<?php
// Ed25519 ueber ext/sodium.
//
// sodium steckt seit PHP 7.2 fest im Kern und ist damit die verlaesslichste
// Krypto-Grundlage auf fremdem Webhosting - verlaesslicher als ext/openssl,
// dessen Verhalten sich ueber PHP-Versionen unterscheidet, und ohne jede
// ASN.1-Verarbeitung.
//
// Der Algorithmus steht hier hart im Code. Er wird NIEMALS aus einem Token
// oder einer Nachricht gelesen - das war die alg:none-Luecke von JWT.
declare(strict_types=1);

namespace FM;

use InvalidArgumentException;
use Throwable;

final class Ed
{
    const PUB_LEN = 32;
    const SIG_LEN = 64;
    const SEED_LEN = 32;

    /** @return array [pub32, secret64] */
    public static function keypair(): array
    {
        $kp = sodium_crypto_sign_keypair();
        return array(sodium_crypto_sign_publickey($kp), sodium_crypto_sign_secretkey($kp));
    }

    /**
     * Leitet aus einem 32-Byte-Seed dasselbe Schluesselpaar ab, das openssl
     * aus der zugehoerigen PEM-Datei erzeugt. Damit braucht der Server nie
     * openssl und haelt nur den Seed in seiner Konfiguration.
     *
     * @return array [pub32, secret64]
     */
    public static function seedKeypair(string $seed32): array
    {
        if (strlen($seed32) !== self::SEED_LEN) {
            throw new InvalidArgumentException('Ed25519: Seed muss 32 Byte haben');
        }
        $kp = sodium_crypto_sign_seed_keypair($seed32);
        return array(sodium_crypto_sign_publickey($kp), sodium_crypto_sign_secretkey($kp));
    }

    public static function sign(string $secret64, string $msg): string
    {
        if (strlen($secret64) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('Ed25519: falsche Laenge des privaten Schluessels');
        }
        return sodium_crypto_sign_detached($msg, $secret64);
    }

    /**
     * Prueft eine losgeloeste Signatur.
     *
     * Gibt bei jeder Unstimmigkeit false zurueck statt zu werfen: ein
     * abgelehnter Request ist der Normalfall, kein Ausnahmezustand. Bei
     * falschen Laengen wuerde sodium sonst eine Exception werfen und der
     * Endpunkt mit 500 statt mit 401 antworten - was einem Angreifer
     * verriete, wo genau er danebengelegen hat.
     */
    public static function verify(string $pub32, string $msg, string $sig64): bool
    {
        if (strlen($pub32) !== self::PUB_LEN || strlen($sig64) !== self::SIG_LEN) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($sig64, $msg, $pub32);
        } catch (Throwable $e) {
            return false;
        }
    }
}
