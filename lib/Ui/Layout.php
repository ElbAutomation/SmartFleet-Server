<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use PDO;
use FM\Lang;
use FM\Session;
use FM\Rollen;
use FM\Auth;
use FM\Totp;

require_once __DIR__ . '/Popup.php';
require_once __DIR__ . '/../Session.php';
require_once __DIR__ . '/../Rollen.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Version.php';
require_once __DIR__ . '/../Auth.php';
require_once __DIR__ . '/../Totp.php';

final class Layout
{

    const SID_COOKIE = 'fm_sid';

    private static $updatePdo = null;

    const THEME_COOKIE = 'fm_theme';

    private static $navItems = array(
        'fleet'      => array('lang' => 'nav.standorte', 'mindestrolle' => null),
        'miniserver' => array('lang' => 'nav.miniserver', 'mindestrolle' => null),
        'gateways'   => array('lang' => 'nav.gateways', 'mindestrolle' => null),
        'settings'   => array('lang' => 'nav.einstellungen', 'mindestrolle' => 'inhaber'),
    );

    public static function funktionHinweise(bool $lizenzOk, bool $rolleOk, string $mindestRolle, string $lizenzSchluessel = 'lizenz.nur_gold'): string
    {
        $html = '';
        if (!$lizenzOk) {
            $html .= '<div class="fm-banner fm-banner-info fm-banner-fest">' . self::esc(\FM\Lang::t($lizenzSchluessel)) . '</div>' . "\n";
        }
        if (!$rolleOk) {
            $html .= '<div class="fm-banner fm-banner-info fm-banner-fest">'
                . self::esc(\FM\Lang::t('lizenz.ab_rolle', \FM\Lang::t('rolle.' . $mindestRolle))) . '</div>' . "\n";
        }
        return $html;
    }

    public static function sprachumschalter(string $rueckweg): string
    {
        $aktuell = \FM\Lang::aktuell();
        $teile   = array();
        foreach (\FM\Lang::SPRACHEN as $schluessel => $name) {
            $kuerzel = self::esc(strtoupper($schluessel));
            $titel   = self::esc($name);
            $teile[] = ($schluessel === $aktuell)
                ? '<strong title="' . $titel . '">' . $kuerzel . '</strong>'
                : '<a href="lang.php?sprache=' . self::esc($schluessel) . '&amp;zurueck=' . self::esc(rawurlencode($rueckweg)) . '" title="' . $titel . '">' . $kuerzel . '</a>';
        }
        return '<p class="fm-sprachen">' . implode(' ', $teile) . '</p>' . "\n";
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    public static function zeit(int $ts, string $format = 'datetime'): string
    {
        $istDatum = ($format === 'date');
        $text = $istDatum ? gmdate('Y-m-d', $ts) : (gmdate('Y-m-d H:i', $ts) . ' UTC');
        $fmtAttr = $istDatum ? ' data-utc-fmt="date"' : '';
        return '<span data-utc-ts="' . $ts . '"' . $fmtAttr . '>' . self::esc($text) . '</span>';
    }

    public static function zeitTitel(string $vorlage, int $ts): string
    {
        return ' title="' . self::esc(str_replace('{zeit}', gmdate('Y-m-d H:i', $ts) . ' UTC', $vorlage)) . '"'
            . ' data-utc-title-ts="' . $ts . '" data-utc-title="' . self::esc($vorlage) . '"';
    }

    public static function dezimal(float $wert, int $nachkommastellen = 1, ?string $sprache = null): string
    {
        $sprache = $sprache ?? Lang::aktuell();
        $dezimalpunkt   = $sprache === 'de' ? ',' : '.';
        $tausenderpunkt = $sprache === 'de' ? '.' : ',';
        return number_format($wert, $nachkommastellen, $dezimalpunkt, $tausenderpunkt);
    }

    public static function groesse(int $bytes, int $nachkommastellen = 1, ?string $sprache = null): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        $einheiten = array('KB', 'MB', 'GB', 'TB');
        $wert = (float)$bytes;
        $i = -1;
        do {
            $wert /= 1024;
            $i++;
        } while ($wert >= 1024 && $i < count($einheiten) - 1);
        return self::dezimal($wert, $nachkommastellen, $sprache) . ' ' . $einheiten[$i];
    }

    public static function assetVersion(string $datei): string
    {
        $pfad = __DIR__ . '/../../ui/assets/' . $datei;
        $mtime = @filemtime($pfad);
        return $mtime !== false ? (string)$mtime : '0';
    }

    public static function spracheCookie(string $sprache): void
    {
        if (!isset(Lang::SPRACHEN[$sprache]) || headers_sent()) {
            return;
        }
        setcookie(Lang::COOKIE, $sprache, array(
            'expires'  => time() + 31536000,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => isset($_SERVER['HTTPS']),
        ));
        $_COOKIE[Lang::COOKIE] = $sprache;
    }

    public static function head(
        string $titel,
        string $aktiv,
        array $user,
        string $extraHead = '',
        array $breadcrumb = array(),
        bool $autoReload = false,
        ?array $kontoFlash = null,
        bool $remoteSupportAktiv = false,
        ?array $securityCfg = null,
        bool $ohneKopf = false,
        string $elementBanner = '',
        string $eigenerKopf = ''
    ): string {
        $theme = self::currentTheme();
        $bodyClass = ($theme === 'dark') ? ' class="fm-dark"' : '';
        $bodyAttrs = $bodyClass . ($autoReload ? ' data-auto-reload="15"' : '');
        $email = isset($user['email']) ? (string)$user['email'] : '';
        $eigeneId = isset($user['id']) ? (int)$user['id'] : 0;

        if (isset($user['sprache']) && is_string($user['sprache']) && isset(Lang::SPRACHEN[$user['sprache']])) {
            Lang::fuerAnfrage($user['sprache']);
            $cookie = isset($_COOKIE[Lang::COOKIE]) ? (string)$_COOKIE[Lang::COOKIE] : '';
            if ($cookie !== $user['sprache']) {
                self::spracheCookie($user['sprache']);
            }
        }
        $sprache = Lang::aktuell();

        $html = '<!DOCTYPE html>' . "\n";
        $html .= '<html lang="' . self::esc($sprache) . '">' . "\n";
        $html .= '<head>' . "\n";
        $html .= '<meta charset="utf-8">' . "\n";
        $html .= '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
        $html .= self::faviconLink();
        $html .= '<title>' . self::esc($titel) . ' - SmartFleet</title>' . "\n";
        $html .= '<link rel="stylesheet" href="assets/fm.css?v=' . self::assetVersion('fm.css') . '">' . "\n";

        $html .= '<script src="assets/fm-api.js?v=' . self::assetVersion('fm-api.js') . '"></script>' . "\n";
        $html .= '<script src="assets/fm.js?v=' . self::assetVersion('fm.js') . '" defer></script>' . "\n";
        $html .= '<script src="assets/popup.js?v=' . self::assetVersion('popup.js') . '" defer></script>' . "\n";

        $html .= '<script>window.FMMeldungOben=function(el){if(!el||!el.closest){return el;}'
            . 'var s=document.getElementById("fm-meldung-oben"),p=el.closest("[data-tabpanel]");'
            . 'if(!s||!p){return el;}el.setAttribute("data-meldung-reiter",p.getAttribute("data-tabpanel"));'
            . 's.appendChild(el);return el;};</script>' . "\n";
        $html .= $extraHead;
        $html .= '</head>' . "\n";
        $html .= '<body' . $bodyAttrs . '>' . "\n";

        $html .= '<template id="fm-filter-leer" data-text="' . self::esc(\FM\Lang::t('common.filter_leer')) . '" data-reset="' . self::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '"></template>' . "\n";
        $html .= '<template id="fm-icon-x" data-label="' . self::esc(\FM\Lang::t('common.meldung_schliessen')) . '">' . self::iconX() . '</template>' . "\n";

        $kontoOffen = ($kontoFlash !== null) && !empty($kontoFlash['offen']);
        if (!$ohneKopf) {
        $html .= '<header class="fm-head">' . "\n";
        $html .= '<div class="fm-head-brand">' . self::iconSvg() . 'SmartFleet</div>' . "\n";

        $rolleLabelsKopf = Rollen::labels();
        $rolleKopf = (isset($user['rolle']) && is_string($user['rolle'])) ? $user['rolle'] : '';
        if (isset($rolleLabelsKopf[$rolleKopf])) {
            $html .= '<span class="fm-user-rolle fm-user-rolle-' . self::esc($rolleKopf) . ' fm-head-rolle-mobil">'
                . self::esc(Lang::t('rolle.' . $rolleKopf)) . '</span>' . "\n";
        }
        $html .= '<button type="button" class="fm-head-menue-knopf" aria-expanded="false" aria-controls="fm-head-menue" '
            . 'aria-label="' . self::esc(Lang::t('kopf.menue')) . '" title="' . self::esc(Lang::t('kopf.menue')) . '">'
            . self::aktionIconSvg('<path d="M4 7h16M4 12h16M4 17h16"/>') . '</button>' . "\n";
        $html .= '<div class="fm-head-menue" id="fm-head-menue">' . "\n";
        $html .= '<nav class="fm-nav">' . self::nav($aktiv, $user) . '</nav>' . "\n";
        $html .= '<div class="fm-head-user">' . "\n";

        if ($remoteSupportAktiv) {
            $html .= '<span class="fm-badge fm-badge-error">' . self::esc(Lang::t('kopf.remote_support_aktiv')) . '</span>' . "\n";
        }

        if ($eigeneId > 0) {
            $html .= '<button type="button" id="fm-eigenes-konto-oeffnen" class="fm-user-email-knopf" '
                . 'data-modal-oeffnen="fm-eigenes-konto-modal">' . self::esc($email) . '</button>' . "\n";
        } else {

            $html .= '<span class="fm-user-email">' . self::esc($email) . '</span>' . "\n";
        }

        $rolleLabels = Rollen::labels();
        $rolleWert   = (isset($user['rolle']) && is_string($user['rolle'])) ? $user['rolle'] : '';
        if (isset($rolleLabels[$rolleWert])) {

            $html .= '<span class="fm-user-rolle fm-user-rolle-' . self::esc($rolleWert) . '">'
                . self::esc(Lang::t('rolle.' . $rolleWert)) . '</span>' . "\n";
        }
        $html .= self::spracheSwitch($sprache);

        $html .= '<button type="button" id="fm-theme-toggle" class="fm-btn-ghost fm-icon-btn" '
            . 'aria-label="' . self::esc(Lang::t('kopf.hell_dunkel')) . '" '
            . 'title="' . self::esc(Lang::t('kopf.hell_dunkel')) . '">'
            . '<span class="fm-theme-mond">' . self::iconMond() . '</span>'
            . '<span class="fm-theme-sonne">' . self::iconSonne() . '</span></button>' . "\n";

        $html .= '<a class="fm-btn-ghost fm-icon-btn" id="fm-logout-btn" href="logout.php" '
            . 'aria-label="' . self::esc(Lang::t('kopf.abmelden')) . '" '
            . 'title="' . self::esc(Lang::t('kopf.abmelden')) . '">'
            . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
            . 'stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
            . '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>'
            . '<polyline points="16 17 21 12 16 7"></polyline>'
            . '<line x1="21" y1="12" x2="9" y2="12"></line>'
            . '</svg></a>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '</header>' . "\n";

        if ($elementBanner !== '') {
            $html .= $elementBanner;
        }

        $html .= self::eigenesKontoModal($user, $kontoOffen ? $kontoFlash : null, $securityCfg);
        }

        if ($eigenerKopf !== '') {
            $html .= $eigenerKopf;
        }

        $html .= '<main class="fm-main">' . "\n";
        if (!$ohneKopf) {
            $html .= self::updateHinweis($user);
        }
        if (!$ohneKopf && $kontoFlash !== null && !$kontoOffen) {
            $banner = self::kontoMsgBanner(isset($kontoFlash['msg']) ? (string)$kontoFlash['msg'] : '');
            if ($banner['text'] !== '') {
                $html .= '<div class="fm-banner ' . $banner['klasse'] . '">' . self::esc($banner['text']) . '</div>' . "\n";
            }
        }
        if (!$ohneKopf && !empty($breadcrumb)) {
            $html .= self::breadcrumb($breadcrumb);
        }

        return $html;
    }

    private static function breadcrumb(array $teile): string
    {
        $stuecke = array();
        foreach ($teile as $teil) {
            $label = self::esc((string)($teil['label'] ?? ''));
            $href  = isset($teil['href']) ? $teil['href'] : null;
            $stuecke[] = ($href !== null)
                ? '<a href="' . self::esc((string)$href) . '">' . $label . '</a>'
                : '<span class="fm-breadcrumb-current">' . $label . '</span>';
        }
        return '<nav class="fm-breadcrumb" aria-label="' . self::esc(Lang::t('kopf.breadcrumb')) . '">'
            . implode('<span class="fm-breadcrumb-sep" aria-hidden="true">&rsaquo;</span>', $stuecke)
            . '</nav>' . "\n";
    }

    private static function spracheSwitch(string $aktuelleSprache): string
    {
        $rueckweg = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : 'index.php';
        $html = '<div class="fm-lang-switch">' . "\n";
        foreach (Lang::SPRACHEN as $code => $name) {
            if ($code === $aktuelleSprache) {
                $html .= '<span class="fm-lang-current" title="' . self::esc($name) . '">'
                    . self::esc(strtoupper($code)) . '</span>' . "\n";
                continue;
            }
            $ziel = 'lang.php?' . http_build_query(array('sprache' => $code, 'zurueck' => $rueckweg));
            $html .= '<a class="fm-lang-link" href="' . self::esc($ziel) . '" title="' . self::esc($name) . '">'
                . self::esc(strtoupper($code)) . '</a>' . "\n";
        }
        $html .= '</div>' . "\n";
        return $html;
    }

    private static function eigenesKontoModal(array $user, ?array $flash = null, ?array $securityCfg = null): string
    {
        $eigeneId = isset($user['id']) ? (int)$user['id'] : 0;
        if ($eigeneId <= 0) {
            return '';
        }
        $email = isset($user['email']) ? (string)$user['email'] : '';
        $name  = isset($user['name']) ? (string)$user['name'] : '';
        $mfa   = isset($user['mfa_typ']) ? (string)$user['mfa_typ'] : '';
        $fehlertext = '';
        $fehlerKlasse = 'fm-banner-danger';
        if ($flash !== null) {
            $name  = isset($flash['name']) ? (string)$flash['name'] : $name;
            $email = isset($flash['email']) ? (string)$flash['email'] : $email;
            $flashBanner = self::kontoMsgBanner(isset($flash['msg']) ? (string)$flash['msg'] : '');
            $fehlertext = $flashBanner['text'];
            $fehlerKlasse = ($flashBanner['klasse'] !== '') ? $flashBanner['klasse'] : 'fm-banner-danger';
        }
        $istRemoteSupport = Auth::istRemoteSupport($email);

        $sid  = self::sid();
        $csrf = self::csrfToken($sid);

        $schritt = isset($flash['schritt']) ? (string)$flash['schritt'] : '';
        $totpUri = isset($flash['uri']) ? (string)$flash['uri'] : '';
        $totpGruppen = isset($flash['gruppen']) ? (string)$flash['gruppen'] : '';
        $sec = $securityCfg ?? array();
        $emailErlaubt = !empty($sec['email_2fa_erlaubt']);
        $totpErlaubt  = !empty($sec['totp_2fa_erlaubt']);
        $erzwungen    = !empty($sec['zwei_faktor_erzwingen']);

        $fehlerImSchritt = ($schritt !== '' && $fehlertext !== '');

        $pwFehler = $flash !== null && isset($flash['msg'])
            && in_array((string)$flash['msg'], array('passwort_zu_kurz', 'passwort_wiederholung', 'aktuelles_passwort'), true);
        $aktiv = $pwFehler ? 'passwort' : 'profil';
        $gespeicherteAdresse = isset($user['email']) ? (string)$user['email'] : '';

        $meldung = ($fehlertext !== '' && !$fehlerImSchritt)
            ? '<div class="fm-banner ' . $fehlerKlasse . '" id="fm-ek-fehler">' . self::esc($fehlertext) . '</div>'
            : '';
        $html = '';

        if ($schritt === '') {
            $html .= Popup::reiter('konto', array(
                'profil' => array(Lang::t('kopf.reiter_profil'), Popup::icon('person')),
                'passwort' => array(Lang::t('kopf.reiter_passwort'), Popup::icon('schluessel')),
                'zweifaktor' => array(Lang::t('kopf.reiter_zweifaktor'), Popup::icon('schild')),
            ), $aktiv);

            $html .= '<form id="fm-ek-form" method="post" action="settings.php" class="fm-form-row">' . "\n";
            $html .= '<input type="hidden" name="aktion" value="eigenes_konto_bearbeiten">' . "\n";
            $html .= '<input type="hidden" name="csrf" value="' . self::esc($csrf) . '">' . "\n";
            $html .= '<input type="hidden" name="zurueck" class="fm-ek-zurueck" value="">' . "\n";
            $profil = Popup::zeile(Lang::t('kopf.name'), '<input type="text" name="name" value="' . self::esc($name) . '">');
            $profil .= Popup::zeile('E-Mail', '<input type="email" name="email" id="fm-ek-email" value="' . self::esc($email) . '"'
                . ($istRemoteSupport ? ' readonly' : '') . ' required data-pop-pflicht>', array('pflicht' => true));

            $spracheWahl = (isset($user['sprache']) && is_string($user['sprache']) && isset(Lang::SPRACHEN[$user['sprache']]))
                ? $user['sprache'] : Lang::aktuell();
            $optionen = '';
            foreach (Lang::SPRACHEN as $code => $anzeige) {
                $optionen .= '<option value="' . self::esc($code) . '"' . ($code === $spracheWahl ? ' selected' : '') . '>'
                    . self::esc($anzeige) . '</option>';
            }
            $profil .= Popup::zeile(Lang::t('kopf.sprache'), '<select name="sprache">' . $optionen . '</select>');

            if ($mfa === 'totp') {
                $profil .= Popup::zeile(Lang::t('kopf.zwei_faktor_code'),
                    '<input type="text" name="zwei_faktor_code" autocomplete="one-time-code">',
                    array('attr' => ' data-pop-wenn="fm-ek-email!=' . self::esc($gespeicherteAdresse) . '"'));
            }
            $pw = Popup::zeile(Lang::t('kopf.neues_passwort'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
                . '<input type="password" name="neues_passwort" id="fm-ek-pw" autocomplete="new-password" placeholder="'
                . self::esc(Lang::t('kopf.passwort_mindestens', Auth::MIN_LEN)) . '">'
                . '<span class="fm-status-icon" aria-hidden="true"></span></span>'
                . Popup::passwortKnoepfe('fm-ek-pw', 'fm-ek-pw-wdh') . '</span>');
            $pw .= Popup::zeile(Lang::t('kopf.passwort_wiederholen'), '<span class="fm-pop-kombi"><span class="fm-eingabe-mit-status">'
                . '<input type="password" name="neues_passwort_wdh" id="fm-ek-pw-wdh" autocomplete="new-password">'
                . '<span class="fm-status-icon" aria-hidden="true"></span></span>' . Popup::knopfPlatz(2) . '</span>',
                array('attr' => ' data-pop-sperre="fm-ek-pw="'));

            $pw .= Popup::zeile(Lang::t('kopf.aktuelles_passwort'),
                '<input type="password" name="aktuelles" autocomplete="current-password" data-pop-pflicht>',
                array('pflicht' => true, 'attr' => ' data-pop-wenn="fm-ek-pw"'));
            $html .= Popup::reiterInhalt('konto', 'profil', $profil, $aktiv === 'profil');
            $html .= Popup::reiterInhalt('konto', 'passwort', $pw, $aktiv === 'passwort');
            $html .= '</form>' . "\n";
        }

        if ($schritt === 'totp_code') {
            $qr = Totp::qrSvg($totpUri);
            if ($qr !== '') {
                $html .= $qr . "\n";
            }

            $html .= '<p>' . self::esc(Lang::t('kopf.totp_code_label')) . ' <code id="fm-ek-totp-geheimnis">' . self::esc($totpGruppen) . '</code>'
                . self::kopierenKnopf('fm-ek-totp-geheimnis') . '</p>' . "\n";
            if ($fehlerImSchritt) {
                $html .= '<p class="fm-schritt-fehler">' . self::esc($fehlertext) . '</p>' . "\n";
            }
            $html .= '<form id="fm-ek-schritt-form" method="post" action="settings.php" class="fm-form-row">' . "\n";
            $html .= '<input type="hidden" name="aktion" value="zwei_faktor_totp_bestaetigen">' . "\n";
            $html .= '<input type="hidden" name="csrf" value="' . self::esc($csrf) . '">' . "\n";
            $html .= '<input type="hidden" name="user_id" value="' . $eigeneId . '">' . "\n";
            $html .= '<input type="hidden" name="zurueck" class="fm-ek-zurueck" value="">' . "\n";
            $html .= '<label class="fm-form-label"><span class="fm-form-label-text">' . self::esc(Lang::t('kopf.zwei_faktor_code_app')) . '</span>'
                . '<span class="fm-form-control"><input type="text" name="code" autocomplete="one-time-code" required></span></label>' . "\n";
            $html .= '</form>' . "\n";
            $html .= Popup::fuss('<button type="submit" form="fm-ek-schritt-form" class="fm-btn">' . self::esc(Lang::t('kopf.bestaetigen')) . '</button>');
        } elseif ($schritt === 'email_code') {
            $html .= '<p>' . self::esc(Lang::t('kopf.zwei_faktor_code_gesendet')) . '</p>' . "\n";
            if ($fehlerImSchritt) {
                $html .= '<p class="fm-schritt-fehler">' . self::esc($fehlertext) . '</p>' . "\n";
            }
            $html .= '<form id="fm-ek-schritt-form" method="post" action="settings.php" class="fm-form-row">' . "\n";
            $html .= '<input type="hidden" name="aktion" value="zwei_faktor_email_bestaetigen">' . "\n";
            $html .= '<input type="hidden" name="csrf" value="' . self::esc($csrf) . '">' . "\n";
            $html .= '<input type="hidden" name="user_id" value="' . $eigeneId . '">' . "\n";
            $html .= '<input type="hidden" name="zurueck" class="fm-ek-zurueck" value="">' . "\n";
            $html .= '<label class="fm-form-label"><span class="fm-form-label-text">' . self::esc(Lang::t('kopf.zwei_faktor_code_mail')) . '</span>'
                . '<span class="fm-form-control"><input type="text" name="code" autocomplete="one-time-code" required></span></label>' . "\n";
            $html .= '</form>' . "\n";
            $html .= Popup::fuss('<button type="submit" form="fm-ek-schritt-form" class="fm-btn">' . self::esc(Lang::t('kopf.bestaetigen')) . '</button>');
        } elseif ($schritt === 'email_aendern_code') {

            $html .= '<p>' . self::esc(Lang::t('kopf.email_aendern_code_gesendet')) . '</p>' . "\n";
            if ($fehlerImSchritt) {
                $html .= '<p class="fm-schritt-fehler">' . self::esc($fehlertext) . '</p>' . "\n";
            }
            $html .= '<form id="fm-ek-schritt-form" method="post" action="settings.php" class="fm-form-row">' . "\n";
            $html .= '<input type="hidden" name="aktion" value="zwei_faktor_email_aendern_bestaetigen">' . "\n";
            $html .= '<input type="hidden" name="csrf" value="' . self::esc($csrf) . '">' . "\n";
            $html .= '<input type="hidden" name="zurueck" class="fm-ek-zurueck" value="">' . "\n";
            $html .= '<label class="fm-form-label"><span class="fm-form-label-text">' . self::esc(Lang::t('kopf.zwei_faktor_code_mail')) . '</span>'
                . '<span class="fm-form-control"><input type="text" name="code" autocomplete="one-time-code" required></span></label>' . "\n";
            $html .= '</form>' . "\n";
            $html .= Popup::fuss('<button type="submit" form="fm-ek-schritt-form" class="fm-btn">' . self::esc(Lang::t('kopf.bestaetigen')) . '</button>');
        } else {
            $zfAnfang = strlen($html);

            $html .= '<form method="post" action="settings.php" class="fm-form-row">' . "\n";
            $html .= '<input type="hidden" name="csrf" value="' . self::esc($csrf) . '">' . "\n";
            $html .= '<input type="hidden" name="user_id" value="' . $eigeneId . '">' . "\n";
            $html .= '<input type="hidden" name="zurueck" class="fm-ek-zurueck" value="">' . "\n";
            $html .= '<label class="fm-form-label"><span class="fm-form-label-text">' . self::esc(Lang::t('kopf.zweiter_faktor')) . '</span>'
                . '<span class="fm-form-control">';
            if ($mfa === '') {
                if ($totpErlaubt) {
                    $html .= '<button type="submit" name="aktion" value="zwei_faktor_totp_start" class="fm-btn-ghost">'
                        . self::esc(Lang::t('kopf.totp_einrichten')) . '</button> ';
                }
                if ($emailErlaubt) {
                    $html .= '<button type="submit" name="aktion" value="zwei_faktor_email_start" class="fm-btn-ghost">'
                        . self::esc(Lang::t('kopf.email_als_zweiten_faktor')) . '</button>';
                }
                if (!$totpErlaubt && !$emailErlaubt) {
                    $html .= '<span>' . self::esc(Lang::t('kopf.zwei_faktor_keine_option')) . '</span>';
                }
            } elseif ($mfa === 'email' && $erzwungen) {

                $html .= '<span>' . self::esc(Lang::t('kopf.status_aktiv_email_pflicht')) . '</span>';
            } else {
                $html .= '<span>' . self::esc($mfa === 'email' ? Lang::t('kopf.status_aktiv_email') : Lang::t('kopf.status_aktiv_totp')) . '</span> '
                    . '<button type="submit" name="aktion" value="mfa_deaktivieren" class="fm-btn-ghost">'
                    . self::esc(Lang::t('kopf.zweiten_faktor_abschalten')) . '</button>';
            }
            $html .= '</span></label>' . "\n";
            $html .= '</form>' . "\n";
            $html = substr($html, 0, $zfAnfang)
                . Popup::reiterInhalt('konto', 'zweifaktor', substr($html, $zfAnfang), $aktiv === 'zweifaktor');
        }

        if ($schritt === '') {
            $html .= '<div class="fm-modal-speichern-zeile" data-pop-nur-reiter="konto:profil,konto:passwort"'
                . ($aktiv === 'zweifaktor' ? ' hidden' : '') . '>'
                . '<button type="submit" form="fm-ek-form" class="fm-btn" data-pop-absenden>' . self::esc(Lang::t('kopf.speichern')) . '</button></div>' . "\n";
        }
        $html .= self::passwortPruefungSkript('fm-ek-pw', 'fm-ek-pw-wdh', Auth::MIN_LEN, true);

        return Popup::karte('fm-eigenes-konto-modal', Lang::t('kopf.mein_konto'), $html, '', array(
            'offen' => $flash !== null,
            'meldung' => $meldung,
        ));
    }

    public static function kopierenKnopf(string $zielId): string
    {
        return '<button type="button" class="fm-btn-icon" data-copy-target="' . self::esc($zielId) . '" '
            . 'title="Kopieren" aria-label="In die Zwischenablage kopieren">'
            . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
            . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<rect x="9" y="9" width="13" height="13" rx="2"></rect>'
            . '<path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>'
            . '</svg></button>';
    }

    private static function kontoMsgBanner(string $code): array
    {
        switch ($code) {
            case 'ok':
                return array('klasse' => 'fm-banner-info', 'text' => Lang::t('kopf.konto_gespeichert'));
            case 'csrf':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_csrf'));
            case 'sitzung':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_sitzung'));
            case 'email_vergeben':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_email_vergeben'));
            case 'passwort_zu_kurz':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_passwort_zu_kurz'));
            case 'passwort_wiederholung':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_passwort_wiederholung'));
            case 'aktuelles_passwort':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_aktuelles_passwort'));
            case 'nutzer':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_nutzer'));
            case 'zwei_faktor_noetig':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_zwei_faktor_noetig'));
            case 'code':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_code'));
            case 'totp_gesperrt':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_totp_gesperrt'));
            case 'email_2fa_gesperrt':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_email_2fa_gesperrt'));
            case 'mail_nicht_geprueft':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_mail_nicht_geprueft'));
            case 'mfa_aktiviert':
                return array('klasse' => 'fm-banner-info', 'text' => Lang::t('kopf.konto_mfa_aktiviert'));
            case 'mfa_deaktiviert':
                return array('klasse' => 'fm-banner-info', 'text' => Lang::t('kopf.konto_mfa_deaktiviert'));
            case 'zwei_faktor_erzwungen':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_zwei_faktor_erzwungen'));
            case '':
                return array('klasse' => '', 'text' => '');
            default:
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('kopf.konto_fehler'));
        }
    }

    public static function passwortPruefungSkript(
        string $passwortId,
        string $wiederholenId,
        int $minLaenge,
        bool $leerGiltAlsUnveraendert = false
    ): string {
        $js = '<script>(function () {' . "\n"
            . '  var minLaenge = ' . $minLaenge . ';' . "\n"
            . '  var leerOk = ' . ($leerGiltAlsUnveraendert ? 'true' : 'false') . ';' . "\n"
            . '  var pw  = document.getElementById(' . json_encode($passwortId) . ');' . "\n"
            . '  var wdh = document.getElementById(' . json_encode($wiederholenId) . ');' . "\n"
            . '  if (!pw || !wdh) { return; }' . "\n"
            . '  function status(feld, zustand) {' . "\n"
            . '    var icon = feld.parentNode.querySelector(".fm-status-icon");' . "\n"
            . '    if (icon) { icon.setAttribute("data-status", zustand); }' . "\n"
            . '  }' . "\n"
            . '  function pruefen() {' . "\n"
            . '    if (leerOk && pw.value === "") {' . "\n"
            . '      status(pw, "leer");' . "\n"
            . '      status(wdh, "leer");' . "\n"
            . '      return;' . "\n"
            . '    }' . "\n"
            . '    status(pw, pw.value.length >= minLaenge ? "gueltig" : "ungueltig");' . "\n"
            . '    status(wdh, (wdh.value !== "" && wdh.value === pw.value) ? "gueltig" : "ungueltig");' . "\n"
            . '  }' . "\n"
            . '  pw.addEventListener("input", pruefen);' . "\n"
            . '  wdh.addEventListener("input", pruefen);' . "\n"
            . '  pruefen();' . "\n"
            . '})();</script>' . "\n";
        return $js;
    }

    public static function nichtGefunden(PDO $pdo, array $cfg, array $user, string $art, ?array $kontoFlash, bool $zurueck = true): void
    {
        $site = $art === 'site';
        $start = $site ? 'index.php' : 'miniserver.php';
        http_response_code(404);
        echo self::head(Lang::t($art . '.nicht_gefunden_titel'), $site ? 'fleet' : 'miniserver', $user, '', array(
            array('label' => Lang::t($site ? 'nav.standorte' : 'nav.miniserver'), 'href' => $start),
            array('label' => Lang::t($art . '.unbekannt')),
        ), false, $kontoFlash, Auth::remoteSupportAktiv($pdo), \FM\SecurityConfig::loadEffective($pdo, $cfg));
        echo '<div class="fm-card"><div class="fm-banner fm-banner-danger">' . self::esc(Lang::t($art . '.ist_unbekannt')) . '</div>'
            . ($zurueck ? '<p><a href="' . $start . '">' . self::esc(Lang::t($art . '.zurueck_zur_uebersicht')) . '</a></p>' : '')
            . '</div>' . "\n";
        echo self::foot();
        exit;
    }

    public static function foot(): string
    {
        $html = '</main>' . "\n";

        $html .= '<footer class="fm-version">SmartFleet ' . self::esc(\FM\Version::aktuell()) . '</footer>' . "\n";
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

    public static function kontoFlashLesen(PDO $pdo): ?array
    {
        $sid = self::sid();
        return Session::takeFlash($pdo, $sid);
    }

    public static function flashLesen(PDO $pdo): array
    {
        $flash = self::kontoFlashLesen($pdo);
        if (is_array($flash) && array_key_exists('banner_msg', $flash)) {
            return array(
                'msg'   => (string)$flash['banner_msg'],
                'n'     => isset($flash['banner_n']) ? (int)$flash['banner_n'] : 0,
                'name'  => isset($flash['banner_name']) ? (string)$flash['banner_name'] : '',
                'konto' => null,
            );
        }
        return array('msg' => '', 'n' => 0, 'name' => '', 'konto' => $flash);
    }

    public static function requireSession(PDO $pdo): array
    {
        $sid = self::sid();
        $chk = Session::check($pdo, $sid, time());
        if (!self::sessionOk($chk)) {
            header('Location: login.php');
            exit;
        }
        self::$updatePdo = $pdo;
        return $chk;
    }

    private static function updateHinweis(array $user): string
    {
        if (self::$updatePdo === null || !isset($user['id'])) {
            return '';
        }
        try {
            require_once __DIR__ . '/UpdateHinweis.php';
            return UpdateHinweis::html(self::$updatePdo, (int)$user['id'],
                isset($_COOKIE['fm_upd_weg']) ? (string)$_COOKIE['fm_upd_weg'] : '',
                isset($user['rolle']) ? (string)$user['rolle'] : null);
        } catch (\Throwable $e) {
            return '';
        }
    }

    public static function csrfToken(string $sid): string
    {
        return hash('sha256', 'fm-csrf|' . $sid);
    }

    public static function csrfGleich(string $soll, string $ist): bool
    {
        return $ist !== '' && hash_equals($soll, $ist);
    }

    public static function sid(): string
    {
        return isset($_COOKIE[self::SID_COOKIE]) ? (string)$_COOKIE[self::SID_COOKIE] : '';
    }

    private static function currentTheme(): string
    {
        if (isset($_COOKIE[self::THEME_COOKIE]) && $_COOKIE[self::THEME_COOKIE] === 'dark') {
            return 'dark';
        }
        return 'light';
    }

    public static function iconSvg(int $groesse = 44, string $farbe = 'currentColor'): string
    {
        static $cache = array();
        $schluessel = $groesse . ':' . $farbe;
        if (isset($cache[$schluessel])) {
            return $cache[$schluessel];
        }
        $inhalt = @file_get_contents(__DIR__ . '/../../icons/icon-transparent.svg');
        if ($inhalt === false) {
            $cache[$schluessel] = '';
            return $cache[$schluessel];
        }
        $inhalt = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $inhalt);
        $inhalt = preg_replace('/ width="512" height="512"/', '', $inhalt, 1);
        $inhalt = str_replace(
            '<svg ',
            '<svg width="' . $groesse . '" height="' . $groesse . '" style="display:block;flex:none" ',
            $inhalt
        );

        $inhalt = str_replace('#08120B', $farbe, $inhalt);
        $cache[$schluessel] = $inhalt;
        return $cache[$schluessel];
    }

    public static function faviconLink(): string
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $inhalt = @file_get_contents(__DIR__ . '/../../icons/favicon.svg');
        if ($inhalt === false) {
            $cache = '';
            return $cache;
        }
        $cache = '<link rel="icon" type="image/svg+xml" href="data:image/svg+xml;base64,'
            . base64_encode($inhalt) . '">' . "\n";
        return $cache;
    }

    public static function deviceIconSvg(string $datei, int $groesse = 20): string
    {
        static $cache = array();
        $schluessel = $datei . ':' . $groesse;
        if (isset($cache[$schluessel])) {
            return $cache[$schluessel];
        }
        $inhalt = @file_get_contents(__DIR__ . '/../../icons/' . $datei . '.svg');
        if ($inhalt === false) {
            $cache[$schluessel] = '';
            return $cache[$schluessel];
        }
        $inhalt = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $inhalt);
        $inhalt = str_replace(
            '<svg ',
            '<svg width="' . $groesse . '" height="' . $groesse . '" style="display:block" ',
            $inhalt
        );
        $cache[$schluessel] = $inhalt;
        return $cache[$schluessel];
    }

    public static function assetSvgRoh(string $datei): string
    {
        static $cache = array();
        if (isset($cache[$datei])) {
            return $cache[$datei];
        }
        $inhalt = @file_get_contents(__DIR__ . '/../../icons/' . $datei);
        if ($inhalt === false) {
            $cache[$datei] = '';
            return $cache[$datei];
        }
        $cache[$datei] = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $inhalt);
        return $cache[$datei];
    }

    public static function aktionIconSvg(string $pfade): string
    {
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
            . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
            . $pfade . '</svg>';
    }

    public static function iconDownload(): string
    {
        return self::aktionIconSvg('<path d="M12 3v12"/><path d="M7 10l5 5 5-5"/><path d="M4 19h16"/>');
    }

    public static function iconUpload(): string
    {
        return self::aktionIconSvg('<path d="M12 21V9"/><path d="M7 14l5-5 5 5"/><path d="M4 5h16"/>');
    }

    public static function iconKamera(): string
    {
        return self::aktionIconSvg(
            '<path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>'
            . '<circle cx="12" cy="13" r="4"/>'
        );
    }

    public static function iconBereichZoom(): string
    {
        return self::aktionIconSvg('<rect x="3" y="3" width="18" height="18" rx="1" stroke-dasharray="3 3"/>');
    }

    public static function iconZuruecksetzen(): string
    {
        return self::aktionIconSvg('<path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/>');
    }

    public static function iconUndo(): string
    {
        return self::aktionIconSvg('<path d="M3 4v6h6"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L3 10"/>');
    }

    public static function iconAktualisieren(): string
    {
        return self::aktionIconSvg(
            '<path d="M23 4v6h-6"/><path d="M1 20v-6h6"/>'
            . '<path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10"/>'
            . '<path d="M20.49 15a9 9 0 0 1-14.85 3.36L1 14"/>'
        );
    }

    public static function iconUpdate(): string
    {
        return self::aktionIconSvg(
            '<path d="M23 4v6h-6"/><path d="M1 20v-6h6"/>'
            . '<path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10"/>'
            . '<path d="M20.49 15a9 9 0 0 1-14.85 3.36L1 14"/>'
        );
    }

    public static function alleFreigabenKnopf(string $attr): string
    {
        return '<button type="button" class="fm-btn-alle-freigaben"' . $attr . ' hidden>'
            . self::iconTeilen() . '<span>' . self::esc(Lang::t('freigabe.alle_loeschen')) . '</span></button>' . "\n";
    }

    public static function iconTeilen(): string
    {
        return self::aktionIconSvg(
            '<path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/>'
            . '<polyline points="16 6 12 2 8 6"/><line x1="12" y1="2" x2="12" y2="15"/>'
        );
    }

    public static function iconSanduhr(): string
    {
        return self::aktionIconSvg(
            '<path d="M6 3h12"/><path d="M6 21h12"/>'
            . '<path d="M6 3c0 5 5 5 5 9c0 4-5 4-5 9"/>'
            . '<path d="M18 3c0 5-5 5-5 9c0 4 5 4 5 9"/>'
        );
    }

    public static function iconTrash(): string
    {
        return self::aktionIconSvg(
            '<path d="M3 6h18"/>'
            . '<path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>'
            . '<path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>'
            . '<path d="M10 11v6"/><path d="M14 11v6"/>'
        );
    }

    public static function iconEdit(): string
    {
        return self::aktionIconSvg(
            '<path d="M12 20h9"/>'
            . '<path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"/>'
        );
    }

    public static function iconCopy(): string
    {
        return self::aktionIconSvg(
            '<path d="M11 9h9a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-9a2 2 0 0 1-2-2v-9a2 2 0 0 1 2-2z"/>'
            . '<path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>'
        );
    }

    public static function iconSave(): string
    {
        return self::aktionIconSvg(
            '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>'
            . '<path d="M17 21v-8H7v8"/>'
            . '<path d="M7 3v5h8"/>'
        );
    }

    public static function iconEye(): string
    {
        return self::aktionIconSvg(
            '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>'
            . '<circle cx="12" cy="12" r="3"/>'
        );
    }

    public static function iconChevronUnten(): string
    {
        return self::aktionIconSvg('<path d="M6 9l6 6 6-6"/>');
    }

    public static function iconChevronLinks(): string
    {
        return self::aktionIconSvg('<path d="M15 6l-6 6 6 6"/>');
    }

    public static function iconChevronRechts(): string
    {
        return self::aktionIconSvg('<path d="M9 6l6 6-6 6"/>');
    }

    public static function iconPlus(): string
    {
        return self::aktionIconSvg('<path d="M12 5v14"/><path d="M5 12h14"/>');
    }

    public static function iconBild(): string
    {
        return self::aktionIconSvg(
            '<rect x="3" y="4" width="18" height="16" rx="2"/>'
            . '<circle cx="8.5" cy="9.5" r="1.5"/>'
            . '<path d="M21 16l-5-5-6 6-3-3-4 4"/>'
        );
    }

    public static function shareKopf(
        string $partnerName, string $titel, string $unter, string $werkzeug = '', string $mitte = ''
    ): string {
        $html = '<header class="fm-share-kopf">' . "\n";
        $html .= '<div class="fm-share-marke">' . self::iconSvg(28) . '<span>SmartFleet</span></div>' . "\n";

        if ($mitte !== '') {
            $html .= $mitte;
        }
        if ($partnerName !== '') {
            $html .= '<div class="fm-share-partner">' . self::esc($partnerName) . '</div>' . "\n";
        }
        $html .= '<div class="fm-share-kopf-rechts">' . "\n";
        $teile = array();
        if ($titel !== '') { $teile[] = $titel; }
        if ($unter !== '') { $teile[] = $unter; }
        if (count($teile) > 0) {
            $html .= '<h1 class="fm-share-titel">' . self::esc(implode(' · ', $teile)) . '</h1>' . "\n";
        }
        if ($werkzeug !== '') {
            $html .= '<div class="fm-share-werkzeug">' . $werkzeug . '</div>' . "\n";
        }
        $html .= '</div>' . "\n";
        $html .= '</header>' . "\n";
        return $html;
    }

    public static function iconX(): string
    {
        return self::aktionIconSvg('<path d="M6 6l12 12"/><path d="M18 6L6 18"/>');
    }

    public static function iconStift(): string
    {
        return self::aktionIconSvg(
            '<path d="M12 20h9"/>'
            . '<path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>'
        );
    }

    public static function iconUnlock(): string
    {
        return self::aktionIconSvg(
            '<path d="M5 11h14a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2z"/>'
            . '<path d="M7 11V7a5 5 0 0 1 9.9-1"/>'
        );
    }

    public static function iconMond(): string
    {
        return self::aktionIconSvg('<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9z"/>');
    }

    public static function iconSonne(): string
    {
        return self::aktionIconSvg(
            '<circle cx="12" cy="12" r="4"/>'
            . '<path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2'
            . 'M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>'
        );
    }

    public static function iconCheck(): string
    {
        return self::aktionIconSvg('<path d="M20 6 9 17l-5-5"/>');
    }

    public static function iconLock(): string
    {
        return self::aktionIconSvg(
            '<path d="M5 11h14a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2z"/>'
            . '<path d="M7 11V7a5 5 0 0 1 10 0v4"/>'
        );
    }

    public static function iconHash(): string
    {
        return self::aktionIconSvg('<path d="M9 3 7 21"/><path d="M17 3l-2 18"/><path d="M4 9h16"/><path d="M3 15h16"/>');
    }

    public static function iconZahnrad(): string
    {
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
            . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<circle cx="12" cy="12" r="3"></circle>'
            . '<path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 '
            . '1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 '
            . '1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>'
            . '</svg>';
    }

    private static function nav(string $aktiv, array $user): string
    {
        $out = '';
        foreach (self::$navItems as $key => $eintrag) {

            if ($eintrag['mindestrolle'] !== null && !Rollen::darf($user, $eintrag['mindestrolle'])) {
                continue;
            }
            $cls = 'fm-nav-item' . ($key === $aktiv ? ' fm-nav-item-active' : '');
            $href = ($key === 'fleet') ? 'index.php' : ($key . '.php');
            $out .= '<a class="' . $cls . '" href="' . self::esc($href) . '">'
                . self::esc(Lang::t($eintrag['lang'])) . '</a>' . "\n";
        }
        return $out;
    }
}
