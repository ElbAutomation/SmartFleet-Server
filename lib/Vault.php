<?php
declare(strict_types=1);

namespace FM;

use PDO;
use Throwable;

// Standort-Tresor: haelt nur Chiffretext und oeffentliche Schluessel. Der
// Server sieht nie ein Klartextgeheimnis und kann keine Version des
// Verschluesselungsschluessels selbst beglaubigen - das tut die Identitaet.
final class Vault
{
    const MAX_CIPHER  = 8192;
    const MAX_RING    = 65536;
    const MAX_ENTRIES = 200;
    const MIN_ITER    = 600000;
    const MAX_ITER    = 5000000;
    // ms<msno> mit standortweiter Nummer, tunnel (erstes Geraet) bzw.
    // tunnel<msno des Geraets> (Spec 2026-10-06-mehrere-geraete, 5.5).
    const KEY_RE      = '/^(ms[0-9]{1,6}|tunnel[0-9]{0,6}|manuell:[A-Za-z0-9_-]{8,32})$/';

    public static function encNachricht(string $siteId, int $version, string $encPubB64): string
    {
        return "smartfleet-vault-enc-v1\n" . $siteId . "\n" . $version . "\n" . $encPubB64;
    }

    private static function feld($b64, int $bytes): ?string
    {
        if (!is_string($b64) || $b64 === '') {
            return null;
        }
        try {
            $raw = B64::decode($b64);
        } catch (Throwable $e) {
            return null;
        }
        return strlen($raw) === $bytes ? $raw : null;
    }

    private static function signaturOk(string $siteId, int $version, string $identPub, string $encPub, string $sig): bool
    {
        $ident = self::feld($identPub, 32);
        $s = self::feld($sig, 64);
        if ($ident === null || $s === null || self::feld($encPub, 32) === null) {
            return false;
        }
        return Ed::verify($ident, self::encNachricht($siteId, $version, $encPub), $s);
    }

    public static function einrichten(PDO $pdo, string $siteId, array $v, int $now): array
    {
        if (self::oeffentlich($pdo, $siteId) !== null) {
            return array('ok' => false, 'code' => 'vorhanden');
        }
        $iter = isset($v['kdf_iter']) ? (int)$v['kdf_iter'] : 0;
        $ring = isset($v['ring_wrap']) && is_string($v['ring_wrap']) ? $v['ring_wrap'] : '';
        if (self::feld($v['kdf_salt'] ?? null, 16) === null || $iter < self::MIN_ITER || $iter > self::MAX_ITER
            || $ring === '' || strlen($ring) > self::MAX_RING) {
            return array('ok' => false, 'code' => 'ungueltig');
        }
        if (!self::signaturOk($siteId, 1, (string)($v['ident_pub'] ?? ''), (string)($v['enc_pub'] ?? ''), (string)($v['enc_sig'] ?? ''))) {
            return array('ok' => false, 'code' => 'signatur');
        }
        // Wiederherstellungscode (Spec 2026-10-21-backup-tresor, 6): optional,
        // aber wenn, dann vollstaendig. wh_bestaetigt setzt der Ablauf
        // "Standort anlegen", der den Haken vor dem Absenden verlangt.
        $wh = self::whFelder($v);
        if ($wh === false) {
            return array('ok' => false, 'code' => 'ungueltig');
        }
        $pdo->prepare('INSERT INTO fm_vault (site_id,kdf_salt,kdf_iter,ident_pub,enc_pub,enc_sig,key_version,ring_wrap,updated_at,'
            . 'wh_salt,wh_schluessel,wh_ring,wh_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute(array($siteId, $v['kdf_salt'], $iter, $v['ident_pub'], $v['enc_pub'], $v['enc_sig'], 1, $ring, $now,
                $wh === null ? null : $wh['wh_salt'], $wh === null ? null : $wh['wh_schluessel'], $wh === null ? null : $wh['wh_ring'],
                ($wh !== null && !empty($v['wh_bestaetigt'])) ? $now : null));
        return array('ok' => true, 'code' => '');
    }

    /**
     * Die drei Werte des Wiederherstellungscodes aus $v: null = keine
     * angegeben, false = angegeben, aber unbrauchbar. wh_schluessel ist der
     * Zufallsschluessel (32 Byte) mit AES-GCM verpackt: IV 12 + 32 + Tag 16.
     *
     * @return array|null|false
     */
    private static function whFelder(array $v)
    {
        if (!isset($v['wh_salt']) && !isset($v['wh_schluessel']) && !isset($v['wh_ring'])) {
            return null;
        }
        $ring = isset($v['wh_ring']) && is_string($v['wh_ring']) ? $v['wh_ring'] : '';
        if (self::feld($v['wh_salt'] ?? null, 16) === null || self::feld($v['wh_schluessel'] ?? null, 60) === null
            || $ring === '' || strlen($ring) > self::MAX_RING) {
            return false;
        }
        return array('wh_salt' => (string)$v['wh_salt'], 'wh_schluessel' => (string)$v['wh_schluessel'], 'wh_ring' => $ring);
    }

    /** Was der Browser zum Einloesen des Codes braucht, dazu der oeffentliche Teil fuer FMVault.pruefen(). */
    public static function whLesen(PDO $pdo, string $siteId): ?array
    {
        $st = $pdo->prepare('SELECT kdf_iter, ident_pub, enc_pub, enc_sig, key_version, wh_salt, wh_schluessel, wh_ring FROM fm_vault WHERE site_id = ?');
        $st->execute(array($siteId));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || $r['wh_salt'] === null || $r['wh_salt'] === '') {
            return null;
        }
        $r['kdf_iter'] = (int)$r['kdf_iter'];
        $r['key_version'] = (int)$r['key_version'];
        return $r;
    }

    /** Hat der Tresor einen bestaetigten Wiederherstellungscode? null = kein Tresor. */
    public static function whBestaetigt(PDO $pdo, string $siteId): ?bool
    {
        $st = $pdo->prepare('SELECT wh_at FROM fm_vault WHERE site_id = ?');
        $st->execute(array($siteId));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        return $r['wh_at'] !== null;
    }

    /**
     * Neuer Schluesselbund-Umschlag mit neuem Wiederherstellungscode
     * (Reiter Wartung, nach einer Wiederherstellung): der Browser hat den
     * Bund mit dem Masterpasswort oder dem alten Code geoeffnet und schickt
     * ihn neu umhuellt (ring_wrap, kdf_salt, kdf_iter) samt den drei neuen
     * Werten. key_version muss stimmen - dazwischen erneuert, gewinnt das
     * Erneuern. Der alte Code ist danach wertlos; wh_at bleibt leer bis zur
     * Bestaetigung.
     */
    public static function whSetzen(PDO $pdo, string $siteId, array $v, int $now): array
    {
        if (self::ganz($pdo, $siteId) === null) {
            return array('ok' => false, 'code' => 'unbekannt');
        }
        $wh = self::whFelder($v);
        $ring = isset($v['ring_wrap']) && is_string($v['ring_wrap']) ? $v['ring_wrap'] : '';
        $iter = isset($v['kdf_iter']) ? (int)$v['kdf_iter'] : 0;
        if (!is_array($wh) || $ring === '' || strlen($ring) > self::MAX_RING || self::feld($v['kdf_salt'] ?? null, 16) === null
            || $iter < self::MIN_ITER || $iter > self::MAX_ITER) {
            return array('ok' => false, 'code' => 'ungueltig');
        }
        $st = $pdo->prepare('UPDATE fm_vault SET kdf_salt = ?, kdf_iter = ?, ring_wrap = ?, wh_salt = ?, wh_schluessel = ?, wh_ring = ?, '
            . 'wh_at = NULL, updated_at = ? WHERE site_id = ? AND key_version = ?');
        $st->execute(array($v['kdf_salt'], $iter, $ring, $wh['wh_salt'], $wh['wh_schluessel'], $wh['wh_ring'], $now, $siteId,
            isset($v['key_version']) ? (int)$v['key_version'] : 0));
        return $st->rowCount() === 1 ? array('ok' => true, 'code' => '') : array('ok' => false, 'code' => 'konflikt');
    }

    /**
     * Tresore, die beim Anlegen eines Standorts entstanden sind (Spec
     * 2026-10-21-backup-tresor, 8), dessen Code aber nie eingeloest wurde:
     * kein Standort und kein offener Code mit dieser Kennung mehr.
     */
    public static function verwaisteEntfernen(PDO $pdo, int $now): int
    {
        $st = $pdo->prepare('SELECT v.site_id FROM fm_vault v LEFT JOIN fm_site s ON s.id = v.site_id WHERE s.id IS NULL');
        $st->execute();
        $offen = $pdo->prepare('SELECT 1 FROM fm_enroll_token WHERE site_id = ? AND used_at IS NULL AND expires_at > ? LIMIT 1');
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $offen->execute(array((string)$id, $now));
            if ($offen->fetchColumn() === false) {
                self::entfernen($pdo, (string)$id);
                $n++;
            }
        }
        return $n;
    }

    /**
     * Ist $siteId als neue Standortkennung frei? Weder Standort, Gateway,
     * Tresor noch ein Code tragen sie.
     */
    public static function kennungFrei(PDO $pdo, string $siteId): bool
    {
        if (preg_match('/\Asite:[0-9a-f]{16}\z/', $siteId) !== 1) {
            return false;
        }
        foreach (array('SELECT 1 FROM fm_site WHERE id = ?', 'SELECT 1 FROM fm_device WHERE id = ?',
                       'SELECT 1 FROM fm_vault WHERE site_id = ?', 'SELECT 1 FROM fm_enroll_token WHERE site_id = ?') as $sql) {
            $st = $pdo->prepare($sql);
            $st->execute(array($siteId));
            if ($st->fetchColumn() !== false) {
                return false;
            }
        }
        return true;
    }

    /** Quelle der Systemstatus-Meldungen zum Tresor (Spec 2026-10-21-backup-tresor, 6 und 7). */
    const MELDUNG_SRC = 'vault';
    const MELDUNGEN = array(
        'tresor_fehlt' => array('error', 'Kein Passwort Tresor eingerichtet. Backups und Projektdateien werden nicht gespeichert.'),
        'tresor_ohne_wiederherstellung' => array('warn', 'Für den Passwort Tresor gibt es keinen Wiederherstellungscode.'),
    );

    /**
     * Im Sync des Standorts: ohne Tresor ein Fehler, ohne bestaetigten
     * Wiederherstellungscode eine Warnung, je hoechstens einmal am Tag -
     * quittiert bleibt eine Meldung bis zum naechsten Tag aus. Die jeweils
     * andere wird geloescht, sobald sie nicht mehr zutrifft.
     */
    public static function meldungenImSync(PDO $pdo, string $siteId, int $now, ?bool $wh = null, bool $whGelesen = false): void
    {
        require_once __DIR__ . '/Events.php';
        // $whGelesen: der Sync hat fm_vault schon gelesen (fuerSync()).
        if (!$whGelesen) {
            $wh = self::whBestaetigt($pdo, $siteId);
        }
        $gilt = $wh === null ? 'tresor_fehlt' : ($wh ? '' : 'tresor_ohne_wiederherstellung');
        // Die vorhandenen Tresor-Meldungen des Standorts in EINER Abfrage
        // (Serveroptimierung M12) - der Sync ruft das bei jedem Poll.
        $st = $pdo->prepare('SELECT sev, msg, MAX(last_ts) FROM fm_event WHERE site_id = ? AND src = ? AND msno = ? GROUP BY sev, msg');
        $st->execute(array($siteId, self::MELDUNG_SRC, Events::MSNO_SERVER));
        $da = array();
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) {
            $da[$r[0] . "\n" . $r[1]] = (int)$r[2];
        }
        foreach (self::MELDUNGEN as $code => $m) {
            $zuletzt = isset($da[$m[0] . "\n" . $m[1]]) ? $da[$m[0] . "\n" . $m[1]] : null;
            if ($code !== $gilt) {
                if ($zuletzt !== null) {
                    Events::loeschen($pdo, $siteId, $m[0], self::MELDUNG_SRC, Events::MSNO_SERVER, $m[1]);
                }
                continue;
            }
            if ($zuletzt === null || $zuletzt <= $now - 86400) {
                Events::note($pdo, $siteId, $m[0], self::MELDUNG_SRC, $m[1], $now, Events::MSNO_SERVER, $code);
            }
        }
    }

    public static function meldungLoeschen(PDO $pdo, string $siteId, string $code): void
    {
        if (!isset(self::MELDUNGEN[$code])) {
            return;
        }
        require_once __DIR__ . '/Events.php';
        $m = self::MELDUNGEN[$code];
        $st = $pdo->prepare('SELECT 1 FROM fm_event WHERE site_id = ? AND sev = ? AND src = ? AND msno = ? AND msg = ? LIMIT 1');
        $st->execute(array($siteId, $m[0], self::MELDUNG_SRC, Events::MSNO_SERVER, $m[1]));
        if ($st->fetchColumn() !== false) {
            Events::loeschen($pdo, $siteId, $m[0], self::MELDUNG_SRC, Events::MSNO_SERVER, $m[1]);
        }
    }

    /** Der Inhaber hat den Haken "sicher aufbewahrt" gesetzt. */
    public static function whBestaetigen(PDO $pdo, string $siteId, int $now): bool
    {
        $st = $pdo->prepare('UPDATE fm_vault SET wh_at = ? WHERE site_id = ? AND wh_salt IS NOT NULL');
        $st->execute(array($now, $siteId));
        return $st->rowCount() === 1;
    }

    public static function oeffentlich(PDO $pdo, string $siteId): ?array
    {
        $st = $pdo->prepare('SELECT ident_pub, enc_pub, enc_sig, key_version FROM fm_vault WHERE site_id = ?');
        $st->execute(array($siteId));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        $r['key_version'] = (int)$r['key_version'];
        return $r;
    }

    /**
     * Fuer den Sync in EINER Abfrage (Serveroptimierung M9): der oeffentliche
     * Teil wie oeffentlich() und, ob der Wiederherstellungscode bestaetigt
     * ist (whBestaetigt()). null ohne Tresor.
     *
     * @return array{0: array, 1: bool}|null [oeffentlich, wh bestaetigt]
     */
    public static function fuerSync(PDO $pdo, string $siteId): ?array
    {
        $st = $pdo->prepare('SELECT ident_pub, enc_pub, enc_sig, key_version, wh_at FROM fm_vault WHERE site_id = ?');
        $st->execute(array($siteId));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        $wh = $r['wh_at'] !== null;
        unset($r['wh_at']);
        $r['key_version'] = (int)$r['key_version'];
        return array($r, $wh);
    }

    /**
     * Wie oeffentlich(), aber nur, wenn enc_pub die Signatur der Identitaet
     * traegt - Voraussetzung, bevor der Server etwas fuer diesen Schluessel
     * versiegelt (Projektdateien, Spec 2026-10-20, 4.2). Ein in der
     * Datenbank untergeschobenes enc_pub fiele hier auf.
     */
    public static function oeffentlichGeprueft(PDO $pdo, string $siteId): ?array
    {
        $t = self::oeffentlich($pdo, $siteId);
        if ($t === null || !self::signaturOk($siteId, $t['key_version'], (string)$t['ident_pub'], (string)$t['enc_pub'], (string)$t['enc_sig'])) {
            return null;
        }
        return $t;
    }

    public static function ganz(PDO $pdo, string $siteId): ?array
    {
        $st = $pdo->prepare('SELECT kdf_salt, kdf_iter, ident_pub, enc_pub, enc_sig, key_version, ring_wrap FROM fm_vault WHERE site_id = ?');
        $st->execute(array($siteId));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        $r['kdf_iter'] = (int)$r['kdf_iter'];
        $r['key_version'] = (int)$r['key_version'];
        return $r;
    }

    public static function annehmen(PDO $pdo, string $siteId, array $liste, string $herkunft, int $now): array
    {
        if ($herkunft !== 'agent' && $herkunft !== 'ui') {
            return array();
        }
        $o = self::oeffentlich($pdo, $siteId);
        if ($o === null) {
            return array();
        }
        $angenommen = array();
        $n = 0;
        foreach ($liste as $e) {
            if (++$n > self::MAX_ENTRIES) {
                break;
            }
            if (!is_array($e) || !isset($e['entry_key'], $e['cipher']) || !is_string($e['entry_key']) || !is_string($e['cipher'])) {
                continue;
            }
            $k = $e['entry_key'];
            $ver = isset($e['key_version']) ? (int)$e['key_version'] : 0;
            if (!preg_match(self::KEY_RE, $k) || $ver < 1 || $ver > $o['key_version']
                || $e['cipher'] === '' || strlen($e['cipher']) > self::MAX_CIPHER) {
                continue;
            }
            $manuell = strpos($k, 'manuell:') === 0;
            if (($herkunft === 'agent' && $manuell) || ($herkunft === 'ui' && !$manuell)) {
                continue;
            }
            $pdo->prepare('INSERT INTO fm_vault_entry (site_id,entry_key,key_version,rev,cipher,updated_at) VALUES (?,?,?,1,?,?) '
                . 'ON DUPLICATE KEY UPDATE key_version=VALUES(key_version), cipher=VALUES(cipher), updated_at=VALUES(updated_at), rev=rev+1')
                ->execute(array($siteId, $k, $ver, $e['cipher'], $now));
            $angenommen[] = $k;
        }
        return $angenommen;
    }

    public static function eintraege(PDO $pdo, string $siteId): array
    {
        $st = $pdo->prepare('SELECT entry_key, key_version, rev, cipher, updated_at FROM fm_vault_entry WHERE site_id = ? ORDER BY entry_key');
        $st->execute(array($siteId));
        $out = array();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['key_version'] = (int)$r['key_version'];
            $r['rev'] = (int)$r['rev'];
            $r['updated_at'] = (int)$r['updated_at'];
            $out[] = $r;
        }
        return $out;
    }

    public static function erneuern(PDO $pdo, string $siteId, array $neu, array $eintraege, int $now): array
    {
        $ganz = self::ganz($pdo, $siteId);
        if ($ganz === null) {
            return array('ok' => false, 'code' => 'unbekannt');
        }
        $ver = isset($neu['key_version']) ? (int)$neu['key_version'] : 0;
        $ring = isset($neu['ring_wrap']) && is_string($neu['ring_wrap']) ? $neu['ring_wrap'] : '';
        $iter = isset($neu['kdf_iter']) ? (int)$neu['kdf_iter'] : 0;
        if ($ver !== $ganz['key_version'] + 1 || $ring === '' || strlen($ring) > self::MAX_RING
            || self::feld($neu['kdf_salt'] ?? null, 16) === null || $iter < self::MIN_ITER || $iter > self::MAX_ITER) {
            return array('ok' => false, 'code' => 'ungueltig');
        }
        if (!self::signaturOk($siteId, $ver, $ganz['ident_pub'], (string)($neu['enc_pub'] ?? ''), (string)($neu['enc_sig'] ?? ''))) {
            return array('ok' => false, 'code' => 'signatur');
        }
        $pdo->beginTransaction();
        try {
            $k = $pdo->prepare('UPDATE fm_vault SET kdf_salt=?, kdf_iter=?, enc_pub=?, enc_sig=?, key_version=?, ring_wrap=?, updated_at=? WHERE site_id=? AND key_version=?');
            $k->execute(array($neu['kdf_salt'], $iter, $neu['enc_pub'], $neu['enc_sig'], $ver, $ring, $now, $siteId, $ganz['key_version']));
            if ($k->rowCount() !== 1) {
                // Eine parallele Rotation war schneller: Eintraege nicht anfassen,
                // sonst laegen sie unter einem Schluessel, den der Tresor nicht kennt.
                $pdo->rollBack();
                return array('ok' => false, 'code' => 'konflikt');
            }
            // Der Wiederherstellungscode gilt weiter: der Browser huellt den
            // erneuerten Schluesselbund mit demselben Zufallsschluessel neu
            // ein (wh_ring). Ohne diese Angabe oeffnete der Code nur den
            // alten Bund ohne den neuen Schluessel.
            $whRing = isset($neu['wh_ring']) && is_string($neu['wh_ring']) ? $neu['wh_ring'] : '';
            if ($whRing !== '' && strlen($whRing) <= self::MAX_RING) {
                $pdo->prepare('UPDATE fm_vault SET wh_ring = ? WHERE site_id = ? AND wh_salt IS NOT NULL')->execute(array($whRing, $siteId));
            }
            $u = $pdo->prepare('UPDATE fm_vault_entry SET key_version=?, cipher=?, rev=rev+1, updated_at=? WHERE site_id=? AND entry_key=? AND rev=?');
            foreach ($eintraege as $e) {
                if (!is_array($e) || !isset($e['entry_key'], $e['cipher'], $e['rev']) || !is_string($e['cipher'])
                    || strlen($e['cipher']) > self::MAX_CIPHER || !preg_match(self::KEY_RE, (string)$e['entry_key'])) {
                    continue;
                }
                $u->execute(array($ver, $e['cipher'], $now, $siteId, $e['entry_key'], (int)$e['rev']));
            }
            $pdo->commit();
        } catch (Throwable $t) {
            $pdo->rollBack();
            throw $t;
        }
        return array('ok' => true, 'code' => '');
    }

    public static function eintragLoeschen(PDO $pdo, string $siteId, string $key): bool
    {
        if (strpos($key, 'manuell:') !== 0) {
            return false;
        }
        $st = $pdo->prepare('DELETE FROM fm_vault_entry WHERE site_id = ? AND entry_key = ?');
        $st->execute(array($siteId, $key));
        return $st->rowCount() === 1;
    }

    /**
     * Widerruf eines Geraets an einem Standort mit mehreren Geraeten: nur seine
     * Eintraege (Spec 2026-10-06-mehrere-geraete, 5.5), nicht die der anderen.
     *
     * @param string[] $keys
     */
    public static function eintraegeLoeschenFuer(PDO $pdo, string $siteId, array $keys): int
    {
        $n = 0;
        $del = $pdo->prepare('DELETE FROM fm_vault_entry WHERE site_id = ? AND entry_key = ?');
        foreach ($keys as $k) {
            $del->execute(array($siteId, (string)$k));
            $n += $del->rowCount();
        }
        return $n;
    }

    public static function eintraegeLoeschen(PDO $pdo, string $siteId): int
    {
        $st = $pdo->prepare('DELETE FROM fm_vault_entry WHERE site_id = ?');
        $st->execute(array($siteId));
        return $st->rowCount();
    }

    public static function entfernen(PDO $pdo, string $siteId): void
    {
        self::eintraegeLoeschen($pdo, $siteId);
        $pdo->prepare('DELETE FROM fm_vault WHERE site_id = ?')->execute(array($siteId));
    }
}
