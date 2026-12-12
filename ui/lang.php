<?php
// Sprachumschalter: setzt das Cookie und fuehrt zur aufrufenden Seite
// zurueck. Kein eigener Bildschirm - wie logout.php eine reine
// Weiterleitung.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ErrorHandler.php';
FM\ErrorHandler::install('html');
require_once __DIR__ . '/../lib/Wartung.php';
FM\Wartung::sperre('ui');

require_once __DIR__ . '/../lib/Lang.php';
foreach (array('Config', 'Db', 'Session') as $m) {
    require_once __DIR__ . '/../lib/' . $m . '.php';
}
require_once __DIR__ . '/../lib/Ui/Layout.php';

/**
 * Speichert die Wahl des Umschalters auch im Profil, wenn eine gueltige
 * Sitzung besteht - die Profilsprache geht dem Cookie vor (Layout::head()),
 * ohne das ueberstimmte sie den Umschalter beim naechsten Seitenaufruf.
 */
function lang_profil_speichern(PDO $pdo, string $sid, string $sprache, int $now): bool
{
    $chk = FM\Session::check($pdo, $sid, $now);
    if (empty($chk['ok']) || empty($chk['user_id'])) {
        return false;
    }
    return FM\Lang::spracheSetzen($pdo, (int)$chk['user_id'], $sprache);
}

/**
 * Nur ein relativer Pfad auf diesem Server wird als Rueckweg akzeptiert -
 * "//..." waere protokoll-relativ (faktisch eine fremde Seite), ein
 * Doppelpunkt-Schema ("https://...") eine absolute fremde Adresse, ein
 * Zeilenumbruch eine Kopfzeilen-Injektion in header('Location: ...').
 * Reine Funktion, damit sie sich ohne HTTP-Kontext pruefen laesst.
 */
function lang_sicherer_rueckweg(string $ziel): string
{
    if ($ziel === '' || strpos($ziel, '://') !== false
        || substr($ziel, 0, 2) === '//' || preg_match('/[\r\n]/', $ziel)) {
        return 'index.php';
    }
    return $ziel;
}

if (!defined('FM_UI_TESTMODUS')) {
    $sprache = isset($_GET['sprache']) ? (string)$_GET['sprache'] : '';
    if (isset(FM\Lang::SPRACHEN[$sprache])) {
        FM\Ui\Layout::spracheCookie($sprache);
        // Ein Datenbankfehler darf den Umschalter nicht blockieren - das
        // Cookie ist dann trotzdem gesetzt.
        try {
            $sid = FM\Ui\Layout::sid();
            if ($sid !== '') {
                lang_profil_speichern(FM\Db::connect(FM\Config::load()['db']), $sid, $sprache, time());
            }
        } catch (Throwable $e) {
            error_log('fm lang: Sprache nicht im Profil gespeichert: ' . $e->getMessage());
        }
    }

    $zurueck = isset($_GET['zurueck']) ? (string)$_GET['zurueck'] : 'index.php';
    header('Location: ' . lang_sicherer_rueckweg($zurueck));
    exit;
}
