<?php
declare(strict_types=1);

namespace FM;

use PDO;

/**
 * Fernwartung (vormals Support-Tunnel, Subsystem 5): Zustand fuer das Popup
 * der Partner-UI, Einreihen der Auftraege und die Texte fuer Popup und
 * Systemstatus.
 *
 * Der Agent meldet jedes Ergebnis ueber den Meldungskanal (fm_event):
 *   tunnel_url    Info, msg = Adresse, detail = Ablauf (Epoche)
 *   tunnel_error  Fehler, msg = Code (FEHLER_CODES)
 *   tunnel_closed Info, msg = Grundcode (GRUENDE)
 * Einen zweiten Rueckkanal gibt es nicht. Der Zustand ergibt sich aus dem
 * letzten Fernwartungsauftrag und den Meldungen, die der Server DANACH
 * empfangen hat - verglichen wird seen_at (Serverzeit) mit created_at
 * (Serverzeit), nie mit der Uhr des Agents.
 */
final class Fernwartung
{
    const SRC_URL    = 'tunnel_url';
    const SRC_CLOSED = 'tunnel_closed';
    const SRC_ERROR  = 'tunnel_error';

    /** So lange gilt ein Auftrag ohne Antwort als "wartet" (Sekunden). */
    const WARTE_MAX = 240;

    /** So lange nach dem Auftrag steht ein Fehler noch im Popup (Sekunden). */
    const FEHLER_SICHTBAR = 600;

    /**
     * Ruhezeit nach einer fehlgeschlagenen Quittung, bevor "ohne Grund"
     * gilt: Api\Sync legt die Quittungen VOR den Meldungen desselben Polls
     * ab - ohne diese Frist saehe eine Abfrage genau dazwischen einen
     * Fehlschlag ohne Meldung.
     */
    const QUITTUNG_RUHE = 10;

    /**
     * Laufzeit einer Fernwartung, falls der Agent keinen Ablauf meldet -
     * dieselbe Vorgabe wie FM::Tunnel::ABLAUF_SEK (6 Stunden).
     */
    const LAUFZEIT = 21600;

    /** Fehlercodes des Agents (FM::Tunnel) und des Servers. */
    const FEHLER_CODES = array(
        'hmac_falsch', 'riegel_geschlossen', 'kein_tunnelpasswort', 'zeitfenster_abgelaufen',
        'cloudflared_fehlt', 'start_fehlgeschlagen', 'keine_url', 'kein_zielpunkt',
        'auftrag_unvollstaendig', 'keine_rueckmeldung', 'ohne_grund',
    );

    /** Grundcodes von tunnel_closed (fm_tunnel.pl --stop/--enforce). */
    const GRUENDE = array('manuell', 'zeitlimit', 'nicht_mehr_aktiv', 'kein_zeitstempel', 'riegel_geschlossen');

    /** Auftragstypen der Fernwartung. */
    const TYPEN = array('tunnel_open' => 1, 'tunnel_close' => 1, 'rpc_open' => 1);

    /**
     * Nach Events::ingest() eines Sync-Rumpfs: gespeicherte Adresse
     * nachfuehren und Fehler selbst heilen.
     *
     * Die LETZTE Tunnel-Meldung des Stapels entscheidet. Seit dem Nachpoll
     * des Agents koennen tunnel_closed und eine neue tunnel_url im selben
     * Stapel stehen (Beenden und neues Oeffnen kurz hintereinander) - ein
     * pauschales Loeschen bei tunnel_closed wuerfe dann die neue Adresse weg.
     *
     * Kommt eine tunnel_url, werden die offenen tunnel_error des Standorts
     * quittiert: Die Fernwartung geht wieder, der Fehler faerbt nicht mehr.
     */
    public static function nachIngest(PDO $pdo, string $siteId, array $events, int $now): void
    {
        // Je Gateway (msno der Meldung, Spec 2026-10-06-mehrere-geraete): ein
        // Standort mit zwei Gateways hat zwei Tunnel. Ohne msno gilt die 0.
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
                // Aeltere Adressen (ein ueberholter Tunnel) weg, die neue bleibt.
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

    /**
     * Zustand fuer Knopf und Popup.
     *
     * zustand: aus | oeffnet | offen | schliesst
     * fehler:  null oder ['code','text','ts'] - steht NEBEN dem Zustand, weil
     *          ein gescheitertes Beenden die Fernwartung offen laesst.
     *
     * @return array
     */
    public static function zustand(PDO $pdo, string $siteId, int $now, ?int $msno = null): array
    {
        // $msno: Tunnel genau dieses Gateways (Spec 2026-10-06-mehrere-
        // geraete); null wie bisher der ganze Standort.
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
            // detail: Ablauf (Epoche), "0" = dauerhaft, fehlt = alter Agent.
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
                return $erg; // offen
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
                // Beendet. Eine danach eingetroffene neue Adresse haette
                // urlZeile() schon als "offen" geliefert - dann bleibt es so.
                return $erg;
            }
            $warten = 'schliesst';
        }

        // Keine Antwort. Ein alter Agent quittiert den Auftrag als
        // fehlgeschlagen, ohne eine Meldung zu schicken.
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

    /**
     * Reiht tunnel_open/tunnel_close ein (aus action.php herausgeloest, damit
     * Formular und fernwartung-api.php denselben Weg gehen). Rolle, Standort
     * und Audit prueft der Aufrufer; hier: Nonce einloesen, Nutzlast, idem.
     *
     * $daten: nonce, ts, antwort (nur tunnel_open). $von: wer ausloest
     * (Store::addJob()).
     *
     * @return array ['ok'=>bool,'code'=>string,'meldung'=>string]
     */
    public static function auftrag(PDO $pdo, Store $store, string $siteId, string $typ, array $daten, int $now, ?int $von = null, ?string $deviceId = null): array
    {
        if (!isset(self::TYPEN[$typ])) {
            return array('ok' => false, 'code' => 'typ', 'meldung' => 'Unbekannter Auftragstyp.');
        }
        $nonce = isset($daten['nonce']) ? (string)$daten['nonce'] : '';
        $ts    = isset($daten['ts']) && is_numeric($daten['ts']) ? (int)$daten['ts'] : $now;

        // tunnel_open traegt zusaetzlich die HMAC-Antwort aus fm-tunnel.js -
        // ohne sie kann der Agent gar nicht erst pruefen, ob das Passwort
        // stimmt (GENAU drei Felder im payload, nichts sonst). tunnel_close
        // braucht kein Passwort (Spec 5.6: nur tunnel_open ist
        // "privilegiert").
        // rpc_open (Gateway, Spec 2026-10-11-esp32-p4b-fernwartung) traegt
        // dieselben drei Felder, nur mit dem Zweck "rpc_open" im HMAC.
        $mitHmac = $typ === 'tunnel_open' || $typ === 'rpc_open';
        $antwort = ($mitHmac && isset($daten['antwort'])) ? (string)$daten['antwort'] : '';

        if ($nonce === '' || ($mitHmac && $antwort === '')) {
            return array('ok' => false, 'code' => 'unvollstaendig', 'meldung' => 'Die Anfrage ist unvollständig - bitte erneut versuchen.');
        }

        // Challenge::einloesen() VOR addJob(): Pruefen und Verbrennen sind
        // dort EINE Anweisung - ein Wiederholungsversuch mit derselben Nonce
        // kommt nicht doppelt durch. Schlaegt es fehl, entsteht KEIN Auftrag.
        if (!Challenge::einloesen($pdo, $nonce, $siteId, $now)) {
            return array('ok' => false, 'code' => 'challenge', 'meldung' => 'Die Anfrage ist abgelaufen oder wurde schon verwendet - bitte erneut versuchen.');
        }

        $payload = $mitHmac
            ? array('nonce' => $nonce, 'ts' => $ts, 'antwort' => $antwort)
            : array('nonce' => $nonce, 'ts' => $ts);
        // Schalter "dauerhaft offen" im Popup (nur fuer Ausnahmefaelle). Liegt
        // NICHT unter dem HMAC - wer ihn setzen koennte, braucht ohnehin den
        // Signaturschluessel des Servers (Bedingung C); das Passwort (B)
        // bleibt davon unberuehrt. Ein aelterer Agent ignoriert das Feld.
        if ($mitHmac && !empty($daten['dauerhaft'])) {
            $payload['dauer'] = 'dauerhaft';
        }

        // idem aus der Nonce, NICHT aus einem Fuenf-Minuten-Fenster: Ein
        // zweiter Versuch nach einem gescheiterten ersten traegt eine eigene,
        // frisch eingeloeste Nonce und darf nicht als Dublette wegfallen.
        $idem = substr(hash('sha256', $siteId . '|' . $typ . '|' . $nonce), 0, 32);
        // $deviceId: das Gateway, dessen Tunnel gemeint ist; ohne Angabe das
        // primaere (Store::addJob()).
        $store->addJob($siteId, $typ, $payload, $idem, $now, $von, $deviceId);

        // Gateway: die Sitzung entsteht mit dem Auftrag, damit Popup und
        // api/rpc.php sie ab jetzt kennen (Spec 2026-10-11-esp32-p4b, 5).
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

    /** Fehlertext in der aktuellen Sprache; unbekannter Code bleibt roh (alter Agent). */
    public static function fehlerText(string $code): string
    {
        return in_array($code, self::FEHLER_CODES, true) ? Lang::t('fernwartung.fehler_' . $code) : $code;
    }

    /**
     * Fehlertext fuer ein Gateway (Spec 2026-10-11-esp32-p4b-fernwartung):
     * eigener Text, wo der des LoxBerry den LoxBerry nennt, sonst derselbe.
     */
    public static function fehlerTextGateway(string $code): string
    {
        $k = 'fernwartung.gw_fehler_' . $code;
        $t = Lang::t($k);
        return $t !== $k ? $t : self::fehlerText($code);
    }

    /** Endgrund einer Gateway-Sitzung; unbekannter Code bleibt roh. */
    public static function grundTextGateway(string $code): string
    {
        $k = 'fernwartung.gw_grund_' . $code;
        $t = Lang::t($k);
        return $t !== $k ? $t : $code;
    }

    /**
     * Anzeige einer Fernwartungsmeldung im Systemstatus und in Alarmmails
     * ("Titel: Untertitel", Meldungen::titelTeile() trennt am ersten
     * Doppelpunkt), oder null fuer jede andere Quelle. Die Adresse erscheint
     * NIE - sie steht nur im Popup.
     */
    public static function anzeige(string $src, string $msg, ?string $detail = null): ?string
    {
        switch ($src) {
            case self::SRC_URL:
                // Keine Uhrzeit: der Text ist reiner Text, die Zeitzone kennt
                // nur der Browser (Layout::zeit()). detail "0" = dauerhaft.
                return Lang::t('fernwartung.meldung_geoeffnet') . ': '
                    . Lang::t($detail === '0' ? 'fernwartung.meldung_dauerhaft' : 'fernwartung.meldung_laufzeit');
            case self::SRC_ERROR:
                return Lang::t('fernwartung.meldung_fehler') . ': ' . self::fehlerText($msg);
            case self::SRC_CLOSED:
                // Ein aelterer Agent schickt statt des Codes einen deutschen
                // Satz - dann nur der Titel.
                return Lang::t('fernwartung.meldung_beendet')
                    . (in_array($msg, self::GRUENDE, true) ? ': ' . Lang::t('fernwartung.grund_' . $msg) : '');
        }
        return null;
    }

    /** @return array ['code','text','ts'] */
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

    /** Name (sonst E-Mail) dessen, der die Fernwartung zuletzt vor $bis geoeffnet hat. */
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
