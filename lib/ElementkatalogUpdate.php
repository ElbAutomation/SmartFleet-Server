<?php
// Woechentlicher Import der Stats4Lox-Kataloge und Abgleich der eigenen
// Analysen (Spec 2026-09-21-elementdatei, Abschnitt 4).
//
// Drei Quellen werden geholt - loxelements_de.json, loxelements_en.json und
// loxelements_en.ini -, aber HOECHSTENS EINE JE AUFRUF: Ein Poll darf nicht
// an drei Netzabrufen hintereinander haengen. Der Fortschritt steht in
// fm_meta (elemente_schritt); zwischen zwei Schritten wird der Lauf
// absichtlich schon nach SCHRITT_PAUSE Sekunden wieder faellig, damit der
// naechste Poll weitermacht und ein Zyklus nicht drei Wochen dauert.
//
// Die dritte Datei schliesst den Zyklus ab: Aus den drei Quellen entsteht
// data_dir/elemente/elements_import.json - je Typ 'art' = unbekannt und die
// Namen in de/en, NIE eine Analyse (kein 'baustein', keine 'ausgaenge') und
// NIE ein Typ, den die ausgelieferte elements.json schon fuehrt. Ueber
// diese Typen entscheidet das Paket, nicht der Import; die Stats4Lox-
// Blacklist steht dort bereits als 'ignorieren'.
//
// Zeit: Je Datei 3 s Verbindungs- und 5 s Gesamtzeit; ein Aufruf haelt den
// Poll also hoechstens rund 5 s auf. Api\Sync startet die Aktualisierung
// ausserdem nur, wenn seit Pollbeginn weniger als 10 s vergangen sind, und
// erst NACH der uebrigen Hintergrundarbeit.
// Groesse: Der Abruf bricht beim Empfang ab, sobald MAX_BYTES ueberschritten
// sind (nicht erst nach dem Laden); nur https ist zugelassen.
//
// Wiederholung: Die 7-Tage-Sperre wird VOR dem Versuch geschrieben (eine
// Anweisung, kein Rennen zwischen gleichzeitigen Polls). Zwei Arten von
// Fehlschlag, und sie werden bewusst verschieden behandelt - die Frage ist
// nicht "wie schlimm", sondern "kann ein zweiter Versuch etwas anderes
// ergeben":
//   'fehler'    - Netz, HTTP, abgeschnittene Antwort, nicht schreibbar: in
//                 einer Stunde erneut. Ein GitHub-Aussetzer soll keine Woche
//                 kosten.
//   'abgelehnt' - der Inhalt selbst taugt nicht (zu gross, kein UTF-8,
//                 Syntax, Typkennung, Name mit Steuerzeichen, zu wenig
//                 Typen) oder die drei Quellen ergeben zusammen etwas
//                 Verdaechtiges (ein bekannter Typ fehlt, mehr als MAX_NEUE
//                 neue Typen, Import ueber IMPORT_MAX_BYTES). Hier wird
//                 NICHT nach einer Stunde wiederholt: Derselbe Abruf
//                 lieferte dieselben Bytes und damit dasselbe Ergebnis.
//                 Der Grund steht in fm_meta.elemente_ablehnung und im Log.
// Nie fatal: ein Fehlschlag laesst die Installation unveraendert, und
// pruefen() faengt auch eine Ausnahme aus dem eigenen Ablauf ab (dann gilt
// sie als voruebergehender Fehlschlag - eine kurz weggebrochene Datenbank
// ist kein Grund, eine Woche zu warten).
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';
require_once __DIR__ . '/Datei.php';
require_once __DIR__ . '/Elementkatalog.php';
require_once __DIR__ . '/ElementAnalyse.php';

final class ElementkatalogUpdate
{
    /** Spec 4: alle 7 Tage. */
    const INTERVALL = 604800;

    /** Nach einem Fehlschlag wird in einer Stunde erneut versucht. */
    const WIEDERHOLUNG = 3600;

    /**
     * Abstand zwischen zwei Schritten desselben Zyklus. Eine Minute ist der
     * Poll-Takt des Agenten: Der naechste Poll holt die naechste Datei, ein
     * Zyklus ist nach drei Minuten durch.
     */
    const SCHRITT_PAUSE = 60;

    const QUELLE = 'https://raw.githubusercontent.com/mschlenstedt/LoxBerry-Plugin-Stats4Lox-NG/main/templates/lang/';
    const MAX_BYTES = 5242880;

    /** Weniger Typen als das ist kein Katalog, sondern ein Unfall. */
    const MIN_TYPEN = 100;

    /**
     * Hoechstens so viele Typen darf ein Import neu bringen - gemessen an der
     * ausgelieferten elements.json UND am vorigen Import. Mehr heisst: Die
     * Quelle hat sich grundlegend geaendert, und das entscheidet der Autor,
     * nicht der Abruf.
     */
    const MAX_NEUE = 50;

    /**
     * Zulaessige Typkennung (nach Grossschreibung). Dieselbe Strenge wie in
     * ElementAnalyse, nur ohne Kleinbuchstaben: Der Typ wandert in eine
     * JSON-Datei, in eine Tabellenspalte und in eine E-Mail.
     */
    const TYP_MUSTER = '/\A[A-Z0-9_ ]{1,80}\z/';

    /**
     * Hoechstlaenge eines uebernommenen Anzeigenamens (Zeichen, nicht Bytes).
     * Der laengste im echten Katalog hat 48; 120 ist reichlich Luft und
     * zugleich die Grenze, ab der ein "Name" keiner mehr ist.
     */
    const NAME_MAX = 120;

    /**
     * Steuer- und Formatzeichen in einem Namen: Die Datei wird angezeigt, in
     * Mails zitiert und in Logs geschrieben. Bidi-Overrides (U+202A-202E,
     * U+2066-2069) koennen die Anzeige eines Namens umkehren und damit etwas
     * anderes vorspiegeln, als dasteht; sie stecken in \p{Cf} und sind damit
     * mit erfasst.
     *
     * \p{Cn} (unbelegt) ist bewusst NICHT dabei: Das haengt an der
     * Unicode-Tabelle der jeweiligen PCRE-Fassung, und ein neu belegtes
     * Zeichen duerfte nicht dazu fuehren, dass ein alter Server die ganze
     * Quelle verwirft.
     */
    const NAME_VERBOTEN = '/[\p{Cc}\p{Cf}\p{Cs}\p{Co}]/u';

    /**
     * Obergrenze der erzeugten elements_import.json. Sie wird bei jedem Poll
     * gelesen (Elementkatalog::stand), darf also nicht ueber Jahre ins
     * Unermessliche wachsen. Bei hoechstens MAX_NEUE Typen je Woche ist das
     * eine Bremse fuer den langen Lauf, kein Alltagsfall.
     *
     * DIESELBE Zahl wie die Lesegrenze des Katalogs, und zwar als Verweis
     * statt als Kopie: Eine hoehere Schreibgrenze ergaebe eine Datei, die
     * der Lader danach wortlos verwirft.
     */
    const IMPORT_MAX_BYTES = Elementkatalog::MAX_BYTES;

    const TIMEOUT = 5;
    const VERBINDUNG = 3;

    /** Reihenfolge der Quellen; der letzte Schritt schliesst den Zyklus ab. */
    const SCHRITTE = array('de', 'en', 'ini');

    /** Dateiname je Schritt an der Quelle. */
    const DATEIEN = array(
        'de'  => 'loxelements_de.json',
        'en'  => 'loxelements_en.json',
        'ini' => 'loxelements_en.ini',
    );

    /**
     * Zwischenspeicher je Quelle (Praefix, dahinter der Schritt und .json).
     * Gespeichert wird NICHT die Rohdatei, sondern nur das, was der Import
     * daraus braucht: Typ => Anzeigename. Das haelt die Datei klein und
     * macht den ETag-Mechanismus erst sinnvoll - ein 304 heisst "der
     * Zwischenspeicher gilt weiter".
     */
    const ZWISCHEN = 'import_quelle_';

    /** Ergebnis eines vollstaendigen Zyklus. */
    const IMPORT = 'elements_import.json';

    const META_LETZTER   = 'elemente_letzter_lauf';
    const META_SCHRITT   = 'elemente_schritt';
    const META_ABLEHNUNG = 'elemente_ablehnung';

    public static function faellig(PDO $pdo, int $now): bool
    {
        return Meta::riegel($pdo, self::META_LETZTER, $now, self::INTERVALL);
    }

    /** Ob die Aktualisierung laufen soll (Schalter, data_dir, https-Quelle); vor faellig() zu pruefen, damit die Sperre nicht verbraucht wird. */
    public static function aktiv(array $cfg): bool
    {
        if (array_key_exists('elementkatalog_update', $cfg) && $cfg['elementkatalog_update'] === false) {
            return false;
        }
        return self::verzeichnis($cfg) !== null && self::quelle($cfg) !== null;
    }

    /** Ablageort der Elementdateien (data_dir/elemente); null, wenn data_dir fehlt. */
    private static function verzeichnis(array $cfg): ?string
    {
        if (!isset($cfg['data_dir']) || !is_string($cfg['data_dir']) || $cfg['data_dir'] === '') {
            return null;
        }
        return rtrim($cfg['data_dir'], '/') . '/elemente';
    }

    /** Basisadresse mit abschliessendem Schraegstrich; null, wenn sie nicht https ist. */
    public static function quelle(array $cfg): ?string
    {
        $q = isset($cfg['elementkatalog_quelle']) && is_string($cfg['elementkatalog_quelle']) && $cfg['elementkatalog_quelle'] !== ''
            ? rtrim($cfg['elementkatalog_quelle'], '/') . '/' : self::QUELLE;
        return preg_match('#^https://[^/]#i', $q) === 1 ? $q : null;
    }

    /** Feste curl-Optionen (ohne Kopf- und Schreibfunktion); getestet, weil curl selbst im Test nicht laeuft. */
    public static function curlOptionen(array $kopf): array
    {
        $https = defined('CURLPROTO_HTTPS') ? CURLPROTO_HTTPS : 2;
        return array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::VERBINDUNG,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => $https,
            CURLOPT_REDIR_PROTOCOLS => $https,
            CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            CURLOPT_HTTPHEADER => $kopf,
        );
    }

    /** Schreibfunktion: sammelt in $puffer und bricht ab (Rueckgabe 0), sobald MAX_BYTES ueberschritten sind. */
    public static function schreiber(string &$puffer): callable
    {
        return function ($c, string $teil) use (&$puffer) {
            if (strlen($puffer) + strlen($teil) > self::MAX_BYTES) {
                return 0;
            }
            $puffer .= $teil;
            return strlen($teil);
        };
    }

    /** Kopfzeilen-Leser: nur der Kopfblock der LETZTEN Antwort (nach Weiterleitungen) zaehlt fuer den ETag. */
    public static function kopfleser(string &$etag): callable
    {
        return function ($c, string $zeile) use (&$etag) {
            if (stripos($zeile, 'HTTP/') === 0) {
                $etag = '';
            } elseif (stripos($zeile, 'etag:') === 0) {
                $etag = trim(substr($zeile, 5));
            }
            return strlen($zeile);
        };
    }

    /** Standardabruf: curl, sonst Stream-Kontext; Status 0 bei jedem Fehler. Nur https. */
    public static function holen(string $url, ?string $etag): array
    {
        $leer = array('status' => 0, 'body' => '', 'etag' => '');
        if (preg_match('#^https://#i', $url) !== 1) {
            return $leer;
        }
        $kopf = array('User-Agent: SmartFleet');
        if ($etag !== null && $etag !== '') {
            $kopf[] = 'If-None-Match: ' . $etag;
        }
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            if ($c === false) {
                return $leer;
            }
            $body = '';
            $et = '';
            curl_setopt_array($c, self::curlOptionen($kopf) + array(
                CURLOPT_WRITEFUNCTION => self::schreiber($body),
                CURLOPT_HEADERFUNCTION => self::kopfleser($et),
            ));
            $ok = curl_exec($c);
            $status = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
            curl_close($c);
            if ($ok === false) {
                return $leer;
            }
            return array('status' => $status, 'body' => $body, 'etag' => $et);
        }
        if (!ini_get('allow_url_fopen')) {
            return $leer;
        }
        $ctx = stream_context_create(array('http' => array('method' => 'GET', 'timeout' => self::TIMEOUT,
            'follow_location' => 0, 'ignore_errors' => true, 'header' => implode("\r\n", $kopf))));
        $body = @file_get_contents($url, false, $ctx, 0, self::MAX_BYTES + 1);
        if ($body === false) {
            return $leer;
        }
        $status = 0;
        $et = '';
        foreach (isset($http_response_header) && is_array($http_response_header) ? $http_response_header : array() as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m) === 1) {
                $status = (int)$m[1];
                $et = '';
            } elseif (stripos($h, 'etag:') === 0) {
                $et = trim(substr($h, 5));
            }
        }
        return array('status' => $status, 'body' => $body, 'etag' => $et);
    }

    /**
     * Ein uebernommener Anzeigename muss gueltiges UTF-8 sein, hoechstens
     * NAME_MAX Zeichen lang und frei von Steuer- und Formatzeichen. Ein
     * leerer Name ist in Ordnung (der Typ hat dann keinen).
     *
     * HTML-Zeichen (<, >, &) sind ERLAUBT: Sie kommen in Bausteinnamen
     * tatsaechlich vor, und jede Ausgabestelle escapt oder JSON-kodiert
     * ohnehin (siehe Klassenkommentar von Elementkatalog::name). Eine
     * Filterung hier waere eine zweite, stillere Fassung derselben Regel -
     * und sie wuerde einen echten Namen verstuemmeln.
     */
    private static function nameOk(string $n): bool
    {
        if ($n === '') {
            return true;
        }
        return mb_check_encoding($n, 'UTF-8')
            && mb_strlen($n, 'UTF-8') <= self::NAME_MAX
            && preg_match(self::NAME_VERBOTEN, $n) !== 1;
    }

    /**
     * Liest eine Stats4Lox-Katalogdatei (loxelements_<sprache>.json) und
     * liefert Typ => Anzeigename (localname, ggf. leer). null, sobald etwas
     * nicht stimmt - die ganze Datei wird dann verworfen, nicht der einzelne
     * Eintrag: Eine halb verstandene Quelle ist kein Katalog.
     *
     * Geprueft wird (Spec 4): mindestens MIN_TYPEN Typen, jede Typkennung
     * nach TYP_MUSTER, jeder Eintrag ein Objekt und jeder dokumentierte
     * Ausgang mit einem Namen als Zeichenkette.
     */
    public static function parseJson(string $body): ?array
    {
        $a = json_decode($body, true);
        if (!is_array($a) || count($a) < self::MIN_TYPEN) {
            return null;
        }
        $t = array();
        foreach ($a as $typ => $e) {
            $k = strtoupper(trim((string)$typ));
            if (preg_match(self::TYP_MUSTER, $k) !== 1 || !is_array($e)) {
                return null;
            }
            if (isset($e['outputs'])) {
                if (!is_array($e['outputs'])) {
                    return null;
                }
                foreach ($e['outputs'] as $o) {
                    if (!is_array($o) || !isset($o['name']) || !is_string($o['name']) || $o['name'] === '') {
                        return null;
                    }
                    // shortname darf null sein: Im echten Katalog ist das bei
                    // 24 Ausgaengen so (gemessen an loxelements_en.json).
                    // Etwas anderes als eine Zeichenkette oder null ist es nie.
                    if (array_key_exists('shortname', $o) && $o['shortname'] !== null && !is_string($o['shortname'])) {
                        return null;
                    }
                }
            }
            $n = isset($e['localname']) && is_string($e['localname']) ? trim($e['localname']) : '';
            if (!self::nameOk($n)) {
                return null;
            }
            // Nur in der Gross-/Kleinschreibung verschiedene Schluessel fallen
            // zusammen; der erste nichtleere Name gewinnt.
            if (!isset($t[$k]) || $t[$k] === '') {
                $t[$k] = $n;
            }
        }
        return count($t) >= self::MIN_TYPEN ? $t : null;
    }

    /**
     * Liest loxelements_en.ini: Abschnitt [ELEMENTS], Zeilen TYP="Name".
     * Die Typkennung darf Leerzeichen enthalten, der Name alles. null bei
     * jedem Mangel (siehe parseJson).
     */
    public static function parseIni(string $body): ?array
    {
        $zeilen = preg_split('/\r?\n/', $body);
        if (!is_array($zeilen)) {
            return null;
        }
        $t = array();
        $drin = false;
        foreach ($zeilen as $z) {
            if (preg_match('/\A\s*\[(.*?)\]\s*\z/', $z, $m) === 1) {
                $drin = strtoupper(trim($m[1])) === 'ELEMENTS';
                continue;
            }
            if (!$drin || preg_match('/\A\s*(.+?)\s*=\s*"(.*)"\s*\z/', $z, $m) !== 1) {
                continue;
            }
            $k = strtoupper(trim($m[1]));
            $n = trim($m[2]);
            if (preg_match(self::TYP_MUSTER, $k) !== 1 || !self::nameOk($n)) {
                return null;
            }
            $t[$k] = $n;
        }
        return count($t) >= self::MIN_TYPEN ? $t : null;
    }

    /**
     * Fuehrt die drei Quellen zu den Eintraegen von elements_import.json
     * zusammen. Ausgelassen wird jeder Typ, den die ausgelieferte
     * elements.json fuehrt - ueber den ist bereits entschieden (auch und
     * gerade bei 'ignorieren': dort steht die Stats4Lox-Blacklist).
     *
     * Namen: die jeweilige Sprache aus ihrer JSON-Quelle; die ini liefert nur
     * den englischen Namen und springt ein, wo eine Sprache fehlt.
     */
    private static function mischen(array $q, array $paket): array
    {
        $alle = array_keys($q['de'] + $q['en'] + $q['ini']);
        sort($alle, SORT_STRING);
        $out = array();
        foreach ($alle as $typ) {
            if (isset($paket[$typ])) {
                continue;
            }
            $name = array();
            foreach (array('de', 'en') as $s) {
                if (isset($q[$s][$typ]) && $q[$s][$typ] !== '') {
                    $name[$s] = $q[$s][$typ];
                }
            }
            if (isset($q['ini'][$typ]) && $q['ini'][$typ] !== '') {
                foreach (array('en', 'de') as $s) {
                    if (!isset($name[$s])) {
                        $name[$s] = $q['ini'][$typ];
                    }
                }
            }
            if (!isset($name['de']) && isset($name['en'])) {
                $name['de'] = $name['en'];
            }
            if (!isset($name['en']) && isset($name['de'])) {
                $name['en'] = $name['de'];
            }
            $e = array('art' => 'unbekannt');
            if (count($name) > 0) {
                ksort($name);
                $e['name'] = $name;
            }
            $out[$typ] = $e;
        }
        return $out;
    }

    /** Zwischenspeicher einer Quelle lesen; null, wenn er fehlt oder unbrauchbar ist. */
    private static function leseZwischen(string $pfad): ?array
    {
        $j = @file_get_contents($pfad);
        if ($j === false || $j === '') {
            return null;
        }
        $a = json_decode($j, true);
        if (!is_array($a) || !isset($a['typen']) || !is_array($a['typen']) || count($a['typen']) < self::MIN_TYPEN) {
            return null;
        }
        $t = array();
        foreach ($a['typen'] as $k => $v) {
            $t[(string)$k] = is_string($v) ? $v : '';
        }
        return $t;
    }

    /** Atomar schreiben: Temp-Datei im Zielverzeichnis, dann rename. */
    private static function schreibeDatei(string $pfad, string $inhalt): bool
    {
        $d = dirname($pfad);
        if (!is_dir($d) && !@mkdir($d, 0750, true) && !is_dir($d)) {
            return false;
        }
        return Datei::atomar($pfad, $inhalt, 0640);
    }

    /** @return array{status:string,schritt:string,dateien:int,grund:string} */
    private static function antwort(string $status, string $schritt, int $dateien, string $grund = ''): array
    {
        return array('status' => $status, 'schritt' => $schritt, 'dateien' => $dateien, 'grund' => $grund);
    }

    /** Voruebergehender Fehlschlag: in einer Stunde erneut, Fortschritt bleibt stehen. */
    private static function fehlschlag(PDO $pdo, int $now, string $schritt): array
    {
        Meta::set($pdo, self::META_LETZTER, (string)($now - self::INTERVALL + self::WIEDERHOLUNG));
        return self::antwort('fehler', $schritt, 0);
    }

    /** Inhaltliche Ablehnung: erst in 7 Tagen wieder (siehe Kopfkommentar). */
    private static function ablehnen(PDO $pdo, int $now, string $schritt, string $grund, array $typen): array
    {
        Meta::set($pdo, self::META_ABLEHNUNG, $grund);
        Meta::set($pdo, self::META_LETZTER, (string)$now);
        // Die Typnamen mitloggen: Ohne sie steht im Log eine Zahl, und der
        // Autor muesste die Quellen von Hand vergleichen, um zu sehen, was
        // sich geaendert hat. Typnamen sind Loxone-Bausteinarten, keine
        // Kundendaten.
        error_log('FM Elementkatalog-Import abgelehnt: ' . $grund . ' (' . count($typen) . ': '
            . implode(', ', array_slice($typen, 0, 10)) . (count($typen) > 10 ? ', ...' : '') . ')');
        return self::antwort('abgelehnt', $schritt, 0, $grund);
    }

    /**
     * Ein Schritt des Zyklus: eine Quelle holen, pruefen und in den
     * Zwischenspeicher legen. Nach der dritten entsteht elements_import.json
     * und der Abgleich laeuft.
     *
     * @return array{status:string,schritt:string,dateien:int,grund:string}
     *   status: aus | fehler | schritt | aktualisiert | aktuell | abgelehnt
     */
    public static function pruefen(PDO $pdo, array $cfg, int $now, ?callable $holen = null): array
    {
        try {
            return self::lauf($pdo, $cfg, $now, $holen);
        } catch (\Throwable $e) {
            // Eine Ausnahme aus dem eigenen Ablauf (Datenbank weg, Datei
            // unter den Fuessen weggezogen) ist ein voruebergehender
            // Fehlschlag, kein Urteil ueber die Quelle: in einer Stunde
            // erneut. Api\Sync faengt zwar ohnehin alles ab - dann bliebe
            // aber die volle Wochensperre stehen.
            error_log('FM Elementkatalog-Import: Ausnahme - ' . $e->getMessage());
            try {
                return self::fehlschlag($pdo, $now, '');
            } catch (\Throwable $e2) {
                return self::antwort('fehler', '', 0);
            }
        }
    }

    /** @return array{status:string,schritt:string,dateien:int,grund:string} */
    private static function lauf(PDO $pdo, array $cfg, int $now, ?callable $holen): array
    {
        if (array_key_exists('elementkatalog_update', $cfg) && $cfg['elementkatalog_update'] === false) {
            return self::antwort('aus', '', 0);
        }
        $quelle = self::quelle($cfg);
        $ziel   = self::verzeichnis($cfg);
        if ($ziel === null || $quelle === null) {
            return self::antwort('fehler', '', 0);
        }
        $holen = $holen !== null ? $holen : array(__CLASS__, 'holen');

        $nr = (int)(string)Meta::get($pdo, self::META_SCHRITT);
        if ($nr < 0 || $nr > 2) {
            $nr = 0;
        }
        $schritt = self::SCHRITTE[$nr];
        $name    = self::DATEIEN[$schritt];
        $cache   = $ziel . '/' . self::ZWISCHEN . $schritt . '.json';

        // Ein gemerkter ETag ohne BRAUCHBAREN Zwischenspeicher dazu (data_dir
        // geleert, Datei abgeschnitten) waere ein Dauer-304: Der Abruf
        // bestaetigte ewig etwas, das wir nicht mehr lesen koennen. Deshalb
        // wird der Zwischenspeicher hier wirklich gelesen, nicht nur auf
        // Vorhandensein geprueft. Und ein ETag einer anderen Quelle gilt nicht.
        $qhash = sha1($quelle . $name);
        $etag = self::leseZwischen($cache) !== null && Meta::get($pdo, 'elemente_quelle_' . $schritt) === $qhash
            ? Meta::get($pdo, 'elemente_etag_' . $schritt) : null;
        if ($etag === '') {
            $etag = null;
        }
        try {
            $r = $holen($quelle . $name, $etag);
        } catch (\Throwable $e) {
            $r = array('status' => 0, 'body' => '', 'etag' => '');
        }
        $status = isset($r['status']) ? (int)$r['status'] : 0;
        $body   = isset($r['body']) && is_string($r['body']) ? $r['body'] : '';
        $neu    = 0;
        if ($status === 304 && $etag !== null) {
            // Unveraendert: der Zwischenspeicher gilt weiter.
            $neu = 0;
        } elseif ($status !== 200 || $body === '') {
            // Netz, HTTP, abgeschnittene Antwort: voruebergehend.
            return self::fehlschlag($pdo, $now, $schritt);
        } elseif (strlen($body) > self::MAX_BYTES) {
            return self::ablehnen($pdo, $now, $schritt, 'zu_gross', array($name));
        } elseif (!mb_check_encoding($body, 'UTF-8')) {
            return self::ablehnen($pdo, $now, $schritt, 'kein_utf8', array($name));
        } else {
            $typen = $schritt === 'ini' ? self::parseIni($body) : self::parseJson($body);
            if ($typen === null) {
                return self::ablehnen($pdo, $now, $schritt, 'quelle_ungueltig', array($name));
            }
            $inhalt = json_encode(array('typen' => $typen));
            // Der ETag wird erst NACH bestandener Pruefung UND gegluecktem
            // Schreiben gemerkt: Sonst bestaetigte ein 304 beim naechsten Mal
            // eine Datei, die wir nie uebernommen haben.
            if (!is_string($inhalt) || !self::schreibeDatei($cache, $inhalt)) {
                return self::fehlschlag($pdo, $now, $schritt);
            }
            Meta::set($pdo, 'elemente_etag_' . $schritt, isset($r['etag']) ? (string)$r['etag'] : '');
            Meta::set($pdo, 'elemente_quelle_' . $schritt, $qhash);
            $neu = 1;
        }

        if ($nr < 2) {
            Meta::set($pdo, self::META_SCHRITT, (string)($nr + 1));
            Meta::set($pdo, self::META_LETZTER, (string)($now - self::INTERVALL + self::SCHRITT_PAUSE));
            return self::antwort('schritt', $schritt, $neu);
        }
        Meta::set($pdo, self::META_SCHRITT, '0');
        return self::abschluss($pdo, $cfg, $ziel, $now, $schritt, $neu);
    }

    /**
     * Zyklusende: die drei Zwischenspeicher zusammenfuehren, die Querpruefungen
     * fahren, elements_import.json schreiben und elements_custom.json
     * abgleichen.
     */
    private static function abschluss(PDO $pdo, array $cfg, string $ziel, int $now, string $schritt, int $neu): array
    {
        $q = array();
        foreach (self::SCHRITTE as $s) {
            $t = self::leseZwischen($ziel . '/' . self::ZWISCHEN . $s . '.json');
            if ($t === null) {
                // Ein Zwischenspeicher fehlt oder ist kaputt (data_dir
                // geleert, abgebrochener Zyklus): von vorn, in einer Stunde.
                Meta::set($pdo, self::META_SCHRITT, '0');
                return self::fehlschlag($pdo, $now, $schritt);
            }
            $q[$s] = $t;
        }
        Elementkatalog::konfiguriere($cfg);
        $paket = Elementkatalog::paket();
        $union = $q['de'] + $q['en'] + $q['ini'];

        // Stats4Lox loescht keine Typen. Fehlt einer, den wir ausliefern, ist
        // die Quelle verdaechtig - geprueft wird aber nur an den Typen, die
        // ueberhaupt von dort stammen. Die erkennt man am Namen: Die
        // Blacklist-Eintraege des Pakets (und die 18 Nicht-Bausteine) haben
        // keinen und stehen in keiner Quelle.
        //
        // DER PREIS: Ein von Hand in elements.json eingetragener Typ MIT
        // Namen, den Stats4Lox nicht kennt, laesst jeden Import scheitern -
        // jede Woche neu, mit Grund im Log. Wer einen solchen Typ braucht,
        // laesst ihn ohne Namen stehen.
        $fehlend = array();
        foreach ($paket as $typ => $e) {
            if (count($e['name']) === 0) {
                continue;
            }
            if (!array_key_exists($typ, $union)) {
                $fehlend[] = (string)$typ;
            }
        }
        if (count($fehlend) > 0) {
            return self::ablehnen($pdo, $now, $schritt, 'fehlende_typen', $fehlend);
        }

        $out = self::mischen($q, $paket);
        $pfad = $ziel . '/' . self::IMPORT;
        $vorher = @file_get_contents($pfad);
        $vorher = $vorher === false ? '' : $vorher;
        $alt = json_decode($vorher, true);
        $alt = is_array($alt) ? $alt : array();
        // Neu ist, was weder das Paket noch der vorige Import kennt: $out
        // enthaelt die Pakettypen schon nicht mehr.
        $neueTypen = array();
        foreach ($out as $typ => $e) {
            if (!array_key_exists($typ, $alt)) {
                $neueTypen[] = (string)$typ;
            }
        }
        if (count($neueTypen) > self::MAX_NEUE) {
            return self::ablehnen($pdo, $now, $schritt, 'zu_viele_neue', $neueTypen);
        }

        // Ein leerer Import bekaeme von json_encode "[]" - der Lader haelt das
        // fuer eine kaputte Datei. Also ausdruecklich ein leeres Objekt.
        $text = count($out) > 0
            ? json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : '{}';
        if (!is_string($text)) {
            return self::fehlschlag($pdo, $now, $schritt);
        }
        if (strlen($text) > self::IMPORT_MAX_BYTES) {
            return self::ablehnen($pdo, $now, $schritt, 'import_zu_gross', array(strlen($text) . ' Byte'));
        }
        $geaendert = $text !== $vorher;
        if ($geaendert) {
            if (!self::schreibeDatei($pfad, $text)) {
                return self::fehlschlag($pdo, $now, $schritt);
            }
            // Der Elementkatalog haelt die Quellen je Prozess im Speicher.
            Elementkatalog::zuruecksetzen();
        }
        Meta::set($pdo, self::META_ABLEHNUNG, '');
        Meta::set($pdo, self::META_LETZTER, (string)$now);

        // Abgleich im selben Lauf (Spec 4): Eintraege aus elements_custom.json,
        // ueber die inzwischen das Paket entscheidet, verschwinden dort.
        // Laeuft auch, wenn der Import unveraendert blieb - der Anlass ist ein
        // zwischenzeitliches Server-Update, nicht die Quelle. Ein Fehlschlag
        // hier darf den geglueckten Import nicht zuruecknehmen.
        try {
            ElementAnalyse::abgleichen($pdo, $cfg);
        } catch (\Throwable $e) {
            error_log('FM Elementkatalog-Import: Abgleich fehlgeschlagen: ' . $e->getMessage());
        }
        return self::antwort($geaendert ? 'aktualisiert' : 'aktuell', $schritt, $neu);
    }
}
