<?php
// PHP-Port von agent/lib/FM/Loxplan.pm::metadaten() - der Server oeffnet
// hier zum ersten Mal selbst eine .Loxone-Datei (bei der automatischen
// Sicherung liefert der Agent Metadaten und Kopf-Beweis schon fertig mit).
// Siehe docs/superpowers/specs/2026-09-12-projekt-custom-dateien-design.md
// Abschnitt 3.
declare(strict_types=1);

namespace FM;

final class LoxoneDatei
{
    const LOXONE_EPOCH = 1230768000;
    const PRAEFIX_BYTES = 8192;

    /** Einzige Allowlist-Stelle - .LoxCC bewusst nicht enthalten (Spec Abschnitt 3). */
    const ENDUNGEN = array('loxone', 'loxplan', 'lxplan');

    public static function endungErlaubt(string $dateiname): bool
    {
        $punkt = strrpos($dateiname, '.');
        if ($punkt === false) {
            return false;
        }
        $ext = strtolower(substr($dateiname, $punkt + 1));
        return in_array($ext, self::ENDUNGEN, true);
    }

    /**
     * Liefert null, wenn kein <C Type="Document" ...>-Kopf gefunden wurde -
     * das ist die eigentliche Sicherheitsentscheidung (Abschnitt 3 der
     * Spec): eine Datei ohne diesen Kopf wird abgelehnt, unabhaengig von der
     * Dateiendung. Ein gefundener Kopf mit fehlenden Einzelattributen
     * liefert dagegen ein Array mit NULL-Feldern, kein Fehler.
     */
    public static function metadaten(string $pfad): ?array
    {
        $fh = @fopen($pfad, 'rb');
        if ($fh === false) {
            return null;
        }
        $praefix = fread($fh, self::PRAEFIX_BYTES);
        fclose($fh);
        if ($praefix === false) {
            return null;
        }

        if (preg_match('/<C\s+Type="Document"([^>]*)>/', $praefix, $m) !== 1) {
            return null;
        }
        $attrs = $m[1];

        $werte = array();
        if (preg_match_all('/(\w+)="([^"]*)"/', $attrs, $treffer, PREG_SET_ORDER) !== false) {
            foreach ($treffer as $t) {
                $werte[$t[1]] = self::xmlEntdekodieren($t[2]);
            }
        }

        $configTs = null;
        if (isset($werte['DateS']) && preg_match('/\A\d+\z/', $werte['DateS']) === 1) {
            $configTs = self::LOXONE_EPOCH + (int)$werte['DateS'];
        }

        return array(
            'config_version' => isset($werte['ConfigVersion']) ? self::firmwareFormatieren($werte['ConfigVersion']) : null,
            'creator'        => isset($werte['Creator']) ? $werte['Creator'] : null,
            'cust'           => isset($werte['Cust']) ? $werte['Cust'] : null,
            'config_ts'      => $configTs,
        );
    }

    /** Acht Ziffern ("17010703") -> Punktnotation ("17.1.7.3") - unveraendert bei jedem anderen Format. */
    private static function firmwareFormatieren(string $s): string
    {
        if (preg_match('/\A\d{8}\z/', $s) !== 1) {
            return $s;
        }
        $teile = array();
        foreach (str_split($s, 2) as $paar) {
            $teile[] = (string)(int)$paar;
        }
        return implode('.', $teile);
    }

    /** Dieselben fuenf eingebauten XML-Entitaeten wie im Perl-Original, &amp; zuletzt. */
    private static function xmlEntdekodieren(string $s): string
    {
        if ($s === '') {
            return $s;
        }
        $s = str_replace(array('&lt;', '&gt;', '&quot;', '&apos;'), array('<', '>', '"', "'"), $s);
        return str_replace('&amp;', '&', $s);
    }
}
