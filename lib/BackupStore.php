<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

final class BackupStore
{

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

    public function path(string $name): string
    {
        if ($name === '' || strpos($name, '..') !== false) {
            return '';
        }
        foreach (explode('/', $name) as $segment) {

            if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,189}\z/', $segment) !== 1) {
                return '';
            }
        }
        return $this->root . '/' . $name;
    }

    private static function segment(string $s): string
    {
        $s = preg_replace('/[^A-Za-z0-9_.:-]/', '_', $s);
        return ($s === '') ? '_' : $s;
    }

    public function siteRoot(string $siteId): string
    {
        return $this->path(self::segment($siteId));
    }

    public function msRoot(string $siteId, int $msno): string
    {
        return $this->path(self::segment($siteId) . '/ms' . $msno);
    }

    public function neuerPfad(string $siteId, int $msno): string
    {
        $rel = self::segment($siteId) . '/ms' . $msno . '/backups/' . bin2hex(random_bytes(16)) . '.7z';
        $voll = $this->path($rel);
        if ($voll !== '') {
            @mkdir(dirname($voll), 0750, true);
        }
        return $rel;
    }

    public function pfadProjekt(string $siteId, int $msno): string
    {
        return self::segment($siteId) . '/ms' . $msno . '/projekt/programm.Loxone';
    }

    public function neuerProjektName(string $siteId, int $msno): string
    {
        $rel = self::segment($siteId) . '/ms' . $msno . '/projekt/' . bin2hex(random_bytes(16)) . '.Loxone';
        $voll = $this->path($rel);
        if ($voll !== '') {
            @mkdir(dirname($voll), 0750, true);
        }
        return $rel;
    }

    public function neuerProjektCustomName(string $siteId, int $msno): string
    {
        $rel = self::segment($siteId) . '/ms' . $msno . '/projekt/custom/' . bin2hex(random_bytes(16)) . '.Loxone';
        $voll = $this->path($rel);
        if ($voll !== '') {
            @mkdir(dirname($voll), 0750, true);
        }
        return $rel;
    }

    public function pfadProjektJson(string $siteId, int $msno): string
    {
        return self::segment($siteId) . '/ms' . $msno . '/projekt/LoxAPP3.json';
    }

    public function neuerSchemaBildName(string $siteId, string $endung): string
    {
        $name = bin2hex(random_bytes(16)) . '.' . $endung;
        $voll = $this->path(self::segment($siteId) . '/schema/' . $name);
        if ($voll !== '') {
            @mkdir(dirname($voll), 0750, true);
        }
        return $name;
    }

    public function pfadSchemaBild(string $siteId, string $datei): string
    {
        if (preg_match('/\A[0-9a-f]{32}\.(png|jpg)\z/', $datei) !== 1) {
            return '';
        }
        return self::segment($siteId) . '/schema/' . $datei;
    }

    public function pfadDokumentationCache(string $siteId, int $msno): string
    {
        return self::segment($siteId) . '/ms' . $msno . '/dokumentation/modell.json';
    }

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

    public function removeSiteTree(string $siteId): bool
    {
        return self::removeTree($this->siteRoot($siteId));
    }

    public function removeMiniserverTree(string $siteId, int $msno): bool
    {
        return self::removeTree($this->msRoot($siteId, $msno));
    }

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
