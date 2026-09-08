<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

final class MailLayout
{
    const LOGO_CID = 'smartfleet-logo';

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

    public static function code(string $code): string
    {
        return '<p style="margin:0;font-family:\'Courier New\',Courier,monospace;font-size:28px;'
            . 'letter-spacing:4px;font-weight:600;color:#182620;">' . self::esc($code) . '</p>';
    }

    public static function button(string $text, string $url): string
    {
        return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:22px auto 0;">'
            . '<tr><td align="center" style="border-radius:6px;background:#2e7d4f;padding:12px 28px;">'
            . '<a href="' . self::esc($url) . '" style="font-family:Arial,Helvetica,sans-serif;font-size:15px;'
            . 'font-weight:600;line-height:15px;mso-line-height-rule:exactly;text-decoration:none;">'
            . '<span style="color:#ffffff;">' . self::esc($text) . '</span></a>'
            . '</td></tr></table>';
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
