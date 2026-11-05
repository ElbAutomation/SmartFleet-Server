<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use PDO;
use FM\Lang;
use FM\Rollen;
use FM\ElementAnalyse;

require_once __DIR__ . '/../Meta.php';
require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Rollen.php';
require_once __DIR__ . '/../ElementAnalyse.php';
require_once __DIR__ . '/../Version.php';

final class ElementBanner
{

    const META_KEY = 'elemente_hinweis';

    const MINDESTROLLE = 'administrator';

    const MAILTO_MAX = 1800;

    const STANDARD_MAIL = 'info@smartfleetmanager.de';

    const BERICHT_VERSION = 1;

    const LOG_PAUSE = 60;

    private static $logZeit = 0;

    private static $logText = '';

    const TEXTE = array(
        'banner_text', 'banner_ziel', 'ja', 'nein', 'inhalt_anzeigen', 'inhalt_ausblenden',
        'sendet', 'gesendet', 'rueckfall', 'rueckfall_ohne_grund', 'vorschau_an', 'vorschau_betreff',
        'mail_betreff', 'mail_text', 'mail_text_server', 'mail_hinweis',
        'fehler', 'fehler_methode', 'fehler_sitzung', 'fehler_csrf',
        'fehler_berechtigung', 'fehler_ungueltig', 'fehler_leer', 'fehler_schreibfehler',
        'fehler_nicht_abgeschlossen', 'fehler_bereits_gemeldet',
    );

    const CODES = array(
        'methode', 'sitzung', 'csrf', 'berechtigung', 'ungueltig', 'leer',
        'schreibfehler', 'nicht_abgeschlossen', 'bereits_gemeldet',
    );

    public static function empfaenger(array $cfg): string
    {
        if (!isset($cfg['elemente_mail']) || !is_string($cfg['elemente_mail'])) {
            return self::STANDARD_MAIL;
        }
        $a = trim($cfg['elemente_mail']);
        if ($a === '' || strlen($a) > 190) {
            return self::STANDARD_MAIL;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $a) === 1) {
            return self::STANDARD_MAIL;
        }
        if (filter_var($a, FILTER_VALIDATE_EMAIL) === false) {
            return self::STANDARD_MAIL;
        }
        return $a;
    }

    public static function dateiname(int $now): string
    {
        return 'elements_custom_' . gmdate('Y-m-d', $now) . '.json';
    }

    private static function modus(array $user): string
    {
        return (isset($user['rolle_modus']) && is_string($user['rolle_modus'])) ? $user['rolle_modus'] : 'global';
    }

    public static function rolleMoeglich(array $user): bool
    {
        if (self::modus($user) === 'pro_standort' && !Rollen::istInhaber($user)) {
            return true;
        }
        return Rollen::darf($user, self::MINDESTROLLE);
    }

    public static function rolleReicht(array $user, PDO $pdo): bool
    {
        if (self::modus($user) !== 'pro_standort' || Rollen::istInhaber($user)) {
            return Rollen::darf($user, self::MINDESTROLLE);
        }
        $standorte = Rollen::standorteVon($user, $pdo);
        if ($standorte === null) {
            return Rollen::darf($user, self::MINDESTROLLE);
        }
        foreach ($standorte as $rolle) {
            if (Rollen::darf(array('rolle' => $rolle), self::MINDESTROLLE)) {
                return true;
            }
        }
        return false;
    }

    public static function auswahl(array $cfg, int $now): array
    {
        $heute = gmdate('Y-m-d', $now);
        $aus   = array();
        foreach (ElementAnalyse::custom($cfg) as $typ => $e) {

            if (!is_array($e) || !ElementAnalyse::meldenswert($e)) {
                continue;
            }
            $g = isset($e['gemeldet']) ? $e['gemeldet'] : false;
            if ($g !== false && $g !== '' && $g !== $heute) {
                continue;
            }
            $aus[(string)$typ] = $e;
        }
        return $aus;
    }

    public static function bericht(array $eintraege): array
    {
        $typen = array();
        foreach ($eintraege as $typ => $e) {
            $live = array();
            if (is_array($e) && isset($e['ausgaenge']) && is_array($e['ausgaenge'])) {
                foreach ($e['ausgaenge'] as $a) {
                    if (is_array($a) && isset($a['live']) && is_string($a['live']) && $a['live'] !== '') {
                        $live[] = $a['live'];
                    }
                }
            }
            $typen[] = array(
                'typ'  => (string)$typ,
                'art'  => (is_array($e) && isset($e['art']) && is_string($e['art'])) ? $e['art'] : '',
                'live' => $live,
                'am'   => (is_array($e) && isset($e['gemessen_am']) && is_string($e['gemessen_am'])) ? $e['gemessen_am'] : '',
            );
        }
        usort($typen, function (array $a, array $b): int {
            return strcmp($a['typ'], $b['typ']);
        });
        return array('v' => self::BERICHT_VERSION, 'typen' => $typen);
    }

    public static function berichtJson(array $bericht): string
    {
        $j = json_encode($bericht, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return ($j === false) ? '{"v":' . self::BERICHT_VERSION . ',"typen":[]}' : $j;
    }

    public static function hash(array $eintraege): string
    {
        $menge = array();
        foreach ($eintraege as $typ => $e) {
            $t = strtoupper(trim((string)$typ));
            if ($t === '') {
                continue;
            }

            $menge[$t] = $t . '=' . (is_array($e) ? ElementAnalyse::inhaltsMerkmal($e) : '');
        }
        ksort($menge);
        return sha1(implode("\n", $menge));
    }

    public static function abgelehnt(PDO $pdo): string
    {
        $v = \FM\Meta::get($pdo, self::META_KEY);
        if (!is_string($v) || $v === '') {
            return '';
        }
        $a = json_decode($v, true);
        return (is_array($a) && isset($a['h']) && is_string($a['h'])) ? $a['h'] : '';
    }

    public static function abgelehntSetzen(PDO $pdo, string $hash, int $anzahl, int $now): bool
    {
        $v = json_encode(array('h' => $hash, 'n' => $anzahl, 'at' => $now));
        if ($v === false) {
            return false;
        }
        \FM\Meta::set($pdo, self::META_KEY, $v);
        return true;
    }

    public static function zustand(PDO $pdo, array $cfg, array $user): array
    {
        $leer = array('zeigen' => false, 'n' => 0, 'typen' => array());
        if (!self::rolleMoeglich($user)) {
            return $leer;
        }
        $offen = ElementAnalyse::ungemeldet($cfg);
        if (count($offen) === 0) {
            return $leer;
        }
        if (!self::rolleReicht($user, $pdo)) {
            return $leer;
        }
        if (!ElementAnalyse::abgeschlossen($pdo)) {
            return $leer;
        }
        $typen = array();
        foreach (array_keys($offen) as $t) {
            $typen[] = (string)$t;
        }
        sort($typen);

        if (self::abgelehnt($pdo) === self::hash($offen)) {
            return $leer;
        }
        return array('zeigen' => true, 'n' => count($typen), 'typen' => $typen);
    }

    public static function html(PDO $pdo, array $cfg, array $user, string $csrf): string
    {
        try {
            $z = self::zustand($pdo, $cfg, $user);
            if (!$z['zeigen']) {
                return '';
            }

            $texte = array('fehler' => Lang::t('elemente.fehler'));
            foreach (self::CODES as $c) {
                $texte[$c] = Lang::t('elemente.fehler_' . $c);
            }
            foreach (array('inhalt_anzeigen', 'inhalt_ausblenden', 'sendet', 'gesendet', 'rueckfall',
                           'rueckfall_ohne_grund') as $k) {
                $texte[$k] = Lang::t('elemente.' . $k);
            }
            $json = json_encode($texte, JSON_UNESCAPED_UNICODE);

            $html  = '<div class="fm-elemente-streifen">' . "\n";
            $html .= '<div class="fm-elemente-banner" id="fm-elemente-banner" role="status"'
                . ' data-csrf="' . Layout::esc($csrf) . '"'
                . ' data-texte="' . Layout::esc($json === false ? '{}' : $json) . '">' . "\n";
            $html .= '<div class="fm-elemente-banner-text" data-elemente="text">'
                . '<p>' . Layout::esc(Lang::t('elemente.banner_text', $z['n'])) . '</p>'
                . '<p class="fm-elemente-banner-ziel">' . Layout::esc(Lang::t('elemente.banner_ziel', self::empfaenger($cfg))) . '</p>'
                . '</div>' . "\n";

            $html .= '<div class="fm-elemente-banner-knoepfe" data-elemente="knoepfe">' . "\n";
            $html .= '<button type="button" class="fm-btn" data-elemente="ja">'
                . Layout::esc(Lang::t('elemente.ja')) . '</button>' . "\n";
            $html .= '<button type="button" class="fm-btn fm-btn-sekundaer" data-elemente="nein">'
                . Layout::esc(Lang::t('elemente.nein')) . '</button>' . "\n";
            $html .= '<button type="button" class="fm-btn fm-btn-sekundaer" data-elemente="inhalt" aria-expanded="false">'
                . Layout::esc(Lang::t('elemente.inhalt_anzeigen')) . '</button>' . "\n";
            $html .= '</div>' . "\n";
            $html .= '<p class="fm-elemente-banner-meldung" data-elemente="meldung" hidden></p>' . "\n";
            $html .= '<pre class="fm-elemente-banner-inhalt" data-elemente="inhalt-text" hidden></pre>' . "\n";
            $html .= '</div>' . "\n";
            $html .= '</div>' . "\n";
            return $html;
        } catch (\Throwable $e) {
            self::meldeEinmal($e->getMessage());
            return '';
        }
    }

    private static function meldeEinmal(string $text): void
    {
        $now = time();
        if (self::$logZeit > 0 && self::$logText === $text) {
            return;
        }
        if (self::$logZeit > 0 && ($now - self::$logZeit) < self::LOG_PAUSE) {
            return;
        }
        self::$logZeit = $now;
        self::$logText = $text;
        error_log('FM ElementBanner: ' . $text);
    }

    public static function mailText(string $version, string $nutzlast): string
    {
        return Lang::t('elemente.mail_text', $version) . "\n\n" . $nutzlast;
    }

    public static function serverMail(array $cfg, array $eintraege): array
    {
        return array(
            'an'      => self::empfaenger($cfg),
            'betreff' => Lang::t('elemente.mail_betreff'),
            'text'    => Lang::t('elemente.mail_text_server', \FM\Version::aktuell()) . "\n\n"
                . self::berichtJson(self::bericht($eintraege)),
        );
    }

    public static function mailto(string $to, string $betreff, string $text): string
    {
        return 'mailto:' . str_replace('%40', '@', rawurlencode($to))
            . '?subject=' . rawurlencode($betreff)
            . '&body=' . rawurlencode($text);
    }
}
