<?php
// Gemeinsame HTML-Vorlage fuer alle vier Versandstellen (Anmeldecode,
// Testmail/Einrichtungscode, Notzugang, Alarme - Nutzerwunsch 2026-09-05).
// Reine HTML-Erzeugung, kein Bezug auf PHPMailer oder einen Versandweg -
// FM\Mailer bleibt die einzige Stelle, die PHPMailer erwaehnen darf.
//
// Tabellenlayout statt Flexbox/Grid: E-Mail-Clients (allen voran Outlook,
// das Word als Rendermaschine benutzt) unterstuetzen modernes CSS-Layout
// nicht zuverlaessig, <table> dagegen ueberall. Farben sind dieselben
// Hex-Werte wie --fm-accent/--fm-bg/--fm-text in fm.css - eine E-Mail
// kann keine CSS-Variable lesen, deshalb hier als Literal wiederholt statt
// verlinkt.
//
// Zeichenkettenverkettung statt Heredoc: der Bauschritt (tools/strip-php.pl)
// ist ein Zustandsautomat ohne einen Zustand fuer Heredocs - eine
// '#'-Zeile darin waere Inhalt statt Kommentar und wuerde falsch behandelt
// (siehe CLAUDE.md, Abschnitt "Ausgeliefert wird auch der Server ohne
// Kommentare").
//
// Das Logo kommt als eingebettetes Bild (cid:smartfleet-logo) - FM\Mailer
// haengt server/icons/icon-email.png automatisch an, sobald $html nicht
// leer ist. Diese Klasse kennt nur den Bezeichner, nicht den Dateipfad.
declare(strict_types=1);

namespace FM\Ui;

final class MailLayout
{
    const LOGO_CID = 'smartfleet-logo';

    /**
     * @param string $ueberschrift Grosse zentrierte Ueberschrift - benennt das
     *   Thema der Mail (z.B. "Ihr Anmeldecode").
     * @param string $inhaltHtml Bereits fertiges HTML fuer den Mittelteil
     *   (Absaetze, ein Code, eine Liste) - vom Aufrufer zusammengesetzt, hier
     *   nur zentriert eingebettet. Escaping ist Sache des Aufrufers, wie bei
     *   FM\Ui\Layout::esc() an anderer Stelle.
     * @param string $baseUrl Der Link im Footer - config.php['base_url'].
     * @param string $partnerName fm_partner.name - der Name der Installation.
     */
    public static function render(string $ueberschrift, string $inhaltHtml, string $baseUrl, string $partnerName): string
    {
        $titel          = self::esc($ueberschrift);
        $baseUrlEsc     = self::esc($baseUrl);
        $baseUrlNackt   = preg_replace('#^https?://#', '', rtrim($baseUrl, '/'));
        $baseUrlAnzeige = self::esc($baseUrlNackt !== null ? $baseUrlNackt : $baseUrl);
        $partnerEsc     = self::esc($partnerName);

        $html = '<!DOCTYPE html>' . "\n";
        $html .= '<html lang="de">' . "\n" . '<head>' . "\n";
        $html .= '<meta charset="utf-8">' . "\n";
        $html .= '<meta name="viewport" content="width=device-width,initial-scale=1">' . "\n";
        $html .= '<meta name="color-scheme" content="light">' . "\n";
        $html .= '<title>' . $titel . '</title>' . "\n";
        $html .= '</head>' . "\n" . '<body style="margin:0;padding:0;background:#f3f6f4;">' . "\n";
        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f6f4;">' . "\n";
        $html .= '<tr><td align="center" style="padding:32px 16px;">' . "\n";
        $html .= '<table role="presentation" width="480" cellpadding="0" cellspacing="0" '
            . 'style="max-width:480px;width:100%;background:#ffffff;border-radius:10px;">' . "\n";
        $html .= '<tr><td align="center" style="padding:32px 32px 12px;">' . "\n";
        $html .= '<img src="cid:' . self::LOGO_CID . '" width="72" height="72" alt="SmartFleet" '
            . 'style="display:block;border:0;">' . "\n";
        $html .= '</td></tr>' . "\n";
        $html .= '<tr><td align="center" style="padding:4px 32px 0;font-family:Arial,Helvetica,sans-serif;">' . "\n";
        $html .= '<h1 style="margin:0 0 16px;font-size:21px;line-height:1.3;color:#182620;font-weight:600;">'
            . $titel . '</h1>' . "\n";
        $html .= '</td></tr>' . "\n";
        $html .= '<tr><td align="center" style="padding:0 32px 22px;font-family:Arial,Helvetica,sans-serif;'
            . 'font-size:15px;line-height:1.6;color:#374b40;">' . "\n";
        $html .= $inhaltHtml . "\n";
        $html .= '</td></tr>' . "\n";
        $html .= '<tr><td align="center" style="padding:0 32px 26px;font-family:Arial,Helvetica,sans-serif;'
            . 'font-size:13px;line-height:1.5;color:#8a988f;">' . "\n";
        $html .= 'Wenn Sie diese E-Mail nicht erwartet haben, können Sie sie ignorieren.' . "\n";
        $html .= '</td></tr>' . "\n";
        $html .= '<tr><td style="border-top:1px solid #dde5e0;padding:18px 32px;text-align:center;'
            . 'font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;color:#8a988f;">' . "\n";
        $html .= $partnerEsc . '<br>' . "\n";
        $html .= '<a href="' . $baseUrlEsc . '" style="color:#2e7d4f;text-decoration:none;">'
            . $baseUrlAnzeige . '</a>' . "\n";
        $html .= '</td></tr>' . "\n";
        $html .= '</table>' . "\n" . '</td></tr>' . "\n" . '</table>' . "\n";
        $html .= '</body>' . "\n" . '</html>' . "\n";

        return $html;
    }

    /**
     * Ein einzelner, gross und monospace dargestellter Code - fuer den
     * Anmelde- und den Einrichtungscode. Reine Anzeige, keine Umgebungstexte
     * (die schreibt der Aufrufer selbst davor/danach) - eigene Methode nur,
     * damit die Schriftart/-groesse nicht an zwei Stellen kopiert wird.
     */
    public static function code(string $code): string
    {
        return '<p style="margin:0;font-family:\'Courier New\',Courier,monospace;font-size:28px;'
            . 'letter-spacing:4px;font-weight:600;color:#182620;">' . self::esc($code) . '</p>';
    }

    /**
     * Eine einzelne, hervorgehobene Schaltflaeche - inzwischen fuer den
     * Notzugang UND das Zuruecksetzen des Passworts gebraucht (die beiden
     * Versandanlaesse mit einer tatsaechlich klickbaren Aktion). Bewusst eine
     * einfache Tabelle mit eingefaerbter Zelle statt VML-Bulletproof-Buttons
     * fuer Outlook Desktop - der Empfaengerkreis dieser Mail sind Partner,
     * keine Massenkampagne, ein einfacher Link tut es notfalls auch.
     *
     * Das Padding sitzt auf der <td>, NICHT auf dem <a> (Fund 2026-09-06,
     * Nutzer-Feedback aus Outlook: mit dem Padding auf einem
     * "display:inline-block"-<a> zentrierte Word - Outlook Desktops
     * Rendermaschine - den Text vertikal nicht mittig in der Flaeche, der
     * Browser zeigte es dagegen korrekt an). <td>-Padding und -Ausrichtung
     * beherrscht Word zuverlaessig, das Box-Modell eines <a> dagegen nicht -
     * das <a> bleibt deshalb ein ganz gewoehnlicher Inline-Link ohne eigenes
     * Padding oder display.
     *
     * Die Textfarbe steht NICHT am <a> (zweiter Fund, selbes Feedback):
     * Word ueberschreibt die Farbe eines <a> mit seiner eigenen eingebauten
     * "Hyperlink"-Formatvorlage (sichtbar als Lila statt Weiss) - genau der
     * Grund, warum Outlook-Vorlagen Linktext grundsaetzlich in einen <span>
     * mit eigener Farbe packen, den Word nicht anfasst. mso-line-height-rule
     * verhindert, dass Word sein eigenes Standard-Zeilenmass (aus der
     * Normal-Dokumentvorlage) statt unseres line-height benutzt.
     */
    public static function button(string $text, string $url): string
    {
        return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:22px auto 0;">'
            . '<tr><td align="center" style="border-radius:6px;background:#2e7d4f;padding:12px 28px;">'
            . '<a href="' . self::esc($url) . '" style="font-family:Arial,Helvetica,sans-serif;font-size:15px;'
            . 'font-weight:600;line-height:15px;mso-line-height-rule:exactly;text-decoration:none;">'
            . '<span style="color:#ffffff;">' . self::esc($text) . '</span></a>'
            . '</td></tr></table>';
    }

    /**
     * Wie FM\Ui\Layout::esc() - hier dupliziert, damit diese Klasse ohne
     * Abhaengigkeit auf die Seiten-Vorlage auskommt (Mailer.php darf sie
     * gerade DESHALB nicht ueber require_once auf Layout.php ziehen).
     */
    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
