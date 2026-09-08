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
