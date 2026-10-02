<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

final class Elementkatalog
{
    const ARTEN = array('baustein', 'unbekannt', 'ignorieren');

    const MAX_BYTES = 1048576;

    private static $basis = '';

    private static $daten = null;

    private static $quellen = array();

    private static $ausgangsCache = array();

    private static $artCache = array();

    private static $standCache = null;

    public static function setzeVerzeichnisse(string $basis, ?string $daten): void
    {
        self::$basis = $basis;
        self::$daten = $daten;
        self::zuruecksetzen();
    }

    public static function konfiguriere(array $cfg): void
    {
        if (!isset($cfg['data_dir']) || !is_string($cfg['data_dir']) || $cfg['data_dir'] === '') {
            return;
        }
        $d = rtrim($cfg['data_dir'], '/') . '/elemente';
        if ($d !== self::$daten) {
            self::$daten = $d;
            self::zuruecksetzen();
        }
    }

    public static function zuruecksetzen(): void
    {
        self::$quellen = array();
        self::$ausgangsCache = array();
        self::$artCache = array();
        self::$standCache = null;
    }

    private static function basis(): string
    {
        return self::$basis !== '' ? self::$basis : __DIR__ . '/elemente';
    }

    private static function quelle(string $q): ?array
    {
        if (array_key_exists($q, self::$quellen)) {
            return self::$quellen[$q];
        }
        if ($q === 'elements') {

            $pfad = self::basis() . '/elements.json';
            return self::$quellen[$q] = self::leseDatei($pfad);
        }
        if (self::$daten === null) {
            return self::$quellen[$q] = null;
        }
        return self::$quellen[$q] = self::leseDatei(self::$daten . '/elements_' . $q . '.json', self::MAX_BYTES);
    }

    private static function leseDatei(string $pfad, ?int $maxBytes = null): ?array
    {
        if ($maxBytes !== null) {

            $j = @file_get_contents($pfad, false, null, 0, $maxBytes + 1);
            if (is_string($j) && strlen($j) > $maxBytes) {
                error_log('FM Elementkatalog: ' . basename($pfad) . ' ueber ' . $maxBytes . ' Byte - ignoriert');
                return null;
            }
        } else {
            $j = @file_get_contents($pfad);
        }
        if ($j === false || $j === '') {
            return null;
        }
        $a = json_decode($j, true);
        if (!is_array($a) || count($a) < 1) {
            return null;
        }
        $norm = array();
        foreach ($a as $typ => $e) {
            $typ = (string)$typ;
            if ($typ === '' || !is_array($e) || !isset($e['art']) || !is_string($e['art']) || !in_array($e['art'], self::ARTEN, true)) {
                continue;
            }
            $n = array('art' => $e['art'], 'name' => self::sprachen(isset($e['name']) ? $e['name'] : null), 'ausgaenge' => array());
            if (isset($e['gemessen_am']) && is_string($e['gemessen_am'])) {
                $n['gemessen_am'] = $e['gemessen_am'];
            }
            if (isset($e['ausgaenge']) && is_array($e['ausgaenge'])) {
                foreach ($e['ausgaenge'] as $o) {
                    if (!is_array($o) || !isset($o['live']) || !is_string($o['live']) || $o['live'] === '') {
                        continue;
                    }
                    $aus = array('live' => $o['live']);
                    if (isset($o['config']) && is_string($o['config']) && $o['config'] !== '' && $o['config'] !== $o['live']) {
                        $aus['config'] = $o['config'];
                    }
                    $aus['text'] = self::sprachen(isset($o['text']) ? $o['text'] : null);
                    $n['ausgaenge'][] = $aus;
                }
            }
            $norm[strtoupper($typ)] = $n;
        }
        return count($norm) > 0 ? $norm : null;
    }

    private static function sprachen($m): array
    {
        $r = array();
        if (is_array($m)) {
            foreach (array('de', 'en') as $s) {
                if (isset($m[$s]) && is_string($m[$s]) && $m[$s] !== '') {
                    $r[$s] = $m[$s];
                }
            }
        }
        return $r;
    }

    private static function wirksam(string $typ): ?array
    {
        $k = strtoupper($typ);
        if (array_key_exists($k, self::$artCache)) {
            return self::$artCache[$k];
        }
        $e = self::quelle('elements');
        $c = self::quelle('custom');
        $i = self::quelle('import');
        $r = null;
        if ($e !== null && isset($e[$k]) && $e[$k]['art'] !== 'unbekannt') {
            $r = array('art' => $e[$k]['art'], 'q' => 'elements');
        } elseif ($c !== null && isset($c[$k])) {
            $r = array('art' => $c[$k]['art'], 'q' => 'custom');
        } elseif ($i !== null && isset($i[$k])) {

            $r = array('art' => $i[$k]['art'] === 'ignorieren' ? 'ignorieren' : 'unbekannt', 'q' => 'import');
        } elseif ($e !== null && isset($e[$k])) {
            $r = array('art' => 'unbekannt', 'q' => 'elements');
        }
        return self::$artCache[$k] = $r;
    }

    public static function art(string $typ): ?string
    {
        $w = self::wirksam($typ);
        return $w === null ? null : $w['art'];
    }

    public static function analysiert(string $typ): bool
    {
        $a = self::art($typ);
        return $a === 'baustein' || $a === 'ignorieren';
    }

    public static function name(string $typ, string $sprache): ?string
    {
        $k = strtoupper($typ);
        $s = $sprache === 'de' ? 'de' : 'en';
        foreach (array($s, 'en') as $sp) {
            foreach (array('elements', 'custom', 'import') as $q) {
                $t = self::quelle($q);
                if ($t !== null && isset($t[$k]['name'][$sp])) {
                    return self::saeubern($t[$k]['name'][$sp]);
                }
            }
        }
        return null;
    }

    private static function saeubern(string $s): string
    {
        $s = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
        $s = str_replace(array('\n', '\r', '\t'), ' ', $s);
        $s = (string)preg_replace('/ {2,}/', ' ', $s);
        return trim($s);
    }

    private static function vorbereitet(string $typ): array
    {
        $k = strtoupper($typ);
        if (isset(self::$ausgangsCache[$k])) {
            return self::$ausgangsCache[$k];
        }
        $aus = array();
        $w = self::wirksam($k);
        if ($w !== null && $w['art'] === 'baustein') {
            $t = self::quelle($w['q']);
            foreach ($t[$k]['ausgaenge'] as $o) {
                $o['live_re'] = strpos($o['live'], '%d') !== false ? self::vorlage($o['live']) : null;
                $o['config_re'] = isset($o['config']) && strpos($o['config'], '%d') !== false ? self::vorlage($o['config']) : null;
                $aus[] = $o;
            }
        }
        return self::$ausgangsCache[$k] = $aus;
    }

    public static function ausgaenge(string $typ): array
    {
        $r = array();
        foreach (self::vorbereitet($typ) as $o) {
            unset($o['live_re'], $o['config_re']);
            $r[] = $o;
        }
        return $r;
    }

    private static function einsetzen(string $vorlage, array $zahlen): string
    {
        $i = 0;
        return preg_replace_callback('/%d/', function () use ($zahlen, &$i) {
            return isset($zahlen[$i]) ? $zahlen[$i++] : '';
        }, $vorlage);
    }

    private static function vorlage(string $name): string
    {
        $teile = preg_split('/(%d)/', $name, -1, PREG_SPLIT_DELIM_CAPTURE);
        $re = '';
        foreach ($teile as $t) {
            $re .= $t === '%d' ? '([0-9]+)' : preg_quote($t, '/');
        }
        return '/\A' . $re . '\z/u';
    }

    public static function liveName(string $typ, string $k): ?string
    {
        $aus = self::vorbereitet($typ);
        foreach ($aus as $o) {
            if ($o['live_re'] === null && ($o['live'] === $k || (isset($o['config']) && $o['config'] === $k && $o['config_re'] === null))) {
                return $o['live'];
            }
        }
        foreach ($aus as $o) {
            if ($o['live_re'] !== null && preg_match($o['live_re'], $k) === 1) {
                return $k;
            }
            if ($o['config_re'] !== null && preg_match($o['config_re'], $k, $m) === 1) {
                array_shift($m);
                return $o['live_re'] !== null ? self::einsetzen($o['live'], $m) : $o['live'];
            }
        }
        return null;
    }

    public static function text(string $typ, string $live, string $sprache): ?string
    {
        $s = $sprache === 'de' ? 'de' : 'en';
        $reihe = array($s, 'en', 'de');
        $aus = self::vorbereitet($typ);
        foreach ($aus as $o) {
            if ($o['live_re'] === null && $o['live'] === $live) {
                return self::waehleText($o['text'], $reihe, array());
            }
        }
        foreach ($aus as $o) {
            if ($o['live_re'] !== null && preg_match($o['live_re'], $live, $m) === 1) {
                array_shift($m);
                return self::waehleText($o['text'], $reihe, $m);
            }
        }
        return null;
    }

    private static function waehleText(array $text, array $reihe, array $zahlen): ?string
    {
        foreach ($reihe as $sp) {
            if (isset($text[$sp])) {
                $t = count($zahlen) > 0 ? self::einsetzen($text[$sp], $zahlen) : $text[$sp];
                return self::saeubern($t);
            }
        }
        return null;
    }

    public static function paket(): array
    {
        $e = self::quelle('elements');
        return $e === null ? array() : $e;
    }

    public static function paketArt(string $typ): ?string
    {
        $e = self::quelle('elements');
        $k = strtoupper($typ);
        return $e !== null && isset($e[$k]) ? $e[$k]['art'] : null;
    }

    public static function stand(): string
    {
        if (self::$standCache === null) {
            $j = json_encode(array(self::quelle('elements'), self::quelle('import'), self::quelle('custom')));
            self::$standCache = substr(hash('sha256', $j === false ? '' : $j), 0, 16);
        }
        return self::$standCache;
    }
}
