<?php
// Alarmmanagement: die Entscheidungen hinter ui/alarm-api.php - Sitzung,
// Standort, Rolle, Lizenz, Grenze und die einzelnen Aktionen. Muster und
// Abweisungsreihenfolge wie Ui\DashboardApi::entscheiden():
// sitzung -> ungueltig -> unbekannt -> berechtigung -> lizenz.
declare(strict_types=1);

namespace FM\Ui;

use FM\AlarmLogik;
use FM\AlarmRegel;
use FM\AlarmVersand;
use FM\Audit;
use FM\Lang;
use FM\Lizenz;
use FM\Rollen;
use FM\Store;
use FM\Systemmetriken;
use PDO;

require_once __DIR__ . '/../AlarmLogik.php';
require_once __DIR__ . '/../AlarmRegel.php';
require_once __DIR__ . '/../AlarmVersand.php';
require_once __DIR__ . '/../AlarmLauf.php';
require_once __DIR__ . '/../Audit.php';
require_once __DIR__ . '/../Lang.php';
require_once __DIR__ . '/../Lizenz.php';
require_once __DIR__ . '/../Rollen.php';
require_once __DIR__ . '/../Store.php';
require_once __DIR__ . '/../Systemmetriken.php';
require_once __DIR__ . '/Layout.php';
require_once __DIR__ . '/Miniservers.php';

final class AlarmApi
{
    /** Ansehen ab Betrachter, alles andere ab Administrator am Standort (Spec 8). */
    const MIN = array(
        'liste' => 'betrachter',
        'lesen' => 'administrator', 'optionen' => 'administrator',
        'speichern' => 'administrator', 'schalten' => 'administrator', 'loeschen' => 'administrator',
        'vorgaben_speichern' => 'administrator',
    );


    public static function entscheiden(
        PDO $pdo, array $chk, array $wer, string $siteId, string $aktion, array $daten, int $now,
        ?string $stufe = null, ?string $matrixPfad = null, ?string $signerPub32 = null, array $cfg = array()
    ): array {
        $fehl = function (string $code): array { return array('ok' => false, 'code' => $code, 'data' => array()); };
        $gut  = function (array $data = array()): array { return array('ok' => true, 'code' => '', 'data' => $data); };

        if (!Layout::sessionOk($chk)) {
            return $fehl('sitzung');
        }
        if (!isset(self::MIN[$aktion])) {
            return $fehl('ungueltig');
        }
        $store = new Store($pdo);
        $site  = $store->siteById($siteId);
        if (empty($site) || !isset($site['state']) || $site['state'] !== 'active'
            || !Rollen::darfAmStandort($wer, $siteId, 'betrachter', $pdo)) {
            return $fehl('unbekannt');
        }
        if (!Rollen::darfAmStandort($wer, $siteId, self::MIN[$aktion], $pdo)) {
            return $fehl('berechtigung');
        }
        $tier = $stufe !== null ? $stufe : Lizenz::stufeDesPartners($pdo);
        $pfad = $matrixPfad !== null ? $matrixPfad : Lizenz::STANDARD_PFAD;
        if (!AlarmRegel::erlaubt($tier, $pfad, $signerPub32)) {
            return $fehl('lizenz');
        }

        // Aktionen mit einer id holen die Regel EINMAL und pruefen, dass sie
        // zu DIESEM Standort gehoert.
        $regel = null;
        $mitId = in_array($aktion, array('lesen', 'schalten', 'loeschen'), true)
            || ($aktion === 'speichern' && isset($daten['id']) && $daten['id'] !== null);
        if ($mitId) {
            if (!isset($daten['id']) || !is_int($daten['id'])) {
                return $fehl('ungueltig');
            }
            $regel = AlarmRegel::lesen($pdo, $daten['id']);
            if ($regel === null || $regel['site_id'] !== $siteId) {
                return $fehl('unbekannt');
            }
        }
        $werName = isset($wer['email']) ? (string)$wer['email'] : '';

        switch ($aktion) {
            case 'liste':
                $msno = null;
                if (isset($daten['msno'])) {
                    if (!is_int($daten['msno']) || $daten['msno'] < 0 || $daten['msno'] > 999) {
                        return $fehl('ungueltig');
                    }
                    $msno = $daten['msno'];
                }
                $grenze = AlarmRegel::wirksam($cfg, $tier, $pfad, $signerPub32);
                $namen = self::geraeteNamen($pdo, $site);
                $darfAendern = Rollen::darfAmStandort($wer, $siteId, 'administrator', $pdo);
                $zeilen = array();
                foreach (AlarmRegel::liste($pdo, $siteId, $msno) as $r) {
                    // Die Tabelle zeigt nur die Anzahl. Adressen und
                    // Nutzer-IDs gehen nur an den, der die Regel auch
                    // bearbeiten darf (Review-Befund).
                    $r['empfaenger_anzahl'] = count($r['empfaenger']);
                    if (!$darfAendern) {
                        unset($r['empfaenger']);
                    }
                    $r['geraet_text']    = self::geraetText($r, $namen);
                    $r['bedingung_text'] = AlarmVersand::bedingungText($pdo, $r);
                    $r['zustand']        = self::zustand($r);
                    $zeilen[] = $r;
                }
                return $gut(array(
                    'zeilen' => $zeilen,
                    'anzahl' => AlarmRegel::anzahl($pdo, $siteId),
                    'max'    => $grenze['max_regeln'],
                    'darf_aendern' => $darfAendern,
                ));

            case 'lesen':
                return $gut(array('regel' => $regel));

            case 'optionen':
                return $gut(self::optionen($pdo, $site, $tier, $now));

            case 'speichern':
                $max = $regel === null ? AlarmRegel::wirksam($cfg, $tier, $pfad, $signerPub32)['max_regeln'] : null;
                if ($max !== null && AlarmRegel::anzahl($pdo, $siteId) >= $max) {
                    return $fehl('grenze');
                }
                $p = AlarmRegel::pruefen($pdo, $siteId, $daten, $tier);
                if (!$p['ok']) {
                    return $fehl($p['code']);
                }
                $id = AlarmRegel::speichern($pdo, $siteId, $regel === null ? null : $regel['id'],
                    $p['regel'], $p['empfaenger'], $werName, $now, $max);
                if ($id === 0) {
                    return $fehl('grenze');
                }
                Audit::log($pdo, $wer, 'alarm_regel_speichern', $siteId, $id . ' ' . $p['regel']['titel'], $now);
                return $gut(array('id' => $id));

            case 'schalten':
                if (!isset($daten['aktiv']) || !is_bool($daten['aktiv'])) {
                    return $fehl('ungueltig');
                }
                AlarmRegel::schalten($pdo, $regel['id'], $daten['aktiv'], $werName, $now);
                Audit::log($pdo, $wer, 'alarm_regel_schalten', $siteId, $regel['id'] . ($daten['aktiv'] ? ' an' : ' aus'), $now);
                return $gut(array());

            case 'loeschen':
                AlarmRegel::loeschen($pdo, $regel['id']);
                Audit::log($pdo, $wer, 'alarm_regel_loeschen', $siteId, $regel['id'] . ' ' . $regel['titel'], $now);
                return $gut(array());

            case 'vorgaben_speichern':
                $ruheV = isset($daten['ruhe_s']) ? $daten['ruhe_s'] : 0;
                if (!isset($daten['dauer_s'], $daten['erinnern_s']) || !is_int($daten['dauer_s']) || !is_int($daten['erinnern_s'])
                    || !is_int($ruheV)
                    || !AlarmRegel::vorgabenSetzen($pdo, $siteId, $daten['dauer_s'], $daten['erinnern_s'], $now, $ruheV)) {
                    return $fehl('ungueltig');
                }
                Audit::log($pdo, $wer, 'alarm_vorgaben', $siteId, $daten['dauer_s'] . '/' . $daten['erinnern_s'] . '/' . $ruheV, $now);
                return $gut(array());
        }
        return $fehl('ungueltig');
    }

    /** msno => Name; 0 = LoxBerry. */
    private static function geraeteNamen(PDO $pdo, array $site): array
    {
        $namen = array(0 => Miniservers::loxberryName($site));
        foreach ((new Store($pdo))->miniservers((string)$site['id']) as $m) {
            $namen[(int)$m['msno']] = (string)$m['name'] !== '' ? (string)$m['name'] : Lang::t('site.geraet_unbekannt', (int)$m['msno']);
        }
        return $namen;
    }

    private static function geraetText(array $r, array $namen): string
    {
        switch ($r['geraet']) {
            case 'standort':
                return Lang::t('alarm.geraet_standort');
            case 'alle':
                return Lang::t('alarm.geraet_alle');
            case 'lb':
                return $namen[0];
        }
        return isset($namen[$r['msno']]) ? $namen[$r['msno']] : Lang::t('site.geraet_unbekannt', (int)$r['msno']);
    }

    /**
     * Zusammenfassung fuer die Spalte "Zustand": ausgeloest (mit dem
     * fruehesten Alarmbeginn), prueft (Mindestdauer laeuft), zuletzt
     * (frueher ausgeloest) oder ok.
     *
     * @return array{art:string, ts:?int, anzahl:int}
     */
    private static function zustand(array $r): array
    {
        $aktiv = array();
        $schwebend = array();
        foreach ($r['zustaende'] as $z) {
            if ($z['phase'] === 'aktiv' || $z['phase'] === 'erholend') {
                $aktiv[] = $z['alarm_seit'] !== null ? $z['alarm_seit'] : $z['seit'];
            } elseif ($z['phase'] === 'schwebend') {
                $schwebend[] = $z['seit'];
            }
        }
        if (count($aktiv) > 0) {
            return array('art' => 'ausgeloest', 'ts' => min($aktiv), 'anzahl' => count($aktiv));
        }
        if (count($schwebend) > 0) {
            return array('art' => 'prueft', 'ts' => min($schwebend), 'anzahl' => count($schwebend));
        }
        if ($r['zuletzt_at'] !== null) {
            return array('art' => 'zuletzt', 'ts' => $r['zuletzt_at'], 'anzahl' => 0);
        }
        return array('art' => 'ok', 'ts' => null, 'anzahl' => 0);
    }

    /** Alles, was das Popup fuer seine Dropdowns braucht. */
    private static function optionen(PDO $pdo, array $site, string $tier, int $now): array
    {
        $siteId = (string)$site['id'];
        $namen = self::geraeteNamen($pdo, $site);
        $geraete = array(
            array('geraet' => 'standort', 'msno' => null, 'name' => Lang::t('alarm.geraet_standort')),
            array('geraet' => 'lb', 'msno' => 0, 'name' => $namen[0]),
        );
        foreach ($namen as $n => $name) {
            if ($n > 0) {
                $geraete[] = array('geraet' => 'ms', 'msno' => $n, 'name' => $name);
            }
        }
        $geraete[] = array('geraet' => 'alle', 'msno' => null, 'name' => Lang::t('alarm.geraet_alle'));

        // Kennzahlen der Geraete: die aller Geraetetypen am Standort (eine
        // lb-Regel gilt fuer jedes Geraet - Spec 2026-10-06-mehrere-geraete),
        // jede Kennzahl einmal.
        $geraeteKat = array();
        foreach (\FM\AlarmRegel::geraeteTypen($pdo, $siteId) as $gw) {
            $geraeteKat = $geraeteKat + Systemmetriken::fuer(0, $gw);
        }
        $kennzahlen = array();
        foreach (array('lb' => $geraeteKat, 'ms' => Systemmetriken::miniserver()) as $typ => $kat) {
            foreach ($kat as $k => $def) {
                $kennzahlen[$typ][] = array('key' => 'k:' . $k, 'label' => Lang::t($def['label']), 'einheit' => (string)$def['einheit']);
            }
        }

        // Aktuelle Kennzahlwerte je Geraet, fuer den Hilfetext im Popup.
        $aktuell = array();
        $st = $pdo->prepare('SELECT scope, msno, mkey, val, ts FROM fm_metric_live WHERE site_id = ?');
        $st->execute(array($siteId));
        $live = array();
        foreach ($st->fetchAll() as $r) {
            $live[(string)$r['scope']][(int)$r['msno']][(string)$r['mkey']] = $r;
        }
        foreach (array_keys($namen) as $n) {
            $scope = Systemmetriken::scopeNummer($pdo, $siteId, $n);
            $geraetLive = array();
            foreach (isset($live[$scope][$n]) ? $live[$scope][$n] : array() as $mkey => $row) {
                $geraetLive[$mkey] = array($row['val'] === null ? null : (float)$row['val'], (int)$row['ts']);
            }
            foreach (Systemmetriken::fuerNummer($pdo, $siteId, $n) as $k => $def) {
                $gemessen = Systemmetriken::primaerAusLive($def, $geraetLive);
                if ($gemessen === null || $gemessen[0] === null) {
                    continue;
                }
                list($v, $ts) = $gemessen;
                // Miniserver-CPU: derselbe Mittelwert, nach dem die
                // Regel urteilt (AlarmLauf, Metrics::cpuMittel()).
                if ($k === 'cpu' && $n > 0) {
                    $m = \FM\Metrics::cpuMittel($pdo, $siteId, $n, intdiv($now, 300) * 300);
                    if ($m === null) {
                        continue;
                    }
                    $v = $m;
                }
                $aktuell[(string)$n]['k:' . $k] = array('text' => \FM\AlarmLauf::zahl($v) . ' ' . $def['einheit'], 'ts' => $ts);
            }
        }

        $werte = array();
        $st = $pdo->prepare('SELECT s.msno, s.skey, s.label, s.einheit AS e_sel, k.block_name, k.raum, k.einheit AS e_kat, '
            . 'w.wert, w.ts, w.einheit AS e_agent FROM fm_chart_sel s '
            . \FM\Chart::JOIN_KATALOG_WERT
            . 'WHERE s.site_id = ? ORDER BY s.msno, s.label');
        $st->execute(array($siteId));
        foreach ($st->fetchAll() as $r) {
            $einheit = \FM\Chart::einheitWirksam($r['e_sel'] === null ? null : (string)$r['e_sel'], (string)$r['e_agent'], (string)$r['e_kat']);
            $label = (string)$r['label'] !== '' ? (string)$r['label'] : (string)$r['block_name'];
            $werte[(string)(int)$r['msno']][] = array(
                'key' => (string)$r['skey'], 'label' => $label, 'raum' => (string)$r['raum'], 'einheit' => $einheit,
                'aktuell' => $r['wert'] === null ? null
                    : array('text' => \FM\AlarmLauf::zahl((float)$r['wert']) . ($einheit !== '' ? ' ' . $einheit : ''), 'ts' => (int)$r['ts']),
            );
        }

        $rollen = array();
        foreach (Rollen::verfuegbareRollen($tier) as $k => $label) {
            $rollen[] = array('key' => $k, 'label' => $label);
        }
        // Nutzer und freie Adressen DIESES Standorts - fuer die Anzeige
        // gespeicherter Empfaenger und die Vorschlagsliste im Popup, die
        // damit ohne weitere Anfragen je Tastendruck auskommt.
        $empf = self::vorschlaege($pdo, $siteId, $tier, '', 0);
        return array(
            'geraete' => $geraete, 'kennzahlen' => $kennzahlen, 'werte' => $werte, 'aktuell' => $aktuell,
            'rollen' => $rollen, 'nutzer' => $empf['nutzer'], 'adressen' => $empf['adressen'],
            'vorgaben' => AlarmRegel::vorgaben($pdo, $siteId),
            'dauern' => AlarmLogik::DAUERN, 'erinnerungen' => AlarmLogik::ERINNERUNGEN, 'ruhezeiten' => AlarmLogik::RUHEZEITEN,
            'schweregrade' => AlarmLogik::SCHWEREGRADE,
        );
    }

    /**
     * Nutzer und freie Adressen fuer "Weiterer Empfaenger" - nur aus DIESEM
     * Standort. Das Popup filtert sie selbst; $q und $max bleiben fuer eine
     * serverseitige Suche, falls die Listen einmal zu gross werden.
     */
    private static function vorschlaege(PDO $pdo, string $siteId, string $tier, string $q, int $max = 0): array
    {
        $q = mb_strtolower(trim($q), 'UTF-8');
        $passt = function (string $s) use ($q): bool {
            return $q === '' || mb_strpos(mb_strtolower($s, 'UTF-8'), $q, 0, 'UTF-8') !== false;
        };
        $rollen = array();
        foreach (Rollen::verfuegbareRollen($tier) as $k => $label) {
            if ($passt($label)) {
                $rollen[] = array('key' => $k, 'label' => $label);
            }
        }
        $nutzer = array();
        foreach ($pdo->query("SELECT * FROM fm_puser WHERE state = 'active' ORDER BY email")->fetchAll() as $u) {
            if ($max > 0 && count($nutzer) >= $max) {
                break;
            }
            $name = isset($u['name']) ? (string)$u['name'] : '';
            if (AlarmVersand::hatZugriff($pdo, $u, $siteId) && ($passt((string)$u['email']) || $passt($name))) {
                $nutzer[] = array('id' => (int)$u['id'], 'email' => (string)$u['email'], 'name' => $name);
            }
        }
        $adressen = array();
        $st = $pdo->prepare("SELECT DISTINCT e.wert FROM fm_alarm_empfaenger e JOIN fm_alarm_regel r ON r.id = e.regel_id "
            . "WHERE r.site_id = ? AND e.art = 'mail' ORDER BY e.wert");
        $st->execute(array($siteId));
        foreach ($st->fetchAll() as $r) {
            if (($max === 0 || count($adressen) < $max) && $passt((string)$r['wert'])) {
                $adressen[] = (string)$r['wert'];
            }
        }
        return array('rollen' => $rollen, 'nutzer' => $nutzer, 'adressen' => $adressen);
    }
}
