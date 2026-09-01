# SmartFleet Server

Die Zentrale des SmartFleet-Flottenmanagements. Sie läuft beim
Systemintegrator auf gewöhnlichem Webhosting — eine Domain, eine leere
MySQL-Datenbank, FTP-Zugang. Mehr ist nicht nötig: kein Shell-Zugriff, kein
Cron, kein Composer.

Der zugehörige Client ist ein LoxBerry-Plugin und liegt in einem eigenen
Repository.

## Installation

1. Das Paket entpacken.
2. Den Ordner `smartfleet-server` per FTP hochladen — ins Wurzelverzeichnis
   der Domain oder in ein Unterverzeichnis.
3. Im Browser `setup.php` aufrufen.

Die Setup-Seite prüft die Umgebung, fragt Datenbank, Kennung und
Mailadresse ab, spielt das Schema ein, **erzeugt die Schlüssel dieser
Installation** und legt die Ablagen an. Danach führt sie zur Anmeldeseite,
die den ersten Zugang anlegt — aber erst nach einer geglückten Testmail.

### Warum es eine Setup-Seite gibt und keine Anleitung

Der Server hat eine eigene PKI: eine Wurzel, eine Partner-CA und ein
Serverzertifikat. Diese Schlüssel müssen auf *diesem* Server entstehen und
dürfen ihn nie verlassen. Ein Paket mit vorgefertigten Schlüsseln wäre für
alle Installationen dasselbe — und damit für keine sicher.

### Wenn PHP nicht schreiben darf

Bei FTP-Installationen gehören die Dateien dem FTP-Nutzer, während PHP unter
einem anderen läuft. Dann kann die Setup-Seite `config.php` nicht selbst
anlegen. Sie zeigt in diesem Fall den fertigen Inhalt an — Sie laden ihn per
FTP hoch, und die Installation ist ebenso vollständig. Die Datenbank wird
deshalb *vor* dem Erzeugen der Schlüssel geprüft: Wer diesen Weg gehen muss,
soll ihn nur einmal gehen.

## Was danach zu tun ist

| | |
|---|---|
| `setup.php` löschen | Sie verweigert ab dann zwar den Dienst, aber weg ist besser als wirkungslos |
| `config.php` sichern | Darin stehen die privaten Schlüssel. Sie sind **ersatzlos**: Geht die Datei verloren, müssen alle Standorte neu gekoppelt werden |

## Voraussetzungen

* PHP 7.4 oder neuer
* Die Erweiterungen `sodium`, `json`, `hash`, `pdo_mysql`, `mbstring`
* Eine leere MySQL- oder MariaDB-Datenbank
* Eine Domain mit TLS

Alles darüber hinaus wird abgeschaltet statt vorausgesetzt: Gebaut ist der
Server gegen die PHP-Standardwerte, die kein Hoster unterschreitet — 30
Sekunden Laufzeit, 8 MB pro Anfrage, 128 MB Speicher, zehn
Datenbankverbindungen.

## Sicherheit

Die Verzeichnisse `lib/`, `schema/` und `fmdata/` sowie `config.php` sind
über `.htaccess` gesperrt, zusätzlich durch eine leere `index.html` gegen
Verzeichnisauflistung. Wo `AllowOverride` abgeschaltet ist, greift die
`.htaccess` nicht — deshalb prüft der Client die Sperre der Backup-Ablage
später von außen nach und meldet, wenn sie fehlt.

## Lizenz

Quelloffen einsehbar, aber nicht frei. Betrieb auf eigenen und betreuten
Installationen unentgeltlich erlaubt; Weitergabe, Veränderung und Übernahme
von Quelltext nicht. Der deutsche Text in `LICENSE` ist bindend.
