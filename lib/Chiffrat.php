<?php
// Dateiformat SFX1 fuer verschluesselt abgelegte Projektdateien (Spec
// 2026-10-20-projektdatei-verschluesselung-design.md, Abschnitt 5).
//
//   Kopf (25 Byte):  "SFX1" | 0x01 | Datei-ID (16) | Segmentgroesse (uint32 BE)
//   je Segment:      Laenge (uint32 BE, Chiffretext inkl. Tag) | Nonce (24) | Chiffretext + Tag (16)
//
// XChaCha20-Poly1305 aus sodium (Pflichtmodul), zufaellige Nonce je
// Segment. Zusatzdaten je Segment: Kopf | Segmentnummer | Ende-Flag - so
// fallen Vertauschen, Weglassen und Abschneiden auf, und ein Segment
// laesst sich nicht in eine andere Datei verpflanzen. Ein Segment ist
// genau ein Upload-Stueck: Klartext liegt nie auf der Platte, auch nicht
// in der Zwischendatei eines laufenden Uploads.
//
// ChiffratStrom ist der Stream-Wrapper "fmenc://", ueber den libxml
// (simplexml, XMLReader), fopen, hash_file und is_file die Datei lesen,
// ohne dass die Parser etwas davon wissen. Der Schluessel steht in einer
// Registry im Prozess, nie in der URI - eine URI landet sonst schnell in
// einer Fehlermeldung.
declare(strict_types=1);

namespace FM;

use RuntimeException;

final class Chiffrat
{
    const MAGIC    = "SFX1\x01";
    const KOPF     = 25;
    const NONCE    = 24;
    const TAG      = 16;
    /** Overhead je Segment: Laengenfeld, Nonce, Tag. */
    const SEGMENT  = 44;
    const SCHLUESSEL = 32;
    /** Lesepuffer beim Kopieren/Verschluesseln einer Klartextdatei. */
    const STUECK   = 1048576;

    public static function neuerSchluessel(): string
    {
        return random_bytes(self::SCHLUESSEL);
    }

    public static function kopf(int $segmentGroesse = self::STUECK): string
    {
        return self::MAGIC . random_bytes(16) . pack('N', $segmentGroesse);
    }

    public static function segment(string $k, string $kopf, int $nr, bool $ende, string $klar): string
    {
        $n = random_bytes(self::NONCE);
        $c = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($klar, self::ad($kopf, $nr, $ende), $n, $k);
        return pack('N', strlen($c)) . $n . $c;
    }

    private static function ad(string $kopf, int $nr, bool $ende): string
    {
        return $kopf . pack('N', $nr) . ($ende ? "\x01" : "\x00");
    }

    /** Klartextgroesse einer Zwischendatei mit $segmente geschriebenen Segmenten (0 = noch kein Kopf). */
    public static function klartextBisher(int $dateigroesse, int $segmente): int
    {
        if ($dateigroesse <= 0) {
            return 0;
        }
        return $dateigroesse - self::KOPF - $segmente * self::SEGMENT;
    }

    /** Beginnt die Datei mit dem SFX1-Kopf? Altbestand (Klartext-.Loxone) nicht. */
    public static function ist(string $pfad): bool
    {
        $fh = @fopen($pfad, 'rb');
        if ($fh === false) {
            return false;
        }
        $m = fread($fh, strlen(self::MAGIC));
        fclose($fh);
        return $m === self::MAGIC;
    }

    /**
     * Klartext-Segmente der Reihe nach. Wirft RuntimeException bei falschem
     * Schluessel, manipuliertem Segment, falscher Reihenfolge, fehlendem
     * Ende oder Daten hinter dem Ende - nie wird ein ungeprueftes Byte
     * herausgegeben.
     *
     * @return \Generator<int,string>
     */
    public static function segmente(string $pfad, string $k): \Generator
    {
        $fh = @fopen($pfad, 'rb');
        if ($fh === false) {
            throw new RuntimeException('chiffrat: nicht lesbar');
        }
        try {
            $kopf = self::genau($fh, self::KOPF);
            if (substr($kopf, 0, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new RuntimeException('chiffrat: kein SFX1-Kopf');
            }
            $max = unpack('N', substr($kopf, 21, 4))[1] + self::TAG;
            $nr = 0;
            while (true) {
                $l = fread($fh, 4);
                if ($l === '' || $l === false) {
                    throw new RuntimeException('chiffrat: Ende fehlt');
                }
                if (strlen($l) !== 4) {
                    throw new RuntimeException('chiffrat: abgeschnitten');
                }
                $len = unpack('N', $l)[1];
                if ($len < self::TAG || $len > $max) {
                    throw new RuntimeException('chiffrat: Segmentlaenge');
                }
                $n = self::genau($fh, self::NONCE);
                $c = self::genau($fh, $len);
                $p = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($c, self::ad($kopf, $nr, false), $n, $k);
                $ende = false;
                if ($p === false) {
                    $p = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($c, self::ad($kopf, $nr, true), $n, $k);
                    if ($p === false) {
                        throw new RuntimeException('chiffrat: Pruefung fehlgeschlagen');
                    }
                    $ende = true;
                }
                $nr++;
                if ($ende) {
                    if (fread($fh, 1) !== '') {
                        throw new RuntimeException('chiffrat: Daten hinter dem Ende');
                    }
                    yield $p;
                    return;
                }
                yield $p;
            }
        } finally {
            fclose($fh);
        }
    }

    /** @param resource $fh */
    private static function genau($fh, int $n): string
    {
        $s = '';
        while (strlen($s) < $n) {
            $t = fread($fh, $n - strlen($s));
            if ($t === false || $t === '') {
                throw new RuntimeException('chiffrat: abgeschnitten');
            }
            $s .= $t;
        }
        return $s;
    }

    /** Prueft das erste Segment - schnelle Antwort auf "passt dieser Schluessel?" vor einer Auslieferung. */
    public static function schluesselPasst(string $pfad, string $k): bool
    {
        if (strlen($k) !== self::SCHLUESSEL) {
            return false;
        }
        try {
            foreach (self::segmente($pfad, $k) as $p) {
                return true;
            }
        } catch (RuntimeException $e) {
            return false;
        }
        return false;
    }

    /** sha256 des Klartexts, oder null wenn die Datei sich nicht vollstaendig pruefen laesst. */
    public static function sha256(string $pfad, string $k): ?string
    {
        $h = hash_init('sha256');
        try {
            foreach (self::segmente($pfad, $k) as $p) {
                hash_update($h, $p);
            }
        } catch (RuntimeException $e) {
            return null;
        }
        return hash_final($h);
    }

    /** Klartextgroesse ueber die Laengenfelder, ohne zu entschluesseln; -1 bei kaputter Struktur. */
    public static function klartextGroesse(string $pfad): int
    {
        $fh = @fopen($pfad, 'rb');
        if ($fh === false) {
            return -1;
        }
        $g = 0;
        try {
            if (fread($fh, self::KOPF) === false) {
                return -1;
            }
            while (($l = fread($fh, 4)) !== '' && $l !== false) {
                if (strlen($l) !== 4) {
                    return -1;
                }
                $len = unpack('N', $l)[1];
                if ($len < self::TAG || fseek($fh, self::NONCE + $len, SEEK_CUR) !== 0) {
                    return -1;
                }
                $g += $len - self::TAG;
            }
        } finally {
            fclose($fh);
        }
        return $g;
    }

    /**
     * Verschluesselt eine Klartextdatei nach $ziel (Altbestand -> Kopie als
     * eigene Projektdatei). Liest immer ein Stueck voraus, damit das letzte
     * Segment sein Ende-Flag bekommt.
     */
    public static function ausKlartext(string $quelle, string $ziel, string $k): bool
    {
        $in = @fopen($quelle, 'rb');
        if ($in === false) {
            return false;
        }
        $out = @fopen($ziel, 'wb');
        if ($out === false) {
            fclose($in);
            return false;
        }
        $kopf = self::kopf();
        $ok = fwrite($out, $kopf) === self::KOPF;
        $nr = 0;
        $akt = self::lies($in);
        while ($ok && $akt !== '') {
            $naechstes = self::lies($in);
            $s = self::segment($k, $kopf, $nr++, $naechstes === '', $akt);
            $ok = fwrite($out, $s) === strlen($s);
            $akt = $naechstes;
        }
        fclose($in);
        fclose($out);
        if (!$ok || $nr === 0) {
            @unlink($ziel);
            return false;
        }
        return true;
    }

    /** @param resource $fh */
    private static function lies($fh): string
    {
        $s = '';
        while (strlen($s) < self::STUECK && !feof($fh)) {
            $t = fread($fh, self::STUECK - strlen($s));
            if ($t === false || $t === '') {
                break;
            }
            $s .= $t;
        }
        return $s;
    }

    /**
     * Gibt den Klartext aus (Download). Liefert false, wenn die Pruefung
     * mittendrin scheitert - der Aufrufer hat dann schon Kopfzeilen
     * gesendet, deshalb vorher schluesselPasst() aufrufen; ein Fehler
     * danach ist eine manipulierte Datei, und die Ausgabe bricht ab, bevor
     * das betroffene Segment herausgeht.
     */
    public static function ausgeben(string $pfad, string $k): bool
    {
        try {
            foreach (self::segmente($pfad, $k) as $p) {
                echo $p;
                if (function_exists('flush')) {
                    flush();
                }
            }
        } catch (RuntimeException $e) {
            return false;
        }
        return true;
    }
}

/**
 * Stream-Wrapper "fmenc://<id>" fuer lesenden Zugriff auf ein Chiffrat.
 * Registrierung ueber ChiffratStrom::uri(); entfernen() nach Gebrauch.
 */
final class ChiffratStrom
{
    const SCHEMA = 'fmenc';

    /** @var array<string, array{0:string,1:string}> id => [pfad, schluessel] */
    private static $reg = array();

    /** @var resource|null */
    public $context;
    /** @var \Generator|null */
    private $gen = null;
    private $buf = '';
    private $pos = 0;
    private $fertig = false;
    private $id = '';

    public static function uri(string $pfad, string $k): string
    {
        if (!in_array(self::SCHEMA, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEMA, self::class);
        }
        // Dieselbe Datei mit demselben Schluessel bekommt dieselbe URI - die
        // Leser fragen den Lesepfad oft mehrfach je Anfrage ab.
        foreach (self::$reg as $id => $e) {
            if ($e[0] === $pfad && hash_equals($e[1], $k)) {
                return self::SCHEMA . '://' . $id;
            }
        }
        $id = bin2hex(random_bytes(8));
        self::$reg[$id] = array($pfad, $k);
        return self::SCHEMA . '://' . $id;
    }

    public static function entfernen(string $uri): void
    {
        $id = substr($uri, strlen(self::SCHEMA) + 3);
        unset(self::$reg[$id]);
    }

    public static function ist(string $pfad): bool
    {
        return strncmp($pfad, self::SCHEMA . '://', strlen(self::SCHEMA) + 3) === 0;
    }

    private static function eintrag(string $uri): ?array
    {
        $id = substr($uri, strlen(self::SCHEMA) + 3);
        return isset(self::$reg[$id]) ? self::$reg[$id] : null;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        if (strpos($mode, 'r') === false || strpos($mode, '+') !== false) {
            return false;
        }
        $e = self::eintrag($path);
        if ($e === null || !is_file($e[0])) {
            return false;
        }
        $this->id = $path;
        $this->neu($e);
        return true;
    }

    private function neu(array $e): void
    {
        $this->gen = Chiffrat::segmente($e[0], $e[1]);
        $this->buf = '';
        $this->pos = 0;
        $this->fertig = false;
    }

    /** @return string|false */
    public function stream_read(int $n)
    {
        while (strlen($this->buf) < $n && !$this->fertig) {
            try {
                if ($this->gen->valid()) {
                    $this->buf .= $this->gen->current();
                    $this->gen->next();
                } else {
                    $this->fertig = true;
                }
            } catch (RuntimeException $e) {
                // Kein Teil eines ungeprueften Segments geht heraus; der Leser
                // sieht ein vorzeitiges Ende wie bei einer abgeschnittenen Datei.
                $this->fertig = true;
                $this->buf = '';
                return false;
            }
        }
        $r = (string)substr($this->buf, 0, $n);
        $this->buf = (string)substr($this->buf, strlen($r));
        $this->pos += strlen($r);
        return $r;
    }

    public function stream_eof(): bool
    {
        return $this->fertig && $this->buf === '';
    }

    public function stream_tell(): int
    {
        return $this->pos;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        if ($whence === SEEK_SET && $offset === $this->pos) {
            return true;
        }
        if ($whence === SEEK_SET && $offset === 0) {
            $e = self::eintrag($this->id);
            if ($e === null) {
                return false;
            }
            $this->neu($e);
            return true;
        }
        return false;
    }

    public function stream_close(): void
    {
        $this->gen = null;
        $this->buf = '';
    }

    public function stream_stat(): array
    {
        $e = self::eintrag($this->id);
        return self::stat($e === null ? -1 : Chiffrat::klartextGroesse($e[0]));
    }

    /** @return array|false */
    public function url_stat(string $path, int $flags)
    {
        $e = self::eintrag($path);
        if ($e === null || !is_file($e[0])) {
            return false;
        }
        return self::stat(Chiffrat::klartextGroesse($e[0]));
    }

    private static function stat(int $groesse): array
    {
        $s = array('dev' => 0, 'ino' => 0, 'mode' => 0100444, 'nlink' => 1, 'uid' => 0, 'gid' => 0, 'rdev' => 0,
                   'size' => max(0, $groesse), 'atime' => 0, 'mtime' => 0, 'ctime' => 0, 'blksize' => -1, 'blocks' => -1);
        return array_merge(array_values($s), $s);
    }
}
