<?php
// Ablage der automatischen Projektdatei: versiegelt fuer den Tresor oder
// gar nicht (Spec 2026-10-20-projektdatei-verschluesselung-design.md).
//
// Jede neue Projektdatei liegt ab dem ersten Upload-Stueck verschluesselt
// (FM\Chiffrat) unter einem zufaelligen Dateischluessel K. K steht offen
// in fm_ms_projekt.schluessel_offen, bis die Auswertung fertig ist
// (Chartkatalog, Elementpruefung, Dokumentations-Vorschau), danach nur
// noch fuer den Tresor versiegelt (schluessel_tresor) - oder, ohne Tresor,
// gar nicht mehr: dann wird die Datei geloescht und nur die Zeile mit
// sha256 und Metadaten bleibt (abgelegt = 0).
//
// Altbestand (Klartext von vor Migration 073) hat beides NULL und wird wie
// bisher gelesen, bis altbestandUmstellen() ihn im Poll verschluesselt oder,
// ohne Tresor, loescht (Nutzerwunsch 2026-10-21, ersetzt Entscheidung 8).
declare(strict_types=1);

namespace FM;

use PDO;
use Throwable;

require_once __DIR__ . '/B64.php';
require_once __DIR__ . '/Datei.php';
require_once __DIR__ . '/Chiffrat.php';
require_once __DIR__ . '/Siegel.php';

final class ProjektAblage
{
    /** Laenger als einen Tag offen: Auswertung abbrechen, K nicht laenger offen halten. */
    const AUSWERTUNG_MAX = 86400;
    /** Hoechstens eine automatische Neuanforderung je Miniserver und Tag. */
    const NEU_PAUSE = 86400;
    /**
     * Form der Vorschau-Datei oder Lesart der Projektdatei; bei Aenderung
     * erhoehen, dann wird sie neu gebaut (2: doppelte Attribute lesbar, eine
     * abgelegte Fehlermeldung "Attribute ... redefined" gilt nicht mehr).
     */
    const VORSCHAU_VERSION = 2;
    /** Ab diesem Alter gilt ein liegengebliebener Bau-Marker als Abbruch (Zeitgrenze 30 s mit Reserve). */
    const VORSCHAU_LAUF_MAX = 120;

    /** @var string|null Test-Haken: Lizenzstufe statt der des Partners. */
    public static $stufe = null;
    /** @var string|null Test-Haken: Matrixdatei. */
    public static $matrixPfad = null;
    /** @var string|null Test-Haken: Signer der Matrix. */
    public static $signerPub = null;

    // ---- Tresor --------------------------------------------------------------

    /** Lizenz 'tresor' oder 'projekt', Tresor am Standort mit gueltiger Signatur, Versiegeln moeglich. */
    public static function tresorAktiv(PDO $pdo, string $siteId): bool
    {
        require_once __DIR__ . '/Lizenz.php';
        require_once __DIR__ . '/Ed.php';
        require_once __DIR__ . '/Vault.php';
        $tier = self::$stufe !== null ? self::$stufe : Lizenz::stufeDesPartners($pdo);
        $pfad = self::$matrixPfad !== null ? self::$matrixPfad : Lizenz::STANDARD_PFAD;
        // Funktion 'projekt' genuegt: ohne 'tresor' laesst sich der Tresor
        // nur fuer die Verschluesselung der Projektdateien einrichten.
        if (!Lizenz::hat($tier, 'tresor', $pfad, self::$signerPub) && !Lizenz::hat($tier, 'projekt', $pfad, self::$signerPub)) {
            return false;
        }
        return Vault::oeffentlichGeprueft($pdo, $siteId) !== null && Siegel::verfuegbar();
    }

    /**
     * Versiegelt K fuer den Tresor des Standorts.
     *
     * @return array{0:string,1:int}|null [Siegel, key_version] oder null ohne aktiven Tresor
     */
    public static function versiegeln(PDO $pdo, string $siteId, string $k): ?array
    {
        if (!self::tresorAktiv($pdo, $siteId)) {
            return null;
        }
        $t = Vault::oeffentlichGeprueft($pdo, $siteId);
        try {
            return array(Siegel::versiegeln((string)$t['enc_pub'], B64::encode($k)), (int)$t['key_version']);
        } catch (Throwable $e) {
            error_log('fm projekt: versiegeln fehlgeschlagen: ' . $e->getMessage());
            return null;
        }
    }

    /** K aus seiner base64url-Form, oder null. */
    public static function schluessel($b64): ?string
    {
        if (!is_string($b64) || $b64 === '') {
            return null;
        }
        try {
            $k = B64::decode($b64);
        } catch (Throwable $e) {
            return null;
        }
        return strlen($k) === Chiffrat::SCHLUESSEL ? $k : null;
    }

    // ---- Lesen -----------------------------------------------------------------

    /**
     * Wie und ob der Server eine abgelegte Projektdatei selbst lesen kann.
     * $row braucht dateiname, schluessel_offen, schluessel_tresor, abgelegt.
     *
     * @return array{zustand:string,pfad:string,datei:string}
     *   zustand: 'klartext' (Altbestand), 'offen' (verschluesselt, K offen),
     *   'versiegelt' (nur noch mit dem Tresor), 'fehlt' (nicht abgelegt oder
     *   Datei weg). pfad ist der lesbare Pfad (Datei oder fmenc-URI), sonst ''.
     */
    public static function lesepfad(BackupStore $bs, string $siteId, int $msno, array $row): array
    {
        $name = isset($row['dateiname']) && $row['dateiname'] !== null && $row['dateiname'] !== ''
            ? (string)$row['dateiname'] : $bs->pfadProjekt($siteId, $msno);
        $datei = $bs->path($name);
        $leer = array('zustand' => 'fehlt', 'pfad' => '', 'datei' => $datei);
        if ((isset($row['abgelegt']) && (int)$row['abgelegt'] === 0) || $datei === '' || !is_file($datei)) {
            return $leer;
        }
        $k = self::schluessel($row['schluessel_offen'] ?? null);
        if ($k !== null) {
            return array('zustand' => 'offen', 'pfad' => ChiffratStrom::uri($datei, $k), 'datei' => $datei);
        }
        $versiegelt = isset($row['schluessel_tresor']) && $row['schluessel_tresor'] !== null && $row['schluessel_tresor'] !== '';
        if ($versiegelt || Chiffrat::ist($datei)) {
            return array('zustand' => 'versiegelt', 'pfad' => '', 'datei' => $datei);
        }
        return array('zustand' => 'klartext', 'pfad' => $datei, 'datei' => $datei);
    }

    /**
     * Was die Oberflaeche in der Spalte "Ablage" zeigt: 'verschluesselt'
     * (versiegelt abgelegt), 'altbestand' (Klartext von frueher) oder
     * 'keine' (nur ausgewertet, oder ohne Tresor noch in der Auswertung).
     */
    public static function ablage(BackupStore $bs, string $siteId, int $msno, array $row): string
    {
        $l = self::lesepfad($bs, $siteId, $msno, $row);
        if ($l['zustand'] === 'klartext') {
            return 'altbestand';
        }
        if ($l['zustand'] === 'fehlt') {
            return 'keine';
        }
        return isset($row['schluessel_tresor']) && $row['schluessel_tresor'] !== null && $row['schluessel_tresor'] !== ''
            ? 'verschluesselt' : 'keine';
    }

    /** Zeile der automatischen Projektdatei mit allen Spalten der Ablage, oder null. */
    public static function zeile(PDO $pdo, string $siteId, int $msno): ?array
    {
        $st = $pdo->prepare('SELECT * FROM fm_ms_projekt WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $r : null;
    }

    // ---- Neuanforderung ----------------------------------------------------------

    /**
     * Bittet das Gateway, die Projektdatei erneut zu senden (Auftrag
     * projekt_neu, den Plugin und Gateway-Firmware schon kennen), weil der
     * Server sie fuer eine Neuauswertung braucht, aber nicht mehr lesen kann.
     * Ohne $erzwingen hoechstens einmal je $stand (etwa ein Baustand des
     * Chartkatalogs) und je NEU_PAUSE - der Elementkatalog aendert sich mit
     * jeder Analyse, ohne die Bremse ginge bei jedem Stand jede Datei neu
     * durchs Netz.
     */
    public static function neuAnfordern(PDO $pdo, string $siteId, int $msno, string $stand, int $now, bool $erzwingen = false, ?int $von = null): bool
    {
        $z = self::zeile($pdo, $siteId, $msno);
        if ($z === null) {
            return false;
        }
        if (!$erzwingen) {
            if ((string)($z['neu_angefordert_stand'] ?? '') === $stand) {
                return false;
            }
            $at = isset($z['neu_angefordert_at']) ? (int)$z['neu_angefordert_at'] : 0;
            if ($at > 0 && $now >= $at && $now - $at < self::NEU_PAUSE) {
                return false;
            }
        }
        $pdo->prepare('UPDATE fm_ms_projekt SET neu_noetig = 1, neu_angefordert_at = ?, neu_angefordert_stand = ? WHERE site_id = ? AND msno = ?')
            ->execute(array($now, substr($stand, 0, 32), $siteId, $msno));
        require_once __DIR__ . '/Store.php';
        $idem = substr(hash('sha256', $siteId . '|projekt_neu|' . $msno . '|' . intdiv($now, 60)), 0, 32);
        (new Store($pdo))->addJob($siteId, 'projekt_neu', array('msno' => $msno), $idem, $now, $von);
        return true;
    }

    /**
     * Nach "Tresor einrichten": jede ausgewertete, aber nicht abgelegte
     * Projektdatei des Standorts neu anfordern, damit sie versiegelt
     * abgelegt wird.
     */
    public static function nachTresorEinrichten(PDO $pdo, string $siteId, int $now): int
    {
        $st = $pdo->prepare('SELECT msno FROM fm_ms_projekt WHERE site_id = ? AND abgelegt = 0');
        $st->execute(array($siteId));
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $msno) {
            if (self::neuAnfordern($pdo, $siteId, (int)$msno, 'tresor', $now, true)) {
                $n++;
            }
        }
        return $n;
    }

    // ---- Tresor entfernen ---------------------------------------------------------

    /**
     * Nach "Tresor entfernen" (auch vor einem Neuanlegen nach verlorenem
     * Masterpasswort): Was nur der alte Tresor oeffnen konnte, ist
     * unlesbar und wird geloescht. Die Zeilen der automatischen Dateien
     * bleiben mit abgelegt = 0 stehen (Version, Datum, Systemwerte),
     * eigene Projektdateien verschwinden ganz (Entscheidung 13).
     */
    public static function nachTresorEntfernt(PDO $pdo, BackupStore $bs, string $siteId): array
    {
        $a = 0;
        $st = $pdo->prepare('SELECT msno, dateiname, schluessel_offen FROM fm_ms_projekt WHERE site_id = ? AND schluessel_tresor IS NOT NULL');
        $st->execute(array($siteId));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // Laeuft die Auswertung noch (K offen), bleibt die Datei bis zu
            // deren Abschluss liegen; abschliessen() findet dann keinen
            // Tresor mehr und loescht sie selbst.
            if (self::schluessel($r['schluessel_offen']) === null && $r['dateiname'] !== null && $r['dateiname'] !== '') {
                $bs->remove((string)$r['dateiname']);
                $pdo->prepare('UPDATE fm_ms_projekt SET abgelegt = 0 WHERE site_id = ? AND msno = ?')
                    ->execute(array($siteId, (int)$r['msno']));
                $a++;
            }
            $pdo->prepare('UPDATE fm_ms_projekt SET schluessel_tresor = NULL, key_version = NULL WHERE site_id = ? AND msno = ?')
                ->execute(array($siteId, (int)$r['msno']));
        }
        $e = 0;
        $st = $pdo->prepare('SELECT id, dateiname FROM fm_ms_projekt_custom WHERE site_id = ? AND schluessel_tresor IS NOT NULL');
        $st->execute(array($siteId));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $bs->remove((string)$r['dateiname']);
            $pdo->prepare('DELETE FROM fm_ms_projekt_custom WHERE id = ?')->execute(array($r['id']));
            $e++;
        }
        return array($a, $e);
    }

    // ---- Auswertung -----------------------------------------------------------------

    /**
     * Im Poll des Standorts: treibt die Auswertung EINER offenen Projektdatei
     * um hoechstens einen schweren Schritt voran (Katalog bauen, Elemente
     * pruefen, Vorschau) und schliesst sie ab, wenn nichts mehr zu tun ist.
     * Ein Schritt liest die ganze Datei und kostet Sekunden - mehrere davon
     * in einem Poll waeren das Zeitlimit. Fail-open beim Aufrufer.
     */
    public static function imPoll(PDO $pdo, array $cfg, string $siteId, int $now): string
    {
        if (!isset($cfg['storage_dir']) || !is_string($cfg['storage_dir']) || $cfg['storage_dir'] === '') {
            return 'keine_ablage';
        }
        $st = $pdo->prepare("SELECT * FROM fm_ms_projekt WHERE site_id = ? AND auswertung = 'offen' ORDER BY auswertung_seit ASC LIMIT 1");
        $st->execute(array($siteId));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $bs = new BackupStore($cfg['storage_dir']);
        if (!$row) {
            return self::altbestandUmstellen($pdo, $bs, $siteId);
        }
        $msno = (int)$row['msno'];
        $seit = isset($row['auswertung_seit']) ? (int)$row['auswertung_seit'] : 0;
        if ($seit > 0 && $now - $seit > self::AUSWERTUNG_MAX) {
            self::abschliessen($pdo, $bs, $siteId, $msno, $now, 'zeit');
            return 'abgebrochen';
        }
        $l = self::lesepfad($bs, $siteId, $msno, $row);
        if ($l['pfad'] === '') {
            self::abschliessen($pdo, $bs, $siteId, $msno, $now, 'datei');
            return 'abgebrochen';
        }

        require_once __DIR__ . '/Lizenz.php';
        require_once __DIR__ . '/Chart.php';
        require_once __DIR__ . '/ChartKatalog.php';
        require_once __DIR__ . '/ElementAnalyse.php';
        if (Chart::erlaubt(self::$stufe !== null ? self::$stufe : Lizenz::stufeDesPartners($pdo))) {
            if (ChartKatalog::zustand($pdo, $cfg, $siteId, $msno) === 'bauen') {
                $g = ChartKatalog::bauGedrosselt($pdo, $cfg, $siteId, $msno, $now);
                if ($g === null) {
                    // Dieselbe Reihenfolge wie Ui\ChartsApi: Riegel vor dem Bau.
                    ChartKatalog::bauVermerken($pdo, $cfg, $siteId, $msno, 'abbruch', $now);
                    $bau = ChartKatalog::bauen($pdo, $cfg, $siteId, $msno, $now);
                    if ($bau['status'] !== 'laeuft') {
                        ChartKatalog::bauVermerken($pdo, $cfg, $siteId, $msno, $bau['status'], $now);
                    }
                    try {
                        ElementAnalyse::nachBau($pdo, $cfg, $siteId, $msno, $bau, $now);
                    } catch (Throwable $e) {
                        error_log('fm projekt: Elementanalyse nach dem Bau: ' . $e->getMessage());
                    }
                    return 'katalog';
                }
                if ($g === 'abbruch') {
                    return 'katalog_laeuft';
                }
                // parse/zuordnung/leer: fuer diese Datei endgueltig.
            }
            if (ElementAnalyse::pruefenAnstossen($pdo, $cfg, $siteId, $msno, $now) !== -1) {
                return 'elemente';
            }
        }
        if (!self::vorschauAktuell($bs, $siteId, $msno, (string)$row['sha256'])) {
            self::vorschauBauen($bs, $siteId, $msno, (string)$row['sha256'], $l['pfad']);
            return 'vorschau';
        }
        self::abschliessen($pdo, $bs, $siteId, $msno, $now, null);
        return 'fertig';
    }

    /**
     * Beendet die Auswertung: K offen loeschen; mit Tresor bleibt die Datei
     * versiegelt liegen, ohne Tresor wird sie geloescht (Entscheidung 7).
     */
    public static function abschliessen(PDO $pdo, BackupStore $bs, string $siteId, int $msno, int $now, ?string $fehler): void
    {
        $z = self::zeile($pdo, $siteId, $msno);
        if ($z === null) {
            return;
        }
        $siegel = isset($z['schluessel_tresor']) && $z['schluessel_tresor'] !== null && $z['schluessel_tresor'] !== '';
        $k = self::schluessel($z['schluessel_offen'] ?? null);
        if ($siegel && !self::tresorAktiv($pdo, $siteId)) {
            // Tresor inzwischen entfernt: das alte Siegel oeffnet nichts mehr.
            $siegel = false;
        }
        $version = isset($z['key_version']) ? $z['key_version'] : null;
        $cipher = $siegel ? (string)$z['schluessel_tresor'] : null;
        if (!$siegel && $k !== null) {
            $s = self::versiegeln($pdo, $siteId, $k);
            if ($s !== null) {
                list($cipher, $version) = $s;
                $siegel = true;
            }
        }
        if ($siegel) {
            $pdo->prepare('UPDATE fm_ms_projekt SET schluessel_offen = NULL, schluessel_tresor = ?, key_version = ?, auswertung = ?, '
                . 'auswertung_fehler = ?, abgelegt = 1 WHERE site_id = ? AND msno = ?')
                ->execute(array($cipher, $version, $fehler === null ? 'fertig' : 'fehler', $fehler, $siteId, $msno));
            return;
        }
        $name = isset($z['dateiname']) && $z['dateiname'] !== null ? (string)$z['dateiname'] : '';
        $abgelegt = (int)$z['abgelegt'];
        if ($name !== '' && $k !== null) {
            $bs->remove($name);
            $abgelegt = 0;
        } elseif ($name === '' || !is_file($bs->path($name))) {
            $abgelegt = 0;
        }
        $pdo->prepare('UPDATE fm_ms_projekt SET schluessel_offen = NULL, schluessel_tresor = NULL, key_version = NULL, '
            . 'auswertung = ?, auswertung_fehler = ?, abgelegt = ? WHERE site_id = ? AND msno = ?')
            ->execute(array($fehler === null ? 'fertig' : 'fehler', $fehler, $abgelegt, $siteId, $msno));
    }

    /** Auswertungen, deren Gateway nicht mehr pollt: nach AUSWERTUNG_MAX trotzdem abschliessen. */
    public static function aufraeumen(PDO $pdo, BackupStore $bs, int $now): int
    {
        $st = $pdo->prepare("SELECT site_id, msno FROM fm_ms_projekt WHERE auswertung = 'offen' AND auswertung_seit < ? LIMIT 20");
        $st->execute(array($now - self::AUSWERTUNG_MAX));
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            self::abschliessen($pdo, $bs, (string)$r['site_id'], (int)$r['msno'], $now, 'zeit');
            $n++;
        }
        return $n;
    }

    // ---- Altbestand umstellen -------------------------------------------------------------

    /**
     * Klartext von vor Migration 073 (Nutzerwunsch 2026-10-21, ersetzt
     * Entscheidung 8): Bis zur naechsten Version liegen gelassen, laege er
     * bei einem unveraenderten Programm fuer immer offen da und liesse sich
     * ohne Masterpasswort laden. Je Aufruf hoechstens ein schwerer Schritt
     * wie in imPoll(): erst die Vorschau aus dem Klartext, dann mit Tresor
     * verschluesseln und versiegeln, ohne Tresor loeschen wie eine neue
     * Datei nach der Auswertung. Eigene Projektdateien ebenso, ohne Tresor
     * verschwinden sie ganz (wie nach "Tresor entfernen"). Hat der Standort
     * einen Tresor, der gerade nicht versiegeln kann (Lizenz, kein AES-CTR),
     * bleibt der Klartext liegen - loeschen hiesse dort Daten verlieren, die
     * der Tresor eigentlich halten soll.
     */
    public static function altbestandUmstellen(PDO $pdo, BackupStore $bs, string $siteId): string
    {
        // Billig zuerst: Ohne Kandidaten gibt es nichts umzustellen, und der
        // Tresor muss gar nicht erst geprueft werden. Das ist nach der
        // Umstellung der Dauerzustand - bis 1.6.3 kostete jeder Poll trotzdem
        // Lizenz- und Tresorpruefung samt Signatur (Serveroptimierung M7).
        $k = $pdo->prepare('SELECT 1 FROM fm_ms_projekt WHERE site_id = ? AND abgelegt = 1 AND schluessel_tresor IS NULL '
            . "AND schluessel_offen IS NULL AND auswertung <> 'offen' LIMIT 1");
        $k->execute(array($siteId));
        $kandidat = $k->fetchColumn() !== false;
        if (!$kandidat) {
            $k = $pdo->prepare('SELECT 1 FROM fm_ms_projekt_custom WHERE site_id = ? AND schluessel_tresor IS NULL LIMIT 1');
            $k->execute(array($siteId));
            $kandidat = $k->fetchColumn() !== false;
        }
        if (!$kandidat) {
            return 'nichts';
        }
        $aktiv = self::tresorAktiv($pdo, $siteId);
        if (!$aktiv && Vault::oeffentlichGeprueft($pdo, $siteId) !== null) {
            return 'nichts';
        }
        $st = $pdo->prepare('SELECT * FROM fm_ms_projekt WHERE site_id = ? AND abgelegt = 1 AND schluessel_tresor IS NULL '
            . "AND schluessel_offen IS NULL AND auswertung <> 'offen' ORDER BY msno");
        $st->execute(array($siteId));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $msno = (int)$row['msno'];
            $l = self::lesepfad($bs, $siteId, $msno, $row);
            if ($l['zustand'] !== 'klartext') {
                continue;
            }
            $name = isset($row['dateiname']) && $row['dateiname'] !== null && $row['dateiname'] !== ''
                ? (string)$row['dateiname'] : $bs->pfadProjekt($siteId, $msno);
            $sha = (string)$row['sha256'];
            // Ohne Schreibrecht kaeme die Vorschau nie an; dann nicht bei
            // jedem Poll neu bauen, sondern gleich weiter.
            if (self::vorschauLaden($bs, $siteId, $msno, $sha) === null
                && self::vorschauBauen($bs, $siteId, $msno, $sha, $l['pfad']) !== null) {
                return 'alt_vorschau';
            }
            if ($aktiv) {
                $neu = $bs->neuerProjektName($siteId, $msno);
                $siegel = self::verschluesseln($pdo, $bs, $siteId, $l['datei'], $neu);
                if ($siegel === null) {
                    error_log('fm projekt: Altbestand nicht verschluesselt: ' . $siteId . ' ms' . $msno);
                    return 'alt_fehler';
                }
                // Bedingung auf den alten Stand: Kam inzwischen eine neue
                // Version, gilt deren Zeile, und die Kopie ist ueberfluessig.
                $u = $pdo->prepare('UPDATE fm_ms_projekt SET dateiname = ?, schluessel_tresor = ?, key_version = ? '
                    . 'WHERE site_id = ? AND msno = ? AND sha256 = ? AND schluessel_tresor IS NULL AND schluessel_offen IS NULL');
                $u->execute(array($neu, $siegel[0], $siegel[1], $siteId, $msno, $sha));
                if ($u->rowCount() !== 1) {
                    $bs->remove($neu);
                    return 'nichts';
                }
                $bs->remove($name);
                return 'alt_versiegelt';
            }
            $u = $pdo->prepare('UPDATE fm_ms_projekt SET abgelegt = 0 '
                . 'WHERE site_id = ? AND msno = ? AND sha256 = ? AND schluessel_tresor IS NULL AND schluessel_offen IS NULL');
            $u->execute(array($siteId, $msno, $sha));
            if ($u->rowCount() === 1) {
                $bs->remove($name);
            }
            return 'alt_geloescht';
        }

        $st = $pdo->prepare('SELECT id, msno, dateiname FROM fm_ms_projekt_custom WHERE site_id = ? AND schluessel_tresor IS NULL '
            . 'ORDER BY hochgeladen_at');
        $st->execute(array($siteId));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pfad = $bs->path((string)$r['dateiname']);
            if ($pfad === '' || !is_file($pfad) || Chiffrat::ist($pfad)) {
                continue;
            }
            if ($aktiv) {
                $neu = $bs->neuerProjektCustomName($siteId, (int)$r['msno']);
                $siegel = self::verschluesseln($pdo, $bs, $siteId, $pfad, $neu);
                if ($siegel === null) {
                    error_log('fm projekt: eigene Projektdatei nicht verschluesselt: ' . $siteId . ' ' . $r['id']);
                    return 'alt_fehler';
                }
                $u = $pdo->prepare('UPDATE fm_ms_projekt_custom SET dateiname = ?, schluessel_tresor = ?, key_version = ? '
                    . 'WHERE id = ? AND dateiname = ? AND schluessel_tresor IS NULL');
                $u->execute(array($neu, $siegel[0], $siegel[1], $r['id'], $r['dateiname']));
                if ($u->rowCount() !== 1) {
                    $bs->remove($neu);
                    return 'nichts';
                }
                $bs->remove((string)$r['dateiname']);
                return 'alt_eigene_versiegelt';
            }
            $u = $pdo->prepare('DELETE FROM fm_ms_projekt_custom WHERE id = ? AND dateiname = ? AND schluessel_tresor IS NULL');
            $u->execute(array($r['id'], $r['dateiname']));
            if ($u->rowCount() === 1) {
                $bs->remove((string)$r['dateiname']);
            }
            return 'alt_eigene_geloescht';
        }
        return 'nichts';
    }

    /**
     * Klartext $quelle unter neuem K nach $ziel (Name in der Ablage) und K
     * fuer den Tresor versiegeln. Geprueft wird ueber den entschluesselten
     * Strom gegen die Quelle, bevor jemand die Quelle loescht.
     *
     * @return array{0:string,1:int}|null [Siegel, key_version]
     */
    private static function verschluesseln(PDO $pdo, BackupStore $bs, string $siteId, string $quelle, string $ziel): ?array
    {
        $pfad = $bs->path($ziel);
        $k = Chiffrat::neuerSchluessel();
        $siegel = self::versiegeln($pdo, $siteId, $k);
        if ($pfad === '' || $siegel === null || !Chiffrat::ausKlartext($quelle, $pfad, $k)) {
            return null;
        }
        if (Chiffrat::sha256($pfad, $k) !== hash_file('sha256', $quelle)) {
            $bs->remove($ziel);
            return null;
        }
        return $siegel;
    }

    // ---- Dokumentations-Vorschau ---------------------------------------------------------

    public static function vorschauLaden(BackupStore $bs, string $siteId, int $msno, string $sha256): ?array
    {
        $p = $bs->path($bs->pfadDokumentationVorschau($siteId, $msno));
        if ($p === '' || !is_file($p)) {
            return null;
        }
        $j = json_decode((string)@file_get_contents($p), true);
        if (!is_array($j) || ($j['v'] ?? null) !== self::VORSCHAU_VERSION || ($j['sha256'] ?? null) !== $sha256) {
            return null;
        }
        return $j;
    }

    private static function vorschauAktuell(BackupStore $bs, string $siteId, int $msno, string $sha256): bool
    {
        return self::vorschauLaden($bs, $siteId, $msno, $sha256) !== null;
    }

    /**
     * Baut die Vorschau (nur Hardware mit Bild und ihre Ein-/Ausgaenge, siehe
     * Ui\Dokumentation::vorschauAus) aus einer lesbaren Projektdatei und legt
     * sie als JSON ab. Ein Lesefehler wird mit abgelegt, ohne den
     * Dateiauszug - der koennte ein Passwort-Attribut enthalten.
     *
     * Riegel wie ChartKatalog::bauVermerken('abbruch'): Vor dem Bau liegt
     * neben der Vorschau ein Marker mit sha256 und Zeit. Einen Fatal (Speicher,
     * Zeitgrenze) faengt kein catch - ohne Marker baute jeder Poll dieselbe
     * Datei neu, scheiterte wieder, und das Gateway bekaeme keine Antwort mehr.
     * Steht der Marker beim naechsten Versuch noch fuer dieselbe Datei und ist
     * aelter als VORSCHAU_LAUF_MAX, wird der Abbruch als Fehler abgelegt.
     */
    public static function vorschauBauen(BackupStore $bs, string $siteId, int $msno, string $sha256, string $pfad): ?array
    {
        $ziel = $bs->path($bs->pfadDokumentationVorschau($siteId, $msno));
        if ($ziel === '') {
            return null;
        }
        $marker = $ziel . '.lauf';
        $j = array('v' => self::VORSCHAU_VERSION, 'sha256' => $sha256);
        $alt = is_file($marker) ? explode('|', (string)@file_get_contents($marker), 2) : array();
        if (count($alt) === 2 && $alt[0] === $sha256) {
            if (time() - (int)$alt[1] < self::VORSCHAU_LAUF_MAX) {
                return null;   // ein anderer Poll baut gerade
            }
            $j['fehler'] = array('art' => 'intern', 'meldung' => 'abgebrochen (Speicher- oder Zeitgrenze des Servers)',
                                 'sha256' => $sha256, 'php' => PHP_VERSION, 'libxml' => LIBXML_DOTTED_VERSION);
            Datei::atomar($ziel, (string)json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            @unlink($marker);
            error_log('fm projekt: Vorschau abgebrochen, als Fehler abgelegt: ' . $siteId . ' ms' . $msno);
            return $j;
        }
        @mkdir(dirname($ziel), 0750, true);
        @file_put_contents($marker, $sha256 . '|' . time());

        require_once __DIR__ . '/XmlQuelle.php';
        require_once __DIR__ . '/Projektmodell.php';
        require_once __DIR__ . '/Lang.php';
        require_once __DIR__ . '/Ui/Layout.php';
        require_once __DIR__ . '/Ui/Dokumentation.php';
        $fehler = null;
        $m = Projektmodell::ausDatei($pfad, array(), $fehler);
        if ($m === null) {
            if (is_array($fehler)) {
                $fehler['auszug'] = '';
            }
            $j['fehler'] = $fehler;
        } else {
            $j['vorschau'] = Ui\Dokumentation::vorschauAus($m);
        }
        Datei::atomar($ziel, (string)json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
        @unlink($marker);
        return $j;
    }
}
