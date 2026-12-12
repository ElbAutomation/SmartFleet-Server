// Schritt "Wiederherstellungscode" der Tresor-Popups und das Notfallblatt
// (Spec 2026-10-21-backup-tresor, 6). Markup: settings_vault_code_schritt()
// und settings_vault_notfallblatt() in settings.php.
//
// Der Code lebt nur im Speicher dieses Schritts und auf dem gedruckten Blatt;
// er geht nie an den Server, steht nie in URL, Storage oder Log. Der QR-Code
// enthaelt nur den Code, keinen Link.
(function (global) {
  'use strict';
  var doc = global.document;

  function anzeige(code) {
    return global.FMVault && global.FMVault.codeAnzeige ? global.FMVault.codeAnzeige(code) : String(code);
  }

  function datumJetzt() {
    try {
      return new Date().toLocaleString(doc.documentElement.getAttribute('lang') || undefined, { dateStyle: 'medium', timeStyle: 'short' });
    } catch (e) {
      return new Date().toLocaleString();
    }
  }

  function qrSvg(text) {
    if (typeof global.qrcode !== 'function') { return ''; }
    try {
      var q = global.qrcode(0, 'M');
      q.addData(text);
      q.make();
      return q.createSvgTag({ cellSize: 4, margin: 0, scalable: true });
    } catch (e) {
      return '';
    }
  }

  // Druckt nur das Blatt: es haengt kurz am <body>, html.fm-druck-notfall
  // blendet im Druck alles andere aus (fm.css).
  function drucken(code, ort) {
    var vorlage = doc.getElementById('fm-notfallblatt-vorlage');
    if (!vorlage || !vorlage.content) { return; }
    var blatt = vorlage.content.firstElementChild.cloneNode(true);
    var meta = (vorlage.getAttribute('data-l-erstellt') || '%s').replace('%s', datumJetzt());
    var partner = vorlage.getAttribute('data-partner') || '';
    blatt.querySelector('[data-nb-ort]').textContent = ort || '';
    blatt.querySelector('[data-nb-meta]').textContent = meta + (partner ? ' · ' + partner : '');
    blatt.querySelector('[data-nb-code]').textContent = anzeige(code);
    blatt.querySelector('[data-nb-qr]').innerHTML = qrSvg(anzeige(code));
    doc.body.appendChild(blatt);
    doc.documentElement.classList.add('fm-druck-notfall');
    var weg = function () {
      doc.documentElement.classList.remove('fm-druck-notfall');
      if (blatt.parentNode) { blatt.parentNode.removeChild(blatt); }
      global.removeEventListener('afterprint', weg);
    };
    global.addEventListener('afterprint', weg);
    global.print();
  }

  /*
   * Schritt in einem Popup bedienen. bereich: [data-wh-schritt];
   * o: { knopf (Fussknopf, frei erst mit Haken), beiHaken(bool) }.
   * Liefert { zeigen(code, ort, okText), leeren(), hakenGesetzt() }.
   */
  function schritt(bereich, o) {
    var opt = o || {};
    var code = '', ort = '';
    var haken = bereich.querySelector('[data-wh-haken]');
    var pre = bereich.querySelector('[data-wh-code]');
    function knopfSetzen() {
      if (opt.knopf) { opt.knopf.disabled = !haken.checked || code === ''; }
      if (opt.beiHaken) { opt.beiHaken(haken.checked); }
    }
    haken.addEventListener('change', knopfSetzen);
    bereich.querySelector('[data-wh-drucken]').addEventListener('click', function () {
      if (code !== '') { drucken(code, ort); }
    });
    return {
      zeigen: function (c, o2, okText) {
        code = String(c || '');
        ort = String(o2 || '');
        pre.textContent = anzeige(code);
        bereich.querySelector('[data-wh-ok]').textContent = okText || '';
        haken.checked = false;
        bereich.hidden = false;
        knopfSetzen();
      },
      leeren: function () {
        code = '';
        pre.textContent = '';
        haken.checked = false;
        bereich.hidden = true;
      },
      hakenGesetzt: function () { return haken.checked && code !== ''; }
    };
  }

  global.FMVaultWh = { schritt: schritt, drucken: drucken, qrSvg: qrSvg };
})(typeof window !== 'undefined' ? window : globalThis);
