<?php
declare(strict_types=1);

namespace FM\Ui;

use FM\Fernwartung;
use FM\Lang;
use PDO;

/**
 * Knopf "Fernwartung" im Seitenkopf (Standortseite, Seite des LoxBerry) und
 * das zugehoerige Popup. Referenz: Artefakt "Fernwartung-Popup" - Knopf K1,
 * Wartedarstellung W1. Die Logik steht in assets/fernwartung.js, die Daten
 * kommen aus ui/fernwartung-api.php.
 *
 * Ein Popup mit fester Hoehe fuer alle Zustaende (Start, Warten, Offen,
 * Fehler): die Teile werden ein- und ausgeblendet, die Karte bleibt gleich
 * gross (docs/projekt/popups.md, Regel 1).
 *
 * Nur fuer Administratoren am Standort - der Aufrufer prueft das
 * (FM\Rollen::darfAmStandort(..., 'administrator')), damit ein Betrachter
 * weder den Knopf noch das Popup im Quelltext bekommt.
 */
final class FernwartungPopup
{
    const ID = 'fm-fernwartung-modal';

    /**
     * Knopf und Popup als fertiges Markup fuer eine Seite (Standortseite,
     * Seite des LoxBerry), oder null: nur fuer Administratoren am Standort
     * und nur fuer einen aktiven Standort - ein deaktivierter nimmt keine
     * Verbindung an. Das Tresor-Symbol gibt es nur, wenn der Reiter
     * "Passwort Tresor" sichtbar ist und der Tresor eingerichtet wurde.
     *
     * @return array|null ['knopf' => string, 'popup' => string]
     */
    public static function fuerSeite(PDO $pdo, array $user, string $siteId, string $csrf, int $now, ?int $msno = null): ?array
    {
        // $msno: das Gateway (Spec 2026-10-06-mehrere-geraete) - seine
        // Kennung salzt das Tunnel-Passwort und die Challenge-Antwort. Ohne
        // Angabe (Standortseite) das einzige Gateway des Standorts - nach
        // "Gateway entfernen" ist das nicht unbedingt msno 0; bei mehreren
        // gibt es hier keinen Button.
        require_once __DIR__ . '/../Nummern.php';
        if ($msno === null) {
            $nummern = \FM\Nummern::geraeteNummern($pdo, $siteId);
            if (count($nummern) !== 1) {
                return null;
            }
            $msno = (int)$nummern[0];
        }
        $geraet = \FM\Nummern::geraetZuMsno($pdo, $siteId, $msno);
        if ($geraet === null && $msno === 0) {
            $geraet = $siteId;
        }
        if ($geraet === null) {
            return null;
        }
        $site = (new \FM\Store($pdo))->siteById($siteId, $geraet);
        if (empty($site) || $site['state'] !== 'active' || !\FM\Rollen::darfAmStandort($user, $siteId, 'administrator', $pdo)) {
            return null;
        }
        // Ein SmartFleet-Gateway (ESP32) hat keinen Tunnel: die Fernwartung
        // ist dort eine Diagnosesitzung per JSON-RPC (Spec 2026-10-11-esp32-p4b-fernwartung).
        $art = isset($site['agent_typ']) && $site['agent_typ'] === 'esp32' ? 'gateway' : 'loxberry';
        require_once __DIR__ . '/VaultApi.php';
        require_once __DIR__ . '/../Vault.php';
        $mitTresor = VaultApi::reiterSichtbar($pdo, $user, $siteId) && \FM\Vault::oeffentlich($pdo, $siteId) !== null;
        return array(
            'knopf' => self::knopf($pdo, $siteId, $now, $msno),
            'popup' => self::popup($siteId, (string)$site['name'], $csrf, $mitTresor, $msno, $geraet, $art),
        );
    }

    /** Knopf fuer den Seitenkopf, im Zustand beim Rendern. */
    public static function knopf(PDO $pdo, string $siteId, int $now, int $msno = 0): string
    {
        $z = Fernwartung::zustand($pdo, $siteId, $now, $msno);
        $aktiv = $z['zustand'] === 'offen' || $z['zustand'] === 'schliesst';
        $wartet = $z['zustand'] === 'oeffnet' || $z['zustand'] === 'schliesst';
        return '<button type="button" class="fm-btn fm-btn-geraet-link fm-fw-knopf'
            . ($aktiv ? ' fm-fw-knopf-aktiv' : '') . ($wartet ? ' fm-fw-knopf-wartet' : '') . '"'
            . ' data-modal-oeffnen="' . self::ID . '" data-fw-knopf data-fw-zustand="' . Layout::esc($z['zustand']) . '">'
            . '<span class="fm-fw-punkt" aria-hidden="true"></span>' . self::iconFernwartung()
            . '<span data-fw-knopf-text>' . Layout::esc(Lang::t($aktiv ? 'fernwartung.knopf_aktiv' : 'fernwartung.knopf')) . '</span>'
            . '</button>';
    }

    /**
     * Das Popup. $mitTresor: Tresor-Symbol am Passwortfeld (Lizenz, Leserecht
     * und ein eingerichteter Tresor - der Aufrufer entscheidet).
     */
    public static function popup(string $siteId, string $siteName, string $csrf, bool $mitTresor, int $msno = 0, ?string $geraet = null,
                                 string $art = 'loxberry'): string
    {
        // Kennung des Gateways fuer die Challenge-Antwort (FM::Tunnel salzt
        // mit ihr), Nummer fuer die API, Tresor-Schluessel seines Tunnel-
        // Passworts (Uebersetzung::vaultSchluesselEin()).
        $geraet = $geraet !== null ? $geraet : $siteId;
        $gw = $art === 'gateway';
        $tresorKey = $msno === 0 ? 'tunnel' : 'tunnel' . $msno;
        $t = function (string $k): string { return Layout::esc(Lang::t('fernwartung.' . $k)); };
        $texte = array();
        foreach (array('knopf', 'knopf_aktiv', 'starten', 'erneut', 'warten_oeffnen', 'warten_schliessen',
                       'schritt_abgeschickt', 'schritt_abgeholt', 'schritt_aufbau', 'schritt_beendet',
                       'noch_min', 'tresor_kein_eintrag', 'tresor_falsch', 'tresor_fehler', 'netz_fehler',
                       'kein_https', 'nicht_dauerhaft') as $k) {
            // Beim SmartFleet-Gateway die eigene Fassung, wo der Text den LoxBerry nennt.
            $texte[$k] = Lang::t('fernwartung.' . ($gw && Lang::hat('fernwartung.gw_' . $k) ? 'gw_' . $k : $k));
        }
        $json = json_encode($texte, JSON_UNESCAPED_UNICODE);

        $auge = function (string $id): string {
            $l = Layout::esc(Lang::t('site.vault_anzeigen'));
            return '<button type="button" class="fm-btn-icon" data-pop-auge="' . $id . '" title="' . $l . '" aria-label="' . $l . '">'
                . Layout::iconEye() . '</button>';
        };

        $i  = '<div class="fm-fw" data-fw data-fw-site="' . Layout::esc($siteId) . '" data-fw-csrf="' . Layout::esc($csrf) . '"'
            . ' data-fw-msno="' . $msno . '" data-fw-art="' . $art . '" data-fw-geraet="' . Layout::esc($geraet) . '" data-fw-tunnelkey="' . Layout::esc($tresorKey) . '"'
            . ' data-fw-krypto="assets/vault-krypto.js?v=' . Layout::esc(Layout::assetVersion('vault-krypto.js')) . '"'
            . ' data-fw-texte="' . Layout::esc($json === false ? '{}' : $json) . '">' . "\n";

        // Fehler: gross und deutlich oben im Popup (Nutzerwunsch), mit Kreuz.
        $i .= '<div class="fm-fw-fehler" data-fw-fehler role="alert" hidden>'
            . Layout::aktionIconSvg('<path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5M12 17.2h.01"/>')
            . '<div><p class="fm-fw-fehler-titel" data-fw-fehler-text></p>'
            . '<p class="fm-fw-fehler-zeit" data-fw-fehler-zeit></p></div>'
            . '<button type="button" class="fm-banner-close" data-fw-fehler-zu aria-label="' . Layout::esc(Lang::t('kopf.schliessen')) . '">'
            . Layout::iconX() . '</button></div>' . "\n";

        // Start: Passwort.
        $i .= '<div class="fm-fw-teil" data-fw-teil="start">' . "\n";
        // Eine Hinweiszeile oben (Popup-Regel 3), die mit dem Schalter
        // "dauerhaft" von blau auf gelb wechselt (Artefakt, Fassung S1).
        $i .= '<div class="fm-banner fm-banner-info fm-fw-hinweis" data-fw-hinweis="info"><span>' . $t($gw ? 'hinweis_gateway' : 'hinweis') . '</span></div>' . "\n";
        $i .= '<div class="fm-banner fm-banner-warn fm-fw-hinweis" data-fw-hinweis="dauerhaft" hidden><span>' . $t('hinweis_dauerhaft') . '</span></div>' . "\n";
        $i .= '<label class="fm-pop-feld-oben"><span>' . $t('passwort') . ' ' . Popup::pflicht() . '</span>'
            . '<span class="fm-pop-kombi"><input type="password" id="fm-fw-pw" autocomplete="new-password" spellcheck="false">'
            . $auge('fm-fw-pw');
        if ($mitTresor) {
            $i .= '<button type="button" class="fm-btn-icon fm-fw-tresor-knopf" data-fw-tresor title="' . $t('aus_tresor')
                . '" aria-label="' . $t('aus_tresor') . '">' . self::iconTresor() . '</button>';
        }
        $i .= '</span></label>' . "\n";
        $i .= '<label class="fm-fw-schalter">'
            . '<span class="fm-switch"><input type="checkbox" id="fm-fw-dauerhaft" data-fw-dauerhaft>'
            . '<span class="fm-switch-track"></span></span><span>' . $t('dauerhaft') . '</span></label>' . "\n";
        if ($mitTresor) {
            $i .= '<div class="fm-fw-master" data-fw-master hidden><hr class="fm-fw-trenn">'
                . '<label class="fm-pop-feld-oben"><span>' . $t('masterpasswort') . '</span>'
                . '<span class="fm-pop-kombi"><input type="password" id="fm-fw-master" autocomplete="new-password" spellcheck="false">'
                . $auge('fm-fw-master')
                . '<button type="button" class="fm-btn-icon" data-fw-entsperren title="' . $t('entsperren') . '" aria-label="'
                . $t('entsperren') . '">' . Layout::iconUnlock() . '</button></span></label></div>' . "\n";
        }
        $i .= '</div>' . "\n";

        // Warten (W1): Balken und drei Schritte mit Zeitpunkten.
        $i .= '<div class="fm-fw-teil fm-fw-warten" data-fw-teil="warten" hidden>' . "\n"
            . '<p class="fm-fw-warten-titel" data-fw-warten-titel></p>'
            . '<div class="fm-fw-balken" data-fw-balken><i></i></div>'
            . '<p class="fm-fw-warten-hinweis">' . $t('warten_hinweis') . '</p>'
            . '<ul class="fm-fw-schritte">';
        foreach (array('1', '2', '3') as $n) {
            $i .= '<li data-fw-schritt="' . $n . '"><span class="fm-fw-s">' . Layout::iconCheck() . '</span>'
                . '<span data-fw-schritt-text></span><span class="fm-fw-zeit" data-fw-schritt-zeit></span></li>';
        }
        $i .= '</ul></div>' . "\n";

        // Offen beim Gateway: die Sitzung laeuft im eigenen Tab (Spec 15),
        // hier wie beim LoxBerry ohne Adresse.
        if ($gw) {
            $i .= self::offenGateway($t, $siteName);
        } else {
            // Offen: Link, Kopieren, Zeiten.
            $i .= '<div class="fm-fw-teil" data-fw-teil="offen" hidden>' . "\n"
                . '<p class="fm-fw-offen-kopf" data-fw-offen-kopf>' . Layout::iconCheck() . '<span>' . $t('ist_offen') . '</span></p>'
                . '<div class="fm-banner fm-banner-warn fm-fw-hinweis" data-fw-offen-dauerhaft hidden><span>' . $t('offen_dauerhaft') . '</span></div>'
                . '<div class="fm-pop-feld-oben"><span>' . $t('adresse') . '</span>'
                . '<span class="fm-fw-link-zeile"><span class="fm-fw-link"><a data-fw-link href="#" target="_blank" rel="noopener noreferrer"></a></span>'
                . '<button type="button" class="fm-btn-icon" data-fw-kopieren title="' . Layout::esc(Lang::t('einstellungen.gemeinsam.kopieren_aria'))
                . '" aria-label="' . Layout::esc(Lang::t('einstellungen.gemeinsam.kopieren_aria')) . '">' . Layout::iconCopy() . '</button></span></div>'
                . Popup::wertliste(array(
                    array(Lang::t('fernwartung.geoeffnet'), '<span data-fw-geoeffnet></span>'),
                    array(Lang::t('fernwartung.schliesst_um'), '<span data-fw-ablauf></span>'),
                ))
                . '</div>' . "\n";
        }

        $i .= '</div>' . "\n";

        $fuss = Popup::fuss(
            '<button type="button" class="fm-btn" data-fw-starten disabled>' . self::iconFernwartung() . '<span data-fw-starten-text>'
                . $t('starten') . '</span></button>',
            '<button type="button" class="fm-btn fm-btn-danger" data-fw-beenden hidden>' . $t('beenden') . '</button>',
            '<button type="button" class="fm-btn fm-btn-sekundaer" data-modal-schliessen data-fw-schliessen hidden>'
                . Layout::esc(Lang::t('kopf.schliessen')) . '</button>'
            . ($gw ? '<button type="button" class="fm-btn" data-fw-sitzung hidden>' . self::iconTab() . '<span>' . $t('gw_sitzung_oeffnen') . '</span></button>' : '')
        );

        return Popup::karte(self::ID, Lang::t('fernwartung.titel'), $i, $fuss, array(
            'breite' => 'klein',
            'untertitel' => $siteName . ' · ' . ($gw ? Lang::t('fernwartung.gw_untertitel') : 'LoxBerry'),
            'meldung' => '',
        ));
    }

    /**
     * Teil "Offen" eines Gateways (Spec 15): wie beim LoxBerry, statt der
     * Adresse der Hinweis auf den Tab; "Sitzung oeffnen" steht unten.
     */
    private static function offenGateway(callable $t, string $siteName): string
    {
        return '<div class="fm-fw-teil" data-fw-teil="offen" hidden>' . "\n"
            . '<p class="fm-fw-offen-kopf" data-fw-offen-kopf>' . Layout::iconCheck() . '<span>' . $t('ist_offen') . '</span></p>'
            . '<div class="fm-banner fm-banner-warn fm-fw-hinweis" data-fw-offen-dauerhaft hidden><span>' . $t('offen_dauerhaft') . '</span></div>'
            . '<div class="fm-banner fm-banner-warn fm-fw-hinweis" data-fw-unterbrochen hidden><span>' . $t('gw_unterbrochen') . '</span></div>'
            . '<p class="fm-form-help fm-fw-tab-hinweis">' . Layout::esc(sprintf(Lang::t('fernwartung.gw_tab_hinweis'), $siteName)) . '</p>'
            . Popup::wertliste(array(
                array(Lang::t('fernwartung.geoeffnet'), '<span data-fw-geoeffnet></span>'),
                array(Lang::t('fernwartung.schliesst_um'), '<span data-fw-ablauf></span>'),
            ))
            . '</div>' . "\n";
    }

    /** Fenster mit Pfeil nach aussen - "in neuem Tab". */
    private static function iconTab(): string
    {
        return Layout::aktionIconSvg('<path d="M14 4h6v6"/><path d="M20 4 11 13"/><path d="M19 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h5"/>');
    }

    /** Skript des Popups (einmal je Seite). */
    public static function skripte(): string
    {
        return '<script src="assets/fm-tunnel.js?v=' . Layout::assetVersion('fm-tunnel.js') . '"></script>' . "\n"
            . '<script src="assets/fernwartung.js?v=' . Layout::assetVersion('fernwartung.js') . '"></script>' . "\n";
    }

    /** Monitor mit Pfeil nach aussen - "von aussen auf das Geraet". */
    public static function iconFernwartung(): string
    {
        return Layout::aktionIconSvg('<rect x="3" y="4" width="13" height="10" rx="1.5"/><path d="M7 18h5M9.5 14v4"/><path d="M14 9h7M18 6l3 3-3 3"/>');
    }

    private static function iconTresor(): string
    {
        return Layout::aktionIconSvg('<rect x="3" y="4" width="18" height="15" rx="2"/><circle cx="12" cy="11.5" r="3.3"/>'
            . '<path d="M12 8.2v1.2M12 13.6v1.2M8.7 11.5h1.2M14.1 11.5h1.2M6 19v1.5M18 19v1.5"/>');
    }
}
