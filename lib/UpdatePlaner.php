<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

use FM\Update\Ablauf;
use FM\Update\Fenster;
use FM\Update\Lader;
use FM\Update\Manifest;
use FM\Update\Quelle;
use FM\Update\Wahl;
use FM\Update\ZipLeser;
use PDO;
use Throwable;

require_once __DIR__ . '/Version.php';
require_once __DIR__ . '/ReleaseKey.php';
require_once __DIR__ . '/Lizenz.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/UpdateMail.php';
require_once __DIR__ . '/Wartung.php';
require_once __DIR__ . '/UpdateUpload.php';
require_once __DIR__ . '/Update/Lader.php';
require_once __DIR__ . '/GeraeteUpdate.php';
require_once __DIR__ . '/Statistik.php';

final class UpdatePlaner
{
    const POLL_START_BIS = 5.0;
    const POLL_BUDGET = 8.0;
    const AGENTEN_FRIST = 600;

    public static function root(): string
    {
        return dirname(__DIR__);
    }

    public static function laden(array $cfg): void
    {
        $d = self::datenDir($cfg);
        Lader::laden(__DIR__, $d !== '' ? $d . '/update/lauf' : __DIR__ . '/gibt-es-nicht');
    }

    public static function frisch(array $cfg): bool
    {

        if (!method_exists(Lader::class, 'frisch')) {
            return true;
        }
        $d = self::datenDir($cfg);
        return Lader::frisch(__DIR__, $d !== '' ? $d . '/update/lauf' : __DIR__ . '/gibt-es-nicht');
    }

    public static function ablauf(array $cfg, PDO $pdo, ?callable $holen = null): Ablauf
    {
        self::laden($cfg);
        return Ablauf::fuerInstallation(self::root(), $cfg, $pdo, $holen);
    }

    public static function manuellGesperrt(array $cfg): bool
    {
        if (!isset($cfg['update']) || !is_array($cfg['update'])) {
            return false;
        }
        foreach (array('pruefen', 'auto', 'fenster_utc') as $k) {
            if (array_key_exists($k, $cfg['update'])) {
                return true;
            }
        }
        return false;
    }

    public static function pruefenAus(array $cfg): bool
    {
        return isset($cfg['update']) && is_array($cfg['update'])
            && array_key_exists('pruefen', $cfg['update']) && $cfg['update']['pruefen'] === false;
    }

    public static function indexUrl(array $cfg): ?string
    {
        self::laden($cfg);
        $u = (isset($cfg['update']['quelle']) && is_string($cfg['update']['quelle']) && $cfg['update']['quelle'] !== '')
            ? $cfg['update']['quelle'] : Quelle::INDEX;
        return preg_match('#^https://[^/]+/.+#i', $u) === 1 ? $u : null;
    }

    public static function imPoll(PDO $pdo, array $cfg, int $now, float $pollStart, ?callable $holen = null): void
    {
        if (microtime(true) - $pollStart >= self::POLL_START_BIS || self::datenDir($cfg) === '') {
            return;
        }
        self::laden($cfg);
        if (!Lader::sperren($pdo)) {
            return;
        }
        try {

            UpdateUpload::aufraeumen(self::datenDir($cfg) . '/update', $now);
            $ab = self::ablauf($cfg, $pdo, $holen);
            if ($ab->laeuft()) {
                if (self::frisch($cfg) && self::sollWeiter($pdo, $cfg, $ab, $now)) {
                    $ab->schritt($now, max(1.0, self::POLL_BUDGET - (microtime(true) - $pollStart)));
                }
                return;
            }
            if (self::abschlussMelden($pdo, $cfg, $ab)) {
                return;
            }
            if (self::pruefenAus($cfg)) {
                return;
            }
            if ($now >= (int)self::meta($pdo, 'update_pruefung_termin', '0')) {
                $tag = $now - ($now % 86400);
                self::metaSetzen($pdo, 'update_pruefung_termin', (string)random_int($tag + 86400, $tag + 2 * 86400 - 1));
                self::indexAktualisieren($pdo, $cfg, $now, $holen);

                GeraeteUpdate::indexAktualisieren($pdo, $cfg, $now, $holen);
                self::verfuegbarMelden($pdo, $cfg);
                return;
            }
            self::autoPruefen($pdo, $cfg, $ab, $now, $holen);
        } finally {
            Lader::entsperren($pdo);
        }
    }

    public static function sollWeiter(PDO $pdo, array $cfg, Ablauf $ab, int $now): bool
    {
        $z = $ab->zustand();
        if ($z === null || $z['lauf'] !== 'auto' || in_array($z['schritt'], Ablauf::NACH_AENDERUNG, true)) {
            return true;
        }
        return Fenster::enthaelt(self::einstellungen($pdo, $cfg)['fenster_arr'], $now);
    }

    public static function erneutVersuchen(PDO $pdo): void
    {
        $pdo->exec("DELETE FROM fm_meta WHERE k IN ('update_fehlversion', 'update_termin')");
    }

    private static function autoPruefen(PDO $pdo, array $cfg, Ablauf $ab, int $now, ?callable $holen): void
    {
        $erlaubt = self::autoErlaubt($pdo, $cfg);
        if (!$erlaubt['ok']) {
            if (in_array($erlaubt['grund'], array('entpacken', 'netz', 'daten'), true)) {
                self::nichtMoeglichMelden($pdo, $cfg, $erlaubt['grund']);
            }
            return;
        }
        $e = self::einstellungen($pdo, $cfg);
        $termin = (int)self::meta($pdo, 'update_termin', '0');
        if ($termin === 0 || self::meta($pdo, 'update_termin_fenster', '') !== $e['fenster']) {
            self::terminSetzen($pdo, $e, $now);
            return;
        }
        if ($now < $termin) {
            return;
        }
        $ende = Fenster::naechstes($e['fenster_arr'], $termin)[1];
        self::terminSetzen($pdo, $e, $ende);
        if ($now >= $ende) {
            return;
        }
        $liste = self::indexAktualisieren($pdo, $cfg, $now, $holen);
        if ($liste === null) {
            return;
        }
        $ziele = Wahl::auto(Version::aktuell(), $liste, Lizenz::updatesBis($pdo), true, PHP_VERSION);
        $fehl = self::meta($pdo, 'update_fehlversion', '');
        foreach ($ziele as $z) {
            if ($z['v'] === $fehl) {
                return;
            }
        }
        if (count($ziele) > 0) {
            $ab->starteAuto($ziele, Quelle::basis((string)self::indexUrl($cfg)), Version::aktuell(), $now);
        }
    }

    private static function terminSetzen(PDO $pdo, array $e, int $ab): void
    {
        self::metaSetzen($pdo, 'update_termin', (string)Fenster::termin($e['fenster_arr'], $ab, 'random_int'));
        self::metaSetzen($pdo, 'update_termin_fenster', $e['fenster']);
    }

    public static function einstellungen(PDO $pdo, array $cfg): array
    {
        self::laden($cfg);
        $u = (isset($cfg['update']) && is_array($cfg['update'])) ? $cfg['update'] : array();
        $autoGesperrt = array_key_exists('auto', $u) && is_bool($u['auto']);
        $auto = $autoGesperrt ? $u['auto'] : (self::meta($pdo, 'update_auto', '1') === '1');
        $fe = Fenster::effektiv($cfg, self::meta($pdo, 'update_fenster', ''));
        return array(
            'auto' => $auto, 'auto_gesperrt' => $autoGesperrt,
            'fenster' => Fenster::text($fe['fenster']), 'fenster_arr' => $fe['fenster'],
            'fenster_gesperrt' => $fe['quelle'] === 'config', 'fenster_fehler' => $fe['fehler'],
        );
    }

    public static function speichern(PDO $pdo, array $cfg, bool $auto, string $fensterUtc, ?int $now = null): array
    {
        $e = self::einstellungen($pdo, $cfg);
        $f = null;
        if (!$e['fenster_gesperrt']) {
            $f = Fenster::parsen($fensterUtc);
            if ($f === null) {
                return array('ok' => false, 'code' => 'fenster');
            }
        }
        if (!$e['auto_gesperrt']) {
            self::metaSetzen($pdo, 'update_auto', $auto ? '1' : '0');
        }
        if ($f !== null) {
            self::metaSetzen($pdo, 'update_fenster', Fenster::text($f));
        }

        self::terminSetzen($pdo, self::einstellungen($pdo, $cfg), $now !== null ? $now : time());
        return array('ok' => true, 'code' => '');
    }

    public static function autoErlaubt(PDO $pdo, array $cfg): array
    {
        if (self::pruefenAus($cfg)) {
            return array('ok' => false, 'grund' => 'pruefen_aus');
        }
        if (!Lizenz::hat(Lizenz::stufeDesPartners($pdo), 'maintenance')) {
            return array('ok' => false, 'grund' => 'lizenz');
        }
        if (Lizenz::updatesBis($pdo) === null) {
            return array('ok' => false, 'grund' => 'upd');
        }
        if (!self::einstellungen($pdo, $cfg)['auto']) {
            return array('ok' => false, 'grund' => 'aus');
        }
        foreach (self::voraussetzungen($cfg) as $k => $ok) {
            if (!$ok) {
                return array('ok' => false, 'grund' => $k);
            }
        }
        return array('ok' => true, 'grund' => '');
    }

    public static function voraussetzungen(array $cfg): array
    {
        self::laden($cfg);
        $d = self::datenDir($cfg);
        return array(
            'entpacken' => ZipLeser::moeglich(),
            'netz'      => Quelle::moeglich(),
            'daten'     => $d !== '' && is_dir($d) && is_writable($d),
        );
    }

    public static function indexAktualisieren(PDO $pdo, array $cfg, int $now, ?callable $holen = null, ?string $pub32 = null): ?array
    {
        self::laden($cfg);
        $url = self::indexUrl($cfg);
        if ($url === null || self::pruefenAus($cfg)) {
            return null;
        }
        self::metaSetzen($pdo, 'update_index_zeit', (string)$now);
        $r = call_user_func($holen !== null ? $holen : array(Quelle::class, 'holen'), $url);
        if ($r['status'] !== 200) {
            return null;
        }
        $liste = Manifest::versionsliste($r['body'], $pub32 !== null ? $pub32 : ReleaseKey::pub());
        if ($liste === null) {
            error_log('fm update: Versionsliste verworfen (Signatur oder Form)');
            return null;
        }
        self::metaSetzen($pdo, 'update_index', (string)json_encode($liste, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $liste;
    }

    private static function gecachteListe(PDO $pdo): array
    {
        $l = json_decode(self::meta($pdo, 'update_index', '[]'), true);
        return is_array($l) ? $l : array();
    }

    private static function neueste(PDO $pdo): ?array
    {
        $neu = Wahl::neuere(Version::aktuell(), self::gecachteListe($pdo));
        return count($neu) > 0 ? $neu[count($neu) - 1] : null;
    }

    public static function verfuegbarMelden(PDO $pdo, array $cfg, ?callable $sender = null): void
    {
        self::laden($cfg);
        $neu = self::neueste($pdo);
        if ($neu === null || self::meta($pdo, 'update_mail_verfuegbar', '') === $neu['v']) {
            return;
        }
        self::metaSetzen($pdo, 'update_mail_verfuegbar', $neu['v']);
        $upd = Lizenz::updatesBis($pdo);
        if (self::autoErlaubt($pdo, $cfg)['ok'] && $upd !== null && $neu['datum'] <= $upd) {
            return;
        }
        UpdateMail::senden($pdo, $cfg, function () use ($neu) {
            $absaetze = array(Lang::t('update.mail.verfuegbar_text', $neu['v'], Version::aktuell()));
            if (self::hinweis($neu) !== '') {
                $absaetze[] = self::hinweis($neu);
            }
            $absaetze[] = Lang::t('update.mail.ort');
            return array(Lang::t('update.mail.verfuegbar_betreff', $neu['v']), $absaetze);
        }, $sender);
    }

    private static function nichtMoeglichMelden(PDO $pdo, array $cfg, string $grund): void
    {
        $neu = self::neueste($pdo);
        $upd = Lizenz::updatesBis($pdo);
        if ($neu === null || $upd === null || $neu['datum'] > $upd) {
            return;
        }
        $schluessel = $grund . '|' . $neu['v'];
        if (self::meta($pdo, 'update_mail_nicht_moeglich', '') === $schluessel) {
            return;
        }
        self::metaSetzen($pdo, 'update_mail_nicht_moeglich', $schluessel);
        UpdateMail::senden($pdo, $cfg, function () use ($neu, $grund) {
            return array(Lang::t('update.mail.nicht_moeglich_betreff'), array(
                Lang::t('update.mail.nicht_moeglich_text', $neu['v'], Lang::t('update.vor.' . $grund)),
                Lang::t('update.mail.ort'),
            ));
        });
    }

    public static function abschlussMelden(PDO $pdo, array $cfg, Ablauf $ab, ?callable $sender = null): bool
    {
        $z = $ab->zustand();
        if ($z === null || !empty($z['gemeldet']) || !in_array($z['schritt'], Ablauf::ENDE, true)) {
            return false;
        }
        $ab->markiereGemeldet();
        if ($z['schritt'] === 'fertig') {

            self::metaSetzen($pdo, 'update_zuletzt', (string)(int)($z['aktualisiert'] ?? time()));
            UpdateMail::senden($pdo, $cfg, function () use ($z) {
                $absaetze = array(Lang::t('update.mail.fertig_text', $z['start_v'], $z['ziel_v']));
                if (count($z['geaendert']) > 0) {
                    $absaetze[] = Lang::t('update.geaendert', (string)count($z['geaendert']));
                }
                return array(Lang::t('update.mail.fertig_betreff', $z['ziel_v']), $absaetze);
            }, $sender);
            return true;
        }

        $nachAenderung = $z['schritt'] === 'zurueckgespielt'
            || in_array((string)$z['fehler_schritt'], Ablauf::NACH_AENDERUNG, true);
        if ($z['lauf'] === 'auto' && $nachAenderung) {
            self::metaSetzen($pdo, 'update_fehlversion', (string)$z['ziel_v']);
        }
        UpdateMail::senden($pdo, $cfg, function () use ($z, $nachAenderung) {
            $absaetze = array(Lang::t('update.mail.fehler_text', (string)$z['ziel_v'], Lang::t('update.schritt.' . $z['fehler_schritt']), $z['fehler']));
            if ($z['schritt'] === 'zurueckgespielt') {
                $absaetze[] = Lang::t('update.mail.zurueckgespielt');
            } elseif ($nachAenderung) {
                $absaetze[] = Lang::t('update.mail.nicht_zurueckgespielt');
            } else {

                $absaetze[] = Lang::t('update.mail.unveraendert', Version::aktuell());
                if ($z['lauf'] === 'auto') {
                    $absaetze[] = Lang::t('update.mail.erneut');
                }
            }
            $absaetze[] = Lang::t('update.mail.ort');
            return array(Lang::t('update.mail.fehler_betreff', (string)$z['ziel_v']), $absaetze);
        }, $sender);
        return true;
    }

    public static function uebersicht(PDO $pdo, array $cfg, int $now): array
    {
        self::laden($cfg);
        $inst = Version::aktuell();
        $maint = Lizenz::hat(Lizenz::stufeDesPartners($pdo), 'maintenance');
        $upd = Lizenz::updatesBis($pdo);
        $verf = array();
        foreach (Wahl::neuere($inst, self::gecachteListe($pdo)) as $e) {
            $e['nur_manuell'] = !$maint || $upd === null || $e['datum'] > $upd;
            $verf[] = $e;
        }
        $ein = self::einstellungen($pdo, $cfg);
        $zustand = null;
        $laeuft = false;
        try {
            $ab = self::ablauf($cfg, $pdo);
            $z = $ab->zustand();
            $laeuft = $ab->laeuft();
            if ($z !== null) {
                $zustand = array(
                    'lauf' => $z['lauf'], 'schritt' => $z['schritt'], 'start_v' => $z['start_v'], 'ziel_v' => $z['ziel_v'],
                    'fehler' => $z['fehler'], 'fehler_schritt' => $z['fehler_schritt'], 'geaendert' => $z['geaendert'],
                    'pos' => $z['pos'], 'gesamt' => $z['manifest_neu'] !== null ? count($z['manifest_neu']['dateien']) : 0,
                    'fortschritt' => $ab->fortschritt(), 'log' => is_file($ab->logPfad()),
                );
            }
        } catch (Throwable $e) {
            $zustand = null;
        }
        return array(
            'installiert' => $inst, 'verfuegbar' => $verf,
            'letzte_pruefung' => (int)self::meta($pdo, 'update_index_zeit', '0'),
            'letztes_update' => (int)self::meta($pdo, 'update_zuletzt', '0'),
            'pruefen_aus' => self::pruefenAus($cfg), 'manuell_gesperrt' => self::manuellGesperrt($cfg),
            'maintenance' => $maint, 'upd' => $upd,
            'auto' => $ein['auto'], 'auto_gesperrt' => $ein['auto_gesperrt'],
            'fenster' => $ein['fenster'], 'fenster_gesperrt' => $ein['fenster_gesperrt'], 'fenster_fehler' => $ein['fenster_fehler'],
            'naechster_termin' => (int)self::meta($pdo, 'update_termin', '0'),
            'voraussetzungen' => self::voraussetzungen($cfg),
            'agenten' => self::agentenAktiv($pdo, $now),
            'zustand' => $zustand, 'laeuft' => $laeuft,
            'fehlversion' => self::meta($pdo, 'update_fehlversion', ''),
            'upload' => self::datenDir($cfg) !== '' ? UpdateUpload::bereit(self::datenDir($cfg) . '/update') : null,
            'wartung_aktiv' => Wartung::aktiv($now),

            'geraete' => GeraeteUpdate::anzeige($pdo, $cfg),

            'statistik' => Statistik::einstellungen($pdo, $cfg) + array('daten' => Statistik::daten($pdo)),
        );
    }

    private static function hinweis(array $e): string
    {
        $h = isset($e['hinweis'][Lang::aktuell()]) ? (string)$e['hinweis'][Lang::aktuell()] : '';
        return $h !== '' ? $h : (isset($e['hinweis']['de']) ? (string)$e['hinweis']['de'] : '');
    }

    private static function agentenAktiv(PDO $pdo, int $now): bool
    {
        $st = $pdo->prepare("SELECT COUNT(*) FROM fm_site WHERE state = 'active' AND last_seen >= ?");
        $st->execute(array($now - self::AGENTEN_FRIST));
        return (int)$st->fetchColumn() > 0;
    }

    private static function datenDir(array $cfg): string
    {
        return (isset($cfg['data_dir']) && is_string($cfg['data_dir'])) ? rtrim($cfg['data_dir'], '/') : '';
    }

    private static function meta(PDO $pdo, string $k, string $vorgabe): string
    {
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array($k));
        $v = $st->fetchColumn();
        return ($v === false) ? $vorgabe : (string)$v;
    }

    private static function metaSetzen(PDO $pdo, string $k, string $v): void
    {
        $st = $pdo->prepare('INSERT INTO fm_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
        $st->execute(array($k, $v));
    }
}
