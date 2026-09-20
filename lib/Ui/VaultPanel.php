<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM\Ui;

use FM\Lang;
use FM\Rollen;

final class VaultPanel
{
    public static function rendern(array $site, array $user, string $csrf, bool $aktiv): void
    {
        $vl = function (string $k): string {
            return Layout::esc(Lang::t('site.vault_' . $k));
        };
        echo '<div class="fm-tabpanel' . ($aktiv ? ' fm-tabpanel-active' : '') . '" data-tabpanel="tresor">' . "\n";
        echo '<h3>' . $vl('h3') . '</h3>' . "\n";
        $labels = array('passwort', 'entsperren', 'sperren', 'falsches_passwort', 'fehler', 'nicht_lesbar',
            'anzeigen', 'kopieren', 'hinzufuegen', 'loeschen', 'loeschen_frage',
            'kein_tresor', 'leer', 'bezeichnung', 'benutzer', 'kennwort',
            'notiz', 'speichern', 'abbrechen', 'manipuliert', 'aktionen', 'neuer_tab', 'in_neuem_tab_geoeffnet',
            'eintrag_loeschen_frage', 'suche', 'suche_platzhalter', 'suche_zuruecksetzen', 'bearbeiten',
        'eintrag_hinzufuegen', 'eintrag_bearbeiten', 'automatisch', 'automatisch_titel', 'tunnel_name', 'tunnel_notiz');
        $attr = '';
        foreach ($labels as $k) {
            $attr .= ' data-l-' . str_replace('_', '-', $k) . '="' . $vl($k) . '"';
        }
        echo '<div id="fm-vault" data-site="' . Layout::esc((string)$site['id']) . '"'
            . ' data-csrf="' . Layout::esc($csrf) . '"'
            . ' data-rolle-admin="' . (Rollen::darf($user, 'administrator') ? '1' : '0') . '"'
            . $attr . '>' . "\n";
        echo '<template id="fm-vault-icon-eye">' . Layout::iconEye() . '</template>' . "\n";
        echo '<template id="fm-vault-icon-copy">' . Layout::iconCopy() . '</template>' . "\n";
        echo '<template id="fm-vault-icon-trash">' . Layout::iconTrash() . '</template>' . "\n";
        echo '<template id="fm-vault-icon-edit">' . Layout::iconEdit() . '</template>' . "\n";
        echo '<template id="fm-vault-icon-check">' . Layout::iconCheck() . '</template>' . "\n";
        echo '<div id="fm-vault-inhalt"></div>' . "\n";

        $schliessen = Layout::esc(Lang::t('kopf.schliessen'));
        $feldZeile = function (string $labelKey, string $f, string $typ, string $auto, bool $auge = false) use ($vl): string {
            $h = '<label class="fm-form-label"><span class="fm-form-label-text">' . $vl($labelKey) . '</span>'
                . '<span class="fm-form-control"><input type="' . $typ . '" data-vault-f="' . $f . '" autocomplete="' . $auto . '">';
            if ($auge) {
                $h .= '<button type="button" class="fm-btn-icon" data-vault-auge title="' . $vl('anzeigen') . '" aria-label="' . $vl('anzeigen') . '">'
                    . Layout::iconEye() . '</button>';
            }
            return $h . '</span></label>' . "\n";
        };
        echo '<div class="fm-modal-overlay" data-vault-popup="hinzu" hidden>' . "\n";
        echo '<div class="fm-modal-karte fm-modal-karte-breit fm-vault-einrichten-karte" data-vault-karte role="dialog" aria-modal="true">' . "\n";
        echo '<button type="button" class="fm-modal-schliessen" data-modal-schliessen aria-label="' . $schliessen . '"></button>' . "\n";
        echo '<h3 class="fm-modal-titel" data-vault-hinzu-titel>' . $vl('eintrag_hinzufuegen') . '</h3>' . "\n";
        echo '<div class="fm-vault-meldungsplatz"><div class="fm-banner fm-banner-danger" role="status" data-vault-status hidden></div></div>' . "\n";
        echo '<form class="fm-form-row fm-vault-einrichten-form" autocomplete="off" data-vault-hinzu-form>' . "\n";
        echo $feldZeile('bezeichnung', 'name', 'text', 'off');
        echo $feldZeile('benutzer', 'user', 'text', 'off');
        echo $feldZeile('kennwort', 'pass', 'password', 'new-password', true);
        echo $feldZeile('notiz', 'note', 'text', 'off');
        echo '<div class="fm-vault-einrichten-knoepfe fm-vault-senden"><button type="submit" class="fm-btn" data-vault-senden>' . $vl('speichern') . '</button></div>' . "\n";
        echo '</form>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";
        echo '<div class="fm-modal-overlay" data-vault-popup="loeschen" hidden>' . "\n";
        echo '<div class="fm-modal-karte" role="dialog" aria-modal="true">' . "\n";
        echo '<button type="button" class="fm-modal-schliessen" data-modal-schliessen aria-label="' . $schliessen . '"></button>' . "\n";
        echo '<h3 class="fm-modal-titel">' . $vl('eintrag_loeschen_titel') . '</h3>' . "\n";
        echo '<p class="fm-modal-beschreibung" data-vault-loeschen-text></p>' . "\n";
        echo '<div class="fm-modal-aktionen">' . "\n";
        echo '<button type="button" class="fm-modal-aktion-zeile fm-modal-aktion-loeschen" data-vault-loeschen-ja>' . $vl('endgueltig_loeschen') . '</button>' . "\n";
        echo '<button type="button" class="fm-modal-aktion-zeile" data-modal-schliessen>' . $vl('abbrechen') . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";
    }

    public static function skripte(): void
    {
        echo '<script src="assets/vault-krypto.js?v=' . Layout::assetVersion('vault-krypto.js') . '"></script>' . "\n";
        echo '<script src="assets/vault-ui.js?v=' . Layout::assetVersion('vault-ui.js') . '"></script>' . "\n";
    }
}
