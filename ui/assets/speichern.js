/*
 * Rueckmeldung am Speichern-Button (Nutzerwunsch 2026-12-16, Variante A):
 * Die Meldung oben auf der Seite liegt oft ausser Sicht. Der Button zeigt
 * deshalb selbst, was passiert, und neben ihm steht das Ergebnis.
 *
 *   Klick        -> "Speichert ..." mit drehendem Kreis, gegen Doppelklick gesperrt
 *   gespeichert  -> 3 s "Gespeichert" mit Haken; daneben gruen der Satz der Meldung
 *   Fehler       -> sofort wieder bereit; daneben rot der Satz der Meldung
 *
 * Der Satz neben dem Button bleibt, bis im selben Formular etwas geaendert
 * wird - auch ueber das automatische Neuladen von <main> hinweg. In einem
 * Popup steht die Meldung schon sichtbar oben, dort nur der Button.
 *
 * Wege:
 *   Formular mit <button data-speichern>: von selbst. Vor dem Absenden wird
 *   der Button gemerkt (Stelle + Aktion, auch in sessionStorage fuer einen
 *   echten Seitenwechsel), nach dem Neuaufbau (Seite geladen, <main> oder
 *   Popup per fetch getauscht: fm.js ruft nachLaden()) traegt die Meldung
 *   in #fm-meldung-oben bzw. im Popup das Ergebnis.
 *   Speichern per Skript: FMSpeichern.laeuft(knopf), dann .ok(knopf, text)
 *   oder .fehler(knopf, text).
 *
 * Texte und Symbole kommen aus <template id="fm-speichern"> (Layout::head()).
 */
(function (global) {
  'use strict';

  var DAUER_OK = 3000;
  var MAX_ALTER = 60000;
  var NOTBREMSE = 30000;
  var SCHLUESSEL = 'fm-speichern-ziel';

  /** Art des Ergebnisses aus den Klassen einer Meldung: ok, fehler, hinweis oder null. */
  function ergebnisArt(klassen) {
    var k = ' ' + String(klassen || '') + ' ';
    if (k.indexOf(' fm-banner-danger ') !== -1) { return 'fehler'; }
    if (k.indexOf(' fm-banner-warn ') !== -1) { return 'hinweis'; }
    if (k.indexOf(' fm-banner-info ') !== -1 || k.indexOf(' fm-banner-ok ') !== -1) { return 'ok'; }
    return null;
  }

  /**
   * Stelle des gemerkten Buttons in liste ([{aktion}] in Dokumentreihenfolge):
   * dieselbe Stelle mit derselben Aktion, sonst die einzige mit dieser Aktion,
   * sonst -1.
   */
  function zielIndex(liste, ziel) {
    if (!ziel) { return -1; }
    var i = ziel.index;
    if (i >= 0 && i < liste.length && liste[i].aktion === ziel.aktion) { return i; }
    var treffer = -1;
    for (var j = 0; j < liste.length; j++) {
      if (liste[j].aktion === ziel.aktion) {
        if (treffer !== -1) { return -1; }
        treffer = j;
      }
    }
    return treffer;
  }

  /** Gilt ein gemerktes Ziel noch (dieselbe Seite, hoechstens eine Minute alt)? */
  function zielFrisch(ziel, pfad, jetzt) {
    return !!ziel && ziel.pfad === pfad && jetzt - ziel.zeit >= 0 && jetzt - ziel.zeit < MAX_ALTER;
  }

  var api = { ergebnisArt: ergebnisArt, zielIndex: zielIndex, zielFrisch: zielFrisch };
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
  if (typeof document === 'undefined') { return; }

  var offen = null;   // gemerkter Button, Antwort steht aus
  var aktiv = null;   // Ergebnis neben einem Button, bis zur naechsten Aenderung

  function vorlage() { return document.getElementById('fm-speichern'); }
  function text(name, ersatz) {
    var t = vorlage();
    return (t && t.getAttribute('data-' + name)) || ersatz;
  }
  function symbol(name) {
    var t = vorlage();
    var s = t && t.content ? t.content.querySelector('[data-symbol="' + name + '"]') : null;
    return s ? s.innerHTML : '';
  }
  function imPopup(knopf) { return !!(knopf.closest && knopf.closest('.fm-modal-overlay')); }

  function aktionVon(knopf) {
    var f = knopf.form;
    var feld = f && f.elements ? f.elements.namedItem('aktion') : null;
    if (feld && feld.tagName === 'INPUT') { return String(feld.value); }
    return knopf.name === 'aktion' ? String(knopf.value) : '';
  }
  function alleKnoepfe() { return Array.prototype.slice.call(document.querySelectorAll('[data-speichern]')); }

  function inhaltSetzen(knopf, sym, wort) {
    knopf.innerHTML = '';
    var s = document.createElement('span');
    s.className = 'fm-speichern-symbol';
    s.setAttribute('aria-hidden', 'true');
    s.innerHTML = sym;
    var w = document.createElement('span');
    w.textContent = wort;
    knopf.appendChild(s);
    knopf.appendChild(w);
  }

  function uhrStoppen(knopf) {
    if (knopf._fmSpeichernUhr) { clearTimeout(knopf._fmSpeichernUhr); knopf._fmSpeichernUhr = null; }
  }

  /** Button in den Grundzustand, so wie er gerendert wurde. */
  function zuruecksetzen(knopf) {
    if (!knopf) { return; }
    uhrStoppen(knopf);
    if (knopf._fmSpeichernInhalt !== undefined) {
      knopf.innerHTML = knopf._fmSpeichernInhalt;
      delete knopf._fmSpeichernInhalt;
    }
    knopf.classList.remove('fm-btn-laeuft', 'fm-btn-gespeichert');
    knopf.removeAttribute('aria-busy');
    knopf.style.minWidth = '';
  }

  function laeuft(knopf) {
    if (!knopf || knopf.classList.contains('fm-btn-laeuft')) { return; }
    zuruecksetzen(knopf);
    ergebnisWeg(knopf);
    knopf._fmSpeichernInhalt = knopf.innerHTML;
    knopf.style.minWidth = knopf.offsetWidth + 'px';
    knopf.classList.add('fm-btn-laeuft');
    knopf.setAttribute('aria-busy', 'true');
    inhaltSetzen(knopf, symbol('laeuft'), text('laeuft', 'Speichert …'));
    // Kommt keine Antwort (Skript bricht ab), wird der Button wieder frei.
    knopf._fmSpeichernUhr = setTimeout(function () { zuruecksetzen(knopf); }, NOTBREMSE);
  }

  function ok(knopf, satz) {
    if (!knopf) { return; }
    zuruecksetzen(knopf);
    knopf._fmSpeichernInhalt = knopf.innerHTML;
    knopf.style.minWidth = knopf.offsetWidth + 'px';
    knopf.classList.add('fm-btn-gespeichert');
    inhaltSetzen(knopf, symbol('ok'), text('ok', 'Gespeichert'));
    knopf._fmSpeichernUhr = setTimeout(function () { zuruecksetzen(knopf); }, DAUER_OK);
    ergebnisSetzen(knopf, 'ok', satz);
  }

  function fehler(knopf, satz) {
    if (!knopf) { return; }
    zuruecksetzen(knopf);
    ergebnisSetzen(knopf, 'fehler', satz);
  }

  function hinweis(knopf, satz) {
    if (!knopf) { return; }
    zuruecksetzen(knopf);
    ergebnisSetzen(knopf, 'hinweis', satz);
  }

  // ---- Satz neben dem Button ----------------------------------------------

  function ergebnisWeg(knopf) {
    var n = knopf && knopf.nextElementSibling;
    if (n && n.classList.contains('fm-speichern-ergebnis')) { n.parentNode.removeChild(n); }
  }

  function ergebnisSetzen(knopf, art, satz) {
    ergebnisWeg(knopf);
    if (!satz || imPopup(knopf)) { return; }
    var el = document.createElement('span');
    el.className = 'fm-speichern-ergebnis fm-speichern-ergebnis-' + art;
    el.setAttribute('role', 'status');
    var sym = art === 'ok' ? symbol('ok') : (art === 'fehler' ? symbol('fehler') : '');
    if (sym) {
      var s = document.createElement('span');
      s.className = 'fm-speichern-symbol';
      s.setAttribute('aria-hidden', 'true');
      s.innerHTML = sym;
      el.appendChild(s);
    }
    var w = document.createElement('span');
    w.textContent = satz;
    el.appendChild(w);
    knopf.insertAdjacentElement('afterend', el);
    var liste = alleKnoepfe();
    var i = liste.indexOf(knopf);
    aktiv = i === -1 ? { knopf: knopf } : { index: i, aktion: aktionVon(knopf), art: art, satz: satz };
  }

  // Eine Aenderung im Formular macht den Satz ungueltig.
  function beiAenderung(ev) {
    var f = ev.target && ev.target.form;
    if (!f) { return; }
    Array.prototype.forEach.call(document.querySelectorAll('.fm-speichern-ergebnis'), function (el) {
      var k = el.previousElementSibling;
      if (k && k.form === f) {
        el.parentNode.removeChild(el);
        aktiv = null;
      }
    });
  }

  // ---- Formulare mit data-speichern ---------------------------------------

  function merken(knopf) {
    var liste = alleKnoepfe();
    offen = { pfad: window.location.pathname, index: liste.indexOf(knopf), aktion: aktionVon(knopf), zeit: Date.now() };
    try { sessionStorage.setItem(SCHLUESSEL, JSON.stringify(offen)); } catch (e) { /* ohne Storage nur im Speicher */ }
  }

  function ausSpeicher() {
    var z = null;
    try {
      z = JSON.parse(sessionStorage.getItem(SCHLUESSEL) || 'null');
      sessionStorage.removeItem(SCHLUESSEL);
    } catch (e) { z = null; }
    return z;
  }

  function knopfZu(ziel) {
    var liste = alleKnoepfe();
    var i = zielIndex(liste.map(function (k) { return { aktion: aktionVon(k) }; }), ziel);
    return i === -1 ? null : liste[i];
  }

  function meldungFuer(knopf) {
    var o = knopf.closest('.fm-modal-overlay');
    if (o) {
      if (o.hidden) { return null; }
      var m = o.querySelector('.fm-pop-meldung');
      return m && !m.hidden ? m : null;
    }
    return document.querySelector('#fm-meldung-oben > .fm-banner');
  }

  function satzVon(m) {
    var s = m.querySelector('span');
    return ((s && !s.classList.contains('fm-speichern-symbol') ? s.textContent : m.textContent) || '').trim();
  }

  /**
   * Nach jedem Neuaufbau (Seite geladen, <main> oder Popup getauscht):
   * Ergebnis an den gemerkten Button, sonst einen stehenden Satz erneuern.
   */
  function nachLaden() {
    var ziel = offen;
    offen = null;
    var gespeichert = ausSpeicher();
    if (!ziel && zielFrisch(gespeichert, window.location.pathname, Date.now())) { ziel = gespeichert; }
    if (ziel) {
      var knopf = knopfZu(ziel);
      if (!knopf) { return; }
      var m = meldungFuer(knopf);
      var art = m ? ergebnisArt(m.className) : null;
      if (art === 'ok') { ok(knopf, satzVon(m)); }
      else if (art === 'fehler') { fehler(knopf, satzVon(m)); }
      else if (art === 'hinweis') { hinweis(knopf, satzVon(m)); }
      else { zuruecksetzen(knopf); }
      return;
    }
    // Automatisches Neuladen: der Satz neben dem Button bleibt stehen.
    if (aktiv && aktiv.index !== undefined) {
      var k = knopfZu(aktiv);
      var a = aktiv;
      var n = k ? k.nextElementSibling : null;
      if (k && !(n && n.classList.contains('fm-speichern-ergebnis'))) {
        ergebnisSetzen(k, a.art, a.satz);
      }
    }
  }

  // Zurueck aus dem Verlauf (bfcache): kein Button bleibt auf "Speichert ...".
  window.addEventListener('pageshow', function (ev) {
    if (!ev.persisted) { return; }
    Array.prototype.forEach.call(document.querySelectorAll('.fm-btn-laeuft'), zuruecksetzen);
  });

  document.addEventListener('submit', function (ev) {
    var knopf = ev.submitter;
    if (!knopf || !knopf.hasAttribute || !knopf.hasAttribute('data-speichern')) { return; }
    merken(knopf);
    laeuft(knopf);
  }, true);

  // Ein laufender Button nimmt keinen zweiten Klick an.
  document.addEventListener('click', function (ev) {
    var k = ev.target.closest ? ev.target.closest('.fm-btn-laeuft') : null;
    if (k) {
      ev.preventDefault();
      ev.stopImmediatePropagation();
    }
  }, true);

  document.addEventListener('input', beiAenderung, true);
  document.addEventListener('change', beiAenderung, true);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', nachLaden);
  } else {
    nachLaden();
  }

  global.FMSpeichern = {
    laeuft: laeuft, ok: ok, fehler: fehler, hinweis: hinweis,
    zuruecksetzen: zuruecksetzen, nachLaden: nachLaden
  };
})(typeof window !== 'undefined' ? window : this);
