<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).






declare(strict_types=1);

namespace FM\Ui;

use PDO;
use FM\Session;
use FM\Rollen;

require_once __DIR__ . '/../Session.php';
require_once __DIR__ . '/../Rollen.php';

final class Layout
{

    const SID_COOKIE = 'fm_sid';


    const THEME_COOKIE = 'fm_theme';



    private static $navItems = array(
        'fleet'    => 'Flotte',
        'settings' => 'Einstellungen',
    );








    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }






    public static function head(string $titel, string $aktiv, array $user): string
    {
        $theme = self::currentTheme();
        $bodyClass = ($theme === 'dark') ? ' class="fm-dark"' : '';
        $email = isset($user['email']) ? (string)$user['email'] : '';

        $html = '<!DOCTYPE html>' . "\n";
        $html .= '<html lang="de">' . "\n";
        $html .= '<head>' . "\n";
        $html .= '<meta charset="utf-8">' . "\n";
        $html .= '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
        $html .= '<title>' . self::esc($titel) . ' - SmartFleet</title>' . "\n";
        $html .= '<link rel="stylesheet" href="assets/fm.css">' . "\n";
        $html .= '<script src="assets/fm.js" defer></script>' . "\n";
        $html .= '</head>' . "\n";
        $html .= '<body' . $bodyClass . '>' . "\n";

        $html .= '<header class="fm-head">' . "\n";
        $html .= '<div class="fm-head-brand">SmartFleet</div>' . "\n";
        $html .= '<nav class="fm-nav">' . self::nav($aktiv) . '</nav>' . "\n";
        $html .= '<div class="fm-head-user">' . "\n";
        $html .= '<span class="fm-user-email">' . self::esc($email) . '</span>' . "\n";





        $rolleLabels = Rollen::labels();
        $rolleWert   = (isset($user['rolle']) && is_string($user['rolle'])) ? $user['rolle'] : '';
        if (isset($rolleLabels[$rolleWert])) {
            $html .= '<span class="fm-user-rolle">' . self::esc($rolleLabels[$rolleWert]) . '</span>' . "\n";
        }
        $html .= '<button type="button" id="fm-theme-toggle" class="fm-btn-ghost" '
            . 'aria-label="Hell/Dunkel umschalten">&#9788;</button>' . "\n";
        $html .= '<a class="fm-btn-ghost" href="logout.php">Abmelden</a>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '</header>' . "\n";

        $html .= '<main class="fm-main">' . "\n";

        return $html;
    }




    public static function foot(): string
    {
        $html = '</main>' . "\n";
        $html .= '</body>' . "\n";
        $html .= '</html>' . "\n";
        return $html;
    }




















    public static function sessionOk(array $chk): bool
    {
        if (!isset($chk['ok']) || !$chk['ok']) {
            return false;
        }
        return empty($chk['pending']);
    }

    public static function requireSession(PDO $pdo): array
    {
        $sid = isset($_COOKIE[self::SID_COOKIE]) ? (string)$_COOKIE[self::SID_COOKIE] : '';
        $chk = Session::check($pdo, $sid, time());
        if (!self::sessionOk($chk)) {
            header('Location: login.php');
            exit;
        }
        return $chk;
    }












    public static function csrfToken(string $sid): string
    {
        return hash('sha256', 'fm-csrf|' . $sid);
    }






    private static function currentTheme(): string
    {
        if (isset($_COOKIE[self::THEME_COOKIE]) && $_COOKIE[self::THEME_COOKIE] === 'dark') {
            return 'dark';
        }
        return 'light';
    }






    private static function nav(string $aktiv): string
    {
        $out = '';
        foreach (self::$navItems as $key => $label) {
            $cls = 'fm-nav-item' . ($key === $aktiv ? ' fm-nav-item-active' : '');
            $href = ($key === 'fleet') ? 'index.php' : ($key . '.php');
            $out .= '<a class="' . $cls . '" href="' . self::esc($href) . '">'
                . self::esc($label) . '</a>' . "\n";
        }
        return $out;
    }
}
