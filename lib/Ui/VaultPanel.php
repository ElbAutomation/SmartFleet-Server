<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM\Ui;

use FM\Lang;
use FM\Rollen;

require_once __DIR__ . '/Popup.php';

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
        echo '<template id="fm-vault-icon-zuruecksetzen">' . Layout::iconZuruecksetzen() . '</template>' . "\n";
        echo '<div id="fm-vault-inhalt"></div>' . "\n";

        $schliessen = Layout::esc(Lang::t('kopf.schliessen'));

        $feld = function (string $f, string $typ, string $auto, bool $pflicht): string {
            return '<input type="' . $typ . '" data-vault-f="' . $f . '" autocomplete="' . $auto . '"' . ($pflicht ? ' data-pop-pflicht' : '') . '>';
        };
        $inhalt = '<form id="fm-vh-form" class="fm-form-row" autocomplete="off" data-vault-hinzu-form><div class="fm-pop-reiter-inhalt">'
            . Popup::abschnitt(Lang::t('site.vault_abschnitt_eintrag'), Popup::icon('text'))
            . Popup::zeile(Lang::t('site.vault_bezeichnung'), $feld('name', 'text', 'off', true), array('pflicht' => true))
            . Popup::zeile(Lang::t('site.vault_notiz'), '<textarea data-vault-f="note" rows="2"></textarea>', array('oben' => true))
            . Popup::abschnitt(Lang::t('site.vault_abschnitt_zugang'), Popup::icon('schloss'))
            . Popup::zeile(Lang::t('site.vault_benutzer'), $feld('user', 'text', 'off', false))
            . Popup::zeile(Lang::t('site.vault_kennwort'), '<span class="fm-pop-kombi">' . $feld('pass', 'password', 'new-password', true)
                . '<button type="button" class="fm-btn-icon" data-vault-auge title="' . $vl('anzeigen') . '" aria-label="' . $vl('anzeigen') . '">' . Layout::iconEye() . '</button>'
                . '<button type="button" class="fm-btn-icon" data-vault-wuerfel title="' . $vl('zufall') . '" aria-label="' . $vl('zufall') . '">' . Popup::icon('wuerfel') . '</button>'
                . '</span>', array('pflicht' => true))
            . '</div></form>' . "\n";
        echo Popup::karte('fm-vault-eintrag-modal', Lang::t('site.vault_eintrag_hinzufuegen'), $inhalt,
            Popup::fuss('<button type="submit" form="fm-vh-form" class="fm-btn" data-pop-absenden data-vault-senden>' . $vl('speichern') . '</button>'),
            array(
                'overlayAttr' => ' data-vault-popup="hinzu"',
                'titelAttr' => ' data-vault-hinzu-titel',
                'meldung' => Popup::meldung(' data-vault-status'),
            ));
        echo Popup::loeschabfrage('fm-vault-eintrag-loeschen-modal', array(
            'titel' => Lang::t('site.vault_eintrag_loeschen_titel'),
            'frage' => Lang::t('loeschen.frage_eintrag'),
            'knopf' => Lang::t('site.vault_endgueltig_loeschen'),
            'knopfAttr' => ' data-vault-loeschen-ja',
            'overlayAttr' => ' data-vault-popup="loeschen"',
        ));
        echo '</div>' . "\n";
        echo '</div>' . "\n";
    }

    public static function skripte(): void
    {
        echo '<script src="assets/vault-krypto.js?v=' . Layout::assetVersion('vault-krypto.js') . '"></script>' . "\n";
        echo '<script src="assets/vault-ui.js?v=' . Layout::assetVersion('vault-ui.js') . '"></script>' . "\n";
    }
}
