<?php
// Formularzeile fuer eine Grenze oder Frist: Zahlenfeld, rechts daneben die
// Checkbox "unbegrenzt", darunter der Warnhinweis zum Speicherverbrauch
// (Nutzerwunsch 2026-12-17, Variante A). Angehakt ist das Feld gesperrt; das
// Umschalten im Browser macht initGrenzfelder() in fm.js. Das Formular liest
// FM\Grenze::eingabe().
declare(strict_types=1);

namespace FM\Ui;

use FM\Lang;

require_once __DIR__ . '/../Grenze.php';
require_once __DIR__ . '/../Lang.php';

final class Grenzfeld
{
    /**
     * $o: name, label, wert (?string, null = unbegrenzt), warnung (Text);
     * wahlweise min, max, step, platzhalter, pflicht (leer nicht erlaubt),
     * gesperrt (nur Anzeige), einheit (Text hinter dem Feld), auswahl (Markup
     * eines <select> hinter dem Feld), darunter (Markup unter dem Feld),
     * zieht (Name eines Felds, das mit diesem unbegrenzt wird).
     */
    public static function html(array $o): string
    {
        $esc = function (string $t): string { return Layout::esc($t); };
        $name = (string)$o['name'];
        $id = 'fm-grenze-' . $name;
        $ohne = $o['wert'] === null;
        $gesperrt = !empty($o['gesperrt']);
        $aus = ($ohne || $gesperrt) ? ' disabled' : '';
        $feld = '<input type="number" class="fm-input-tage" id="' . $id . '" name="' . $name . '" min="' . $esc((string)($o['min'] ?? '1')) . '"'
            . (isset($o['max']) ? ' max="' . $esc((string)$o['max']) . '"' : '')
            . (isset($o['step']) ? ' step="' . $esc((string)$o['step']) . '"' : '')
            . ' value="' . $esc($ohne ? '' : (string)$o['wert']) . '"'
            . (isset($o['platzhalter']) ? ' placeholder="' . $esc((string)$o['platzhalter']) . '"' : '')
            . (!empty($o['pflicht']) ? ' required' : '') . $aus . '>'
            . (isset($o['einheit']) ? '<span class="fm-input-einheit">' . $esc((string)$o['einheit']) . '</span>' : '')
            . (isset($o['auswahl']) ? str_replace('<select ', '<select' . $aus . ' ', (string)$o['auswahl']) : '');
        // autocomplete="off": Firefox stellt Haken nach dem Neuladen sonst
        // wieder her, ohne dass das Feld dazu passt.
        $haken = '<label class="fm-grenz-haken"><input type="checkbox" name="' . $name . '_unbegrenzt" value="1" data-grenze-unbegrenzt autocomplete="off"'
            . (isset($o['zieht']) ? ' data-grenze-zieht="' . $esc((string)$o['zieht']) . '"' : '')
            . ' aria-describedby="' . $id . '-warnung"' . ($ohne ? ' checked' : '') . ($gesperrt ? ' disabled' : '') . '>'
            . $esc(Lang::t('grenze.unbegrenzt')) . '</label>';
        $zeile = isset($o['darunter'])
            ? '<span class="fm-storage-spalte"><span class="fm-storage-eingabe">' . $feld . $haken . '</span>' . $o['darunter'] . '</span>'
            : $feld . $haken;
        return '<div class="fm-grenzfeld"><div class="fm-form-label"><label class="fm-form-label-text" for="' . $id . '">' . $esc((string)$o['label']) . '</label>'
            . '<span class="fm-form-control">' . $zeile . '</span></div>'
            . '<div class="fm-grenz-warnung" id="' . $id . '-warnung"' . ($ohne ? '' : ' hidden') . '><span>' . $esc((string)$o['warnung']) . '</span></div></div>' . "\n";
    }

    /** Eine wirksame Grenze als Text: Zahl oder "unbegrenzt". */
    public static function text(?int $wert): string
    {
        return $wert === null ? Lang::t('grenze.unbegrenzt') : (string)$wert;
    }
}
