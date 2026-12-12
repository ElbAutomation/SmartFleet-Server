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
     * @param {string} [zweck]     Auftragstyp im HMAC; Vorgabe "tunnel_open",
     *                             beim Gateway "rpc_open" (Spec 2026-10-11-esp32-p4b)
     * @return {Promise<string>}   Hex in Kleinbuchstaben ohne Trenner
     */
    function antwort(kBytes, nonce, siteId, ts, zweck) {
        var enc = new TextEncoder();
        var payload = [
            nonce,
            siteId,
            zweck || JOBTYP,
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
    function berechnen(pw, siteId, nonce, ts, zweck) {
        return ableiten(pw, siteId).then(function (kBytes) {
            return antwort(kBytes, nonce, siteId, ts, zweck);
        });
    }

    function hmacRoh(kBytes, daten) {
        return window.crypto.subtle.importKey('raw', kBytes, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign'])
            .then(function (s) { return window.crypto.subtle.sign('HMAC', s, daten); })
            .then(function (b) { return new Uint8Array(b); });
    }

    /**
     * WLAN-Passwort fuer net.set der Gateway-Fernwartung (Spec
     * 2026-10-11-esp32-p4b-fernwartung, 14): der Server sieht es nie im
     * Klartext. base64url(iv 16 | AES-256-CTR | HMAC-SHA256(km, iv|ct)) mit
     * ke = HMAC(K, "smartfleet-netz-enc"), km = HMAC(K, "smartfleet-netz-mac").
     * Gegenstueck: fm_netz_box_oeffnen() im Gateway, Fixture rpc_netzbox.json.
     * @param {Uint8Array} kBytes K der offenen Sitzung
     * @param {Uint8Array} [ivVorgabe] nur fuer den Test
     * @return {Promise<string>}
     */
    function netzBox(kBytes, pass, ivVorgabe) {
        var enc = new TextEncoder();
        var iv = ivVorgabe || window.crypto.getRandomValues(new Uint8Array(16));
        var km;
        return hmacRoh(kBytes, enc.encode('smartfleet-netz-mac')).then(function (m) {
            km = m;
            return hmacRoh(kBytes, enc.encode('smartfleet-netz-enc'));
        }).then(function (ke) {
            return window.crypto.subtle.importKey('raw', ke, { name: 'AES-CTR' }, false, ['encrypt']);
        }).then(function (aes) {
            return window.crypto.subtle.encrypt({ name: 'AES-CTR', counter: iv, length: 64 }, aes, enc.encode(pass));
        }).then(function (ctBuf) {
            var ct = new Uint8Array(ctBuf), ivct = new Uint8Array(16 + ct.length);
            ivct.set(iv, 0);
            ivct.set(ct, 16);
            return hmacRoh(km, ivct).then(function (tag) {
                var alles = new Uint8Array(ivct.length + 32), s = '';
                alles.set(ivct, 0);
                alles.set(tag, ivct.length);
                for (var i = 0; i < alles.length; i++) { s += String.fromCharCode(alles[i]); }
                return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
            });
        });
    }

    window.FMTunnel = {
        sichererKontextVorhanden: sichererKontextVorhanden,
        ableiten: ableiten,
        antwort: antwort,
        bytesToHex: bytesToHex,
        berechnen: berechnen,
        netzBox: netzBox
    };
})();
