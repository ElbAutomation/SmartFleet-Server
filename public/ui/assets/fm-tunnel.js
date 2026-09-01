// Challenge-Response fuers Tunnel-Oeffnen (Spec 4.3, Schritt 2). Die
// EINZIGE Stelle im Projekt mit WebCrypto. Sie tut drei Dinge und nichts
// sonst: Passwort abfragen, K = PBKDF2(Passwort, SiteId) ableiten, Antwort
// = HMAC-SHA256(K, ...) bilden. Das Passwort verlaesst den Browser nie -
// nur die fertige Antwort geht zum Server (server/public/ui/action.php).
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
     * Zeigt eine Fehlermeldung sichtbar auf der Seite an - ein fest
     * positioniertes Banner am oberen Rand, mit den vorhandenen Klassen aus
     * fm.css (fm-banner/fm-banner-danger), damit hell/dunkel automatisch
     * passt. Keine neue Farbe, keine neue CSS-Datei - nur bestehende
     * Klassen und die schon definierten Custom Properties.
     */
    function zeigeFehler(text) {
        var banner = document.createElement('div');
        banner.className = 'fm-banner fm-banner-danger';
        banner.style.position = 'fixed';
        banner.style.top = '12px';
        banner.style.left = '50%';
        banner.style.transform = 'translateX(-50%)';
        banner.style.zIndex = '9999';
        banner.style.maxWidth = '480px';
        banner.style.boxShadow = 'var(--fm-shadow)';
        banner.textContent = text;
        document.body.appendChild(banner);
        window.setTimeout(function () {
            if (banner.parentNode) {
                banner.parentNode.removeChild(banner);
            }
        }, 8000);
    }

    /**
     * Minimaler Modaldialog: Passwort abfragen (maskiert - deshalb kein
     * window.prompt(), das zeigt Klartext) und waehrend der Ableitung eine
     * Statuszeile anzeigen. 600000 PBKDF2-Runden dauern spuerbar (auf der
     * Testmaschine gemessen, siehe Task-3-Bericht) - der Partner muss sehen,
     * dass etwas passiert, statt vor einer eingefrorenen Seite zu sitzen.
     *
     * Baut eigene Elemente statt auf Markup aus site.php zu setzen, weil
     * diese Datei (Task 3) vor der eigentlichen Oberflaechen-Verdrahtung
     * (Task 4) entsteht - wiederverwendet werden nur die bestehenden
     * Klassen fm-btn/fm-form-control/fm-form-help.
     *
     * @return {Promise<string|null>} Passwort, oder null bei Abbruch
     */
    function passwortAbfragen(siteId) {
        return new Promise(function (resolve) {
            var overlay = document.createElement('div');
            overlay.style.position = 'fixed';
            overlay.style.inset = '0';
            overlay.style.background = 'rgba(0,0,0,.5)';
            overlay.style.display = 'flex';
            overlay.style.alignItems = 'center';
            overlay.style.justifyContent = 'center';
            overlay.style.zIndex = '9998';

            var box = document.createElement('div');
            box.style.background = 'var(--fm-card-bg)';
            box.style.color = 'var(--fm-text)';
            box.style.border = '1px solid var(--fm-border)';
            box.style.borderRadius = 'var(--fm-radius)';
            box.style.boxShadow = 'var(--fm-shadow)';
            box.style.padding = '20px';
            box.style.minWidth = '300px';

            var titel = document.createElement('p');
            titel.textContent = 'Tunnel-Passwort fuer Standort ' + siteId;
            titel.style.fontWeight = '600';
            titel.style.marginTop = '0';

            var eingabe = document.createElement('input');
            eingabe.type = 'password';
            eingabe.autocomplete = 'off';
            eingabe.className = 'fm-form-control';
            eingabe.style.display = 'block';
            eingabe.style.marginBottom = '10px';

            var hinweis = document.createElement('p');
            hinweis.className = 'fm-form-help';
            hinweis.textContent = 'Das Passwort verlaesst diesen Browser nicht.';

            var status = document.createElement('p');
            status.className = 'fm-form-help';
            status.style.minHeight = '1.2em';

            var buttons = document.createElement('div');
            buttons.style.display = 'flex';
            buttons.style.gap = '8px';
            buttons.style.marginTop = '12px';

            var btnAbbrechen = document.createElement('button');
            btnAbbrechen.type = 'button';
            btnAbbrechen.className = 'fm-btn fm-btn-ghost';
            btnAbbrechen.textContent = 'Abbrechen';

            var btnOk = document.createElement('button');
            btnOk.type = 'button';
            btnOk.className = 'fm-btn';
            btnOk.textContent = 'Oeffnen';

            function schliessen(ergebnis) {
                if (overlay.parentNode) {
                    overlay.parentNode.removeChild(overlay);
                }
                resolve(ergebnis);
            }

            btnAbbrechen.addEventListener('click', function () {
                schliessen(null);
            });
            btnOk.addEventListener('click', function () {
                schliessen(eingabe.value);
            });
            eingabe.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter') {
                    schliessen(eingabe.value);
                } else if (ev.key === 'Escape') {
                    schliessen(null);
                }
            });

            buttons.appendChild(btnAbbrechen);
            buttons.appendChild(btnOk);
            box.appendChild(titel);
            box.appendChild(eingabe);
            box.appendChild(hinweis);
            box.appendChild(status);
            box.appendChild(buttons);
            overlay.appendChild(box);
            document.body.appendChild(overlay);

            // Statuszeile bleibt am DOM-Element haengen, damit oeffnen()
            // sie nach dem Schliessen des Eingabeteils weiter benutzen
            // kann, um "Schluessel wird abgeleitet..." anzuzeigen.
            overlay.__fmStatus = status;
            overlay.__fmSetBusy = function (text) {
                eingabe.disabled = true;
                btnOk.disabled = true;
                btnAbbrechen.disabled = true;
                status.textContent = text;
            };
            overlay.__fmSchliessen = function () {
                if (overlay.parentNode) {
                    overlay.parentNode.removeChild(overlay);
                }
            };

            eingabe.focus();

            // Der Aufrufer braucht Zugriff auf das Overlay, um es waehrend
            // der Ableitung offen zu halten und den Status zu aktualisieren
            // - dafuer wird das Overlay selbst statt nur des Promise an
            // oeffnen() durchgereicht (siehe dort).
            passwortAbfragen.__letztesOverlay = overlay;
        });
    }

    /**
     * Vollstaendiger Ablauf fuer Schritt 2 der Spec 4.3: sicheren Kontext
     * pruefen, Passwort abfragen, K ableiten, Antwort bilden. K existiert
     * nur innerhalb dieser Funktion (lokale Variable) und wird nach dem
     * Zurueckgeben nicht mehr gehalten - weder hier noch anderswo.
     *
     * @param {string} siteId
     * @param {string} nonce  Challenge vom Server (FM\Challenge::erzeugen)
     * @param {number} [ts]   Unix-Sekunden, Default: jetzt
     * @return {Promise<{nonce:string, ts:number, antwort:string}|null>}
     *         null bei Abbruch durch den Partner oder fehlendem sicheren
     *         Kontext.
     */
    function oeffnen(siteId, nonce, ts) {
        if (!sichererKontextVorhanden()) {
            zeigeFehler(
                'Tunnel-Oeffnen braucht einen sicheren Kontext (HTTPS). ' +
                'Diese Seite ist ohne TLS aufgerufen - crypto.subtle ist ' +
                'deshalb nicht verfuegbar.'
            );
            return Promise.resolve(null);
        }

        var zeit = (typeof ts === 'number') ? ts : Math.floor(Date.now() / 1000);

        return passwortAbfragen(siteId).then(function (pw) {
            var overlay = passwortAbfragen.__letztesOverlay;
            if (pw === null || pw === '') {
                return null;
            }
            if (overlay && overlay.__fmSetBusy) {
                overlay.__fmSetBusy('Schluessel wird abgeleitet - das kann einige Sekunden dauern...');
            }
            var start = (window.performance && window.performance.now) ? window.performance.now() : Date.now();
            return ableiten(pw, siteId).then(function (kBytes) {
                var dauerMs = ((window.performance && window.performance.now) ? window.performance.now() : Date.now()) - start;
                if (overlay && overlay.__fmSetBusy && dauerMs > 300) {
                    // sichtbar auch dann, wenn die Ableitung schon durch ist,
                    // bevor die naechste Statuszeile geschrieben wuerde -
                    // Antwort bilden ist demgegenueber praktisch sofort.
                    overlay.__fmSetBusy('Antwort wird gebildet...');
                }
                return antwort(kBytes, nonce, siteId, zeit).then(function (antwortHex) {
                    if (overlay && overlay.__fmSchliessen) {
                        overlay.__fmSchliessen();
                    }
                    return { nonce: nonce, ts: zeit, antwort: antwortHex };
                });
            });
        });
    }

    window.FMTunnel = {
        sichererKontextVorhanden: sichererKontextVorhanden,
        ableiten: ableiten,
        antwort: antwort,
        bytesToHex: bytesToHex,
        oeffnen: oeffnen
    };
})();
