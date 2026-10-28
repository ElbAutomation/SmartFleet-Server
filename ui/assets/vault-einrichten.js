(function (global) {
  'use strict';

  var SCHWELLE_BIT = 45;
  var LOG2_10 = Math.log(10) / Math.log(2);
  var KDF_RUNDEN = 600000;
  var WOERTER = 5;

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

  function staerkeStufe(bits, leer) {
    if (leer) { return { anteil: 0, stufe: 'leer' }; }
    var anteil = Math.min(100, Math.round(bits / 80 * 100));
    return { anteil: anteil, stufe: bits >= SCHWELLE_BIT ? 'stark' : (bits >= 30 ? 'mittel' : 'schwach') };
  }

  function pruefen(pw, pw2, zx) {
    if (!pw) { return { ok: false, code: 'leer' }; }
    if (pw !== pw2) { return { ok: false, code: 'ungleich' }; }
    var s = staerke(pw, zx);
    if (!s.ok) { return { ok: false, code: s.grund === 'fehlt' ? 'pruefung_fehlt' : 'schwach', bits: s.bits }; }
    return { ok: true, code: '', bits: s.bits };
  }

  function einrichten(siteId, pw, csrf, abh) {
    var a = abh || {};
    var V = a.vault || global.FMVault;
    var f = a.fetch || global.fetch.bind(global);

    var wh = '';
    return Promise.resolve().then(function () {
      if (typeof V.neuerTresorMitCode === 'function') {
        return V.neuerTresorMitCode(siteId, pw, KDF_RUNDEN).then(function (n) { wh = n.code; return n.tresor; });
      }
      return V.neuerTresor(siteId, pw, KDF_RUNDEN);
    }).then(function (tresor) {
      return f('vault.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ site: siteId, aktion: 'einrichten', daten: tresor })
      });
    }).then(function (r) { return r.json(); }).then(function (j) {
      if (!(j && j.ok)) { return { ok: false, code: (j && j.code) || 'fehler' }; }
      var e = { ok: true, code: '' };
      if (wh) { e.wh = wh; }
      return e;
    }).catch(function () { return { ok: false, code: 'fehler' }; });
  }

  function pwAnzeige(feld, feld2, knopf, abh) {
    var st = (abh && abh.staerke) || staerke;
    var vs = (abh && abh.vorschlag) || vorschlag;
    function setze(f, z) {
      var i = f.parentNode && f.parentNode.querySelector ? f.parentNode.querySelector('.fm-status-icon') : null;
      if (i) { i.setAttribute('data-status', z); }
    }

    var sa = (abh && abh.staerkeAnzeige) || null;
    var stx = (abh && abh.staerkeTexte) || {};
    function balken(bits, leer) {
      if (!sa) { return; }
      var s = staerkeStufe(bits, leer);
      var b = sa.querySelector('[data-vault-staerke-balken]');
      var t = sa.querySelector('[data-vault-staerke-text]');
      sa.setAttribute('data-stufe', s.stufe);
      if (b) { b.style.width = s.anteil + '%'; }
      if (t) { t.textContent = leer ? '' : String(s.stufe === 'stark' ? (stx.stark || '') : (stx.schwach || '')).replace('%d', String(Math.round(bits))); }
    }
    function aktualisieren() {
      if (feld.value === '') { setze(feld, 'leer'); setze(feld2, 'leer'); balken(0, true); return; }
      var ergebnis = st(feld.value);
      balken(ergebnis.bits || 0, false);
      setze(feld, ergebnis.ok ? 'gueltig' : 'ungueltig');
      setze(feld2, (feld2.value !== '' && feld2.value === feld.value) ? 'gueltig' : 'ungueltig');
    }
    function maskieren() { feld.type = 'password'; feld2.type = 'password'; }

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

        if (feld.dispatchEvent && typeof global.Event === 'function') {
          feld.dispatchEvent(new global.Event('input', { bubbles: true }));
        }
      });
    }
    aktualisieren();
    return {
      aktualisieren: aktualisieren,
      zuruecksetzen: function () { feld.value = ''; feld2.value = ''; maskieren(); aktualisieren(); }
    };
  }

  function meldungsplatz(karte) {
    var g = global;
    if (!karte || !g.getComputedStyle) { return; }
    karte.style.minHeight = '';

    if (karte.classList && karte.classList.contains('fm-pop')) { return; }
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
    vorschlag: vorschlag, staerke: staerke, staerkeStufe: staerkeStufe, pruefen: pruefen, einrichten: einrichten, zufallsindex: zufallsindex, pwAnzeige: pwAnzeige, meldungsplatz: meldungsplatz
  };
  global.FMVaultEinrichten = api;
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; }

  var doc = global.document;
  if (!doc || !doc.getElementById) { return; }
  var modal = doc.getElementById('fm-vault-einrichten');

  if (!modal || modal.getAttribute('data-fm-gebunden')) { return; }
  modal.setAttribute('data-fm-gebunden', '1');

  var csrf = modal.getAttribute('data-csrf') || '';
  var feld = modal.querySelector('[data-vault-pw]');
  var feld2 = modal.querySelector('[data-vault-pw2]');
  var status = modal.querySelector('[data-vault-status]');
  var namensZeile = modal.querySelector('[data-vault-standort-name]');
  var formular = modal.querySelector('form');
  var knopfSenden = modal.querySelector('[data-vault-senden]');
  var siteId = '', erledigt = false;
  var eingabe = modal.querySelector('[data-ve-eingabe]');
  var knopfFertig = modal.querySelector('[data-wh-fertig]');
  var codeBereich = modal.querySelector('[data-wh-schritt]');

  var codeSchritt = codeBereich && global.FMVaultWh ? global.FMVaultWh.schritt(codeBereich, { knopf: knopfFertig }) : null;
  var anzeige = pwAnzeige(feld, feld2, modal.querySelector('[data-vault-vorschlag]'), {
    kopierKnopf: modal.querySelector('[data-vault-kopieren]'),
    staerkeAnzeige: modal.querySelector('[data-vault-staerke]'),
    staerkeTexte: { stark: L('staerke-stark'), schwach: L('staerke-schwach') }
  });

  function L(name) { return modal.getAttribute('data-l-' + name) || name; }
  function meldung(text, fehler) {
    window.FMPopup.meldung(status, text, fehler ? 'danger' : 'info');
  }
  function schrittSetzen(code) {
    modal.setAttribute('data-schritt', code ? 'code' : 'eingabe');
    if (eingabe) { eingabe.hidden = !!code; }
    knopfSenden.hidden = !!code;
    if (knopfFertig) { knopfFertig.hidden = !code; }
    if (!codeSchritt) { return; }
    if (code) { codeSchritt.zeigen(code, namensZeile.textContent, L('wh-ok')); } else { codeSchritt.leeren(); }
  }
  function leeren() { anzeige.zuruecksetzen(); }
  function schliessen() {
    modal.setAttribute('hidden', 'hidden');
    leeren();
    schrittSetzen('');

    if (erledigt) { if (global.FMSeite) { global.FMSeite.aktualisieren(); } else { global.location.reload(); } }
  }

  Array.prototype.forEach.call(doc.querySelectorAll('[data-vault-einrichten]'), function (k) {
    k.addEventListener('click', function () {
      siteId = k.getAttribute('data-standort-id') || '';
      namensZeile.textContent = k.getAttribute('data-standort-name') || '';
      leeren(); meldung('', false); schrittSetzen('');
      modal.removeAttribute('hidden');
      meldungsplatz(modal.querySelector('.fm-modal-karte'));
      feld.focus();
    });
  });
  Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (k) {
    k.addEventListener('click', schliessen);
  });
  modal.addEventListener('click', function (ev) { if (ev.target === modal) { schliessen(); } });

  if (knopfFertig) {
    knopfFertig.addEventListener('click', function () {
      knopfFertig.disabled = true;
      global.fetch('vault.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ site: siteId, aktion: 'wh_bestaetigen', daten: {} })
      }).then(function (r) { return r.json(); }).then(function (j) {
        if (j && j.ok) { schliessen(); return; }
        knopfFertig.disabled = false;
        meldung(L('wh-fehler'), true);
      }, function () {
        knopfFertig.disabled = false;
        meldung(L('wh-fehler'), true);
      });
    });
  }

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

        erledigt = true;
        leeren();
        if (r.wh && codeSchritt) { meldung('', false); schrittSetzen(r.wh); } else { schliessen(); }
      } else {
        meldung(L('fehlgeschlagen'), true);
      }
    });
  });
})(typeof window !== 'undefined' ? window : globalThis);
