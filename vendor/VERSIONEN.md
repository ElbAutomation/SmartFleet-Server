bacon/bacon-qr-code 2.0.8   BSD-2-Clause   uebernommen 2026-08-28
  Letzte Fassung fuer PHP 7.4; ab 3.0 wird 8.1 verlangt.
  Nur ueber FM\Totp::qrSvg benutzt - verarbeitet keine Fremdeingaben,
  bekommt ausschliesslich die vom Server gebildete otpauth-URI.
dasprid/enum 1.0.x          BSD-2-Clause   uebernommen 2026-08-28
  Abhaengigkeit von BaconQrCode, keine eigenen Abhaengigkeiten.
phpmailer/phpmailer 7.1.1   LGPL-2.1-only  uebernommen 2026-08-28
  composer.json verlangt php >=5.5.0 sowie ext-ctype/ext-filter/ext-hash -
  alle drei Standard und in der Spec ohnehin gefordert; kein PHP-7.4-Risiko.
  Nur ueber FM\Mailer benutzt - siehe Klassenkommentar dort. PHPMailer wird
  nur geladen, wenn der Partner in der Einrichtung den SMTP-Weg gewaehlt hat.
  Die LICENSE liegt bei - LGPL verlangt das ausdruecklich, anders als die
  BSD-Lizenzen der beiden Bibliotheken darueber. Gemessen: laeuft unter
  PHP 7.4.33 (instanziiert und mit ENCRYPTION_STARTTLS konfiguriert).

tecnickcom/tcpdf 6.11.4  LGPL-3.0-or-later  uebernommen 2026-09-15, korrigiert 2026-09-15
  Ersetzt eine fruehere Wahl (Tag OLDv6 / Version 6.2.13): der Tag "OLDv6"
  erwies sich als der AELTESTE noch getaggte 6.x-Stand, nicht als der
  juengste - er enthaelt geschweifte String-Offset-Syntax und each(),
  beides seit PHP 8.0 entfernt/ein Parse-Fehler. Live gegen die einzige
  echte Installation (testapp.smartfleetmanager.de, PHP 8.5.3) gefunden:
  ein blosses require_once auf tcpdf.php brach dort sofort mit einem
  ParseError ab, obwohl alle Tests auf der PHP-7.4-Testmaschine gruen
  waren. Tag 6.11.4 ist die neueste TCPDF-6.x-Fassung, die weiterhin
  "php": ">=7.1.0" deklariert (keine tc-lib-pdf-Abhaengigkeit wie die
  7.x-Hauptlinie) - geprueft per grep auf each()/geschweifte
  String-Offsets: keine Treffer mehr. composer.json nennt zusaetzlich
  ext-curl, dessen Nutzung aber durchgaengig mit
  function_exists('curl_init') abgesichert ist und nur beim Nachladen
  entfernter Bild-URLs greift - ein Pfad, den diese Anwendung nie nutzt
  (kein Logo, keine externen Bilder in der Dokumentation).
  Datei- und Font-Auswahl unveraendert zur bisherigen Begruendung (nur was
  tcpdf.php beim Laden tatsaechlich braucht, keine Barcode-/Import-
  Klassen, kein komplettes Schriftarchiv) - NEU hinzugekommen ist
  fonts/courier.php (Core-Font-Metrikdatei wie helvetica.php, keine
  .z/.ctg.z noetig) fuer die .dk-mono-Adressdarstellung in
  DokumentationPdf, die bisher unbemerkt wirkungslos war.

shuchkin/simplexlsxgen 1.5.17  MIT  uebernommen 2026-09-17
  Fuer die Excel-Ausgabe der Anlagendokumentation (Phase 3) gewaehlt statt
  PhpSpreadsheet (zu viele Abhaengigkeiten von Hand zu vendoren, wie schon
  Dompdf/mPDF fuer die PDF-Ausgabe verworfen) oder einer ZipArchive-
  basierten Mini-Bibliothek: server/vendor/shuchkin/simplexlsxgen/src/
  SimpleXLSXGen.php (die einzige Datei des Pakets, per GitHub-Contents-API
  gegen den Tag 1.5.17 geprueft) baut das ZIP-Grundgeruest selbst ueber
  gzcompress() - braucht nur ext-zlib, nicht ext-zip. ext-zip zaehlt NICHT
  zu den auf dem Webhosting zwingenden Modulen (siehe CLAUDE.md), ext-zlib
  ist dagegen praktisch immer einkompiliert. Ueber Vendor.php geladen wie
  BaconQrCode/DASPRiD/PHPMailer (echter Namensraum Shuchkin\, anders als
  TCPDFs einzelne globale Klasse).

phpseclib/phpseclib 3.0.43  MIT  uebernommen 2026-10-20
  Rueckfall fuer AES-256-CTR beim Versiegeln von Projektdatei-Schluesseln
  fuer den Tresor (FM\Siegel, Spec 2026-10-20-projektdatei-
  verschluesselung-design.md, 4.2), wenn das PHP-Modul openssl fehlt -
  sodium kann kein AES-CTR, und WebCrypto im Browser kein ChaCha.
  Quelle: Debian-Paket php-phpseclib3 3.0.43-2+deb13u3 (trixie, per
  apt-get download vom Debian-Spiegel, signiert), nicht GitHub. Uebernommen
  sind nur die fuenf Dateien, die AES im CTR-Modus mit der PHP-Engine
  tatsaechlich laedt (per get_included_files() unter PHP 7.4.33 ermittelt:
  Crypt/AES, Crypt/Rijndael, Crypt/Common/BlockCipher,
  Crypt/Common/SymmetricKey, Common/Functions/Strings), dazu die fuenf
  Ausnahmeklassen, die diese Dateien werfen koennen. Die Abhaengigkeit
  paragonie/constant_time_encoding wird auf diesem Weg nicht geladen
  (Strings.php nutzt sie nur in den Base64/Hex-Funktionen) und fehlt
  deshalb bewusst. Gemessen: Ergebnis byte-gleich mit openssl, auch beim
  Ueberlauf des 128-Bit-Zaehlers (IV ff..ff). LICENSE liegt bei. Ueber
  Vendor.php geladen (Namensraum phpseclib3\).
