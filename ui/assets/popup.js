/*
 * Popup-Bausteine (Spec 2026-09-29-popup-redesign): Reiter, Umschalter,
 * abhaengige Felder, Fussknopf-Sperre und Namenspruefung fuer ALLE Popups.
 * Alles per Delegation am document - <main> wird alle 15 s ersetzt, eine
 * gemerkte Referenz zeigte danach ins Leere. Reine Logik (bedingung,
 * nameStimmt) ist ohne DOM ladbar und in tests/js/popup.test.mjs geprueft.
 *
 * Markup-Vertrag (erzeugt von FM\Ui\Popup):
 *   data-pop-wenn="feld=a,b" | "feld!=a" | "feld"  Zeile nur sichtbar, wenn wahr
 *   data-pop-sperre="..."                          Felder darin gesperrt, wenn wahr
 *   data-pop-pflicht (Feld), data-pop-absenden (Knopf), data-pop-geaendert (Knopf)
 *   data-pop-name + data-pop-soll                  Namenspruefung der Loeschabfrage
 *   data-pop-reiter / -reiter-inhalt / -nur-reiter ="gruppe:key"
 *   data-pop-segment="<id des Hidden-Felds>" + data-wert
 * "feld" ist die ID eines Elements im selben Popup; eine Checkbox liest '1'/''.
 */
(function (global) {
  'use strict';

  function bedingung(ausdruck, lese) {
    var s = String(ausdruck), ungleich = s.indexOf('!=') >= 0;
    var teil = ungleich ? s.split('!=') : s.split('=');
    var feld = teil[0].trim(), wert = lese(feld);
    if (wert === null || wert === undefined) { return false; }
    if (teil.length === 1) { return wert !== ''; }
    var liste = teil.slice(1).join('=').split(',').map(function (x) { return x.trim(); });
    var drin = liste.indexOf(String(wert)) >= 0;
    return ungleich ? !drin : drin;
  }

  function nameStimmt(eingabe, soll) {
    var s = String(soll || '').trim();
    return s !== '' && String(eingabe || '').trim() === s;
  }

  // Folgen der Loeschabfrage aus den Vorlagen (Reihenfolge der Vorlagen):
  // mit %d (oder "Einzahl|Mehrzahl") nur bei Anzahl > 0, ohne %d immer -
  // ausser die Anzahl zum Schluessel ist ausdruecklich 0 (z.B.
  // "Hintergrundbild" ohne Bild). Bei genau 1 gilt der Teil vor dem "|".
  function folgenTexte(vorlagen, zahlen) {
    var out = [];
    zahlen = zahlen || {};
    Object.keys(vorlagen || {}).forEach(function (k) {
      var v = String(vorlagen[k]), n = zahlen[k], teile = v.split('|');
      if (v.indexOf('%d') >= 0 || teile.length > 1) {
        if (typeof n === 'number' && n > 0) {
          v = teile.length > 1 ? (n === 1 ? teile[0] : teile[1]) : v;
          out.push(v.replace('%d', String(n)));
        }
      } else if (n !== 0) {
        out.push(v);
      }
    });
    return out;
  }

  // "Der Standort „{name}“ ..." -> [vor, name, nach]; der Name wird fett
  // als eigener Knoten eingesetzt, nie per innerHTML.
  function nameEinsetzen(vorlage, name) {
    var v = String(vorlage), i = v.indexOf('{name}');
    if (i < 0) { return [v, '', '']; }
    return [v.slice(0, i), String(name), v.slice(i + 6)];
  }

  /*
   * Meldung im Popup setzen (Popup::meldung()): der Text geht in das <span>,
   * damit das Schliessen-Kreuz daneben stehen bleibt. Leerer Text blendet
   * aus. art (danger, info, ok, warn) tauscht nur die Farbklasse.
   */
  function meldung(el, text, art) {
    if (!el) { return; }
    var s = el.querySelector('span');
    if (s) { s.textContent = text || ''; } else { el.textContent = text || ''; }
    if (art) {
      var k = String(el.className || '').split(/\s+/).filter(function (c) {
        return c !== '' && !/^fm-banner-(danger|info|ok|warn)$/.test(c);
      });
      k.push('fm-banner-' + art);
      el.className = k.join(' ');
    }
    el.hidden = !text;
  }

  // Zeichenvorrat des Zufallspassworts: ohne 0/O, 1/l/I, die man beim
  // Abtippen verwechselt. 64 Zeichen, 20 Stellen = 120 Bit.
  var PASSWORT_ZEICHEN = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_.!?#%+';

  /*
   * Zufallspasswort aus PASSWORT_ZEICHEN. Gleichverteilt ohne Modulo-
   * Verzerrung: Werte ab dem groessten Vielfachen der Vorratsgroesse unter
   * 2^32 werden verworfen (wie zufallsindex() in vault-einrichten.js).
   */
  function zufallsPasswort(laenge, krypto) {
    var c = krypto || global.crypto || (typeof crypto !== 'undefined' ? crypto : null);
    var n = PASSWORT_ZEICHEN.length, grenze = Math.floor(4294967296 / n) * n;
    var puffer = new Uint32Array(1), s = '';
    while (s.length < laenge) {
      c.getRandomValues(puffer);
      if (puffer[0] < grenze) { s += PASSWORT_ZEICHEN.charAt(puffer[0] % n); }
    }
    return s;
  }

  /*
   * Popups ohne Seitenneuaufbau (Nutzerwunsch 2026-09-30): ein POST-Formular
   * in einem Popup geht per fetch() an dieselbe Herkunft, die Antwort
   * tauscht fm.js ein (seiteAusHtml()). Formulare in der Seite und GET
   * bleiben normale Seitenwechsel; data-voll-laden erzwingt einen.
   * f: {methode, aktion (absolute URL), imPopup, vollLaden}
   */
  function perFetch(f, seitenUrl) {
    if (String(f.methode || '').toLowerCase() !== 'post' || !f.imPopup || f.vollLaden) { return false; }
    try {
      return new URL(f.aktion, seitenUrl).origin === new URL(seitenUrl).origin;
    } catch (e) {
      return false;
    }
  }

  // Bleibt die Antwort (nach Weiterleitungen) auf derselben Seite? Nur
  // Herkunft und Pfad zaehlen: settings.php rendert nach einem POST ohne
  // Abfrage, die Seite selbst traegt ?tab=...
  function gleicheSeite(antwortUrl, seitenUrl) {
    try {
      var a = new URL(antwortUrl, seitenUrl), s = new URL(seitenUrl);
      return a.origin === s.origin && a.pathname === s.pathname;
    } catch (e) {
      return false;
    }
  }

  // Nach dem Tausch laufen Skripte neu, eingebettete Daten
  // (application/json) und Vorlagen nicht.
  function ausfuehrbar(typ) {
    var t = String(typ || '').toLowerCase();
    return t === '' || t === 'text/javascript' || t === 'application/javascript';
  }

  // Schliesst ein Klick das Popup? art: 'kreuz' (Kreuz, Abbrechen) oder
  // 'hintergrund'; hat(attr) fragt ein Attribut des Overlays ab.
  // data-modal-gesperrt (Update-Lauf): nur der eigene Knopf.
  // data-modal-nur-kreuz (Masterpasswort beim neuen Standort): ein
  // versehentlicher Klick neben das Popup verwirft die Eingaben nicht.
  function schliesstPerKlick(art, hat) {
    if (hat('data-modal-gesperrt')) { return false; }
    return art === 'kreuz' || !hat('data-modal-nur-kreuz');
  }

  var api = { bedingung: bedingung, nameStimmt: nameStimmt, folgenTexte: folgenTexte, nameEinsetzen: nameEinsetzen, meldung: meldung,
    zufallsPasswort: zufallsPasswort, PASSWORT_ZEICHEN: PASSWORT_ZEICHEN,
    perFetch: perFetch, gleicheSeite: gleicheSeite, ausfuehrbar: ausfuehrbar, schliesstPerKlick: schliesstPerKlick };
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
  if (typeof document === 'undefined') { return; }

  function karte(el) { return el && el.closest ? el.closest('.fm-modal-karte') : null; }
  function perId(root, id) {
    var el = document.getElementById(id);
    return el && root.contains(el) ? el : null;
  }
  function wertVon(root, id) {
    var el = perId(root, id);
    if (!el) { return null; }
    if (el.type === 'checkbox') { return el.checked ? '1' : ''; }
    return String(el.value);
  }
  // Ein Feld zaehlt als sichtbar, solange es nicht ausgeblendet ist - ein
  // gerade nicht gewaehlter Reiter blendet es nicht aus: ein leeres
  // Pflichtfeld im Reiter nebenan sperrt das Absenden trotzdem.
  function sichtbar(el, root) {
    for (var n = el; n && n !== root; n = n.parentNode) {
      if (n.hidden && !(n.hasAttribute && n.hasAttribute('data-pop-reiter-inhalt'))) { return false; }
    }
    return true;
  }
  function felder(root) { return root.querySelectorAll('input, select, textarea'); }
  function stand(f) { return f.type === 'checkbox' || f.type === 'radio' ? String(f.checked) : String(f.value); }

  function sperreAbsenden(root) {
    var aus = false;
    Array.prototype.forEach.call(root.querySelectorAll('[data-pop-pflicht]'), function (f) {
      if (sichtbar(f, root) && !f.disabled && String(f.value).trim() === '') { aus = true; }
    });
    Array.prototype.forEach.call(root.querySelectorAll('[data-pop-name]'), function (f) {
      if (sichtbar(f, root) && !nameStimmt(f.value, f.getAttribute('data-pop-soll'))) { aus = true; }
    });
    Array.prototype.forEach.call(root.querySelectorAll('[data-pop-absenden]'), function (k) {
      var gesperrt = aus;
      if (!gesperrt && k.hasAttribute('data-pop-geaendert')) {
        gesperrt = !Array.prototype.some.call(felder(root), function (f) {
          return f.hasAttribute('data-pop-start') && f.getAttribute('data-pop-start') !== stand(f);
        });
      }
      k.disabled = gesperrt;
    });
  }

  function auswerten(root) {
    if (!root) { return; }
    var lese = function (id) { return wertVon(root, id); };
    Array.prototype.forEach.call(root.querySelectorAll('[data-pop-wenn]'), function (z) {
      z.hidden = !bedingung(z.getAttribute('data-pop-wenn'), lese);
    });
    Array.prototype.forEach.call(root.querySelectorAll('[data-pop-sperre]'), function (z) {
      var zu = bedingung(z.getAttribute('data-pop-sperre'), lese);
      var ziele = /^(INPUT|SELECT|TEXTAREA|BUTTON)$/.test(z.tagName) ? [z] : z.querySelectorAll('input, select, textarea, button');
      Array.prototype.forEach.call(ziele, function (f) { f.disabled = zu; });
    });
    sperreAbsenden(root);
  }

  function schnappschuss(root) {
    Array.prototype.forEach.call(felder(root), function (f) { f.setAttribute('data-pop-start', stand(f)); });
  }

  function reiterZeigen(knopf) {
    var root = karte(knopf), ziel = knopf.getAttribute('data-pop-reiter'), gruppe = ziel.split(':')[0];
    if (!root) { return; }
    Array.prototype.forEach.call(root.querySelectorAll('[data-pop-reiter^="' + gruppe + ':"]'), function (k) {
      var an = k.getAttribute('data-pop-reiter') === ziel;
      k.setAttribute('aria-selected', an ? 'true' : 'false');
      k.tabIndex = an ? 0 : -1;
    });
    ['data-pop-reiter-inhalt', 'data-pop-nur-reiter'].forEach(function (a) {
      Array.prototype.forEach.call(root.querySelectorAll('[' + a + '^="' + gruppe + ':"]'), function (b) {
        b.hidden = b.getAttribute(a).split(',').indexOf(ziel) < 0;
      });
    });
    auswerten(root);
  }

  // Setzt einen Umschalter von aussen (Seitenskript beim Fuellen).
  function segmentSetzen(root, id, wert) {
    var feld = perId(root, id);
    if (!feld) { return; }
    feld.value = wert;
    Array.prototype.forEach.call(root.querySelectorAll('[data-pop-segment="' + id + '"]'), function (b) {
      b.setAttribute('aria-pressed', b.getAttribute('data-wert') === String(wert) ? 'true' : 'false');
    });
  }

  document.addEventListener('click', function (ev) {
    var k = ev.target.closest ? ev.target.closest('[data-pop-reiter], [data-pop-segment]') : null;
    if (!k || k.disabled) { return; }
    if (k.hasAttribute('data-pop-reiter')) { reiterZeigen(k); return; }
    var id = k.getAttribute('data-pop-segment'), root = karte(k), feld = root ? perId(root, id) : null;
    if (!feld) { return; }
    segmentSetzen(root, id, k.getAttribute('data-wert'));
    feld.dispatchEvent(new Event('change', { bubbles: true }));
  });

  // Auge an einem Passwortfeld: [data-pop-auge="<id>"] deckt auf und zu.
  document.addEventListener('click', function (ev) {
    var k = ev.target.closest ? ev.target.closest('[data-pop-auge]') : null;
    if (!k) { return; }
    var f = document.getElementById(k.getAttribute('data-pop-auge'));
    if (f) { f.type = f.type === 'password' ? 'text' : 'password'; }
  });

  // Schliessen (Kreuz, Abbrechen, Klick auf den Hintergrund) fuer jede
  // fm-pop-Karte. Seitenskripte, die ihr Popup selbst verdrahten, stoert
  // das nicht: ein zweites hidden = true aendert nichts. "Mein Konto" laedt
  // beim Schliessen neu (fm.js) und bleibt deshalb aussen vor.
  document.addEventListener('click', function (ev) {
    var o = ev.target.closest ? ev.target.closest('.fm-modal-overlay') : null;
    if (!o || o.id === 'fm-eigenes-konto-modal' || !o.querySelector('.fm-modal-karte.fm-pop')) { return; }
    var art = ev.target === o ? 'hintergrund'
      : (ev.target.closest('[data-modal-schliessen]') && o.contains(ev.target) ? 'kreuz' : '');
    if (art && schliesstPerKlick(art, function (a) { return o.hasAttribute(a); })) {
      o.hidden = true;
    }
  });

  // Wuerfel an einem Passwortfeld: data-pop-zufall="<passwort-id>,<wiederholung-id>"
  // traegt ein Zufallspasswort in beide Felder ein und zeigt sie
  // unmaskiert. Das input-Ereignis weckt Staerkepruefung und Pflichtfelder.
  document.addEventListener('click', function (ev) {
    var k = ev.target.closest ? ev.target.closest('[data-pop-zufall]') : null;
    if (!k) { return; }
    var pw = zufallsPasswort(20);
    k.getAttribute('data-pop-zufall').split(',').forEach(function (id) {
      var f = document.getElementById(id.trim());
      if (!f) { return; }
      f.value = pw;
      f.type = 'text';
      f.dispatchEvent(new Event('input', { bubbles: true }));
    });
  });

  // Kreuz einer Popup-Meldung: nur ausblenden, nicht entfernen - das Feld
  // wird beim naechsten Fehler wieder gebraucht.
  document.addEventListener('click', function (ev) {
    var k = ev.target.closest ? ev.target.closest('.fm-pop-meldung .fm-banner-close') : null;
    if (k) { k.closest('.fm-pop-meldung').hidden = true; }
  });

  // Pfeiltasten in der Reiterleiste (role="tablist").
  document.addEventListener('keydown', function (ev) {
    var k = ev.target;
    if (!k || !k.hasAttribute || !k.hasAttribute('data-pop-reiter') || (ev.key !== 'ArrowLeft' && ev.key !== 'ArrowRight')) { return; }
    var alle = Array.prototype.slice.call(k.parentNode.querySelectorAll('[data-pop-reiter]'));
    var i = alle.indexOf(k) + (ev.key === 'ArrowRight' ? 1 : -1);
    var n = alle[(i + alle.length) % alle.length];
    n.focus();
    reiterZeigen(n);
    ev.preventDefault();
  });

  // Enter in einem kleinen Formular (Popup::formularKlein ohne eigenes
  // method/action): Der Browser schickte sonst das <form> per GET an die
  // eigene Adresse, ohne deren Query (id/site) - "Standort unbekannt", die
  // Eingabe war weg. Stattdessen den Knopf im Fuss ausloesen, wenn er frei ist.
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f || !f.classList || !f.classList.contains('fm-pop-felder') || f.hasAttribute('method') || f.hasAttribute('action')) { return; }
    ev.preventDefault();
    var k = karte(f);
    var knopf = k ? k.querySelector('[data-pop-absenden]') : null;
    if (knopf && !knopf.disabled) { knopf.click(); }
  }, true);

  ['input', 'change'].forEach(function (typ) {
    document.addEventListener(typ, function (ev) { auswerten(karte(ev.target)); });
  });

  // Beim Sichtbarwerden eines Popups: Schnappschuss und Auswertung. Der
  // Beobachter laeuft nach dem Skript, das das Popup gefuellt und geoeffnet
  // hat - Werte, die per .value gesetzt wurden, sind dann schon da.
  new MutationObserver(function (liste) {
    liste.forEach(function (m) {
      var o = m.target;
      if (o.classList && o.classList.contains('fm-modal-overlay') && !o.hidden) {
        // Ein per Wuerfel aufgedecktes Passwortfeld ist beim naechsten
        // Oeffnen wieder maskiert.
        Array.prototype.forEach.call(o.querySelectorAll('[data-pop-zufall]'), function (w) {
          w.getAttribute('data-pop-zufall').split(',').forEach(function (id) {
            var f = document.getElementById(id.trim());
            if (f && f.type === 'text') { f.type = 'password'; }
          });
        });
        var k = o.querySelector('.fm-modal-karte');
        if (k) { schnappschuss(k); auswerten(k); }
      }
    });
  }).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['hidden'] });

  document.addEventListener('DOMContentLoaded', function () {
    Array.prototype.forEach.call(document.querySelectorAll('.fm-modal-overlay:not([hidden]) .fm-modal-karte'), function (k) {
      schnappschuss(k);
      auswerten(k);
    });
  });

  /*
   * Fuellt eine Loeschabfrage (FM\Ui\Popup::loeschabfrage) vor dem Oeffnen:
   * Frage mit fettem Namen, Folgen aus den Vorlagen und o.zahlen, Soll der
   * Namenspruefung. Oeffnen bleibt Sache des Aufrufers.
   */
  function loeschabfrageFuellen(modal, o) {
    if (!modal) { return; }
    o = o || {};
    var name = String(o.name || '');
    var frage = modal.querySelector('[data-pop-frage]');
    if (frage && frage.hasAttribute('data-vorlage')) {
      var t = nameEinsetzen(frage.getAttribute('data-vorlage'), name);
      frage.textContent = '';
      frage.appendChild(document.createTextNode(t[0]));
      if (t[1] !== '') {
        var b = document.createElement('b');
        b.textContent = t[1];
        frage.appendChild(b);
      }
      frage.appendChild(document.createTextNode(t[2]));
    }
    var liste = modal.querySelector('[data-pop-folgen]');
    if (liste) {
      var vorlagen = {};
      try { vorlagen = JSON.parse(liste.getAttribute('data-vorlagen') || '{}'); } catch (e) { vorlagen = {}; }
      var texte = folgenTexte(vorlagen, o.zahlen);
      liste.textContent = '';
      texte.forEach(function (x) {
        var li = document.createElement('li');
        li.textContent = x;
        liste.appendChild(li);
      });
      liste.hidden = texte.length === 0;
    }
    var label = modal.querySelector('[data-pop-name-label]');
    if (label) { label.textContent = String(label.getAttribute('data-vorlage') || '').replace('{name}', name); }
    var feld = modal.querySelector('[data-pop-name]');
    if (feld) {
      feld.setAttribute('data-pop-soll', name);
      feld.value = '';
    }
    var meldung = modal.querySelector('[data-pop-meldung]');
    if (meldung) { meldung.hidden = true; }
    var k = modal.querySelector('.fm-modal-karte');
    if (k) { auswerten(k); }
  }

  /*
   * Fragt ueber eine Loeschabfrage nach und ruft weiter() nach dem Klick auf
   * die Aktion. Der Knopf-Listener haengt einmal je Popup; weiter() wechselt
   * mit jedem Aufruf.
   */
  function bestaetigen(modal, o, weiter) {
    if (!modal) { return; }
    loeschabfrageFuellen(modal, o);
    modal._popWeiter = weiter;
    var ja = modal.querySelector('[data-pop-absenden]');
    if (ja && !ja._popVerdrahtet) {
      ja._popVerdrahtet = true;
      ja.addEventListener('click', function () {
        var f = modal._popWeiter;
        modal._popWeiter = null;
        modal.hidden = true;
        if (f) { f(); }
      });
    }
    modal.hidden = false;
  }

  // Knoepfe mit data-pop-bestaetigen="<id der Loeschabfrage>" (ersetzt das
  // fruehere onclick="return confirm(...)"): der erste Klick fragt nach,
  // nach der Bestaetigung laeuft derselbe Klick unveraendert durch.
  document.addEventListener('click', function (ev) {
    var k = ev.target.closest ? ev.target.closest('[data-pop-bestaetigen]') : null;
    if (!k) { return; }
    if (k.getAttribute('data-pop-bestaetigt') === '1') {
      k.removeAttribute('data-pop-bestaetigt');
      return;
    }
    ev.preventDefault();
    ev.stopImmediatePropagation();
    bestaetigen(document.getElementById(k.getAttribute('data-pop-bestaetigen')),
      { name: k.getAttribute('data-pop-bestaetigen-name') || '' }, function () {
        k.setAttribute('data-pop-bestaetigt', '1');
        k.click();
      });
  }, true);

  api.bestaetigen = bestaetigen;
  api.loeschabfrageFuellen = loeschabfrageFuellen;
  api.auswerten = auswerten;
  api.schnappschuss = schnappschuss;
  api.sperreAbsenden = sperreAbsenden;
  api.reiterZeigen = reiterZeigen;
  api.segmentSetzen = segmentSetzen;
  global.FMPopup = api;
})(typeof window !== 'undefined' ? window : this);
