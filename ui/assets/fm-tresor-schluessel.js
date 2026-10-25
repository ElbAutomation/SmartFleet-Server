// Popup "Masterpasswort" fuer verschluesselte Projektdateien
// (FM\Ui\TresorSchluessel, Spec 2026-10-20 4.3): Tresor entsperren, Siegel
// des Dateischluessels oeffnen, nur den Schluessel k an den Server geben.
// Der Schluesselbund lebt nur innerhalb eines Vorgangs, das Masterpasswort
// verlaesst den Browser nicht. Buttons mit data-tresordl-url laden direkt
// herunter; andere Ablaeufe (Auschecken) rufen FMTresorDownload.anfordern().
(function (g) {
  'use strict';

  var ID = 'fm-tresor-schluessel-modal';
  var auftrag = null;

  function modal() { return document.getElementById(ID); }
  function L(m, k) { return m.getAttribute('data-l-' + k.replace(/_/g, '-')) || ''; }
  function fehler(code, status) { var e = new Error(code); e.code = code; e.status = status || 0; return e; }

  function dateinameAusHeader(header, rueckfall) {
    if (!header) { return rueckfall; }
    var stern = header.match(/filename\*=UTF-8''([^;]+)/i);
    if (stern) {
      try { return decodeURIComponent(stern[1]); } catch (e) { /* unten weiter */ }
    }
    var einfach = header.match(/filename="([^"]+)"/i);
    return einfach ? einfach[1] : rueckfall;
  }

  function blobHerunterladen(blob, name) {
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url;
    a.download = name;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
  }

  // POST mit den Feldern; die Antwort wird zum Download. Ein Fehler traegt
  // den HTTP-Status (409 = Schluessel passt nicht).
  function herunterladen(url, felder) {
    var body = new URLSearchParams();
    Object.keys(felder).forEach(function (k) { body.set(k, felder[k]); });
    return fetch(url, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) {
      if (!r.ok) { throw fehler('http', r.status); }
      var name = dateinameAusHeader(r.headers.get('Content-Disposition'), 'download');
      return r.blob().then(function (b) { blobHerunterladen(b, name); });
    });
  }

  function beschaeftigt(m, an) {
    m.querySelector('#fm-tresordl-pw').disabled = an;
    m.querySelector('[data-tresordl-los]').disabled = an;
    m.querySelector('[data-tresordl-laeuft]').hidden = !an;
    if (!an && g.FMPopup) { g.FMPopup.auswerten(m.querySelector('.fm-modal-karte')); }
  }

  /*
   * o: site, siegel, titel, knopf, ort, geraet, csrf (sonst der des Popups),
   * aktion(k) -> Promise. Schlaegt die Aktion mit Status 409 fehl, passt der
   * Schluessel nicht zur Datei.
   */
  function anfordern(o) {
    var m = modal();
    if (!m) { return; }
    auftrag = o;
    m.querySelector('[data-tresordl-titel]').textContent = o.titel || '';
    m.querySelector('[data-tresordl-los]').textContent = o.knopf || '';
    var u = m.querySelector('[data-tresordl-untertitel]');
    u.textContent = '';
    if (o.ort) {
      var s = document.createElement('strong');
      s.textContent = o.ort;
      u.appendChild(s);
    }
    if (o.geraet) { u.appendChild(document.createTextNode((o.ort ? ' · ' : '') + o.geraet)); }
    u.hidden = !o.ort && !o.geraet;
    var pw = m.querySelector('#fm-tresordl-pw');
    pw.value = '';
    pw.type = 'password';
    if (g.FMPopup) { g.FMPopup.meldung(m.querySelector('[data-pop-meldung]'), ''); }
    beschaeftigt(m, false);
    m.hidden = false;
    setTimeout(function () { pw.focus(); }, 0);
  }

  function los() {
    var m = modal(), a = auftrag;
    if (!m || !a) { return; }
    var pw = m.querySelector('#fm-tresordl-pw'), wert = pw.value;
    if (!wert) { return; }
    var meldung = m.querySelector('[data-pop-meldung]');
    if (g.FMPopup) { g.FMPopup.meldung(meldung, ''); }
    beschaeftigt(m, true);
    fetch('vault.php', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': m.getAttribute('data-csrf') || '' },
      body: JSON.stringify({ site: a.site, aktion: 'lesen', daten: {} })
    }).then(function (r) { return r.json(); }).then(function (r) {
      if (!r || !r.ok || !r.data || !r.data.tresor) { throw fehler('kein_tresor'); }
      return g.FMVault.entsperren(wert, r.data.tresor).then(null, function () { throw fehler('falsch'); });
    }).then(function (ring) {
      return g.FMVault.oeffnen(ring, a.siegel).then(null, function () { throw fehler('passt_nicht'); });
    }).then(function (k) {
      return a.aktion(k).then(null, function (e) {
        throw fehler(e && e.status === 409 ? 'passt_nicht' : 'fehler');
      });
    }).then(function () {
      auftrag = null;
      pw.value = '';
      beschaeftigt(m, false);
      m.hidden = true;
    }, function (e) {
      beschaeftigt(m, false);
      var text = L(m, e && e.code ? e.code : 'fehler') || L(m, 'fehler');
      if (g.FMPopup) { g.FMPopup.meldung(meldung, text); }
      pw.focus();
    });
  }

  document.addEventListener('click', function (ev) {
    var k = ev.target.closest ? ev.target.closest('[data-tresordl-los]') : null;
    if (k && !k.disabled && k.closest('#' + ID)) { los(); return; }
    k = ev.target.closest ? ev.target.closest('[data-tresordl-url]') : null;
    if (!k || k.disabled) { return; }
    ev.preventDefault();
    var felder = {};
    try { felder = JSON.parse(k.getAttribute('data-tresordl-felder') || '{}'); } catch (e) { felder = {}; }
    var url = k.getAttribute('data-tresordl-url');
    anfordern(angaben(k, function (schluessel) {
      var m = modal();
      felder.k = schluessel;
      felder.csrf = m ? (m.getAttribute('data-csrf') || '') : '';
      return herunterladen(url, felder);
    }));
  });

  /** Die Angaben eines Buttons (FM\Ui\TresorSchluessel::siegelAttr) plus Aktion. */
  function angaben(k, aktion) {
    return {
      site: k.getAttribute('data-tresordl-site') || '',
      siegel: k.getAttribute('data-tresordl-siegel') || '',
      titel: k.getAttribute('data-tresordl-titel') || '',
      knopf: k.getAttribute('data-tresordl-knopf') || '',
      ort: k.getAttribute('data-tresordl-ort') || '',
      geraet: k.getAttribute('data-tresordl-geraet') || '',
      aktion: aktion
    };
  }

  // Schliessen ohne Download: das Passwort nicht im Feld stehen lassen.
  new MutationObserver(function () {
    var m = modal();
    if (m && m.hidden) {
      var pw = m.querySelector('#fm-tresordl-pw');
      if (pw && pw.value !== '') { pw.value = ''; }
      auftrag = null;
    }
  }).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['hidden'] });

  g.FMTresorDownload = { anfordern: anfordern, angaben: angaben, herunterladen: herunterladen };
})(typeof window !== 'undefined' ? window : this);
