<?php
// Request-Signatur auf Anwendungsebene.
//
// mTLS scheidet aus: auf Shared Hosting lassen sich keine Client-Zertifikate
// konfigurieren. Also signiert der Agent jeden Request selbst.
//
// Signiert werden genau fuenf Felder, durch \n getrennt:
//   METHODE \n PFAD \n ZEIT \n NONCE \n sha256hex(rumpf)
declare(strict_types=1);

namespace FM;

use Exception;

class SigException extends Exception
{
}

final class Sig
{
    const WINDOW    = 300;   // Sekunden in beide Richtungen
    const NONCE_LEN = 22;    // 16 Byte base64url ohne Fuellzeichen

    public static function signingString(string $method, string $path, int $time, string $nonce, string $body): string
    {
        return $method . "\n" . $path . "\n" . $time . "\n" . $nonce . "\n" . hash('sha256', $body);
    }

    /**
     * Prueft einen eingehenden Request in der vorgeschriebenen Reihenfolge:
     * Zeitfenster, dann Nonce, dann Signatur.
     *
     * Die Reihenfolge ist kein Geschmack: die beiden billigen Pruefungen
     * kommen zuerst, damit ein Fluten mit Muellrequests keine Signaturpruefung
     * und keinen Datenbankschreibzugriff ausloest. Der Rumpf wird hier NICHT
     * geparst - das darf erst der Aufrufer, nachdem diese Methode
     * durchgelaufen ist.
     *
     * @param array $req  method, path, time, nonce, sig, body
     * @param array $opts now, window, nonce_seen (callable(string): bool)
     * @throws SigException
     */
    public static function checkRequest(array $req, string $pub32, array $opts): void
    {
        foreach (array('method', 'path', 'time', 'nonce', 'sig', 'body') as $f) {
            if (!array_key_exists($f, $req)) {
                throw new SigException('Feld fehlt: ' . $f);
            }
        }
        $now    = isset($opts['now']) ? (int)$opts['now'] : time();
        $window = isset($opts['window']) ? (int)$opts['window'] : self::WINDOW;

        // 1. Zeitfenster
        $t = (int)$req['time'];
        if ($t <= 0 || abs($now - $t) > $window) {
            throw new SigException('ausserhalb des Zeitfensters');
        }

        // 2. Nonce - erst Form, dann ob schon gesehen. Eine Nonce falscher
        //    Laenge darf gar nicht erst in die Tabelle gelangen.
        $nonce = (string)$req['nonce'];
        if (strlen($nonce) !== self::NONCE_LEN || preg_match('/[^A-Za-z0-9_-]/', $nonce)) {
            throw new SigException('Nonce hat die falsche Form');
        }
        if (isset($opts['nonce_seen']) && call_user_func($opts['nonce_seen'], $nonce)) {
            throw new SigException('Nonce wurde schon benutzt');
        }

        // 3. Signatur
        try {
            $sig = B64::decode((string)$req['sig']);
        } catch (\Throwable $e) {
            throw new SigException('Signatur ist nicht dekodierbar');
        }
        $expect = self::signingString(
            (string)$req['method'], (string)$req['path'], $t, $nonce, (string)$req['body']
        );
        if (!Ed::verify($pub32, $expect, $sig)) {
            throw new SigException('Signatur stimmt nicht');
        }
    }

    public static function signResponse(string $body, string $secret64): string
    {
        return B64::encode(Ed::sign($secret64, $body));
    }
}
