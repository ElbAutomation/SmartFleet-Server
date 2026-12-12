<?php
// Funktionsgrenze je Stufe - ueber eine SIGNIERTE Matrixdatei, nicht ueber
// ein lokal editierbares Array und nicht ueber ein Feld im Kundenzertifikat.
//
// WARUM NICHT IM KUNDENZERTIFIKAT: Waere die Funktionsliste Teil jedes
// einzelnen Partnerzertifikats, muesste bei jedem neuen Feature JEDES
// bestehende Kundenzertifikat neu ausgestellt werden - das widerspricht dem
// Grundsatz "kein Vorgang je Kunde" in einer noch schaerferen Form (kein
// Vorgang je Kunde je Feature-Release).
//
// WARUM NICHT EIN LOKALES ARRAY: Ein einfaches PHP-Array kann jeder in der
// laufenden Installation aendern. Die Matrix ist deshalb signiert (Ed25519,
// dieselbe Technik wie die Zertifikate) - wer sie faelschen will, muesste
// die PRUEFUNG in diesem Code entfernen, nicht nur eine Datei editieren.
// Kein Bytecode-Encoder: der braucht ein Loader-Modul, das auf beliebigem
// Shared Hosting so gut wie nie installiert ist.
//
// Fehlt die Datei, ist die Signatur falsch, oder ist eine Funktion nicht
// gelistet: STRENGSTE AUSLEGUNG, die Funktion gilt als gesperrt - derselbe
// Grundsatz wie bei einer unbekannten Rolle (Subsystem 4).
declare(strict_types=1);

namespace FM;

use PDO;
use Throwable;

final class Lizenz
{
    /**
     * Die Lizenzstufe DIESES Servers - aus fm_partner.ca_cert (dem
     * Intermediate-Zertifikat, das bei der Ersteinrichtung/einem
     * ca-reissue hier abgelegt wird, siehe settings.php-Reiter "Lizenz").
     * Kein Cache: eine Anfrage liest fm_partner ohnehin schon fuer die
     * Lizenz-Anzeige, ein zusaetzlicher Aufruf hier ist eine einzelne
     * indizierte Abfrage.
     *
     * Fehlt die Partnerzeile, das Zertifikat, oder laesst es sich nicht
     * lesen: leerer String - Lizenz::hat() lehnt dafuer jede Funktion ab
     * (kein Tier ist in keiner Liste), also fail-closed wie ueberall sonst
     * in dieser Klasse.
     */
    public static function stufeDesPartners(PDO $pdo): string
    {
        $row = $pdo->query('SELECT ca_cert FROM fm_partner LIMIT 1')->fetch();
        if (!$row || empty($row['ca_cert'])) {
            return '';
        }
        require_once __DIR__ . '/Cert.php';
        try {
            $ca = Cert::decode((string)$row['ca_cert']);
        } catch (Throwable $e) {
            return '';
        }
        return isset($ca['tier']) && is_string($ca['tier']) ? $ca['tier'] : '';
    }

    /**
     * "Automatische Updates bis" aus der Partner-Lizenz (Spec
     * 2026-09-28-server-updates, Abschnitt 6). null ohne Feld oder bei
     * unlesbarem Zertifikat - dann gibt es kein automatisches Update,
     * dieselbe strenge Auslegung wie bei hat().
     */
    public static function updatesBis(PDO $pdo): ?int
    {
        $row = $pdo->query('SELECT ca_cert FROM fm_partner LIMIT 1')->fetch();
        return ($row && !empty($row['ca_cert'])) ? self::updatesBisAus((string)$row['ca_cert']) : null;
    }

    public static function updatesBisAus(string $caCert): ?int
    {
        if ($caCert === '') {
            return null;
        }
        require_once __DIR__ . '/Cert.php';
        try {
            $ca = Cert::decode($caCert);
        } catch (Throwable $e) {
            return null;
        }
        return (isset($ca['upd']) && (is_int($ca['upd']) || is_float($ca['upd']))) ? (int)$ca['upd'] : null;
    }

    /**
     * Vorgabe-Ablageort der signierten Matrix, mit jedem Release mitgeliefert.
     *
     * SIE LIEGT IN lib/, NICHT IM WURZELVERZEICHNIS: lib/ traegt bereits eine
     * eigene .htaccess ("Require all denied"), das Wurzelverzeichnis sperrt
     * nur namentlich genannte Dateien. Eine Matrix an der Wurzel waere ueber
     * den Webserver abrufbar - kein Geheimnis, aber auch kein Grund, sie
     * auszuliefern. Ein Ablageort statt zweier: dieselbe Datei wird im
     * Arbeitsbaum (server/lib/) und im Paket (lib/) gefunden.
     */
    const STANDARD_PFAD = __DIR__ . '/lizenz-matrix.txt';

    /**
     * Laedt, verifiziert und dekodiert die Matrix - der gemeinsame Kern von
     * hat() und gueltig(), damit beide garantiert dieselbe Vorstellung von
     * "gueltig" haben und nicht auseinanderlaufen koennen. Liefert null bei
     * jeder Unstimmigkeit (Datei, Signatur, JSON, Form), sonst das
     * dekodierte 'features'-Objekt.
     *
     * @param string $pfad Datei mit der signierten Matrix (Vorgabe: STANDARD_PFAD).
     * @param string|null $signerPub32 roher 32-Byte-Pubkey, der die Matrix
     *   signiert haben muss (Vorgabe: root:a aus Roots::all() - ein eigener
     *   Parameter, austauschbar fuer Tests, damit sie ohne echte Roots.php
     *   auskommen).
     */
    private static function geladeneMatrix(string $pfad, ?string $signerPub32): ?array
    {
        $doc = self::geladenesDokument($pfad, $signerPub32);
        return $doc === null ? null : $doc['features'];
    }

    /**
     * Das ganze verifizierte Matrixdokument (features und optional limits).
     * Gemeinsamer Kern von geladeneMatrix() und grenzen().
     */
    private static function geladenesDokument(string $pfad, ?string $signerPub32): ?array
    {
        // B64.php VOR Roots.php: Roots::all() ruft B64::decode() auf, laedt
        // die Klasse aber nicht selbst (generierte Datei, siehe deren
        // Klassenkommentar - "nicht von Hand bearbeiten"). Bislang blieb das
        // unbemerkt, weil jeder bisherige Aufrufer von Roots::all() B64.php
        // zufaellig schon ueber seine eigene Require-Liste geladen hatte -
        // der erste Aufrufer, der es nicht tat (FM\Rollen::klammereNutzer(),
        // 2026-09-05), bekam "Class 'FM\B64' not found" statt eines
        // ordentlichen false.
        require_once __DIR__ . '/B64.php';
        if ($signerPub32 === null) {
            require_once __DIR__ . '/Roots.php';
            $roots = Roots::all();
            if (!isset($roots['root:a'])) {
                return null;
            }
            $signerPub32 = $roots['root:a'];
        }

        $inhalt = @file_get_contents($pfad);
        if ($inhalt === false) {
            return null;
        }

        // TRIMMEN, BEVOR GESPLITTET WIRD: B64::decode() wirft bei jedem
        // Zeichen ausserhalb von [A-Za-z0-9_-] - ein abschliessendes "\n"
        // eingeschlossen. Und eine committete Textdatei endet fast immer mit
        // einem Zeilenumbruch. Ohne diese Zeile haette ein einziges
        // unsichtbares Byte JEDE Zusatzfunktion gesperrt, ohne dass irgendwo
        // ein Fehler auftaucht - Fail-closed an genau der falschen Stelle.
        $inhalt = trim((string)$inhalt);

        // Je Prozess gemerkt, Schluessel ist der INHALT (nicht Pfad oder
        // mtime): eine geaenderte Datei - auch in derselben Sekunde, wie in
        // den Tests - ist ein neuer Schluessel und wird neu geprueft. Gespart
        // werden Ed25519-Pruefung und json_decode, je Sync bis zu neunmal und
        // je UI-Seite bis zu zwoelfmal (Serveroptimierung M3).
        $merkKey = $signerPub32 . '|' . sha1($inhalt);
        if (array_key_exists($merkKey, self::$gemerkt)) {
            return self::$gemerkt[$merkKey];
        }
        $doc = self::dokumentPruefen($inhalt, $signerPub32);
        if (count(self::$gemerkt) >= 8) {
            self::$gemerkt = array();
        }
        self::$gemerkt[$merkKey] = $doc;
        return $doc;
    }

    /** @var array<string,?array> Pruefergebnisse je Signer und Dateiinhalt, siehe geladenesDokument(). */
    private static $gemerkt = array();

    private static function dokumentPruefen(string $inhalt, string $signerPub32): ?array
    {
        $teile = explode('.', $inhalt, 2);
        if (count($teile) !== 2) {
            return null;
        }

        require_once __DIR__ . '/Ed.php';
        try {
            $json = B64::decode($teile[0]);
            $sig  = B64::decode($teile[1]);
        } catch (Throwable $e) {
            return null;
        }
        if (!Ed::verify($signerPub32, $teile[0], $sig)) {
            return null;
        }

        $matrix = json_decode($json, true);
        if (!is_array($matrix) || !isset($matrix['features']) || !is_array($matrix['features'])) {
            return null;
        }
        return $matrix;
    }

    public static function hat(
        string $tier,
        string $feature,
        string $pfad = self::STANDARD_PFAD,
        ?string $signerPub32 = null
    ): bool {
        $features = self::geladeneMatrix($pfad, $signerPub32);
        if ($features === null || !isset($features[$feature]) || !is_array($features[$feature])) {
            return false;
        }
        return in_array($tier, $features[$feature], true);
    }

    /**
     * Stufenwerte einer Funktion (z.B. Anzahl und Fristen der Charts) aus dem
     * optionalen Block "limits" der signierten Matrix. null bei jeder
     * Unstimmigkeit - der Aufrufer faellt dann auf seine eingebauten
     * Vorgaben zurueck, damit ein Server mit aelterer Matrix nie ins Leere greift.
     */
    public static function grenzen(
        string $tier,
        string $feature,
        string $pfad = self::STANDARD_PFAD,
        ?string $signerPub32 = null
    ): ?array {
        $doc = self::geladenesDokument($pfad, $signerPub32);
        if ($doc === null || !isset($doc['limits']) || !is_array($doc['limits'])) {
            return null;
        }
        if (!isset($doc['limits'][$feature][$tier]) || !is_array($doc['limits'][$feature][$tier])) {
            return null;
        }
        return $doc['limits'][$feature][$tier];
    }

    /**
     * Ist die Matrixdatei selbst vertrauenswuerdig - Datei lesbar, gueltiges
     * Format, korrekt gegen root:a signiert, gueltiges JSON mit einem
     * "features"-Objekt? OHNE eine bestimmte Stufe/Funktion abzufragen.
     *
     * Nutzerwunsch (2026-09-05): DAS ist die Pruefung, die jede Anmeldung -
     * die normale UND die ueber den Notzugang, ausnahmslos - verlangt. Eine
     * Installation ohne gueltig signierte Matrix laesst sich ueberhaupt
     * nicht mehr benutzen, nicht nur die einzelnen Gold-Funktionen. Siehe
     * login_haupt()/notzugang_schritt() in ui/login.php bzw. ui/notzugang.php.
     */
    public static function gueltig(string $pfad = self::STANDARD_PFAD, ?string $signerPub32 = null): bool
    {
        return self::geladeneMatrix($pfad, $signerPub32) !== null;
    }
}
