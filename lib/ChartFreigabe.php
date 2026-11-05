<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Lizenz.php';

final class ChartFreigabe
{

    const ZOOM_KATALOG = array(
        'stunden_6'  => 6 * 3600,
        'stunden_24' => 24 * 3600,
        'tage_2'     => 2 * 86400,
        'tage_7'     => 7 * 86400,
        'tage_30'    => 30 * 86400,
    );

    const STUFEN = array('fein', 'grob');

    const GUELTIG_KATALOG = array(
        'stunde_1' => 3600,
        'tag_1'    => 86400,
        'woche_1'  => 7 * 86400,
        'monat_1'  => 30 * 86400,
    );

    const THEMES = array('hell', 'dunkel');

    const THEME_STANDARD = 'hell';

    const TYP_CHART  = 'c';
    const TYP_DASH   = 'd';
    const TYP_SCHEMA = 's';

    const TYP = self::TYP_CHART;

    const TYPEN = array(
        'wert' => self::TYP_CHART, 'system' => self::TYP_CHART,
        'dash' => self::TYP_DASH, 'schema' => self::TYP_SCHEMA,
    );

    const LIZENZ_FEATURE = 'freigaben';

    public static function erlaubt(string $tier, string $pfad = Lizenz::STANDARD_PFAD, ?string $signer = null): bool
    {
        return Lizenz::hat($tier, self::LIZENZ_FEATURE, $pfad, $signer);
    }

    public static function ziel(string $art, string $a, string $b = ''): string
    {
        if ($art === 'system' || $art === 'dash' || $art === 'schema') {
            return $a;
        }
        return $a . '|' . $b;
    }

    public static function finden(PDO $pdo, string $siteId, int $msno, string $art, string $ziel): ?array
    {
        $st = $pdo->prepare(
            'SELECT * FROM fm_chart_freigabe WHERE site_id = ? AND msno = ? AND art = ? AND ziel = ?'
        );
        $st->execute(array($siteId, $msno, $art, $ziel));
        $row = $st->fetch();
        return $row ? self::normalisieren($row) : null;
    }

    public static function findenPerToken(PDO $pdo, string $token): ?array
    {
        $st = $pdo->prepare('SELECT * FROM fm_chart_freigabe WHERE token = ?');
        $st->execute(array($token));
        $row = $st->fetch();
        return $row ? self::normalisieren($row) : null;
    }

    private static function normalisieren(array $row): array
    {
        return array(
            'id' => (string)$row['id'], 'site_id' => (string)$row['site_id'], 'msno' => (int)$row['msno'],
            'art' => (string)$row['art'], 'ziel' => (string)$row['ziel'], 'token' => (string)$row['token'],
            'login_pflicht' => ((int)$row['login_pflicht']) === 1, 'stufe' => (string)$row['stufe'],
            'zoom' => $row['zoom'] !== null ? (string)$row['zoom'] : null,
            'gueltig_dauer' => isset($row['gueltig_dauer']) && $row['gueltig_dauer'] !== null ? (string)$row['gueltig_dauer'] : null,
            'ablauf_at' => isset($row['ablauf_at']) && $row['ablauf_at'] !== null ? (int)$row['ablauf_at'] : null,

            'theme' => isset($row['theme']) && $row['theme'] !== null ? (string)$row['theme'] : self::THEME_STANDARD,
            'created_at' => (int)$row['created_at'], 'updated_at' => (int)$row['updated_at'],
        );
    }

    public static function speichern(
        PDO $pdo, string $siteId, int $msno, string $art, string $ziel,
        bool $loginPflicht, string $stufe, ?string $zoom, ?int $userId, int $now, ?string $gueltigDauer = null,
        string $theme = self::THEME_STANDARD
    ): array {
        if (!in_array($theme, self::THEMES, true)) {
            throw new \InvalidArgumentException('ungueltiges theme: ' . $theme);
        }
        if (!isset(self::TYPEN[$art])) {
            throw new \InvalidArgumentException('ungueltiger art-Wert: ' . $art);
        }
        if (!in_array($stufe, self::STUFEN, true)) {
            throw new \InvalidArgumentException('ungueltige stufe: ' . $stufe);
        }
        if ($zoom !== null && !array_key_exists($zoom, self::ZOOM_KATALOG)) {
            throw new \InvalidArgumentException('ungueltiger zoom-Schluessel: ' . $zoom);
        }
        if ($gueltigDauer !== null && !array_key_exists($gueltigDauer, self::GUELTIG_KATALOG)) {
            throw new \InvalidArgumentException('ungueltiger gueltig_dauer-Schluessel: ' . $gueltigDauer);
        }
        $ablaufAt = $gueltigDauer !== null ? $now + self::GUELTIG_KATALOG[$gueltigDauer] : null;

        $bestehend = self::finden($pdo, $siteId, $msno, $art, $ziel);
        if ($bestehend !== null) {
            $pdo->prepare(
                'UPDATE fm_chart_freigabe SET login_pflicht = ?, stufe = ?, zoom = ?, '
                . 'gueltig_dauer = ?, ablauf_at = ?, theme = ?, updated_at = ? WHERE id = ?'
            )->execute(array($loginPflicht ? 1 : 0, $stufe, $zoom, $gueltigDauer, $ablaufAt, $theme, $now, $bestehend['id']));
            $neu = self::finden($pdo, $siteId, $msno, $art, $ziel);
            return $neu !== null ? $neu : $bestehend;
        }

        $id    = 'freigabe:' . bin2hex(random_bytes(8));
        $token = self::TYPEN[$art] . bin2hex(random_bytes(24));
        $pdo->prepare(
            'INSERT INTO fm_chart_freigabe '
            . '(id, site_id, msno, art, ziel, token, login_pflicht, stufe, zoom, gueltig_dauer, ablauf_at, theme, created_at, updated_at, created_by) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute(array(
            $id, $siteId, $msno, $art, $ziel, $token, $loginPflicht ? 1 : 0, $stufe, $zoom,
            $gueltigDauer, $ablaufAt, $theme, $now, $now, $userId,
        ));
        $neu = self::finden($pdo, $siteId, $msno, $art, $ziel);
        return $neu !== null ? $neu : array(
            'id' => $id, 'site_id' => $siteId, 'msno' => $msno, 'art' => $art, 'ziel' => $ziel, 'token' => $token,
            'login_pflicht' => $loginPflicht, 'stufe' => $stufe, 'zoom' => $zoom,
            'gueltig_dauer' => $gueltigDauer, 'ablauf_at' => $ablaufAt, 'theme' => $theme,
            'created_at' => $now, 'updated_at' => $now,
        );
    }

    public static function loeschen(PDO $pdo, string $siteId, int $msno, string $art, string $ziel): bool
    {
        $st = $pdo->prepare('DELETE FROM fm_chart_freigabe WHERE site_id = ? AND msno = ? AND art = ? AND ziel = ?');
        $st->execute(array($siteId, $msno, $art, $ziel));
        return $st->rowCount() > 0;
    }

    const BEREICHE = array(
        'charts' => array('wert'),
        'dash'   => array('dash'),
        'schema' => array('schema'),
    );

    private static function artBedingung(string $bereich, array &$params): string
    {
        if (!isset(self::BEREICHE[$bereich])) {
            throw new \InvalidArgumentException('unbekannter Bereich: ' . $bereich);
        }
        foreach (self::BEREICHE[$bereich] as $art) {
            $params[] = $art;
        }
        return ' AND art IN (' . implode(', ', array_fill(0, count(self::BEREICHE[$bereich]), '?')) . ')';
    }

    public static function alleLoeschenFuerZiele(PDO $pdo, string $siteId, string $bereich, array $ziele): int
    {
        $ziele = array_values(array_unique(array_filter($ziele, 'is_string')));
        if ($ziele === array()) {
            return 0;
        }
        $params = array($siteId);
        $sql = 'DELETE FROM fm_chart_freigabe WHERE site_id = ?' . self::artBedingung($bereich, $params)
            . ' AND ziel IN (' . implode(', ', array_fill(0, count($ziele), '?')) . ')';
        $st = $pdo->prepare($sql);
        $st->execute(array_merge($params, $ziele));
        return $st->rowCount();
    }

    public static function alleLoeschenFuerStandort(PDO $pdo, string $siteId, string $bereich): int
    {
        $params = array($siteId);
        $st = $pdo->prepare('DELETE FROM fm_chart_freigabe WHERE site_id = ?' . self::artBedingung($bereich, $params));
        $st->execute($params);
        return $st->rowCount();
    }

    public static function alleLoeschenFuerMiniserver(PDO $pdo, string $siteId, int $msno, string $bereich): int
    {
        $params = array($siteId, $msno);
        $st = $pdo->prepare('DELETE FROM fm_chart_freigabe WHERE site_id = ? AND msno = ?' . self::artBedingung($bereich, $params));
        $st->execute($params);
        return $st->rowCount();
    }

    public static function gibtEsFreigaben(PDO $pdo, string $siteId, ?int $msno, string $bereich): bool
    {
        $sql = 'SELECT 1 FROM fm_chart_freigabe WHERE site_id = ?';
        $params = array($siteId);
        if ($msno !== null) {
            $sql .= ' AND msno = ?';
            $params[] = $msno;
        }
        $sql .= self::artBedingung($bereich, $params) . ' LIMIT 1';
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetch() !== false;
    }

    public static function abgelaufeneLoeschen(PDO $pdo, int $now): int
    {
        $st = $pdo->prepare('DELETE FROM fm_chart_freigabe WHERE ablauf_at IS NOT NULL AND ablauf_at <= ?');
        $st->execute(array($now));
        return $st->rowCount();
    }

    public static function aktiveZiele(PDO $pdo, string $siteId, ?int $msno, string $art): array
    {
        $sql = 'SELECT msno, ziel FROM fm_chart_freigabe WHERE site_id = ? AND art = ?';
        $params = array($siteId, $art);
        if ($msno !== null) {
            $sql .= ' AND msno = ?';
            $params[] = $msno;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $aus = array();
        foreach ($st->fetchAll() as $r) {
            $aus[(int)$r['msno'] . '|' . (string)$r['ziel']] = true;
        }
        return $aus;
    }
}
