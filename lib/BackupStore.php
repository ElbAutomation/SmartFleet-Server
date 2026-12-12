<?php
// Die Ablage der Standort-Daten - Backups heute, weitere Inhalte
// (Nutzerwunsch 2026-09-06: "wir werden Backups speichern und auch
// Projektdateien") kuenftig.
//
// Sie liegt im Webroot und wird per .htaccess gesperrt (Spec 6.5). Weil
// tokens.xml mitgesichert wird, enthaelt sie Auth-Token aller Standorte -
// die Dateinamen sind deshalb zufaellig, damit auch bei wirkungslosem
// .htaccess (Hoster mit AllowOverride None) nichts erratbar ist.
//
// Ob die Sperre wirkt, kann diese Klasse NICHT feststellen: dafuer braucht
// es einen Abruf ueber HTTP von aussen, und weder curl noch
// allow_url_fopen gehoeren zum kleinsten gemeinsamen Nenner. Den Nachweis
// fuehrt der Agent (siehe Task 9).
//
// Ablagehierarchie seit 2026-09-06 (Nutzerwunsch: "Standort -> Miniserver",
// ueber IDs statt Namen, "weil Namen sich aendern koennen"):
// <root>/<site_id>/ms<msno>/backups/<zufaelliger Name>.7z
// site_id ist bereits eine eindeutige, unveraenderliche Kennung
// (Store::newSiteId(): 'site:' + 16 Hexzeichen Zufall) - dieselbe, die auch
// die Datenbank als Primaerschluessel benutzt. msno ist die MS-Nummer, die
// das Client-Plugin je Miniserver mituebermittelt (fm_miniserver-
// Primaerschluessel zusammen mit site_id) - NICHT die Seriennummer der
// Hardware: Nutzerkorrektur 2026-09-06, ein Miniserver kann bei einem
// Defekt getauscht werden, seine Seriennummer haette die Backup-Historie
// dann unter einem NEUEN Ordner fortgesetzt, obwohl es fachlich derselbe
// Miniserver-Platz im selben Standort bleibt. msno bleibt dagegen stabil -
// es ist derselbe Schluessel, unter dem auch fm_backup/fm_miniserver den
// Miniserver ohnehin schon identifizieren.
// Aeltere Backups (vor diesem Umbau, bzw. vor der Umstellung von zip auf 7z
// am 2026-09-18) liegen weiterhin FLACH direkt unter
// <root>/<zufaelliger Name>.zip (oder .7z) - path() akzeptiert beide Formen
// und beide Endungen, es gibt keine Zwangsmigration bestehender Dateien
// (ein Verschieben waere ein Risiko fuer echte, bereits gesicherte Daten und
// keins wert: alte Dateien bleiben unter ihrem bisherigen Namen ganz normal
// auffindbar und loeschbar).

declare(strict_types=1);

namespace FM;

final class BackupStore
{
    /** @var string */
    private $root;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/\\');
    }

    public function ensure(): array
    {
        $out = array('ok' => false, 'htaccess' => false, 'canary' => '');

        if (!is_dir($this->root) && !@mkdir($this->root, 0750, true)) {
            return $out;
        }

        $ht = $this->root . '/.htaccess';
        if (!is_file($ht)) {
            // Beide Apache-Fassungen: 2.4 kennt Require, 2.2 nur Deny.
            // Ohne die IfModule-Klammern wirft die jeweils fremde
            // Direktive einen 500er.
            $inhalt = "# Backups: kein Zugriff ueber das Web.\n"
                    . "<IfModule mod_authz_core.c>\n"
                    . "  Require all denied\n"
                    . "</IfModule>\n"
                    . "<IfModule !mod_authz_core.c>\n"
                    . "  Order allow,deny\n"
                    . "  Deny from all\n"
                    . "</IfModule>\n";
            @file_put_contents($ht, $inhalt);
        }
        $out['htaccess'] = is_file($ht);

        // Der Kanarienvogel bleibt bestehen, wenn es ihn schon gibt - die
        // Pruef-URL im Sollzustand zeigt sonst ins Leere.
        $marker = $this->root . '/.canary';
        $canary = is_file($marker) ? trim((string)@file_get_contents($marker)) : '';
        if ($canary === '' || !is_file($this->root . '/' . $canary)) {
            $canary = 'canary-' . bin2hex(random_bytes(12)) . '.txt';
            @file_put_contents($this->root . '/' . $canary,
                "Diese Datei darf ueber das Web NICHT erreichbar sein.\n");
            @file_put_contents($marker, $canary);
        }
        $out['canary'] = $canary;
        $out['ok'] = is_dir($this->root) && $out['htaccess'];
        return $out;
    }

    public function newName(): string
    {
        return bin2hex(random_bytes(16)) . '.7z';
    }

    // Liefert den vollen Pfad - oder die leere Zeichenkette, wenn der Name
    // nicht genau der erwarteten Form entspricht. Alles andere waere ein
    // Weg aus dem Verzeichnis heraus. Akzeptiert sowohl einen flachen Namen
    // (alte Backups, siehe Klassenkommentar) als auch einen mehrstufigen
    // relativen Pfad (site_id/serial/backups/name.zip, neuerPfad()) - JEDES
    // "/"-getrennte Segment fuer sich wird gegen denselben sicheren
    // Zeichensatz geprueft.
    public function path(string $name): string
    {
        if ($name === '' || strpos($name, '..') !== false) {
            return '';
        }
        foreach (explode('/', $name) as $segment) {
            // Der erste Buchstabe jedes Segments muss alphanumerisch sein.
            // Damit fallen die Dateien heraus, die die Ablage ueberhaupt
            // erst schuetzen: .htaccess (die Sperre selbst) und .canary
            // (der Merker fuer den Selbsttest) - auf JEDER Ebene, nicht nur
            // an der Wurzel. Ohne diese Bedingung liesse path() beide durch
            // - remove('.htaccess') entfernte den Schutz, stream('.htaccess')
            // gaebe ihn heraus. Auch "." allein oder ein leeres Segment
            // (aus "//" oder einem fuehrenden/abschliessenden "/") sind so
            // ausgeschlossen.
            //
            // site_id traegt zusaetzlich einen Doppelpunkt ("site:xxxx"),
            // der deshalb im erlaubten Zeichensatz steht (anders als vorher,
            // wo er nicht vorkam).
            if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,189}\z/', $segment) !== 1) {
                return '';
            }
        }
        return $this->root . '/' . $name;
    }

    // Ein Pfadsegment auf einen sicheren Zeichensatz reduzieren - fuer
    // site_id, die als Verzeichnisname dient. Nicht dasselbe wie path()s
    // Pruefung (die weist ab), hier wird ERSETZT statt verworfen: site_id
    // kommt aus der eigenen Datenbank, nie direkt vom Agenten unvalidiert,
    // ein Ersetzen statt Ablehnen ist deshalb vertretbar und einfacher als
    // ein zweiter Fehlerpfad an dieser Stelle.
    private static function segment(string $s): string
    {
        $s = preg_replace('/[^A-Za-z0-9_.:-]/', '_', $s);
        return ($s === '') ? '_' : $s;
    }

    /**
     * Das Wurzelverzeichnis EINES Standorts innerhalb der Ablage - der
     * gemeinsame Ausgangspunkt fuer neuerPfad() (anlegen) und
     * removeSiteTree() (endgueltig loeschen).
     */
    public function siteRoot(string $siteId): string
    {
        return $this->path(self::segment($siteId));
    }

    /**
     * Das Wurzelverzeichnis EINES Miniservers innerhalb eines Standorts -
     * derselbe Zweig, den auch neuerPfad()/neuerProjektName() benutzen
     * (Nutzerwunsch: "beim Loeschen eines Miniservers soll ausnahmslos alles
     * geloescht werden" - siehe removeMiniserverTree()).
     */
    public function msRoot(string $siteId, int $msno): string
    {
        return $this->path(self::segment($siteId) . '/ms' . $msno);
    }

    /**
     * Baut EINEN neuen relativen Pfad fuer ein frisch abgeschlossenes
     * Backup, hierarchisch nach Standort und Miniserver (siehe
     * Klassenkommentar - msno, NICHT die Hardware-Seriennummer), und legt
     * das Zielverzeichnis gleich mit an - Backup::complete() schreibt
     * direkt danach per rename() hinein.
     */
    public function neuerPfad(string $siteId, int $msno): string
    {
        $rel = self::segment($siteId) . '/ms' . $msno . '/backups/' . bin2hex(random_bytes(16)) . '.7z';
        $voll = $this->path($rel);
        if ($voll !== '') {
            @mkdir(dirname($voll), 0750, true);
        }
        return $rel;
    }

    /**
     * Der FESTE relative Pfad, unter dem der Programmstand eines
     * Miniservers VOR 2026-09-13 abgelegt wurde - seither erhaelt jede
     * neue Version einen Zufallsnamen (neuerProjektName(), "so wie die
     * Backups auch", Nutzerwunsch). Lebt nur noch als Ruecksfall fort:
     * eine Zeile aus der Zeit davor hat noch kein dateiname-Feld (siehe
     * Migration 030), projekt-download.php faellt fuer sie hierauf
     * zurueck, statt eine Zwangsmigration bestehender Dateien zu
     * erzwingen. Reine Pfadberechnung ohne Seiteneffekt.
     */
    public function pfadProjekt(string $siteId, int $msno): string
    {
        return self::segment($siteId) . '/ms' . $msno . '/projekt/programm.Loxone';
    }

    /**
     * Baut EINEN neuen zufaelligen relativen Pfad fuer den aktuellen
     * Programmstand eines Miniservers, strukturgleich zu neuerPfad() bei
     * Backups - und legt das Zielverzeichnis gleich mit an (Projekt::
     * complete() schreibt direkt danach per rename() hinein). Anders als
     * bei Backups gibt es hier aber keine Generationen: die vorherige
     * Datei wird nach dem Ersetzen vom Aufrufer aufgeraeumt, sonst bliebe
     * sie unter ihrem alten Zufallsnamen fuer immer verwaist liegen.
     */
    public function neuerProjektName(string $siteId, int $msno): string
    {
        $rel = self::segment($siteId) . '/ms' . $msno . '/projekt/' . bin2hex(random_bytes(16)) . '.Loxone';
        $voll = $this->path($rel);
        if ($voll !== '') {
            @mkdir(dirname($voll), 0750, true);
        }
        return $rel;
    }

    /**
     * Wie neuerProjektName(), aber fuer eigene, vom Partner hochgeladene
     * Dateien - eigener Unterordner "custom/", damit automatische und
     * eigene Dateien beim Aufraeumen (removeSiteTree()/sizeOf()) zwar
     * gemeinsam, aber ohne Namenskollision erfasst werden.
     */
    public function neuerProjektCustomName(string $siteId, int $msno): string
    {
        $rel = self::segment($siteId) . '/ms' . $msno . '/projekt/custom/' . bin2hex(random_bytes(16)) . '.Loxone';
        $voll = $this->path($rel);
        if ($voll !== '') {
            @mkdir(dirname($voll), 0750, true);
        }
        return $rel;
    }

    /**
     * Derselbe feste Pfad wie pfadProjekt(), nur fuer die mitgesicherte
     * LoxAPP3.json (Nutzerwunsch 2026-09-12: "immer wenn auch die .loxone
     * aktualisiert wird ... wir brauchen sie spaeter noch") - liegt bewusst
     * im selben Ordner wie programm.Loxone, damit removeSiteTree() sie ohne
     * eigenen Code mit erfasst.
     */
    public function pfadProjektJson(string $siteId, int $msno): string
    {
        return self::segment($siteId) . '/ms' . $msno . '/projekt/LoxAPP3.json';
    }

    /**
     * Ein neuer Dateiname fuer das Hintergrundbild eines Systemschemas, und
     * das Verzeichnis dazu. Anders als neuerPfad()/neuerProjektName()
     * liefert diese Methode NUR den Dateinamen, nicht den relativen Pfad:
     * fm_schema.bild_datei haelt den blanken Namen, der Ort ergibt sich aus
     * der site_id. Ein Pfad in der Datenbankspalte waere ein zweiter Ort,
     * an dem die Ablagestruktur steht.
     *
     * "schema/" liegt UNTER dem Standort, nicht unter ms<n>/: Ein Schema des
     * Standorts gehoert zu keinem Geraet, und das Bild eines Geraeteschemas
     * soll einen Geraetetausch ueberleben - denselben Grund hat msno statt
     * Seriennummer im Backup-Zweig.
     */
    public function neuerSchemaBildName(string $siteId, string $endung): string
    {
        $name = bin2hex(random_bytes(16)) . '.' . $endung;
        $voll = $this->path(self::segment($siteId) . '/schema/' . $name);
        if ($voll !== '') {
            @mkdir(dirname($voll), 0750, true);
        }
        return $name;
    }

    /**
     * Der relative Pfad eines Schema-Hintergrundbildes, oder die leere
     * Zeichenkette, wenn der Name nicht genau die Form hat, die
     * neuerSchemaBildName() erzeugt. Reine Pfadberechnung ohne
     * Seiteneffekt, wie pfadProjekt().
     *
     * Geprueft wird streng gegen den Zufallsnamen und nicht bloss gegen
     * path()s allgemeinen Zeichensatz: Ein Dateiname aus einer
     * Datenbankzeile ist nicht vertrauenswuerdiger als einer aus einem
     * Request - er kam ueber dieselbe Strecke herein.
     */
    public function pfadSchemaBild(string $siteId, string $datei): string
    {
        if (preg_match('/\A[0-9a-f]{32}\.(png|jpg)\z/', $datei) !== 1) {
            return '';
        }
        return self::segment($siteId) . '/schema/' . $datei;
    }

    /**
     * Fester relativer Pfad fuer den Zwischenspeicher des geparsten
     * .Loxone-Projektmodells (Nutzerwunsch 2026-09-14: "die Erzeugung der
     * Dokumentation ist aufwendig ... soll gecached werden") - EIN
     * aktueller Stand je Miniserver, wird bei jeder Neuerzeugung
     * ueberschrieben, keine Generationen wie bei Backups. Reine
     * Pfadberechnung ohne Seiteneffekt, wie pfadProjekt().
     */
    public function pfadDokumentationCache(string $siteId, int $msno): string
    {
        return self::segment($siteId) . '/ms' . $msno . '/dokumentation/modell.json';
    }

    /**
     * Dokumentations-Vorschau (nur Hardware mit Bild und ihre Ein-/Ausgaenge,
     * ohne Zugangsdaten), bei der Auswertung einer Projektdatei geschrieben
     * (FM\ProjektAblage::vorschauBauen) - der Reiter liest nur noch sie,
     * keine Projektdatei mehr.
     */
    public function pfadDokumentationVorschau(string $siteId, int $msno): string
    {
        return self::segment($siteId) . '/ms' . $msno . '/dokumentation/vorschau.json';
    }

    public function remove(string $name): bool
    {
        $p = $this->path($name);
        if ($p === '' || !is_file($p)) {
            return false;
        }
        return @unlink($p);
    }

    /**
     * Loescht den GESAMTEN Ablagebaum eines Standorts rekursiv -
     * Nutzerwunsch 2026-09-06: "das Loeschen eines Standortes soll alle
     * Daten auf dem Laufwerk des Servers loeschen". Deckt damit automatisch
     * auch Dateien ab, die nie eine eigene fm_backup-Zeile hatten (z.B. eine
     * abgebrochene .part-Uebertragung) - das Verzeichnis verschwindet als
     * Ganzes, nicht Datei fuer Datei ueber die Datenbank.
     *
     * Betrifft NUR die neue, hierarchische Ablage (siteRoot()) - ein
     * ALTES, flach abgelegtes Backup dieses Standorts (vor diesem Umbau)
     * liegt ausserhalb dieses Baums und wird vom Aufrufer separat entfernt
     * (settings_standort_loeschen(): die bekannten fm_backup.name-Werte
     * VOR dem Loeschen der Datenbankzeile einsammeln und einzeln per
     * remove() entfernen).
     *
     * Liefert true, wenn das Verzeichnis danach nicht mehr existiert - auch
     * wenn es vorher schon fehlte ("nichts zu tun" ist kein Fehlschlag).
     */
    public function removeSiteTree(string $siteId): bool
    {
        return self::removeTree($this->siteRoot($siteId));
    }

    /**
     * Loescht den Ablagebaum EINES Miniservers rekursiv (Backups,
     * Projektdateien inkl. LoxAPP3.json, eigene hochgeladene Dateien,
     * angebrochene Uebertragungen - alles, was unter ms<msno>/ liegt) -
     * Nutzerwunsch: "beim Loeschen eines Miniservers soll ausnahmslos alles
     * geloescht werden, auch alle Dateien". Betrifft wie removeSiteTree()
     * NUR die neue, hierarchische Ablage; ein altes, FLACH abgelegtes Backup
     * dieses Miniservers (vor 2026-09-06) liegt ausserhalb dieses Baums und
     * wird vom Aufrufer separat entfernt (dieselbe fm_backup.name-Sammlung
     * wie bei settings_standort_loeschen()).
     */
    public function removeMiniserverTree(string $siteId, int $msno): bool
    {
        return self::removeTree($this->msRoot($siteId, $msno));
    }

    /**
     * Ablagebaum einer Nummer entfernen, wo der Aufrufer keine Konfiguration
     * zur Hand hat (Nummern, Store). Befund 2026-10-26 auf testapp: Das
     * Zusammenfuehren eines vorlaeufigen Miniservers (Nummern::lokalAufloesen,
     * Schritt 4) und "Gateway entfernen" (Store::deleteDevice) loeschten nur
     * die Datenbankzeilen - Projektdateien und Eigenbackups unter ms<n>/
     * blieben als Waisen liegen und zaehlten gegen das Speicherkontingent.
     * Ohne config.php (Tests) oder storage_dir: nichts.
     */
    public static function miniserverAblageEntfernen(string $siteId, int $msno): void
    {
        try {
            require_once __DIR__ . '/Config.php';
            $cfg = Config::load();
        } catch (\Throwable $e) {
            return;
        }
        if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
            return;
        }
        (new self($cfg['storage_dir']))->removeMiniserverTree($siteId, $msno);
    }

    /**
     * Abgleich Platte <-> Datenbank (Serveroptimierung M30): Ordner eines
     * Standorts ohne fm_site-Zeile und Ordner ms<n>, deren Nummer weder in
     * fm_miniserver noch in fm_nummer steht, sind Waisen. Geraete (LoxBerry,
     * Gateway) haben eine Nummer, aber keine fm_miniserver-Zeile - ihre
     * Eigenbackups liegen unter ms<Geraetenummer>; ms0 ist die Nummer des
     * Geraets im Altbestand ohne Nummerntabelle und bleibt immer.
     * Loeschen von Standort und Miniserver raeumt ihren Baum
     * ohnehin ganz ("ausnahmslos alles"), hier wird nur nachgeholt, was ein
     * frueherer Pfad liegen liess (Befund testapp 2026-10-26, siehe
     * miniserverAblageEntfernen()). Entfernt wird nur, was seit 24 h
     * unveraendert ist und auf das keine fm_backup-Zeile mehr zeigt; alles
     * andere wird nur protokolliert. Nur Ordner mit der Form von
     * Store::newSiteId(), alte flache Backups an der Wurzel bleiben unberuehrt.
     *
     * @return array{entfernt:int, bytes:int, done:bool}
     */
    public function waisenRaeumen(\PDO $pdo, int $now, float $deadline): array
    {
        $aus = array('entfernt' => 0, 'bytes' => 0, 'done' => true);
        $ordner = @scandir($this->root);
        if ($ordner === false) {
            return $aus;
        }
        $sites = array_flip($pdo->query('SELECT id FROM fm_site')->fetchAll(\PDO::FETCH_COLUMN));
        $ms = array();
        foreach (array('fm_miniserver', 'fm_nummer') as $tabelle) {
            foreach ($pdo->query('SELECT site_id, msno FROM ' . $tabelle)->fetchAll(\PDO::FETCH_NUM) as $r) {
                $ms[$r[0] . '/' . (int)$r[1]] = true;
            }
        }
        $bk = array();
        foreach ($pdo->query('SELECT DISTINCT site_id, msno FROM fm_backup')->fetchAll(\PDO::FETCH_NUM) as $r) {
            $bk[$r[0]] = true;
            $bk[$r[0] . '/' . (int)$r[1]] = true;
        }
        foreach ($ordner as $siteId) {
            if (preg_match('/\Asite:[0-9a-f]{16}\z/', $siteId) !== 1 || !is_dir($this->root . '/' . $siteId)) {
                continue;
            }
            if (microtime(true) >= $deadline) {
                $aus['done'] = false;
                return $aus;
            }
            if (!isset($sites[$siteId])) {
                $this->waiseEntfernen($this->siteRoot($siteId), $siteId, isset($bk[$siteId]), $now, $aus);
                continue;
            }
            foreach ((array)@scandir($this->root . '/' . $siteId) as $sub) {
                if (preg_match('/\Ams([0-9]{1,9})\z/', (string)$sub, $m) !== 1 || (int)$m[1] === 0
                    || isset($ms[$siteId . '/' . (int)$m[1]])) {
                    continue;
                }
                $dir = $this->msRoot($siteId, (int)$m[1]);
                if (is_dir($dir)) {
                    $this->waiseEntfernen($dir, $siteId . '/' . $sub, isset($bk[$siteId . '/' . (int)$m[1]]), $now, $aus);
                }
            }
        }
        return $aus;
    }

    private function waiseEntfernen(string $dir, string $name, bool $backupZeilen, int $now, array &$aus): void
    {
        $bytes = 0;
        $dateien = 0;
        $juengste = (int)@filemtime($dir);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $datei) {
            $bytes += (int)$datei->getSize();
            $dateien++;
            $juengste = max($juengste, (int)$datei->getMTime());
        }
        if ($backupZeilen) {
            error_log('fm ablage: verwaister Ordner ' . $name . ' bleibt, fm_backup zeigt noch hinein (' . $dateien . ' Dateien, ' . $bytes . ' B)');
            return;
        }
        if ($juengste > $now - 86400) {
            return;
        }
        if (self::removeTree($dir)) {
            $aus['entfernt']++;
            $aus['bytes'] += $bytes;
            error_log('fm ablage: verwaister Ordner ' . $name . ' entfernt (' . $dateien . ' Dateien, ' . $bytes . ' B)');
        }
    }

    /**
     * Gemeinsamer Kern von removeSiteTree()/removeMiniserverTree() - beide
     * loeschen nur einen ANDEREN Wurzelpfad, die eigentliche rekursive
     * Loeschung ist identisch. Liefert true, wenn das Verzeichnis danach
     * nicht mehr existiert - auch wenn es vorher schon fehlte ("nichts zu
     * tun" ist kein Fehlschlag).
     */
    private static function removeTree(string $dir): bool
    {
        if ($dir === '' || !is_dir($dir)) {
            return true;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $datei) {
            if ($datei->isDir()) {
                @rmdir($datei->getPathname());
            } else {
                @unlink($datei->getPathname());
            }
        }
        @rmdir($dir);
        return !is_dir($dir);
    }

    /**
     * Summe aller Dateigroessen im gesamten Ablagebaum EINES Standorts -
     * unabhaengig davon, was darin liegt (Backups heute, Projektdateien
     * kuenftig, siehe Klassenkommentar). Grundlage fuer FM\Storage
     * (Speichergrenze je Standort). Ein fehlendes Verzeichnis liefert 0,
     * kein Fehler - derselbe Fall wie bei removeSiteTree().
     */
    public function sizeOf(string $siteId): int
    {
        $dir = $this->siteRoot($siteId);
        if ($dir === '' || !is_dir($dir)) {
            return 0;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        $summe = 0;
        foreach ($it as $datei) {
            if ($datei->isFile()) {
                $summe += $datei->getSize();
            }
        }
        return $summe;
    }

    // Streamt eine Datei zum Aufrufer. Der Aufrufer verantwortet die
    // Anmeldung - diese Klasse prueft sie NICHT. Der oeffentliche
    // Download-Endpunkt entsteht deshalb erst mit der Partner-UI.
    public function stream(string $name): bool
    {
        $p = $this->path($name);
        if ($p === '' || !is_file($p)) {
            return false;
        }
        $fh = @fopen($p, 'rb');
        if ($fh === false) {
            return false;
        }
        while (!feof($fh)) {
            $b = fread($fh, 65536);
            if ($b === false) {
                break;
            }
            echo $b;
        }
        fclose($fh);
        return true;
    }
}
