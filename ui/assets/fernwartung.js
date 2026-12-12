// Popup "Fernwartung" (FM\Ui\FernwartungPopup) und der Knopf im Seitenkopf.
//
// Der Zustand kommt ausschliesslich vom Server (fernwartung-api.php,
// Aktion zustand); dieses Skript zeigt ihn an und fragt ihn ab: alle 3 s,
// solange das Popup offen ist oder auf den LoxBerry gewartet wird, sonst
// jede Minute (der Knopf soll rot werden, auch wenn das Popup zu ist).
//
// Das Passwort verlaesst den Browser nie: FMTunnel.berechnen() (fm-tunnel.js)
// bildet daraus die HMAC-Antwort, nur die geht zum Server. Dasselbe gilt fuer
// das Masterpasswort des Passwort Tresors - entsperrt wird hier mit FMVault
// (vault-krypto.js), der Server sieht nur Chiffrate.
//
// SmartFleet-Gateway (data-fw-art="gateway", Spec 2026-10-11-esp32-p4b-
// fernwartung): Zweck "rpc_open" im HMAC, offen eine Diagnosesitzung statt
// einer Adresse. Aufrufe gehen ueber die Aktion aufruf, Ergebnisse und
// Zustand kommen alle 2 s ueber ergebnisse, solange das Popup offen ist.
//
// Alle Elemente werden bei jedem Zugriff neu gesucht: Popups tauschen <main>
// ohne Seitenneuaufbau aus (fm.js, seiteAusHtml()), gemerkte Knoten waeren
// danach tot. Deshalb auch Ereignis-Delegation am document.
(function () {
  'use strict';

  var MODAL = 'fm-fernwartung-modal';
  var SCHNELL_MS = 3000, LANGSAM_MS = 60000, STILLSTAND_S = 12;

  var zustand = null;          // letzte Antwort des Servers
  var versatz = 0;             // Serverzeit - Browserzeit (Sekunden)
  var standZeit = 0;           // Browserzeit der letzten erfolgreichen Abfrage
  var timer = null, ticker = null;
  var beschaeftigt = false;    // Challenge/Ableitung/Auftrag laufen gerade
  var eigenerFehler = '';      // Fehler, den nur der Browser kennt
  var fehlerWeg = -1;          // ts des weggeklickten Serverfehlers
  var texte = null, texteVon = null;
  // Gateway (Spec 15): die Sitzung laeuft im eigenen Tab. K nur im Speicher
  // dieses Popups; der Tab bekommt ihn per postMessage (Passwoerter der Seite).
  var gwK = null, gwKVon = '';
  var gwSitzung = 0, gwEnde = '';

  function wurzel() { return document.querySelector('[data-fw]'); }
  function modal() { return document.getElementById(MODAL); }
  function popupOffen() { var m = modal(); return !!m && !m.hidden; }
  function q(sel) { var w = wurzel(); return w ? w.querySelector(sel) : null; }
  function fuss(sel) { var m = modal(); return m ? m.querySelector(sel) : null; }

  function T(k) {
    var w = wurzel();
    // Seiten wechseln ohne Neuaufbau (fm.js) - Texte je Popup neu lesen.
    if (texte === null || texteVon !== w) {
      texteVon = w;
      try { texte = JSON.parse(w ? w.getAttribute('data-fw-texte') : '{}') || {}; } catch (x) { texte = {}; }
    }
    return texte[k] || k;
  }

  // Platzhalter %s der Reihe nach
  function F(k) {
    var t = T(k), i;
    for (i = 1; i < arguments.length; i++) { t = t.replace('%s', String(arguments[i])); }
    return t;
  }

  function esc(x) {
    return String(x).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function istGw() { var w = wurzel(); return !!w && w.getAttribute('data-fw-art') === 'gateway'; }

  function jetzt() { return Math.floor(Date.now() / 1000) + versatz; }

  function zwei(n) { return (n < 10 ? '0' : '') + n; }
  function uhr(ts, mitSekunden) {
    var d = new Date(ts * 1000);
    return zwei(d.getHours()) + ':' + zwei(d.getMinutes()) + (mitSekunden ? ':' + zwei(d.getSeconds()) : '');
  }
  function dauer(s) { s = Math.max(0, s); return Math.floor(s / 60) + ':' + zwei(s % 60); }

  // Netzfehler bleibt eine Ablehnung, eine Antwort ohne JSON zeigt ihren
  // HTTP-Status als Code (netz_fehler gibt den Code mit aus).
  function fwAntwort(j) {
    if (!j.ohneAntwort) { return j; }
    if (!j.status) { throw new Error('netz'); }
    return { ok: false, code: 'http_' + j.status };
  }

  function api(aktion, daten) {
    var w = wurzel();
    if (!w) { return Promise.reject(new Error('kein_popup')); }
    // msno: das Gateway, dessen Tunnel gemeint ist (mehrere Gateways je Standort).
    return FMApi.post('fernwartung-api.php', { site: w.getAttribute('data-fw-site'),
      msno: parseInt(w.getAttribute('data-fw-msno') || '0', 10) || 0, aktion: aktion, daten: daten || {} },
      w.getAttribute('data-fw-csrf') || '').then(fwAntwort);
  }

  // --- Abfragen -------------------------------------------------------

  function wartet() { return !!zustand && (zustand.zustand === 'oeffnet' || zustand.zustand === 'schliesst'); }

  // Im Hintergrund-Tab nicht abfragen (Serveroptimierung M13); beim
  // Zurueckkehren sofort.
  var abfrageVerpasst = false;
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden && abfrageVerpasst) { abfrageVerpasst = false; abfragen(); }
  });

  function planen() {
    clearTimeout(timer);
    if (!document.querySelector('[data-fw-knopf]')) { return; }
    timer = setTimeout(function () {
      if (document.hidden) { abfrageVerpasst = true; return; }
      abfragen();
    }, (popupOffen() || wartet()) ? SCHNELL_MS : LANGSAM_MS);
  }

  function abfragen() {
    if (!wurzel()) { planen(); return; }
    api('zustand').then(function (r) {
      if (r && r.ok) { annehmen(r.data); }
    }, function () {}).then(planen);
  }

  function annehmen(z) {
    zustand = z;
    if (typeof z.jetzt === 'number') { versatz = z.jetzt - Math.floor(Date.now() / 1000); }
    standZeit = Date.now();
    if (istGw()) { gwSitzungPruefen(z); }
    zeigen();
  }

  // --- Anzeige --------------------------------------------------------

  function knoepfeZeigen() {
    var z = zustand ? zustand.zustand : 'aus';
    var aktiv = z === 'offen' || z === 'schliesst';
    Array.prototype.forEach.call(document.querySelectorAll('[data-fw-knopf]'), function (k) {
      k.classList.toggle('fm-fw-knopf-aktiv', aktiv);
      k.classList.toggle('fm-fw-knopf-wartet', z === 'oeffnet' || z === 'schliesst');
      k.setAttribute('data-fw-zustand', z);
      var t = k.querySelector('[data-fw-knopf-text]');
      if (t) { t.textContent = T(aktiv ? 'knopf_aktiv' : 'knopf'); }
    });
  }

  function teilZeigen(name) {
    Array.prototype.forEach.call(document.querySelectorAll('[data-fw-teil]'), function (t) {
      t.hidden = t.getAttribute('data-fw-teil') !== name;
    });
  }

  function fehlerZeigen() {
    var box = q('[data-fw-fehler]');
    if (!box) { return false; }
    var text = '', zeile = '';
    var gelb = false;
    if (eigenerFehler !== '') {
      text = eigenerFehler;
    } else if (zustand && zustand.fehler && zustand.fehler.ts !== fehlerWeg) {
      text = zustand.fehler.text;
      zeile = uhr(zustand.fehler.ts, false) + ' \u00b7 ' + zustand.fehler.code;
      gelb = zustand.fehler.code === 'keine_rueckmeldung';
    } else if (gwEnde !== '') {
      // Gateway: Ende einer Sitzung, die dieses Popup offen gesehen hat
      text = gwEnde;
      gelb = true;
    }
    q('[data-fw-fehler-text]').textContent = text;
    q('[data-fw-fehler-zeit]').textContent = zeile;
    box.classList.toggle('fm-fw-fehler-gelb', gelb);
    box.hidden = text === '';
    return text !== '';
  }

  function startenFreigeben() {
    var k = fuss('[data-fw-starten]'), pw = q('#fm-fw-pw');
    if (k) { k.disabled = beschaeftigt || !pw || pw.value === ''; }
  }

  function schritt(n, text, art, zeit) {
    var li = q('[data-fw-schritt="' + n + '"]');
    if (!li) { return; }
    li.className = 'fm-fw-schritt-' + art;
    li.querySelector('[data-fw-schritt-text]').textContent = text;
    li.querySelector('[data-fw-schritt-zeit]').textContent = zeit;
  }

  function wartenZeigen() {
    var z = zustand, schliessen = z.zustand === 'schliesst';
    q('[data-fw-warten-titel]').textContent = T(schliessen ? 'warten_schliessen' : 'warten_oeffnen');
    var ab = z.schritte.abgeschickt || 0, geholt = z.schritte.abgeholt || 0, n = jetzt();
    if (beschaeftigt) {
      // Noch im Browser: Challenge holen, Schluessel ableiten, abschicken.
      schritt(1, T('schritt_abgeschickt'), 'laeuft', '');
      schritt(2, T('schritt_abgeholt'), 'offen', '');
      schritt(3, T(schliessen ? 'schritt_beendet' : 'schritt_aufbau'), 'offen', '');
    } else if (geholt) {
      schritt(1, T('schritt_abgeschickt'), 'fertig', uhr(ab, true));
      schritt(2, T('schritt_abgeholt'), 'fertig', uhr(geholt, true));
      schritt(3, T(schliessen ? 'schritt_beendet' : 'schritt_aufbau'), 'laeuft', dauer(n - geholt));
    } else {
      schritt(1, T('schritt_abgeschickt'), 'fertig', uhr(ab, true));
      schritt(2, T('schritt_abgeholt'), 'laeuft', dauer(n - ab));
      schritt(3, T(schliessen ? 'schritt_beendet' : 'schritt_aufbau'), 'offen', '');
    }
    // Der Balken laeuft nur, solange der Server antwortet - haengt die
    // Abfrage, bleibt er stehen (sichtbar: nicht abgestuerzt, sondern
    // ohne Verbindung).
    var balken = q('[data-fw-balken]');
    if (balken) { balken.classList.toggle('fm-fw-balken-steht', Date.now() - standZeit > STILLSTAND_S * 1000); }
  }

  function geoeffnetText(z) {
    if (!z.geoeffnet) { return ''; }
    var d = new Date(z.geoeffnet * 1000), heute = new Date();
    return (d.toDateString() === heute.toDateString() ? '' : zwei(d.getDate()) + '.' + zwei(d.getMonth() + 1) + '. ')
      + uhr(z.geoeffnet, false) + (z.von ? ' \u00b7 ' + z.von : '');
  }

  function offenZeigen() {
    var z = zustand, a = q('[data-fw-link]'), u = q('[data-fw-unterbrochen]');
    if (a) { a.href = z.url; a.textContent = z.url; }
    // Eine dauerhafte Verbindung kann Tage alt sein - dann mit Datum.
    q('[data-fw-geoeffnet]').textContent = geoeffnetText(z);
    var rest = Math.max(0, Math.round((z.ablauf - jetzt()) / 60));
    q('[data-fw-ablauf]').textContent = z.dauerhaft ? T('nicht_dauerhaft')
      : (z.ablauf ? uhr(z.ablauf, false) + ' (' + T('noch_min').replace('%d', String(rest)) + ')' : '');
    var warn = q('[data-fw-offen-dauerhaft]'), kopf = q('[data-fw-offen-kopf]');
    if (warn) { warn.hidden = !z.dauerhaft; }
    if (kopf) { kopf.hidden = !!z.dauerhaft; }
    if (u) { u.hidden = !z.unterbrochen; }
  }

  function zeigen() {
    knoepfeZeigen();
    if (!wurzel()) { return; }
    var z = beschaeftigt && zustand && zustand.zustand === 'aus' ? 'oeffnet' : (zustand ? zustand.zustand : 'aus');
    var teil = z === 'offen' ? 'offen' : ((z === 'oeffnet' || z === 'schliesst') && zustand ? 'warten' : 'start');
    if (beschaeftigt && teil === 'start') { teil = 'warten'; }
    teilZeigen(teil);
    var mitFehler = fehlerZeigen();
    // Eine Hinweiszeile oben: blau (6 Stunden) oder, mit dem Schalter
    // "dauerhaft", gelb. Ein Fehler verdraengt beide.
    var dauerhaft = !!(q('#fm-fw-dauerhaft') && q('#fm-fw-dauerhaft').checked);
    Array.prototype.forEach.call(document.querySelectorAll('[data-fw-hinweis]'), function (h) {
      h.hidden = mitFehler || h.getAttribute('data-fw-hinweis') !== (dauerhaft ? 'dauerhaft' : 'info');
    });

    var starten = fuss('[data-fw-starten]'), beenden = fuss('[data-fw-beenden]'), zu = fuss('[data-fw-schliessen]');
    var sitzungKnopf = fuss('[data-fw-sitzung]');
    if (sitzungKnopf) { sitzungKnopf.hidden = teil !== 'offen'; }
    if (starten) {
      starten.hidden = teil !== 'start';
      var st = starten.querySelector('[data-fw-starten-text]');
      if (st) { st.textContent = mitFehler ? T('erneut') : T('starten'); }
    }
    if (beenden) { beenden.hidden = teil !== 'offen'; beenden.disabled = beschaeftigt; }
    if (zu) { zu.hidden = teil !== 'warten' && teil !== 'offen'; }
    startenFreigeben();

    if (teil === 'warten' && zustand) { zustand.schritte = zustand.schritte || {}; wartenZeigen(); }
    if (teil === 'offen') { offenZeigen(); }
  }

  // Sekundentakt fuer die laufenden Zeiten im Warten-Teil.
  function tick() {
    if (popupOffen() && zustand && wartet()) { wartenZeigen(); }
    if (popupOffen() && zustand && zustand.zustand === 'offen') { offenZeigen(); }
  }

  // --- Aktionen -------------------------------------------------------

  function fehlerSetzen(text) { eigenerFehler = text; zeigen(); }

  function challenge() {
    return api('challenge').then(function (r) {
      if (!r || !r.ok || !r.data || !r.data.nonce) { throw new Error(r && r.code ? r.code : 'challenge'); }
      // ts aus der Serverzeit (Ablauf der Challenge minus 300 s), nicht aus
      // der Uhr des Browsers: der Agent verwirft Auftraege, deren ts mehr als
      // 5 Minuten von seiner Zeit abweicht.
      return { nonce: r.data.nonce, ts: r.data.expires - 300 };
    });
  }

  function auftragFertig(r) {
    beschaeftigt = false;
    if (r && r.ok) {
      fehlerWeg = -1;
      annehmen(r.data);
    } else {
      fehlerSetzen(T('netz_fehler').replace('%s', r && r.code ? r.code : '?'));
    }
    planen();
  }

  function oeffnen() {
    // Die Challenge-Antwort rechnet der Agent mit SEINER Kennung - beim ersten
    // Gateway dieselbe wie die des Standorts, bei weiteren eine eigene.
    var pwFeld = q('#fm-fw-pw'), site = wurzel().getAttribute('data-fw-geraet') || wurzel().getAttribute('data-fw-site');
    var pw = pwFeld ? pwFeld.value : '';
    if (pw === '' || beschaeftigt) { return; }
    if (!window.FMTunnel || !window.FMTunnel.sichererKontextVorhanden()) { fehlerSetzen(T('kein_https')); return; }
    // Gateway: der Tab muss im Klick aufgehen, sonst blockiert ihn der Browser
    if (istGw()) { tabOeffnen(true); }
    beschaeftigt = true;
    eigenerFehler = '';
    zustand = zustand || { zustand: 'aus', schritte: {} };
    zustand.fehler = null;
    zeigen();
    challenge().then(function (c) {
      return window.FMTunnel.ableiten(pw, site).then(function (k) {
        if (istGw()) { gwK = k; gwKVon = site; kSenden(); }
        return window.FMTunnel.antwort(k, c.nonce, site, c.ts, istGw() ? 'rpc_open' : 'tunnel_open');
      }).then(function (antwort) {
        var sw = q('#fm-fw-dauerhaft');
        return api('oeffnen', { nonce: c.nonce, ts: c.ts, antwort: antwort, dauerhaft: !!(sw && sw.checked) });
      });
    }).then(function (r) {
      if (r && r.ok && pwFeld) { pwFeld.value = ''; }
      var sw2 = q('#fm-fw-dauerhaft');
      if (r && r.ok && sw2) { sw2.checked = false; }
      auftragFertig(r);
    }, function (e) {
      auftragFertig({ ok: false, code: e && e.message ? e.message : 'netz' });
    });
  }

  function beenden() {
    if (beschaeftigt) { return; }
    beschaeftigt = true;
    eigenerFehler = '';
    zeigen();
    // Das Gateway beendet der Server selbst (kein Auftrag, keine Challenge).
    (istGw() ? api('schliessen') : challenge().then(function (c) {
      return api('schliessen', { nonce: c.nonce, ts: c.ts });
    })).then(auftragFertig, function (e) {
      auftragFertig({ ok: false, code: e && e.message ? e.message : 'netz' });
    });
  }

  // --- Gateway: Sitzung im eigenen Tab (Spec 15) ----------------------

  // Endet eine Sitzung, die dieses Popup offen gesehen hat, nennt die
  // Fehlerzeile den Grund (ausser beim eigenen Beenden).
  function gwSitzungPruefen(z) {
    if (z.zustand === 'offen' && z.sitzung) { gwSitzung = z.sitzung; gwEnde = ''; return; }
    if (z.zustand !== 'offen' && gwSitzung && z.sitzung === gwSitzung) {
      gwEnde = z.ende && z.ende !== 'manuell' ? (z.ende_text || z.ende) : '';
      gwSitzung = 0;
    }
  }

  function tabAdresse() {
    var r = wurzel();
    return 'fernwartung-sitzung.php?site=' + encodeURIComponent(r.getAttribute('data-fw-site') || '')
      + '&msno=' + (parseInt(r.getAttribute('data-fw-msno') || '0', 10) || 0);
  }
  function tabName() {
    var r = wurzel();
    return ('fm-fw-' + (r.getAttribute('data-fw-site') || '') + '-' + (r.getAttribute('data-fw-msno') || '0')).replace(/[^A-Za-z0-9_-]/g, '_');
  }

  // "Sitzung oeffnen": einen offenen Tab nur nach vorn holen (nicht neu
  // laden), sonst oeffnen. Beim Start (neu) immer neu laden - ein Tab der
  // vorigen Sitzung zeigt sonst weiter "beendet".
  function tabOeffnen(neu) {
    var t = null;
    try { t = window.open('', tabName()); } catch (x) { t = null; }
    if (!t) { return null; }
    try { if (neu || !t.location.href || t.location.href === 'about:blank') { t.location.href = tabAdresse(); } } catch (x) { /* fremd: lassen */ }
    try { t.focus(); } catch (x) { /* Browser entscheidet */ }
    return t;
  }

  function kNachricht() {
    var r = wurzel();
    var b = '', i;
    for (i = 0; i < gwK.length; i++) { b += String.fromCharCode(gwK[i]); }
    return { fm: 'k', site: r.getAttribute('data-fw-site'), msno: parseInt(r.getAttribute('data-fw-msno') || '0', 10) || 0, k: btoa(b) };
  }

  // K an den Tab, wenn er schon offen ist (sonst fragt er selbst nach)
  function kSenden() {
    if (!gwK) { return; }
    var t = null;
    try { t = window.open('', tabName()); } catch (x) { t = null; }
    try {
      if (t && t.location.href && t.location.href !== 'about:blank') { t.postMessage(kNachricht(), location.origin); }
      else if (t) { t.close(); }
    } catch (x) { /* fremd */ }
  }

  // Der Tab fragt nach K (beim Laden und beim Oeffnen der Sitzung)
  window.addEventListener('message', function (e) {
    var d = e.data || {}, r = wurzel();
    if (d.fm !== 'k-bitte' || e.origin !== location.origin || !gwK || !r || !istGw()) { return; }
    if (d.site !== r.getAttribute('data-fw-site') || d.msno !== (parseInt(r.getAttribute('data-fw-msno') || '0', 10) || 0)) { return; }
    var geraet = r.getAttribute('data-fw-geraet') || r.getAttribute('data-fw-site');
    if (gwKVon !== geraet) { return; }
    if (e.source) { e.source.postMessage(kNachricht(), location.origin); }
  });

  // --- Passwort Tresor ------------------------------------------------

  function passwortEintragen(pw) {
    var f = q('#fm-fw-pw');
    if (!f) { return; }
    f.value = pw;
    var m = q('[data-fw-master]');
    if (m) { m.hidden = true; }
    var mf = q('#fm-fw-master');
    if (mf) { mf.value = ''; }
    eigenerFehler = '';
    zeigen();
  }

  function kryptoLaden() {
    if (window.FMVault) { return Promise.resolve(); }
    return new Promise(function (ok, fehl) {
      var s = document.createElement('script');
      s.src = wurzel().getAttribute('data-fw-krypto');
      s.onload = function () { ok(); };
      s.onerror = function () { fehl(new Error('krypto')); };
      document.head.appendChild(s);
    });
  }

  function ausTresor() {
    // Ist der Reiter "Passwort Tresor" in diesem Tab entsperrt, liefert er
    // das Passwort direkt (vault-ui.js).
    if (window.FMVaultUi && window.FMVaultUi.tunnelPasswort) {
      var pw = window.FMVaultUi.tunnelPasswort();
      if (typeof pw === 'string' && pw !== '') { passwortEintragen(pw); return; }
    }
    var m = q('[data-fw-master]');
    if (m) {
      m.hidden = false;
      var f = q('#fm-fw-master');
      if (f) { f.focus(); }
    }
  }

  function entsperren() {
    var f = q('#fm-fw-master'), w = wurzel();
    if (!f || f.value === '' || beschaeftigt) { return; }
    var master = f.value, site = w.getAttribute('data-fw-site'), tresor = null, eintraege = [];
    kryptoLaden().then(function () {
      return FMApi.post('vault.php', { site: site, aktion: 'lesen', daten: {} }, w.getAttribute('data-fw-csrf') || '');
    }).then(function (r) {
      if (!r || !r.ok || !r.data || !r.data.tresor) { throw new Error('tresor'); }
      tresor = r.data.tresor;
      eintraege = r.data.eintraege || [];
      return window.FMVault.entsperren(master, tresor).then(function (ring) { return ring; }, function () { throw new Error('passwort'); });
    }).then(function (ring) {
      return window.FMVault.pruefen(ring, tresor, site).then(function (ok) {
        if (!ok) { throw new Error('tresor'); }
        return Promise.all(eintraege.map(function (e) {
          return window.FMVault.oeffnen(ring, e.cipher).then(function (t) {
            try { return JSON.parse(t); } catch (x) { return null; }
          }, function () { return null; });
        }));
      });
    }).then(function (klar) {
      // Zuerst das Tunnel-Passwort DIESES Gateways (Eintrag "tunnel" beim
      // ersten, "tunnel<Nummer>" bei weiteren); nur beim ersten Gateway ohne
      // eigenen Eintrag ersatzweise irgendeins (Bestand).
      var key = w.getAttribute('data-fw-tunnelkey') || 'tunnel', i;
      for (i = 0; i < klar.length; i++) {
        if (eintraege[i] && eintraege[i].entry_key === key && klar[i] && klar[i].typ === 'tunnel' && klar[i].pass) {
          passwortEintragen(String(klar[i].pass)); return;
        }
      }
      if (key === 'tunnel') {
        for (i = 0; i < klar.length; i++) {
          if (klar[i] && klar[i].typ === 'tunnel' && klar[i].pass) { passwortEintragen(String(klar[i].pass)); return; }
        }
      }
      fehlerSetzen(T('tresor_kein_eintrag'));
    }).catch(function (e) {
      fehlerSetzen(T(e && e.message === 'passwort' ? 'tresor_falsch' : 'tresor_fehler'));
    });
  }

  // --- Ereignisse -----------------------------------------------------

  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.closest) { return; }
    if (t.closest('[data-fw-knopf]')) {
      // Das Oeffnen selbst erledigt [data-modal-oeffnen] (fm.js).
      eigenerFehler = '';
      var pw = q('#fm-fw-pw'), mf = q('#fm-fw-master'), m = q('[data-fw-master]'), sw = q('#fm-fw-dauerhaft');
      if (pw) { pw.value = ''; }
      if (sw) { sw.checked = false; }
      if (mf) { mf.value = ''; }
      if (m) { m.hidden = true; }
      zeigen();
      abfragen();
      return;
    }
    if (t.closest('[data-fw-starten]')) { oeffnen(); return; }
    if (t.closest('[data-fw-sitzung]')) { tabOeffnen(); return; }
    if (t.closest('[data-fw-beenden]')) { beenden(); return; }
    if (t.closest('[data-fw-tresor]')) { ausTresor(); return; }
    if (t.closest('[data-fw-entsperren]')) { entsperren(); return; }
    if (t.closest('[data-fw-fehler-zu]')) {
      if (eigenerFehler !== '') { eigenerFehler = ''; } else if (zustand && zustand.fehler && zustand.fehler.ts !== fehlerWeg) {
        fehlerWeg = zustand.fehler.ts;
      } else { gwEnde = ''; }
      zeigen();
      return;
    }
    var kopieren = t.closest('[data-fw-kopieren]');
    if (kopieren && zustand && zustand.url && navigator.clipboard) {
      navigator.clipboard.writeText(zustand.url).then(function () {
        kopieren.classList.add('fm-btn-icon-ok');
        setTimeout(function () { kopieren.classList.remove('fm-btn-icon-ok'); }, 500);
      }, function () {});
    }
  });

  document.addEventListener('input', function (ev) {
    if (ev.target && ev.target.id === 'fm-fw-pw') { startenFreigeben(); }
  });
  document.addEventListener('change', function (ev) {
    if (ev.target && ev.target.id === 'fm-fw-dauerhaft') { zeigen(); }
  });

  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter' || !ev.target) { return; }
    if (ev.target.id === 'fm-fw-pw') { ev.preventDefault(); oeffnen(); }
    if (ev.target.id === 'fm-fw-master') { ev.preventDefault(); entsperren(); }
  });

  function start() {
    var k = document.querySelector('[data-fw-knopf]');
    if (!k) { return; }
    var z = k.getAttribute('data-fw-zustand');
    if (z === 'oeffnet' || z === 'schliesst') { abfragen(); } else { planen(); }
    if (ticker === null) { ticker = setInterval(tick, 1000); }
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
