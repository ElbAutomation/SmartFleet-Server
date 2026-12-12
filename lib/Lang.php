<?php
// Uebersetzung der Partner-UI. Eigenstaendig, wie der Rest dieser
// Oberflaeche (Spec 7.0) - kein Framework, keine Bibliothek, nur eine
// Cookie-Wahl (wie THEME_COOKIE in Ui\Layout) plus eine INI-Datei je
// Sprache.
//
// Schluessel statt ganzer Saetze als Ini-Wert: eine fehlende Uebersetzung
// liefert den Schluessel selbst zurueck (sichtbar als sowas wie
// "site.tab.uebersicht" auf der Seite) statt eine leere Stelle oder einen
// Fatal Error - ein Fehler beim Uebersetzen darf die Seite nie unbenutzbar
// machen.
//
// NUR Deutsch ist an dieser Stelle "die Wahrheit": jeder deutsche Wert in
// lang/de.ini ist wortgleich der bisherige, fest kodierte Text - ein
// Partner, der nie etwas umgestellt hat (kein Cookie gesetzt), sieht
// exakt dieselbe Seite wie vorher.
declare(strict_types=1);

namespace FM;

final class Lang
{
    const COOKIE = 'fm_lang';

    /** Erste Sprache, wenn keine Wahl vorliegt oder eine Sprachdatei fehlt. */
    const STANDARD = 'de';

    /**
     * Unterstuetzte Sprachen, Schluessel => Anzeigename fuer den Umschalter.
     * Die Reihenfolge ist die Reihenfolge im Umschalter.
     */
    const SPRACHEN = array(
        'de' => 'Deutsch',
        'en' => 'English',
    );

    /** @var array<string,string>|null */
    private static $cache = null;
    private static $aktuelleSprache = null;

    /**
     * Die fuer DIESE Anfrage geltende Sprache: das Cookie, falls es eine
     * unterstuetzte Sprache nennt, sonst STANDARD. Eine unbekannte oder
     * manipulierte Cookie-Angabe faellt still zurueck, statt eine fehlende
     * Sprachdatei zu suchen.
     */
    public static function aktuell(): string
    {
        if (self::$aktuelleSprache !== null) {
            return self::$aktuelleSprache;
        }
        $wahl = isset($_COOKIE[self::COOKIE]) ? (string)$_COOKIE[self::COOKIE] : '';
        self::$aktuelleSprache = isset(self::SPRACHEN[$wahl]) ? $wahl : self::STANDARD;
        return self::$aktuelleSprache;
    }

    /**
     * Uebersetzter Text zu einem Schluessel. $args (falls vorhanden) werden
     * per vsprintf() eingesetzt - dieselbe Platzhalterschreibweise wie in
     * den bisherigen, fest kodierten Texten (%d, %s).
     *
     * Fehlt der Schluessel in der aktuellen Sprache, aber nicht in
     * STANDARD, wird der STANDARD-Text verwendet, bevor auf den nackten
     * Schluessel zurueckgefallen wird - eine neue Zeichenkette, die noch
     * keine englische Uebersetzung hat, zeigt lieber deutschen Text als
     * einen Schluesselnamen.
     */
    public static function t(string $schluessel, ...$args): string
    {
        $text = self::laden(self::aktuell())[$schluessel]
            ?? self::laden(self::STANDARD)[$schluessel]
            ?? $schluessel;
        return $args ? vsprintf($text, $args) : $text;
    }

    /** Steht der Schluessel in der aktuellen Sprache oder in STANDARD? */
    public static function hat(string $schluessel): bool
    {
        return isset(self::laden(self::aktuell())[$schluessel])
            || isset(self::laden(self::STANDARD)[$schluessel]);
    }

    /**
     * Wie t(), mit Anzahl als erstem Platzhalter: Ein Text der Form
     * "Einzahl|Mehrzahl" waehlt bei genau 1 die Einzahl (dieselbe Schreibweise
     * wie folgenTexte() in popup.js) - statt "1 Meldung(en)".
     */
    public static function tAnzahl(string $schluessel, int $anzahl, ...$args): string
    {
        $text = self::t($schluessel);
        $teile = explode('|', $text, 2);
        if (count($teile) === 2) {
            $text = $anzahl === 1 ? $teile[0] : $teile[1];
        }
        return vsprintf($text, array_merge(array($anzahl), $args));
    }

    /**
     * Legt die Sprache fuer den Rest DIESER Anfrage fest - die Profilsprache
     * eines angemeldeten Nutzers geht dem Cookie vor (Layout::head()).
     * Eine unbekannte Sprache aendert nichts.
     */
    public static function fuerAnfrage(string $sprache): void
    {
        if (isset(self::SPRACHEN[$sprache])) {
            self::$aktuelleSprache = $sprache;
        }
    }

    /**
     * Fuehrt $fn in der Sprache $sprache aus und stellt danach die Sprache
     * der Anfrage wieder her - auch nach einer Ausnahme. Fuer Mails: jede
     * Mail wird in der Sprache ihres Empfaengers gebaut, nicht in der des
     * Nutzers, dessen Anfrage sie ausloest. Eine unbekannte Sprache faellt
     * auf STANDARD.
     *
     * @return mixed der Rueckgabewert von $fn
     */
    public static function mitSprache(string $sprache, callable $fn)
    {
        $vorher = self::$aktuelleSprache;
        self::$aktuelleSprache = isset(self::SPRACHEN[$sprache]) ? $sprache : self::STANDARD;
        try {
            return $fn();
        } finally {
            self::$aktuelleSprache = $vorher;
        }
    }

    /**
     * Die Sprache des Nutzers mit dieser Adresse (fm_puser.sprache), sonst
     * $rueckfall bzw. STANDARD - auch fuer Adressen ohne Nutzer (freie
     * Alarmadressen, admin_mail ohne Konto).
     */
    public static function fuerAdresse(\PDO $pdo, string $email, ?string $rueckfall = null): string
    {
        $rueckfall = ($rueckfall !== null && isset(self::SPRACHEN[$rueckfall])) ? $rueckfall : self::STANDARD;
        $st = $pdo->prepare('SELECT sprache FROM fm_puser WHERE LOWER(email) = ? AND sprache IS NOT NULL ORDER BY id LIMIT 1');
        $st->execute(array(mb_strtolower(trim($email), 'UTF-8')));
        $s = $st->fetchColumn();
        return ($s !== false && isset(self::SPRACHEN[(string)$s])) ? (string)$s : $rueckfall;
    }

    /**
     * Die beste unterstuetzte Sprache aus einem Accept-Language-Kopf, sonst
     * $rueckfall. Fuer die Freigabe-Seite: Ein anonymer Betrachter hat kein
     * Profil und keine Wahl getroffen - sein Browser ist der einzige
     * Hinweis. Der Rueckfall ist dort Englisch, nicht STANDARD: wer weder
     * Deutsch noch eine andere bekannte Sprache angibt, liest eher Englisch.
     *
     * Gewichtet nach q (Vorgabe 1), bei Gleichstand gilt die Reihenfolge im
     * Kopf. "de-AT" zaehlt als "de"; q=0 heisst ausdruecklich "nicht".
     */
    public static function ausBrowser(string $kopf, string $rueckfall = 'en'): string
    {
        $beste = null;
        $besteQ = 0.0;
        foreach (explode(',', $kopf) as $teil) {
            $stuecke = explode(';', trim($teil));
            $tag = strtolower(trim($stuecke[0]));
            $code = substr($tag, 0, 2);
            if ($tag === '' || !isset(self::SPRACHEN[$code]) || (strlen($tag) > 2 && $tag[2] !== '-')) {
                continue;
            }
            $q = 1.0;
            for ($i = 1; $i < count($stuecke); $i++) {
                if (preg_match('/^\s*q\s*=\s*([01](?:\.\d{0,3})?)\s*$/i', $stuecke[$i], $m) === 1) {
                    $q = (float)$m[1];
                }
            }
            if ($q > $besteQ) {
                $beste = $code;
                $besteQ = $q;
            }
        }
        return $beste !== null ? $beste : (isset(self::SPRACHEN[$rueckfall]) ? $rueckfall : self::STANDARD);
    }

    /**
     * Uebersetzung in einer bestimmten Sprache, ohne die der Anfrage zu
     * aendern - fuer Vergleiche ueber alle Sprachen (Zustandstexte im
     * Systemschema).
     */
    public static function tIn(string $sprache, string $schluessel): string
    {
        return self::mitSprache($sprache, function () use ($schluessel) {
            return self::t($schluessel);
        });
    }

    /** Speichert die Sprache im Profil; false bei einer unbekannten Sprache. */
    public static function spracheSetzen(\PDO $pdo, int $userId, string $sprache): bool
    {
        if (!isset(self::SPRACHEN[$sprache])) {
            return false;
        }
        $pdo->prepare('UPDATE fm_puser SET sprache = ? WHERE id = ?')->execute(array($sprache, $userId));
        return true;
    }

    /**
     * @return array<string,string>
     */
    private static function laden(string $sprache): array
    {
        if (isset(self::$cache[$sprache])) {
            return self::$cache[$sprache];
        }
        $pfad = __DIR__ . '/../lang/' . $sprache . '.ini';
        // Vorgekocht (Serveroptimierung M24): tools/export-server.sh legt
        // lang/<sprache>.php daneben - dasselbe Array, von OPcache gehalten
        // statt je Anfrage 144 KB Ini zu parsen (2,4 ms, 420 KB). Gilt nur,
        // wenn der mitgespeicherte Hash zur Ini passt; sonst (Entwicklung,
        // von Hand geaenderte Ini) wie bisher die Ini.
        $php = __DIR__ . '/../lang/' . $sprache . '.php';
        if (is_file($php)) {
            $vorab = @include $php;
            if (is_array($vorab) && isset($vorab['quelle'], $vorab['daten']) && is_array($vorab['daten'])
                && $vorab['quelle'] === @sha1_file($pfad)) {
                self::$cache[$sprache] = $vorab['daten'];
                return self::$cache[$sprache];
            }
        }
        // @: eine fehlende oder kaputte Ini-Datei ist kein Fatal Error -
        // t() faellt dann auf STANDARD bzw. den Schluessel zurueck.
        $daten = @parse_ini_file($pfad);
        self::$cache[$sprache] = is_array($daten) ? $daten : array();
        return self::$cache[$sprache];
    }
}
