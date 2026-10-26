<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/AlarmLogik.php';
require_once __DIR__ . '/AlarmRegel.php';
require_once __DIR__ . '/AlarmPruefung.php';
require_once __DIR__ . '/Events.php';
require_once __DIR__ . '/Metrics.php';
require_once __DIR__ . '/Systemmetriken.php';
require_once __DIR__ . '/Chart.php';
require_once __DIR__ . '/Ui/Fleet.php';

final class AlarmLauf
{
    const META_CURSOR     = 'alarm_event_cursor';
    const META_AUFRAEUMEN = 'alarm_aufraeumen_at';

    const META_VERWAIST = 'alarm_verwaist_at';
    const AUFRAEUMEN_S    = 3600;

    const SRC_MELDUNG_NOK = 'ms_message';
    const SRC_MELDUNG_OK  = 'ms_message_ok';

    const UEBERLAPPUNG_S  = 5;

    const BUDGET_S = 8.0;

    const META_FORTSETZEN = 'alarm_fortsetzen';

    public static function meldungsZiel(string $sev, string $src, int $msno, string $msg): string
    {
        return 'm:' . sha1($sev . '|' . $src . '|' . $msno . '|' . $msg);
    }

    public static function zustaendeZuMeldungLoeschen(PDO $pdo, string $siteId, string $sev, string $src, int $msno, string $msg): void
    {
        $st = $pdo->prepare('SELECT id FROM fm_alarm_regel WHERE site_id = ?');
        $st->execute(array($siteId));
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (count($ids) === 0) {
            return;
        }
        $pdo->prepare('DELETE FROM fm_alarm_zustand WHERE ziel = ? AND regel_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
            ->execute(array_merge(array(self::meldungsZiel($sev, $src, $msno, $msg)), $ids));
    }

    public static function cursorNachziehen(PDO $pdo, int $now): void
    {
        self::metaSet($pdo, self::META_CURSOR, (string)$now);
    }

    public static function laufen(PDO $pdo, int $now, ?array $fleetRows = null, ?float $budgetS = null): array
    {
        $start = microtime(true);
        $budgetS = $budgetS !== null ? $budgetS : self::BUDGET_S;
        $cursorRoh = self::metaGet($pdo, self::META_CURSOR);
        $ersterLauf = ($cursorRoh === null);
        $cursor = $ersterLauf ? $now : (int)$cursorRoh;

        $pdo->beginTransaction();
        try {
            $ergebnis = self::auswerten($pdo, $now, $start, $budgetS, $cursor, $ersterLauf, $fleetRows);
            $pdo->commit();
        } catch (\Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        if (!$ergebnis['abgebrochen']) {
            self::metaSet($pdo, self::META_CURSOR, (string)$now);
        }
        return $ergebnis['ereignisse'];
    }

    private static function auswerten(PDO $pdo, int $now, float $start, float $budgetS, int $cursor, bool $ersterLauf,
        ?array $fleetRows): array
    {
        $aktiveStandorte = array();
        foreach ($pdo->query("SELECT id FROM fm_site WHERE state = 'active'")->fetchAll() as $r) {
            $aktiveStandorte[(string)$r['id']] = true;
        }
        $regelnJeStandort = array();
        $st = $pdo->query('SELECT * FROM fm_alarm_regel WHERE aktiv = 1 ORDER BY site_id, id FOR UPDATE');
        foreach ($st->fetchAll() as $r) {
            if (isset($aktiveStandorte[(string)$r['site_id']])) {
                $regelnJeStandort[(string)$r['site_id']][] = AlarmRegel::zeile($r);
            }
        }
        self::verwaisteAufraeumen($pdo, $now);
        if (count($regelnJeStandort) === 0) {
            return array('ereignisse' => array(), 'abgebrochen' => false);
        }

        $fortsetzen = self::metaGet($pdo, self::META_FORTSETZEN);
        if ($fortsetzen !== null && isset($regelnJeStandort[$fortsetzen])) {
            $vorne = array();
            $hinten = array();
            $erreicht = false;
            foreach ($regelnJeStandort as $sid => $liste) {
                if ((string)$sid === $fortsetzen) {
                    $erreicht = true;
                }
                if ($erreicht) {
                    $vorne[$sid] = $liste;
                } else {
                    $hinten[$sid] = $liste;
                }
            }
            $regelnJeStandort = $vorne + $hinten;
        }
        $siteIds = array_keys($regelnJeStandort);
        $in = implode(',', array_fill(0, count($siteIds), '?'));

        $regelIds = array();
        foreach ($regelnJeStandort as $liste) {
            foreach ($liste as $r) {
                $regelIds[] = $r['id'];
            }
        }
        $zustaende = self::zustaendeLesen($pdo, $regelIds);

        $online = array();
        foreach ($fleetRows !== null ? $fleetRows : \FM\Ui\Fleet::rows($pdo, $now) as $row) {
            $alter = array_key_exists('alter_s', $row) ? $row['alter_s'] : null;
            $lastSeen = array_key_exists('last_seen', $row) ? $row['last_seen'] : null;
            $online[(string)$row['id']] = ($lastSeen === null || $alter === null) ? null : ($alter <= AlarmPruefung::STALE_S);
        }

        $ms = array();
        $st = $pdo->prepare('SELECT site_id, msno, reachable FROM fm_miniserver WHERE site_id IN (' . $in . ')');
        $st->execute($siteIds);
        foreach ($st->fetchAll() as $r) {
            $ms[(string)$r['site_id']][(int)$r['msno']] = (int)$r['reachable'] === 1;
        }

        $metrik = array();
        $st = $pdo->prepare('SELECT site_id, scope, msno, mkey, val, ts FROM fm_metric_live WHERE site_id IN (' . $in . ')');
        $st->execute($siteIds);
        foreach ($st->fetchAll() as $r) {
            $metrik[(string)$r['site_id']][(string)$r['scope']][(int)$r['msno']][(string)$r['mkey']] =
                array($r['val'] === null ? null : (float)$r['val'], (int)$r['ts']);
        }

        $geraete = array();
        $geraetOnline = array();
        $st = $pdo->prepare('SELECT n.site_id, n.msno, d.id, d.typ, d.last_seen FROM fm_nummer n '
            . "JOIN fm_device d ON d.id = n.device_id WHERE n.art = 'geraet' AND d.state = 'active' "
            . 'AND n.site_id IN (' . $in . ')');
        $st->execute($siteIds);
        foreach ($st->fetchAll() as $r) {
            $ls = $r['last_seen'] === null ? null : (int)$r['last_seen'];
            $o = $ls === null ? null : ($now - $ls <= AlarmPruefung::STALE_S);
            $geraete[(string)$r['site_id']][(int)$r['msno']] = array('online' => $o, 'gateway' => (string)$r['typ'] === 'esp32');
            $geraetOnline[(string)$r['id']] = $o;
        }
        $msOnline = array();
        $st = $pdo->prepare("SELECT site_id, msno, device_id FROM fm_nummer WHERE art = 'ms' AND site_id IN (" . $in . ')');
        $st->execute($siteIds);
        foreach ($st->fetchAll() as $r) {
            $d = $r['device_id'] === null ? null : (string)$r['device_id'];
            $msOnline[(string)$r['site_id']][(int)$r['msno']] = ($d !== null && array_key_exists($d, $geraetOnline)) ? $geraetOnline[$d] : null;
        }

        $chart = array();
        $st = $pdo->prepare('SELECT s.site_id, s.msno, s.skey, s.einheit AS e_sel, w.wert, w.ts, w.einheit AS e_agent, '
            . 'k.einheit AS e_kat FROM fm_chart_sel s '
            . 'LEFT JOIN fm_chart_wert w ON w.site_id = s.site_id AND w.msno = s.msno AND w.block_uuid = s.block_uuid AND w.out_name = s.out_name '
            . 'LEFT JOIN fm_chart_katalog k ON k.site_id = s.site_id AND k.msno = s.msno AND k.block_uuid = s.block_uuid AND k.out_name = s.out_name '
            . 'WHERE s.site_id IN (' . $in . ')');
        $st->execute($siteIds);
        foreach ($st->fetchAll() as $r) {
            $chart[(string)$r['site_id']][(int)$r['msno']][(string)$r['skey']] = array(
                $r['wert'] === null ? null : (float)$r['wert'], $r['ts'] === null ? 0 : (int)$r['ts'],
                Chart::einheitWirksam($r['e_sel'] === null ? null : (string)$r['e_sel'],
                    (string)$r['e_agent'], (string)$r['e_kat']),
            );
        }

        $meldungen = array();
        $erholungen = array();
        if (!$ersterLauf) {

            $st = $pdo->prepare('SELECT site_id, sev, src, msno, msg, code, args FROM fm_event '
                . 'WHERE seen_at > ? AND seen_at <= ? AND site_id IN (' . $in . ')');
            $st->execute(array_merge(array($cursor - self::UEBERLAPPUNG_S, $now), $siteIds));
            foreach ($st->fetchAll() as $r) {
                $sev = (string)$r['sev'];

                if (!isset(AlarmLogik::LEVEL_RANG[$sev])) {
                    continue;
                }

                if ((string)$r['src'] === self::SRC_MELDUNG_OK) {
                    $erholungen[(string)$r['site_id']][] = array('msno' => (int)$r['msno'], 'titel' => (string)$r['msg']);
                    continue;
                }
                $k = self::meldungsZiel($sev, (string)$r['src'], (int)$r['msno'], (string)$r['msg']);
                $meldungen[(string)$r['site_id']][$k] = array('sev' => $sev, 'src' => (string)$r['src'], 'msno' => (int)$r['msno'], 'msg' => (string)$r['msg'],
                    'code' => $r['code'] !== null ? (string)$r['code'] : null, 'args' => $r['args']);
            }
        }

        $ereignisse = array();
        $abgebrochen = false;
        $bearbeitet = 0;
        $cpuCache = array();
        foreach ($regelnJeStandort as $siteId => $regeln) {

            if ($bearbeitet > 0 && microtime(true) - $start > $budgetS) {
                $abgebrochen = true;
                self::metaSet($pdo, self::META_FORTSETZEN, (string)$siteId);
                error_log('fm alarm: Lauf nach ' . $budgetS . ' s abgebrochen, Rest im naechsten Lauf');
                break;
            }
            $bearbeitet++;
            $geraeteHier = isset($geraete[$siteId]) ? $geraete[$siteId]
                : array(0 => array('online' => null, 'gateway' => Systemmetriken::istGateway($pdo, (string)$siteId)));
            $geraeteNr = array_keys($geraeteHier);
            $vorgaben = AlarmRegel::vorgaben($pdo, $siteId);
            $stumm = AlarmPruefung::stummBis($pdo, $siteId) > $now;
            foreach ($regeln as $regel) {
                $dauer    = AlarmRegel::wirksameDauer($regel, $vorgaben);
                $erinnern = AlarmRegel::wirksameErinnerung($regel, $vorgaben);
                $ruhe     = AlarmRegel::wirksameRuhe($regel, $vorgaben);
                $alt = isset($zustaende[$regel['id']]) ? $zustaende[$regel['id']] : array();

                if ($regel['quelle'] === 'status') {
                    $liste = isset($meldungen[$siteId]) ? $meldungen[$siteId] : array();
                    foreach ($liste as $ziel => $m) {
                        if (!self::meldungPasst($regel, $m, $geraeteNr)) {
                            continue;
                        }
                        $z = isset($alt[$ziel]) ? $alt[$ziel] : null;
                        $res = AlarmLogik::meldungSchritt($z, $now, $erinnern, $ruhe);
                        self::schreiben($pdo, $regel['id'], $ziel, $z, $res['zustand'], mb_substr($m['msg'], 0, 190, 'UTF-8'));
                        if ($res['ereignis'] !== null) {
                            $ev = self::ereignis($pdo, $regel, $siteId,
                                $m['msno'] === Events::MSNO_SERVER ? null : $m['msno'], $ziel, $res['ereignis'], $m['msg'], $stumm, $now);

                            $ev['src'] = $m['src'];
                            $ev['sev'] = $m['sev'];
                            $ev['code'] = $m['code'];
                            $ev['args'] = $m['args'];
                            $ereignisse[] = $ev;
                        }
                    }

                    $erholt = isset($erholungen[$siteId]) ? $erholungen[$siteId] : array();
                    foreach ($erholt as $b) {
                        if (!self::geraetPasst($regel, $b['msno'], $geraeteNr)) {
                            continue;
                        }
                        foreach (array_keys(AlarmLogik::LEVEL_RANG) as $lvl) {
                            $ziel = self::meldungsZiel($lvl, self::SRC_MELDUNG_NOK, $b['msno'], $b['titel']);
                            if (!isset($alt[$ziel])) {
                                continue;
                            }

                            $gem = $alt[$ziel]['gemeldet_at'];
                            $merker = (empty($regel['erholung_melden']) && $ruhe > 0 && $gem !== null && $now - (int)$gem < $ruhe)
                                ? array('phase' => 'erholt', 'seit' => $now, 'alarm_seit' => null, 'gemeldet_at' => (int)$gem)
                                : null;
                            self::schreiben($pdo, $regel['id'], $ziel, $alt[$ziel], $merker, $b['titel']);
                            unset($alt[$ziel]);
                            if (!empty($regel['erholung_melden'])) {
                                $ereignisse[] = self::ereignis($pdo, $regel, $siteId, $b['msno'], $ziel, 'erholt', $b['titel'], $stumm, $now);
                            }
                        }
                    }
                    continue;
                }

                $ziele = self::zustandsZiele($regel, $siteId, $now,
                    isset($online[$siteId]) ? $online[$siteId] : null,
                    isset($ms[$siteId]) ? $ms[$siteId] : array(),
                    isset($metrik[$siteId]) ? $metrik[$siteId] : array(),
                    isset($chart[$siteId]) ? $chart[$siteId] : array(),
                    function (int $n) use ($pdo, $siteId, $now, &$cpuCache) {
                        if (!isset($cpuCache[$siteId]) || !array_key_exists($n, $cpuCache[$siteId])) {
                            $cpuCache[$siteId][$n] = Metrics::cpuMittel($pdo, $siteId, $n, intdiv($now, 300) * 300);
                        }
                        return $cpuCache[$siteId][$n];
                    },
                    $geraeteHier,
                    isset($msOnline[$siteId]) ? $msOnline[$siteId] : array());
                foreach ($ziele as $ziel => $info) {
                    $z = isset($alt[$ziel]) ? $alt[$ziel] : null;
                    $res = AlarmLogik::schritt($z, $info['erfuellt'], $now, $dauer, $erinnern, !empty($regel['erholung_melden']), $ruhe);
                    self::schreiben($pdo, $regel['id'], $ziel, $z, $res['zustand'], $info['wert']);

                    if ($res['ereignis'] === 'erholt' && empty($regel['erholung_melden'])) {
                        continue;
                    }
                    if ($res['ereignis'] !== null) {
                        $ereignisse[] = self::ereignis($pdo, $regel, $siteId, $info['msno'], $ziel, $res['ereignis'], $info['wert'], $stumm, $now);
                    }
                }

                foreach ($alt as $ziel => $z) {
                    if (!isset($ziele[$ziel])) {
                        self::schreiben($pdo, $regel['id'], $ziel, $z, null, '');
                    }
                }
            }
        }

        if (!$abgebrochen) {
            $pdo->prepare('DELETE FROM fm_meta WHERE k = ?')->execute(array(self::META_FORTSETZEN));
        }
        $zuletzt = $pdo->prepare('UPDATE fm_alarm_regel SET zuletzt_at = ? WHERE id = ?');
        $gesehen = array();
        foreach ($ereignisse as $e) {
            if (($e['art'] === 'ausgeloest' || $e['art'] === 'erinnerung') && !isset($gesehen[$e['regel']['id']])) {
                $gesehen[$e['regel']['id']] = true;
                $zuletzt->execute(array($now, $e['regel']['id']));
            }
        }
        self::meldungszustaendeAufraeumen($pdo, $now);
        return array('ereignisse' => $ereignisse, 'abgebrochen' => $abgebrochen);
    }

    private static function verwaisteAufraeumen(PDO $pdo, int $now): void
    {

        $zuletzt = self::metaGet($pdo, self::META_VERWAIST);
        if ($zuletzt !== null && $now - (int)$zuletzt < self::AUFRAEUMEN_S) {
            return;
        }
        self::metaSet($pdo, self::META_VERWAIST, (string)$now);
        $pdo->exec('DELETE z FROM fm_alarm_zustand z LEFT JOIN fm_alarm_regel r ON r.id = z.regel_id '
            . 'WHERE r.id IS NULL OR r.aktiv = 0');
    }

    private static function meldungPasst(array $regel, array $m, array $geraeteNr): bool
    {
        return self::geraetPasst($regel, $m['msno'], $geraeteNr)
            && AlarmLogik::levelErfuellt($regel['operator'], $m['sev'], $regel['schwelle']);
    }

    public static function geraetPasst(array $regel, int $msno, array $geraeteNr = array(0)): bool
    {
        switch ($regel['geraet']) {
            case 'standort':
                return $msno === Events::MSNO_SERVER;
            case 'lb':
                return in_array($msno, $geraeteNr, true);
            case 'ms':
                return $msno === $regel['msno'];
        }
        return true;
    }

    public static function zustandsZiele(array $regel, string $siteId, int $now, ?bool $online,
        array $ms, array $metrik, array $chart, ?callable $cpuMittel = null,
        array $geraete = array(0 => array('online' => null, 'gateway' => false)), array $msOnline = array()): array
    {
        $ziele = array();
        if ($regel['quelle'] === 'verbindung') {
            $getrennt = ($online === null) ? null : !$online;
            if ($regel['geraet'] === 'standort' || $regel['geraet'] === 'alle') {
                $ziele['g:standort'] = array('msno' => null, 'erfuellt' => $getrennt, 'wert' => '');
            }
            if ($regel['geraet'] === 'lb') {
                foreach ($geraete as $n => $g) {
                    $o = array_key_exists('online', $g) && $g['online'] !== null ? $g['online'] : $online;
                    $ziele['g:' . $n] = array('msno' => $n, 'erfuellt' => ($o === null) ? null : !$o, 'wert' => '');
                }
            }
            $msListe = $regel['geraet'] === 'alle' ? array_keys($ms)
                : ($regel['geraet'] === 'ms' ? array($regel['msno']) : array());
            foreach ($msListe as $n) {
                if (!isset($ms[$n])) {
                    continue;
                }

                $o = array_key_exists($n, $msOnline) ? $msOnline[$n] : $online;
                $ziele['g:' . $n] = array('msno' => $n, 'erfuellt' => ($o === true) ? !$ms[$n] : null, 'wert' => '');
            }
            return $ziele;
        }

        $nummern = array();
        if ($regel['geraet'] === 'lb') {
            $nummern = array_keys($geraete);
        } elseif ($regel['geraet'] === 'ms') {
            $nummern = isset($ms[$regel['msno']]) ? array($regel['msno']) : array();
        } elseif ($regel['geraet'] === 'alle') {
            $nummern = array_merge(array_keys($geraete), array_keys($ms));
        }
        $key = $regel['quelle_key'];
        foreach ($nummern as $n) {
            $wert = null;
            $ts = 0;
            $einheit = '';
            $istGeraet = isset($geraete[$n]);
            if (strpos($key, 'k:') === 0) {
                $katalog = Systemmetriken::katalog($istGeraet, $istGeraet && !empty($geraete[$n]['gateway']));
                $k = substr($key, 2);
                if (!isset($katalog[$k])) {
                    continue;
                }
                $einheit = (string)$katalog[$k]['einheit'];
                $scope = $istGeraet ? 'lb' : 'ms';
                $gemessen = Systemmetriken::primaerAusLive($katalog[$k], isset($metrik[$scope][$n]) ? $metrik[$scope][$n] : array());
                if ($gemessen !== null) {
                    list($wert, $ts) = $gemessen;

                    if ($k === 'cpu' && !$istGeraet && $cpuMittel !== null) {
                        $wert = $cpuMittel($n);
                    }
                }
            } elseif (isset($chart[$n][$key])) {
                list($wert, $ts, $einheit) = $chart[$n][$key];
            }
            $bekannt = ($wert !== null && $ts >= $now - AlarmPruefung::STALE_S);
            $ziele['g:' . $n] = array(
                'msno' => $n,
                'erfuellt' => $bekannt ? AlarmLogik::wertErfuellt($regel['operator'], $wert, (float)$regel['schwelle']) : null,
                'wert' => $wert === null ? '' : self::zahl($wert) . ($einheit !== '' ? ' ' . $einheit : ''),
            );
        }
        return $ziele;
    }

    public static function zahl(float $v): string
    {
        $s = number_format($v, 2, '.', '');
        return rtrim(rtrim($s, '0'), '.');
    }

    private static function ereignis(PDO $pdo, array $regel, string $siteId, ?int $msno, string $ziel,
        string $art, string $wert, bool $stumm, int $now): array
    {
        return array('regel' => $regel, 'site_id' => $siteId, 'msno' => $msno, 'ziel' => $ziel,
            'art' => $art, 'wert' => $wert, 'stumm' => $stumm);
    }

    private static function zustaendeLesen(PDO $pdo, array $regelIds): array
    {
        $aus = array();
        foreach (array_chunk($regelIds, 500) as $teil) {
            $st = $pdo->prepare('SELECT * FROM fm_alarm_zustand WHERE regel_id IN ('
                . implode(',', array_fill(0, count($teil), '?')) . ')');
            $st->execute($teil);
            foreach ($st->fetchAll() as $r) {
                $aus[(int)$r['regel_id']][(string)$r['ziel']] = array(
                    'phase' => (string)$r['phase'], 'seit' => (int)$r['seit'],
                    'alarm_seit' => $r['alarm_seit'] === null ? null : (int)$r['alarm_seit'],
                    'gemeldet_at' => $r['gemeldet_at'] === null ? null : (int)$r['gemeldet_at'],
                    'wert' => (string)$r['wert'],
                );
            }
        }
        return $aus;
    }

    private static function schreiben(PDO $pdo, int $regelId, string $ziel, ?array $alt, ?array $neu, string $wert): void
    {
        if ($neu === null) {
            if ($alt !== null) {
                $pdo->prepare('DELETE FROM fm_alarm_zustand WHERE regel_id = ? AND ziel = ?')->execute(array($regelId, $ziel));
            }
            return;
        }
        $gleich = $alt !== null && $alt['phase'] === $neu['phase'] && $alt['seit'] === (int)$neu['seit']
            && $alt['alarm_seit'] === ($neu['alarm_seit'] === null ? null : (int)$neu['alarm_seit'])
            && $alt['gemeldet_at'] === ($neu['gemeldet_at'] === null ? null : (int)$neu['gemeldet_at'])
            && $alt['wert'] === mb_substr($wert, 0, 190, 'UTF-8');
        if ($gleich) {
            return;
        }
        $pdo->prepare('INSERT INTO fm_alarm_zustand (regel_id, ziel, phase, seit, alarm_seit, gemeldet_at, wert) '
            . 'VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE phase = VALUES(phase), seit = VALUES(seit), '
            . 'alarm_seit = VALUES(alarm_seit), gemeldet_at = VALUES(gemeldet_at), wert = VALUES(wert)')
            ->execute(array($regelId, $ziel, $neu['phase'], (int)$neu['seit'], $neu['alarm_seit'], $neu['gemeldet_at'],
                mb_substr($wert, 0, 190, 'UTF-8')));
    }

    private static function meldungszustaendeAufraeumen(PDO $pdo, int $now): void
    {
        $zuletzt = self::metaGet($pdo, self::META_AUFRAEUMEN);
        if ($zuletzt !== null && $now - (int)$zuletzt < self::AUFRAEUMEN_S) {
            return;
        }
        self::metaSet($pdo, self::META_AUFRAEUMEN, (string)$now);
        $st = $pdo->query("SELECT z.regel_id, z.ziel, r.site_id FROM fm_alarm_zustand z "
            . "JOIN fm_alarm_regel r ON r.id = z.regel_id WHERE z.ziel LIKE 'm:%'");
        $jeStandort = array();
        foreach ($st->fetchAll() as $r) {
            $jeStandort[(string)$r['site_id']][] = array((int)$r['regel_id'], (string)$r['ziel']);
        }
        $sel = $pdo->prepare('SELECT DISTINCT sev, src, msno, msg FROM fm_event WHERE site_id = ?');
        $del = $pdo->prepare('DELETE FROM fm_alarm_zustand WHERE regel_id = ? AND ziel = ?');
        foreach ($jeStandort as $siteId => $zeilen) {
            $sel->execute(array($siteId));
            $vorhanden = array();
            foreach ($sel->fetchAll() as $m) {
                $vorhanden[self::meldungsZiel((string)$m['sev'], (string)$m['src'], (int)$m['msno'], (string)$m['msg'])] = true;
            }
            foreach ($zeilen as $z) {
                if (!isset($vorhanden[$z[1]])) {
                    $del->execute($z);
                }
            }
        }
    }

    private static function metaGet(PDO $pdo, string $key): ?string
    {
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array($key));
        $row = $st->fetch();
        return $row ? (string)$row['v'] : null;
    }

    private static function metaSet(PDO $pdo, string $key, string $value): void
    {
        $pdo->prepare('INSERT INTO fm_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute(array($key, $value));
    }
}
