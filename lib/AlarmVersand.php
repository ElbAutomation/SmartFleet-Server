<?php
// Alarmmanagement: Empfaenger aufloesen und Mails verschicken (Spec 6).
// Loest FM\AlarmMail ab, das nur an config.php['admin_mail'] schickte.
//
// Empfaenger werden beim AUSLOESEN aufgeloest, nicht beim Speichern: ein
// neuer Administrator ist automatisch dabei, ein Nutzer ohne Zugriff mehr
// auf den Standort bekommt nichts mehr.
//
// EINE MAIL JE ADRESSE UND LAUF (dieselbe Ueberlegung wie Subsystem 6: ein
// Netzausfall ist ein Ereignis). Wer in drei Regeln steht, bekommt eine Mail
// mit drei Eintraegen.
//
// Der Riegel sitzt in AlarmLauf (gemeldet_at vor dem Versand). Scheitert der
// Versand, wird er nicht zurueckgenommen und nicht wiederholt - eine
// ausgefallene Alarmmail kostet die Benachrichtigung, eine Wiederholung bei
// dauerhaft kaputtem Mailweg dagegen eine Mailschleife im Minutentakt.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/AlarmLogik.php';
require_once __DIR__ . '/AlarmRegel.php';
require_once __DIR__ . '/AlarmPruefung.php';
require_once __DIR__ . '/Audit.php';
require_once __DIR__ . '/Chart.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Events.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Lizenz.php';
require_once __DIR__ . '/MailConfig.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/Rollen.php';
require_once __DIR__ . '/Systemmetriken.php';
require_once __DIR__ . '/Ui/MailLayout.php';
require_once __DIR__ . '/Ui/Miniservers.php';

final class AlarmVersand
{
    /** Ortszeit, wenn config.php['zeitzone'] fehlt oder ungueltig ist. */
    const ZEITZONE_VORGABE = 'Europe/Berlin';

    /** Zeitbudget fuer den Versand eines Laufs (Sekunden), siehe senden(). */
    const BUDGET_S = 5.0;

    const OPERATOR_ZEICHEN = array('eq' => '=', 'ne' => '≠', 'gt' => '>', 'lt' => '<', 'ge' => '≥', 'le' => '≤');

    /** Mailfarben je Schweregrad (Mails haben kein fm.css). */
    const FARBE = array('niedrig' => '#2e7d4f', 'mittel' => '#9a6600', 'hoch' => '#c2531f', 'kritisch' => '#b3422e');

    /**
     * Hat dieser Nutzer (Zeile aus fm_puser) Zugriff auf den Standort?
     * Aktiv, und entweder global (auch Inhaber) oder mit einer Zuordnung
     * zu genau diesem Standort. Das eingebaute Support-Konto ist
     * 'inactive' und faellt damit heraus.
     */
    public static function hatZugriff(PDO $pdo, array $puser, string $siteId): bool
    {
        if (!isset($puser['state']) || $puser['state'] !== 'active') {
            return false;
        }
        $standorte = Rollen::standorteVon($puser, $pdo);
        return $standorte === null || isset($standorte[$siteId]);
    }

    /** Aktive Nutzer, einmal je Aufruf gelesen. */
    private static function aktiveNutzer(PDO $pdo): array
    {
        return $pdo->query("SELECT * FROM fm_puser WHERE state = 'active' ORDER BY id")->fetchAll();
    }

    /**
     * Eindeutige, kleingeschriebene Adressen einer Regel, sortiert.
     * Rolle: GENAU diese Rolle am Standort (nicht "und hoeher").
     */
    public static function adressen(PDO $pdo, array $regel, string $tier, ?array $nutzer = null): array
    {
        $nutzer = $nutzer !== null ? $nutzer : self::aktiveNutzer($pdo);
        $siteId = (string)$regel['site_id'];
        $empf = isset($regel['empfaenger']) ? $regel['empfaenger']
            : (isset(AlarmRegel::empfaengerVon($pdo, array($regel['id']))[$regel['id']])
                ? AlarmRegel::empfaengerVon($pdo, array($regel['id']))[$regel['id']] : array());
        $aus = array();
        foreach ($empf as $e) {
            if ($e['art'] === 'mail') {
                $aus[mb_strtolower($e['wert'], 'UTF-8')] = true;
                continue;
            }
            foreach ($nutzer as $u) {
                if (!self::hatZugriff($pdo, $u, $siteId)) {
                    continue;
                }
                if ($e['art'] === 'nutzer' && (string)$u['id'] === (string)$e['wert']) {
                    $aus[mb_strtolower((string)$u['email'], 'UTF-8')] = true;
                } elseif ($e['art'] === 'rolle') {
                    $u['rolle'] = Rollen::rolleFuerStufe((string)$u['rolle'], $tier);
                    if (Rollen::rolleAmStandort($u, $siteId, $pdo) === $e['wert']) {
                        $aus[mb_strtolower((string)$u['email'], 'UTF-8')] = true;
                    }
                }
            }
        }
        $liste = array_keys($aus);
        $liste = array_values(array_filter($liste, function ($a) {
            return filter_var($a, FILTER_VALIDATE_EMAIL) !== false;
        }));
        sort($liste);
        return $liste;
    }

    /**
     * Verschickt die Mails eines Laufs. Stumme Ereignisse (Standort
     * stummgeschaltet) gehen nicht raus, stehen aber im Audit-Log.
     *
     * @return array{mails:int, fehler:int}
     */
    public static function senden(PDO $pdo, array $ereignisse, array $cfg, int $now, ?callable $sender = null,
        ?string $tier = null, ?float $budgetS = null): array
    {
        $start = microtime(true);
        $budgetS = $budgetS !== null ? $budgetS : self::BUDGET_S;
        $ergebnis = array('mails' => 0, 'fehler' => 0, 'aufgeschoben' => 0);
        $laut = array();
        $stummJeStandort = array();
        foreach ($ereignisse as $e) {
            if (!empty($e['stumm'])) {
                $stummJeStandort[$e['site_id']] = (isset($stummJeStandort[$e['site_id']]) ? $stummJeStandort[$e['site_id']] : 0) + 1;
            } else {
                $laut[] = $e;
            }
        }
        foreach ($stummJeStandort as $siteId => $n) {
            Audit::log($pdo, array(), 'alarm_unterdrueckt', (string)$siteId, (string)$n, $now);
        }
        if (count($laut) === 0) {
            return $ergebnis;
        }

        $tier = $tier !== null ? $tier : Lizenz::stufeDesPartners($pdo);
        $nutzer = self::aktiveNutzer($pdo);
        $jeAdresse = array();
        $adressCache = array();
        foreach ($laut as $e) {
            $rid = (int)$e['regel']['id'];
            if (!isset($adressCache[$rid])) {
                $adressCache[$rid] = self::adressen($pdo, $e['regel'], $tier, $nutzer);
            }
            foreach ($adressCache[$rid] as $a) {
                $jeAdresse[$a][] = $e;
            }
        }

        $namen = self::namen($pdo, $laut);
        $mailerCfg = MailConfig::effective($pdo, $cfg);
        $versand   = ($sender !== null) ? $sender : array('FM\\Mailer', 'send');
        $baseUrl   = isset($cfg['base_url']) ? rtrim((string)$cfg['base_url'], '/') : '';
        $partner   = MailConfig::partnerName($pdo);

        foreach ($jeAdresse as $adresse => $liste) {
            // Der Versand laeuft im Poll eines Standorts. Nach dem Budget
            // wird nicht weiter versendet - ein langsamer oder haengender
            // Mailweg darf die Poll-Antwort nicht aufhalten, sonst
            // wiederholt der Agent seinen Stapel. Der Riegel ist schon
            // gesetzt: der Rest geht ins Audit-Log, nicht in einen neuen
            // Versuch (lieber eine fehlende Mail als eine Schleife).
            if (microtime(true) - $start > $budgetS) {
                $ergebnis['aufgeschoben']++;
                continue;
            }
            // Jede Mail in der Sprache ihres Empfaengers; eine Adresse ohne
            // Nutzer bekommt die Standardsprache des Servers.
            $mail = Lang::mitSprache(Lang::fuerAdresse($pdo, (string)$adresse),
                function () use ($pdo, $liste, $namen, $baseUrl, $now, $cfg, $partner) {
                    return array(
                        self::betreff($liste),
                        self::text($pdo, $liste, $namen, $baseUrl, $now, $cfg),
                        \FM\Ui\MailLayout::render(Lang::t('alarm.mail_ueberschrift'),
                            self::htmlInhalt($pdo, $liste, $namen, $baseUrl, $now, $cfg), $baseUrl, $partner),
                    );
                });
            $res = call_user_func($versand, $mailerCfg, (string)$adresse, $mail[0], $mail[1], $mail[2]);
            if (!empty($res['ok'])) {
                $ergebnis['mails']++;
            } else {
                $ergebnis['fehler']++;
                $siteId = (string)$liste[0]['site_id'];
                error_log('fm alarm: Versand an eine Adresse fehlgeschlagen (' . $siteId . ')');
                Audit::log($pdo, array(), 'alarm_versand_fehler', $siteId, count($liste) . ' Ereignisse', $now);
            }
        }
        if ($ergebnis['aufgeschoben'] > 0) {
            error_log('fm alarm: Versandbudget erschoepft, ' . $ergebnis['aufgeschoben'] . ' Adressen ohne Mail');
            Audit::log($pdo, array(), 'alarm_versand_budget', (string)$laut[0]['site_id'],
                $ergebnis['aufgeschoben'] . ' Adressen ohne Mail', $now);
        }
        return $ergebnis;
    }

    /** Bedingung als lesbarer Text, z. B. "CPU Auslastung ≥ 80 %". */
    public static function bedingungText(PDO $pdo, array $regel): string
    {
        $op = isset(self::OPERATOR_ZEICHEN[$regel['operator']]) ? self::OPERATOR_ZEICHEN[$regel['operator']] : $regel['operator'];
        if ($regel['quelle'] === 'verbindung') {
            return Lang::t('alarm.quelle_verbindung') . ' ' . Lang::t('alarm.op_getrennt');
        }
        if ($regel['quelle'] === 'status') {
            return Lang::t('alarm.quelle_status') . ' ' . $op . ' ' . Lang::t('common.zustand_' . $regel['schwelle']);
        }
        list($label, $einheit) = self::wertLabel($pdo, $regel);
        $zahl = rtrim(rtrim(number_format((float)$regel['schwelle'], 6, '.', ''), '0'), '.');
        return $label . ' ' . $op . ' ' . $zahl . ($einheit !== '' ? ' ' . $einheit : '');
    }

    /** @return array{0:string,1:string} Bezeichnung und Einheit eines Systemwerts */
    public static function wertLabel(PDO $pdo, array $regel): array
    {
        $key = (string)$regel['quelle_key'];
        if (strpos($key, 'k:') === 0) {
            $k = substr($key, 2);
            // Kennzahlen aller Geraetetypen des Standorts (eine lb-Regel gilt
            // fuer jedes Geraet).
            $lb = array();
            foreach (AlarmRegel::geraeteTypen($pdo, (string)$regel['site_id']) as $gw) {
                $lb = $lb + Systemmetriken::fuer(0, $gw);
            }
            $kat = $regel['geraet'] === 'lb' ? $lb : Systemmetriken::miniserver();
            if (!isset($kat[$k])) {
                $kat = $lb;
            }
            if (isset($kat[$k])) {
                return array(Lang::t($kat[$k]['label']), (string)$kat[$k]['einheit']);
            }
            return array($k, '');
        }
        $st = $pdo->prepare('SELECT s.label, s.einheit AS e_sel, k.block_name, k.einheit AS e_kat, w.einheit AS e_agent '
            . 'FROM fm_chart_sel s ' . Chart::JOIN_KATALOG_WERT
            . 'WHERE s.site_id = ? AND s.msno = ? AND s.skey = ? LIMIT 1');
        $st->execute(array($regel['site_id'], (int)$regel['msno'], $key));
        $r = $st->fetch();
        if (!$r) {
            return array($key, '');
        }
        $label = (string)$r['label'] !== '' ? (string)$r['label'] : (string)$r['block_name'];
        return array($label, Chart::einheitWirksam($r['e_sel'] === null ? null : (string)$r['e_sel'],
            (string)$r['e_agent'], (string)$r['e_kat']));
    }

    /** Standort- und Geraetenamen fuer alle Ereignisse, wenige Abfragen. */
    private static function namen(PDO $pdo, array $ereignisse): array
    {
        $sites = array();
        foreach ($ereignisse as $e) {
            $sites[(string)$e['site_id']] = true;
        }
        $ids = array_keys($sites);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $aus = array('site' => array(), 'lb' => array(), 'ms' => array());
        // Der Name des LoxBerry steht am primaeren Geraet (fm_device), nicht
        // mehr in fm_site - Store::siteById() legt ihn wie ueberall an.
        $store = new Store($pdo);
        foreach ($ids as $id) {
            $r = $store->siteById((string)$id);
            if (count($r) > 0) {
                $aus['site'][(string)$id] = (string)$r['name'];
                $aus['lb'][(string)$id] = \FM\Ui\Miniservers::loxberryName($r);
            }
        }
        $st = $pdo->prepare("SELECT site_id, msno, COALESCE(NULLIF(display_name, ''), name) AS name FROM fm_miniserver WHERE site_id IN (" . $in . ')');
        $st->execute($ids);
        foreach ($st->fetchAll() as $r) {
            $aus['ms'][(string)$r['site_id']][(int)$r['msno']] = (string)$r['name'];
        }
        $aus['geraet'] = array();
        $st = $pdo->prepare('SELECT n.site_id, n.msno, COALESCE(NULLIF(d.display_name, \'\'), d.name) AS name, d.typ FROM fm_nummer n JOIN fm_device d ON d.id = n.device_id '
            . "WHERE n.art = 'geraet' AND n.site_id IN (" . $in . ')');
        $st->execute($ids);
        foreach ($st->fetchAll() as $r) {
            $aus['geraet'][(string)$r['site_id']][(int)$r['msno']] = ($r['name'] !== null && (string)$r['name'] !== '')
                ? (string)$r['name']
                : Lang::t((string)$r['typ'] === 'esp32' ? 'common.geraetetyp_gateway' : 'common.geraetetyp_loxberry');
        }
        return $aus;
    }

    private static function geraetName(array $namen, string $siteId, ?int $msno): string
    {
        if ($msno === null) {
            return Lang::t('alarm.geraet_standort');
        }
        if ($msno === 0) {
            return isset($namen['lb'][$siteId]) ? $namen['lb'][$siteId] : 'LoxBerry';
        }
        // Weitere Geraete des Standorts (Spec 2026-10-06-mehrere-geraete).
        if (isset($namen['geraet'][$siteId][$msno])) {
            return $namen['geraet'][$siteId][$msno];
        }
        return (isset($namen['ms'][$siteId][$msno]) && $namen['ms'][$siteId][$msno] !== '')
            ? $namen['ms'][$siteId][$msno] : Lang::t('site.geraet_unbekannt', $msno);
    }

    private static function link(string $baseUrl, string $siteId, ?int $msno): string
    {
        if ($msno === null) {
            return $baseUrl . '/ui/site.php?' . http_build_query(array('id' => $siteId, 'tab' => 'alarme'));
        }
        return $baseUrl . '/ui/miniserver.php?' . http_build_query(array('site' => $siteId, 'msno' => $msno, 'tab' => 'alarme'));
    }

    private static function hoechsterGrad(array $liste): string
    {
        $rang = array_flip(AlarmLogik::SCHWEREGRADE);
        $best = 'niedrig';
        foreach ($liste as $e) {
            $g = (string)$e['regel']['schweregrad'];
            if (isset($rang[$g]) && $rang[$g] > $rang[$best]) {
                $best = $g;
            }
        }
        return $best;
    }

    private static function betreff(array $liste): string
    {
        $grad = Lang::t('alarm.schweregrad_' . self::hoechsterGrad($liste));
        return count($liste) === 1
            ? Lang::t('alarm.mail_betreff_eins', $grad, Lang::t('alarm.art_' . $liste[0]['art']), (string)$liste[0]['regel']['titel'])
            : Lang::t('alarm.mail_betreff_mehr', $grad, count($liste));
    }

    private static function ortszeit(int $ts, array $cfg): string
    {
        $name = isset($cfg['zeitzone']) ? trim((string)$cfg['zeitzone']) : '';
        try {
            $zone = new \DateTimeZone($name !== '' ? $name : self::ZEITZONE_VORGABE);
        } catch (\Exception $e) {
            $zone = new \DateTimeZone(self::ZEITZONE_VORGABE);
        }
        $d = new \DateTime('@' . $ts);
        $d->setTimezone($zone);
        return $d->format('d.m.Y H:i T');
    }

    /** Die Felder eines Ereignisses als Liste Beschriftung => Wert. */
    private static function felder(PDO $pdo, array $e, array $namen): array
    {
        $sid = (string)$e['site_id'];
        $f = array(
            Lang::t('alarm.mail_standort')  => isset($namen['site'][$sid]) ? $namen['site'][$sid] : $sid,
            Lang::t('alarm.mail_geraet')    => self::geraetName($namen, $sid, $e['msno']),
            Lang::t('alarm.mail_regel')     => (string)$e['regel']['titel'],
            Lang::t('alarm.mail_bedingung') => self::bedingungText($pdo, $e['regel']),
        );
        if ((string)$e['wert'] !== '') {
            $wert = (string)$e['wert'];
            if (isset($e['src'], $e['sev'])) {
                $wert = AlarmPruefung::anzeigeText((string)$e['src'], (string)$e['sev'], $wert, null,
                    isset($e['code']) ? (string)$e['code'] : null, isset($e['args']) ? $e['args'] : null);
            }
            $f[Lang::t($e['regel']['quelle'] === 'status' ? 'alarm.mail_meldung' : 'alarm.mail_wert')] = $wert;
        }
        return $f;
    }

    private static function text(PDO $pdo, array $liste, array $namen, string $baseUrl, int $now, array $cfg): string
    {
        $t = '';
        foreach ($liste as $e) {
            $t .= '[' . Lang::t('alarm.schweregrad_' . $e['regel']['schweregrad']) . '] '
                . Lang::t('alarm.art_' . $e['art']) . "\n";
            foreach (self::felder($pdo, $e, $namen) as $k => $v) {
                $t .= '  ' . $k . ': ' . $v . "\n";
            }
            if ($baseUrl !== '') {
                $t .= '  ' . self::link($baseUrl, (string)$e['site_id'], $e['msno']) . "\n";
            }
            $t .= "\n";
        }
        return $t . Lang::t('alarm.mail_stand') . ': ' . self::ortszeit($now, $cfg) . "\n";
    }

    private static function htmlInhalt(PDO $pdo, array $liste, array $namen, string $baseUrl, int $now, array $cfg): string
    {
        $esc = function (string $s): string { return \FM\Ui\MailLayout::esc($s); };
        $h = '';
        foreach ($liste as $e) {
            $grad = (string)$e['regel']['schweregrad'];
            $farbe = isset(self::FARBE[$grad]) ? self::FARBE[$grad] : '#374b40';
            if ($e['art'] === 'erholt') {
                $farbe = '#2e7d4f';
            }
            $h .= '<div style="text-align:left;margin:0 0 18px;padding:10px 12px;border-left:4px solid ' . $farbe . ';background:#f7f9f8;">';
            $h .= '<div style="font-weight:600;color:' . $farbe . ';">' . $esc(Lang::t('alarm.schweregrad_' . $grad))
                . ' · ' . $esc(Lang::t('alarm.art_' . $e['art'])) . '</div>';
            foreach (self::felder($pdo, $e, $namen) as $k => $v) {
                $h .= '<div style="font-size:14px;"><span style="color:#5c6d65;">' . $esc($k) . ':</span> ' . $esc($v) . '</div>';
            }
            if ($baseUrl !== '') {
                $h .= '<div style="font-size:14px;margin-top:4px;"><a href="' . $esc(self::link($baseUrl, (string)$e['site_id'], $e['msno']))
                    . '" style="color:#2e7d4f;">' . $esc(Lang::t('alarm.mail_link')) . '</a></div>';
            }
            $h .= '</div>';
        }
        $h .= '<p style="margin:0;font-size:13px;color:#8a988f;">' . $esc(Lang::t('alarm.mail_stand')) . ': '
            . $esc(self::ortszeit($now, $cfg)) . '</p>';
        return $h;
    }
}
