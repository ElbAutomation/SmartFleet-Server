<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use FM\Lang;
use FM\Version;
use PDO;

final class UpdateHinweis
{
    public static function html(PDO $pdo, int $userId, string $cookie): string
    {
        $st = $pdo->prepare('SELECT rolle FROM fm_puser WHERE id = ?');
        $st->execute(array($userId));
        if ((string)$st->fetchColumn() !== 'inhaber') {
            return '';
        }
        $v = $pdo->query("SELECT v FROM fm_meta WHERE k = 'update_index'")->fetchColumn();
        $liste = json_decode($v === false ? '[]' : (string)$v, true);
        if (!is_array($liste)) {
            return '';
        }
        $inst = Version::aktuell();
        $neu = '';
        foreach ($liste as $e) {
            if (isset($e['v']) && is_string($e['v']) && Version::gueltig($e['v']) && Version::vergleiche($e['v'], $inst) > 0
                && ($neu === '' || Version::vergleiche($e['v'], $neu) > 0)) {
                $neu = $e['v'];
            }
        }
        if ($neu === '' || $cookie === $neu) {
            return '';
        }
        return '<div class="fm-banner fm-banner-info" data-update-version="' . Layout::esc($neu) . '">'
            . Layout::esc(Lang::t('update.hinweis_banner', $neu)) . ' <a href="settings.php?tab=updates">'
            . Layout::esc(Lang::t('update.hinweis_link')) . '</a></div>' . "\n";
    }
}
