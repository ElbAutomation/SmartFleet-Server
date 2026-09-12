<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/../Lang.php';

final class Projekt
{
    public static function rendern(?array $projekt, string $siteId, int $msno): void
    {

        echo '<p class="fm-form-help">' . Layout::esc(\FM\Lang::t('ms.projekt_hinweis')) . '</p>' . "\n";

        if ($projekt === null) {
            echo '<p>' . Layout::esc(\FM\Lang::t('ms.projekt_keiner')) . '</p>' . "\n";
            return;
        }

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
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_herunterladen')) . '">' . Layout::iconDownload() . '</a> ';
        echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref . '&sha256=1') . '" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('ms.projekt_pruefsumme_herunterladen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('ms.projekt_pruefsumme_herunterladen')) . '">' . Layout::iconHash() . '</a>';
        echo '</td>';
        echo '</tr>' . "\n";
        echo '</tbody></table>' . "\n";
    }
}
