// Challenge-Response fuers Oeffnen der Fernwartung (Spec 4.3, Schritt 2).
// Sie tut zwei Dinge und nichts sonst: K = PBKDF2(Passwort, SiteId)
// ableiten, Antwort = HMAC-SHA256(K, ...) bilden. Das Passwort fragt das
// Popup "Fernwartung" ab (fernwartung.js). Das Passwort verlaesst den
// Browser nie - nur die fertige Antwort geht zum Server
// (server/ui/fernwartung-api.php).
//
// K bleibt in einer lokalen Variablen dieser Datei, nie in localStorage,
// sessionStorage oder einem Cookie. Das ist Absicht: K ueberlebt kein
// Neuladen der Seite. Ein liegen gelassener Tab darf nach einem Neuladen
// nicht laenger einen Tunnel oeffnen koennen als der, der das Passwort
// gerade eingegeben hat - das waere sonst ein stilles zweites Login.
(function () {
    'use strict';

    // Produktionsparameter, identisch zu agent/lib/FM/TunnelPw.pm::ableiten
    // und der Fixture tests/fixtures/tunnelpw_pbkdf2.json. Hart im Code wie
    // der Ed25519-Algorithmus in FM::Sig - nicht konfigurierbar, sonst
    // rechnen Browser und Agent an zwei verschiedenen Stellen verschiedene
    // Werte aus.
    var PBKDF2_ITER = 600000;
    var PBKDF2_KEYLEN_BITS = 256; // 32 Byte, wie FM::TunnelPw::ableiten
    var JOBTYP = 'tunnel_open';

    /**
     * Prueft, ob crypto.subtle ueberhaupt existiert. Nur im sicheren Kontext
     * (HTTPS, oder file:/localhost) vorhanden - ueber blossem HTTP (ein
     * Server im LAN) ist window.crypto.subtle schlicht undefined. Diese
     * Pruefung steht VOR jeder Passwortabfrage, damit ein Partner nicht an
     * einer "Cannot read properties of undefined"-Meldung haengen bleibt,
     * ohne zu wissen, dass ihm TLS fehlt.
     */
    function sichererKontextVorhanden() {
        return !!(window.crypto && window.crypto.subtle);
    }

    /**
     * Byte-Array (Uint8Array) zu Hex in Kleinbuchstaben ohne Trenner - das
     * Format, das FM::TunnelPw::ableiten per unpack('H*') erzeugt und das
     * Task 5 im Agenten erwartet. openssl gaebe Hex MIT Doppelpunkten aus;
     * dieses Format ist bewusst NICHT das.
     */
    function bytesToHex(bytes) {
        var hex = '';
        for (var i = 0; i < bytes.length; i++) {
            var h = bytes[i].toString(16);
            hex += (h.length === 1 ? '0' + h : h);
        }
        return hex;
    }

    /**
     * K = PBKDF2-HMAC-SHA256(pw, Salt=siteId, 600000 Runden, 32 Byte).
     * Liefert ein Promise mit den rohen 32 Byte (Uint8Array) - noch nicht
     * Hex, damit antwort() sie direkt als HMAC-Schluessel importieren kann,
     * ohne einen Umweg ueber eine Zeichenkette.
     *
     * Bewiesen identisch zu openssl (Agent, Task 1) und hashlib.pbkdf2_hmac
     * (unabhaengige Kontrolle) anhand der Fixture
     * tests/fixtures/tunnelpw_pbkdf2.json - siehe Task-3-Bericht fuer den im
     * Browser tatsaechlich gemessenen Wert.
     */
    function ableiten(pw, siteId) {
        var enc = new TextEncoder();
        return window.crypto.subtle.importKey(
            'raw',
            enc.encode(pw),
            { name: 'PBKDF2' },
            false,
            ['deriveBits']
        ).then(function (schluesselmaterial) {
            return window.crypto.subtle.deriveBits(
                {
                    name: 'PBKDF2',
                    salt: enc.encode(siteId),
                    iterations: PBKDF2_ITER,
                    hash: 'SHA-256'
                },
                schluesselmaterial,
                PBKDF2_KEYLEN_BITS
            );
        }).then(function (bits) {
            return new Uint8Array(bits);
        });
    }

    /**
     * Antwort = HMAC-SHA256(K, nonce || siteId || "tunnel_open" || ts).
     *
     * Verkettung: die vier Teile werden mit einem Zeilenumbruch (\n, Byte
     * 0x0A) verbunden - nonce + "\n" + siteId + "\n" + "tunnel_open" + "\n"
     * + ts. Diese Wahl ist verbindlich fuer Task 5 (Pruefung im Agent), die
     * exakt dasselbe nachbilden muss.
     *
     * Begruendung: 0x0A kommt in keinem der vier Teile vor.
     *  - nonce: base64url (FM\Challenge::erzeugen -> FM\B64::encode), Alphabet
     *    ausschliesslich A-Za-z0-9_- ohne Padding.
     *  - siteId: immer "site:" gefolgt von 16 Hex-Zeichen
     *    (server/lib/Store.php::newSiteId) - kein Partner-Eingabefeld, das
     *    einen Zeilenumbruch enthalten koennte.
     *  - "tunnel_open": ein Zeichenkettenliteral aus diesem Code.
     *  - ts: eine Dezimalzahl (Unix-Sekunden) als Zeichenkette, per
     *    String(Zahl) - nie ein Wert aus einem Formularfeld.
     * Ein Trennzeichen aus dem gemeinsamen Zeichenvorrat dieser Felder
     * (etwa ":") waere dagegen riskant: die Beispiel-SiteId in der Fixture
     * ("site:abc") enthaelt selbst einen Doppelpunkt.
     *
     * @param {Uint8Array} kBytes  die rohen 32 Byte aus ableiten()
     * @param {string} nonce       die Challenge vom Server (base64url)
     * @param {string} siteId
     * @param {number|string} ts   Unix-Sekunden
     * @return {Promise<string>}   Hex in Kleinbuchstaben ohne Trenner
     */
    function antwort(kBytes, nonce, siteId, ts) {
        var enc = new TextEncoder();
        var payload = [
            nonce,
            siteId,
            JOBTYP,
            String(ts)
        ].join('\n');

        return window.crypto.subtle.importKey(
            'raw',
            kBytes,
            { name: 'HMAC', hash: 'SHA-256' },
            false,
            ['sign']
        ).then(function (hmacKey) {
            return window.crypto.subtle.sign('HMAC', hmacKey, enc.encode(payload));
        }).then(function (signatur) {
            return bytesToHex(new Uint8Array(signatur));
        });
    }

    /**
     * Die fertige Antwort fuer den Auftrag tunnel_open: K ableiten, HMAC
     * bilden. Das Passwort kommt aus dem Popup "Fernwartung"
     * (fernwartung.js) und verlaesst diese Funktion nicht.
     * @return {Promise<string>} Antwort als Hex
     */
    function berechnen(pw, siteId, nonce, ts) {
        return ableiten(pw, siteId).then(function (kBytes) {
            return antwort(kBytes, nonce, siteId, ts);
        });
    }

    window.FMTunnel = {
        sichererKontextVorhanden: sichererKontextVorhanden,
        ableiten: ableiten,
        antwort: antwort,
        bytesToHex: bytesToHex,
        berechnen: berechnen
    };
})();
