// Reiter "Alarmmanagement" (Standort, Miniserver, LoxBerry) und der Block
// "Alarmmanagement" in den Standort-Einstellungen. Das Geruest rendert
// FM\Ui\AlarmReiter; hier entstehen Tabellenzeilen, die Dropdowns des
// Regel-Popups und die Empfaengerliste. Alle Aenderungen laufen ueber
// ui/alarm-api.php (FM\Ui\AlarmApi).
//
// Wiederanlauf nach Auto-Reload: fm.js ruft window.FMAlarme.init() aus
// initInhalt() auf (Vorbild window.FMDashboards) - Skripte in einem
// ausgetauschten <main> laufen nicht erneut.
//
// Jeder Wert aus der Datenbank geht ueber textContent; innerHTML nur fuer die
// serverseitig gerenderten <template>-Symbole.
(function (global) {
    'use strict';

    var doc = global.document;

    function zeitText(ts) {
        if (!ts) { return ''; }
        var d = new Date(ts * 1000);
        function z(n) { return (n < 10 ? '0' : '') + n; }
        var de = doc.documentElement.lang === 'de';
        var tag = de ? (z(d.getDate()) + '.' + z(d.getMonth() + 1) + '.' + d.getFullYear())
                     : (d.getFullYear() + '-' + z(d.getMonth() + 1) + '-' + z(d.getDate()));
        return tag + ' ' + z(d.getHours()) + ':' + z(d.getMinutes());
    }

    function format(text) {
        var args = Array.prototype.slice.call(arguments, 1);
        var i = 0;
        return String(text).replace(/%[sd]/g, function () { return i < args.length ? String(args[i++]) : ''; });
    }

    function texteLesen(el) {
        try { return JSON.parse(el.getAttribute('data-texte') || '{}'); } catch (e) { return {}; }
    }

    function symbol(id) {
        var tpl = doc.getElementById(id);
        return tpl ? tpl.innerHTML : '';
    }

    function api(csrf, site, aktion, daten) {
        return FMApi.post('alarm-api.php', { site: site, aktion: aktion, daten: daten || {} }, csrf);
    }

    /** Meldung oben mit Schliessen-Kreuz (Muster bannerSetzen() in schema.js). */
    function bannerSetzen(banner, text, istFehler, T) {
        if (!banner) { return; }
        banner.innerHTML = '';
        var span = doc.createElement('span');
        span.textContent = text || '';
        banner.appendChild(span);
        var zu = doc.createElement('button');
        zu.type = 'button';
        zu.className = 'fm-banner-close';
        zu.innerHTML = symbol('fm-icon-x');
        zu.setAttribute('aria-label', T.meldung_schliessen || '');
        zu.setAttribute('title', T.meldung_schliessen || '');
        zu.addEventListener('click', function () { banner.hidden = true; });
        banner.appendChild(zu);
        banner.className = 'fm-alarm-meldung fm-banner ' + (istFehler ? 'fm-banner-danger' : 'fm-banner-ok');
        banner.hidden = (text || '') === '';
    }

    function fehlerText(T, code) {
        return T['fehler_' + code] || T.fehler_ungueltig || code;
    }

    function option(sel, wert, text) {
        var o = doc.createElement('option');
        o.value = wert;
        o.textContent = text;
        sel.appendChild(o);
        return o;
    }

    /** Titel einer Kopie - hoechstens 190 Zeichen samt Zusatz, sonst lehnte der Server ab. */
    function kopieTitel(titel, zusatz) {
        var max = 190 - Array.from(zusatz).length;
        return Array.from(titel).slice(0, Math.max(0, max)).join('') + zusatz;
    }

    function dauerText(T, s) {
        return s === 0 ? T.sofort : format(T.minuten, Math.round(s / 60));
    }

    function erinnernText(T, s) {
        return s === 0 ? T.nie : format(T.stunden, Math.round(s / 3600));
    }

    function ruheText(T, s) {
        if (s === 0) { return T.keine_ruhe; }
        return s < 3600 ? format(T.minuten, Math.round(s / 60)) : format(T.stunden_kurz, Math.round(s / 3600));
    }

    function init(wurzel) {
        if (wurzel.getAttribute('data-gestartet') === '1') { return; }
        wurzel.setAttribute('data-gestartet', '1');

        var T = texteLesen(wurzel);
        var site = wurzel.getAttribute('data-site');
        var msnoRoh = wurzel.getAttribute('data-msno');
        // Leer = Standort-Ebene, "0" = LoxBerry - keine Wahrheitspruefung.
        var msno = (msnoRoh === null || msnoRoh === '') ? null : parseInt(msnoRoh, 10);
        var csrf = wurzel.getAttribute('data-csrf');
        var darfAendern = wurzel.getAttribute('data-edit') === '1';

        var q = function (sel) { return wurzel.querySelector(sel); };
        var tbody = q('[data-al="tbody"]');
        // Meldung ueber der Reiterleiste (FMMeldungOben, Layout::head()).
        var meldung = (window.FMMeldungOben ? window.FMMeldungOben(q('[data-al="meldung"]') || document.querySelector('#fm-meldung-oben [data-al="meldung"]')) : q('[data-al="meldung"]'));
        var neuKnopf = q('[data-al="neu"]');
        var grenzeHinweis = q('[data-al="grenze"]');
        var listeDaten = { anzahl: 0, max: null };

        function meldungZeigen(text, istFehler) { bannerSetzen(meldung, text, istFehler, T); }
        function ruf(aktion, daten) { return api(csrf, site, aktion, daten); }

        function symbolKnopf(id, titel, klasse) {
            var b = doc.createElement('button');
            b.type = 'button';
            b.className = 'fm-btn-icon-aktion' + (klasse ? ' ' + klasse : '');
            b.setAttribute('aria-label', titel);
            b.title = titel;
            b.innerHTML = symbol(id);
            return b;
        }

        function zustandZelle(z) {
            var td = doc.createElement('td');
            var s = z.zustand || { art: 'ok' };
            var art = z.aktiv ? s.art : 'aus';
            td.setAttribute('data-sort', String(s.ts || 0));
            var span = doc.createElement('span');
            // Ausgeschaltet zeigt keinen Laufzustand: sonst stand bei einer
            // inaktiven Regel "in Ordnung", der Filter fuehrte sie aber unter
            // "Ausgeschaltet".
            if (art === 'aus') {
                span.className = 'fm-alarm-zustand-ok';
                span.textContent = T.filter_aus;
            } else if (s.art === 'ausgeloest') {
                span.className = 'fm-alarm-zustand-ausgeloest';
                span.innerHTML = symbol('fm-alarm-icon-warn');
                var txt = doc.createElement('span');
                txt.textContent = s.anzahl > 1 ? format(T.zustand_ausgeloest_mehr, zeitText(s.ts), s.anzahl)
                    : format(T.zustand_ausgeloest, zeitText(s.ts));
                span.appendChild(txt);
            } else if (s.art === 'prueft') {
                span.className = 'fm-alarm-zustand-prueft';
                span.textContent = format(T.zustand_prueft, zeitText(s.ts));
            } else if (s.art === 'zuletzt') {
                span.className = 'fm-alarm-zustand-ok';
                span.textContent = format(T.zustand_zuletzt, zeitText(s.ts));
            } else {
                span.className = 'fm-alarm-zustand-ok';
                span.textContent = T.zustand_ok;
            }
            td.appendChild(span);
            return { td: td, filter: art === 'ausgeloest' ? 'ausgeloest' : (art === 'aus' ? 'aus' : 'ok') };
        }

        function zeileBauen(z) {
            var tr = doc.createElement('tr');
            tr.setAttribute('data-schweregrad', z.schweregrad);

            var tdTitel = doc.createElement('td');
            tdTitel.textContent = z.titel;
            if (z.beschreibung) { tdTitel.title = z.beschreibung; }
            tr.appendChild(tdTitel);

            var tdGeraet = doc.createElement('td');
            tdGeraet.textContent = z.geraet_text;
            tr.appendChild(tdGeraet);

            var tdBed = doc.createElement('td');
            tdBed.textContent = z.bedingung_text;
            tr.appendChild(tdBed);

            var tdSev = doc.createElement('td');
            var rang = { niedrig: 1, mittel: 2, hoch: 3, kritisch: 4 };
            tdSev.setAttribute('data-sort', String(rang[z.schweregrad] || 0));
            var sev = doc.createElement('span');
            sev.className = 'fm-alarm-sev';
            var punkt = doc.createElement('span');
            punkt.className = 'fm-alarm-punkt fm-alarm-punkt-' + z.schweregrad;
            sev.appendChild(punkt);
            sev.appendChild(doc.createTextNode(T['schweregrad_' + z.schweregrad] || z.schweregrad));
            tdSev.appendChild(sev);
            tr.appendChild(tdSev);

            var zst = zustandZelle(z);
            tr.setAttribute('data-zustand', zst.filter);
            tr.appendChild(zst.td);

            var tdEmpf = doc.createElement('td');
            tdEmpf.textContent = String(z.empfaenger_anzahl || 0);
            tr.appendChild(tdEmpf);

            var tdAktiv = doc.createElement('td');
            var lab = doc.createElement('label');
            lab.className = 'fm-switch';
            lab.title = T.aktiv_schalten;
            var cb = doc.createElement('input');
            cb.type = 'checkbox';
            cb.checked = !!z.aktiv;
            cb.disabled = !darfAendern;
            cb.setAttribute('aria-label', T.aktiv_schalten);
            var spur = doc.createElement('span');
            spur.className = 'fm-switch-track';
            lab.appendChild(cb);
            lab.appendChild(spur);
            tdAktiv.setAttribute('data-sort', z.aktiv ? '1' : '0');
            tdAktiv.appendChild(lab);
            tr.appendChild(tdAktiv);
            if (darfAendern) {
                cb.addEventListener('change', function () {
                    var soll = cb.checked;
                    ruf('schalten', { id: z.id, aktiv: soll }).then(function (res) {
                        if (!res || !res.ok) {
                            cb.checked = !soll;
                            meldungZeigen(fehlerText(T, res && res.code ? res.code : 'antwort'), true);
                            return;
                        }
                        meldungZeigen(soll ? T.eingeschaltet : T.ausgeschaltet, false);
                        listeLaden();
                    });
                });
            }

            var tdAkt = doc.createElement('td');
            if (darfAendern) {
                var box = doc.createElement('span');
                box.className = 'fm-alarm-aktionen';
                var ed = symbolKnopf('fm-alarm-icon-edit', T.bearbeiten);
                ed.addEventListener('click', function () { popupOeffnen('bearbeiten', z.id); });
                var du = symbolKnopf('fm-alarm-icon-kopie', T.duplizieren);
                du.addEventListener('click', function () {
                    if (listeDaten.max !== null && listeDaten.anzahl >= listeDaten.max) {
                        meldungZeigen(T.fehler_grenze, true);
                        return;
                    }
                    popupOeffnen('duplizieren', z.id);
                });
                var del = symbolKnopf('fm-alarm-icon-trash', T.loeschen, 'fm-btn-loeschen');
                del.addEventListener('click', function () { loeschenOeffnen(z); });
                box.appendChild(ed);
                box.appendChild(du);
                box.appendChild(del);
                tdAkt.appendChild(box);
            }
            tr.appendChild(tdAkt);
            return tr;
        }

        function filterAnwenden() {
            // initFilter() in fm.js haengt an input/change der Filterfelder
            // und liest die Zeilen erst beim Anwenden - ein kuenstliches
            // Ereignis wendet den aktiven Filter auf die neuen Zeilen an.
            var feld = wurzel.querySelector('[data-filter="suche"]');
            if (feld) { feld.dispatchEvent(new Event('input')); }
        }

        function listeLaden() {
            return ruf('liste', msno === null ? {} : { msno: msno }).then(function (res) {
                if (!res || !res.ok) {
                    meldungZeigen(fehlerText(T, res && res.code ? res.code : 'antwort'), true);
                    return;
                }
                var zeilen = (res.data && res.data.zeilen) || [];
                listeDaten.anzahl = res.data.anzahl;
                listeDaten.max = res.data.max;
                tbody.innerHTML = '';
                zeilen.forEach(function (z) { tbody.appendChild(zeileBauen(z)); });
                if (!zeilen.length) {
                    var leer = doc.createElement('tr');
                    var zelle = doc.createElement('td');
                    var kopf = tbody.parentNode.querySelector('thead tr');
                    zelle.colSpan = kopf ? kopf.children.length : 1;
                    zelle.textContent = tbody.getAttribute('data-leer') || '';
                    leer.appendChild(zelle);
                    tbody.appendChild(leer);
                }
                var voll = listeDaten.max !== null && listeDaten.anzahl >= listeDaten.max;
                if (neuKnopf) { neuKnopf.disabled = voll; }
                if (grenzeHinweis) {
                    grenzeHinweis.textContent = voll ? format(T.grenze_hinweis, listeDaten.max) : '';
                    grenzeHinweis.hidden = !voll || !darfAendern;
                }
                if (global.FMTabellen) {
                    global.FMTabellen.sortierbar();
                }
                filterAnwenden();
            });
        }

        // ---------------- Popups ----------------
        var modal = doc.getElementById('fm-alarm-regel-modal');
        var delModal = doc.getElementById('fm-alarm-loeschen-modal');
        // Kreuz, Abbrechen und Hintergrund schliesst popup.js fuer jede
        // fm-pop-Karte (Serveroptimierung M34).

        // Loeschabfrage
        var delZiel = null;
        function loeschenOeffnen(z) {
            delZiel = z;
            if (window.FMPopup) { window.FMPopup.loeschabfrageFuellen(delModal, { name: z.titel }); }
            bannerSetzen(q('[data-al="del-meldung"]'), '', true, T);
            if (delModal) { delModal.hidden = false; }
        }
        var delJa = q('[data-al="del-ja"]');
        if (delJa) {
            delJa.addEventListener('click', function () {
                if (!delZiel) { return; }
                ruf('loeschen', { id: delZiel.id }).then(function (res) {
                    if (!res || !res.ok) {
                        bannerSetzen(q('[data-al="del-meldung"]'), fehlerText(T, res && res.code ? res.code : 'antwort'), true, T);
                        return;
                    }
                    delModal.hidden = true;
                    meldungZeigen(T.geloescht, false);
                    listeLaden();
                });
            });
        }

        if (!modal) {
            listeLaden();
            return;
        }

        var el = {
            titel: q('#fm-al-titel'), beschreibung: q('#fm-al-beschreibung'), aktiv: q('#fm-al-aktiv'),
            geraet: q('#fm-al-geraet'), quelle: q('#fm-al-quelle'), wert: q('#fm-al-wert'),
            operator: q('#fm-al-operator'), level: q('#fm-al-level'), schwelle: q('#fm-al-schwelle'),
            dauer: q('#fm-al-dauer'), erinnern: q('#fm-al-erinnern'), schweregrad: q('#fm-al-schweregrad'),
            suche: q('#fm-al-suche'), vorschlaege: q('[data-al="vorschlaege"]'), empfListe: q('[data-al="empf-liste"]'),
            einheit: q('[data-al="einheit"]'), wertHilfe: q('[data-al="wert-hilfe"]'), sevPunkt: q('[data-al="sev-punkt"]'),
            popupTitel: q('[data-al="popup-titel"]'), popupMeldung: q('[data-al="popup-meldung"]'),
            speichern: q('[data-al="speichern"]'), erholung: q('#fm-al-erholung'), ruhe: q('#fm-al-ruhe')
        };
        var opt = null;       // Antwort von 'optionen'
        var st = null;        // Zustand der Regel im Popup
        var bereich = 'quelle';

        function geraetSchluessel(g, n) { return g === 'ms' ? 'ms:' + n : g; }

        function aktuelleEinheit() {
            var k = st.quelle_key;
            if (st.quelle !== 'wert' || !k) { return ''; }
            var liste = kennzahlListe().concat(st.geraet === 'ms' && opt.werte[String(st.msno)] ? opt.werte[String(st.msno)] : []);
            for (var i = 0; i < liste.length; i++) {
                if (liste[i].key === k) { return liste[i].einheit || ''; }
            }
            return '';
        }

        function kennzahlListe() {
            if (st.geraet === 'lb') { return opt.kennzahlen.lb || []; }
            if (st.geraet === 'ms') { return opt.kennzahlen.ms || []; }
            if (st.geraet === 'alle') {
                var aus = [];
                var gesehen = {};
                (opt.kennzahlen.ms || []).concat(opt.kennzahlen.lb || []).forEach(function (k) {
                    if (!gesehen[k.key]) { gesehen[k.key] = true; aus.push(k); }
                });
                return aus;
            }
            return [];
        }

        function geraeteFuellen() {
            el.geraet.innerHTML = '';
            opt.geraete.forEach(function (g) {
                option(el.geraet, geraetSchluessel(g.geraet, g.msno), g.name);
            });
            el.geraet.value = geraetSchluessel(st.geraet, st.msno);
        }

        function quellenFuellen() {
            el.quelle.innerHTML = '';
            option(el.quelle, 'status', T.quelle_status);
            option(el.quelle, 'verbindung', T.quelle_verbindung);
            if (st.geraet !== 'standort') { option(el.quelle, 'wert', T.quelle_wert); }
            if (st.geraet === 'standort' && st.quelle === 'wert') { st.quelle = 'status'; }
            el.quelle.value = st.quelle;
        }

        function werteFuellen() {
            var zeile = q('[data-al-zeile="wert"]');
            zeile.hidden = st.quelle !== 'wert';
            el.wert.innerHTML = '';
            if (st.quelle !== 'wert') { el.wertHilfe.hidden = true; return; }
            option(el.wert, '', T.bitte_waehlen);
            var gk = doc.createElement('optgroup');
            gk.label = T.gruppe_kennzahlen;
            kennzahlListe().forEach(function (k) { option(gk, k.key, k.label); });
            el.wert.appendChild(gk);
            if (st.geraet === 'ms' && opt.werte[String(st.msno)]) {
                var gw = doc.createElement('optgroup');
                gw.label = T.gruppe_systemwerte;
                opt.werte[String(st.msno)].forEach(function (w) {
                    option(gw, w.key, w.raum ? w.raum + ' · ' + w.label : w.label);
                });
                el.wert.appendChild(gw);
            }
            el.wert.value = st.quelle_key;
            if (el.wert.value !== st.quelle_key) { st.quelle_key = ''; el.wert.value = ''; }
            wertHilfeSetzen();
        }

        function wertHilfeSetzen() {
            var text = '';
            if (st.quelle === 'wert' && st.quelle_key) {
                var a = null;
                if (st.quelle_key.indexOf('k:') === 0) {
                    var geraet = st.geraet === 'lb' ? '0' : (st.geraet === 'ms' ? String(st.msno) : null);
                    if (geraet !== null && opt.aktuell[geraet]) { a = opt.aktuell[geraet][st.quelle_key] || null; }
                    if (geraet === null) { a = { text: '' }; }
                } else if (opt.werte[String(st.msno)]) {
                    opt.werte[String(st.msno)].forEach(function (w) { if (w.key === st.quelle_key) { a = w.aktuell; } });
                }
                if (a && a.text) {
                    text = format(T.aktueller_wert, a.text + (a.ts ? ' (' + zeitText(a.ts) + ')' : ''));
                } else if (!a) {
                    text = T.kein_wert;
                }
            }
            el.wertHilfe.textContent = text;
            el.wertHilfe.hidden = text === '';
        }

        function operatorenFuellen() {
            el.operator.innerHTML = '';
            var liste = st.quelle === 'wert' ? ['eq', 'ne', 'gt', 'lt', 'ge', 'le']
                : (st.quelle === 'status' ? ['eq', 'ne', 'ge', 'le'] : ['getrennt']);
            liste.forEach(function (o) { option(el.operator, o, T['op_' + o]); });
            if (liste.indexOf(st.operator) === -1) { st.operator = st.quelle === 'status' ? 'ge' : liste[0]; }
            el.operator.value = st.operator;
            el.operator.disabled = st.quelle === 'verbindung';

            el.level.innerHTML = '';
            ['info', 'warn', 'error'].forEach(function (l) { option(el.level, l, T['level_' + l]); });
            el.level.hidden = st.quelle !== 'status';
            el.schwelle.hidden = st.quelle !== 'wert';
            if (st.quelle === 'status') {
                if (['info', 'warn', 'error'].indexOf(st.schwelle) === -1) { st.schwelle = 'warn'; }
                el.level.value = st.schwelle;
            } else if (st.quelle === 'wert') {
                if (['info', 'warn', 'error'].indexOf(st.schwelle) !== -1) { st.schwelle = ''; }
                el.schwelle.value = st.schwelle;
            } else {
                st.schwelle = '';
            }
            el.einheit.textContent = st.quelle === 'wert' ? aktuelleEinheit() : '';
            q('[data-al-zeile="dauer"]').hidden = st.quelle === 'status';
        }

        function zeitenFuellen() {
            el.dauer.innerHTML = '';
            option(el.dauer, '', format(T.standortvorgabe, dauerText(T, opt.vorgaben.dauer_s)));
            opt.dauern.forEach(function (s) { option(el.dauer, String(s), dauerText(T, s)); });
            el.dauer.value = st.dauer_s === null ? '' : String(st.dauer_s);
            el.erinnern.innerHTML = '';
            option(el.erinnern, '', format(T.standortvorgabe, erinnernText(T, opt.vorgaben.erinnern_s)));
            opt.erinnerungen.forEach(function (s) { option(el.erinnern, String(s), erinnernText(T, s)); });
            el.erinnern.value = st.erinnern_s === null ? '' : String(st.erinnern_s);
            el.ruhe.innerHTML = '';
            option(el.ruhe, '', format(T.standortvorgabe, ruheText(T, opt.vorgaben.ruhe_s || 0)));
            (opt.ruhezeiten || []).forEach(function (s) { option(el.ruhe, String(s), ruheText(T, s)); });
            el.ruhe.value = st.ruhe_s === null || st.ruhe_s === undefined ? '' : String(st.ruhe_s);
        }

        // Die Ruhezeit gilt nur ohne Erholungsmail - mit Erholungsmail meldet
        // ein neues Auftreten immer sofort, das Feld waere wirkungslos.
        function ruheZeigen() {
            q('[data-al-zeile="ruhe"]').hidden = el.erholung.checked;
        }

        function sevPunkt() {
            el.sevPunkt.className = 'fm-alarm-punkt fm-alarm-punkt-' + st.schweregrad;
        }

        // ---- Empfaenger ----
        function empfName(e) {
            if (e.art === 'rolle') {
                for (var i = 0; i < opt.rollen.length; i++) { if (opt.rollen[i].key === e.wert) { return opt.rollen[i].label; } }
            } else if (e.art === 'nutzer') {
                for (var j = 0; j < opt.nutzer.length; j++) {
                    if (String(opt.nutzer[j].id) === String(e.wert)) { return opt.nutzer[j].name || opt.nutzer[j].email; }
                }
            }
            return e.wert;
        }

        function empfListeZeigen() {
            el.empfListe.innerHTML = '';
            st.empfaenger.forEach(function (e, i) {
                var z = doc.createElement('span');
                z.className = 'fm-alarm-empf';
                var ic = doc.createElement('span');
                ic.className = 'fm-alarm-empf-icon';
                ic.innerHTML = symbol('fm-alarm-icon-' + (e.art === 'rolle' ? 'rolle' : (e.art === 'nutzer' ? 'nutzer' : 'mail')));
                var n = doc.createElement('span');
                n.className = 'fm-alarm-empf-name';
                n.textContent = empfName(e);
                var a = doc.createElement('span');
                a.className = 'fm-alarm-empf-art';
                a.textContent = T['art_' + e.art];
                var weg = symbolKnopf('fm-alarm-icon-trash', T.entfernen, 'fm-btn-loeschen');
                weg.addEventListener('click', function () {
                    st.empfaenger.splice(i, 1);
                    empfListeZeigen();
                    kettenText();
                });
                z.appendChild(ic);
                z.appendChild(n);
                z.appendChild(a);
                z.appendChild(weg);
                el.empfListe.appendChild(z);
            });
        }

        function empfHinzu(e) {
            var schon = st.empfaenger.some(function (x) { return x.art === e.art && String(x.wert).toLowerCase() === String(e.wert).toLowerCase(); });
            if (!schon) { st.empfaenger.push(e); }
            el.suche.value = '';
            vorschlaegeZu();
            empfListeZeigen();
            kettenText();
        }

        var vorschlagIndex = -1;
        function vorschlaegeZu() {
            el.vorschlaege.hidden = true;
            el.vorschlaege.innerHTML = '';
            vorschlagIndex = -1;
        }

        function istAdresse(s) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s); }

        function vorschlaegeZeigen() {
            var such = el.suche.value.trim().toLowerCase();
            el.vorschlaege.innerHTML = '';
            var passt = function (s) { return such === '' || String(s).toLowerCase().indexOf(such) !== -1; };
            var gewaehlt = function (art, wert) {
                return st.empfaenger.some(function (x) { return x.art === art && String(x.wert) === String(wert); });
            };
            var anzahl = 0;
            function gruppe(titel, eintraege) {
                if (eintraege.length === 0) { return; }
                var h = doc.createElement('span');
                h.className = 'fm-nb-standort-vorschlag-hinweis fm-alarm-vorschlag-gruppe';
                h.textContent = titel;
                el.vorschlaege.appendChild(h);
                eintraege.forEach(function (e) {
                    var b = doc.createElement('button');
                    b.type = 'button';
                    b.className = 'fm-nb-standort-vorschlag';
                    b.textContent = e.text;
                    b.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
                    b.addEventListener('click', function () { empfHinzu(e.empf); el.suche.focus(); });
                    el.vorschlaege.appendChild(b);
                    anzahl++;
                });
            }
            gruppe(T.gruppe_rollen, opt.rollen.filter(function (r) { return passt(r.label) && !gewaehlt('rolle', r.key); })
                .map(function (r) { return { text: r.label, empf: { art: 'rolle', wert: r.key } }; }));
            gruppe(T.gruppe_nutzer, opt.nutzer.filter(function (u) { return (passt(u.email) || passt(u.name)) && !gewaehlt('nutzer', u.id); })
                .map(function (u) { return { text: u.name ? u.name + ' · ' + u.email : u.email, empf: { art: 'nutzer', wert: String(u.id) } }; }));
            gruppe(T.gruppe_adressen, opt.adressen.filter(function (a) { return passt(a) && !gewaehlt('mail', a); })
                .map(function (a) { return { text: a, empf: { art: 'mail', wert: a } }; }));
            var roh = el.suche.value.trim();
            if (istAdresse(roh) && !gewaehlt('mail', roh.toLowerCase())) {
                gruppe(T.art_mail, [{ text: format(T.neue_adresse, roh), empf: { art: 'mail', wert: roh.toLowerCase() } }]);
            }
            if (anzahl === 0) {
                var k = doc.createElement('span');
                k.className = 'fm-nb-standort-vorschlag-hinweis';
                k.textContent = T.keine_treffer;
                el.vorschlaege.appendChild(k);
            }
            vorschlagIndex = -1;
            el.vorschlaege.hidden = false;
        }

        el.suche.addEventListener('focus', vorschlaegeZeigen);
        el.suche.addEventListener('input', vorschlaegeZeigen);
        el.suche.addEventListener('blur', function () { global.setTimeout(vorschlaegeZu, 150); });
        el.suche.addEventListener('keydown', function (ev) {
            var knoepfe = el.vorschlaege.querySelectorAll('button');
            if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
                if (knoepfe.length === 0) { return; }
                ev.preventDefault();
                vorschlagIndex = (vorschlagIndex + (ev.key === 'ArrowDown' ? 1 : -1) + knoepfe.length) % knoepfe.length;
                Array.prototype.forEach.call(knoepfe, function (b, i) { b.classList.toggle('fm-alarm-vorschlag-aktiv', i === vorschlagIndex); });
            } else if (ev.key === 'Enter') {
                ev.preventDefault();
                if (vorschlagIndex >= 0 && knoepfe[vorschlagIndex]) {
                    knoepfe[vorschlagIndex].click();
                } else if (istAdresse(el.suche.value.trim())) {
                    empfHinzu({ art: 'mail', wert: el.suche.value.trim().toLowerCase() });
                }
            } else if (ev.key === 'Escape' && !el.vorschlaege.hidden) {
                // Nur die Vorschlagsliste schliessen, nicht das ganze Popup
                // (fm.js schliesst bei Escape jedes offene Popup).
                ev.preventDefault();
                ev.stopPropagation();
                vorschlaegeZu();
            }
        });

        // ---- Kette ----
        function vollstaendig() {
            return {
                quelle: !!st.geraet && !!st.quelle && (st.quelle !== 'wert' || !!st.quelle_key),
                bedingung: !!st.operator && (st.quelle === 'verbindung' || String(st.schwelle).trim() !== ''),
                alarm: !!st.schweregrad && st.empfaenger.length > 0
            };
        }

        function kettenText() {
            var v = vollstaendig();
            var geraetName = el.geraet.options[el.geraet.selectedIndex] ? el.geraet.options[el.geraet.selectedIndex].textContent : '';
            var texte = {
                quelle: v.quelle ? [geraetName, T['quelle_' + st.quelle],
                    st.quelle === 'wert' && el.wert.selectedIndex > 0 ? el.wert.options[el.wert.selectedIndex].textContent : '']
                    .filter(Boolean).join(' · ') : T.offen_quelle,
                bedingung: v.bedingung ? (st.quelle === 'verbindung' ? T.quelle_verbindung + ' ' + T.op_getrennt
                    : (el.operator.options[el.operator.selectedIndex].textContent.split(' ')[0] + ' '
                        + (st.quelle === 'status' ? T['level_' + st.schwelle] : st.schwelle + (aktuelleEinheit() ? ' ' + aktuelleEinheit() : '')))
                    + (st.quelle !== 'status' ? ' · ' + (el.dauer.options[el.dauer.selectedIndex] || { textContent: '' }).textContent : ''))
                    : T.offen_bedingung,
                alarm: v.alarm ? (T['schweregrad_' + st.schweregrad] + ' · ' + format(T.empfaenger_anzahl, st.empfaenger.length)) : T.offen_alarm
            };
            ['quelle', 'bedingung', 'alarm'].forEach(function (k) {
                var g = q('[data-al-glied="' + k + '"]');
                g.classList.toggle('fm-pop-glied-aktiv', k === bereich);
                g.classList.toggle('fm-pop-glied-offen', !v[k]);
                q('[data-al-text="' + k + '"]').textContent = texte[k];
            });
        }

        function bereichZeigen(k) {
            bereich = k;
            Array.prototype.forEach.call(wurzel.querySelectorAll('[data-al-bereich]'), function (b) {
                b.hidden = b.getAttribute('data-al-bereich') !== k;
            });
            vorschlaegeZu();
            kettenText();
        }
        Array.prototype.forEach.call(wurzel.querySelectorAll('[data-al-glied]'), function (g) {
            g.addEventListener('click', function () { bereichZeigen(g.getAttribute('data-al-glied')); });
        });

        function allesFuellen() {
            geraeteFuellen();
            quellenFuellen();
            werteFuellen();
            operatorenFuellen();
            zeitenFuellen();
            el.schweregrad.value = st.schweregrad;
            el.erholung.checked = !!st.erholung_melden;
            ruheZeigen();
            sevPunkt();
            empfListeZeigen();
            kettenText();
        }

        el.geraet.addEventListener('change', function () {
            var v = el.geraet.value;
            if (v.indexOf('ms:') === 0) { st.geraet = 'ms'; st.msno = parseInt(v.substring(3), 10); } else { st.geraet = v; st.msno = null; }
            st.quelle_key = '';
            quellenFuellen();
            werteFuellen();
            operatorenFuellen();
            kettenText();
        });
        el.quelle.addEventListener('change', function () {
            st.quelle = el.quelle.value;
            st.quelle_key = '';
            werteFuellen();
            operatorenFuellen();
            kettenText();
        });
        el.wert.addEventListener('change', function () {
            st.quelle_key = el.wert.value;
            wertHilfeSetzen();
            el.einheit.textContent = aktuelleEinheit();
            kettenText();
        });
        el.operator.addEventListener('change', function () { st.operator = el.operator.value; kettenText(); });
        el.level.addEventListener('change', function () { st.schwelle = el.level.value; kettenText(); });
        el.schwelle.addEventListener('input', function () { st.schwelle = el.schwelle.value; kettenText(); });
        el.dauer.addEventListener('change', function () { st.dauer_s = el.dauer.value === '' ? null : parseInt(el.dauer.value, 10); kettenText(); });
        el.erinnern.addEventListener('change', function () { st.erinnern_s = el.erinnern.value === '' ? null : parseInt(el.erinnern.value, 10); });
        el.ruhe.addEventListener('change', function () { st.ruhe_s = el.ruhe.value === '' ? null : parseInt(el.ruhe.value, 10); });
        el.erholung.addEventListener('change', ruheZeigen);
        el.schweregrad.addEventListener('change', function () { st.schweregrad = el.schweregrad.value; sevPunkt(); kettenText(); });

        function neuerZustand() {
            // Am Geraet ist das Geraet vorbelegt, am Standort der Standort.
            var g = 'standort';
            var n = null;
            if (msno === 0) { g = 'lb'; } else if (msno !== null) { g = 'ms'; n = msno; }
            return {
                id: null, titel: '', beschreibung: '', aktiv: true, geraet: g, msno: n,
                quelle: 'status', quelle_key: '', operator: 'ge', schwelle: 'warn', schweregrad: 'mittel',
                dauer_s: null, erinnern_s: null, ruhe_s: null, erholung_melden: false, empfaenger: []
            };
        }

        function optionenLaden() {
            if (opt) { return Promise.resolve(true); }
            return ruf('optionen', {}).then(function (res) {
                if (!res || !res.ok) {
                    meldungZeigen(fehlerText(T, res && res.code ? res.code : 'antwort'), true);
                    return false;
                }
                opt = res.data;
                return true;
            });
        }

        function popupOeffnen(art, id) {
            optionenLaden().then(function (ok) {
                if (!ok) { return; }
                var weiter = function (regel) {
                    st = regel;
                    el.titel.value = st.titel;
                    el.beschreibung.value = st.beschreibung;
                    el.aktiv.checked = !!st.aktiv;
                    el.popupTitel.textContent = T[art + '_titel'];
                    bannerSetzen(el.popupMeldung, '', true, T);
                    allesFuellen();
                    bereichZeigen('quelle');
                    modal.hidden = false;
                    el.titel.focus();
                };
                if (art === 'neu') {
                    weiter(neuerZustand());
                    return;
                }
                ruf('lesen', { id: id }).then(function (res) {
                    if (!res || !res.ok) {
                        meldungZeigen(fehlerText(T, res && res.code ? res.code : 'antwort'), true);
                        return;
                    }
                    var r = res.data.regel;
                    var kopie = {
                        id: art === 'duplizieren' ? null : r.id,
                        titel: art === 'duplizieren' ? kopieTitel(r.titel, T.kopie) : r.titel,
                        beschreibung: r.beschreibung, aktiv: art === 'duplizieren' ? false : r.aktiv,
                        geraet: r.geraet, msno: r.msno, quelle: r.quelle, quelle_key: r.quelle_key,
                        operator: r.operator, schwelle: r.schwelle, schweregrad: r.schweregrad,
                        dauer_s: r.dauer_s, erinnern_s: r.erinnern_s, ruhe_s: r.ruhe_s, erholung_melden: !!r.erholung_melden,
                        empfaenger: (r.empfaenger || []).map(function (e) { return { art: e.art, wert: e.wert }; })
                    };
                    weiter(kopie);
                });
            });
        }

        if (neuKnopf) {
            neuKnopf.addEventListener('click', function () { popupOeffnen('neu', null); });
        }

        var codeBereich = {
            geraet: 'quelle', quelle: 'quelle', wert: 'quelle',
            operator: 'bedingung', schwelle: 'bedingung', dauer: 'bedingung', erinnern: 'alarm',
            schweregrad: 'alarm', empfaenger: 'alarm', adresse: 'alarm', ruhe: 'alarm'
        };

        // Fehler vom letzten Speichern verschwindet mit der naechsten
        // Aenderung - er blieb sonst stehen, obwohl der Titel laengst da war.
        ['input', 'change'].forEach(function (typ) {
            modal.addEventListener(typ, function () {
                if (el.popupMeldung && !el.popupMeldung.hidden) { el.popupMeldung.hidden = true; }
            });
        });

        el.speichern.addEventListener('click', function () {
            var daten = {
                titel: el.titel.value, beschreibung: el.beschreibung.value, aktiv: el.aktiv.checked,
                geraet: st.geraet, msno: st.msno, quelle: st.quelle, quelle_key: st.quelle_key,
                operator: st.operator, schwelle: String(st.schwelle), schweregrad: st.schweregrad,
                dauer_s: st.quelle === 'status' ? null : st.dauer_s, erinnern_s: st.erinnern_s,
                erholung_melden: el.erholung.checked,
                ruhe_s: st.ruhe_s === undefined ? null : st.ruhe_s,
                empfaenger: st.empfaenger
            };
            if (st.id !== null) { daten.id = st.id; }
            el.speichern.disabled = true;
            ruf('speichern', daten).then(function (res) {
                el.speichern.disabled = false;
                if (!res || !res.ok) {
                    var code = res && res.code ? res.code : 'antwort';
                    if (codeBereich[code]) { bereichZeigen(codeBereich[code]); }
                    bannerSetzen(el.popupMeldung, fehlerText(T, code), true, T);
                    return;
                }
                // Nach Erfolg schliesst das Popup von selbst (Popup-Regeln).
                modal.hidden = true;
                meldungZeigen(T.gespeichert, false);
                listeLaden();
            });
        });

        wennSichtbar(wurzel, listeLaden);
    }

    // Erst laden, wenn der Reiter sichtbar ist (Serveroptimierung M14):
    // fm.js tauscht beim Auto-Reload alle 15 s das ganze <main>, und jede
    // Komponente in einem VERBORGENEN Reiter holte ihre Daten sonst jedes Mal
    // neu. Muster wie charts-auswahl.js; ohne Reiter oder MutationObserver
    // sofort.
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

    /** Block "Alarmmanagement" in den Standort-Einstellungen. */
    function initVorgaben(box) {
        if (box.getAttribute('data-gestartet') === '1') { return; }
        box.setAttribute('data-gestartet', '1');
        var T = texteLesen(box);
        var knopf = box.querySelector('[data-al="vg-speichern"]');
        // Meldung ueber der Reiterleiste (FMMeldungOben, Layout::head()).
        var meldung = (window.FMMeldungOben ? window.FMMeldungOben(box.querySelector('[data-al="vg-meldung"]') || document.querySelector('#fm-meldung-oben [data-al="vg-meldung"]')) : box.querySelector('[data-al="vg-meldung"]'));
        if (!knopf) { return; }
        knopf.addEventListener('click', function () {
            var daten = {
                dauer_s: parseInt(box.querySelector('#fm-al-vg-dauer').value, 10),
                erinnern_s: parseInt(box.querySelector('#fm-al-vg-erinnern').value, 10),
                ruhe_s: parseInt(box.querySelector('#fm-al-vg-ruhe').value, 10)
            };
            api(box.getAttribute('data-csrf'), box.getAttribute('data-site'), 'vorgaben_speichern', daten).then(function (res) {
                if (!res || !res.ok) {
                    bannerSetzen(meldung, fehlerText(T, res && res.code ? res.code : 'antwort'), true, T);
                    return;
                }
                bannerSetzen(meldung, T.vorgaben_gespeichert, false, T);
            });
        });
    }

    if (typeof module !== 'undefined' && module.exports) { module.exports = { kopieTitel: kopieTitel }; }
    if (!doc || !doc.querySelectorAll) { return; }

    function starteAlle() {
        Array.prototype.forEach.call(doc.querySelectorAll('#fm-alarme'), function (el) { init(el); });
        Array.prototype.forEach.call(doc.querySelectorAll('#fm-alarm-vorgaben'), function (el) { initVorgaben(el); });
    }

    if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', starteAlle);
    } else {
        starteAlle();
    }

    global.FMAlarme = { init: function () { starteAlle(); } };
})(typeof window !== 'undefined' ? window : globalThis);
