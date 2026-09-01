<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

require_once __DIR__ . '/../../lib/ErrorHandler.php';
FM\ErrorHandler::install();

date_default_timezone_set('UTC');






foreach (array('Config', 'Db', 'Auth', 'Session', 'Totp', 'Mailer', 'MailConfig', 'Audit', 'Notzugang') as $m) {
    require_once __DIR__ . '/../../lib/' . $m . '.php';
}
require_once __DIR__ . '/../../lib/Ui/Layout.php';















































function login_haupt(PDO $pdo, array $post, array $cfg, ?string $sid, int $now): array
{
    if (FM\Notzugang::aktiv($pdo, $now, $cfg)) {
        return array('weiter' => 'gesperrt', 'fehler' => '', 'sid' => null);
    }
    return login_schritt($pdo, $post, $cfg, $sid, $now);
}




function login_schritt(PDO $pdo, array $post, array $cfg, ?string $sid, int $now): array
{
    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';




    $anzahl = (int)$pdo->query('SELECT COUNT(*) FROM fm_puser')->fetchColumn();
    if ($anzahl === 0) {





        $mailErgebnis = setup_schritt_mail($pdo, $cfg, $post, $now, $herkunft);
        if ($mailErgebnis['weiter'] !== 'setup_mail_ok') {
            return $mailErgebnis;
        }
        return login_schritt_setup($pdo, $post, $now, $herkunft);
    }



    if ($sid !== null && $sid !== '') {
        $chk = FM\Session::check($pdo, $sid, $now);
        if ($chk['ok'] && $chk['pending']) {
            return login_schritt_mfa($pdo, $post, $cfg, $sid, (int)$chk['user_id'], $now, $herkunft);
        }
    }


    return login_schritt_passwort($pdo, $post, $cfg, $now, $herkunft);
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

    $weg = isset($eingabe['weg']) ? (string)$eingabe['weg'] : '';
    if ($weg !== 'sendmail' && $weg !== 'smtp') {

        return array('weiter' => 'setup_mail', 'fehler' => '', 'sid' => null, 'admin_mail' => $adminMail);
    }

    if ($weg === 'sendmail') {
        $mailerCfg   = array('weg' => 'sendmail', 'from' => $adminMail);
        $gespeichert = array(
            'from' => $adminMail, 'smtp_host' => '', 'smtp_port' => 25,
            'smtp_user' => '', 'smtp_pass' => '',
            'weg' => 'sendmail', 'smtp_verschluesselung' => '',
        );
    } else {
        $host = isset($eingabe['smtp_host']) ? trim((string)$eingabe['smtp_host']) : '';
        if ($host === '') {
            return array(
                'weiter' => 'setup_mail', 'fehler' => 'Bitte einen SMTP-Host angeben.',
                'sid' => null, 'admin_mail' => $adminMail,
            );
        }
        $port = isset($eingabe['smtp_port']) && is_numeric($eingabe['smtp_port']) ? (int)$eingabe['smtp_port'] : 25;
        $user = isset($eingabe['smtp_user']) ? trim((string)$eingabe['smtp_user']) : '';
        $pass = isset($eingabe['smtp_pass']) ? (string)$eingabe['smtp_pass'] : '';
        $vers = isset($eingabe['smtp_verschluesselung']) ? (string)$eingabe['smtp_verschluesselung'] : 'starttls';

        $mailerCfg = array('weg' => 'smtp', 'smtp' => array(
            'host' => $host, 'port' => $port, 'user' => $user, 'pass' => $pass,
            'verschluesselung' => $vers, 'from' => $adminMail,
        ));
        $gespeichert = array(
            'from' => $adminMail, 'smtp_host' => $host, 'smtp_port' => $port,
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
                'fehler' => 'Zu viele Versuche. Bitte einen Moment warten.',
                'sid' => null, 'admin_mail' => $adminMail,
            );
        }
        FM\Auth::recordTry($pdo, $drosselSchluessel, $herkunft, $now);
    }




    $lauf = ($prober !== null) ? $prober : array('FM\\Mailer', 'probe');
    $res  = call_user_func($lauf, $mailerCfg, $adminMail);

    if (empty($res['ok'])) {
        $grund  = (isset($res['error']) && (string)$res['error'] !== '') ? (string)$res['error'] : '';
        $fehler = 'Die Testmail an ' . $adminMail . ' konnte nicht versendet werden'
            . ($grund !== '' ? (': ' . $grund) : '.');
        return array('weiter' => 'setup_mail', 'fehler' => $fehler, 'sid' => null, 'admin_mail' => $adminMail);
    }






    $gespeichert['probed_ok'] = true;
    FM\MailConfig::persist($pdo, $gespeichert);

    return array('weiter' => 'setup_mail_ok', 'fehler' => '', 'sid' => null, 'admin_mail' => $adminMail);
}

function login_schritt_setup(PDO $pdo, array $post, int $now, string $herkunft): array
{
    $email    = isset($post['email']) ? (string)$post['email'] : '';
    $passwort = isset($post['passwort']) ? (string)$post['passwort'] : '';
    if ($email === '' || $passwort === '') {

        return array('weiter' => 'setup', 'fehler' => '', 'sid' => null);
    }






    $r = FM\Auth::createUser($pdo, $email, $passwort, 'inhaber', $now);
    if (!$r['ok']) {
        $fehler = ($r['error'] === 'passwort_zu_kurz')
            ? 'Das Passwort muss mindestens ' . FM\Auth::MIN_LEN . ' Zeichen lang sein.'
            : 'Die Einrichtung ist fehlgeschlagen.';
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
            return array('weiter' => 'login', 'fehler' => 'Zu viele Versuche - bitte kurz warten.', 'sid' => null);
        }
        FM\Audit::log($pdo, $wer, 'login_fail', '', '', $now);
        return array('weiter' => 'login', 'fehler' => 'E-Mail oder Passwort ist falsch.', 'sid' => null);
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
        return array('weiter' => 'mfa', 'fehler' => 'Zu viele Versuche - bitte kurz warten.', 'sid' => $sid);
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
        return array('weiter' => 'mfa', 'fehler' => 'Der Code ist falsch oder abgelaufen.', 'sid' => $sid);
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
    $ziel = !empty($user['mfa_mail']) ? (string)$user['mfa_mail'] : (string)$user['email'];

    $wert = json_encode(array(
        'hash'     => hash('sha256', $code),

        'exp'      => $now + 600,
        'versuche' => 0,
    ));
    $key = login_mail_code_key($sid);
    $pdo->prepare('INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
        ->execute(array($key, $wert));





    $effektiv = FM\MailConfig::effective($pdo, $cfg);
    $versand  = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
    call_user_func(
        $versand,
        $effektiv,
        $ziel,
        'SmartFleet: Anmeldecode',
        'Ihr Anmeldecode lautet: ' . $code . "\n\nEr ist zehn Minuten gueltig."
    );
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












function login_seite_ausgeben(array $ergebnis, array $post, string $formAction = 'login.php'): void
{
    $fehler = FM\Ui\Layout::esc($ergebnis['fehler']);
    $email  = isset($post['email']) ? FM\Ui\Layout::esc((string)$post['email']) : '';
    $action = FM\Ui\Layout::esc($formAction);

    echo '<!DOCTYPE html>' . "\n";
    echo '<html lang="de">' . "\n<head>\n";
    echo '<meta charset="utf-8">' . "\n";
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    echo '<title>Anmeldung - SmartFleet</title>' . "\n";
    echo '<link rel="stylesheet" href="assets/fm.css">' . "\n";
    echo "</head>\n<body>\n";
    echo '<main class="fm-main fm-main-login">' . "\n";
    echo '<div class="fm-card fm-login-card">' . "\n";

    if ($fehler !== '') {
        echo '<div class="fm-banner fm-banner-danger">' . $fehler . '</div>' . "\n";
    }

    if ($ergebnis['weiter'] === 'gesperrt') {





        echo '<h1>Anmeldung derzeit nicht moeglich</h1>' . "\n";
        echo '<p>Bitte spaeter erneut versuchen.</p>' . "\n";
        echo '</div>' . "\n" . '</main>' . "\n" . "</body>\n</html>\n";
        return;
    }

    if ($ergebnis['weiter'] === 'setup_kein_mail') {



        echo '<h1>SmartFleet einrichten</h1>' . "\n";
        echo '<p>In <code>config.php</code> fehlt eine gueltige <code>admin_mail</code>. '
            . 'Die Einrichtung kann erst beginnen, wenn dort eine Adresse eingetragen ist - '
            . 'ueber diese laeuft der Anmeldecode des zweiten Faktors und der Notzugang.</p>' . "\n";
        echo '</div>' . "\n" . '</main>' . "\n" . "</body>\n</html>\n";
        return;
    }

    if ($ergebnis['weiter'] === 'setup_mail') {
        $adminMail = isset($ergebnis['admin_mail']) ? FM\Ui\Layout::esc((string)$ergebnis['admin_mail']) : '';
        echo '<h1>SmartFleet einrichten</h1>' . "\n";
        echo '<p>Ohne funktionierenden Mailversand kein Server: darueber gehen der Anmeldecode '
            . 'des zweiten Faktors und der Notzugang - beide entscheiden ueber den Zugang.</p>' . "\n";
        echo '<p>Die Testmail geht an: <strong>' . $adminMail . '</strong></p>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<fieldset>' . "\n";
        echo '<legend>SMTP-Zugang (nur fuer die zweite Schaltflaeche gebraucht)</legend>' . "\n";
        echo '<label>Host<input type="text" name="smtp_host"></label>' . "\n";
        echo '<label>Port<input type="number" name="smtp_port" value="25"></label>' . "\n";
        echo '<label>Benutzer<input type="text" name="smtp_user"></label>' . "\n";
        echo '<label>Passwort<input type="password" name="smtp_pass" autocomplete="new-password"></label>' . "\n";
        echo '<label>Verschluesselung<select name="smtp_verschluesselung">' . "\n";
        echo '<option value="starttls">STARTTLS</option>' . "\n";
        echo '<option value="ssl">SSL/TLS</option>' . "\n";
        echo '<option value="keine">keine</option>' . "\n";
        echo '</select></label>' . "\n";
        echo '</fieldset>' . "\n";
        echo '<button type="submit" name="weg" value="sendmail">Das eingerichtete sendmail des Systems benutzen</button>' . "\n";
        echo '<button type="submit" name="weg" value="smtp">Diesen SMTP-Zugang eingeben und testen</button>' . "\n";
        echo '</form>' . "\n";
    } elseif ($ergebnis['weiter'] === 'setup') {
        echo '<h1>SmartFleet einrichten</h1>' . "\n";
        echo '<p>Es ist noch kein Konto vorhanden. Das hier angelegte wird das erste - '
            . 'danach ist dieser Weg geschlossen.</p>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<label>E-Mail<input type="email" name="email" value="' . $email . '" required></label>' . "\n";
        echo '<label>Passwort (mind. ' . FM\Auth::MIN_LEN . ' Zeichen)'
            . '<input type="password" name="passwort" required></label>' . "\n";
        echo '<button type="submit">Konto anlegen</button>' . "\n";
        echo '</form>' . "\n";
    } elseif ($ergebnis['weiter'] === 'mfa') {
        echo '<h1>Zweiter Faktor</h1>' . "\n";
        echo '<p>Bitte den Code aus der Authenticator-App, per E-Mail oder einen '
            . 'Wiederherstellungscode eingeben.</p>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<label>Code<input type="text" name="code" autocomplete="one-time-code" required autofocus></label>' . "\n";
        echo '<button type="submit">Bestaetigen</button>' . "\n";
        echo '</form>' . "\n";
    } else {
        echo '<h1>Anmeldung</h1>' . "\n";
        echo '<form method="post" action="' . $action . '">' . "\n";
        echo '<label>E-Mail<input type="email" name="email" value="' . $email . '" required autofocus></label>' . "\n";
        echo '<label>Passwort<input type="password" name="passwort" required></label>' . "\n";
        echo '<button type="submit">Anmelden</button>' . "\n";
        echo '</form>' . "\n";
    }

    echo '</div>' . "\n";
    echo '</main>' . "\n";
    echo "</body>\n</html>\n";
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




function login_abschliessen(array $ergebnis): void
{
    if ($ergebnis['sid'] !== null) {
        login_cookie_setzen($ergebnis['sid']);
    }
    if ($ergebnis['weiter'] === 'fleet') {
        header('Location: index.php');
        exit;
    }
}









if (!defined('FM_LOGIN_NUR_FUNKTIONEN')) {
    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);




    if (!empty($cfg['notzugang'])) {
        FM\Notzugang::ausloesen($pdo, $cfg, time());
    }

    $sidCookie = isset($_COOKIE[FM\Ui\Layout::SID_COOKIE]) ? (string)$_COOKIE[FM\Ui\Layout::SID_COOKIE] : null;
    $ergebnis  = login_haupt($pdo, $_POST, $cfg, $sidCookie, time());

    login_abschliessen($ergebnis);

    login_seite_ausgeben($ergebnis, $_POST);
    exit;
}
