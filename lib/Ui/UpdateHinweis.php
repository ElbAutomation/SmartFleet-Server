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

require_once __DIR__ . '/../Meta.php';

final class UpdateHinweis
{

    public static function html(PDO $pdo, int $userId, string $cookie, ?string $rolle = null): string
    {
        if ($rolle === null) {
            $st = $pdo->prepare('SELECT rolle FROM fm_puser WHERE id = ?');
            $st->execute(array($userId));
            $rolle = (string)$st->fetchColumn();
        }
        if ($rolle !== 'inhaber') {
            return '';
        }
        $liste = json_decode(\FM\Meta::get($pdo, 'update_index') ?? '[]', true);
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
