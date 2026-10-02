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
    return global.fetch('vault.php', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({ site: siteId, aktion: aktion, daten: daten || {} })
    }).then(function (r) { return r.json(); });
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
    meldung(L('arbeitet'), false);
    passwortErneuern(feldAlt.value, feld.value).then(function () {
      feldAlt.value = '';
      meldung(L('pw-geaendert'), false);
    }).catch(function (err) {
      meldung(fehlerText(err), true);
    }).then(function () { knopfSenden.disabled = false; });
  });

  // Passwoerter beim Client erneut anfordern (Auftrag vault_resend), nur Inhaber.
  var anfordern = modal.querySelector('[data-vault-anfordern]');
  anfordern.addEventListener('click', function () {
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
