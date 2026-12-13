<?php
// E-Mail-Einmalcode (Anmeldung mit E-Mail-2FA, Einrichtung von E-Mail-2FA,
// Aenderung der Anmeldeadresse). Aus ui/login.php herausgeloest
// (Serveroptimierung M35): settings.php lud login.php nur dafuer.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/MailConfig.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Ui/MailLayout.php';

final class Mailcode
{
    // Der E-Mail-Einmalcode braucht einen kurzlebigen Ablageplatz. Eine eigene
    // Tabelle waere fuer diesen Task Schema-Aenderung gewesen - fm_meta ist
    // bereits als generischer Schluessel/Wert-Speicher da (siehe
    // FM\Metrics fuer den Praezedenzfall) und passt genau. Schluessel ist der
    // Hash der Sitzungs-ID, nicht die ID selbst - dasselbe Prinzip wie bei
    // fm_psession: wer die Tabelle liest, kommt nicht an den Klartext.
    //
    // fm_meta.k ist VARCHAR(64) (siehe schema/081_grundlage.sql) - ein sha256-Hash
    // allein wuerde die Spalte exakt ausfuellen, ein Praefix davor braeuchte
    // mehr Platz als da ist. Deshalb ein kurzes Kuerzel ("mek:" - mail-einmal-
    // code) plus ein auf 60 Zeichen gekuerzter Hash, macht zusammen 64. Der
    // Praefix bleibt fuer Aufraeumarbeiten (LIKE 'mek:%') erkennbar.
    public static function key(string $sid): string
    {
        return 'mek:' . substr(hash('sha256', $sid), 0, 60);
    }

    // $sender ist austauschbar (Vorgabe: FM\Mailer::send()) - fuer einen Test,
    // der belegen will, WELCHE Konfiguration tatsaechlich benutzt wurde, ohne
    // einen echten Mailversand vorauszusetzen. Gleiches Muster wie $prober in
    // settings.php (settings_mail_probe()).
    public static function senden(PDO $pdo, array $cfg, array $user, string $sid, int $now, ?callable $sender = null): void
    {
        if (empty($user)) {
            return;
        }
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        // Nutzerwunsch 2026-09-06: die Zieladresse ist IMMER die Anmeldeadresse,
        // kein frei eingegebenes mfa_mail mehr (settings_email_mfa_bestaetigen()
        // schreibt dort seither NULL) - ein bestehendes altes mfa_mail aus der
        // Zeit davor wird hier bewusst ignoriert.
        $ziel = (string)$user['email'];

        $wert = json_encode(array(
            'hash'     => hash('sha256', $code),
            // Zehn Minuten gueltig, hoechstens drei Versuche (Spec 7.0.1).
            'exp'      => $now + 600,
            'versuche' => 0,
            // Nutzerwunsch 2026-09-06 (Nachtrag): die tatsaechliche Zieladresse
            // steht mit im Datensatz, damit settings_eigenes_konto_email_
            // aendern_bestaetigen() sie ueber self::ziel() auslesen
            // kann, OHNE sich auf ein vom Client mitgeschicktes Feld verlassen
            // zu muessen (das koennte auf eine andere, nie bestaetigte Adresse
            // zeigen). Fuer die uebrigen Aufrufer (Login-2FA, E-Mail-2FA-
            // Einrichtung) ist das Feld reine Beigabe, ungenutzt.
            'ziel'     => $ziel,
        ));
        $key = self::key($sid);
        Meta::set($pdo, $key, (string)$wert);

        // Dieselbe Aufloesung wie die Versandprobe in den Einstellungen
        // (MailConfig::effective() - siehe dortigen Klassenkommentar): eine
        // Probe, die einen anderen Weg testet als der, den der echte
        // Codeversand hier benutzt, waere kein Nachweis (Reviewbefund 1).
        $effektiv = MailConfig::effective($pdo, $cfg);
        $versand  = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
        $baseUrl  = isset($cfg['base_url']) ? (string)$cfg['base_url'] : '';
        $partner  = MailConfig::partnerName($pdo);
        // In der Sprache des Empfaengers (Profil), sonst der Anfrage.
        Lang::mitSprache(Lang::fuerAdresse($pdo, $ziel, Lang::aktuell()),
            function () use ($versand, $effektiv, $ziel, $code, $baseUrl, $partner) {
                $html = Ui\MailLayout::render(
                    Lang::t('login.mail.anmeldecode_titel'),
                    Ui\MailLayout::code($code) . '<p style="margin:18px 0 0;">' . Ui\MailLayout::esc(Lang::t('login.mail.zehn_minuten_gueltig')) . '</p>',
                    $baseUrl,
                    $partner
                );
                call_user_func(
                    $versand,
                    $effektiv,
                    $ziel,
                    Lang::t('login.mail.anmeldecode_betreff'),
                    Lang::t('login.mail.anmeldecode_zeile', $code) . "\n\n" . Lang::t('login.mail.zehn_minuten_gueltig_klartext'),
                    $html
                );
            });
    }

    public static function pruefen(PDO $pdo, string $sid, string $eingabe, int $now): bool
    {
        if (preg_match('/\A[0-9]{6}\z/', $eingabe) !== 1) {
            return false;
        }
        $key = self::key($sid);
        $row = Meta::get($pdo, $key);
        if ($row === null) {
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
            Meta::loeschen($pdo, $key);
            return true;
        }
        $daten['versuche'] = (int)$daten['versuche'] + 1;
        $pdo->prepare('UPDATE fm_meta SET v = ? WHERE k = ?')->execute(array(json_encode($daten), $key));
        return false;
    }

    /**
     * Liest die Zieladresse eines noch offenen Codes zurueck (Nutzerwunsch
     * 2026-09-06, Nachtrag: E-Mail-Aenderung bei aktivem E-Mail-2FA) - rein
     * lesend, loescht nichts. MUSS vor self::pruefen() aufgerufen
     * werden, wenn das Ergebnis noch gebraucht wird: die Pruefung loescht den
     * Datensatz bei einem richtigen Code sofort.
     */
    public static function ziel(PDO $pdo, string $sid): string
    {
        $key = self::key($sid);
        $row = Meta::get($pdo, $key);
        if ($row === null) {
            return '';
        }
        $daten = json_decode((string)$row, true);
        return (is_array($daten) && isset($daten['ziel'])) ? (string)$daten['ziel'] : '';
    }
}
