<?php
/**
 * Einstieg ins Wurzelverzeichnis des Pakets.
 *
 * WOZU DIESE DATEI: Wer <domain>/<ordner>/ aufruft und keine Rewrite-Regel
 * hat, landet hier. Ohne sie zeigte der Webserver eine Verzeichnisauflistung
 * mit config.php darin - oder einen Fehler 403, der aussieht, als sei die
 * Installation misslungen.
 *
 * Sie leitet weiter, mehr nicht. Alles Weitere entscheidet die Zielseite:
 * Gibt es noch keine config.php, gehoert der Partner zur Einrichtung;
 * sonst zur Anmeldung.
 */

declare(strict_types=1);
require_once __DIR__ . '/lib/Wartung.php';
FM\Wartung::sperre('ui');

$ziel = is_file(__DIR__ . '/config.php') ? 'ui/login.php' : 'setup.php';

// 302, nicht 301: Das Ziel wechselt nach der Einrichtung, und ein dauerhaft
// zwischengespeicherter Verweis auf setup.php waere danach eine Sackgasse,
// die sich nur durch Leeren des Browserzwischenspeichers aufloest.
header('Location: ' . $ziel, true, 302);
header('Cache-Control: no-store');

// Falls der Browser der Weiterleitung nicht folgt.
echo '<!doctype html><meta charset="utf-8">'
   . '<title>SmartFleet Server</title>'
   . '<p><a href="' . htmlspecialchars($ziel, ENT_QUOTES, 'UTF-8') . '">Weiter</a></p>';
