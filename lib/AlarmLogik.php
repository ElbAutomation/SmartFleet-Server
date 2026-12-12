<?php
// Reine Regeln des Alarmmanagements - ohne Datenbank, ohne Zeitquelle:
// Kataloge, Bedingungspruefung und der Zustandsuebergang je Regel und Ziel.
// Alles, was ein Request liefert, wird gegen diese Kataloge geprueft; eine
// freie Zahl aus dem Request (Dauer, Erinnerung) gibt es nicht - dasselbe
// Muster wie Ui\Site::stummDauer().
declare(strict_types=1);

namespace FM;

final class AlarmLogik
{
    /** standort = Server-Meldungen und Verbindung Server-LoxBerry, alle = jedes Geraet einzeln. */
    const GERAETE = array('standort', 'lb', 'ms', 'alle');
    const QUELLEN = array('status', 'verbindung', 'wert');
    const OPERATOREN_WERT     = array('eq', 'ne', 'gt', 'lt', 'ge', 'le');
    const OPERATOREN_STATUS   = array('eq', 'ne', 'ge', 'le');
    const OPERATOR_VERBINDUNG = 'getrennt';
    const LEVEL_RANG   = array('info' => 0, 'warn' => 1, 'error' => 2);
    const SCHWEREGRADE = array('niedrig', 'mittel', 'hoch', 'kritisch');
    const DAUERN       = array(0, 300, 900, 1800, 3600);
    const ERINNERUNGEN = array(0, 3600, 21600, 86400);
    const RUHEZEITEN   = array(0, 900, 3600, 21600, 86400);
    const DAUER_VORGABE_S    = 300;
    const ERINNERN_VORGABE_S = 0;
    const RUHE_VORGABE_S     = 0;

    /**
     * Zahlvergleich. = und != werden auf 6 Nachkommastellen gerundet
     * verglichen (Spec 3.2) - 0,1 + 0,2 ist sonst nicht 0,3.
     */
    public static function wertErfuellt(string $op, float $wert, float $schwelle): bool
    {
        switch ($op) {
            case 'eq':
                return round($wert, 6) === round($schwelle, 6);
            case 'ne':
                return round($wert, 6) !== round($schwelle, 6);
            case 'gt':
                return $wert > $schwelle;
            case 'lt':
                return $wert < $schwelle;
            case 'ge':
                return $wert >= $schwelle;
            case 'le':
                return $wert <= $schwelle;
        }
        return false;
    }

    /** Levelvergleich info < warn < error. Unbekanntes ist nie erfuellt. */
    public static function levelErfuellt(string $op, string $level, string $schwelle): bool
    {
        if (!isset(self::LEVEL_RANG[$level], self::LEVEL_RANG[$schwelle])
            || !in_array($op, self::OPERATOREN_STATUS, true)) {
            return false;
        }
        return self::wertErfuellt($op, (float)self::LEVEL_RANG[$level], (float)self::LEVEL_RANG[$schwelle]);
    }

    /**
     * Ein Schritt der Zustandsmaschine fuer Verbindung und Systemwert
     * (Spec 5.2). Zustand: null oder {phase, seit, alarm_seit, gemeldet_at};
     * seit ist der Beginn der aktuellen Phase (fuer die Mindestdauer),
     * alarm_seit der Beginn des Alarms (fuer die Anzeige).
     *
     * $erfuellt === null ist "unbekannt" (Wert veraltet, Standort offline):
     * es gibt nie eine Mail - sonst meldete ein Verbindungsausfall
     * zusaetzlich "Temperatur erholt". Ein bestehender Alarm bleibt stehen.
     * Eine laufende Mindestdauer (schwebend, erholend) bricht dagegen ab:
     * sie muss an frischen Werten am Stueck beobachtet werden (Review-Befund).
     *
     * Zwei getrennte Einstellungen (Nutzerentscheidung 2026-09-29, Variante A):
     * - $erinnernS: Erinnerung, solange der Alarm anhaelt (0 = nie).
     * - $ruheS: Ruhezeit nach einer Mail, nur ohne "Erholung melden" - ein
     *   neues Auftreten nach einer Erholung bleibt bis dahin stumm. Dafuer
     *   bleibt nach der Erholung ein Merker stehen (Phase "erholt",
     *   gemeldet_at = letzte Mail), der durch "schwebend" mitreist und nach
     *   Ablauf verschwindet. Mit "Erholung melden" gibt es keinen Merker: ein
     *   neues Auftreten meldet sofort.
     *
     * @return array{zustand: ?array, ereignis: ?string} ereignis ist
     *   null, 'ausgeloest', 'erinnerung' oder 'erholt'
     */
    public static function schritt(?array $z, ?bool $erfuellt, int $now, int $dauerS, int $erinnernS,
        bool $erholungMelden = true, int $ruheS = 0): array
    {
        $phase = $z === null ? '' : (string)$z['phase'];
        $sperrt = function (?int $gemeldet) use ($now, $ruheS, $erholungMelden): bool {
            return !$erholungMelden && $ruheS > 0 && $gemeldet !== null && $now - $gemeldet < $ruheS;
        };
        $merker = function (?int $gemeldet) use ($now, $sperrt): ?array {
            return $sperrt($gemeldet)
                ? array('phase' => 'erholt', 'seit' => $now, 'alarm_seit' => null, 'gemeldet_at' => $gemeldet)
                : null;
        };
        // Zeitpunkt der letzten Mail aus einem Merker (erholt) bzw. einem
        // davon ausgehenden "schwebend".
        $letzteMail = (($phase === 'erholt' || $phase === 'schwebend') && isset($z['gemeldet_at']) && $z['gemeldet_at'] !== null)
            ? (int)$z['gemeldet_at'] : null;

        if ($erfuellt === null) {
            if ($phase === 'schwebend') {
                return array('zustand' => $merker($letzteMail), 'ereignis' => null);
            }
            if ($phase === 'erholend') {
                $seit = isset($z['alarm_seit']) && $z['alarm_seit'] !== null ? (int)$z['alarm_seit'] : (int)$z['seit'];
                return array('zustand' => array('phase' => 'aktiv', 'seit' => $seit, 'alarm_seit' => $seit,
                    'gemeldet_at' => $z['gemeldet_at']), 'ereignis' => null);
            }
            return array('zustand' => $z, 'ereignis' => null);
        }

        if ($phase === '' || $phase === 'schwebend' || $phase === 'erholt') {
            if (!$erfuellt) {
                return array('zustand' => $merker($letzteMail), 'ereignis' => null);
            }
            $beginn = $phase === 'schwebend' ? (int)$z['seit'] : $now;
            if ($now - $beginn >= $dauerS) {
                if ($sperrt($letzteMail)) {
                    // Neu aufgetreten in der Sperrzeit: aktiv, aber stumm;
                    // die Erinnerung zaehlt weiter ab der letzten Mail.
                    return array('zustand' => array('phase' => 'aktiv', 'seit' => $now, 'alarm_seit' => $now,
                        'gemeldet_at' => $letzteMail), 'ereignis' => null);
                }
                return array('zustand' => array('phase' => 'aktiv', 'seit' => $now, 'alarm_seit' => $now,
                    'gemeldet_at' => $now), 'ereignis' => 'ausgeloest');
            }
            return array('zustand' => array('phase' => 'schwebend', 'seit' => $beginn, 'alarm_seit' => null,
                'gemeldet_at' => $letzteMail), 'ereignis' => null);
        }

        $alarmSeit = isset($z['alarm_seit']) && $z['alarm_seit'] !== null ? (int)$z['alarm_seit'] : (int)$z['seit'];
        $gemeldet  = isset($z['gemeldet_at']) && $z['gemeldet_at'] !== null ? (int)$z['gemeldet_at'] : $alarmSeit;

        if ($phase === 'aktiv') {
            if ($erfuellt) {
                if ($erinnernS > 0 && $now - $gemeldet >= $erinnernS) {
                    return array('zustand' => array('phase' => 'aktiv', 'seit' => (int)$z['seit'],
                        'alarm_seit' => $alarmSeit, 'gemeldet_at' => $now), 'ereignis' => 'erinnerung');
                }
                return array('zustand' => $z, 'ereignis' => null);
            }
            if ($dauerS <= 0) {
                return array('zustand' => $merker($gemeldet), 'ereignis' => 'erholt');
            }
            return array('zustand' => array('phase' => 'erholend', 'seit' => $now, 'alarm_seit' => $alarmSeit,
                'gemeldet_at' => $z['gemeldet_at']), 'ereignis' => null);
        }

        // erholend
        if ($erfuellt) {
            return array('zustand' => array('phase' => 'aktiv', 'seit' => $alarmSeit, 'alarm_seit' => $alarmSeit,
                'gemeldet_at' => $z['gemeldet_at']), 'ereignis' => null);
        }
        if ($now - (int)$z['seit'] >= $dauerS) {
            return array('zustand' => $merker($gemeldet), 'ereignis' => 'erholt');
        }
        return array('zustand' => $z, 'ereignis' => null);
    }

    /**
     * Ein Schritt fuer eine Systemstatus-Meldung (Spec 5.3): ohne Zeile
     * loest sie aus; mit Zeile erst wieder nach Ablauf der Erinnerungszeit
     * (0 = nie - dann erst nach dem Quittieren, das die Zeile loescht).
     * Ein Merker "erholt" (Miniserver-Meldung behoben, ohne "Erholung
     * melden") haelt ein neues Auftreten bis zum Ende der Ruhezeit stumm.
     */
    public static function meldungSchritt(?array $z, int $now, int $erinnernS, int $ruheS = 0): array
    {
        $frisch = array('zustand' => array('phase' => 'aktiv', 'seit' => $now, 'alarm_seit' => $now,
            'gemeldet_at' => $now), 'ereignis' => 'ausgeloest');
        if ($z === null) {
            return $frisch;
        }
        $gemeldet = isset($z['gemeldet_at']) && $z['gemeldet_at'] !== null ? (int)$z['gemeldet_at'] : (int)$z['seit'];
        if ($z['phase'] === 'erholt') {
            if ($ruheS > 0 && $now - $gemeldet < $ruheS) {
                return array('zustand' => array('phase' => 'aktiv', 'seit' => $now, 'alarm_seit' => $now,
                    'gemeldet_at' => $gemeldet), 'ereignis' => null);
            }
            return $frisch;
        }
        if ($erinnernS > 0 && $now - $gemeldet >= $erinnernS) {
            $z['gemeldet_at'] = $now;
            return array('zustand' => $z, 'ereignis' => 'erinnerung');
        }
        return array('zustand' => $z, 'ereignis' => null);
    }
}
