// Tresor einrichten (Reiter "Standort Management", nur Inhaber).
//
// Das Masterpasswort verlaesst den Browser nie: hier entstehen nur die
// abgeleiteten und umhuellten Werte (FMVault.neuerTresor), die per
// vault.php abgelegt werden. Die Passwortfelder haben bewusst kein
// name-Attribut; das Passwort steht nie in URL, Storage oder Log.
//
// Die reine Logik (Vorschlag, Staerke, Ablauf) haengt an keinem DOM und ist
// in tests/js/vault-staerke.test.mjs geprueft.
(function (global) {
  'use strict';

  var SCHWELLE_BIT = 45;          // wie FM::TunnelPw (Spec 4.3)
  var LOG2_10 = Math.log(10) / Math.log(2);
  var KDF_RUNDEN = 600000;
  var WOERTER = 5;

  // Gleichverteilter Index 0..n-1 ohne Modulo-Verzerrung: Werte ab dem
  // groessten Vielfachen von n unterhalb 2^32 werden verworfen.
  function zufallsindex(n, krypto) {
    var c = krypto || global.crypto;
    var grenze = Math.floor(4294967296 / n) * n;
    var puffer = new Uint32Array(1);
    for (;;) {
      c.getRandomValues(puffer);
      if (puffer[0] < grenze) { return puffer[0] % n; }
    }
  }

  function vorschlag(liste, krypto) {
    var wl = liste || global.FMVaultWortliste;
    if (!wl || !wl.length) { throw new Error('wortliste'); }
    var w = [];
    for (var i = 0; i < WOERTER; i++) { w.push(wl[zufallsindex(wl.length, krypto)]); }
    return w.join('-');
  }

  // Fehlt das Paket oder liefert es Unbrauchbares, gilt das Passwort als
  // abgelehnt, nicht als angenommen (Fail-closed).
  function staerke(pw, zx) {
    var z = zx !== undefined ? zx : global.FMZxcvbn;
    if (!z || typeof z.bewerten !== 'function') { return { ok: false, grund: 'fehlt', bits: 0 }; }
    var r;
    try { r = z.bewerten(String(pw)); } catch (e) { return { ok: false, grund: 'fehlt', bits: 0 }; }
    if (!r || typeof r.guessesLog10 !== 'number' || !isFinite(r.guessesLog10)) {
      return { ok: false, grund: 'fehlt', bits: 0 };
    }
    var bits = r.guessesLog10 * LOG2_10;
    return { ok: bits >= SCHWELLE_BIT, grund: bits >= SCHWELLE_BIT ? '' : 'schwach', bits: bits };
  }

  // Reihenfolge wie beim Passwort-Aendern: erst Uebereinstimmung, dann Staerke.
  function pruefen(pw, pw2, zx) {
    if (!pw) { return { ok: false, code: 'leer' }; }
    if (pw !== pw2) { return { ok: false, code: 'ungleich' }; }
    var s = staerke(pw, zx);
    if (!s.ok) { return { ok: false, code: s.grund === 'fehlt' ? 'pruefung_fehlt' : 'schwach', bits: s.bits }; }
    return { ok: true, code: '', bits: s.bits };
  }

  // Tresor im Browser erzeugen und ablegen. abh: { vault, fetch } (Tests).
  function einrichten(siteId, pw, csrf, abh) {
    var a = abh || {};
    var V = a.vault || global.FMVault;
    var f = a.fetch || global.fetch.bind(global);
    // Im Promise-Rumpf, damit auch ein synchroner Wurf (z. B. FMVault nicht
    // geladen) zur Fehlermeldung fuehrt und den Knopf wieder freigibt.
    return Promise.resolve().then(function () {
      return V.neuerTresor(siteId, pw, KDF_RUNDEN);
    }).then(function (tresor) {
      return f('vault.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ site: siteId, aktion: 'einrichten', daten: tresor })
      });
    }).then(function (r) { return r.json(); }).then(function (j) {
      return j && j.ok ? { ok: true, code: '' } : { ok: false, code: (j && j.code) || 'fehler' };
    }).catch(function () { return { ok: false, code: 'fehler' }; });
  }

  // Statussymbole (rotes Kreuz / gruener Haken / grau) neben beiden Feldern und
  // der Knopf "Zufallspasswort generieren": traegt das Passwort in beide Felder
  // ein und zeigt es unmaskiert an. Reines Feedback - entschieden wird beim Senden.
  function pwAnzeige(feld, feld2, knopf, abh) {
    var st = (abh && abh.staerke) || staerke;
    var vs = (abh && abh.vorschlag) || vorschlag;
    function setze(f, z) {
      var i = f.parentNode && f.parentNode.querySelector ? f.parentNode.querySelector('.fm-status-icon') : null;
      if (i) { i.setAttribute('data-status', z); }
    }
    function aktualisieren() {
      if (feld.value === '') { setze(feld, 'leer'); setze(feld2, 'leer'); return; }
      setze(feld, st(feld.value).ok ? 'gueltig' : 'ungueltig');
      setze(feld2, (feld2.value !== '' && feld2.value === feld.value) ? 'gueltig' : 'ungueltig');
    }
    function maskieren() { feld.type = 'password'; feld2.type = 'password'; }
    // Kopieren-Knopf: kopiert den Feldinhalt; wie im Reiter "Zugangsdaten" wird
    // die Zwischenablage nach 30 Sekunden geleert. Rueckmeldung nur ueber Farbe
    // (fm-btn-icon-ok), wie bei den anderen Kopieren-Knoepfen.
    var zw = (abh && abh.zwischenablage) || (global.navigator && global.navigator.clipboard) || null;
    var kk = (abh && abh.kopierKnopf) || null;
    var zwTimer = null;
    if (kk) {
      kk.addEventListener('click', function () {
        var text = feld.value;
        if (!text || !zw || !zw.writeText) { return; }
        zw.writeText(text).then(function () {
          if (kk.classList) {
            kk.classList.add('fm-btn-icon-ok');
            setTimeout(function () { kk.classList.remove('fm-btn-icon-ok'); }, 500);
          }
          clearTimeout(zwTimer);
          zwTimer = setTimeout(function () { zw.writeText('').catch(function () {}); }, 30000);
          if (zwTimer && zwTimer.unref) { zwTimer.unref(); }
        }, function () {});
      });
    }
    feld.addEventListener('input', aktualisieren);
    feld2.addEventListener('input', aktualisieren);
    if (knopf) {
      knopf.addEventListener('click', function () {
        var v = vs();
        feld.value = v; feld2.value = v;
        feld.type = 'text'; feld2.type = 'text';
        aktualisieren();
      });
    }
    aktualisieren();
    return {
      aktualisieren: aktualisieren,
      zuruecksetzen: function () { feld.value = ''; feld2.value = ''; maskieren(); aktualisieren(); }
    };
  }

  // Gibt der Karte beim Oeffnen ihre natuerliche Hoehe plus Reserve fuer eine
  // Meldung als Mindesthoehe (--fm-vault-reserve, siehe fm.css). Aufrufen, wenn
  // das Popup sichtbar und die Meldung leer ist.
  function meldungsplatz(karte) {
    var g = global;
    if (!karte || !g.getComputedStyle) { return; }
    karte.style.minHeight = '';
    var cs = g.getComputedStyle(karte);
    var reserve = parseFloat(cs.getPropertyValue('--fm-vault-reserve')) || 0;
    var h = karte.getBoundingClientRect().height;
    if (cs.boxSizing === 'content-box') {
      h -= parseFloat(cs.paddingTop) + parseFloat(cs.paddingBottom) + parseFloat(cs.borderTopWidth) + parseFloat(cs.borderBottomWidth);
    }
    karte.style.minHeight = Math.ceil(h + reserve) + 'px';
  }

  var api = {
    SCHWELLE_BIT: SCHWELLE_BIT, KDF_RUNDEN: KDF_RUNDEN,
    vorschlag: vorschlag, staerke: staerke, pruefen: pruefen, einrichten: einrichten, zufallsindex: zufallsindex, pwAnzeige: pwAnzeige, meldungsplatz: meldungsplatz
  };
  global.FMVaultEinrichten = api;
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; }

  // ------------------------------------------------------------- Oberflaeche
  var doc = global.document;
  if (!doc || !doc.getElementById) { return; }
  var modal = doc.getElementById('fm-vault-einrichten');
  if (!modal) { return; }

  var csrf = modal.getAttribute('data-csrf') || '';
  var feld = modal.querySelector('[data-vault-pw]');
  var feld2 = modal.querySelector('[data-vault-pw2]');
  var status = modal.querySelector('[data-vault-status]');
  var namensZeile = modal.querySelector('[data-vault-standort-name]');
  var formular = modal.querySelector('form');
  var knopfSenden = modal.querySelector('[data-vault-senden]');
  var siteId = '', erledigt = false;
  var anzeige = pwAnzeige(feld, feld2, modal.querySelector('[data-vault-vorschlag]'), { kopierKnopf: modal.querySelector('[data-vault-kopieren]') });

  function L(name) { return modal.getAttribute('data-l-' + name) || name; }
  function meldung(text, fehler) {
    status.textContent = text || '';
    status.className = 'fm-banner ' + (fehler ? 'fm-banner-danger' : 'fm-banner-info');
    if (text) { status.removeAttribute('hidden'); } else { status.setAttribute('hidden', 'hidden'); }
  }
  function leeren() { anzeige.zuruecksetzen(); }
  function schliessen() {
    modal.setAttribute('hidden', 'hidden');
    leeren();
    if (erledigt) { global.location.reload(); }
  }

  Array.prototype.forEach.call(doc.querySelectorAll('[data-vault-einrichten]'), function (k) {
    k.addEventListener('click', function () {
      siteId = k.getAttribute('data-standort-id') || '';
      namensZeile.textContent = k.getAttribute('data-standort-name') || '';
      leeren(); meldung('', false);
      modal.removeAttribute('hidden');
      meldungsplatz(modal.querySelector('.fm-modal-karte'));
      feld.focus();
    });
  });
  Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (k) {
    k.addEventListener('click', schliessen);
  });
  modal.addEventListener('click', function (ev) { if (ev.target === modal) { schliessen(); } });

  formular.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (erledigt) { return; }
    var p = pruefen(feld.value, feld2.value);
    if (!p.ok) { meldung(L('pw-' + p.code.replace('_', '-')), true); return; }
    var pw = feld.value;
    knopfSenden.disabled = true;
    meldung(L('arbeitet'), false);
    einrichten(siteId, pw, csrf).then(function (r) {
      knopfSenden.disabled = false;
      if (r.ok) {
        // Erfolg: Popup schliesst von selbst (schliessen() laedt die Seite neu, das Schloss ist danach geschlossen und gruen).
        erledigt = true;
        schliessen();
      } else {
        meldung(L('fehlgeschlagen'), true);
      }
    });
  });
})(typeof window !== 'undefined' ? window : globalThis);
