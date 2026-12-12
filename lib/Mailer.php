<?php
// E-Mail-Versand fuer die Partner-UI (Alarm-Mails, E-Mail als zweiter
// Faktor, Versandprobe in den Einstellungen - Spec 7.0.1/7.2).
//
// mail() ist der normale Weg: kein Zusatzmodul, funktioniert bei jedem
// Hoster mit eingerichtetem Mailversand und auf einem LoxBerry mit
// konfiguriertem SMTP-Relay. Der SMTP-Weg bedient PHPMailer (mitgeliefert,
// siehe vendor/VERSIONEN.md) - seit Task 12 ist der Mailversand
// Installationsvoraussetzung (Ersteinrichtung in login.php), er muss also
// bei JEDEM Hoster funktionieren, nicht nur bei denen, deren Server zu
// einem selbstgebauten Minimal-Klienten passt.
//
// DIES IST DIE EINZIGE STELLE IM PROJEKT, DIE PHPMailer ERWAEHNEN DARF -
// dieselbe Regel wie bei Totp::qrSvg() fuer BaconQrCode. Wer die Bibliothek
// ersetzen muss, aendert genau diese eine Datei; die vier anderen Aufrufer
// (MailConfig, Notzugang, login.php, settings.php - siehe Task-12-Brief)
// kennen nur send()/probe() und deren Rueckgabeform.
//
// Der bis Task 12 selbstgebaute SMTP-Klient (fsockopen(), rund 90 Zeilen)
// hatte drei Luecken: kein TLS, kein MIME-kodierter Betreff, nur AUTH LOGIN.
// PHPMailer schliesst alle drei, ohne dass diese Klasse sie selbst pflegen
// muesste.
//
// WICHTIG: send() darf NICHT sterben, egal wie kaputt Konfiguration,
// Netzwerk oder Empfaenger sind - ein Alarm-Versand, der eine Ausnahme
// wirft, darf den aufrufenden Code (Poll, Job, Anmeldevorgang) nicht mit
// sich reissen. PHPMailer WIRFT (PHPMailer\PHPMailer\Exception, im
// Konstruktor mit $exceptions=true ausdruecklich eingeschaltet - nur so
// laesst sich ein Fehlschlag ueberhaupt zuverlaessig erkennen). Deshalb
// steht der GESAMTE Versandpfad in send() in einem try/catch, das nichts
// weiterwirft, sondern immer eine Antwort der Form
// ['ok'=>bool,'error'=>string] liefert. sendSmtp() selbst faengt bewusst
// NICHTS - die Zusicherung wird an GENAU DIESER EINEN Stelle erfuellt.
//
// Gemessen am 2026-08-27 auf der Testmaschine: sendmail ist dort ein
// Symlink auf msmtp, dessen Konfiguration leer ist - mail() liefert dort
// false mit der Meldung "account default not found". Das ist der Zustand
// einer Maschine, auf der niemand den Versand eingerichtet hat, kein
// Merkmal der Plattform: bei einem Hoster und auf einem eingerichteten
// LoxBerry funktioniert es.
declare(strict_types=1);

namespace FM;

use Throwable;

// Kein Autoloader im Projekt - fuer die HTML-Vorlage (LOGO_CID) unten
// selbst geladen, statt es jedem Aufrufer von send() aufzuerlegen.
require_once __DIR__ . '/Ui/MailLayout.php';

final class Mailer
{
    /**
     * SMTP-Timeout (Sekunden) statt der PHPMailer-Vorgabe von 300 s. Der
     * Alarmversand laeuft im Poll eines Standorts; ein haengender
     * Mailserver darf dort nicht die ganze Zeitscheibe fressen.
     */
    const SMTP_TIMEOUT_S = 10;

    /**
     * Gesamtfrist (Sekunden) fuer einen SMTP-Versand, vom Verbindungsaufbau
     * bis zum QUIT. SMTP_TIMEOUT_S allein reichte nicht: PHPMailer wartet
     * danach mit SMTP::$Timelimit (Vorgabe 300 s) auf JEDE einzelne
     * Serverantwort. Gemessen 2026-11-03: Port 465 mit STARTTLS 300 s, ein
     * Port, der den SMTP-Gruss schickt und dann schweigt, ueber 900 s. Und
     * max_execution_time hilft nicht - unter Linux zaehlt es nur Rechenzeit,
     * nicht das Warten auf das Netz. Wert vom Nutzer festgelegt: erst 10 s,
     * dann zur Sicherheit 20 s (ein richtig eingetragener Server brauchte
     * 0,7 s, ein langsamer soll trotzdem durchkommen).
     */
    const SMTP_FRIST_S = 20;

    /**
     * Hoechstdauer (Sekunden) der Nachpruefung nach einem gescheiterten
     * Versand (diagnose()): Name aufloesen, Port erreichen, Gruss lesen,
     * SSL-Probe. Laeuft NACH der Frist, damit ein langsamer Server nicht
     * auch noch um die Ursache betrogen wird.
     */
    const DIAGNOSE_S = 4;

    /** Nur fuer Tests verkuerzbar (setzeFristen()); sonst die Konstanten. */
    private static $fristS = self::SMTP_FRIST_S;
    private static $diagnoseS = self::DIAGNOSE_S;

    /**
     * Laufender SMTP-Versand fuer die Fehlerauswertung in send():
     * array('mail', 'smtp', 'host', 'port', 'vers') oder null.
     */
    private static $sitzung = null;

    /** Fristen fuer Tests verkuerzen; ohne Argumente zurueck auf die Konstanten. */
    public static function setzeFristen(?float $frist = null, ?float $diagnose = null): void
    {
        self::$fristS = $frist !== null ? $frist : self::SMTP_FRIST_S;
        self::$diagnoseS = $diagnose !== null ? $diagnose : self::DIAGNOSE_S;
    }

    /**
     * Verschickt eine Mail. Nutzt mail(), sofern $cfg['weg'] === 'sendmail'
     * ist ODER $cfg['weg'] fehlt UND $cfg['smtp'] leer ist; sonst den
     * SMTP-Weg ueber PHPMailer.
     *
     * $cfg['weg'] ('sendmail'|'smtp'): die AUSDRUECKLICHE Wahl aus der
     * Ersteinrichtung (Task-12-Brief) - sie entscheidet, NICHT der Inhalt
     * der Felder. 'sendmail' nimmt IMMER den mail()-Weg, selbst wenn
     * zufaellig noch SMTP-Daten in $cfg['smtp'] stehen (PHPMailer wird dann
     * gar nicht geladen, es sei denn $html ist gesetzt - siehe unten).
     * Fehlt 'weg' (aeltere Aufrufer, siehe MailConfig::toMailerCfg()),
     * entscheidet wie bisher, ob $cfg['smtp'] ueberhaupt gefuellt ist.
     *
     * $cfg (mail()-Weg):
     *   'from'      Absenderadresse, Vorgabe 'noreply@localhost'
     *
     * $cfg['smtp'] (PHPMailer-Weg):
     *   'host', 'port' (Vorgabe 25), 'user', 'pass', 'from',
     *   'verschluesselung' ('keine'|'starttls'|'ssl', siehe smtpSecure())
     *
     * $html (Nutzerwunsch 2026-09-05, HTML-Vorlage fuer alle vier
     * Versandstellen): bleibt er leer, aendert sich am bisherigen Verhalten
     * NICHTS - genau die alten Pfade (sendPhpMail()/sendSmtp()), unveraendert
     * von den bestehenden Tests geprueft. Ist er gesetzt, geht JEDE Mail -
     * auch 'sendmail' - ueber PHPMailer: nur so laesst sich das eingebettete
     * Logo (server/icons/icon-email.png, cid siehe FM\Ui\MailLayout::LOGO_CID)
     * MIME-sauber anhaengen, ohne multipart/related von Hand nachzubauen.
     * $text bleibt der Klartext-Alternativteil (AltBody) fuer Clients ohne
     * HTML-Darstellung.
     *
     * Auf einem LoxBerry fuehrt der Core in config/system/mail.json das
     * Feld SMTP.ISCONFIGURED - dort liesse sich ablesen, ob der Versand
     * eingerichtet ist, statt es durch einen Versuch zu erraten. Das gehoert
     * zu den Einstellungen (Task 10), nicht hierher.
     *
     * Scheitert ein SMTP-Versand, nennt 'error' die Ursache in der aktuellen
     * Sprache (Lang, Schluessel mail.fehler.*) und 'grund' ihren Code - siehe
     * smtpFehler(). Ohne erkannte Ursache bleibt es beim Text von PHPMailer.
     *
     * @return array ['ok'=>bool,'error'=>string(,'grund'=>string)]
     */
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
            // Keine ausdrueckliche Wahl (aeltere Konfiguration): wie bisher
            // ueber die Fuellung von $cfg['smtp'] entscheiden.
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
                    // Die Auswertung darf den Versandfehler nicht ersetzen.
                }
            }
            return array('ok' => false, 'error' => 'unerwarteter Fehler: ' . $e->getMessage());
        } finally {
            self::$sitzung = null;
        }
    }

    /**
     * Haengt die Gesamtfrist an einen PHPMailer im SMTP-Modus und merkt sich
     * den Versand fuer smtpFehler(). Die Frist sitzt in get_lines(), der
     * einzigen Stelle, an der PHPMailer auf den Server wartet: Jeder Aufruf
     * bekommt nur noch die Restzeit, nach Ablauf kehrt er sofort leer
     * zurueck - dann scheitert PHPMailer an der fehlenden Antwort, wie an
     * einem stummen Server, nur eben nach 20 Sekunden insgesamt statt 300 je Antwort.
     *
     * Anonyme Unterklasse statt eigener Datei: Nur diese Datei darf
     * PHPMailer kennen (Dateikopf), und eine benannte Klasse, die von
     * PHPMailer\SMTP erbt, liesse sich nicht laden, wenn vendor/ fehlt.
     *
     * @param \PHPMailer\PHPMailer\PHPMailer $mail
     */
    private static function fristEinrichten($mail, string $host, int $port, string $vers): void
    {
        $bis = microtime(true) + self::$fristS;
        $smtp = new class($bis) extends \PHPMailer\PHPMailer\SMTP {
            /** @var float */
            public $bis;
            /** Ob der Server ueberhaupt eine Zeile geschickt hat (Gruss). */
            public $antwort = false;
            /** Ob die Frist abgelaufen ist, waehrend auf den Server gewartet wurde. */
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
        // Verbindungsaufbau samt SSL-Handschlag: zaehlt schon zur Frist.
        $mail->Timeout = max(1, (int)ceil(min((float)self::SMTP_TIMEOUT_S, self::$fristS)));
        self::$sitzung = array('mail' => $mail, 'smtp' => $smtp, 'host' => $host, 'port' => $port, 'vers' => $vers);
    }

    /**
     * Uebersetzt einen gescheiterten SMTP-Versand in eine Ursache mit Code
     * ('grund') und Text ('error', Lang mail.fehler.<grund>). null, wenn
     * sich keine Ursache feststellen laesst - dann bleibt es beim Text von
     * PHPMailer.
     *
     * Reihenfolge: abgelehnte Anmeldung (PHPMailers eigener Text), dann die
     * abgelaufene Frist mitten im Gespraech (der Server hatte schon
     * geantwortet), sonst die Nachpruefung in diagnose().
     */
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
        // Platzhalter der Reihe nach (vsprintf, ueberzaehlige werden
        // ignoriert): die meisten Texte nennen Host und Port, die beiden
        // Verschluesselungs-Texte nur den Port, 'zeit' Host und Frist.
        $args = array($s['host'], $s['port']);
        if ($grund === 'zeit') {
            $args = array($s['host'], (int)ceil(self::$fristS));
        } elseif ($grund === 'ssl_noetig' || $grund === 'starttls_noetig') {
            $args = array($s['port']);
        }
        return array('ok' => false, 'error' => Lang::t('mail.fehler.' . $grund, ...$args), 'grund' => $grund);
    }

    /**
     * Nachpruefung nach einem gescheiterten Versand, hoechstens
     * DIAGNOSE_S Sekunden. Liefert den Code der Ursache oder null.
     *
     *   host_unbekannt   Name laesst sich nicht aufloesen
     *   port_zu          Verbindung abgelehnt
     *   host_stumm       keine Verbindung in der Zeit (Host oder Firewall)
     *   starttls_noetig  Klartext-SMTP auf dem Port, aber SSL gewaehlt
     *   ssl_noetig       Port spricht SSL mit SMTP-Gruss, aber kein SSL gewaehlt
     *   tls              Klartext-SMTP da, Verschluesselung scheitert;
     *                    oder SSL nur ohne Zertifikatspruefung moeglich
     *   kein_mailserver  Port antwortet, aber nicht wie ein Mailserver
     *
     * $abgelaufen: PHPMailer kam durch, wartete aber vergeblich auf den
     * Gruss - der Port gehoert dann zu einem anderen Dienst.
     */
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
            // Klartext-SMTP ist da und trotzdem gescheitert: Nur eine
            // Verschluesselungs-Meldung ist sicher der TLS-Schritt; etwa ein
            // abgewiesener Empfaenger bleibt bei PHPMailers Text.
            return preg_match('/STARTTLS|crypto|SSL|TLS|certificate/i', $msg) ? 'tls' : null;
        }
        @fclose($f);
        if ($gruss !== '') {
            return 'kein_mailserver';
        }

        // Port schweigt im Klartext: spricht er SSL?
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
        // SSL gewaehlt, SMTP ueber SSL antwortet - aber nur ohne Pruefung des
        // Zertifikats. Wartete PHPMailer dagegen vergeblich auf den Gruss,
        // waere es ein anderer Fehler; dann lieber PHPMailers Text.
        return $abgelaufen ? null : 'tls';
    }

    /** Eine Zeile mit Frist lesen; '' bei Stille, Fehler oder geschlossener Verbindung. */
    private static function zeileLesen($f, float $sekunden): string
    {
        $ganz = (int)floor($sekunden);
        stream_set_timeout($f, $ganz, (int)(($sekunden - $ganz) * 1000000));
        $z = @fgets($f, 1024);
        return is_string($z) ? $z : '';
    }

    /**
     * Dieselbe Form wie send(), fuer die Versandprobe in der Ersteinrichtung
     * und in den Einstellungen - eine feste Testmail statt eines Textes vom
     * Aufrufer.
     *
     * $code (optional): traegt die Probe einen Bestaetigungscode (Task-12-
     * Nachtrag, Ersteinrichtung), steht er in der Mail - ein GLUECKENDER
     * Versand allein beweist nicht, dass admin_mail stimmt, eine vertippte
     * Adresse kann trotzdem als zustellbar gelten. Ohne Code (settings.php,
     * die spaetere "Versand testen"-Schaltflaeche) bleibt der bisherige,
     * neutrale Text - dort ist der Versandweg schon erprobt, es geht nur
     * noch um einen Funktionstest.
     *
     * $baseUrl/$partnerName (Nutzerwunsch 2026-09-05): bleibt $baseUrl leer
     * (die beiden bestehenden Testfaelle in t_43_audit.php rufen probe() ohne
     * die beiden Parameter auf), geht die Mail wie bisher als Klartext raus -
     * ein Aufrufer ohne Kenntnis von base_url/Partnername (z.B. ein Test)
     * bekommt kein halb ausgefuelltes HTML-Geruest.
     *
     * @return array ['ok'=>bool,'error'=>string]
     */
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

    /**
     * Texte der Testmail in der aktuellen Sprache (Lang). Der Aufrufer
     * waehlt die Sprache des Empfaengers mit Lang::mitSprache().
     *
     * @return array{betreff:string, ueberschrift:string, text:string, vor_code:string, nach_code:string}
     */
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

        // RFC 2047: Header muessen ASCII sein. Auf dem SMTP-Weg erledigt das
        // PHPMailer ueber CharSet - der mail()-Weg geht daran vorbei, und genau
        // hier faellt es auf, sobald ein Betreff einen Umlaut traegt. Heute sind
        // alle Betreffs ASCII; die Alarm-Mails aus Subsystem 5/6 werden
        // Standortnamen tragen, und die haben welche.
        //
        // Die Kodierung wird ausdruecklich mit UTF-8 aufgerufen - ohne die
        // Angabe richtet sich mb_encode_mimeheader() nach
        // mbstring.internal_encoding, das beim Hoster anders stehen kann.
        // Fehlt mbstring wider Erwarten (die Spec verlangt es), bleibt der
        // Betreff wie er ist: ein falsch dargestellter Betreff ist besser als
        // gar keine Mail.
        if (preg_match('/[\x80-\xff]/', $betreff) === 1 && function_exists('mb_encode_mimeheader')) {
            $betreff = mb_encode_mimeheader($betreff, 'UTF-8', 'B', "\r\n");
        }

        // error_get_last() statt einer Ausnahme: mail() wirft bei einem
        // Fehlschlag nur eine Warnung (@ unterdrueckt sie in der Ausgabe,
        // error_get_last() liest die Begruendung trotzdem).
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

    /**
     * Bildet das Verschluesselungsfeld aus der Einrichtung ('keine'|
     * 'starttls'|'ssl') auf den Wert ab, den PHPMailer::SMTPSecure erwartet
     * - 'tls' fuer STARTTLS (PHPMailer::ENCRYPTION_STARTTLS), 'ssl' fuer
     * implizites TLS (PHPMailer::ENCRYPTION_SMTPS), '' fuer keine. Ein
     * unbekannter oder fehlender Wert faellt auf 'starttls' zurueck, NICHT
     * auf 'keine' - ein stiller Klartextversand waere die schlechtere
     * Ausfallseite (Task-12-Brief).
     *
     * Eigene, oeffentliche Funktion mit reinen String-Werten (kein Bezug auf
     * die PHPMailer-Klasse selbst), damit ein Test diese Abbildung pruefen
     * kann, ohne PHPMailer zu laden.
     */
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

    /**
     * Die SMTPOptions, die sendSmtp() an PHPMailer weiterreicht - bewusst
     * LEER, NICHT mit abgeschaltetem verify_peer. Das Abschalten ist der
     * uebliche Forenratschlag bei einem Zertifikatsproblem und macht die
     * Verschluesselung wertlos; wer ein selbstsigniertes Zertifikat hat,
     * muss das ausdruecklich anders loesen (config.php), nicht ueber eine
     * stillschweigend abgeschaltete Pruefung.
     *
     * Eigene Funktion, damit ein Test diese Zusicherung pruefen kann, ohne
     * PHPMailer selbst zu laden oder einen echten Versand auszuloesen.
     */
    public static function smtpOptions(): array
    {
        return array();
    }

    /**
     * SMTP-Weg ueber PHPMailer. Wirft ABSICHTLICH weiter, was PHPMailer
     * wirft (PHPMailer\PHPMailer\Exception) - gefangen wird ausschliesslich
     * im AEUSSEREN try/catch von send() (Klassenkommentar).
     */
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

        // require_once auf eine FEHLENDE Datei ist ein Fatal Error, den kein
        // try/catch faengt - genau der Fall, der Totp::qrSvg() zu derselben
        // Pruefung zwingt (vendor/ fehlte einmal im Tarball zur
        // Testmaschine). Erst pruefen, ob die Datei da ist, dann laden.
        $vendor = __DIR__ . '/Vendor.php';
        if (!is_file($vendor)) {
            return array('ok' => false, 'error' => 'PHPMailer nicht mitgeliefert (vendor/ fehlt)');
        }
        require_once $vendor;

        // PHPMailer(true): wirft bei einem Fehler eine Ausnahme, statt still
        // false zurueckzugeben - ohne diese Ausnahme liesse sich ein
        // Fehlschlag (z.B. eine abgelehnte Anmeldung mitten im Protokoll)
        // nicht zuverlaessig von einem Erfolg unterscheiden.
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        self::fristEinrichten($mail, $host, $port, $vers);
        $mail->Host        = $host;
        $mail->Port        = $port;
        $mail->CharSet     = 'UTF-8';
        $mail->SMTPSecure  = self::smtpSecure($vers);
        $mail->SMTPOptions = self::smtpOptions();
        // SMTPAutoTLS bleibt auf der PHPMailer-Vorgabe true: bietet ein
        // Server STARTTLS an, wird es benutzt, auch wenn 'keine' eingestellt
        // ist. Ein stiller Ruecksfall auf Klartext waere schlimmer als eine
        // Fehlermeldung, weil niemand ihn bemerkt.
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

    /**
     * HTML-Versand ueber PHPMailer, fuer BEIDE Transportwege - anders als
     * sendPhpMail()/sendSmtp() oben nicht nach 'weg' aufgeteilt, weil
     * PHPMailers isMail()/isSMTP() denselben MIME-Aufbau (inklusive
     * eingebettetem Bild) benutzen, nur der Transport am Ende wechselt.
     * $smtp === null bedeutet: ueber isMail() versenden (PHPs eingebautes
     * mail(), wie sendPhpMail() es bisher tat - nur MIME-faehig).
     *
     * Das Logo wird IMMER eingebettet, wenn die Datei existiert - fehlt sie
     * (unvollstaendiges Paket, wie beim fehlenden vendor/ oben), geht die
     * Mail trotzdem raus, nur ohne Bild. Ein fehlendes Logo ist ein
     * kosmetischer Mangel, kein Grund, den Versand scheitern zu lassen.
     *
     * Wirft ABSICHTLICH weiter, was PHPMailer wirft - gefangen wird
     * ausschliesslich im AEUSSEREN try/catch von send().
     */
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
