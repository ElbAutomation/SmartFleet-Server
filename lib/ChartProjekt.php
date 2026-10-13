<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use XMLReader;

require_once __DIR__ . '/Chart.php';
require_once __DIR__ . '/XmlQuelle.php';

final class ChartProjekt
{

    public static function einheitAusAnzeige(string $roh): string
    {
        if (!mb_check_encoding($roh, 'UTF-8')) {
            return '';
        }
        $s = preg_replace('/<v[^>]*>/u', '', $roh);
        if ($s === null) {
            return '';
        }
        $g = Chart::einheitPruefen($s);
        return $g === null ? '' : $g;
    }

    private static function oeffnen(string $pfad): ?XMLReader
    {
        if (!is_file($pfad)) {
            return null;
        }
        $r = new XMLReader();
        if (!@$r->open(XmlQuelle::uri($pfad), null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE)) {
            return null;
        }
        return $r;
    }

    private static function weiter(XMLReader $r): bool
    {
        try {
            return @$r->read();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function stammdaten(string $pfad): ?array
    {
        $r = self::oeffnen($pfad);
        if ($r === null) {
            return null;
        }
        $meta = array('raeume' => array(), 'kategorien' => array(), 'miniserver' => array(), 'datum' => '');

        $prev = libxml_use_internal_errors(true);
        try {
        while (self::weiter($r)) {
            if ($r->nodeType !== XMLReader::ELEMENT || $r->name !== 'C') {
                continue;
            }
            $typ = $r->getAttribute('Type');
            $u   = $r->getAttribute('U');
            if ($typ === 'Place' && $u !== null) {
                $meta['raeume'][$u] = (string)$r->getAttribute('Title');
            } elseif ($typ === 'Category' && $u !== null) {
                $meta['kategorien'][$u] = (string)$r->getAttribute('Title');
            } elseif ($typ === 'LoxLIVE' && $u !== null) {
                $meta['miniserver'][$u] = array('serial' => strtoupper((string)$r->getAttribute('Serial')), 'title' => (string)$r->getAttribute('Title'));
            } elseif ($typ === 'Document') {
                $meta['datum'] = (string)$r->getAttribute('Date');
            }
        }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            $r->close();
        }
        return $meta;
    }

    public static function lesen(string $pfad, callable $sink, ?array $meta = null): ?array
    {
        if ($meta === null) {
            $meta = self::stammdaten($pfad);
        }
        if ($meta === null) {
            return null;
        }
        $r = self::oeffnen($pfad);
        if ($r === null) {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        $stack = array();
        try {
        while (self::weiter($r)) {
            $t = $r->nodeType;
            if ($t === XMLReader::ELEMENT) {
                $n = $r->name;
                if ($n === 'C') {
                    $u   = $r->getAttribute('U');
                    $typ = $r->getAttribute('Type');
                    $ms  = count($stack) > 0 ? $stack[count($stack) - 1]['ms'] : '';
                    if ($typ === 'LoxLIVE' && $u !== null) {
                        $ms = $u;
                    } elseif ($typ === 'Program') {

                        $ref = $r->getAttribute('Ref');
                        if ($ref !== null && isset($meta['miniserver'][$ref])) {
                            $ms = $ref;
                        }
                    }
                    $blk = null;
                    if ($u !== null && $typ !== null) {
                        $blk = array('u' => $u, 'typ' => $typ, 'title' => (string)$r->getAttribute('Title'),
                            'desc' => (string)$r->getAttribute('Desc'), 'pr' => '', 'cr' => '', 'visu' => false,
                            'unit' => '', 'ms' => $ms, 'co' => array());
                    }
                    if (!$r->isEmptyElement) {
                        $stack[] = array('block' => $blk, 'ms' => $ms);
                    } elseif ($blk !== null) {
                        $sink($blk);
                    }
                } elseif (($n === 'Co' || $n === 'IoData') && count($stack) > 0) {
                    $i = count($stack) - 1;
                    if ($stack[$i]['block'] !== null) {
                        if ($n === 'Co') {
                            $k = $r->getAttribute('K');
                            $cu = $r->getAttribute('U');
                            if ($k !== null && $cu !== null) {
                                $stack[$i]['block']['co'][] = array($k, $cu);
                            }
                        } else {
                            $stack[$i]['block']['visu'] = $r->getAttribute('Visu') === 'true';
                            $stack[$i]['block']['pr'] = (string)$r->getAttribute('Pr');
                            $stack[$i]['block']['cr'] = (string)$r->getAttribute('Cr');
                        }
                    }
                } elseif ($n === 'Display' && count($stack) > 0) {

                    $i = count($stack) - 1;
                    $unit = $r->getAttribute('Unit');
                    if ($stack[$i]['block'] !== null && $unit !== null && $stack[$i]['block']['unit'] === '') {
                        $stack[$i]['block']['unit'] = self::einheitAusAnzeige((string)$unit);
                    }
                }
            } elseif ($t === XMLReader::END_ELEMENT && $r->name === 'C') {
                $f = array_pop($stack);
                if ($f !== null && $f['block'] !== null) {
                    $sink($f['block']);
                }
            }
        }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            $r->close();
        }
        return $meta;
    }
}
