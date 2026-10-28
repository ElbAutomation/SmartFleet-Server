<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Lizenz.php';
require_once __DIR__ . '/ChartBlock.php';

final class Chart
{
    const CONFIG_KEY  = 'charts';
    const SITE_KEY    = 'chart_limits';
    const META_GLOBAL = 'chart_limits';
    const FELDER      = array('max_werte', 'detail_tage', 'stunden_tage');

    const STEP_DETAIL = 300;

    const JOIN_KATALOG_WERT = 'LEFT JOIN fm_chart_katalog k ON k.site_id = s.site_id AND k.msno = s.msno AND k.block_uuid = s.block_uuid AND k.out_name = s.out_name '
        . 'LEFT JOIN fm_chart_wert w ON w.site_id = s.site_id AND w.msno = s.msno AND w.block_uuid = s.block_uuid AND w.out_name = s.out_name ';
    const STEP_STUNDE = 3600;
    const MAX_TAGE    = 3650;
    const MAX_WERTE_OBERGRENZE = 100000;

    const STANDARD = array(
        'free'       => array('max_werte' => 15, 'detail_tage' => 30, 'stunden_tage' => 365),
        'silver'     => array('max_werte' => 15, 'detail_tage' => 30, 'stunden_tage' => 365),
        'gold'       => array('max_werte' => 50, 'detail_tage' => 90, 'stunden_tage' => 1095),
        'enterprise' => array('max_werte' => 0,  'detail_tage' => 0, 'stunden_tage' => 0),
    );

    public static function locked(array $cfg): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfg) && is_array($cfg[self::CONFIG_KEY]);
    }

    public static function gueltig($a): bool
    {
        if (!is_array($a)) {
            return false;
        }
        foreach ($a as $k => $v) {
            if (!in_array($k, self::FELDER, true) || !is_int($v)) {
                return false;
            }

            $max = ($k === 'max_werte') ? self::MAX_WERTE_OBERGRENZE : self::MAX_TAGE;
            if ($v < 0 || $v > $max) {
                return false;
            }
        }
        return true;
    }

    public static function anzeigeTage(int $tage): int
    {
        return $tage > 0 ? $tage : self::MAX_TAGE;
    }

    public static function erlaubt(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): bool
    {
        return Lizenz::hat($tier, 'charts', $pfad, $signer);
    }

    public static function stufenGrenzen(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): array
    {
        $basis = isset(self::STANDARD[$tier]) ? self::STANDARD[$tier] : self::STANDARD['silver'];
        $m = Lizenz::grenzen($tier, 'charts', $pfad, $signer);
        if ($m !== null && self::gueltig($m)) {
            $basis = array_merge($basis, $m);
        }
        return $basis;
    }

    public static function inhaberGrenzen(PDO $pdo): array
    {
        $j = Meta::get($pdo, self::META_GLOBAL);
        $a = $j === null ? null : json_decode($j, true);
        return (is_array($a) && self::gueltig($a)) ? $a : array();
    }

    public static function inhaberSetzen(PDO $pdo, array $w): bool
    {
        if (!self::gueltig($w)) {
            return false;
        }
        Meta::set($pdo, self::META_GLOBAL, (string)json_encode($w));
        return true;
    }

    public static function standortGrenzen(PDO $pdo, string $siteId): array
    {
        $c = (new Store($pdo))->config($siteId);
        $a = isset($c[self::SITE_KEY]) ? $c[self::SITE_KEY] : null;
        return (is_array($a) && self::gueltig($a)) ? $a : array();
    }

    public static function standortSetzen(PDO $pdo, string $siteId, array $w, int $now): bool
    {
        if (!self::gueltig($w)) {
            return false;
        }
        $store = new Store($pdo);
        $c = $store->config($siteId);
        if (count($w) === 0) {
            unset($c[self::SITE_KEY]);
        } else {
            $c[self::SITE_KEY] = $w;
        }
        $store->setConfig($siteId, $c, $now);
        return true;
    }

    public static function wirksam(
        PDO $pdo, string $tier, array $cfg, string $siteId,
        string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null
    ): array {
        $basis    = self::stufenGrenzen($tier, $pfad, $signer);
        $gesperrt = self::locked($cfg);
        $w        = $basis;
        if ($gesperrt) {
            $c = $cfg[self::CONFIG_KEY];
            if (self::gueltig($c)) {
                foreach ($c as $k => $v) {
                    if ($tier === 'enterprise') {
                        $w[$k] = $v;
                    } elseif ($v > 0) {

                        $w[$k] = $basis[$k] > 0 ? min($basis[$k], $v) : $v;
                    }
                }
            }
        } elseif ($tier === 'enterprise') {
            foreach (array(self::inhaberGrenzen($pdo), self::standortGrenzen($pdo, $siteId)) as $o) {
                foreach ($o as $k => $v) {
                    $w[$k] = $v;
                }
            }
        }
        return array(
            'max_werte'   => $w['max_werte'] > 0 ? (int)$w['max_werte'] : null,
            'detail_tage' => (int)$w['detail_tage'],
            'stunden_tage' => (int)$w['stunden_tage'],
            'gesperrt'    => $gesperrt,
        );
    }

    const UUID_MUSTER  = '/\A[0-9A-Za-z-]{1,64}\z/';

    const OUT_MUSTER   = '/\A[\p{L}\p{M}\p{N}\p{S}_]{1,32}\z/u';
    const AGENT_MAX    = 2000;

    private static function kuerzen(string $s, int $n): string
    {
        return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n);
    }

    public static function skey(string $blockUuid, string $out): string
    {
        return substr(hash('sha256', $blockUuid . '|' . $out), 0, 32);
    }

    const EINHEIT_MAX = 32;

    public static function einheitPruefen($roh): ?string
    {
        if (!is_string($roh) || !mb_check_encoding($roh, 'UTF-8')) {
            return null;
        }

        $s = preg_replace('/\p{C}/u', '', $roh);
        if ($s === null) {
            return null;
        }
        $s = trim($s);
        if ($s === '') {
            return '';
        }
        return mb_strlen($s, 'UTF-8') > self::EINHEIT_MAX ? null : $s;
    }

    public static function einheitWirksam(?string $sel, string $agent, string $katalog): string
    {
        if ($sel !== null) {
            return $sel;
        }
        return $agent !== '' ? $agent : $katalog;
    }

    public static function auswahlLesen(PDO $pdo, string $siteId, ?int $msno = null): array
    {
        $sql = 'SELECT msno, block_uuid, out_name, skey, label FROM fm_chart_sel WHERE site_id = ?';
        $arg = array($siteId);
        if ($msno !== null) {
            $sql .= ' AND msno = ?';
            $arg[] = $msno;
        }
        $st = $pdo->prepare($sql . ' ORDER BY msno, label, out_name');
        $st->execute($arg);
        return $st->fetchAll();
    }

    const CHART_TYPEN = array('linie', 'balken');
    const WERT_MODI    = array('avg', 'max');

    public static function layoutLesen(PDO $pdo, string $siteId, int $msno): array
    {
        $st = $pdo->prepare(
            'SELECT s.block_uuid, s.out_name, s.skey, s.label, s.position, s.chart_typ, s.wert_modus, '
            . 's.einheit AS einheit_sel, k.einheit AS einheit_kat, w.einheit AS einheit_agent FROM fm_chart_sel s '
            . self::JOIN_KATALOG_WERT
            . 'WHERE s.site_id = ? AND s.msno = ? ORDER BY s.position ASC, s.angelegt_at ASC, s.out_name ASC'
        );
        $st->execute(array($siteId, $msno));
        $aus = array();
        foreach ($st->fetchAll() as $r) {
            $sel   = $r['einheit_sel'] === null ? null : (string)$r['einheit_sel'];
            $agent = $r['einheit_agent'] === null ? '' : (string)$r['einheit_agent'];
            $kat   = $r['einheit_kat'] === null ? '' : (string)$r['einheit_kat'];
            $aus[] = array(
                'block_uuid' => (string)$r['block_uuid'], 'out_name' => (string)$r['out_name'],
                'skey' => (string)$r['skey'], 'label' => (string)$r['label'],
                'position' => (int)$r['position'], 'chart_typ' => (string)$r['chart_typ'],
                'wert_modus' => (string)$r['wert_modus'],

                'einheit' => $sel,
                'einheit_auto' => self::einheitWirksam(null, $agent, $kat),
                'einheit_wirksam' => self::einheitWirksam($sel, $agent, $kat),
            );
        }
        return $aus;
    }

    public static function layoutSpeichern(PDO $pdo, string $siteId, int $msno, array $reihenfolge): void
    {
        $upd = $pdo->prepare(
            'UPDATE fm_chart_sel SET position = ? WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?'
        );
        foreach ($reihenfolge as $i => $w) {
            if (!is_array($w) || !isset($w['b'], $w['o']) || !is_string($w['b']) || !is_string($w['o'])) {
                continue;
            }
            $upd->execute(array($i, $siteId, $msno, $w['b'], $w['o']));
        }
    }

    public static function konfigSpeichern(
        PDO $pdo, string $siteId, int $msno, string $blockUuid, string $outName, string $typ, string $wertModus, $einheit = null
    ): bool {
        if (!in_array($typ, self::CHART_TYPEN, true) || !in_array($wertModus, self::WERT_MODI, true)) {
            return false;
        }
        $e = null;
        if ($einheit !== null) {
            $e = self::einheitPruefen($einheit);
            if ($e === null) {
                return false;
            }
        }
        $st = $pdo->prepare(
            'UPDATE fm_chart_sel SET chart_typ = ?, wert_modus = ?, einheit = ? WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?'
        );
        $st->execute(array($typ, $wertModus, $e, $siteId, $msno, $blockUuid, $outName));
        return $st->rowCount() === 1;
    }

    public static function siteOrderSpeichern(PDO $pdo, string $siteId, array $reihenfolge, int $now): void
    {
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM fm_chart_site_order WHERE site_id = ?')->execute(array($siteId));
            $ins = $pdo->prepare(
                'INSERT INTO fm_chart_site_order (site_id, msno, block_uuid, out_name, position) VALUES (?,?,?,?,?)'
            );
            foreach ($reihenfolge as $i => $w) {
                if (!is_array($w) || !isset($w['b'], $w['o'], $w['msno'])
                    || !is_string($w['b']) || !is_string($w['o']) || !is_int($w['msno'])) {
                    continue;
                }
                $ins->execute(array($siteId, $w['msno'], $w['b'], $w['o'], $i));
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function darstellungListe(PDO $pdo, string $siteId, ?int $msno): array
    {
        if ($msno !== null) {
            $aus = array();
            foreach (self::layoutLesen($pdo, $siteId, $msno) as $r) {
                $r['msno'] = $msno;
                $aus[] = $r;
            }
            return $aus;
        }

        $standard = array();
        foreach ((new Store($pdo))->miniservers($siteId) as $m) {
            $ms = (int)$m['msno'];
            foreach (self::layoutLesen($pdo, $siteId, $ms) as $r) {
                $r['msno'] = $ms;
                $standard[] = $r;
            }
        }

        $st = $pdo->prepare('SELECT msno, block_uuid, out_name, position FROM fm_chart_site_order WHERE site_id = ? ORDER BY position ASC');
        $st->execute(array($siteId));
        $eigen = $st->fetchAll();
        if (count($eigen) === 0) {
            return $standard;
        }
        $eigenePos = array();
        foreach ($eigen as $e) {
            $eigenePos[$e['msno'] . '|' . $e['block_uuid'] . '|' . $e['out_name']] = (int)$e['position'];
        }
        $mitPosition = array();
        $ohnePosition = array();
        foreach ($standard as $r) {
            $k = $r['msno'] . '|' . $r['block_uuid'] . '|' . $r['out_name'];
            if (isset($eigenePos[$k])) {
                $mitPosition[] = array('pos' => $eigenePos[$k], 'row' => $r);
            } else {
                $ohnePosition[] = $r;
            }
        }
        usort($mitPosition, function ($a, $b) { return $a['pos'] <=> $b['pos']; });
        $aus = array_map(function ($e) { return $e['row']; }, $mitPosition);
        return array_merge($aus, $ohnePosition);
    }

    public static function auswahlAnzahl(PDO $pdo, string $siteId, ?int $msno = null): int
    {
        $sql = 'SELECT COUNT(*) FROM fm_chart_sel WHERE site_id = ?';
        $arg = array($siteId);
        if ($msno !== null) {
            $sql .= ' AND msno = ?';
            $arg[] = $msno;
        }
        $st = $pdo->prepare($sql);
        $st->execute($arg);
        return (int)$st->fetchColumn();
    }

    public static function auswahlAnzahlSichtbar(PDO $pdo, string $siteId, ?int $msno, array $filter, int $now): int
    {
        $f = $filter;
        $f['aktiv'] = 'ja';
        list($von, $arg) = ChartKatalog::klausel($siteId, $msno, $f, $now);
        $st = $pdo->prepare('SELECT COUNT(*) ' . $von);
        $st->execute($arg);
        return (int)$st->fetchColumn();
    }

    public static function auswahlSetzen(PDO $pdo, string $siteId, int $msno, array $wahl, ?int $maxWerte, array $wer, int $now): array
    {
        $fehl = function (string $c): array { return array('ok' => false, 'fehler' => $c); };
        $alt = array();
        foreach (self::auswahlLesen($pdo, $siteId, $msno) as $r) {
            $alt[$r['block_uuid'] . '|' . $r['out_name']] = $r;
        }
        $neu = array();
        foreach ($wahl as $w) {
            if (!is_array($w) || !isset($w['b'], $w['o']) || !is_string($w['b']) || !is_string($w['o'])
                || preg_match(self::UUID_MUSTER, $w['b']) !== 1 || preg_match(self::OUT_MUSTER, $w['o']) !== 1) {
                return $fehl('ungueltig');
            }
            $neu[$w['b'] . '|' . $w['o']] = $w;
        }
        $kat = count($neu) > 0 ? \FM\ChartKatalog::vorhanden($pdo, $siteId, $msno, array_keys($neu)) : array();
        foreach ($neu as $k => $w) {
            if (!isset($kat[$k]) && !isset($alt[$k])) {
                return $fehl('unbekannt');
            }
        }
        $andere = self::auswahlAnzahl($pdo, $siteId) - count($alt);
        if ($maxWerte !== null && $andere + count($neu) > $maxWerte) {
            return $fehl('chart_grenze');
        }

        Audit::log($pdo, $wer, 'chart_auswahl', $siteId, 'ms' . $msno . ': ' . count($neu) . ' Werte', $now);

        $von = isset($wer['email']) ? self::kuerzen((string)$wer['email'], 190) : '';
        $pdo->beginTransaction();
        try {
            foreach ($alt as $k => $r) {
                if (!isset($neu[$k])) {
                    $pdo->prepare('DELETE FROM fm_chart_sel WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?')
                        ->execute(array($siteId, $msno, $r['block_uuid'], $r['out_name']));
                }
            }
            $ins = $pdo->prepare(
                'INSERT IGNORE INTO fm_chart_sel (site_id,msno,block_uuid,out_name,skey,label,angelegt_at,angelegt_von) '
                . 'VALUES (?,?,?,?,?,?,?,?)'
            );
            $lab = $pdo->prepare('SELECT block_name FROM fm_chart_katalog WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?');
            foreach ($neu as $k => $w) {
                if (isset($alt[$k])) {
                    continue;
                }
                $lab->execute(array($siteId, $msno, $w['b'], $w['o']));
                $name = (string)$lab->fetchColumn();
                $label = self::kuerzen($name !== '' ? $name . ' - ' . $w['o'] : $w['b'], 190);
                $ins->execute(array($siteId, $msno, $w['b'], $w['o'], self::skey($w['b'], $w['o']), $label, $now, $von));
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return array('ok' => true, 'fehler' => '');
    }

    public static function auswahlAendern(PDO $pdo, string $siteId, int $msno, array $hinzu, array $weg, ?int $maxWerte, array $wer, int $now): array
    {
        $fehl = function (string $c): array { return array('ok' => false, 'fehler' => $c); };
        $pruefe = function (array $liste) {
            $aus = array();
            foreach ($liste as $w) {
                if (!is_array($w) || !isset($w['b'], $w['o']) || !is_string($w['b']) || !is_string($w['o'])
                    || preg_match(self::UUID_MUSTER, $w['b']) !== 1 || preg_match(self::OUT_MUSTER, $w['o']) !== 1) {
                    return null;
                }
                $aus[$w['b'] . '|' . $w['o']] = $w;
            }
            return $aus;
        };
        $add = $pruefe($hinzu);
        $del = $pruefe($weg);
        if ($add === null || $del === null) {
            return $fehl('ungueltig');
        }
        $alt = array();
        foreach (self::auswahlLesen($pdo, $siteId, $msno) as $r) {
            $alt[$r['block_uuid'] . '|' . $r['out_name']] = $r;
        }
        $neu = array();
        foreach ($add as $k => $w) {
            if (!isset($alt[$k])) {
                $neu[$k] = $w;
            }
        }
        $entfernt = 0;
        foreach ($del as $k => $w) {
            if (isset($alt[$k])) {
                $entfernt++;
            }
        }
        if (count($neu) > 0) {
            $da = \FM\ChartKatalog::vorhanden($pdo, $siteId, $msno, array_keys($neu));
            foreach ($neu as $k => $w) {
                if (!isset($da[$k])) {
                    return $fehl('unbekannt');
                }
            }
        }
        $endstand = self::auswahlAnzahl($pdo, $siteId) + count($neu) - $entfernt;
        if ($maxWerte !== null && $endstand > $maxWerte) {
            return $fehl('chart_grenze');
        }
        Audit::log($pdo, $wer, 'chart_auswahl', $siteId, 'ms' . $msno . ': +' . count($neu) . ' -' . $entfernt, $now);
        $von = isset($wer['email']) ? self::kuerzen((string)$wer['email'], 190) : '';
        $pdo->beginTransaction();
        try {
            $delSt = $pdo->prepare('DELETE FROM fm_chart_sel WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?');
            foreach ($del as $k => $w) {
                if (isset($alt[$k])) {
                    $delSt->execute(array($siteId, $msno, $w['b'], $w['o']));
                }
            }
            $ins = $pdo->prepare(
                'INSERT IGNORE INTO fm_chart_sel (site_id,msno,block_uuid,out_name,skey,label,angelegt_at,angelegt_von) '
                . 'VALUES (?,?,?,?,?,?,?,?)'
            );
            $lab = $pdo->prepare('SELECT block_name FROM fm_chart_katalog WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?');
            foreach ($neu as $k => $w) {
                $lab->execute(array($siteId, $msno, $w['b'], $w['o']));
                $name = (string)$lab->fetchColumn();
                $ins->execute(array($siteId, $msno, $w['b'], $w['o'], self::skey($w['b'], $w['o']),
                    self::kuerzen($name !== '' ? $name . ' - ' . $w['o'] : $w['b'], 190), $now, $von));
            }
            if ($maxWerte !== null && self::auswahlAnzahl($pdo, $siteId) > $maxWerte) {
                $pdo->rollBack();
                return $fehl('chart_grenze');
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return array('ok' => true, 'fehler' => '');
    }

    public static function auswahlSichtbareEntfernen(PDO $pdo, string $siteId, ?int $msno, array $filter, array $wer, int $now): int
    {
        list($von, $arg) = ChartKatalog::klausel($siteId, $msno, $filter, $now);
        $sql = 'DELETE s FROM fm_chart_sel s INNER JOIN (SELECT k.msno AS m, k.block_uuid AS b, k.out_name AS o ' . $von . ') g '
            . 'ON g.m = s.msno AND g.b = s.block_uuid AND g.o = s.out_name WHERE s.site_id = ?';
        $st = $pdo->prepare($sql);
        $st->execute(array_merge($arg, array($siteId)));
        $n = $st->rowCount();
        Audit::log($pdo, $wer, 'chart_auswahl', $siteId, 'ms' . ($msno ?? 'alle') . ': sichtbare deaktiviert (' . $n . ')', $now);
        return $n;
    }

    public static function nichtMehrDa(PDO $pdo, string $siteId, ?int $msno): array
    {
        $sql = 'SELECT s.msno, s.block_uuid, s.out_name, s.label FROM fm_chart_sel s '
            . 'LEFT JOIN fm_chart_katalog k ON k.site_id = s.site_id AND k.msno = s.msno AND k.block_uuid = s.block_uuid AND k.out_name = s.out_name '
            . 'WHERE s.site_id = ?';
        $arg = array($siteId);
        if ($msno !== null) {
            $sql .= ' AND s.msno = ?';
            $arg[] = $msno;
        }
        $st = $pdo->prepare($sql . ' AND k.block_uuid IS NULL ORDER BY s.msno, s.block_uuid, s.out_name LIMIT 500');
        $st->execute($arg);
        $aus = array();
        foreach ($st->fetchAll() as $r) {
            $aus[] = array('msno' => (int)$r['msno'], 'b' => (string)$r['block_uuid'], 'o' => (string)$r['out_name'], 'label' => (string)$r['label']);
        }
        return $aus;
    }

    public static function auswahlFuerAgent(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare(
            'SELECT msno, block_uuid, out_name FROM fm_chart_sel WHERE site_id = ? ORDER BY msno, block_uuid, out_name LIMIT '
            . self::AGENT_MAX
        );
        $st->execute(array($siteId));
        $aus = array();
        foreach ($st->fetchAll() as $r) {
            $aus[] = array('msno' => (int)$r['msno'], 'b' => (string)$r['block_uuid'], 'o' => (string)$r['out_name']);
        }
        return $aus;
    }

    const ANFORDERUNG_MAX = 50;
    const ANFORDERUNG_TTL = 600;

    const ANFORDERUNG_INGEST_MAX = 500;
    const INGEST_MAX  = 5000;
    const HISTORIE_MAX = 5000;

    public static function ingest(PDO $pdo, string $siteId, array $samples, int $now): array
    {
        $erlaubt = array();
        foreach (self::auswahlLesen($pdo, $siteId) as $r) {
            $erlaubt[(int)$r['msno'] . '|' . $r['block_uuid'] . '|' . $r['out_name']] = (string)$r['skey'];
        }
        $up = $pdo->prepare(
            'INSERT INTO fm_chart_data (site_id,msno,skey,step,bucket,vsum,vmax,n,verdichtet) VALUES (?,?,?,?,?,?,?,1,0) '
            . 'ON DUPLICATE KEY UPDATE vsum = vsum + VALUES(vsum), vmax = GREATEST(vmax, VALUES(vmax)), n = n + 1'
        );
        $werte = 0;
        $verworfen = 0;
        $crRest = self::ANFORDERUNG_INGEST_MAX;
        $letzte = array();
        foreach ($samples as $s) {
            if (!is_array($s) || !isset($s['ts']) || !is_numeric($s['ts'])) {
                continue;
            }
            $hatCr = isset($s['cr']) && is_array($s['cr']);
            $hatCh = isset($s['ch']) && is_array($s['ch']);
            if (!$hatCr && !$hatCh) {
                continue;
            }
            $ts = (int)$s['ts'];
            if ($ts < $now - 86400 * 7 || $ts > $now + 3600) {
                $ts = $now;
            }
            if ($hatCr && $crRest > 0) {

                $nehmen = min(count($s['cr']), self::ANFORDERUNG_MAX, $crRest);
                $crRest -= $nehmen;
                try {
                    self::wertAnnehmen($pdo, $siteId, array_slice($s['cr'], 0, $nehmen), $now);
                } catch (\Throwable $e) {
                    error_log('FM Chart: cr nicht angenommen: ' . $e->getMessage());
                }
            }
            if (!$hatCh) {
                continue;
            }
            $bucket = $ts - ($ts % self::STEP_DETAIL);

            $eigeneTx = !$pdo->inTransaction();
            if ($eigeneTx) {
                $pdo->beginTransaction();
            }
            try {
                self::chZeilen($s['ch'], $siteId, $bucket, $ts, $erlaubt, $up, $werte, $verworfen, $letzte);
            } finally {
                if ($eigeneTx && $pdo->inTransaction()) {
                    try {
                        $pdo->commit();
                    } catch (\Throwable $e) {
                        error_log('FM Chart: Commit der Chartwerte gescheitert: ' . $e->getMessage());
                    }
                }
            }
        }
        self::letzteSpeichern($pdo, $siteId, $now, $letzte);
        return array('werte' => $werte, 'verworfen' => $verworfen);
    }

    private static function chZeilen(array $liste, string $siteId, int $bucket, int $ts, array $erlaubt, \PDOStatement $up,
                                     int &$werte, int &$verworfen, array &$letzte): void
    {
        foreach ($liste as $c) {
            if ($werte >= self::INGEST_MAX) {

                break;
            }
            if (!is_array($c) || !isset($c['msno'], $c['b'], $c['o'], $c['v']) || !is_numeric($c['msno'])
                || !is_string($c['b']) || !is_string($c['o'])
                || !(is_int($c['v']) || is_float($c['v'])) || !is_finite((float)$c['v'])) {
                $verworfen++;
                continue;
            }
            $k = (int)$c['msno'] . '|' . $c['b'] . '|' . $c['o'];
            if (!isset($erlaubt[$k])) {
                $verworfen++;
                continue;
            }
            $v = (float)$c['v'];
            $up->execute(array($siteId, (int)$c['msno'], $erlaubt[$k], self::STEP_DETAIL, $bucket, $v, $v));
            $werte++;
            if (!isset($letzte[$k]) || $ts >= $letzte[$k][4]) {
                $letzte[$k] = array((int)$c['msno'], $c['b'], $c['o'], $v, $ts, self::einheitAusDatensatz($c));
            }
        }
    }

    private static function letzteSpeichern(PDO $pdo, string $siteId, int $now, array $letzte): void
    {

        if ($letzte) {
            try {
                $speichern = self::wertStatement($pdo);
                $pdo->beginTransaction();
                try {
                    foreach ($letzte as $l) {
                        self::wertSpeichern($speichern, $siteId, $l[0], $l[1], $l[2], $l[3], min($l[4], $now), $l[5]);
                    }
                    $pdo->commit();
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
            } catch (\Throwable $e) {
                error_log('FM Chart: letzte Werte nicht gespeichert: ' . $e->getMessage());
            }
        }
    }

    public static function wertAnfordern(PDO $pdo, string $siteId, int $msno, string $b, string $o, int $now): array
    {
        if (preg_match(self::UUID_MUSTER, $b) !== 1 || preg_match(self::OUT_MUSTER, $o) !== 1) {
            return array('ok' => false, 'fehler' => 'ungueltig');
        }
        if (count(ChartKatalog::vorhanden($pdo, $siteId, $msno, array($b . '|' . $o))) === 0) {
            return array('ok' => false, 'fehler' => 'unbekannt');
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM fm_site WHERE id = ? FOR UPDATE')->execute(array($siteId));
            $st = $pdo->prepare('SELECT COUNT(*) FROM fm_chart_anforderung WHERE site_id = ? AND angefordert_at > ?');
            $st->execute(array($siteId, $now - self::ANFORDERUNG_TTL));
            $offen = (int)$st->fetchColumn();
            $st = $pdo->prepare('SELECT 1 FROM fm_chart_anforderung WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ? AND angefordert_at > ?');
            $st->execute(array($siteId, $msno, $b, $o, $now - self::ANFORDERUNG_TTL));
            $schon = $st->fetchColumn() !== false;
            if (!$schon && $offen >= self::ANFORDERUNG_MAX) {
                $pdo->rollBack();
                return array('ok' => false, 'fehler' => 'chart_anforderungen_grenze');
            }
            $pdo->prepare('INSERT INTO fm_chart_anforderung (site_id,msno,block_uuid,out_name,angefordert_at) VALUES (?,?,?,?,?) '
                . 'ON DUPLICATE KEY UPDATE angefordert_at = VALUES(angefordert_at)')->execute(array($siteId, $msno, $b, $o, $now));
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return array('ok' => true, 'fehler' => '');
    }

    public static function werteAktualisieren(PDO $pdo, string $siteId, ?int $msno, array $filter, int $now): array
    {
        list($von, $arg) = ChartKatalog::klausel($siteId, $msno, $filter, $now);
        $sql = 'SELECT k.msno, k.block_uuid, k.out_name ' . $von . ' AND w.wert IS NOT NULL '
            . 'ORDER BY k.msno, k.block_uuid, k.out_name LIMIT ' . (self::ANFORDERUNG_MAX * 4);
        $st = $pdo->prepare($sql);
        $st->execute($arg);
        $zeilen = $st->fetchAll();
        $angefordert = 0;
        $uebersprungen = 0;
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM fm_site WHERE id = ? FOR UPDATE')->execute(array($siteId));
            $stOffen = $pdo->prepare('SELECT COUNT(*) FROM fm_chart_anforderung WHERE site_id = ? AND angefordert_at > ?');
            $stOffen->execute(array($siteId, $now - self::ANFORDERUNG_TTL));
            $offen = (int)$stOffen->fetchColumn();
            $stSchon = $pdo->prepare('SELECT 1 FROM fm_chart_anforderung WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ? AND angefordert_at > ?');
            $ins = $pdo->prepare('INSERT INTO fm_chart_anforderung (site_id,msno,block_uuid,out_name,angefordert_at) VALUES (?,?,?,?,?) '
                . 'ON DUPLICATE KEY UPDATE angefordert_at = VALUES(angefordert_at)');
            foreach ($zeilen as $z) {
                $zMsno = (int)$z['msno'];
                $stSchon->execute(array($siteId, $zMsno, $z['block_uuid'], $z['out_name'], $now - self::ANFORDERUNG_TTL));
                $schon = $stSchon->fetchColumn() !== false;
                if (!$schon && $offen >= self::ANFORDERUNG_MAX) {
                    $uebersprungen++;
                    continue;
                }
                $ins->execute(array($siteId, $zMsno, $z['block_uuid'], $z['out_name'], $now));
                if (!$schon) {
                    $offen++;
                }
                $angefordert++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return array('angefordert' => $angefordert, 'uebersprungen' => $uebersprungen);
    }

    public static function anforderungenFuerAgent(PDO $pdo, string $siteId, int $now): array
    {
        $st = $pdo->prepare('SELECT msno, block_uuid, out_name FROM fm_chart_anforderung WHERE site_id = ? AND angefordert_at > ? '
            . 'ORDER BY angefordert_at LIMIT ' . self::ANFORDERUNG_MAX);
        $st->execute(array($siteId, $now - self::ANFORDERUNG_TTL));
        $aus = array();
        foreach ($st->fetchAll() as $r) {
            $aus[] = array('msno' => (int)$r['msno'], 'b' => (string)$r['block_uuid'], 'o' => (string)$r['out_name']);
        }
        return $aus;
    }

    public static function anfordernAufraeumen(PDO $pdo, int $now): int
    {
        $st = $pdo->prepare('DELETE FROM fm_chart_anforderung WHERE angefordert_at < ?');
        $st->execute(array($now - self::ANFORDERUNG_TTL));
        return $st->rowCount();
    }

    private static function wertStatement(PDO $pdo): \PDOStatement
    {
        return $pdo->prepare('INSERT INTO fm_chart_wert (site_id,msno,block_uuid,out_name,wert,ts,status,einheit) VALUES (?,?,?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE wert = IF(VALUES(ts) >= ts, VALUES(wert), wert), '
            . 'status = IF(VALUES(ts) >= ts, VALUES(status), status), '

            . 'einheit = IF(VALUES(ts) >= ts AND VALUES(einheit) <> \'\', VALUES(einheit), einheit), '
            . 'ts = GREATEST(ts, VALUES(ts))');
    }

    private static function wertSpeichern(\PDOStatement $st, string $siteId, int $msno, string $b, string $o, ?float $v, int $ts, string $einheit = ''): void
    {
        $st->execute(array($siteId, $msno, $b, $o, $v, $ts, $v === null ? 1 : 0, $einheit));
    }

    private static function einheitAusDatensatz(array $c): string
    {
        if (!isset($c['e'])) {
            return '';
        }
        $e = self::einheitPruefen($c['e']);
        return $e === null ? '' : $e;
    }

    public static function wertAnnehmen(PDO $pdo, string $siteId, array $cr, int $now): int
    {
        $n = 0;
        $speichern = self::wertStatement($pdo);
        $del = $pdo->prepare('DELETE FROM fm_chart_anforderung WHERE site_id = ? AND msno = ? AND block_uuid = ? AND out_name = ?');
        foreach (array_slice($cr, 0, self::ANFORDERUNG_MAX) as $c) {
            if (!is_array($c) || !isset($c['msno'], $c['b'], $c['o']) || !is_numeric($c['msno']) || !is_string($c['b']) || !is_string($c['o'])
                || preg_match(self::UUID_MUSTER, $c['b']) !== 1 || preg_match(self::OUT_MUSTER, $c['o']) !== 1) {
                continue;
            }
            $v = null;
            if (array_key_exists('v', $c) && $c['v'] !== null) {
                if (!(is_int($c['v']) || is_float($c['v'])) || !is_finite((float)$c['v'])) {
                    continue;
                }
                $v = (float)$c['v'];
            }
            $msno = (int)$c['msno'];
            if (count(ChartKatalog::vorhanden($pdo, $siteId, $msno, array($c['b'] . '|' . $c['o']))) === 0) {
                continue;
            }
            self::wertSpeichern($speichern, $siteId, $msno, $c['b'], $c['o'], $v, $now, self::einheitAusDatensatz($c));
            $del->execute(array($siteId, $msno, $c['b'], $c['o']));
            $n++;
        }
        return $n;
    }

    public static function werteAbfragen(PDO $pdo, string $siteId, ?int $msno, array $schluessel, ?int $now = null): array
    {
        $now = $now === null ? time() : $now;
        $aus = array();
        $msKlausel = $msno !== null ? ' AND k.msno = ?' : '';
        $st = $pdo->prepare('SELECT w.wert, w.ts, w.status, (a.block_uuid IS NOT NULL) AS angefordert FROM fm_chart_katalog k '
            . 'LEFT JOIN fm_chart_wert w ON w.site_id = k.site_id AND w.msno = k.msno AND w.block_uuid = k.block_uuid AND w.out_name = k.out_name '
            . 'LEFT JOIN fm_chart_anforderung a ON a.site_id = k.site_id AND a.msno = k.msno AND a.block_uuid = k.block_uuid AND a.out_name = k.out_name AND a.angefordert_at > ? '
            . 'WHERE k.site_id = ?' . $msKlausel . ' AND k.block_uuid = ? AND k.out_name = ? LIMIT 1');
        foreach (array_slice($schluessel, 0, 100) as $k) {
            $t = explode('|', (string)$k, 2);
            if (count($t) !== 2) {
                continue;
            }
            $arg = array($now - self::ANFORDERUNG_TTL, $siteId);
            if ($msno !== null) { $arg[] = $msno; }
            array_push($arg, $t[0], $t[1]);
            $st->execute($arg);
            $r = $st->fetch();
            if ($r) {
                $aus[$k] = array('wert' => $r['wert'] === null ? null : (float)$r['wert'], 'wert_ts' => $r['ts'] === null ? 0 : (int)$r['ts'],
                                 'wert_status' => $r['status'] === null ? -1 : (int)$r['status'], 'angefordert' => (bool)(int)$r['angefordert']);
            }
        }
        return $aus;
    }

    public static function historie(PDO $pdo, string $siteId, int $msno, string $skey, int $step, int $von, int $bis): array
    {

        $p = ChartBlock::lesen($pdo, $siteId, $msno, array($skey), $step, $von, $bis);
        $p = isset($p[$skey]) ? $p[$skey] : array();
        $st = $pdo->prepare('SELECT bucket, vsum, vmax, n FROM fm_chart_data WHERE site_id = ? AND msno = ? AND skey = ? AND step = ? '
            . 'AND bucket >= ? AND bucket <= ?');
        $st->execute(array($siteId, $msno, $skey, $step, $von, $bis));
        self::zeilenDazu($p, $st->fetchAll());
        ksort($p);
        return self::punkte($p, $step, $von, $bis);
    }

    private static function zeilenDazu(array &$p, array $zeilen): void
    {
        foreach ($zeilen as $r) {
            $t = (int)$r['bucket'];
            $alt = isset($p[$t]) ? $p[$t] : null;
            $p[$t] = $alt === null
                ? array((float)$r['vsum'], (float)$r['vmax'], (int)$r['n'])
                : array($alt[0] + (float)$r['vsum'], max($alt[1], (float)$r['vmax']), $alt[2] + (int)$r['n']);
        }
    }

    private static function punkte(array $p, int $step, int $von, int $bis): array
    {
        $eimer = $step > 0 ? intdiv(max(0, $bis - $von), $step) + 1 : 0;
        $w = $eimer > self::HISTORIE_MAX ? $step * (int)ceil($eimer / self::HISTORIE_MAX) : 0;
        $gruppen = array();
        foreach ($p as $t => $v) {
            $g = $w > 0 ? intdiv($t, $w) : $t;
            if (!isset($gruppen[$g])) {
                $gruppen[$g] = array($t, $v[0], $v[1], $v[2]);
            } else {
                $gruppen[$g][1] += $v[0];
                $gruppen[$g][2] = max($gruppen[$g][2], $v[1]);
                $gruppen[$g][3] += $v[2];
            }
        }
        $aus = array();
        foreach ($gruppen as $x) {
            $n = $x[3];
            $aus[] = array('t' => $x[0], 'avg' => $n > 0 ? $x[1] / $n : 0.0, 'max' => $x[2], 'n' => $n);
            if (count($aus) >= self::HISTORIE_MAX) {
                break;
            }
        }
        return $aus;
    }

    const HISTORIE_BATCH_LIMIT = 8000;

    public static function historieBatch(PDO $pdo, string $siteId, int $msno, array $skeys, int $step, int $von, int $bis): array
    {
        $skeys = array_values(array_unique(array_filter($skeys, 'is_string')));
        if (count($skeys) === 0) {
            return array();
        }
        $platzhalter = implode(',', array_fill(0, count($skeys), '?'));
        $st = $pdo->prepare(
            'SELECT skey, bucket, vsum, vmax, n FROM fm_chart_data WHERE site_id = ? AND msno = ? AND step = ? '
            . 'AND bucket >= ? AND bucket <= ? AND skey IN (' . $platzhalter . ') '
            . 'ORDER BY skey ASC, bucket ASC LIMIT ' . self::HISTORIE_BATCH_LIMIT
        );
        $st->execute(array_merge(array($siteId, $msno, $step, $von, $bis), $skeys));

        $je = ChartBlock::lesen($pdo, $siteId, $msno, $skeys, $step, $von, $bis);
        $zeilenJe = array();
        foreach ($st->fetchAll() as $r) {
            $zeilenJe[(string)$r['skey']][] = $r;
        }
        $aus = array();
        foreach ($skeys as $sk) {
            $p = isset($je[$sk]) ? $je[$sk] : array();
            if (isset($zeilenJe[$sk])) {
                self::zeilenDazu($p, $zeilenJe[$sk]);
            }
            ksort($p);
            $aus[$sk] = array();
            foreach ($p as $t => $v) {
                $aus[$sk][] = array('t' => $t, 'avg' => $v[2] > 0 ? $v[0] / $v[2] : 0.0, 'max' => $v[1], 'n' => $v[2]);
            }
        }
        return $aus;
    }

    const ROLLUP_BATCH = 200;
    const PRUNE_BATCH  = 5000;
    const META_LAST_RUN = 'chart_last_run';

    public static function laufErlaubt(PDO $pdo, int $now): bool
    {
        return Meta::riegel($pdo, self::META_LAST_RUN, $now, 60);
    }

    public static function rollup(PDO $pdo, int $now, float $deadline): array
    {

        $rolled = 0;
        $grenze = $now - ($now % self::STEP_STUNDE);
        $aelteste = $pdo->prepare(
            'SELECT bucket FROM fm_chart_data WHERE step = ? AND verdichtet = 0 AND bucket < ? ORDER BY bucket ASC LIMIT 1'
        );
        $summe = $pdo->prepare(
            'INSERT INTO fm_chart_data (site_id,msno,skey,step,bucket,vsum,vmax,n,verdichtet) '
            . 'SELECT site_id, msno, skey, ?, ?, SUM(vsum), MAX(vmax), SUM(n), 0 FROM fm_chart_data '
            . 'WHERE step = ? AND verdichtet = 0 AND bucket >= ? AND bucket < ? GROUP BY site_id, msno, skey '
            . 'ON DUPLICATE KEY UPDATE vsum = vsum + VALUES(vsum), vmax = GREATEST(vmax, VALUES(vmax)), n = n + VALUES(n)'
        );
        $mark = $pdo->prepare(
            'UPDATE fm_chart_data SET verdichtet = 1 WHERE step = ? AND verdichtet = 0 AND bucket >= ? AND bucket < ?'
        );
        while (microtime(true) < $deadline) {
            $aelteste->execute(array(self::STEP_DETAIL, $grenze));
            $b = $aelteste->fetchColumn();
            $aelteste->closeCursor();
            if ($b === false) {
                return array('rolled' => $rolled, 'done' => true);
            }
            $h = (int)$b - ((int)$b % self::STEP_STUNDE);
            $pdo->beginTransaction();
            try {
                $summe->execute(array(self::STEP_STUNDE, $h, self::STEP_DETAIL, $h, $h + self::STEP_STUNDE));
                $mark->execute(array(self::STEP_DETAIL, $h, $h + self::STEP_STUNDE));
                $rolled += $mark->rowCount();
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
        return array('rolled' => $rolled, 'done' => false);
    }

    public static function prune(
        PDO $pdo, int $now, float $deadline, array $cfg, string $tier,
        string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null
    ): array {
        $geloescht = 0;
        $sites = $pdo->query('SELECT DISTINCT site_id FROM fm_chart_data')->fetchAll();
        foreach ($sites as $s) {
            $site = (string)$s['site_id'];
            $g = self::wirksam($pdo, $tier, $cfg, $site, $pfad, $signer);
            foreach (array(self::STEP_DETAIL => $g['detail_tage'], self::STEP_STUNDE => $g['stunden_tage']) as $step => $tage) {
                if ($tage <= 0) {
                    continue;
                }
                $grenze = $now - $tage * 86400;
                $del = $pdo->prepare(
                    'DELETE FROM fm_chart_data WHERE site_id = ? AND step = ? AND bucket < ? LIMIT ' . self::PRUNE_BATCH
                );
                do {
                    if (microtime(true) >= $deadline) {
                        return array('geloescht' => $geloescht, 'done' => false);
                    }
                    $del->execute(array($site, $step, $grenze));
                    $n = $del->rowCount();
                    $geloescht += $n;
                } while ($n >= self::PRUNE_BATCH);

                do {
                    if (microtime(true) >= $deadline) {
                        return array('geloescht' => $geloescht, 'done' => false);
                    }
                    $n = ChartBlock::prune($pdo, $site, $step, $grenze, self::PRUNE_BATCH);
                    $geloescht += $n;
                } while ($n >= self::PRUNE_BATCH);
            }
        }
        return array('geloescht' => $geloescht, 'done' => true);
    }

    public static function syncSchritt(
        PDO $pdo, string $siteId, array $in, int $records, int $now, string $tier,
        string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null
    ): ?array {
        if (!self::erlaubt($tier, $pfad, $signer)) {
            return null;
        }
        if ($records > 0 && isset($in['samples']) && is_array($in['samples'])) {
            self::ingest($pdo, $siteId, array_slice($in['samples'], 0, $records), $now);
        }
        return self::auswahlFuerAgent($pdo, $siteId);
    }

    public static function hintergrund(
        PDO $pdo, int $now, array $cfg, string $tier,
        string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null, ?float $ende = null
    ): void {
        if (!self::erlaubt($tier, $pfad, $signer) || !self::laufErlaubt($pdo, $now)) {
            return;
        }
        $frist = function (float $budget) use ($ende): float {
            return $ende === null ? microtime(true) + $budget : min(microtime(true) + $budget, $ende);
        };
        self::rollup($pdo, $now, $frist(2.0));
        self::prune($pdo, $now, $frist(1.0), $cfg, $tier, $pfad, $signer);

        ChartBlock::archivieren($pdo, $now, $frist(1.0));
        self::anfordernAufraeumen($pdo, $now);
    }
}
