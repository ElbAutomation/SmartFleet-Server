<?php
// HTML des Reiters "Updates" (Spec 2026-09-28-server-updates, Abschnitt 7).
// Reine Ausgabe aus UpdatePlaner::uebersicht(); das Verhalten steckt in
// assets/updates.js, die Texte fuer das Skript liegen in data-texte.
declare(strict_types=1);

namespace FM\Ui;

use FM\Lang;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Popup.php';

final class UpdatesReiter
{
    const SKRIPT_TEXTE = array(
        'update.pruefung_ok', 'update.gespeichert', 'update.fortschritt', 'update.geaendert',
        'update.schritt.laden', 'update.schritt.pruefen', 'update.schritt.entpacken', 'update.schritt.sichern',
        'update.schritt.wartung', 'update.schritt.kopieren', 'update.schritt.migrieren', 'update.schritt.abschluss',
        'update.schritt.fertig', 'update.schritt.fehler', 'update.schritt.zurueckgespielt',
        'update.code.signatur', 'update.code.nicht_neuer', 'update.code.stufe', 'update.code.php', 'update.code.laeuft',
        'update.code.groesse', 'update.code.offset', 'update.code.stueck', 'update.code.pruefsumme', 'update.code.upload',
        'update.code.fenster', 'update.code.nichts', 'update.code.rueckfall', 'update.code.sitzung',
        'update.code.berechtigung', 'update.code.intern', 'update.code.lizenz', 'update.code.rueckfall_offen', 'update.paket_version',
        'update.meldung_schliessen', 'update.pruefung_neu', 'update.pruefung_keine', 'update.code.pruefung',
        'update.code.gesperrt', 'update.code.statistik_gesperrt',
    );

    public static function html(array $d, string $csrf): string
    {
        $t = function (string $k, ...$args): string {
            return Layout::esc(Lang::t($k, ...$args));
        };
        $texte = array();
        foreach (self::SKRIPT_TEXTE as $k) {
            $texte[substr($k, strlen('update.'))] = Lang::t($k);
        }
        $h = '<div class="fm-update" id="fm-update" data-csrf="' . Layout::esc($csrf) . '" data-texte="'
            . Layout::esc((string)json_encode($texte, JSON_UNESCAPED_UNICODE)) . '">' . "\n";
        $h .= '<div id="fm-update-meldung" aria-live="polite"></div>' . "\n";

        // Stand
        $h .= '<h3>' . $t('update.stand_titel') . '</h3>' . "\n";
        $h .= '<table class="fm-table fm-update-stand"><tbody>' . "\n";
        $h .= '<tr><td>' . $t('update.installiert') . '</td><td>SmartFleet ' . Layout::esc($d['installiert']) . '</td></tr>' . "\n";
        $h .= '<tr><td>' . $t('update.letzte_pruefung') . '</td><td><span id="fm-update-letzte-pruefung">'
            . ($d['letzte_pruefung'] > 0 ? Layout::zeit((int)$d['letzte_pruefung']) : $t('update.nie')) . '</span>';
        if (!$d['pruefen_aus']) {
            $h .= ' <button type="button" class="fm-btn-icon" id="fm-update-pruefen" aria-label="' . $t('update.jetzt_pruefen')
                . '" title="' . $t('update.jetzt_pruefen') . '">' . Layout::iconAktualisieren() . '</button>';
        }
        $h .= '</td></tr>' . "\n";
        $zuletzt = isset($d['letztes_update']) ? (int)$d['letztes_update'] : 0;
        $h .= '<tr><td>' . $t('update.letztes_update') . '</td><td>'
            . ($zuletzt > 0 ? Layout::zeit($zuletzt) : $t('update.nie')) . '</td></tr>' . "\n";
        // Protokoll des letzten Laufs, fuer eine Supportanfrage - auch nach
        // einem automatischen Update, dessen Popup niemand gesehen hat.
        $mitLog = is_array($d['zustand']) && !empty($d['zustand']['log']) && !$d['laeuft'];
        $h .= '<tr id="fm-update-protokoll"' . ($mitLog ? '' : ' hidden') . '><td>' . $t('update.log_letztes') . '</td><td>'
            . '<a class="fm-btn-icon" href="update-api.php?log=1" download aria-label="' . $t('update.log_download')
            . '" title="' . $t('update.log_download') . '">' . Layout::iconDownload() . '</a></td></tr>' . "\n";
        $h .= '</tbody></table>' . "\n";
        if ($d['pruefen_aus']) {
            $h .= '<p class="fm-form-help">' . $t('update.pruefen_aus') . '</p>' . "\n";
        }

        // Fortschritt eines Laufs (vom Skript gefuellt)
        $h .= '<div id="fm-update-lauf" hidden>' . "\n"
            . '<p id="fm-update-lauf-text"></p>' . "\n"
            . '<div class="fm-fortschritt"><div class="fm-fortschritt-balken" id="fm-update-balken"></div></div>' . "\n"
            . '<p class="fm-update-knoepfe">'
            . '<button type="button" class="fm-btn" id="fm-update-fortsetzen" hidden>' . $t('update.fortsetzen') . '</button> '
            . '<button type="button" class="fm-btn fm-btn-sekundaer" id="fm-update-zurueck" hidden>' . $t('update.zurueckspielen') . '</button>'
            . '</p>' . "\n" . '</div>' . "\n";

        // Popup fuer den Lauf (Nutzerwunsch 2026-09-28): Fortschritt und
        // ausfuehrliches Protokoll; schliesst nur ueber OK nach dem Ende -
        // data-modal-gesperrt nimmt es aus der Escape-Behandlung in fm.js.
        // Popup-Redesign (Variante Schrittliste): Balken mit Prozent und
        // aktuellem Schritt, darunter die acht Schritte mit Haken,
        // Drehkreis und Kreuz (updates.js, schrittStand()); das Protokoll
        // eingeklappt samt Download. OK erst nach dem Ende, kein Kreuz.
        $liste = '';
        foreach (array('laden', 'pruefen', 'entpacken', 'sichern', 'wartung', 'kopieren', 'migrieren', 'abschluss') as $s) {
            $liste .= '<li data-schritt="' . $s . '"><span class="fm-schritt-punkt" aria-hidden="true">'
                . '<span class="fm-schritt-haken">' . Layout::iconCheck() . '</span><span class="fm-schritt-kreuz">' . Layout::iconX() . '</span></span>'
                . '<span>' . $t('update.schritt.' . $s) . '</span></li>';
        }
        $inhalt = '<div class="fm-fortschritt"><div class="fm-fortschritt-balken" id="fm-update-modal-balken"></div></div>' . "\n"
            . '<p class="fm-update-fz"><span class="fm-update-modal-schritt" id="fm-update-modal-schritt"></span>'
            . '<span id="fm-update-modal-prozent"></span></p>' . "\n"
            . '<ul class="fm-schrittliste">' . $liste . '</ul>' . "\n"
            . '<details class="fm-update-protokoll"><summary>' . $t('update.log_titel') . '</summary>'
            . '<div class="fm-update-log-kopf"><a class="fm-btn-icon" href="update-api.php?log=1" download aria-label="' . $t('update.log_download')
            . '" title="' . $t('update.log_download') . '">' . Layout::iconDownload() . '</a></div>'
            . '<pre class="fm-update-log" id="fm-update-log" tabindex="0"></pre></details>' . "\n";
        $h .= Popup::karte('fm-update-modal', '', $inhalt,
            Popup::fuss('<button type="button" class="fm-btn" id="fm-update-ok" disabled>' . $t('update.ok') . '</button>'),
            array(
                'kreuz' => false,
                'overlayAttr' => ' data-modal-gesperrt',
                'titelAttr' => ' id="fm-update-modal-titel"',
                'meldung' => '<div class="fm-update-modal-meldung" id="fm-update-modal-meldung" aria-live="polite"></div>',
            ));


        // Verfuegbare Versionen - eigener Block: nach "Jetzt pruefen" ersetzt
        // updates.js nur ihn, statt die Seite neu zu laden.
        $h .= '<div id="fm-update-verfuegbar">' . "\n" . '<hr>' . "\n" . '<h3>' . $t('update.verfuegbar_titel') . '</h3>' . "\n";
        if (count($d['verfuegbar']) === 0) {
            $h .= '<p>' . $t('update.keine_neuere') . '</p>' . "\n";
        } else {
            $h .= '<div class="fm-tabelle-wrap"><table class="fm-table"><thead><tr><th>' . $t('update.spalte_version') . '</th><th>'
                . $t('update.spalte_datum') . '</th><th>' . $t('update.spalte_hinweis') . '</th></tr></thead><tbody>' . "\n";
            $sprache = Lang::aktuell();
            foreach ($d['verfuegbar'] as $e) {
                $hinweis = (isset($e['hinweis'][$sprache]) && $e['hinweis'][$sprache] !== '') ? $e['hinweis'][$sprache] : $e['hinweis']['de'];
                $marken = '';
                if ($e['stufe']) {
                    $marken .= ' <span class="fm-update-marke">' . $t('update.stufe') . '</span>';
                }
                if ($e['nur_manuell'] && $d['maintenance']) {
                    $marken .= ' <span class="fm-update-marke">' . $t('update.nur_manuell') . '</span>';
                }
                $h .= '<tr><td>' . Layout::esc($e['v']) . $marken . '</td><td>' . Layout::zeit((int)$e['datum'], 'date')
                    . '</td><td>' . Layout::esc((string)$hinweis) . '</td></tr>' . "\n";
            }
            $h .= '</tbody></table></div>' . "\n";
        }
        $h .= '</div>' . "\n";

        // Voraussetzungen
        $h .= '<hr>' . "\n" . '<h3>' . $t('update.voraussetzungen') . '</h3>' . "\n" . '<ul class="fm-update-vor">' . "\n";
        $alle = true;
        foreach (array('entpacken', 'netz', 'daten') as $k) {
            $ok = !empty($d['voraussetzungen'][$k]);
            $alle = $alle && ($ok || $k === 'netz');
            // Statuspunkt wie in Nutzer- und Standortliste (.fm-status-punkt):
            // gruen mit Haken bzw. rot mit Kreuz; das Wort bleibt Beschriftung.
            $wort = $t($ok ? 'update.vor.ja' : 'update.vor.nein');
            $h .= '<li><span class="fm-status-punkt" data-status="' . ($ok ? 'aktiv' : 'inaktiv') . '" role="img"'
                . ' aria-label="' . $wort . '" title="' . $wort . '"></span> ' . $t('update.vor.' . $k) . '</li>' . "\n";
        }
        $h .= '</ul>' . "\n";
        if (!$alle) {
            $h .= '<p class="fm-form-help">' . $t('update.vor.ftp') . '</p>' . "\n";
        }

        // Automatisch
        $h .= '<hr>' . "\n" . '<h3>' . $t('update.auto_titel') . '</h3>' . "\n";
        if (!$d['maintenance']) {
            $h .= '<div class="fm-banner fm-banner-info fm-banner-fest">' . $t('update.auto_lizenz') . '</div>' . "\n";
        } elseif ($d['upd'] === null) {
            $h .= '<p>' . $t('update.auto_upd_fehlt') . '</p>' . "\n";
        } else {
            $h .= '<p>' . str_replace('%s', Layout::zeit((int)$d['upd'], 'date'), $t('update.auto_bis'))
                . ' ' . $t('update.auto_empfehlung') . '</p>' . "\n";
            if ($d['fenster_fehler'] !== '') {
                $h .= '<div class="fm-banner fm-banner-warn">' . $t('update.fenster_config_fehler') . '</div>' . "\n";
            }
            if (!$d['agenten']) {
                $h .= '<div class="fm-banner fm-banner-warn">' . $t('update.keine_agenten') . '</div>' . "\n";
            }
            if (isset($d['fehlversion']) && $d['fehlversion'] !== '') {
                $h .= '<div class="fm-banner fm-banner-warn">' . $t('update.fehlversion', $d['fehlversion']) . '</div>' . "\n"
                    . '<p class="fm-update-knoepfe"><button type="button" class="fm-btn fm-btn-sekundaer" id="fm-update-erneut">'
                    . $t('update.erneut') . '</button></p>' . "\n";
            }
            $gesperrtA = $d['auto_gesperrt'] ? ' disabled' : '';
            $gesperrtF = $d['fenster_gesperrt'] ? ' disabled' : '';
            $h .= '<form class="fm-update-auto" id="fm-update-auto">' . "\n";
            $h .= '<div class="fm-form-row"><label class="fm-form-label"><span class="fm-form-label-text">' . $t('update.auto_schalter')
                . ($d['auto_gesperrt'] ? ' (' . $t('update.gesperrt_config') . ')' : '') . '</span><span class="fm-form-control">'
                . '<label class="fm-switch"><input type="checkbox" id="fm-update-auto-an"' . ($d['auto'] ? ' checked' : '') . $gesperrtA . '>'
                . '<span class="fm-switch-track"></span></label></span></label></div>' . "\n";
            // Vier feste Sechs-Stunden-Fenster in Ortszeit (Nutzerwunsch
            // 2026-09-28); updates.js waehlt das gespeicherte (UTC) aus und
            // rechnet beim Speichern zurueck. Ein Fenster ausserhalb der vier
            // (config.php, aelterer Stand) haengt das Skript als eigene
            // Option an.
            $h .= '<div class="fm-form-row" data-fenster-utc="' . Layout::esc($d['fenster']) . '">'
                . '<label class="fm-form-label" for="fm-update-fenster"><span class="fm-form-label-text">' . $t('update.fenster')
                . ($d['fenster_gesperrt'] ? ' (' . $t('update.gesperrt_config') . ')' : '') . '</span><span class="fm-form-control">'
                . '<select class="fm-input" id="fm-update-fenster"' . $gesperrtF . '>';
            foreach (array(0, 6, 12, 18) as $von) {
                $h .= '<option value="' . $von . '">' . $t('update.fenster_option', $von, $von + 6) . '</option>';
            }
            $h .= '</select></span></label></div>' . "\n";
            // Immer im Markup: updates.js setzt die Zeile nach dem Speichern.
            $termin = ($d['naechster_termin'] > 0 && $d['auto']) ? (int)$d['naechster_termin'] : 0;
            $h .= '<p id="fm-update-termin"' . ($termin > 0 ? '' : ' hidden') . '>' . $t('update.naechster_termin') . ': '
                . Layout::zeit($termin) . '</p>' . "\n";
            if (!$d['auto_gesperrt'] || !$d['fenster_gesperrt']) {
                $h .= '<p class="fm-update-knoepfe"><button type="submit" class="fm-btn">' . $t('update.speichern') . '</button></p>' . "\n";
            }
            $h .= '</form>' . "\n";
        }

        // Updates der Geraete (Spec 2026-10-06-geraete-updates, 2.1): Gateways und
        // LoxBerry-Plugins dieser Installation; vier Fenster wie oben (UTC
        // gespeichert, updates.js rechnet in Ortszeit um).
        if (isset($d['geraete']) && is_array($d['geraete'])) {
            $g = $d['geraete'];
            $sperrA = !empty($g['gesperrt_auto']) ? ' disabled' : '';
            $sperrF = !empty($g['gesperrt_fenster']) ? ' disabled' : '';
            $h .= '<hr>' . "\n" . '<h3>' . $t('geraeteupdate.titel') . '</h3>' . "\n";
            $h .= '<p>' . $t('geraeteupdate.hinweis') . '</p>' . "\n";
        }
        if (isset($d['geraete']) && is_array($d['geraete']) && empty($d['geraete']['lizenz'])) {
            // Ohne "maintenance" wie beim Server: Hinweis statt Formular.
            $h .= '<div class="fm-banner fm-banner-info fm-banner-fest">' . $t('update.auto_lizenz') . '</div>' . "\n";
        } elseif (isset($d['geraete']) && is_array($d['geraete'])) {
            $h .= '<form class="fm-update-auto" id="fm-geraete-update">' . "\n";
            $h .= '<div class="fm-form-row"><label class="fm-form-label"><span class="fm-form-label-text">' . $t('geraeteupdate.schalter')
                . ($sperrA !== '' ? ' (' . $t('update.gesperrt_config') . ')' : '') . '</span><span class="fm-form-control">'
                . '<label class="fm-switch"><input type="checkbox" id="fm-geraete-update-an"' . (!empty($g['auto']) ? ' checked' : '') . $sperrA . '>'
                . '<span class="fm-switch-track"></span></label></span></label></div>' . "\n";
            $h .= '<div class="fm-form-row" data-geraete-fenster-utc="' . Layout::esc((string)$g['fenster']) . '">'
                . '<label class="fm-form-label" for="fm-geraete-update-fenster"><span class="fm-form-label-text">' . $t('update.fenster')
                . ($sperrF !== '' ? ' (' . $t('update.gesperrt_config') . ')' : '') . '</span><span class="fm-form-control">'
                . '<select class="fm-input" id="fm-geraete-update-fenster"' . $sperrF . '>';
            foreach (array(0, 6, 12, 18) as $von) {
                $h .= '<option value="' . $von . '">' . $t('update.fenster_option', $von, $von + 6) . '</option>';
            }
            $h .= '</select></span></label></div>' . "\n";
            if ($sperrA === '' || $sperrF === '') {
                $h .= '<p class="fm-update-knoepfe"><button type="submit" class="fm-btn">' . $t('update.speichern') . '</button></p>' . "\n";
            }
            $h .= '</form>' . "\n";
        }

        // Installationsstatistik (Spec 2026-10-30): Schalter, letzte Meldung
        // und die Werte, die die naechste Meldung enthaelt.
        if (isset($d['statistik']) && is_array($d['statistik'])) {
            $s = $d['statistik'];
            $sperr = !empty($s['gesperrt']) ? ' disabled' : '';
            $h .= '<hr>' . "\n" . '<h3>' . $t('statistik.titel') . '</h3>' . "\n";
            $h .= '<p>' . $t('statistik.hinweis') . '</p>' . "\n";
            $h .= '<form class="fm-update-auto" id="fm-statistik">' . "\n";
            $h .= '<div class="fm-form-row"><label class="fm-form-label"><span class="fm-form-label-text">' . $t('statistik.schalter')
                . ($sperr !== '' ? ' (' . $t('update.gesperrt_config') . ')' : '') . '</span><span class="fm-form-control">'
                . '<label class="fm-switch"><input type="checkbox" id="fm-statistik-an"' . (!empty($s['an']) ? ' checked' : '') . $sperr . '>'
                . '<span class="fm-switch-track"></span></label></span></label></div>' . "\n";
            if (!empty($s['an']) && (int)$s['zuletzt'] > 0) {
                $h .= '<p>' . $t('statistik.zuletzt') . ': ' . Layout::zeit((int)$s['zuletzt']) . '</p>' . "\n";
            }
            $h .= '<p><strong>' . $t('statistik.werte_titel') . '</strong></p>' . "\n"
                . '<table class="fm-table fm-table-eigenschaften fm-statistik-werte">' . "\n";
            foreach (array('id', 'version', 'lizenz', 'standorte', 'gateways', 'miniserver', 'php') as $feld) {
                $wert = isset($s['daten'][$feld]) ? (string)$s['daten'][$feld] : '';
                $h .= '<tr><td>' . $t('statistik.feld.' . $feld) . '</td><td><code>' . Layout::esc($wert) . '</code></td></tr>' . "\n";
            }
            $h .= '</table>' . "\n";
            if ($sperr === '') {
                $h .= '<p class="fm-update-knoepfe"><button type="submit" class="fm-btn">' . $t('update.speichern') . '</button></p>' . "\n";
            }
            $h .= '</form>' . "\n";
        }

        // Manuell
        // Legt config.php Updates fest, bleibt der Abschnitt sichtbar, Upload
        // und Installieren sind gesperrt (Variante C, Nutzerwahl 2026-10-01).
        $manuellGesperrt = !empty($d['manuell_gesperrt']);
        $hochladen = $alle && !$manuellGesperrt;
        $h .= '<hr>' . "\n" . '<h3>' . $t('update.manuell_titel')
            . ($manuellGesperrt ? ' (' . $t('update.manuell_gesperrt') . ')' : '') . '</h3>' . "\n";
        // {link}: nach dem Escapen ein echter Link auf die Download-Seite.
        $h .= '<p class="fm-form-help">' . str_replace('{link}',
            '<a href="https://smartfleetmanager.de/download/" target="_blank" rel="noopener">smartfleetmanager.de/download</a>',
            $t('update.manuell_hilfe')) . '</p>' . "\n";
        // Nach erfolgreicher Pruefung ersetzt ein Kasten mit Dateiname und
        // Haken die Upload-Flaeche (Nutzerwunsch 2026-09-28) - auch nach
        // einem Neuladen der Seite, solange das Paket bereitliegt.
        $bereit = (isset($d['upload']) && is_array($d['upload'])) ? $d['upload'] : null;
        $h .= '<div class="fm-dropzone" id="fm-update-dropzone" tabindex="0"' . ($bereit !== null ? ' hidden' : '') . '>' . "\n"
            . '<input type="file" id="fm-update-datei" accept=".zip" hidden' . ($hochladen ? '' : ' disabled') . '>' . "\n"
            . '<button type="button" class="fm-btn fm-btn-sekundaer" id="fm-update-datei-knopf"' . ($hochladen ? '' : ' disabled') . '>'
            . $t('update.datei_waehlen') . '</button>' . "\n"
            . '</div>' . "\n"
            . '<div class="fm-dropzone fm-update-bereit" id="fm-update-bereit" data-v="' . Layout::esc($bereit !== null ? $bereit['v'] : '') . '"'
            . ($bereit !== null ? '' : ' hidden') . '>'
            . '<span class="fm-status-punkt" data-status="aktiv" role="img" aria-label="' . $t('update.paket_geprueft')
            . '" title="' . $t('update.paket_geprueft') . '"></span>'
            . '<span id="fm-update-bereit-name">' . Layout::esc($bereit !== null ? $bereit['name'] : '') . '</span>'
            . '<span class="fm-update-bereit-version" id="fm-update-bereit-version">'
            . ($bereit !== null ? $t('update.paket_version', $bereit['v']) : '') . '</span>'
            . '</div>' . "\n"
            . '<div class="fm-fortschritt" id="fm-update-upload" hidden><div class="fm-fortschritt-balken"></div></div>' . "\n"
            . '<p class="fm-update-knoepfe">'
            . '<button type="button" class="fm-btn" id="fm-update-installieren"' . ($bereit !== null && !$manuellGesperrt ? '' : ' hidden') . '>'
            . $t('update.installieren') . '</button>'
            . '<button type="button" class="fm-btn fm-btn-danger" id="fm-update-abbrechen"' . ($bereit !== null ? '' : ' hidden') . '>'
            . $t('update.abbrechen') . '</button></p>' . "\n";
        $h .= '</div>' . "\n";
        return $h;
    }
}
