<?php
// Sicherheits-Einstellungen des Partners (Reiter "Sicherheit", Nutzerwunsch
// 2026-09-06): ob E-Mail- bzw. Authenticator-2FA fuer die Nutzer dieser
// Installation ueberhaupt verfuegbar sind, und ob der zweite Faktor
// erzwungen wird. Ablage in fm_meta wie FM\MailConfig (ein Partner je
// Server, eine eigene Tabelle fuer drei Schalter waere Schema-Aufwand fuer
// nichts).
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';

final class SecurityConfig
{
    const META_KEY = 'security_cfg';

    // Schluessel in config.php (Root-Ebene), NICHT zu verwechseln mit
    // META_KEY (fm_meta) - dasselbe Muster wie FM\MailConfig::CONFIG_KEY.
    const CONFIG_KEY = 'security';

    private static function vorgabe(): array
    {
        return array(
            'email_2fa_erlaubt' => false,
            'totp_2fa_erlaubt'  => false,
            'zwei_faktor_erzwingen' => false,
        );
    }

    /**
     * Erzwungene 2FA setzt IMMER 'email_2fa_erlaubt' mit durch, unabhaengig
     * davon, was tatsaechlich gespeichert ist - sonst waere ein Datensatz
     * moeglich, der sich selbst widerspricht (erzwungen, aber die einzige
     * Methode, die automatisch vergeben wird, gilt als nicht verfuegbar).
     * Die Oberflaeche verhindert diese Kombination zusaetzlich (der Schalter
     * fuer E-Mail-2FA ist gesperrt, sobald erzwungen aktiv ist), diese
     * Ableitung ist die serverseitige Verteidigung in der Tiefe dazu.
     */
    private static function ableiten(array $cfg): array
    {
        if (!empty($cfg['zwei_faktor_erzwingen'])) {
            $cfg['email_2fa_erlaubt'] = true;
        }
        return $cfg;
    }

    public static function load(PDO $pdo): array
    {
        $vorgabe = self::vorgabe();
        $row = Meta::get($pdo, self::META_KEY);
        if ($row === null) {
            return $vorgabe;
        }
        $daten = json_decode($row, true);
        if (!is_array($daten)) {
            return $vorgabe;
        }
        return self::ableiten(array_merge($vorgabe, $daten));
    }

    public static function persist(PDO $pdo, array $cfg): void
    {
        $cfg = self::ableiten(array_merge(self::vorgabe(), $cfg));
        Meta::set($pdo, self::META_KEY, (string)json_encode($cfg));
    }

    /**
     * Ist die Sicherheitseinstellung in config.php festgelegt? Dann ist sie
     * schreibgeschuetzt - siehe settings_security_config_speichern(), das
     * diese Pruefung VOR der Rollenpruefung ausfuehrt: eine Sperre, die eine
     * hoehere Rolle umgehen koennte, waere keine (dasselbe Muster wie
     * FM\MailConfig::locked()).
     *
     * array_key_exists() statt isset(): ein Partner, der versehentlich
     * 'security' => array() in config.php stehen hat, hat die Konfiguration
     * damit ausdruecklich auf "nichts erlaubt, aber gesperrt" gesetzt -
     * dasselbe Prinzip wie bei FM\MailConfig/notzugang.
     */
    public static function locked(array $cfgFallback): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfgFallback) && is_array($cfgFallback[self::CONFIG_KEY]);
    }

    /**
     * Die WIRKSAME Konfiguration - bei gesperrter Konfiguration kommt sie
     * vollstaendig aus config.php (auf die Vorgabe gemergt, damit ein
     * unvollstaendiger 'security'-Block trotzdem sinnvolle Werte fuer die
     * fehlenden Felder hat), fm_meta wird dann gar nicht erst gelesen - sonst
     * zeigte die Seite im gesperrten Zustand versehentlich einen veralteten
     * Datenbankwert an, der gar nicht mehr wirkt. Dies ist die Stelle, die
     * JEDER Aufrufer benutzen soll (settings_totp_start(), FM\Auth::
     * createUser(), Ui\Layout::head() ueber den jeweiligen $cfg-Parameter),
     * nicht load() direkt - sonst wirkt eine config.php-Sperre nur auf der
     * Anzeige, nicht auf der tatsaechlichen Entscheidung.
     */
    public static function loadEffective(PDO $pdo, array $cfgFallback): array
    {
        if (self::locked($cfgFallback)) {
            return self::ableiten(array_merge(self::vorgabe(), $cfgFallback[self::CONFIG_KEY]));
        }
        return self::load($pdo);
    }
}
