<?php
declare(strict_types=1);

// Kleiner Autoloader fuer die mitgelieferten Fremdbibliotheken unter
// vendor/. Kein Composer auf einem Hosting-Paket verfuegbar, also kein
// PSR-4-Framework - nur die zwei Namensraeume, die wir tatsaechlich
// mitliefern, fest auf ihre Verzeichnisse abgebildet.
//
// vendor/ liegt als Geschwister von lib/ (wie ui/, api/, schema/, icons/) -
// GENAU EIN ".." von hier aus, nicht zwei. Frueher lag vendor/ im Arbeitsrepo
// eine Ebene ueber server/ (server/lib/../../vendor traf dort zufaellig
// zu), im ausgelieferten flachen Paket (lib/ direkt an der Installations-
// wurzel) waere das EINE Ebene UEBER der Installation gelandet - ausserhalb
// von allem, was ein Webhoster ueberhaupt freigibt. build-server.sh liefert
// vendor/ deshalb jetzt als Geschwister von lib/ mit aus, und das Arbeitsrepo
// haelt server/vendor/ genauso, damit hier EIN Pfad fuer beide Lagen gilt.
spl_autoload_register(function (string $klasse): void {
    $karten = array(
        'BaconQrCode\\'  => __DIR__ . '/../vendor/bacon/bacon-qr-code/src/',
        'DASPRiD\\Enum\\' => __DIR__ . '/../vendor/dasprid/enum/src/',
        'PHPMailer\\PHPMailer\\' => __DIR__ . '/../vendor/phpmailer/phpmailer/src/',
        'Shuchkin\\' => __DIR__ . '/../vendor/shuchkin/simplexlsxgen/src/',
        'phpseclib3\\' => __DIR__ . '/../vendor/phpseclib/phpseclib3/',
    );
    foreach ($karten as $praefix => $verzeichnis) {
        $len = strlen($praefix);
        if (substr($klasse, 0, $len) !== $praefix) {
            continue;
        }
        $rest = substr($klasse, $len);
        $pfad = $verzeichnis . str_replace('\\', '/', $rest) . '.php';
        if (is_file($pfad)) {
            require_once $pfad;
        }
        return;
    }
});
