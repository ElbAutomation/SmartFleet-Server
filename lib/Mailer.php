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

    const SMTP_FRIST_S = 20;

    const DIAGNOSE_S = 4;

    private static $fristS = self::SMTP_FRIST_S;
    private static $diagnoseS = self::DIAGNOSE_S;

    private static $sitzung = null;

    public static function setzeFristen(?float $frist = null, ?float $diagnose = null): void
    {
        self::$fristS = $frist !== null ? $frist : self::SMTP_FRIST_S;
        self::$diagnoseS = $diagnose !== null ? $diagnose : self::DIAGNOSE_S;
    }

    public static function send(array $cfg, string $an, string $betreff, string $text, string $html = ''): array
    {
        self::$sitzung = null;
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
            if (self::$sitzung !== null) {
                try {
                    $r = self::smtpFehler($e, self::$sitzung);
                    if ($r !== null) {
                        return $r;
                    }
                } catch (Throwable $e2) {

                }
            }
            return array('ok' => false, 'error' => 'unerwarteter Fehler: ' . $e->getMessage());
        } finally {
            self::$sitzung = null;
        }
    }

    private static function fristEinrichten($mail, string $host, int $port, string $vers): void
    {
        $bis = microtime(true) + self::$fristS;
        $smtp = new class($bis) extends \PHPMailer\PHPMailer\SMTP {

            public $bis;

            public $antwort = false;

            public $abgelaufen = false;

            public function __construct(float $bis)
            {
                $this->bis = $bis;
            }

            protected function get_lines()
            {
                $rest = $this->bis - microtime(true);
                if ($rest <= 0) {
                    $this->abgelaufen = true;
                    return '';
                }
                $this->Timelimit = max(1, (int)ceil($rest));
                $this->Timeout = $this->Timelimit;
                $zeilen = parent::get_lines();
                if ($zeilen !== '') {
                    $this->antwort = true;
                } elseif (microtime(true) >= $this->bis) {
                    $this->abgelaufen = true;
                }
                return $zeilen;
            }
        };
        $mail->setSMTPInstance($smtp);

        $mail->Timeout = max(1, (int)ceil(min((float)self::SMTP_TIMEOUT_S, self::$fristS)));
        self::$sitzung = array('mail' => $mail, 'smtp' => $smtp, 'host' => $host, 'port' => $port, 'vers' => $vers);
    }

    private static function smtpFehler(Throwable $e, array $s): ?array
    {
        $msg = $e->getMessage();
        $grund = null;
        $tr = $s['mail']->getTranslations();
        if (isset($tr['authenticate']) && strpos($msg, (string)$tr['authenticate']) === 0) {
            $grund = 'anmeldung';
        } elseif ($s['smtp']->abgelaufen && $s['smtp']->antwort) {
            $grund = 'zeit';
        } else {
            $grund = self::diagnose($s['host'], $s['port'], $s['vers'], $s['smtp']->abgelaufen, $msg);
        }
        if ($grund === null) {
            return null;
        }
        require_once __DIR__ . '/Lang.php';

        $args = array($s['host'], $s['port']);
        if ($grund === 'zeit') {
            $args = array($s['host'], (int)ceil(self::$fristS));
        } elseif ($grund === 'ssl_noetig' || $grund === 'starttls_noetig') {
            $args = array($s['port']);
        }
        return array('ok' => false, 'error' => Lang::t('mail.fehler.' . $grund, ...$args), 'grund' => $grund);
    }

    private static function diagnose(string $host, int $port, string $vers, bool $abgelaufen, string $msg): ?string
    {
        $bis = microtime(true) + self::$diagnoseS;
        $rest = function (float $hoechstens) use ($bis): float {
            return max(0.2, min($hoechstens, $bis - microtime(true)));
        };

        $ip = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (!$ip && gethostbynamel($host) === false) {
            $v6 = function_exists('dns_get_record') ? @dns_get_record($host, DNS_AAAA) : false;
            if (!is_array($v6) || count($v6) === 0) {
                return 'host_unbekannt';
            }
        }

        $ziel = (strpos($host, ':') !== false ? '[' . $host . ']' : $host) . ':' . $port;
        $errno = 0;
        $errstr = '';
        $f = @stream_socket_client('tcp://' . $ziel, $errno, $errstr, $rest(2.0));
        if ($f === false) {
            return ($errno === 111 || stripos($errstr, 'refused') !== false) ? 'port_zu' : 'host_stumm';
        }
        $gruss = self::zeileLesen($f, $rest(1.5));
        if ($gruss !== '' && substr($gruss, 0, 3) === '220') {
            @fwrite($f, "EHLO smartfleet.invalid\r\n");
            $ehlo = self::zeileLesen($f, $rest(1.5));
            @fclose($f);
            if (substr($ehlo, 0, 3) !== '250') {
                return 'kein_mailserver';
            }
            if ($vers === 'ssl') {
                return 'starttls_noetig';
            }

            return preg_match('/STARTTLS|crypto|SSL|TLS|certificate/i', $msg) ? 'tls' : null;
        }
        @fclose($f);
        if ($gruss !== '') {
            return 'kein_mailserver';
        }

        $ctx = stream_context_create(array('ssl' => array(
            'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host,
        )));
        $s = @stream_socket_client('ssl://' . $ziel, $errno, $errstr, $rest(1.5), STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false) {
            return 'kein_mailserver';
        }
        $sslGruss = self::zeileLesen($s, $rest(1.5));
        @fclose($s);
        if (substr($sslGruss, 0, 3) !== '220') {
            return 'kein_mailserver';
        }
        if ($vers !== 'ssl') {
            return 'ssl_noetig';
        }

        return $abgelaufen ? null : 'tls';
    }

    private static function zeileLesen($f, float $sekunden): string
    {
        $ganz = (int)floor($sekunden);
        stream_set_timeout($f, $ganz, (int)(($sekunden - $ganz) * 1000000));
        $z = @fgets($f, 1024);
        return is_string($z) ? $z : '';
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
        self::fristEinrichten($mail, $host, $port, $vers);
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
            $mail->Host        = (string)$smtp['host'];
            $mail->Port        = isset($smtp['port']) && is_numeric($smtp['port']) ? (int)$smtp['port'] : 25;
            $mail->SMTPSecure  = self::smtpSecure(isset($smtp['verschluesselung']) ? (string)$smtp['verschluesselung'] : '');
            self::fristEinrichten($mail, $mail->Host, $mail->Port,
                isset($smtp['verschluesselung']) ? (string)$smtp['verschluesselung'] : '');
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
