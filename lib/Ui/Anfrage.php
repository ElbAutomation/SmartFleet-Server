<?php
// Gemeinsame HTTP-Verkabelung der JSON-Endpunkte der Partner-UI
// (Serveroptimierung M32): Kopfzeilen, Rumpf, Sitzung, Nutzer, CSRF und
// Antwort. Die Entscheidung selbst bleibt je Endpunkt in FM\Ui\*Api.
//
// Aufruf: POST, Rumpf JSON, Header X-CSRF-Token. Antwort: JSON {ok, code, data}.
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

    /** Sendet die Antwort und beendet den Aufruf. */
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

    /** Antwort einer Entscheidung; leeres data als Objekt, nicht als Liste. */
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

    /**
     * Der dekodierte JSON-Rumpf, null bei zu grossem Rumpf. Ein Byte mehr
     * lesen als das Limit, damit ein zu grosser Rumpf erkannt und nicht
     * stillschweigend gekappt wird.
     *
     * @return mixed
     */
    public static function jsonRumpf(int $max)
    {
        $roh = (string)file_get_contents('php://input', false, null, 0, $max + 1);
        return strlen($roh) > $max ? null : json_decode($roh, true);
    }

    /** Form {site, aktion, daten?} der Endpunkte mit entscheiden(). */
    public static function siteAktion($req): bool
    {
        return is_array($req) && isset($req['site'], $req['aktion'])
            && is_string($req['site']) && is_string($req['aktion'])
            && (!isset($req['daten']) || is_array($req['daten']));
    }

    /**
     * Der angemeldete Nutzer in der Form, die die Entscheider erwarten;
     * leer ohne Sitzung. $sprache: Fehlertexte in der Sprache des Nutzers
     * (Layout::head() tut das auf den Seiten, ein Endpunkt hat kein head()).
     */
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

    /**
     * CSRF nur bei gueltiger Sitzung (403); ohne Sitzung gilt 401 "sitzung".
     * Eine ungueltige Form ohne Sitzung ergibt ebenfalls 401, damit nichts
     * ueber die Form preisgegeben wird, mit Sitzung 400.
     */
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
