<?php
// Lesequelle fuer .Loxone-Projektdateien. Loxone Config schreibt mitunter
// einzelne Bytes in Windows-1252 statt UTF-8 in die Datei (belegt: 0x95,
// das Aufzaehlungszeichen, in einem Befehlstext). libxml verweigert dann
// das ganze Dokument ("Input is not proper UTF-8") - simplexml liefert gar
// nichts, XMLReader bricht an dieser Stelle ab. Der Filter ersetzt jedes
// ungueltige Byte beim Lesen durch sein Windows-1252-Zeichen, streamend,
// damit auch grosse Projektdateien nicht ganz im PHP-Speicher landen.
//
// Ausserdem schreibt Loxone Config bei manchen Plugin-Bausteinen ein
// Attribut doppelt (belegt 2026-10-29: Fronius-Plugin, ApiActor mit zweimal
// Title="..."). libxml bricht dort mit "Attribute Title redefined" ab. Der
// Filter laesst das zweite Vorkommen weg.
declare(strict_types=1);

namespace FM;

final class XmlQuelle
{
    const FILTER = 'fm.utf8reparatur';

    /** URI fuer simplexml_load_file()/XMLReader::open() statt des rohen Pfads. */
    public static function uri(string $pfad): string
    {
        if (!in_array(self::FILTER, stream_get_filters(), true)) {
            stream_filter_register(self::FILTER, Utf8ReparaturFilter::class);
        }
        return 'php://filter/read=' . self::FILTER . '/resource=' . $pfad;
    }

    /**
     * Ersetzt ungueltige UTF-8-Bytes durch ihr Windows-1252-Zeichen. Gueltige
     * Folgen bleiben unveraendert; ein Byte ohne Zeichen in Windows-1252
     * (0x81, 0x8D, 0x8F, 0x90, 0x9D) wird zu U+FFFD.
     */
    public static function reparieren(string $s): string
    {
        if (mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }
        $r = preg_replace_callback(
            '/((?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
            . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})+)|(.)/s',
            function (array $m): string {
                if (isset($m[2]) && $m[2] !== '') {
                    return self::cp1252($m[2]);
                }
                return $m[1];
            },
            $s
        );
        return $r === null ? $s : $r;
    }

    private static function cp1252(string $byte): string
    {
        if (in_array(ord($byte), array(0x81, 0x8D, 0x8F, 0x90, 0x9D), true)) {
            return "\u{FFFD}";
        }
        $u = mb_convert_encoding($byte, 'UTF-8', 'Windows-1252');
        return is_string($u) && $u !== '' ? $u : "\u{FFFD}";
    }

    /**
     * Laesst in jedem Start-Tag ein Attribut weg, dessen Name im selben Tag
     * schon vorkam; das erste Vorkommen bleibt. $s muss aus ganzen Tags
     * bestehen. Werte sind gequotet und werden mitverbraucht, ein "x=" in
     * einem Wert zaehlt deshalb nicht als Attribut.
     */
    public static function doppelteAttributeWeg(string $s): string
    {
        $r = preg_replace_callback(
            '/<[A-Za-z_][^\s\/>]*(?:\s+[^\s=\/>]+\s*=\s*(?:"[^"]*"|\'[^\']*\'))+\s*\/?>/',
            function (array $m): string {
                $tag = $m[0];
                preg_match_all('/\s+([^\s=\/>]+)\s*=\s*(?:"[^"]*"|\'[^\']*\')/', $tag, $a, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
                $namen = array();
                foreach ($a as $x) {
                    $namen[] = $x[1][0];
                }
                if (count($namen) === count(array_unique($namen))) {
                    return $tag;
                }
                $gesehen = array();
                $neu = '';
                $pos = 0;
                foreach ($a as $x) {
                    $neu .= substr($tag, $pos, $x[0][1] - $pos);
                    $pos = $x[0][1] + strlen($x[0][0]);
                    if (!isset($gesehen[$x[1][0]])) {
                        $gesehen[$x[1][0]] = true;
                        $neu .= $x[0][0];
                    }
                }
                return $neu . substr($tag, $pos);
            },
            $s
        );
        return $r === null ? $s : $r;
    }

    /**
     * Ab wo der Filter zurueckhaelt: ab dem letzten "<" im neuen Teil, also
     * vor dem Tag, der vielleicht erst im naechsten Block endet. Ohne "<" im
     * neuen Teil bleibt alles stehen; ein Tag mit sehr langem Wert wird so
     * gesammelt, ohne den alten Teil jedes Mal neu zu durchsuchen. Vor "<"
     * (ASCII) endet nie eine angefangene UTF-8-Folge.
     */
    public static function haltAb(string $daten, int $neuAb): int
    {
        $p = strrpos($daten, '<', $neuAb);
        return $p === false ? 0 : $p;
    }
}

final class Utf8ReparaturFilter extends \php_user_filter
{
    /** @var string */
    private $rest = '';

    /**
     * @param resource $in
     * @param resource $out
     * @param int $consumed
     * @param bool $closing
     */
    public function filter($in, $out, &$consumed, $closing): int
    {
        $daten = $this->rest;
        $neuAb = strlen($daten);
        while ($bucket = stream_bucket_make_writeable($in)) {
            $daten .= $bucket->data;
            $consumed += $bucket->datalen;
        }
        if ($closing) {
            $halt = strlen($daten);
        } elseif ($neuAb >= strlen($daten)) {
            $halt = 0;
        } else {
            $halt = XmlQuelle::haltAb($daten, $neuAb);
        }
        $this->rest = (string)substr($daten, $halt);
        $fertig = (string)substr($daten, 0, $halt);
        if ($fertig !== '') {
            $bucket = stream_bucket_new($this->stream, XmlQuelle::doppelteAttributeWeg(XmlQuelle::reparieren($fertig)));
            stream_bucket_append($out, $bucket);
        }
        return PSFS_PASS_ON;
    }
}
