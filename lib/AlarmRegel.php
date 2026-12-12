<?php
// Alarmmanagement: Regeln je Standort lesen, pruefen, speichern, schalten,
// loeschen; Standortvorgaben fuer Mindestdauer und Erinnerung; Grenze der
// Regeln je Standort nach Lizenzstufe (Spec 4, 8).
//
// pruefen() ist die EINE Stelle, an der ein Request zu einer Regel wird.
// Jeder Wert wird gegen die Kataloge in AlarmLogik bzw. gegen den Bestand
// DIESES Standorts geprueft - ein Miniserver, ein Bausteinausgang oder ein
// Nutzer eines anderen Standorts kommt nicht durch.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/AlarmLogik.php';
require_once __DIR__ . '/AlarmVersand.php';
require_once __DIR__ . '/Lizenz.php';
require_once __DIR__ . '/Rollen.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Systemmetriken.php';
require_once __DIR__ . '/Nummern.php';

final class AlarmRegel
{
    const CONFIG_KEY     = 'alarme';
    const FELDER         = array('max_regeln');
    const MAX_OBERGRENZE = 10000;

    /** Vorgaben je Stufe (0 = unbegrenzt), falls die Matrix keinen Block "limits.alarme" traegt. */
    const STANDARD = array(
        'free'       => array('max_regeln' => 5),
        'silver'     => array('max_regeln' => 5),
        'gold'       => array('max_regeln' => 0),
        'enterprise' => array('max_regeln' => 0),
    );

    const TITEL_MAX        = 190;
    const BESCHREIBUNG_MAX = 500;
    const EMPFAENGER_MAX   = 20;

    /** Schluessel der Standortvorgaben in fm_site_config. */
    const VORGABE_DAUER    = 'alarm_dauer_s';
    const VORGABE_ERINNERN = 'alarm_erinnern_s';
    const VORGABE_RUHE     = 'alarm_ruhe_s';

    /** Liste der geloeschten Standardregeln (standard_key) in fm_site_config. */
    const STANDARD_GELOESCHT = 'alarm_standard_geloescht';

    public static function erlaubt(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): bool
    {
        return Lizenz::hat($tier, 'alarme', $pfad, $signer);
    }

    /** Ist config.php[alarme] gesetzt (auch als leeres array()), gewinnt es bedingungslos. */
    public static function locked(array $cfg): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfg) && is_array($cfg[self::CONFIG_KEY]);
    }

    /** Alles-oder-nichts: bekannte Schluessel, ganze Zahlen im erlaubten Bereich. */
    public static function gueltigeGrenze($a): bool
    {
        if (!is_array($a)) {
            return false;
        }
        foreach ($a as $k => $v) {
            if (!in_array($k, self::FELDER, true) || !is_int($v) || $v < 0 || $v > self::MAX_OBERGRENZE) {
                return false;
            }
        }
        return true;
    }

    public static function stufenGrenzen(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): array
    {
        $basis = isset(self::STANDARD[$tier]) ? self::STANDARD[$tier] : self::STANDARD['silver'];
        $m = Lizenz::grenzen($tier, 'alarme', $pfad, $signer);
        if ($m !== null && self::gueltigeGrenze($m)) {
            $basis = array_merge($basis, $m);
        }
        return $basis;
    }

    /**
     * Wirksame Grenze - dieselbe Rangfolge wie Dashboard::wirksam():
     * config.php (gesperrt) vor Stufenvorgabe; unterhalb Enterprise kann
     * config.php nur einschraenken.
     *
     * @return array{max_regeln: ?int, gesperrt: bool} null = unbegrenzt
     */
    public static function wirksam(array $cfg, string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): array
    {
        $basis    = self::stufenGrenzen($tier, $pfad, $signer);
        $gesperrt = self::locked($cfg);
        $wert     = (int)$basis['max_regeln'];
        if ($gesperrt) {
            $c = $cfg[self::CONFIG_KEY];
            if (self::gueltigeGrenze($c) && isset($c['max_regeln'])) {
                $v = (int)$c['max_regeln'];
                if ($tier === 'enterprise') {
                    $wert = $v;
                } elseif ($v > 0) {
                    $wert = ($wert > 0) ? min($wert, $v) : $v;
                }
            }
        }
        return array('max_regeln' => $wert > 0 ? $wert : null, 'gesperrt' => $gesperrt);
    }

    public static function anzahl(PDO $pdo, string $siteId): int
    {
        $st = $pdo->prepare('SELECT COUNT(*) FROM fm_alarm_regel WHERE site_id = ?');
        $st->execute(array($siteId));
        return (int)$st->fetchColumn();
    }

    /** Eine Datenbankzeile in die Form, die Aufrufer und API benutzen (auch AlarmLauf). */
    public static function zeile(array $r): array
    {
        return array(
            'id'            => (int)$r['id'],
            'site_id'       => (string)$r['site_id'],
            'titel'         => (string)$r['titel'],
            'beschreibung'  => (string)$r['beschreibung'],
            'aktiv'         => (int)$r['aktiv'] === 1,
            'geraet'        => (string)$r['geraet'],
            'msno'          => $r['msno'] === null ? null : (int)$r['msno'],
            'quelle'        => (string)$r['quelle'],
            'quelle_key'    => (string)$r['quelle_key'],
            'operator'      => (string)$r['operator'],
            'schwelle'      => (string)$r['schwelle'],
            'schweregrad'   => (string)$r['schweregrad'],
            'dauer_s'       => $r['dauer_s'] === null ? null : (int)$r['dauer_s'],
            'erinnern_s'    => $r['erinnern_s'] === null ? null : (int)$r['erinnern_s'],
            'ruhe_s'        => (!isset($r['ruhe_s']) || $r['ruhe_s'] === null) ? null : (int)$r['ruhe_s'],
            'erholung_melden' => isset($r['erholung_melden']) && (int)$r['erholung_melden'] === 1,
            'standard_key'  => $r['standard_key'] === null ? null : (string)$r['standard_key'],
            'zuletzt_at'    => $r['zuletzt_at'] === null ? null : (int)$r['zuletzt_at'],
            'angelegt_at'   => (int)$r['angelegt_at'],
            'angelegt_von'  => (string)$r['angelegt_von'],
            'geaendert_at'  => (int)$r['geaendert_at'],
            'geaendert_von' => (string)$r['geaendert_von'],
        );
    }

    /** Empfaenger je Regel-ID fuer eine Liste von IDs, eine Abfrage (auch AlarmVersand). */
    public static function empfaengerVon(PDO $pdo, array $ids): array
    {
        $aus = array();
        if (count($ids) === 0) {
            return $aus;
        }
        $st = $pdo->prepare('SELECT regel_id, art, wert FROM fm_alarm_empfaenger WHERE regel_id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY art, wert');
        $st->execute(array_values($ids));
        foreach ($st->fetchAll() as $r) {
            $aus[(int)$r['regel_id']][] = array('art' => (string)$r['art'], 'wert' => (string)$r['wert']);
        }
        return $aus;
    }

    public static function lesen(PDO $pdo, int $id): ?array
    {
        $st = $pdo->prepare('SELECT * FROM fm_alarm_regel WHERE id = ?');
        $st->execute(array($id));
        $r = $st->fetch();
        if (!$r) {
            return null;
        }
        $z = self::zeile($r);
        $e = self::empfaengerVon($pdo, array($z['id']));
        $z['empfaenger'] = isset($e[$z['id']]) ? $e[$z['id']] : array();
        return $z;
    }

    /**
     * Regeln eines Standorts. $msno === null: alle. Sonst die Regeln, die
     * dieses Geraet betreffen, plus "Alle"; beim LoxBerry (0) zaehlen auch
     * die Standort-Regeln dazu - die Verbindung des Standorts IST die des
     * LoxBerry.
     *
     * Jede Zeile traegt 'empfaenger' und 'zustaende' (alle Zustandszeilen
     * der Regel, fuer "ausgeloest seit" in der Tabelle).
     */
    public static function liste(PDO $pdo, string $siteId, ?int $msno): array
    {
        $sql = 'SELECT * FROM fm_alarm_regel WHERE site_id = ?';
        $arg = array($siteId);
        if ($msno !== null && Nummern::istGeraet($pdo, $siteId, $msno)) {
            $sql .= " AND geraet IN ('lb', 'standort', 'alle')";
        } elseif ($msno !== null) {
            $sql .= " AND (geraet = 'alle' OR (geraet = 'ms' AND msno = ?))";
            $arg[] = $msno;
        }
        $st = $pdo->prepare($sql . ' ORDER BY titel, id');
        $st->execute($arg);
        $zeilen = array();
        foreach ($st->fetchAll() as $r) {
            $zeilen[] = self::zeile($r);
        }
        $ids = array_map(function ($z) { return $z['id']; }, $zeilen);
        $empf = self::empfaengerVon($pdo, $ids);
        $zust = array();
        if (count($ids) > 0) {
            $sz = $pdo->prepare('SELECT regel_id, ziel, phase, seit, alarm_seit, gemeldet_at, wert FROM fm_alarm_zustand WHERE regel_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')');
            $sz->execute($ids);
            foreach ($sz->fetchAll() as $r) {
                $zust[(int)$r['regel_id']][] = array(
                    'ziel' => (string)$r['ziel'], 'phase' => (string)$r['phase'], 'seit' => (int)$r['seit'],
                    'alarm_seit' => $r['alarm_seit'] === null ? null : (int)$r['alarm_seit'],
                    'gemeldet_at' => $r['gemeldet_at'] === null ? null : (int)$r['gemeldet_at'],
                    'wert' => (string)$r['wert'],
                );
            }
        }
        foreach ($zeilen as $i => $z) {
            $zeilen[$i]['empfaenger'] = isset($empf[$z['id']]) ? $empf[$z['id']] : array();
            $zeilen[$i]['zustaende']  = isset($zust[$z['id']]) ? $zust[$z['id']] : array();
        }
        return $zeilen;
    }

    /**
     * Kennzahl-Schluessel eines Geraetetyps ('lb' oder 'ms'); 'lb' an einem
     * Standort mit SmartFleet-Gateway sind dessen Kennzahlen.
     */
    public static function kennzahlen(string $typ, bool $gateway = false): array
    {
        return array_keys($typ === 'lb' ? Systemmetriken::fuer(0, $gateway) : Systemmetriken::miniserver());
    }

    /**
     * Geraetetypen des Standorts als Gateway-Schalter (false = LoxBerry,
     * true = Gateway), jeder hoechstens einmal. Ohne Geraetezeile wie bisher
     * der Typ des primaeren Geraets.
     *
     * @return bool[]
     */
    public static function geraeteTypen(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare('SELECT DISTINCT typ FROM fm_device WHERE site_id = ?');
        $st->execute(array($siteId));
        $typen = array();
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $typen[] = (string)$t === 'esp32';
        }
        return count($typen) > 0 ? array_values(array_unique($typen)) : array(Systemmetriken::istGateway($pdo, $siteId));
    }

    /**
     * Macht aus einem Request eine gepruefte Regel samt Empfaengern.
     *
     * @return array{ok:bool, code:string, regel?:array, empfaenger?:array}
     */
    public static function pruefen(PDO $pdo, string $siteId, array $d, ?string $tier = null): array
    {
        $fehl = function (string $code): array { return array('ok' => false, 'code' => $code); };
        $str = function (string $k) use ($d): string {
            return (isset($d[$k]) && (is_string($d[$k]) || is_int($d[$k]) || is_float($d[$k]))) ? trim((string)$d[$k]) : '';
        };

        $titel = $str('titel');
        if ($titel === '' || mb_strlen($titel, 'UTF-8') > self::TITEL_MAX) {
            return $fehl('titel');
        }
        $beschreibung = $str('beschreibung');
        if (mb_strlen($beschreibung, 'UTF-8') > self::BESCHREIBUNG_MAX) {
            return $fehl('titel');
        }

        $geraet = $str('geraet');
        if (!in_array($geraet, AlarmLogik::GERAETE, true)) {
            return $fehl('geraet');
        }
        $msno = null;
        if ($geraet === 'ms') {
            if (!isset($d['msno']) || !is_int($d['msno']) || $d['msno'] < 1 || $d['msno'] > 999) {
                return $fehl('geraet');
            }
            $store = new Store($pdo);
            if ($store->miniserverByMsno($siteId, $d['msno']) === null) {
                return $fehl('geraet');
            }
            $msno = $d['msno'];
        }

        $quelle = $str('quelle');
        if (!in_array($quelle, AlarmLogik::QUELLEN, true)) {
            return $fehl('quelle');
        }
        if ($quelle === 'wert' && $geraet === 'standort') {
            return $fehl('quelle');
        }

        $quelleKey = '';
        if ($quelle === 'wert') {
            $quelleKey = $str('quelle_key');
            if (strpos($quelleKey, 'k:') === 0) {
                $k = substr($quelleKey, 2);
                // Eine lb-Regel gilt fuer jedes Geraet des Standorts - gueltig
                // ist eine Kennzahl, die mindestens einer der vorhandenen
                // Geraetetypen kennt (Spec 2026-10-06-mehrere-geraete).
                $geraeteKz = array();
                foreach (self::geraeteTypen($pdo, $siteId) as $gw) {
                    $geraeteKz = array_merge($geraeteKz, self::kennzahlen('lb', $gw));
                }
                if ($geraet === 'lb') {
                    $gueltig = in_array($k, $geraeteKz, true);
                } elseif ($geraet === 'ms') {
                    $gueltig = in_array($k, self::kennzahlen('ms'), true);
                } else {
                    $gueltig = in_array($k, $geraeteKz, true) || in_array($k, self::kennzahlen('ms'), true);
                }
                if (!$gueltig) {
                    return $fehl('wert');
                }
            } else {
                // Bausteinausgaenge gehoeren zu genau einem Miniserver.
                if ($geraet !== 'ms' || $quelleKey === '') {
                    return $fehl('wert');
                }
                $st = $pdo->prepare('SELECT COUNT(*) FROM fm_chart_sel WHERE site_id = ? AND msno = ? AND skey = ?');
                $st->execute(array($siteId, $msno, $quelleKey));
                if ((int)$st->fetchColumn() === 0) {
                    return $fehl('wert');
                }
            }
        }

        $operator = $str('operator');
        $schwelle = '';
        if ($quelle === 'verbindung') {
            if ($operator !== AlarmLogik::OPERATOR_VERBINDUNG) {
                return $fehl('operator');
            }
        } elseif ($quelle === 'status') {
            if (!in_array($operator, AlarmLogik::OPERATOREN_STATUS, true)) {
                return $fehl('operator');
            }
            $schwelle = $str('schwelle');
            if (!isset(AlarmLogik::LEVEL_RANG[$schwelle])) {
                return $fehl('schwelle');
            }
        } else {
            if (!in_array($operator, AlarmLogik::OPERATOREN_WERT, true)) {
                return $fehl('operator');
            }
            $roh = str_replace(',', '.', $str('schwelle'));
            if ($roh === '' || !is_numeric($roh) || !is_finite((float)$roh)) {
                return $fehl('schwelle');
            }
            $schwelle = (string)(float)$roh;
        }

        $schweregrad = $str('schweregrad');
        if (!in_array($schweregrad, AlarmLogik::SCHWEREGRADE, true)) {
            return $fehl('schweregrad');
        }

        $dauer = null;
        if ($quelle !== 'status' && isset($d['dauer_s']) && $d['dauer_s'] !== null) {
            if (!is_int($d['dauer_s']) || !in_array($d['dauer_s'], AlarmLogik::DAUERN, true)) {
                return $fehl('dauer');
            }
            $dauer = $d['dauer_s'];
        }
        $erinnern = null;
        if (isset($d['erinnern_s']) && $d['erinnern_s'] !== null) {
            if (!is_int($d['erinnern_s']) || !in_array($d['erinnern_s'], AlarmLogik::ERINNERUNGEN, true)) {
                return $fehl('erinnern');
            }
            $erinnern = $d['erinnern_s'];
        }

        $ruhe = null;
        if (isset($d['ruhe_s']) && $d['ruhe_s'] !== null) {
            if (!is_int($d['ruhe_s']) || !in_array($d['ruhe_s'], AlarmLogik::RUHEZEITEN, true)) {
                return $fehl('ruhe');
            }
            $ruhe = $d['ruhe_s'];
        }

        $e = self::empfaengerPruefen($pdo, $siteId, isset($d['empfaenger']) ? $d['empfaenger'] : null,
            $tier !== null ? $tier : Lizenz::stufeDesPartners($pdo));
        if (!$e['ok']) {
            return $fehl($e['code']);
        }

        return array('ok' => true, 'code' => '', 'regel' => array(
            'titel' => $titel, 'beschreibung' => $beschreibung,
            'aktiv' => !isset($d['aktiv']) || $d['aktiv'] === true || $d['aktiv'] === 1 || $d['aktiv'] === '1',
            'geraet' => $geraet, 'msno' => $msno, 'quelle' => $quelle, 'quelle_key' => $quelleKey,
            'operator' => $operator, 'schwelle' => $schwelle, 'schweregrad' => $schweregrad,
            'dauer_s' => $dauer, 'erinnern_s' => $erinnern, 'ruhe_s' => $ruhe,
            // Nur ein echtes true schaltet ein - Vorgabe ist keine Erholungsmail.
            'erholung_melden' => isset($d['erholung_melden']) && $d['erholung_melden'] === true,
        ), 'empfaenger' => $e['liste']);
    }

    /** @return array{ok:bool, code:string, liste?:array} */
    private static function empfaengerPruefen(PDO $pdo, string $siteId, $liste, string $tier): array
    {
        if (!is_array($liste) || count($liste) === 0 || count($liste) > self::EMPFAENGER_MAX) {
            return array('ok' => false, 'code' => 'empfaenger');
        }
        $rollen = Rollen::verfuegbareRollen($tier);
        $aus = array();
        foreach ($liste as $e) {
            if (!is_array($e) || !isset($e['art'], $e['wert']) || !is_string($e['art'])
                || !(is_string($e['wert']) || is_int($e['wert']))) {
                return array('ok' => false, 'code' => 'empfaenger');
            }
            $wert = trim((string)$e['wert']);
            if ($e['art'] === 'rolle') {
                if (!isset($rollen[$wert])) {
                    return array('ok' => false, 'code' => 'empfaenger');
                }
            } elseif ($e['art'] === 'nutzer') {
                if (!ctype_digit($wert)) {
                    return array('ok' => false, 'code' => 'empfaenger');
                }
                $st = $pdo->prepare('SELECT * FROM fm_puser WHERE id = ?');
                $st->execute(array((int)$wert));
                $u = $st->fetch();
                if (!$u || !AlarmVersand::hatZugriff($pdo, $u, $siteId)) {
                    return array('ok' => false, 'code' => 'empfaenger');
                }
            } elseif ($e['art'] === 'mail') {
                $wert = mb_strtolower($wert, 'UTF-8');
                if (strlen($wert) > 190 || filter_var($wert, FILTER_VALIDATE_EMAIL) === false) {
                    return array('ok' => false, 'code' => 'adresse');
                }
            } else {
                return array('ok' => false, 'code' => 'empfaenger');
            }
            $aus[$e['art'] . '|' . $wert] = array('art' => $e['art'], 'wert' => $wert);
        }
        return array('ok' => true, 'code' => '', 'liste' => array_values($aus));
    }

    /**
     * Legt eine Regel an ($id === null) oder ersetzt sie. Mit $max liefert
     * das Anlegen 0, wenn der Standort die Grenze schon erreicht hat. Empfaenger werden
     * vollstaendig neu geschrieben, Zustaende geloescht (Spec 5.4: wer eine
     * Regel aendert, hat den Alarm vor Augen - keine Erholungsmail).
     */
    public static function speichern(PDO $pdo, string $siteId, ?int $id, array $r, array $empfaenger, string $wer, int $now,
        ?int $max = null): int
    {
        $pdo->beginTransaction();
        try {
            // Grenze fuer eine NEUE Regel gesperrt gezaehlt: zwei gleichzeitige
            // Speichervorgaenge koennten sie sonst gemeinsam um eins
            // ueberschreiten. 0 = nichts angelegt.
            if ($id === null && $max !== null) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM fm_alarm_regel WHERE site_id = ? FOR UPDATE');
                $st->execute(array($siteId));
                if ((int)$st->fetchColumn() >= $max) {
                    $pdo->rollBack();
                    return 0;
                }
            }
            $werte = array($r['titel'], $r['beschreibung'], !empty($r['aktiv']) ? 1 : 0, $r['geraet'], $r['msno'],
                $r['quelle'], $r['quelle_key'], $r['operator'], $r['schwelle'], $r['schweregrad'],
                $r['dauer_s'], $r['erinnern_s'], isset($r['ruhe_s']) ? $r['ruhe_s'] : null, !empty($r['erholung_melden']) ? 1 : 0);
            if ($id === null) {
                $st = $pdo->prepare('INSERT INTO fm_alarm_regel (titel, beschreibung, aktiv, geraet, msno, quelle, quelle_key, '
                    . 'operator, schwelle, schweregrad, dauer_s, erinnern_s, ruhe_s, erholung_melden, standard_key, site_id, angelegt_at, angelegt_von, '
                    . 'geaendert_at, geaendert_von) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $st->execute(array_merge($werte, array(
                    isset($r['standard_key']) ? $r['standard_key'] : null, $siteId, $now, $wer, $now, $wer)));
                $id = (int)$pdo->lastInsertId();
            } else {
                $st = $pdo->prepare('UPDATE fm_alarm_regel SET titel = ?, beschreibung = ?, aktiv = ?, geraet = ?, msno = ?, '
                    . 'quelle = ?, quelle_key = ?, operator = ?, schwelle = ?, schweregrad = ?, dauer_s = ?, erinnern_s = ?, ruhe_s = ?, erholung_melden = ?, '
                    . 'geaendert_at = ?, geaendert_von = ? WHERE id = ? AND site_id = ?');
                $st->execute(array_merge($werte, array($now, $wer, $id, $siteId)));
                $pdo->prepare('DELETE FROM fm_alarm_empfaenger WHERE regel_id = ?')->execute(array($id));
                $pdo->prepare('DELETE FROM fm_alarm_zustand WHERE regel_id = ?')->execute(array($id));
            }
            $ins = $pdo->prepare('INSERT INTO fm_alarm_empfaenger (regel_id, art, wert) VALUES (?,?,?)');
            foreach ($empfaenger as $e) {
                $ins->execute(array($id, $e['art'], $e['wert']));
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    public static function schalten(PDO $pdo, int $id, bool $aktiv, string $wer, int $now): void
    {
        $pdo->prepare('UPDATE fm_alarm_regel SET aktiv = ?, geaendert_at = ?, geaendert_von = ? WHERE id = ?')
            ->execute(array($aktiv ? 1 : 0, $now, $wer, $id));
        $pdo->prepare('DELETE FROM fm_alarm_zustand WHERE regel_id = ?')->execute(array($id));
    }

    /**
     * Loescht Regel, Empfaenger und Zustaende. War es eine Standardregel,
     * merkt sich der Standort ihren Schluessel - sonst legte AlarmStandard
     * sie beim naechsten Anlass wieder an (die geloeschte Zeile sperrt
     * nichts mehr).
     */
    public static function loeschen(PDO $pdo, int $id): void
    {
        $r = self::lesen($pdo, $id);
        if ($r !== null && $r['standard_key'] !== null) {
            $store = new Store($pdo);
            $cfg = $store->config($r['site_id']);
            $liste = isset($cfg[self::STANDARD_GELOESCHT]) && is_array($cfg[self::STANDARD_GELOESCHT])
                ? $cfg[self::STANDARD_GELOESCHT] : array();
            if (!in_array($r['standard_key'], $liste, true)) {
                $liste[] = $r['standard_key'];
            }
            $cfg[self::STANDARD_GELOESCHT] = $liste;
            $store->setConfig($r['site_id'], $cfg, time());
        }
        $pdo->prepare('DELETE FROM fm_alarm_zustand WHERE regel_id = ?')->execute(array($id));
        $pdo->prepare('DELETE FROM fm_alarm_empfaenger WHERE regel_id = ?')->execute(array($id));
        $pdo->prepare('DELETE FROM fm_alarm_regel WHERE id = ?')->execute(array($id));
    }

    /** @return array{dauer_s:int, erinnern_s:int} */
    /** @param array|null $cfg schon gelesene fm_site_config des Standorts (Store::configs), sonst wird sie gelesen */
    public static function vorgaben(PDO $pdo, string $siteId, ?array $cfg = null): array
    {
        $cfg = $cfg !== null ? $cfg : (new Store($pdo))->config($siteId);
        $d = isset($cfg[self::VORGABE_DAUER]) && in_array((int)$cfg[self::VORGABE_DAUER], AlarmLogik::DAUERN, true)
            ? (int)$cfg[self::VORGABE_DAUER] : AlarmLogik::DAUER_VORGABE_S;
        $e = isset($cfg[self::VORGABE_ERINNERN]) && in_array((int)$cfg[self::VORGABE_ERINNERN], AlarmLogik::ERINNERUNGEN, true)
            ? (int)$cfg[self::VORGABE_ERINNERN] : AlarmLogik::ERINNERN_VORGABE_S;
        $r = isset($cfg[self::VORGABE_RUHE]) && in_array((int)$cfg[self::VORGABE_RUHE], AlarmLogik::RUHEZEITEN, true)
            ? (int)$cfg[self::VORGABE_RUHE] : AlarmLogik::RUHE_VORGABE_S;
        return array('dauer_s' => $d, 'erinnern_s' => $e, 'ruhe_s' => $r);
    }

    /** Liest die ganze Konfiguration und schreibt sie zurueck - Store::setConfig ersetzt das JSON. */
    public static function vorgabenSetzen(PDO $pdo, string $siteId, int $dauerS, int $erinnernS, int $now, int $ruheS = 0): bool
    {
        if (!in_array($dauerS, AlarmLogik::DAUERN, true) || !in_array($erinnernS, AlarmLogik::ERINNERUNGEN, true)
            || !in_array($ruheS, AlarmLogik::RUHEZEITEN, true)) {
            return false;
        }
        $store = new Store($pdo);
        $cfg = $store->config($siteId);
        $cfg[self::VORGABE_DAUER]    = $dauerS;
        $cfg[self::VORGABE_ERINNERN] = $erinnernS;
        $cfg[self::VORGABE_RUHE]     = $ruheS;
        $store->setConfig($siteId, $cfg, $now);
        return true;
    }

    public static function wirksameDauer(array $regel, array $vorgaben): int
    {
        return $regel['dauer_s'] === null ? (int)$vorgaben['dauer_s'] : (int)$regel['dauer_s'];
    }

    public static function wirksameRuhe(array $regel, array $vorgaben): int
    {
        return (!isset($regel['ruhe_s']) || $regel['ruhe_s'] === null) ? (int)$vorgaben['ruhe_s'] : (int)$regel['ruhe_s'];
    }

    public static function wirksameErinnerung(array $regel, array $vorgaben): int
    {
        return $regel['erinnern_s'] === null ? (int)$vorgaben['erinnern_s'] : (int)$regel['erinnern_s'];
    }
}
