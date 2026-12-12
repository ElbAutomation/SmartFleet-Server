<?php
// Zeitfenster fuer automatische Updates (Spec 2026-09-28-server-updates,
// Abschnitte 7 und 8). Minuten seit Mitternacht UTC; ein Fenster darf ueber
// Mitternacht reichen und muss mindestens drei Stunden lang sein.
declare(strict_types=1);

namespace FM\Update;

final class Fenster
{
    const MIN_MINUTEN = 180;
    /**
     * 0-6 Uhr deutscher Sommerzeit (Winterzeit 23-5 Uhr) - eines der vier
     * Fenster, die der Reiter zur Auswahl stellt (updates.js erkennt ein
     * Fenster noch bei einer Stunde Versatz).
     */
    const VORGABE = '22:00-04:00';
    /** Der Start liegt spaetestens so viele Minuten vor Fensterende. */
    const PUFFER_MIN = 30;

    public static function parsen(string $s): ?array
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)-([01]\d|2[0-3]):([0-5]\d)$/', $s, $m) !== 1) {
            return null;
        }
        $f = array('von' => (int)$m[1] * 60 + (int)$m[2], 'bis' => (int)$m[3] * 60 + (int)$m[4]);
        return self::dauer($f) >= self::MIN_MINUTEN ? $f : null;
    }

    public static function dauer(array $f): int
    {
        $d = $f['bis'] - $f['von'];
        return $d <= 0 ? $d + 1440 : $d;
    }

    public static function text(array $f): string
    {
        return sprintf('%02d:%02d-%02d:%02d', intdiv($f['von'], 60), $f['von'] % 60, intdiv($f['bis'], 60), $f['bis'] % 60);
    }

    /** [Beginn, Ende) des Fensters, das $ts enthaelt oder als naechstes kommt. */
    public static function naechstes(array $f, int $ts): array
    {
        $tag = $ts - ($ts % 86400);
        foreach (array($tag - 86400, $tag, $tag + 86400) as $t) {
            $beginn = $t + $f['von'] * 60;
            $ende = $beginn + self::dauer($f) * 60;
            if ($ts < $ende) {
                return array($beginn, $ende);
            }
        }
        $beginn = $tag + 2 * 86400 + $f['von'] * 60;
        return array($beginn, $beginn + self::dauer($f) * 60);
    }

    public static function enthaelt(array $f, int $ts): bool
    {
        return $ts >= self::naechstes($f, $ts)[0];
    }

    /**
     * Zufaelliger Startpunkt im naechsten nutzbaren Fenster ab $ab:
     * [max(Beginn, $ab), Ende - PUFFER_MIN]. $zufall(int $von, int $bis): int -
     * in Betrieb random_int, im Test fest.
     */
    public static function termin(array $f, int $ab, callable $zufall): int
    {
        list($beginn, $ende) = self::naechstes($f, $ab);
        $von = max($beginn, $ab);
        $bis = $ende - self::PUFFER_MIN * 60;
        if ($bis <= $von) {
            list($beginn, $ende) = self::naechstes($f, $ende);
            $von = $beginn;
            $bis = $ende - self::PUFFER_MIN * 60;
        }
        return (int)call_user_func($zufall, $von, $bis);
    }

    /** config.php (update.fenster_utc) vor Oberflaeche vor Vorgabe. */
    public static function effektiv(array $cfg, string $uiWert): array
    {
        $fehler = '';
        if (isset($cfg['update']) && is_array($cfg['update']) && array_key_exists('fenster_utc', $cfg['update'])) {
            $f = is_string($cfg['update']['fenster_utc']) ? self::parsen($cfg['update']['fenster_utc']) : null;
            if ($f !== null) {
                return array('fenster' => $f, 'quelle' => 'config', 'fehler' => '');
            }
            $fehler = 'config_ungueltig';
        }
        $f = self::parsen($uiWert);
        if ($f !== null) {
            return array('fenster' => $f, 'quelle' => 'ui', 'fehler' => $fehler);
        }
        return array('fenster' => self::parsen(self::VORGABE), 'quelle' => 'vorgabe', 'fehler' => $fehler);
    }
}
