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

foreach (array('Config', 'Db', 'Auth', 'Session', 'Totp', 'Mailer', 'MailConfig', 'SecurityConfig', 'Audit', 'Store', 'B64', 'Cert', 'Notzugang', 'Rollen', 'Roots', 'BackupStore', 'Lizenz', 'Chart', 'ChartKatalog', 'Version', 'ReleaseKey', 'UpdatePlaner', 'Geraet', 'Nummern', 'Ed', 'Vault') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/UpdatesReiter.php';
require_once __DIR__ . '/../lib/Api/Enroll.php';
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/Popup.php';
require_once __DIR__ . '/../lib/Ui/Loeschfolgen.php';
require_once __DIR__ . '/../lib/Ui/Enroll.php';
require_once __DIR__ . '/../lib/Ui/Miniservers.php';
require_once __DIR__ . '/../lib/Ui/VaultApi.php';
require_once __DIR__ . '/../lib/Ui/ChartsEinstellungen.php';
require_once __DIR__ . '/../lib/Ui/ElementBanner.php';

if (!defined('FM_LOGIN_NUR_FUNKTIONEN')) {
    define('FM_LOGIN_NUR_FUNKTIONEN', true);
}
require_once __DIR__ . '/login.php';

const SETTINGS_REITER = array('standort', 'nutzer', 'mail', 'lizenz', 'sicherheit', 'updates');

function settings_recovery_erzeugen(): array
{
    $raw = array();
    for ($i = 0; $i < 8; $i++) {

        $raw[] = bin2hex(random_bytes(5));
    }
    $hashes = array_map(function ($c) {
        return hash('sha256', $c);
    }, $raw);
    return array('raw' => $raw, 'hash_csv' => implode(',', $hashes));
}

function settings_auf_loxberry(): bool
{
    $basis = getenv('LBHOMEDIR');
    if ($basis === false || $basis === '') {
        $basis = isset($_SERVER['LBHOMEDIR']) ? (string)$_SERVER['LBHOMEDIR'] : '';
    }
    return $basis !== '' && is_file($basis . '/config/system/general.json');
}

function settings_bereitstellungscode_bauen(string $baseUrl, string $caCert, string $token): string
{
    if ($baseUrl === '' || $caCert === '' || $token === '') {
        return '';
    }
    try {
        $ca  = FM\Cert::decode($caCert);
        $pub = FM\B64::decode((string)$ca['pub']);
    } catch (\Throwable $e) {
        return '';
    }
    $fingerprint = FM\B64::encode(hash('sha256', $pub, true));
    $felder = array('u' => $baseUrl, 't' => $token, 'f' => $fingerprint);

    if (settings_auf_loxberry()) {
        $felder['l'] = 1;
    }
    $json = json_encode($felder);
    if ($json === false) {
        return '';
    }
    return 'FM1-' . FM\B64::encode($json);
}

function settings_ca_cert_ermitteln(string $caCert, string $srvChain): string
{
    if ($caCert !== '') {
        return $caCert;
    }

    return FM\Api\Enroll::caCertFromChain($srvChain);
}

function settings_filter_auswahl(string $feld, string $label, array $optionen, string $alleLabel): string
{
    $html = '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc($label) . '</span>' . "\n";
    $html .= '<span class="fm-form-control"><select data-filter="' . FM\Ui\Layout::esc($feld) . '">' . "\n";
    $html .= '<option value="">' . FM\Ui\Layout::esc($alleLabel) . '</option>' . "\n";
    foreach ($optionen as $wert => $beschriftung) {
        $html .= '<option value="' . FM\Ui\Layout::esc((string)$wert) . '">'
            . FM\Ui\Layout::esc((string)$beschriftung) . '</option>' . "\n";
    }
    $html .= '</select></span></label>' . "\n";
    return $html;
}

function settings_vorpruefung(array $chk, string $csrfSoll, string $csrfIst): string
{
    if (!FM\Ui\Layout::sessionOk($chk)) {
        return 'sitzung';
    }
    if ($csrfIst === '' || !hash_equals($csrfSoll, $csrfIst)) {
        return 'csrf';
    }
    return '';
}

function settings_charts_speichern(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer, array $cfg, array $post, int $now
): string {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return $vor;
    }
    $werte = array();
    foreach (FM\Chart::FELDER as $f) {
        $roh = trim((string)($post[$f] ?? ''));
        if ($roh === '') {
            continue;
        }

        $werte[$f] = (ctype_digit($roh) && strlen($roh) <= 9) ? (int)$roh : $roh;
    }
    $r = FM\Ui\ChartsEinstellungen::globalSpeichern($pdo, $chk, $wer, $cfg, $werte, $now);
    if ($r['ok']) {
        return 'charts_ok';
    }
    return in_array($r['code'], array('ungueltig', 'lizenz'), true) ? 'charts_' . $r['code'] : $r['code'];
}

function settings_vorpruefung_eigenes_konto(
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId
): string {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return $vor;
    }
    $eigene = isset($wer['id']) ? (int)$wer['id'] : 0;
    if ($eigene <= 0 || $eigene !== $userId) {
        return 'fremdes_konto';
    }
    return '';
}

function settings_standort_sperre(?array $ca, int $belegt, int $now): string
{
    if ($ca === null) {
        return '';
    }
    if ((isset($ca['nbf']) && $now < (int)$ca['nbf']) || (isset($ca['exp']) && $now > (int)$ca['exp'])) {
        return 'standort_lizenz_abgelaufen';
    }
    if (isset($ca['max_standorte']) && $belegt >= (int)$ca['max_standorte']) {
        return 'standortgrenze';
    }
    return '';
}

function settings_standort_anlegen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $name,
    string $baseUrl,
    string $caCert,
    string $srvChain,
    int $now,
    string $tresorJson = '',
    string $siteIdVorgabe = ''
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'meldung' => '', 'deploy_code' => '', 'expires' => 0, 'name_vergeben' => false);

    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        $leer['fehlercode'] = 'berechtigung';
        $leer['meldung']    = 'Dafür fehlt die Berechtigung.';
        return $leer;
    }

    $name = trim($name);
    if ($name === '') {
        $leer['fehlercode'] = 'name';
        $leer['meldung']    = 'Bitte einen Namen fuer den Standort angeben.';
        return $leer;
    }

    $vergebenAn = (new FM\Store($pdo))->siteIdByName($name);
    $nameVergeben = $vergebenAn !== null;

    if ($vergebenAn !== null && count((new FM\Store($pdo))->geraete($vergebenAn)) > 1) {
        $leer['fehlercode'] = 'mehrere_gateways';
        return $leer;
    }

    $baseUrlTrim = trim($baseUrl);
    if ($baseUrlTrim === '') {
        $leer['fehlercode'] = 'keine_base_url';
        $leer['meldung']    = 'In config.php ist keine base_url gesetzt - ohne sie lässt sich kein brauchbarer Bereitstellungscode bauen.';
        return $leer;
    }

    $caCertAufgeloest = settings_ca_cert_ermitteln($caCert, $srvChain);
    if ($caCertAufgeloest === '') {
        $leer['fehlercode'] = 'kein_ca_cert';
        $leer['meldung']    = 'Weder ca_cert noch eine lesbare srv_chain in config.php - der Agent würde den Code ablehnen.';
        return $leer;
    }

    if (!$nameVergeben) {
        try {
            $caPayload = FM\Cert::decode($caCertAufgeloest);
        } catch (\Throwable $e) {
            $caPayload = null;
        }
        $sperre = settings_standort_sperre($caPayload, (int)$pdo->query('SELECT COUNT(*) FROM fm_site')->fetchColumn(), $now);
        if ($sperre !== '') {
            $leer['fehlercode'] = $sperre;
            return $leer;
        }
    }

    FM\Audit::log($pdo, $wer, 'standort_erstellen', '', $name, $now);

    $siteIdNeu = null;
    if (!$nameVergeben && $tresorJson !== '') {
        FM\Vault::verwaisteEntfernen($pdo, $now);
        $tresor = json_decode($tresorJson, true);
        if (!is_array($tresor) || !FM\Vault::kennungFrei($pdo, $siteIdVorgabe)) {
            $leer['fehlercode'] = 'tresor_ungueltig';
            return $leer;
        }
        FM\Audit::log($pdo, $wer, 'vault_einrichten', $siteIdVorgabe, $name, $now);
        $rt = FM\Vault::einrichten($pdo, $siteIdVorgabe, $tresor, $now);
        if (!$rt['ok']) {
            $leer['fehlercode'] = 'tresor_ungueltig';
            return $leer;
        }
        $siteIdNeu = $siteIdVorgabe;
    }

    $erg = settings_bereitstellungscode_erzeugen($pdo, $name, $baseUrlTrim, $caCertAufgeloest, $now, 'standort', null, null, $siteIdNeu);
    if ($erg['fehlercode'] !== '') {
        if ($siteIdNeu !== null) {
            FM\Vault::entfernen($pdo, $siteIdNeu);
        }
        $leer['fehlercode'] = $erg['fehlercode'];
        $leer['meldung']    = $erg['meldung'];
        return $leer;
    }

    return array(
        'ok' => true, 'fehlercode' => '', 'meldung' => '',
        'deploy_code' => $erg['deploy_code'], 'expires' => $erg['expires'],
        'name_vergeben' => $nameVergeben,
    );
}

function settings_gateway_code(
    PDO $pdo, array $chk, string $csrfSoll, string $csrfIst, array $wer,
    string $weg, string $zielSite, string $zielGeraet,
    string $baseUrl, string $caCert, string $srvChain, int $now
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'meldung' => '', 'deploy_code' => '', 'expires' => 0, 'name' => '');
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }
    if (!FM\Rollen::darf($wer, 'inhaber')) {
        $leer['fehlercode'] = 'berechtigung';
        return $leer;
    }
    $store = new FM\Store($pdo);
    $anzeige = '';
    if ($weg === 'ersetzen') {
        $g = $store->deviceById($zielGeraet);
        if (count($g) === 0) {
            $leer['fehlercode'] = 'gateway';
            return $leer;
        }
        $zielSite = (string)$g['site_id'];
        $anzeige = FM\Ui\Miniservers::loxberryName($store->siteById($zielSite, $zielGeraet));
    } elseif ($weg !== 'hinzufuegen') {
        $leer['fehlercode'] = 'fehler';
        return $leer;
    }
    $site = $store->siteById($zielSite);
    if (empty($site)) {
        $leer['fehlercode'] = 'standort';
        return $leer;
    }
    $baseUrlTrim = trim($baseUrl);
    if ($baseUrlTrim === '') {
        $leer['fehlercode'] = 'keine_base_url';
        return $leer;
    }
    $caCertAufgeloest = settings_ca_cert_ermitteln($caCert, $srvChain);
    if ($caCertAufgeloest === '') {
        $leer['fehlercode'] = 'kein_ca_cert';
        return $leer;
    }
    if ($weg === 'hinzufuegen') {
        try {
            $ca = FM\Cert::decode($caCertAufgeloest);
        } catch (\Throwable $e) {
            $leer['fehlercode'] = 'kein_ca_cert';
            return $leer;
        }
        $max = FM\Geraet::maxGeraete((isset($ca['tier']) && is_string($ca['tier'])) ? $ca['tier'] : '');
        if ($max > 0 && count($store->geraete($zielSite)) >= $max) {
            $leer['fehlercode'] = 'geraetegrenze';
            return $leer;
        }
        $anzeige = (string)$site['name'];
    }

    FM\Audit::log($pdo, $wer, 'gateway_code_' . $weg, $zielSite, $anzeige, $now);

    $erg = settings_bereitstellungscode_erzeugen($pdo, (string)$site['name'], $baseUrlTrim, $caCertAufgeloest, $now,
        $weg, $zielSite, $weg === 'ersetzen' ? $zielGeraet : null);
    if ($erg['fehlercode'] !== '') {
        $leer['fehlercode'] = $erg['fehlercode'];
        $leer['meldung']    = $erg['meldung'];
        return $leer;
    }
    return array('ok' => true, 'fehlercode' => '', 'meldung' => '',
        'deploy_code' => $erg['deploy_code'], 'expires' => $erg['expires'], 'name' => $anzeige);
}

function settings_bereitstellungscode_erzeugen(
    PDO $pdo, string $name, string $baseUrlTrim, string $caCertAufgeloest, int $now,
    string $modus = 'standort', ?string $zielSite = null, ?string $zielGeraet = null, ?string $siteId = null
): array {

    $gueltigBis = $now + 86400;
    $erg = FM\Ui\Enroll::createCode($pdo, $name, $gueltigBis, $now, $modus, $zielSite, $zielGeraet, $siteId);

    $deploy = settings_bereitstellungscode_bauen($baseUrlTrim, $caCertAufgeloest, $erg['code']);
    if ($deploy === '') {

        return array('fehlercode' => 'code_unvollstaendig',
            'meldung' => 'Der Bereitstellungscode ließ sich nicht vollständig bauen.',
            'deploy_code' => '', 'expires' => 0);
    }

    $pdo->prepare('UPDATE fm_enroll_token SET deploy_code = ? WHERE token_hash = ?')
        ->execute(array($deploy, hash('sha256', $erg['code'])));

    return array('fehlercode' => '', 'meldung' => '', 'deploy_code' => $deploy, 'expires' => $erg['expires']);
}

function settings_standort_code_erneuern(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $baseUrl,
    string $caCert,
    string $srvChain,
    int $now
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'meldung' => '', 'deploy_code' => '', 'expires' => 0);

    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }
    if (!FM\Rollen::darf($wer, 'inhaber')) {
        $leer['fehlercode'] = 'berechtigung';
        $leer['meldung']    = 'Dafür fehlt die Berechtigung.';
        return $leer;
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        $leer['fehlercode'] = 'standort';
        return $leer;
    }

    if (count($store->geraete($siteId)) > 1) {
        $leer['fehlercode'] = 'mehrere_gateways';
        return $leer;
    }

    $name = trim((string)$site['name']);
    if ($name === '') {
        $leer['fehlercode'] = 'name';
        return $leer;
    }

    $baseUrlTrim = trim($baseUrl);
    if ($baseUrlTrim === '') {
        $leer['fehlercode'] = 'keine_base_url';
        $leer['meldung']    = 'In config.php ist keine base_url gesetzt - ohne sie lässt sich kein brauchbarer Bereitstellungscode bauen.';
        return $leer;
    }
    $caCertAufgeloest = settings_ca_cert_ermitteln($caCert, $srvChain);
    if ($caCertAufgeloest === '') {
        $leer['fehlercode'] = 'kein_ca_cert';
        $leer['meldung']    = 'Weder ca_cert noch eine lesbare srv_chain in config.php - der Agent würde den Code ablehnen.';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, 'standort_code_erneuern', $siteId, $name, $now);

    $erg = settings_bereitstellungscode_erzeugen($pdo, $name, $baseUrlTrim, $caCertAufgeloest, $now);
    if ($erg['fehlercode'] !== '') {
        $leer['fehlercode'] = $erg['fehlercode'];
        $leer['meldung']    = $erg['meldung'];
        return $leer;
    }

    return array('ok' => true, 'fehlercode' => '', 'meldung' => '', 'deploy_code' => $erg['deploy_code'], 'expires' => $erg['expires']);
}

function settings_standort_rollen_speichern(PDO $pdo, int $userId, string $rolleModus, array $standortRollen): void
{
    $modusNeu = 'global';
    if ($rolleModus === 'pro_standort' && FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), FM\Rollen::LIZENZ_FEATURE)) {
        $modusNeu = 'pro_standort';
    }
    $pdo->prepare('UPDATE fm_puser SET rolle_modus = ? WHERE id = ?')->execute(array($modusNeu, $userId));

    $pdo->prepare('DELETE FROM fm_puser_site_rolle WHERE puser_id = ?')->execute(array($userId));
    if ($modusNeu === 'pro_standort') {
        $insertZuweisung = $pdo->prepare(
            'INSERT INTO fm_puser_site_rolle (puser_id, site_id, rolle) VALUES (?,?,?)'
        );
        foreach ($standortRollen as $sid => $rolleJeStandort) {
            if (!is_string($sid) || $sid === '' || !in_array($rolleJeStandort, array('betrachter', 'betrachter_backup', 'administrator'), true)) {
                continue;
            }
            $insertZuweisung->execute(array($userId, $sid, $rolleJeStandort));
        }
    }
}

function settings_nutzer_anlegen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $email,
    string $passwort,
    string $passwortWdh,
    string $rolle,
    int $now,
    string $name = '',
    array $cfg = array(),
    string $rolleModus = 'global',
    array $standortRollen = array()
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor, 'meldung' => '');
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'meldung' => 'Dafür fehlt die Berechtigung.');
    }

    FM\Audit::log($pdo, $wer, 'nutzer_anlegen', '', $email, $now);

    if (mb_strlen($passwort, 'UTF-8') < FM\Auth::MIN_LEN) {
        return array('ok' => false, 'fehlercode' => 'passwort_zu_kurz',
            'meldung' => 'Das Passwort muss mindestens ' . FM\Auth::MIN_LEN . ' Zeichen lang sein.');
    }
    if ($passwort !== $passwortWdh) {
        return array('ok' => false, 'fehlercode' => 'passwort_wiederholung',
            'meldung' => 'Die Wiederholung stimmt nicht mit dem Passwort überein.');
    }

    $r = FM\Auth::createUser($pdo, $email, $passwort, $rolle, $now, $name, $cfg);
    if (!$r['ok']) {
        $meldung = ($r['error'] === 'passwort_zu_kurz')
            ? 'Das Passwort muss mindestens ' . FM\Auth::MIN_LEN . ' Zeichen lang sein.'
            : 'Diese E-Mail-Adresse ist bereits vergeben.';
        return array('ok' => false, 'fehlercode' => $r['error'], 'meldung' => $meldung);
    }
    settings_standort_rollen_speichern($pdo, (int)$r['id'], $rolleModus, $standortRollen);
    return array('ok' => true, 'fehlercode' => '', 'meldung' => '');
}

function settings_passwort_aendern(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    string $aktuelles,
    string $neu,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor, 'meldung' => '');
    }

    $istSelbst = isset($wer['id']) && (int)$wer['id'] === $userId;

    if (!$istSelbst && !FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'meldung' => 'Dafür fehlt die Berechtigung.');
    }

    if ($istSelbst) {
        $email    = isset($wer['email']) ? (string)$wer['email'] : '';
        $herkunft = isset($wer['herkunft']) ? (string)$wer['herkunft'] : '';
        $pruef    = FM\Auth::verify($pdo, $email, $aktuelles, $herkunft, $now);
        if (!$pruef['ok']) {
            return array(
                'ok' => false, 'fehlercode' => 'aktuelles_passwort',
                'meldung' => 'Das aktuelle Passwort ist falsch.',
            );
        }
    }

    FM\Audit::log($pdo, $wer, 'passwort_aendern', '', 'user:' . $userId, $now);

    if (!FM\Auth::setPassword($pdo, $userId, $neu, $now)) {
        return array(
            'ok' => false, 'fehlercode' => 'passwort_zu_kurz',
            'meldung' => 'Das Passwort muss mindestens ' . FM\Auth::MIN_LEN . ' Zeichen lang sein.',
        );
    }
    return array('ok' => true, 'fehlercode' => '', 'meldung' => '');
}

function settings_zurueck_pfad(string $zurueck): string
{
    if ($zurueck === '' || $zurueck[0] !== '/' || strpos($zurueck, '//') === 0 || strpos($zurueck, '://') !== false) {
        return 'index.php';
    }
    return $zurueck;
}

function settings_sprache_speichern(PDO $pdo, array $wer, string $sprache): bool
{
    $userId = isset($wer['id']) ? (int)$wer['id'] : 0;
    if ($userId <= 0 || !FM\Lang::spracheSetzen($pdo, $userId, $sprache)) {
        return false;
    }
    FM\Ui\Layout::spracheCookie($sprache);
    return true;
}

function settings_eigenes_konto_bearbeiten(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $name,
    string $email,
    string $aktuelles,
    string $neuesPasswort,
    string $neuesPasswortWdh,
    string $zweiFaktorCode,
    string $sid,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    $userId = isset($wer['id']) ? (int)$wer['id'] : 0;
    if ($userId <= 0) {
        return array('ok' => false, 'fehlercode' => 'sitzung');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }
    $istRemoteSupport = FM\Auth::istRemoteSupport((string)$ziel['email']);

    if ($neuesPasswort !== '') {
        if (mb_strlen($neuesPasswort, 'UTF-8') < FM\Auth::MIN_LEN) {
            return array('ok' => false, 'fehlercode' => 'passwort_zu_kurz');
        }
        if ($neuesPasswort !== $neuesPasswortWdh) {
            return array('ok' => false, 'fehlercode' => 'passwort_wiederholung');
        }
        $herkunft = isset($wer['herkunft']) ? (string)$wer['herkunft'] : '';
        $pruef = FM\Auth::verify($pdo, (string)$ziel['email'], $aktuelles, $herkunft, $now);
        if (!$pruef['ok']) {
            return array('ok' => false, 'fehlercode' => 'aktuelles_passwort');
        }
    }

    $emailNeu = $istRemoteSupport ? (string)$ziel['email'] : trim($email);
    $emailAendertSich = ($emailNeu !== (string)$ziel['email']);
    $aktuellerMfaTyp = (string)$ziel['mfa_typ'];

    if ($emailAendertSich && $aktuellerMfaTyp === 'totp') {
        if ($zweiFaktorCode === '') {
            return array('ok' => false, 'fehlercode' => 'zwei_faktor_noetig');
        }
        $codeOk = !empty($ziel['totp_secret']) && FM\Totp::check((string)$ziel['totp_secret'], $zweiFaktorCode, $now);
        if (!$codeOk) {
            return array('ok' => false, 'fehlercode' => 'code');
        }
    } elseif ($emailAendertSich && $aktuellerMfaTyp === 'email') {
        FM\Audit::log($pdo, $wer, 'eigenes_konto_bearbeiten', '', 'user:' . $userId, $now);
        $r = FM\Auth::updateStammdaten($pdo, $userId, $name, (string)$ziel['email']);
        if (!$r['ok']) {
            return array('ok' => false, 'fehlercode' => $r['error']);
        }
        if ($neuesPasswort !== '') {
            FM\Auth::setPassword($pdo, $userId, $neuesPasswort, $now);
        }
        return array('ok' => true, 'fehlercode' => '', 'email_bestaetigung_noetig' => $emailNeu);
    }

    FM\Audit::log($pdo, $wer, 'eigenes_konto_bearbeiten', '', 'user:' . $userId, $now);

    $r = FM\Auth::updateStammdaten($pdo, $userId, $name, $emailNeu);
    if (!$r['ok']) {
        return array('ok' => false, 'fehlercode' => $r['error']);
    }

    if ($neuesPasswort !== '') {
        FM\Auth::setPassword($pdo, $userId, $neuesPasswort, $now);
    }

    return array('ok' => true, 'fehlercode' => '');
}

function settings_eigenes_konto_email_aendern_bestaetigen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $sid,
    string $code,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    $userId = isset($wer['id']) ? (int)$wer['id'] : 0;
    if ($userId <= 0) {
        return array('ok' => false, 'fehlercode' => 'sitzung');
    }

    $zielAdresse = login_mail_code_ziel($pdo, $sid);
    if ($zielAdresse === '' || !login_mail_code_pruefen($pdo, $sid, $code, $now)) {
        return array('ok' => false, 'fehlercode' => 'code');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }

    FM\Audit::log($pdo, $wer, 'eigenes_konto_email_geaendert', '', 'user:' . $userId, $now);
    $r = FM\Auth::updateStammdaten($pdo, $userId, (string)$ziel['name'], $zielAdresse);
    if (!$r['ok']) {
        return array('ok' => false, 'fehlercode' => $r['error']);
    }

    return array('ok' => true, 'fehlercode' => '');
}

function settings_security_config_speichern(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    array $eingabe,
    array $cfgFallback,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (FM\SecurityConfig::locked($cfgFallback)) {
        return array('ok' => false, 'fehlercode' => 'gesperrt');
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    FM\Audit::log($pdo, $wer, 'security_config', '', '', $now);

    $erzwingen = (string)($eingabe['zwei_faktor_erzwingen'] ?? '') === '1';
    FM\SecurityConfig::persist($pdo, array(
        'email_2fa_erlaubt'      => (string)($eingabe['email_2fa_erlaubt'] ?? '') === '1',
        'totp_2fa_erlaubt'       => (string)($eingabe['totp_2fa_erlaubt'] ?? '') === '1',
        'zwei_faktor_erzwingen'  => $erzwingen,
    ));

    FM\Auth::syncRemoteSupportMfa($pdo, !empty(FM\SecurityConfig::load($pdo)['email_2fa_erlaubt']));

    if ($erzwingen) {
        $betroffen = FM\Auth::erzwingeEmailFuerBestehende($pdo);
        if ($betroffen > 0) {
            FM\Audit::log($pdo, $wer, 'mfa_erzwingen_rueckwirkend', '', (string)$betroffen . ' Nutzer', $now);
        }
    }

    return array('ok' => true, 'fehlercode' => '');
}

function settings_nutzer_rolle_setzen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    string $neueRolle,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    if (isset($wer['id']) && (int)$wer['id'] === $userId) {
        return array('ok' => false, 'fehlercode' => 'selbst');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }

    $rolleNeu = isset(FM\Rollen::RANG[$neueRolle]) ? $neueRolle : 'betrachter';

    if ((string)$ziel['rolle'] === 'inhaber' && $rolleNeu !== 'inhaber') {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM fm_puser WHERE rolle = 'inhaber' AND state = 'active' AND id != ?"
        );
        $st->execute(array($userId));
        if ((int)$st->fetchColumn() < 1) {
            return array('ok' => false, 'fehlercode' => 'letzter_inhaber');
        }
    }

    FM\Audit::log($pdo, $wer, 'nutzer_rolle', '', 'user:' . $userId . ' -> ' . $rolleNeu, $now);

    $pdo->prepare('UPDATE fm_puser SET rolle = ? WHERE id = ?')->execute(array($rolleNeu, $userId));

    return array('ok' => true, 'fehlercode' => '');
}

function settings_nutzer_aktivieren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    int $now,
    array $cfg = array()
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor, 'passwort' => '');
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'passwort' => '');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer', 'passwort' => '');
    }

    FM\Audit::log($pdo, $wer, 'nutzer_aktivieren', '', 'user:' . $userId, $now);
    $passwort = FM\Auth::aktivieren($pdo, $userId, $cfg);

    return array('ok' => true, 'fehlercode' => '', 'passwort' => $passwort);
}

function settings_nutzer_deaktivieren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    if (isset($wer['id']) && (int)$wer['id'] === $userId) {
        return array('ok' => false, 'fehlercode' => 'selbst');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }

    if ((string)$ziel['rolle'] === 'inhaber' && (string)$ziel['state'] === 'active') {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM fm_puser WHERE rolle = 'inhaber' AND state = 'active' AND id != ?"
        );
        $st->execute(array($userId));
        if ((int)$st->fetchColumn() < 1) {
            return array('ok' => false, 'fehlercode' => 'letzter_inhaber');
        }
    }

    FM\Audit::log($pdo, $wer, 'nutzer_deaktivieren', '', 'user:' . $userId, $now);
    FM\Auth::deaktivieren($pdo, $userId);

    return array('ok' => true, 'fehlercode' => '');
}

function settings_nutzer_loeschen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    if (isset($wer['id']) && (int)$wer['id'] === $userId) {
        return array('ok' => false, 'fehlercode' => 'selbst');
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }

    if (FM\Auth::istRemoteSupport((string)$ziel['email'])) {
        return array('ok' => false, 'fehlercode' => 'remotesupport');
    }

    if ((string)$ziel['rolle'] === 'inhaber' && (string)$ziel['state'] === 'active') {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM fm_puser WHERE rolle = 'inhaber' AND state = 'active' AND id != ?"
        );
        $st->execute(array($userId));
        if ((int)$st->fetchColumn() < 1) {
            return array('ok' => false, 'fehlercode' => 'letzter_inhaber');
        }
    }

    FM\Audit::log($pdo, $wer, 'nutzer_loeschen', '', 'user:' . $userId . ' ' . (string)$ziel['email'], $now);
    FM\Auth::loeschen($pdo, $userId);

    return array('ok' => true, 'fehlercode' => '');
}

function settings_nutzer_bearbeiten(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    string $name,
    string $email,
    string $neueRolle,
    bool $neuAktiv,
    string $neuesPasswort,
    string $neuesPasswortWdh,
    int $now,
    array $cfg = array(),
    string $rolleModus = 'global',
    array $standortRollen = array()
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'passwort' => '');

    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        $leer['fehlercode'] = 'berechtigung';
        return $leer;
    }

    if (isset($wer['id']) && (int)$wer['id'] === $userId) {
        $leer['fehlercode'] = 'selbst';
        return $leer;
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (empty($ziel)) {
        $leer['fehlercode'] = 'nutzer';
        return $leer;
    }

    $istRemoteSupport = FM\Auth::istRemoteSupport((string)$ziel['email']);
    $rolleNeu = isset(FM\Rollen::RANG[$neueRolle]) ? $neueRolle : 'betrachter';
    $warAktiv = (isset($ziel['state']) ? (string)$ziel['state'] : 'active') === 'active';

    $verliertInhaberstatus = ((string)$ziel['rolle'] === 'inhaber' && $warAktiv)
        && ($rolleNeu !== 'inhaber' || !$neuAktiv);
    if ($verliertInhaberstatus) {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM fm_puser WHERE rolle = 'inhaber' AND state = 'active' AND id != ?"
        );
        $st->execute(array($userId));
        if ((int)$st->fetchColumn() < 1) {
            $leer['fehlercode'] = 'letzter_inhaber';
            return $leer;
        }
    }

    if ($istRemoteSupport) {
        $neuesPasswort = '';
    }
    if ($neuesPasswort !== '') {
        if (mb_strlen($neuesPasswort, 'UTF-8') < FM\Auth::MIN_LEN) {
            $leer['fehlercode'] = 'passwort_zu_kurz';
            return $leer;
        }
        if ($neuesPasswort !== $neuesPasswortWdh) {
            $leer['fehlercode'] = 'passwort_wiederholung';
            return $leer;
        }
    }

    FM\Audit::log($pdo, $wer, 'nutzer_bearbeiten', '', 'user:' . $userId, $now);

    $emailNeu = $istRemoteSupport ? (string)$ziel['email'] : $email;
    $r = FM\Auth::updateStammdaten($pdo, $userId, $name, $emailNeu);
    if (!$r['ok']) {
        $leer['fehlercode'] = $r['error'];
        return $leer;
    }

    if ($rolleNeu !== (string)$ziel['rolle']) {
        $pdo->prepare('UPDATE fm_puser SET rolle = ? WHERE id = ?')->execute(array($rolleNeu, $userId));
    }

    settings_standort_rollen_speichern($pdo, $userId, $rolleModus, $standortRollen);

    $neuesKlartextPasswort = '';
    if ($neuAktiv !== $warAktiv) {
        if ($neuAktiv) {
            $neuesKlartextPasswort = FM\Auth::aktivieren($pdo, $userId, $cfg);
        } else {
            FM\Auth::deaktivieren($pdo, $userId);
        }
    }

    if ($neuesPasswort !== '') {
        FM\Auth::setPassword($pdo, $userId, $neuesPasswort, $now);
    }

    return array('ok' => true, 'fehlercode' => '', 'passwort' => $neuesKlartextPasswort);
}

function settings_nutzer_roh(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT * FROM fm_puser WHERE id = ?');
    $st->execute(array($id));
    $row = $st->fetch();
    return $row ? $row : array();
}

function settings_totp_start(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    int $now,
    array $cfg = array()
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'secret' => '', 'uri' => '', 'gruppen' => '');

    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }

    if (empty(FM\SecurityConfig::loadEffective($pdo, $cfg)['totp_2fa_erlaubt'])) {
        $leer['fehlercode'] = 'totp_gesperrt';
        return $leer;
    }

    $user = settings_nutzer_roh($pdo, $userId);
    if (empty($user)) {
        $leer['fehlercode'] = 'nutzer';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, 'mfa_totp_start', '', 'user:' . $userId, $now);

    $secret = FM\Totp::secret();
    $pdo->prepare('UPDATE fm_puser SET totp_secret = ? WHERE id = ?')->execute(array($secret, $userId));

    return array(
        'ok' => true, 'fehlercode' => '', 'secret' => $secret,
        'uri' => FM\Totp::uri($secret, (string)$user['email'], 'SmartFleet'),
        'gruppen' => FM\Totp::gruppen($secret),
    );
}

function settings_totp_bestaetigen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    string $code,
    int $now,
    array $cfg = array()
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'recovery' => array());

    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }

    if (empty(FM\SecurityConfig::loadEffective($pdo, $cfg)['totp_2fa_erlaubt'])) {
        $leer['fehlercode'] = 'totp_gesperrt';
        return $leer;
    }

    $user = settings_nutzer_roh($pdo, $userId);
    if (empty($user) || empty($user['totp_secret'])) {
        $leer['fehlercode'] = 'kein_secret';
        return $leer;
    }

    if (!FM\Totp::check((string)$user['totp_secret'], $code, $now)) {
        $leer['fehlercode'] = 'code';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, 'mfa_enable', '', 'totp user:' . $userId, $now);

    $rec = settings_recovery_erzeugen();
    $pdo->prepare('UPDATE fm_puser SET mfa_typ = \'totp\', recovery = ? WHERE id = ?')
        ->execute(array($rec['hash_csv'], $userId));

    return array('ok' => true, 'fehlercode' => '', 'recovery' => $rec['raw']);
}

function settings_email_mfa_start(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    array $cfg,
    string $sid,
    int $now,
    ?callable $sender = null
): array {
    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (empty(FM\SecurityConfig::loadEffective($pdo, $cfg)['email_2fa_erlaubt'])) {
        return array('ok' => false, 'fehlercode' => 'email_2fa_gesperrt');
    }

    $user = settings_nutzer_roh($pdo, $userId);
    if (empty($user)) {
        return array('ok' => false, 'fehlercode' => 'nutzer');
    }

    $mailCfg = FM\MailConfig::load($pdo);
    if (empty($mailCfg['probed_ok'])) {
        return array('ok' => false, 'fehlercode' => 'mail_nicht_geprueft');
    }

    FM\Audit::log($pdo, $wer, 'mfa_email_start', '', 'user:' . $userId, $now);

    login_mail_code_senden($pdo, $cfg, $user, $sid, $now, $sender);

    return array('ok' => true, 'fehlercode' => '');
}

function settings_email_mfa_bestaetigen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    string $sid,
    string $code,
    int $now,
    array $cfg = array()
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'recovery' => array());

    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }

    if (empty(FM\SecurityConfig::loadEffective($pdo, $cfg)['email_2fa_erlaubt'])) {
        $leer['fehlercode'] = 'email_2fa_gesperrt';
        return $leer;
    }

    $user = settings_nutzer_roh($pdo, $userId);
    if (empty($user)) {
        $leer['fehlercode'] = 'nutzer';
        return $leer;
    }

    if (!login_mail_code_pruefen($pdo, $sid, $code, $now)) {
        $leer['fehlercode'] = 'code';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, 'mfa_enable', '', 'email user:' . $userId, $now);

    $rec = settings_recovery_erzeugen();
    $pdo->prepare("UPDATE fm_puser SET mfa_typ = 'email', mfa_mail = NULL, recovery = ? WHERE id = ?")
        ->execute(array($rec['hash_csv'], $userId));

    return array('ok' => true, 'fehlercode' => '', 'recovery' => $rec['raw']);
}

function settings_mfa_deaktivieren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    int $now,
    array $cfg = array()
): array {
    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    $ziel = settings_nutzer_roh($pdo, $userId);
    if (!empty($ziel) && (string)$ziel['mfa_typ'] === 'email'
        && !empty(FM\SecurityConfig::loadEffective($pdo, $cfg)['zwei_faktor_erzwingen'])
    ) {
        return array('ok' => false, 'fehlercode' => 'zwei_faktor_erzwungen');
    }

    FM\Audit::log($pdo, $wer, 'mfa_disable', '', 'user:' . $userId, $now);

    $pdo->prepare('UPDATE fm_puser SET mfa_typ = \'\', totp_secret = NULL, mfa_mail = NULL, recovery = NULL WHERE id = ?')
        ->execute(array($userId));

    return array('ok' => true, 'fehlercode' => '');
}

function settings_mail_config_speichern(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    array $eingabe,
    array $cfgFallback,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (FM\MailConfig::locked($cfgFallback)) {
        return array('ok' => false, 'fehlercode' => 'gesperrt');
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    FM\Audit::log($pdo, $wer, 'mail_config', '', '', $now);

    $bisher        = FM\MailConfig::load($pdo);
    $neuesPasswort = isset($eingabe['smtp_pass']) ? (string)$eingabe['smtp_pass'] : '';
    $neuerHost     = isset($eingabe['smtp_host']) ? trim((string)$eingabe['smtp_host']) : '';
    $neuerUser     = isset($eingabe['smtp_user']) ? trim((string)$eingabe['smtp_user']) : '';

    $passwort = '';
    if ($neuerHost !== '' && $neuerUser !== '') {
        $passwort = ($neuesPasswort !== '')
            ? $neuesPasswort
            : (isset($bisher['smtp_pass']) ? (string)$bisher['smtp_pass'] : '');
    }

    $weg = (isset($eingabe['weg']) && $eingabe['weg'] === 'smtp') ? 'smtp' : 'sendmail';
    $vers = isset($eingabe['smtp_verschluesselung']) ? (string)$eingabe['smtp_verschluesselung'] : '';
    if (!in_array($vers, array('keine', 'starttls', 'ssl'), true)) {
        $vers = 'starttls';
    }

    $cfg = array(
        'from'      => isset($eingabe['from']) ? trim((string)$eingabe['from']) : '',
        'weg'       => $weg,
        'smtp_host' => $neuerHost,
        'smtp_port' => isset($eingabe['smtp_port']) && is_numeric($eingabe['smtp_port']) ? (int)$eingabe['smtp_port'] : 587,
        'smtp_user' => $neuerUser,
        'smtp_pass' => $passwort,
        'smtp_verschluesselung' => $vers,
        'probed_ok' => false,
    );
    FM\MailConfig::persist($pdo, $cfg);

    return array('ok' => true, 'fehlercode' => '');
}

function settings_mail_probe(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    array $cfgFallback,
    string $an,
    int $now,
    ?callable $prober = null
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor, 'error' => '');
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'error' => '');
    }

    $an = trim($an);
    if ($an === '' || filter_var($an, FILTER_VALIDATE_EMAIL) === false) {
        return array('ok' => false, 'fehlercode' => 'mail', 'error' => '');
    }

    $mailerCfg = FM\MailConfig::effective($pdo, $cfgFallback);

    FM\Audit::log($pdo, $wer, 'mail_probe', '', $an, $now);

    $lauf = ($prober !== null) ? $prober : array('FM\\Mailer', 'probe');
    $baseUrl = isset($cfgFallback['base_url']) ? (string)$cfgFallback['base_url'] : '';
    $partner = FM\MailConfig::partnerName($pdo);
    $res  = FM\Lang::mitSprache(FM\Lang::fuerAdresse($pdo, $an, FM\Lang::aktuell()), function () use ($lauf, $mailerCfg, $an, $baseUrl, $partner) {
        return call_user_func($lauf, $mailerCfg, $an, '', $baseUrl, $partner);
    });

    if (!empty($res['ok'])) {
        $cfg = FM\MailConfig::load($pdo);
        $cfg['probed_ok'] = true;
        FM\MailConfig::persist($pdo, $cfg);
        return array('ok' => true, 'fehlercode' => '', 'error' => '');
    }
    return array('ok' => false, 'fehlercode' => 'versand', 'error' => isset($res['error']) ? (string)$res['error'] : '');
}

function settings_mail_speichern_und_testen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    array $eingabe,
    array $cfgFallback,
    int $now,
    ?callable $prober = null
): array {
    if (!FM\MailConfig::locked($cfgFallback)) {
        $gespeichert = settings_mail_config_speichern($pdo, $chk, $csrfSoll, $csrfIst, $wer, $eingabe, $cfgFallback, $now);
        if (!$gespeichert['ok']) {
            return array('ok' => false, 'fehlercode' => $gespeichert['fehlercode'], 'error' => '');
        }
    }

    $effektiv = FM\MailConfig::effective($pdo, $cfgFallback);
    $an = isset($effektiv['from']) ? (string)$effektiv['from'] : '';
    return settings_mail_probe($pdo, $chk, $csrfSoll, $csrfIst, $wer, $cfgFallback, $an, $now, $prober);
}

function settings_bereitstellungscode_loeschen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $tokenHash,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    FM\Audit::log($pdo, $wer, 'bereitstellungscode_loeschen', '', $tokenHash, $now);

    $pdo->prepare('DELETE FROM fm_enroll_token WHERE token_hash = ? AND used_at IS NULL')
        ->execute(array($tokenHash));

    FM\Vault::verwaisteEntfernen($pdo, $now);

    return array('ok' => true, 'fehlercode' => '');
}

function settings_standorte_liste(PDO $pdo): array
{
    $zeilen = $pdo->query(
        'SELECT s.id, s.name, s.state, '
        . '(SELECT COUNT(*) FROM fm_miniserver m WHERE m.site_id = s.id) AS miniserver_anzahl, '
        . '(SELECT COUNT(*) FROM fm_vault v WHERE v.site_id = s.id) AS tresor_vorhanden '
        . 'FROM fm_site s ORDER BY s.name'
    )->fetchAll();

    $folgen = FM\Ui\Loeschfolgen::standorte($pdo, array_map(function (array $z): string { return (string)$z['id']; }, $zeilen));
    $tresorZuletzt = FM\Ui\Loeschfolgen::tresorZuletzt($pdo);

    $gateways = array();
    $store = new FM\Store($pdo);
    foreach ($pdo->query('SELECT id, site_id FROM fm_device ORDER BY created_at, id')->fetchAll() as $g) {
        $gateways[(string)$g['site_id']][] = array('id' => (string)$g['id'],
            'name' => FM\Ui\Miniservers::loxberryName($store->siteById((string)$g['site_id'], (string)$g['id'])));
    }
    foreach ($zeilen as $i => $z) {
        $zeilen[$i]['folgen'] = $folgen[(string)$z['id']];
        $zeilen[$i]['tresor_zuletzt'] = isset($tresorZuletzt[(string)$z['id']]) ? $tresorZuletzt[(string)$z['id']] : 0;
        $zeilen[$i]['gateways'] = isset($gateways[(string)$z['id']]) ? $gateways[(string)$z['id']] : array();
    }
    return $zeilen;
}

function settings_standort_bearbeiten(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $name,
    bool $neuAktiv,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return array('ok' => false, 'fehlercode' => 'standort');
    }

    $name = trim($name);
    if ($name === '') {
        return array('ok' => false, 'fehlercode' => 'name');
    }

    FM\Audit::log($pdo, $wer, 'standort_bearbeiten', $siteId, ($neuAktiv ? 'aktiv' : 'deaktiviert'), $now);

    $store->renameSite($siteId, $name);
    $store->setSiteState($siteId, $neuAktiv ? 'active' : 'inactive');

    return array('ok' => true, 'fehlercode' => '');
}

function settings_standort_loeschen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    string $backupDir,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return array('ok' => false, 'fehlercode' => 'standort');
    }

    $alteBackupNamen = $pdo->prepare('SELECT name FROM fm_backup WHERE site_id = ?');
    $alteBackupNamen->execute(array($siteId));
    $alteDateien = $alteBackupNamen->fetchAll(PDO::FETCH_COLUMN);
    $laufendeUploads = $pdo->prepare('SELECT tmp_name FROM fm_backup_upload WHERE site_id = ?');
    $laufendeUploads->execute(array($siteId));
    $alteDateien = array_merge($alteDateien, $laufendeUploads->fetchAll(PDO::FETCH_COLUMN));

    FM\Audit::log($pdo, $wer, 'standort_loeschen', $siteId, (string)$site['name'], $now);
    $store->deleteSite($siteId);

    if ($backupDir !== '') {
        $bs = new FM\BackupStore($backupDir);
        foreach ($alteDateien as $n) {
            $bs->remove((string)$n);
        }

        $bs->removeSiteTree($siteId);
    }

    return array('ok' => true, 'fehlercode' => '');
}

function settings_offene_bereitstellungscodes(PDO $pdo, int $now): array
{
    $st = $pdo->prepare(
        'SELECT token_hash, site_name, deploy_code, expires_at, modus, ziel_geraet FROM fm_enroll_token '
        . 'WHERE used_at IS NULL AND expires_at > ? AND deploy_code IS NOT NULL '
        . 'ORDER BY created_at DESC'
    );
    $st->execute(array($now));

    $store = new FM\Store($pdo);
    $aus = array();
    foreach ($st->fetchAll() as $oc) {
        $modus = isset($oc['modus']) ? (string)$oc['modus'] : '';
        $gateway = '';
        if ($modus === 'ersetzen') {
            $d = $store->deviceById((string)$oc['ziel_geraet']);
            $gateway = count($d) > 0 ? (string)$d['name'] : '';
        } elseif ($modus === 'hinzufuegen') {
            $gateway = FM\Lang::t('einstellungen.standort.gateway_neu');
        } else {
            $vorhanden = $store->siteIdByName(trim((string)$oc['site_name']));
            $primaer = $vorhanden !== null ? $store->primaerGeraet($vorhanden) : null;
            $gateway = $primaer !== null ? (string)$primaer['name'] : '';
        }
        $oc['gateway'] = $gateway;
        $aus[] = $oc;
    }
    return $aus;
}

function settings_partner_laden(PDO $pdo): array
{
    $row = $pdo->query('SELECT * FROM fm_partner LIMIT 1')->fetch();
    if (!$row) {
        return array();
    }
    $row['_standorte'] = (int)$pdo->query('SELECT COUNT(*) FROM fm_site')->fetchColumn();
    return $row;
}

function settings_notzugang_beenden(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    FM\Audit::log($pdo, $wer, 'notzugang_beenden', '', '', $now);

    $userId = isset($wer['id']) ? (int)$wer['id'] : 0;
    FM\Notzugang::beenden($pdo, $userId, $now);

    return array('ok' => true, 'fehlercode' => '');
}

function settings_lizenz_neue_srv_chain(string $srvChainAlt, string $caCertNeu): ?string
{
    $teile = explode('~', $srvChainAlt, 2);
    if (count($teile) !== 2 || $teile[0] === '') {
        return null;
    }
    return $teile[0] . '~' . $caCertNeu;
}

function settings_lizenz_config_patchen(string $inhalt, string $caCertNeu, string $srvChainNeu): ?string
{
    foreach (array('ca_cert' => $caCertNeu, 'srv_chain' => $srvChainNeu) as $feld => $wert) {
        $muster = '/([\'"])' . preg_quote($feld, '/') . '\1(\s*=>\s*)\'(?:[^\'\\\\]|\\\\.)*\'/';

        if (preg_match_all($muster, $inhalt) !== 1) {
            return null;
        }
        $ersatzWert = var_export($wert, true);
        $inhalt = preg_replace_callback(
            $muster,
            function (array $treffer) use ($feld, $ersatzWert) {
                return "'" . $feld . "'" . $treffer[2] . $ersatzWert;
            },
            $inhalt
        );
        if ($inhalt === null) {
            return null;
        }
    }
    return $inhalt;
}

function settings_lizenz_aus_bereitstellungscode(string $code): ?string
{
    try {
        $json = FM\B64::decode(substr($code, 4));
    } catch (\Throwable $e) {
        return null;
    }
    $daten = json_decode($json, true);
    if (!is_array($daten) || !isset($daten['ca_cert']) || !is_string($daten['ca_cert']) || $daten['ca_cert'] === '') {
        return null;
    }
    return $daten['ca_cert'];
}

function settings_lizenz_pruefen(
    string $eingefuegt, string $partnerId, string $pubAlt, int $now, ?array $roots = null
): array {

    $cert = preg_replace('/\s+/', '', $eingefuegt) ?? '';
    if ($cert === '') {
        return array('ok' => false, 'fehlercode' => 'lizenz_leer', 'cert' => '', 'stufe' => '');
    }

    if (strpos($cert, 'PM1-') === 0) {
        $entpackt = settings_lizenz_aus_bereitstellungscode($cert);
        if ($entpackt === null) {
            return array('ok' => false, 'fehlercode' => 'lizenz_ungueltig', 'cert' => $cert, 'stufe' => '');
        }
        $cert = $entpackt;
    }

    try {
        $payload = FM\Cert::decode($cert);
    } catch (\Throwable $e) {
        return array('ok' => false, 'fehlercode' => 'lizenz_ungueltig', 'cert' => $cert, 'stufe' => '');
    }
    if ($payload['typ'] !== 'ca') {
        return array('ok' => false, 'fehlercode' => 'lizenz_ungueltig', 'cert' => $cert, 'stufe' => '');
    }
    $roots = $roots ?? FM\Roots::all();
    if (!isset($roots[$payload['iss']]) || !FM\Cert::verifyOne($cert, $roots[$payload['iss']])) {
        return array('ok' => false, 'fehlercode' => 'lizenz_signatur', 'cert' => $cert, 'stufe' => '');
    }
    if ($now < (int)$payload['nbf']) {
        return array('ok' => false, 'fehlercode' => 'lizenz_noch_nicht_gueltig', 'cert' => $cert, 'stufe' => '');
    }
    if ($now > (int)$payload['exp']) {
        return array('ok' => false, 'fehlercode' => 'lizenz_abgelaufen', 'cert' => $cert, 'stufe' => '');
    }
    if ($payload['sub'] !== $partnerId) {
        return array('ok' => false, 'fehlercode' => 'lizenz_partner', 'cert' => $cert, 'stufe' => '');
    }
    if ($payload['pub'] !== $pubAlt) {
        return array('ok' => false, 'fehlercode' => 'lizenz_schluessel', 'cert' => $cert, 'stufe' => '');
    }
    return array(
        'ok' => true, 'fehlercode' => '', 'cert' => $cert,
        'stufe' => isset($payload['tier']) ? (string)$payload['tier'] : '',
    );
}

function settings_lizenz_aktivieren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $eingefuegt,
    array $cfg,
    string $configPfad,
    int $now,
    ?array $roots = null
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor, 'manuell' => null);
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'manuell' => null);
    }

    $srvChainAlt = isset($cfg['srv_chain']) ? (string)$cfg['srv_chain'] : '';
    $caCertAlt   = settings_ca_cert_ermitteln(
        isset($cfg['ca_cert']) ? (string)$cfg['ca_cert'] : '', $srvChainAlt
    );
    $partnerId = isset($cfg['partner_id']) ? (string)$cfg['partner_id'] : '';
    $pubAlt    = '';
    try {
        $altPayload = FM\Cert::decode($caCertAlt);
        $pubAlt     = isset($altPayload['pub']) ? (string)$altPayload['pub'] : '';
    } catch (\Throwable $e) {

    }

    $pruef = settings_lizenz_pruefen($eingefuegt, $partnerId, $pubAlt, $now, $roots);
    if (!$pruef['ok']) {
        return array('ok' => false, 'fehlercode' => $pruef['fehlercode'], 'manuell' => null);
    }
    $caCertNeu = $pruef['cert'];

    $srvChainNeu = settings_lizenz_neue_srv_chain($srvChainAlt, $caCertNeu);
    if ($srvChainNeu === null) {
        return array('ok' => false, 'fehlercode' => 'lizenz_kette', 'manuell' => null);
    }

    $inhaltAlt = @file_get_contents($configPfad);
    if ($inhaltAlt === false) {
        return array('ok' => false, 'fehlercode' => 'lizenz_datei_lesen', 'manuell' => null);
    }
    $inhaltNeu = settings_lizenz_config_patchen($inhaltAlt, $caCertNeu, $srvChainNeu);
    if ($inhaltNeu === null) {
        return array('ok' => false, 'fehlercode' => 'lizenz_datei_muster', 'manuell' => null);
    }

    $manuellText = "    'ca_cert'    => " . var_export($caCertNeu, true) . ",\n"
                 . "    'srv_chain'  => " . var_export($srvChainNeu, true) . ",\n";

    FM\Audit::log(
        $pdo, $wer, 'lizenz_aktivieren', '',
        $pruef['stufe'] !== '' ? ('neue Stufe: ' . $pruef['stufe']) : '', $now
    );

    $basisPfad = preg_replace('/\.php$/', '', $configPfad);
    $tmpPfad   = $basisPfad . '.tmp-' . bin2hex(random_bytes(4)) . '.php';
    if (@file_put_contents($tmpPfad, $inhaltNeu) === false) {
        return array('ok' => false, 'fehlercode' => 'lizenz_nicht_schreibbar', 'manuell' => $manuellText);
    }
    try {
        FM\Config::load($tmpPfad);
    } catch (\Throwable $e) {
        @unlink($tmpPfad);
        return array('ok' => false, 'fehlercode' => 'lizenz_datei_ungueltig', 'manuell' => $manuellText);
    }

    @copy($configPfad, $basisPfad . '.bak-' . date('YmdHis') . '.php');
    if (!@rename($tmpPfad, $configPfad)) {
        @unlink($tmpPfad);
        return array('ok' => false, 'fehlercode' => 'lizenz_nicht_schreibbar', 'manuell' => $manuellText);
    }
    @chmod($configPfad, 0640);

    try {
        $st = $pdo->prepare('UPDATE fm_partner SET ca_cert = ?, srv_chain = ? WHERE id = ?');
        $st->execute(array($caCertNeu, $srvChainNeu, $partnerId));
    } catch (\Throwable $e) {

    }

    return array('ok' => true, 'fehlercode' => '', 'manuell' => null);
}

function settings_msg_banner(string $code): array
{

    switch ($code) {
        case 'ok':
        case 'nutzer_angelegt':
        case 'rolle_gesetzt':
        case 'nutzer_aktiviert':
        case 'nutzer_deaktiviert':
        case 'nutzer_geloescht':
        case 'nutzer_bearbeitet':
        case 'passwort_geaendert':
        case 'mfa_deaktiviert':
        case 'mail_config_gespeichert':
        case 'notzugang_beendet':
        case 'bereitstellungscode_geloescht':
        case 'mail_ok':
        case 'security_config_gespeichert':
        case 'lizenz_aktiviert':
        case 'charts_ok':
        case 'standort_bearbeitet':
        case 'standort_geloescht':
            return array('klasse' => 'fm-banner-info', 'text' => FM\Lang::t('einstellungen.banner.' . $code));
        case 'standort_name_vergeben':
        case 'lizenz_nicht_schreibbar':
            return array('klasse' => 'fm-banner-warn', 'text' => FM\Lang::t('einstellungen.banner.' . $code));
        case 'passwort_wiederholung':
        case 'remotesupport':
        case 'csrf':
        case 'sitzung':
        case 'fehler':
        case 'name':
        case 'keine_base_url':
        case 'kein_ca_cert':
        case 'code_unvollstaendig':
        case 'tresor_ungueltig':
        case 'email_vergeben':
        case 'passwort_zu_kurz':
        case 'aktuelles_passwort':
        case 'nutzer':
        case 'kein_secret':
        case 'mfacode':
        case 'mail':
        case 'mail_nicht_geprueft':
        case 'versand':
        case 'standort':
        case 'gateway':
        case 'geraetegrenze':
        case 'standortgrenze':
        case 'standort_lizenz_abgelaufen':
        case 'mehrere_gateways':
        case 'berechtigung':
        case 'gesperrt':
        case 'charts_ungueltig':
        case 'charts_lizenz':
        case 'selbst':
        case 'fremdes_konto':
        case 'letzter_inhaber':
        case 'email_2fa_gesperrt':
        case 'totp_gesperrt':
        case 'zwei_faktor_erzwungen':
        case 'zwei_faktor_noetig':
        case 'code':
        case 'lizenz_leer':
        case 'lizenz_ungueltig':
        case 'lizenz_signatur':
        case 'lizenz_noch_nicht_gueltig':
        case 'lizenz_abgelaufen':
        case 'lizenz_partner':
        case 'lizenz_schluessel':
        case 'lizenz_kette':
        case 'lizenz_datei_lesen':
        case 'lizenz_datei_muster':
        case 'lizenz_datei_ungueltig':
            return array('klasse' => 'fm-banner-danger', 'text' => FM\Lang::t('einstellungen.banner.' . $code));
        default:
            return array('klasse' => '', 'text' => '');
    }
}

function settings_nutzer_aktiviert_popup(string $passwort, string $email): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $inhalt = '<div class="fm-banner fm-banner-warn">' . $esc(FM\Lang::t('einstellungen.nutzer.aktiviert_warnung')) . '</div>' . "\n"
        . '<div class="fm-form-row">'
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.email'), '<input type="email" value="' . $esc($email) . '" readonly>')
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.nutzer.neues_passwort_label'), '<span class="fm-pop-kombi">'
            . '<input type="password" id="fm-nutzer-passwort-modal" value="' . $esc($passwort) . '" readonly class="fm-pop-ergebnis">'
            . '<button type="button" class="fm-btn-icon" data-pop-auge="fm-nutzer-passwort-modal" title="' . $esc(FM\Lang::t('site.vault_anzeigen')) . '" aria-label="'
            . $esc(FM\Lang::t('site.vault_anzeigen')) . '">' . FM\Ui\Layout::iconEye() . '</button>'
            . settings_kopieren_knopf('fm-nutzer-passwort-modal') . '</span>', array('tag' => 'div'))
        . '</div>' . "\n";
    return FM\Ui\Popup::karte('fm-nutzer-aktiviert-modal', FM\Lang::t('einstellungen.nutzer.aktiviert_titel'), $inhalt,
        FM\Ui\Popup::fuss('<button type="button" class="fm-btn" data-modal-schliessen>' . $esc(FM\Lang::t('kopf.schliessen')) . '</button>'),
        array('offen' => true, 'meldung' => ''));
}

function settings_code_neu_popup(string $csrf, ?array $fehler, array $standorte = array(), array $gateways = array(), ?array $vorwahl = null, string $sperre = '',
    ?array $alleNamen = null): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $t = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.' . $k)); };
    $quelle = $fehler !== null ? $fehler : ($vorwahl !== null ? $vorwahl : array());
    $weg = isset($quelle['weg']) && in_array($quelle['weg'], array('standort', 'hinzufuegen', 'ersetzen'), true) ? (string)$quelle['weg'] : 'standort';
    if ($sperre !== '' && $weg === 'standort') {
        $weg = 'hinzufuegen';
    }
    $name = isset($quelle['name']) ? (string)$quelle['name'] : '';
    $zielSite = isset($quelle['ziel_site']) ? (string)$quelle['ziel_site'] : '';
    $zielGeraet = isset($quelle['ziel_geraet']) ? (string)$quelle['ziel_geraet'] : '';

    $wege = '<div class="fm-code-wege" role="group" aria-label="' . $t('weg_label') . '">'
        . '<input type="hidden" id="fm-code-weg" name="weg" value="' . $esc($weg) . '">';
    foreach (array('standort' => 'neu', 'hinzufuegen' => 'hinzufuegen', 'ersetzen' => 'ersetzen') as $w => $k) {
        $gesperrt = $w === 'standort' && $sperre !== '';
        $wege .= '<button type="button" data-pop-segment="fm-code-weg" data-wert="' . $w . '" aria-pressed="' . ($w === $weg ? 'true' : 'false') . '"'
            . ($gesperrt ? ' disabled' : '') . '>'
            . '<strong>' . $t('weg_' . $k) . '</strong><span>' . ($gesperrt ? $esc($sperre) : $t('weg_' . $k . '_hinweis')) . '</span></button>';
    }
    $wege .= '</div>';

    $optStandorte = '<option value=""></option>';
    foreach ($standorte as $sid => $sname) {
        $optStandorte .= '<option value="' . $esc((string)$sid) . '"' . ((string)$sid === $zielSite ? ' selected' : '') . '>' . $esc((string)$sname) . '</option>';
    }
    $optGateways = '<option value=""></option>';
    foreach ($gateways as $sid => $liste) {
        $optGateways .= '<optgroup label="' . $esc(isset($standorte[$sid]) ? (string)$standorte[$sid] : (string)$sid) . '">';
        foreach ($liste as $g) {
            $optGateways .= '<option value="' . $esc((string)$g['id']) . '"' . ((string)$g['id'] === $zielGeraet ? ' selected' : '') . '>'
                . $esc((string)$g['name']) . '</option>';
        }
        $optGateways .= '</optgroup>';
    }
    $pflicht = ' ' . FM\Ui\Popup::pflicht();

    $mitTresor = $alleNamen !== null;
    $tresorTeil = '';
    if ($mitTresor) {
        $tv = function (string $k): string { return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_' . $k)); };
        $tresorTeil = '<input type="hidden" name="tresor" value="" data-np-tresor>'
            . '<input type="hidden" name="site_id" value="" data-np-site>'
            . '<div data-np-schritt="pw" hidden><p class="fm-pop-untertitel"><strong data-np-name></strong></p>'
            . '<div class="fm-banner fm-banner-info fm-pop-hinweis">' . $tv('weitergabe_kurz') . '</div>'
            . '<div class="fm-form-row">'
            . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_masterpasswort'), 'data-vault-pw', 'fm-np-pw', 'new-password',
                array('pflicht' => true, 'wuerfel' => true, 'kopieren' => true))
            . settings_vault_staerke()
            . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_masterpasswort_wdh'), 'data-vault-pw2', 'fm-np-pw2', 'new-password',
                array('pflicht' => true, 'platz' => 2, 'attr' => ' data-pop-sperre="fm-np-pw="'))
            . '</div></div>'
            . settings_vault_code_schritt('fm-np-wh');
    }
    $inhalt = '<form class="fm-pop-felder" method="post" action="settings.php" id="fm-code-neu-form">'
        . '<input type="hidden" name="aktion" value="standort_anlegen">'
        . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">'
        . '<div data-np-schritt="name">'
        . $wege
        . '<label class="fm-pop-feld-oben" data-pop-wenn="fm-code-weg=standort"><span>' . $t('name_label') . $pflicht . '</span>'
        . '<input type="text" name="name" maxlength="190" value="' . $esc($name) . '" data-pop-pflicht></label>'
        . '<label class="fm-pop-feld-oben" data-pop-wenn="fm-code-weg=hinzufuegen"><span>' . $t('ziel_standort_label') . $pflicht . '</span>'
        . '<select name="ziel_site" data-pop-pflicht>' . $optStandorte . '</select></label>'
        . '<label class="fm-pop-feld-oben" data-pop-wenn="fm-code-weg=ersetzen"><span>' . $t('ziel_gateway_label') . $pflicht . '</span>'
        . '<select name="ziel_geraet" data-pop-pflicht>' . $optGateways . '</select></label>'
        . '</div>' . $tresorTeil
        . '</form>' . "\n";
    $fuss = FM\Ui\Popup::fuss('<button type="submit" form="fm-code-neu-form" class="fm-btn" data-pop-absenden data-np-knopf>'
        . $t('erzeugen_knopf') . '</button>'
        . ($mitTresor ? '<button type="submit" form="fm-code-neu-form" class="fm-btn" data-np-fertig hidden disabled>' . $t('weiter_knopf') . '</button>' : ''));
    $overlay = '';
    if ($mitTresor) {
        $namenJson = json_encode(array_values(array_map('strval', $alleNamen)), JSON_UNESCAPED_UNICODE);
        $overlay = ' data-np-namen="' . $esc($namenJson === false ? '[]' : $namenJson) . '" data-csrf="' . $esc($csrf) . '"';
        foreach (array('erzeugen' => 'einstellungen.standort.erzeugen_knopf', 'weiter' => 'einstellungen.standort.weiter_knopf',
                       'ok' => 'einstellungen.vault_wh_ok_standort', 'arbeitet' => 'einstellungen.vault_arbeitet',
                       'fehler' => 'einstellungen.banner.tresor_ungueltig',
                       'pw-leer' => 'einstellungen.vault_pw_leer', 'pw-ungleich' => 'einstellungen.vault_pw_ungleich',
                       'pw-schwach' => 'einstellungen.vault_pw_schwach', 'pw-pruefung-fehlt' => 'einstellungen.vault_pw_pruefung_fehlt',
                       'staerke-stark' => 'einstellungen.vault_staerke_stark', 'staerke-schwach' => 'einstellungen.vault_staerke_schwach') as $a => $k) {
            $overlay .= ' data-l-' . $a . '="' . $esc($a === 'ok' ? FM\Lang::t($k, '%s') : FM\Lang::t($k)) . '"';
        }
    }
    $karte = FM\Ui\Popup::karte('fm-code-neu-modal', FM\Lang::t('einstellungen.standort.neu_titel'), $inhalt, $fuss, array(
        'breite' => 'klein',
        'klasse' => 'fm-pop-kleinform',
        'meldung' => FM\Ui\Popup::meldung(' id="fm-code-neu-fehler"', 'danger', $fehler !== null ? (string)$fehler['fehler'] : ''),
        'offen' => $fehler !== null || $vorwahl !== null,
        'overlayAttr' => $overlay,
    ));

    return str_replace('fm-pop-kleinform" role="dialog" aria-modal="true">',
        'fm-pop-kleinform" role="dialog" aria-modal="true" style="height: 540px">', $karte);
}

function settings_code_ergebnis_popup(array $e): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $name = isset($e['name']) ? (string)$e['name'] : '';
    $ok = $name !== '' ? FM\Lang::t('einstellungen.standort.code_erzeugt', $name) : FM\Lang::t('einstellungen.standort.code_erzeugt_ohne_name');

    if ($name !== '' && isset($e['weg']) && ($e['weg'] === 'hinzufuegen' || $e['weg'] === 'ersetzen')) {
        $ok = FM\Lang::t('einstellungen.standort.code_erzeugt_' . $e['weg'], $name);
    }
    $meta = !empty($e['expires'])
        ? $esc(FM\Lang::t('einstellungen.standort.spalte_laeuft_ab')) . ': ' . FM\Ui\Layout::zeit((int)$e['expires'])
            . ' · ' . $esc(FM\Lang::t('einstellungen.standort.einmal_verwendbar'))
        : $esc(FM\Lang::t('einstellungen.standort.einmal_verwendbar'));
    $inhalt = '<p class="fm-code-ergebnis-ok">' . FM\Ui\Layout::iconCheck() . $esc($ok) . '</p>' . "\n"
        . '<div class="fm-code-ergebnis">'
        . '<pre class="fm-code" id="fm-deploy-code">' . $esc((string)$e['code']) . '</pre>'
        . '<div class="fm-code-ergebnis-meta"><span>' . $meta . '</span>' . settings_kopieren_knopf('fm-deploy-code') . '</div>'
        . '</div>' . "\n";
    $hinweis = isset($e['hinweis']) ? (string)$e['hinweis'] : '';
    return FM\Ui\Popup::karte('fm-code-ergebnis-modal', FM\Lang::t('einstellungen.standort.neu_titel'), $inhalt,
        FM\Ui\Popup::fuss('<button type="button" class="fm-btn" data-modal-schliessen>' . $esc(FM\Lang::t('einstellungen.standort.fertig')) . '</button>'),
        array('breite' => 'klein', 'offen' => true, 'meldung' => FM\Ui\Popup::meldung(' id="fm-code-ergebnis-hinweis"', 'warn', $hinweis)));
}

function settings_nutzer_neu_popup(string $csrf, array $rollenAuswahl, ?array $fehler): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $w = function (string $k) use ($fehler): string { return $fehler !== null && isset($fehler[$k]) ? (string)$fehler[$k] : ''; };
    $rolleWahl = isset($rollenAuswahl[$w('rolle')]) ? $w('rolle') : (string)array_key_first($rollenAuswahl);

    $konto = FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.name'),
        '<input type="text" name="name" id="fm-na-name" value="' . $esc($w('name')) . '">');
    $konto .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.email'),
        '<input type="email" name="email" id="fm-na-email" value="' . $esc($w('email')) . '" required data-pop-pflicht>', array('pflicht' => true));

    $rolle = '';
    if (count($rollenAuswahl) > 2) {
        $rolle .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.nutzer.rolle_modus_label'),
            FM\Ui\Popup::segment('fm-na-rolle-modus', array(
                'global' => array(FM\Lang::t('einstellungen.nutzer.rolle_modus_global'), FM\Ui\Popup::icon('rolle')),
                'pro_standort' => array(FM\Lang::t('einstellungen.nutzer.rolle_modus_pro_standort'), FM\Ui\Popup::icon('pin')),
            ), $w('rolle_modus') === 'pro_standort' ? 'pro_standort' : 'global', ' name="rolle_modus"'), array('tag' => 'div'));
    }
    $optionen = '';
    foreach ($rollenAuswahl as $rWert => $rLabel) {
        $optionen .= '<option value="' . $esc((string)$rWert) . '"' . ((string)$rWert === $rolleWahl ? ' selected' : '') . '>' . $esc($rLabel) . '</option>' . "\n";
    }
    $rolle .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.rolle'),
        '<select name="rolle" id="fm-na-rolle">' . "\n" . $optionen . '</select>'
        . '<input type="hidden" name="rolle" id="fm-na-rolle-versteckt" value="' . $esc($rolleWahl) . '" disabled>',
        array('attr' => ' id="fm-na-rolle-zeile"', 'pflicht' => true));
    if (count($rollenAuswahl) > 2) {
        $rolle .= '<div id="fm-na-standort-rollen" class="fm-standort-rollen-box" hidden>' . "\n"
            . '<div id="fm-na-standort-zeilen"></div>' . "\n"
            . '<label class="fm-form-label"><span class="fm-form-label-text fm-nb-standort-zeile-label">' . FM\Ui\Popup::icon('pin')
            . $esc(FM\Lang::t('einstellungen.nutzer.standort_hinzufuegen_label')) . '</span>'
            . '<span class="fm-form-control fm-nb-standort-suche-feld">'
            . '<input type="text" id="fm-na-standort-suche" autocomplete="off" data-weitere="' . $esc(FM\Lang::t('einstellungen.nutzer.standort_weitere')) . '" placeholder="'
            . $esc(FM\Lang::t('einstellungen.nutzer.standort_hinzufuegen_platzhalter')) . '">'
            . '<div id="fm-na-standort-vorschlaege" class="fm-nb-standort-vorschlaege" hidden></div>'
            . '</span></label>' . "\n" . '</div>' . "\n";
    }

    $pw = FM\Ui\Popup::zeile(FM\Lang::t('kopf.reiter_passwort'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
        . '<input type="password" name="passwort" id="fm-na-pw" autocomplete="new-password" required data-pop-pflicht placeholder="'
        . $esc(FM\Lang::t('kopf.passwort_mindestens', FM\Auth::MIN_LEN)) . '">'
        . '<span class="fm-status-icon" aria-hidden="true"></span></span>'
        . FM\Ui\Popup::passwortKnoepfe('fm-na-pw', 'fm-na-pw-wdh') . '</span>', array('pflicht' => true));
    $pw .= FM\Ui\Popup::zeile(FM\Lang::t('kopf.passwort_wiederholen'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
        . '<input type="password" name="passwort_wdh" id="fm-na-pw-wdh" autocomplete="new-password" required data-pop-pflicht>'
        . '<span class="fm-status-icon" aria-hidden="true"></span></span>' . FM\Ui\Popup::knopfPlatz(2) . '</span>', array('pflicht' => true));

    $inhalt = FM\Ui\Popup::reiter('na', array(
        'konto' => array(FM\Lang::t('einstellungen.nutzer.reiter_konto'), FM\Ui\Popup::icon('person')),
        'rolle' => array(FM\Lang::t('einstellungen.gemeinsam.rolle'), FM\Ui\Popup::icon('rolle')),
        'passwort' => array(FM\Lang::t('kopf.reiter_passwort'), FM\Ui\Popup::icon('schluessel')),
    ));
    $inhalt .= '<form id="fm-na-form" method="post" action="settings.php" class="fm-form-row">' . "\n"
        . '<input type="hidden" name="aktion" value="nutzer_anlegen">' . "\n"
        . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">' . "\n"
        . FM\Ui\Popup::reiterInhalt('na', 'konto', $konto, true)
        . FM\Ui\Popup::reiterInhalt('na', 'rolle', $rolle, false)
        . FM\Ui\Popup::reiterInhalt('na', 'passwort', $pw, false)

        . FM\Ui\Layout::passwortPruefungSkript('fm-na-pw', 'fm-na-pw-wdh', FM\Auth::MIN_LEN, false)
        . '</form>' . "\n";
    $fuss = FM\Ui\Popup::fuss('<button type="submit" form="fm-na-form" class="fm-btn" data-pop-absenden>'
        . FM\Ui\Layout::iconPlus() . $esc(FM\Lang::t('einstellungen.nutzer.anlegen_knopf')) . '</button>');

    $sr = $fehler !== null && isset($fehler['standort_rollen']) && is_array($fehler['standort_rollen']) ? $fehler['standort_rollen'] : array();
    return FM\Ui\Popup::karte('fm-nutzer-neu-modal', FM\Lang::t('einstellungen.nutzer.neu_titel'), $inhalt, $fuss, array(
        'offen' => $fehler !== null,
        'overlayAttr' => ' data-standort-rollen="' . $esc((string)json_encode((object)$sr)) . '"',
        'meldung' => FM\Ui\Popup::meldung(' id="fm-na-fehler"', 'danger', $w('fehler')),
    ));
}

function settings_kopieren_knopf(string $zielId, string $attr = 'data-copy-target'): string
{
    $titel = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.kopieren'));
    $aria  = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.kopieren_aria'));
    return '<button type="button" class="fm-btn-icon" ' . $attr . '="' . FM\Ui\Layout::esc($zielId) . '" '
        . 'title="' . $titel . '" aria-label="' . $aria . '">'
        . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<rect x="9" y="9" width="13" height="13" rx="2"></rect>'
        . '<path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>'
        . '</svg></button>' . "\n";
}

function settings_partner_ca_payload(array $partner): ?array
{
    if (empty($partner['ca_cert'])) {
        return null;
    }
    try {
        return FM\Cert::decode((string)$partner['ca_cert']);
    } catch (\Throwable $e) {
        return null;
    }
}

function settings_lizenz_stufe_badge_klasse(string $stufe): string
{
    switch ($stufe) {
        case 'silver':
            return 'fm-badge-tier-silver';
        case 'gold':
            return 'fm-badge-tier-gold';
        case 'enterprise':
            return 'fm-badge-tier-enterprise';
        case 'free':
        default:
            return 'fm-badge-tier-free';
    }
}

function settings_vault_pw_feld(string $label, string $dataAttr, string $id, string $auto, array $o = array()): string
{
    $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
    $feld = '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
        . '<input type="password" id="' . $esc($id) . '" ' . $dataAttr . ' autocomplete="' . $esc($auto) . '"'
        . (empty($o['pflicht']) ? '' : ' data-pop-pflicht') . (isset($o['feldAttr']) ? $o['feldAttr'] : '') . '>'
        . '<span class="fm-status-icon" aria-hidden="true"></span></span>';
    if (!empty($o['auge'])) {
        $feld .= '<button type="button" class="fm-btn-icon" data-pop-auge="' . $esc($id) . '" title="' . $esc(FM\Lang::t('site.vault_anzeigen'))
            . '" aria-label="' . $esc(FM\Lang::t('site.vault_anzeigen')) . '">' . FM\Ui\Layout::iconEye() . '</button>';
    }
    if (!empty($o['wuerfel'])) {
        $feld .= '<button type="button" class="fm-btn-icon" data-vault-vorschlag title="' . $esc(FM\Lang::t('einstellungen.vault_vorschlag'))
            . '" aria-label="' . $esc(FM\Lang::t('einstellungen.vault_vorschlag')) . '">' . FM\Ui\Popup::icon('wuerfel') . '</button>';
    }
    if (!empty($o['kopieren'])) {
        $feld .= trim(settings_kopieren_knopf('', 'data-vault-kopieren'));
    }
    $feld .= FM\Ui\Popup::knopfPlatz(isset($o['platz']) ? (int)$o['platz'] : 0) . '</span>';
    return FM\Ui\Popup::zeile($label, $feld, array('pflicht' => !empty($o['pflicht']), 'attr' => isset($o['attr']) ? $o['attr'] : ''));
}

function settings_vault_staerke(): string
{
    return '<p class="fm-form-help fm-pop-wert fm-staerke" data-vault-staerke data-stufe="leer">'
        . '<span class="fm-staerke-spur"><i data-vault-staerke-balken></i></span><span data-vault-staerke-text></span></p>' . "\n";
}

function settings_vault_bibliotheken(): void
{
    foreach (array('vault-zxcvbn.js', 'vault-wortliste.js', 'vault-krypto.js', 'qrcode-generator-1.4.4.js', 'vault-wh.js') as $js) {
        echo '<script src="assets/' . $js . '?v=' . FM\Ui\Layout::assetVersion($js) . '"></script>' . "\n";
    }
}

function settings_vault_code_schritt(string $praefix): string
{
    $t = function (string $k): string {
        return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_wh_' . $k));
    };
    return '<div data-wh-schritt hidden>'
        . '<p class="fm-code-ergebnis-ok">' . FM\Ui\Layout::iconCheck() . '<span data-wh-ok></span></p>'
        . '<p class="fm-pop-untertitel">' . $t('code_label') . '</p>'
        . '<div class="fm-code-ergebnis"><pre class="fm-code" id="' . FM\Ui\Layout::esc($praefix) . '-code" data-wh-code></pre>'
        . '<div class="fm-code-ergebnis-meta"><span>' . $t('meta') . '</span>' . settings_kopieren_knopf($praefix . '-code') . '</div></div>'
        . '<div class="fm-form-row"><button type="button" class="fm-btn fm-btn-sekundaer" data-wh-drucken>' . $t('drucken') . '</button></div>'
        . '<div class="fm-wh-haken"><label class="fm-switch"><input type="checkbox" data-wh-haken>'
        . '<span class="fm-switch-track"></span></label><span class="fm-switch-label">' . $t('haken') . '</span></div>'
        . '</div>' . "\n";
}

function settings_vault_notfallblatt(string $partnerName): string
{
    $t = function (string $k, ...$a): string {
        return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_nb_' . $k, ...$a));
    };
    $weg = FM\Lang::t('nav.einstellungen') . ' → ' . FM\Lang::t('einstellungen.reiter.standort') . ' → '
        . FM\Lang::t('einstellungen.vault_verwalten') . ' → ' . FM\Lang::t('einstellungen.vault_wh_vergessen');
    return '<template id="fm-notfallblatt-vorlage" data-partner="' . FM\Ui\Layout::esc($partnerName) . '"'
        . ' data-l-erstellt="' . $t('erstellt', '%s') . '">'
        . '<div class="fm-notfallblatt"><div class="fm-nb-kopf"><strong>SmartFleet</strong><span>' . $t('titel') . '</span></div>'
        . '<h3 data-nb-ort></h3><p class="fm-nb-meta" data-nb-meta></p>'
        . '<div class="fm-nb-code"><div><p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_wh_code_label')) . '</p><pre data-nb-code></pre></div>'
        . '<div class="fm-nb-qr" data-nb-qr></div></div>'
        . '<p>' . $t('text') . '</p>'
        . '<ul><li>' . $t('aufbewahren') . '</li><li>' . $t('einloesen', $weg) . '</li><li>' . $t('neu') . '</li></ul>'
        . '<p class="fm-nb-fuss">' . $t('fuss') . '</p></div></template>' . "\n";
}

function settings_vault_pw_zeile(string $label, string $dataAttr, string $auto): string
{
    return '<label class="fm-form-label"><span class="fm-form-label-text">' . $label . '</span>'
        . '<span class="fm-eingabe-mit-status">'
        . '<input type="password" ' . $dataAttr . ' autocomplete="' . $auto . '">'
        . '<span class="fm-status-icon" aria-hidden="true"></span>'
        . '</span></label>' . "\n";
}

function settings_tresor_einrichten_popup(string $csrf, bool $voll = true): void
{
    $t = function (string $k): string {
        return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_' . $k));
    };
    $attr = '';
    foreach (array('pw-leer' => 'pw_leer', 'pw-ungleich' => 'pw_ungleich', 'pw-schwach' => 'pw_schwach',
                   'pw-pruefung-fehlt' => 'pw_pruefung_fehlt', 'arbeitet' => 'arbeitet',
                   'eingerichtet' => 'eingerichtet', 'fehlgeschlagen' => 'einrichten_fehlgeschlagen',
                   'staerke-stark' => 'staerke_stark', 'staerke-schwach' => 'staerke_schwach',
                   'wh-ok' => 'wh_ok_eingerichtet', 'wh-fehler' => 'wh_fehler') as $a => $k) {
        $attr .= ' data-l-' . $a . '="' . $t($k) . '"';
    }

    $inhalt = '<p class="fm-pop-untertitel"><strong data-vault-standort-name></strong></p>' . "\n"
        . '<div data-ve-eingabe>'
        . '<div class="fm-banner fm-banner-info fm-pop-hinweis">' . $t('weitergabe_kurz') . '</div>' . "\n"
        . '<form id="fm-ve-form" class="fm-form-row" autocomplete="off">' . "\n"
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_masterpasswort'), 'data-vault-pw', 'fm-ve-pw', 'new-password',
            array('pflicht' => true, 'wuerfel' => true, 'kopieren' => true))
        . settings_vault_staerke()
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_masterpasswort_wdh'), 'data-vault-pw2', 'fm-ve-pw2', 'new-password',
            array('pflicht' => true, 'platz' => 2, 'attr' => ' data-pop-sperre="fm-ve-pw="'))
        . '</form></div>' . "\n"
        . settings_vault_code_schritt('fm-ve-wh');
    echo FM\Ui\Popup::karte('fm-vault-einrichten', FM\Lang::t('einstellungen.vault_einrichten'), $inhalt,
        FM\Ui\Popup::fuss('<button type="submit" form="fm-ve-form" class="fm-btn" data-pop-absenden data-vault-senden>' . $t('einrichten') . '</button>'
            . '<button type="button" class="fm-btn" data-wh-fertig hidden disabled>' . $t('wh_fertig') . '</button>'),
        array(
            'overlayAttr' => ' data-csrf="' . FM\Ui\Layout::esc($csrf) . '"' . $attr,
            'meldung' => FM\Ui\Popup::meldung(' data-vault-status', 'info'),
        ));

    settings_vault_bibliotheken();
    echo '<script src="assets/vault-einrichten.js?v=' . FM\Ui\Layout::assetVersion('vault-einrichten.js') . '" data-fm-neu-binden></script>' . "\n";
}

function settings_tresor_verwalten_popup(string $csrf, bool $voll = true): void
{
    $t = function (string $k): string {
        return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_' . $k));
    };
    $attr = '';
    foreach (array('pw-leer' => 'pw_leer', 'pw-ungleich' => 'pw_ungleich', 'pw-schwach' => 'pw_schwach',
                   'pw-pruefung-fehlt' => 'pw_pruefung_fehlt', 'arbeitet' => 'verwalten_arbeitet',
                   'pw-geaendert' => 'pw_geaendert', 'pw-falsch' => 'pw_falsch',
                   'manipuliert' => 'manipuliert', 'fehler' => 'verwalten_fehler',
                   'frage' => 'loeschen_frage', 'angefordert' => 'anfordern_erledigt',
                   'staerke-stark' => 'staerke_stark', 'staerke-schwach' => 'staerke_schwach') as $a => $k) {
        $attr .= ' data-l-' . $a . '="' . $t($k) . '"';
    }

    $vv = FM\Ui\Popup::reiter('vv', array(
        'masterpasswort' => array(FM\Lang::t('einstellungen.vault_masterpasswort'), FM\Ui\Popup::icon('schluessel')),
        'wartung' => array(FM\Lang::t('einstellungen.vault_reiter_wartung'), FM\Ui\Popup::icon('sync')),
    ));
    $pwTeil = '<form id="fm-vv-form" class="fm-form-row" autocomplete="off" data-vault-pw-form>' . "\n"
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_pw_alt'), '<span class="fm-pop-kombi"><input type="password" id="fm-vv-alt" data-vault-alt'
            . ' autocomplete="current-password" data-pop-pflicht>'
            . '<button type="button" class="fm-btn-icon" data-pop-auge="fm-vv-alt" title="' . FM\Ui\Layout::esc(FM\Lang::t('site.vault_anzeigen'))
            . '" aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('site.vault_anzeigen')) . '">' . FM\Ui\Layout::iconEye() . '</button></span>',
            array('pflicht' => true))
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_pw_neu'), 'data-vault-pw', 'fm-vv-pw', 'new-password',
            array('pflicht' => true, 'wuerfel' => true, 'kopieren' => true, 'attr' => ' data-pop-sperre="fm-vv-alt="'))
        . settings_vault_staerke()
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_pw_neu_wdh'), 'data-vault-pw2', 'fm-vv-pw2', 'new-password',
            array('pflicht' => true, 'platz' => 2, 'attr' => ' data-pop-sperre="fm-vv-pw="'))
        . '</form>' . "\n"

        . '<p class="fm-form-help"><a href="#" role="button" class="fm-link-knopf" data-vault-vergessen>' . $t('wh_vergessen') . '</a></p>' . "\n";

    $wartung = ($voll ? '<div class="fm-form-row">'
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_stand'), FM\Ui\Popup::wertliste(array(
            array(FM\Lang::t('einstellungen.vault_stand_eintraege'), '<span data-vv-wert="eintraege"></span>'),
            array(FM\Lang::t('einstellungen.vault_stand_zuletzt'), '<span data-vv-wert="zuletzt"></span>'),
        )), array('tag' => 'div', 'oben' => true))
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_anfordern_label'),
            '<button type="button" class="fm-btn fm-btn-sekundaer" data-vault-anfordern>' . FM\Ui\Popup::icon('sync')
            . $t('anfordern_kurz') . '</button>', array('tag' => 'div'))
        . '</div>' . "\n"
        : '')
        . '<div class="fm-form-row">' . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_wh_code_label'),
            '<button type="button" class="fm-btn fm-btn-sekundaer" data-vault-wh-neu>' . FM\Ui\Popup::icon('sync')
            . $t('wh_neu_knopf') . '</button>', array('tag' => 'div')) . '</div>' . "\n"
        . FM\Ui\Popup::gefahrenzone(FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_passwort_tresor'),
            '<button type="button" class="fm-btn fm-btn-danger" data-vault-loeschen-frage>' . FM\Ui\Layout::iconTrash()
            . $t('loeschen_knopf') . '</button>', array('tag' => 'div')));
    $inhalt = '<p class="fm-pop-untertitel"><strong data-vault-standort-name></strong></p>' . "\n" . $vv
        . FM\Ui\Popup::reiterInhalt('vv', 'masterpasswort', $pwTeil, true)
        . FM\Ui\Popup::reiterInhalt('vv', 'wartung', $wartung, false);
    $fuss = '<div class="fm-modal-speichern-zeile" data-pop-nur-reiter="vv:masterpasswort">'
        . '<button type="submit" form="fm-vv-form" class="fm-btn" data-pop-absenden data-vault-senden>' . $t('pw_neu_speichern') . '</button></div>' . "\n";
    echo FM\Ui\Popup::karte('fm-vault-verwalten', FM\Lang::t('einstellungen.vault_verwalten'), $inhalt, $fuss, array(
        'overlayAttr' => ' data-csrf="' . FM\Ui\Layout::esc($csrf) . '"' . $attr,
        'meldung' => FM\Ui\Popup::meldung(' data-vault-status', 'info'),
    ));

    echo FM\Ui\Popup::loeschabfrage('fm-vault-loeschen-modal', array(
        'titel' => FM\Lang::t('einstellungen.vault_loeschen_titel'),
        'frage' => FM\Lang::t('loeschen.frage_tresor'),
        'folgen' => array('eintraege' => FM\Lang::t('loeschen.folge_eintraege'),
                          'projekt' => FM\Lang::t('loeschen.folge_projekt_versiegelt'),
                          'eigene' => FM\Lang::t('loeschen.folge_projekt_eigene'),
                          'backups' => FM\Lang::t('loeschen.folge_backups_versiegelt')),
        'name' => true,
        'knopf' => FM\Lang::t('einstellungen.vault_loeschen_bestaetigen'),
        'knopfAttr' => ' data-vault-loeschen-ja',
    ));
    settings_tresor_wh_popup($csrf);
    echo '<script src="assets/vault-verwalten.js?v=' . FM\Ui\Layout::assetVersion('vault-verwalten.js') . '" data-fm-neu-binden></script>' . "\n";
}

function settings_tresor_wh_popup(string $csrf): void
{
    $t = function (string $k): string {
        return FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_' . $k));
    };
    $attr = ' data-csrf="' . FM\Ui\Layout::esc($csrf) . '"';
    foreach (array('titel-wiederherstellen' => 'wh_wiederherstellen_titel', 'titel-neu' => 'wh_neu_titel',
                   'knopf-wiederherstellen' => 'wh_wiederherstellen_knopf', 'knopf-neu' => 'wh_erzeugen_knopf',
                   'ok-wiederherstellen' => 'wh_ok_wiederhergestellt', 'ok-neu' => 'wh_ok_neu',
                   'falsch' => 'wh_falsch', 'kein-code' => 'wh_kein_code', 'fehler' => 'wh_fehler',
                   'pw-falsch' => 'pw_falsch', 'pw-leer' => 'pw_leer', 'pw-ungleich' => 'pw_ungleich', 'pw-schwach' => 'pw_schwach',
                   'pw-pruefung-fehlt' => 'pw_pruefung_fehlt', 'manipuliert' => 'manipuliert', 'arbeitet' => 'verwalten_arbeitet',
                   'staerke-stark' => 'staerke_stark', 'staerke-schwach' => 'staerke_schwach') as $a => $k) {
        $attr .= ' data-l-' . $a . '="' . $t($k) . '"';
    }
    $auge = FM\Ui\Layout::esc(FM\Lang::t('site.vault_anzeigen'));
    $inhalt = '<p class="fm-pop-untertitel"><strong data-vault-standort-name></strong></p>' . "\n"
        . '<div data-vw-eingabe><form id="fm-vw-form" class="fm-form-row" autocomplete="off">' . "\n"
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_wh_code_label'),
            '<input type="text" id="fm-vw-code" class="fm-wh-eingabe" autocomplete="off" autocapitalize="characters" spellcheck="false"'
            . ' placeholder="XXXXX-XXXXX-XXXXX-XXXXX-XXXXX" data-vw-code data-pop-pflicht>',
            array('pflicht' => true, 'attr' => ' data-vw-nur="wiederherstellen"'))
        . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.vault_masterpasswort'), '<span class="fm-pop-kombi"><input type="password" id="fm-vw-alt" data-vw-alt'
            . ' autocomplete="current-password" data-pop-pflicht>'
            . '<button type="button" class="fm-btn-icon" data-pop-auge="fm-vw-alt" title="' . $auge . '" aria-label="' . $auge . '">'
            . FM\Ui\Layout::iconEye() . '</button></span>', array('pflicht' => true, 'attr' => ' data-vw-nur="neu"'))
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_pw_neu'), 'data-vault-pw', 'fm-vw-pw', 'new-password',
            array('pflicht' => true, 'wuerfel' => true, 'kopieren' => true, 'attr' => ' data-vw-nur="wiederherstellen"'))
        . str_replace('<p class="fm-form-help fm-pop-wert fm-staerke"', '<p data-vw-nur="wiederherstellen" class="fm-form-help fm-pop-wert fm-staerke"', settings_vault_staerke())
        . settings_vault_pw_feld(FM\Lang::t('einstellungen.vault_pw_neu_wdh'), 'data-vault-pw2', 'fm-vw-pw2', 'new-password',
            array('pflicht' => true, 'platz' => 2, 'attr' => ' data-vw-nur="wiederherstellen" data-pop-sperre="fm-vw-pw="'))
        . '</form></div>' . "\n"
        . settings_vault_code_schritt('fm-vw-wh');
    echo FM\Ui\Popup::karte('fm-vault-wh', '', $inhalt,
        FM\Ui\Popup::fuss('<button type="submit" form="fm-vw-form" class="fm-btn" data-pop-absenden data-vw-senden></button>'
            . '<button type="button" class="fm-btn" data-wh-fertig hidden disabled>' . $t('wh_fertig') . '</button>'),
        array(
            'titelAttr' => ' data-vw-titel',
            'overlayAttr' => $attr,
            'meldung' => FM\Ui\Popup::meldung(' data-vw-status', 'info'),
        ));
}

function settings_seite_rendern(
    array $user,
    array $nutzerListe,
    array $mailCfg,
    array $standorte,
    array $partner,
    string $msg,
    string $csrf,
    ?array $einmalig,
    bool $notzugangAktiv = false,
    string $tab = 'standort',
    array $offeneCodes = array(),
    bool $mailGesperrt = false,
    ?array $bearbeitenOffen = null,
    ?array $kontoFlash = null,
    bool $remoteSupportAktiv = false,
    ?array $securityCfg = null,
    bool $securityGesperrt = false,
    string $aktivesZertifikat = '',
    array $standorteListe = array(),
    bool $tresorErlaubt = false,
    ?array $chartsAnzeige = null,

    string $elementBanner = '',

    ?array $updatesAnzeige = null,

    bool $tresorVoll = true
): void {
    echo FM\Ui\Layout::head(
        FM\Lang::t('einstellungen.titel'), 'settings', $user, '', array(), false,
        $kontoFlash, $remoteSupportAktiv, $securityCfg, false, $elementBanner
    );

    $securityCfgAnzeige = $securityCfg ?? array(
        'email_2fa_erlaubt' => false, 'totp_2fa_erlaubt' => false, 'zwei_faktor_erzwingen' => false,
    );

    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-title">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.titel')) . '</div>' . "\n";

    $banner = settings_msg_banner($msg);

    echo '<div id="fm-meldung-oben" class="fm-meldung-oben">';
    if ($banner['text'] !== '') {
        echo '<div class="fm-banner ' . $banner['klasse'] . '">' . FM\Ui\Layout::esc($banner['text']) . '</div>';
    }
    echo '</div>' . "\n";

    if ($einmalig !== null && $einmalig['art'] === 'bereitstellungscode') {

        echo settings_code_ergebnis_popup($einmalig);
    } elseif ($einmalig !== null && $einmalig['art'] === 'recovery') {
        echo '<div class="fm-banner fm-banner-info">' . "\n";
        echo '<p>' . FM\Lang::t('einstellungen.einmalig.recovery') . '</p>' . "\n";
        echo '<pre>' . FM\Ui\Layout::esc(implode("\n", $einmalig['codes'])) . '</pre>' . "\n";
        echo '</div>' . "\n";
    } elseif ($einmalig !== null && $einmalig['art'] === 'nutzer_aktiviert') {

        echo '<div class="fm-banner fm-banner-info" id="fm-nutzer-aktiviert-banner" hidden>' . "\n";
        echo '<p>' . FM\Lang::t('einstellungen.einmalig.nutzer_aktiviert') . '</p>' . "\n";
        echo '<div class="fm-code-zeile">' . "\n";
        echo '<pre class="fm-code" id="fm-nutzer-passwort">' . FM\Ui\Layout::esc($einmalig['passwort']) . '</pre>' . "\n";
        echo settings_kopieren_knopf('fm-nutzer-passwort');
        echo '</div>' . "\n";
        echo '</div>' . "\n";

        $aktEmail = '';
        foreach ($nutzerListe as $nz) {
            if ((int)$nz['id'] === (int)($einmalig['user_id'] ?? 0)) {
                $aktEmail = (string)$nz['email'];
            }
        }
        echo settings_nutzer_aktiviert_popup((string)$einmalig['passwort'], $aktEmail);
    } elseif ($einmalig !== null && $einmalig['art'] === 'lizenz_manuell') {

        echo '<div class="fm-banner fm-banner-warn">' . "\n";
        echo '<p>' . FM\Lang::t('einstellungen.einmalig.lizenz_manuell') . '</p>' . "\n";
        echo '<pre class="fm-code">' . FM\Ui\Layout::esc($einmalig['text']) . '</pre>' . "\n";
        echo '</div>' . "\n";
    }

    if ($notzugangAktiv) {
        echo '<div class="fm-banner fm-banner-danger">' . "\n";
        echo '<p>' . FM\Lang::t('einstellungen.notzugang.hinweis') . '</p>' . "\n";

        if (FM\Rollen::darf($user, 'inhaber')) {
            echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
            echo '<input type="hidden" name="aktion" value="notzugang_beenden">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
            echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.notzugang.beenden_knopf')) . '</button>' . "\n";
            echo '</form>' . "\n";
        } else {
            echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.notzugang.nur_inhaber')) . '</p>' . "\n";
        }
        echo '</div>' . "\n";
    }

    $reiter = array(
        'standort'   => FM\Lang::t('einstellungen.reiter.standort'),
        'nutzer'     => FM\Lang::t('einstellungen.reiter.nutzer'),
        'sicherheit' => FM\Lang::t('einstellungen.reiter.sicherheit'),
        'mail'       => FM\Lang::t('einstellungen.reiter.mail'),
        'lizenz'     => FM\Lang::t('einstellungen.reiter.lizenz'),
        'updates'    => FM\Lang::t('einstellungen.reiter.updates'),
    );

    if (!FM\Rollen::darf($user, 'inhaber')) {
        unset($reiter['mail'], $reiter['updates']);
    }
    if (!isset($reiter[$tab])) {
        $tab = 'standort';
    }

    echo '<div class="fm-tabs">' . "\n";
    foreach ($reiter as $key => $label) {
        $klasse = 'fm-tab' . ($key === $tab ? ' fm-tab-active' : '');
        echo '<button type="button" class="' . $klasse . '" data-tab="' . FM\Ui\Layout::esc($key) . '">'
            . FM\Ui\Layout::esc($label) . '</button>' . "\n";
    }
    echo '</div>' . "\n";

    echo '<div class="fm-tabpanel' . ($tab === 'standort' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="standort">' . "\n";

    if (!FM\Rollen::darf($user, 'inhaber')) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.berechtigung')) . '</p>' . "\n";
    } else {

        echo '<div class="fm-charts-werkzeug">' . "\n" . '<div class="fm-charts-werkzeug-links"><div>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.hinweis')) . '</p>' . "\n";

        $caStandort = settings_partner_ca_payload($partner);
        $standortSperre = '';
        if ($caStandort !== null) {
            $belegtStandort = isset($partner['_standorte']) ? (int)$partner['_standorte'] : 0;
            $standorteText = isset($caStandort['max_standorte'])
                ? FM\Lang::t('einstellungen.standort.lizenz_aktuell_begrenzt', $belegtStandort, (int)$caStandort['max_standorte'])
                : FM\Lang::t('einstellungen.standort.lizenz_aktuell_unbegrenzt', $belegtStandort);

            $sperreCode = settings_standort_sperre($caStandort, $belegtStandort, time());
            if ($sperreCode === 'standortgrenze') {
                $standorteText .= ' ' . FM\Lang::t('einstellungen.standort.lizenz_voll');
                $standortSperre = FM\Lang::t('einstellungen.standort.weg_neu_voll', $belegtStandort, (int)$caStandort['max_standorte']);
            } elseif ($sperreCode !== '') {
                $standortSperre = FM\Lang::t('einstellungen.banner.standort_lizenz_abgelaufen');
                $standorteText .= ' ' . $standortSperre;
            }
            echo '<p class="fm-form-help">' . FM\Ui\Layout::esc($standorteText) . '</p>' . "\n";
        }

        echo '</div></div>' . "\n";
        echo '<div class="fm-charts-werkzeug-rechts">' . "\n"
            . '<button type="button" class="fm-btn" data-modal-oeffnen="fm-code-neu-modal">'
            . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.neu_titel')) . '</button>' . "\n" . '</div>' . "\n";
        echo '</div>' . "\n";

        $codeStandorte = array();
        $codeGateways = array();
        foreach ($standorteListe as $sz) {
            if ((string)$sz['state'] !== 'active') {
                continue;
            }
            $codeStandorte[(string)$sz['id']] = (string)$sz['name'];
            if (!empty($sz['gateways'])) {
                $codeGateways[(string)$sz['id']] = $sz['gateways'];
            }
        }

        $alleNamen = null;
        if ($tresorErlaubt) {
            $alleNamen = array();
            foreach ($standorteListe as $sz) {
                $alleNamen[] = trim((string)$sz['name']);
            }
        }
        echo settings_code_neu_popup($csrf, ($einmalig !== null && $einmalig['art'] === 'code_neu_fehler') ? $einmalig : null,
            $codeStandorte, $codeGateways, ($einmalig !== null && $einmalig['art'] === 'code_vorwahl') ? $einmalig : null, $standortSperre,
            $alleNamen);

        if ($tresorErlaubt) {
            echo settings_vault_notfallblatt(isset($partner['name']) ? (string)$partner['name'] : '');
        }

        {
            echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.aktive_codes_titel')) . '</h3>' . "\n";
            echo '<table class="fm-table"><thead><tr>'
                . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('fleet.spalte_standort')) . '</th>'
                . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('site.spalte_gateway')) . '</th>'
                . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.spalte_code')) . '</th>'
                . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.spalte_laeuft_ab')) . '</th>'
                . '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.aktionen')) . '</th>'
                . '</tr></thead><tbody>' . "\n";
            foreach ($offeneCodes as $i => $oc) {
                $zielId = 'fm-code-' . $i;
                echo '<tr>';
                echo '<td>' . FM\Ui\Layout::esc((string)$oc['site_name']) . '</td>';
                echo '<td>' . FM\Ui\Layout::esc(isset($oc['gateway']) && $oc['gateway'] !== '' ? (string)$oc['gateway'] : '-') . '</td>';
                echo '<td><pre class="fm-code" id="' . FM\Ui\Layout::esc($zielId) . '">'
                    . FM\Ui\Layout::esc((string)$oc['deploy_code']) . '</pre></td>';
                echo '<td data-sort="' . (int)$oc['expires_at'] . '">'
                    . FM\Ui\Layout::zeit((int)$oc['expires_at']) . '</td>';
                echo '<td><div class="fm-aktion-form">' . "\n";
                echo settings_kopieren_knopf($zielId);
                echo '<form method="post" action="settings.php" class="fm-form-inline">' . "\n";
                echo '<input type="hidden" name="aktion" value="bereitstellungscode_loeschen">' . "\n";
                echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
                echo '<input type="hidden" name="token_hash" value="' . FM\Ui\Layout::esc((string)$oc['token_hash']) . '">' . "\n";

                echo '<button type="submit" class="fm-btn-icon fm-btn-icon-danger" title="' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.loeschen')) . '" '
                    . 'data-pop-bestaetigen="fm-code-loeschen-modal" data-pop-bestaetigen-name="' . FM\Ui\Layout::esc((string)$oc['site_name']) . '" '
                    . 'aria-label="' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.code_loeschen_aria')) . '">'
                    . FM\Ui\Layout::iconTrash() . '</button>' . "\n";
                echo '</form>' . "\n";
                echo '</div></td>';
                echo '</tr>' . "\n";
            }
            if (empty($offeneCodes)) {
                echo '<tr><td colspan="5">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.keine_codes')) . '</td></tr>' . "\n";
            }
            echo '</tbody></table>' . "\n";
            if (!empty($offeneCodes)) {
                echo FM\Ui\Popup::loeschabfrage('fm-code-loeschen-modal', array(
                    'titel'  => FM\Lang::t('einstellungen.standort.code_loeschen_aria'),
                    'frage'  => FM\Lang::t('loeschen.frage_code'),
                    'folgen' => array('koppeln' => FM\Lang::t('loeschen.folge_code_koppeln')),
                    'knopf'  => FM\Lang::t('einstellungen.gemeinsam.loeschen'),
                ));
            }
        }

        echo '<h3 class="fm-titel-abstand">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.vorhandene_titel')) . '</h3>' . "\n";
        if (empty($standorteListe)) {
            echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.kein_standort_vorhanden')) . '</p>' . "\n";
        } else {

            $statusOptionenStandort = array('active' => $aktivWortStandort = FM\Lang::t('einstellungen.gemeinsam.aktiv'),
                'inactive' => $deaktiviertWortStandort = FM\Lang::t('einstellungen.gemeinsam.deaktiviert'));
            $alleWortStandort = FM\Lang::t('einstellungen.gemeinsam.alle');
            $filterZuruecksetzenAriaStandort = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.filter_zuruecksetzen_aria'));
            echo '<div class="fm-filter-block" data-filter-target="standort-tabelle">' . "\n";
            echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
            echo settings_filter_auswahl('status', FM\Lang::t('einstellungen.gemeinsam.status'), $statusOptionenStandort, $alleWortStandort);
            echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
                . 'aria-label="' . $filterZuruecksetzenAriaStandort . '" title="' . $filterZuruecksetzenAriaStandort . '">' . FM\Ui\Layout::iconZuruecksetzen() . '</button>' . "\n";
            echo '</div>' . "\n";
            echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
            echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.suche_label')) . '</span>' . "\n";
            echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
                . 'placeholder="' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.suche_platzhalter')) . '"></span></label>' . "\n";
            $sucheZuruecksetzenAriaStandort = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.suche_zuruecksetzen_aria'));
            echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
                . 'aria-label="' . $sucheZuruecksetzenAriaStandort . '" title="' . $sucheZuruecksetzenAriaStandort . '">' . FM\Ui\Layout::iconZuruecksetzen() . '</button>' . "\n";
            echo '</div>' . "\n";
            echo '</div>' . "\n";

            $bearbeitenAriaStandort = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.bearbeiten'));
            $loeschenAriaStandort   = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.loeschen'));
            $tresorAriaStandort     = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_einrichten'));
            $tresorAriaVerwalten    = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.vault_verwalten'));

            echo '<table class="fm-table" id="standort-tabelle"><thead><tr>'
                . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.name')) . '</th>'
                . '<th class="fm-col-status">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.status')) . '</th>'
                . '<th class="fm-col-miniserver">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.spalte_miniserver')) . '</th>'
                . '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.aktionen')) . '</th></tr></thead><tbody>' . "\n";
            foreach ($standorteListe as $s) {
                $sAktiv = ((string)$s['state'] === 'active');

                echo '<tr class="' . ($sAktiv ? '' : 'fm-row-error') . '" data-status="' . FM\Ui\Layout::esc((string)$s['state']) . '">';

                echo '<td>' . FM\Ui\Layout::esc((string)$s['name'])
                    . (($tresorErlaubt && empty($s['tresor_vorhanden']))
                        ? ' <span class="fm-badge fm-badge-error">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.standort.kein_tresor')) . '</span>' : '')
                    . '</td>';
                $sStatusWort = $sAktiv ? $aktivWortStandort : $deaktiviertWortStandort;
                echo '<td class="fm-col-status"><span class="fm-status-punkt" data-status="' . ($sAktiv ? 'aktiv' : 'inaktiv') . '"'
                    . ' role="img" aria-label="' . FM\Ui\Layout::esc($sStatusWort) . '" title="' . FM\Ui\Layout::esc($sStatusWort) . '"></span></td>';
                echo '<td class="fm-col-miniserver">' . (int)$s['miniserver_anzahl'] . '</td>';
                echo '<td>';

                if ($tresorErlaubt) {
                    $tresorDa = !empty($s['tresor_vorhanden']);
                    echo '<button type="button" class="fm-btn-icon-aktion ' . ($tresorDa ? 'fm-btn-erfolg' : 'fm-btn-sekundaer') . '" '
                        . ($tresorDa ? 'data-vault-verwalten' : 'data-vault-einrichten')
                        . ' data-standort-id="' . FM\Ui\Layout::esc((string)$s['id']) . '"'
                        . ' data-pop-zahlen="' . FM\Ui\Layout::esc((string)json_encode(array(
                            'eintraege' => isset($s['folgen']['tresor']) ? $s['folgen']['tresor'] : 0,
                            'projekt' => isset($s['folgen']['tresor_projekt']) ? $s['folgen']['tresor_projekt'] : 0,
                            'eigene' => isset($s['folgen']['tresor_eigene']) ? $s['folgen']['tresor_eigene'] : 0,
                            'backups' => isset($s['folgen']['tresor_backups']) ? $s['folgen']['tresor_backups'] : 0))) . '"'
                        . ' data-vault-zuletzt="' . (int)(isset($s['tresor_zuletzt']) ? $s['tresor_zuletzt'] : 0) . '"'
                        . ' data-standort-name="' . FM\Ui\Layout::esc((string)$s['name']) . '"'
                        . ' aria-label="' . ($tresorDa ? $tresorAriaVerwalten : $tresorAriaStandort) . '"'
                        . ' title="' . ($tresorDa ? $tresorAriaVerwalten : $tresorAriaStandort) . '">'
                        . ($tresorDa ? FM\Ui\Layout::iconLock() : FM\Ui\Layout::iconUnlock()) . '</button>' . "\n";
                }
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-standort-bearbeiten'
                    . ' data-standort-id="' . FM\Ui\Layout::esc((string)$s['id']) . '"'
                    . ' data-standort-name="' . FM\Ui\Layout::esc((string)$s['name']) . '"'
                    . ' data-standort-aktiv="' . ($sAktiv ? '1' : '0') . '"'
                    . ' aria-label="' . $bearbeitenAriaStandort . '" title="' . $bearbeitenAriaStandort . '">'
                    . FM\Ui\Layout::iconEdit() . '</button>' . "\n";
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-loeschen" data-standort-loeschen'
                    . ' data-standort-id="' . FM\Ui\Layout::esc((string)$s['id']) . '"'
                    . ' data-standort-name="' . FM\Ui\Layout::esc((string)$s['name']) . '"'
                    . ' data-pop-zahlen="' . FM\Ui\Layout::esc((string)json_encode(isset($s['folgen']) ? $s['folgen'] : array())) . '"'
                    . ' aria-label="' . $loeschenAriaStandort . '" title="' . $loeschenAriaStandort . '">'
                    . FM\Ui\Layout::iconTrash() . '</button>' . "\n";
                echo '</td>';
                echo '</tr>' . "\n";
            }
            echo '</tbody></table>' . "\n";

            $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
            $inhalt = '<form id="fm-sb-form" method="post" action="settings.php" class="fm-form-row">' . "\n"
                . '<input type="hidden" name="aktion" value="standort_bearbeiten">' . "\n"
                . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">' . "\n"
                . '<input type="hidden" name="site" id="fm-sb-id" value="">' . "\n"
                . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.name'),
                    '<input type="text" name="name" id="fm-sb-name" required data-pop-pflicht>', array('pflicht' => true))
                . FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.status'),
                    '<label class="fm-switch"><input type="checkbox" name="aktiv" value="1" id="fm-sb-aktiv">'
                    . '<span class="fm-switch-track"></span></label>'
                    . '<span id="fm-sb-aktiv-label" class="fm-switch-label"></span>', array('tag' => 'div'))
                . '</form>' . "\n";

            $inhalt .= '<form id="fm-sb-code-form" method="post" action="settings.php">'
                . '<input type="hidden" name="aktion" value="standort_code_neu">'
                . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">'
                . '<input type="hidden" name="site" id="fm-sb-code-site" value="">'
                . '</form>' . "\n";
            $inhalt .= '<hr>' . "\n" . FM\Ui\Popup::gefahrenzone(FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.standort.kritische_aktionen'),
                '<button type="submit" form="fm-sb-code-form" class="fm-btn fm-btn-danger">'
                . $esc(FM\Lang::t('einstellungen.standort.code_erneuern_kurz')) . '</button>'
                . '<button type="button" class="fm-btn fm-btn-danger" id="fm-sb-loeschen">' . FM\Ui\Layout::iconTrash()
                . $esc(FM\Lang::t('einstellungen.standort.loeschen_knopf')) . '</button>',
                array('tag' => 'div')));
            echo FM\Ui\Popup::karte('fm-standort-modal', FM\Lang::t('einstellungen.standort.bearbeiten_titel'), $inhalt,
                FM\Ui\Popup::fuss('<button type="submit" form="fm-sb-form" class="fm-btn" data-pop-absenden>'
                    . $esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>'),
                array('meldung' => ''));

            echo FM\Ui\Popup::loeschabfrage('fm-standort-loeschen-modal', array(
                'titel' => FM\Lang::t('einstellungen.standort.loeschen_titel'),
                'frage' => FM\Lang::t('loeschen.frage_standort'),
                'folgen' => array(
                    'miniserver' => FM\Lang::t('loeschen.folge_miniserver'),
                    'tresor' => FM\Lang::t('loeschen.folge_tresor'),
                    'freigaben' => FM\Lang::t('loeschen.folge_freigaben'),
                    'dashboards' => FM\Lang::t('loeschen.folge_dashboards'),
                    'schemas' => FM\Lang::t('loeschen.folge_schemas'),
                ),
                'name' => true,
                'knopf' => FM\Lang::t('einstellungen.standort.endgueltig_loeschen_knopf'),
                'form' => array('action' => 'settings.php', 'felder' =>
                    '<input type="hidden" name="aktion" value="standort_loeschen">'
                    . '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">'
                    . '<input type="hidden" name="site" id="fm-sl-id" value="">'),
            ));

            if ($tresorErlaubt) {
                settings_tresor_einrichten_popup($csrf, $tresorVoll);
                settings_tresor_verwalten_popup($csrf, $tresorVoll);
            }
        }

        if ($tresorErlaubt) {
            if (empty($standorteListe)) {
                settings_vault_bibliotheken();
                echo '<script src="assets/vault-einrichten.js?v=' . FM\Ui\Layout::assetVersion('vault-einrichten.js') . '" data-fm-neu-binden></script>' . "\n";
            }
            echo '<script src="assets/vault-standort.js?v=' . FM\Ui\Layout::assetVersion('vault-standort.js') . '" data-fm-neu-binden></script>' . "\n";
        }
    }
    echo '</div>' . "\n";

    echo '<div class="fm-tabpanel' . ($tab === 'nutzer' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="nutzer">' . "\n";

    $tierCert = settings_partner_ca_payload($partner);
    $tier = ($tierCert !== null && isset($tierCert['tier'])) ? (string)$tierCert['tier'] : '';

    $rollenAuswahl = FM\Rollen::verfuegbareRollen($tier);
    foreach ($rollenAuswahl as $rWertUebers => $rLabelRoh) {
        $rollenAuswahl[$rWertUebers] = FM\Lang::t('rolle.' . $rWertUebers);
    }
    $istInhaber = FM\Rollen::darf($user, 'inhaber');

    if (!$istInhaber) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.berechtigung')) . '</p>' . "\n";
    } else {

    if (count($rollenAuswahl) <= 2) {
        echo FM\Ui\Layout::funktionHinweise(false, true, 'betrachter', 'einstellungen.nutzer.rollen_lizenz');
    }

    echo '<div class="fm-charts-werkzeug">' . "\n" . '<div class="fm-charts-werkzeug-links">' . "\n";
    echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t(count($rollenAuswahl) > 2
        ? 'einstellungen.nutzer.rollen_hinweis_vier' : 'einstellungen.nutzer.rollen_hinweis_zwei')) . '</p>' . "\n";
    echo '</div>' . "\n" . '<div class="fm-charts-werkzeug-rechts">' . "\n"
        . '<button type="button" class="fm-btn" data-modal-oeffnen="fm-nutzer-neu-modal">'
        . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.neu_titel')) . '</button>' . "\n" . '</div>' . "\n" . '</div>' . "\n";

    $rollenLabels = FM\Rollen::labels();
    foreach ($rollenLabels as $rWertUebers => $rLabelRoh) {
        $rollenLabels[$rWertUebers] = FM\Lang::t('rolle.' . $rWertUebers);
    }

    echo settings_nutzer_neu_popup($csrf, $rollenAuswahl,
        ($einmalig !== null && $einmalig['art'] === 'nutzer_neu_fehler') ? $einmalig : null);

    echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.vorhandene_titel')) . '</h3>' . "\n";
    if (empty($nutzerListe)) {
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.kein_nutzer')) . '</p>' . "\n";
    } else {
        $eigeneId = isset($user['id']) ? (int)$user['id'] : 0;

        $aktivWort      = FM\Lang::t('einstellungen.gemeinsam.aktiv');
        $deaktiviertWort = FM\Lang::t('einstellungen.gemeinsam.deaktiviert');
        $ausWort        = FM\Lang::t('einstellungen.gemeinsam.aus');
        $alleWort       = FM\Lang::t('einstellungen.gemeinsam.alle');
        $bearbeitenAria = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.bearbeiten'));
        $loeschenAria   = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.loeschen'));
        $statusOptionen = array('active' => $aktivWort, 'inactive' => $deaktiviertWort);

        $mfaOptionen = array('aus' => $ausWort, 'totp' => 'TOTP', 'email' => FM\Lang::t('einstellungen.gemeinsam.email'));
        $filterZuruecksetzenAria = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.filter_zuruecksetzen_aria'));
        echo '<div class="fm-filter-block" data-filter-target="nutzer-tabelle">' . "\n";
        echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
        echo settings_filter_auswahl('rolle', FM\Lang::t('einstellungen.gemeinsam.rolle'), $rollenLabels, $alleWort);
        echo settings_filter_auswahl('status', FM\Lang::t('einstellungen.gemeinsam.status'), $statusOptionen, $alleWort);
        echo settings_filter_auswahl('mfa', FM\Lang::t('einstellungen.nutzer.zweiter_faktor_spalte'), $mfaOptionen, $alleWort);
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
            . 'aria-label="' . $filterZuruecksetzenAria . '" title="' . $filterZuruecksetzenAria . '">' . FM\Ui\Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.suche_label')) . '</span>' . "\n";
        echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
            . 'placeholder="' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.suche_platzhalter')) . '"></span></label>' . "\n";
        $sucheZuruecksetzenAria = FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.suche_zuruecksetzen_aria'));
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . $sucheZuruecksetzenAria . '" title="' . $sucheZuruecksetzenAria . '">' . FM\Ui\Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";

        echo '<script type="application/json" id="fm-rollen-labels">'
            . json_encode($rollenLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
            . '</script>' . "\n";

        if (count($rollenAuswahl) > 2) {
            $standorteFuerJs = array();
            foreach ($standorteListe as $st) {
                $standorteFuerJs[(string)$st['id']] = (string)$st['name'];
            }
            echo '<script type="application/json" id="fm-standorte-alle">'
                . json_encode($standorteFuerJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
                . '</script>' . "\n";

            echo '<template id="fm-nb-icon-entfernen">' . FM\Ui\Layout::iconTrash() . '</template>' . "\n";

            echo '<template id="fm-nb-icon-zugehoerigkeit">' . FM\Ui\Popup::icon('pin') . '</template>' . "\n";
        }

        echo '<table class="fm-table" id="nutzer-tabelle"><thead><tr>'
            . '<th>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.name')) . '</th>'
            . '<th class="fm-col-email">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.email')) . '</th>'
            . '<th class="fm-col-rolle">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.rolle')) . '</th>'
            . '<th class="fm-col-status">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.status')) . '</th>'
            . '<th class="fm-col-mfa">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.zweiter_faktor_spalte')) . '</th>'
            . '<th data-nosort>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.aktionen')) . '</th></tr></thead><tbody>' . "\n";

        $standortNamenNutzer = array();
        foreach ($standorteListe as $stN) {
            $standortNamenNutzer[(string)$stN['id']] = (string)$stN['name'];
        }
        foreach ($nutzerListe as $n) {
            $uid = (int)$n['id'];
            $istSelbst = ($uid === $eigeneId);
            $nName  = isset($n['name']) ? (string)$n['name'] : '';
            $nRolle = isset($n['rolle']) ? (string)$n['rolle'] : '';
            $nState = isset($n['state']) ? (string)$n['state'] : 'active';
            $nAktiv = ($nState === 'active');
            $istRemoteSupport = strcasecmp((string)$n['email'], FM\Auth::REMOTE_SUPPORT_EMAIL) === 0;
            $mfa = (string)$n['mfa_typ'];
            $mfaFilterWert = ($mfa !== '') ? $mfa : 'aus';

            $nZuordnung = (isset($n['rolle_modus']) && $n['rolle_modus'] === 'pro_standort' && isset($n['_standort_rollen']) && is_array($n['_standort_rollen']))
                ? $n['_standort_rollen'] : null;
            $nRolleFilter = $nRolle;
            $nRolleZelle = FM\Ui\Layout::esc(isset($rollenLabels[$nRolle]) ? $rollenLabels[$nRolle] : $nRolle);
            if ($nZuordnung !== null) {
                $nRolleFilter = implode('|', array_values(array_unique(array_values($nZuordnung))));
                $nTipp = array();
                foreach ($nZuordnung as $zSite => $zRolle) {
                    $nTipp[] = (isset($standortNamenNutzer[$zSite]) ? $standortNamenNutzer[$zSite] : $zSite) . ': '
                        . (isset($rollenLabels[$zRolle]) ? $rollenLabels[$zRolle] : $zRolle);
                }
                $nRolleZelle = '<span class="fm-badge fm-badge-ok" title="' . FM\Ui\Layout::esc(implode(' · ', $nTipp)) . '">'
                    . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.rolle_pro_standort_n', count($nZuordnung))) . '</span>';
            }
            echo '<tr class="' . ($nAktiv ? '' : 'fm-row-error') . '" data-rolle="' . FM\Ui\Layout::esc($nRolleFilter)
                . '" data-status="' . FM\Ui\Layout::esc($nState) . '" data-mfa="' . FM\Ui\Layout::esc($mfaFilterWert) . '">';
            echo '<td>' . FM\Ui\Layout::esc($nName !== '' ? $nName : '-') . '</td>';
            echo '<td class="fm-col-email">' . FM\Ui\Layout::esc((string)$n['email']) . '</td>';
            echo '<td class="fm-col-rolle">' . $nRolleZelle . '</td>';
            $nStatusWort = $nAktiv ? $aktivWort : $deaktiviertWort;
            echo '<td class="fm-col-status"><span class="fm-status-punkt" data-status="' . ($nAktiv ? 'aktiv' : 'inaktiv') . '"'
                . ' role="img" aria-label="' . FM\Ui\Layout::esc($nStatusWort) . '" title="' . FM\Ui\Layout::esc($nStatusWort) . '"></span></td>';

            echo '<td class="fm-col-mfa">' . FM\Ui\Layout::esc(isset($mfaOptionen[$mfaFilterWert]) ? $mfaOptionen[$mfaFilterWert] : $mfa) . '</td>';

            echo '<td>';
            if ($istInhaber && $istSelbst) {
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" '
                    . 'data-modal-oeffnen="fm-eigenes-konto-modal" '
                    . 'aria-label="' . $bearbeitenAria . '" title="' . $bearbeitenAria . '">'
                    . FM\Ui\Layout::iconEdit() . '</button>' . "\n";
            } elseif ($istInhaber) {
                $nStandortRollen = isset($n['_standort_rollen']) ? $n['_standort_rollen'] : null;
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-nutzer-bearbeiten'
                    . ' data-nutzer-id="' . $uid . '"'
                    . ' data-nutzer-name="' . FM\Ui\Layout::esc($nName) . '"'
                    . ' data-nutzer-email="' . FM\Ui\Layout::esc((string)$n['email']) . '"'
                    . ' data-nutzer-rolle="' . FM\Ui\Layout::esc($nRolle) . '"'
                    . ' data-nutzer-rolle-modus="' . FM\Ui\Layout::esc((string)($n['rolle_modus'] ?? 'global')) . '"'
                    . ' data-nutzer-standort-rollen="' . FM\Ui\Layout::esc(json_encode($nStandortRollen !== null ? $nStandortRollen : array())) . '"'
                    . ' data-nutzer-aktiv="' . ($nAktiv ? '1' : '0') . '"'
                    . ' data-nutzer-remotesupport="' . ($istRemoteSupport ? '1' : '0') . '"'
                    . ' aria-label="' . $bearbeitenAria . '" title="' . $bearbeitenAria . '">'
                    . FM\Ui\Layout::iconEdit() . '</button>' . "\n";

                if (!$istRemoteSupport) {
                    echo '<button type="button" class="fm-btn-icon-aktion fm-btn-loeschen" data-nutzer-loeschen'
                        . ' data-nutzer-id="' . $uid . '"'
                        . ' data-nutzer-email="' . FM\Ui\Layout::esc((string)$n['email']) . '"'
                        . ' aria-label="' . $loeschenAria . '" title="' . $loeschenAria . '">'
                        . FM\Ui\Layout::iconTrash() . '</button>' . "\n";
                }
            } else {
                echo '-';
            }
            echo '</td>';

            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";

        if ($istInhaber) {

            $vbUserId   = ($bearbeitenOffen !== null) ? (int)$bearbeitenOffen['user_id'] : 0;
            $vbName     = ($bearbeitenOffen !== null) ? (string)$bearbeitenOffen['name'] : '';
            $vbEmail    = ($bearbeitenOffen !== null) ? (string)$bearbeitenOffen['email'] : '';
            $vbRolle    = ($bearbeitenOffen !== null) ? (string)$bearbeitenOffen['rolle'] : '';
            $vbAktiv    = ($bearbeitenOffen !== null) && !empty($bearbeitenOffen['aktiv']);
            $vbFehler   = ($bearbeitenOffen !== null) ? (string)$bearbeitenOffen['fehler'] : '';

            $vbIstRemoteSupport = ($bearbeitenOffen !== null) && FM\Auth::istRemoteSupport($vbEmail);

            $esc = function (string $t): string { return FM\Ui\Layout::esc($t); };
            $konto = FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.name'),
                '<input type="text" name="name" id="fm-nb-name" value="' . $esc($vbName) . '"' . ($vbIstRemoteSupport ? ' readonly' : '') . '>');
            $konto .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.email'),
                '<input type="email" name="email" id="fm-nb-email" value="' . $esc($vbEmail) . '"' . ($vbIstRemoteSupport ? ' readonly' : '')
                . ' required data-pop-pflicht>', array('pflicht' => true));
            $konto .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.status'),
                '<label class="fm-switch"><input type="checkbox" name="aktiv" value="1" id="fm-nb-aktiv"' . ($vbAktiv ? ' checked' : '') . '>'
                . '<span class="fm-switch-track"></span></label>'
                . '<span id="fm-nb-aktiv-label" class="fm-switch-label">' . $esc($vbAktiv ? FM\Lang::t('einstellungen.gemeinsam.aktiv') : FM\Lang::t('einstellungen.gemeinsam.deaktiviert')) . '</span>',
                array('tag' => 'div'));

            $rolle = '';
            if (count($rollenAuswahl) > 2) {
                $vbModus = ($bearbeitenOffen !== null && isset($bearbeitenOffen['rolle_modus']) && $bearbeitenOffen['rolle_modus'] === 'pro_standort')
                    ? 'pro_standort' : 'global';
                $rolle .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.nutzer.rolle_modus_label'),
                    FM\Ui\Popup::segment('fm-nb-rolle-modus', array(
                        'global' => array(FM\Lang::t('einstellungen.nutzer.rolle_modus_global'), FM\Ui\Popup::icon('rolle')),
                        'pro_standort' => array(FM\Lang::t('einstellungen.nutzer.rolle_modus_pro_standort'), FM\Ui\Popup::icon('pin')),
                    ), $vbModus, ' name="rolle_modus"'), array('tag' => 'div'));
            }
            $rollenOptionen = '';
            foreach ($rollenAuswahl as $rWert => $rLabel) {
                $rollenOptionen .= '<option value="' . $esc($rWert) . '"' . (($rWert === $vbRolle) ? ' selected' : '') . '>' . $esc($rLabel) . '</option>' . "\n";
            }
            $rolle .= FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.gemeinsam.rolle'),
                '<select name="rolle" id="fm-nb-rolle"' . ($vbIstRemoteSupport ? ' disabled' : '') . '>' . "\n" . $rollenOptionen . '</select>'
                . '<input type="hidden" name="rolle" id="fm-nb-rolle-versteckt" value="' . $esc($vbRolle) . '"' . ($vbIstRemoteSupport ? '' : ' disabled') . '>',
                array('attr' => ' id="fm-nb-rolle-zeile"', 'pflicht' => true));
            if (count($rollenAuswahl) > 2) {

                $rolle .= '<div id="fm-nb-standort-rollen" class="fm-standort-rollen-box" hidden>' . "\n"
                    . '<div id="fm-nb-standort-zeilen"></div>' . "\n"
                    . '<label class="fm-form-label"><span class="fm-form-label-text fm-nb-standort-zeile-label">' . FM\Ui\Popup::icon('pin')
                    . $esc(FM\Lang::t('einstellungen.nutzer.standort_hinzufuegen_label')) . '</span>'
                    . '<span class="fm-form-control fm-nb-standort-suche-feld">'
                    . '<input type="text" id="fm-nb-standort-suche" autocomplete="off" data-weitere="' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.nutzer.standort_weitere')) . '" placeholder="'
                    . $esc(FM\Lang::t('einstellungen.nutzer.standort_hinzufuegen_platzhalter')) . '">'
                    . '<div id="fm-nb-standort-vorschlaege" class="fm-nb-standort-vorschlaege" hidden></div>'
                    . '</span></label>' . "\n" . '</div>' . "\n";
            }

            $pw = FM\Ui\Popup::zeile(FM\Lang::t('einstellungen.nutzer.neues_passwort_label'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
                . '<input type="password" name="neues_passwort" id="fm-nb-pw" autocomplete="new-password" placeholder="'
                . $esc(FM\Lang::t('kopf.passwort_mindestens', FM\Auth::MIN_LEN)) . '">'
                . '<span class="fm-status-icon" aria-hidden="true"></span></span>'
                . FM\Ui\Popup::passwortKnoepfe('fm-nb-pw', 'fm-nb-pw-wdh') . '</span>',
                array('attr' => ' id="fm-nb-pw-zeile"' . ($vbIstRemoteSupport ? ' hidden' : '')));
            $pw .= FM\Ui\Popup::zeile(FM\Lang::t('kopf.passwort_wiederholen'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
                . '<input type="password" name="neues_passwort_wdh" id="fm-nb-pw-wdh" autocomplete="new-password">'
                . '<span class="fm-status-icon" aria-hidden="true"></span></span>' . FM\Ui\Popup::knopfPlatz(2) . '</span>',
                array('attr' => ' id="fm-nb-pw-wdh-zeile" data-pop-sperre="fm-nb-pw="' . ($vbIstRemoteSupport ? ' hidden' : '')));
            $pw .= '<p class="fm-form-help" id="fm-nb-pw-hinweis"' . ($vbIstRemoteSupport ? '' : ' hidden') . '>'
                . $esc(FM\Lang::t('einstellungen.nutzer.pw_hinweis_aktivierung')) . '</p>' . "\n";

            $inhalt = FM\Ui\Popup::reiter('nb', array(
                'konto' => array(FM\Lang::t('einstellungen.nutzer.reiter_konto'), FM\Ui\Popup::icon('person')),
                'rolle' => array(FM\Lang::t('einstellungen.gemeinsam.rolle'), FM\Ui\Popup::icon('rolle')),
                'passwort' => array(FM\Lang::t('kopf.reiter_passwort'), FM\Ui\Popup::icon('schluessel')),
            ));
            $inhalt .= '<form id="fm-nb-form" method="post" action="settings.php" class="fm-form-row">' . "\n"
                . '<input type="hidden" name="aktion" value="nutzer_bearbeiten">' . "\n"
                . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">' . "\n"
                . '<input type="hidden" name="user_id" id="fm-nb-user-id" value="' . $vbUserId . '">' . "\n"
                . FM\Ui\Popup::reiterInhalt('nb', 'konto', $konto, true)
                . FM\Ui\Popup::reiterInhalt('nb', 'rolle', $rolle, false)
                . FM\Ui\Popup::reiterInhalt('nb', 'passwort', $pw, false)
                . '</form>' . "\n";

            $fuss = FM\Ui\Popup::fuss(
                '<button type="submit" form="fm-nb-form" class="fm-btn" data-pop-absenden>' . $esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>',
                '<button type="button" class="fm-btn fm-btn-danger" id="fm-nb-loeschen"' . ($vbIstRemoteSupport ? ' hidden' : '') . '>'
                . FM\Ui\Layout::iconTrash() . $esc(FM\Lang::t('einstellungen.nutzer.loeschen_knopf')) . '</button>'
            );
            echo FM\Ui\Popup::karte('fm-nutzer-modal', FM\Lang::t('einstellungen.nutzer.bearbeiten_titel'), $inhalt, $fuss, array(
                'offen' => $bearbeitenOffen !== null,
                'meldung' => $vbFehler !== '' ? '<div class="fm-banner fm-banner-danger" id="fm-nb-fehler">' . $esc($vbFehler) . '</div>' : '',
            ));

            echo FM\Ui\Layout::passwortPruefungSkript('fm-nb-pw', 'fm-nb-pw-wdh', FM\Auth::MIN_LEN, true);

            echo FM\Ui\Popup::loeschabfrage('fm-nutzer-loeschen-modal', array(
                'titel' => FM\Lang::t('einstellungen.nutzer.loeschen_titel'),
                'frage' => FM\Lang::t('loeschen.frage_nutzer'),
                'folgen' => array('anmeldung' => FM\Lang::t('loeschen.folge_anmeldung')),
                'name' => true,
                'knopf' => FM\Lang::t('einstellungen.nutzer.endgueltig_loeschen_knopf'),
                'form' => array('action' => 'settings.php', 'felder' =>
                    '<input type="hidden" name="aktion" value="nutzer_loeschen">'
                    . '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">'
                    . '<input type="hidden" name="user_id" id="fm-nl-user-id" value="">'),
            ));
        }
    }
    }

    if ($einmalig !== null && $einmalig['art'] === 'totp_start') {
        echo '<div class="fm-banner fm-banner-info">' . "\n";
        echo '<p>' . FM\Lang::t('einstellungen.nutzer.totp_geheimnis', FM\Ui\Layout::esc($einmalig['gruppen'])) . '</p>' . "\n";
        $qr = FM\Totp::qrSvg($einmalig['uri']);
        if ($qr !== '') {
            echo $qr . "\n";
        }
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="totp_bestaetigen">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<input type="hidden" name="user_id" value="' . (int)$einmalig['user_id'] . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.zwei_faktor_code_app')) . '</span>'
            . '<span class="fm-form-control"><input type="text" name="code" autocomplete="one-time-code" required></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.bestaetigen')) . '</button>' . "\n";
        echo '</form>' . "\n";
        echo '</div>' . "\n";
    }

    if ($einmalig !== null && $einmalig['art'] === 'email_mfa_start') {
        echo '<div class="fm-banner fm-banner-info">' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('kopf.zwei_faktor_code_gesendet')) . '</p>' . "\n";
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="email_mfa_bestaetigen">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<input type="hidden" name="user_id" value="' . (int)$einmalig['user_id'] . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.zwei_faktor_code_mail')) . '</span>'
            . '<span class="fm-form-control"><input type="text" name="code" autocomplete="one-time-code" required></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.bestaetigen')) . '</button>' . "\n";
        echo '</form>' . "\n";
        echo '</div>' . "\n";
    }

    echo '</div>' . "\n";

    echo '<div class="fm-tabpanel' . ($tab === 'sicherheit' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="sicherheit">' . "\n";
    if (!FM\Rollen::darf($user, 'inhaber')) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.berechtigung')) . '</p>' . "\n";
    } elseif ($securityGesperrt) {

        echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.titel')) . '</h3>' . "\n";

        echo '<p class="fm-form-help">' . FM\Lang::t('einstellungen.sicherheit.gesperrt_hinweis') . '</p>' . "\n";
        $aktivWort = FM\Lang::t('einstellungen.gemeinsam.aktiv');
        $ausWort   = FM\Lang::t('einstellungen.gemeinsam.aus');
        echo '<table class="fm-table fm-table-eigenschaften"><tbody>' . "\n";
        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.email_verfuegbar_label')) . '</td><td>'
            . FM\Ui\Layout::esc(!empty($securityCfgAnzeige['email_2fa_erlaubt']) ? $aktivWort : $ausWort) . '</td></tr>' . "\n";
        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.totp_verfuegbar_label')) . '</td><td>'
            . FM\Ui\Layout::esc(!empty($securityCfgAnzeige['totp_2fa_erlaubt']) ? $aktivWort : $ausWort) . '</td></tr>' . "\n";
        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.erzwingen_label')) . '</td><td>'
            . FM\Ui\Layout::esc(!empty($securityCfgAnzeige['zwei_faktor_erzwingen']) ? $aktivWort : $ausWort) . '</td></tr>' . "\n";
        echo '</tbody></table>' . "\n";
    } else {
        $secEmail = !empty($securityCfgAnzeige['email_2fa_erlaubt']);
        $secTotp  = !empty($securityCfgAnzeige['totp_2fa_erlaubt']);
        $secForce = !empty($securityCfgAnzeige['zwei_faktor_erzwingen']);
        $aktivWort = FM\Lang::t('einstellungen.gemeinsam.aktiv');
        $ausWort   = FM\Lang::t('einstellungen.gemeinsam.aus');
        echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.titel')) . '</h3>' . "\n";
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="security_config_speichern">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";

        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.email_verfuegbar_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="email_2fa_erlaubt" value="1" id="fm-sec-email"'
            . ($secEmail ? ' checked' : '') . ($secForce ? ' disabled' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '<span class="fm-switch-label">' . FM\Ui\Layout::esc($secEmail ? $aktivWort : $ausWort) . '</span>'

            . ($secForce ? '<input type="hidden" name="email_2fa_erlaubt" value="1">' : '')
            . '</span></label>' . "\n";
        $secEmailHilfe = FM\Lang::t('einstellungen.sicherheit.email_hilfe')
            . ($secForce ? (' ' . FM\Lang::t('einstellungen.sicherheit.email_hilfe_erzwungen_zusatz')) : '');
        echo '<span class="fm-form-help">' . $secEmailHilfe . '</span>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.totp_verfuegbar_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="totp_2fa_erlaubt" value="1" id="fm-sec-totp"'
            . ($secTotp ? ' checked' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '<span class="fm-switch-label">' . FM\Ui\Layout::esc($secTotp ? $aktivWort : $ausWort) . '</span>'
            . '</span></label>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.totp_hilfe')) . '</span>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.erzwingen_label')) . '</span>'
            . '<span class="fm-form-control">'
            . '<label class="fm-switch"><input type="checkbox" name="zwei_faktor_erzwingen" value="1" id="fm-sec-erzwingen"'
            . ($secForce ? ' checked' : '') . '>'
            . '<span class="fm-switch-track"></span></label>'
            . '<span class="fm-switch-label">' . FM\Ui\Layout::esc($secForce ? $aktivWort : $ausWort) . '</span>'
            . '</span></label>' . "\n";
        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.sicherheit.erzwingen_hilfe')) . '</span>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>' . "\n";
        echo '</form>' . "\n";
        echo '<script>(function () {' . "\n"
            . '  var erzwingen = document.getElementById("fm-sec-erzwingen");' . "\n"
            . '  var email = document.getElementById("fm-sec-email");' . "\n"
            . '  if (!erzwingen || !email) { return; }' . "\n"
            . '  erzwingen.addEventListener("change", function () {' . "\n"
            . '    if (erzwingen.checked) { email.checked = true; }' . "\n"
            . '    email.disabled = erzwingen.checked;' . "\n"
            . '  });' . "\n"
            . '})();</script>' . "\n";
    }
    echo '</div>' . "\n";

    if (FM\Rollen::darf($user, 'inhaber')) {
        echo '<div class="fm-tabpanel' . ($tab === 'mail' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="mail">' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.hinweis')) . '</p>' . "\n";
        $mailBadgeKlasse = !empty($mailCfg['probed_ok']) ? 'fm-badge-ok' : 'fm-badge-warn';
        $mailBadgeText   = !empty($mailCfg['probed_ok'])
            ? FM\Lang::t('einstellungen.mail.status_ok')
            : FM\Lang::t('einstellungen.mail.status_nicht_geprueft');
        echo '<p><span class="fm-badge ' . $mailBadgeKlasse . '">' . FM\Ui\Layout::esc($mailBadgeText) . '</span></p>' . "\n";

        if ($mailGesperrt) {

            echo '<p class="fm-form-help">' . FM\Lang::t('einstellungen.mail.gesperrt_hinweis') . '</p>' . "\n";
            echo '<table class="fm-table fm-table-eigenschaften"><tbody>' . "\n";
            echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.absenderadresse_label')) . '</td><td>' . FM\Ui\Layout::esc((string)$mailCfg['from']) . '</td></tr>' . "\n";
            $wegJetzt = (isset($mailCfg['weg']) && $mailCfg['weg'] === 'smtp') ? 'smtp' : 'sendmail';
            echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.versandweg_label')) . '</td><td>'
                . FM\Ui\Layout::esc($wegJetzt === 'smtp' ? FM\Lang::t('einstellungen.mail.versandweg_smtp') : FM\Lang::t('einstellungen.mail.versandweg_sendmail')) . '</td></tr>' . "\n";
            if ($wegJetzt === 'smtp') {
                echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_host_label')) . '</td><td>' . FM\Ui\Layout::esc((string)$mailCfg['smtp_host']) . '</td></tr>' . "\n";
                echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_port_label')) . '</td><td>' . (int)$mailCfg['smtp_port'] . '</td></tr>' . "\n";
                echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_nutzer_label')) . '</td><td>' . FM\Ui\Layout::esc((string)$mailCfg['smtp_user']) . '</td></tr>' . "\n";
                $versJetzt = isset($mailCfg['smtp_verschluesselung']) ? (string)$mailCfg['smtp_verschluesselung'] : 'starttls';
                echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.verschluesselung_label')) . '</td><td>' . FM\Ui\Layout::esc($versJetzt) . '</td></tr>' . "\n";
            }
            echo '</tbody></table>' . "\n";

            echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
            echo '<button type="submit" name="aktion" value="mail_testen" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.testmail_knopf')) . '</button>' . "\n";
            echo '</form>' . "\n";
        } else {
            echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
            echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.absenderadresse_label')) . '</span>'
                . '<span class="fm-form-control"><input type="email" name="from" value="' . FM\Ui\Layout::esc((string)$mailCfg['from']) . '"></span></label>' . "\n";

            $wegJetzt = (isset($mailCfg['weg']) && $mailCfg['weg'] === 'smtp') ? 'smtp' : 'sendmail';
            echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.versandweg_label')) . '</span>'
                . '<span class="fm-form-control"><select name="weg" id="fm-mail-weg">'
                . '<option value="sendmail"' . ($wegJetzt === 'sendmail' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.versandweg_sendmail')) . '</option>'
                . '<option value="smtp"' . ($wegJetzt === 'smtp' ? ' selected' : '') . '>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.versandweg_smtp')) . '</option>'
                . '</select></span></label>' . "\n";

            echo '<label class="fm-form-label fm-mail-smtp-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_host_label')) . '</span>'
                . '<span class="fm-form-control"><input type="text" name="smtp_host" value="' . FM\Ui\Layout::esc((string)$mailCfg['smtp_host']) . '"></span></label>' . "\n";
            echo '<label class="fm-form-label fm-mail-smtp-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_port_label')) . '</span>'
                . '<span class="fm-form-control"><input type="number" name="smtp_port" value="' . (int)$mailCfg['smtp_port'] . '"></span></label>' . "\n";
            echo '<label class="fm-form-label fm-mail-smtp-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_nutzer_label')) . '</span>'
                . '<span class="fm-form-control"><input type="text" name="smtp_user" value="' . FM\Ui\Layout::esc((string)$mailCfg['smtp_user']) . '"></span></label>' . "\n";
            echo '<label class="fm-form-label fm-mail-smtp-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.smtp_passwort_label')) . '</span>'
                . '<span class="fm-form-control"><input type="password" name="smtp_pass" value="" autocomplete="new-password"></span></label>' . "\n";
            echo '<p class="fm-form-help fm-mail-smtp-feld">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.passwort_hinweis')) . '</p>' . "\n";
            $versJetzt = isset($mailCfg['smtp_verschluesselung']) ? (string)$mailCfg['smtp_verschluesselung'] : 'starttls';
            echo '<label class="fm-form-label fm-mail-smtp-feld"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.verschluesselung_label')) . '</span>'
                . '<span class="fm-form-control"><select name="smtp_verschluesselung">';
            foreach (array(
                'starttls' => FM\Lang::t('einstellungen.mail.verschluesselung_starttls'),
                'ssl'      => FM\Lang::t('einstellungen.mail.verschluesselung_ssl'),
                'keine'    => FM\Lang::t('einstellungen.mail.verschluesselung_keine'),
            ) as $wert => $text) {
                echo '<option value="' . FM\Ui\Layout::esc($wert) . '"' . ($versJetzt === $wert ? ' selected' : '') . '>'
                    . FM\Ui\Layout::esc($text) . '</option>';
            }
            echo '</select></span></label>' . "\n";

            echo '<button type="submit" name="aktion" value="mail_config_speichern" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>' . "\n";
            echo '<button type="submit" name="aktion" value="mail_testen" class="fm-btn fm-btn-ghost">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.mail.testmail_knopf')) . '</button>' . "\n";
            echo '</form>' . "\n";

            echo '<script>(function () {' . "\n";
            echo '  var auswahl = document.getElementById("fm-mail-weg");' . "\n";
            echo '  var felder = document.querySelectorAll(".fm-mail-smtp-feld");' . "\n";
            echo '  if (!auswahl) { return; }' . "\n";
            echo '  function aktualisieren() {' . "\n";
            echo '    var istSmtp = auswahl.value === "smtp";' . "\n";
            echo '    felder.forEach(function (f) { f.hidden = !istSmtp; });' . "\n";
            echo '  }' . "\n";
            echo '  auswahl.addEventListener("change", aktualisieren);' . "\n";
            echo '  aktualisieren();' . "\n";
            echo '})();</script>' . "\n";
        }
        echo '</div>' . "\n";
    }

    echo '<div class="fm-tabpanel' . ($tab === 'lizenz' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="lizenz">' . "\n";

    if (!FM\Rollen::darf($user, 'inhaber')) {
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.berechtigung')) . '</p>' . "\n";
    } else {
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="lizenz_aktivieren">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.einfuegen_label')) . '</span>'
            . '<span class="fm-form-control"><textarea class="fm-code fm-textarea-breit" name="lizenz_zertifikat" rows="3" required></textarea></span></label>' . "\n";

        echo '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.hilfetext')) . '</span>' . "\n";
        echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.aktivieren_knopf')) . '</button>' . "\n";
        echo '</form>' . "\n";

        echo '<hr>' . "\n";
        if (empty($partner)) {
            echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.kein_partner')) . '</p>' . "\n";
        } else {
            echo '<table class="fm-table fm-table-eigenschaften"><tbody>' . "\n";
            echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.partner_kennung_label')) . '</td><td>' . FM\Ui\Layout::esc((string)$partner['id']) . '</td></tr>' . "\n";
            echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.name')) . '</td><td>' . FM\Ui\Layout::esc((string)$partner['name']) . '</td></tr>' . "\n";
            if (!empty($partner['ca_cert'])) {
                $ca = settings_partner_ca_payload($partner);
                if ($ca === null) {
                    echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.reiter.lizenz')) . '</td><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.nicht_lesbar')) . '</td></tr>' . "\n";
                } else {

                    $stufe = isset($ca['tier']) ? (string)$ca['tier'] : 'unbekannt';
                    echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.stufe_label')) . '</td><td><span class="fm-badge ' . settings_lizenz_stufe_badge_klasse($stufe) . '">'
                       . FM\Ui\Layout::esc($stufe === 'free' ? FM\Lang::t('einstellungen.lizenz.stufe_free') : ucfirst($stufe)) . '</span></td></tr>' . "\n";

                    $belegt = isset($partner['_standorte']) ? (int)$partner['_standorte'] : 0;
                    if (isset($ca['max_standorte'])) {
                        $max = (int)$ca['max_standorte'];
                        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.standorte_label')) . '</td><td>'
                           . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.standorte_genutzt', $belegt, $max))
                           . '</td></tr>' . "\n";
                    } else {

                        echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.standorte_label')) . '</td><td>'
                           . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.standorte_unbegrenzt', $belegt))
                           . '</td></tr>' . "\n";
                    }

                    $lizenzBis = (int)$ca['exp'] >= 253370764800
                        ? FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.unbefristet'))
                        : FM\Ui\Layout::zeit((int)$ca['exp'], 'date');
                    echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.gueltig_bis_label')) . '</td><td>' . $lizenzBis . '</td></tr>' . "\n";

                    $updBis = (isset($ca['upd']) && (is_int($ca['upd']) || is_float($ca['upd']))) ? (int)$ca['upd'] : null;
                    echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('update.lizenz_bis')) . '</td><td>'
                        . ($updBis !== null ? FM\Ui\Layout::zeit($updBis, 'date') : FM\Ui\Layout::esc(FM\Lang::t('update.lizenz_nur_manuell')))
                        . '</td></tr>' . "\n";
                }
            }

            if ($aktivesZertifikat !== '') {
                echo '<tr><td>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.aktueller_schluessel_label')) . '</td><td>'
                    . '<div class="fm-code-zeile">'
                    . '<pre class="fm-code" id="fm-aktueller-schluessel">' . FM\Ui\Layout::esc($aktivesZertifikat) . '</pre>'
                    . settings_kopieren_knopf('fm-aktueller-schluessel')
                    . '</div>'
                    . '<span class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.aktueller_schluessel_hilfetext')) . '</span>'
                    . '</td></tr>' . "\n";
            }
            echo '</tbody></table>' . "\n";
        }

        if ($chartsAnzeige !== null) {
            $cGesperrt = !empty($chartsAnzeige['gesperrt']);
            $cW = isset($chartsAnzeige['werte']) && is_array($chartsAnzeige['werte']) ? $chartsAnzeige['werte'] : array();
            echo '<hr>' . "\n";
            echo '<h3>' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.lizenz.charts_titel')) . '</h3>' . "\n";
            if ($cGesperrt) {
                echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('chart.gesperrt')) . '</p>' . "\n";
            }
            echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
            echo '<input type="hidden" name="aktion" value="charts_speichern">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
            foreach (array('max_werte' => 'chart.grenze_max', 'detail_tage' => 'chart.grenze_detail', 'stunden_tage' => 'chart.grenze_stunden') as $f => $lk) {
                $v = $cW[$f] ?? null;
                echo '<label class="fm-form-label"><span class="fm-form-label-text">' . FM\Ui\Layout::esc(FM\Lang::t($lk)) . '</span>'
                    . '<span class="fm-form-control"><input type="number" name="' . $f . '" min="0" value="'
                    . FM\Ui\Layout::esc($v === null ? '0' : (string)(int)$v) . '"' . ($cGesperrt ? ' disabled' : '') . '></span></label>' . "\n";
            }
            if (!$cGesperrt) {
                echo '<button type="submit" class="fm-btn">' . FM\Ui\Layout::esc(FM\Lang::t('einstellungen.gemeinsam.speichern')) . '</button>' . "\n";
            }
            echo '</form>' . "\n";
        }
    }
    echo '</div>' . "\n";

    if (isset($reiter['updates'])) {
        echo '<div class="fm-tabpanel' . ($tab === 'updates' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="updates">' . "\n";
        if ($updatesAnzeige !== null) {
            echo FM\Ui\UpdatesReiter::html($updatesAnzeige, $csrf);
        } else {
            echo '<div class="fm-banner fm-banner-danger">' . FM\Ui\Layout::esc(FM\Lang::t('update.code.intern')) . '</div>' . "\n";
        }
        echo '<script src="assets/updates.js?v=' . FM\Ui\Layout::assetVersion('updates.js') . '" defer data-fm-neu-binden></script>' . "\n";
        echo '</div>' . "\n";
    }

    echo '</div>' . "\n";

    echo FM\Ui\Layout::foot();
}

if (!defined('FM_SETTINGS_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    FM\Db::migrate($pdo);

    $chk  = FM\Ui\Layout::requireSession($pdo);
    $user = FM\Rollen::klammereNutzer(FM\Auth::userById($pdo, (int)$chk['user_id']), $pdo);

    $sid  = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $csrf = FM\Ui\Layout::csrfToken($sid);
    $now  = time();

    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $wer = array(
        'id' => (int)$chk['user_id'], 'email' => isset($user['email']) ? (string)$user['email'] : '',
        'herkunft' => $herkunft, 'rolle' => isset($user['rolle']) ? (string)$user['rolle'] : '',
    );

    $einmalig = null;

    $bearbeitenOffen = null;

    $flash    = FM\Ui\Layout::flashLesen($pdo);
    $msg      = $flash['msg'];
    $tab      = (isset($_GET['tab']) && in_array($_GET['tab'], SETTINGS_REITER, true)) ? (string)$_GET['tab'] : 'standort';

    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $aktion   = isset($_POST['aktion']) ? (string)$_POST['aktion'] : '';
        $csrfIst  = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';

        switch ($aktion) {
            case 'standort_anlegen':
                $baseUrl  = isset($cfg['base_url']) ? (string)$cfg['base_url'] : '';
                $caCert   = isset($cfg['ca_cert']) ? (string)$cfg['ca_cert'] : '';
                $srvChain = isset($cfg['srv_chain']) ? (string)$cfg['srv_chain'] : '';

                $weg = (string)($_POST['weg'] ?? 'standort');
                if ($weg === 'hinzufuegen' || $weg === 'ersetzen') {
                    $r = settings_gateway_code(
                        $pdo, $chk, $csrf, $csrfIst, $wer, $weg, (string)($_POST['ziel_site'] ?? ''),
                        (string)($_POST['ziel_geraet'] ?? ''), $baseUrl, $caCert, $srvChain, $now
                    );
                } else {
                    $weg = 'standort';
                    $r = settings_standort_anlegen(
                        $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['name'] ?? ''),
                        $baseUrl, $caCert, $srvChain, $now,
                        (string)($_POST['tresor'] ?? ''), (string)($_POST['site_id'] ?? '')
                    );
                }
                $tab = 'standort';

                if ($r['ok']) {
                    $einmalig = array(
                        'art' => 'bereitstellungscode', 'code' => $r['deploy_code'],
                        'name' => $weg === 'standort' ? trim((string)($_POST['name'] ?? '')) : (string)$r['name'],
                        'weg' => $weg, 'expires' => (int)$r['expires'],
                        'hinweis' => !empty($r['name_vergeben']) ? settings_msg_banner('standort_name_vergeben')['text'] : '',
                    );
                } else {
                    $einmalig = array(
                        'art' => 'code_neu_fehler', 'weg' => $weg, 'name' => (string)($_POST['name'] ?? ''),
                        'ziel_site' => (string)($_POST['ziel_site'] ?? ''), 'ziel_geraet' => (string)($_POST['ziel_geraet'] ?? ''),
                        'fehler' => settings_msg_banner(($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler')['text'],
                    );
                }
                break;

            case 'nutzer_anlegen':
                $standortRollenNeuPost = array();
                if (isset($_POST['standort_rolle']) && is_array($_POST['standort_rolle'])) {
                    foreach ($_POST['standort_rolle'] as $sidNeu => $rolleWertNeu) {
                        if (is_string($sidNeu) && is_string($rolleWertNeu) && $rolleWertNeu !== '') {
                            $standortRollenNeuPost[$sidNeu] = $rolleWertNeu;
                        }
                    }
                }
                $r = settings_nutzer_anlegen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['email'] ?? ''),
                    (string)($_POST['passwort'] ?? ''), (string)($_POST['passwort_wdh'] ?? ''),
                    (string)($_POST['rolle'] ?? ''), $now, (string)($_POST['name'] ?? ''), $cfg,
                    (string)($_POST['rolle_modus'] ?? 'global'), $standortRollenNeuPost
                );
                if ($r['ok']) {
                    FM\Session::setFlash($pdo, $sid, array('banner_msg' => 'nutzer_angelegt'));
                    header('Location: settings.php?tab=nutzer');
                    exit;
                }

                $tab = 'nutzer';
                $einmalig = array(
                    'art' => 'nutzer_neu_fehler', 'name' => (string)($_POST['name'] ?? ''),
                    'email' => (string)($_POST['email'] ?? ''), 'rolle' => (string)($_POST['rolle'] ?? ''),
                    'rolle_modus' => (string)($_POST['rolle_modus'] ?? 'global'), 'standort_rollen' => $standortRollenNeuPost,
                    'fehler' => settings_msg_banner(($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler')['text'],
                );
                break;

            case 'nutzer_bearbeiten':
                $standortRollenPost = array();
                if (isset($_POST['standort_rolle']) && is_array($_POST['standort_rolle'])) {

                    foreach ($_POST['standort_rolle'] as $siteIdPost => $rolleWert) {
                        if (is_string($siteIdPost) && is_string($rolleWert) && $rolleWert !== '') {
                            $standortRollenPost[$siteIdPost] = $rolleWert;
                        }
                    }
                }
                $r = settings_nutzer_bearbeiten(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0),
                    (string)($_POST['name'] ?? ''), (string)($_POST['email'] ?? ''),
                    (string)($_POST['rolle'] ?? ''), (string)($_POST['aktiv'] ?? '') === '1',
                    (string)($_POST['neues_passwort'] ?? ''), (string)($_POST['neues_passwort_wdh'] ?? ''), $now, $cfg,
                    (string)($_POST['rolle_modus'] ?? 'global'), $standortRollenPost
                );
                $tab = 'nutzer';
                if ($r['ok'] && $r['passwort'] !== '') {

                    $einmalig = array(
                        'art' => 'nutzer_aktiviert', 'passwort' => $r['passwort'],
                        'user_id' => (int)($_POST['user_id'] ?? 0),
                    );
                    $msg = 'nutzer_bearbeitet';
                } elseif ($r['ok']) {
                    FM\Session::setFlash($pdo, $sid, array('banner_msg' => 'nutzer_bearbeitet'));
                    header('Location: settings.php?tab=nutzer');
                    exit;
                } else {

                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                    $bearbeitenOffen = array(
                        'user_id' => (int)($_POST['user_id'] ?? 0),
                        'name'    => (string)($_POST['name'] ?? ''),
                        'email'   => (string)($_POST['email'] ?? ''),
                        'rolle'   => (string)($_POST['rolle'] ?? ''),
                        'aktiv'   => (string)($_POST['aktiv'] ?? '') === '1',
                        'fehler'  => settings_msg_banner($msg)['text'],
                    );
                    $msg = '';
                }
                break;

            case 'eigenes_konto_bearbeiten':

                $rEigen = settings_eigenes_konto_bearbeiten(
                    $pdo, $chk, $csrf, $csrfIst, $wer,
                    (string)($_POST['name'] ?? ''), (string)($_POST['email'] ?? ''),
                    (string)($_POST['aktuelles'] ?? ''), (string)($_POST['neues_passwort'] ?? ''),
                    (string)($_POST['neues_passwort_wdh'] ?? ''), (string)($_POST['zwei_faktor_code'] ?? ''),
                    $sid, $now
                );
                $zurueckZiel = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));

                if (!empty($rEigen['email_bestaetigung_noetig'])) {
                    login_mail_code_senden($pdo, $cfg, array('email' => $rEigen['email_bestaetigung_noetig']), $sid, $now);
                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'schritt' => 'email_aendern_code'));
                    header('Location: ' . $zurueckZiel);
                    exit;
                }
                if ($rEigen['ok'] && isset($_POST['sprache'])) {
                    settings_sprache_speichern($pdo, $wer, (string)$_POST['sprache']);
                }
                $msgEigen = $rEigen['ok'] ? 'ok' : (($rEigen['fehlercode'] !== '') ? $rEigen['fehlercode'] : 'fehler');

                FM\Session::setFlash($pdo, $sid, array(
                    'offen' => !$rEigen['ok'],
                    'msg'   => $msgEigen,
                    'name'  => (string)($_POST['name'] ?? ''),
                    'email' => (string)($_POST['email'] ?? ''),
                ));
                header('Location: ' . $zurueckZiel);
                exit;

            case 'zwei_faktor_email_aendern_bestaetigen':

                $rEmailAendern = settings_eigenes_konto_email_aendern_bestaetigen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, $sid, (string)($_POST['code'] ?? ''), $now
                );
                $zurueckEmailAendern = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));
                if ($rEmailAendern['ok']) {
                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'msg' => 'ok'));
                } else {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'schritt' => 'email_aendern_code',
                        'msg' => ($rEmailAendern['fehlercode'] !== '') ? $rEmailAendern['fehlercode'] : 'fehler',
                    ));
                }
                header('Location: ' . $zurueckEmailAendern);
                exit;

            case 'nutzer_rolle_setzen':
                $r = settings_nutzer_rolle_setzen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0),
                    (string)($_POST['rolle'] ?? ''), $now
                );
                $msg = $r['ok'] ? 'rolle_gesetzt' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=nutzer');
                exit;

            case 'nutzer_aktivieren':
                $r = settings_nutzer_aktivieren($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now, $cfg);
                if ($r['ok'] && $r['passwort'] !== '') {

                    $tab = 'nutzer';
                    $einmalig = array(
                        'art' => 'nutzer_aktiviert', 'passwort' => $r['passwort'],
                        'user_id' => (int)($_POST['user_id'] ?? 0),
                    );
                } elseif ($r['ok']) {

                    FM\Session::setFlash($pdo, $sid, array('banner_msg' => 'nutzer_aktiviert'));
                    header('Location: settings.php?tab=nutzer');
                    exit;
                } else {
                    $tab = 'nutzer';
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                }
                break;

            case 'nutzer_deaktivieren':
                $r = settings_nutzer_deaktivieren($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now);
                $msg = $r['ok'] ? 'nutzer_deaktiviert' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=nutzer');
                exit;

            case 'nutzer_loeschen':
                $r = settings_nutzer_loeschen($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now);
                $msg = $r['ok'] ? 'nutzer_geloescht' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=nutzer');
                exit;

            case 'passwort_aendern':
                $r = settings_passwort_aendern(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0),
                    (string)($_POST['aktuelles'] ?? ''), (string)($_POST['neu'] ?? ''), $now
                );
                $msg = $r['ok'] ? 'passwort_geaendert' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=nutzer');
                exit;

            case 'totp_start':
                $r = settings_totp_start($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now, $cfg);
                $tab = 'nutzer';
                if ($r['ok']) {
                    $einmalig = array(
                        'art' => 'totp_start', 'secret' => $r['secret'], 'uri' => $r['uri'],
                        'gruppen' => $r['gruppen'], 'user_id' => (int)($_POST['user_id'] ?? 0),
                    );
                } else {
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                }
                break;

            case 'totp_bestaetigen':
                $r = settings_totp_bestaetigen($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), (string)($_POST['code'] ?? ''), $now, $cfg);
                $tab = 'nutzer';
                if ($r['ok']) {
                    $einmalig = array('art' => 'recovery', 'codes' => $r['recovery']);
                } else {
                    $msg = ($r['fehlercode'] === 'code') ? 'mfacode' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                }
                break;

            case 'email_mfa_start':
                $r = settings_email_mfa_start($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $cfg, $sid, $now);
                $tab = 'nutzer';
                if ($r['ok']) {
                    $einmalig = array('art' => 'email_mfa_start', 'user_id' => (int)($_POST['user_id'] ?? 0));
                } else {
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                }
                break;

            case 'email_mfa_bestaetigen':
                $r = settings_email_mfa_bestaetigen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $sid,
                    (string)($_POST['code'] ?? ''), $now, $cfg
                );
                $tab = 'nutzer';
                if ($r['ok']) {
                    $einmalig = array('art' => 'recovery', 'codes' => $r['recovery']);
                } else {
                    $msg = ($r['fehlercode'] === 'code') ? 'mfacode' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                }
                break;

            case 'mfa_deaktivieren':

                $r = settings_mfa_deaktivieren($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now, $cfg);
                $msgMfaAus = $r['ok'] ? 'mfa_deaktiviert' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('offen' => true, 'msg' => $msgMfaAus));
                header('Location: ' . settings_zurueck_pfad((string)($_POST['zurueck'] ?? '')));
                exit;

            case 'zwei_faktor_totp_start':
                $r = settings_totp_start($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now, $cfg);
                $zurueck2fa = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));
                if ($r['ok']) {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'schritt' => 'totp_code', 'uri' => $r['uri'], 'gruppen' => $r['gruppen'],
                    ));
                } else {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'msg' => ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler',
                    ));
                }
                header('Location: ' . $zurueck2fa);
                exit;

            case 'zwei_faktor_totp_bestaetigen':
                $r = settings_totp_bestaetigen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), (string)($_POST['code'] ?? ''), $now, $cfg
                );
                $zurueck2fa = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));
                if ($r['ok']) {

                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'msg' => 'mfa_aktiviert'));
                } elseif ($r['fehlercode'] === 'code') {

                    $userRoh2fa = settings_nutzer_roh($pdo, (int)($_POST['user_id'] ?? 0));
                    $secretRoh2fa = (!empty($userRoh2fa) && !empty($userRoh2fa['totp_secret'])) ? (string)$userRoh2fa['totp_secret'] : '';
                    if ($secretRoh2fa !== '') {
                        FM\Session::setFlash($pdo, $sid, array(
                            'offen' => true, 'schritt' => 'totp_code', 'msg' => 'code',
                            'uri' => FM\Totp::uri($secretRoh2fa, (string)$userRoh2fa['email'], 'SmartFleet'),
                            'gruppen' => FM\Totp::gruppen($secretRoh2fa),
                        ));
                    } else {
                        FM\Session::setFlash($pdo, $sid, array('offen' => true, 'msg' => 'code'));
                    }
                } else {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'msg' => ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler',
                    ));
                }
                header('Location: ' . $zurueck2fa);
                exit;

            case 'zwei_faktor_email_start':
                $r = settings_email_mfa_start($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $cfg, $sid, $now);
                $zurueck2fa = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));
                if ($r['ok']) {
                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'schritt' => 'email_code'));
                } else {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'msg' => ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler',
                    ));
                }
                header('Location: ' . $zurueck2fa);
                exit;

            case 'zwei_faktor_email_bestaetigen':
                $r = settings_email_mfa_bestaetigen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $sid, (string)($_POST['code'] ?? ''), $now, $cfg
                );
                $zurueck2fa = settings_zurueck_pfad((string)($_POST['zurueck'] ?? ''));
                if ($r['ok']) {

                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'msg' => 'mfa_aktiviert'));
                } elseif ($r['fehlercode'] === 'code') {

                    FM\Session::setFlash($pdo, $sid, array('offen' => true, 'schritt' => 'email_code', 'msg' => 'code'));
                } else {
                    FM\Session::setFlash($pdo, $sid, array(
                        'offen' => true, 'msg' => ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler',
                    ));
                }
                header('Location: ' . $zurueck2fa);
                exit;

            case 'security_config_speichern':
                $r = settings_security_config_speichern($pdo, $chk, $csrf, $csrfIst, $wer, $_POST, $cfg, $now);
                $msg = $r['ok'] ? 'security_config_gespeichert' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=sicherheit');
                exit;

            case 'charts_speichern':
                $msg = settings_charts_speichern($pdo, $chk, $csrf, $csrfIst, $wer, $cfg, $_POST, $now);
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=lizenz');
                exit;

            case 'mail_config_speichern':
                $r = settings_mail_config_speichern($pdo, $chk, $csrf, $csrfIst, $wer, $_POST, $cfg, $now);
                $msg = $r['ok'] ? 'mail_config_gespeichert' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=mail');
                exit;

            case 'mail_testen':
                $r = settings_mail_speichern_und_testen($pdo, $chk, $csrf, $csrfIst, $wer, $_POST, $cfg, $now);
                $msg = $r['ok'] ? 'mail_ok' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=mail');
                exit;

            case 'notzugang_beenden':
                $r = settings_notzugang_beenden($pdo, $chk, $csrf, $csrfIst, $wer, $now);
                $msg = $r['ok'] ? 'notzugang_beendet' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=' . rawurlencode($tab));
                exit;

            case 'bereitstellungscode_loeschen':
                $r = settings_bereitstellungscode_loeschen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['token_hash'] ?? ''), $now
                );
                $msg = $r['ok'] ? 'bereitstellungscode_geloescht' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=standort');
                exit;

            case 'standort_bearbeiten':
                $r = settings_standort_bearbeiten(
                    $pdo, $chk, $csrf, $csrfIst, $wer,
                    (string)($_POST['site'] ?? ''), (string)($_POST['name'] ?? ''),
                    (string)($_POST['aktiv'] ?? '') === '1', $now
                );
                $msg = $r['ok'] ? 'standort_bearbeitet' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=standort');
                exit;

            case 'standort_loeschen':
                $r = settings_standort_loeschen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['site'] ?? ''),
                    isset($cfg['storage_dir']) ? (string)$cfg['storage_dir'] : '', $now
                );
                $msg = $r['ok'] ? 'standort_geloescht' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                FM\Session::setFlash($pdo, $sid, array('banner_msg' => $msg));
                header('Location: settings.php?tab=standort');
                exit;

            case 'standort_code_neu':

                $baseUrl  = isset($cfg['base_url']) ? (string)$cfg['base_url'] : '';
                $caCert   = isset($cfg['ca_cert']) ? (string)$cfg['ca_cert'] : '';
                $srvChain = isset($cfg['srv_chain']) ? (string)$cfg['srv_chain'] : '';
                $r = settings_standort_code_erneuern(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['site'] ?? ''),
                    $baseUrl, $caCert, $srvChain, $now
                );
                $tab = 'standort';
                if ($r['ok']) {
                    $siteNeu = (new FM\Store($pdo))->siteById((string)($_POST['site'] ?? ''));
                    $einmalig = array(
                        'art' => 'bereitstellungscode', 'code' => $r['deploy_code'],
                        'name' => is_array($siteNeu) && isset($siteNeu['name']) ? (string)$siteNeu['name'] : '',
                        'expires' => (int)$r['expires'],
                    );
                } else {
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                }
                break;

            case 'lizenz_aktivieren':

                $r = settings_lizenz_aktivieren(
                    $pdo, $chk, $csrf, $csrfIst, $wer,
                    (string)($_POST['lizenz_zertifikat'] ?? ''), $cfg, __DIR__ . '/../config.php', $now
                );
                $tab = 'lizenz';
                if ($r['ok']) {
                    $msg = 'lizenz_aktiviert';
                } else {
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                    if (!empty($r['manuell'])) {
                        $einmalig = array('art' => 'lizenz_manuell', 'text' => $r['manuell']);
                    }
                }
                break;

            default:
                $msg = 'fehler';
        }
    }

    $nutzerListe     = $pdo->query('SELECT id, name, email, mfa_typ, rolle, rolle_modus, state FROM fm_puser ORDER BY name')->fetchAll();

    foreach ($nutzerListe as &$nZeile) {
        $nZeile['_standort_rollen'] = FM\Rollen::standorteVon($nZeile, $pdo);
    }
    unset($nZeile);

    $mailCfg         = FM\MailConfig::loadEffective($pdo, $cfg);
    $mailGesperrt    = FM\MailConfig::locked($cfg);

    $standorte       = array();
    $standorteListe  = settings_standorte_liste($pdo);
    $offeneCodes     = settings_offene_bereitstellungscodes($pdo, $now);
    $partner         = settings_partner_laden($pdo);

    $notzugangAktiv  = FM\Notzugang::aktiv($pdo, $now, $cfg);

    $aktivesZertifikat = '';
    try {
        $cfgFrisch = FM\Config::load(__DIR__ . '/../config.php');
        $aktivesZertifikat = settings_ca_cert_ermitteln(
            isset($cfgFrisch['ca_cert']) ? (string)$cfgFrisch['ca_cert'] : '',
            isset($cfgFrisch['srv_chain']) ? (string)$cfgFrisch['srv_chain'] : ''
        );
    } catch (\Throwable $e) {

    }

    $chartsAnzeige = null;
    try {
        $cStufe = FM\Lizenz::stufeDesPartners($pdo);
        if ($cStufe === 'enterprise' && FM\Rollen::darf($user, 'inhaber')) {
            $chartsAnzeige = array(
                'werte'    => FM\Chart::wirksam($pdo, $cStufe, $cfg, ''),
                'gesperrt' => FM\Chart::locked($cfg),
            );
        }
    } catch (\Throwable $e) {
        $chartsAnzeige = null;
    }

    $updatesAnzeige = null;
    if (FM\Rollen::darf($user, 'inhaber')) {
        try {
            $updatesAnzeige = FM\UpdatePlaner::uebersicht($pdo, $cfg, $now);
        } catch (\Throwable $e) {
            error_log('fm settings: Reiter Updates: ' . $e->getMessage());
        }
    }

    if ($einmalig === null && isset($_GET['code_weg']) && in_array($_GET['code_weg'], array('hinzufuegen', 'ersetzen'), true)) {
        $tab = 'standort';
        $einmalig = array('art' => 'code_vorwahl', 'weg' => (string)$_GET['code_weg'],
            'ziel_site' => isset($_GET['ziel_site']) && is_string($_GET['ziel_site']) ? $_GET['ziel_site'] : '',
            'ziel_geraet' => isset($_GET['ziel_geraet']) && is_string($_GET['ziel_geraet']) ? $_GET['ziel_geraet'] : '');
    }

    settings_seite_rendern(
        $user, $nutzerListe, $mailCfg, $standorte, $partner, $msg, $csrf, $einmalig, $notzugangAktiv, $tab,
        $offeneCodes, $mailGesperrt, $bearbeitenOffen, $flash['konto'],
        FM\Auth::remoteSupportAktiv($pdo), FM\SecurityConfig::loadEffective($pdo, $cfg),
        FM\SecurityConfig::locked($cfg), $aktivesZertifikat, $standorteListe,
        FM\Ui\VaultApi::einrichtenSichtbar($pdo, $user),
        $chartsAnzeige,
        FM\Ui\ElementBanner::html($pdo, $cfg, $user, $csrf),
        $updatesAnzeige,
        FM\Lizenz::hat(FM\Lizenz::stufeDesPartners($pdo), 'tresor')
    );
    exit;
}
