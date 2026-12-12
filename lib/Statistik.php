<?php
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Version.php';
require_once __DIR__ . '/Lizenz.php';

/**
 * Installationsstatistik (Spec 2026-10-30-installationsstatistik): einmal am
 * Tag eine anonyme Meldung an smartfleetmanager.de. Gesendet werden genau die
 * sieben Felder aus daten(), nichts sonst - die Liste steht so auch im
 * Hinweistext der Einrichtung und im Reiter Updates.
 *
 * Zustand in fm_meta: statistik_an ('1'/'0', fehlt = aus), statistik_id,
 * statistik_termin, statistik_zuletzt. Die Migration 080 schaltet bestehende
 * Installationen einmalig ein (INSERT IGNORE - ein spaeteres Ausschalten
 * ueberlebt jedes weitere Update); die Einrichtung ueberschreibt den Wert
 * danach mit dem Haken.
 */
final class Statistik
{
    const URL = 'https://www.smartfleetmanager.de/statistik/melden.php';

    /** @return array{an: bool, gesperrt: bool, id: string, zuletzt: int} */
    public static function einstellungen(PDO $pdo, array $cfg): array
    {
        $gesperrt = array_key_exists('statistik', $cfg) && is_bool($cfg['statistik']);
        return array(
            'an'       => $gesperrt ? $cfg['statistik'] : self::meta($pdo, 'statistik_an', '0') === '1',
            'gesperrt' => $gesperrt,
            'id'       => self::meta($pdo, 'statistik_id', ''),
            'zuletzt'  => (int)self::meta($pdo, 'statistik_zuletzt', '0'),
        );
    }

    /** @return array{ok: bool, code: string} */
    public static function speichern(PDO $pdo, array $cfg, bool $an): array
    {
        if (self::einstellungen($pdo, $cfg)['gesperrt']) {
            return array('ok' => false, 'code' => 'gesperrt');
        }
        self::setzen($pdo, $an);
        return array('ok' => true, 'code' => '');
    }

    /** Ohne Sperrpruefung - fuer die Einrichtung, die config.php erst schreibt. */
    public static function setzen(PDO $pdo, bool $an): void
    {
        self::metaSetzen($pdo, 'statistik_an', $an ? '1' : '0');
    }

    /**
     * Die sieben gemeldeten Werte. Gezaehlt wird nur, was in Betrieb ist:
     * aktive Standorte, aktive Geraete und Miniserver an aktiven Standorten.
     */
    public static function daten(PDO $pdo): array
    {
        $id = self::meta($pdo, 'statistik_id', '');
        if (!preg_match('/^[0-9a-f]{32}$/', $id)) {
            $id = bin2hex(random_bytes(16));
            self::metaSetzen($pdo, 'statistik_id', $id);
        }
        $zahl = function (string $sql) use ($pdo): int {
            return (int)$pdo->query($sql)->fetchColumn();
        };
        return array(
            'id'         => $id,
            'version'    => Version::aktuell(),
            'lizenz'     => Lizenz::stufeDesPartners($pdo),
            'standorte'  => $zahl("SELECT COUNT(*) FROM fm_site WHERE state = 'active'"),
            'gateways'   => $zahl("SELECT COUNT(*) FROM fm_device d JOIN fm_site s ON s.id = d.site_id"
                . " WHERE d.state = 'active' AND s.state = 'active'"),
            'miniserver' => $zahl("SELECT COUNT(*) FROM fm_miniserver m JOIN fm_site s ON s.id = m.site_id"
                . " WHERE s.state = 'active'"),
            'php'        => PHP_VERSION,
        );
    }

    /**
     * Aus dem Poll (Api\Sync). Faellig ist die Meldung, sobald der Termin
     * erreicht ist; der naechste liegt zufaellig im Folgetag (Muster
     * update_pruefung_termin) und wird VOR dem Senden gesetzt, damit eine
     * nicht erreichbare Website nicht jeden Poll erneut fuenf Sekunden kostet.
     *
     * @param callable|null $senden function (string $url, string $json): int (HTTP-Status, 0 bei Fehler)
     */
    public static function imPoll(PDO $pdo, array $cfg, int $now, ?callable $senden = null): void
    {
        if (!self::einstellungen($pdo, $cfg)['an']) {
            return;
        }
        // Der Poll laeuft im Betrieb immer ueber den Webserver. Auf der
        // Kommandozeile laufen nur die Tests (Sync::handle() in t_11 u. a.) -
        // die sollen nie echte Meldungen an smartfleetmanager.de schicken.
        if ($senden === null && PHP_SAPI === 'cli') {
            return;
        }
        if ($now < (int)self::meta($pdo, 'statistik_termin', '0')) {
            return;
        }
        $tag = $now - ($now % 86400);
        self::metaSetzen($pdo, 'statistik_termin', (string)random_int($tag + 86400, $tag + 2 * 86400 - 1));
        $json = json_encode(self::daten($pdo), JSON_UNESCAPED_SLASHES);
        $status = $senden !== null ? (int)$senden(self::URL, (string)$json) : self::post(self::URL, (string)$json);
        if ($status === 200) {
            self::metaSetzen($pdo, 'statistik_zuletzt', (string)$now);
        }
    }

    /** POST mit JSON, 5 s, TLS geprueft. Liefert den HTTP-Status, 0 bei Fehler. */
    public static function post(string $url, string $json): int
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $json,
                CURLOPT_HTTPHEADER     => array('Content-Type: application/json'),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 5,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ));
            $ok = curl_exec($ch);
            $status = $ok === false ? 0 : (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            return $status;
        }
        if ((string)ini_get('allow_url_fopen') === '') {
            return 0;
        }
        $kontext = stream_context_create(array('http' => array(
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\n",
            'content'       => $json,
            'timeout'       => 5,
            'ignore_errors' => true,
        )));
        $antwort = @file_get_contents($url, false, $kontext);
        if ($antwort === false || !isset($http_response_header[0])
            || !preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$http_response_header[0], $m)) {
            return 0;
        }
        return (int)$m[1];
    }

    private static function meta(PDO $pdo, string $k, string $vorgabe): string
    {
        $st = $pdo->prepare('SELECT v FROM fm_meta WHERE k = ?');
        $st->execute(array($k));
        $v = $st->fetchColumn();
        return $v === false ? $vorgabe : (string)$v;
    }

    private static function metaSetzen(PDO $pdo, string $k, string $v): void
    {
        $pdo->prepare('INSERT INTO fm_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute(array($k, $v));
    }
}
