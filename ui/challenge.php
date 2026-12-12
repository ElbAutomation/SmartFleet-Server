<?php
// Challenge-Endpunkt fuers Tunnel-Oeffnen/-Schliessen (Spec 4.3, Schritt 1
// vom Browser aus gesehen): liefert eine frische, einmal gueltige Nonce fuer
// einen Standort, BEVOR der Browser das Tunnel-Passwort abfragt
// (fm-tunnel.js::oeffnen()) bzw. tunnel_close abschickt. Ohne diesen
// Endpunkt haette der Browser keine Nonce, die er ins HMAC mischen koennte -
// und FM\Challenge::einloesen() in action.php haette nichts zu pruefen.
//
// Gebaut nach dem Muster von download.php: Entscheidung in einer
// reinen Funktion ohne header()/exit, Sitzung zuerst, Rolle geprueft, JSON
// zurueck.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG: kein Autoloader - jede hier benutzte Klasse wird explizit geladen
// (siehe download.php: in Subsystem 3 sind daran zwei Fatal Errors
// entstanden, die kein Test fand, weil die Testlaeufer ohnehin alles laden).
// B64 MUSS mit: Challenge::erzeugen() bildet die Nonce ueber B64::encode()
// (Challenge.php:31). Ohne den Eintrag laedt dieses Skript zwar fehlerfrei,
// stirbt aber beim ERSTEN echten Aufruf mit "Class 'FM\B64' not found" - und
// kein Unit-Test bemerkt es, weil tests/php/run.php ohnehin alles laedt.
// In einem eigenen PHP-Prozess auf der Box nachgestellt, genau wie die zwei
// Faelle aus Subsystem 3, die zu dieser Regel gefuehrt haben.
foreach (array('Config', 'Db', 'B64', 'Auth', 'Session', 'Store', 'Rollen', 'Challenge') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Anfrage.php';

// Kein "use" - siehe login.php: alle oeffentlichen Skripte schreiben die
// Klassen voll qualifiziert, damit es an jeder Stelle gleich aussieht.

/**
 * Die Entscheidung, ohne HTTP: Darf dieser Aufrufer eine Challenge fuer
 * diesen Standort bekommen, und wenn ja, welche?
 *
 * Reine Funktion (kein header(), kein exit) - dasselbe Muster wie
 * download_entscheiden(), live_entscheiden() und action_ausfuehren().
 *
 * Rollenschwelle 'administrator': dieselbe Schwelle wie action_ausfuehren() fuer
 * tunnel_open/tunnel_close (Spec 7.0.2) - eine Challenge, die ein Betrachter
 * bekaeme, waere nur eine tote Nonce, die niemals in einen Auftrag muendet,
 * aber trotzdem in fm_challenge stuende.
 *
 * @return array ['ok'=>bool,'code'=>string,'nonce'=>string,'expires'=>int]
 */
function challenge_entscheiden(PDO $pdo, array $chk, array $wer, string $siteId, int $now): array
{
    $leer = array('ok' => false, 'code' => '', 'nonce' => '', 'expires' => 0);

    if (!FM\Ui\Layout::sessionOk($chk)) {
        $leer['code'] = 'sitzung';
        return $leer;
    }
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        $leer['code'] = 'berechtigung';
        return $leer;
    }

    // Der Standort wird gegen die Datenbank geprueft, bevor eine Challenge
    // entsteht - eine erfundene Kennung soll dieselbe Antwort bekommen wie
    // eine, die es gibt (dasselbe Muster wie live_entscheiden()).
    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    // Nutzerwunsch 2026-09-06: kein Tunnel-Versuch mehr fuer einen
    // deaktivierten Standort ("sämtliche Verbindungen abgelehnt") - keine
    // Nonce, die ohnehin in keinen Auftrag muendet (action_ausfuehren()
    // weist denselben Standort zusaetzlich ab, siehe dort - dieselbe Sperre
    // an zwei Stellen, weil ein Aufrufer diesen Schritt theoretisch
    // uebergehen und direkt an action.php posten koennte).
    if ($site['state'] !== 'active') {
        $leer['code'] = 'unbekannt';
        return $leer;
    }

    $c = FM\Challenge::erzeugen($pdo, $siteId, $now);

    return array('ok' => true, 'code' => '', 'nonce' => $c['nonce'], 'expires' => $c['expires']);
}

if (!defined('FM_CHALLENGE_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $sid = FM\Ui\Layout::sid();
    $now = time();
    $chk = FM\Session::check($pdo, $sid, $now);

    $wer = FM\Ui\Anfrage::wer($pdo, $chk);

    $siteId = isset($_GET['site']) ? (string)$_GET['site'] : '';
    $erg    = challenge_entscheiden($pdo, $chk, $wer, $siteId, $now);

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    if (!$erg['ok']) {
        // 401 fuer eine fehlende Sitzung, 403 fuer eine zu kleine Rolle, 404
        // fuer alles andere (unbekannter Standort) - dieselbe Zuordnung wie
        // download.php.
        $code = 404;
        if ($erg['code'] === 'sitzung') {
            $code = 401;
        } elseif ($erg['code'] === 'berechtigung') {
            $code = 403;
        }
        http_response_code($code);
        echo '{}';
        exit;
    }

    $json = json_encode(array('nonce' => $erg['nonce'], 'expires' => $erg['expires']));
    echo ($json === false) ? '{}' : $json;
    exit;
}
