<?php
// Passwort vergessen: Selbstbedienung fuer den Fall, dass ein Nutzer sein
// eigenes Passwort nicht mehr weiss (Nutzerwunsch 2026-09-06). Eigenstaendige
// Datei, bewusst GETRENNT vom fein austarierten 3-Zustands-Automaten in
// login.php (siehe dessen Klassenkommentar) - ein vierter Zustand haette
// login.php weiter aufgeblaeht, ohne dass dieser Ablauf etwas mit den drei
// dortigen Zustaenden zu tun hat.
//
// Ablauf, technisch sehr nah am Notzugang (FM\Notzugang) - ein Bearer-Token
// als Link per Mail, nur der Hash liegt in der Datenbank:
//  1. anfordern: E-Mail-Adresse eingeben. Ist sie ein bekannter, AKTIVER
//     Nutzer, entsteht ein 256-Bit-Zufallstoken (fm_meta, Schluessel
//     "pwr:"+Hash, 15 Minuten gueltig) und eine Mail mit einem Link. Ist die
//     Adresse unbekannt, inaktiv, oder ist die Drosselung ausgeschoepft:
//     NICHTS passiert - IMMER dieselbe Erfolgsmeldung, damit sich aus der
//     Antwort nicht ablesen laesst, ob eine Adresse existiert (Nutzerwunsch,
//     woertlich: "Kein Feedback ob die Mailadresse existiert oder nicht").
//  2. einloesen: passwort-vergessen.php?t=<Token> zeigt bei einem gueltigen,
//     nicht abgelaufenen Token ein Formular fuer ein neues Passwort (mit
//     Wiederholung, wie beim Ersteinrichtungsformular in login.php). Bei
//     Erfolg wird das Token verbraucht, ALLE bestehenden Sitzungen des
//     Nutzers beendet (der Link kam per Mail - ein kompromittiertes Postfach
//     soll keine schon offene fremde Sitzung ueberleben lassen) und der
//     Nutzer auf login.php verwiesen.
//
// Wie login.php vorab gesperrt bei ungueltiger Lizenz ODER aktivem Notzugang
// (FM\Notzugang::aktiv()) - eine laufende Notzugang-Episode schaltet auch
// diesen Weg zurueck ins Konto vollstaendig ab, nicht nur die normale
// Anmeldung. Deshalb zeigt login.php den "Passwort vergessen?"-Link auch
// nur auf der echten Anmeldeseite, nicht waehrend eines Notzugangs.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// Kein Autoloader (siehe login.php) - jede hier benutzte Klasse wird
// ausdruecklich geladen.
foreach (array('Config', 'Db', 'Auth', 'Session', 'Mailer', 'MailConfig', 'Audit', 'Notzugang', 'Lizenz', 'Lang', 'Meta') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';
require_once __DIR__ . '/../lib/Ui/MailLayout.php';

// Schluessel in fm_meta fuer ein ausstehendes Zuruecksetzen - "pwr:" + 60
// Zeichen SHA-256-Hash macht zusammen 64, die Spaltenbreite von fm_meta.k
// (dasselbe Muster wie FM\Mailcode::key() fuer "mek:").
function pwv_token_key(string $token): string
{
    return 'pwr:' . substr(hash('sha256', $token), 0, 60);
}

/**
 * Gesamtentscheidung fuer einen Request - dieselben zwei Vorab-Sperren wie
 * login_haupt() in login.php (Lizenz, Notzugang), danach je nach Vorhandensein
 * eines Tokens in der URL "anfordern" oder "einloesen".
 *
 * @return array ['weiter'=>string,'fehler'=>string,'email'=>string]
 *   weiter: 'lizenz_ungueltig'|'gesperrt'|'anfordern'|'angefordert'|
 *   'ungueltig'|'neu'|'fertig'
 */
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

/**
 * Schritt 1: E-Mail-Adresse entgegennehmen. Drosselung ueber denselben
 * Mechanismus wie login.php/setup_schritt_mail() (FM\Auth::throttleCheck()),
 * mit einem festen Schluessel statt einer echten Mailadresse an der
 * "email"-Position - genau das Muster, das setup_schritt_mail() fuer
 * 'setup:mail' schon benutzt.
 *
 * IMMER dieselbe Antwort, unabhaengig davon, ob die Adresse bekannt, inaktiv
 * oder die Drosselung ausgeschoepft ist (Nutzerwunsch: kein unterscheidbares
 * Feedback) - deshalb liegt der eigentliche Versand in einer eigenen
 * Funktion, damit diese Rueckgabe nicht von deren Ergebnis abhaengen kann.
 *
 * $sender ist austauschbar wie ueberall sonst in diesem Projekt (Vorgabe
 * FM\Mailer::send()).
 */
function pwv_schritt_anfordern(PDO $pdo, array $post, array $cfg, int $now, ?callable $sender = null): array
{
    $email = isset($post['email']) ? trim((string)$post['email']) : '';
    if ($email === '') {
        // Kein Versuch - nur das Formular zeigen.
        return array('weiter' => 'anfordern', 'fehler' => '', 'email' => '');
    }

    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    $t = FM\Auth::throttleCheck($pdo, 'pwreset', $herkunft, $now);
    if (!$t['blocked']) {
        FM\Auth::recordTry($pdo, 'pwreset', $herkunft, $now);
        pwv_anfordern_ausfuehren($pdo, $cfg, $email, $now, $sender);
    }

    // IMMER 'angefordert' - siehe Funktionskommentar.
    return array('weiter' => 'angefordert', 'fehler' => '', 'email' => $email);
}

/**
 * Der eigentliche Versand. Tut nichts, wenn die Adresse keinem AKTIVEN
 * Nutzer gehoert - ein deaktiviertes Konto verhaelt sich damit wie ein
 * unbekanntes, dieselbe Ueberlegung wie bei FM\Auth::verify().
 */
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
    FM\Meta::set($pdo, pwv_token_key($token), (string)$wert);

    FM\Audit::log(
        $pdo,
        array('id' => (int)$user['id'], 'email' => (string)$user['email']),
        'passwort_reset_angefordert', '', '', $now
    );

    $baseUrl = isset($cfg['base_url']) ? rtrim((string)$cfg['base_url'], '/') : '';
    // base_url ist die Installationswurzel - diese Datei liegt aber in ui/
    // (siehe index.php: "ui/login.php" ist der Weg dorthin). Ohne das
    // Praefix zeigt der Mail-Link ins Leere (Fund 2026-09-06: dasselbe fehlt
    // im Notzugang-Link, siehe Notzugang.php).
    $url     = $baseUrl . '/ui/passwort-vergessen.php?t=' . $token;
    $partner = FM\MailConfig::partnerName($pdo);
    // In der Sprache des Nutzers (Profil), sonst der Anfrage.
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

    // Dieselbe Aufloesung wie ueberall sonst (FM\MailConfig::effective()) -
    // ein Zuruecksetzen, das ueber einen anderen Weg verschickt als der
    // Rest der Mails, waere genau der Fall, den diese Funktion vermeiden soll.
    $mailerCfg = FM\MailConfig::effective($pdo, $cfg);
    $versand   = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
    call_user_func($versand, $mailerCfg, $email, $betreff, $text, $html);
}

/**
 * Schritt 2: das Token aus der URL einloesen.
 */
function pwv_schritt_einloesen(PDO $pdo, string $token, array $post, int $now): array
{
    $key = pwv_token_key($token);
    $row = FM\Meta::get($pdo, $key);
    $daten = ($row !== null) ? json_decode((string)$row, true) : null;

    if (!is_array($daten) || !isset($daten['user_id'], $daten['exp'])) {
        return array('weiter' => 'ungueltig', 'fehler' => '', 'email' => '');
    }
    if ((int)$daten['exp'] < $now) {
        // Aufraeumen bei Gelegenheit - diese Zeile wird sonst nie wieder
        // angefasst (kein eigener Aufraeumlauf, wie bei "mek:" in login.php).
        FM\Meta::loeschen($pdo, $key);
        return array('weiter' => 'ungueltig', 'fehler' => '', 'email' => '');
    }

    $userId = (int)$daten['user_id'];

    $passwort     = isset($post['passwort']) ? (string)$post['passwort'] : '';
    $wiederholung = isset($post['passwort_wiederholen']) ? (string)$post['passwort_wiederholen'] : '';
    if ($passwort === '') {
        // Kein Versuch - nur das Formular zeigen, das Token bleibt gueltig.
        return array('weiter' => 'neu', 'fehler' => '', 'email' => '');
    }

    // Serverseitig geprueft, wie beim Ersteinrichtungsformular in login.php -
    // die beiden Status-Icons im Formular sind Anzeige, keine Sicherung.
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

    // Token verbraucht, ALLE bestehenden Sitzungen beendet (der Link kam per
    // Mail - siehe Klassenkommentar), Audit-Eintrag danach.
    FM\Meta::loeschen($pdo, $key);
    FM\Session::endAllFor($pdo, $userId);
    FM\Audit::log($pdo, array('id' => $userId), 'passwort_reset_ok', '', '', $now);

    return array('weiter' => 'fertig', 'fehler' => '', 'email' => '');
}

// Baut die Seite fuer einen der Zustaende. Reine Ausgabe, keine Entscheidung -
// die steht vollstaendig in pwv_haupt() (wie login_seite_ausgeben() in
// login.php). $token wird nur fuer die Formular-Aktion des "neu"-Schritts und
// fuer den Sprachumschalter gebraucht (damit ein Sprachwechsel mitten im
// Einloesen das Token nicht verliert).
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
            . '<input type="password" id="fm-pwv-pw" name="passwort" autocomplete="new-password" required>'
            . '<span class="fm-status-icon" aria-hidden="true"></span>'
            . '</span></label>' . "\n";
        echo '<label>' . FM\Ui\Layout::esc(FM\Lang::t('kopf.passwort_wiederholen'))
            . '<span class="fm-eingabe-mit-status">'
            . '<input type="password" id="fm-pwv-pw-wdh" name="passwort_wiederholen" autocomplete="new-password" required>'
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
        // 'anfordern' - Vorgabe (kein Token in der URL, kein Versuch bisher).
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

// ============================================================
// HTTP-Hauptteil. FM_PWRESET_TESTMODUS wird vom Testlaeufer VOR dem Laden
// dieser Datei gesetzt (dasselbe Muster wie FM_LOGIN_NUR_FUNKTIONEN in
// login.php und FM_NOTZUGANG_TESTMODUS in notzugang.php).
// ============================================================
if (!defined('FM_PWRESET_TESTMODUS')) {
    // Wie notzugang.php: das Token in der URL ist ein Geheimnis wie der
    // Notzugangs-Schluessel - ohne diesen Header truege jeder Klick auf
    // einen externen Link auf dieser Seite es im Referer nach draussen.
    header('Referrer-Policy: no-referrer');

    $cfg = FM\Config::load();
    $pdo = FM\Db::connect($cfg['db']);
    $now = time();

    $ergebnis = pwv_haupt($pdo, $_GET, $_POST, $cfg, $now);

    $token = isset($_GET['t']) ? (string)$_GET['t'] : '';
    pwv_seite_ausgeben($ergebnis, $_POST, $token);
    exit;
}
