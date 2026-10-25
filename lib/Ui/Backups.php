<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Meldungen.php';
require_once __DIR__ . '/TresorSchluessel.php';
require_once __DIR__ . '/../Lang.php';

final class Backups
{

    private static function iconDownload(): string
    {
        return Layout::iconDownload();
    }

    private static function iconHash(): string
    {
        return Layout::iconHash();
    }

    private static function checkZelle(bool $an): string
    {
        $label = \FM\Lang::t($an ? 'common.ja' : 'common.nein');
        return '<td class="fm-col-check"><span class="fm-haken' . ($an ? ' fm-haken-an' : '') . '" role="img" aria-label="'
            . Layout::esc($label) . '">' . ($an ? Layout::iconCheck() : '') . '</span></td>';
    }

    public static function rendern(array $backups, array $geraeteNamen, string $knopf = '', array $tresor = array()): void
    {
        $siteId = isset($tresor['site']) ? (string)$tresor['site'] : '';
        $ort = isset($tresor['ort']) ? (string)$tresor['ort'] : '';

        $ohneTresor = !empty($tresor) && empty($tresor['vorhanden']);
        if ($ohneTresor) {
            echo '<div class="fm-banner fm-banner-info fm-banner-fest">' . Layout::esc(\FM\Lang::t('site.backups_ohne_tresor'))
                . (!empty($tresor['inhaber']) ? ' <a href="settings.php?tab=standort">' . Layout::esc(\FM\Lang::t('ms.projekt_tresor_einrichten')) . '</a>' : '')
                . '</div>' . "\n";
        }
        echo '<div class="fm-charts-werkzeug fm-backups-werkzeug"><div class="fm-charts-werkzeug-links">'
            . ($ohneTresor ? '' : '<p class="fm-form-help">' . \FM\Lang::t('site.backups_hinweis') . '</p>') . '</div>'
            . ($knopf !== '' ? '<div class="fm-charts-werkzeug-rechts">' . $knopf . '</div>' : '') . '</div>' . "\n";

        if (empty($backups)) {
            echo '<p>' . Layout::esc(\FM\Lang::t('site.keine_backups')) . '</p>' . "\n";
            return;
        }

        $geraetOptionen = array();
        foreach ($backups as $b) {
            $geraetOptionen[(int)$b['msno']] = Meldungen::geraetName((int)$b['msno'], $geraeteNamen);
        }
        $jaNeinOptionen = array('ja' => \FM\Lang::t('common.ja'), 'nein' => \FM\Lang::t('common.nein'));
        echo '<div class="fm-filter-block" data-filter-target="backups-tabelle">' . "\n";
        echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
        echo Meldungen::filterAuswahl(
            'miniserver', \FM\Lang::t('ms.spalte_miniserver'), $geraetOptionen, \FM\Lang::t('common.alle')
        );
        echo Meldungen::filterAuswahl(
            'statistiken', \FM\Lang::t('site.spalte_statistiken'), $jaNeinOptionen, \FM\Lang::t('common.alle')
        );
        echo Meldungen::filterAuswahl(
            'logs', \FM\Lang::t('site.spalte_logs'), $jaNeinOptionen, \FM\Lang::t('common.alle')
        );
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '">' . Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">'
            . Layout::esc(\FM\Lang::t('site.filter_suche')) . '</span>' . "\n";
        echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
            . 'placeholder="' . Layout::esc(\FM\Lang::t('site.backups_filter_suche_platzhalter')) . '"></span></label>' . "\n";
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '">' . Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";

        echo '<table class="fm-table" id="backups-tabelle"><thead><tr>'
            . '<th>' . Layout::esc(\FM\Lang::t('ms.spalte_miniserver')) . '</th>'
            . '<th class="fm-col-msno fm-num">' . Layout::esc(\FM\Lang::t('site.spalte_ms_nummer')) . '</th>'
            . '<th data-sort-dir="desc">' . Layout::esc(\FM\Lang::t('site.spalte_zeitpunkt')) . '</th>'
            . '<th class="fm-col-groesse">' . Layout::esc(\FM\Lang::t('site.spalte_groesse')) . '</th>'
            . '<th class="fm-col-dateien">' . Layout::esc(\FM\Lang::t('site.spalte_dateien')) . '</th>'
            . '<th class="fm-col-check" data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_system')) . '</th>'
            . '<th class="fm-col-check" data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_statistiken')) . '</th>'
            . '<th class="fm-col-check" data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_logs')) . '</th>'

            . '<th class="fm-col-ablage" data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_ablage')) . '</th>'
            . '<th data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_aktionen')) . '</th></tr></thead><tbody>' . "\n";
        foreach ($backups as $b) {
            $downloadHref = 'download.php?' . http_build_query(array('id' => (int)$b['id']));
            $scopeTeile = explode('+', (string)$b['scope']);
            $hatStats = in_array('stats', $scopeTeile, true);
            $hatLogs  = in_array('logs', $scopeTeile, true);
            echo '<tr data-miniserver="' . (int)$b['msno'] . '"'
                . ' data-statistiken="' . ($hatStats ? 'ja' : 'nein') . '"'
                . ' data-logs="' . ($hatLogs ? 'ja' : 'nein') . '">';
            echo '<td>' . Layout::esc(Meldungen::geraetName((int)$b['msno'], $geraeteNamen)) . '</td>';
            echo '<td class="fm-col-msno fm-num">' . (int)$b['msno'] . '</td>';
            echo '<td>' . Layout::zeit((int)$b['ts']) . '</td>';
            echo '<td class="fm-col-groesse fm-num">' . Layout::esc(Layout::groesse((int)$b['size'])) . '</td>';
            echo '<td class="fm-col-dateien fm-num">' . (int)$b['files'] . '</td>';
            echo self::checkZelle(true);
            echo self::checkZelle($hatStats);
            echo self::checkZelle($hatLogs);

            $siegel = isset($b['schluessel_tresor']) && is_string($b['schluessel_tresor']) ? $b['schluessel_tresor'] : '';
            if ($siegel !== '') {
                echo '<td class="fm-col-ablage"><span class="fm-badge fm-badge-ok fm-badge-schloss">' . Layout::iconLock()
                    . Layout::esc(\FM\Lang::t('site.ablage_verschluesselt')) . '</span></td>';
            } else {
                echo '<td class="fm-col-ablage"><span class="fm-badge fm-badge-off" title="'
                    . Layout::esc(\FM\Lang::t('site.ablage_ms_passwort_titel')) . '">'
                    . Layout::esc(\FM\Lang::t('site.ablage_ms_passwort')) . '</span></td>';
            }

            echo '<td>';
            $dlText = Layout::esc(\FM\Lang::t('site.backup_herunterladen'));
            $shaText = Layout::esc(\FM\Lang::t('site.backup_pruefsumme_herunterladen'));
            $geraet = Meldungen::geraetName((int)$b['msno'], $geraeteNamen);
            if ($siegel !== '') {
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer"'
                    . TresorSchluessel::ausloeser('download.php', array('id' => (string)(int)$b['id']), $siegel, $siteId,
                        'tresordl.titel_backup', 'tresordl.knopf_herunterladen', array($ort, $geraet))
                    . ' aria-label="' . $dlText . '" title="' . $dlText . '">' . self::iconDownload() . '</button> ';
            } else {
                echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref) . '" '
                    . 'aria-label="' . $dlText . '" title="' . $dlText . '">' . self::iconDownload() . '</a> ';
            }

            if ($siegel !== '' && (!isset($b['sha256_klar']) || $b['sha256_klar'] === null || $b['sha256_klar'] === '')) {
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer"'
                    . TresorSchluessel::ausloeser('download.php', array('id' => (string)(int)$b['id'], 'sha256' => '1'), $siegel, $siteId,
                        'tresordl.titel_pruefsumme', 'tresordl.knopf_herunterladen', array($ort, $geraet))
                    . ' aria-label="' . $shaText . '" title="' . $shaText . '">' . self::iconHash() . '</button>';
            } else {
                echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref . '&sha256=1') . '" '
                    . 'aria-label="' . $shaText . '" title="' . $shaText . '">' . self::iconHash() . '</a>';
            }
            echo '</td>';
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
    }
}
