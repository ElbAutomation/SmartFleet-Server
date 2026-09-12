<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use FM\Metrics;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/../Metrics.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Rollen.php';

final class Meldungen
{

    public static function geraetName(int $msno, array $namen): string
    {
        return isset($namen[$msno]) ? $namen[$msno] : \FM\Lang::t('site.geraet_unbekannt', $msno);
    }

    private static function quelleLabel(string $src): string
    {
        static $kanal = array(
            'ms_message'     => 'site.quelle_ms_message',
            'backup'         => 'site.quelle_backup',
            'enroll_rebind'  => 'site.quelle_enroll_rebind',
            'tunnel_url'     => 'site.quelle_tunnel',
            'tunnel_closed'  => 'site.quelle_tunnel',
            'healthcheck'    => 'site.quelle_healthcheck',
            'storage'        => 'site.quelle_storage',
            Metrics::EVENT_SRC_CPU      => 'site.quelle_ms_cpu',
            Metrics::EVENT_SRC_SPEICHER => 'site.quelle_ms_speicher',
            Metrics::EVENT_SRC_TEMP     => 'site.quelle_ms_temp',
        );
        return isset($kanal[$src]) ? \FM\Lang::t($kanal[$src]) : $src;
    }

    private static function sevBadgeKlasse(string $sev): string
    {
        switch ($sev) {
            case 'error':
                return 'fm-badge-error';
            case 'warn':
                return 'fm-badge-warn';
            case 'info':
                return 'fm-badge-info';
            default:
                return 'fm-badge-off';
        }
    }

    private static function sevLabel(string $sev): string
    {
        static $schluessel = array(
            'error' => 'common.zustand_error',
            'warn'  => 'common.zustand_warn',
            'info'  => 'common.zustand_info',
        );
        return isset($schluessel[$sev]) ? \FM\Lang::t($schluessel[$sev]) : $sev;
    }

    private static function sevRowKlasse(string $sev): string
    {
        switch ($sev) {
            case 'error':
                return 'fm-row-error';
            case 'warn':
                return 'fm-row-warn';
            case 'info':
                return 'fm-row-info';
            default:
                return '';
        }
    }

    private static function titelTeile(string $msg): array
    {
        $pos = strpos($msg, ':');
        if ($pos === false) {
            return array('titel' => $msg, 'untertitel' => '');
        }
        return array(
            'titel'      => trim(substr($msg, 0, $pos)),
            'untertitel' => trim(substr($msg, $pos + 1)),
        );
    }

    public static function filterAuswahl(string $feld, string $label, array $optionen, string $alleLabel): string
    {
        $html = '<label class="fm-form-label"><span class="fm-form-label-text">' . Layout::esc($label) . '</span>' . "\n";
        $html .= '<span class="fm-form-control"><select data-filter="' . Layout::esc($feld) . '">' . "\n";
        $html .= '<option value="">' . Layout::esc($alleLabel) . '</option>' . "\n";
        foreach ($optionen as $wert => $beschriftung) {
            $html .= '<option value="' . Layout::esc((string)$wert) . '">'
                . Layout::esc((string)$beschriftung) . '</option>' . "\n";
        }
        $html .= '</select></span></label>' . "\n";
        return $html;
    }

    private static function aktionIcon(string $aktion): string
    {
        switch ($aktion) {
            case 'quittieren':
                return '&#10003;';
            case 'quittierung_aufheben':
                return '&#8634;';
            default:
                return '&#10005;';
        }
    }

    private static function aktionFormular(
        string $siteId,
        array $e,
        string $aktion,
        string $label,
        string $csrf,
        string $klasse,
        string $confirmText = '',
        ?array $rueck = null
    ): string {
        $html = '<form method="post" action="action.php" class="fm-meldung-aktion-form">' . "\n";
        $html .= '<input type="hidden" name="site" value="' . Layout::esc($siteId) . '">' . "\n";
        $html .= '<input type="hidden" name="meldung_aktion" value="' . Layout::esc($aktion) . '">' . "\n";
        $html .= '<input type="hidden" name="meldung_sev" value="' . Layout::esc((string)$e['sev']) . '">' . "\n";
        $html .= '<input type="hidden" name="meldung_src" value="' . Layout::esc((string)$e['src']) . '">' . "\n";
        $html .= '<input type="hidden" name="meldung_msno" value="' . (int)$e['msno'] . '">' . "\n";
        $html .= '<input type="hidden" name="meldung_msg" value="' . Layout::esc((string)$e['msg']) . '">' . "\n";
        $html .= '<input type="hidden" name="csrf" value="' . Layout::esc($csrf) . '">' . "\n";
        if ($rueck !== null) {
            $html .= '<input type="hidden" name="rueckseite" value="' . Layout::esc((string)$rueck['seite']) . '">' . "\n";
            $html .= '<input type="hidden" name="msno" value="' . (int)$rueck['msno'] . '">' . "\n";
        }
        $onclick = ($confirmText !== '')
            ? ' onclick="return confirm(' . htmlspecialchars(json_encode($confirmText), ENT_QUOTES, 'UTF-8') . ')"'
            : '';
        $html .= '<button type="submit" class="fm-btn-icon-aktion ' . $klasse . '"' . $onclick
            . ' aria-label="' . Layout::esc($label) . '" title="' . Layout::esc($label) . '">'
            . self::aktionIcon($aktion) . '</button>' . "\n";
        $html .= '</form>' . "\n";
        return $html;
    }

    public static function banner(string $code, int $anzahl = 0): array
    {
        switch ($code) {
            case 'csrf':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_csrf'));
            case 'standort':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_standort'));
            case 'sitzung':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_sitzung'));
            case 'unvollstaendig':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_unvollstaendig'));
            case 'berechtigung':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_berechtigung'));
            case 'meldung_aktion':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_meldung_aktion'));
            case 'meldung_sev':
                return array('klasse' => 'fm-banner-danger', 'text' => \FM\Lang::t('site.msg_meldung_sev'));
            case 'meldung_quittieren':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('site.msg_meldung_quittiert'));
            case 'meldung_quittierung_aufheben':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('site.msg_meldung_quittierung_aufgehoben'));
            case 'meldung_loeschen':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('site.msg_meldung_geloescht'));
            case 'meldung_leer':
                return array('klasse' => 'fm-banner-warn', 'text' => \FM\Lang::t('site.msg_meldung_leer'));
            case 'meldung_quittieren_alle':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('site.msg_meldung_quittieren_alle', $anzahl));
            case 'meldung_loeschen_alle':
                return array('klasse' => 'fm-banner-info', 'text' => \FM\Lang::t('site.msg_meldung_loeschen_alle', $anzahl));
            default:
                return array('klasse' => '', 'text' => '');
        }
    }

    public static function rendern(
        array $meldungen,
        string $siteId,
        array $geraeteNamen,
        array $user,
        string $csrf,
        ?array $rueck = null
    ): void {
        if (empty($meldungen)) {
            echo '<p>' . Layout::esc(\FM\Lang::t('site.keine_meldungen')) . '</p>' . "\n";
            return;
        }

        $meldungenAktionErlaubt = \FM\Rollen::darf($user, 'administrator');

        $sevOptionen = array();
        $quelleOptionen = array();
        $geraetOptionen = array();
        $raumOptionen = array();
        foreach ($meldungen as $e) {
            $sevOptionen[(string)$e['sev']] = self::sevLabel((string)$e['sev']);
            $quelleOptionen[(string)$e['src']] = self::quelleLabel((string)$e['src']);
            $geraetOptionen[(int)$e['msno']] = self::geraetName((int)$e['msno'], $geraeteNamen);
            $raum = (isset($e['room']) && $e['room'] !== null && $e['room'] !== '') ? (string)$e['room'] : '-';
            $raumOptionen[$raum] = $raum;
        }

        echo '<div class="fm-filter-block" data-filter-target="meldungen-tabelle">' . "\n";
        echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
        echo self::filterAuswahl('sev', \FM\Lang::t('site.spalte_schwere'), $sevOptionen, \FM\Lang::t('common.alle'));
        echo self::filterAuswahl('quelle', \FM\Lang::t('site.spalte_quelle'), $quelleOptionen, \FM\Lang::t('common.alle'));
        echo self::filterAuswahl('geraet', \FM\Lang::t('site.spalte_geraet'), $geraetOptionen, \FM\Lang::t('common.alle'));
        echo self::filterAuswahl('raum', \FM\Lang::t('site.spalte_raum'), $raumOptionen, \FM\Lang::t('common.alle'));
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '">&#8634;</button>' . "\n";
        echo '</div>' . "\n";
        echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">'
            . Layout::esc(\FM\Lang::t('site.filter_suche')) . '</span>' . "\n";
        echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
            . 'placeholder="' . Layout::esc(\FM\Lang::t('site.filter_suche_platzhalter')) . '"></span></label>' . "\n";
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '">&#8634;</button>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";

        if ($meldungenAktionErlaubt) {
            echo '<div class="fm-meldung-sammel-zeile">' . "\n";
            echo '<form method="post" action="action.php" id="fm-meldung-sammel-form">' . "\n";
            echo '<input type="hidden" name="site" value="' . Layout::esc($siteId) . '">' . "\n";
            echo '<input type="hidden" name="csrf" value="' . Layout::esc($csrf) . '">' . "\n";
            echo '<input type="hidden" name="meldung_aktion" value="">' . "\n";
            echo '<input type="hidden" name="meldung_liste" value="">' . "\n";
            if ($rueck !== null) {
                echo '<input type="hidden" name="rueckseite" value="' . Layout::esc((string)$rueck['seite']) . '">' . "\n";
                echo '<input type="hidden" name="msno" value="' . (int)$rueck['msno'] . '">' . "\n";
            }
            echo '<button type="button" class="fm-btn fm-btn-erfolg" data-meldung-sammel="quittieren_alle">'
                . Layout::esc(\FM\Lang::t('site.meldung_alle_quittieren')) . '</button>' . "\n";
            echo '<button type="button" class="fm-btn fm-btn-loeschen" data-meldung-sammel="loeschen_alle" '
                . 'data-confirm="' . Layout::esc(\FM\Lang::t('site.meldung_alle_loeschen_sicher')) . '">'
                . Layout::esc(\FM\Lang::t('site.meldung_alle_loeschen')) . '</button>' . "\n";
            echo '</form>' . "\n";
            echo '</div>' . "\n";
        }

        echo '<table class="fm-table" id="meldungen-tabelle"><thead><tr>'
            . '<th class="fm-col-zeitpunkt">' . Layout::esc(\FM\Lang::t('site.spalte_zeitpunkt')) . '</th>'
            . '<th class="fm-col-zuletzt">' . Layout::esc(\FM\Lang::t('common.zuletzt_gesehen')) . '</th>'
            . '<th class="fm-col-schwere">' . Layout::esc(\FM\Lang::t('site.spalte_schwere')) . '</th>'
            . '<th class="fm-col-quelle">' . Layout::esc(\FM\Lang::t('site.spalte_quelle')) . '</th>'
            . '<th class="fm-col-geraet">' . Layout::esc(\FM\Lang::t('site.spalte_geraet')) . '</th>'
            . '<th class="fm-col-raum">' . Layout::esc(\FM\Lang::t('site.spalte_raum')) . '</th>'
            . '<th>' . Layout::esc(\FM\Lang::t('site.spalte_meldung')) . '</th>'
            . '<th class="fm-col-anzahl">' . Layout::esc(\FM\Lang::t('site.spalte_anzahl')) . '</th>'
            . '<th data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_aktionen')) . '</th></tr></thead><tbody>' . "\n";
        foreach ($meldungen as $e) {

            $letzteSeen = ($e['last_ts'] !== null) ? (int)$e['last_ts'] : (int)$e['ts'];

            $tooltipText = (isset($e['detail']) && $e['detail'] !== null && $e['detail'] !== '')
                ? (string)$e['detail'] : (string)$e['msg'];
            $detailAttr = ' title="' . Layout::esc($tooltipText) . '"';
            $geraetName = self::geraetName((int)$e['msno'], $geraeteNamen);
            $raum = (isset($e['room']) && $e['room'] !== null && $e['room'] !== '') ? (string)$e['room'] : '-';
            $istQuittiert = !empty($e['quittiert']);
            $titelTeile = self::titelTeile((string)$e['msg']);

            echo '<tr class="' . self::sevRowKlasse((string)$e['sev']) . '"'
                . ' data-sev="' . Layout::esc((string)$e['sev']) . '"'
                . ' data-quelle="' . Layout::esc((string)$e['src']) . '"'
                . ' data-geraet="' . Layout::esc((string)(int)$e['msno']) . '"'
                . ' data-raum="' . Layout::esc($raum) . '"'
                . ' data-msg-titel="' . Layout::esc($titelTeile['titel']) . '"'
                . ' data-msg-untertitel="' . Layout::esc($titelTeile['untertitel']) . '"'
                . ' data-beschreibung="' . Layout::esc($tooltipText) . '">';
            echo '<td class="fm-col-zeitpunkt">' . Layout::zeit((int)$e['ts']) . '</td>';
            echo '<td class="fm-col-zuletzt">' . Layout::zeit($letzteSeen) . '</td>';
            echo '<td class="fm-col-schwere"><span class="fm-badge ' . self::sevBadgeKlasse((string)$e['sev']) . '">'
                . Layout::esc(self::sevLabel((string)$e['sev'])) . '</span></td>';
            echo '<td class="fm-col-quelle">' . Layout::esc(self::quelleLabel((string)$e['src'])) . '</td>';
            echo '<td class="fm-col-geraet">' . Layout::esc($geraetName) . '</td>';
            echo '<td class="fm-col-raum">' . Layout::esc($raum) . '</td>';

            echo '<td class="fm-td-meldung"' . $detailAttr . '>'
                . '<span class="fm-meldung-link">' . Layout::esc((string)$e['msg']) . '</span></td>';
            echo '<td class="fm-num fm-col-anzahl">' . (int)$e['n'] . '</td>';
            echo '<td class="fm-meldung-aktionen">';
            if ($meldungenAktionErlaubt) {
                if ($istQuittiert) {
                    echo self::aktionFormular(
                        $siteId, $e, 'quittierung_aufheben',
                        \FM\Lang::t('site.meldung_quittierung_aufheben'), $csrf, 'fm-btn-sekundaer', '', $rueck
                    );
                } else {
                    echo self::aktionFormular(
                        $siteId, $e, 'quittieren',
                        \FM\Lang::t('site.meldung_quittieren'), $csrf, 'fm-btn-erfolg', '', $rueck
                    );
                }
                echo self::aktionFormular(
                    $siteId, $e, 'loeschen',
                    \FM\Lang::t('site.meldung_loeschen'), $csrf, 'fm-btn-loeschen',
                    \FM\Lang::t('site.meldung_loeschen_sicher'), $rueck
                );
            } else {
                echo '-';
            }
            echo '</td>';
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";

        echo '<div class="fm-modal-overlay" id="fm-meldung-modal" hidden'
            . ' data-label-aufgetreten="' . Layout::esc(\FM\Lang::t('site.modal_aufgetreten')) . '">' . "\n";
        echo '<div class="fm-modal-karte" role="dialog" aria-modal="true">' . "\n";

        echo '<button type="button" class="fm-modal-schliessen" data-modal-schliessen '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.modal_schliessen')) . '"></button>' . "\n";
        echo '<div class="fm-modal-icon" data-modal-icon></div>' . "\n";
        echo '<h3 class="fm-modal-titel" data-modal-titel></h3>' . "\n";
        echo '<p class="fm-modal-untertitel" data-modal-untertitel></p>' . "\n";
        echo '<div class="fm-modal-meta">' . "\n";
        echo '<p data-modal-aufgetreten></p>' . "\n";
        echo '<p data-modal-geraet></p>' . "\n";
        echo '<p data-modal-raum></p>' . "\n";
        echo '</div>' . "\n";
        echo '<p class="fm-modal-beschreibung" data-modal-beschreibung></p>' . "\n";
        if ($meldungenAktionErlaubt) {
            echo '<div class="fm-modal-aktionen">' . "\n";
            echo '<button type="button" class="fm-modal-aktion-zeile fm-modal-aktion-erfolg" data-modal-aktion="erfolg"></button>' . "\n";
            echo '<button type="button" class="fm-modal-aktion-zeile fm-modal-aktion-loeschen" data-modal-aktion="loeschen">'
                . Layout::esc(\FM\Lang::t('site.meldung_loeschen')) . '</button>' . "\n";
            echo '</div>' . "\n";
        }
        echo '</div>' . "\n";
        echo '</div>' . "\n";
    }
}
