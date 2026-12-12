<?php
// Das Hintergrundbild eines Systemschemas: pruefen, ablegen, loeschen.
//
// Eigene Klasse neben FM\Schema, weil sie als einzige das Dateisystem
// anfasst. FM\Schema kennt nur die Datenbankzeile; haette es auch den Pfad,
// waere es die erste Stelle des Projekts, an der Datenmodell und Ablage
// verschmelzen - und ein Test der Elementpruefung braeuchte plotzlich ein
// Verzeichnis.
//
// Rechte, Lizenz und Audit liegen wie immer eine Ebene hoeher
// (FM\Ui\SchemaApi); hier steht nur, was eine Datei zu einem gueltigen
// Hintergrundbild macht.
declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/BackupStore.php';

final class SchemaBild
{
    /**
     * 4 MB. Der kleinste gemeinsame Nenner bei post_max_size ist 8 MB
     * (siehe CLAUDE.md, "Kleinster gemeinsamer Nenner beim Server") - die
     * Haelfte davon laesst Luft fuer den Rest des Formulars und die
     * Base64-Aufblaehung mancher Proxys.
     */
    const MAX_BYTES = 4194304;

    /** Unter 100 px ist kein Grundriss, ueber 8000 px ist keiner mehr lesbar. */
    const MIN_KANTE = 100;
    const MAX_KANTE = 8000;

    /**
     * Zugelassene Bildtypen. Geprueft wird ueber getimagesize() am INHALT,
     * nie an der Endung: Eine Datei heisst .png, weil jemand sie so genannt
     * hat.
     */
    const TYPEN = array(
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_JPEG => 'jpeg',
    );

    /** Content-Type der Auslieferung - fest aus dem erkannten Typ, nie aus dem Dateinamen. */
    const MIME = array('png' => 'image/png', 'jpeg' => 'image/jpeg');

    /** Endung auf der Platte. 'jpeg' heisst als Datei 'jpg'. */
    const ENDUNG = array('png' => 'png', 'jpeg' => 'jpg');

    /**
     * Ist diese hochgeladene Datei ein brauchbares Hintergrundbild?
     *
     * Reihenfolge nach Kosten: erst die Groesse (eine Zahl, die der
     * Aufrufer ohnehin hat), dann getimagesize() (liest die Datei), dann
     * Typ und Kantenlaengen. Ein 20-MB-Upload soll nicht erst durch den
     * Bildleser laufen.
     *
     * @return array{ok:bool,code:string,typ:string,w:int,h:int}
     */
    public static function pruefen(string $tmpPfad, int $groesse): array
    {
        $fehl = function (string $code): array {
            return array('ok' => false, 'code' => $code, 'typ' => '', 'w' => 0, 'h' => 0);
        };

        if ($groesse <= 0 || $groesse > self::MAX_BYTES) {
            return $fehl('gross');
        }
        if (!is_file($tmpPfad) || !is_readable($tmpPfad)) {
            return $fehl('lesen');
        }
        // getimagesize() meldet einen Fehler ueber false, nicht ueber eine
        // Ausnahme - und schreibt bei einer Nicht-Bilddatei eine Warnung ins
        // Log. Das @ unterdrueckt genau diese eine erwartete Warnung.
        $info = @getimagesize($tmpPfad);
        if (!is_array($info) || !isset($info[0], $info[1], $info[2])) {
            return $fehl('typ');
        }
        if (!isset(self::TYPEN[$info[2]])) {
            return $fehl('typ');
        }
        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w < self::MIN_KANTE || $h < self::MIN_KANTE
            || $w > self::MAX_KANTE || $h > self::MAX_KANTE) {
            return $fehl('masse');
        }
        return array('ok' => true, 'code' => '', 'typ' => self::TYPEN[$info[2]], 'w' => $w, 'h' => $h);
    }

    /**
     * Legt die geprueffte Datei unter einem Zufallsnamen in der
     * Standort-Ablage ab und liefert den blanken Dateinamen fuer
     * fm_schema.bild_datei - oder null, wenn das Schreiben scheitert.
     *
     * Kopiert statt verschoben: Der Aufrufer bekommt eine Datei aus
     * $_FILES, und move_uploaded_file() gaebe es im Test nicht. Beim
     * echten Upload raeumt PHP die temporaere Datei selbst ab.
     */
    public static function ablegen(BackupStore $bs, string $siteId, string $tmpPfad, string $typ): ?string
    {
        if (!isset(self::ENDUNG[$typ])) {
            return null;
        }
        $name = $bs->neuerSchemaBildName($siteId, self::ENDUNG[$typ]);
        $rel  = $bs->pfadSchemaBild($siteId, $name);
        if ($rel === '') {
            return null;
        }
        $voll = $bs->path($rel);
        if ($voll === '' || !@copy($tmpPfad, $voll)) {
            return null;
        }
        @chmod($voll, 0640);
        return $name;
    }

    /**
     * Entfernt eine Bilddatei. Ein unbekannter oder unstimmiger Name meldet
     * false statt zu werfen: Der einzige Aufrufer ist ein Aufraeumpfad
     * (Bildwechsel, Schema- oder Standortloeschung), und eine verwaiste
     * Datei ist ein kleinerer Schaden als ein abgebrochenes Loeschen.
     */
    public static function loeschen(BackupStore $bs, string $siteId, string $datei): bool
    {
        $rel = $bs->pfadSchemaBild($siteId, $datei);
        if ($rel === '') {
            return false;
        }
        $voll = $bs->path($rel);
        if ($voll === '' || !is_file($voll)) {
            return false;
        }
        return @unlink($voll);
    }
}
