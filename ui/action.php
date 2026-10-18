<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

foreach (array('Config', 'Db', 'Auth', 'Session', 'Store', 'Audit', 'Rollen', 'Challenge',
               'AlarmPruefung', 'Events', 'Metrics', 'BackupStore', 'Storage', 'SchemaBild', 'Fernwartung', 'Nummern') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Site.php';

function action_katalog_typ(array $katalog, string $gesucht): ?string
{
    foreach (array_keys($katalog) as $schluessel) {

        if ((string)$schluessel === $gesucht) {
            return (string)$schluessel;
        }
    }
    return null;
}

function action_ausfuehren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $typ,
    int $now,
    array $tunnelDaten = array(),
    ?int $msno = null
): array {
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return array('ok' => false, 'code' => 'sitzung', 'meldung' => 'Bitte erneut anmelden.');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return array('ok' => false, 'code' => 'csrf', 'meldung' => 'Die Sitzung ist abgelaufen - bitte die Seite neu laden.');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return array('ok' => false, 'code' => 'standort', 'meldung' => 'Unbekannter Standort.');
    }

    $typErlaubt = action_katalog_typ(FM\Ui\Site::AUSFUEHRBAR, $typ);
    $geplant    = false;
    if ($typErlaubt === null) {
        $typErlaubt = action_katalog_typ(FM\Ui\Site::GEPLANT, $typ);
        $geplant    = ($typErlaubt !== null);
    }
    if ($typErlaubt === null) {
        return array('ok' => false, 'code' => 'typ', 'meldung' => 'Unbekannter Auftragstyp.');
    }

    FM\Audit::log($pdo, $wer, 'aktion_' . $typErlaubt, $siteId, '', $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return array('ok' => false, 'code' => 'berechtigung', 'meldung' => 'Dafür fehlt die Berechtigung.');
    }

    if ($site['state'] !== 'active') {
        return array('ok' => false, 'code' => 'standort_deaktiviert', 'meldung' => 'Dieser Standort ist deaktiviert.');
    }

    if ($geplant) {

        return array('ok' => false, 'code' => 'geplant', 'meldung' => 'Diese Aktion ist noch nicht verfügbar.');
    }

    if (isset(FM\Ui\Site::CHALLENGE_TYPEN[$typErlaubt])) {
        return FM\Fernwartung::auftrag($pdo, $store, $siteId, $typErlaubt, $tunnelDaten, $now, FM\Store::nutzerId($wer));
    }

    $payload = array();
    if ($typErlaubt === 'backup_now' && $msno !== null) {

        if ($msno < 0 || ($msno > 0 && $store->miniserverByMsno($siteId, $msno) === null
                && !FM\Nummern::istGeraet($pdo, $siteId, $msno))) {
            return array('ok' => false, 'code' => 'miniserver', 'meldung' => 'Unbekannter Miniserver.');
        }
        $payload['msno'] = $msno;
    }

    $idem = substr(hash('sha256', $siteId . '|' . $typErlaubt . '|' . intdiv($now, 300)
        . (isset($payload['msno']) ? '|ms' . $payload['msno'] : '')), 0, 32);
    if ($typErlaubt === 'backup_now' && !isset($payload['msno'])) {

        foreach ($store->geraete($siteId) as $g) {
            $idemG = substr(hash('sha256', $siteId . '|' . $typErlaubt . '|' . intdiv($now, 300) . '|g' . $g['id']), 0, 32);
            $store->addJob($siteId, $typErlaubt, $payload, $idemG, $now, FM\Store::nutzerId($wer), (string)$g['id']);
        }
    } elseif ($typErlaubt !== 'backup_now' && $msno !== null && $msno > 0 && FM\Nummern::istGeraet($pdo, $siteId, $msno)) {

        $ziel = FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
        $idemG = substr(hash('sha256', $siteId . '|' . $typErlaubt . '|' . intdiv($now, 300) . '|g' . (string)$ziel), 0, 32);
        $store->addJob($siteId, $typErlaubt, $payload, $idemG, $now, FM\Store::nutzerId($wer), $ziel);
    } else {
        $store->addJob($siteId, $typErlaubt, $payload, $idem, $now, FM\Store::nutzerId($wer));
    }

    return array('ok' => true, 'code' => '', 'meldung' => 'Auftrag eingereiht.');
}

function alarm_stumm_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $dauer,
    int $now
): array {
    $nein = function (string $code, string $meldung): array {
        return array('ok' => false, 'code' => $code, 'meldung' => $meldung, 'bis' => 0);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung', 'Bitte erneut anmelden.');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf', 'Die Sitzung ist abgelaufen - bitte die Seite neu laden.');
    }

    if (!FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), 'alarme')) {
        return $nein('lizenz', 'Alarme sind in dieser Lizenzstufe nicht enthalten.');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort', 'Unbekannter Standort.');
    }

    $sekunden = FM\Ui\Site::stummDauer($dauer);
    if ($sekunden === null) {
        return $nein('dauer', 'Unbekannte Dauer.');
    }

    FM\Audit::log($pdo, $wer, ($sekunden === 0 ? 'alarm_stumm_aus' : 'alarm_stumm'), $siteId, $dauer, $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung', 'Dafür fehlt die Berechtigung.');
    }

    $bis = FM\AlarmPruefung::stummSetzen($pdo, $siteId, ($sekunden === 0 ? 0 : $now + $sekunden), $now);

    return array(
        'ok'      => true,
        'code'    => '',
        'meldung' => ($bis === 0 ? 'Stummschaltung aufgehoben.' : 'Stummgeschaltet.'),
        'bis'     => $bis,
    );
}

function retention_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $tageFein,
    string $tageGrob,
    array $cfgFallback,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }

    if (FM\Metrics::locked($cfgFallback)) {
        return $nein('gesperrt');
    }

    if (!ctype_digit($tageFein) || (int)$tageFein <= 0 || !ctype_digit($tageGrob) || (int)$tageGrob <= 0) {
        return $nein('retention_ungueltig');
    }

    if ((int)$tageFein > (int)$tageGrob) {
        return $nein('retention_reihenfolge');
    }
    if ((int)$tageGrob > FM\Metrics::RETENTION_MAX_TAGE) {
        return $nein('retention_zu_lang');
    }

    FM\Audit::log($pdo, $wer, 'retention_config', $siteId, "$tageFein/$tageGrob", $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }

    $config = $store->config($siteId);
    $config['retention'] = array(
        300  => (int)$tageFein * 86400,
        3600 => (int)$tageGrob * 86400,
    );
    $store->setConfig($siteId, $config, $now);

    return array('ok' => true, 'code' => '');
}

function meldungen_retention_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $tage,
    array $cfgFallback,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }

    if (FM\Events::locked($cfgFallback)) {
        return $nein('gesperrt');
    }

    if (!ctype_digit($tage) || (int)$tage <= 0) {
        return $nein('retention_ungueltig');
    }

    FM\Audit::log($pdo, $wer, 'meldungen_retention_config', $siteId, $tage, $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }

    $config = $store->config($siteId);
    $config['event_retention_days'] = (int)$tage;
    $store->setConfig($siteId, $config, $now);

    return array('ok' => true, 'code' => '');
}

function storage_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $wert,
    string $einheit,
    array $cfgFallback,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }

    if (FM\Storage::locked($cfgFallback)) {
        return $nein('gesperrt');
    }

    $bytes = null;
    if ($wert !== '') {
        if (!is_numeric($wert) || ($einheit !== 'MB' && $einheit !== 'GB')) {
            return $nein('storage_ungueltig');
        }
        $faktor = ($einheit === 'GB') ? (1024 * 1024 * 1024) : (1024 * 1024);
        $bytes = (int)round((float)$wert * $faktor);
        if ($bytes <= 0) {
            return $nein('storage_ungueltig');
        }
    }

    FM\Audit::log($pdo, $wer, 'storage_config', $siteId, ($bytes !== null ? (string)$bytes : 'unbegrenzt'), $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }

    $config = $store->config($siteId);
    if ($bytes === null) {
        unset($config[FM\Storage::CONFIG_KEY]);
    } else {
        $config[FM\Storage::CONFIG_KEY] = $bytes;
    }
    $store->setConfig($siteId, $config, $now);

    $bsStorage = new FM\BackupStore(
        isset($cfgFallback['storage_dir']) && is_string($cfgFallback['storage_dir']) ? $cfgFallback['storage_dir'] : ''
    );
    FM\Storage::pruefeSchwellen($pdo, $bsStorage, $siteId, $config, $cfgFallback, $now);

    return array('ok' => true, 'code' => '');
}

function meldung_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $aktion,
    string $sev,
    string $src,
    int $msno,
    string $msg,
    int $now
): array {
    $nein = function (string $code, string $meldung): array {
        return array('ok' => false, 'code' => $code, 'meldung' => $meldung);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung', 'Bitte erneut anmelden.');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf', 'Die Sitzung ist abgelaufen - bitte die Seite neu laden.');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort', 'Unbekannter Standort.');
    }

    $katalog = array(
        'quittieren'          => 'meldung_quittiert',
        'quittierung_aufheben' => 'meldung_quittierung_aufgehoben',
        'loeschen'            => 'meldung_geloescht',
    );
    if (!isset($katalog[$aktion])) {
        return $nein('meldung_aktion', 'Unbekannte Aktion.');
    }
    if (!isset(FM\Events::VALID_SEV[$sev])) {
        return $nein('meldung_sev', 'Unbekannte Schwere.');
    }
    if ($src === '' || $msg === '') {
        return $nein('unvollstaendig', 'Die Anfrage war unvollständig - bitte erneut versuchen.');
    }

    FM\Audit::log($pdo, $wer, $katalog[$aktion], $siteId, $src . '|' . $msno . '|' . $msg, $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung', 'Dafür fehlt die Berechtigung.');
    }

    switch ($aktion) {
        case 'quittieren':
            FM\Events::quittieren($pdo, $siteId, $sev, $src, $msno, $msg, true, isset($wer['id']) ? (int)$wer['id'] : null, $now);
            $text = 'Meldung quittiert.';
            break;
        case 'quittierung_aufheben':
            FM\Events::quittieren($pdo, $siteId, $sev, $src, $msno, $msg, false);
            $text = 'Quittierung aufgehoben.';
            break;
        default:
            FM\Events::loeschen($pdo, $siteId, $sev, $src, $msno, $msg);
            $text = 'Meldung gelöscht.';
            break;
    }

    return array('ok' => true, 'code' => '', 'meldung' => $text);
}

function meldung_sammel_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $aktion,
    array $liste,
    int $now
): array {
    $nein = function (string $code, string $meldung): array {
        return array('ok' => false, 'code' => $code, 'meldung' => $meldung, 'anzahl' => 0);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung', 'Bitte erneut anmelden.');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf', 'Die Sitzung ist abgelaufen - bitte die Seite neu laden.');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort', 'Unbekannter Standort.');
    }

    if ($aktion !== 'quittieren_alle' && $aktion !== 'loeschen_alle') {
        return $nein('meldung_aktion', 'Unbekannte Aktion.');
    }

    if (count($liste) > 500) {
        $liste = array_slice($liste, 0, 500);
    }

    $gueltig = array();
    foreach ($liste as $eintrag) {
        if (!is_array($eintrag)) {
            continue;
        }
        $sev  = isset($eintrag['sev']) && is_string($eintrag['sev']) ? $eintrag['sev'] : '';
        $src  = isset($eintrag['src']) && is_string($eintrag['src']) ? $eintrag['src'] : '';
        $msg  = isset($eintrag['msg']) && is_string($eintrag['msg']) ? $eintrag['msg'] : '';
        $msno = isset($eintrag['msno']) && is_numeric($eintrag['msno']) ? (int)$eintrag['msno'] : -1;
        if (!isset(FM\Events::VALID_SEV[$sev]) || $src === '' || $msg === '' || $msno < 0) {
            continue;
        }
        $gueltig[] = array('sev' => $sev, 'src' => $src, 'msno' => $msno, 'msg' => $msg);
    }

    if (empty($gueltig)) {
        return $nein('meldung_leer', 'Keine Meldungen ausgewählt.');
    }

    FM\Audit::log($pdo, $wer, 'meldung_' . $aktion, $siteId, (string)count($gueltig) . ' Meldung(en)', $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung', 'Dafür fehlt die Berechtigung.');
    }

    foreach ($gueltig as $eintrag) {
        if ($aktion === 'quittieren_alle') {
            FM\Events::quittieren($pdo, $siteId, $eintrag['sev'], $eintrag['src'], $eintrag['msno'], $eintrag['msg'], true,
                isset($wer['id']) ? (int)$wer['id'] : null, $now);
        } else {
            FM\Events::loeschen($pdo, $siteId, $eintrag['sev'], $eintrag['src'], $eintrag['msno'], $eintrag['msg']);
        }
    }

    return array('ok' => true, 'code' => '', 'meldung' => '', 'anzahl' => count($gueltig));
}

function backup_zeitplan_wochentagfeld(array $namen): ?string
{
    $zuordnung = array('sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6);
    if (count($namen) === 0) {
        return '*';
    }
    $zahlen = array();
    foreach ($namen as $n) {
        if (!is_string($n) || !isset($zuordnung[$n])) {
            return null;
        }
        $zahlen[$zuordnung[$n]] = true;
    }
    $liste = array_keys($zahlen);
    sort($liste, SORT_NUMERIC);
    return implode(',', $liste);
}

function backup_zeitplan_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    bool $aktiv,
    string $uhrzeit,
    array $wochentage,
    string $keepRoh,
    bool $stats,
    bool $logs,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }

    if (!ctype_digit($keepRoh) || (int)$keepRoh < 1 || (int)$keepRoh > 100) {
        return $nein('zeitplan_ungueltig');
    }
    $keep = (int)$keepRoh;

    $cron = '';
    if ($aktiv) {
        if (preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])\z/', $uhrzeit, $m) !== 1) {
            return $nein('zeitplan_ungueltig');
        }
        $stunde = (int)$m[1];
        $minute = (int)$m[2];

        $wFeld = backup_zeitplan_wochentagfeld($wochentage);
        if ($wFeld === null) {
            return $nein('zeitplan_ungueltig');
        }

        $cron = $minute . ' ' . $stunde . ' * * ' . $wFeld;
    }

    FM\Audit::log($pdo, $wer, 'backup_zeitplan', $siteId,
        ($cron !== '' ? $cron : 'aus') . '|keep=' . $keep . '|stats=' . ($stats ? 1 : 0) . '|logs=' . ($logs ? 1 : 0),
        $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }

    $desired = $store->desired($siteId);
    $bcfg = isset($desired['backup']) && is_array($desired['backup']) ? $desired['backup'] : array();
    if ($cron === '') {
        unset($bcfg['cron']);
    } else {
        $bcfg['cron'] = $cron;
    }
    $bcfg['keep'] = $keep;

    $bcfg['scope'] = array('system' => 1, 'stats' => $stats ? 1 : 0, 'logs' => $logs ? 1 : 0);
    $desired['backup'] = $bcfg;
    $store->setDesired($siteId, $desired, $now);

    return array('ok' => true, 'code' => '');
}

function miniserver_umbenennen_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    int $msno,
    string $name,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }
    if ($store->miniserverByMsno($siteId, $msno) === null) {
        return $nein('miniserver');
    }

    FM\Audit::log($pdo, $wer, 'miniserver_umbenennen', $siteId, 'ms' . $msno . ': ' . $name, $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }

    $store->setMiniserverDisplayName($siteId, $msno, trim($name));

    return array('ok' => true, 'code' => '');
}

function miniserver_loeschen_entscheiden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    int $msno,
    string $backupDir,
    int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };

    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return $nein('standort');
    }
    if ($store->miniserverByMsno($siteId, $msno) === null) {
        return $nein('miniserver');
    }

    $alteBackupNamen = $pdo->prepare('SELECT name FROM fm_backup WHERE site_id = ? AND msno = ?');
    $alteBackupNamen->execute(array($siteId, $msno));
    $alteDateien = $alteBackupNamen->fetchAll(PDO::FETCH_COLUMN);
    $laufendeUploads = $pdo->prepare('SELECT tmp_name FROM fm_backup_upload WHERE site_id = ? AND msno = ?');
    $laufendeUploads->execute(array($siteId, $msno));
    $alteDateien = array_merge($alteDateien, $laufendeUploads->fetchAll(PDO::FETCH_COLUMN));

    $schemaBilder = $pdo->prepare(
        'SELECT bild_datei FROM fm_schema WHERE site_id = ? AND msno = ? AND bild_datei IS NOT NULL'
    );
    $schemaBilder->execute(array($siteId, $msno));
    $alteSchemaBilder = $schemaBilder->fetchAll(PDO::FETCH_COLUMN);

    FM\Audit::log($pdo, $wer, 'miniserver_loeschen', $siteId, 'ms' . $msno, $now);

    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'inhaber', $pdo)) {
        return $nein('berechtigung');
    }

    $store->deleteMiniserver($siteId, $msno);

    if ($backupDir !== '') {
        $bs = new FM\BackupStore($backupDir);
        foreach ($alteDateien as $n) {
            $bs->remove((string)$n);
        }
        foreach ($alteSchemaBilder as $n) {
            FM\SchemaBild::loeschen($bs, $siteId, (string)$n);
        }
        $bs->removeMiniserverTree($siteId, $msno);
    }

    return array('ok' => true, 'code' => '');
}

function gateway_entfernen_entscheiden(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, int $msno, int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }
    $store = new FM\Store($pdo);
    if (empty($store->siteById($siteId))) {
        return $nein('standort');
    }
    $geraet = FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
    if ($geraet === null) {
        return $nein('unbekannt');
    }
    FM\Audit::log($pdo, $wer, 'gateway_entfernen', $siteId, $geraet, $now);
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'inhaber', $pdo)) {
        return $nein('berechtigung');
    }
    $code = $store->deleteDevice($geraet);
    return $code === '' ? array('ok' => true, 'code' => '') : $nein($code);
}

function gateway_umbenennen_entscheiden(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer, string $siteId, int $msno, string $name, int $now
): array {
    $nein = function (string $code): array {
        return array('ok' => false, 'code' => $code);
    };
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return $nein('sitzung');
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return $nein('csrf');
    }
    $store = new FM\Store($pdo);
    if (empty($store->siteById($siteId))) {
        return $nein('standort');
    }
    $geraet = FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
    if ($geraet === null) {
        return $nein('unbekannt');
    }
    FM\Audit::log($pdo, $wer, 'gateway_umbenennen', $siteId, $geraet . ': ' . $name, $now);
    if (!FM\Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo)) {
        return $nein('berechtigung');
    }
    $store->setGeraetAnzeigename($geraet, $name);
    return array('ok' => true, 'code' => '');
}

if (!defined('FM_ACTION_TESTMODUS')) {

    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit;
    }

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    $chk = FM\Ui\Layout::requireSession($pdo);

    $now    = time();
    $sid    = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $siteId = isset($_POST['site']) ? (string)$_POST['site'] : '';
    $typ    = isset($_POST['typ']) ? (string)$_POST['typ'] : '';
    $csrf   = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';

    $meldungAktion = isset($_POST['meldung_aktion']) ? (string)$_POST['meldung_aktion'] : '';
    $meldungSev    = isset($_POST['meldung_sev']) ? (string)$_POST['meldung_sev'] : '';
    $meldungSrc    = isset($_POST['meldung_src']) ? (string)$_POST['meldung_src'] : '';
    $meldungMsno   = isset($_POST['meldung_msno']) && is_numeric($_POST['meldung_msno']) ? (int)$_POST['meldung_msno'] : 0;
    $meldungMsg    = isset($_POST['meldung_msg']) ? (string)$_POST['meldung_msg'] : '';

    $rueckseite    = isset($_POST['rueckseite']) ? (string)$_POST['rueckseite'] : '';
    $rueckMsno     = isset($_POST['msno']) && is_numeric($_POST['msno']) ? (int)$_POST['msno'] : 0;

    $backupMsno = isset($_POST['backup_msno']) && is_string($_POST['backup_msno']) && ctype_digit($_POST['backup_msno'])
        ? (int)$_POST['backup_msno'] : null;

    $retentionSpeichern = isset($_POST['aktion']) && $_POST['aktion'] === 'retention_speichern';
    $retentionTageFein  = isset($_POST['retention_tage_fein']) ? (string)$_POST['retention_tage_fein'] : '';
    $retentionTageGrob  = isset($_POST['retention_tage_grob']) ? (string)$_POST['retention_tage_grob'] : '';

    $meldungenRetentionSpeichern = isset($_POST['aktion']) && $_POST['aktion'] === 'meldungen_retention_speichern';
    $meldungenRetentionTage      = isset($_POST['meldungen_retention_tage']) ? (string)$_POST['meldungen_retention_tage'] : '';

    $storageSpeichern = isset($_POST['aktion']) && $_POST['aktion'] === 'storage_speichern';
    $storageWert       = isset($_POST['storage_wert']) ? (string)$_POST['storage_wert'] : '';
    $storageEinheit    = isset($_POST['storage_einheit']) ? (string)$_POST['storage_einheit'] : '';

    $backupZeitplanSpeichern = isset($_POST['aktion']) && $_POST['aktion'] === 'backup_zeitplan_speichern';
    $backupZeitplanAktiv     = isset($_POST['zeitplan_aktiv']) && $_POST['zeitplan_aktiv'] === '1';
    $backupZeitplanUhrzeit   = isset($_POST['zeitplan_uhrzeit']) ? (string)$_POST['zeitplan_uhrzeit'] : '';
    $backupZeitplanWochentage = isset($_POST['zeitplan_wochentag']) && is_array($_POST['zeitplan_wochentag'])
        ? array_values(array_filter($_POST['zeitplan_wochentag'], 'is_string')) : array();
    $backupZeitplanKeep = isset($_POST['zeitplan_keep']) ? (string)$_POST['zeitplan_keep'] : '';

    $backupZeitplanStats = isset($_POST['zeitplan_stats']) && $_POST['zeitplan_stats'] === '1';
    $backupZeitplanLogs  = isset($_POST['zeitplan_logs']) && $_POST['zeitplan_logs'] === '1';

    $miniserverUmbenennen = isset($_POST['aktion']) && $_POST['aktion'] === 'miniserver_umbenennen';
    $miniserverLoeschen   = isset($_POST['aktion']) && $_POST['aktion'] === 'miniserver_loeschen';
    $gatewayEntfernen     = isset($_POST['aktion']) && $_POST['aktion'] === 'gateway_entfernen';
    $gatewayUmbenennen    = isset($_POST['aktion']) && $_POST['aktion'] === 'gateway_umbenennen';
    $miniserverName = isset($_POST['name']) ? (string)$_POST['name'] : '';

    $meldungListeRaw = isset($_POST['meldung_liste']) ? (string)$_POST['meldung_liste'] : '';
    $meldungListe = array();
    if ($meldungListeRaw !== '') {
        $dekodiert = json_decode($meldungListeRaw, true);
        if (is_array($dekodiert)) {
            $meldungListe = $dekodiert;
        }
    }

    $tunnelDaten = array(
        'nonce'   => isset($_POST['nonce']) ? (string)$_POST['nonce'] : '',
        'ts'      => isset($_POST['ts']) ? (string)$_POST['ts'] : '',
        'antwort' => isset($_POST['antwort']) ? (string)$_POST['antwort'] : '',
    );

    $user     = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);
    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $wer = array(
        'id'          => (int)$chk['user_id'],
        'email'       => isset($user['email']) ? (string)$user['email'] : '',
        'herkunft'    => $herkunft,
        'rolle'       => isset($user['rolle']) ? (string)$user['rolle'] : '',
        'rolle_modus' => isset($user['rolle_modus']) && is_string($user['rolle_modus']) ? $user['rolle_modus'] : 'global',
    );

    $stumm = isset($_POST['stumm']) ? (string)$_POST['stumm'] : '';
    $zielTab = '';
    $anzahl  = 0;
    if ($meldungAktion === 'quittieren_alle' || $meldungAktion === 'loeschen_alle') {
        $ergebnis = meldung_sammel_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId,
            $meldungAktion, $meldungListe, $now
        );
        $erfolgCode = 'meldung_' . $meldungAktion;
        $anzahl     = $ergebnis['anzahl'];
        $zielTab    = 'meldungen';
    } elseif ($meldungAktion !== '') {
        $ergebnis = meldung_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId,
            $meldungAktion, $meldungSev, $meldungSrc, $meldungMsno, $meldungMsg, $now
        );
        $erfolgCode = 'meldung_' . $meldungAktion;

        $zielTab = 'meldungen';
    } elseif ($stumm !== '') {
        $ergebnis = alarm_stumm_entscheiden($pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $stumm, $now);

        $erfolgCode = ($ergebnis['bis'] === 0) ? 'stumm_aus' : 'stumm_an';

        $zielTab    = 'alarme';
    } elseif ($retentionSpeichern) {
        $ergebnis = retention_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId,
            $retentionTageFein, $retentionTageGrob, $cfg, $now
        );
        $erfolgCode = 'retention_gespeichert';
        $zielTab    = 'einstellungen';
    } elseif ($meldungenRetentionSpeichern) {
        $ergebnis = meldungen_retention_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId,
            $meldungenRetentionTage, $cfg, $now
        );
        $erfolgCode = 'meldungen_retention_gespeichert';
        $zielTab    = 'einstellungen';
    } elseif ($storageSpeichern) {
        $ergebnis = storage_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId,
            $storageWert, $storageEinheit, $cfg, $now
        );
        $erfolgCode = 'storage_gespeichert';
        $zielTab    = 'einstellungen';
    } elseif ($backupZeitplanSpeichern) {
        $ergebnis = backup_zeitplan_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $backupZeitplanAktiv,
            $backupZeitplanUhrzeit, $backupZeitplanWochentage, $backupZeitplanKeep,
            $backupZeitplanStats, $backupZeitplanLogs, $now
        );
        $erfolgCode = 'backup_zeitplan_gespeichert';
        $zielTab    = 'einstellungen';
    } elseif ($miniserverUmbenennen) {
        $ergebnis = miniserver_umbenennen_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $rueckMsno, $miniserverName, $now
        );
        $erfolgCode = 'miniserver_umbenannt';
        $zielTab    = 'einstellungen';
    } elseif ($miniserverLoeschen) {
        $ergebnis = miniserver_loeschen_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $rueckMsno,
            isset($cfg['storage_dir']) ? (string)$cfg['storage_dir'] : '', $now
        );
        $erfolgCode = 'miniserver_geloescht';
        $zielTab    = 'einstellungen';
    } elseif ($gatewayEntfernen) {

        $ergebnis = gateway_entfernen_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $rueckMsno, $now
        );
        $erfolgCode = 'gateway_entfernt';
        $zielTab    = 'einstellungen';
    } elseif ($gatewayUmbenennen) {
        $ergebnis = gateway_umbenennen_entscheiden(
            $pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $rueckMsno, $miniserverName, $now
        );
        $erfolgCode = 'gateway_umbenannt';
        $zielTab    = 'einstellungen';
    } else {
        $ergebnis   = action_ausfuehren($pdo, $chk, FM\Ui\Layout::csrfToken($sid), $csrf, $wer, $siteId, $typ, $now, $tunnelDaten, $backupMsno);
        $erfolgCode = 'ok';

        $zielTab    = $typ === 'backup_now' ? 'backups' : ($typ === 'ping' ? 'auftraege' : '');
    }

    $msgCode = ($ergebnis['code'] !== '' ? $ergebnis['code'] : $erfolgCode);

    $bannerFlash = array('banner_msg' => $msgCode);

    if ($anzahl > 0 && $ergebnis['code'] === '') {
        $bannerFlash['banner_n'] = $anzahl;
    }
    FM\Session::setFlash($pdo, $sid, $bannerFlash);

    if (($meldungAktion !== '' || $typ === 'backup_now') && $rueckseite === 'miniserver') {
        $redirect = array(
            'site' => $siteId,
            'msno' => $rueckMsno,
            'tab'  => $meldungAktion !== '' ? 'systemstatus' : 'backup',
        );
        header('Location: miniserver.php?' . http_build_query($redirect));
        exit;
    }

    $redirect = array('id' => $siteId);
    if ($zielTab !== '') {
        $redirect['tab'] = $zielTab;
    }
    header('Location: site.php?' . http_build_query($redirect));
    exit;
}
