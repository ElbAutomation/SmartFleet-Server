<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

date_default_timezone_set('UTC');

// ACHTUNG: kein Autoloader - jede Klasse, die diese Datei benutzt, wird
// hier geladen.
foreach (array('Config', 'Db', 'Session', 'Audit') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

$cfg = FM\Config::load();
$pdo = FM\Db::connect($cfg['db']);

$sid = FM\Ui\Layout::sid();
$now = time();

// Erst nachsehen, wer da abmeldet - danach ist die Sitzung weg und die
// Auskunft nicht mehr zu bekommen. Eine unbekannte oder bereits abgelaufene
// Sitzung ist kein Fehler, dann gibt es nur keinen Audit-Eintrag.
$chk = FM\Session::check($pdo, $sid, $now);
if ($chk['ok']) {
    $herkunft = isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : '';
    FM\Audit::log($pdo, array('id' => $chk['user_id'], 'herkunft' => $herkunft), 'logout', '', '', $now);
}

FM\Session::end($pdo, $sid);

$secure = isset($_SERVER['HTTPS']);
setcookie(FM\Ui\Layout::SID_COOKIE, '', array(
    'expires'  => $now - 3600,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => $secure,
));

header('Location: login.php');
exit;
