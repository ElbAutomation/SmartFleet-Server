<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).
declare(strict_types=1);

namespace FM;

use PDO;

final class Fernwartung
{
    const SRC_URL    = 'tunnel_url';
    const SRC_CLOSED = 'tunnel_closed';
    const SRC_ERROR  = 'tunnel_error';

    const WARTE_MAX = 240;

    const FEHLER_SICHTBAR = 600;

    const QUITTUNG_RUHE = 10;

    const LAUFZEIT = 21600;

    const FEHLER_CODES = array(
        'hmac_falsch', 'riegel_geschlossen', 'kein_tunnelpasswort', 'zeitfenster_abgelaufen',
        'cloudflared_fehlt', 'start_fehlgeschlagen', 'keine_url', 'kein_zielpunkt',
        'auftrag_unvollstaendig', 'keine_rueckmeldung', 'ohne_grund',
    );

    const GRUENDE = array('manuell', 'zeitlimit', 'nicht_mehr_aktiv', 'kein_zeitstempel', 'riegel_geschlossen');

    const TYPEN = array('tunnel_open' => 1, 'tunnel_close' => 1, 'rpc_open' => 1);

    public static function nachIngest(PDO $pdo, string $siteId, array $events, int $now): void
    {

        $letzte = array();
        $neueUrl = array();
        foreach ($events as $e) {
            if (!is_array($e) || !isset($e['src']) || !is_string($e['src'])) {
                continue;
            }
            $n = (isset($e['msno']) && is_numeric($e['msno'])) ? (int)$e['msno'] : 0;
            if ($e['src'] === self::SRC_CLOSED) {
                $letzte[$n] = self::SRC_CLOSED;
            } elseif ($e['src'] === self::SRC_URL && isset($e['msg']) && is_string($e['msg']) && $e['msg'] !== '') {
                $letzte[$n] = self::SRC_URL;
                $neueUrl[$n] = mb_substr($e['msg'], 0, Events::MSG_MAX, 'UTF-8');
            }
        }

        foreach ($letzte as $n => $art) {
            if ($art === self::SRC_CLOSED) {
                Events::forgetTunnelUrl($pdo, $siteId, $n);
            } else {

                $del = $pdo->prepare('DELETE FROM fm_event WHERE site_id = ? AND src = ? AND msno = ? AND msg <> ?');
                $del->execute(array($siteId, self::SRC_URL, $n, $neueUrl[$n]));
            }
        }

        foreach (array_keys($neueUrl) as $n) {
            $st = $pdo->prepare(
                'SELECT DISTINCT sev, msno, msg FROM fm_event WHERE site_id = ? AND src = ? AND msno = ? AND quittiert = 0'
            );
            $st->execute(array($siteId, self::SRC_ERROR, $n));
            foreach ($st->fetchAll() as $r) {
                Events::quittieren($pdo, $siteId, (string)$r['sev'], self::SRC_ERROR, (int)$r['msno'], (string)$r['msg'], true, null, $now);
            }
        }
    }

    public static function zustand(PDO $pdo, string $siteId, int $now, ?int $msno = null): array
    {

        $url = self::urlZeile($pdo, $siteId, $msno);
        $job = self::letzterAuftrag($pdo, $siteId, $msno);

        $erg = array(
            'zustand'   => $url !== null ? 'offen' : 'aus',
            'fehler'    => null,
            'url'       => '',
            'geoeffnet' => 0,
            'ablauf'    => 0,
            'dauerhaft' => false,
            'von'       => '',
            'auftrag'   => $job !== null ? (string)$job['type'] : '',
            'schritte'  => array('abgeschickt' => 0, 'abgeholt' => 0),
            'jetzt'     => $now,
        );
        if ($url !== null) {
            $erg['url']       = (string)$url['msg'];
            $erg['geoeffnet'] = (int)$url['seen_at'];

            $detail = isset($url['detail']) ? (string)$url['detail'] : '';
            $erg['dauerhaft'] = $detail === '0';
            $erg['ablauf']    = ctype_digit($detail) ? (int)$detail : (int)$url['ts'] + self::LAUFZEIT;
            $erg['von']       = self::oeffner($pdo, $siteId, (int)$url['seen_at']);
        }
        if ($job === null) {
            return $erg;
        }

        $seit = (int)$job['created_at'];
        $alter = $now - $seit;
        $erg['schritte'] = array(
            'abgeschickt' => $seit,
            'abgeholt'    => $job['delivered_at'] !== null ? (int)$job['delivered_at'] : 0,
        );

        if ($job['type'] === 'tunnel_open') {
            if ($url !== null && (int)$url['seen_at'] >= $seit) {
                return $erg;
            }
            $fehler = self::meldungSeit($pdo, $siteId, self::SRC_ERROR, $seit, $msno);
            if ($fehler !== null) {
                if ($now - (int)$fehler['seen_at'] <= self::FEHLER_SICHTBAR) {
                    $erg['fehler'] = self::fehler((string)$fehler['msg'], (int)$fehler['seen_at']);
                }
                return $erg;
            }
            $warten = 'oeffnet';
        } else {
            if (self::meldungSeit($pdo, $siteId, self::SRC_CLOSED, $seit, $msno) !== null) {

                return $erg;
            }
            $warten = 'schliesst';
        }

        if ($job['state'] === 'failed' && $job['acked_at'] !== null
            && $now - (int)$job['acked_at'] >= self::QUITTUNG_RUHE) {
            if ($now - (int)$job['acked_at'] <= self::FEHLER_SICHTBAR) {
                $erg['fehler'] = self::fehler('ohne_grund', (int)$job['acked_at']);
            }
            return $erg;
        }
        if ($alter < self::WARTE_MAX) {
            $erg['zustand'] = $warten;
            return $erg;
        }
        if ($alter <= self::WARTE_MAX + self::FEHLER_SICHTBAR) {
            $erg['fehler'] = self::fehler('keine_rueckmeldung', $seit + self::WARTE_MAX);
        }
        return $erg;
    }

    public static function auftrag(PDO $pdo, Store $store, string $siteId, string $typ, array $daten, int $now, ?int $von = null, ?string $deviceId = null): array
    {
        if (!isset(self::TYPEN[$typ])) {
            return array('ok' => false, 'code' => 'typ', 'meldung' => 'Unbekannter Auftragstyp.');
        }
        $nonce = isset($daten['nonce']) ? (string)$daten['nonce'] : '';
        $ts    = isset($daten['ts']) && is_numeric($daten['ts']) ? (int)$daten['ts'] : $now;

        $mitHmac = $typ === 'tunnel_open' || $typ === 'rpc_open';
        $antwort = ($mitHmac && isset($daten['antwort'])) ? (string)$daten['antwort'] : '';

        if ($nonce === '' || ($mitHmac && $antwort === '')) {
            return array('ok' => false, 'code' => 'unvollstaendig', 'meldung' => 'Die Anfrage ist unvollständig - bitte erneut versuchen.');
        }

        if (!Challenge::einloesen($pdo, $nonce, $siteId, $now)) {
            return array('ok' => false, 'code' => 'challenge', 'meldung' => 'Die Anfrage ist abgelaufen oder wurde schon verwendet - bitte erneut versuchen.');
        }

        $payload = $mitHmac
            ? array('nonce' => $nonce, 'ts' => $ts, 'antwort' => $antwort)
            : array('nonce' => $nonce, 'ts' => $ts);

        if ($mitHmac && !empty($daten['dauerhaft'])) {
            $payload['dauer'] = 'dauerhaft';
        }

        $idem = substr(hash('sha256', $siteId . '|' . $typ . '|' . $nonce), 0, 32);

        $store->addJob($siteId, $typ, $payload, $idem, $now, $von, $deviceId);

        if ($typ === 'rpc_open') {
            require_once __DIR__ . '/Rpc.php';
            $q = $pdo->prepare('SELECT id, device_id FROM fm_job WHERE site_id = ? AND idem = ?');
            $q->execute(array($siteId, $idem));
            $j = $q->fetch();
            if ($j && $j['device_id'] !== null) {
                Rpc::sitzungAnlegen($pdo, (int)$j['id'], $siteId, (string)$j['device_id'], $von, $now, !empty($daten['dauerhaft']));
            }
        }

        return array('ok' => true, 'code' => '', 'meldung' => 'Auftrag eingereiht.');
    }

    public static function fehlerText(string $code): string
    {
        return in_array($code, self::FEHLER_CODES, true) ? Lang::t('fernwartung.fehler_' . $code) : $code;
    }

    public static function fehlerTextGateway(string $code): string
    {
        $k = 'fernwartung.gw_fehler_' . $code;
        $t = Lang::t($k);
        return $t !== $k ? $t : self::fehlerText($code);
    }

    public static function grundTextGateway(string $code): string
    {
        $k = 'fernwartung.gw_grund_' . $code;
        $t = Lang::t($k);
        return $t !== $k ? $t : $code;
    }

    public static function anzeige(string $src, string $msg, ?string $detail = null): ?string
    {
        switch ($src) {
            case self::SRC_URL:

                return Lang::t('fernwartung.meldung_geoeffnet') . ': '
                    . Lang::t($detail === '0' ? 'fernwartung.meldung_dauerhaft' : 'fernwartung.meldung_laufzeit');
            case self::SRC_ERROR:
                return Lang::t('fernwartung.meldung_fehler') . ': ' . self::fehlerText($msg);
            case self::SRC_CLOSED:

                return Lang::t('fernwartung.meldung_beendet')
                    . (in_array($msg, self::GRUENDE, true) ? ': ' . Lang::t('fernwartung.grund_' . $msg) : '');
        }
        return null;
    }

    private static function fehler(string $code, int $ts): array
    {
        return array('code' => $code, 'text' => self::fehlerText($code), 'ts' => $ts);
    }

    private static function urlZeile(PDO $pdo, string $siteId, ?int $msno = null): ?array
    {
        $st = $pdo->prepare('SELECT msg, ts, detail, seen_at FROM fm_event WHERE site_id = ? AND src = ?'
            . ($msno !== null ? ' AND msno = ?' : '') . ' ORDER BY seen_at DESC, id DESC LIMIT 1');
        $st->execute($msno !== null ? array($siteId, self::SRC_URL, $msno) : array($siteId, self::SRC_URL));
        $r = $st->fetch();
        return $r ? $r : null;
    }

    private static function letzterAuftrag(PDO $pdo, string $siteId, ?int $msno = null): ?array
    {
        $geraet = null;
        if ($msno !== null) {
            require_once __DIR__ . '/Nummern.php';
            $geraet = Nummern::geraetZuMsno($pdo, $siteId, $msno);
            if ($geraet === null) {
                $geraet = $siteId;
            }
        }
        $st = $pdo->prepare(
            'SELECT id, type, state, created_at, delivered_at, acked_at FROM fm_job '
            . "WHERE site_id = ? AND type IN ('tunnel_open','tunnel_close')"
            . ($geraet !== null ? ' AND device_id = ?' : '') . ' ORDER BY id DESC LIMIT 1'
        );
        $st->execute($geraet !== null ? array($siteId, $geraet) : array($siteId));
        $r = $st->fetch();
        return $r ? $r : null;
    }

    private static function meldungSeit(PDO $pdo, string $siteId, string $src, int $seit, ?int $msno = null): ?array
    {
        $st = $pdo->prepare(
            'SELECT msg, seen_at FROM fm_event WHERE site_id = ? AND src = ? AND seen_at >= ?'
            . ($msno !== null ? ' AND msno = ?' : '') . ' ORDER BY seen_at DESC, id DESC LIMIT 1'
        );
        $st->execute($msno !== null ? array($siteId, $src, $seit, $msno) : array($siteId, $src, $seit));
        $r = $st->fetch();
        return $r ? $r : null;
    }

    private static function oeffner(PDO $pdo, string $siteId, int $bis): string
    {
        $st = $pdo->prepare(
            'SELECT COALESCE(NULLIF(u.name, \'\'), a.email) AS wer FROM fm_audit a '
            . 'LEFT JOIN fm_puser u ON u.id = a.user_id '
            . "WHERE a.site_id = ? AND a.aktion = 'aktion_tunnel_open' AND a.ts <= ? ORDER BY a.id DESC LIMIT 1"
        );
        $st->execute(array($siteId, $bis));
        $r = $st->fetchColumn();
        return $r === false || $r === null ? '' : (string)$r;
    }
}
