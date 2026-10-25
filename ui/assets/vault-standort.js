// "Neuer Bereitstellungscode" mit Passwort Tresor (Spec 2026-10-21-backup-
// tresor, 8; Variante A des Artefakts "Backups im Tresor"): bei einem neuen
// Standortnamen folgen im selben Popup Masterpasswort und
// Wiederherstellungscode, erst dann entsteht der Code. Der Browser erzeugt
// die Standortkennung, den Tresor und den Code; der Server prueft die
// Kennung, legt den Tresor an und nimmt die Kennung in den Code mit.
//
// Masterpasswort und Wiederherstellungscode verlassen den Browser nie; die
// Felder tragen kein name-Attribut. Ein bekannter Name ist ein Ersatzcode und
// geht wie bisher direkt ab.
(function (global) {
  'use strict';
  var doc = global.document;
  var modal = doc && doc.getElementById ? doc.getElementById('fm-code-neu-modal') : null;
  if (!modal || !modal.hasAttribute('data-np-namen') || !global.FMVault || !global.FMVaultEinrichten || !global.FMVaultWh) { return; }
  if (modal.getAttribute('data-fm-gebunden')) { return; }
  modal.setAttribute('data-fm-gebunden', '1');

  var form = modal.querySelector('#fm-code-neu-form');
  var weg = modal.querySelector('#fm-code-weg');
  var name = form.querySelector('input[name="name"]');
  var schrittName = modal.querySelector('[data-np-schritt="name"]');
  var schrittPw = modal.querySelector('[data-np-schritt="pw"]');
  var knopf = modal.querySelector('[data-np-knopf]');
  var knopfFertig = modal.querySelector('[data-np-fertig]');
  var meldungFeld = modal.querySelector('#fm-code-neu-fehler');
  var tresorFeld = modal.querySelector('[data-np-tresor]');
  var siteFeld = modal.querySelector('[data-np-site]');
  var feld = modal.querySelector('[data-vault-pw]');
  var feld2 = modal.querySelector('[data-vault-pw2]');
  var namen = [];
  try { namen = JSON.parse(modal.getAttribute('data-np-namen') || '[]'); } catch (e) { namen = []; }
  function L(n) { return modal.getAttribute('data-l-' + n) || ''; }
  var anzeige = global.FMVaultEinrichten.pwAnzeige(feld, feld2, modal.querySelector('[data-vault-vorschlag]'), {
    kopierKnopf: modal.querySelector('[data-vault-kopieren]'),
    staerkeAnzeige: modal.querySelector('[data-vault-staerke]'),
    staerkeTexte: { stark: L('staerke-stark'), schwach: L('staerke-schwach') }
  });
  var codeSchritt = global.FMVaultWh.schritt(modal.querySelector('[data-wh-schritt]'), { knopf: knopfFertig });
  var zustand = 'name', tresor = null;

  function meldung(text, fehler) {
    if (global.FMPopup) { global.FMPopup.meldung(meldungFeld, text, fehler ? 'danger' : 'info'); }
  }
  function karte() { return modal.querySelector('.fm-modal-karte'); }
  function auswerten() { if (global.FMPopup) { global.FMPopup.auswerten(karte()); } }

  // Ein neuer Standort braucht den Tresor; ein bekannter Name ist ein Ersatzcode.
  function brauchtTresor() {
    var n = String(name.value || '').trim();
    return weg.value === 'standort' && n !== '' && namen.indexOf(n) < 0;
  }
  function knopfText() {
    if (zustand === 'name') { knopf.textContent = brauchtTresor() ? L('weiter') : L('erzeugen'); }
  }

  function setzen(z) {
    zustand = z;
    modal.setAttribute('data-schritt', z);
    schrittName.hidden = z !== 'name';
    schrittPw.hidden = z !== 'pw';
    knopf.hidden = z === 'code';
    knopfFertig.hidden = z !== 'code';
    if (z === 'pw') { knopf.textContent = L('weiter'); }
    knopfText();
    auswerten();
  }

  function zuruecksetzen() {
    tresor = null;
    tresorFeld.value = '';
    siteFeld.value = '';
    anzeige.zuruecksetzen();
    codeSchritt.leeren();
    setzen('name');
  }

  function neueKennung() {
    var b = global.crypto.getRandomValues(new Uint8Array(8)), s = '';
    for (var i = 0; i < b.length; i++) { s += (b[i] < 16 ? '0' : '') + b[i].toString(16); }
    return 'site:' + s;
  }

  form.addEventListener('input', knopfText);
  form.addEventListener('change', knopfText);

  form.addEventListener('submit', function (ev) {
    if (zustand === 'name') {
      if (!brauchtTresor()) { tresorFeld.value = ''; siteFeld.value = ''; return; }
      ev.preventDefault();
      meldung('', false);
      modal.querySelector('[data-np-name]').textContent = String(name.value).trim();
      setzen('pw');
      feld.focus();
      return;
    }
    if (zustand === 'pw') {
      ev.preventDefault();
      var p = global.FMVaultEinrichten.pruefen(feld.value, feld2.value);
      if (!p.ok) { meldung(L('pw-' + p.code.replace('_', '-')), true); return; }
      var site = neueKennung(), pw = feld.value;
      knopf.disabled = true;
      meldung(L('arbeitet'), false);
      Promise.resolve().then(function () {
        return global.FMVault.neuerTresorMitCode(site, pw, global.FMVaultEinrichten.KDF_RUNDEN);
      }).then(function (n) {
        tresor = n.tresor;
        siteFeld.value = site;
        anzeige.zuruecksetzen();
        meldung('', false);
        setzen('code');
        codeSchritt.zeigen(n.code, String(name.value).trim(), L('ok').replace('%s', String(name.value).trim()));
      }, function () {
        knopf.disabled = false;
        meldung(L('fehler'), true);
      });
      return;
    }
    // Schritt "Wiederherstellungscode": erst mit dem Haken; dann schickt
    // fm.js das Formular wie bisher ab, mit Tresor und Kennung.
    if (!codeSchritt.hakenGesetzt() || !tresor) { ev.preventDefault(); return; }
    var daten = {};
    Object.keys(tresor).forEach(function (k) { daten[k] = tresor[k]; });
    daten.wh_bestaetigt = true;
    tresorFeld.value = JSON.stringify(daten);
  });

  // Oeffnen beginnt beim Namen, Schliessen vergisst Tresor und Code.
  var offen = !modal.hasAttribute('hidden');
  new MutationObserver(function () {
    var jetzt = !modal.hasAttribute('hidden');
    if (jetzt !== offen) { offen = jetzt; zuruecksetzen(); }
  }).observe(modal, { attributes: true, attributeFilter: ['hidden'] });
  zuruecksetzen();
})(typeof window !== 'undefined' ? window : globalThis);
