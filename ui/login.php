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

foreach (array('Config', 'Db', 'Auth', 'Session', 'Totp', 'Mailer', 'MailConfig', 'Audit', 'Notzugang', 'Lizenz', 'Lang') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/MailLayout.php';

function login_haupt(
    PDO $pdo,
    array $post,
    array $cfg,
    ?string $sid,
    int $now,
    string $lizenzPfad = FM\Lizenz::STANDARD_PFAD,
    ?string $lizenzSignerPub32 = null
): array {
    if (!FM\Lizenz::gueltig($lizenzPfad, $lizenzSignerPub32)) {
        return array('weiter' => 'lizenz_ungueltig', 'fehler' => '', 'sid' => null);
    }
    if (FM\Notzugang::aktiv($pdo, $now, $cfg)) {
        return array('weiter' => 'gesperrt', 'fehler' => '', 'sid' => null);
    }
    return login_schritt($pdo, $post, $cfg, $sid, $now);
}

function login_schritt(PDO $pdo, array $post, array $cfg, ?string $sid, int $now): array
{
    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';

    $st = $pdo->prepare("SELECT COUNT(*) FROM fm_puser WHERE LOWER(email) <> LOWER(?) OR state <> 'inactive'");
    $st->execute(array(FM\Auth::REMOTE_SUPPORT_EMAIL));
    $anzahl = (int)$st->fetchColumn();
    if ($anzahl === 0) {

        $mailErgebnis = setup_schritt_mail($pdo, $cfg, $post, $now, $herkunft);
        if ($mailErgebnis['weiter'] !== 'setup_mail_ok') {
            return $mailErgebnis;
        }
        return login_schritt_setup($pdo, $post, $cfg, $now, $herkunft);
    }

    if ($sid !== null && $sid !== '') {
        $chk = FM\Session::check($pdo, $sid, $now);
        if ($chk['ok'] && $chk['pending']) {
            return login_schritt_mfa($pdo, $post, $cfg, $sid, (int)$chk['user_id'], $now, $herkunft);
        }
    }

    return login_schritt_passwort($pdo, $post, $cfg, $now, $herkunft);
}

function sendmail_verfuegbar(): bool
{
    $pfad = ini_get('sendmail_path');
    if ($pfad === false || trim($pfad) === '') {
        return false;
    }
    $teile = preg_split('/\s+/', trim($pfad));
    $programm = $teile[0];
    return $programm !== '' && is_executable($programm);
}

const MAIL_PENDING_META_KEY = 'mail_probe_pending';

function mail_probe_pending_laden(PDO $pdo): ?array
{
    $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
    $st->execute(array(MAIL_PENDING_META_KEY));
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    $daten = json_decode((string)$row['v'], true);
    if (!is_array($daten) || !isset($daten['code'], $daten['expires_at'], $daten['kandidat'])) {
        return null;
    }
    return $daten;
}

function mail_probe_pending_speichern(PDO $pdo, array $pending): void
{
    $pdo->prepare('INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
        ->execute(array(MAIL_PENDING_META_KEY, json_encode($pending)));
}

function mail_probe_pending_loeschen(PDO $pdo): void
{
    $pdo->prepare('DELETE FROM fm_meta WHERE k = ?')->execute(array(MAIL_PENDING_META_KEY));
}

function config_admin_mail_aktualisieren(string $neueAdresse, ?string $pfad = null): bool
{
    if ($pfad === null) {
        $pfad = __DIR__ . '/../config.php';
    }
    $inhalt = @file_get_contents($pfad);
    if ($inhalt === false) {
        return false;
    }
    $muster    = "/'admin_mail'\\s*=>\\s*'[^']*'/";
    $ersetzung = "'admin_mail' => " . var_export($neueAdresse, true);
    $neuerInhalt = preg_replace($muster, $ersetzung, $inhalt, -1, $anzahl);
    if ($neuerInhalt === null || $anzahl !== 1) {
        return false;
    }
    return @file_put_contents($pfad, $neuerInhalt) !== false;
}

function setup_schritt_mail(PDO $pdo, array $cfg, array $eingabe, int $now, string $herkunft = '', ?callable $prober = null): array
{
    $adminMail = isset($cfg['admin_mail']) ? trim((string)$cfg['admin_mail']) : '';
    if ($adminMail === '' || filter_var($adminMail, FILTER_VALIDATE_EMAIL) === false) {
        return array('weiter' => 'setup_kein_mail', 'fehler' => '', 'sid' => null, 'admin_mail' => '');
    }

    $mailCfg = FM\MailConfig::load($pdo);
    if (!empty($mailCfg['probed_ok'])) {
        return array('weiter' => 'setup_mail_ok', 'fehler' => '', 'sid' => null, 'admin_mail' => $adminMail);
    }

    $sendmailOk = sendmail_verfuegbar();

    $pending = mail_probe_pending_laden($pdo);
    if ($pending !== null) {

        $pendingMail = (isset($pending['admin_mail']) && (string)$pending['admin_mail'] !== '')
            ? (string)$pending['admin_mail'] : $adminMail;

        if (!empty($eingabe['zurueck'])) {

            mail_probe_pending_loeschen($pdo);
            return array(
                'weiter' => 'setup_mail', 'fehler' => '', 'sid' => null,
                'admin_mail' => $adminMail, 'sendmail_verfuegbar' => $sendmailOk,
            );
        }

        if ((int)$pending['expires_at'] <= $now) {
            mail_probe_pending_loeschen($pdo);
            return array(
                'weiter' => 'setup_mail',
                'fehler' => FM\Lang::t('login.fehler.code_abgelaufen'),
                'sid' => null, 'admin_mail' => $adminMail, 'sendmail_verfuegbar' => $sendmailOk,
            );
        }

        $codeEingabe = isset($eingabe['code']) ? trim((string)$eingabe['code']) : '';
        if ($codeEingabe === '') {

            return array('weiter' => 'setup_mail_code', 'fehler' => '', 'sid' => null, 'admin_mail' => $pendingMail);
        }

        $codeDrosselSchluessel = 'setup:mail:code';
        if ($herkunft !== '') {
            $tc = FM\Auth::throttleCheck($pdo, $codeDrosselSchluessel, $herkunft, $now);
            if (!empty($tc['blocked'])) {
                return array(
                    'weiter' => 'setup_mail_code',
                    'fehler' => FM\Lang::t('login.fehler.zu_viele_versuche_moment'),
                    'sid' => null, 'admin_mail' => $pendingMail,
                );
            }
            FM\Auth::recordTry($pdo, $codeDrosselSchluessel, $herkunft, $now);
        }

        if (!hash_equals((string)$pending['code'], $codeEingabe)) {
            return array(
                'weiter' => 'setup_mail_code', 'fehler' => FM\Lang::t('login.fehler.code_falsch'),
                'sid' => null, 'admin_mail' => $pendingMail,
            );
        }

        $gespeichert = $pending['kandidat'];
        $gespeichert['probed_ok'] = true;
        FM\MailConfig::persist($pdo, $gespeichert);

        if ($pendingMail !== '' && $pendingMail !== $adminMail) {
            config_admin_mail_aktualisieren($pendingMail);
        }

        mail_probe_pending_loeschen($pdo);
        return array('weiter' => 'setup_mail_ok', 'fehler' => '', 'sid' => null, 'admin_mail' => $pendingMail);
    }

    $weg = isset($eingabe['weg']) ? (string)$eingabe['weg'] : '';
    if ($weg !== 'sendmail' && $weg !== 'smtp') {

        return array(
            'weiter' => 'setup_mail', 'fehler' => '', 'sid' => null,
            'admin_mail' => $adminMail, 'sendmail_verfuegbar' => $sendmailOk,
        );
    }

    $zielMail = $adminMail;
    $adminMailNeu = isset($eingabe['admin_mail_neu']) ? trim((string)$eingabe['admin_mail_neu']) : '';
    if ($adminMailNeu !== '') {

        if (filter_var($adminMailNeu, FILTER_VALIDATE_EMAIL) === false
            || strpos($adminMailNeu, "'") !== false || strpos($adminMailNeu, '\\') !== false) {
            return array(
                'weiter' => 'setup_mail', 'fehler' => FM\Lang::t('login.fehler.email_ungueltig'),
                'sid' => null, 'admin_mail' => $adminMail, 'sendmail_verfuegbar' => $sendmailOk,
            );
        }
        $zielMail = $adminMailNeu;
    }

    if ($weg === 'sendmail') {
        $mailerCfg   = array('weg' => 'sendmail', 'from' => $zielMail);
        $gespeichert = array(
            'from' => $zielMail, 'smtp_host' => '', 'smtp_port' => 25,
            'smtp_user' => '', 'smtp_pass' => '',
            'weg' => 'sendmail', 'smtp_verschluesselung' => '',
        );
    } else {
        $host = isset($eingabe['smtp_host']) ? trim((string)$eingabe['smtp_host']) : '';
        if ($host === '') {
            return array(
                'weiter' => 'setup_mail', 'fehler' => FM\Lang::t('login.fehler.smtp_host_fehlt'),
                'sid' => null, 'admin_mail' => $zielMail, 'sendmail_verfuegbar' => $sendmailOk,
            );
        }
        $port = isset($eingabe['smtp_port']) && is_numeric($eingabe['smtp_port']) ? (int)$eingabe['smtp_port'] : 25;
        $user = isset($eingabe['smtp_user']) ? trim((string)$eingabe['smtp_user']) : '';
        $pass = isset($eingabe['smtp_pass']) ? (string)$eingabe['smtp_pass'] : '';
        $vers = isset($eingabe['smtp_verschluesselung']) ? (string)$eingabe['smtp_verschluesselung'] : 'starttls';

        $mailerCfg = array('weg' => 'smtp', 'smtp' => array(
            'host' => $host, 'port' => $port, 'user' => $user, 'pass' => $pass,
            'verschluesselung' => $vers, 'from' => $zielMail,
        ));
        $gespeichert = array(
            'from' => $zielMail, 'smtp_host' => $host, 'smtp_port' => $port,
            'smtp_user' => $user, 'smtp_pass' => $pass,
            'weg' => 'smtp', 'smtp_verschluesselung' => $vers,
        );
    }

    $drosselSchluessel = 'setup:mail';
    if ($herkunft !== '') {
        $t = FM\Auth::throttleCheck($pdo, $drosselSchluessel, $herkunft, $now);
        if (!empty($t['blocked'])) {
            return array(
                'weiter' => 'setup_mail',
                'fehler' => FM\Lang::t('login.fehler.zu_viele_versuche_moment'),
                'sid' => null, 'admin_mail' => $zielMail, 'sendmail_verfuegbar' => $sendmailOk,
            );
        }
        FM\Auth::recordTry($pdo, $drosselSchluessel, $herkunft, $now);
    }

    $code = str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);

    $lauf = ($prober !== null) ? $prober : array('FM\\Mailer', 'probe');
    $baseUrl = isset($cfg['base_url']) ? (string)$cfg['base_url'] : '';
    $res  = call_user_func($lauf, $mailerCfg, $zielMail, $code, $baseUrl, FM\MailConfig::partnerName($pdo));

    if (empty($res['ok'])) {
        $grund  = (isset($res['error']) && (string)$res['error'] !== '') ? (string)$res['error'] : '';
        $fehler = ($grund !== '')
            ? FM\Lang::t('login.fehler.testmail_fehlgeschlagen_grund', $zielMail, $grund)
            : FM\Lang::t('login.fehler.testmail_fehlgeschlagen', $zielMail);
        return array(
            'weiter' => 'setup_mail', 'fehler' => $fehler, 'sid' => null,
            'admin_mail' => $zielMail, 'sendmail_verfuegbar' => $sendmailOk,
        );
    }

    mail_probe_pending_speichern($pdo, array(
        'code' => $code,
        'expires_at' => $now + 900,
        'kandidat' => $gespeichert,
        'admin_mail' => $zielMail,
    ));

    return array('weiter' => 'setup_mail_code', 'fehler' => '', 'sid' => null, 'admin_mail' => $zielMail);
}

function login_schritt_setup(PDO $pdo, array $post, array $cfg, int $now, string $herkunft): array
{
    $email        = isset($post['email']) ? (string)$post['email'] : '';
    $passwort     = isset($post['passwort']) ? (string)$post['passwort'] : '';
    $wiederholung = isset($post['passwort_wiederholen']) ? (string)$post['passwort_wiederholen'] : '';
    if ($email === '' || $passwort === '') {

        $mailCfg   = FM\MailConfig::load($pdo);
        $vorschlag = isset($mailCfg['from']) ? (string)$mailCfg['from'] : '';
        return array('weiter' => 'setup', 'fehler' => '', 'sid' => null, 'admin_mail' => $vorschlag);
    }

    if ($passwort !== $wiederholung) {
        return array('weiter' => 'setup', 'fehler' => FM\Lang::t('login.fehler.passwoerter_verschieden'), 'sid' => null);
    }

    $r = FM\Auth::createUser($pdo, $email, $passwort, 'inhaber', $now, '', $cfg);
    if (!$r['ok']) {
        $fehler = ($r['error'] === 'passwort_zu_kurz')
            ? FM\Lang::t('login.fehler.passwort_zu_kurz', FM\Auth::MIN_LEN)
            : FM\Lang::t('login.fehler.einrichtung_fehlgeschlagen');
        return array('weiter' => 'setup', 'fehler' => $fehler, 'sid' => null);
    }

    $wer = array('id' => $r['id'], 'email' => $email, 'herkunft' => $herkunft);
    FM\Audit::log($pdo, $wer, 'setup', '', '', $now);

    $sidNeu = FM\Session::start($pdo, (int)$r['id'], $herkunft, false, $now);
    return array('weiter' => 'fleet', 'fehler' => '', 'sid' => $sidNeu);
}

function login_schritt_passwort(PDO $pdo, array $post, array $cfg, int $now, string $herkunft): array
{
    $email    = isset($post['email']) ? (string)$post['email'] : '';
    $passwort = isset($post['passwort']) ? (string)$post['passwort'] : '';
    if ($email === '' || $passwort === '') {

        return array('weiter' => 'login', 'fehler' => '', 'sid' => null);
    }

    $r = FM\Auth::verify($pdo, $email, $passwort, $herkunft, $now);
    if (!$r['ok']) {
        $wer = array('email' => $email, 'herkunft' => $herkunft);
        if ($r['reason'] === 'throttled') {
            FM\Audit::log($pdo, $wer, 'login_throttled', '', '', $now);
            return array('weiter' => 'login', 'fehler' => FM\Lang::t('login.fehler.zu_viele_versuche_kurz'), 'sid' => null);
        }
        FM\Audit::log($pdo, $wer, 'login_fail', '', '', $now);
        return array('weiter' => 'login', 'fehler' => FM\Lang::t('login.fehler.email_oder_passwort_falsch'), 'sid' => null);
    }

    $user   = $r['user'];
    $wer    = array('id' => $user['id'], 'email' => $user['email'], 'herkunft' => $herkunft);
    $hatMfa = isset($user['mfa_typ']) && $user['mfa_typ'] !== '';

    $sidNeu = FM\Session::start($pdo, (int)$user['id'], $herkunft, $hatMfa, $now);

    if (!$hatMfa) {
        FM\Audit::log($pdo, $wer, 'login_ok', '', '', $now);
        return array('weiter' => 'fleet', 'fehler' => '', 'sid' => $sidNeu);
    }

    FM\Audit::log($pdo, $wer, 'login_pending', '', (string)$user['mfa_typ'], $now);

    if ($user['mfa_typ'] === 'email') {

        $roh = login_user_roh($pdo, (int)$user['id']);
        login_mail_code_senden($pdo, $cfg, $roh, $sidNeu, $now);
    }

    return array('weiter' => 'mfa', 'fehler' => '', 'sid' => $sidNeu);
}

function login_schritt_mfa(PDO $pdo, array $post, array $cfg, string $sid, int $userId, int $now, string $herkunft): array
{
    $user = login_user_roh($pdo, $userId);
    if (empty($user)) {

        return array('weiter' => 'login', 'fehler' => '', 'sid' => null);
    }

    $eingabe = isset($post['code']) ? trim((string)$post['code']) : '';
    if ($eingabe === '') {

        return array('weiter' => 'mfa', 'fehler' => '', 'sid' => $sid);
    }

    $wer = array('id' => (int)$user['id'], 'email' => (string)$user['email'], 'herkunft' => $herkunft);

    $mfaSchluessel = 'mfa:' . (string)$user['email'];
    $throt = FM\Auth::throttleCheck($pdo, $mfaSchluessel, $herkunft, $now);
    if ($throt['blocked']) {
        FM\Audit::log($pdo, $wer, 'mfa_throttled', '', '', $now);
        return array('weiter' => 'mfa', 'fehler' => FM\Lang::t('login.fehler.zu_viele_versuche_kurz'), 'sid' => $sid);
    }

    $ok = false;
    if ($user['mfa_typ'] === 'totp' && !empty($user['totp_secret'])) {
        $ok = FM\Totp::check((string)$user['totp_secret'], $eingabe, $now);
    } elseif ($user['mfa_typ'] === 'email') {
        $ok = login_mail_code_pruefen($pdo, $sid, $eingabe, $now);
    }

    if (!$ok) {
        $ok = login_recovery_pruefen($pdo, $user, $eingabe);
    }

    if (!$ok) {
        FM\Auth::recordTry($pdo, $mfaSchluessel, $herkunft, $now);
        FM\Audit::log($pdo, $wer, 'mfa_fail', '', '', $now);
        return array('weiter' => 'mfa', 'fehler' => FM\Lang::t('login.fehler.code_falsch_oder_abgelaufen'), 'sid' => $sid);
    }

    FM\Auth::clearTries($pdo, $mfaSchluessel, $herkunft);
    FM\Session::promote($pdo, $sid, $now);
    FM\Audit::log($pdo, $wer, 'login_ok', '', '', $now);
    return array('weiter' => 'fleet', 'fehler' => '', 'sid' => $sid);
}

function login_user_roh(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT * FROM fm_puser WHERE id = ?');
    $st->execute(array($id));
    $row = $st->fetch();
    return $row ? $row : array();
}

function login_recovery_pruefen(PDO $pdo, array $user, string $eingabe): bool
{
    if ($eingabe === '' || empty($user['recovery'])) {
        return false;
    }
    $hash  = hash('sha256', $eingabe);
    $teile = explode(',', (string)$user['recovery']);
    foreach ($teile as $i => $h) {
        $h = trim($h);
        if ($h === '') {
            continue;
        }
        if (hash_equals($h, $hash)) {
            $teile[$i] = '';
            $pdo->prepare('UPDATE fm_puser SET recovery = ? WHERE id = ?')
                ->execute(array(implode(',', $teile), (int)$user['id']));
            return true;
        }
    }
    return false;
}

function login_mail_code_key(string $sid): string
{
    return 'mek:' . substr(hash('sha256', $sid), 0, 60);
}

function login_mail_code_senden(PDO $pdo, array $cfg, array $user, string $sid, int $now, ?callable $sender = null): void
{
    if (empty($user)) {
        return;
    }
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

    $ziel = (string)$user['email'];

    $wert = json_encode(array(
        'hash'     => hash('sha256', $code),

        'exp'      => $now + 600,
        'versuche' => 0,

        'ziel'     => $ziel,
    ));
    $key = login_mail_code_key($sid);
    $pdo->prepare('INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
        ->execute(array($key, $wert));

    $effektiv = FM\MailConfig::effective($pdo, $cfg);
    $versand  = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
    $baseUrl  = isset($cfg['base_url']) ? (string)$cfg['base_url'] : '';
    $partner  = FM\MailConfig::partnerName($pdo);

    FM\Lang::mitSprache(FM\Lang::fuerAdresse($pdo, $ziel, FM\Lang::aktuell()),
        function () use ($versand, $effektiv, $ziel, $code, $baseUrl, $partner) {
            $html = FM\Ui\MailLayout::render(
                FM\Lang::t('login.mail.anmeldecode_titel'),
                FM\Ui\MailLayout::code($code) . '<p style="margin:18px 0 0;">' . FM\Ui\MailLayout::esc(FM\Lang::t('login.mail.zehn_minuten_gueltig')) . '</p>',
                $baseUrl,
                $partner
            );
            call_user_func(
                $versand,
                $effektiv,
                $ziel,
                FM\Lang::t('login.mail.anmeldecode_betreff'),
                FM\Lang::t('login.mail.anmeldecode_zeile', $code) . "\n\n" . FM\Lang::t('login.mail.zehn_minuten_gueltig_klartext'),
                $html
            );
        });
}

function login_mail_code_pruefen(PDO $pdo, string $sid, string $eingabe, int $now): bool
{
    if (preg_match('/\A[0-9]{6}\z/', $eingabe) !== 1) {
        return false;
    }
    $key = login_mail_code_key($sid);
    $st  = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
    $st->execute(array($key));
    $row = $st->fetchColumn();
    if ($row === false) {
        return false;
    }
    $daten = json_decode((string)$row, true);
    if (!is_array($daten) || !isset($daten['hash'], $daten['exp'], $daten['versuche'])) {
        return false;
    }
    if ((int)$daten['exp'] < $now || (int)$daten['versuche'] >= 3) {
        return false;
    }
    if (hash_equals((string)$daten['hash'], hash('sha256', $eingabe))) {
        $pdo->prepare('DELETE FROM fm_meta WHERE k = ?')->execute(array($key));
        return true;
    }
    $daten['versuche'] = (int)$daten['versuche'] + 1;
    $pdo->prepare('UPDATE fm_meta SET v = ? WHERE k = ?')->execute(array(json_encode($daten), $key));
    return false;
}

function login_mail_code_ziel(PDO $pdo, string $sid): string
{
    $key = login_mail_code_key($sid);
    $st  = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
    $st->execute(array($key));
    $row = $st->fetchColumn();
    if ($row === false) {
        return '';
    }
    $daten = json_decode((string)$row, true);
    return (is_array($daten) && isset($daten['ziel'])) ? (string)$daten['ziel'] : '';
}

function login_seite_ausgeben(array $ergebnis, array $post, string $formAction = 'login.php'): void
{
    $fehler = FM\Ui\Layout::esc($ergebnis['fehler']);
    $email  = isset($post['email']) ? FM\Ui\Layout::esc((string)$post['email']) : '';
    $action = FM\Ui\Layout::esc($formAction);

    echo '<!DOCTYPE html>' . "\n";
    echo '<html lang="' . FM\Ui\Layout::esc(FM\Lang::aktuell()) . '">' . "\n<head>\n";
    echo '<meta charset="utf-8">' . "\n";
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    echo FM\Ui\Layout::faviconLink();
    echo '<title>' . FM\Ui\Layout::esc(FM\Lang::t('login.titel')) . '</title>' . "\n";
    echo '<link rel="stylesheet" href="assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '">' . "\n";
    echo "</head>\n<body>\n";
    echo '<main class="fm-main fm-main-login">' . "\n";

    echo '<div class="fm-login-logo">' . FM\Ui\Layout::iconSvg(140) . '</div>' . "\n";

    echo '<script>(function(){function s(){var l=document.querySelector(".fm-login-logo"),c=document.querySelector(".fm-login-card");if(!l||!c){return;}var h=Math.round(c.offsetHeight*0.8);l.style.height=h+"px";l.style.width=h+"px";}window.addEventListener("load",s);window.addEventListener("resize",s);})();</script>' . "\n";
    echo '<div class="fm-card fm-login-card">' . "\n";
    echo FM\Ui\Layout::sprachumschalter($formAction);

    if ($fehler !== '') {
        echo '<div class="fm-banner fm-banner-danger">' . $fehler . '</div>' . "\n";
    }

    if ($ergebnis['weiter'] === 'lizenz_ungueltig') {

        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.nicht_moeglich_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('login.lizenz_ungueltig_text')) . '</p>' . "\n";
        echo '</div>' . "\n" . FM\Ui\Layout::foot();
        return;
    }

    if ($ergebnis['weiter'] === 'gesperrt') {

        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.nicht_moeglich_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('login.gesperrt_text')) . '</p>' . "\n";
        echo '</div>' . "\n" . FM\Ui\Layout::foot();
        return;
    }

    if ($ergebnis['weiter'] === 'setup_kein_mail') {

        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.einrichten_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Lang::t('login.setup_kein_mail_text') . '</p>' . "\n";
        echo '</div>' . "\n" . FM\Ui\Layout::foot();
        return;
    }

    if ($ergebnis['weiter'] === 'setup_mail') {
        $adminMail  = isset($ergebnis['admin_mail']) ? FM\Ui\Layout::esc((string)$ergebnis['admin_mail']) : '';
        $sendmailOk = !empty($ergebnis['sendmail_verfuegbar']);
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.einrichten_titel')) . '</h1>' . "\n";
        if ($sendmailOk) {
            echo '<p>' . FM\Lang::t('login.setup_mail_sendmail_ok_text') . '</p>' . "\n";
        } else {
            echo '<p>' . FM\Lang::t('login.setup_mail_kein_sendmail_text') . '</p>' . "\n";
        }
        echo '<form method="post" action="' . $action . '">' . "\n";

        echo '<p id="fm-mail-zeile">' . FM\Ui\Layout::esc(FM\Lang::t('login.testmail_geht_an')) . ' <strong>' . $adminMail . '</strong> '
            . '<button type="button" id="fm-mail-aendern-knopf" class="fm-btn-ghost">' . FM\Ui\Layout::esc(FM\Lang::t('login.aendern_knopf')) . '</button></p>' . "\n";
        echo '<div id="fm-mail-aendern-feld" hidden>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.andere_email_label'))
            . '<input type="email" name="admin_mail_neu" id="fm-mail-neu" value="' . $adminMail . '"></label>' . "\n";
        echo '</div>' . "\n";
        echo '<script>(function () {' . "\n";
        echo '  var zeile = document.getElementById("fm-mail-zeile");' . "\n";
        echo '  var knopf = document.getElementById("fm-mail-aendern-knopf");' . "\n";
        echo '  var feld  = document.getElementById("fm-mail-aendern-feld");' . "\n";
        echo '  var eingabe = document.getElementById("fm-mail-neu");' . "\n";
        echo '  knopf.addEventListener("click", function () {' . "\n";
        echo '    zeile.hidden = true;' . "\n";
        echo '    feld.hidden = false;' . "\n";
        echo '    eingabe.focus();' . "\n";
        echo '  });' . "\n";
        echo '})();</script>' . "\n";

        if ($sendmailOk) {
            echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.mailversand_label')) . '<select id="fm-mailweg-auswahl">' . "\n";
            echo '<option value="sendmail">' . FM\Ui\Layout::esc(FM\Lang::t('login.option_sendmail')) . '</option>' . "\n";
            echo '<option value="smtp">' . FM\Ui\Layout::esc(FM\Lang::t('login.option_smtp')) . '</option>' . "\n";
            echo '</select></label>' . "\n";
        }

        echo '<fieldset id="fm-smtp-felder"' . ($sendmailOk ? ' hidden' : '') . '>' . "\n";
        echo '<legend>' . FM\Ui\Layout::esc(FM\Lang::t('login.option_smtp')) . '</legend>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_host')) . '<input type="text" name="smtp_host"></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_port')) . '<input type="number" name="smtp_port" value="25"></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_benutzer')) . '<input type="text" name="smtp_user"></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_passwort')) . '<input type="password" name="smtp_pass" autocomplete="new-password"></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_verschluesselung')) . '<select name="smtp_verschluesselung">' . "\n";
        echo '<option value="starttls">' . FM\Ui\Layout::esc(FM\Lang::t('login.option_starttls')) . '</option>' . "\n";
        echo '<option value="ssl">' . FM\Ui\Layout::esc(FM\Lang::t('login.option_ssl')) . '</option>' . "\n";
        echo '<option value="keine">' . FM\Ui\Layout::esc(FM\Lang::t('login.option_keine')) . '</option>' . "\n";
        echo '</select></label>' . "\n";
        echo '</fieldset>' . "\n";

        if ($sendmailOk) {
            $textSmtp     = FM\Lang::t('login.knopf_smtp_testen');
            $textSendmail = FM\Lang::t('login.knopf_sendmail_testen');
            echo '<input type="hidden" name="weg" id="fm-weg-feld" value="sendmail">' . "\n";
            echo '<button type="submit" id="fm-mail-absenden">' . FM\Ui\Layout::esc($textSendmail) . '</button>' . "\n";

            echo '<script>(function () {' . "\n";
            echo '  var textSmtp = ' . json_encode($textSmtp, JSON_UNESCAPED_UNICODE) . ';' . "\n";
            echo '  var textSendmail = ' . json_encode($textSendmail, JSON_UNESCAPED_UNICODE) . ';' . "\n";
            echo '  var auswahl = document.getElementById("fm-mailweg-auswahl");' . "\n";
            echo '  var felder  = document.getElementById("fm-smtp-felder");' . "\n";
            echo '  var wegFeld = document.getElementById("fm-weg-feld");' . "\n";
            echo '  var knopf   = document.getElementById("fm-mail-absenden");' . "\n";
            echo '  function aktualisieren() {' . "\n";
            echo '    var istSmtp = auswahl.value === "smtp";' . "\n";
            echo '    felder.hidden = !istSmtp;' . "\n";
            echo '    wegFeld.value = auswahl.value;' . "\n";
            echo '    knopf.textContent = istSmtp ? textSmtp : textSendmail;' . "\n";
            echo '  }' . "\n";
            echo '  auswahl.addEventListener("change", aktualisieren);' . "\n";
            echo '  aktualisieren();' . "\n";
            echo '})();</script>' . "\n";
        } else {
            echo '<input type="hidden" name="weg" value="smtp">' . "\n";
            echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('login.knopf_smtp_testen')) . '</button>' . "\n";
        }
        echo '</form>' . "\n";
    } elseif ($ergebnis['weiter'] === 'setup_mail_code') {
        $adminMail = isset($ergebnis['admin_mail']) ? FM\Ui\Layout::esc((string)$ergebnis['admin_mail']) : '';
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.einrichten_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Lang::t('login.mail_code_text', $adminMail) . '</p>' . "\n";
        echo '<p class="fm-form-help">' . FM\Ui\Layout::esc(FM\Lang::t('login.spam_hinweis')) . '</p>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.bestaetigungscode_label')) . '<input type="text" name="code" inputmode="numeric" '
            . 'pattern="[0-9]{4}" maxlength="4" autocomplete="one-time-code" required autofocus></label>' . "\n";
        echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.bestaetigen')) . '</button>' . "\n";
        echo '</form>' . "\n";

        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<input type="hidden" name="zurueck" value="1">' . "\n";
        echo '<button type="submit" class="fm-btn fm-btn-danger">' . FM\Ui\Layout::esc(FM\Lang::t('login.keine_mail_knopf')) . '</button>' . "\n";
        echo '</form>' . "\n";
    } elseif ($ergebnis['weiter'] === 'setup') {

        $emailVorschlag = ($email !== '')
            ? $email
            : (isset($ergebnis['admin_mail']) ? FM\Ui\Layout::esc((string)$ergebnis['admin_mail']) : '');
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.einrichten_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('login.setup_intro_text')) . '</p>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_email')) . '<input type="email" name="email" value="' . $emailVorschlag . '" required></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_passwort_mind', FM\Auth::MIN_LEN))
            . '<span class="fm-eingabe-mit-status">'
            . '<input type="password" id="fm-passwort" name="passwort" required>'
            . '<span class="fm-status-icon" aria-hidden="true"></span>'
            . '</span></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('kopf.passwort_wiederholen'))
            . '<span class="fm-eingabe-mit-status">'
            . '<input type="password" id="fm-passwort-wdh" name="passwort_wiederholen" required>'
            . '<span class="fm-status-icon" aria-hidden="true"></span>'
            . '</span></label>' . "\n";
        echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('login.knopf_konto_anlegen')) . '</button>' . "\n";
        echo '</form>' . "\n";
        echo FM\Ui\Layout::passwortPruefungSkript('fm-passwort', 'fm-passwort-wdh', FM\Auth::MIN_LEN);
    } elseif ($ergebnis['weiter'] === 'mfa') {
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.mfa_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('login.mfa_hinweis')) . '</p>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_code')) . '<input type="text" name="code" autocomplete="one-time-code" required autofocus></label>' . "\n";
        echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('kopf.bestaetigen')) . '</button>' . "\n";
        echo '</form>' . "\n";
    } else {
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.anmeldung_titel')) . '</h1>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_email')) . '<input type="email" name="email" value="' . $email . '" required autofocus></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('login.label_passwort')) . '<input type="password" name="passwort" required></label>' . "\n";
        echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('login.anmelden_knopf')) . '</button>' . "\n";
        echo '</form>' . "\n";

        if (strpos($formAction, 'login.php') === 0) {
            echo '<p class="fm-form-help"><a href="passwort-vergessen.php">'
                . FM\Ui\Layout::esc(FM\Lang::t('login.passwort_vergessen_link')) . '</a></p>' . "\n";
        }
    }

    echo '</div>' . "\n";
    echo FM\Ui\Layout::foot();
}

function login_cookie_setzen(string $sid): void
{

    $secure = isset($_SERVER['HTTPS']);
    setcookie(FM\Ui\Layout::SID_COOKIE, $sid, array(
        'expires'  => time() + FM\Session::MAX_LIFE,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => $secure,
    ));
}

function login_abschliessen(array $ergebnis, ?string $next = null): void
{
    if ($ergebnis['sid'] !== null) {
        login_cookie_setzen($ergebnis['sid']);
    }
    if ($ergebnis['weiter'] === 'fleet') {

        header('Location: ' . ($next !== null ? '../' . $next : 'index.php'));
        exit;
    }
}

function login_next_validieren($roh): ?string
{
    if (!is_string($roh)) {
        return null;
    }

    return (preg_match('/^share\.php\?t=[a-z][0-9a-f]{48}$/D', $roh) === 1) ? $roh : null;
}

if (!defined('FM_LOGIN_NUR_FUNKTIONEN')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);

    if (!empty($cfg['notzugang'])) {
        FM\Notzugang::ausloesen($pdo, $cfg, time());
    }

    $next = login_next_validieren(isset($_GET['next']) ? $_GET['next'] : null);

    $sidCookie = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : null;
    $ergebnis  = login_haupt($pdo, $_POST, $cfg, $sidCookie, time());

    login_abschliessen($ergebnis, $next);

    $formAction = $next !== null ? ('login.php?next=' . rawurlencode($next)) : 'login.php';
    login_seite_ausgeben($ergebnis, $_POST, $formAction);
    exit;
}
