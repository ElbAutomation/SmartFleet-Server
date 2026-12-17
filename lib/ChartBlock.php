<?php
declare(strict_types=1);

namespace FM;

use PDO;

/**
 * Chartwerte abgeschlossener Tage als Block je Reihe, Stufe und Tag
 * (fm_chart_block, Migration 079; Serveroptimierung Stufe 4).
 *
 * Kodierung je Slot (288 bei 5 Minuten, 24 bei einer Stunde):
 *   0x00                         kein Wert
 *   0x01 + f64                   ein Wert (n = 1, vsum = vmax)
 *   0x02 + f64 vsum + f64 vmax + u32 n
 * Die Werte bleiben volle Doubles - verdichtet wird nichts, nur anders
 * abgelegt. Mit zlib gepackt (format 2), sonst roh (format 1).
 *
 * Heiss bleiben der laufende und der letzte Tag als Zeilen in fm_chart_data:
 * Eingang, Verdichtung und die Anzeige der letzten Stunden laufen dort wie
 * bisher. archivieren() packt aeltere Tage; ein spaeter Wert fuer einen schon
 * gepackten Tag landet zuerst wieder als Zeile und wird beim naechsten Lauf in
 * den Block eingerechnet (Summe, Maximum, Anzahl - wie ON DUPLICATE KEY).
 */
final class ChartBlock
{
    /**
     * Fehlt fm_chart_block noch (Code schon da, Migration 079 laeuft erst beim
     * naechsten Oeffnen der Einstellungen), ist das kein Fehler: dann gibt es
     * eben noch keine Bloecke - Anzeige und Hintergrundarbeit laufen weiter
     * wie vorher, nur aus den Zeilen. Befund auf testapp 2026-10-26.
     */
    private static function tabelleFehlt(\PDOException $e): bool
    {
        return (string)$e->getCode() === '42S02';
    }

    const FORMAT_ROH = 1;
    const FORMAT_GZ  = 2;
    const TAG = 86400;

    /** @param array<int,array{0:float,1:float,2:int}> $slots Slot => [vsum, vmax, n] */
    public static function kodieren(array $slots, int $step): array
    {
        $anzahl = intdiv(self::TAG, $step);
        $roh = '';
        for ($s = 0; $s < $anzahl; $s++) {
            if (!isset($slots[$s])) {
                $roh .= "\x00";
                continue;
            }
            list($vsum, $vmax, $n) = $slots[$s];
            if ($n === 1 && $vsum === $vmax) {
                $roh .= "\x01" . pack('e', $vsum);
            } else {
                $roh .= "\x02" . pack('eeV', $vsum, $vmax, $n);
            }
        }
        if (function_exists('gzcompress')) {
            $gz = gzcompress($roh, 6);
            if ($gz !== false) {
                return array(self::FORMAT_GZ, $gz);
            }
        }
        return array(self::FORMAT_ROH, $roh);
    }

    /** @return array<int,array{0:float,1:float,2:int}> Slot => [vsum, vmax, n] */
    public static function dekodieren(int $format, string $daten, int $step): array
    {
        if ($format === self::FORMAT_GZ) {
            if (!function_exists('gzuncompress')) {
                throw new \RuntimeException('Chartblock gepackt, zlib fehlt');
            }
            $daten = gzuncompress($daten);
            if ($daten === false) {
                throw new \RuntimeException('Chartblock nicht lesbar');
            }
        } elseif ($format !== self::FORMAT_ROH) {
            throw new \RuntimeException('Chartblock in unbekanntem Format ' . $format);
        }
        $anzahl = intdiv(self::TAG, $step);
        $slots = array();
        $pos = 0;
        $len = strlen($daten);
        for ($s = 0; $s < $anzahl && $pos < $len; $s++) {
            $art = ord($daten[$pos]);
            $pos++;
            if ($art === 1) {
                $v = unpack('e', $daten, $pos)[1];
                $slots[$s] = array($v, $v, 1);
                $pos += 8;
            } elseif ($art === 2) {
                $u = unpack('evsum/evmax/Vn', $daten, $pos);
                $slots[$s] = array($u['vsum'], $u['vmax'], $u['n']);
                $pos += 20;
            }
        }
        return $slots;
    }

    /**
     * Packt Tage vor gestern (UTC) in Bloecke, aelteste zuerst, bis $deadline.
     * 5-Minuten-Zeilen erst, wenn sie verdichtet sind (sonst fehlten sie in der
     * Stunde). Eine Reihe und ein Tag je Transaktion.
     *
     * @return array{bloecke:int, zeilen:int, done:bool}
     */
    public static function archivieren(PDO $pdo, int $now, float $deadline): array
    {
        try {
            $pdo->query('SELECT 1 FROM fm_chart_block LIMIT 1')->fetchAll();
        } catch (\PDOException $e) {
            if (self::tabelleFehlt($e)) {
                return array('bloecke' => 0, 'zeilen' => 0, 'done' => true);
            }
            throw $e;
        }
        $grenze = $now - ($now % self::TAG) - self::TAG;
        $bloecke = 0;
        $zeilen = 0;
        $aelteste = $pdo->prepare('SELECT site_id, msno, skey, bucket FROM fm_chart_data '
            . 'WHERE step = ? AND verdichtet = ? AND bucket < ? ORDER BY bucket ASC LIMIT 1');
        $lies = $pdo->prepare('SELECT bucket, vsum, vmax, n FROM fm_chart_data WHERE site_id = ? AND msno = ? AND skey = ? '
            . 'AND step = ? AND verdichtet = ? AND bucket >= ? AND bucket < ? FOR UPDATE');
        $block = $pdo->prepare('SELECT format, daten FROM fm_chart_block WHERE site_id = ? AND msno = ? AND skey = ? AND step = ? AND tag = ? FOR UPDATE');
        $schreib = $pdo->prepare('INSERT INTO fm_chart_block (site_id, msno, skey, step, tag, format, daten) VALUES (?,?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE format = VALUES(format), daten = VALUES(daten)');
        $loesch = $pdo->prepare('DELETE FROM fm_chart_data WHERE site_id = ? AND msno = ? AND skey = ? '
            . 'AND step = ? AND verdichtet = ? AND bucket >= ? AND bucket < ?');
        // 5-Minuten-Zeilen sind nach der Verdichtung markiert, Stundenzeilen nie.
        $stufen = array(Chart::STEP_DETAIL => 1, Chart::STEP_STUNDE => 0);
        $offen = true;
        while ($offen && microtime(true) < $deadline) {
            $offen = false;
            foreach ($stufen as $step => $markiert) {
                if (microtime(true) >= $deadline) {
                    return array('bloecke' => $bloecke, 'zeilen' => $zeilen, 'done' => false);
                }
                $aelteste->execute(array($step, $markiert, $grenze));
                $r = $aelteste->fetch(PDO::FETCH_ASSOC);
                $aelteste->closeCursor();
                if (!$r) {
                    continue;
                }
                $offen = true;
                $tag = (int)$r['bucket'] - ((int)$r['bucket'] % self::TAG);
                $k = array((string)$r['site_id'], (int)$r['msno'], (string)$r['skey'], $step);
                $pdo->beginTransaction();
                try {
                    $lies->execute(array_merge($k, array($markiert, $tag, $tag + self::TAG)));
                    $neu = $lies->fetchAll(PDO::FETCH_ASSOC);
                    $block->execute(array_merge($k, array($tag)));
                    $b = $block->fetch(PDO::FETCH_ASSOC);
                    $block->closeCursor();
                    $slots = $b ? self::dekodieren((int)$b['format'], (string)$b['daten'], $step) : array();
                    foreach ($neu as $z) {
                        $s = intdiv((int)$z['bucket'] - $tag, $step);
                        $alt = isset($slots[$s]) ? $slots[$s] : null;
                        $slots[$s] = $alt === null
                            ? array((float)$z['vsum'], (float)$z['vmax'], (int)$z['n'])
                            : array($alt[0] + (float)$z['vsum'], max($alt[1], (float)$z['vmax']), $alt[2] + (int)$z['n']);
                    }
                    list($format, $daten) = self::kodieren($slots, $step);
                    $schreib->execute(array_merge($k, array($tag, $format, $daten)));
                    $loesch->execute(array_merge($k, array($markiert, $tag, $tag + self::TAG)));
                    $zeilen += $loesch->rowCount();
                    $pdo->commit();
                    $bloecke++;
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
            }
        }
        return array('bloecke' => $bloecke, 'zeilen' => $zeilen, 'done' => !$offen);
    }

    /**
     * Punkte aus Bloecken fuer mehrere Reihen eines Miniservers im Fenster
     * [$von, $bis]. @param string[] $skeys
     * @return array<string,array<int,array{0:float,1:float,2:int}>> skey => bucket => [vsum, vmax, n]
     */
    public static function lesen(PDO $pdo, string $siteId, int $msno, array $skeys, int $step, int $von, int $bis): array
    {
        $aus = array();
        self::jede($pdo, $siteId, $msno, $skeys, $step, $von, $bis, function (string $skey, array $tag) use (&$aus) {
            $aus[$skey] = isset($aus[$skey]) ? $aus[$skey] + $tag : $tag;
        });
        return $aus;
    }

    /**
     * Ruft $fn(skey, bucket => [vsum, vmax, n]) je Block im Fenster auf,
     * aelteste zuerst. So liegt nie mehr als ein Tag ausgepackt im Speicher.
     *
     * @param string[] $skeys
     */
    public static function jede(
        PDO $pdo, string $siteId, int $msno, array $skeys, int $step, int $von, int $bis, callable $fn
    ): void {
        if (count($skeys) === 0) {
            return;
        }
        try {
            // prepare mit im try: ohne Emulation meldet schon prepare() die fehlende Tabelle.
            $st = $pdo->prepare('SELECT skey, tag, format, daten FROM fm_chart_block WHERE site_id = ? AND msno = ? AND step = ? '
                . 'AND tag >= ? AND tag <= ? AND skey IN (' . implode(',', array_fill(0, count($skeys), '?')) . ') ORDER BY tag ASC');
            $st->execute(array_merge(array($siteId, $msno, $step, $von - ($von % self::TAG), $bis), array_values($skeys)));
        } catch (\PDOException $e) {
            if (self::tabelleFehlt($e)) {
                return;
            }
            throw $e;
        }
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $tag = (int)$b['tag'];
            $p = array();
            foreach (self::dekodieren((int)$b['format'], (string)$b['daten'], $step) as $s => $v) {
                $t = $tag + $s * $step;
                if ($t >= $von && $t <= $bis) {
                    $p[$t] = $v;
                }
            }
            if (count($p) > 0) {
                $fn((string)$b['skey'], $p);
            }
        }
    }

    /** Aeltester Eimer einer Reihe, null ohne Bloecke. */
    public static function aeltester(PDO $pdo, string $siteId, int $msno, string $skey, int $step): ?int
    {
        return self::rand($pdo, $siteId, $msno, $skey, $step, PHP_INT_MAX, true);
    }

    /** Neuester Eimer einer Reihe bis $bis, null ohne Bloecke. */
    public static function neuester(PDO $pdo, string $siteId, int $msno, string $skey, int $step, int $bis): ?int
    {
        return self::rand($pdo, $siteId, $msno, $skey, $step, $bis, false);
    }

    private static function rand(PDO $pdo, string $siteId, int $msno, string $skey, int $step, int $bis, bool $anfang): ?int
    {
        try {
            $st = $pdo->prepare('SELECT tag, format, daten FROM fm_chart_block WHERE site_id = ? AND msno = ? AND skey = ? AND step = ? '
                . 'AND tag <= ? ORDER BY tag ' . ($anfang ? 'ASC' : 'DESC') . ' LIMIT 1');
            $st->execute(array($siteId, $msno, $skey, $step, $bis));
            $b = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            if (self::tabelleFehlt($e)) {
                return null;
            }
            throw $e;
        }
        if ($b === false) {
            return null;
        }
        $slots = array_keys(self::dekodieren((int)$b['format'], (string)$b['daten'], $step));
        return count($slots) === 0 ? null : (int)$b['tag'] + ($anfang ? min($slots) : max($slots)) * $step;
    }

    /** Bloecke, die ganz vor $grenze liegen, loeschen. @return int geloeschte Bloecke */
    public static function prune(PDO $pdo, string $siteId, int $step, int $grenze, int $limit): int
    {
        try {
            $st = $pdo->prepare('DELETE FROM fm_chart_block WHERE site_id = ? AND step = ? AND tag <= ? LIMIT ' . (int)$limit);
            $st->execute(array($siteId, $step, $grenze - self::TAG));
        } catch (\PDOException $e) {
            if (self::tabelleFehlt($e)) {
                return 0;
            }
            throw $e;
        }
        return $st->rowCount();
    }
}
