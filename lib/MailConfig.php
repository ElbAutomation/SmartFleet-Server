<?php
// Wirksame Mailversand-Konfiguration - EINE Quelle fuer login.php (Codeversand
// beim zweiten Faktor) UND settings.php (Konfiguration, Versandprobe).
//
// Reviewbefund (Task 10, schwer): login.php reichte bislang $cfg aus
// config.php direkt an FM\Mailer::send() weiter, waehrend die Einstellungen
// ihre eigene, in fm_meta gespeicherte Konfiguration gegen FM\Mailer::probe()
// testeten. Beide Wege konnten auseinanderlaufen - die Probe glueckte, der
// echte Codeversand ging ueber einen anderen (womoeglich gar nicht
// eingerichteten) Weg. Das ist genau die Aussperrung, die die Probe
// verhindern soll, nur mit einem falschen Sicherheitsgefuehl obendrauf.
//
// Diese Klasse ist deshalb die EINZIGE Stelle, die "wirksame
// Mailkonfiguration" beantwortet - login.php und settings.php rufen
// dieselbe Methode effective() auf, nicht zwei Ableitungen derselben Idee.
//
// Ablage in fm_meta (generischer Schluessel/Wert-Speicher, siehe FM\Metrics
// fuer den Praezedenzfall): eine eigene Tabelle fuer ein einzelnes
// JSON-Objekt waere Schema-Aufwand fuer nichts, es gibt nur einen Partner
// je Server.
declare(strict_types=1);

namespace FM;

use PDO;

require_once __DIR__ . '/Meta.php';

final class MailConfig
{
    const META_KEY = 'mail_cfg';

    // Schluessel in config.php (Root-Ebene), NICHT zu verwechseln mit
    // META_KEY (fm_meta) - siehe locked()/loadEffective(). Ist er in
    // config.php gesetzt, ist er die Sperre: siehe Klassenkommentar unten.
    const CONFIG_KEY = 'mail';

    private static function vorgabe(): array
    {
        return array(
            // 587 (Submission mit STARTTLS): 25 ist der Weg zwischen Mailservern.
            'from' => '', 'smtp_host' => '', 'smtp_port' => 587,
            'smtp_user' => '', 'smtp_pass' => '', 'probed_ok' => false,
            // Die AUSDRUECKLICHE Wahl aus der Ersteinrichtung (Task 12) und
            // die Verschluesselung des SMTP-Wegs. Vorgabe 'sendmail': eine
            // Installation aus der Zeit vor Task 12 hat das Feld nicht, und
            // ohne SMTP-Daten ist mail() dort der richtige Weg.
            'weg' => 'sendmail', 'smtp_verschluesselung' => 'starttls',
        );
    }

    /**
     * Laedt die in den Einstellungen gespeicherte Konfiguration. Eine
     * fehlende oder kaputte Zeile liefert die Vorgabe (nichts eingerichtet,
     * nichts geprueft) statt zu werfen - wie Store::config() es fuer
     * fm_site_config macht.
     *
     * NICHT die wirksame Konfiguration, wenn config.php['mail'] gesetzt ist
     * (siehe locked()) - das liest ausschliesslich fm_meta, unabhaengig
     * davon. Genau deshalb bleibt load() unveraendert: settings_mail_probe()
     * und die MFA-Aktivierung lesen darueber weiterhin 'probed_ok', das auch
     * bei gesperrter Konfiguration in fm_meta gefuehrt wird (die Sperre gilt
     * den SMTP-Zugangsdaten, nicht dieser Bucheintragung).
     *
     * @return array ['from'=>string,'smtp_host'=>string,'smtp_port'=>int,
     *   'smtp_user'=>string,'smtp_pass'=>string,'probed_ok'=>bool]
     */
    public static function load(PDO $pdo): array
    {
        $vorgabe = self::vorgabe();
        $row = Meta::get($pdo, self::META_KEY);
        if ($row === null) {
            return $vorgabe;
        }
        $daten = json_decode($row, true);
        if (!is_array($daten)) {
            return $vorgabe;
        }
        return array_merge($vorgabe, $daten);
    }

    /**
     * Ist der Mailversand in config.php festgelegt? Dann ist er schreib-
     * geschuetzt - siehe settings_mail_config_speichern(), das diese Pruefung
     * VOR der Rollenpruefung ausfuehrt: eine Sperre, die eine hoehere Rolle
     * umgehen koennte, waere keine.
     *
     * array_key_exists() statt isset(): ein Partner, der versehentlich
     * 'mail' => array() in config.php stehen hat, hat die Konfiguration
     * damit ausdruecklich auf "nichts eingerichtet, aber gesperrt" gesetzt -
     * dasselbe Prinzip wie bei notzugang (config.php gewinnt, sobald der
     * Schluessel ueberhaupt vorhanden ist).
     */
    public static function locked(array $cfgFallback): bool
    {
        return array_key_exists(self::CONFIG_KEY, $cfgFallback) && is_array($cfgFallback[self::CONFIG_KEY]);
    }

    /**
     * Die wirksame RAW-Konfiguration (dasselbe Format wie load()) - fuer
     * die Anzeige in den Einstellungen. Bei gesperrter Konfiguration kommt
     * sie vollstaendig aus config.php (auf die Vorgabe gemergt, damit ein
     * unvollstaendiger 'mail'-Block trotzdem sinnvolle Werte fuer die
     * fehlenden Felder hat) - fm_meta wird dann gar nicht erst gelesen,
     * sonst zeigte die Seite im gesperrten Zustand versehentlich einen
     * veralteten Datenbankwert an, der gar nicht mehr wirkt.
     */
    public static function loadEffective(PDO $pdo, array $cfgFallback): array
    {
        if (self::locked($cfgFallback)) {
            return array_merge(self::vorgabe(), $cfgFallback[self::CONFIG_KEY]);
        }
        return self::load($pdo);
    }

    public static function persist(PDO $pdo, array $cfg): void
    {
        Meta::set($pdo, self::META_KEY, (string)json_encode($cfg));
    }

    /**
     * Wandelt die gespeicherte Konfiguration in die Form, die
     * FM\Mailer::send()/probe() erwartet. Ein leerer smtp_host bedeutet: der
     * mail()-Weg, kein SMTP-Ausweichweg (siehe Mailer-Klassenkommentar).
     */
    public static function toMailerCfg(array $cfg): array
    {
        $weg = isset($cfg['weg']) ? (string)$cfg['weg'] : '';
        $mailerCfg = array(
            'from' => isset($cfg['from']) ? (string)$cfg['from'] : '',
            // Die Wahl aus der Ersteinrichtung MUSS mit durch, sonst
            // entscheidet in FM\Mailer wieder der Feldinhalt statt der
            // Partner - genau das, was Task 12 abgeschafft hat.
            'weg'  => ($weg !== '') ? $weg : 'sendmail',
        );
        $host = isset($cfg['smtp_host']) ? (string)$cfg['smtp_host'] : '';
        if ($host !== '') {
            $mailerCfg['smtp'] = array(
                'host' => $host,
                'port' => isset($cfg['smtp_port']) ? (int)$cfg['smtp_port'] : 587,
                'user' => isset($cfg['smtp_user']) ? (string)$cfg['smtp_user'] : '',
                'pass' => isset($cfg['smtp_pass']) ? (string)$cfg['smtp_pass'] : '',
                'from' => $mailerCfg['from'],
                // Ohne diese Zeile faellt FM\Mailer auf 'starttls' zurueck.
                // Ein Partner mit reinem SSL-Server (Port 465) haette dann
                // eine gegluekte Einrichtungsprobe und einen scheiternden
                // ersten Anmeldecode - dieselbe Auseinanderentwicklung von
                // Probe und echtem Versand wie in Reviewbefund 1 zu Task 10,
                // nur eine Ebene tiefer.
                'verschluesselung' => isset($cfg['smtp_verschluesselung'])
                    ? (string)$cfg['smtp_verschluesselung'] : 'starttls',
            );
        }
        return $mailerCfg;
    }

    /** Ist in den Einstellungen ueberhaupt etwas eingerichtet? */
    public static function isConfigured(array $cfg): bool
    {
        $from = isset($cfg['from']) ? (string)$cfg['from'] : '';
        $host = isset($cfg['smtp_host']) ? (string)$cfg['smtp_host'] : '';
        return $from !== '' || $host !== '';
    }

    /**
     * Die WIRKSAME Mailkonfiguration, in FM\Mailer::send()-Form - die einzige
     * Stelle, die login.php und settings.php gemeinsam benutzen (siehe
     * Klassenkommentar).
     *
     * Rangfolge, hoechste zuerst:
     *  1. config.php['mail'] (locked()) - der Partner hat den Versand fest
     *     verdrahtet, fm_meta wird dann gar nicht erst angesehen.
     *  2. fm_meta, wenn dort ueberhaupt etwas eingerichtet ist: der Partner
     *     richtet den Versand normalerweise in der Oberflaeche ein.
     *  3. $cfgFallback unveraendert (die komplette config.php-Struktur,
     *     Wurzel-Schluessel 'smtp'/'from') - der alte Disaster-Recovery-Weg,
     *     siehe unten.
     *
     * config.sample.php kennt bewusst KEINEN Mail-Schluessel, dieser Rueckfall
     * bleibt also im Normalfall leer und greift nie (im Abschluss-Review als
     * "zweite Quelle, die niemand befuellen kann" bemerkt). Er wird trotzdem
     * nicht entfernt, und zwar aus einem Grund: Seit Task 12 ist ein erprobter
     * Mailweg Installationsvoraussetzung, fm_meta ist danach immer gefuellt.
     * Wer den Server aber von Hand aufsetzt oder eine Datenbank aus einer
     * Sicherung zurueckspielt, in der fm_meta fehlt, hat mit einem
     * 'smtp'-Schluessel in config.php noch einen Weg, an den Notzugang zu
     * kommen. Ein Rueckfall, der in genau der Lage greift, in der sonst nichts
     * mehr geht, ist kein toter Code.
     */
    public static function effective(PDO $pdo, array $cfgFallback): array
    {
        if (self::locked($cfgFallback)) {
            return self::toMailerCfg(array_merge(self::vorgabe(), $cfgFallback[self::CONFIG_KEY]));
        }
        $stored = self::load($pdo);
        if (self::isConfigured($stored)) {
            return self::toMailerCfg($stored);
        }
        return $cfgFallback;
    }

    /**
     * Der Name der Installation (fm_partner.name) - fuer den Footer der
     * HTML-Mailvorlage (FM\Ui\MailLayout::render(), Nutzerwunsch 2026-09-05).
     * Es gibt nur einen Partner je Server (Klassenkommentar oben) - LIMIT 1
     * statt eines Filters auf eine ID, dasselbe Muster wie
     * settings_partner_laden() in settings.php.
     *
     * Leer, wenn die Zeile fehlt (z.B. ein Test ohne echte Ersteinrichtung) -
     * ein leerer Footer ist kein Grund, den Versand scheitern zu lassen.
     */
    public static function partnerName(PDO $pdo): string
    {
        $name = $pdo->query('SELECT name FROM fm_partner LIMIT 1')->fetchColumn();
        return $name !== false ? (string)$name : '';
    }
}
