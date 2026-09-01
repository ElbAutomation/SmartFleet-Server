<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).







declare(strict_types=1);

require_once __DIR__ . '/../../lib/ErrorHandler.php';
FM\ErrorHandler::install();

date_default_timezone_set('UTC');




foreach (array('Config', 'Db', 'Auth', 'Session', 'Totp', 'Mailer', 'MailConfig', 'Audit', 'Store', 'B64', 'Cert', 'Notzugang', 'Rollen') as $m) {
    require_once __DIR__ . '/../../lib/' . $m . '.php';
}
require_once __DIR__ . '/../../lib/Api/Enroll.php';
require_once __DIR__ . '/../../lib/Ui/Layout.php';
require_once __DIR__ . '/../../lib/Ui/Enroll.php';







const SETTINGS_REITER = array('standort', 'nutzer', 'mail', 'backup', 'lizenz');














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
    $json = json_encode(array('u' => $baseUrl, 't' => $token, 'f' => $fingerprint));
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
    int $now
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'meldung' => '', 'deploy_code' => '', 'expires' => 0);

    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }



    if (!FM\Rollen::darf($wer, 'techniker')) {
        $leer['fehlercode'] = 'berechtigung';
        $leer['meldung']    = 'Dafuer fehlt die Berechtigung.';
        return $leer;
    }

    $name = trim($name);
    if ($name === '') {
        $leer['fehlercode'] = 'name';
        $leer['meldung']    = 'Bitte einen Namen fuer den Standort angeben.';
        return $leer;
    }




    $baseUrlTrim = trim($baseUrl);
    if ($baseUrlTrim === '') {
        $leer['fehlercode'] = 'keine_base_url';
        $leer['meldung']    = 'In config.php ist keine base_url gesetzt - ohne sie laesst sich kein brauchbarer Bereitstellungscode bauen.';
        return $leer;
    }

    $caCertAufgeloest = settings_ca_cert_ermitteln($caCert, $srvChain);
    if ($caCertAufgeloest === '') {
        $leer['fehlercode'] = 'kein_ca_cert';
        $leer['meldung']    = 'Weder ca_cert noch eine lesbare srv_chain in config.php - der Agent wuerde den Code ablehnen.';
        return $leer;
    }


    FM\Audit::log($pdo, $wer, 'standort_erstellen', '', $name, $now);


    $gueltigBis = $now + 86400;
    $erg = FM\Ui\Enroll::createCode($pdo, $name, $gueltigBis, $now);

    $deploy = settings_bereitstellungscode_bauen($baseUrlTrim, $caCertAufgeloest, $erg['code']);
    if ($deploy === '') {





        $leer['fehlercode'] = 'code_unvollstaendig';
        $leer['meldung']    = 'Der Bereitstellungscode liess sich nicht vollstaendig bauen.';
        return $leer;
    }

    return array(
        'ok' => true, 'fehlercode' => '', 'meldung' => '',
        'deploy_code' => $deploy, 'expires' => $erg['expires'],
    );
}








function settings_nutzer_anlegen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $email,
    string $passwort,
    string $rolle,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor, 'meldung' => '');
    }

    if (!FM\Rollen::darf($wer, 'inhaber')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'meldung' => 'Dafuer fehlt die Berechtigung.');
    }




    FM\Audit::log($pdo, $wer, 'nutzer_anlegen', '', $email, $now);

    $r = FM\Auth::createUser($pdo, $email, $passwort, $rolle, $now);
    if (!$r['ok']) {
        $meldung = ($r['error'] === 'passwort_zu_kurz')
            ? 'Das Passwort muss mindestens ' . FM\Auth::MIN_LEN . ' Zeichen lang sein.'
            : 'Diese E-Mail-Adresse ist bereits vergeben.';
        return array('ok' => false, 'fehlercode' => $r['error'], 'meldung' => $meldung);
    }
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
        return array('ok' => false, 'fehlercode' => 'berechtigung', 'meldung' => 'Dafuer fehlt die Berechtigung.');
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
    int $now
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'secret' => '', 'uri' => '', 'gruppen' => '');

    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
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
    int $now
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'recovery' => array());

    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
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










function settings_email_mfa_aktivieren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    string $ziel,
    int $now
): array {
    $leer = array('ok' => false, 'fehlercode' => '', 'recovery' => array());

    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        $leer['fehlercode'] = $vor;
        return $leer;
    }

    $user = settings_nutzer_roh($pdo, $userId);
    if (empty($user)) {
        $leer['fehlercode'] = 'nutzer';
        return $leer;
    }

    $ziel = trim($ziel);
    if ($ziel === '' || filter_var($ziel, FILTER_VALIDATE_EMAIL) === false) {
        $leer['fehlercode'] = 'mail';
        return $leer;
    }

    $mailCfg = FM\MailConfig::load($pdo);
    if (empty($mailCfg['probed_ok'])) {
        $leer['fehlercode'] = 'mail_nicht_geprueft';
        return $leer;
    }

    FM\Audit::log($pdo, $wer, 'mfa_enable', '', 'email user:' . $userId, $now);

    $rec = settings_recovery_erzeugen();
    $pdo->prepare('UPDATE fm_puser SET mfa_typ = \'email\', mfa_mail = ?, recovery = ? WHERE id = ?')
        ->execute(array($ziel, $rec['hash_csv'], $userId));

    return array('ok' => true, 'fehlercode' => '', 'recovery' => $rec['raw']);
}


function settings_mfa_deaktivieren(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    int $userId,
    int $now
): array {
    $vor = settings_vorpruefung_eigenes_konto($chk, $csrfSoll, $csrfIst, $wer, $userId);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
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
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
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
        'smtp_port' => isset($eingabe['smtp_port']) && is_numeric($eingabe['smtp_port']) ? (int)$eingabe['smtp_port'] : 25,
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
    $res  = call_user_func($lauf, $mailerCfg, $an);

    if (!empty($res['ok'])) {
        $cfg = FM\MailConfig::load($pdo);
        $cfg['probed_ok'] = true;
        FM\MailConfig::persist($pdo, $cfg);
        return array('ok' => true, 'fehlercode' => '', 'error' => '');
    }
    return array('ok' => false, 'fehlercode' => 'versand', 'error' => isset($res['error']) ? (string)$res['error'] : '');
}







function settings_backup_erwartet_setzen(
    PDO $pdo,
    array $chk,
    string $csrfSoll,
    string $csrfIst,
    array $wer,
    string $siteId,
    bool $erwartet,
    int $now
): array {
    $vor = settings_vorpruefung($chk, $csrfSoll, $csrfIst);
    if ($vor !== '') {
        return array('ok' => false, 'fehlercode' => $vor);
    }



    if (!FM\Rollen::darf($wer, 'techniker')) {
        return array('ok' => false, 'fehlercode' => 'berechtigung');
    }

    $store = new FM\Store($pdo);
    $site  = $store->siteById($siteId);
    if (empty($site)) {
        return array('ok' => false, 'fehlercode' => 'standort');
    }

    FM\Audit::log($pdo, $wer, 'backup_erwartet', $siteId, $erwartet ? '1' : '0', $now);

    $cfg = $store->config($siteId);
    $cfg['backup_erwartet'] = $erwartet;
    $store->setConfig($siteId, $cfg, $now);

    return array('ok' => true, 'fehlercode' => '');
}







function settings_standorte_mit_backup_erwartet(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT s.id, s.name, c.json AS config_json FROM fm_site s '
        . 'LEFT JOIN fm_site_config c ON c.site_id = s.id ORDER BY s.name'
    )->fetchAll();

    $out = array();
    foreach ($rows as $r) {
        $cfg = array();
        if ($r['config_json'] !== null) {
            $decoded = json_decode((string)$r['config_json'], true);
            if (is_array($decoded)) {
                $cfg = $decoded;
            }
        }
        $out[] = array(
            'id'              => (string)$r['id'],
            'name'            => (string)$r['name'],
            'backup_erwartet' => FM\Store::backupErwartet($cfg),
        );
    }
    return $out;
}


function settings_partner_laden(PDO $pdo): array
{
    $row = $pdo->query('SELECT * FROM fm_partner LIMIT 1')->fetch();
    return $row ? $row : array();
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







function settings_msg_banner(string $code): array
{
    switch ($code) {
        case 'ok':
            return array('klasse' => 'fm-banner-info', 'text' => 'Erledigt.');
        case 'csrf':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Die Sitzung ist abgelaufen - bitte die Seite neu laden und erneut versuchen.');
        case 'sitzung':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Bitte erneut anmelden.');
        case 'fehler':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Das hat nicht funktioniert.');
        case 'name':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Bitte einen Namen fuer den Standort angeben.');
        case 'keine_base_url':
            return array('klasse' => 'fm-banner-danger', 'text' => 'In config.php ist keine base_url gesetzt - der Bereitstellungscode liesse sich nicht bauen.');
        case 'kein_ca_cert':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Weder ca_cert noch eine lesbare srv_chain in config.php - der Bereitstellungscode liesse sich nicht bauen.');
        case 'code_unvollstaendig':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Der Bereitstellungscode liess sich nicht vollstaendig bauen.');
        case 'email_vergeben':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Diese E-Mail-Adresse ist bereits vergeben.');
        case 'passwort_zu_kurz':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Das Passwort ist zu kurz.');
        case 'aktuelles_passwort':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Das aktuelle Passwort ist falsch.');
        case 'nutzer':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Unbekannter Nutzer.');
        case 'kein_secret':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Bitte zuerst die TOTP-Einrichtung starten.');
        case 'mfacode':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Der Code ist falsch.');
        case 'mail':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Bitte eine gueltige E-Mail-Adresse angeben.');
        case 'mail_nicht_geprueft':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Der Mailversand muss zuerst erfolgreich geprueft werden (Bereich Mailversand).');
        case 'versand':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Die Testmail konnte nicht versendet werden.');
        case 'mail_ok':
            return array('klasse' => 'fm-banner-info', 'text' => 'Die Testmail wurde versendet - der Mailversand ist eingerichtet.');
        case 'standort':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Unbekannter Standort.');
        case 'berechtigung':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Dafuer fehlt die Berechtigung.');
        case 'selbst':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Die eigene Rolle laesst sich nicht aendern.');
        case 'fremdes_konto':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Den zweiten Faktor richtet jeder Nutzer selbst ein - auch ein Inhaber kann das nicht fuer andere tun.');
        case 'letzter_inhaber':
            return array('klasse' => 'fm-banner-danger', 'text' => 'Der letzte Inhaber laesst sich nicht herabstufen.');
        default:
            return array('klasse' => '', 'text' => '');
    }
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
    string $tab = 'standort'
): void {
    echo FM\Ui\Layout::head('Einstellungen', 'settings', $user);

    echo '<div class="fm-card">' . "\n";
    echo '<div class="fm-card-title">Einstellungen</div>' . "\n";

    $banner = settings_msg_banner($msg);
    if ($banner['text'] !== '') {
        echo '<div class="fm-banner ' . $banner['klasse'] . '">' . FM\Ui\Layout::esc($banner['text']) . '</div>' . "\n";
    }




    if ($einmalig !== null && $einmalig['art'] === 'bereitstellungscode') {
        echo '<div class="fm-banner fm-banner-info">' . "\n";
        echo '<p><strong>Bereitstellungscode</strong> - jetzt kopieren, er wird nicht erneut angezeigt:</p>' . "\n";
        echo '<pre>' . FM\Ui\Layout::esc($einmalig['code']) . '</pre>' . "\n";
        echo '</div>' . "\n";
    } elseif ($einmalig !== null && $einmalig['art'] === 'recovery') {
        echo '<div class="fm-banner fm-banner-info">' . "\n";
        echo '<p><strong>Wiederherstellungscodes</strong> - jetzt notieren, sie werden nicht erneut angezeigt:</p>' . "\n";
        echo '<pre>' . FM\Ui\Layout::esc(implode("\n", $einmalig['codes'])) . '</pre>' . "\n";
        echo '</div>' . "\n";
    }




    if ($notzugangAktiv) {
        echo '<div class="fm-banner fm-banner-danger">' . "\n";
        echo '<p><strong>Notzugang aktiv</strong> - die normale Anmeldung ist derzeit abgeschaltet, '
            . 'nur ueber die per Mail verschickte Adresse erreichbar. Laeuft von selbst nach 24 Stunden ab.</p>' . "\n";




        if (FM\Rollen::darf($user, 'inhaber')) {
            echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
            echo '<input type="hidden" name="aktion" value="notzugang_beenden">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
            echo '<button type="submit" class="fm-btn">Notzugang jetzt beenden</button>' . "\n";
            echo '</form>' . "\n";
        } else {
            echo '<p class="fm-form-help">Nur ein Inhaber kann den Notzugang beenden.</p>' . "\n";
        }
        echo '</div>' . "\n";
    }

    $reiter = array(
        'standort' => 'Standort anlegen',
        'nutzer'   => 'Nutzer',
        'mail'     => 'Mailversand',
        'backup'   => 'Backup-Erwartung',
        'lizenz'   => 'Lizenz und Intermediate',
    );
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
    echo '<p>Erzeugt einen Bereitstellungscode (24 Stunden gueltig, einmal verwendbar) - '
        . 'der Techniker fuegt ihn beim Einrichten des Plugins auf dem LoxBerry ein.</p>' . "\n";

    if (FM\Rollen::darf($user, 'techniker')) {
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="standort_anlegen">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">Standortname</span>'
            . '<span class="fm-form-control"><input type="text" name="name" required></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn">Bereitstellungscode erzeugen</button>' . "\n";
        echo '</form>' . "\n";
    } else {
        echo '<p class="fm-form-help">Dafuer fehlt die Berechtigung.</p>' . "\n";
    }
    echo '</div>' . "\n";


    echo '<div class="fm-tabpanel' . ($tab === 'nutzer' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="nutzer">' . "\n";
    echo '<p class="fm-form-help">Vier Rollen als Rangfolge (Betrachter, Betrachter mit Backup-Zugriff, '
        . 'Techniker, Inhaber) regeln, wer was darf - das eigene Konto (Passwort, zweiter Faktor) '
        . 'verwaltet trotzdem jeder selbst.</p>' . "\n";

    $rollenLabels = FM\Rollen::labels();
    $istInhaber   = FM\Rollen::darf($user, 'inhaber');


    if ($istInhaber) {
        echo '<h3>Neuen Nutzer anlegen</h3>' . "\n";
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="nutzer_anlegen">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">E-Mail</span>'
            . '<span class="fm-form-control"><input type="email" name="email" required></span></label>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">Passwort (mind. ' . FM\Auth::MIN_LEN . ' Zeichen)</span>'
            . '<span class="fm-form-control"><input type="password" name="passwort" required></span></label>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">Rolle</span>'
            . '<span class="fm-form-control"><select name="rolle">' . "\n";
        foreach ($rollenLabels as $rWert => $rLabel) {
            echo '<option value="' . FM\Ui\Layout::esc($rWert) . '">' . FM\Ui\Layout::esc($rLabel) . '</option>' . "\n";
        }
        echo '</select></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn">Anlegen</button>' . "\n";
        echo '</form>' . "\n";
    }

    echo '<h3>Vorhandene Nutzer</h3>' . "\n";
    if (empty($nutzerListe)) {
        echo '<p>Kein Nutzer vorhanden.</p>' . "\n";
    } else {
        $eigeneId = isset($user['id']) ? (int)$user['id'] : 0;
        echo '<table class="fm-table"><thead><tr>'
            . '<th>E-Mail</th><th>Rolle</th><th>Zweiter Faktor</th><th>Aktionen</th></tr></thead><tbody>' . "\n";
        foreach ($nutzerListe as $n) {
            $uid = (int)$n['id'];
            $istSelbst = ($uid === $eigeneId);
            $nRolle = isset($n['rolle']) ? (string)$n['rolle'] : '';
            echo '<tr>';
            echo '<td>' . FM\Ui\Layout::esc((string)$n['email']) . '</td>';
            echo '<td>' . FM\Ui\Layout::esc(isset($rollenLabels[$nRolle]) ? $rollenLabels[$nRolle] : $nRolle) . '</td>';
            $mfa = (string)$n['mfa_typ'];
            echo '<td>' . FM\Ui\Layout::esc($mfa !== '' ? $mfa : 'aus') . '</td>';
            echo '<td>';



            if ($istSelbst || $istInhaber) {
                echo '<form method="post" action="settings.php" class="fm-aktion-form">' . "\n";
                echo '<input type="hidden" name="aktion" value="passwort_aendern">' . "\n";
                echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
                echo '<input type="hidden" name="user_id" value="' . $uid . '">' . "\n";
                if ($istSelbst) {



                    echo '<input type="password" name="aktuelles" placeholder="aktuelles Passwort" required>' . "\n";
                }
                echo '<input type="password" name="neu" placeholder="neues Passwort" required>' . "\n";
                echo '<button type="submit" class="fm-btn fm-btn-ghost">Passwort aendern</button>' . "\n";
                echo '</form>' . "\n";
            }





            if ($istInhaber && !$istSelbst) {
                echo '<form method="post" action="settings.php" class="fm-aktion-form">' . "\n";
                echo '<input type="hidden" name="aktion" value="nutzer_rolle_setzen">' . "\n";
                echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
                echo '<input type="hidden" name="user_id" value="' . $uid . '">' . "\n";
                echo '<select name="rolle">' . "\n";
                foreach ($rollenLabels as $rWert => $rLabel) {
                    $sel = ($rWert === $nRolle) ? ' selected' : '';
                    echo '<option value="' . FM\Ui\Layout::esc($rWert) . '"' . $sel . '>' . FM\Ui\Layout::esc($rLabel) . '</option>' . "\n";
                }
                echo '</select>' . "\n";
                echo '<button type="submit" class="fm-btn fm-btn-ghost">Rolle setzen</button>' . "\n";
                echo '</form>' . "\n";
            }











            if (!$istSelbst) {
                echo '<span class="fm-form-help">nur vom Nutzer selbst</span>' . "\n";
            } elseif ($mfa === '') {
                echo '<form method="post" action="settings.php" class="fm-aktion-form">' . "\n";
                echo '<input type="hidden" name="aktion" value="totp_start">' . "\n";
                echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
                echo '<input type="hidden" name="user_id" value="' . $uid . '">' . "\n";
                echo '<button type="submit" class="fm-btn fm-btn-ghost">TOTP einrichten</button>' . "\n";
                echo '</form>' . "\n";

                echo '<form method="post" action="settings.php" class="fm-aktion-form">' . "\n";
                echo '<input type="hidden" name="aktion" value="email_mfa_aktivieren">' . "\n";
                echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
                echo '<input type="hidden" name="user_id" value="' . $uid . '">' . "\n";
                echo '<input type="email" name="ziel" placeholder="Adresse fuer Codes" required>' . "\n";
                $disabled = empty($mailCfg['probed_ok']) ? ' disabled' : '';
                echo '<button type="submit" class="fm-btn fm-btn-ghost"' . $disabled . '>E-Mail als zweiten Faktor</button>' . "\n";
                if ($disabled !== '') {
                    echo '<span class="fm-form-help">erst nach erfolgreicher Mailprobe</span>' . "\n";
                }
                echo '</form>' . "\n";
            } else {
                echo '<form method="post" action="settings.php" class="fm-aktion-form">' . "\n";
                echo '<input type="hidden" name="aktion" value="mfa_deaktivieren">' . "\n";
                echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
                echo '<input type="hidden" name="user_id" value="' . $uid . '">' . "\n";
                echo '<button type="submit" class="fm-btn fm-btn-ghost">Zweiten Faktor abschalten</button>' . "\n";
                echo '</form>' . "\n";
            }

            echo '</td></tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
    }

    if ($einmalig !== null && $einmalig['art'] === 'totp_start') {
        echo '<div class="fm-banner fm-banner-info">' . "\n";
        echo '<p>Geheimnis (in einer Authenticator-App einrichten): <code>' . FM\Ui\Layout::esc($einmalig['gruppen']) . '</code></p>' . "\n";
        $qr = FM\Totp::qrSvg($einmalig['uri']);
        if ($qr !== '') {
            echo $qr . "\n";
        }
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="totp_bestaetigen">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<input type="hidden" name="user_id" value="' . (int)$einmalig['user_id'] . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">Code aus der App</span>'
            . '<span class="fm-form-control"><input type="text" name="code" autocomplete="one-time-code" required></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn">Bestaetigen</button>' . "\n";
        echo '</form>' . "\n";
        echo '</div>' . "\n";
    }

    echo '</div>' . "\n";


    echo '<div class="fm-tabpanel' . ($tab === 'mail' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="mail">' . "\n";
    echo '<p>Wird beim Einrichten geprueft, nicht erst beim ersten Anmeldeversuch: '
        . 'ohne eine erfolgreiche Probe laesst sich E-Mail nicht als zweiter Faktor einschalten.</p>' . "\n";
    echo '<p>Status: <strong>' . (!empty($mailCfg['probed_ok']) ? 'geprueft, funktioniert' : 'noch nicht erfolgreich geprueft') . '</strong></p>' . "\n";




    if (!FM\Rollen::darf($user, 'inhaber')) {
        echo '<p class="fm-form-help">Dafuer fehlt die Berechtigung.</p>' . "\n";
    } else {
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="mail_config_speichern">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">Absenderadresse</span>'
            . '<span class="fm-form-control"><input type="email" name="from" value="' . FM\Ui\Layout::esc((string)$mailCfg['from']) . '"></span></label>' . "\n";




        $wegJetzt = (isset($mailCfg['weg']) && $mailCfg['weg'] === 'smtp') ? 'smtp' : 'sendmail';
        echo '<label class="fm-form-label"><span class="fm-form-label-text">Versandweg</span>'
            . '<span class="fm-form-control"><select name="weg">'
            . '<option value="sendmail"' . ($wegJetzt === 'sendmail' ? ' selected' : '') . '>sendmail des Systems</option>'
            . '<option value="smtp"' . ($wegJetzt === 'smtp' ? ' selected' : '') . '>eigener SMTP-Zugang</option>'
            . '</select></span></label>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">SMTP-Host</span>'
            . '<span class="fm-form-control"><input type="text" name="smtp_host" value="' . FM\Ui\Layout::esc((string)$mailCfg['smtp_host']) . '"></span></label>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">SMTP-Port</span>'
            . '<span class="fm-form-control"><input type="number" name="smtp_port" value="' . (int)$mailCfg['smtp_port'] . '"></span></label>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">SMTP-Nutzer</span>'
            . '<span class="fm-form-control"><input type="text" name="smtp_user" value="' . FM\Ui\Layout::esc((string)$mailCfg['smtp_user']) . '"></span></label>' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">SMTP-Passwort (leer lassen = unveraendert)</span>'
            . '<span class="fm-form-control"><input type="password" name="smtp_pass" value="" autocomplete="new-password"></span></label>' . "\n";
        $versJetzt = isset($mailCfg['smtp_verschluesselung']) ? (string)$mailCfg['smtp_verschluesselung'] : 'starttls';
        echo '<label class="fm-form-label"><span class="fm-form-label-text">Verschluesselung</span>'
            . '<span class="fm-form-control"><select name="smtp_verschluesselung">';
        foreach (array('starttls' => 'STARTTLS (Port 587)', 'ssl' => 'SSL/TLS (Port 465)', 'keine' => 'keine') as $wert => $text) {
            echo '<option value="' . FM\Ui\Layout::esc($wert) . '"' . ($versJetzt === $wert ? ' selected' : '') . '>'
                . FM\Ui\Layout::esc($text) . '</option>';
        }
        echo '</select></span></label>' . "\n";
        echo '<p class="fm-form-help">Das SMTP-Passwort wird unverschluesselt gespeichert - bitte ein eigenes '
            . 'Versandkonto verwenden, kein privates Postfach.</p>' . "\n";
        echo '<button type="submit" class="fm-btn">Speichern</button>' . "\n";
        echo '</form>' . "\n";

        echo '<h3>Versandprobe</h3>' . "\n";
        echo '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
        echo '<input type="hidden" name="aktion" value="mail_probe">' . "\n";
        echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
        echo '<label class="fm-form-label"><span class="fm-form-label-text">Testadresse</span>'
            . '<span class="fm-form-control"><input type="email" name="an" required></span></label>' . "\n";
        echo '<button type="submit" class="fm-btn">Testmail senden</button>' . "\n";
        echo '</form>' . "\n";
    }
    echo '</div>' . "\n";


    echo '<div class="fm-tabpanel' . ($tab === 'backup' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="backup">' . "\n";
    echo '<p>Ein Standort ohne eingerichtete Backup-Ablage steht sonst dauerhaft als Warnung in der '
        . 'Flottenuebersicht. Hier abschaltbar, je Standort.</p>' . "\n";
    if (empty($standorte)) {
        echo '<p>Kein Standort angelegt.</p>' . "\n";
    } else {



        $darfBackupErwartetAendern = FM\Rollen::darf($user, 'techniker');
        echo '<table class="fm-table"><thead><tr><th>Standort</th><th>Backup erwartet</th><th></th></tr></thead><tbody>' . "\n";
        foreach ($standorte as $s) {
            echo '<tr><td>' . FM\Ui\Layout::esc($s['name']) . '</td>';
            echo '<td>' . ($s['backup_erwartet'] ? 'ja' : 'nein') . '</td>';
            if ($darfBackupErwartetAendern) {
                echo '<td><form method="post" action="settings.php" class="fm-aktion-form">' . "\n";
                echo '<input type="hidden" name="aktion" value="backup_erwartet_setzen">' . "\n";
                echo '<input type="hidden" name="csrf" value="' . FM\Ui\Layout::esc($csrf) . '">' . "\n";
                echo '<input type="hidden" name="site" value="' . FM\Ui\Layout::esc($s['id']) . '">' . "\n";
                echo '<input type="hidden" name="erwartet" value="' . ($s['backup_erwartet'] ? '0' : '1') . '">' . "\n";
                echo '<button type="submit" class="fm-btn fm-btn-ghost">' . ($s['backup_erwartet'] ? 'abschalten' : 'einschalten') . '</button>' . "\n";
                echo '</form></td></tr>' . "\n";
            } else {
                echo '<td></td></tr>' . "\n";
            }
        }
        echo '</tbody></table>' . "\n";
    }
    echo '</div>' . "\n";


    echo '<div class="fm-tabpanel' . ($tab === 'lizenz' ? ' fm-tabpanel-active' : '') . '" data-tabpanel="lizenz">' . "\n";
    if (empty($partner)) {
        echo '<p>Kein Partner-Datensatz vorhanden.</p>' . "\n";
    } else {
        echo '<table class="fm-table"><tbody>' . "\n";
        echo '<tr><td>Partner-Kennung</td><td>' . FM\Ui\Layout::esc((string)$partner['id']) . '</td></tr>' . "\n";
        echo '<tr><td>Name</td><td>' . FM\Ui\Layout::esc((string)$partner['name']) . '</td></tr>' . "\n";
        if (!empty($partner['ca_cert'])) {
            try {
                $ca = FM\Cert::decode((string)$partner['ca_cert']);
                echo '<tr><td>Intermediate gueltig bis</td><td>' . FM\Ui\Layout::esc(gmdate('Y-m-d', (int)$ca['exp'])) . ' UTC</td></tr>' . "\n";
            } catch (\Throwable $e) {
                echo '<tr><td>Intermediate</td><td>laesst sich nicht lesen</td></tr>' . "\n";
            }
        }
        echo '</tbody></table>' . "\n";
    }
    echo '</div>' . "\n";

    echo '</div>' . "\n";

    echo FM\Ui\Layout::foot();
}





if (!defined('FM_SETTINGS_TESTMODUS')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);


    $chk  = FM\Ui\Layout::requireSession($pdo);
    $user = FM\Auth::userById($pdo, (int)$chk['user_id']);

    $sid  = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : '';
    $csrf = FM\Ui\Layout::csrfToken($sid);
    $now  = time();

    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $wer = array(
        'id' => (int)$chk['user_id'], 'email' => isset($user['email']) ? (string)$user['email'] : '',
        'herkunft' => $herkunft, 'rolle' => isset($user['rolle']) ? (string)$user['rolle'] : '',
    );

    $einmalig = null;
    $msg      = isset($_GET['msg']) ? (string)$_GET['msg'] : '';
    $tab      = (isset($_GET['tab']) && in_array($_GET['tab'], SETTINGS_REITER, true)) ? (string)$_GET['tab'] : 'standort';

    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $aktion   = isset($_POST['aktion']) ? (string)$_POST['aktion'] : '';
        $csrfIst  = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';

        switch ($aktion) {
            case 'standort_anlegen':
                $baseUrl  = isset($cfg['base_url']) ? (string)$cfg['base_url'] : '';
                $caCert   = isset($cfg['ca_cert']) ? (string)$cfg['ca_cert'] : '';
                $srvChain = isset($cfg['srv_chain']) ? (string)$cfg['srv_chain'] : '';
                $r = settings_standort_anlegen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['name'] ?? ''),
                    $baseUrl, $caCert, $srvChain, $now
                );
                $tab = 'standort';
                if ($r['ok']) {
                    $einmalig = array('art' => 'bereitstellungscode', 'code' => $r['deploy_code']);
                } else {
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                }
                break;

            case 'nutzer_anlegen':
                $r = settings_nutzer_anlegen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (string)($_POST['email'] ?? ''),
                    (string)($_POST['passwort'] ?? ''), (string)($_POST['rolle'] ?? ''), $now
                );
                $msg = $r['ok'] ? 'ok' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                header('Location: settings.php?tab=nutzer&msg=' . rawurlencode($msg));
                exit;

            case 'nutzer_rolle_setzen':
                $r = settings_nutzer_rolle_setzen(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0),
                    (string)($_POST['rolle'] ?? ''), $now
                );
                $msg = $r['ok'] ? 'ok' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                header('Location: settings.php?tab=nutzer&msg=' . rawurlencode($msg));
                exit;

            case 'passwort_aendern':
                $r = settings_passwort_aendern(
                    $pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0),
                    (string)($_POST['aktuelles'] ?? ''), (string)($_POST['neu'] ?? ''), $now
                );
                $msg = $r['ok'] ? 'ok' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                header('Location: settings.php?tab=nutzer&msg=' . rawurlencode($msg));
                exit;

            case 'totp_start':
                $r = settings_totp_start($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now);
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
                $r = settings_totp_bestaetigen($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), (string)($_POST['code'] ?? ''), $now);
                $tab = 'nutzer';
                if ($r['ok']) {
                    $einmalig = array('art' => 'recovery', 'codes' => $r['recovery']);
                } else {
                    $msg = ($r['fehlercode'] === 'code') ? 'mfacode' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                }
                break;

            case 'email_mfa_aktivieren':
                $r = settings_email_mfa_aktivieren($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), (string)($_POST['ziel'] ?? ''), $now);
                $tab = 'nutzer';
                if ($r['ok']) {
                    $einmalig = array('art' => 'recovery', 'codes' => $r['recovery']);
                } else {
                    $msg = ($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler';
                }
                break;

            case 'mfa_deaktivieren':
                $r = settings_mfa_deaktivieren($pdo, $chk, $csrf, $csrfIst, $wer, (int)($_POST['user_id'] ?? 0), $now);
                $msg = $r['ok'] ? 'ok' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                header('Location: settings.php?tab=nutzer&msg=' . rawurlencode($msg));
                exit;

            case 'mail_config_speichern':
                $r = settings_mail_config_speichern($pdo, $chk, $csrf, $csrfIst, $wer, $_POST, $now);
                $msg = $r['ok'] ? 'ok' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                header('Location: settings.php?tab=mail&msg=' . rawurlencode($msg));
                exit;

            case 'mail_probe':
                $r = settings_mail_probe($pdo, $chk, $csrf, $csrfIst, $wer, $cfg, (string)($_POST['an'] ?? ''), $now);
                $msg = $r['ok'] ? 'mail_ok' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                header('Location: settings.php?tab=mail&msg=' . rawurlencode($msg));
                exit;

            case 'notzugang_beenden':
                $r = settings_notzugang_beenden($pdo, $chk, $csrf, $csrfIst, $wer, $now);
                $msg = $r['ok'] ? 'ok' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                header('Location: settings.php?tab=' . rawurlencode($tab) . '&msg=' . rawurlencode($msg));
                exit;

            case 'backup_erwartet_setzen':
                $r = settings_backup_erwartet_setzen(
                    $pdo, $chk, $csrf, $csrfIst, $wer,
                    (string)($_POST['site'] ?? ''), (string)($_POST['erwartet'] ?? '') === '1', $now
                );
                $msg = $r['ok'] ? 'ok' : (($r['fehlercode'] !== '') ? $r['fehlercode'] : 'fehler');
                header('Location: settings.php?tab=backup&msg=' . rawurlencode($msg));
                exit;

            default:
                $msg = 'fehler';
        }
    }






    $nutzerListe     = $pdo->query('SELECT id, email, mfa_typ, rolle FROM fm_puser ORDER BY email')->fetchAll();
    $mailCfg         = FM\MailConfig::load($pdo);
    $standorte       = settings_standorte_mit_backup_erwartet($pdo);
    $partner         = settings_partner_laden($pdo);



    $notzugangAktiv  = FM\Notzugang::aktiv($pdo, $now, $cfg);

    settings_seite_rendern($user, $nutzerListe, $mailCfg, $standorte, $partner, $msg, $csrf, $einmalig, $notzugangAktiv, $tab);
    exit;
}
