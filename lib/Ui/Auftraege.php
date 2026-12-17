<?php
declare(strict_types=1);

namespace FM\Ui;

use FM\Lang;

/**
 * Reiter "Auftraege" der Standortseite (Fassung B aus dem Artefakt "Reiter
 * Auftraege", 2026-09-30): das Protokoll aller Auftraege an den LoxBerry.
 * Ausgeloest werden sie dort, wo man ihr Ergebnis sieht - Backup im Reiter
 * Backups, Fernwartung im Seitenkopf, Projektdatei unter Systemwerte,
 * Passwoerter im Tresor. Hier steht nur "Lebenszeichen anfordern", weil es
 * zu keinem anderen Reiter gehoert.
 *
 * Auftragsnamen, Zustaende und die bekannten Rueckmeldungen des Agenten
 * kommen uebersetzt aus lang/*.ini. Der Agent meldet deutsch ohne Umlaute
 * (agent/bin/fm_sync.pl, %HANDLER); eine unbekannte Rueckmeldung erscheint
 * unveraendert, damit nichts verschwindet, was ein neueres Plugin meldet.
 */
final class Auftraege
{
    /** Zustand => Badge-Klasse (fm.css, dieselben wie im Systemstatus). */
    const ZUSTAENDE = array(
        'queued'    => 'fm-badge-off',
        'delivered' => 'fm-badge-info',
        'done'      => 'fm-badge-ok',
        'failed'    => 'fm-badge-error',
    );

    /** Wortlaut des Agenten => Sprachschluessel (auftrag.rueck_*). */
    const RUECKMELDUNGEN = array(
        'pong' => 'pong',
        'Backup erzeugt' => 'backup_erzeugt',
        'Backup gesichert' => 'backup_erzeugt',
        'keine Ablage konfiguriert' => 'keine_ablage',
        'Projektdatei wird beim naechsten Lauf neu abgerufen' => 'projekt_neu',
        'Anforderung nicht ablegbar' => 'nicht_ablegbar',
        'Uebermittlung an den Tresor ist nicht aktiviert' => 'tresor_aus',
        'Neuer Tresor: Schluessel wird uebernommen, Passwoerter werden neu uebertragen' => 'tresor_neu',
        'Passwoerter werden neu uebertragen' => 'tresor_erneut',
        'Auftrag unvollstaendig' => 'unvollstaendig',
        'Tunnel gestartet' => 'tunnel_gestartet',
        'Tunnel nicht gestartet' => 'tunnel_nicht_gestartet',
        'Tunnel beendet' => 'tunnel_beendet',
        'Tunnel nicht beendet' => 'tunnel_nicht_beendet',
        'unbekannter Auftragstyp' => 'unbekannt',
        // Store::queuedJobs() - der Server selbst, nicht der Agent.
        'nicht quittiert nach 3 Auslieferungsversuchen' => 'nicht_quittiert',
    );

    /**
     * Wortlaut vor den Meldungscodes (Plugin bis 1.2.3, Firmware bis 1.0.1)
     * => Code aus FM\Meldungstext. Die Updates der Geraete kamen erst kurz
     * davor und standen nie in der Tabelle oben; ihre Auftraege bleiben im
     * Protokoll stehen.
     */
    const ALTE_CODES = array(
        'Plugin-Daten nicht lesbar' => 'job_plugin_daten',
        'keine release.cfg' => 'job_update_keine_releasecfg',
        'aktuell' => 'job_update_aktuell',
        'Archiv nicht ablegbar' => 'job_update_archiv_ablage',
        'plugininstall.pl nicht gestartet' => 'job_update_nicht_gestartet',
        'Zielversion ungueltig' => 'job_fw_version_ungueltig',
        'angenommen' => 'job_fw_angenommen',
    );

    /** Uebersetzter Name eines Auftragstyps, unbekannte roh. */
    public static function typText(string $typ): string
    {
        $k = 'auftrag.typ_' . $typ;
        $t = Lang::t($k);
        return $t !== $k ? $t : $typ;
    }

    public static function zustandText(string $zustand): string
    {
        return isset(self::ZUSTAENDE[$zustand]) ? Lang::t('auftrag.zustand_' . $zustand) : $zustand;
    }

    public static function zustandKlasse(string $zustand): string
    {
        return isset(self::ZUSTAENDE[$zustand]) ? self::ZUSTAENDE[$zustand] : 'fm-badge-off';
    }

    /** Uebersetzte Rueckmeldung; eine unbekannte kommt unveraendert zurueck. */
    public static function rueckText(string $roh, ?string $code = null, $args = null): string
    {
        // Neuere Gateways senden einen Code (FM\Meldungstext); die Tabelle
        // oben bleibt fuer aeltere.
        if ($code !== null && $code !== '') {
            require_once __DIR__ . '/../Meldungstext.php';
            $t = \FM\Meldungstext::text($code, $args, '');
            if ($t !== '') {
                return $t;
            }
        }
        if (isset(self::RUECKMELDUNGEN[$roh])) {
            return Lang::t('auftrag.rueck_' . self::RUECKMELDUNGEN[$roh]);
        }
        if (preg_match('/\ALaeufer meldete (-?[0-9]+)\z/', $roh, $m)) {
            return Lang::t('auftrag.rueck_backup_fehler', $m[1]);
        }
        $alt = null;
        $werte = array();
        if (isset(self::ALTE_CODES[$roh])) {
            $alt = self::ALTE_CODES[$roh];
        } elseif (preg_match('/\Agestartet \((.+)\)\z/', $roh, $m)) {
            $alt = 'job_update_gestartet';
            $werte = array($m[1]);
        } elseif (preg_match('/\AArchiv nicht ladbar \(HTTP (.+)\)\z/', $roh, $m)) {
            $alt = 'job_update_archiv_http';
            $werte = array($m[1]);
        }
        if ($alt !== null) {
            require_once __DIR__ . '/../Meldungstext.php';
            return \FM\Meldungstext::text($alt, $werte, $roh);
        }
        return $roh;
    }

    /**
     * Ziel eines Auftrags aus der Nutzlast, fuer die zweite Zeile der
     * Auftragsspalte. Nur die Geraetenummer und der Schalter "dauerhaft" -
     * sonst nichts aus payload: bei tunnel_open steht dort die
     * Challenge-Antwort.
     */
    public static function zielText(string $typ, array $payload, array $geraeteNamen): string
    {
        if ($typ === 'backup_now' || $typ === 'projekt_neu') {
            if (isset($payload['msno']) && is_numeric($payload['msno'])) {
                $msno = (int)$payload['msno'];
                return $msno === 0 ? Meldungen::geraetName(0, $geraeteNamen)
                    : Lang::t('auftrag.ziel_ms', Meldungen::geraetName($msno, $geraeteNamen), $msno);
            }
            return $typ === 'backup_now' ? Lang::t('auftrag.ziel_alle') : '';
        }
        if ($typ === 'tunnel_open' && isset($payload['dauer']) && $payload['dauer'] === 'dauerhaft') {
            return Lang::t('auftrag.ziel_dauerhaft');
        }
        return '';
    }

    /**
     * Banner nach einer Aktion aus diesem Umfeld (action.php) - gemeinsam
     * fuer site.php und miniserver.php (Backup aus dem Reiter Backup einer
     * Miniserver-Seite). Leerer Text = nicht von hier.
     *
     * @return array{klasse:string, text:string}
     */
    public static function banner(string $code): array
    {
        switch ($code) {
            case 'ok':
                return array('klasse' => 'fm-banner-info', 'text' => Lang::t('site.msg_ok'));
            case 'typ':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('site.msg_typ'));
            case 'geplant':
                return array('klasse' => 'fm-banner-warn', 'text' => Lang::t('site.msg_geplant'));
            case 'miniserver':
                return array('klasse' => 'fm-banner-danger', 'text' => Lang::t('site.msg_miniserver_unbekannt'));
        }
        return array('klasse' => '', 'text' => '');
    }

    /**
     * Inhalt des Reiters. $auftraege aus Site::auftraege(), $tage die
     * Aufbewahrung (Events::keepDaysFor()), $darfAusloesen ab Administrator.
     */
    public static function rendern(array $auftraege, array $geraeteNamen, string $siteId, string $csrf, bool $darfAusloesen, ?int $tage): string
    {
        $t = function (string $k): string { return Layout::esc(Lang::t($k)); };

        $h  = '<div class="fm-charts-werkzeug">' . "\n";
        $h .= '<div class="fm-charts-werkzeug-links"><p class="fm-charts-hinweis">'
            . Layout::esc($tage === null ? Lang::t('auftrag.hilfe_unbegrenzt') : Lang::t('auftrag.hilfe', $tage)) . '</p></div>' . "\n";
        if ($darfAusloesen) {
            $h .= '<div class="fm-charts-werkzeug-rechts">'
                . '<form method="post" action="action.php" class="fm-aktion-form">'
                . '<input type="hidden" name="site" value="' . Layout::esc($siteId) . '">'
                . '<input type="hidden" name="typ" value="ping">'
                . '<input type="hidden" name="csrf" value="' . Layout::esc($csrf) . '">'
                . '<button type="submit" class="fm-btn">' . self::iconPuls() . '<span>' . $t('auftrag.typ_ping') . '</span></button>'
                . '</form></div>' . "\n";
        }
        $h .= '</div>' . "\n";

        if (empty($auftraege)) {
            return $h . '<p class="fm-charts-hinweis">' . $t('auftrag.keine') . '</p>' . "\n";
        }

        // Filter: Auftragsarten aus den vorhandenen Zeilen, Zustaende fest.
        // Eigene Filternamen (auftragtyp/-zustand): fm.js stellt Filter nach
        // dem Neuladen ueber ihren NAMEN seitenweit wieder her - "zustand"
        // gibt es schon im Alarmmanagement und in den Einstellungen.
        $typen = array();
        foreach ($auftraege as $j) {
            $typen[(string)$j['type']] = self::typText((string)$j['type']);
        }
        asort($typen);
        $zustaende = array();
        foreach (array_keys(self::ZUSTAENDE) as $z) {
            $zustaende[$z] = self::zustandText($z);
        }
        $reset = function (string $was) use ($t): string {
            return '<button type="button" class="fm-btn-icon-aktion fm-btn-sekundaer" data-filter-reset="' . $was . '" '
                . 'aria-label="' . $t('site.filter_zuruecksetzen') . '" title="' . $t('site.filter_zuruecksetzen') . '">'
                . Layout::iconUndo() . '</button>' . "\n";
        };
        $h .= '<div class="fm-filter-block" data-filter-target="auftraege-tabelle">' . "\n";
        $h .= '<div class="fm-form-row fm-filter-zeile">' . "\n";
        $h .= Meldungen::filterAuswahl('auftragtyp', Lang::t('auftrag.spalte_auftrag'), $typen, Lang::t('common.alle'));
        $h .= Meldungen::filterAuswahl('auftragzustand', Lang::t('auftrag.spalte_zustand'), $zustaende, Lang::t('common.alle'));
        $h .= $reset('auswahl');
        $h .= '</div>' . "\n";
        $h .= '<div class="fm-form-row fm-filter-suche-zeile">' . "\n";
        $h .= '<label class="fm-form-label fm-filter-suche-feld"><span class="fm-form-label-text">' . $t('site.filter_suche') . '</span>'
            . '<span class="fm-form-control"><input type="search" data-filter="suche" placeholder="' . $t('auftrag.suche_platzhalter') . '"></span></label>' . "\n";
        $h .= $reset('suche');
        $h .= '</div>' . "\n";
        $h .= '</div>' . "\n";

        $h .= '<div class="fm-tabelle-wrap"><table class="fm-table" id="auftraege-tabelle"><thead><tr>'
            . '<th class="fm-col-zeitpunkt" data-sort-dir="desc">' . $t('auftrag.spalte_angelegt') . '</th>'
            . '<th>' . $t('auftrag.spalte_auftrag') . '</th>'
            . '<th class="fm-col-zustand">' . $t('auftrag.spalte_zustand') . '</th>'
            . '<th class="fm-col-von">' . $t('auftrag.spalte_von') . '</th>'
            . '<th class="fm-col-versuche fm-num">' . $t('auftrag.spalte_versuche') . '</th>'
            . '<th class="fm-col-rueck">' . $t('auftrag.spalte_rueck') . '</th>'
            . '</tr></thead><tbody>' . "\n";
        foreach ($auftraege as $j) {
            $typ = (string)$j['type'];
            $zustand = (string)$j['state'];
            $payload = json_decode((string)$j['payload'], true);
            $ziel = self::zielText($typ, is_array($payload) ? $payload : array(), $geraeteNamen);
            $roh = $j['result'] !== null ? (string)$j['result'] : '';
            $rueck = self::rueckText($roh, isset($j['result_code']) ? (string)$j['result_code'] : null,
                isset($j['result_args']) ? $j['result_args'] : null);
            // Kein Gateway fuehrt den Miniserver (Spec 2026-10-06-mehrere-
            // geraete, 5.4): der Auftrag wartet, bis eines ihn uebernimmt.
            if ($zustand === 'queued' && array_key_exists('device_id', $j) && $j['device_id'] === null && $rueck === '') {
                $rueck = Lang::t('auftrag.ohne_gateway');
            }
            $von = isset($j['von_name']) && $j['von_name'] !== null && $j['von_name'] !== '' ? (string)$j['von_name'] : '';
            $fehler = $zustand === 'failed';

            // data-*: Filterwerte roh (initFilter()), dazu alles fuers
            // Detail-Popup (initAuftragModal() in fm.js).
            $h .= '<tr data-auftragtyp="' . Layout::esc($typ) . '" data-auftragzustand="' . Layout::esc($zustand) . '"'
                . ' data-titel="' . Layout::esc(self::typText($typ)) . '"'
                . ' data-ziel="' . Layout::esc($ziel) . '"'
                . ' data-zustand-text="' . Layout::esc(self::zustandText($zustand)) . '"'
                . ' data-zustand-klasse="' . Layout::esc(self::zustandKlasse($zustand)) . '"'
                . ' data-angelegt="' . (int)$j['created_at'] . '"'
                . ' data-abgeholt="' . ($j['delivered_at'] !== null ? (int)$j['delivered_at'] : '') . '"'
                . ' data-bestaetigt="' . ($j['acked_at'] !== null ? (int)$j['acked_at'] : '') . '"'
                . ' data-versuche="' . (int)$j['attempts'] . '"'
                . ' data-von="' . Layout::esc($von) . '"'
                . ' data-rueck="' . Layout::esc($rueck) . '"'
                . ' data-rueck-roh="' . Layout::esc($rueck !== $roh ? $roh : '') . '">';
            $h .= '<td class="fm-col-zeitpunkt">' . Layout::zeit((int)$j['created_at']) . '</td>';
            $badge = '<span class="fm-badge ' . self::zustandKlasse($zustand) . '">' . Layout::esc(self::zustandText($zustand)) . '</span>';
            // Auf dem Handy faellt die Spalte Zustand weg, das Abzeichen
            // steht dann unter dem Auftrag (fm.css, fm-auftrag-zustand-mobil).
            $h .= '<td>' . Layout::esc(self::typText($typ))
                . ($ziel !== '' ? '<span class="fm-auftrag-ziel">' . Layout::esc($ziel) . '</span>' : '')
                . '<span class="fm-auftrag-zustand-mobil">' . $badge . '</span></td>';
            $h .= '<td class="fm-col-zustand">' . $badge . '</td>';
            $h .= '<td class="fm-col-von">' . ($von !== '' ? Layout::esc($von) : '-') . '</td>';
            $h .= '<td class="fm-col-versuche fm-num">' . (int)$j['attempts'] . '</td>';
            $h .= '<td class="fm-col-rueck' . ($fehler ? ' fm-auftrag-fehler' : '') . '">' . Layout::esc($rueck) . '</td>';
            $h .= '</tr>' . "\n";
        }
        $h .= '</tbody></table></div>' . "\n";

        return $h . self::detailPopup();
    }

    /** Detail zu einem Auftrag, befuellt von initAuftragModal() (fm.js). */
    private static function detailPopup(): string
    {
        $L = function (string $k): string { return Lang::t($k); };
        $inhalt = '<p class="fm-pop-untertitel"><span class="fm-badge" data-auftrag-zustand></span> <span data-auftrag-ziel></span></p>' . "\n"
            . Popup::wertliste(array(
                array($L('auftrag.spalte_von'), '<span data-auftrag-von></span>'),
                array($L('auftrag.detail_angelegt'), '<span data-auftrag-angelegt></span>'),
                array($L('auftrag.detail_abgeholt'), '<span data-auftrag-abgeholt></span>'),
                array($L('auftrag.detail_bestaetigt'), '<span data-auftrag-bestaetigt></span>'),
                array($L('auftrag.spalte_versuche'), '<span data-auftrag-versuche></span>'),
                array($L('auftrag.spalte_rueck'), '<span data-auftrag-rueck></span>'),
            ), ' style="max-width: none"')
            . '<div class="fm-auftrag-roh" data-auftrag-roh-zeile hidden>'
            . Popup::wertliste(array(array($L('auftrag.detail_wortlaut'), '<code data-auftrag-roh></code>')), ' style="max-width: none"')
            . '</div>' . "\n";
        $fuss = Popup::fuss('<button type="button" class="fm-btn fm-btn-sekundaer" data-modal-schliessen>'
            . Layout::esc($L('kopf.schliessen')) . '</button>');
        return Popup::karte('fm-auftrag-modal', '', $inhalt, $fuss, array(
            'breite' => 'klein',
            'klasse' => 'fm-auftrag-detail',
            'titelAttr' => ' data-auftrag-titel',
            'meldung' => '',
            'overlayAttr' => ' data-label-offen="' . Layout::esc($L('auftrag.detail_noch_nicht')) . '"'
                . ' data-label-versuche="' . Layout::esc($L('auftrag.detail_versuche')) . '"',
        ));
    }

    /** Pulslinie - Button "Lebenszeichen anfordern". */
    public static function iconPuls(): string
    {
        return Layout::aktionIconSvg('<path d="M3 12h4l2.5-6 4 12L16 12h5"/>');
    }

    /** Datenbank-Stapel - Button "Backup erstellen". */
    public static function iconBackup(): string
    {
        return Layout::aktionIconSvg('<ellipse cx="12" cy="6" rx="7" ry="2.6"/><path d="M5 6v6c0 1.4 3.1 2.6 7 2.6s7-1.2 7-2.6V6"/>'
            . '<path d="M5 12v6c0 1.4 3.1 2.6 7 2.6s7-1.2 7-2.6v-6"/>');
    }

    /** Durchgestrichene Glocke - Button "Stummschalten". */
    public static function iconStumm(): string
    {
        return Layout::aktionIconSvg('<path d="M6 16V11a6 6 0 0 1 9.5-4.9M18 10.5V16l1.5 2H6.5"/><path d="M10 20.5a2 2 0 0 0 4 0"/><path d="M3.5 3.5l17 17"/>');
    }

    /**
     * Button und Popup "Backup erstellen" (Vorlage C) fuer den Reiter
     * Backups. $optionen: msno => Beschriftung; mit $festMsno (Miniserver-
     * Seite) steht statt der Auswahl nur der Name, und der Rueckweg fuehrt
     * dorthin zurueck.
     *
     * @return array{knopf:string, popup:string}
     */
    public static function backupErstellen(string $siteId, string $csrf, array $optionen, ?int $festMsno = null): array
    {
        $esc = function (string $s): string { return Layout::esc($s); };
        $knopf = '<button type="button" class="fm-btn" data-modal-oeffnen="fm-backup-erstellen-modal">'
            . self::iconBackup() . '<span>' . $esc(Lang::t('auftrag.backup_erstellen')) . '</span></button>';
        $versteckt = '<input type="hidden" name="site" value="' . $esc($siteId) . '">'
            . '<input type="hidden" name="typ" value="backup_now">'
            . '<input type="hidden" name="csrf" value="' . $esc($csrf) . '">';
        if ($festMsno !== null) {
            $versteckt .= '<input type="hidden" name="backup_msno" value="' . (int)$festMsno . '">'
                . '<input type="hidden" name="rueckseite" value="miniserver">'
                . '<input type="hidden" name="msno" value="' . (int)$festMsno . '">';
            $feld = Popup::hinweis($esc(isset($optionen[$festMsno]) ? (string)$optionen[$festMsno] : ''));
        } else {
            $feld = '<select name="backup_msno"><option value="">' . $esc(Lang::t('auftrag.ziel_alle')) . '</option>';
            foreach ($optionen as $msno => $label) {
                $feld .= '<option value="' . (int)$msno . '">' . $esc((string)$label) . '</option>';
            }
            $feld .= '</select>';
        }
        $popup = Popup::formularKlein('fm-backup-erstellen-modal', Lang::t('auftrag.backup_erstellen'),
            array(array(Lang::t('auftrag.backup_geraet'), $feld, false)),
            Lang::t('auftrag.backup_erstellen'), '',
            array(
                'formAttr' => ' method="post" action="action.php" id="fm-backup-erstellen-form"',
                'versteckt' => $versteckt,
                'submit' => 'fm-backup-erstellen-form',
            ));
        return array('knopf' => $knopf, 'popup' => $popup);
    }
}
