<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM\Ui;

use FM\Audit;
use FM\Lizenz;
use FM\Rollen;
use FM\Store;
use FM\Vault;
use PDO;

final class VaultApi
{
    const MIN = array(
        'status' => 'betrachter_backup', 'lesen' => 'betrachter_backup',
        'manuell_setzen' => 'administrator', 'manuell_loeschen' => 'administrator',
        'einrichten' => 'inhaber', 'erneuern' => 'inhaber', 'entfernen' => 'inhaber',
        'neu_anfordern' => 'inhaber',
    );

    public static function reiterSichtbar(
        PDO $pdo, array $wer, string $siteId,
        ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null
    ): bool {
        if (!Rollen::darfAmStandort($wer, $siteId, 'betrachter_backup', $pdo)) {
            return false;
        }
        $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
        return Lizenz::hat($tier, 'tresor', $pfad, $signerPub32);
    }

    public static function einrichtenSichtbar(
        PDO $pdo, array $wer,
        ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null
    ): bool {
        if (!Rollen::darf($wer, 'inhaber')) {
            return false;
        }
        $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
        return Lizenz::hat($tier, 'tresor', $pfad, $signerPub32);
    }

    private static function auftragNeuAnfordern(PDO $pdo, string $siteId, bool $neu, string $identPub, int $now, array $wer): void
    {
        $idem = substr(hash('sha256', $siteId . '|vault_resend|' . ($neu ? 'neu:' . $identPub : 'manuell:' . intdiv($now, 300))), 0, 32);
        (new Store($pdo))->addJob($siteId, 'vault_resend', array('neu' => $neu), $idem, $now, Store::nutzerId($wer));
    }

    public static function entscheiden(
        PDO $pdo, array $chk, array $wer, string $siteId, string $aktion, array $daten, int $now,
        ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null
    ): array {
        $fehl = function (string $code): array { return array('ok' => false, 'code' => $code, 'data' => array()); };

        if (!Layout::sessionOk($chk)) {
            return $fehl('sitzung');
        }
        if (!isset(self::MIN[$aktion])) {
            return $fehl('ungueltig');
        }
        $site = (new Store($pdo))->siteById($siteId);
        if (empty($site) || !Rollen::darfAmStandort($wer, $siteId, 'betrachter_backup', $pdo)) {
            return $fehl('unbekannt');
        }
        if (!Rollen::darfAmStandort($wer, $siteId, self::MIN[$aktion], $pdo)) {
            return $fehl('berechtigung');
        }
        $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
        if (!Lizenz::hat($tier, 'tresor', $pfad, $signerPub32)) {
            return $fehl('lizenz');
        }

        switch ($aktion) {
            case 'status':
                $o = Vault::oeffentlich($pdo, $siteId);
                return array('ok' => true, 'code' => '', 'data' => array('vorhanden' => $o !== null));
            case 'lesen':
                $t = Vault::ganz($pdo, $siteId);
                if ($t === null) {
                    return $fehl('unbekannt');
                }
                Audit::log($pdo, $wer, 'vault_lesen', $siteId, '', $now);
                return array('ok' => true, 'code' => '', 'data' => array('tresor' => $t, 'eintraege' => Vault::eintraege($pdo, $siteId)));
            case 'einrichten':
                Audit::log($pdo, $wer, 'vault_einrichten', $siteId, '', $now);
                $r = Vault::einrichten($pdo, $siteId, $daten, $now);
                if ($r['ok']) {

                    self::auftragNeuAnfordern($pdo, $siteId, true, isset($daten['ident_pub']) ? (string)$daten['ident_pub'] : '', $now, $wer);
                }
                return array('ok' => $r['ok'], 'code' => $r['code'], 'data' => array());
            case 'neu_anfordern':
                Audit::log($pdo, $wer, 'vault_neu_anfordern', $siteId, '', $now);
                if (Vault::oeffentlich($pdo, $siteId) === null) {
                    return $fehl('unbekannt');
                }
                self::auftragNeuAnfordern($pdo, $siteId, false, '', $now, $wer);
                return array('ok' => true, 'code' => '', 'data' => array());
            case 'erneuern':
                Audit::log($pdo, $wer, 'vault_erneuern', $siteId, '', $now);
                $r = Vault::erneuern($pdo, $siteId, isset($daten['neu']) && is_array($daten['neu']) ? $daten['neu'] : array(),
                    isset($daten['eintraege']) && is_array($daten['eintraege']) ? $daten['eintraege'] : array(), $now);
                return array('ok' => $r['ok'], 'code' => $r['code'], 'data' => array());
            case 'manuell_setzen':
                Audit::log($pdo, $wer, 'vault_manuell_setzen', $siteId, '', $now);
                $ok = Vault::annehmen($pdo, $siteId, array($daten), 'ui', $now);
                return array('ok' => count($ok) === 1, 'code' => count($ok) === 1 ? '' : 'ungueltig', 'data' => array());
            case 'manuell_loeschen':
                Audit::log($pdo, $wer, 'vault_manuell_loeschen', $siteId, '', $now);
                $ok = Vault::eintragLoeschen($pdo, $siteId, isset($daten['entry_key']) ? (string)$daten['entry_key'] : '');
                return array('ok' => $ok, 'code' => $ok ? '' : 'ungueltig', 'data' => array());
            case 'entfernen':
                Audit::log($pdo, $wer, 'vault_entfernen', $siteId, '', $now);
                Vault::entfernen($pdo, $siteId);
                return array('ok' => true, 'code' => '', 'data' => array());
        }
        return $fehl('ungueltig');
    }
}
