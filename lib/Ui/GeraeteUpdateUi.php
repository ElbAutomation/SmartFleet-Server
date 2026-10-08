<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM\Ui;

use FM\Lang;
use PDO;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Popup.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Rollen.php';
require_once __DIR__ . '/../GeraeteUpdate.php';

final class GeraeteUpdateUi
{
    const POPUP_ID = 'fm-geraete-update-modal';

    public static function fuerSeite(PDO $pdo, array $user, array $site, string $csrf, int $msno = 0): ?array
    {

        $neu = \FM\GeraeteUpdate::verfuegbarFuerSite($pdo, $site);
        if ($neu === null) {
            return null;
        }
        $gateway = isset($site['agent_typ']) && $site['agent_typ'] === 'esp32';
        $installiert = $gateway
            ? (isset($site['loxberry_version']) ? (string)$site['loxberry_version'] : '')
            : (isset($site['agent_version']) ? (string)$site['agent_version'] : '');
        $typ = $gateway ? 'firmware_update' : 'plugin_update';
        $knopf = \FM\Rollen::darfAmStandort($user, (string)$site['id'], 'administrator', $pdo);
        return array(
            'neu' => $neu, 'installiert' => $installiert, 'knopf' => $knopf, 'typ' => $typ,
            'popup' => $knopf ? self::popup((string)$site['id'], $typ, $installiert, $neu, $csrf, $msno) : '',
        );
    }

    public static function knopf(): string
    {
        return '<button type="button" class="fm-btn" data-modal-oeffnen="' . self::POPUP_ID . '">'
            . Layout::esc(Lang::t('geraeteupdate.knopf')) . '</button>';
    }

    public static function popup(string $siteId, string $typ, string $installiert, string $neu, string $csrf, int $msno = 0): string
    {
        $esc = function (string $s): string { return Layout::esc($s); };

        $versteckt = '<input type="hidden" name="site" value="' . $esc($siteId) . '">'
            . '<input type="hidden" name="typ" value="' . $esc($typ) . '">'
            . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">'
            . '<input type="hidden" name="rueckseite" value="miniserver">'
            . '<input type="hidden" name="msno" value="' . $msno . '">';
        $ablauf = Lang::t($typ === 'firmware_update' ? 'geraeteupdate.ablauf_gateway' : 'geraeteupdate.ablauf_plugin');
        $titel = Lang::t($typ === 'firmware_update' ? 'geraeteupdate.titel_gateway' : 'geraeteupdate.titel_plugin');
        return Popup::formularKlein(self::POPUP_ID, $titel,
            array(
                array(Lang::t('geraeteupdate.ablauf'), Popup::hinweis($esc($ablauf)), false),
                array(Lang::t('geraeteupdate.installiert'), Popup::hinweis($esc($installiert !== '' ? $installiert : '-')), false),
                array(Lang::t('geraeteupdate.neu'), Popup::hinweis($esc($neu)), false),
            ),
            Lang::t('geraeteupdate.knopf'), '',
            array(
                'formAttr' => ' method="post" action="action.php" id="fm-geraete-update-form"',
                'versteckt' => $versteckt,
                'submit' => 'fm-geraete-update-form',
            ));
    }
}
