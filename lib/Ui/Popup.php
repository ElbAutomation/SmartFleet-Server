<?php
declare(strict_types=1);

namespace FM\Ui;

/**
 * Bausteine fuer die Popups der Partner-UI (Spec 2026-09-29-popup-redesign,
 * Vorbild das Alarmregel-Popup). Jeder Helfer liefert HTML als String.
 *
 * Parameter mit Text ($titel, $label, ...) sind UNescaped und werden hier
 * escaped; Parameter mit HTML ($inhalt, $feld, $html, $iconSvg) und die
 * Attribut-Zusaetze ($attr, *Attr) werden unveraendert uebernommen - sie
 * kommen immer aus dem Code, nie aus Nutzerdaten.
 *
 * Das Verhalten (Reiter, Umschalter, abhaengige Felder, Fussknopf-Sperre)
 * steckt in assets/popup.js; der Markup-Vertrag steht dort im Kopf.
 */
final class Popup
{
    /** Kartenbreiten: klein 440, Vorgabe 640, mittel 720, breit 820 px. */
    private const BREITEN = array(
        'klein' => ' fm-pop-klein',
        '' => ' fm-modal-karte-breit',
        'mittel' => ' fm-modal-karte-breit fm-pop-mittel',
        'breit' => ' fm-modal-karte-breit fm-pop-breit',
    );

    /**
     * Overlay mit Karte, Kreuz, Titel, optional Untertitel, Meldungsplatz
     * oben, Inhalt und Fuss.
     *
     * @param array{breite?:string, untertitel?:string, titelAttr?:string, meldung?:string,
     *              overlayAttr?:string, offen?:bool, klasse?:string, kreuz?:bool} $o
     */
    public static function karte(string $id, string $titel, string $inhalt, string $fuss, array $o = array()): string
    {
        $breite = isset($o['breite']) && isset(self::BREITEN[$o['breite']]) ? self::BREITEN[$o['breite']] : self::BREITEN[''];
        $klasse = isset($o['klasse']) && $o['klasse'] !== '' ? ' ' . Layout::esc($o['klasse']) : '';
        $h  = '<div class="fm-modal-overlay" id="' . Layout::esc($id) . '"' . (empty($o['offen']) ? ' hidden' : '')
            . (isset($o['overlayAttr']) ? $o['overlayAttr'] : '') . '>' . "\n";
        $h .= '<div class="fm-modal-karte fm-pop' . $breite . $klasse . '" role="dialog" aria-modal="true">' . "\n";
        // 'kreuz' => false: ein Popup, das nur sein eigener Knopf schliesst
        // (Update-Lauf, data-modal-gesperrt).
        if (!isset($o['kreuz']) || $o['kreuz'] !== false) {
            $h .= '<button type="button" class="fm-modal-schliessen" data-modal-schliessen aria-label="'
                . Layout::esc(\FM\Lang::t('kopf.schliessen')) . '"></button>' . "\n";
        }
        $h .= '<h3 class="fm-modal-titel"' . (isset($o['titelAttr']) ? $o['titelAttr'] : '') . '>' . Layout::esc($titel) . '</h3>' . "\n";
        if (isset($o['untertitel']) && $o['untertitel'] !== '') {
            $h .= '<p class="fm-pop-untertitel">' . Layout::esc($o['untertitel']) . '</p>' . "\n";
        }
        $h .= (isset($o['meldung']) ? $o['meldung'] : self::meldung()) . "\n";
        return $h . $inhalt . $fuss . '</div>' . "\n" . '</div>' . "\n";
    }

    /**
     * Meldungsplatz oben (Fehler wie Erfolg), versteckt, mit Schliessen-
     * Kreuz. Der Text gehoert in das <span>, damit ein neuer Text den Knopf
     * nicht mit wegwirft.
     */
    public static function meldung(string $attr = ' data-pop-meldung', string $art = 'danger', string $text = ''): string
    {
        // Mit $text sichtbar: eine Meldung, die der Server beim Rendern
        // schon kennt (Fehler nach dem Absenden, Popup geht wieder auf).
        return '<div class="fm-banner fm-banner-' . Layout::esc($art) . ' fm-pop-meldung" role="status"' . $attr
            . ($text === '' ? ' hidden' : '') . '><span>' . Layout::esc($text) . '</span>'
            . '<button type="button" class="fm-banner-close" aria-label="' . Layout::esc(\FM\Lang::t('kopf.schliessen')) . '">'
            . Layout::iconX() . '</button></div>';
    }

    /**
     * Eine Rasterzeile Beschriftung + Feld.
     *
     * @param array{pflicht?:bool, attr?:string, oben?:bool, tag?:string} $o
     */
    public static function zeile(string $label, string $feld, array $o = array()): string
    {
        $tag = isset($o['tag']) && $o['tag'] === 'div' ? 'div' : 'label';
        return '<' . $tag . ' class="fm-form-label' . (empty($o['oben']) ? '' : ' fm-pop-oben') . '"' . (isset($o['attr']) ? $o['attr'] : '') . '>'
            . '<span class="fm-form-label-text">' . Layout::esc($label) . (empty($o['pflicht']) ? '' : ' ' . self::pflicht()) . '</span>'
            . '<span class="fm-form-control">' . $feld . '</span></' . $tag . '>' . "\n";
    }

    /** Wertanzeige unter einem Feld ("Aktueller Wert: ..."), kein Hilfetext. */
    public static function hinweis(string $html, string $attr = ''): string
    {
        return '<p class="fm-form-help fm-pop-wert"' . $attr . '>' . $html . '</p>' . "\n";
    }

    /** Pfade der kleinen Symbole fuer Reiter, Abschnitte und Umschalter. */
    private const ICONS = array(
        'person' => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c.9-3.6 3.7-5.6 7-5.6s6.1 2 7 5.6"/>',
        'rolle' => '<circle cx="9" cy="8" r="3.2"/><path d="M3 19c.8-3.2 3.2-5 6-5s5.2 1.8 6 5"/><circle cx="17" cy="9" r="2.4"/><path d="M16 14.2c2.4 0 4.2 1.6 5 4.3"/>',
        'schluessel' => '<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9M17 6l3 3M15 8l2 2"/>',
        'schild' => '<path d="M12 3 5 6v6c0 4 3 7 7 9 4-2 7-5 7-9V6z"/><path d="m9 12 2 2 4-4"/>',
        'pin' => '<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>',
        'server' => '<rect x="4" y="4" width="16" height="7" rx="1.5"/><rect x="4" y="13" width="16" height="7" rx="1.5"/><path d="M8 7.5h.01M8 16.5h.01"/>',
        'status' => '<circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="3"/>',
        'schloss' => '<rect x="5" y="10" width="14" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
        'link' => '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
        'auge' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'palette' => '<path d="M12 3a9 9 0 1 0 0 18c1.2 0 1.6-.9 1.2-1.8-.5-1.1.2-2.2 1.4-2.2H17a4 4 0 0 0 4-4c0-5.5-4-10-9-10z"/><circle cx="7.5" cy="11" r="1.2"/><circle cx="10" cy="7" r="1.2"/><circle cx="15" cy="7" r="1.2"/>',
        'kurve' => '<path d="M3 17l5-6 4 3 5-7 4 4"/><path d="M3 21h18"/>',
        'balken' => '<path d="M6 20V11M12 20V5M18 20v-6M3 20h18"/>',
        'tacho' => '<path d="M4 17a8 8 0 1 1 16 0"/><path d="m12 17 4-5"/>',
        'text' => '<path d="M5 6h14M12 6v13M9 19h6"/>',
        'sync' => '<path d="M20 11a8 8 0 0 0-14.5-4.5L4 8M4 4v4h4M4 13a8 8 0 0 0 14.5 4.5L20 16M20 20v-4h-4"/>',
        'uhr' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3 2"/>',
        'wuerfel' => '<rect x="4" y="4" width="16" height="16" rx="3"/><circle cx="9" cy="9" r="1.3" fill="currentColor"/><circle cx="15" cy="15" r="1.3" fill="currentColor"/><circle cx="15" cy="9" r="1.3" fill="currentColor"/><circle cx="9" cy="15" r="1.3" fill="currentColor"/>',
        'datei' => '<path d="M6 3h8l5 5v13H6z"/><path d="M14 3v5h5"/>',
        'griff' => '<path d="M9 6h.01M15 6h.01M9 12h.01M15 12h.01M9 18h.01M15 18h.01"/>',
        'formen' => '<circle cx="7.5" cy="7.5" r="3.5"/><rect x="13.5" y="4" width="7" height="7" rx="1"/><path d="M7.5 13.5 11.5 20h-8z"/><path d="M17 13.5v7M13.5 17h7"/>',
        'suche' => '<circle cx="11" cy="11" r="6.5"/><path d="m20 20-4.2-4.2"/>',
        'vorn' => '<rect x="3" y="8" width="7" height="8" rx="1.5" fill="currentColor" stroke="none"/><path d="M13 12h8"/>',
        'hinten' => '<path d="M3 12h8"/><rect x="14" y="8" width="7" height="8" rx="1.5" fill="currentColor" stroke="none"/>',
    );

    /** Kleines gezeichnetes Symbol (SVG), nie ein Schriftzeichen. */
    public static function icon(string $name): string
    {
        return isset(self::ICONS[$name]) ? Layout::aktionIconSvg(self::ICONS[$name]) : '';
    }

    /**
     * Wuerfel und Kopieren hinter einem neuen Passwort: der Wuerfel traegt
     * ein Zufallspasswort in Passwort und Wiederholung ein und zeigt beide
     * unmaskiert (popup.js, data-pop-zufall), Kopieren nimmt das Passwort
     * (fm.js, data-copy-target). Gehoert in ein .fm-pop-kombi hinter das Feld.
     */
    public static function passwortKnoepfe(string $pwId, string $wdhId): string
    {
        $zufall = Layout::esc(\FM\Lang::t('kopf.passwort_zufall'));
        $kopieren = Layout::esc(\FM\Lang::t('einstellungen.gemeinsam.kopieren_aria'));
        return '<button type="button" class="fm-btn-icon" data-pop-zufall="' . Layout::esc($pwId . ',' . $wdhId) . '" title="' . $zufall
            . '" aria-label="' . $zufall . '">' . self::icon('wuerfel') . '</button>'
            . '<button type="button" class="fm-btn-icon" data-copy-target="' . Layout::esc($pwId) . '" title="' . $kopieren
            . '" aria-label="' . $kopieren . '">' . Layout::iconCopy() . '</button>';
    }

    /**
     * $n unsichtbare Platzhalter in Knopfgroesse fuer ein .fm-pop-kombi:
     * so wird ein Feld ohne Knoepfe genau so lang wie das Feld mit Knoepfen
     * darueber (Passwort-Wiederholung unter dem Passwort mit Wuerfel und
     * Kopieren). Nicht fokussierbar, fuer Screenreader unsichtbar.
     */
    public static function knopfPlatz(int $n): string
    {
        return str_repeat('<span class="fm-btn-icon fm-pop-platz" aria-hidden="true"></span>', max(0, $n));
    }

    public static function pflicht(): string
    {
        return '<span class="fm-pop-pflicht" aria-hidden="true">*</span>';
    }

    /** Abschnittstitel mit Symbol und Linie. */
    public static function abschnitt(string $titel, string $iconSvg): string
    {
        return '<div class="fm-pop-abschnitt">' . $iconSvg . '<span>' . Layout::esc($titel) . '</span></div>' . "\n";
    }

    /**
     * Reiterleiste. $reiter = array(key => array(text, iconSvg)); ohne
     * $aktiv ist der erste aktiv.
     *
     * @param array<string, array{0:string, 1:string}> $reiter
     */
    public static function reiter(string $gruppe, array $reiter, string $aktiv = ''): string
    {
        if ($aktiv === '' || !isset($reiter[$aktiv])) {
            $aktiv = (string)array_key_first($reiter);
        }
        $h = '<div class="fm-pop-reiter" role="tablist">';
        foreach ($reiter as $key => $r) {
            $an = (string)$key === $aktiv;
            $h .= '<button type="button" role="tab" data-pop-reiter="' . Layout::esc($gruppe . ':' . $key) . '" aria-selected="'
                . ($an ? 'true' : 'false') . '" tabindex="' . ($an ? '0' : '-1') . '">' . $r[1] . '<span>' . Layout::esc($r[0]) . '</span></button>';
        }
        return $h . '</div>' . "\n";
    }

    public static function reiterInhalt(string $gruppe, string $key, string $html, bool $aktiv): string
    {
        return '<div class="fm-pop-reiter-inhalt" data-pop-reiter-inhalt="' . Layout::esc($gruppe . ':' . $key) . '" role="tabpanel"'
            . ($aktiv ? '' : ' hidden') . '>' . $html . '</div>' . "\n";
    }

    /**
     * Umschalter mit 2-4 Stellungen. Der Wert steht im Hidden-Feld $id -
     * Formulare schicken es mit, Seitenskripte lesen es wie jedes Feld.
     *
     * @param array<string, array{0:string, 1:string}> $stellungen wert => array(text, iconSvg|'')
     */
    public static function segment(string $id, array $stellungen, string $wert, string $attr = ''): string
    {
        $h = '<span class="fm-segment" role="group"><input type="hidden" id="' . Layout::esc($id) . '" value="' . Layout::esc($wert) . '"' . $attr . '>';
        foreach ($stellungen as $w => $s) {
            $h .= '<button type="button" data-pop-segment="' . Layout::esc($id) . '" data-wert="' . Layout::esc((string)$w) . '" aria-pressed="'
                . ((string)$w === $wert ? 'true' : 'false') . '">' . $s[1] . '<span>' . Layout::esc($s[0]) . '</span></button>';
        }
        return $h . '</span>';
    }

    /**
     * Nur-Lese-Zeilen "Bezeichnung - Wert".
     *
     * @param array<int, array{0:string, 1:string}> $zeilen array(labelText, wertHtml)
     */
    public static function wertliste(array $zeilen, string $attr = ''): string
    {
        $h = '<dl class="fm-wertliste"' . $attr . '>';
        foreach ($zeilen as $z) {
            $h .= '<div><dt>' . Layout::esc($z[0]) . '</dt><dd>' . $z[1] . '</dd></div>';
        }
        return $h . '</dl>';
    }

    public static function gefahrenzone(string $html): string
    {
        return '<div class="fm-gefahrenzone">' . $html . '</div>' . "\n";
    }

    public static function fuss(string ...$knoepfe): string
    {
        return '<div class="fm-modal-speichern-zeile">' . implode('', $knoepfe) . '</div>' . "\n";
    }

    /**
     * Vorlage C: kleines Formular (ein bis zwei Felder) - 440 px, Beschriftung
     * ueber dem Feld, Felder in voller Breite, Knopf im Fuss. Der Knopf ist
     * gesperrt, solange ein Pflichtfeld leer ist (data-pop-pflicht setzt der
     * Aufrufer ins Feld), mit 'geaendert' zusaetzlich, solange nichts
     * geaendert wurde (Umbenennen).
     *
     * @param list<array{0:string, 1:string, 2:bool}> $felder array(label, feldHtml, pflicht)
     * $o: formAttr (roh, am <form>), versteckt (html, Hidden-Felder am
     * Formularanfang), submit (Formular-ID: der Knopf schickt dieses
     * Formular per form-Attribut ab statt type="button"), meldung, geaendert,
     * offen (beim Laden sichtbar, etwa nach einem Fehler).
     *
     * @param array{formAttr?:string, versteckt?:string, submit?:string, meldung?:string, geaendert?:bool, offen?:bool} $o
     */
    public static function formularKlein(string $id, string $titel, array $felder, string $knopf, string $knopfAttr, array $o = array()): string
    {
        $inhalt = '<form class="fm-pop-felder"' . (isset($o['formAttr']) ? $o['formAttr'] : '') . '>'
            . (isset($o['versteckt']) ? $o['versteckt'] : '');
        // 270 = ein Feld plus Platz fuer eine einzeilige Meldung oben.
        $hoehe = 270;
        foreach ($felder as $i => $f) {
            $inhalt .= '<label class="fm-pop-feld-oben"><span>' . Layout::esc($f[0]) . (empty($f[2]) ? '' : ' ' . self::pflicht())
                . '</span>' . $f[1] . '</label>';
            if ($i > 0) {
                $hoehe += strpos($f[1], '<textarea') !== false ? 120 : 70;
            }
        }
        $inhalt .= '</form>' . "\n";
        $typ = isset($o['submit']) && $o['submit'] !== '' ? 'submit" form="' . Layout::esc($o['submit']) : 'button';
        $fuss = self::fuss('<button type="' . $typ . '" class="fm-btn" data-pop-absenden' . (empty($o['geaendert']) ? '' : ' data-pop-geaendert')
            . $knopfAttr . '>' . Layout::esc($knopf) . '</button>');
        $karte = self::karte($id, $titel, $inhalt, $fuss, array(
            'breite' => 'klein',
            'klasse' => 'fm-pop-kleinform',
            'meldung' => isset($o['meldung']) ? (string)$o['meldung'] : self::meldung(),
            'offen' => !empty($o['offen']),
        ));
        return str_replace('fm-pop-kleinform" role="dialog" aria-modal="true">',
            'fm-pop-kleinform" role="dialog" aria-modal="true" style="height: ' . $hoehe . 'px">', $karte);
    }

    /**
     * Rueckfrage zu "Alle Freigaben loeschen" (Vorlage E) - dieselbe in den
     * Reitern Charts, Dashboards und Systemschema; nur die Frage sagt, was
     * gelöscht wird. $knopfAttr ist der Hook des Seitenskripts.
     */
    public static function alleFreigabenAbfrage(string $id, string $knopfAttr, string $frageSchluessel): string
    {
        return self::loeschabfrage($id, array(
            'titel' => \FM\Lang::t('freigabe.alle_loeschen_titel'),
            'frage' => \FM\Lang::t($frageSchluessel),
            'folgen' => array('links' => \FM\Lang::t('loeschen.folge_links')),
            'knopf' => \FM\Lang::t('freigabe.endgueltig_loeschen_knopf'),
            'knopfAttr' => $knopfAttr,
        ));
    }

    /**
     * Vorlage E: Loeschabfrage bzw. Bestaetigung ohne Datenverlust (art
     * 'warn'). Symbol im Farbkreis, Titel, Frage mit fettem Namen, Folgen,
     * bei schweren Faellen Namenspruefung; Fuss Abbrechen + Aktion. Frage,
     * Folgen und Soll der Namenspruefung setzt das oeffnende Skript ueber
     * FMPopup.loeschabfrageFuellen() (popup.js).
     *
     * $o: titel (text), frage (Textvorlage mit {name}), folgen (array
     * key => Textvorlage, %d = Anzahl), name (bool, Namenspruefung), knopf
     * (text), knopfAttr (roh, der Hook des Seitenskripts), art ('loeschen'|
     * 'warn'), meldung (html, sonst die Vorgabe), form (array{action:string,
     * felder:string} fuer POST-Loeschungen; der Knopf schickt es per
     * form-Attribut ab, weil der Fuss ausserhalb des Formulars steht),
     * overlayAttr (roh, am Overlay).
     *
     * @param array<string, mixed> $o
     */
    public static function loeschabfrage(string $id, array $o): string
    {
        $warn = isset($o['art']) && $o['art'] === 'warn';
        $folgen = isset($o['folgen']) && is_array($o['folgen']) ? $o['folgen'] : array();
        $mitName = !empty($o['name']);
        $frage = isset($o['frage']) ? (string)$o['frage'] : '';

        $symbol = $warn
            ? Layout::aktionIconSvg('<path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5M12 17.2h.01"/>')
            : Layout::iconTrash();
        $i  = '<div class="fm-pop-symbol fm-pop-symbol-' . ($warn ? 'warn' : 'loeschen') . '">' . $symbol . '</div>' . "\n";
        $i .= '<p class="fm-pop-frage" data-pop-frage data-vorlage="' . Layout::esc($frage) . '">'
            . (strpos($frage, '{name}') === false ? Layout::esc($frage) : '') . '</p>' . "\n";
        $fest = '';
        foreach ($folgen as $v) {
            if (strpos((string)$v, '%d') === false && strpos((string)$v, '|') === false) {
                $fest .= '<li>' . Layout::esc((string)$v) . '</li>';
            }
        }
        $json = json_encode($folgen === array() ? array() : $folgen, JSON_UNESCAPED_UNICODE);
        $i .= '<ul class="fm-pop-folgen" data-pop-folgen data-vorlagen="' . Layout::esc($json === false ? '{}' : $json) . '"'
            . ($fest === '' ? ' hidden' : '') . '>' . $fest . '</ul>' . "\n";
        if ($mitName) {
            $i .= '<label class="fm-pop-name"><span data-pop-name-label data-vorlage="'
                . Layout::esc(\FM\Lang::t('loeschen.name_eintippen')) . '"></span>'
                . '<input type="text" data-pop-name data-pop-soll="" autocomplete="off" spellcheck="false"></label>' . "\n";
        }
        $formId = '';
        if (isset($o['form']) && is_array($o['form'])) {
            $formId = $id . '-form';
            $i .= '<form method="post" action="' . Layout::esc((string)$o['form']['action']) . '" id="' . Layout::esc($formId) . '">'
                . (string)$o['form']['felder'] . '</form>' . "\n";
        }
        $knopf = '<button type="' . ($formId === '' ? 'button' : 'submit" form="' . Layout::esc($formId)) . '" class="fm-btn '
            . ($warn ? 'fm-btn-warn-voll' : 'fm-btn-danger-voll') . '" data-pop-absenden' . (isset($o['knopfAttr']) ? $o['knopfAttr'] : '') . '>'
            . Layout::esc(isset($o['knopf']) ? (string)$o['knopf'] : '') . '</button>';
        $fuss = self::fuss('<button type="button" class="fm-btn fm-btn-sekundaer" data-modal-schliessen>'
            . Layout::esc(\FM\Lang::t('loeschen.abbrechen')) . '</button>', $knopf);

        // Feste Hoehe (Popup-Regeln), bemessen auf alle Folgen und die
        // Namenspruefung; kuerzere Faelle lassen unten Luft.
        $hoehe = 270 + 26 * count($folgen) + ($mitName ? 70 : 0);
        $karte = self::karte($id, isset($o['titel']) ? (string)$o['titel'] : '', $i, $fuss, array(
            'breite' => 'klein',
            'klasse' => 'fm-pop-abfrage',
            'meldung' => isset($o['meldung']) ? (string)$o['meldung'] : self::meldung(),
            'overlayAttr' => isset($o['overlayAttr']) ? (string)$o['overlayAttr'] : '',
        ));
        // Als Variable, damit fm.css auf schmalen Bildschirmen einen Zuschlag
        // geben kann (dort brechen die Folgen um).
        return str_replace('fm-pop-abfrage" role="dialog" aria-modal="true">',
            'fm-pop-abfrage" role="dialog" aria-modal="true" style="--fm-pop-h: ' . $hoehe . 'px">', $karte);
    }
}
