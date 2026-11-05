(function (global) {
    'use strict';

    function schluessel(b, o) { return b + '|' + o; }
    function zaehlen(m) { return Object.keys(m).length; }
    function liste(m) { return Object.keys(m).map(function (k) { return m[k]; }); }

    function Auswahl() {
        this.hinzu = {};
        this.weg = {};
        this.basis = 0;
        this.max = null;
    }

    Auswahl.prototype.anzahl = function () {
        return this.basis + zaehlen(this.hinzu) - zaehlen(this.weg);
    };

    Auswahl.prototype.gewaehltJetzt = function (k, gespeichert) {
        if (this.hinzu[k]) { return true; }
        if (this.weg[k]) { return false; }
        return !!gespeichert;
    };

    Auswahl.prototype.setzen = function (k, eintrag, an, gespeichert) {
        if (!!an === !!gespeichert) {
            delete this.hinzu[k];
            delete this.weg[k];
            return { ok: true, code: '' };
        }
        if (an) {
            if (this.max !== null && this.max !== undefined && this.anzahl() >= this.max) {
                return { ok: false, code: 'chart_grenze' };
            }
            delete this.weg[k];
            this.hinzu[k] = eintrag;
        } else {
            delete this.hinzu[k];
            this.weg[k] = eintrag;
        }
        return { ok: true, code: '' };
    };

    Auswahl.prototype.offen = function () {
        return zaehlen(this.hinzu) + zaehlen(this.weg) > 0;
    };

    Auswahl.prototype.leeren = function () {
        this.hinzu = {};
        this.weg = {};
    };

    Auswahl.prototype.schnappschuss = function () {
        var h = {}, w = {}, self = this;
        Object.keys(this.hinzu).forEach(function (k) { h[k] = self.hinzu[k]; });
        Object.keys(this.weg).forEach(function (k) { w[k] = self.weg[k]; });
        return { hinzu: h, weg: w };
    };

    Auswahl.prototype.bestaetigen = function (snap) {
        var self = this, plus = 0, minus = 0;
        Object.keys(snap.hinzu).forEach(function (k) {
            if (self.hinzu[k]) { delete self.hinzu[k]; plus++; }
        });
        Object.keys(snap.weg).forEach(function (k) {
            if (self.weg[k]) { delete self.weg[k]; minus++; }
        });
        this.basis += plus - minus;
    };

    function standEpoch(stand, epoch) {
        var e = Number(epoch);
        if (e > 0) { return Math.floor(e); }
        if (!stand) { return 0; }
        var s = String(stand);
        var ms = Date.parse(s);
        if (isNaN(ms)) { ms = Date.parse(s.replace(' ', 'T')); }
        return isNaN(ms) ? 0 : Math.floor(ms / 1000);
    }

    function wertMitEinheit(zahlText, einheit) {
        if (zahlText === null || zahlText === undefined || zahlText === '') { return ''; }
        return String(zahlText) + (einheit ? '\u00a0' + einheit : '');
    }

    var Logik = {
        schluessel: schluessel, liste: liste, zaehlen: zaehlen, standEpoch: standEpoch,
        wertMitEinheit: wertMitEinheit, Auswahl: Auswahl
    };
    global.FMSystemwerteLogik = Logik;
    if (typeof module !== 'undefined' && module.exports) { module.exports = Logik; }

    var doc = global.document;
    if (!doc || !doc.getElementById) { return; }

    function starten() {
    var wurzel = doc.getElementById('fm-charts-auswahl');
    if (!wurzel || wurzel.getAttribute('data-gestartet') === '1') { return; }
    wurzel.setAttribute('data-gestartet', '1');
    var T = {};
    try { T = JSON.parse(wurzel.getAttribute('data-texte') || '{}'); } catch (e) { T = {}; }
    var site = wurzel.getAttribute('data-site');

    var alleMs = wurzel.getAttribute('data-msno-alle') === '1';
    var msno = alleMs ? null : parseInt(wurzel.getAttribute('data-msno'), 10);
    var csrf = wurzel.getAttribute('data-csrf');
    var darfAendern = wurzel.getAttribute('data-edit') === '1';
    var istInhaber = wurzel.getAttribute('data-inhaber') === '1';
    var iconAnfordern = wurzel.getAttribute('data-icon-anfordern') || '';
    var iconWarten = wurzel.getAttribute('data-icon-warten') || '';

    var SEITE = 300;
    var NACH = 100;
    var ABFRAGE_MS = 10000;
    var ABFRAGE_MAX = 100;
    var WARTE_MAX_MS = 720000;
    var SUCH_MS = 300;

    var daten = null;
    var ui = {};
    var auswahl = new Auswahl();
    var filter = { q: '', raum: '', kat: '', typ: '', aktiv: '', visu: '', wert: '', msno: '' };
    var sortierung = { sort: 'bezeichnung', dir: 'asc' };
    var geladen = 0, gesamt = 0, laufend = 0;
    var wartend = {};
    var zellen = {};
    var reihen = {};
    var unterwegs = {};

    var baugruppen = {};

    var offeneGruppe = null;
    var timer = null, suchTimer = null, gesperrtGezeigt = false, abfrageLaeuft = false, speicherLaeuft = false;

    function fmt(text) {
        var a = Array.prototype.slice.call(arguments, 1);
        var i = 0;
        return String(text).replace(/%s/g, function () { return a[i++]; });
    }

    function el(tag, klasse, text) {
        var e = doc.createElement(tag);
        if (klasse) { e.className = klasse; }
        if (text !== undefined && text !== null) { e.textContent = text; }
        return e;
    }

    function sicht(e, an) {
        if (!e) { return; }
        if (an) { e.removeAttribute('hidden'); } else { e.setAttribute('hidden', 'hidden'); }
    }

    function zeit(ts) {
        if (!ts) { return ''; }
        var d = new Date(ts * 1000);
        function z(n) { return (n < 10 ? '0' : '') + n; }
        var de = doc.documentElement.lang === 'de';
        var tag = de ? (z(d.getDate()) + '.' + z(d.getMonth() + 1) + '.' + d.getFullYear())
                     : (d.getFullYear() + '-' + z(d.getMonth() + 1) + '-' + z(d.getDate()));
        return tag + ' ' + z(d.getHours()) + ':' + z(d.getMinutes());
    }

    function zahl(w) {
        if (w === null || w === undefined) { return ''; }
        return Number(w).toLocaleString(doc.documentElement.lang || undefined, { maximumFractionDigits: 3 });
    }

    function jetzt() { return Date.now ? Date.now() : new Date().getTime(); }

    function geaendertMelden() {
        var e;
        try {
            e = new global.CustomEvent('fm:systemwerte-geaendert');
        } catch (x) {
            e = doc.createEvent('Event');
            e.initEvent('fm:systemwerte-geaendert', false, false);
        }
        doc.dispatchEvent(e);
    }

    function anruf(aktion, nutzdaten) {
        return fetch('charts-auswahl.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify({ site: site, aktion: aktion, daten: nutzdaten })

        }).then(function (r) { return r.json(); }).catch(function () {
            return { ok: false, code: 'antwort', data: {} };
        });
    }

    function meldung(text, fehler) {
        ui.meldung.textContent = '';
        ui.meldung.className = 'fm-charts-meldung' + (text ? (fehler ? ' fm-banner fm-banner-danger' : ' fm-banner fm-banner-info') : '');
        if (!text) { return; }
        ui.meldung.appendChild(doc.createTextNode(text));
        var knopf = el('button', 'fm-banner-close');
        knopf.type = 'button';
        knopf.setAttribute('aria-label', T.meldung_schliessen);

        var tpl = doc.getElementById('fm-icon-x');
        knopf.innerHTML = tpl ? tpl.innerHTML : '&times;';
        knopf.addEventListener('click', function () { meldung(''); });
        ui.meldung.appendChild(knopf);
    }

    function fehlertext(code) {
        return T['fehler_' + code] || T.fehler_ungueltig || code;
    }

    function ch(name) { return wurzel.querySelector('[data-ch="' + name + '"]'); }

    function zaehler() {
        var max = daten ? daten.max_werte : null;
        var n = auswahl.anzahl();
        if (max === null || max === undefined) {
            ui.zaehler.textContent = fmt(T.zaehler_unbegrenzt, n);
            return;
        }
        ui.zaehler.textContent = fmt(T.zaehler, n, max) + (n >= max && T.zaehler_voll ? ' ' + T.zaehler_voll : '');
    }

    function grenzeAnwenden() {
        var max = auswahl.max;
        var voll = (max !== null && max !== undefined && auswahl.anzahl() >= max);
        Object.keys(reihen).forEach(function (k) {

            if (unterwegs[k]) { return; }
            var r = reihen[k];
            if (r.cb.checked) { return; }
            r.cb.disabled = !darfAendern || voll;
            r.cb.title = (darfAendern && voll) ? T.grenze_voll_hinweis : '';
        });
    }

    function optionen(select, werte, namen) {
        while (select.options.length > 1) { select.remove(1); }
        werte.forEach(function (w) {
            var o = el('option', null, (namen && namen[w]) ? namen[w] : w);
            o.value = w;
            select.appendChild(o);
        });
    }

    function aktivSetzen(tr, an) {
        tr.classList.toggle('fm-row-ok', !!an);
    }

    function wertFarbeSetzen(tr, hervorheben) {
        tr.classList.toggle('fm-row-warn', !!hervorheben);
    }

    function wertZelle(td, z) {
        var k = schluessel(z.b, z.o);
        td.textContent = '';
        td.removeAttribute('title');
        wertFarbeSetzen(td.parentNode, !!z.angefordert || (z.wert !== null && z.wert !== undefined));
        if (z.angefordert) {

            if (!wartend[k]) {
                wartend[k] = z.angefordert_at ? Number(z.angefordert_at) * 1000 : jetzt();
            }
            if (darfAendern) { td.appendChild(anfordernKnopf(td, z, true)); }
            return;
        }
        delete wartend[k];
        if (z.wert !== null && z.wert !== undefined) {
            td.appendChild(doc.createTextNode(wertMitEinheit(zahl(z.wert), z.einheit)));
            if (z.wert_ts) { td.title = zeit(z.wert_ts); }
            return;
        }

        if (z.wert_status === 1) {
            td.appendChild(el('span', 'fm-charts-wert-leer', T.wert_nicht_lesbar));
        }
        if (!darfAendern) { return; }
        td.appendChild(anfordernKnopf(td, z, false));
    }

    function anfordernKnopf(td, z, wartet) {
        var b = el('button', 'fm-btn-icon-aktion fm-btn-sekundaer');
        b.type = 'button';
        if (wartet) {
            b.disabled = true;
            b.setAttribute('aria-label', T.wert_wartet);
            b.title = T.wert_angefordert_hinweis;
            b.innerHTML = iconWarten;
            return b;
        }

        b.className += ' fm-icon-gespiegelt';
        b.setAttribute('aria-label', T.anfordern);
        b.title = T.anfordern_hinweis;
        b.innerHTML = iconAnfordern;
        b.addEventListener('click', function () {
            b.disabled = true;

            anruf('wert_anfordern', { msno: z.msno, b: z.b, o: z.o }).then(function (a) {
                if (!a.ok) {
                    b.disabled = false;
                    meldung(fehlertext(a.code), true);
                    return;
                }
                meldung('');
                z.angefordert = true;
                wertZelle(td, z);
                abfragen();
            });
        });
        return b;
    }

    function abfragen() {
        if (timer !== null || !zaehlen(wartend)) { return; }
        timer = global.setInterval(nachfragen, ABFRAGE_MS);
    }

    function stoppen() {
        if (timer !== null) {
            global.clearInterval(timer);
            timer = null;
        }
    }

    function nachfragen() {
        if (!doc.body || !doc.body.contains(wurzel)) { stoppen(); return; }

        if (abfrageLaeuft) { return; }
        var nun = jetzt();
        var frage = [];
        Object.keys(wartend).forEach(function (k) {
            if (nun - wartend[k] > WARTE_MAX_MS) {

                delete wartend[k];
                if (zellen[k]) {
                    zellen[k].z.angefordert = false;
                    wertZelle(zellen[k].td, zellen[k].z);
                }
                return;
            }
            if (frage.length < ABFRAGE_MAX) { frage.push(k); }
        });
        if (!frage.length) { stoppen(); return; }
        abfrageLaeuft = true;

        var d = { schluessel: frage };
        if (!alleMs) { d.msno = msno; }
        anruf('werte', d).then(function (a) {
            abfrageLaeuft = false;
            if (!doc.body || !doc.body.contains(wurzel)) { stoppen(); return; }

            if (a.ok) {
                var w = (a.data && a.data.werte) ? a.data.werte : {};
                Object.keys(w).forEach(function (k) {
                    var e = zellen[k];
                    if (!e) { delete wartend[k]; return; }
                    e.z.wert = w[k].wert;
                    e.z.wert_ts = w[k].wert_ts;
                    e.z.wert_status = w[k].wert_status;
                    e.z.angefordert = w[k].angefordert;
                    e.z.angefordert_at = w[k].angefordert_at;
                    wertZelle(e.td, e.z);
                });
            }
            if (!zaehlen(wartend)) { stoppen(); }
        });
    }

    function filterDaten() {
        var d = {};
        Object.keys(filter).forEach(function (k) {
            if (filter[k] === '') { return; }

            d[k === 'msno' ? 'msno_filter' : k] = filter[k];
        });
        return d;
    }

    function gefiltertAktiv() {
        return Object.keys(filterDaten()).length > 0;
    }

    function sucheAnfrage(offset, limit) {
        var d = filterDaten();

        if (!alleMs) { d.msno = msno; }
        d.offset = offset; d.limit = limit; d.sort = sortierung.sort; d.dir = sortierung.dir;
        return anruf('suche', d);
    }

    function stammdaten(d) {

        if (d.nicht_mehr_da === undefined && daten && daten.nicht_mehr_da) { d.nicht_mehr_da = daten.nicht_mehr_da; }
        daten = d;
        auswahl.basis = d.anzahl;
        auswahl.max = (d.max_werte === null || d.max_werte === undefined) ? null : d.max_werte;
    }

    function neuLaden() {
        var stand = ++laufend;
        sucheAnfrage(0, SEITE).then(function (a) {
            if (stand !== laufend) { return; }
            if (!a.ok) { meldung(fehlertext(a.code), true); return; }
            stammdaten(a.data);
            hilfeText();
            gesperrtHinweis();
            zaehler();
            var sichtbar = zustandZeigen(daten.zustand);
            stoppen();
            wartend = {};
            zellen = {};
            reihen = {};
            unterwegs = {};
            baugruppen = {};
            offeneGruppe = null;
            ui.tbody.textContent = '';
            geladen = 0;
            gesamt = sichtbar ? daten.gesamt : 0;
            if (sichtbar) { zeilenAnhaengen(daten.zeilen); }
            mehrZeigen();
            if (daten.offset === 0) { extra(); }
            abfragen();
        });
    }

    function mehrLaden() {
        var knopf = ch('mehr-laden');
        if (knopf.disabled) { return; }
        var stand = laufend;
        knopf.disabled = true;
        sucheAnfrage(geladen, NACH).then(function (a) {
            knopf.disabled = false;
            if (stand !== laufend) { return; }
            if (!a.ok) { meldung(fehlertext(a.code), true); return; }
            stammdaten(a.data);

            gesamt = a.data.gesamt;
            zeilenAnhaengen(a.data.zeilen);
            mehrZeigen();
            zaehler();
            abfragen();
        });
    }

    function mehrZeigen() {
        var rest = gesamt - geladen;

        sicht(ch('mehr'), !(gesamt === 0 || (rest <= 0 && gesamt <= SEITE)));
        ch('anzeige').textContent = fmt(T.anzeige, geladen, gesamt);
        sicht(ch('mehr-laden'), rest > 0);
        sicht(ch('enger'), rest > 0);
    }

    function baustainZeileErzeugen(z) {
        var tr = el('tr', 'fm-baustein-zeile');

        if (alleMs) { tr.appendChild(el('td', 'fm-col-msno', String(z.msno))); }
        var tdCb = el('td');
        var cb = el('input');
        cb.type = 'checkbox';
        cb.disabled = true;
        tdCb.appendChild(cb);
        tr.appendChild(tdCb);
        var tdPfeil = el('td', 'fm-devicebaum-pfeil');
        var pfeil = el('button', 'fm-devicebaum-toggle');
        pfeil.type = 'button';
        pfeil.setAttribute('aria-expanded', 'false');
        pfeil.setAttribute('aria-label', T.baustein_aufklappen);
        pfeil.innerHTML = '&#9656;';
        tdPfeil.appendChild(pfeil);
        tr.appendChild(tdPfeil);
        tr.appendChild(el('td', 'fm-col-bezeichnung', z.name));
        tr.appendChild(el('td', 'fm-col-beschreibung', z.beschr || ''));
        tr.appendChild(el('td', 'fm-col-raum', z.raum || ''));
        tr.appendChild(el('td', 'fm-col-kategorie', z.kat || ''));
        var typZelle = el('td', 'fm-col-typ', z.typ_name || z.typ || '');
        if (z.typ_name && z.typ_name !== z.typ) { typZelle.title = z.typ; }
        tr.appendChild(typZelle);
        tr.appendChild(el('td'));
        tr.appendChild(el('td'));
        var gruppe = { tr: tr, cb: cb, pfeil: pfeil, kinder: [], offen: false };
        tr.addEventListener('click', function () {
            if (gruppe.offen) { baumSchliessen(gruppe); } else { baumOeffnen(gruppe); }
        });
        ui.tbody.appendChild(tr);
        return gruppe;
    }

    function baumOeffnen(gruppe) {
        gruppe.offen = true;
        gruppe.pfeil.setAttribute('aria-expanded', 'true');
        gruppe.kinder.forEach(function (k) { if (reihen[k]) { reihen[k].tr.hidden = false; } });
    }

    function baumSchliessen(gruppe) {
        gruppe.offen = false;
        gruppe.pfeil.setAttribute('aria-expanded', 'false');
        gruppe.kinder.forEach(function (k) { if (reihen[k]) { reihen[k].tr.hidden = true; } });
    }

    function baustainAktivAktualisieren(gruppe) {
        var aktiv = gruppe.kinder.some(function (k) { return reihen[k] && reihen[k].cb.checked; });
        var wurde = gruppe.cb.checked;
        gruppe.cb.checked = aktiv;
        gruppe.cb.classList.toggle('fm-checkbox-abgeleitet', aktiv);
        if (aktiv && !wurde) { baumOeffnen(gruppe); }
    }

    function ausgangsZeileErzeugen(z, k, gruppe) {
        var tr = el('tr', gruppe ? 'fm-baustein-kind' : '');
        if (gruppe) { tr.hidden = !gruppe.offen; }

        if (alleMs) { tr.appendChild(el('td', 'fm-col-msno', gruppe ? '' : String(z.msno))); }
        var td = el('td');
        var cb = el('input');
        cb.type = 'checkbox';
        cb.checked = auswahl.gewaehltJetzt(k, z.gewaehlt);
        cb.disabled = !darfAendern;
        cb.addEventListener('change', function () {

            var r = auswahl.setzen(k, { b: z.b, o: z.o, msno: z.msno }, cb.checked, !!z.gewaehlt);
            if (!r.ok) {
                cb.checked = false;
                meldung(fehlertext(r.code), true);
                return;
            }

            aktivSetzen(tr, cb.checked);
            if (gruppe) { baustainAktivAktualisieren(gruppe); }
            meldung('');
            zaehler();

            speichernAuto();
        });
        reihen[k] = { cb: cb, z: z, tr: tr };
        td.appendChild(cb);
        tr.appendChild(td);

        tr.appendChild(el('td'));
        aktivSetzen(tr, cb.checked);

        tr.addEventListener('click', function (ev) {
            if (cb.disabled || ev.target === cb) { return; }
            if (ev.target.closest && ev.target.closest('button, a, input, select, label')) { return; }
            cb.checked = !cb.checked;
            cb.dispatchEvent(new Event('change', { bubbles: true }));
        });
        if (gruppe) {

            var nameZelle = el('td', 'fm-col-bezeichnung');
            var reihe = el('span', 'fm-baustein-name-kind-reihe');
            var pfeilSvg = el('span', 'fm-baustein-pfeil-zeichen');
            pfeilSvg.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
                + 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
                + '<path d="M7 4v10h9"/><path d="M13 10l4 4-4 4"/></svg>';
            reihe.appendChild(pfeilSvg);
            reihe.appendChild(el('span', 'fm-baustein-name-kind-text', z.name));
            nameZelle.appendChild(reihe);
            tr.appendChild(nameZelle);
            tr.appendChild(el('td', 'fm-col-beschreibung'));
            tr.appendChild(el('td', 'fm-col-raum'));
            tr.appendChild(el('td', 'fm-col-kategorie'));
            tr.appendChild(el('td', 'fm-col-typ'));
        } else {
            tr.appendChild(el('td', 'fm-col-bezeichnung', z.name));
            tr.appendChild(el('td', 'fm-col-beschreibung', z.beschr || ''));
            tr.appendChild(el('td', 'fm-col-raum', z.raum || ''));
            tr.appendChild(el('td', 'fm-col-kategorie', z.kat || ''));
            var typZelle = el('td', 'fm-col-typ', z.typ_name || z.typ || '');
            if (z.typ_name && z.typ_name !== z.typ) { typZelle.title = z.typ; }
            tr.appendChild(typZelle);
        }

        var ausgangZelle = el('td', gruppe ? 'fm-baustein-einzug' : null, z.o);
        if (z.text) { ausgangZelle.title = z.text + ' (' + z.o + ')'; }
        tr.appendChild(ausgangZelle);
        var wz = el('td', 'fm-charts-wert');
        tr.appendChild(wz);
        zellen[k] = { z: z, td: wz };
        wertZelle(wz, z);
        ui.tbody.appendChild(tr);
        if (gruppe) {
            gruppe.kinder.push(k);
            baustainAktivAktualisieren(gruppe);
        }
    }

    function gruppeAbschliessen(offen) {
        var gefiltert = gefiltertAktiv();
        if (offen.zeilen.length === 1 && !gefiltert) {
            var z = offen.zeilen[0];
            ausgangsZeileErzeugen(z, schluessel(z.b, z.o), null);
            return;
        }
        var gruppe = baustainZeileErzeugen(offen.zeilen[0]);
        baugruppen[offen.b] = gruppe;
        offen.zeilen.forEach(function (z) { ausgangsZeileErzeugen(z, schluessel(z.b, z.o), gruppe); });
        if (gefiltert) { baumOeffnen(gruppe); }
    }

    function zeilenAnhaengen(zeilen) {
        zeilen.forEach(function (z) {

            if (offeneGruppe && (offeneGruppe.msno !== z.msno || offeneGruppe.b !== z.b)) {
                gruppeAbschliessen(offeneGruppe);
                offeneGruppe = null;
            }
            if (!offeneGruppe) { offeneGruppe = { msno: z.msno, b: z.b, zeilen: [] }; }
            offeneGruppe.zeilen.push(z);
        });
        geladen += zeilen.length;

        if (offeneGruppe && geladen >= gesamt) {
            gruppeAbschliessen(offeneGruppe);
            offeneGruppe = null;
        }
        grenzeAnwenden();
    }

    function zustandZeigen(zustand) {
        var text = zustand === 'kein_projekt' ? T.kein_projekt
                 : zustand === 'bauen_laeuft' ? T.bauen_laeuft
                 : zustand === 'parse' ? T.projekt_parse
                 : zustand === 'zuordnung' ? T.zuordnung

                 : zustand === 'leer' ? T.leer : '';
        ch('leer-text').textContent = text;
        sicht(ch('leer'), text !== '');
        var sichtbar = (zustand === 'aktuell' || zustand === 'zuordnung');
        sicht(ch('inhalt'), sichtbar);
        return sichtbar;
    }

    function filterFelder() { return wurzel.querySelectorAll('[data-ch-filter]'); }

    function filterName(feld) {
        var n = feld.getAttribute('data-ch-filter');
        return n === 'suche' ? 'q' : n;
    }

    function filterUebernehmen() {
        Array.prototype.forEach.call(filterFelder(), function (feld) {
            var k = filterName(feld);
            if (Object.prototype.hasOwnProperty.call(filter, k)) { filter[k] = feld.value.trim(); }
        });
        neuLaden();
    }

    function sortSetzen(th) {
        var k = th.getAttribute('data-ch-sort');
        var dir;
        if (sortierung.sort === k) {
            dir = sortierung.dir === 'asc' ? 'desc' : 'asc';
        } else {

            dir = (k === 'wert') ? 'desc' : 'asc';
        }
        sortierung = { sort: k, dir: dir };
        sortPfeile();
        neuLaden();
    }

    function sortPfeile() {
        Array.prototype.forEach.call(wurzel.querySelectorAll('[data-ch-sort]'), function (th) {
            if (th.getAttribute('data-ch-sort') === sortierung.sort) {
                th.setAttribute('data-sort-dir', sortierung.dir);
            } else {
                th.removeAttribute('data-sort-dir');
            }
        });
    }

    function verdrahtenFilter() {
        Array.prototype.forEach.call(filterFelder(), function (feld) {
            if (feld.getAttribute('data-ch-filter') === 'suche') {
                feld.addEventListener('input', function () {
                    if (suchTimer !== null) { global.clearTimeout(suchTimer); }
                    var eigener = global.setTimeout(function () {

                        if (suchTimer !== eigener) { return; }
                        suchTimer = null;
                        if (!doc.body || !doc.body.contains(wurzel)) { return; }
                        filterUebernehmen();
                    }, SUCH_MS);
                    suchTimer = eigener;
                });
            } else {
                feld.addEventListener('change', filterUebernehmen);
            }
        });

        Array.prototype.forEach.call(wurzel.querySelectorAll('[data-ch-reset]'), function (knopf) {
            knopf.addEventListener('click', function () {
                var ziel = knopf.getAttribute('data-ch-reset');
                Array.prototype.forEach.call(filterFelder(), function (feld) {
                    var istSuche = feld.getAttribute('data-ch-filter') === 'suche';
                    if ((ziel === 'suche') === istSuche) { feld.value = ''; }
                });
                filterUebernehmen();
            });
        });
        Array.prototype.forEach.call(wurzel.querySelectorAll('[data-ch-sort]'), function (th) {
            th.addEventListener('click', function () { sortSetzen(th); });
        });
        sortPfeile();
    }

    function speicherTeil() {
        var ersterSchluessel = Object.keys(auswahl.hinzu)[0];
        var ersterEintrag = ersterSchluessel !== undefined ? auswahl.hinzu[ersterSchluessel] : undefined;
        if (ersterEintrag === undefined) {
            ersterSchluessel = Object.keys(auswahl.weg)[0];
            ersterEintrag = ersterSchluessel !== undefined ? auswahl.weg[ersterSchluessel] : undefined;
        }
        if (ersterEintrag === undefined) { return null; }
        var zielMsno = ersterEintrag.msno;
        var h = {}, w = {};
        Object.keys(auswahl.hinzu).forEach(function (k) { if (auswahl.hinzu[k].msno === zielMsno) { h[k] = auswahl.hinzu[k]; } });
        Object.keys(auswahl.weg).forEach(function (k) { if (auswahl.weg[k].msno === zielMsno) { w[k] = auswahl.weg[k]; } });
        return { msno: zielMsno, hinzu: h, weg: w };
    }

    function speichernAuto() {
        if (speicherLaeuft || !auswahl.offen()) { return; }
        var snap = speicherTeil();
        if (!snap) { return; }
        var betroffen = Object.keys(snap.hinzu).concat(Object.keys(snap.weg));
        speicherLaeuft = true;
        betroffen.forEach(function (k) { unterwegs[k] = true; if (reihen[k]) { reihen[k].cb.disabled = true; } });
        anruf('speichern', { msno: snap.msno, hinzu: liste(snap.hinzu), weg: liste(snap.weg) }).then(function (a) {
            speicherLaeuft = false;
            betroffen.forEach(function (k) { delete unterwegs[k]; });
            if (!a.ok) {

                Object.keys(snap.hinzu).forEach(function (k) {
                    delete auswahl.hinzu[k];
                    if (reihen[k]) { reihen[k].cb.checked = false; }
                    if (reihen[k] && reihen[k].z) { aktivSetzen(reihen[k].cb.closest('tr'), false); }
                });
                Object.keys(snap.weg).forEach(function (k) {
                    delete auswahl.weg[k];
                    if (reihen[k]) { reihen[k].cb.checked = true; }
                    if (reihen[k] && reihen[k].z) { aktivSetzen(reihen[k].cb.closest('tr'), true); }
                });
                meldung(fehlertext(a.code), true);
            } else {
                auswahl.bestaetigen(snap);
                Object.keys(snap.hinzu).forEach(function (k) { if (reihen[k] && reihen[k].z) { reihen[k].z.gewaehlt = true; } });
                Object.keys(snap.weg).forEach(function (k) { if (reihen[k] && reihen[k].z) { reihen[k].z.gewaehlt = false; } });
                if (daten && daten.nicht_mehr_da) {
                    var vorher = daten.nicht_mehr_da.length;
                    daten.nicht_mehr_da = daten.nicht_mehr_da.filter(function (w) { return !snap.weg[schluessel(w.b, w.o)]; });
                    if (daten.nicht_mehr_da.length !== vorher) { extra(); }
                }
                meldung('');
                geaendertMelden();
            }
            betroffen.forEach(function (k) {
                if (!reihen[k]) { return; }
                reihen[k].cb.disabled = !darfAendern;

                if (reihen[k].z && baugruppen[reihen[k].z.b]) { baustainAktivAktualisieren(baugruppen[reihen[k].z.b]); }
            });
            zaehler();
            grenzeAnwenden();

            speichernAuto();
        });
    }

    function popupOeffnen(modal) {
        window.FMPopup.meldung(modal.querySelector('[data-ch="popup-fehler"]'), '');
        modal.removeAttribute('hidden');
    }

    function popupSchliessen(modal) { modal.setAttribute('hidden', 'hidden'); }

    function popupFehler(modal, text) {
        window.FMPopup.meldung(modal.querySelector('[data-ch="popup-fehler"]'), text);
    }

    function popupVerdrahten(modal) {
        modal.addEventListener('click', function (ev) { if (ev.target === modal) { popupSchliessen(modal); } });
        Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (k) {
            k.addEventListener('click', function () { popupSchliessen(modal); });
        });
    }

    function aktualisieren(modal) {
        var ok = modal.querySelector('[data-ch="aktualisieren-ok"]');
        ok.disabled = true;
        anruf('aktualisieren', { msno: msno }).then(function (a) {
            ok.disabled = false;
            if (a.ok) {
                popupSchliessen(modal);
                meldung(T.aktualisieren_ok, false);
            } else {
                popupFehler(modal, fehlertext(a.code));
            }
        });
    }

    function abwaehlen(modal) {
        var ok = modal.querySelector('[data-ch="abwaehlen-ok"]');
        ok.disabled = true;
        var d = filterDaten();
        if (!alleMs) { d.msno = msno; }
        anruf('alle_abwaehlen', d).then(function (a) {
            ok.disabled = false;
            if (!a.ok) {
                popupFehler(modal, fehlertext(a.code));
                return;
            }

            auswahl.leeren();
            neuLaden();
            popupSchliessen(modal);
            meldung(T.gespeichert, false);
            geaendertMelden();
        });
    }

    function werteAktualisieren(btn) {
        btn.disabled = true;

        var d = filterDaten();
        if (!alleMs) { d.msno = msno; }
        anruf('werte_aktualisieren', d).then(function (a) {
            btn.disabled = false;
            if (!a.ok) {
                meldung(fehlertext(a.code), true);
                return;
            }
            var text = fmt(T.werte_aktualisieren_ok, a.data.angefordert);
            if (a.data.uebersprungen > 0) {
                text += ' ' + fmt(T.werte_aktualisieren_grenze, a.data.uebersprungen);
            }
            meldung(text, false);
            neuLaden();
            abfragen();
        });
    }

    function popups() {
        var m1 = wurzel.querySelector('#fm-charts-abwaehlen-modal');
        var m2 = wurzel.querySelector('#fm-charts-aktualisieren-modal');
        if (m1) {
            popupVerdrahten(m1);
            ch('abwaehlen').addEventListener('click', function () {

                var n = (daten && daten.aktiv_anzahl !== undefined) ? daten.aktiv_anzahl : 0;
                if (window.FMPopup) { window.FMPopup.loeschabfrageFuellen(m1, { name: String(n) }); }
                popupOeffnen(m1);
            });
            m1.querySelector('[data-ch="abwaehlen-ok"]').addEventListener('click', function () { abwaehlen(m1); });
        }
        if (m2) {
            popupVerdrahten(m2);

            Array.prototype.forEach.call(wurzel.querySelectorAll('[data-ch-aktualisieren]'), function (k) {
                k.addEventListener('click', function () { popupOeffnen(m2); });
            });
            m2.querySelector('[data-ch="aktualisieren-ok"]').addEventListener('click', function () { aktualisieren(m2); });
        }
        var wa = ch('werte-aktualisieren');
        if (wa) { wa.addEventListener('click', function () { werteAktualisieren(wa); }); }
    }

    function grenzenBlock() {
        var box = el('div', 'fm-charts-grenzen');
        box.appendChild(el('h4', null, T.grenzen_titel));
        var felder = {};

        var g = daten.grenzen || {};
        var eigen = daten.standort_grenzen || {};
        [['max_werte', T.grenze_max], ['detail_tage', T.grenze_detail], ['stunden_tage', T.grenze_stunden]].forEach(function (f) {
            var lb = el('label', 'fm-charts-grenze');
            lb.appendChild(el('span', null, f[1] + ' '));
            var inp = el('input');
            inp.type = 'number';
            inp.min = '0';

            inp.value = (eigen[f[0]] === null || eigen[f[0]] === undefined) ? '' : String(eigen[f[0]]);
            inp.placeholder = (g[f[0]] === null || g[f[0]] === undefined) ? '0' : String(g[f[0]]);
            felder[f[0]] = inp;
            lb.appendChild(inp);
            box.appendChild(lb);
        });
        function senden(werte) {
            anruf('grenzen', { werte: werte }).then(function (a) {
                meldung(a.ok ? T.grenzen_gespeichert : fehlertext(a.code), !a.ok);

                if (a.ok) { neuLaden(); }
            });
        }
        var s = el('button', 'fm-btn', T.grenze_speichern);
        s.type = 'button';
        s.addEventListener('click', function () {

            var werte = {};
            Object.keys(felder).forEach(function (n) {
                var roh = String(felder[n].value).replace(/^\s+|\s+$/g, '');
                if (roh !== '') { werte[n] = parseInt(roh, 10); }
            });
            senden(werte);
        });
        var v = el('button', 'fm-btn fm-btn-sekundaer', T.grenze_vorgabe);
        v.type = 'button';
        v.addEventListener('click', function () { senden({}); });
        box.appendChild(s);
        box.appendChild(v);
        return box;
    }

    function hilfeText() {
        var p = ch('hilfe');
        p.textContent = '';
        var epoch = daten ? standEpoch(daten.katalog_stand, daten.katalog_epoch) : 0;
        if (epoch === 0) {
            p.appendChild(doc.createTextNode(T.hilfe_ohne_datum));
            return;
        }
        var teile = String(T.hilfe).split('%s');
        p.appendChild(doc.createTextNode(teile[0]));
        for (var i = 1; i < teile.length; i++) {
            p.appendChild(el('span', 'fm-charts-katalog-zeit', zeit(epoch)));
            p.appendChild(doc.createTextNode(teile[i]));
        }
    }

    function gesperrtHinweis() {
        if (!daten.gesperrt || gesperrtGezeigt) { return; }
        gesperrtGezeigt = true;
        var g = el('p', 'fm-charts-hinweis', T.gesperrt);

        ch('hilfe').parentNode.insertBefore(g, ch('hilfe').nextSibling);
    }

    function extra() {
        var box = ch('extra');
        box.textContent = '';
        var fehlend = (daten && daten.nicht_mehr_da) ? daten.nicht_mehr_da : [];
        if (fehlend.length) {
            box.appendChild(el('h4', null, T.nicht_mehr_da));
            var ul = el('ul');
            fehlend.forEach(function (w) {
                var k = schluessel(w.b, w.o);
                var li = el('li');
                var lb = el('label');
                var cb = el('input');
                cb.type = 'checkbox';
                cb.checked = auswahl.gewaehltJetzt(k, true);
                cb.disabled = !darfAendern;
                cb.addEventListener('change', function () {

                    var r = auswahl.setzen(k, { b: w.b, o: w.o, msno: w.msno }, cb.checked, true);
                    if (!r.ok) {
                        cb.checked = false;
                        meldung(fehlertext(r.code), true);
                        return;
                    }
                    meldung('');
                    zaehler();
                    speichernAuto();
                });
                reihen[k] = { cb: cb, z: null };
                lb.appendChild(cb);

                lb.appendChild(doc.createTextNode(' ' + w.label + ' (' + w.o + ')' + (alleMs ? ' - ' + fmt(T.msno_kurz, w.msno) : '')));
                li.appendChild(lb);
                ul.appendChild(li);
            });
            box.appendChild(ul);
        }
        if (daten.enterprise && istInhaber && !daten.gesperrt) { box.appendChild(grenzenBlock()); }
    }

    function ersteLadung() {

        ui.meldung = (window.FMMeldungOben ? window.FMMeldungOben(ch('meldung') || document.querySelector('#fm-meldung-oben [data-ch="meldung"]')) : ch('meldung'));
        ui.zaehler = ch('zaehler');
        ui.tbody = wurzel.querySelector('#systemwerte-tabelle tbody');
        verdrahtenFilter();
        popups();
        ch('mehr-laden').addEventListener('click', mehrLaden);

        var od = {};
        if (!alleMs) { od.msno = msno; }
        anruf('optionen', od).then(function (a) {
            if (!a.ok) { return; }
            var felder = alleMs ? ['msno', 'raum', 'kat', 'typ'] : ['raum', 'kat', 'typ'];
            felder.forEach(function (f) {
                var s = wurzel.querySelector('[data-ch-filter="' + f + '"]');
                if (!s) { return; }
                optionen(s, a.data[f] || [], f === 'typ' ? a.data.typ_namen : (f === 'msno' ? a.data.msno_namen : null));

                s.value = filter[f];
                if (s.value !== filter[f]) { filter[f] = s.value; }
            });
        });
        neuLaden();
    }

    var panel = wurzel.closest ? wurzel.closest('.fm-tabpanel') : null;
    var angestossen = false;
    function laden() {
        if (angestossen) { return; }
        angestossen = true;
        ersteLadung();
    }
    if (!panel || panel.classList.contains('fm-tabpanel-active')) {
        laden();
    } else if (global.MutationObserver) {
        var beobachter = new global.MutationObserver(function () {
            if (panel.classList.contains('fm-tabpanel-active')) {
                beobachter.disconnect();
                laden();
            }
        });
        beobachter.observe(panel, { attributes: true, attributeFilter: ['class'] });
    } else {
        laden();
    }
    }

    global.FMSystemwerte = { init: starten };
    starten();
})(typeof window !== 'undefined' ? window : globalThis);
