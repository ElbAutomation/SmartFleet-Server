<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install();

date_default_timezone_set('UTC');

// Wartungsmodus (Spec 2026-09-28-server-updates, Abschnitt 9.4): Waehrend
// eines automatischen Updates ist dieser Poll der Antrieb. Geladen wird nur
// das Noetigste - der Rest wird gerade ausgetauscht. Endet das Update in
// dieser Scheibe, ist das Flag weg und der Poll laeuft normal weiter.
require_once __DIR__ . '/../lib/Wartung.php';
if (FM\Wartung::aktiv(time())) {
    foreach (array('B64', 'Ed', 'Config', 'Db', 'Version', 'ReleaseKey') as $m) {
        require_once __DIR__ . '/../lib/' . $m . '.php';
    }
    require_once __DIR__ . '/../lib/Update/Lader.php';
    try {
        $cfg = FM\Config::load();
        FM\Update\Lader::weiterInWartung(dirname(__DIR__), $cfg, FM\Db::connect($cfg['db']), time());
    } catch (Throwable $e) {
        error_log('fm sync: Update im Wartungsmodus: ' . $e->getMessage());
    }
    FM\Wartung::sperre('api');
}

// ACHTUNG beim Erweitern von Api/Sync.php: Es gibt keinen Autoloader. Jede
// Klasse, die der Handler benutzt, muss HIER geladen werden - auch die, die
// nur in einem selten betretenen Zweig vorkommt.
//
// Genau das ist am 2026-08-27 aufgefallen: Backup und BackupStore fehlten,
// obwohl Sync::handle sie im selftest-Zweig aufruft. Nachgestellt mit der
// echten Ladeliste: "Error: Class 'FM\Backup' not found". Der Zweig wird
// erst betreten, wenn ein Agent zum ersten Mal einen Selbsttest meldet -
// bis dahin laeuft alles, danach stirbt der sync-Endpunkt fuer diesen
// Standort. Die Unit-Tests bemerken es nicht, weil tests/php/run.php alle
// Klassen ohnehin laedt.
foreach (array('B64','Ed','Cert','Roots','Sig','Config','Request','Reply','Db','Store',
               'Metrics','Events','BackupStore','Backup','Session','Audit','Auth','Challenge',
               'AlarmPruefung','AlarmLauf','AlarmVersand','AlarmStandard','MailConfig','Mailer','Vault','Lizenz','Chart','ChartKatalog',
               'ElementkatalogUpdate','ElementAnalyse','Version','GeraeteUpdate','Statistik','LoxoneFirmware') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
// Ui/Fleet.php separat: es liegt unter lib/Ui/, nicht direkt unter lib/,
// und Sync::handle() ruft Fleet::rows() fuer den Alarmlauf auf (siehe oben:
// jede Klasse, die der Handler benutzt, muss HIER geladen werden). AlarmPruefung.php
// laedt es zwar bereits selbst (require_once ist idempotent), aber diese
// Ladeliste soll fuer sich lesbar bleiben, ohne auf das Innenleben einer
// anderen Datei angewiesen zu sein.
require_once __DIR__ . '/../lib/Ui/Fleet.php';
require_once __DIR__ . '/../lib/Api/Sync.php';

$cfg = FM\Config::load();
$pdo = FM\Db::connect($cfg['db']);
$out = FM\Api\Sync::handle(FM\Request::fromGlobals(), $cfg, $pdo);

$kp = FM\Ed::seedKeypair(FM\B64::decode($cfg['srv_seed']));
FM\Reply::json($out['status'], $out['data'], $kp[1]);
