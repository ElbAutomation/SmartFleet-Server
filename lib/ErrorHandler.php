<?php
// Globaler Fehlerhandler fuer alle Endpunkte - API UND Partner-UI.
//
// Faengt jede Ausnahme und jeden fatalen Fehler ab, der sonst als PHP-Fatal
// oder - bei display_errors=On beim Hoster - als Stacktrace mit absoluten
// Pfaden nach aussen dringen wuerde. Wird als allererstes eingebunden, noch
// vor Config::load() und Db::connect(): genau dort liegen die
// Datenbankzugangsdaten.
//
// Der Handler darf selbst nicht scheitern: er laeuft gerade deshalb, weil
// etwas kaputt ist, womoeglich die Datenbank. Deshalb keine Abhaengigkeit von
// anderen FM-Klassen (auch nicht Reply, Sig oder Ui\Layout) und keine
// Datenbankzugriffe - nur eingebaute PHP-Funktionen.
//
// ZWEI BETRIEBSARTEN: install('json') fuer api/*.php - der Agent liest keine
// HTML-Seite. install('html') fuer ui/*.php - ein JSON-Klumpen ist fuer einen
// Menschen im Browser nicht lesbar (Partner-Feedback, 2026-09-01). Kann die
// Antwort nicht signiert werden, ist eine unsignierte 500 im JSON-Fall
// richtig - der Agent verwirft sie ohnehin und wiederholt spaeter.
declare(strict_types=1);

namespace FM;

final class ErrorHandler
{
    private static $installed = false;
    private static $modus = 'json';

    public static function install(string $modus = 'json'): void
    {
        if (self::$installed) {
            return;
        }
        self::$installed = true;
        self::$modus     = $modus;

        // Nach aussen nichts, ins Fehlerlog alles.
        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
        ini_set('log_errors', '1');

        set_exception_handler(array(__CLASS__, 'onException'));
        register_shutdown_function(array(__CLASS__, 'onShutdown'));
        spl_autoload_register(array(__CLASS__, 'autoload'));
    }

    /**
     * Rueckfall, wenn ein selten betretener Zweig eine Klasse ohne
     * require_once benutzt (Serveroptimierung M36): laden statt Fatal Error,
     * aber im Fehlerlog vermerken - die Regel bleibt das explizite
     * require_once. Nie fuer den Updater: dessen Klassen laedt allein
     * Update\Lader, waehrend eines Laufs aus der Laufkopie.
     */
    public static function autoload(string $klasse): void
    {
        if (strpos($klasse, 'FM\\') !== 0 || strpos($klasse, 'FM\\Update\\') === 0 || $klasse === 'FM\\Umschlag') {
            return;
        }
        $rel = str_replace('\\', '/', substr($klasse, 3));
        if (preg_match('#\A[A-Za-z0-9_]+(?:/[A-Za-z0-9_]+)*\z#', $rel) !== 1) {
            return;
        }
        $datei = __DIR__ . '/' . $rel . '.php';
        if (is_file($datei)) {
            error_log('fm autoload: ' . $klasse . ' ohne require_once geladen');
            require_once $datei;
        }
    }

    public static function onException(\Throwable $e): void
    {
        error_log('FM unhandled exception: ' . get_class($e) . ': ' . $e->getMessage()
            . ' in ' . $e->getFile() . ':' . $e->getLine());
        self::respond();
    }

    /**
     * Faengt fatale Fehler ab, die set_exception_handler nicht sieht - ein
     * TypeError beim Bootstrap, ein erschoepftes memory_limit, ein Parse-
     * oder Ladefehler. Shutdown-Funktionen laufen in PHP auch nach einem
     * fatalen Fehler noch.
     */
    public static function onShutdown(): void
    {
        $err = error_get_last();
        if ($err === null) {
            return;
        }
        $fatal = array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR);
        if (!in_array($err['type'], $fatal, true)) {
            return;
        }
        error_log('FM fatal error: ' . $err['message'] . ' in ' . $err['file'] . ':' . $err['line']);
        self::respond();
    }

    private static function respond(): void
    {
        if (headers_sent()) {
            return;
        }
        http_response_code(500);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        if (self::$modus === 'html') {
            self::respondHtml();
            return;
        }
        self::respondJson();
    }

    /**
     * Einheitliche, inhaltslose JSON-Antwort fuer die API - gleiche Form wie
     * FM\Reply::fail(), aber ohne echte Fehlermeldung und ohne Signatur.
     */
    private static function respondJson(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo '{"error":"internal_error","message":"Interner Fehler"}';
    }

    /**
     * Eigenstaendige HTML-Seite fuer die Partner-UI - im Erscheinungsbild
     * der Oberflaeche (assets/fm.css, relativ aus ui/ erreichbar), aber mit
     * eingebettetem Fallback-Stil: Faellt fm.css selbst aus, bleibt die
     * Seite trotzdem lesbar. Kein Ui\Layout hier - siehe Klassenkommentar,
     * dieser Handler darf von keiner anderen FM-Klasse abhaengen.
     *
     * Bewusst OHNE Ausnahmedetails: Das Publikum sind Loxone-Partner, keine
     * Entwickler (siehe CLAUDE.md) - ein Stacktrace waere fuer sie nicht
     * hilfreicher als dieser Text, dafuer ein Weg, Interna preiszugeben. Die
     * Uhrzeit dient als Referenz fuer einen Blick ins Fehlerprotokoll des
     * Hosters, der volle Fehler steht dort bereits (error_log() oben).
     */
    private static function respondHtml(): void
    {
        header('Content-Type: text/html; charset=utf-8');
        $zeit = htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8');
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8">'
           . '<meta name="viewport" content="width=device-width, initial-scale=1">'
           . '<title>Fehler - SmartFleet</title>'
           . '<link rel="stylesheet" href="assets/fm.css?v=' . (int)@filemtime(__DIR__ . '/../ui/assets/fm.css') . '">'
           . '<style>'
           . 'body{margin:0;padding:48px 20px;background:#f2f4f2;color:#141a15;'
           . 'font:16px/1.6 -apple-system,"Segoe UI",system-ui,sans-serif}'
           . '.fm-fehlerseite{max-width:520px;margin:0 auto;background:#fff;'
           . 'border:1px solid #dbe3dc;border-radius:12px;padding:28px 32px}'
           . 'h1{font-size:20px;margin:0 0 12px}p{margin:0 0 10px}'
           . 'code{font:13px ui-monospace,monospace;color:#5d6c61}'
           . '</style></head><body><div class="fm-fehlerseite">'
           . '<h1>Diese Seite hat gerade ein Problem</h1>'
           . '<p>Auf dem Server ist etwas schiefgelaufen - das liegt nicht an einer '
           . 'falschen Eingabe. Bitte versuchen Sie es in ein paar Minuten erneut.</p>'
           . '<p>Hält der Fehler an, hilft dem Betreiber dieser Zeitpunkt weiter: '
           . '<code>' . $zeit . '</code></p>'
           . '</div></body></html>';
    }
}
