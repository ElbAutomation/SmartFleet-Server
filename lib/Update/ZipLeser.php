<?php
// ZIP lesen ohne Pflichtmodul (Spec 2026-09-28-server-updates, Abschnitt 9.1):
// ZipArchive, wenn vorhanden, sonst ein eigener Leser ueber das zentrale
// Verzeichnis - gespeichert (0) oder Deflate (8, ueber gzinflate aus zlib).
// Kein ZIP64, keine Verschluesselung: Das Paket ist ein paar MB gross und
// wird von zip im GitHub-Workflow gebaut.
declare(strict_types=1);

namespace FM\Update;

final class ZipLeser
{
    /** @var string */
    private $pfad;
    /** @var bool */
    private $eigen;
    /** @var array|null Name => [Methode, gepackt, ungepackt, Offset des lokalen Kopfs] */
    private $verzeichnis = null;

    public function __construct(string $pfad, bool $eigen = false)
    {
        $this->pfad = $pfad;
        $this->eigen = $eigen || !class_exists('ZipArchive');
    }

    public static function moeglich(): bool
    {
        return class_exists('ZipArchive') || function_exists('gzinflate');
    }

    public function namen(): array
    {
        if (!$this->eigen) {
            $z = new \ZipArchive();
            if (!is_file($this->pfad) || $z->open($this->pfad) !== true) {
                return array();
            }
            $out = array();
            for ($i = 0; $i < $z->numFiles; $i++) {
                $n = $z->getNameIndex($i);
                if (is_string($n)) {
                    $out[] = $n;
                }
            }
            $z->close();
            return $out;
        }
        return array_map('strval', array_keys($this->verzeichnis()));
    }

    public function lesen(string $name): ?string
    {
        if (!$this->eigen) {
            $z = new \ZipArchive();
            if (!is_file($this->pfad) || $z->open($this->pfad) !== true) {
                return null;
            }
            $d = $z->getFromName($name);
            $z->close();
            return ($d === false) ? null : $d;
        }
        $v = $this->verzeichnis();
        if (!isset($v[$name])) {
            return null;
        }
        list($methode, $gepackt, $laenge, $offset) = $v[$name];
        $h = @fopen($this->pfad, 'rb');
        if ($h === false) {
            return null;
        }
        fseek($h, $offset);
        $kopf = (string)fread($h, 30);
        if (strlen($kopf) !== 30 || substr($kopf, 0, 4) !== "PK\x03\x04") {
            fclose($h);
            return null;
        }
        $k = unpack('vnlen/velen', substr($kopf, 26, 4));
        fseek($h, $offset + 30 + $k['nlen'] + $k['elen']);
        $roh = $gepackt > 0 ? (string)fread($h, $gepackt) : '';
        fclose($h);
        if (strlen($roh) !== $gepackt) {
            return null;
        }
        if ($methode === 0) {
            $d = $roh;
        } elseif ($methode === 8 && function_exists('gzinflate')) {
            $d = ($gepackt === 0) ? '' : @gzinflate($roh);
            if ($d === false) {
                return null;
            }
        } else {
            return null;
        }
        return strlen($d) === $laenge ? $d : null;
    }

    private function verzeichnis(): array
    {
        if ($this->verzeichnis !== null) {
            return $this->verzeichnis;
        }
        $this->verzeichnis = array();
        $groesse = @filesize($this->pfad);
        if ($groesse === false || $groesse < 22) {
            return $this->verzeichnis;
        }
        $h = @fopen($this->pfad, 'rb');
        if ($h === false) {
            return $this->verzeichnis;
        }
        $n = min($groesse, 65557);
        fseek($h, $groesse - $n);
        $ende = (string)fread($h, $n);
        $pos = strrpos($ende, "PK\x05\x06");
        if ($pos === false || strlen($ende) - $pos < 22) {
            fclose($h);
            return $this->verzeichnis;
        }
        $e = unpack('vanzahl/Vcdgroesse/Vcdoffset', substr($ende, $pos + 10, 10));
        if ($e['cdoffset'] + $e['cdgroesse'] > $groesse) {
            fclose($h);
            return $this->verzeichnis;
        }
        fseek($h, $e['cdoffset']);
        $cd = $e['cdgroesse'] > 0 ? (string)fread($h, $e['cdgroesse']) : '';
        fclose($h);
        $p = 0;
        for ($i = 0; $i < $e['anzahl']; $i++) {
            if (strlen($cd) < $p + 46 || substr($cd, $p, 4) !== "PK\x01\x02") {
                break;
            }
            $f = unpack('vflags/vmethode/vzeit/vdatum/Vcrc/Vgepackt/Vlaenge/vnlen/velen/vklen/vdisk/vintern/Vextern/Voffset',
                        substr($cd, $p + 8, 38));
            $name = substr($cd, $p + 46, $f['nlen']);
            if (($f['flags'] & 1) === 0) {
                $this->verzeichnis[$name] = array($f['methode'], $f['gepackt'], $f['laenge'], $f['offset']);
            }
            $p += 46 + $f['nlen'] + $f['elen'] + $f['klen'];
        }
        return $this->verzeichnis;
    }
}
