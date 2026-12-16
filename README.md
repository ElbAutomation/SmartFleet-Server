# SmartFleet Server

Mehr zu SmartFleet: https://smartfleetmanager.de · Handbuch: https://smartfleetmanager.de/docs/

Die Zentrale des SmartFleet-Flottenmanagements. Sie läuft beim
Systemintegrator auf gewöhnlichem Webhosting — eine Domain, eine leere
MySQL-Datenbank, FTP-Zugang. Mehr ist nicht nötig: kein Shell-Zugriff, kein
Cron, kein Composer.

Vor Ort verbindet ein Gateway den Miniserver mit dem Server: das
[SmartFleet Gateway](https://github.com/ElbAutomation/SmartFleet-Gateway)
(ESP32-S3 auf einer Trägerplatine für die Hutschiene) oder das
[LoxBerry-Plugin](https://github.com/ElbAutomation/LoxBerry-Plugin-SmartFleet-Gateway).
Beide liegen in eigenen Repositorys.

## Installation

1. Unter „Releases" beim neuesten Release das Quellarchiv
   (`Source code (zip)`) herunterladen und entpacken.
2. Den Inhalt des entpackten Ordners per FTP hochladen — ins
   Wurzelverzeichnis der Domain oder in ein Unterverzeichnis.
3. Im Browser `setup.php` aufrufen.

Das Repository enthält genau die Dateien einer Installation, mit
Kommentaren.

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

## Updates

Der Server aktualisiert sich aus den Releases dieses Repositorys. Im Reiter
„Updates" der Einstellungen zeigt er die neueste Version; „Jetzt
aktualisieren" lädt das Quellarchiv, spielt die Dateien ein und zieht die
Datenbank nach. Ohne Internetverbindung lässt sich das Quellarchiv ebenso
per FTP hochladen; die Datenbank folgt beim nächsten Öffnen der
Einstellungen. Dateien, die eine neue Version nicht mehr enthält, werden
gemeldet, aber nie gelöscht.

Die Gateways holen ihre Firmware selbst aus den Releases von
SmartFleet-Gateway; der Server zeigt, welche Version neu ist, und plant das
Update im Zeitfenster des Standorts.

## Support

In jeder Installation steht das Konto `RemoteSupport@smartfleetmanager.de`.
Damit bietet das Projekt Hilfe bei Fehlern an. Das Konto ist ausgeschaltet
und hat kein bekanntes Passwort. Wer Hilfe möchte, schaltet es in der
Benutzerverwaltung ein, erhält dabei ein neues Zufallspasswort und gibt es
an das Projekt weiter. Ist die Bestätigung per E-Mail unter „Sicherheit"
erlaubt, verlangt die Anmeldung dieses Kontos sie immer. Ausschalten
verwirft das Passwort. Löschen lässt sich das Konto nicht; wer es nicht
braucht, lässt es aus. Einen Anspruch auf Hilfe gibt es nicht.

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

SmartFleet ist Open Source. Der Server steht unter der MIT-Lizenz, siehe
`LICENSE`.

Mitgelieferte Fremdbestandteile behalten ihre eigenen Lizenzen:

| Bestandteil | Lizenz |
|---|---|
| `vendor/` BaconQrCode, DASPRiD Enum | BSD-2-Clause |
| `vendor/` PHPMailer | LGPL-2.1 |
| `vendor/` TCPDF | LGPL-3.0-or-later |
| `vendor/` SimpleXLSXGen, phpseclib | MIT |
| `ui/assets/` Apache ECharts, Material Symbols | Apache-2.0 |
| `ui/assets/` Leaflet | BSD-2-Clause |
| `ui/assets/` gridstack.js, qrcode-generator, zxcvbn-ts | MIT |
| `ui/assets/` Wortliste (dys2p/wordlists-de) | Unlicense, CC0 oder BSD-3-Clause |

Versionen und Herkunft stehen in `vendor/VERSIONEN.md` und in den
`README-*.md` unter `ui/assets/`.
