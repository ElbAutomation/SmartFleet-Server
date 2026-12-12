<?php
/**
 * Die Ersteinrichtung des Servers - geteilt von setup.php (Browser, beim
 * Hoster) und lib/setup-cli.php (Kommandozeile, LoxBerry-Server-Plugin).
 *
 * Die Funktionen standen vorher direkt in setup.php. Herausgeloest, damit der
 * zweite Einstieg ohne Browser denselben Ablauf in derselben Reihenfolge
 * durchlaeuft - zwei Kopien desselben Ablaufs liefen frueher oder spaeter
 * auseinander, und ausgerechnet die Reihenfolge (erst Datenbank, dann
 * Lizenz) ist die Stelle, an der ein Fehler eine Kennung kostet.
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

    /**
     * Zerlegt den Bereitstellungscode (PM1-...) und prueft ihn, so weit es OHNE
     * die Wurzelschluessel geht.
     *
     * WARUM HIER SO GRUENDLICH GEPRUEFT WIRD: Alles, was hier durchrutscht,
     * landet ungeprueft in config.php - und faellt erst auf, wenn Monate spaeter
     * der erste Kunde sich anzumelden versucht. Dann sieht es aus wie ein Fehler
     * des Agents, ist aber ein Tippfehler beim Einrichten. Die Ersteinrichtung
     * ist der einzige Moment, in dem sich das noch billig korrigieren laesst.
     *
     * Was hier NICHT geprueft werden kann: ob das Intermediate tatsaechlich von
     * einer der beiden Projektwurzeln signiert wurde. Roots.php traegt zwar die
     * oeffentlichen Schluessel, aber eine Kettenpruefung hier waere ein zweiter,
     * eigener Pfad neben Cert::verifyChain() - und ein Server, der sich selbst
     * die Lizenz bescheinigt, ist ohnehin nicht das Angriffsmodell (Spec,
     * Abschnitt 3: geprueft wird lokal, beim enroll).
     *
     * @return array|null null bei jedem Fehler - der Aufrufer meldet daraufhin
     *   "Der Bereitstellungscode ist ungueltig oder unvollstaendig."
     */
    public static function partnerCodeEntpacken(string $code): ?array
    {
        require_once __DIR__ . '/B64.php';
        require_once __DIR__ . '/Ed.php';
        require_once __DIR__ . '/Cert.php';

        $code = trim($code);
        if (strpos($code, 'PM1-') !== 0) {
            return null;
        }
        try {
            $json = B64::decode(substr($code, 4));
        } catch (\Throwable $e) {
            return null;
        }
        $daten = json_decode($json, true);
        if (!is_array($daten)) {
            return null;
        }
        foreach (array('partner_id', 'ca_seed', 'ca_cert', 'name') as $f) {
            if (!isset($daten[$f]) || !is_string($daten[$f]) || $daten[$f] === '') {
                return null;
            }
        }

        // 1. Form der Kennung. Dieselbe Regel, die frueher im Feld "Kennung
        //    dieses Partners" auf dieser Seite stand und jetzt im
        //    Selbstbedienungs-Skript sitzt ([a-z0-9][a-z0-9_.-]{1,60}) - sonst
        //    haetten Free-Kennungen und von Hand vergebene eine andere Form.
        //    Die Laengengrenze kommt aus dem Schema: fm_partner.id ist
        //    VARCHAR(190); laenger wuerde MySQL still abschneiden, und die
        //    Kennung in config.php passte nicht mehr zu der in der Datenbank.
        if (!preg_match('/\Apartner:[a-z0-9][a-z0-9_.-]{1,60}\z/', $daten['partner_id'])
            || strlen($daten['partner_id']) > 190) {
            return null;
        }

        // 2. Das Zertifikat muss ueberhaupt lesbar sein. Ein zerschnittener
        //    Code faellt so HIER auf und nicht erst beim ersten echten
        //    Enrollment (wo er als 'lizenz_unlesbar' herauskaeme).
        try {
            $caPayload = Cert::decode($daten['ca_cert']);
        } catch (\Throwable $e) {
            return null;
        }

        // 3. Seed und Zertifikat muessen zusammengehoeren.
        //    Der Server signiert JEDES Standort-Zertifikat mit ca_seed und haengt
        //    ca_cert als naechstes Glied an. Passen die beiden nicht zusammen,
        //    entsteht eine Kette, deren Signatur gegen den im Zertifikat
        //    genannten Schluessel nie aufgeht - jeder Standort scheitert an der
        //    Kettenpruefung, und zwar erst draussen beim Kunden.
        try {
            $caSeed = B64::decode($daten['ca_seed']);
            if (strlen($caSeed) !== 32) {
                return null;
            }
            list($abgeleiteterPub, ) = Ed::seedKeypair($caSeed);
            $imZertifikat = B64::decode(isset($caPayload['pub']) ? (string)$caPayload['pub'] : '');
        } catch (\Throwable $e) {
            return null;
        }
        // hash_equals statt !==: hier wird zwar kein Geheimnis verglichen, aber
        // die Funktion ist da und kostet nichts.
        if (!hash_equals($imZertifikat, $abgeleiteterPub)) {
            return null;
        }

        // 4. Der Inhaber des Zertifikats muss die Kennung sein.
        //    erzeuge_srv_zertifikat() setzt iss = partner_id, und jedes
        //    Standort-Zertifikat ebenso. Steht im Zertifikat ein anderes sub,
        //    bricht die Verkettung leaf.iss == ca.sub - die Kette waere
        //    unverifizierbar, obwohl beide Teile fuer sich gueltig sind.
        if (!isset($caPayload['sub']) || (string)$caPayload['sub'] !== $daten['partner_id']) {
            return null;
        }

        return $daten;
    }

    // Der Free-Aussteller (tools/free-issuer/) laeuft auf der eigenen
    // Infrastruktur, nicht auf diesem Server - ein fest verdrahteter Endpunkt
    // desselben Produkts, kein Konfigurationswert. Antwortet auf Accept:
    // application/json mit {"code":"PM1-..."} oder {"error":"..."}, statt der
    // HTML-Seite fuer Menschen.
    const FREE_LIZENZ_URL = 'https://www.smartfleetmanager.de/free_licence/index.php';

    /**
     * Fordert automatisch eine kostenlose Lizenz beim Free-Aussteller an, statt
     * den Partner zu zwingen, die Seite selbst zu besuchen und den Code von Hand
     * einzufuegen.
     *
     * ERSTER AUSGEHENDER HTTP-REQUEST DIESES PRODUKTS: Bisher war der Server rein
     * eingehend (Agents und Browser rufen ihn auf) - dieser Aufruf ist bewusst
     * die einzige Ausnahme. curl ist NICHT zwingend (Harte Regeln, CLAUDE.md);
     * ohne curl UND ohne allow_url_fopen gibt es keinen Weg nach draussen, und
     * die Fehlermeldung verweist auf den manuellen Ausweg (die gleiche Seite
     * selbst aufrufen, den Code von Hand unter "Silver/Gold/Enterprise Lizenz" einfuegen)
     * - der bereits vorhandene Bereitstellungscode-Pfad bleibt so der
     * Fallback fuer jede Umgebung, in der der automatische Weg nicht funktioniert.
     *
     * @return array{0:string,1:string} [code, fehler] - genau eines ist leer.
     */
    public static function freeLizenzAnfordern(string $kennung, string $name): array
    {
        if ($kennung === '') {
            return array('', Lang::t('setup.frei.kennung_fehlt'));
        }
        if ($name === '') {
            return array('', Lang::t('setup.frei.name_fehlt'));
        }

        $body    = http_build_query(array('kennung' => $kennung, 'name' => $name));
        $header  = "Accept: application/json\r\nContent-Type: application/x-www-form-urlencoded\r\n";
        $antwort = null;

        if (function_exists('curl_init')) {
            $ch = curl_init(self::FREE_LIZENZ_URL);
            curl_setopt_array($ch, array(
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_HTTPHEADER     => array('Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
                // Vorgabewerte, nicht abgeschaltet - dieselbe Haltung wie
                // Mailer::smtpOptions() bei verify_peer.
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ));
            $ergebnis = curl_exec($ch);
            curl_close($ch);
            $antwort = $ergebnis === false ? null : $ergebnis;
        } elseif ((string)ini_get('allow_url_fopen') !== '') {
            $kontext = stream_context_create(array('http' => array(
                'method'        => 'POST',
                'header'        => $header,
                'content'       => $body,
                'timeout'       => 15,
                'ignore_errors' => true,
            )));
            $ergebnis = @file_get_contents(self::FREE_LIZENZ_URL, false, $kontext);
            $antwort  = $ergebnis === false ? null : $ergebnis;
        }

        if ($antwort === null) {
            // Reiner Text; setup.php macht die Adresse in der Fehlerliste zum Link.
            return array('', Lang::t('setup.frei.keine_verbindung', self::FREE_LIZENZ_URL,
                Lang::t('setup.kennung.partner_radio')));
        }

        $daten = json_decode($antwort, true);
        if (!is_array($daten)) {
            return array('', Lang::t('setup.frei.antwort_unlesbar'));
        }
        if (isset($daten['code']) && is_string($daten['code']) && strpos($daten['code'], 'PM1-') === 0) {
            return array($daten['code'], '');
        }
        // Die Antwort des Ausstellers ("bereits vergeben") traegt keinen
        // Feldbezug - ohne Vorsatz stand sie ganz oben auf der Seite, und
        // niemand wusste, welche Kennung gemeint ist.
        if (isset($daten['error']) && is_string($daten['error']) && $daten['error'] !== '') {
            return array('', Lang::t('setup.frei.aussteller', $daten['error']));
        }
        return array('', Lang::t('setup.frei.kein_code'));
    }

    /**
     * Erzeugt NUR noch das Serverzertifikat - Wurzel und Partner-CA kommen
     * jetzt fertig aus dem Bereitstellungscode (Task 7 des Lizenzmodell-Plans).
     * Vorher erzeugte diese Funktion eine komplett eigene PKI je Installation -
     * das war der unabgesprochene Bruch mit der Spec, den dieser Umbau
     * rueckgaengig macht.
     */
    public static function erzeugeSrvZertifikat(string $partnerId, string $caSeedB64, string $caCert): array
    {
        require_once __DIR__ . '/B64.php';
        require_once __DIR__ . '/Ed.php';
        require_once __DIR__ . '/Cert.php';

        $jetzt = time();
        $nbf   = $jetzt - 3600;
        $exp   = $jetzt + (10 * 365 * 86400);

        $caSeed = B64::decode($caSeedB64);
        list(, $caSec) = Ed::seedKeypair($caSeed);

        $srvSeed = random_bytes(32);
        list($srvPub, $srvSec) = Ed::seedKeypair($srvSeed);

        $srvCert = Cert::encode(array(
            'v'   => 1,
            'typ' => 'srv',
            'sub' => $partnerId . '/srv',
            'pub' => B64::encode($srvPub),
            'iss' => $partnerId,
            'nbf' => $nbf,
            'exp' => $exp,
        ), $caSec);

        return array(
            'srv_seed'  => B64::encode($srvSeed),
            'srv_chain' => $srvCert . '~' . $caCert,
        );
    }

    public static function configInhalt(array $e, array $partnerDaten, array $srv): string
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
            . "    'partner_id'  => " . $z($partnerDaten['partner_id']) . ",\n"
            . "    'srv_chain'   => " . $z($srv['srv_chain']) . ",\n"
            . "    'srv_seed'    => " . $z($srv['srv_seed']) . ",\n"
            . "    'ca_seed'     => " . $z($partnerDaten['ca_seed']) . ",\n"
            . "    'ca_cert'     => " . $z($partnerDaten['ca_cert']) . ",\n"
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

    /**
     * Muster der Kennung: Kleinbuchstaben und Ziffern, dazwischen je
     * hoechstens EIN Trennzeichen (Punkt, Bindestrich, Unterstrich), vorn
     * und hinten Buchstabe oder Ziffer; Laenge 2 bis 61 extra geprueft.
     * Strenger als der Free-Aussteller (tools/free-issuer/index.php), der
     * auch "a.__----b" annimmt - alles, was hier besteht, besteht dort.
     */
    const KENNUNG_MUSTER = '/\A[a-z0-9]+(?:[._-][a-z0-9]+)*\z/';
    const KENNUNG_MIN = 2;
    const KENNUNG_MAX = 61;

    /**
     * Kennung zwangsweise in die erlaubte Form: klein geschrieben, jedes
     * andere Zeichen entfernt, vorn nur Buchstabe oder Ziffer.
     *
     * Vorher ging die Eingabe unveraendert an den Aussteller, und der
     * Hinweis unter dem Feld sprach von "Buchstaben" - "Lightpicture" kam
     * als Fehlermeldung des Ausstellers ganz oben auf der Seite zurueck,
     * ohne Bezug zum Feld (Forumsfund 2026-10-31). Die Laenge begrenzt das
     * Feld in setup.php (maxlength 61); hier wird sie NICHT gekappt - ohne
     * Browser (setup-cli) bleibt zu lang ein Fehler statt einer Kennung,
     * die niemand eingegeben hat.
     */
    public static function kennungNormalisieren(string $k): string
    {
        $k = strtolower(trim($k));
        $k = (string)preg_replace('/[^a-z0-9_.-]/', '', $k);
        // Eine Folge von Trennzeichen wird zu ihrem ersten: ".__---" -> "."
        $k = (string)preg_replace('/([._-])[._-]+/', '$1', $k);
        return trim($k, '_.-');
    }

    /** Tabellen-Prefix: klein geschrieben, nur [a-z0-9_]. Der Unterstrich am Ende bleibt eine Pruefung. */
    public static function prefixNormalisieren(string $p): string
    {
        return (string)preg_replace('/[^a-z0-9_]/', '', strtolower(trim($p)));
    }

    /**
     * Die Lizenzfelder - geprueft, BEVOR die Datenbank angefasst wird.
     * Was sich ohne Netz feststellen laesst (leer, Form, Code entpackbar),
     * soll nicht erst nach angelegten Tabellen auffallen.
     */
    public static function fehlerDerLizenz(array $e, string $partnerCode): array
    {
        $f = array();
        if ((isset($e['lizenz_art']) ? $e['lizenz_art'] : '') === 'frei') {
            $k = isset($e['frei_kennung']) ? (string)$e['frei_kennung'] : '';
            if ($k === '') {
                $f[] = Lang::t('setup.frei.kennung_fehlt');
            } elseif (strlen($k) < self::KENNUNG_MIN || strlen($k) > self::KENNUNG_MAX
                || !preg_match(self::KENNUNG_MUSTER, $k)) {
                $f[] = Lang::t('setup.fehler.frei_kennung');
            }
            if (trim(isset($e['frei_name']) ? (string)$e['frei_name'] : '') === '') {
                $f[] = Lang::t('setup.frei.name_fehlt');
            }
        } elseif (trim($partnerCode) === '') {
            $f[] = Lang::t('setup.fehler.partner_code');
        } elseif (self::partnerCodeEntpacken($partnerCode) === null) {
            $f[] = Lang::t('setup.ablauf.code_ungueltig');
        }
        return $f;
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

        return $f;
    }

    /**
     * Der Einrichtungsablauf: Datenbank, Lizenz, Serverzertifikat, fmdata/,
     * config.php, Partnerzeile.
     *
     * $e traegt die Felder aus fehlerDerEingaben() plus lizenz_art,
     * frei_kennung, frei_name und optional mail (array, landet als 'mail'-Block
     * in config.php). $freeLizenz($kennung, $name) liefert [code, fehler] wie
     * freeLizenzAnfordern() - als Parameter, damit Tests und der LoxBerry-Weg
     * nicht beim echten Aussteller Kennungen verbrauchen muessen.
     *
     * @return array{fehler: string[], config_text: ?string} config_text ist
     *   gesetzt, wenn config.php nicht geschrieben werden konnte (Ausweg FTP:
     *   der Partner laedt den Inhalt selbst hoch).
     */
    public static function einrichten(array $e, string $wurzel, string $partnerCode, callable $freeLizenz): array
    {
        // Dieselbe Normalisierung wie in setup.php - hier noch einmal, weil
        // auch lib/setup-cli.php hierher kommt.
        $e['frei_kennung'] = self::kennungNormalisieren(isset($e['frei_kennung']) ? (string)$e['frei_kennung'] : '');
        $e['table_prefix'] = self::prefixNormalisieren(isset($e['table_prefix']) ? (string)$e['table_prefix'] : '');
        $fehler = array_merge(self::fehlerDerEingaben($e), self::fehlerDerLizenz($e, $partnerCode));
        $e['dsn'] = self::baueDsn($e['db_host'], $e['db_port'], $e['db_name']);
        if ($fehler) {
            return array('fehler' => $fehler, 'config_text' => null);
        }

        // ERST DIE DATENBANK, DANN DIE LIZENZ, DANN ALLES ANDERE.
        //
        // War vorher andersherum: Bei der Free-Stufe verbraucht
        // freeLizenzAnfordern() die Kennung beim Free-Aussteller SOFORT
        // und UNWIDERRUFLICH (kennung_eintragen() traegt sie ein, bevor das
        // Zertifikat ueberhaupt entsteht). Lief das vor dieser Pruefung,
        // kostete ein falsches Datenbank-Passwort - der haeufigste
        // Einrichtungsfehler - die Kennung, ohne dass irgendetwas damit
        // eingerichtet wurde: Der naechste Versuch mit demselben Namen
        // scheiterte an "Kennung bereits vergeben", obwohl die Einrichtung
        // noch nie geglueckt war. Gefunden beim echten Ausprobieren
        // (2026-09-02). Ein falsches Passwort ist ausserdem grundsaetzlich
        // der Fehler, der auffallen soll, bevor irgendetwas Teures oder
        // Nicht-Rueckgaengigmachbares passiert.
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

        // Die Lizenz kommt erst NACH der Datenbankpruefung - siehe oben. Ab
        // hier ist die Kennung bei der Free-Stufe verbraucht; alles Weitere
        // sind lokale, so gut wie nie scheiternde Schritte oder Schritte mit
        // eingebautem Ausweg (config.php zum Selbst-Hochladen).
        if ((isset($e['lizenz_art']) ? $e['lizenz_art'] : '') === 'frei') {
            list($code, $freiFehler) = $freeLizenz(
                isset($e['frei_kennung']) ? (string)$e['frei_kennung'] : '',
                isset($e['frei_name']) ? (string)$e['frei_name'] : ''
            );
            if ($freiFehler !== '') {
                return array('fehler' => array($freiFehler), 'config_text' => null);
            }
            $partnerDaten = self::partnerCodeEntpacken((string)$code);
            if ($partnerDaten === null) {
                // Sollte der Free-Aussteller nie liefern - waere ein Fehler
                // DORT. Trotzdem geprueft, siehe partnerCodeEntpacken().
                return array('fehler' => array(Lang::t('setup.ablauf.frei_fehlgeschlagen')), 'config_text' => null);
            }
        } else {
            $partnerDaten = self::partnerCodeEntpacken($partnerCode);
            if ($partnerDaten === null) {
                return array('fehler' => array(Lang::t('setup.ablauf.code_ungueltig')), 'config_text' => null);
            }
        }

        $srv = self::erzeugeSrvZertifikat(
            $partnerDaten['partner_id'], $partnerDaten['ca_seed'], $partnerDaten['ca_cert']
        );

        $fehler = array();
        if (!self::verzeichnisAnlegen($wurzel . '/fmdata')
            || !self::verzeichnisAnlegen($wurzel . '/fmdata/storage')) {
            $fehler[] = Lang::t('setup.ablauf.fmdata_fehlgeschlagen');
        }

        $configText = self::configInhalt($e, $partnerDaten, $srv);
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
                ->execute(array(
                    $partnerDaten['partner_id'], $partnerDaten['name'],
                    $partnerDaten['ca_cert'], $srv['srv_chain'], time(),
                ));
        } catch (\Throwable $e2) {
            // Die Installation ist trotzdem funktionsfaehig - fm_partner ist
            // nur die Anzeige in den Einstellungen, kein Sicherheitsmerkmal.
            // Ein Fehlschlag hier darf die Einrichtung nicht abbrechen.
        }

        return array('fehler' => $fehler, 'config_text' => null);
    }
}
