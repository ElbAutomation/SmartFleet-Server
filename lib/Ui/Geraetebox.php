<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Fleet.php';
require_once __DIR__ . '/../Lang.php';

final class Geraetebox
{
    public static function badgeKlasse(string $zustand): string
    {
        switch ($zustand) {
            case 'ok':
                return 'fm-badge-ok';
            case 'warn':
                return 'fm-badge-warn';
            case 'error':
                return 'fm-badge-error';
            default:
                return 'fm-badge-off';
        }
    }

    public static function zustandLabel(string $zustand): string
    {
        switch ($zustand) {
            case 'ok':
                return \FM\Lang::t('common.zustand_ok');
            case 'warn':
                return \FM\Lang::t('common.zustand_warn');
            case 'error':
                return \FM\Lang::t('common.zustand_error');
            default:
                return \FM\Lang::t('common.zustand_info');
        }
    }

    public static function tileIcon(string $zustand): string
    {
        switch ($zustand) {
            case 'ok':
                return '&#10003;';
            case 'warn':
                return '!';
            case 'error':
                return '&#10005;';
            default:
                return 'i';
        }
    }

    public static function gruendeText(string $zustand, ?int $alterS, bool $reachable, int $fehlerN, int $warnN,
        bool $agent = false): string
    {
        if ($zustand === 'ok') {
            return '';
        }
        if ($zustand === 'info') {
            return \FM\Lang::t('site.grund_info');
        }
        $texte = array();
        if ($alterS !== null && $alterS > Fleet::STALE_S) {
            $texte[] = \FM\Lang::t('site.grund_heartbeat');
        } elseif (!$reachable) {
            $texte[] = \FM\Lang::t('site.grund_nicht_erreichbar');
        } elseif ($agent && $alterS !== null && $alterS > Fleet::VERZOEGERT_S) {

            $texte[] = \FM\Lang::t('site.verbindung_verzoegert');
        }
        if ($fehlerN > 0) {
            $texte[] = \FM\Lang::tAnzahl('fleet.grund_fehler', (int)$fehlerN);
        }
        if ($warnN > 0) {
            $texte[] = \FM\Lang::tAnzahl('fleet.grund_warn_meldung', (int)$warnN);
        }
        return implode("\n", $texte);
    }

    public static function statusbox(array $geraet, array $status, array $metaZeilen, string $zusatzHtml = ''): string
    {
        $titleAttr = ($status['gruende'] !== '') ? ' title="' . Layout::esc($status['gruende']) . '"' : '';
        $html  = '<div class="fm-systemstatus fm-systemstatus-' . $status['zustand'] . '"' . $titleAttr . '>' . "\n";
        $typDatei = $geraet['ist_loxberry'] ? 'device-loxberry' : 'device-miniserver';
        $typLabel = $geraet['ist_loxberry']
            ? \FM\Lang::t('common.geraetetyp_loxberry')
            : \FM\Lang::t('common.geraetetyp_miniserver');

        if ($geraet['ist_loxberry'] && isset($geraet['agent_typ']) && $geraet['agent_typ'] === 'esp32') {
            $typDatei = 'device-gateway';
            $typLabel = \FM\Lang::t('common.geraetetyp_gateway');
        }
        $html .= '<span class="fm-systemstatus-typicon" title="' . Layout::esc($typLabel) . '">'
            . Layout::deviceIconSvg($typDatei, 56) . '</span>' . "\n";
        $html .= '<div class="fm-systemstatus-label">' . Layout::esc(\FM\Lang::t('common.label_zustand')) . '</div>' . "\n";
        $html .= '<div class="fm-systemstatus-mitte">' . "\n";
        $html .= '<span class="fm-systemstatus-icon" aria-hidden="true">' . self::tileIcon($status['zustand']) . '</span>' . "\n";
        $html .= '<span class="fm-systemstatus-text">' . Layout::esc(self::zustandLabel($status['zustand'])) . '</span>' . "\n";
        $html .= '<div class="fm-systemstatus-meta">' . "\n";
        foreach ($metaZeilen as $z) {

            $wert = !empty($z[2]) ? $z[1] : Layout::esc($z[1]);
            $html .= '<p>' . Layout::esc($z[0]) . ': <strong>' . $wert . '</strong></p>' . "\n";
        }

        $html .= $zusatzHtml;
        $html .= '</div>' . "\n";
        $html .= '</div>' . "\n";
        $html .= '</div>' . "\n";
        return $html;
    }
}
