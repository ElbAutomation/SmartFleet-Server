<?php
declare(strict_types=1);

namespace FM\Ui;

use FM\Audit;
use FM\Lizenz;
use FM\Rollen;
use FM\Store;
use FM\Vault;
use PDO;

/**
 * Entscheidungsfunktion fuer den Standort-Tresor: Sitzung, Standort, Rolle
 * (am Standort), Lizenz, Audit. Kein header()/exit - die Verkabelung liegt
 * in ui/vault.php.
 *
 * Unterhalb von betrachter_backup ist die Antwort dieselbe wie bei einem
 * nicht vorhandenen Standort ("unbekannt"), damit sich Existenz nicht
 * abfragen laesst. Der Audit-Eintrag steht VOR der Wirkung.
 */
final class VaultApi
{
    const MIN = array(
        'status' => 'betrachter_backup', 'lesen' => 'betrachter_backup',
        'manuell_setzen' => 'administrator', 'manuell_loeschen' => 'administrator',
        'einrichten' => 'inhaber', 'erneuern' => 'inhaber', 'entfernen' => 'inhaber',
        'neu_anfordern' => 'inhaber',
        // Wiederherstellungscode (Spec 2026-10-21-backup-tresor, 6).
        'wh_lesen' => 'inhaber', 'wh_setzen' => 'inhaber', 'wh_bestaetigen' => 'inhaber',
    );

    /**
     * Ob der Reiter "Zugangsdaten" an diesem Standort erscheint: mindestens
     * betrachter_backup am Standort UND Lizenzstufe mit Matrixschluessel
     * 'tresor'. Reine Entscheidung ohne Ausgabe; dieselben optionalen
     * Test-Parameter wie entscheiden(), damit ein Test eine eigene Matrix
     * einspeisen kann, ohne dass der Produktivcode eine Hintertuer traegt.
     */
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

    /**
     * Ob "Tresor einrichten" im Reiter "Standort Management" erscheint:
     * Inhaber UND Lizenzstufe mit Matrixschluessel 'tresor' oder 'projekt'
     * (ohne 'tresor' nur fuer die Projektdateien, siehe entscheiden()). Reine
     * Entscheidung ohne Ausgabe; die optionalen Parameter wie bei
     * reiterSichtbar() (Test-Matrix, kein Schalter im Produktivpfad).
     */
    public static function einrichtenSichtbar(
        PDO $pdo, array $wer,
        ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null
    ): bool {
        if (!Rollen::darf($wer, 'inhaber')) {
            return false;
        }
        $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
        return Lizenz::hat($tier, 'tresor', $pfad, $signerPub32) || Lizenz::hat($tier, 'projekt', $pfad, $signerPub32);
    }

    /**
     * Reiht den Auftrag "vault_resend" fuer den Client ein: die Tresor-Passwoerter erneut
     * uebertragen. $neu = der Tresor wurde neu angelegt (der Client verwirft den alten
     * Schluessel und uebernimmt den neuen). Doppelklicks faengt idem ab: bei $neu haengt es
     * am neuen Identitaetsschluessel, sonst an einem Fuenf-Minuten-Fenster.
     */
    private static function auftragNeuAnfordern(PDO $pdo, string $siteId, bool $neu, string $identPub, int $now, array $wer): void
    {
        $idem = substr(hash('sha256', $siteId . '|vault_resend|' . ($neu ? 'neu:' . $identPub : 'manuell:' . intdiv($now, 300))), 0, 32);
        (new Store($pdo))->addJob($siteId, 'vault_resend', array('neu' => $neu), $idem, $now, Store::nutzerId($wer));
    }

    public static function entscheiden(
        PDO $pdo, array $chk, array $wer, string $siteId, string $aktion, array $daten, int $now,
        ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null,
        ?\FM\BackupStore $ablage = null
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
        // Ohne die Lizenzfunktion 'tresor' dient der Tresor nur der
        // Verschluesselung der Projektdateien (Funktion 'projekt', alle
        // Stufen): einrichten, Masterpasswort aendern, entfernen und die
        // Schluessel lesen ja, Eintraege nein.
        $voll = Lizenz::hat($tier, 'tresor', $pfad, $signerPub32);
        if (!$voll && (!Lizenz::hat($tier, 'projekt', $pfad, $signerPub32)
                || in_array($aktion, array('manuell_setzen', 'manuell_loeschen', 'neu_anfordern'), true))) {
            return $fehl('lizenz');
        }

        switch ($aktion) {
            case 'status':
                $o = Vault::oeffentlich($pdo, $siteId);
                // wh: ob es einen Wiederherstellungscode gibt ("Masterpasswort vergessen?")
                return array('ok' => true, 'code' => '', 'data' => array('vorhanden' => $o !== null,
                    'wh' => $o !== null && Vault::whLesen($pdo, $siteId) !== null));
            case 'lesen':
                $t = Vault::ganz($pdo, $siteId);
                if ($t === null) {
                    return $fehl('unbekannt');
                }
                Audit::log($pdo, $wer, 'vault_lesen', $siteId, '', $now);
                return array('ok' => true, 'code' => '', 'data' => array('tresor' => $t, 'eintraege' => $voll ? Vault::eintraege($pdo, $siteId) : array()));
            case 'einrichten':
                Audit::log($pdo, $wer, 'vault_einrichten', $siteId, '', $now);
                $r = Vault::einrichten($pdo, $siteId, $daten, $now);
                if ($r['ok']) {
                    // Neuer Tresor: der Client soll seine Passwoerter neu schicken und den
                    // neuen Schluessel uebernehmen (sonst kaeme nie etwas an).
                    // Auch ohne 'tresor' (dort nimmt der Server keine Passwoerter
                    // an): das Gateway verwirft einen alten Pin und pinnt den
                    // neuen Tresor - ohne ihn versiegelt es keine Backups (Spec
                    // 2026-10-21-backup-tresor).
                    self::auftragNeuAnfordern($pdo, $siteId, true, isset($daten['ident_pub']) ? (string)$daten['ident_pub'] : '', $now, $wer);
                    // Ausgewertete, aber nicht abgelegte Projektdateien neu
                    // anfordern - mit dem Tresor werden sie jetzt versiegelt
                    // abgelegt (Spec 2026-10-20, Abschnitt 10).
                    require_once __DIR__ . '/../ProjektAblage.php';
                    \FM\ProjektAblage::nachTresorEinrichten($pdo, $siteId, $now);
                    Vault::meldungLoeschen($pdo, $siteId, 'tresor_fehlt');
                }
                return array('ok' => $r['ok'], 'code' => $r['code'], 'data' => array());
            case 'wh_lesen':
                Audit::log($pdo, $wer, 'vault_wh_lesen', $siteId, '', $now);
                $w = Vault::whLesen($pdo, $siteId);
                return $w === null ? $fehl('kein_code') : array('ok' => true, 'code' => '', 'data' => array('wh' => $w));
            case 'wh_setzen':
                // Neuer Code ueber das Masterpasswort oder Wiederherstellung
                // mit dem alten Code - fuer den Server derselbe Vorgang, die
                // Spur sagt, welcher.
                Audit::log($pdo, $wer, isset($daten['anlass']) && $daten['anlass'] === 'wiederherstellen'
                    ? 'vault_wiederherstellen' : 'vault_wh_neu', $siteId, '', $now);
                $r = Vault::whSetzen($pdo, $siteId, $daten, $now);
                return array('ok' => $r['ok'], 'code' => $r['code'], 'data' => array());
            case 'wh_bestaetigen':
                Audit::log($pdo, $wer, 'vault_wh_bestaetigen', $siteId, '', $now);
                $ok = Vault::whBestaetigen($pdo, $siteId, $now);
                if ($ok) {
                    Vault::meldungLoeschen($pdo, $siteId, 'tresor_ohne_wiederherstellung');
                }
                return array('ok' => $ok, 'code' => $ok ? '' : 'kein_code', 'data' => array());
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
                // Was nur dieser Tresor oeffnen konnte, ist jetzt unlesbar: die
                // versiegelten Projektdateien gehen im selben Zug (Entscheidung 13).
                $geloescht = array(0, 0);
                $backups = 0;
                if ($ablage !== null) {
                    require_once __DIR__ . '/../ProjektAblage.php';
                    require_once __DIR__ . '/../Backup.php';
                    $geloescht = \FM\ProjektAblage::nachTresorEntfernt($pdo, $ablage, $siteId);
                    $backups = \FM\Backup::nachTresorEntfernt($pdo, $ablage, $siteId);
                }
                return array('ok' => true, 'code' => '', 'data' => array('projekt' => $geloescht[0], 'eigene' => $geloescht[1], 'backups' => $backups));
        }
        return $fehl('ungueltig');
    }
}
