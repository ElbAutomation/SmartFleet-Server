<?php
// Hinweis "SmartFleet X ist verfuegbar" oben auf jeder Seite, nur fuer
// Inhaber, bis die Version installiert ist (Spec 2026-09-28-server-updates,
// Abschnitt 7). Schliessen gilt je Version (Cookie fm_upd_weg, gesetzt von
// fm.js). Liest nur die zuletzt von GitHub gemerkte Version - kein Netz.
declare(strict_types=1);

namespace FM\Ui;

use FM\Lang;
use FM\Version;
use PDO;

require_once __DIR__ . '/../Meta.php';

final class UpdateHinweis
{
    /** $rolle aus der schon geladenen Nutzerzeile; null liest sie nach. */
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
        $neu = (string)(\FM\Meta::get($pdo, 'update_neueste') ?? '');
        if (!Version::gueltig($neu) || Version::vergleiche($neu, Version::aktuell()) <= 0) {
            return '';
        }
        if ($neu === '' || $cookie === $neu) {
            return '';
        }
        return '<div class="fm-banner fm-banner-info" data-update-version="' . Layout::esc($neu) . '">'
            . Layout::esc(Lang::t('update.hinweis_banner', $neu)) . ' <a href="settings.php?tab=updates">'
            . Layout::esc(Lang::t('update.hinweis_link')) . '</a></div>' . "\n";
    }
}
