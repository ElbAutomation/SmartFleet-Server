(function () {
    'use strict';

    var PBKDF2_ITER = 600000;
    var PBKDF2_KEYLEN_BITS = 256;
    var JOBTYP = 'tunnel_open';

    function sichererKontextVorhanden() {
        return !!(window.crypto && window.crypto.subtle);
    }

    function bytesToHex(bytes) {
        var hex = '';
        for (var i = 0; i < bytes.length; i++) {
            var h = bytes[i].toString(16);
            hex += (h.length === 1 ? '0' + h : h);
        }
        return hex;
    }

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
