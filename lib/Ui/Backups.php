<?php
// Der Backup-Reiter (fm_backup, Nutzerwunsch: Filterleiste, Tabelle mit
// Umfangs-Haekchen und Download-Aktionen) - seit 2026-09-11 aus site.php
// hierher ausgelagert, weil miniserver.php denselben Inhalt zeigt, nur nach
// EINER Miniservernummer gefiltert (Nutzerwunsch: "die gleiche Ansicht auch
// fuer den Miniserver, nur nach dem Miniserver gefiltert" - dasselbe Muster
// wie zuvor schon bei FM\Ui\Meldungen fuer den Systemstatus-Reiter). Eine
// zweite, unabhaengige Kopie waere ein Wartungsrisiko - ein Fix an einer
// Stelle vergessen, und beide Seiten zeigen etwas anderes.
declare(strict_types=1);

namespace FM\Ui;

require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Meldungen.php';
require_once __DIR__ . '/TresorSchluessel.php';
require_once __DIR__ . '/../Lang.php';

final class Backups
{
    /** Pfeil in eine Ablage - Download. Gemeinsamer Ort: Layout::iconDownload(). */
    private static function iconDownload(): string
    {
        return Layout::iconDownload();
    }

    /** Raute/Hash - Pruefsummen-Download. Gemeinsamer Ort: Layout::iconHash(). */
    private static function iconHash(): string
    {
        return Layout::iconHash();
    }

    /**
     * Eine reine Anzeige-Zelle (System/Statistiken/Logs/Verschluesselung): ein
     * gezeichneter gruener Haken bei "ja", bei "nein" nichts Sichtbares (dasselbe Symbol wie
     * "Automatisch uebermittelt" im Passwort Tresor, Layout::iconCheck()). Kein Formular,
     * kein Name-Attribut: der Wert kommt nie beim Server an, es gibt nichts zu bedienen.
     * aria-label traegt den Zustand fuer Screenreader, da das <span> sonst keinen
     * zugaenglichen Namen hat.
     */
    private static function checkZelle(bool $an): string
    {
        $label = \FM\Lang::t($an ? 'common.ja' : 'common.nein');
        return '<td class="fm-col-check"><span class="fm-haken' . ($an ? ' fm-haken-an' : '') . '" role="img" aria-label="'
            . Layout::esc($label) . '">' . ($an ? Layout::iconCheck() : '') . '</span></td>';
    }

    /**
     * Rendert den kompletten Inhalt des Backup-Reiters: Hinweistext,
     * Filterleiste samt Suche, Tabelle. Von site.php (ungefiltert, alle
     * Miniserver des Standorts) UND miniserver.php (auf eine
     * Miniservernummer gefiltert, siehe FM\Ui\Site::backupsForMsno())
     * gleichermassen benutzt.
     *
     * @param array $backups Zeilen wie von FM\Ui\Site::backups()/
     *   backupsForMsno() geliefert.
     * @param array $geraeteNamen msno => Anzeigename (site.php: alle
     *   Geraete des Standorts; miniserver.php: nur der eine Eintrag dieses
     *   Geraets - ausreichend, weil $backups dort schon gefiltert ist).
     * @param string $knopf Button "Backup erstellen" (Auftraege::
     *   backupErstellen()), rechts neben dem Hinweis; leer ohne Rolle.
     * @param array $tresor Passwort Tresor des Standorts (Spec 2026-10-21-
     *   backup-tresor): site, ort (Standortname), vorhanden (bool), inhaber
     *   (bool, fuer den Link "Passwort Tresor einrichten"). Versiegelte
     *   Backups laden ueber das Masterpasswort-Popup (TresorSchluessel).
     */
    public static function rendern(array $backups, array $geraeteNamen, string $knopf = '', array $tresor = array()): void
    {
        $siteId = isset($tresor['site']) ? (string)$tresor['site'] : '';
        $ort = isset($tresor['ort']) ? (string)$tresor['ort'] : '';
        // Nicht per Layout::esc() escaped, anders als sonst ueberall auf
        // dieser Seite: der Text traegt bewusst echtes HTML (Link auf die
        // 7-Zip-Homepage, Nutzerwunsch) - dieselbe Ausnahme wie setup.php's
        // 'setup.frei.keine_verbindung'/'setup.upload.hinweis'. Der Text
        // kommt aus lang/*.ini, nicht von einem Nutzer - kein XSS-Risiko.
        // Ohne Tresor erstellt das Gateway kein Backup (Spec 2026-10-21,
        // Entscheidung 2): fester Hinweis wie bei den Projektdateien.
        $ohneTresor = !empty($tresor) && empty($tresor['vorhanden']);
        if ($ohneTresor) {
            echo '<div class="fm-banner fm-banner-info fm-banner-fest">' . Layout::esc(\FM\Lang::t('site.backups_ohne_tresor'))
                . (!empty($tresor['inhaber']) ? ' <a href="settings.php?tab=standort">' . Layout::esc(\FM\Lang::t('ms.projekt_tresor_einrichten')) . '</a>' : '')
                . '</div>' . "\n";
        }
        echo '<div class="fm-charts-werkzeug fm-backups-werkzeug"><div class="fm-charts-werkzeug-links">'
            . ($ohneTresor ? '' : '<p class="fm-form-help">' . \FM\Lang::t('site.backups_hinweis') . '</p>') . '</div>'
            . ($knopf !== '' ? '<div class="fm-charts-werkzeug-rechts">' . $knopf . '</div>' : '') . '</div>' . "\n";

        if (empty($backups)) {
            echo '<p>' . Layout::esc(\FM\Lang::t('site.keine_backups')) . '</p>' . "\n";
            return;
        }

        // Filterleiste (Nutzerwunsch: "genauso wie bei .../tab=meldungen")
        // - dieselbe Markup-Logik und dasselbe initFilter() (fm.js), nur
        // mit den fuer Backups sinnvollen Feldern: Miniserver sowie
        // Statistiken/Logs (die Umfangs-Spalten unten, siehe dort). Die
        // Optionsliste des Miniserver-Filters kommt aus den TATSAECHLICH
        // vorhandenen Zeilen (dasselbe Prinzip wie bei Meldungen::
        // rendern()) - auf miniserver.php bleibt dadurch automatisch nur
        // die eine Option uebrig, kein eigener Sonderfall noetig.
        $geraetOptionen = array();
        foreach ($backups as $b) {
            $geraetOptionen[(int)$b['msno']] = Meldungen::geraetName((int)$b['msno'], $geraeteNamen);
        }
        $jaNeinOptionen = array('ja' => \FM\Lang::t('common.ja'), 'nein' => \FM\Lang::t('common.nein'));
        echo '<div class="fm-filter-block" data-filter-target="backups-tabelle">' . "\n";
        echo '<div class="fm-form-row fm-filter-zeile">' . "\n";
        echo Meldungen::filterAuswahl(
            'miniserver', \FM\Lang::t('ms.spalte_miniserver'), $geraetOptionen, \FM\Lang::t('common.alle')
        );
        echo Meldungen::filterAuswahl(
            'statistiken', \FM\Lang::t('site.spalte_statistiken'), $jaNeinOptionen, \FM\Lang::t('common.alle')
        );
        echo Meldungen::filterAuswahl(
            'logs', \FM\Lang::t('site.spalte_logs'), $jaNeinOptionen, \FM\Lang::t('common.alle')
        );
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="auswahl" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_zuruecksetzen')) . '">' . Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        echo '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">'
            . Layout::esc(\FM\Lang::t('site.filter_suche')) . '</span>' . "\n";
        echo '<span class="fm-form-control"><input type="search" data-filter="suche" '
            . 'placeholder="' . Layout::esc(\FM\Lang::t('site.backups_filter_suche_platzhalter')) . '"></span></label>' . "\n";
        echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="suche" '
            . 'aria-label="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '" '
            . 'title="' . Layout::esc(\FM\Lang::t('site.filter_suche_zuruecksetzen')) . '">' . Layout::iconZuruecksetzen() . '</button>' . "\n";
        echo '</div>' . "\n";
        echo '</div>' . "\n";
        // Der kurze Hinweis unter dem Suchfeld (site.backups_hinweis_
        // verschluesselung) ist seit 2026-10-21 weg: Spalte Ablage und der
        // Text oben sagen dasselbe (Nutzerwunsch: weniger Hinweise).

        // fm-col-msno/-groesse/-dateien/-check: ab 640px ausgeblendet
        // (dasselbe Muster wie bei den Tabellen in settings.php) -
        // Miniserver, Zeitpunkt und die Download-Aktionen bleiben ohne
        // Bildlauf sichtbar. Die MS-Nummer (Nutzerwunsch) steht als eigene
        // Spalte NEBEN dem Namen, nicht dahinter im selben Feld -
        // Meldungen::geraetName() bleibt dadurch unveraendert
        // wiederverwendbar, und ein Standort mit zwei gleichnamigen
        // Miniservern bleibt in dieser Tabelle trotzdem unterscheidbar.
        //
        // System/Statistiken/Logs (Nutzerwunsch): drei reine
        // Anzeige-Spalten - System ist IMMER angehakt (jedes Backup enthaelt
        // die Systemkonfiguration), Statistiken/Logs richten sich nach
        // dem gespeicherten scope-Feld (fm_backup.scope, z.B.
        // "system+stats+logs" - siehe FM\Backup). data-nosort: die
        // Haekchen-Zellen haben keinen sortierbaren Textinhalt.
        echo '<table class="fm-table" id="backups-tabelle"><thead><tr>'
            . '<th>' . Layout::esc(\FM\Lang::t('ms.spalte_miniserver')) . '</th>'
            . '<th class="fm-col-msno fm-num">' . Layout::esc(\FM\Lang::t('site.spalte_ms_nummer')) . '</th>'
            . '<th data-sort-dir="desc">' . Layout::esc(\FM\Lang::t('site.spalte_zeitpunkt')) . '</th>'
            . '<th class="fm-col-groesse">' . Layout::esc(\FM\Lang::t('site.spalte_groesse')) . '</th>'
            . '<th class="fm-col-dateien">' . Layout::esc(\FM\Lang::t('site.spalte_dateien')) . '</th>'
            . '<th class="fm-col-check" data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_system')) . '</th>'
            . '<th class="fm-col-check" data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_statistiken')) . '</th>'
            . '<th class="fm-col-check" data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_logs')) . '</th>'
            // Ablage (Nutzerwunsch 2026-10-20): wie bei den Projektdateien,
            // obwohl es hier keine unverschluesselte Ablage gibt - macht die
            // Verschluesselung auf einen Blick deutlich und ersetzt seit
            // 2026-10-21 die Haekchen-Spalte "Verschluesselung".
            . '<th class="fm-col-ablage" data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_ablage')) . '</th>'
            . '<th data-nosort>' . Layout::esc(\FM\Lang::t('site.spalte_aktionen')) . '</th></tr></thead><tbody>' . "\n";
        foreach ($backups as $b) {
            $downloadHref = 'download.php?' . http_build_query(array('id' => (int)$b['id']));
            $scopeTeile = explode('+', (string)$b['scope']);
            $hatStats = in_array('stats', $scopeTeile, true);
            $hatLogs  = in_array('logs', $scopeTeile, true);
            echo '<tr data-miniserver="' . (int)$b['msno'] . '"'
                . ' data-statistiken="' . ($hatStats ? 'ja' : 'nein') . '"'
                . ' data-logs="' . ($hatLogs ? 'ja' : 'nein') . '">';
            echo '<td>' . Layout::esc(Meldungen::geraetName((int)$b['msno'], $geraeteNamen)) . '</td>';
            echo '<td class="fm-col-msno fm-num">' . (int)$b['msno'] . '</td>';
            echo '<td>' . Layout::zeit((int)$b['ts']) . '</td>';
            echo '<td class="fm-col-groesse fm-num">' . Layout::esc(Layout::groesse((int)$b['size'])) . '</td>';
            echo '<td class="fm-col-dateien fm-num">' . (int)$b['files'] . '</td>';
            echo self::checkZelle(true);
            echo self::checkZelle($hatStats);
            echo self::checkZelle($hatLogs);
            // Versiegelt (Passwort Tresor) oder Altbestand: 7z mit dem
            // Miniserver-Passwort, das zum Zeitpunkt der Sicherung galt.
            $siegel = isset($b['schluessel_tresor']) && is_string($b['schluessel_tresor']) ? $b['schluessel_tresor'] : '';
            if ($siegel !== '') {
                echo '<td class="fm-col-ablage"><span class="fm-badge fm-badge-ok fm-badge-schloss">' . Layout::iconLock()
                    . Layout::esc(\FM\Lang::t('site.ablage_verschluesselt')) . '</span></td>';
            } else {
                echo '<td class="fm-col-ablage"><span class="fm-badge fm-badge-off" title="'
                    . Layout::esc(\FM\Lang::t('site.ablage_ms_passwort_titel')) . '">'
                    . Layout::esc(\FM\Lang::t('site.ablage_ms_passwort')) . '</span></td>';
            }
            // Aktionen als Symbole, keine ausgeschriebenen Knoepfe
            // (Nutzerwunsch, dasselbe Muster wie ueberall sonst in der
            // Partner-UI, z.B. settings.php) - der sichtbare Inhalt ist nur
            // das Icon, aria-label/title tragen die Beschriftung.
            echo '<td>';
            $dlText = Layout::esc(\FM\Lang::t('site.backup_herunterladen'));
            $shaText = Layout::esc(\FM\Lang::t('site.backup_pruefsumme_herunterladen'));
            $geraet = Meldungen::geraetName((int)$b['msno'], $geraeteNamen);
            if ($siegel !== '') {
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer"'
                    . TresorSchluessel::ausloeser('download.php', array('id' => (string)(int)$b['id']), $siegel, $siteId,
                        'tresordl.titel_backup', 'tresordl.knopf_herunterladen', array($ort, $geraet))
                    . ' aria-label="' . $dlText . '" title="' . $dlText . '">' . self::iconDownload() . '</button> ';
            } else {
                echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref) . '" '
                    . 'aria-label="' . $dlText . '" title="' . $dlText . '">' . self::iconDownload() . '</a> ';
            }
            // Die Pruefsumme des 7z kennt der Server bei einem versiegelten
            // Backup erst nach dem ersten Entschluesseln.
            if ($siegel !== '' && (!isset($b['sha256_klar']) || $b['sha256_klar'] === null || $b['sha256_klar'] === '')) {
                echo '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer"'
                    . TresorSchluessel::ausloeser('download.php', array('id' => (string)(int)$b['id'], 'sha256' => '1'), $siegel, $siteId,
                        'tresordl.titel_pruefsumme', 'tresordl.knopf_herunterladen', array($ort, $geraet))
                    . ' aria-label="' . $shaText . '" title="' . $shaText . '">' . self::iconHash() . '</button>';
            } else {
                echo '<a class="fm-btn-icon-aktion fm-btn-sekundaer" href="' . Layout::esc($downloadHref . '&sha256=1') . '" '
                    . 'aria-label="' . $shaText . '" title="' . $shaText . '">' . self::iconHash() . '</a>';
            }
            echo '</td>';
            echo '</tr>' . "\n";
        }
        echo '</tbody></table>' . "\n";
    }
}
