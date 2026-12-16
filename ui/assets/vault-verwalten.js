// Tresor verwalten (Reiter "Standort Management", nur Inhaber): Masterpasswort
// neu setzen und Tresor loeschen. Beides gibt es nur hier, nicht mehr im
// Reiter "Zugangsdaten" des Standorts.
//
// Das Masterpasswort verlaesst den Browser nie: das bisherige entsperrt den
// Tresor lokal, das neue umhuellt den Schluesselbund lokal, der Server sieht
// nur Chiffrate. Schluesselbund und Klartexte leben nur waehrend eines
// Vorgangs im Speicher dieser Funktion.
(function (global) {
  'use strict';
  var doc = global.document;
  if (!doc || !doc.getElementById) { return; }
  var modal = doc.getElementById('fm-vault-verwalten');
  if (!modal) { return; }

  var csrf = modal.getAttribute('data-csrf') || '';
  var namensZeile = modal.querySelector('[data-vault-standort-name]');
  var loeschenModal = doc.getElementById('fm-vault-loeschen-modal');
  var zahlen = {};
  var formular = modal.querySelector('[data-vault-pw-form]');
  var feldAlt = modal.querySelector('[data-vault-alt]');
  var feld = modal.querySelector('[data-vault-pw]');
  var feld2 = modal.querySelector('[data-vault-pw2]');
  var status = modal.querySelector('[data-vault-status]');
  var knopfSenden = modal.querySelector('[data-vault-senden]');
  var siteId = '';
  function L(name) { return modal.getAttribute('data-l-' + name) || name; }
  var anzeige = global.FMVaultEinrichten.pwAnzeige(feld, feld2, modal.querySelector('[data-vault-vorschlag]'), {
    kopierKnopf: modal.querySelector('[data-vault-kopieren]'),
    staerkeAnzeige: modal.querySelector('[data-vault-staerke]'),
    staerkeTexte: { stark: L('staerke-stark'), schwach: L('staerke-schwach') }
  });

  // Reiter Wartung: Stand des Tresors aus den Angaben am Schloss-Knopf.
  // Die Zeit laeuft wie jede andere ueber data-utc-ts (fm.js).
  function standSetzen(k) {
    var e = modal.querySelector('[data-vv-wert="eintraege"]');
    var z = modal.querySelector('[data-vv-wert="zuletzt"]');
    if (e) { e.textContent = String(zahlen.eintraege || 0); }
    if (z) {
      var ts = parseInt(k.getAttribute('data-vault-zuletzt') || '0', 10);
      z.removeAttribute('data-utc-ts');
      z.textContent = '-';
      if (ts > 0) {
        z.setAttribute('data-utc-ts', String(ts));
        if (global.FMLokaleZeit) { global.FMLokaleZeit(); }
      }
    }
  }

  function meldung(text, fehler) {
    window.FMPopup.meldung(status, text, fehler ? 'danger' : 'info');
  }

  function leeren() {
    feldAlt.value = ''; anzeige.zuruecksetzen();
  }

  function schliessen() {
    modal.setAttribute('hidden', 'hidden');
    leeren();
  }

  function api(aktion, daten) {
    // Ohne auswertbare Antwort weiter als Ablehnung (fehlerText -> 'fehler').
    return global.FMApi.post('vault.php', { site: siteId, aktion: aktion, daten: daten || {} }, csrf).then(function (j) {
      if (j.ohneAntwort) { throw new Error('antwort'); }
      return j;
    });
  }

  function fehlerText(err) {
    var m = err && err.message;
    if (m === 'passwort') { return L('pw-falsch'); }
    if (m === 'manipuliert') { return L('manipuliert'); }
    return L('fehler');
  }

  // Bisheriges Passwort pruefen, alle Eintraege entschluesseln, neu
  // umhuellen und mit dem neuen Verschluesselungsschluessel versiegeln.
  function passwortErneuern(alt, neu) {
    var V = global.FMVault, tresor = null, eintraege = [], ring = null;
    return api('lesen').then(function (r) {
      if (!r.ok) { throw new Error(r.code || 'fehler'); }
      tresor = r.data.tresor; eintraege = r.data.eintraege;
      return V.entsperren(alt, tresor).then(function (rg) { return rg; }, function () { throw new Error('passwort'); });
    }).then(function (rg) {
      return V.pruefen(rg, tresor, siteId).then(function (ok) {
        if (!ok) { throw new Error('manipuliert'); }
        ring = rg;
        return Promise.all(eintraege.map(function (e) {
          return V.oeffnen(ring, e.cipher).then(function (t) {
            try { e.klar = JSON.parse(t); } catch (x) { e.klar = null; }
          }, function () { e.klar = null; });
        }));
      });
    }).then(function () {
      return V.erneuern(ring, neu, tresor, siteId);
    }).then(function (n) {
      var offen = eintraege.filter(function (e) { return e.klar !== null && typeof e.klar === 'object'; });
      return Promise.all(offen.map(function (e) {
        return V.versiegeln(n.enc_pub, JSON.stringify(e.klar)).then(function (c) {
          return { entry_key: e.entry_key, cipher: c, rev: e.rev };
        });
      })).then(function (liste) {
        return api('erneuern', { neu: { kdf_salt: n.kdf_salt, kdf_iter: n.kdf_iter, enc_pub: n.enc_pub,
          enc_sig: n.enc_sig, key_version: n.key_version, ring_wrap: n.ring_wrap }, eintraege: liste });
      });
    }).then(function (r) {
      if (!r.ok) { throw new Error(r.code || 'fehler'); }
    });
  }

  Array.prototype.forEach.call(doc.querySelectorAll('[data-vault-verwalten]'), function (k) {
    k.addEventListener('click', function () {
      siteId = k.getAttribute('data-standort-id') || '';
      namensZeile.textContent = k.getAttribute('data-standort-name') || '';
      try { zahlen = JSON.parse(k.getAttribute('data-pop-zahlen') || '{}'); } catch (e) { zahlen = {}; }
      standSetzen(k);
      var erster = modal.querySelector('[data-pop-reiter="vv:masterpasswort"]');
      if (erster && global.FMPopup) { global.FMPopup.reiterZeigen(erster); }
      leeren(); meldung('', false);
      modal.removeAttribute('hidden');
      global.FMVaultEinrichten.meldungsplatz(modal.querySelector('.fm-modal-karte'));
      feldAlt.focus();
    });
  });
  Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (k) {
    k.addEventListener('click', schliessen);
  });
  modal.addEventListener('click', function (ev) { if (ev.target === modal) { schliessen(); } });

  function loeschenSchliessen() { loeschenModal.setAttribute('hidden', 'hidden'); }
  Array.prototype.forEach.call(loeschenModal.querySelectorAll('[data-modal-schliessen]'), function (k) {
    k.addEventListener('click', loeschenSchliessen);
  });
  loeschenModal.addEventListener('click', function (ev) { if (ev.target === loeschenModal) { loeschenSchliessen(); } });

  formular.addEventListener('submit', function (ev) {
    ev.preventDefault();
    var E = global.FMVaultEinrichten;
    if (!feldAlt.value) { meldung(L('pw-leer'), true); return; }
    var p = E ? E.pruefen(feld.value, feld2.value) : { ok: false, code: 'pruefung_fehlt' };
    if (!p.ok) { meldung(L('pw-' + p.code.replace('_', '-')), true); return; }
    knopfSenden.disabled = true;
    if (global.FMSpeichern) { global.FMSpeichern.laeuft(knopfSenden); }
    meldung(L('arbeitet'), false);
    passwortErneuern(feldAlt.value, feld.value).then(function () {
      feldAlt.value = '';
      meldung(L('pw-geaendert'), false);
      if (global.FMSpeichern) { global.FMSpeichern.ok(knopfSenden); }
    }).catch(function (err) {
      meldung(fehlerText(err), true);
      if (global.FMSpeichern) { global.FMSpeichern.zuruecksetzen(knopfSenden); }
    }).then(function () { knopfSenden.disabled = false; });
  });

  // Passwoerter beim Client erneut anfordern (Auftrag vault_resend), nur Inhaber.
  var anfordern = modal.querySelector('[data-vault-anfordern]');
  if (anfordern) anfordern.addEventListener('click', function () {
    anfordern.disabled = true;
    meldung(L('arbeitet'), false);
    api('neu_anfordern').then(function (r) {
      if (!r.ok) { throw new Error(r.code || 'fehler'); }
      meldung(L('angefordert'), false);
    }).catch(function (err) {
      meldung(fehlerText(err), true);
    }).then(function () { anfordern.disabled = false; });
  });

  modal.querySelector('[data-vault-loeschen-frage]').addEventListener('click', function () {
    meldung('', false);
    if (global.FMPopup) { global.FMPopup.loeschabfrageFuellen(loeschenModal, { name: namensZeile.textContent, zahlen: zahlen }); }
    loeschenModal.removeAttribute('hidden');
  });
  // ---------------------------------------------------- Wiederherstellungscode
  // Spec 2026-10-21-backup-tresor, 6. Popup #fm-vault-wh in zwei Arten:
  // 'wiederherstellen' (Code + neues Masterpasswort, aus "Masterpasswort
  // vergessen?") und 'neu' (Masterpasswort, Reiter Wartung). Beide enden mit
  // einem neuen Code; der alte gilt danach nicht mehr. Code, Passwoerter und
  // Schluesselbund bleiben im Browser.
  var wm = doc.getElementById('fm-vault-wh');
  if (wm) {
    var wmStatus = wm.querySelector('[data-vw-status]');
    var wmEingabe = wm.querySelector('[data-vw-eingabe]');
    var wmForm = wm.querySelector('#fm-vw-form');
    var wmCode = wm.querySelector('[data-vw-code]');
    var wmAlt = wm.querySelector('[data-vw-alt]');
    var wmPw = wm.querySelector('[data-vault-pw]');
    var wmPw2 = wm.querySelector('[data-vault-pw2]');
    var wmSenden = wm.querySelector('[data-vw-senden]');
    var wmFertig = wm.querySelector('[data-wh-fertig]');
    var wmName = wm.querySelector('[data-vault-standort-name]');
    var wmModus = 'neu', wmErledigt = false;
    var WL = function (n) { return wm.getAttribute('data-l-' + n) || n; };
    var wmMeldung = function (text, fehler) { global.FMPopup.meldung(wmStatus, text, fehler ? 'danger' : 'info'); };
    var wmAnzeige = global.FMVaultEinrichten.pwAnzeige(wmPw, wmPw2, wm.querySelector('[data-vault-vorschlag]'), {
      kopierKnopf: wm.querySelector('[data-vault-kopieren]'),
      staerkeAnzeige: wm.querySelector('[data-vault-staerke]'),
      staerkeTexte: { stark: WL('staerke-stark'), schwach: WL('staerke-schwach') }
    });
    var wmSchritt = global.FMVaultWh.schritt(wm.querySelector('[data-wh-schritt]'), { knopf: wmFertig });

    var wmLeeren = function () {
      wmCode.value = ''; wmAlt.value = ''; wmAlt.type = 'password'; wmAnzeige.zuruecksetzen();
    };
    var wmSchrittSetzen = function (code) {
      wm.setAttribute('data-schritt', code ? 'code' : 'eingabe');
      wmEingabe.hidden = !!code;
      wmSenden.hidden = !!code;
      wmFertig.hidden = !code;
      if (code) { wmSchritt.zeigen(code, wmName.textContent, WL('ok-' + wmModus)); } else { wmSchritt.leeren(); }
    };
    var wmOeffnen = function (modus) {
      wmModus = modus;
      wmErledigt = false;
      wm.setAttribute('data-modus', modus);
      wm.querySelector('[data-vw-titel]').textContent = WL('titel-' + modus);
      wmSenden.textContent = WL('knopf-' + modus);
      Array.prototype.forEach.call(wm.querySelectorAll('[data-vw-nur]'), function (z) {
        z.hidden = z.getAttribute('data-vw-nur') !== modus;
      });
      wmName.textContent = namensZeile.textContent;
      wmLeeren(); wmMeldung('', false); wmSchrittSetzen('');
      wm.removeAttribute('hidden');
      if (global.FMPopup) { global.FMPopup.auswerten(wm.querySelector('.fm-modal-karte')); }
      (modus === 'neu' ? wmAlt : wmCode).focus();
    };
    var wmSchliessen = function () {
      wm.setAttribute('hidden', 'hidden');
      wmLeeren(); wmSchrittSetzen('');
      // Masterpasswort neu oder Warnung im Systemstatus weg: Seite ohne Neuaufbau holen.
      if (wmErledigt) { if (global.FMSeite) { global.FMSeite.aktualisieren(); } else { global.location.reload(); } }
    };
    var wmFehlerText = function (err) {
      var m = err && err.message;
      if (m === 'code') { return WL('falsch'); }
      if (m === 'passwort') { return WL('pw-falsch'); }
      if (m === 'manipuliert') { return WL('manipuliert'); }
      if (m === 'kein_code') { return WL('kein-code'); }
      return WL('fehler');
    };

    // Bund oeffnen (Code oder Masterpasswort), pruefen, neuen Code erzeugen,
    // neu umhuellen und ablegen. Liefert den neuen Code.
    var wmAusfuehren = function () {
      var V = global.FMVault, quelle = null;
      var oeffnen = wmModus === 'wiederherstellen'
        ? api('wh_lesen').then(function (r) {
            if (!r.ok) { throw new Error(r.code || 'fehler'); }
            quelle = r.data.wh;
            return V.whOeffnen(wmCode.value, quelle).then(null, function () { throw new Error('code'); });
          })
        : api('lesen').then(function (r) {
            if (!r.ok) { throw new Error(r.code || 'fehler'); }
            quelle = r.data.tresor;
            return V.entsperren(wmAlt.value, quelle).then(null, function () { throw new Error('passwort'); });
          });
      var pw = wmModus === 'wiederherstellen' ? wmPw.value : wmAlt.value;
      var neu = null;
      return oeffnen.then(function (ring) {
        return V.pruefen(ring, quelle, siteId).then(function (ok) {
          if (!ok) { throw new Error('manipuliert'); }
          return V.whErzeugen(ring, quelle.kdf_iter);
        });
      }).then(function (w) {
        neu = w;
        return V.umhuellenMitPasswort(w.ring, pw, quelle.kdf_iter);
      }).then(function (u) {
        return api('wh_setzen', { anlass: wmModus, key_version: quelle.key_version, kdf_salt: u.kdf_salt, kdf_iter: u.kdf_iter,
          ring_wrap: u.ring_wrap, wh_salt: neu.wh.wh_salt, wh_schluessel: neu.wh.wh_schluessel, wh_ring: neu.wh.wh_ring });
      }).then(function (r) {
        if (!r.ok) { throw new Error(r.code || 'fehler'); }
        return neu.code;
      });
    };

    wmForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (wmModus === 'wiederherstellen') {
        if (global.FMVault.codeNormalisieren(wmCode.value) === null) { wmMeldung(WL('falsch'), true); return; }
        var p = global.FMVaultEinrichten.pruefen(wmPw.value, wmPw2.value);
        if (!p.ok) { wmMeldung(WL('pw-' + p.code.replace('_', '-')), true); return; }
      } else if (!wmAlt.value) {
        wmMeldung(WL('pw-leer'), true); return;
      }
      wmSenden.disabled = true;
      wmMeldung(WL('arbeitet'), false);
      wmAusfuehren().then(function (code) {
        wmErledigt = true;
        wmLeeren();
        wmMeldung('', false);
        wmSchrittSetzen(code);
      }).catch(function (err) {
        wmMeldung(wmFehlerText(err), true);
      }).then(function () { wmSenden.disabled = false; if (global.FMPopup) { global.FMPopup.auswerten(wm.querySelector('.fm-modal-karte')); } });
    });
    wmFertig.addEventListener('click', function () {
      wmFertig.disabled = true;
      api('wh_bestaetigen').then(function (r) {
        if (!r.ok) { throw new Error(r.code || 'fehler'); }
        wmSchliessen();
      }).catch(function () {
        wmFertig.disabled = false;
        wmMeldung(WL('fehler'), true);
      });
    });
    Array.prototype.forEach.call(wm.querySelectorAll('[data-modal-schliessen]'), function (k) {
      k.addEventListener('click', wmSchliessen);
    });
    wm.addEventListener('click', function (ev) { if (ev.target === wm) { wmSchliessen(); } });

    var vergessen = modal.querySelector('[data-vault-vergessen]');
    if (vergessen) { vergessen.addEventListener('click', function (ev) {
        ev.preventDefault();
        // Ohne Code (Tresor von vor dem Wiederherstellungscode) erst gar kein Formular.
        api('status').then(function (r) {
          if (r.ok && r.data && r.data.wh === false) { meldung(WL('kein-code'), true); return; }
          schliessen(); wmOeffnen('wiederherstellen');
        }, function () { schliessen(); wmOeffnen('wiederherstellen'); });
      }); }
    var whNeu = modal.querySelector('[data-vault-wh-neu]');
    if (whNeu) { whNeu.addEventListener('click', function () { schliessen(); wmOeffnen('neu'); }); }
  }

  loeschenModal.querySelector('[data-vault-loeschen-ja]').addEventListener('click', function () {
    var ja = this;
    ja.disabled = true;
    api('entfernen').then(function (r) {
      if (!r.ok) { throw new Error(r.code || 'fehler'); }
      // Ohne Neuaufbau der Seite (fm.js); die Popups sind danach zu.
      loeschenModal.setAttribute('hidden', 'hidden');
      modal.setAttribute('hidden', 'hidden');
      if (global.FMSeite) { global.FMSeite.aktualisieren(); } else { global.location.reload(); }
    }).catch(function (err) {
      loeschenSchliessen();
      meldung(fehlerText(err), true);
      ja.disabled = false;
    });
  });
})(typeof window !== 'undefined' ? window : globalThis);
