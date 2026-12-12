<?php
// Aktionen fuer eigene Projektdateien: Loeschen/Umbenennen/Entsperren/
// Zurueckziehen/Als-Kopie-speichern. POST+Redirect wie ui/action.php,
// dieselbe Reihenfolge: Sitzung, CSRF, Zeile/Standort bekannt, Eingabe,
// Audit VOR der Rollenpruefung, Rolle, Wirkung. Siehe docs/superpowers/
// specs/2026-09-12-projekt-custom-dateien-design.md Abschnitt 5.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'Store', 'Audit', 'Rollen', 'BackupStore', 'Storage', 'ProjektAblage') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

function projekt_custom_zeile(PDO $pdo, string $siteId, string $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM fm_ms_projekt_custom WHERE id = ? AND site_id = ?');
    $st->execute(array($id, $siteId));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row !== false ? $row : null;
}

function projekt_custom_loeschen_entscheiden(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, string $id, int $now
): array {
    $nein = function (string $code): array { return array('ok' => false, 'code' => $code); };

    if (!FM\Ui\Layout::sessionOk($chk)) { return $nein('sitzung'); }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) { return $nein('csrf'); }

    $zeile = projekt_custom_zeile($pdo, $siteId, $id);
    if ($zeile === null) { return $nein('unbekannt'); }
    if ($zeile['ausgecheckt_von'] !== null) { return $nein('gesperrt'); }

    FM\Audit::log($pdo, $wer, 'projekt_custom_loeschen', $siteId, (string)$zeile['anzeigename'], $now);
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) { return $nein('berechtigung'); }

    $bs = new FM\BackupStore($GLOBALS['FM_PROJEKT_CUSTOM_STORAGE_DIR'] ?? '');
    $bs->remove((string)$zeile['dateiname']);
    $pdo->prepare('DELETE FROM fm_ms_projekt_custom WHERE id = ?')->execute(array($id));

    return array('ok' => true, 'code' => '');
}

/**
 * Umbenennen UND die freie Bemerkung setzen (Nutzerwunsch 2026-09-13: "es
 * braucht noch eine Bemerkungsspalte ... über das Editieren Button mit
 * editierbar") - eine Aktion statt zwei, weil beide Felder im selben Popup
 * stehen und derselbe Klick sie abschickt.
 */
function projekt_custom_umbenennen_entscheiden(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, string $id,
    string $neuerName, string $bemerkung, int $now
): array {
    $nein = function (string $code): array { return array('ok' => false, 'code' => $code); };

    if (!FM\Ui\Layout::sessionOk($chk)) { return $nein('sitzung'); }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) { return $nein('csrf'); }

    $zeile = projekt_custom_zeile($pdo, $siteId, $id);
    if ($zeile === null) { return $nein('unbekannt'); }

    $ohneSteuerzeichen = preg_replace('/[\x00-\x1F\x7F]/u', '', $neuerName);
    $sauber = trim((string)$ohneSteuerzeichen);
    if ($sauber === '') { return $nein('name_ungueltig'); }
    $sauber = mb_substr($sauber, 0, 190, 'UTF-8');

    // Bemerkung: Zeilenumbrueche (\n) bleiben erlaubt (Textarea, mehrzeilig),
    // nur \r und die uebrigen Steuerzeichen raus - anders als beim Namen.
    $bemerkungOhneSteuerzeichen = preg_replace('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/u', '', $bemerkung);
    $bemerkungSauber = trim((string)$bemerkungOhneSteuerzeichen);
    $bemerkungSauber = $bemerkungSauber === '' ? null : mb_substr($bemerkungSauber, 0, 2000, 'UTF-8');

    FM\Audit::log($pdo, $wer, 'projekt_custom_umbenennen', $siteId, $sauber, $now);
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) { return $nein('berechtigung'); }

    $pdo->prepare('UPDATE fm_ms_projekt_custom SET anzeigename = ?, bemerkung = ? WHERE id = ?')
        ->execute(array($sauber, $bemerkungSauber, $id));

    return array('ok' => true, 'code' => '');
}

function projekt_custom_entsperren_entscheiden(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, string $id, int $now
): array {
    $nein = function (string $code): array { return array('ok' => false, 'code' => $code); };

    if (!FM\Ui\Layout::sessionOk($chk)) { return $nein('sitzung'); }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) { return $nein('csrf'); }

    $zeile = projekt_custom_zeile($pdo, $siteId, $id);
    if ($zeile === null) { return $nein('unbekannt'); }

    FM\Audit::log($pdo, $wer, 'projekt_custom_entsperren', $siteId, (string)$zeile['anzeigename'], $now);
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'inhaber', $pdo)) { return $nein('berechtigung'); }

    $pdo->prepare('UPDATE fm_ms_projekt_custom SET ausgecheckt_von = NULL, ausgecheckt_email = NULL, ausgecheckt_at = NULL WHERE id = ?')
        ->execute(array($id));

    return array('ok' => true, 'code' => '');
}

function projekt_custom_zurueckziehen_entscheiden(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, string $id, int $now
): array {
    $nein = function (string $code): array { return array('ok' => false, 'code' => $code); };

    if (!FM\Ui\Layout::sessionOk($chk)) { return $nein('sitzung'); }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) { return $nein('csrf'); }

    $zeile = projekt_custom_zeile($pdo, $siteId, $id);
    if ($zeile === null) { return $nein('unbekannt'); }

    FM\Audit::log($pdo, $wer, 'projekt_custom_zurueckziehen', $siteId, (string)$zeile['anzeigename'], $now);
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) { return $nein('berechtigung'); }

    // Nur der sperrende Nutzer SELBST - anders als entsperren() (Inhaber
    // fuer jeden) ist das hier an die Identitaet gebunden (Spec Abschnitt 5).
    $eigeneId = isset($wer['id']) && is_numeric($wer['id']) ? (int)$wer['id'] : -1;
    if ($zeile['ausgecheckt_von'] === null || (int)$zeile['ausgecheckt_von'] !== $eigeneId) {
        return $nein('nicht_eigene_sperre');
    }

    $pdo->prepare('UPDATE fm_ms_projekt_custom SET ausgecheckt_von = NULL, ausgecheckt_email = NULL, ausgecheckt_at = NULL WHERE id = ?')
        ->execute(array($id));

    return array('ok' => true, 'code' => '');
}

function projekt_custom_kopie_entscheiden(
    PDO $pdo, FM\BackupStore $bs, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, int $msno, int $now,
    int $tzMin = 0
): array {
    $nein = function (string $code): array { return array('ok' => false, 'code' => $code); };

    if (!FM\Ui\Layout::sessionOk($chk)) { return $nein('sitzung'); }
    if (!FM\Ui\Layout::csrfGleich($csrfSoll, $csrfIst)) { return $nein('csrf'); }

    $st = $pdo->prepare('SELECT * FROM fm_ms_projekt WHERE site_id = ? AND msno = ?');
    $st->execute(array($siteId, $msno));
    $original = $st->fetch(PDO::FETCH_ASSOC);
    if ($original === false) { return $nein('unbekannt'); }

    $quelle = FM\ProjektAblage::lesepfad($bs, $siteId, $msno, $original);
    if ($quelle['zustand'] === 'fehlt') { return $nein('unbekannt'); }

    FM\Audit::log($pdo, $wer, 'projekt_custom_kopie', $siteId, (string)$original['dateiname'], $now);
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) { return $nein('berechtigung'); }
    // Eigene Projektdateien nur mit Tresor (Spec 2026-10-20, Abschnitt 7).
    if (!FM\ProjektAblage::tresorAktiv($pdo, $siteId)) { return $nein('kein_tresor'); }

    $neuerName = $bs->neuerProjektCustomName($siteId, $msno);
    $zielPfad = $bs->path($neuerName);
    if ($zielPfad === '') { return $nein('store'); }
    $offen = FM\ProjektAblage::schluessel($original['schluessel_offen'] ?? null);
    $versiegelt = isset($original['schluessel_tresor']) && $original['schluessel_tresor'] !== null && $original['schluessel_tresor'] !== '';
    if ($quelle['zustand'] === 'klartext') {
        // Altbestand: beim Kopieren verschluesseln, neuer Schluessel.
        $k = FM\Chiffrat::neuerSchluessel();
        $siegel = FM\ProjektAblage::versiegeln($pdo, $siteId, $k);
        if ($siegel === null || !FM\Chiffrat::ausKlartext($quelle['datei'], $zielPfad, $k)) { return $nein('store'); }
    } elseif ($versiegelt) {
        // Chiffretext kopieren und das Siegel mitnehmen - die Datei-ID im Kopf
        // reist mit, die Segmente bleiben gueltig, ein Passwort braucht es nicht.
        if (!copy($quelle['datei'], $zielPfad)) { return $nein('store'); }
        $siegel = array((string)$original['schluessel_tresor'], (int)$original['key_version']);
    } elseif ($offen !== null) {
        $siegel = FM\ProjektAblage::versiegeln($pdo, $siteId, $offen);
        if ($siegel === null || !copy($quelle['datei'], $zielPfad)) { return $nein('store'); }
    } else {
        return $nein('unbekannt');
    }

    // Zeit im Namen in der Ortszeit des Browsers (tz_min, fm.js), sonst
    // stand dort UTC; ausserhalb von +-14 h gilt UTC.
    $tzMin = ($tzMin >= -840 && $tzMin <= 840) ? $tzMin : 0;
    $anzeigename = 'Kopie_' . gmdate('Ymd-His', $now + $tzMin * 60) . '.Loxone';
    $id = bin2hex(random_bytes(16));
    $userId = isset($wer['id']) && is_numeric($wer['id']) ? (int)$wer['id'] : null;
    $email = isset($wer['email']) ? (string)$wer['email'] : '';
    $pdo->prepare(
        'INSERT INTO fm_ms_projekt_custom '
        . '(id,site_id,msno,dateiname,anzeigename,size,sha256,config_version,creator,cust,config_ts,'
        . 'herkunft,hochgeladen_von,hochgeladen_email,hochgeladen_at,aktualisiert_at,schluessel_tresor,key_version) '
        . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,\'kopie\',?,?,?,?,?,?)'
    )->execute(array($id, $siteId, $msno, $neuerName, $anzeigename, (int)$original['size'], (string)$original['sha256'],
        $original['config_version'], $original['creator'], $original['cust'], null,
        $userId, $email, $now, $now, $siegel[0], $siegel[1]));

    return array('ok' => true, 'code' => '');
}

if (!defined('FM_PROJEKT_CUSTOM_TESTMODUS')) {
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit;
    }

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    require_once __DIR__ . '/../lib/Lizenz.php';
    if (!FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), 'projekt_eigene')) {
        http_response_code(403);
        exit;
    }
    $chk = FM\Ui\Layout::requireSession($pdo);

    $now    = time();
    $sid    = FM\Ui\Layout::sid();
    $siteId = isset($_POST['site']) ? (string)$_POST['site'] : '';
    $msno   = isset($_POST['msno']) && is_numeric($_POST['msno']) ? (int)$_POST['msno'] : 0;
    $id     = isset($_POST['id']) ? (string)$_POST['id'] : '';
    $aktion = isset($_POST['aktion']) ? (string)$_POST['aktion'] : '';
    $csrf   = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';
    $neuerName = isset($_POST['neuer_name']) ? (string)$_POST['neuer_name'] : '';
    $bemerkung = isset($_POST['bemerkung']) ? (string)$_POST['bemerkung'] : '';

    $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $wer = array(
        'id' => (int)$chk['user_id'], 'email' => isset($user['email']) ? (string)$user['email'] : '',
        'herkunft' => $herkunft, 'rolle' => isset($user['rolle']) ? (string)$user['rolle'] : '',
        'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global',
    );

    if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
        http_response_code(500);
        exit;
    }
    $bs = new FM\BackupStore($cfg['storage_dir']);
    $GLOBALS['FM_PROJEKT_CUSTOM_STORAGE_DIR'] = $cfg['storage_dir'];

    switch ($aktion) {
        case 'loeschen':
            $r = projekt_custom_loeschen_entscheiden($pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $id, $now);
            $erfolgCode = 'projekt_custom_geloescht';
            break;
        case 'umbenennen':
            $r = projekt_custom_umbenennen_entscheiden($pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $id, $neuerName, $bemerkung, $now);
            $erfolgCode = 'projekt_custom_umbenannt';
            break;
        case 'entsperren':
            $r = projekt_custom_entsperren_entscheiden($pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $id, $now);
            $erfolgCode = 'projekt_custom_entsperrt';
            break;
        case 'zurueckziehen':
            $r = projekt_custom_zurueckziehen_entscheiden($pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $id, $now);
            $erfolgCode = 'projekt_custom_zurueckgezogen';
            break;
        case 'kopie':
            $r = projekt_custom_kopie_entscheiden($pdo, $bs, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $msno, $now,
                isset($_POST['tz_min']) && is_numeric($_POST['tz_min']) ? (int)$_POST['tz_min'] : 0);
            $erfolgCode = 'projekt_custom_kopiert';
            break;
        default:
            $r = array('ok' => false, 'code' => 'aktion');
            $erfolgCode = 'aktion';
            break;
    }

    // Ergebnis ueber den Sitzungs-Flash wie action.php - miniserver.php
    // liest ?msg= nicht mehr, das Banner blieb sonst immer aus.
    $msgCode = ($r['code'] !== '' ? $r['code'] : $erfolgCode);
    FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msgCode));
    header('Location: miniserver.php?' . http_build_query(array(
        'site' => $siteId, 'msno' => $msno, 'tab' => 'projekt',
    )));
    exit;
}
