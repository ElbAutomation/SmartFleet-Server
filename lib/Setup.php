<?php
// SmartFleet Server
// Copyright (c) 2026 Michael Schlenstedt. Alle Rechte vorbehalten.
// Nutzung, Weitergabe und Veraenderung nur nach den
// Lizenzbedingungen, die diesem Programm beiliegen (LICENSE).

declare(strict_types=1);

namespace FM;

require_once __DIR__ . '/Lang.php';

final class Setup
{

    const SPERRPROBE = 'sperrprobe.txt';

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

        if (!preg_match('/\Apartner:[a-z0-9][a-z0-9_.-]{1,60}\z/', $daten['partner_id'])
            || strlen($daten['partner_id']) > 190) {
            return null;
        }

        try {
            $caPayload = Cert::decode($daten['ca_cert']);
        } catch (\Throwable $e) {
            return null;
        }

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

        if (!hash_equals($imZertifikat, $abgeleiteterPub)) {
            return null;
        }

        if (!isset($caPayload['sub']) || (string)$caPayload['sub'] !== $daten['partner_id']) {
            return null;
        }

        return $daten;
    }

    const FREE_LIZENZ_URL = 'https://www.smartfleetmanager.de/free_licence/index.php';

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

        if (isset($daten['error']) && is_string($daten['error']) && $daten['error'] !== '') {
            return array('', Lang::t('setup.frei.aussteller', $daten['error']));
        }
        return array('', Lang::t('setup.frei.kein_code'));
    }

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

    public static function baueDsn(string $host, string $port, string $name): string
    {
        $dsn = 'mysql:host=' . $host;
        if ($port !== '') {
            $dsn .= ';port=' . $port;
        }
        return $dsn . ';dbname=' . $name . ';charset=utf8mb4';
    }

    const KENNUNG_MUSTER = '/\A[a-z0-9]+(?:[._-][a-z0-9]+)*\z/';
    const KENNUNG_MIN = 2;
    const KENNUNG_MAX = 61;

    public static function kennungNormalisieren(string $k): string
    {
        $k = strtolower(trim($k));
        $k = (string)preg_replace('/[^a-z0-9_.-]/', '', $k);

        $k = (string)preg_replace('/([._-])[._-]+/', '$1', $k);
        return trim($k, '_.-');
    }

    public static function prefixNormalisieren(string $p): string
    {
        return (string)preg_replace('/[^a-z0-9_]/', '', strtolower(trim($p)));
    }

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

    public static function einrichten(array $e, string $wurzel, string $partnerCode, callable $freeLizenz): array
    {

        $e['frei_kennung'] = self::kennungNormalisieren(isset($e['frei_kennung']) ? (string)$e['frei_kennung'] : '');
        $e['table_prefix'] = self::prefixNormalisieren(isset($e['table_prefix']) ? (string)$e['table_prefix'] : '');
        $fehler = array_merge(self::fehlerDerEingaben($e), self::fehlerDerLizenz($e, $partnerCode));
        $e['dsn'] = self::baueDsn($e['db_host'], $e['db_port'], $e['db_name']);
        if ($fehler) {
            return array('fehler' => $fehler, 'config_text' => null);
        }

        require_once __DIR__ . '/Db.php';
        $dbCfg = array(
            'dsn' => $e['dsn'], 'user' => $e['db_user'], 'pass' => $e['db_pass'],

            'table_prefix' => $e['table_prefix'],
        );
        try {
            $pdo = Db::connect($dbCfg);
            Db::migrate($pdo);

            require_once __DIR__ . '/Statistik.php';
            Statistik::setzen($pdo, !empty($e['statistik']));
        } catch (\Throwable $ex) {
            return array('fehler' => array(Lang::t('setup.ablauf.db_antwortet_nicht', $ex->getMessage())),
                'config_text' => null);
        }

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

            $fehler[] = Lang::t('setup.ablauf.schreiben_fehlgeschlagen');
            return array('fehler' => $fehler, 'config_text' => $configText);
        }
        @chmod($config, 0640);
        @unlink($wurzel . '/fmdata/' . self::SPERRPROBE);

        try {

            Db::connect($dbCfg)
                ->prepare('INSERT INTO fm_partner (id,name,ca_cert,srv_chain,created_at) VALUES (?,?,?,?,?)')
                ->execute(array(
                    $partnerDaten['partner_id'], $partnerDaten['name'],
                    $partnerDaten['ca_cert'], $srv['srv_chain'], time(),
                ));
        } catch (\Throwable $e2) {

        }

        return array('fehler' => $fehler, 'config_text' => null);
    }
}
