// Browser-Oberflaeche des Standort-Tresors (Reiter "Passwort Tresor").
//
// Das Masterpasswort verlaesst den Browser nie: entsperrt wird lokal mit
// FMVault (vault-krypto.js), der Server sieht nur Chiffrate. Der
// Schluesselbund liegt ausschliesslich im Speicher dieses Tabs (kein
// localStorage/sessionStorage) und wird nach 5 Minuten ohne Bedienung
// verworfen (der Tresor sperrt sich dann von selbst, im neuen Tab wie in der WebUI). Passwoerter erscheinen nur per textContent im DOM.
(function () {
  'use strict';
  // Gesetzt von binden() - fm.js tauscht <main> samt Panel aus, siehe dort.
  var root = null, inhalt = null, site = '', csrf = '', istAdmin = false;
  var popupHinzu = null, popupLoeschen = null;
  var fenster = false;
  try { fenster = new URLSearchParams(window.location.search).get('fenster') === '1'; } catch (x) { fenster = false; }
  var suche = '';
  var bearbeitenKey = '';    // '' = neuer Eintrag, sonst der Schluessel des bearbeiteten manuellen Eintrags
  var LEERLAUF_MS = 5 * 60 * 1000, ZWISCHENABLAGE_MS = 30 * 1000;
  var PUNKTE = '••••••••';
  var ID_ZEICHEN = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

  var ring = null, tresor = null, eintraege = [], timer = null, clipTimer = null;
  var vorhanden = null;      // null = wird geladen
  var dialogKey = '';
  var meldung = '', meldungFehler = false, sichtbar = {};

  function L(name) { return root.getAttribute('data-l-' + name) || name; }

  function el(tag, klasse, text) {
    var e = document.createElement(tag);
    if (klasse) { e.className = klasse; }
    if (text !== undefined && text !== null) { e.textContent = text; }
    return e;
  }

  function icon(name) {
    var t = document.getElementById('fm-vault-icon-' + name);
    return t ? t.innerHTML : '';
  }

  function knopf(klasse, text, fn) {
    var b = el('button', klasse, text);
    b.type = 'button';
    if (fn) { b.addEventListener('click', fn); }
    return b;
  }

  function iconKnopf(name, titel, fn, extra) {
    var b = el('button', 'fm-btn-icon' + (extra ? ' ' + extra : ''));
    b.type = 'button';
    b.title = titel;
    b.setAttribute('aria-label', titel);
    b.innerHTML = icon(name); // feste, vom Server gerenderte SVG-Vorlage, nie Nutzerdaten
    b.addEventListener('click', fn);
    return b;
  }

  function api(aktion, daten) {
    // Ohne auswertbare Antwort weiter als Ablehnung (fehlerText -> 'fehler').
    return FMApi.post('vault.php', { site: site, aktion: aktion, daten: daten || {} }, csrf).then(function (j) {
      if (j.ohneAntwort) { throw new Error('antwort'); }
      return j;
    });
  }

  function zufallsId() {
    var b = crypto.getRandomValues(new Uint8Array(16)), s = '';
    for (var i = 0; i < b.length; i++) { s += ID_ZEICHEN.charAt(b[i] & 63); }
    return s;
  }

  function sperren() {
    ring = null; tresor = null; eintraege = []; sichtbar = {};
    dialogKey = ''; meldung = ''; meldungFehler = false;
    if (popupHinzu) { popupZu(popupHinzu); hinzuLeeren(); }
    if (popupLoeschen) { popupZu(popupLoeschen); }
    clearTimeout(timer);
    clearTimeout(nachladenTimer);
    render();
  }
  function leerlauf() {
    clearTimeout(timer);
    if (ring) { timer = setTimeout(sperren, LEERLAUF_MS); }
  }

  function setzeMeldung(text, fehler) { meldung = text || ''; meldungFehler = !!fehler; }

  function laden() {
    return api('lesen').then(function (r) {
      if (!r.ok) { throw new Error(r.code || 'fehler'); }
      tresor = r.data.tresor;
      eintraege = r.data.eintraege;
      return entschluesseln();
    });
  }

  function entsperren(pw, stumm) {
    return api('lesen').then(function (r) {
      if (!r.ok) { throw new Error(r.code || 'fehler'); }
      tresor = r.data.tresor;
      eintraege = r.data.eintraege;
      return FMVault.entsperren(pw, tresor).then(function (rg) { return rg; }, function () {
        var e = new Error('passwort'); throw e;
      });
    }).then(function (rg) {
      return FMVault.pruefen(rg, tresor, site).then(function (ok) {
        if (!ok) { ring = null; tresor = null; eintraege = []; throw new Error('manipuliert'); }
        ring = rg; sichtbar = {}; leerlauf(); nachladen();
        return entschluesseln(stumm);
      });
    });
  }

  // Eintraege, die ein Gateway spaeter uebertraegt (neu angelegter Tresor:
  // Auftrag "Passwoerter neu uebertragen", Minuten spaeter), erschienen erst
  // nach der naechsten eigenen Aktion. Solange entsperrt, alle 30 s
  // nachsehen - ohne den Leerlauf-Timer anzufassen (sonst sperrte der Tresor
  // nie) und ohne in ein offenes Popup oder eine laufende Eingabe zu zeichnen.
  var NACHLADEN_MS = 30 * 1000, nachladenTimer = null;
  function signatur(liste) {
    return (liste || []).map(function (e) { return e.entry_key + ':' + e.rev; }).sort().join('|');
  }
  function nachladen() {
    clearTimeout(nachladenTimer);
    if (!ring) { return; }
    var dieses = root;
    nachladenTimer = setTimeout(function () {
      if (!ring || root !== dieses) { return; }
      var fokus = document.activeElement;
      var tippt = !!fokus && inhalt.contains(fokus) && fokus.tagName === 'INPUT';
      var popupOffen = (popupHinzu && !popupHinzu.hidden) || (popupLoeschen && !popupLoeschen.hidden);
      if (document.hidden || tippt || popupOffen) { nachladen(); return; }
      var stand = ring;
      api('lesen').then(function (r) {
        if (ring !== stand || root !== dieses || !r.ok || signatur(r.data.eintraege) === signatur(eintraege)) { return; }
        return FMVault.pruefen(stand, r.data.tresor, site).then(function (ok) {
          if (!ok) { return; }
          var neu = r.data.eintraege;
          return Promise.all(neu.map(function (e) {
            return FMVault.oeffnen(stand, e.cipher).then(function (t) {
              try { e.klar = JSON.parse(t); } catch (x) { e.klar = null; }
            }, function () { e.klar = null; });
          })).then(function () {
            if (ring !== stand || root !== dieses) { return; }
            tresor = r.data.tresor; eintraege = neu; render();
          });
        });
      }).catch(function () {}).then(function () { if (ring === stand && root === dieses) { nachladen(); } });
    }, NACHLADEN_MS);
  }

  function entschluesseln(stumm) {
    return Promise.all(eintraege.map(function (e) {
      return FMVault.oeffnen(ring, e.cipher).then(function (t) {
        try { e.klar = JSON.parse(t); } catch (x) { e.klar = null; }
      }, function () { e.klar = null; });
    })).then(function () { leerlauf(); if (!stumm) { render(); } });
  }

  // Rueckmeldung nur ueber Farbe (fm-btn-icon-ok, 500 ms), wie bei allen
  // Kopieren-Knoepfen (initCopyButtons() in fm.js).
  function kopieren(text, knopf) {
    if (!navigator.clipboard) { return; }
    navigator.clipboard.writeText(text).then(function () {
      if (knopf) {
        knopf.classList.add('fm-btn-icon-ok');
        setTimeout(function () { knopf.classList.remove('fm-btn-icon-ok'); }, 500);
      }
      clearTimeout(clipTimer);
      clipTimer = setTimeout(function () {
        navigator.clipboard.writeText('').catch(function () {});
      }, ZWISCHENABLAGE_MS);
    }, function () {});
  }

  function fehlerText(err) {
    if (err && err.message === 'manipuliert') { return L('manipuliert'); }
    return err && err.message === 'passwort' ? L('falsches-passwort') : L('fehler');
  }

  // ---------------------------------------------------------------- Ansicht

  function meldungZeile() {
    if (!meldung) { return null; }
    return el('div', 'fm-banner ' + (meldungFehler ? 'fm-banner-danger' : 'fm-banner-info'), meldung);
  }

  // Mit Stelle ueber der Reiterleiste (Entwurf 2026-10-18, Punkt 7) steht die
  // Meldung dort (meldungBox, von binden() angelegt), sonst wie bisher im
  // Inhalt - im eigenen Fenster gibt es keine Reiter.
  var meldungBox = null;
  function meldungAusgeben(ziel) {
    var m = meldungZeile();
    if (meldungBox) {
      while (meldungBox.firstChild) { meldungBox.removeChild(meldungBox.firstChild); }
      if (m) { meldungBox.appendChild(m); }
      return;
    }
    if (m) { ziel.appendChild(m); }
  }

  function renderKein() {
    meldungAusgeben(inhalt);
    inhalt.appendChild(el('p', 'fm-vault-kein', L('kein-tresor')));
  }

  // Immer die Standortseite: nackte Ansicht (?fenster=1), gleich von welcher Seite aus geoeffnet
  // (Standort, Miniserver, LoxBerry).
  function neuerTabUrl() {
    var u = new URL('site.php', window.location.href);
    u.searchParams.set('id', site);
    u.searchParams.set('tab', 'tresor');
    u.searchParams.set('fenster', '1');
    return u.toString();
  }

  // Erst pruefen, dann oeffnen: der neue Tab entsteht erst, wenn das Masterpasswort
  // den Tresor wirklich entsperrt hat (bei falschem Passwort geht nie ein Tab auf).
  // Der Klick liegt dann noch innerhalb der Nutzeraktivierung, die der Browser fuer
  // window.open gelten laesst; wird der Tab trotzdem blockiert, oeffnet sich der
  // Tresor stattdessen in diesem Tab.
  // Der neue Tab bekommt Schluesselbund und Chiffrate per postMessage
  // (gleicher Ursprung, nur im Speicher). Danach sperrt dieser Tab wieder.
  // Meldet sich der neue Tab nicht, oeffnet sich der Tresor hier.
  function inNeuemTab(pw) {
    return entsperren(pw, true).then(function () {
      var w = window.open(neuerTabUrl(), '_blank');
      if (!w) { render(); return; }
      return new Promise(function (res) {
        var t = setTimeout(function () { window.removeEventListener('message', h); res(false); }, 15000);
        function h(ev) {
          if (ev.source !== w || ev.origin !== window.location.origin || !ev.data || ev.data.typ !== 'fm-vault-bereit') { return; }
          clearTimeout(t); window.removeEventListener('message', h); res(true);
        }
        window.addEventListener('message', h);
      }).then(function (ok) {
        if (!ok) { try { w.close(); } catch (x) { /* Fenster schon zu */ } render(); return; }
        w.postMessage({
          typ: 'fm-vault-zustand', ring: ring, tresor: tresor,
          eintraege: eintraege.map(function (e) { return { entry_key: e.entry_key, key_version: e.key_version, rev: e.rev, cipher: e.cipher }; })
        }, window.location.origin);
        sperren();
        setzeMeldung(L('in-neuem-tab-geoeffnet'), false);
        render();
      });
    });
  }

  function renderGesperrt() {
    var f = el('form', 'fm-vault-entsperren');
    var lab = el('label', 'fm-form-label');
    lab.appendChild(el('span', null, L('passwort')));
    var pw = el('input', 'fm-input');
    pw.type = 'password'; pw.autocomplete = 'new-password'; pw.required = true; // bewusst ohne name-Attribut
    lab.appendChild(pw);
    f.appendChild(lab);
    var zeile = el('div', 'fm-vault-entsperren-zeile');
    var b = el('button', 'fm-btn', L('entsperren'));
    b.type = 'submit';
    zeile.appendChild(b);
    var cb = null;
    if (!fenster) {
      var cl = el('label', 'fm-vault-neuer-tab');
      cb = el('input');
      cb.type = 'checkbox';
      cl.appendChild(cb);
      cl.appendChild(el('span', null, L('neuer-tab')));
      zeile.appendChild(cl);
    }
    f.appendChild(zeile);
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var wert = pw.value;
      pw.value = '';
      b.disabled = true;
      (cb && cb.checked ? inNeuemTab(wert) : entsperren(wert)).catch(function (err) {
        setzeMeldung(fehlerText(err), true);
        render();
      });
    });
    inhalt.appendChild(f);
  }

  function kopierKnopf(text) {
    return iconKnopf('copy', L('kopieren'), function (ev) { kopieren(text, ev.currentTarget); leerlauf(); }, 'fm-vault-kopieren');
  }

  function wertZelle(klasse, text, kopierbar) {
    var td = el('td', klasse);
    var inner = el('div', 'fm-vault-zelle');
    var wert = el('span', 'fm-vault-wert', text);
    inner.appendChild(wert);
    if (kopierbar) { inner.appendChild(kopierKnopf(kopierbar)); }
    td.appendChild(inner);
    return { td: td, wert: wert };
  }

  // Automatische Eintraege (vom Client uebermittelt) haben keinen "manuell:"-Schluessel.
  function istManuell(e) { return String(e.entry_key).indexOf('manuell:') === 0; }

  function autoZelle(e) {
    var td = el('td', 'fm-vault-auto');
    if (!istManuell(e)) {
      td.title = L('automatisch-titel');
      var i = el('span', 'fm-haken fm-haken-an');
      i.setAttribute('role', 'img');
      i.setAttribute('aria-label', L('automatisch-titel'));
      i.innerHTML = icon('check'); // feste, vom Server gerenderte SVG-Vorlage, nie Nutzerdaten
      td.appendChild(i);
    }
    return td;
  }

  function zeile(e) {
    var tr = el('tr'), wertSpan = null;
    var lesbar = e.klar !== null && typeof e.klar === 'object';
    if (!lesbar) {
      var td = el('td', 'fm-vault-unlesbar', L('nicht-lesbar'));
      td.colSpan = 4;
      tr.appendChild(td);
    } else {
      var tunnel = e.klar.typ === 'tunnel';
      var name = String(e.klar.name || (tunnel ? L('tunnel-name') : ''));
      var note = String(e.klar.note || (tunnel ? L('tunnel-notiz') : ''));
      var user = String(e.klar.user || ''), pass = String(e.klar.pass || '');
      // data-label: Beschriftung der Zeile, wenn fm.css die Tabelle am Handy
      // als Karten zeigt (Entwurf "Tresor am Handy" Variante A, 2026-11-05).
      tr.appendChild(el('td', 'fm-vault-name', name));
      var uz = wertZelle(null, user, user).td;
      uz.setAttribute('data-label', L('benutzer'));
      if (user === '') { uz.setAttribute('data-leer', ''); }
      tr.appendChild(uz);
      var pz = wertZelle('fm-vault-pass', sichtbar[e.entry_key] ? pass : PUNKTE, pass);
      pz.wert.className = 'fm-vault-wert fm-vault-pass-wert';
      pz.td.setAttribute('data-label', L('kennwort'));
      wertSpan = pz.wert;
      tr.appendChild(pz.td);
      var nz = el('td', 'fm-vault-notiz', note);
      nz.setAttribute('data-label', L('notiz'));
      tr.appendChild(nz);
      tr.setAttribute('data-suche', (name + ' ' + user).toLowerCase());
    }
    tr.appendChild(autoZelle(e));
    var aktion = el('td', 'fm-vault-aktionen');
    if (lesbar) {
      aktion.appendChild(iconKnopf('eye', L('anzeigen'), function () {
        sichtbar[e.entry_key] = !sichtbar[e.entry_key];
        if (wertSpan) { wertSpan.textContent = sichtbar[e.entry_key] ? String(e.klar.pass || '') : PUNKTE; }
        leerlauf();
      }));
    }
    if (istAdmin && istManuell(e)) {
      if (lesbar) { aktion.appendChild(iconKnopf('edit', L('bearbeiten'), function () { bearbeitenOeffnen(e); })); }
      aktion.appendChild(iconKnopf('trash', L('loeschen'), function () { loeschenOeffnen(e); }, 'fm-btn-icon-danger'));
    }
    tr.appendChild(aktion);
    return tr;
  }

  function filterAnwenden(tb) {
    var q = suche.trim().toLowerCase();
    Array.prototype.forEach.call(tb.children, zeigen);
    function zeigen(tr) {
      var t = tr.getAttribute('data-suche');
      tr.style.display = (q === '' || t === null || t.indexOf(q) !== -1) ? '' : 'none';
    }
  }

  // Suchfeld wie bei den anderen Tabellen der WebUI (ohne Filterauswahl).
  function sucheLeiste(tb) {
    var block = el('div', 'fm-filter-block');
    var z = el('div', 'fm-form-row fm-filter-suche-zeile');
    var lab = el('label', 'fm-form-label fm-filter-suche-feld');
    lab.appendChild(el('span', 'fm-form-label-text', L('suche')));
    var ctrl = el('span', 'fm-form-control');
    var inp = el('input');
    inp.type = 'search'; inp.value = suche; inp.placeholder = L('suche-platzhalter');
    inp.addEventListener('input', function () { suche = inp.value; filterAnwenden(tb); leerlauf(); });
    ctrl.appendChild(inp);
    lab.appendChild(ctrl);
    z.appendChild(lab);
    var rb = el('button', 'fm-btn-icon-aktion fm-btn-sekundaer');
    rb.innerHTML = icon('zuruecksetzen') || '\u21BA';
    rb.type = 'button';
    rb.setAttribute('aria-label', L('suche-zuruecksetzen'));
    rb.title = L('suche-zuruecksetzen');
    rb.addEventListener('click', function () { suche = ''; inp.value = ''; filterAnwenden(tb); leerlauf(); });
    z.appendChild(rb);
    block.appendChild(z);
    return block;
  }

  function renderTabelle() {
    if (!eintraege.length) {
      inhalt.appendChild(el('p', 'fm-form-help', L('leer')));
      return;
    }
    var tb = el('tbody');
    eintraege.forEach(function (e) { tb.appendChild(zeile(e)); });
    inhalt.appendChild(sucheLeiste(tb));
    var wrap = el('div', 'fm-tabelle-wrap');
    var t = el('table', 'fm-table fm-vault-tabelle');
    var kopf = el('tr');
    ['bezeichnung', 'benutzer', 'kennwort', 'notiz', 'automatisch', 'aktionen'].forEach(function (k) { kopf.appendChild(el('th', null, L(k))); });
    var th = el('thead'); th.appendChild(kopf); t.appendChild(th);
    t.appendChild(tb);
    wrap.appendChild(t);
    inhalt.appendChild(wrap);
    filterAnwenden(tb);
  }

  // ------------------------------------------------------------------ Popups
  // Aufbau siehe site.php (data-vault-popup). Fehler stehen im Popup oben,
  // Platz dafuer ist unten reserviert; nach Erfolg schliesst das Popup selbst.
  function popupMeldung(p, text, fehler) {
    var b = p.querySelector('[data-vault-status]');
    if (!b) { return; }
    window.FMPopup.meldung(b, text, fehler ? 'danger' : 'info');
  }

  function reserve(p) {
    var k = p.querySelector('[data-vault-karte]');
    if (!k || !window.getComputedStyle) { return; }
    k.style.minHeight = '';
    var cs = window.getComputedStyle(k);
    var r = parseFloat(cs.getPropertyValue('--fm-vault-reserve')) || 0;
    var h = k.getBoundingClientRect().height;
    if (cs.boxSizing === 'content-box') {
      h -= parseFloat(cs.paddingTop) + parseFloat(cs.paddingBottom) + parseFloat(cs.borderTopWidth) + parseFloat(cs.borderBottomWidth);
    }
    k.style.minHeight = Math.ceil(h + r) + 'px';
  }

  function popupAuf(p) { p.removeAttribute('hidden'); reserve(p); }
  function popupZu(p) { p.setAttribute('hidden', 'hidden'); }
  function pf(name) { return popupHinzu.querySelector('[data-vault-f="' + name + '"]'); }

  function hinzuTitel(text) {
    var t = popupHinzu.querySelector('[data-vault-hinzu-titel]');
    if (t) { t.textContent = text; }
  }

  function hinzuLeeren() {
    if (!popupHinzu) { return; }
    ['name', 'user', 'pass', 'note'].forEach(function (n) { pf(n).value = ''; });
    pf('pass').type = 'password';
    bearbeitenKey = '';
    hinzuTitel(L('eintrag-hinzufuegen'));
    popupMeldung(popupHinzu, '', false);
  }

  // Manuellen Eintrag bearbeiten: dasselbe Popup, vorbelegt; gespeichert wird unter demselben Schluessel.
  function bearbeitenOeffnen(e) {
    if (!popupHinzu || !e.klar) { return; }
    hinzuLeeren();
    bearbeitenKey = e.entry_key;
    hinzuTitel(L('eintrag-bearbeiten'));
    pf('name').value = String(e.klar.name || '');
    pf('user').value = String(e.klar.user || '');
    pf('pass').value = String(e.klar.pass || '');
    pf('note').value = String(e.klar.note || '');
    popupAuf(popupHinzu);
    var f = pf('name');
    if (f.focus) { f.focus(); }
  }

  function hinzuOeffnen() {
    if (!popupHinzu) { return; }
    hinzuLeeren();
    popupAuf(popupHinzu);
    var f = pf('name');
    if (f.focus) { f.focus(); }
  }

  function loeschenOeffnen(e) {
    if (!popupLoeschen) { return; }
    dialogKey = e.entry_key;
    if (window.FMPopup) { window.FMPopup.loeschabfrageFuellen(popupLoeschen, { name: String((e.klar && e.klar.name) || '') }); }
    popupAuf(popupLoeschen);
  }

  function popupsVerdrahten() {
    [popupHinzu, popupLoeschen].forEach(function (p) {
      if (!p) { return; }
      p.querySelectorAll('[data-modal-schliessen]').forEach(function (k) {
        k.addEventListener('click', function () { popupZu(p); if (p === popupHinzu) { hinzuLeeren(); } });
      });
      p.addEventListener('click', function (ev) {
        if (ev.target === p) { popupZu(p); if (p === popupHinzu) { hinzuLeeren(); } }
      });
    });
    if (popupHinzu) {
      popupHinzu.querySelector('[data-vault-auge]').addEventListener('click', function () {
        var f = pf('pass');
        f.type = f.type === 'password' ? 'text' : 'password';
      });
      // Wuerfel (Popup-Redesign): 20 Zeichen aus demselben Zeichenvorrat wie
      // die Eintragskennung, sichtbar eingetragen.
      var wuerfel = popupHinzu.querySelector('[data-vault-wuerfel]');
      if (wuerfel) {
        wuerfel.addEventListener('click', function () {
          var f = pf('pass');
          f.value = zufallsId() + zufallsId().slice(0, 4);
          f.type = 'text';
          if (f.dispatchEvent && typeof Event === 'function') { f.dispatchEvent(new Event('input', { bubbles: true })); }
        });
      }
      var senden = popupHinzu.querySelector('[data-vault-senden]');
      popupHinzu.querySelector('[data-vault-hinzu-form]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (!pf('name').value || !tresor) { return; }
        senden.disabled = true;
        if (window.FMSpeichern) { window.FMSpeichern.laeuft(senden); }
        var klar = JSON.stringify({ typ: 'manuell', name: pf('name').value, user: pf('user').value,
                                    pass: pf('pass').value, note: pf('note').value });
        FMVault.versiegeln(tresor.enc_pub, klar).then(function (cipher) {
          return api('manuell_setzen', { entry_key: bearbeitenKey || 'manuell:' + zufallsId(), key_version: tresor.key_version, cipher: cipher });
        }).then(function (r) {
          if (!r.ok) { throw new Error(r.code || 'fehler'); }
          popupZu(popupHinzu); hinzuLeeren(); setzeMeldung('', false);
          return laden();
        }).catch(function (err) {
          popupMeldung(popupHinzu, fehlerText(err), true);
        }).then(function () {
          senden.disabled = false;
          if (window.FMSpeichern) { window.FMSpeichern.zuruecksetzen(senden); }
        });
      });
    }
    if (popupLoeschen) {
      var ja = popupLoeschen.querySelector('[data-vault-loeschen-ja]');
      ja.addEventListener('click', function () {
        var key = dialogKey;
        ja.disabled = true;
        api('manuell_loeschen', { entry_key: key }).then(function (r) {
          if (!r.ok) { throw new Error(r.code || 'fehler'); }
          popupZu(popupLoeschen); setzeMeldung('', false);
          return laden();
        }).catch(function (err) {
          popupZu(popupLoeschen); setzeMeldung(fehlerText(err), true); render();
        }).then(function () { ja.disabled = false; });
      });
    }
  }

  function renderOffen() {
    var leiste = el('div', 'fm-vault-leiste');
    leiste.appendChild(knopf('fm-btn fm-btn-sekundaer', L('sperren'), sperren));
    if (istAdmin) { leiste.appendChild(knopf('fm-btn', L('hinzufuegen'), hinzuOeffnen)); }
    inhalt.appendChild(leiste);
    meldungAusgeben(inhalt);
    renderTabelle();
  }

  function render() {
    while (inhalt.firstChild) { inhalt.removeChild(inhalt.firstChild); }
    if (vorhanden === null) { return; }
    if (!vorhanden) { renderKein(); return; }
    if (!ring) {
      meldungAusgeben(inhalt);
      renderGesperrt();
      return;
    }
    renderOffen();
  }

  // Neuer Tab (?fenster=1): Zustand vom oeffnenden Tab entgegennehmen.
  if (fenster) {
    window.addEventListener('message', function (ev) {
      if (ev.origin !== window.location.origin || ev.source !== window.opener || !ev.data || ev.data.typ !== 'fm-vault-zustand') { return; }
      var d = ev.data;
      ring = d.ring; tresor = d.tresor; eintraege = d.eintraege; sichtbar = {};
      FMVault.pruefen(ring, tresor, site).then(function (ok) {
        if (!ok) { ring = null; tresor = null; eintraege = []; setzeMeldung(L('manipuliert'), true); render(); return; }
        return entschluesseln();
      });
    });
    if (window.opener) { window.opener.postMessage({ typ: 'fm-vault-bereit' }, window.location.origin); }
  }

  // Bindet an das aktuelle #fm-vault. fm.js ersetzt <main> beim automatischen
  // Neuladen (alle 15 s auf Uebersicht, Systemstatus ...) und nach jedem
  // Formular, das per fetch abgeht, und ruft danach FMVaultUi.init(). Ohne
  // dieses Neubinden zeichnete render() weiter in das ausgehaengte alte Panel:
  // der Reiter zeigte nur die Ueberschrift, bis die Seite neu geladen wurde.
  // Ein neues Panel beginnt gesperrt - der Schluesselbund des alten wird
  // verworfen.
  function binden() {
    var neu = document.getElementById('fm-vault');
    if (!neu || neu === root) { return; }
    // Entsperrt und derselbe Standort (automatisches Neuladen eines anderen
    // Reiters): offen bleiben, sonst sperrt jedes Neuladen den Tresor und
    // die Fernwartung findet ihr Passwort nicht mehr. Der Leerlauf-Timer
    // laeuft unveraendert weiter.
    var offen = !!ring && neu.getAttribute('data-site') === site;
    if (!offen) { clearTimeout(timer); }
    root = neu;
    inhalt = document.getElementById('fm-vault-inhalt');
    site = root.getAttribute('data-site');
    csrf = root.getAttribute('data-csrf');
    istAdmin = root.getAttribute('data-rolle-admin') === '1';
    popupHinzu = root.querySelector('[data-vault-popup="hinzu"]');
    popupLoeschen = root.querySelector('[data-vault-popup="loeschen"]');
    meldungBox = null;
    if (window.FMMeldungOben && document.getElementById('fm-meldung-oben') && root.closest && root.closest('[data-tabpanel]')) {
      meldungBox = el('div', 'fm-vault-meldung');
      root.insertBefore(meldungBox, root.firstChild);
      window.FMMeldungOben(meldungBox);
    }
    dialogKey = ''; bearbeitenKey = ''; meldung = ''; meldungFehler = false;
    popupsVerdrahten();
    root.addEventListener('click', leerlauf);
    root.addEventListener('keydown', leerlauf);
    if (offen) { render(); nachladen(); return; }
    ring = null; tresor = null; eintraege = []; sichtbar = {}; vorhanden = null; suche = '';
    var dieses = root;
    wennSichtbar(root, function () {
      if (root !== dieses) { return; }
      api('status').then(function (r) {
        if (root !== dieses) { return; }
        vorhanden = !!(r.ok && r.data && r.data.vorhanden);
        render();
      }).catch(function () {
        if (root !== dieses) { return; }
        vorhanden = false; setzeMeldung(L('fehler'), true); render();
      });
    });
  }

  // Erst laden, wenn der Reiter sichtbar ist (Serveroptimierung M14): beim
  // Auto-Reload eines anderen Reiters fragte der verborgene Tresor sonst alle
  // 15 s seinen Status ab. Ohne Reiter (eigenes Fenster) sofort.
  function wennSichtbar(wurzel, fn) {
    var panel = wurzel.closest ? wurzel.closest('.fm-tabpanel') : null;
    if (!panel || panel.classList.contains('fm-tabpanel-active') || typeof MutationObserver === 'undefined') {
      fn();
      return;
    }
    var beobachter = new MutationObserver(function () {
      if (panel.classList.contains('fm-tabpanel-active')) {
        beobachter.disconnect();
        fn();
      }
    });
    beobachter.observe(panel, { attributes: true, attributeFilter: ['class'] });
  }

  // Popup "Fernwartung" (fernwartung.js): Ist der Tresor in diesem Tab
  // entsperrt, liefert er das Fernwartungspasswort direkt - sonst null, und
  // das Popup fragt selbst nach dem Masterpasswort. Nur lesend; der
  // Schluesselbund verlaesst diese Datei nicht.
  window.FMVaultUi = {
    init: binden,
    tunnelPasswort: function () {
      if (!ring) { return null; }
      for (var i = 0; i < eintraege.length; i++) {
        var k = eintraege[i].klar;
        if (k && k.typ === 'tunnel' && k.pass) { leerlauf(); return String(k.pass); }
      }
      return null;
    }
  };

  binden();
})();
