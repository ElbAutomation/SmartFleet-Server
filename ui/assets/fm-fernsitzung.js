// Tab der Fernwartung eines SmartFleet-Gateways (Spec
// 2026-10-11-esp32-p4b-fernwartung, 15). Ablauf:
//   1. Aufbau: zustand abfragen (zaehlt als Zuschauer), Schritte zeigen.
//   2. Sitzung offen: index.html und app.js des Geraets holen (web.dateien,
//      web.datei; was im localStorage unter dem SHA-256 liegt, nicht neu),
//      daraus ein Dokument bauen und im iframe (sandbox="allow-scripts",
//      ohne allow-same-origin, eigene CSP) im Vollbild zeigen.
//   3. Die Seite spricht nur per postMessage mit diesem Tab; die Bruecke
//      (fm-fernbruecke.js) stellt die Aufrufe. Passwoerter verschluesselt
//      dieser Tab mit K (vom Popup, im sessionStorage).
//   4. Ende: beendet, Neustart, Netzaenderung (Ergebnis aus netzstand).
(function () {
  'use strict';

  var w = document.querySelector('[data-fs]');
  if (!w) { return; }
  var site = w.getAttribute('data-fs-site'), msno = parseInt(w.getAttribute('data-fs-msno') || '0', 10) || 0;
  var texte = {};
  try { texte = JSON.parse(w.getAttribute('data-fs-texte') || '{}') || {}; } catch (x) { texte = {}; }
  function T(k) { return texte[k] || k; }
  function q(s) { return w.querySelector(s); }
  function esc(x) {
    return String(x).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }

  var K_SCHLUESSEL = 'fm-fw-k:' + site + ':' + msno;
  var DATEI_SCHLUESSEL = 'fm-gw-datei:';
  var AUFBAU_MAX_S = 45;          // so lange gilt "aus" nach dem Laden noch als "Popup schickt gerade ab"
  var NETZ_WARTE_S = 480;
  var phase = 'aufbau';           // aufbau | laden | offen | ende
  var zustand = null, versatz = 0, start = Date.now();
  var sitzung = 0, endet = '', netz = null;
  var liste = {};                 // Dateien des Geraets aus web.dateien
  var neuesPw = '';               // neues Fernwartungs-Passwort, nur im Speicher, zum Kopieren nach dem Ende
  var frame = q('[data-fs-geraet]');
  var timer = null;

  function jetzt() { return Math.floor(Date.now() / 1000) + versatz; }
  function zwei(n) { return (n < 10 ? '0' : '') + n; }
  function uhr(ts) { var d = new Date(ts * 1000); return zwei(d.getHours()) + ':' + zwei(d.getMinutes()) + ':' + zwei(d.getSeconds()); }
  function dauer(s) { s = Math.max(0, s); return Math.floor(s / 60) + ':' + zwei(s % 60); }

  function api(aktion, daten) {
    return fetch('fernwartung-api.php', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': w.getAttribute('data-fs-csrf') || '' },
      body: JSON.stringify({ site: site, msno: msno, aktion: aktion, daten: daten || {} })
    }).then(function (r) {
      return r.json().then(function (j) { return j; }, function () { return { ok: false, code: 'http_' + r.status }; });
    });
  }

  function annehmen(z) {
    if (!z) { return; }
    zustand = z;
    if (typeof z.jetzt === 'number') { versatz = z.jetzt - Math.floor(Date.now() / 1000); }
  }

  // ---------------------------------------------------------------- K

  function kLesen() {
    try { var b = sessionStorage.getItem(K_SCHLUESSEL); return b ? Uint8Array.from(atob(b), function (c) { return c.charCodeAt(0); }) : null; } catch (x) { return null; }
  }
  window.addEventListener('message', function (e) {
    var d = e.data || {};
    // K nur vom Popup derselben Partner-UI, das diesen Tab geoeffnet hat
    if (d.fm === 'k' && e.origin === location.origin && e.source === window.opener && d.site === site && d.msno === msno && typeof d.k === 'string') {
      try { sessionStorage.setItem(K_SCHLUESSEL, d.k); } catch (x) { /* ohne Speicher: Passwoerter gehen dann nicht */ }
    }
  });
  function kBitten() {
    try { if (window.opener && !window.opener.closed) { window.opener.postMessage({ fm: 'k-bitte', site: site, msno: msno }, location.origin); } } catch (x) { /* Opener weg */ }
  }

  // ------------------------------------------------------------ Bruecke

  var bruecke = window.FMFernBruecke.neu({
    aufruf: function (methode, params) {
      return api('aufruf', { methode: methode, params: params }).then(function (r) {
        return r && r.ok ? { ok: true, id: r.data.id } : { ok: false, code: r && r.code ? r.code : 'netz' };
      });
    },
    ergebnisse: function (seit) {
      return api('ergebnisse', { seit: seit }).then(function (r) {
        if (r && r.ok) { annehmen(r.data.zustand); return { aufrufe: r.data.aufrufe || [] }; }
        return { aufrufe: [] };
      });
    },
    jetzt: function () { return Date.now(); },
    laeuft: function (n) { an({ fm: 'laeuft', anzahl: n }); }
  });

  function an(o) { if (frame && frame.contentWindow) { frame.contentWindow.postMessage(o, '*'); } }

  window.addEventListener('message', function (e) {
    if (!frame || e.source !== frame.contentWindow) { return; }   // nur die eigene Seite
    var d = e.data || {};
    var antwort = function (wert) { an({ fm: 'antwort', n: d.n, wert: wert }); };
    if (d.fm === 'api' && typeof d.pfad === 'string') {
      bruecke.web(d.post ? 'POST' : 'GET', d.pfad, d.rumpf).then(function (r) {
        // Status 0 heisst fuer die Seite "Antwort verloren, laeuft vielleicht
        // doch" - nur bei Zeitgrenze und Netzfehler. Eine Ablehnung durch
        // Server oder Geraet ist sicher: 502 (sonst blieb "Netz pruefen" leer).
        var verloren = r.fehler === 'fern_zeit' || r.fehler === 'netz';
        antwort(r.fehler ? { ok: false, fehler: r.fehler, _status: verloren ? 0 : 502 } : Object.assign({}, r.j || {}, { _status: r.s }));
      });
      planen(0);
    } else if (d.fm === 'k' && typeof d.text === 'string') {
      var k = kLesen();
      if (!k || !window.FMTunnel || !window.FMTunnel.netzBox) { antwort({ text: T('fs_ohne_k') }); return; }
      window.FMTunnel.netzBox(k, d.text).then(function (b) { antwort({ b64: b }); }, function () { antwort({ text: T('fs_ohne_k') }); });
    } else if (d.fm === 'skript' && typeof d.name === 'string') {
      skriptText(d.name).then(function (t) { antwort({ text: t }); }, function () { antwort({}); });
    } else if (d.fm === 'endet' && d.grund === 'passwort') {
      neuesPw = typeof d.pw === 'string' ? d.pw : '';   // die Sitzung endet erst nach der Ableitung
    } else if (d.fm === 'endet') {
      endet = d.grund === 'netz' ? 'netz' : 'neustart';
      if (endet === 'netz') { netz = { seit: jetzt() - 5, ergebnis: null }; }
    } else if (d.fm === 'beenden') {
      api('schliessen').then(function (r) { if (r && r.ok) { annehmen(r.data); } antwort({}); planen(0); });
    } else if (d.fm === 'paket' && d.datei && typeof d.datei.size === 'number' && typeof d.datei.slice === 'function') {
      var gesamt = d.datei.size;
      paketHochladen(d.datei, function (ab) { an({ fm: 'paket-stand', ab: ab, gesamt: gesamt }); }).then(antwort);
    }
  });

  // Firmwarepaket zum Server (Spec 16.3): Stuecke von 512 KB, der Server prueft
  // beim letzten Stueck; das Gateway holt es danach mit POST update {paket} ab.
  var PAKET_STUECK = 524288, PAKET_MAX = 6295552;
  function b64Blob(blob) {
    return blob.arrayBuffer().then(function (buf) {
      var b = new Uint8Array(buf), s = '';
      for (var i = 0; i < b.length; i += 32768) { s += String.fromCharCode.apply(null, b.subarray(i, i + 32768)); }
      return btoa(s);
    });
  }
  function paketHochladen(datei, stand) {
    var nein = function (r) { return { ok: false, fehler: r && r.code ? r.code : 'netz' }; };
    if (datei.size <= 0 || datei.size > PAKET_MAX) { return Promise.resolve({ ok: false, fehler: 'paket_form' }); }
    return api('paket_start', { groesse: datei.size }).then(function (r) {
      if (!r || !r.ok) { return nein(r); }
      var id = r.data.id;
      function weiter(ab) {
        return b64Blob(datei.slice(ab, ab + PAKET_STUECK)).then(function (b64) {
          return api('paket_stueck', { id: id, ab: ab, b64: b64 });
        }).then(function (st) {
          if (!st || !st.ok) { return nein(st); }
          stand(st.data.ab);
          return st.data.fertig ? { ok: true, id: id, v: st.data.v } : weiter(st.data.ab);
        });
      }
      return weiter(0);
    }).catch(function () { return { ok: false, fehler: 'netz' }; });
  }

  // --------------------------------------------------- Seite des Geraets

  // Skripte fuer das Fernwartungs-Passwort: die Sandbox laedt nichts nach.
  // fwpw.js vom Geraet; Wortliste und zxcvbn sind dieselben Dateien wie in der Partner-UI.
  var AUS_DER_UI = { 'wortliste.js': 'assets/vault-wortliste.js', 'zxcvbn.js': 'assets/vault-zxcvbn.js' };
  function skriptText(name) {
    if (name === 'fwpw.js' && liste['fwpw.js']) { return dateiHolen(liste['fwpw.js']); }
    if (!AUS_DER_UI[name]) { return Promise.reject(new Error('skript')); }
    return fetch(AUS_DER_UI[name], { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) { throw new Error('skript'); }
      return r.text();
    });
  }

  var SHIM = '(function(){var n=0,w={};function s(o){return new Promise(function(ok){var i=++n;w[i]=ok;o.n=i;parent.postMessage(o,"*");});}'
    + 'window.addEventListener("message",function(e){if(e.source!==parent)return;var d=e.data||{};'
    + 'if(d.fm==="antwort"&&w[d.n]){var f=w[d.n];delete w[d.n];f(d.wert);}'
    + 'if(d.fm==="laeuft"){document.documentElement.classList.toggle("fern-laeuft",d.anzahl>0);}'
    + 'if(d.fm==="paket-stand"&&pc){pc(d.ab,d.gesamt);}});var pc=null;'
    + 'window.FM_FERN={standort:__STANDORT__,ablauf:__ABLAUF__,'
    + 'api:function(p,r){return s({fm:"api",pfad:p,rumpf:r===undefined?null:r,post:r!==undefined});},'
    + 'verschluesseln:function(t){return s({fm:"k",text:t}).then(function(v){if(v&&v.b64)return v.b64;throw new Error(v&&v.text?v.text:"K");});},'
    + 'skript:function(n){return s({fm:"skript",name:n}).then(function(v){if(v&&typeof v.text==="string")return v.text;throw new Error("skript");});},'
    + 'endet:function(g,p){parent.postMessage({fm:"endet",grund:g,pw:p||""},"*");},'
    + 'paket:function(f,cb){pc=cb||null;return s({fm:"paket",datei:f}).then(function(v){pc=null;return v;});},'
    + 'beenden:function(){return s({fm:"beenden"});}};})();';
  var CSP = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; script-src \'unsafe-inline\'; style-src \'unsafe-inline\'; img-src data:">';

  function hex(buf) {
    return Array.prototype.map.call(new Uint8Array(buf), function (b) { return (b < 16 ? '0' : '') + b.toString(16); }).join('');
  }
  function b64Bytes(s) { return Uint8Array.from(atob(s), function (c) { return c.charCodeAt(0); }); }

  function dateiHolen(d) {
    try { var c = localStorage.getItem(DATEI_SCHLUESSEL + d.sha256); if (c !== null) { return Promise.resolve(c); } } catch (x) { /* ohne Speicher */ }
    var teile = [], ab;
    for (ab = 0; ab < d.groesse; ab += 24576) { teile.push(bruecke.datei(d.pfad, ab)); }
    return Promise.all(teile).then(function (st) {
      var gesamt = new Uint8Array(d.groesse), i;
      for (i = 0; i < st.length; i++) {
        if (st[i].fehler || typeof st[i].b64 !== 'string') { throw new Error(st[i].fehler || 'datei'); }
        gesamt.set(b64Bytes(st[i].b64), st[i].ab);
      }
      return crypto.subtle.digest('SHA-256', gesamt).then(function (h) {
        if (hex(h) !== d.sha256) { throw new Error('sha256'); }
        var text = new TextDecoder('utf-8').decode(gesamt);
        try { localStorage.setItem(DATEI_SCHLUESSEL + d.sha256, text); } catch (x) { /* voll oder gesperrt: naechstes Mal neu */ }
        return text;
      });
    });
  }

  function seiteLaden() {
    phase = 'laden';
    zeigen();
    var p = bruecke.dateien();
    planen(300);
    p.then(function (r) {
      if (r.fehler || !r.dateien) { throw new Error(r.fehler || 'dateien'); }
      liste = {};
      r.dateien.forEach(function (d) { liste[d.pfad] = d; });
      if (!liste['index.html'] || !liste['app.js']) { throw new Error('dateien'); }
      return Promise.all([dateiHolen(liste['index.html']), dateiHolen(liste['app.js'])]);
    }).then(function (t) {
      var shim = SHIM.replace('__STANDORT__', JSON.stringify(w.getAttribute('data-fs-standort') || ''))
        .replace('__ABLAUF__', String(zustand && !zustand.dauerhaft ? zustand.ablauf : 0));
      var html = t[0].replace(/<script\b[^>]*\bsrc=[^>]*>\s*<\/script>\s*/gi, '');
      html = html.replace(/<head>/i, '<head>' + CSP);
      var app = t[1].replace(/<\/script/gi, '<\\/script');
      html = html.replace(/<\/body>/i, '<script>' + shim + '</script><script>' + app + '</script></body>');
      frame.srcdoc = html;
      frame.hidden = false;
      q('[data-fs-karte]').hidden = true;
      phase = 'offen';
      planen(0);
    }).catch(function (e) {
      phase = 'ende';
      zeigen(F('fs_fehler_laden', e && e.message ? e.message : '?'), true);
    });
  }

  function F(k, a) { return T(k).replace('%s', String(a)); }

  // --------------------------------------------------------- Anzeige

  var HAKEN = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>';
  var WARN = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 3 2 21h20L12 3z"/><path d="M12 10v5M12 18v.5"/></svg>';

  function schritte(z) {
    var s = z && z.schritte ? z.schritte : {}, n = jetzt(), ab = s.abgeschickt || 0, geholt = s.abgeholt || 0;
    var l = [];
    if (!ab) { l = [['laeuft', T('schritt_abgeschickt'), ''], ['offen', T('schritt_abgeholt'), ''], ['offen', T('fs_schritt_offen'), '']]; }
    else if (!geholt) { l = [['fertig', T('schritt_abgeschickt'), uhr(ab)], ['laeuft', T('schritt_abgeholt'), dauer(n - ab)], ['offen', T('fs_schritt_offen'), '']]; }
    else { l = [['fertig', T('schritt_abgeschickt'), uhr(ab)], ['fertig', T('schritt_abgeholt'), uhr(geholt)], ['laeuft', T('fs_schritt_offen'), dauer(n - geholt)]]; }
    return '<ul class="fm-fw-schritte">' + l.map(function (x) {
      return '<li class="fm-fw-schritt-' + x[0] + '"><span class="fm-fw-s">' + HAKEN + '</span><span>' + esc(x[1]) + '</span><span class="fm-fw-zeit">' + x[2] + '</span></li>';
    }).join('') + '</ul>';
  }

  function warten(titel, hinweis, inhalt) {
    return '<div class="fm-fw-teil fm-fw-warten"><p class="fm-fw-warten-titel">' + esc(titel) + '</p><div class="fm-fw-balken"><i></i></div>'
      + '<p class="fm-fw-warten-hinweis">' + esc(hinweis) + '</p>' + (inhalt || '') + '</div>';
  }

  function kasten(titel, text, gelb) {
    return gelb ? '<div class="fm-fw-fehler fm-fw-fehler-gelb">' + WARN + '<div><p class="fm-fw-fehler-titel">' + esc(titel) + '</p><p>' + esc(text) + '</p></div></div>'
      : '<div class="fm-banner fm-banner-info"><span><b>' + esc(titel) + '</b> ' + esc(text) + '</span></div>';
  }

  function zeigen(fehlerText, gelb) {
    var inhalt = q('[data-fs-inhalt]'), zeile = q('[data-fs-schliessen-zeile]');
    if (!inhalt) { return; }
    var h = '';
    if (phase === 'aufbau') {
      h = warten(T('fs_aufbau'), T('fs_aufbau_hinweis'), schritte(zustand));
    } else if (phase === 'laden') {
      h = warten(T('fs_laden'), '', '');
    } else if (fehlerText) {
      h = kasten(T('fs_nicht_offen'), fehlerText, gelb !== false);
    } else if (netz) {
      if (!netz.ergebnis) { h = warten(T('gw_nw_w_titel'), T('gw_nw_w_hinweis'), ''); }
      else if (netz.ergebnis === 'uebernommen') { h = '<div class="fm-banner fm-banner-ok"><span>' + esc(T('gw_nw_ok')) + '</span></div>'; }
      else if (netz.ergebnis === 'zurueck') { h = kasten(T('gw_nw_zurueck_titel'), T('gw_nw_zurueck'), true); }
      else { h = kasten(T('gw_nw_w_titel'), T('gw_nw_unklar'), true); }
    } else if (neuesPw && zustand && zustand.ende === 'passwort_geaendert') {
      h = kasten(T('fs_pw_geaendert'), T('fs_pw_hilfe'), false)
        + '<label class="fm-pop-feld-oben"><span>' + esc(T('fs_pw_kopieren')) + '</span><span class="fm-pop-kombi">'
        + '<input type="text" readonly class="fm-fs-pw" data-fs-pw value="' + esc(neuesPw) + '">'
        + '<button type="button" class="fm-btn fm-btn-sekundaer" data-fs-kopieren>' + esc(T('fs_kopieren')) + '</button></span></label>';
    } else if (endet === 'neustart' || (zustand && zustand.ende === 'neustart')) {
      h = kasten(T('fs_neustart'), T('fs_neustart_text'), false);
    } else {
      var grund = zustand && zustand.ende && zustand.ende !== 'manuell' && zustand.ende_text ? zustand.ende_text + '. ' : '';
      h = kasten(T('fs_ende'), grund + T('fs_ende_hinweis'), false);
    }
    inhalt.innerHTML = h;
    if (zeile) { zeile.hidden = phase !== 'ende' || (netz && !netz.ergebnis); }
  }

  function beendet() {
    phase = 'ende';
    frame.hidden = true;
    frame.removeAttribute('srcdoc');
    q('[data-fs-karte]').hidden = false;
    zeigen();
  }

  // ------------------------------------------------------------ Takt

  function planen(ms) {
    clearTimeout(timer);
    timer = setTimeout(takt, ms);
  }

  function takt() {
    // Offene Aufrufe: auch beim Laden der Seite (web.dateien, web.datei) -
    // sonst blieb der Tab bei "wird geladen" stehen (Befund 2026-10-15)
    if ((phase === 'offen' || phase === 'laden') && bruecke.offen() > 0) {
      bruecke.takt().then(pruefen).then(function () { planen(400); });
      return;
    }
    if (phase === 'ende' && netz && !netz.ergebnis) {
      api('netzstand', { seit: netz.seit }).then(function (r) {
        if (r && r.ok && r.data) {
          if (typeof r.data.jetzt === 'number') { versatz = r.data.jetzt - Math.floor(Date.now() / 1000); }
          if (r.data.ergebnis) { netz.ergebnis = r.data.ergebnis.art; } else if (jetzt() - netz.seit > NETZ_WARTE_S) { netz.ergebnis = 'unklar'; }
        }
        zeigen();
      }, function () {}).then(function () { if (!netz.ergebnis) { planen(5000); } });
      return;
    }
    if (phase === 'ende') { return; }
    api('zustand', { zuschauer: 1 }).then(function (r) {
      if (r && r.ok) { annehmen(r.data); }
    }, function () {}).then(function () {
      pruefen();
      if (phase !== 'ende') { planen(phase === 'offen' ? 5000 : 2000); }
    });
  }

  // Zustand des Servers in die Phase uebersetzen
  function pruefen() {
    var z = zustand;
    if (!z) { return; }
    if (phase === 'aufbau') {
      if (z.zustand === 'offen') { sitzung = z.sitzung; kBitten(); seiteLaden(); return; }
      if (z.zustand === 'aus' && z.fehler && z.fehler.ts >= Math.floor(start / 1000) + versatz - 5) { phase = 'ende'; zeigen(z.fehler.text, true); return; }
      if (z.zustand === 'aus' && (Date.now() - start) / 1000 > AUFBAU_MAX_S) { phase = 'ende'; zeigen(T('fs_ohne_sitzung'), true); return; }
      zeigen();
      return;
    }
    if (phase === 'offen' && (z.zustand !== 'offen' || (sitzung && z.sitzung !== sitzung))) {
      if (endet !== 'netz') { netz = null; }
      beendet();
      if (netz) { planen(5000); }
    }
  }

  w.addEventListener('click', function (e) {
    var k = e.target && e.target.closest ? e.target.closest('[data-fs-kopieren]') : null;
    if (!k) { return; }
    var f = q('[data-fs-pw]');
    var fertig = function () { k.textContent = T('fs_kopiert'); };
    if (navigator.clipboard) { navigator.clipboard.writeText(neuesPw).then(fertig, function () { if (f) { f.select(); } }); }
    else if (f) { f.select(); }
  });
  var sz = q('[data-fs-schliessen]');
  if (sz) { sz.addEventListener('click', function () { window.close(); }); }
  setInterval(function () { if (phase === 'aufbau') { zeigen(); } }, 1000);
  zeigen();
  kBitten();
  takt();
})();
