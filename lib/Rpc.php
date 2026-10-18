<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM;

use PDO;

final class Rpc
{
    const LAUFZEIT = 21600;
    const SCHNELL = 1;
    const LANGSAM = 20;
    const ZUSCHAUER = 60;
    const UNTERBROCHEN = 60;
    const VERLOREN = 600;
    const VERFALL = 60;
    const OHNE_ANTWORT = 120;
    const WARTE_MAX = 240;
    const FEHLER_SICHTBAR = 600;
    const AUFRAEUMEN = 604800;
    const MAX_OFFEN = 8;
    const MAX_AUFRUFE = 4;
    const MAX_ERGEBNISSE = 8;
    const DATEN_MAX = 49152;

    const METHODEN = array('web', 'web.dateien', 'web.datei');

    const FERN_PFADE = array(
        'GET' => array('status', 'miniserver', 'netz', 'protokoll', 'netzpruefung', 'fernwartung', 'wlan/scan', 'fernwartung/passwort'),
        'POST' => array('miniserver', 'miniserver/test', 'netz', 'netzpruefung', 'neustart', 'geraet',
                        'fernwartung/passwort', 'fernwartung/riegel', 'tresor', 'update'),
    );
    const RUMPF_MAX = 8192;
    const DATEIEN = array('index.html', 'app.js', 'fwpw.js');

    const FEHLER = array('auftrag_unvollstaendig', 'riegel_geschlossen', 'kein_tunnelpasswort',
                         'zeitfenster_abgelaufen', 'hmac_falsch');

    const ENDEN = array('manuell', 'zeitlimit', 'ersetzt', 'deaktiviert', 'riegel_geschlossen', 'neustart', 'keine_verbindung',
                        'passwort_geaendert');
    const ENDEN_GERAET = array('zeitlimit', 'riegel_geschlossen', 'neustart', 'passwort_geaendert');

    public static function sitzungAnlegen(PDO $pdo, int $jobId, string $siteId, string $deviceId, ?int $von, int $now, bool $dauerhaft): void
    {
        $alt = $now - self::AUFRAEUMEN;
        $pdo->prepare('DELETE r FROM fm_rpc r JOIN fm_rpc_sitzung s ON s.id = r.sitzung WHERE s.ende_at IS NOT NULL AND s.ende_at < ?')
            ->execute(array($alt));
        $pdo->prepare('DELETE FROM fm_rpc_sitzung WHERE ende_at IS NOT NULL AND ende_at < ?')->execute(array($alt));
        $pdo->prepare('UPDATE fm_rpc_sitzung SET ende_grund = ?, ende_at = ? WHERE device_id = ? AND ende_grund IS NULL AND fehler IS NULL')
            ->execute(array('ersetzt', $now, $deviceId));
        $pdo->prepare('INSERT IGNORE INTO fm_rpc_sitzung (id, site_id, device_id, von, ablauf) VALUES (?,?,?,?,?)')
            ->execute(array($jobId, $siteId, $deviceId, $von !== null && $von > 0 ? $von : null, $dauerhaft ? 0 : $now + self::LAUFZEIT));
    }

    public static function poll(PDO $pdo, array $geraet, array $in, int $now): array
    {
        $id = isset($in['sitzung']) && is_numeric($in['sitzung']) ? (int)$in['sitzung'] : 0;
        $st = $pdo->prepare('SELECT s.*, j.delivered_at, j.device_id AS job_geraet FROM fm_rpc_sitzung s '
            . "JOIN fm_job j ON j.id = s.id AND j.type = 'rpc_open' WHERE s.id = ?");
        $st->execute(array($id));
        $s = $st->fetch(PDO::FETCH_ASSOC);

        if (!$s || (string)$s['job_geraet'] !== (string)$geraet['id'] || (string)$s['device_id'] !== (string)$geraet['id']
            || $s['delivered_at'] === null) {
            return array('status' => 409, 'data' => array('error' => 'sitzung'));
        }
        if ($s['fehler'] !== null) {
            return self::ende('fehler');
        }
        if ($s['ende_grund'] !== null) {
            return self::ende((string)$s['ende_grund']);
        }

        if (isset($in['fehler'])) {
            if (!is_string($in['fehler']) || !in_array($in['fehler'], self::FEHLER, true)) {
                return array('status' => 400, 'data' => array('error' => 'fehler'));
            }
            $pdo->prepare('UPDATE fm_rpc_sitzung SET fehler = ?, ende_at = ?, letzter_poll = ? WHERE id = ?')
                ->execute(array($in['fehler'], $now, $now, $id));
            return self::ende('fehler');
        }

        $pdo->prepare('UPDATE fm_rpc_sitzung SET letzter_poll = ?, geoeffnet_at = COALESCE(geoeffnet_at, ?) WHERE id = ?')
            ->execute(array($now, $now, $id));

        if (isset($in['ergebnisse']) && is_array($in['ergebnisse'])) {
            self::ergebnisseAnnehmen($pdo, $geraet, $id, array_slice($in['ergebnisse'], 0, self::MAX_ERGEBNISSE), $now);
        }

        $grund = null;
        if (isset($in['ende']) && is_string($in['ende']) && in_array($in['ende'], self::ENDEN_GERAET, true)) {
            $grund = $in['ende'];
        } elseif (!self::standortAktiv($pdo, (string)$s['site_id'])) {
            $grund = 'deaktiviert';
        } elseif ((int)$s['ablauf'] !== 0 && $now >= (int)$s['ablauf']) {
            $grund = 'zeitlimit';
        }
        if ($grund !== null) {
            self::beendenId($pdo, $id, $grund, $now);
            return self::ende($grund);
        }

        $pdo->prepare("UPDATE fm_rpc SET state = 'verfallen' WHERE sitzung = ? AND state = 'neu' AND created_at < ?")
            ->execute(array($id, $now - self::VERFALL));
        $pdo->prepare("UPDATE fm_rpc SET state = 'ohne_antwort' WHERE sitzung = ? AND state = 'abgeholt' AND abgeholt_at < ?")
            ->execute(array($id, $now - self::OHNE_ANTWORT));

        $aufrufe = array();
        $q = $pdo->prepare("SELECT id, methode, params FROM fm_rpc WHERE sitzung = ? AND state = 'neu' ORDER BY id LIMIT " . self::MAX_AUFRUFE);
        $q->execute(array($id));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {

            $p = json_decode((string)$r['params']);
            $p = is_object($p) ? $p : new \stdClass();
            $pdo->prepare("UPDATE fm_rpc SET state = 'abgeholt', abgeholt_at = ? WHERE id = ? AND state = 'neu'")
                ->execute(array($now, (int)$r['id']));
            $a = array('id' => (int)$r['id'], 'm' => (string)$r['methode']);
            if (count(get_object_vars($p)) > 0) {
                $a['p'] = $p;
            }
            $aufrufe[] = $a;
        }

        return array('status' => 200, 'data' => array(
            'aufrufe' => $aufrufe,
            'intervall' => self::intervall($pdo, $id, $now),
        ));
    }

    public static function aufruf(PDO $pdo, string $siteId, string $deviceId, string $methode, array $params, ?int $von, int $now): array
    {
        $nein = function (string $c): array {
            return array('ok' => false, 'code' => $c, 'id' => 0);
        };
        $s = self::offeneSitzung($pdo, $siteId, $deviceId, $now);
        if ($s === null) {
            return $nein('keine_sitzung');
        }
        if (!in_array($methode, self::METHODEN, true)) {
            return $nein('methode');
        }
        $p = self::params($methode, $params);
        if ($p === null) {
            return $nein($methode === 'web' && !self::fernErlaubt($params) ? 'fern_gesperrt' : 'parameter');
        }
        $q = $pdo->prepare("SELECT COUNT(*) FROM fm_rpc WHERE sitzung = ? AND state IN ('neu','abgeholt')");
        $q->execute(array((int)$s['id']));
        if ((int)$q->fetchColumn() >= self::MAX_OFFEN) {
            return $nein('zu_viele');
        }
        $pdo->prepare("INSERT INTO fm_rpc (site_id, sitzung, methode, params, state, von, created_at) VALUES (?,?,?,?,'neu',?,?)")
            ->execute(array($siteId, (int)$s['id'], $methode, json_encode($p === array() ? new \stdClass() : $p), $von !== null && $von > 0 ? $von : null, $now));
        $neu = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE fm_rpc_sitzung SET zuschauer_at = ? WHERE id = ?')->execute(array($now, (int)$s['id']));
        return array('ok' => true, 'code' => '', 'id' => $neu);
    }

    public static function ergebnisse(PDO $pdo, string $siteId, string $deviceId, int $seit, int $now): array
    {
        $s = self::juengste($pdo, $siteId, $deviceId);
        if ($s === null) {
            return array();
        }
        $pdo->prepare('UPDATE fm_rpc_sitzung SET zuschauer_at = ? WHERE id = ?')->execute(array($now, (int)$s['id']));
        $q = $pdo->prepare('SELECT id, methode, state, ergebnis, created_at, fertig_at FROM fm_rpc WHERE sitzung = ? AND id > ? ORDER BY id');
        $q->execute(array((int)$s['id'], $seit));
        $aus = array();
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $aus[] = array(
                'id' => (int)$r['id'],
                'methode' => (string)$r['methode'],
                'state' => (string)$r['state'],
                'ergebnis' => $r['ergebnis'] !== null ? json_decode((string)$r['ergebnis'], true) : null,
                'created_at' => (int)$r['created_at'],
                'fertig_at' => $r['fertig_at'] !== null ? (int)$r['fertig_at'] : 0,
            );
        }
        return $aus;
    }

    public static function zuschauen(PDO $pdo, string $siteId, string $deviceId, int $now): void
    {
        $s = self::juengste($pdo, $siteId, $deviceId);
        if ($s !== null && $s['ende_grund'] === null && $s['fehler'] === null) {
            $pdo->prepare('UPDATE fm_rpc_sitzung SET zuschauer_at = ? WHERE id = ?')->execute(array($now, (int)$s['id']));
        }
    }

    public static function beenden(PDO $pdo, string $siteId, string $deviceId, string $grund, int $now): bool
    {
        $s = self::juengste($pdo, $siteId, $deviceId);
        if ($s === null || $s['ende_grund'] !== null || $s['fehler'] !== null) {
            return false;
        }
        self::beendenId($pdo, (int)$s['id'], $grund, $now);
        return true;
    }

    public static function zustand(PDO $pdo, string $siteId, string $deviceId, int $now): array
    {
        $erg = array(
            'zustand' => 'aus', 'fehler' => null, 'url' => '', 'geoeffnet' => 0, 'ablauf' => 0,
            'dauerhaft' => false, 'von' => '', 'auftrag' => '', 'schritte' => array('abgeschickt' => 0, 'abgeholt' => 0),
            'jetzt' => $now, 'unterbrochen' => false, 'sitzung' => 0, 'ende' => '', 'ende_text' => '',
        );
        $q = $pdo->prepare("SELECT id, state, result, created_at, delivered_at, acked_at FROM fm_job "
            . "WHERE site_id = ? AND device_id = ? AND type = 'rpc_open' ORDER BY id DESC LIMIT 1");
        $q->execute(array($siteId, $deviceId));
        $job = $q->fetch(PDO::FETCH_ASSOC);
        if (!$job) {
            return $erg;
        }
        $st = $pdo->prepare('SELECT s.*, COALESCE(NULLIF(u.name, \'\'), u.email) AS wer FROM fm_rpc_sitzung s '
            . 'LEFT JOIN fm_puser u ON u.id = s.von WHERE s.id = ?');
        $st->execute(array((int)$job['id']));
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if (!$s) {
            return $erg;
        }
        $seit = (int)$job['created_at'];
        $erg['auftrag'] = 'rpc_open';
        $erg['sitzung'] = (int)$s['id'];
        $erg['schritte'] = array('abgeschickt' => $seit, 'abgeholt' => $job['delivered_at'] !== null ? (int)$job['delivered_at'] : 0);
        $erg['dauerhaft'] = (int)$s['ablauf'] === 0;
        $erg['ablauf'] = (int)$s['ablauf'];
        $erg['von'] = $s['wer'] !== null ? (string)$s['wer'] : '';

        if ($s['fehler'] !== null) {
            if ($now - (int)$s['ende_at'] <= self::FEHLER_SICHTBAR) {
                $erg['fehler'] = self::fehler((string)$s['fehler'], (int)$s['ende_at']);
            }
            return $erg;
        }
        if ($s['ende_grund'] !== null) {
            $erg['ende'] = (string)$s['ende_grund'];
            $erg['ende_text'] = Fernwartung::grundTextGateway($erg['ende']);
            return $erg;
        }
        if ($s['geoeffnet_at'] !== null) {
            $ruhe = $now - (int)$s['letzter_poll'];
            if ($ruhe > self::VERLOREN) {
                self::beendenId($pdo, (int)$s['id'], 'keine_verbindung', $now);
                $erg['ende'] = 'keine_verbindung';
                $erg['ende_text'] = Fernwartung::grundTextGateway($erg['ende']);
                return $erg;
            }
            $erg['zustand'] = 'offen';
            $erg['geoeffnet'] = (int)$s['geoeffnet_at'];
            $erg['unterbrochen'] = $ruhe > self::UNTERBROCHEN;
            return $erg;
        }

        if ($job['state'] === 'failed' && $job['acked_at'] !== null && in_array((string)$job['result'], self::FEHLER, true)) {
            if ($now - (int)$job['acked_at'] <= self::FEHLER_SICHTBAR) {
                $erg['fehler'] = self::fehler((string)$job['result'], (int)$job['acked_at']);
            }
            return $erg;
        }
        if ($now - $seit < self::WARTE_MAX) {
            $erg['zustand'] = 'oeffnet';
            return $erg;
        }
        if ($now - $seit <= self::WARTE_MAX + self::FEHLER_SICHTBAR) {
            $erg['fehler'] = self::fehler('keine_rueckmeldung', $seit + self::WARTE_MAX);
        }
        return $erg;
    }

    public static function netzstand(PDO $pdo, string $siteId, int $seit): ?array
    {
        $q = $pdo->prepare("SELECT sev, msg, code, args, seen_at FROM fm_event WHERE site_id = ? AND src = 'netz' AND seen_at >= ? "
            . 'ORDER BY seen_at DESC LIMIT 1');
        $q->execute(array($siteId, $seit));
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        require_once __DIR__ . '/Meldungstext.php';
        $msg = Meldungstext::text($r['code'] !== null ? (string)$r['code'] : null, $r['args'], (string)$r['msg']);
        return array('art' => $r['sev'] === 'info' ? 'uebernommen' : 'zurueck', 'msg' => $msg, 'ts' => (int)$r['seen_at']);
    }

    public static function offenAmStandort(PDO $pdo, string $siteId, int $now): bool
    {
        $q = $pdo->prepare('SELECT 1 FROM fm_rpc_sitzung WHERE site_id = ? AND geoeffnet_at IS NOT NULL '
            . 'AND ende_grund IS NULL AND fehler IS NULL AND letzter_poll >= ? LIMIT 1');
        $q->execute(array($siteId, $now - self::VERLOREN));
        return $q->fetchColumn() !== false;
    }

    public static function fernErlaubt(array $p): bool
    {
        $m = isset($p['m']) && is_string($p['m']) ? $p['m'] : '';
        $pfad = isset($p['pfad']) && is_string($p['pfad']) ? $p['pfad'] : '';
        return isset(self::FERN_PFADE[$m]) && in_array($pfad, self::FERN_PFADE[$m], true);
    }

    private static function params(string $methode, array $in): ?array
    {
        if ($methode === 'web.dateien') {
            return $in === array() ? array() : null;
        }
        if ($methode === 'web.datei') {
            if (count($in) !== 2 || !isset($in['pfad'], $in['ab']) || !in_array($in['pfad'], self::DATEIEN, true)
                || !is_int($in['ab']) || $in['ab'] < 0 || $in['ab'] > 16777216) {
                return null;
            }
            return array('pfad' => $in['pfad'], 'ab' => $in['ab']);
        }
        foreach ($in as $k => $v) {
            if (!in_array($k, array('m', 'pfad', 'rumpf'), true)) {
                return null;
            }
        }
        if (!self::fernErlaubt($in)) {
            return null;
        }
        $p = array('m' => $in['m'], 'pfad' => $in['pfad']);
        if (array_key_exists('rumpf', $in)) {
            if ($in['m'] !== 'POST' || !is_array($in['rumpf']) || ($in['rumpf'] !== array() && array_keys($in['rumpf']) === range(0, count($in['rumpf']) - 1))) {
                return null;
            }
            $json = json_encode($in['rumpf'] === array() ? new \stdClass() : $in['rumpf'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false || strlen($json) > self::RUMPF_MAX) {
                return null;
            }
            $p['rumpf'] = $in['rumpf'] === array() ? new \stdClass() : $in['rumpf'];
        }
        return $p;
    }

    private static function ende(string $grund): array
    {
        return array('status' => 200, 'data' => array('ende' => $grund));
    }

    private static function fehler(string $code, int $ts): array
    {
        return array('code' => $code, 'text' => Fernwartung::fehlerTextGateway($code), 'ts' => $ts);
    }

    private static function standortAktiv(PDO $pdo, string $siteId): bool
    {
        $q = $pdo->prepare('SELECT state FROM fm_site WHERE id = ?');
        $q->execute(array($siteId));
        return $q->fetchColumn() === 'active';
    }

    private static function beendenId(PDO $pdo, int $id, string $grund, int $now): void
    {
        $pdo->prepare('UPDATE fm_rpc_sitzung SET ende_grund = ?, ende_at = ? WHERE id = ? AND ende_grund IS NULL AND fehler IS NULL')
            ->execute(array($grund, $now, $id));
    }

    private static function juengste(PDO $pdo, string $siteId, string $deviceId): ?array
    {
        $q = $pdo->prepare('SELECT * FROM fm_rpc_sitzung WHERE site_id = ? AND device_id = ? ORDER BY id DESC LIMIT 1');
        $q->execute(array($siteId, $deviceId));
        $s = $q->fetch(PDO::FETCH_ASSOC);
        return $s ? $s : null;
    }

    private static function offeneSitzung(PDO $pdo, string $siteId, string $deviceId, int $now): ?array
    {
        $s = self::juengste($pdo, $siteId, $deviceId);
        if ($s === null || $s['geoeffnet_at'] === null || $s['ende_grund'] !== null || $s['fehler'] !== null
            || $now - (int)$s['letzter_poll'] > self::VERLOREN
            || ((int)$s['ablauf'] !== 0 && $now >= (int)$s['ablauf'])) {
            return null;
        }
        return $s;
    }

    private static function intervall(PDO $pdo, int $id, int $now): int
    {
        $q = $pdo->prepare("SELECT (SELECT COUNT(*) FROM fm_rpc WHERE sitzung = ? AND state IN ('neu','abgeholt')) AS offen, "
            . 'zuschauer_at FROM fm_rpc_sitzung WHERE id = ?');
        $q->execute(array($id, $id));
        $r = $q->fetch(PDO::FETCH_ASSOC);
        $schaut = $r && $r['zuschauer_at'] !== null && $now - (int)$r['zuschauer_at'] <= self::ZUSCHAUER;
        return ($r && (int)$r['offen'] > 0) || $schaut ? self::SCHNELL : self::LANGSAM;
    }

    private static function ergebnisseAnnehmen(PDO $pdo, array $geraet, int $sitzung, array $liste, int $now): void
    {
        $q = $pdo->prepare("SELECT methode, params FROM fm_rpc WHERE id = ? AND sitzung = ? AND state = 'abgeholt'");
        foreach ($liste as $e) {
            if (!is_array($e) || !isset($e['id']) || !is_int($e['id'])) {
                continue;
            }
            $q->execute(array($e['id'], $sitzung));
            $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!$r) {
                continue;
            }
            if (empty($e['ok'])) {
                $code = isset($e['fehler']) && is_string($e['fehler']) ? mb_substr($e['fehler'], 0, 32, 'UTF-8') : 'ohne_grund';
                self::abschliessen($pdo, $e['id'], $sitzung, 'fehler', array('fehler' => $code), $now);
                continue;
            }
            $daten = array_key_exists('daten', $e) ? $e['daten'] : null;
            $json = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false || strlen($json) > self::DATEN_MAX) {
                self::abschliessen($pdo, $e['id'], $sitzung, 'fehler', array('fehler' => 'zu_gross'), $now);
                continue;
            }
            $pdo->prepare("UPDATE fm_rpc SET state = 'fertig', ergebnis = ?, fertig_at = ? WHERE id = ? AND sitzung = ? AND state = 'abgeholt'")
                ->execute(array($json, $now, $e['id'], $sitzung));
        }
    }

    private static function abschliessen(PDO $pdo, int $id, int $sitzung, string $state, array $ergebnis, int $now): void
    {
        $pdo->prepare("UPDATE fm_rpc SET state = ?, ergebnis = ?, fertig_at = ? WHERE id = ? AND sitzung = ? AND state IN ('neu','abgeholt')")
            ->execute(array($state, json_encode($ergebnis), $now, $id, $sitzung));
    }

}
