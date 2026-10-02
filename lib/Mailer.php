<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use Throwable;

require_once __DIR__ . '/Ui/MailLayout.php';

final class Mailer
{

    const SMTP_TIMEOUT_S = 10;

    public static function send(array $cfg, string $an, string $betreff, string $text, string $html = ''): array
    {
        try {
            $weg     = isset($cfg['weg']) ? (string)$cfg['weg'] : '';
            $hatSmtp = isset($cfg['smtp']) && is_array($cfg['smtp']) && count($cfg['smtp']) > 0;

            if ($html !== '') {
                $smtp = ($weg === 'smtp' || ($weg !== 'sendmail' && $hatSmtp))
                    ? (is_array($cfg['smtp'] ?? null) ? $cfg['smtp'] : array())
                    : null;
                return self::sendHtml($cfg, $smtp, $an, $betreff, $text, $html);
            }

            if ($weg === 'sendmail') {
                return self::sendPhpMail($cfg, $an, $betreff, $text);
            }
            if ($weg === 'smtp') {
                return self::sendSmtp(is_array($cfg['smtp'] ?? null) ? $cfg['smtp'] : array(), $an, $betreff, $text);
            }

            if ($hatSmtp) {
                return self::sendSmtp($cfg['smtp'], $an, $betreff, $text);
            }
            return self::sendPhpMail($cfg, $an, $betreff, $text);
        } catch (Throwable $e) {
            return array('ok' => false, 'error' => 'unerwarteter Fehler: ' . $e->getMessage());
        }
    }

    public static function probe(array $cfg, string $an, string $code = '', string $baseUrl = '', string $partnerName = ''): array
    {
        $t = self::probeTexte($code);
        $html = '';
        if ($baseUrl !== '') {
            $inhalt = ($code !== '')
                ? '<p style="margin:0 0 18px;">' . \FM\Ui\MailLayout::esc($t['vor_code']) . '</p>'
                    . \FM\Ui\MailLayout::code($code)
                    . '<p style="margin:18px 0 0;">' . \FM\Ui\MailLayout::esc($t['nach_code']) . '</p>'
                : '<p style="margin:0;">' . \FM\Ui\MailLayout::esc($t['text']) . '</p>';
            $html = \FM\Ui\MailLayout::render($t['ueberschrift'], $inhalt, $baseUrl, $partnerName);
        }
        return self::send($cfg, $an, $t['betreff'], $t['text'], $html);
    }

    public static function probeTexte(string $code): array
    {
        require_once __DIR__ . '/Lang.php';
        if ($code !== '') {
            return array(
                'betreff' => Lang::t('mail.probe.betreff'),
                'ueberschrift' => Lang::t('mail.probe.code_titel'),
                'text' => Lang::t('mail.probe.vor_code') . ' ' . $code . "\n\n" . Lang::t('mail.probe.nach_code'),
                'vor_code' => Lang::t('mail.probe.vor_code'),
                'nach_code' => Lang::t('mail.probe.nach_code'),
            );
        }
        return array(
            'betreff' => Lang::t('mail.probe.betreff'),
            'ueberschrift' => Lang::t('mail.probe.titel'),
            'text' => Lang::t('mail.probe.text'),
            'vor_code' => '', 'nach_code' => '',
        );
    }

    private static function sendPhpMail(array $cfg, string $an, string $betreff, string $text): array
    {
        if ($an === '' || filter_var($an, FILTER_VALIDATE_EMAIL) === false) {
            return array('ok' => false, 'error' => 'ungueltige Empfangsadresse');
        }
        $from = (isset($cfg['from']) && is_string($cfg['from']) && $cfg['from'] !== '')
            ? $cfg['from'] : 'noreply@localhost';
        $headers = 'From: ' . $from . "\r\nContent-Type: text/plain; charset=UTF-8";

        if (preg_match('/[\x80-\xff]/', $betreff) === 1 && function_exists('mb_encode_mimeheader')) {
            $betreff = mb_encode_mimeheader($betreff, 'UTF-8', 'B', "\r\n");
        }

        error_clear_last();
        $ok = @mail($an, $betreff, $text, $headers);
        if ($ok) {
            return array('ok' => true, 'error' => '');
        }
        $err = error_get_last();
        $msg = ($err !== null && isset($err['message']) && $err['message'] !== '')
            ? $err['message'] : 'mail() lieferte false';
        return array('ok' => false, 'error' => $msg);
    }

    public static function smtpSecure(string $wert): string
    {
        switch ($wert) {
            case 'keine':
                return '';
            case 'ssl':
                return 'ssl';
            case 'starttls':
                return 'tls';
            default:
                return 'tls';
        }
    }

    public static function smtpOptions(): array
    {
        return array();
    }

    private static function sendSmtp(array $smtp, string $an, string $betreff, string $text): array
    {
        $host = isset($smtp['host']) ? (string)$smtp['host'] : '';
        $port = isset($smtp['port']) && is_numeric($smtp['port']) ? (int)$smtp['port'] : 25;
        $from = (isset($smtp['from']) && is_string($smtp['from']) && $smtp['from'] !== '')
            ? $smtp['from'] : 'noreply@localhost';
        $user = isset($smtp['user']) ? (string)$smtp['user'] : '';
        $pass = isset($smtp['pass']) ? (string)$smtp['pass'] : '';
        $vers = isset($smtp['verschluesselung']) ? (string)$smtp['verschluesselung'] : '';

        if ($host === '' || $an === '' || filter_var($an, FILTER_VALIDATE_EMAIL) === false) {
            return array('ok' => false, 'error' => 'smtp-konfiguration oder empfaenger ungueltig');
        }

        $vendor = __DIR__ . '/Vendor.php';
        if (!is_file($vendor)) {
            return array('ok' => false, 'error' => 'PHPMailer nicht mitgeliefert (vendor/ fehlt)');
        }
        require_once $vendor;

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Timeout = self::SMTP_TIMEOUT_S;
        $mail->Host        = $host;
        $mail->Port        = $port;
        $mail->CharSet     = 'UTF-8';
        $mail->SMTPSecure  = self::smtpSecure($vers);
        $mail->SMTPOptions = self::smtpOptions();

        if ($user !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = $user;
            $mail->Password = $pass;
        }
        $mail->setFrom($from);
        $mail->addAddress($an);
        $mail->Subject = $betreff;
        $mail->Body    = $text;
        $mail->send();

        return array('ok' => true, 'error' => '');
    }

    private static function sendHtml(
        array $cfg,
        ?array $smtp,
        string $an,
        string $betreff,
        string $text,
        string $html
    ): array {
        if ($an === '' || filter_var($an, FILTER_VALIDATE_EMAIL) === false) {
            return array('ok' => false, 'error' => 'ungueltige Empfangsadresse');
        }
        if ($smtp !== null && (!isset($smtp['host']) || (string)$smtp['host'] === '')) {
            return array('ok' => false, 'error' => 'smtp-konfiguration oder empfaenger ungueltig');
        }

        $vendor = __DIR__ . '/Vendor.php';
        if (!is_file($vendor)) {
            return array('ok' => false, 'error' => 'PHPMailer nicht mitgeliefert (vendor/ fehlt)');
        }
        require_once $vendor;

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        if ($smtp !== null) {
            $mail->isSMTP();
            $mail->Timeout     = self::SMTP_TIMEOUT_S;
            $mail->Host        = (string)$smtp['host'];
            $mail->Port        = isset($smtp['port']) && is_numeric($smtp['port']) ? (int)$smtp['port'] : 25;
            $mail->SMTPSecure  = self::smtpSecure(isset($smtp['verschluesselung']) ? (string)$smtp['verschluesselung'] : '');
            $mail->SMTPOptions = self::smtpOptions();
            $user = isset($smtp['user']) ? (string)$smtp['user'] : '';
            if ($user !== '') {
                $mail->SMTPAuth = true;
                $mail->Username = $user;
                $mail->Password = isset($smtp['pass']) ? (string)$smtp['pass'] : '';
            }
            $from = (isset($smtp['from']) && is_string($smtp['from']) && $smtp['from'] !== '')
                ? $smtp['from'] : 'noreply@localhost';
        } else {
            $mail->isMail();
            $from = (isset($cfg['from']) && is_string($cfg['from']) && $cfg['from'] !== '')
                ? $cfg['from'] : 'noreply@localhost';
        }

        $mail->CharSet = 'UTF-8';
        $mail->setFrom($from);
        $mail->addAddress($an);
        $mail->Subject = $betreff;
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = $text;

        $logo = __DIR__ . '/../icons/icon-email.png';
        if (is_file($logo)) {
            $mail->addEmbeddedImage($logo, \FM\Ui\MailLayout::LOGO_CID);
        }

        $mail->send();

        return array('ok' => true, 'error' => '');
    }
}
