<?php
// Versiegelt einen kurzen Klartext (den Dateischluessel einer Projektdatei)
// fuer den Passwort-Tresor eines Standorts - Format 1 wie
// vault-krypto.js::versiegeln(), damit der Browser es mit dem
// vorhandenen FMVault.oeffnen() oeffnet (Spec 2026-10-20-projektdatei-
// verschluesselung-design.md, Abschnitt 4.2):
//
//   0x01 | eph_pub (32) | iv (16) | AES-256-CTR (ct) | HMAC-SHA256 (32)
//
// X25519-ECDH mit einem Wegwerf-Schluessel -> HKDF-SHA256 (leeres Salz,
// Info "smartfleet-vault-v1", 64 Byte) -> ek | mk, Encrypt-then-MAC ueber
// Version, eph_pub, iv und ct. Der Server kann damit nur versiegeln, nie
// oeffnen: einen privaten Tresorschluessel hat er nicht.
//
// AES-CTR gibt es in sodium nicht. Ist das Modul openssl geladen, rechnet
// es openssl; sonst die mitgelieferte, gepflegte Bibliothek phpseclib
// (server/vendor, siehe VERSIONEN.md) - keine eigene AES-Umsetzung.
declare(strict_types=1);

namespace FM;

use RuntimeException;

final class Siegel
{
    const INFO = 'smartfleet-vault-v1';

    /** Test-Haken: true erzwingt den phpseclib-Weg, false den openssl-Weg, null waehlt selbst. */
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

    /** Ob versiegelt werden kann: openssl mit aes-256-ctr oder die mitgelieferte Bibliothek. */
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
        // Reines PHP, auch wenn openssl vorhanden waere - sonst prueft der
        // Test des Rueckfalls in Wahrheit wieder openssl.
        $aes->setPreferredEngine('PHP');
        return $aes->encrypt($klar);
    }

    private static function phpseclibLaden(): bool
    {
        require_once __DIR__ . '/Vendor.php';
        return class_exists('\\phpseclib3\\Crypt\\AES');
    }
}
