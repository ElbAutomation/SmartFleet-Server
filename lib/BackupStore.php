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

    public function pfadBeschreibungenCache(string $siteId, int $msno): string
    {
        return self::segment($siteId) . '/ms' . $msno . '/dokumentation/beschreibungen.json';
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
