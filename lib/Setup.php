<?php
/**
 * Die Ersteinrichtung des Servers - geteilt von setup.php (Browser, beim
 * Hoster) und lib/setup-cli.php (Kommandozeile, LoxBerry-Server-Plugin).
 *
 * Die Funktionen standen vorher direkt in setup.php. Herausgeloest, damit der
 * zweite Einstieg ohne Browser denselben Ablauf in derselben Reihenfolge
 * durchlaeuft - zwei Kopien desselben Ablaufs liefen frueher oder spaeter
 * auseinander.
 *
 * Die Pruefungen, die nur im Browser Sinn haben (HTTPS, Zugriffssperre per
 * Abruf von aussen), bleiben in setup.php.
 *
 * PHP 7.4 ist die Zielversion. Keine Sprachfeatures ab 8.0.
 */

declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/Lang.php';

final class Setup
{
    /** Name der Probedatei fuer die Pruefung der Zugriffssperre (siehe setup.php, sperrproben()). */
    const SPERRPROBE = 'sperrprobe.txt';

    /** Zufaellige Kennung dieser Installation, Form "partner:" + 12 Hexziffern. */
    public static function partnerId(): string
    {
        return 'partner:' . bin2hex(random_bytes(6));
    }

    /**
     * Erzeugt die Schluessel dieser Installation: eine selbst signierte CA
     * (ueber ihr steht nichts) und das Serverzertifikat, signiert von dieser
     * CA. Der Fingerabdruck des CA-Schluessels steht spaeter als "f" in jedem
     * Bereitstellungscode.
     *
     * Die CA laeuft Ende 2099 ab: Standortzertifikate erben ihr Ablaufdatum
     * (Api\Enroll), und der Abgleich prueft kein Datum - ein frueheres Ende
     * wuerde nur alle Standorte auf einmal ungueltig machen.
     *
     * @return array{ca_seed: string, ca_cert: string, srv_seed: string, srv_chain: string}
     */
    public static function erzeugeSchluessel(string $partnerId): array
    {
        require_once __DIR__ . '/B64.php';
        require_once __DIR__ . '/Ed.php';
        require_once __DIR__ . '/Cert.php';

        $nbf = time() - 3600;

        $caSeed = random_bytes(32);
        list($caPub, $caSec) = Ed::seedKeypair($caSeed);
        $caCert = Cert::encode(array(
            'v'   => 1,
            'typ' => 'ca',
            'sub' => $partnerId,
            'pub' => B64::encode($caPub),
            'iss' => $partnerId,
            'nbf' => $nbf,
            'exp' => self::CA_ENDE,
        ), $caSec);

        $srvSeed = random_bytes(32);
        list($srvPub, ) = Ed::seedKeypair($srvSeed);
        $srvCert = Cert::encode(array(
            'v'   => 1,
            'typ' => 'srv',
            'sub' => $partnerId . '/srv',
            'pub' => B64::encode($srvPub),
            'iss' => $partnerId,
            'nbf' => $nbf,
            'exp' => $nbf + (10 * 365 * 86400),
        ), $caSec);

        return array(
            'ca_seed'   => B64::encode($caSeed),
            'ca_cert'   => $caCert,
            'srv_seed'  => B64::encode($srvSeed),
            'srv_chain' => $srvCert . '~' . $caCert,
        );
    }

    /** 2099-12-31 23:59:59 UTC - Ablauf der CA, siehe erzeugeSchluessel(). */
    const CA_ENDE = 4102444799;

    /**
     * Inhalt von config.php. $k sind die Schluessel aus erzeugeSchluessel().
     */
    public static function configInhalt(array $e, string $partnerId, array $k): string
    {
        $z = static function ($s) { return var_export((string) $s, true); };

        return "<?php\n"
            . "// Erzeugt von setup.php am " . date('Y-m-d H:i') . ".\n"
            . "//\n"
            . "// DIESE DATEI ENTHAELT GEHEIMNISSE: die Zugangsdaten der Datenbank\n"
            . "// und die privaten Schluessel dieser Installation. Sie gehoert nicht\n"
            . "// in ein Repository, nicht in eine Sicherung, die andere lesen\n"
            . "// koennen, und nicht in ein Verzeichnis, das der Webserver\n"
            . "// ausliefert. Die .htaccess daneben sperrt sie zusaetzlich.\n"
            . "//\n"
            . "// srv_seed und ca_seed sind ERSATZLOS. Geht diese Datei verloren,\n"
            . "// muessen alle Standorte neu gekoppelt werden.\n"
            . "return array(\n"
            . "    // table_prefix steht MIT IN diesem Block, nicht daneben: jeder\n"
            . "    // Aufrufer im Server reicht \$cfg['db'] unveraendert an\n"
            . "    // FM\\Db::connect() weiter (siehe dort) - ein Prefix ausserhalb\n"
            . "    // dieses Blocks wuerde nie ankommen.\n"
            . "    'db' => array(\n"
            . "        'dsn'          => " . $z($e['dsn']) . ",\n"
            . "        'user'         => " . $z($e['db_user']) . ",\n"
            . "        'pass'         => " . $z($e['db_pass']) . ",\n"
            . "        'table_prefix' => " . $z($e['table_prefix']) . ",\n"
            . "    ),\n"
            . "    'partner_id'  => " . $z($partnerId) . ",\n"
            . "    'srv_chain'   => " . $z($k['srv_chain']) . ",\n"
            . "    'srv_seed'    => " . $z($k['srv_seed']) . ",\n"
            . "    'ca_seed'     => " . $z($k['ca_seed']) . ",\n"
            . "    'ca_cert'     => " . $z($k['ca_cert']) . ",\n"
            . "    'admin_mail'  => " . $z($e['admin_mail']) . ",\n"
            . "    'base_url'    => " . $z($e['base_url']) . ",\n"
            . "    'data_dir'    => __DIR__ . '/fmdata',\n"
            . "    'storage_dir' => __DIR__ . '/fmdata/storage',\n"
            . "    // Notzugang: siehe Handbuch. Auf true gesetzt und diese Datei\n"
            . "    // gespeichert, schaltet er sich ein; auf false wieder aus.\n"
            . "    'notzugang'   => false,\n"
            . self::mailBlock(isset($e['mail']) && is_array($e['mail']) ? $e['mail'] : array())
            . ");\n";
    }

    /**
     * Der optionale 'mail'-Block (siehe config.sample.php). Nur das
     * LoxBerry-Server-Plugin setzt ihn: dort ist der Mailweg des LoxBerry
     * selbst (sendmail -> msmtp) fest vorgegeben, und die Einstellungsseite
     * zeigt ihn dann schreibgeschuetzt an.
     */
    private static function mailBlock(array $mail): string
    {
        if (!$mail) {
            return '';
        }
        $t = "    // Mailweg dieser Installation, bei der Einrichtung festgelegt.\n"
            . "    'mail' => array(\n";
        foreach ($mail as $k => $v) {
            $t .= '        ' . var_export((string)$k, true) . ' => ' . var_export($v, true) . ",\n";
        }
        return $t . "    ),\n";
    }

    /**
     * Legt ein Verzeichnis an und sperrt es gegen den Webserver.
     *
     * ZWEI SPERREN, NICHT EINE: die .htaccess fuer Apache und eine index.html
     * gegen die Verzeichnisauflistung. Wo AllowOverride aus ist, greift die
     * .htaccess nicht - dann ist die leere index.html der letzte Vorhang. Ob die
     * Sperre wirkt, prueft der Agent spaeter von aussen nach (Spec 6.5).
     */
    public static function verzeichnisAnlegen(string $pfad): bool
    {
        if (!is_dir($pfad) && !@mkdir($pfad, 0755, true)) {
            return false;
        }
        @file_put_contents($pfad . '/.htaccess',
            "# Kein Zugriff ueber den Webserver.\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
        @file_put_contents($pfad . '/index.html', '');
        return true;
    }

    /**
     * Baut die DSN aus den einzeln abgefragten Feldern.
     *
     * EIGENE FELDER STATT EINER DSN-ZEILE: "mysql:host=...;dbname=...;charset=..."
     * ist Fachjargon, den kein Kunde dieses Produkts kennt (der Partner betreut
     * Loxone-Anlagen, kein PHP). Der Zeichensatz geht die Partner nichts an -
     * utf8mb4 ist die einzig richtige Wahl fuer dieses Schema und wird deshalb
     * hier fest gesetzt, nicht abgefragt.
     */
    public static function baueDsn(string $host, string $port, string $name): string
    {
        $dsn = 'mysql:host=' . $host;
        if ($port !== '') {
            $dsn .= ';port=' . $port;
        }
        return $dsn . ';dbname=' . $name . ';charset=utf8mb4';
    }

    /** Tabellen-Prefix: klein geschrieben, nur [a-z0-9_]. Der Unterstrich am Ende bleibt eine Pruefung. */
    public static function prefixNormalisieren(string $p): string
    {
        return (string)preg_replace('/[^a-z0-9_]/', '', strtolower(trim($p)));
    }

    public static function fehlerDerEingaben(array $e): array
    {
        $f = array();

        if ($e['db_host'] === '') {
            $f[] = Lang::t('setup.fehler.db_host');
        }
        if ($e['db_port'] !== '' && !preg_match('/\A[0-9]{1,5}\z/', $e['db_port'])) {
            $f[] = Lang::t('setup.fehler.db_port');
        }
        if ($e['db_name'] === '') {
            $f[] = Lang::t('setup.fehler.db_name');
        }
        if ($e['db_user'] === '') {
            $f[] = Lang::t('setup.fehler.db_user');
        }
        // Muss mit einem Unterstrich enden, damit er sich sauber vor den
        // eigentlichen Tabellennamen setzt (siehe PrefixedPdo) - ohne ihn
        // wuerde aus "site" ein kaum lesbares "smartfleetsite".
        if (!preg_match('/\A[a-z][a-z0-9_]{0,30}_\z/', $e['table_prefix'])) {
            $f[] = Lang::t('setup.fehler.table_prefix');
        }
        if (!filter_var($e['admin_mail'], FILTER_VALIDATE_EMAIL)) {
            $f[] = Lang::t('setup.fehler.admin_mail');
        }
        if ($e['base_url'] === '' || !preg_match('#\Ahttps?://#', $e['base_url'])) {
            $f[] = Lang::t('setup.fehler.base_url');
        }
        if (trim(isset($e['name']) ? (string)$e['name'] : '') === '') {
            $f[] = Lang::t('setup.fehler.name');
        }

        return $f;
    }

    /**
     * Der Einrichtungsablauf: Datenbank, Schluessel, fmdata/, config.php,
     * Partnerzeile.
     *
     * $e traegt die Felder aus fehlerDerEingaben() (darunter name, der Name
     * der Installation) und optional mail (array, landet als 'mail'-Block in
     * config.php) und statistik.
     *
     * @return array{fehler: string[], config_text: ?string} config_text ist
     *   gesetzt, wenn config.php nicht geschrieben werden konnte (Ausweg FTP:
     *   der Partner laedt den Inhalt selbst hoch).
     */
    public static function einrichten(array $e, string $wurzel): array
    {
        // Dieselbe Normalisierung wie in setup.php - hier noch einmal, weil
        // auch lib/setup-cli.php hierher kommt.
        $e['table_prefix'] = self::prefixNormalisieren(isset($e['table_prefix']) ? (string)$e['table_prefix'] : '');
        $e['name'] = trim(isset($e['name']) ? (string)$e['name'] : '');
        $fehler = self::fehlerDerEingaben($e);
        $e['dsn'] = self::baueDsn($e['db_host'], $e['db_port'], $e['db_name']);
        if ($fehler) {
            return array('fehler' => $fehler, 'config_text' => null);
        }

        // Erst die Datenbank: ein falsches Passwort ist der haeufigste
        // Einrichtungsfehler und soll auffallen, bevor etwas geschrieben wird.
        require_once __DIR__ . '/Db.php';
        $dbCfg = array(
            'dsn' => $e['dsn'], 'user' => $e['db_user'], 'pass' => $e['db_pass'],
            // table_prefix MUSS schon hier mit, nicht erst beim spaeteren
            // Betrieb: migrate() legt die Tabellen mit genau diesem Prefix
            // an (FM\PrefixedPdo).
            'table_prefix' => $e['table_prefix'],
        );
        try {
            $pdo = Db::connect($dbCfg);
            Db::migrate($pdo);
            // Migration 080 schaltet die Statistik ein (gedacht fuer
            // bestehende Installationen) - hier gilt sofort der Haken der
            // Einrichtung, auch wenn danach noch etwas scheitert.
            require_once __DIR__ . '/Statistik.php';
            Statistik::setzen($pdo, !empty($e['statistik']));
        } catch (\Throwable $ex) {
            return array('fehler' => array(Lang::t('setup.ablauf.db_antwortet_nicht', $ex->getMessage())),
                'config_text' => null);
        }

        $partnerId = self::partnerId();
        $k = self::erzeugeSchluessel($partnerId);

        $fehler = array();
        if (!self::verzeichnisAnlegen($wurzel . '/fmdata')
            || !self::verzeichnisAnlegen($wurzel . '/fmdata/storage')) {
            $fehler[] = Lang::t('setup.ablauf.fmdata_fehlgeschlagen');
        }

        $configText = self::configInhalt($e, $partnerId, $k);
        $config     = $wurzel . '/config.php';

        if (@file_put_contents($config, $configText) === false) {
            // DER AUSWEG FUER DEN FTP-FALL: Wenn PHP nicht schreiben darf,
            // zeigt setup.php den Inhalt an. Der Partner laedt ihn selbst
            // hoch - die Schluessel sind dieselben, sie stehen nur schon auf
            // dem Bildschirm. Deshalb wird die Datenbank vorher geprueft:
            // Wer diesen Weg geht, soll ihn nur einmal gehen muessen.
            $fehler[] = Lang::t('setup.ablauf.schreiben_fehlgeschlagen');
            return array('fehler' => $fehler, 'config_text' => $configText);
        }
        @chmod($config, 0640);
        @unlink($wurzel . '/fmdata/' . self::SPERRPROBE);

        try {
            // table_prefix MUSS mit hier hinein: Ohne es faellt Db::connect()
            // auf den historischen Prefix "fm_" zurueck, waehrend migrate()
            // oben die Tabellen mit dem eingegebenen Prefix angelegt hat -
            // INSERT INTO fm_partner traefe dann eine nicht existierende
            // Tabelle. Gefunden beim End-zu-Ende-Test auf der Testmaschine.
            Db::connect($dbCfg)
                ->prepare('INSERT INTO fm_partner (id,name,ca_cert,srv_chain,created_at) VALUES (?,?,?,?,?)')
                ->execute(array($partnerId, $e['name'], $k['ca_cert'], $k['srv_chain'], time()));
        } catch (\Throwable $e2) {
            // Die Installation ist trotzdem funktionsfaehig - fm_partner ist
            // nur die Anzeige in den Einstellungen, kein Sicherheitsmerkmal.
            // Ein Fehlschlag hier darf die Einrichtung nicht abbrechen.
        }

        return array('fehler' => $fehler, 'config_text' => null);
    }
}
