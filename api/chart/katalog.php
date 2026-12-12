<?php
// POST /api/chart/katalog.php - VERTRAEGLICHKEITSSTUMPF fuer Agenten bis
// einschliesslich Plugin 1.1.7. Er nimmt nichts entgegen und tut nichts.
//
// WARUM ES IHN WIEDER GIBT: Bis 1.1.7 hat der Agent den Bausteinkatalog
// selbst gebaut und hierher hochgeladen (fm_chart.pl, katalog_hochladen).
// Seit dem Projektkatalog baut der Server ihn aus der Projektdatei, der
// Endpunkt und Api\ChartKatalog sind weg. Der alte Agent merkt das nicht:
// Er wertet den Status aus und kennt genau zwei Faelle -
//
//   403        -> langer Riegel (KATALOG_RETRY, 6 Stunden) und eine
//                 verstaendliche Zeile im Log ("Server nimmt keinen Katalog
//                 an (keine Chart-Lizenz)")
//   alles      -> kurzer Riegel (KURZ_RETRY, 300 Sekunden)
//   andere
//
// Ohne diese Datei antwortet der Server 404. Das ist "alles andere", also
// alle fuenf Minuten von vorn: LoxAPP3.json holen, den ganzen Katalog
// bauen - und dafuer EINEN /jdev/sps/io/<uuid>/all-Abruf JE BAUSTEIN gegen
// den Miniserver des Kunden, bei einer grossen Anlage einige tausend - nur
// damit der Upload danach wieder ins Leere laeuft. Die 403 hier macht aus
// dem Fuenfminutentakt einen Sechsstundentakt und schreibt dem Betreiber
// eine Zeile ins Log, die er einordnen kann.
//
// KEINE Signaturpruefung, KEINE Datenbank, KEIN Config-Laden: Der alte
// Agent prueft die Antwort dieses Endpunkts nicht auf eine Signatur (sein
// _post liest nur Status und JSON), und ein Stumpf, der ohne config.php
// auskommt, antwortet auch dann noch richtig, wenn am Server etwas anderes
// klemmt. Weniger Arbeit ist hier das Sicherheitsmerkmal: Ein Endpunkt, der
// nichts liest und nichts schreibt, kann auch nicht missbraucht werden.
//
// ENTFERNEN: ein bis zwei Releases nachdem 1.1.7 abgeloest ist - dann hat
// kein Agent mehr einen Grund, hier anzuklopfen.
declare(strict_types=1);

http_response_code(403);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo '{"error":"lizenz"}';
