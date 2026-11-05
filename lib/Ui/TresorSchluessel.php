<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use FM\Lang;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Popup.php';
require_once __DIR__ . '/../Lang.php';

final class TresorSchluessel
{
    const ID = 'fm-tresor-schluessel-modal';

    public static function popup(string $csrf): string
    {
        $attr = ' data-csrf="' . Layout::esc($csrf) . '"';
        foreach (array('falsch', 'passt_nicht', 'kein_tresor', 'fehler') as $k) {
            $attr .= ' data-l-' . str_replace('_', '-', $k) . '="' . Layout::esc(Lang::t('tresordl.' . $k)) . '"';
        }
        $auge = Layout::esc(Lang::t('site.vault_anzeigen'));

        $inhalt = '<p class="fm-pop-untertitel" data-tresordl-untertitel hidden></p>' . "\n"
            . '<form class="fm-pop-felder" autocomplete="off"><label class="fm-pop-feld-oben"><span>'
            . Layout::esc(Lang::t('site.vault_passwort')) . ' ' . Popup::pflicht() . '</span>'
            . '<span class="fm-pop-kombi"><input type="password" id="fm-tresordl-pw" autocomplete="new-password" data-pop-pflicht>'
            . '<button type="button" class="fm-btn-icon" data-pop-auge="fm-tresordl-pw" title="' . $auge . '" aria-label="' . $auge . '">'
            . Layout::iconEye() . '</button></span></label>'
            . '<p class="fm-form-help" data-tresordl-laeuft hidden>' . Layout::esc(Lang::t('tresordl.laeuft')) . '</p></form>' . "\n";
        $fuss = Popup::fuss('<button type="button" class="fm-btn" data-pop-absenden data-tresordl-los></button>');
        $k = Popup::karte(self::ID, '', $inhalt, $fuss, array(
            'breite' => 'klein',
            'titelAttr' => ' data-tresordl-titel',
            'overlayAttr' => $attr,
        ));

        return str_replace('" role="dialog" aria-modal="true">', '" role="dialog" aria-modal="true" style="height: 280px">', $k);
    }

    public static function skripte(bool $krypto = true): string
    {
        return ($krypto ? '<script src="assets/vault-krypto.js?v=' . Layout::assetVersion('vault-krypto.js') . '"></script>' . "\n" : '')
            . '<script src="assets/fm-tresor-schluessel.js?v=' . Layout::assetVersion('fm-tresor-schluessel.js') . '"></script>' . "\n";
    }

    public static function ausloeser(string $url, array $felder, string $siegel, string $siteId, string $titel, string $knopf, array $untertitel): string
    {
        $json = json_encode($felder, JSON_UNESCAPED_UNICODE);
        return ' data-tresordl-url="' . Layout::esc($url) . '"'
            . ' data-tresordl-felder="' . Layout::esc($json === false ? '{}' : $json) . '"'
            . self::siegelAttr($siegel, $siteId, $titel, $knopf, $untertitel);
    }

    public static function siegelAttr(string $siegel, string $siteId, string $titel, string $knopf, array $untertitel): string
    {
        return ' data-tresordl-siegel="' . Layout::esc($siegel) . '"'
            . ' data-tresordl-site="' . Layout::esc($siteId) . '"'
            . ' data-tresordl-titel="' . Layout::esc(Lang::t($titel)) . '"'
            . ' data-tresordl-knopf="' . Layout::esc(Lang::t($knopf)) . '"'
            . ' data-tresordl-ort="' . Layout::esc(isset($untertitel[0]) ? (string)$untertitel[0] : '') . '"'
            . ' data-tresordl-geraet="' . Layout::esc(isset($untertitel[1]) ? (string)$untertitel[1] : '') . '"';
    }
}
