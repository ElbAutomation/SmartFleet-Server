<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use FM\Auth;
use FM\Lang;
use FM\Rollen;
use PDO;
use stdClass;

final class Anfrage
{
    public static function jsonKopf(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }

    public static function senden(int $status, array $antwort): void
    {
        http_response_code($status);
        $json = json_encode($antwort);
        echo ($json === false) ? '{"ok":false,"code":"ungueltig","data":{}}' : $json;
        exit;
    }

    public static function fehler(int $status, string $code): void
    {
        self::senden($status, array('ok' => false, 'code' => $code, 'data' => new stdClass()));
    }

    public static function antworten(int $status, array $erg): void
    {
        if (empty($erg['data'])) {
            $erg['data'] = new stdClass();
        }
        self::senden($status, $erg);
    }

    public static function nurPost(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            self::fehler(405, 'methode');
        }
    }

    public static function jsonRumpf(int $max)
    {
        $roh = (string)file_get_contents('php://input', false, null, 0, $max + 1);
        return strlen($roh) > $max ? null : json_decode($roh, true);
    }

    public static function siteAktion($req): bool
    {
        return is_array($req) && isset($req['site'], $req['aktion'])
            && is_string($req['site']) && is_string($req['aktion'])
            && (!isset($req['daten']) || is_array($req['daten']));
    }

    public static function wer(PDO $pdo, array $chk, bool $sprache = false): array
    {
        if (empty($chk['ok']) || empty($chk['user_id'])) {
            return array();
        }
        $user = Rollen::klammereNutzer(Auth::userById($pdo, (int)$chk['user_id']), $pdo);
        if (empty($user)) {
            return array();
        }
        if ($sprache && isset($user['sprache']) && is_string($user['sprache']) && $user['sprache'] !== '') {
            Lang::fuerAnfrage($user['sprache']);
        }
        return array(
            'id'          => (int)$user['id'],
            'email'       => (string)$user['email'],
            'rolle'       => isset($user['rolle']) ? (string)$user['rolle'] : '',
            'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global',
        );
    }

    public static function csrfOk(string $sid): bool
    {
        $ist = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string)$_SERVER['HTTP_X_CSRF_TOKEN'] : '';
        return Layout::csrfGleich(Layout::csrfToken($sid), $ist);
    }

    public static function pruefen(array $chk, string $sid, bool $okReq): void
    {
        $sitzung = Layout::sessionOk($chk);
        if ($sitzung && !self::csrfOk($sid)) {
            self::fehler(403, 'csrf');
        }
        if (!$okReq) {
            self::fehler($sitzung ? 400 : 401, $sitzung ? 'ungueltig' : 'sitzung');
        }
    }
}
