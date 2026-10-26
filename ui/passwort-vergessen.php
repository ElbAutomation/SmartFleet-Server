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

foreach (array('Config', 'Db', 'Auth', 'Session', 'Mailer', 'MailConfig', 'Audit', 'Notzugang', 'Lizenz', 'Lang') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/MailLayout.php';

function pwv_token_key(string $token): string
{
    return 'pwr:' . substr(hash('sha256', $token), 0, 60);
}

function pwv_haupt(
    PDO $pdo,
    array $get,
    array $post,
    array $cfg,
    int $now,
    string $lizenzPfad = FM\Lizenz::STANDARD_PFAD,
    ?string $lizenzSignerPub32 = null
): array {
    if (!FM\Lizenz::gueltig($lizenzPfad, $lizenzSignerPub32)) {
        return array('weiter' => 'lizenz_ungueltig', 'fehler' => '', 'email' => '');
    }
    if (FM\Notzugang::aktiv($pdo, $now, $cfg)) {
        return array('weiter' => 'gesperrt', 'fehler' => '', 'email' => '');
    }

    $token = isset($get['t']) ? (string)$get['t'] : '';
    if ($token !== '') {
        return pwv_schritt_einloesen($pdo, $token, $post, $now);
    }
    return pwv_schritt_anfordern($pdo, $post, $cfg, $now);
}

function pwv_schritt_anfordern(PDO $pdo, array $post, array $cfg, int $now, ?callable $sender = null): array
{
    $email = isset($post['email']) ? trim((string)$post['email']) : '';
    if ($email === '') {

        return array('weiter' => 'anfordern', 'fehler' => '', 'email' => '');
    }

    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $t = FM\Auth::throttleCheck($pdo, 'pwreset', $herkunft, $now);
    if (!$t['blocked']) {
        FM\Auth::recordTry($pdo, 'pwreset', $herkunft, $now);
        pwv_anfordern_ausfuehren($pdo, $cfg, $email, $now, $sender);
    }

    return array('weiter' => 'angefordert', 'fehler' => '', 'email' => $email);
}

function pwv_anfordern_ausfuehren(PDO $pdo, array $cfg, string $email, int $now, ?callable $sender = null): void
{
    $st = $pdo->prepare("SELECT id, email FROM fm_puser WHERE email = ? AND state = 'active'");
    $st->execute(array($email));
    $user = $st->fetch();
    if (!$user) {
        return;
    }

    $token = bin2hex(random_bytes(32));
    $wert  = json_encode(array('user_id' => (int)$user['id'], 'exp' => $now + 900));
    $pdo->prepare('INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
        ->execute(array(pwv_token_key($token), $wert));

    FM\Audit::log(
        $pdo,
        array('id' => (int)$user['id'], 'email' => (string)$user['email']),
        'passwort_reset_angefordert', '', '', $now
    );

    $baseUrl = isset($cfg['base_url']) ? rtrim((string)$cfg['base_url'], '/') : '';

    $url     = $baseUrl . '/ui/passwort-vergessen.php?t=' . $token;
    $partner = FM\MailConfig::partnerName($pdo);

    list($html, $text, $betreff) = FM\Lang::mitSprache(FM\Lang::fuerAdresse($pdo, (string)$user['email'], FM\Lang::aktuell()),
        function () use ($url, $baseUrl, $partner) {
            $html = FM\Ui\MailLayout::render(
                FM\Lang::t('passwortvergessen.mail.titel'),
                '<p style="margin:0;">' . FM\Ui\MailLayout::esc(FM\Lang::t('passwortvergessen.mail.text')) . '</p>'
                    . FM\Ui\MailLayout::button(FM\Lang::t('passwortvergessen.mail.knopf'), $url)
                    . '<p style="margin:22px 0 0;">' . FM\Ui\MailLayout::esc(FM\Lang::t('passwortvergessen.mail.gueltig')) . '</p>',
                $baseUrl,
                $partner
            );
            $text = FM\Lang::t('passwortvergessen.mail.text') . "\n\n" . $url . "\n\n" . FM\Lang::t('passwortvergessen.mail.gueltig');
            return array($html, $text, FM\Lang::t('passwortvergessen.mail.betreff'));
        });

    $mailerCfg = FM\MailConfig::effective($pdo, $cfg);
    $versand   = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
    call_user_func($versand, $mailerCfg, $email, $betreff, $text, $html);
}

function pwv_schritt_einloesen(PDO $pdo, string $token, array $post, int $now): array
{
    $key = pwv_token_key($token);
    $st  = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
    $st->execute(array($key));
    $row   = $st->fetchColumn();
    $daten = ($row !== false) ? json_decode((string)$row, true) : null;

    if (!is_array($daten) || !isset($daten['user_id'], $daten['exp'])) {
        return array('weiter' => 'ungueltig', 'fehler' => '', 'email' => '');
    }
    if ((int)$daten['exp'] < $now) {

        $pdo->prepare('DELETE FROM fm_meta WHERE k = ?')->execute(array($key));
        return array('weiter' => 'ungueltig', 'fehler' => '', 'email' => '');
    }

    $userId = (int)$daten['user_id'];

    $passwort     = isset($post['passwort']) ? (string)$post['passwort'] : '';
    $wiederholung = isset($post['passwort_wiederholen']) ? (string)$post['passwort_wiederholen'] : '';
    if ($passwort === '') {

        return array('weiter' => 'neu', 'fehler' => '', 'email' => '');
    }

    if ($passwort !== $wiederholung) {
        return array('weiter' => 'neu', 'fehler' => FM\Lang::t('passwortvergessen.fehler.passwoerter_verschieden'), 'email' => '');
    }
    if (!FM\Auth::setPassword($pdo, $userId, $passwort, $now)) {
        return array(
            'weiter' => 'neu',
            'fehler' => FM\Lang::t('passwortvergessen.fehler.passwort_zu_kurz', FM\Auth::MIN_LEN),
            'email'  => '',
        );
    }

    $pdo->prepare('DELETE FROM fm_meta WHERE k = ?')->execute(array($key));
    FM\Session::endAllFor($pdo, $userId);
    FM\Audit::log($pdo, array('id' => $userId), 'passwort_reset_ok', '', '', $now);

    return array('weiter' => 'fertig', 'fehler' => '', 'email' => '');
}

function pwv_seite_ausgeben(array $ergebnis, array $post, string $token = ''): void
{
    $fehler   = FM\Ui\Layout::esc($ergebnis['fehler']);
    $rueckweg = ($token !== '') ? 'passwort-vergessen.php?t=' . rawurlencode($token) : 'passwort-vergessen.php';

    echo '<!DOCTYPE html>' . "\n";
    echo '<html lang="' . FM\Ui\Layout::esc(FM\Lang::aktuell()) . '">' . "\n<head>\n";
    echo '<meta charset="utf-8">' . "\n";
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    echo FM\Ui\Layout::faviconLink();
    echo '<title>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.titel')) . '</title>' . "\n";
    echo '<link rel="stylesheet" href="assets/fm.css?v=' . FM\Ui\Layout::assetVersion('fm.css') . '">' . "\n";
    echo "</head>\n<body>\n";
    echo '<main class="fm-main fm-main-login">' . "\n";
    echo '<div class="fm-card fm-login-card">' . "\n";
    echo FM\Ui\Layout::sprachumschalter($rueckweg);

    if ($fehler !== '') {
        echo '<div class="fm-banner fm-banner-danger">' . $fehler . '</div>' . "\n";
    }

    if ($ergebnis['weiter'] === 'lizenz_ungueltig') {
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.nicht_moeglich_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('login.lizenz_ungueltig_text')) . '</p>' . "\n";
    } elseif ($ergebnis['weiter'] === 'gesperrt') {
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('login.nicht_moeglich_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('login.gesperrt_text')) . '</p>' . "\n";
    } elseif ($ergebnis['weiter'] === 'angefordert') {
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.angefordert_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.angefordert_text')) . '</p>' . "\n";
        echo '<p class="fm-form-help"><a href="login.php">' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.link_zur_anmeldung')) . '</a></p>' . "\n";
    } elseif ($ergebnis['weiter'] === 'ungueltig') {
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.ungueltig_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.ungueltig_text')) . '</p>' . "\n";
        echo '<p class="fm-form-help"><a href="passwort-vergessen.php">' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.anfordern_titel')) . '</a></p>' . "\n";
    } elseif ($ergebnis['weiter'] === 'neu') {
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.neu_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.neu_text')) . '</p>' . "\n";
        echo '<form method="post" action="passwort-vergessen.php?t=' . FM\Ui\Layout::esc($token) . '">' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.label_passwort_mind', FM\Auth::MIN_LEN))
            . '<span class="fm-eingabe-mit-status">'
            . '<input type="password" id="fm-pwv-pw" name="passwort" required>'
            . '<span class="fm-status-icon" aria-hidden="true"></span>'
            . '</span></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('kopf.passwort_wiederholen'))
            . '<span class="fm-eingabe-mit-status">'
            . '<input type="password" id="fm-pwv-pw-wdh" name="passwort_wiederholen" required>'
            . '<span class="fm-status-icon" aria-hidden="true"></span>'
            . '</span></label>' . "\n";
        echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.knopf_speichern')) . '</button>' . "\n";
        echo '</form>' . "\n";
        echo FM\Ui\Layout::passwortPruefungSkript('fm-pwv-pw', 'fm-pwv-pw-wdh', FM\Auth::MIN_LEN);
    } elseif ($ergebnis['weiter'] === 'fertig') {
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.fertig_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.fertig_text')) . '</p>' . "\n";
        echo '<p class="fm-form-help"><a href="login.php">' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.link_zur_anmeldung')) . '</a></p>' . "\n";
    } else {

        $emailWert = isset($post['email']) ? FM\Ui\Layout::esc((string)$post['email']) : '';
        echo '<h1>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.anfordern_titel')) . '</h1>' . "\n";
        echo '<p>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.anfordern_text')) . '</p>' . "\n";
        echo '<form method="post" action="passwort-vergessen.php">' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.label_email')) . '<input type="email" name="email" value="' . $emailWert . '" required autofocus></label>' . "\n";
        echo '<button type="submit">' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.knopf_absenden')) . '</button>' . "\n";
        echo '</form>' . "\n";
        echo '<p class="fm-form-help"><a href="login.php">' . FM\Ui\Layout::esc(FM\Lang::t('passwortvergessen.link_zur_anmeldung')) . '</a></p>' . "\n";
    }

    echo '</div>' . "\n";
    echo FM\Ui\Layout::foot();
}

if (!defined('FM_PWRESET_TESTMODUS')) {

    header('Referrer-Policy: no-referrer');

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $now = time();

    $ergebnis = pwv_haupt($pdo, $_GET, $_POST, $cfg, $now);

    $token = isset($_GET['t']) ? (string)$_GET['t'] : '';
    pwv_seite_ausgeben($ergebnis, $_POST, $token);
    exit;
}
