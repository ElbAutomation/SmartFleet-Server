<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Meldungen.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Rollen.php';

final class Projekt
{

    public static $hochgeladenName = '';

    public static function bannerCustom(string $code): array
    {
        switch ($code) {
            case 'projekt_custom_hochgeladen':
                return array('klasse' => 'fm-banner-info', 'text' => self::$hochgeladenName !== ''
                    ? \FM\Lang::t('ms.projekt_custom_msg_hochgeladen_name', self::$hochgeladenName)
                    : \FM\Lang::t('ms.projekt_custom_msg_hochgeladen'));
            case 'projekt_custom_umbenannt':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('ms.projekt_custom_msg_umbenannt'));
            case 'projekt_custom_geloescht':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('ms.projekt_custom_msg_geloescht'));
            case 'projekt_custom_entsperrt':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('ms.projekt_custom_msg_entsperrt'));
            case 'projekt_custom_zurueckgezogen':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('ms.projekt_custom_msg_zurueckgezogen'));
            case 'projekt_custom_kopiert':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('ms.projekt_custom_msg_kopiert'));
            case 'gesperrt':
                return array('klasse' => 'fm-banner-warn', 'text' => \FM\Lang::t('ms.projekt_custom_msg_gesperrt'));
            case 'unbekannt':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('ms.projekt_custom_msg_unbekannt'));
            default:
                return array('klasse' => '', 'text' => '');
        }
    }

    public static function rendern(
        ?array $projekt, string $siteId, int $msno, array $custom, string $rolle, string $csrf, int $eigeneNutzerId = 0, bool $eigeneErlaubt = true
    ): void {
        echo '<h3 class="fm-projekt-abschnitt">' . Layout::esc(\FM\Lang::t('ms.projekt_ueberschrift')) . '</h3>' . "\n";
        echo '<p class="fm-form-help">' . Layout::esc(\FM\Lang::t('ms.projekt_hinweis')) . '</p>' . "\n";

        $istAdmin = \FM\Rollen::darf(array('rolle' => $rolle), 'administrator');
        $istInhaber = \FM\Rollen::darf(array('rolle' => $rolle), 'inhaber');

        if ($projekt === null) {
            echo '<p>' . Layout::esc(\FM\Lang::t('ms.projekt_keiner')) . '</p>' . "\n";
        } else {
            self::automatischeZeileRendern($projekt, $siteId, $msno, $istAdmin && $eigeneErlaubt, $csrf);
        }

        if ($istAdmin) {
            if ($eigeneErlaubt) {
                self::customTabelleRendern($custom, $siteId, $msno, $istInhaber, $csrf, $eigeneNutzerId);
            } else {
                echo '<h3 class="fm-projekt-abschnitt">' . Layout::esc(\FM\Lang::t('ms.projekt_custom_ueberschrift')) . '</h3>' . "\n";
                echo Layout::funktionHinweise(false, true, 'administrator');
            }
        }
    }

    private static function automatischeZeileRendern(array $projekt, string $siteId, int $msno, bool $istAdmin, string $csrf): void
    {
        $downloadHref = 'projekt-download.php?' . http_build_query(array('site' => $siteId, 'msno' => $msno));

        $zusatz = array();
        if (isset($projekt['config_version']) && $projekt['config_version'] !== null && $projekt['config_version'] !== '') {
            $zusatz['ms.projekt_firmware'] = (string)$projekt['config_version'];
        }
        if (isset($projekt['creator']) && $projekt['creator'] !== null && $projekt['creator'] !== '') {
            $zusatz['ms.projekt_creator'] = (string)$projekt['creator'];
        }
        if (isset($projekt['cust']) && $projekt['cust'] !== null && $projekt['cust'] !== '') {
            $zusatz['ms.projekt_cust'] = (string)$projekt['cust'];
        }

        echo '<table class="fm-table" id="projekt-tabelle"><thead><tr>'
            . '<th>' . Layout::esc(\FM\Lang::t('site.spalte_zeitpunkt')) . '</th>'
            . '<th class="fm-col-groesse">' . Layout::esc(\FM\Lang::t('site.spalte_groesse')) . '</th>';
        foreach (array_keys($zusatz) as $schluessel) {
            echo '<th>' . Layout::esc(\FM\Lang::t($schluessel)) . '</th>';
        }
        echo '<th data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_aktionen')) . '</th></tr></thead><tbody>' . "\n";
        echo '<tr>';
        echo '<td>' . Layout::zeit((int)$projekt['aktualisiert_at']) . '</td>';
        echo '<td class="fm-col-groesse fm-num">' . Layout::esc(Layout::groesse((int)$projekt['size'])) . '</td>';
        foreach ($zusatz as $wert) {
            echo '<td>' . Layout::esc($wert) . '</td>';
        }
        echo '<td>';
        echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref) . '" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '">' . Layout::iconSave() . '</a> ';
        echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref . '&sha256=1') . '" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_pruefsumme_herunterladen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_pruefsumme_herunterladen')) . '">' . Layout::iconHash() . '</a>';
        if ($istAdmin) {
            echo ' <form method="post" action="projekt-custom.php" style="display:inline">'
                . '<input type="hidden" name="aktion" value="kopie">'
                . '<input type="hidden" name="site" value="' . Layout::esc($siteId) . '">'
                . '<input type="hidden" name="msno" value="' . (string)$msno . '">'
                . '<input type="hidden" name="csrf" value="' . Layout::esc($csrf) . '">'
                . '<input type="hidden" name="tz_min" value="0" data-tz-offset>'
                . '<button type="submit" class="fm-btn-icon-aktion fm-btn-sekundaer" '
                . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_kopie_speichern')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_kopie_speichern')) . '">'
                . Layout::iconCopy() . '</button></form>';
        }
        echo '</td>';
        echo '</tr>' . "\n";
        echo '</tbody></table>' . "\n";
    }

    private static function customTabelleRendern(array $custom, string $siteId, int $msno, bool $istInhaber, string $csrf, int $eigeneNutzerId): void
    {
        echo '<h3 class="fm-projekt-abschnitt">' . Layout::esc(\FM\Lang::t('ms.projekt_custom_ueberschrift')) . '</h3>' . "\n";
        echo '<button type="button" class="fm-btn fm-btn-sekundaer fm-projekt-hochladen-knopf" data-modal-oeffnen="fm-projekt-custom-upload-modal" '
            . 'data-upload-site="' . Layout::esc($siteId) . '" data-upload-msno="' . (string)$msno . '" data-checkin-fuer="">'
            . Layout::esc(\FM\Lang::t('ms.projekt_custom_hochladen')) . '</button>' . "\n";

        if (empty($custom)) {
            echo '<p>' . Layout::esc(\FM\Lang::t('ms.projekt_custom_keine')) . '</p>' . "\n";
            return;
        }

        $statusOptionen = array(
            'frei'     => \FM\Lang::t('ms.projekt_custom_filter_frei'),
            'gesperrt' => \FM\Lang::t('ms.projekt_custom_filter_gesperrt'),
        );
        echo '<div class="fm-filter-block" data-filter-target="projekt-custom-tabelle">' . "\n";
        echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
        echo Meldungen::filterAuswahl(
            'status', \FM\Lang::t('ms.projekt_custom_filter_status'), $statusOptionen, \FM\Lang::t('common.alle')
        );
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '">' . Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">'
            . Layout::esc(\FM\Lang::t('site.filter_suche')) . '</span>' . "\n";
        echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
            . 'placeholder="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_filter_suche_platzhalter')) . '"></span></label>' . "\n";
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '">' . Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";

        echo '<table class="fm-table" id="projekt-custom-tabelle"><thead><tr>'
            . '<th data-sort-dir="desc">' . Layout::esc(\FM\Lang::t('site.spalte_zeitpunkt')) . '</th>'
            . '<th>' . Layout::esc(\FM\Lang::t('ms.projekt_custom_spalte_name')) . '</th>'
            . '<th class="fm-col-groesse">' . Layout::esc(\FM\Lang::t('site.spalte_groesse')) . '</th>'
            . '<th class="fm-col-firmware">' . Layout::esc(\FM\Lang::t('ms.projekt_firmware')) . '</th>'
            . '<th class="fm-col-ersteller">' . Layout::esc(\FM\Lang::t('ms.projekt_creator')) . '</th>'
            . '<th class="fm-col-kunde">' . Layout::esc(\FM\Lang::t('ms.projekt_cust')) . '</th>'
            . '<th class="fm-col-bemerkung">' . Layout::esc(\FM\Lang::t('ms.projekt_custom_spalte_bemerkung')) . '</th>'
            . '<th data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_aktionen')) . '</th></tr></thead><tbody>' . "\n";

        foreach ($custom as $zeile) {
            $gesperrtVon = isset($zeile['ausgecheckt_von']) && $zeile['ausgecheckt_von'] !== null
                ? (int)$zeile['ausgecheckt_von'] : null;
            $gesperrt = $gesperrtVon !== null;
            $vonMirGesperrt = $gesperrt && $eigeneNutzerId > 0 && $gesperrtVon === $eigeneNutzerId;

            $zeilenKlasse = $gesperrt ? ' class="fm-projekt-custom-gesperrt"' : '';

            $titelAttr = $gesperrt
                ? Layout::zeitTitel(\FM\Lang::t('ms.projekt_custom_gesperrt_hinweis',
                    (string)$zeile['ausgecheckt_email'], '{zeit}'), (int)$zeile['ausgecheckt_at'])
                : '';

            echo '<tr' . $zeilenKlasse . $titelAttr
                . ' data-status="' . ($gesperrt ? 'gesperrt' : 'frei') . '"'
                . ' data-projekt-custom-id="' . Layout::esc((string)$zeile['id']) . '">';
            echo '<td>' . Layout::zeit((int)$zeile['aktualisiert_at']) . '</td>';
            echo '<td>' . Layout::esc((string)$zeile['anzeigename']) . '</td>';
            echo '<td class="fm-col-groesse fm-num">' . Layout::esc(Layout::groesse((int)$zeile['size'])) . '</td>';
            echo '<td class="fm-col-firmware">' . (isset($zeile['config_version']) && $zeile['config_version'] !== null
                ? Layout::esc((string)$zeile['config_version']) : '') . '</td>';
            echo '<td class="fm-col-ersteller">' . (isset($zeile['creator']) && $zeile['creator'] !== null
                ? Layout::esc((string)$zeile['creator']) : '') . '</td>';
            echo '<td class="fm-col-kunde">' . (isset($zeile['cust']) && $zeile['cust'] !== null
                ? Layout::esc((string)$zeile['cust']) : '') . '</td>';
            echo '<td class="fm-col-bemerkung">' . (isset($zeile['bemerkung']) && $zeile['bemerkung'] !== null
                ? Layout::esc((string)$zeile['bemerkung']) : '') . '</td>';
            echo '<td>';
            self::customAktionenRendern(
                (string)$zeile['id'], $siteId, $msno, $gesperrt, $vonMirGesperrt, $istInhaber, $csrf,
                (string)$zeile['anzeigename'], isset($zeile['bemerkung']) ? (string)$zeile['bemerkung'] : '',
                isset($zeile['ausgecheckt_at']) ? (int)$zeile['ausgecheckt_at'] : 0,
                isset($zeile['ausgecheckt_email']) ? (string)$zeile['ausgecheckt_email'] : ''
            );
            echo '</td>';
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
    }

    private static function customAktionenRendern(
        string $id, string $siteId, int $msno, bool $gesperrt, bool $vonMirGesperrt, bool $istInhaber, string $csrf,
        string $anzeigename, string $bemerkung, int $ausgechecktAt = 0, string $ausgechecktEmail = ''
    ): void {
        $verstecktFelder = '<input type="hidden" name="id" value="' . Layout::esc($id) . '">'
            . '<input type="hidden" name="site" value="' . Layout::esc($siteId) . '">'
            . '<input type="hidden" name="msno" value="' . (string)$msno . '">'
            . '<input type="hidden" name="csrf" value="' . Layout::esc($csrf) . '">';

        if (!$gesperrt) {
            echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer fm-pc-frei fm-pc-auschecken-knopf" '
                . 'data-projekt-custom-id="' . Layout::esc($id) . '" data-projekt-custom-site="' . Layout::esc($siteId) . '" '
                . 'data-projekt-custom-msno="' . (string)$msno . '" data-projekt-custom-csrf="' . Layout::esc($csrf) . '" '
                . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_auschecken')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_auschecken')) . '">'
                . Layout::iconDownload() . '</button> ';
            echo '<span class="fm-pc-gesperrt-ich" hidden>';
            self::einCheckenKnopfRendern($id, $siteId, $msno, $anzeigename, 0, '');
            echo ' ';
            self::zurueckziehenFormularRendern($verstecktFelder);
            echo '</span> ';
        } elseif ($vonMirGesperrt) {
            echo '<span class="fm-pc-gesperrt-ich">';
            self::einCheckenKnopfRendern($id, $siteId, $msno, $anzeigename, $ausgechecktAt, $ausgechecktEmail);
            echo ' ';
            self::zurueckziehenFormularRendern($verstecktFelder);
            echo '</span> ';
        }

        $downloadHref = 'projekt-custom-download.php?' . http_build_query(array('site' => $siteId, 'id' => $id));
        echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref) . '" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '">' . Layout::iconSave() . '</a> ';
        echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref . '&sha256=1') . '" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_pruefsumme_herunterladen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_pruefsumme_herunterladen')) . '">' . Layout::iconHash() . '</a> ';

        if (!$gesperrt) {

            echo '<button type="button" class="fm-btn-icon-aktion fm-btn-loeschen fm-pc-frei" data-projekt-custom-loeschen '
                . 'data-projekt-custom-id="' . Layout::esc($id) . '" '
                . 'data-projekt-custom-name="' . Layout::esc($anzeigename) . '" '
                . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_loeschen')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_loeschen')) . '">'
                . Layout::iconTrash() . '</button> ';
        }

        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer fm-pc-bearbeiten-knopf" data-projekt-custom-bearbeiten '
            . 'data-projekt-custom-id="' . Layout::esc($id) . '" '
            . 'data-projekt-custom-name="' . Layout::esc($anzeigename) . '" '
            . 'data-projekt-custom-bemerkung="' . Layout::esc($bemerkung) . '" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_bearbeiten')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_bearbeiten')) . '">'
            . Layout::iconEdit() . '</button>';

        if ($gesperrt && !$vonMirGesperrt && $istInhaber) {
            echo ' <form method="post" action="projekt-custom.php" style="display:inline">'
                . $verstecktFelder . '<input type="hidden" name="aktion" value="entsperren">'
                . '<button type="submit" class="fm-btn-icon-aktion fm-btn-sekundaer" '
                . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_entsperren')) . '" '
                . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_entsperren')) . '">'
                . Layout::iconUnlock() . '</button></form>';
        }
    }

    private static function einCheckenKnopfRendern(string $id, string $siteId, int $msno, string $name = '', int $at = 0, string $email = ''): void
    {
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-modal-oeffnen="fm-projekt-custom-upload-modal" '
            . 'data-upload-site="' . Layout::esc($siteId) . '" data-upload-msno="' . (string)$msno . '" '
            . 'data-checkin-fuer="' . Layout::esc($id) . '" '
            . 'data-checkin-name="' . Layout::esc($name) . '" data-checkin-at="' . ($at > 0 ? (string)$at : '') . '" '
            . 'data-checkin-email="' . Layout::esc($email) . '" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_einchecken')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_einchecken')) . '">'
            . Layout::iconUpload() . '</button>';
    }

    private static function zurueckziehenFormularRendern(string $verstecktFelder): void
    {
        echo '<form method="post" action="projekt-custom.php" style="display:inline">'
            . $verstecktFelder . '<input type="hidden" name="aktion" value="zurueckziehen">'
            . '<button type="submit" class="fm-btn-icon-aktion fm-btn-sekundaer" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_zurueckziehen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_custom_zurueckziehen')) . '">'
            . Layout::iconUndo() . '</button></form>';
    }
}
