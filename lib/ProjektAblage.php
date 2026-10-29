<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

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

    const AUSWERTUNG_MAX = 86400;

    const NEU_PAUSE = 86400;

    const VORSCHAU_VERSION = 2;

    const VORSCHAU_LAUF_MAX = 120;

    public static $stufe = null;

    public static $matrixPfad = null;

    public static $signerPub = null;

    public static function tresorAktiv(PDO $pdo, string $siteId): bool
    {
        require_once __DIR__ . '/Lizenz.php';
        require_once __DIR__ . '/Ed.php';
        require_once __DIR__ . '/Vault.php';
        $tier = self::$stufe !== null ? self::$stufe : Lizenz::stufeDesPartners($pdo);
        $pfad = self::$matrixPfad !== null ? self::$matrixPfad : Lizenz::STANDARD_PFAD;

        if (!Lizenz::hat($tier, 'tresor', $pfad, self::$signerPub) && !Lizenz::hat($tier, 'projekt', $pfad, self::$signerPub)) {
            return false;
        }
        return Vault::oeffentlichGeprueft($pdo, $siteId) !== null && Siegel::verfuegbar();
    }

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

    public static function zeile(PDO $pdo, string $siteId, int $msno): ?array
    {
        $st = $pdo->prepare('SELECT * FROM fm_ms_projekt WHERE site_id = ? AND msno = ?');
        $st->execute(array($siteId, $msno));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $r : null;
    }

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

    public static function nachTresorEntfernt(PDO $pdo, BackupStore $bs, string $siteId): array
    {
        $a = 0;
        $st = $pdo->prepare('SELECT msno, dateiname, schluessel_offen FROM fm_ms_projekt WHERE site_id = ? AND schluessel_tresor IS NOT NULL');
        $st->execute(array($siteId));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {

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

    public static function abschliessen(PDO $pdo, BackupStore $bs, string $siteId, int $msno, int $now, ?string $fehler): void
    {
        $z = self::zeile($pdo, $siteId, $msno);
        if ($z === null) {
            return;
        }
        $siegel = isset($z['schluessel_tresor']) && $z['schluessel_tresor'] !== null && $z['schluessel_tresor'] !== '';
        $k = self::schluessel($z['schluessel_offen'] ?? null);
        if ($siegel && !self::tresorAktiv($pdo, $siteId)) {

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

    public static function altbestandUmstellen(PDO $pdo, BackupStore $bs, string $siteId): string
    {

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
                return null;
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
