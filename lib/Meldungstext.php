<?php
// Meldungstexte aus Code und Werten, in der Sprache des Betrachters.
//
// Plugin, Gateway und Server legen eine Meldung (fm_event) oder eine
// Auftragsrueckmeldung (fm_job.result) als deutschen Text ab - dazu einen
// Code und die Werte, die in ihn eingesetzt werden. Angezeigt wird
// lang/<sprache>.ini, Schluessel "meldung.<code>", Platzhalter {1}, {2} ...
// in der Reihenfolge der Werte. Ein Wert ist eine Zahl, ein Text (Name,
// Pfad, technische Angabe) oder selbst wieder {code, args} - etwa der Grund
// eines fehlgeschlagenen Backups.
//
// Rueckfall ist immer der gespeicherte Text: ein Gateway ohne Code (aeltere
// Plugin- und Firmware-Staende) oder ein Code, den dieser Server noch nicht kennt (neueres
// Gateway), zeigt den deutschen Text wie bisher. Kennt der Server einen
// verschachtelten Code nicht, gilt dasselbe fuer die ganze Meldung - ein
// halb uebersetzter Satz mit einem Codenamen darin hilft niemandem.
declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/Lang.php';

final class Meldungstext
{
    /** Gleiche Schreibweise wie die Schluessel in lang/*.ini. */
    const CODE_MUSTER = '/\A[a-z][a-z0-9_]{0,63}\z/';

    /** Verschachtelung der Werte: Meldung, Grund, Grund des Grunds. */
    const TIEFE_MAX = 3;

    /** Werte je Ebene. */
    const ARGS_MAX = 8;

    /** Laenge eines einzelnen Textwerts, wie fm_event.msg. */
    const WERT_MAX = 190;

    /** Obergrenze der gespeicherten Werte (JSON) je Meldung. */
    const JSON_MAX = 2000;

    /** Gueltiger Code oder null. */
    public static function code($v): ?string
    {
        return (is_string($v) && preg_match(self::CODE_MUSTER, $v)) ? $v : null;
    }

    /**
     * Werte fuer die Ablage, als JSON-Text, oder null, wenn sie fehlen oder
     * nicht der Form entsprechen. Ein zu langer Textwert wird gekuerzt, eine
     * kaputte Struktur verworfen - die Meldung selbst bleibt (mit ihrem
     * Text) erhalten.
     */
    public static function args($v): ?string
    {
        if (!is_array($v) || count($v) === 0) {
            return null;
        }
        $n = self::argsPruefen($v, 1);
        if ($n === null) {
            return null;
        }
        $json = json_encode($n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return ($json !== false && strlen($json) <= self::JSON_MAX) ? $json : null;
    }

    private static function argsPruefen(array $liste, int $tiefe): ?array
    {
        if ($tiefe > self::TIEFE_MAX || count($liste) > self::ARGS_MAX || array_values($liste) !== $liste) {
            return null;
        }
        $aus = array();
        foreach ($liste as $a) {
            if (is_int($a) || is_float($a)) {
                $aus[] = $a;
            } elseif (is_string($a)) {
                $aus[] = mb_substr($a, 0, self::WERT_MAX, 'UTF-8');
            } elseif (is_array($a)) {
                $code = isset($a['code']) ? self::code($a['code']) : null;
                if ($code === null) {
                    return null;
                }
                $innen = array('code' => $code);
                if (isset($a['args'])) {
                    if (!is_array($a['args'])) {
                        return null;
                    }
                    $unter = self::argsPruefen($a['args'], $tiefe + 1);
                    if ($unter === null) {
                        return null;
                    }
                    if (count($unter) > 0) {
                        $innen['args'] = $unter;
                    }
                }
                $aus[] = $innen;
            } else {
                return null;
            }
        }
        return $aus;
    }

    /**
     * Anzeigetext: der Code in der aktuellen Sprache (Lang::aktuell() bzw.
     * Lang::mitSprache()), sonst $rueckfall.
     *
     * @param string|array|null $args JSON aus der Datenbank oder schon dekodiert
     */
    public static function text(?string $code, $args, string $rueckfall): string
    {
        if ($code === null || $code === '') {
            return $rueckfall;
        }
        if (is_string($args)) {
            $args = json_decode($args, true);
            if (!is_array($args)) {
                return $rueckfall;
            }
        }
        $t = self::bauen($code, is_array($args) ? $args : array(), 1);
        return $t === null ? $rueckfall : $t;
    }

    /** Gibt es diesen Code in der Sprachdatei? */
    public static function bekannt(string $code): bool
    {
        return self::code($code) !== null && Lang::hat('meldung.' . $code);
    }

    private static function bauen(string $code, array $args, int $tiefe): ?string
    {
        if ($tiefe > self::TIEFE_MAX || !self::bekannt($code)) {
            return null;
        }
        $ersetzen = array();
        $i = 1;
        foreach (array_values($args) as $a) {
            if (is_array($a)) {
                if (!isset($a['code']) || !is_string($a['code'])) {
                    return null;
                }
                $s = self::bauen($a['code'], (isset($a['args']) && is_array($a['args'])) ? $a['args'] : array(), $tiefe + 1);
                if ($s === null) {
                    return null;
                }
            } elseif (is_float($a)) {
                $s = self::zahl($a);
            } elseif (is_int($a) || is_string($a)) {
                $s = (string)$a;
            } else {
                return null;
            }
            $ersetzen['{' . $i . '}'] = $s;
            $i++;
        }
        $vorlage = Lang::t('meldung.' . $code);
        // Weniger Werte als Platzhalter: lieber der gespeicherte Text als
        // ein Satz mit "{2}" darin.
        if (preg_match_all('/\{([1-9])\}/', $vorlage, $m) && max(array_map('intval', $m[1])) > count($ersetzen)) {
            return null;
        }
        return strtr($vorlage, $ersetzen);
    }

    /** Kommazahl mit einer Nachkommastelle im Zahlformat der Sprache. */
    private static function zahl(float $v): string
    {
        return number_format($v, 1, Lang::aktuell() === 'de' ? ',' : '.', '');
    }
}
