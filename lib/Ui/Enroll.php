<?php
// Erzeugt Bereitstellungscodes fuer die Einstellungen (Task 10).
//
// Bisher gab es keinen Weg, ein Enrollment-Token anzulegen - der
// Ende-zu-Ende-Durchstich (tests/e2e/remote.sh) schreibt die Zeile direkt per
// SQL. Diese Klasse ist der erste produktive Weg dorthin.
//
// Store::takeToken() hasht den eingeloesten Token mit sha256 und vergleicht
// gegen fm_enroll_token.token_hash (server/lib/Store.php) - createCode()
// haelt sich exakt an dasselbe Verfahren, statt es neu zu erfinden: es
// speichert NUR den Hash, der Klartext existiert nur im Rueckgabewert.
//
// Absichtlich OHNE FM\Config::load(): der volle Bereitstellungscode (Server-
// URL, Token, CA-Fingerprint - siehe Spec 4.1) braucht Werte aus config.php,
// aber createCode() soll ohne eine vorhandene config.php testbar bleiben
// (die Testlaeufer haben keine - server/config.php ist gitignored und wird
// beim Testlauf auf die Box nicht mitgepackt). Das Zusammensetzen des
// vollstaendigen Codes aus Server-URL + Token + Fingerprint uebernimmt
// deshalb eine eigene, ebenfalls pure Funktion in settings.php
// (settings_bereitstellungscode_bauen()), die die noetigen Werte als
// Parameter bekommt statt sie selbst zu laden.
declare(strict_types=1);

namespace FM\Ui;

use PDO;

final class Enroll
{
    // 128 Bit Zufall (Spec 4.1: "Einmal-Token (128 bit, 24 h gueltig)") -
    // 16 Byte, als Hex codiert 32 Zeichen.
    const TOKEN_BYTES = 16;

    /**
     * Legt ein neues Enrollment-Token an und liefert es im Klartext -
     * einmalig, danach steht nur noch der Hash in der Datenbank.
     *
     * @return array ['code'=>string,'expires'=>int] - 'code' ist der rohe
     *   Token (NICHT der vollstaendige FM1-Bereitstellungscode, siehe
     *   Klassenkommentar).
     */
    public static function createCode(
        PDO $pdo, string $name, int $gueltigBis, int $now,
        string $modus = 'standort', ?string $zielSite = null, ?string $zielGeraet = null, ?string $siteId = null
    ): array {
        $token = bin2hex(random_bytes(self::TOKEN_BYTES));
        $hash  = hash('sha256', $token);

        // modus (Spec 2026-10-06-mehrere-geraete, 4.1): 'standort' (neuer
        // Standort bzw. Ersatz alter Art ueber den Namen), 'hinzufuegen'
        // (weiteres Geraet an ziel_site), 'ersetzen' (neuer Schluessel fuer
        // ziel_geraet). Ein unbekannter Modus wird zu 'standort'.
        if (!in_array($modus, array('standort', 'hinzufuegen', 'ersetzen'), true)) {
            $modus = 'standort';
        }
        $st = $pdo->prepare(
            'INSERT INTO fm_enroll_token (token_hash,site_name,expires_at,created_at,modus,ziel_site,ziel_geraet,site_id) '
            . 'VALUES (?,?,?,?,?,?,?,?)'
        );
        // site_id (Spec 2026-10-21-backup-tresor, 8): beim neuen Standort mit
        // Tresor schon vergeben, Api\Enroll uebernimmt sie beim Koppeln.
        $st->execute(array($hash, $name, $gueltigBis, $now, $modus,
            $modus === 'standort' ? null : $zielSite, $modus === 'ersetzen' ? $zielGeraet : null,
            $modus === 'standort' ? $siteId : null));

        return array('code' => $token, 'expires' => $gueltigBis);
    }
}
