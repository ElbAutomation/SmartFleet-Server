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
      // Der Wiederherstellungscode bleibt gueltig: derselbe Zufallsschluessel
      // wandert mit und huellt den erneuerten Bund ein (wh_ring).
      if (ring.wh) { neu.wh = ring.wh; }
      return Promise.all([signieren(ring.ident_priv, encNachricht(siteId, version, enc.pub)), umhuellen(x[1], neu), whRing(neu)]).then(function (y) {
        var r = { kdf_salt: salt, kdf_iter: alt.kdf_iter, ident_pub: alt.ident_pub, enc_pub: enc.pub, enc_sig: y[0],
                  key_version: version, ring_wrap: y[1], ring: neu };
        if (y[2]) { r.wh_ring = y[2]; }
        return r;
      });
    });
  }

  // ---------------------------------------------------- Wiederherstellungscode
  // Spec 2026-10-21-backup-tresor, 6: 25 Zeichen Crockford-Base32 (125 Bit).
  // Der Code leitet per PBKDF2 (wh_salt, kdf_iter) einen Schluessel ab, der
  // einen Zufallsschluessel W verpackt (wh_schluessel); W verpackt den
  // Schluesselbund ohne sich selbst (wh_ring). W steht auch im Bund (ring.wh),
  // so kann der Browser nach einem neuen Masterpasswort den Bund fuer den
  // Code neu einhuellen, ohne den Code zu kennen.
  var ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
  var CODE_LAENGE = 25;

  function codeErzeugen() {
    var b = zufall(16), bits = 0, wert = 0, out = '', i = 0;
    while (out.length < CODE_LAENGE) {
      if (bits < 5) { wert = (wert << 8) | b[i++]; bits += 8; }
      bits -= 5;
      out += ALPHABET.charAt((wert >> bits) & 31);
      wert &= (1 << bits) - 1;
    }
    return out;
  }

  // Grossschreibung, Trenner weg, O/I/L wie in Crockford gelesen. null, wenn
  // es kein Code sein kann.
  function codeNormalisieren(s) {
    var c = String(s || '').toUpperCase().replace(/[\s-]/g, '').replace(/O/g, '0').replace(/[IL]/g, '1');
    if (c.length !== CODE_LAENGE) { return null; }
    for (var i = 0; i < c.length; i++) { if (ALPHABET.indexOf(c.charAt(i)) < 0) { return null; } }
    return c;
  }

  function codeAnzeige(c) { return String(c).match(/.{1,5}/g).join('-'); }

  function ohneWh(ring) {
    var r = {};
    Object.keys(ring).forEach(function (k) { if (k !== 'wh') { r[k] = ring[k]; } });
    return r;
  }

  function rohSchluessel(b64, nutzung) {
    return subtle.importKey('raw', ub64(b64), { name: 'AES-GCM' }, false, nutzung);
  }

  // wh_ring zu einem Bund mit ring.wh, sonst null.
  function whRing(ring) {
    if (!ring || !ring.wh) { return Promise.resolve(null); }
    return rohSchluessel(ring.wh, ['encrypt']).then(function (w) { return umhuellen(w, ohneWh(ring)); });
  }

  // Neuer Code fuer einen geoeffneten Bund: liefert den Code, den Bund mit
  // dem neuen W und die drei Werte fuer den Server.
  function whErzeugen(ring, iter) {
    var code = codeErzeugen(), salt = b64u(zufall(16)), wRoh = zufall(32), iv = zufall(12);
    var neu = ohneWh(ring);
    neu.wh = b64u(wRoh);
    return ableiten(code, salt, iter).then(function (kek) {
      return Promise.all([subtle.encrypt({ name: 'AES-GCM', iv: iv }, kek, wRoh), whRing(neu)]);
    }).then(function (x) {
      return { code: code, ring: neu, wh: { wh_salt: salt, wh_schluessel: b64u(cat(iv, new Uint8Array(x[0]))), wh_ring: x[1] } };
    });
  }

  // Bund ueber den Code oeffnen (w: wh_salt, wh_schluessel, wh_ring,
  // kdf_iter). Wirft bei falschem Code.
  function whOeffnen(code, w) {
    var c = codeNormalisieren(code);
    if (c === null) { return Promise.reject(new Error('code')); }
    return ableiten(c, w.wh_salt, w.kdf_iter).then(function (kek) {
      var raw = ub64(w.wh_schluessel);
      return subtle.decrypt({ name: 'AES-GCM', iv: raw.slice(0, 12) }, kek, raw.slice(12));
    }).then(function (wRoh) {
      return subtle.importKey('raw', wRoh, { name: 'AES-GCM' }, false, ['decrypt']).then(function (k) {
        return entpacken(k, w.wh_ring);
      }).then(function (ring) { ring.wh = b64u(wRoh); return ring; });
    });
  }

  // Bund mit einem (neuen) Masterpasswort einhuellen, neues Salz.
  function umhuellenMitPasswort(ring, passwort, iter) {
    var salt = b64u(zufall(16));
    return ableiten(passwort, salt, iter).then(function (kek) { return umhuellen(kek, ring); }).then(function (w) {
      return { kdf_salt: salt, kdf_iter: iter, ring_wrap: w };
    });
  }

  // Neuer Tresor samt Wiederherstellungscode: tresor geht an den Server,
  // code bleibt im Browser.
  function neuerTresorMitCode(siteId, passwort, iter) {
    var salt = b64u(zufall(16));
    return Promise.all([paarErzeugen('Ed25519', ['sign', 'verify']), paarErzeugen('X25519', ['deriveBits']), ableiten(passwort, salt, iter)])
      .then(function (x) {
        var ident = x[0], enc = x[1], kek = x[2], ring = { ident_priv: ident.priv, keys: { '1': enc.priv } };
        return whErzeugen(ring, iter).then(function (w) {
          return Promise.all([signieren(ident.priv, encNachricht(siteId, 1, enc.pub)), umhuellen(kek, w.ring)]).then(function (y) {
            return { code: w.code, tresor: { kdf_salt: salt, kdf_iter: iter, ident_pub: ident.pub, enc_pub: enc.pub, enc_sig: y[0],
              key_version: 1, ring_wrap: y[1], wh_salt: w.wh.wh_salt, wh_schluessel: w.wh.wh_schluessel, wh_ring: w.wh.wh_ring } };
          });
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
                entsperren: entsperren, oeffnen: oeffnen, versiegeln: versiegeln, erneuern: erneuern, pruefen: pruefen,
                codeErzeugen: codeErzeugen, codeNormalisieren: codeNormalisieren, codeAnzeige: codeAnzeige,
                whErzeugen: whErzeugen, whOeffnen: whOeffnen, whRing: whRing, umhuellenMitPasswort: umhuellenMitPasswort,
                neuerTresorMitCode: neuerTresorMitCode };
})(typeof globalThis !== 'undefined' ? globalThis : this);
