<?php
// Vorlage. Kopieren nach server/config.php und ausfuellen.
// server/config.php ist in .gitignore gesperrt und darf NIE eingecheckt werden.
return array(
    // Datenbank. table_prefix gehoert MIT IN diesen Block, nicht daneben:
    // jeder Aufrufer im Server reicht $cfg['db'] unveraendert an
    // FM\Db::connect() weiter - ein Prefix ausserhalb dieses Blocks wuerde
    // dort nie ankommen.
    //
    // table_prefix ist noetig, wenn die Datenbank NICHT exklusiv fuer
    // SmartFleet ist (ein Hoster mit nur einer Datenbank, gemischt mit z.B.
    // WordPress). Fehlt der Schluessel oder ist er leer, bleibt es beim
    // historischen "fm_" (Db::connect()). setup.php setzt ihn bei einer
    // neuen Installation immer explizit, Voreinstellung "smartfleet_".
    'db' => array(
        'dsn'          => 'mysql:host=localhost;dbname=fleet;charset=utf8mb4',
        'user'         => 'fleet',
        'pass'         => '',
        'table_prefix' => 'smartfleet_',
    ),

    // Kennung dieses Partners, muss zum sub des CA-Zertifikats passen
    'partner_id' => 'partner:beispiel',

    // Die Kette dieses Servers: <srv-zertifikat>~<ca-zertifikat>
    // Erzeugt mit: fm-pki srv-issue
    'srv_chain' => '',

    // Seeds als base64url, erzeugt mit: fm-pki export-seed --key <datei>
    // srv_seed  signiert Antworten an die Agents
    // ca_seed   stellt Site-Zertifikate aus
    'srv_seed' => '',
    'ca_seed'  => '',

    // Das CA-Zertifikat dieses Partners, wie es in srv_chain nach dem "~"
    // steht (<srv-zertifikat>~<ca-zertifikat>). Optional: fehlt der
    // Schluessel, wird es aus srv_chain herausgeloest (Api\Enroll::
    // caCertFromChain(), settings_ca_cert_ermitteln() in settings.php) -
    // srv_chain ist im Gegensatz zu diesem Feld ein von Config::load()
    // erzwungenes Pflichtfeld. Gesetzt spart nur die Zerlegung, gebraucht
    // wird es fuer den in den Einstellungen angezeigten
    // Bereitstellungscode (Spec 4.1: Server-URL + Token + CA-Fingerprint).
    'ca_cert' => '',

    // Ablage ausserhalb des Webroots, wenn der Hoster das zulaesst
    'data_dir' => __DIR__ . '/../fmdata',

    // Ablage aller Standort-Daten (Spec 6.5) - Backups heute, weitere
    // Inhalte (Nutzerwunsch 2026-09-06: Projektdateien) kuenftig unter
    // derselben Wurzel. Innerhalb ist sie hierarchisch nach Standort und
    // Miniserver gegliedert (<storage_dir>/<site_id>/<miniserver-
    // seriennummer>/backups/...), ueber IDs statt Namen - siehe
    // BackupStore-Klassenkommentar. Per .htaccess gesperrt.
    // BackupStore::ensure() legt Verzeichnis, Sperre und Pruefdatei selbst
    // an. setup.php legt sie tatsaechlich unter fmdata/storage an, ausserhalb
    // des Webroots - diese Vorlage zeigt die Alternative fuer eine
    // Handinstallation, bei der der Webroot ohnehin das ganze Paket ist.
    'storage_dir' => __DIR__ . '/storage',

    // Elementkatalog (Bausteinausgaenge fuer die Systemwerte): Die
    // mitgelieferte Elementdatei (lib/elemente/elements.json) kann durch
    // data_dir/elemente/elements_import.json (Abruf aus dem
    // Stats4Lox-Repository) und elements_custom.json (Ergebnis der
    // Kundenanalyse) ergaenzt werden (noetig fuer den Abruf: curl oder
    // allow_url_fopen). Der Import laeuft alle 7 Tage und holt dabei drei
    // Quelldateien - loxelements_de.json, loxelements_en.json und
    // loxelements_en.ini -, je Poll genau eine; daraus entsteht
    // elements_import.json (nur Typnamen und neue, noch nicht analysierte
    // Typen, nie eine Analyse). Daneben liegen die Zwischenspeicher
    // import_quelle_*.json. Fehlt der Schluessel, ist der Import an; ohne ihn
    // gilt der mitgelieferte Stand. Eine eigene Quelle muss https sein und
    // die drei Dateien unter dieser Adresse fuehren. Der Abruf blockiert
    // einen Poll hoechstens rund 5 s und startet nur, wenn der Poll bis
    // dahin unter 10 s gebraucht hat.
    // 'elementkatalog_update' => false,
    // 'elementkatalog_quelle' => 'https://raw.githubusercontent.com/mschlenstedt/LoxBerry-Plugin-Stats4Lox-NG/main/templates/lang/',

    // Server-Updates (Reiter "Updates" in der Systemadministration). Alle
    // Schluessel optional.
    //   pruefen     - false: kein Kontakt zum Download-Server (kein Hinweis
    //                 auf neue Versionen, kein automatisches Update)
    //   auto        - true/false: sperrt den Schalter "Automatisch
    //                 aktualisieren" auf diesen Wert
    //   fenster_utc - 'HH:MM-HH:MM' in UTC, mindestens drei Stunden; sperrt
    //                 das Zeitfenster der Oberflaeche
    // 'update' => array(
    //     'pruefen'     => false,
    //     'auto'        => false,
    //     'fenster_utc' => '00:00-12:00',
    // ),

    // Installationsstatistik (einmal am Tag anonym an smartfleetmanager.de)
    // festlegen; der Reiter Updates zeigt den Schalter dann gesperrt.
    // 'statistik' => false,

    // Hinweis auf neue Loxone-Firmware abschalten: kein taeglicher Abruf bei
    // update.loxone.com, kein Symbol, keine Meldung im Systemstatus.
    // 'loxone_firmware' => false,

    // Nur Testinstallationen: weitere oeffentliche Schluessel (b64url), mit
    // denen ein in der Fernwartung hochgeladenes Firmwarepaket (.sfw)
    // signiert sein darf - etwa der Testschluessel eines Entwicklungs-Builds
    // (Spec 2026-10-11-esp32-p4b-fernwartung, 16.3). Der Release-Schluessel
    // gilt immer; massgeblich ist ohnehin die Pruefung im Gateway.
    // 'gateway_testschluessel' => array('<b64url>'),

    // Empfaenger des Banners "Neue Bausteindaten" (Spec
    // 2026-09-21-elementdatei, Abschnitt 6): Hat die Anlage Bausteintypen
    // analysiert, die der ausgelieferte Katalog nicht kennt, kann ein
    // Administrator sie mit einem Klick per E-Mail an den Hersteller
    // schicken. Die Mail entsteht im Mailprogramm des Partners (mailto:),
    // der Server verschickt nichts von selbst. Sie enthaelt ausschliesslich
    // Typkennung, Art, die gelieferten Ausgangsnamen und das Messdatum -
    // keine Standortkennung, keinen Bausteinnamen, keine Seriennummer.
    // Ohne diesen Schluessel gilt die Vorgabe info@smartfleetmanager.de;
    // eine ungueltige Angabe faellt still auf dieselbe Adresse zurueck.
    // 'elemente_mail' => 'info@smartfleetmanager.de',

    // Basis-URL dieses Servers, wie er von aussen erreichbar ist (ohne
    // abschliessenden Schraegstrich, inklusive eines etwaigen
    // Unterverzeichnisses). Daraus baut Sync die taegliche Pruef-URL fuer
    // den Selbsttest der Backup-Ablage. Fehlt sie, bleibt die Pruef-URL leer
    // und der Agent prueft nichts.
    'base_url' => '',

    // Die Adresse fuer KRITISCHE Mails (Notzugang, Spec 7.0.1) UND das Ziel
    // der Testmail bei der Ersteinrichtung (Task-12-Brief) - NICHT die
    // Adresse, an der ein Nutzer seinen Anmeldecode bekommt (das ist
    // mfa_mail des jeweiligen Kontos, siehe FM\Notzugang). Es gibt keine
    // "Admin-Rolle" in fm_puser, die sich dafuer eignen wuerde - deshalb ein
    // eigenes Feld, das nur mit Dateizugriff gesetzt werden kann.
    //
    // PFLICHTFELD FUER DIE ERSTEINRICHTUNG: Fehlt es oder ist es keine
    // gueltige Adresse, kommt der Server ueber die Anzeige einer
    // Fehlermeldung nicht hinaus - es entsteht KEIN erster Nutzer
    // (server/ui/login.php, setup_schritt_mail()). Der Server
    // verschickt genau zwei Dinge, und beide entscheiden ueber den Zugang:
    // den Anmeldecode des zweiten Faktors und den Notzugang. Ein Server mit
    // kaputtem Mailversand darf das nicht erst beim Aussperren bemerken.
    //
    // Ist der erste Nutzer einmal angelegt, wird der Mailweg NICHT erneut
    // erzwungen getestet - fehlt es dann nur noch fuer den Notzugang, bleibt
    // dieser (wie zuvor) einfach unscharf (FM\Notzugang::ausloesen()): kein
    // Schluessel, keine Zeile in der Datenbank, statt eine Anmeldung
    // abzuschalten, ohne dass jemand die Ersatz-URL erfaehrt.
    'admin_mail' => '',

    // Zeitzone fuer Uhrzeiten in Mails (z.B. Alarme). Intern rechnet der
    // Server in UTC; ohne diesen Eintrag gilt Europe/Berlin.
    'zeitzone' => 'Europe/Berlin',

    // Schaltet die normale Anmeldung ab und aktiviert den Notzugang
    // (FM\Notzugang) - siehe Spec 7.0.1. NUR ueber diese Datei setzbar, kein
    // Formular, keine Schaltflaeche im Netz. Nach dem Einrichten wieder auf
    // false zuruecksetzen; die laufende Episode laeuft ohnehin nach 24
    // Stunden ab oder laesst sich in den Einstellungen vorzeitig beenden.
    'notzugang' => false,

    // Optional: Mailversand fest verdrahten (FM\MailConfig::locked()).
    // Fehlt dieser Schluessel (der Normalfall), richtet der Partner den
    // Versand wie bisher in den Einstellungen ein - dort bleibt er auch
    // aenderbar.
    //
    // Ist er GESETZT (und sei es ein leeres array()), gewinnt er
    // bedingungslos: die Einstellungsseite zeigt diese Werte nur noch an,
    // schreibgeschuetzt - AUCH FUER DEN INHABER, kein Formular, keine
    // Sonderrolle kommt daran vorbei (settings_mail_config_speichern()
    // prueft das vor jeder Rollenpruefung). Ein bereits in der Datenbank
    // gespeicherter Wert bleibt dabei unangetastet liegen, wird aber
    // nirgends mehr gelesen - taucht dieser Schluessel hier je wieder weg,
    // gilt automatisch wieder der Datenbankwert.
    //
    // Dieselben Felder wie im Formular, alle optional (fehlende Felder
    // bekommen dieselbe Vorgabe wie ein leeres Formular):
    // 'mail' => array(
    //     'from'                  => 'fleet@example.com',
    //     'weg'                   => 'smtp',       // 'sendmail' oder 'smtp'
    //     'smtp_host'             => 'smtp.example.com',
    //     'smtp_port'             => 587,
    //     'smtp_user'             => 'fleet@example.com',
    //     'smtp_pass'             => '',
    //     'smtp_verschluesselung' => 'starttls',    // 'starttls'|'ssl'|'keine'
    // ),

    // Optional: Sicherheitseinstellungen fest verdrahten (FM\SecurityConfig::
    // locked()), dasselbe Prinzip wie 'mail' oben. Fehlt dieser Schluessel
    // (der Normalfall), richtet der Partner die Zwei-Faktor-Regeln im Reiter
    // "Sicherheit" ein. Ist er GESETZT (und sei es ein leeres array()),
    // gewinnt er bedingungslos - die Einstellungsseite zeigt diese Werte nur
    // noch an, schreibgeschuetzt, auch fuer den Inhaber
    // (settings_security_config_speichern() prueft das vor jeder
    // Rollenpruefung). Fehlende Felder bekommen dieselbe Vorgabe wie ein
    // leeres Formular (alles aus):
    // 'security' => array(
    //     'email_2fa_erlaubt'     => false,
    //     'totp_2fa_erlaubt'      => false,
    //     'zwei_faktor_erzwingen' => false,
    // ),

    // Optional: die Aufbewahrung der Telemetrie-Historie (FM\Metrics::locked())
    // fest verdrahten, dasselbe Prinzip wie 'mail'/'security' oben. Fehlt
    // dieser Schluessel (der Normalfall), kann jeder Standort seine eigene
    // Aufbewahrung im Reiter "Einstellungen" setzen (ab Rolle Administrator).
    // Ist er GESETZT (und sei es ein leeres array()), gewinnt er bedingungslos
    // fuer JEDEN Standort - die Standortseite zeigt diese Werte nur noch an,
    // schreibgeschuetzt, auch fuer den Inhaber.
    //
    // Schluessel sind die Verdichtungsstufen in Sekunden (300 = 5 Minuten,
    // 3600 = 1 Stunde), Werte die Aufbewahrung in Sekunden. Fehlende Stufen
    // bekommen die eingebaute Vorgabe (1 Tag / 8 Tage):
    // 'metrik_retention' => array(
    //     300  => 86400,     // 1 Tag in 5-Minuten-Aufloesung
    //     3600 => 691200,    // 8 Tage in Stunden-Aufloesung (siehe FM\Metrics::RETENTION)
    // ),

    // Optional: die Aufbewahrung der MELDUNGEN (fm_event, Systemstatus-Reiter)
    // fest verdrahten (FM\Events::locked()), dasselbe Prinzip wie
    // 'metrik_retention' oben, aber eine einzelne Zahl statt eines Arrays -
    // Tage, nicht Sekunden. Fehlt dieser Schluessel (der Normalfall), kann
    // jeder Standort seine eigene Aufbewahrung im Reiter "Einstellungen"
    // setzen (ab Rolle Administrator). Ist er GESETZT, gewinnt er
    // bedingungslos fuer JEDEN Standort - die Standortseite zeigt den Wert
    // nur noch an, schreibgeschuetzt, auch fuer den Inhaber.
    // 'event_retention_tage' => 90,

    // Optional: die Speichergrenze je Standort (FM\Storage::locked()) fest
    // verdrahten, dasselbe Prinzip wie 'event_retention_tage' oben - eine
    // einzelne Zahl in BYTES (nicht MB/GB - die Oberflaeche rechnet ihre
    // MB/GB-Eingabe selbst um). Fehlt dieser Schluessel (der Normalfall),
    // kann jeder Standort seine eigene Grenze im Reiter "Einstellungen"
    // setzen (ab Rolle Administrator), mit "unbegrenzt" als Vorgabe. Ist er
    // GESETZT, gewinnt er bedingungslos fuer JEDEN Standort - die
    // Standortseite zeigt den Wert nur noch an, schreibgeschuetzt, auch
    // fuer den Inhaber. Anders als bei 'event_retention_tage' kann dieser
    // Schluessel NICHT auf "unbegrenzt" sperren, nur auf eine konkrete
    // Grenze - fehlt er, bleibt der Standort frei, mit 0 oder einer
    // negativen Zahl waere die Sperre wirkungslos (FM\Storage::locked()).
    // Gilt fuer die GESAMTE Dateiablage des Standorts (Backups heute,
    // Projektdateien kuenftig), nicht nur fuer Backups.
    // 'storage_limit_bytes' => 53687091200,     // 50 GiB

    // Optional: die Grenzen der Charts (FM\Chart::locked()) fest verdrahten,
    // dasselbe Prinzip wie 'metrik_retention' oben. Fehlt dieser Schluessel
    // (der Normalfall), gelten die Werte der Lizenzstufe; ein Inhaber mit
    // Enterprise-Lizenz stellt sie in den Servereinstellungen ein, je Standort
    // ueberschreibbar. Ist er GESETZT (und sei es ein leeres array()), gewinnt
    // er bedingungslos fuer JEDEN Standort - die Einstellungsseite zeigt die
    // Werte nur noch an, schreibgeschuetzt, auch fuer den Inhaber. Fehlende
    // Einzelfelder bekommen die Vorgabe der Lizenzstufe.
    //
    // Die Datei kann die Lizenz nur EINSCHRAENKEN: fuer Silver und Gold gilt
    // immer das Kleinere aus Datei und Lizenz. "Unbegrenzt" (max_werte 0)
    // gibt es nur in Enterprise. Ungueltige Angaben (nicht ganzzahlig,
    // ausserhalb des Bereichs, unbekannter Schluessel) ergeben fuer ALLES die
    // Vorgabe der Stufe.
    // 'charts' => array(
    //     'max_werte'    => 15,      // Werte je Standort; 0 = unbegrenzt (nur Enterprise)
    //     'detail_tage'  => 30,      // 5-Minuten-Detail in Tagen (0-3650, 0 = unbegrenzt, nur Enterprise)
    //     'stunden_tage' => 365,     // Stundenwerte in Tagen (0-3650, 0 = unbegrenzt, nur Enterprise)
    // ),

    // Optional: die Hoechstzahl der Dashboards (FM\Dashboard::locked()),
    // Systemschemas (FM\Schema::locked()) und Alarmregeln
    // (FM\AlarmRegel::locked()) je Standort fest verdrahten, dasselbe Prinzip
    // wie 'charts' oben. Fehlt der Schluessel, gilt die Lizenzstufe. Ist er
    // GESETZT, gewinnt er fuer JEDEN Standort. Unterhalb Enterprise kann die Datei nur
    // EINSCHRAENKEN (eine Zahl ueber der Lizenz oder 0 wirkt nicht), bei
    // einer unbegrenzten Stufe (Gold, Enterprise) setzt eine positive Zahl
    // die Grenze. In Enterprise gilt der Wert der Datei, 0 = unbegrenzt.
    // Gedacht vor allem fuer Instanzen, die ein Betreiber fuer seine Kunden
    // hostet: der Kunde hat keinen Zugriff auf diese Datei.
    // 'dashboards' => array('max_dashboards' => 20),
    // 'schemas'    => array('max_schemas' => 20),
    // 'alarme'     => array('max_regeln' => 25),
);
