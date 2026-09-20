(function (g) {
  'use strict';
  var subtle = g.crypto.subtle;
  var TE = new TextEncoder();
  var TD = new TextDecoder();
  var INFO = TE.encode('smartfleet-vault-v1');

  function b64u(buf) {
    var b = new Uint8Array(buf), s = '';
    for (var i = 0; i < b.length; i++) { s += String.fromCharCode(b[i]); }
    return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }
  function ub64(s) {
    s = s.replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) { s += '='; }
    var bin = atob(s), out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) { out[i] = bin.charCodeAt(i); }
    return out;
  }
  function cat() {
    var n = 0, i;
    for (i = 0; i < arguments.length; i++) { n += arguments[i].length; }
    var out = new Uint8Array(n), o = 0;
    for (i = 0; i < arguments.length; i++) { out.set(arguments[i], o); o += arguments[i].length; }
    return out;
  }
  function zufall(n) { return g.crypto.getRandomValues(new Uint8Array(n)); }

  function encNachricht(site, version, encPubB64u) {
    return 'smartfleet-vault-enc-v1\n' + site + '\n' + version + '\n' + encPubB64u;
  }

  function ableiten(passwort, saltB64u, iter) {
    return subtle.importKey('raw', TE.encode(passwort), 'PBKDF2', false, ['deriveKey']).then(function (k) {
      return subtle.deriveKey({ name: 'PBKDF2', hash: 'SHA-256', salt: ub64(saltB64u), iterations: iter },
        k, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
    });
  }

  function umhuellen(kek, obj) {
    var iv = zufall(12);
    return subtle.encrypt({ name: 'AES-GCM', iv: iv }, kek, TE.encode(JSON.stringify(obj))).then(function (ct) {
      return b64u(cat(iv, new Uint8Array(ct)));
    });
  }
  function entpacken(kek, blob) {
    var raw = ub64(blob);
    return subtle.decrypt({ name: 'AES-GCM', iv: raw.slice(0, 12) }, kek, raw.slice(12)).then(function (pt) {
      return JSON.parse(TD.decode(pt));
    });
  }

  function paarErzeugen(alg, usages) {
    return subtle.generateKey({ name: alg }, true, usages).then(function (kp) {
      return Promise.all([subtle.exportKey('raw', kp.publicKey), subtle.exportKey('pkcs8', kp.privateKey)]).then(function (x) {
        return { pub: b64u(x[0]), priv: b64u(x[1]) };
      });
    });
  }

  function signieren(identPrivB64u, nachricht) {
    return subtle.importKey('pkcs8', ub64(identPrivB64u), { name: 'Ed25519' }, false, ['sign']).then(function (k) {
      return subtle.sign({ name: 'Ed25519' }, k, TE.encode(nachricht));
    }).then(b64u);
  }

  function neuerTresor(siteId, passwort, iter) {
    var salt = b64u(zufall(16));
    return Promise.all([paarErzeugen('Ed25519', ['sign', 'verify']), paarErzeugen('X25519', ['deriveBits']), ableiten(passwort, salt, iter)])
      .then(function (x) {
        var ident = x[0], enc = x[1], kek = x[2], ring = { ident_priv: ident.priv, keys: { '1': enc.priv } };
        return Promise.all([signieren(ident.priv, encNachricht(siteId, 1, enc.pub)), umhuellen(kek, ring)]).then(function (y) {
          return { kdf_salt: salt, kdf_iter: iter, ident_pub: ident.pub, enc_pub: enc.pub, enc_sig: y[0], key_version: 1, ring_wrap: y[1] };
        });
      });
  }

  function entsperren(passwort, t) {
    return ableiten(passwort, t.kdf_salt, t.kdf_iter).then(function (kek) { return entpacken(kek, t.ring_wrap); });
  }

  function hkdfSchluessel(shared) {
    return subtle.importKey('raw', shared, 'HKDF', false, ['deriveBits']).then(function (k) {
      return subtle.deriveBits({ name: 'HKDF', hash: 'SHA-256', salt: new Uint8Array(0), info: INFO }, k, 512);
    }).then(function (okm) { okm = new Uint8Array(okm); return { ek: okm.slice(0, 32), mk: okm.slice(32, 64) }; });
  }

  function oeffnen(ring, cipherB64u) {
    var raw = ub64(cipherB64u);
    if (raw.length < 1 + 32 + 16 + 32 || raw[0] !== 1) { return Promise.reject(new Error('format')); }
    var ephPub = raw.slice(1, 33), iv = raw.slice(33, 49), ct = raw.slice(49, raw.length - 32), mac = raw.slice(raw.length - 32);
    var versionen = Object.keys(ring.keys).sort(function (a, b) { return b - a; });
    function versuch(i) {
      if (i >= versionen.length) { return Promise.reject(new Error('kein passender Schluessel')); }
      return subtle.importKey('pkcs8', ub64(ring.keys[versionen[i]]), { name: 'X25519' }, false, ['deriveBits']).then(function (priv) {
        return subtle.importKey('raw', ephPub, { name: 'X25519' }, false, []).then(function (pub) {
          return subtle.deriveBits({ name: 'X25519', public: pub }, priv, 256);
        });
      }).then(function (shared) { return hkdfSchluessel(shared); }).then(function (ks) {
        return subtle.importKey('raw', ks.mk, { name: 'HMAC', hash: 'SHA-256' }, false, ['verify']).then(function (hk) {
          return subtle.verify('HMAC', hk, mac, cat(new Uint8Array([1]), ephPub, iv, ct));
        }).then(function (ok) {
          if (!ok) { return versuch(i + 1); }
          return subtle.importKey('raw', ks.ek, 'AES-CTR', false, ['decrypt']).then(function (ak) {
            return subtle.decrypt({ name: 'AES-CTR', counter: iv, length: 128 }, ak, ct);
          }).then(function (pt) { return TD.decode(pt); });
        });
      }, function () { return versuch(i + 1); });
    }
    return versuch(0);
  }

  function versiegeln(encPubB64u, klartext) {
    var iv = zufall(16);
    return Promise.all([paarErzeugen('X25519', ['deriveBits']), subtle.importKey('raw', ub64(encPubB64u), { name: 'X25519' }, false, [])])
      .then(function (x) {
        var eph = x[0];
        return subtle.importKey('pkcs8', ub64(eph.priv), { name: 'X25519' }, false, ['deriveBits']).then(function (priv) {
          return subtle.deriveBits({ name: 'X25519', public: x[1] }, priv, 256);
        }).then(hkdfSchluessel).then(function (ks) {
          return subtle.importKey('raw', ks.ek, 'AES-CTR', false, ['encrypt']).then(function (ak) {
            return subtle.encrypt({ name: 'AES-CTR', counter: iv, length: 128 }, ak, TE.encode(klartext));
          }).then(function (ct) {
            var kopf = cat(new Uint8Array([1]), ub64(eph.pub), iv, new Uint8Array(ct));
            return subtle.importKey('raw', ks.mk, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']).then(function (hk) {
              return subtle.sign('HMAC', hk, kopf);
            }).then(function (mac) { return b64u(cat(kopf, new Uint8Array(mac))); });
          });
        });
      });
  }

  function erneuern(ring, passwortNeu, alt, siteId) {
    var version = alt.key_version + 1, salt = b64u(zufall(16));
    return Promise.all([paarErzeugen('X25519', ['deriveBits']), ableiten(passwortNeu, salt, alt.kdf_iter)]).then(function (x) {
      var enc = x[0], neu = { ident_priv: ring.ident_priv, keys: {} };
      Object.keys(ring.keys).forEach(function (k) { neu.keys[k] = ring.keys[k]; });
      neu.keys[String(version)] = enc.priv;
      return Promise.all([signieren(ring.ident_priv, encNachricht(siteId, version, enc.pub)), umhuellen(x[1], neu)]).then(function (y) {
        return { kdf_salt: salt, kdf_iter: alt.kdf_iter, ident_pub: alt.ident_pub, enc_pub: enc.pub, enc_sig: y[0],
                 key_version: version, ring_wrap: y[1], ring: neu };
      });
    });
  }

  // Oeffentlicher Teil (raw, base64url) eines PKCS8-Privatschluessels ueber
  // den JWK-Export ('x'). Additiv: kein bestehender Ablauf benutzt das.
  function oeffentlichAus(pkcs8B64u, alg) {
    return subtle.importKey('pkcs8', ub64(pkcs8B64u), { name: alg }, true, alg === 'Ed25519' ? ['sign'] : ['deriveBits'])
      .then(function (k) { return subtle.exportKey('jwk', k); })
      .then(function (jwk) { return jwk.x; });
  }

  // Prueft den vom Server gelieferten Tresor gegen den entsperrten Bund:
  // (1) ident_pub gehoert zum privaten Identitaetsschluessel, (2) enc_pub
  // gehoert zum privaten Schluessel der aktuellen Version, (3) enc_sig ist
  // die Signatur dieser Identitaet ueber Standort, Version und enc_pub.
  // Sonst haette ein Datenbank-Angreifer, der ident_pub/enc_pub/enc_sig
  // austauscht, neue manuelle Eintraege an seinen Schluessel umgeleitet.
  // Liefert true/false, wirft nie.
  function pruefen(ring, t, siteId) {
    try {
      var privEnc = ring.keys[String(t.key_version)];
      if (!privEnc || !ring.ident_priv || typeof t.ident_pub !== 'string' || typeof t.enc_pub !== 'string'
          || typeof t.enc_sig !== 'string') { return Promise.resolve(false); }
      return Promise.all([oeffentlichAus(ring.ident_priv, 'Ed25519'), oeffentlichAus(privEnc, 'X25519')]).then(function (x) {
        if (x[0] !== t.ident_pub || x[1] !== t.enc_pub) { return false; }
        return subtle.importKey('raw', ub64(t.ident_pub), { name: 'Ed25519' }, false, ['verify']).then(function (k) {
          return subtle.verify({ name: 'Ed25519' }, k, ub64(t.enc_sig), TE.encode(encNachricht(siteId, t.key_version, t.enc_pub)));
        });
      }).then(function (ok) { return ok === true; }, function () { return false; });
    } catch (e) {
      return Promise.resolve(false);
    }
  }

  g.FMVault = { b64u: b64u, ub64: ub64, encNachricht: encNachricht, ableiten: ableiten, neuerTresor: neuerTresor,
                entsperren: entsperren, oeffnen: oeffnen, versiegeln: versiegeln, erneuern: erneuern, pruefen: pruefen };
})(typeof globalThis !== 'undefined' ? globalThis : this);
