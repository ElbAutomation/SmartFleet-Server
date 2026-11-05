(function (global) {
    'use strict';

    if (global.FMListe) { return; }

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

    function zelle(sortWert, text) {
        var td = doc.createElement('td');
        td.setAttribute('data-sort', String(sortWert));
        td.textContent = String(text);
        return td;
    }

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

    function init(cfg, wurzel) {

        if (wurzel.getAttribute('data-gestartet') === '1') { return; }
        wurzel.setAttribute('data-gestartet', '1');

        var T = {};
        try { T = JSON.parse(wurzel.getAttribute('data-texte') || '{}'); } catch (e) { T = {}; }
        function t(k) { return T[k] || k; }
        function teil(name) { return wurzel.querySelector('[' + cfg.attr + '="' + name + '"]'); }

        var site = wurzel.getAttribute('data-site');

        var msnoRoh = wurzel.getAttribute('data-msno');
        var msno = (msnoRoh === null || msnoRoh === '') ? null : parseInt(msnoRoh, 10);
        var csrf = wurzel.getAttribute('data-csrf');
        var darfAendern = wurzel.getAttribute('data-edit') === '1';

        var tbody = teil('tbody');

        var meldung = (global.FMMeldungOben ? global.FMMeldungOben(teil('meldung') || doc.querySelector('#fm-meldung-oben [' + cfg.attr + '="meldung"]')) : teil('meldung'));
        var keine = teil('keine');
        var lizenz = teil('lizenz');

        function iconHtml(name) {
            var el = doc.getElementById(cfg.icons + name);
            return el ? el.innerHTML : '';
        }
        var iconEyeHtml = iconHtml('eye');
        var iconEditHtml = iconHtml('edit');
        var iconTrashHtml = iconHtml('trash');
        var iconTeilenHtml = iconHtml('teilen');

        function fehlertext(code) {
            var karte = {
                grenze: 'fehler_grenze', name: 'fehler_name', lizenz: 'fehler_lizenz',
                sitzung: 'fehler_sitzung', csrf: 'fehler_csrf', antwort: 'fehler_antwort',
                berechtigung: 'fehler_berechtigung', unbekannt: 'fehler_unbekannt'
            };
            return t(karte[code] || 'fehler_unbekannt');
        }

        function meldungZeigen(text) {
            if (!meldung) { return; }
            meldung.textContent = text;
            meldung.hidden = text === '';
        }

        function api(aktion, daten) {

            return FMApi.post(cfg.api, { site: site, aktion: aktion, daten: daten || {} }, csrf);
        }

        function symbolKnopf(html, titel, klasse) {
            var b = doc.createElement('button');
            b.type = 'button';
            b.className = 'fm-btn-icon-aktion' + (klasse ? ' ' + klasse : '');
            b.setAttribute('aria-label', titel);
            b.title = titel;

            b.innerHTML = html;
            return b;
        }

        function zeileBauen(z) {
            var tr = doc.createElement('tr');
            var ziel = cfg.seite + '?site=' + encodeURIComponent(site) + '&id=' + encodeURIComponent(z.id);

            tr.setAttribute('data-row-href', ziel);

            tr.setAttribute('data-row-target', '_blank');

            tr.setAttribute('data-liste-id', z.id);

            var tdName = doc.createElement('td');
            var a = doc.createElement('a');
            a.href = ziel;
            a.target = '_blank';

            a.rel = 'noopener';
            a.textContent = z.name;
            a.title = t('oeffnen');
            tdName.appendChild(a);
            tr.appendChild(tdName);

            cfg.spalten(z, zelle, t).forEach(function (td) { tr.appendChild(td); });

            var tdZeit = doc.createElement('td');

            tdZeit.setAttribute('data-sort', String(z.updated_at));
            var span = doc.createElement('span');
            span.setAttribute('data-utc-ts', String(z.updated_at));
            span.textContent = zeitText(z.updated_at);
            tdZeit.appendChild(span);
            tr.appendChild(tdZeit);

            var tdAktion = doc.createElement('td');
            var auge = symbolKnopf(iconEyeHtml, t('ansehen'));
            auge.addEventListener('click', function () { global.open(ziel, '_blank', 'noopener'); });
            tdAktion.appendChild(auge);
            if (darfAendern) {
                var edit = symbolKnopf(iconEditHtml, t('umbenennen'));
                edit.addEventListener('click', function () { umbenennenOeffnen(z); });
                tdAktion.appendChild(edit);

                if (global.FMFreigabe) {

                    var teilen = symbolKnopf(iconTeilenHtml, t('teilen'),
                        z.freigabe_aktiv ? 'fm-verlauf-icon-knopf-freigabe-aktiv' : '');
                    teilen.addEventListener('click', function () {
                        global.FMFreigabe.oeffnen({
                            site: site, msno: 0, art: cfg.art, zielA: z.id, zielB: '', knopf: teilen
                        });
                    });
                    tdAktion.appendChild(teilen);
                }
                var weg = symbolKnopf(iconTrashHtml, t('loeschen'), 'fm-btn-loeschen');
                weg.addEventListener('click', function () { loeschenOeffnen(z); });
                tdAktion.appendChild(weg);
            }
            tr.appendChild(tdAktion);
            return tr;
        }

        function lizenzZeigen(d) {
            if (!lizenz || typeof d.anzahl !== 'number') { return; }
            var satz;
            if (d.max === null || d.max === undefined) {
                satz = String(T.lizenz_unbegrenzt || '').replace('%d', d.anzahl);
            } else {
                satz = String(T.lizenz_begrenzt || '').replace('%d', d.anzahl).replace('%d', d.max);
                if (d.anzahl >= d.max && T.lizenz_voll) { satz += ' ' + T.lizenz_voll; }
            }
            lizenz.textContent = satz;
            lizenz.hidden = satz === '';

            var knopf = teil('neu');
            if (knopf) { knopf.disabled = d.max !== null && d.max !== undefined && d.anzahl >= d.max; }
        }

        function listeLaden() {

            api('liste', msno === null ? {} : { msno: msno }).then(function (res) {
                if (!res || !res.ok) {
                    meldungZeigen(fehlertext(res && res.code ? res.code : 'antwort'));
                    return;
                }
                meldungZeigen('');
                var zeilen = (res.data && res.data.zeilen) || [];
                tbody.innerHTML = '';
                zeilen.forEach(function (z) { tbody.appendChild(zeileBauen(z)); });
                if (keine) { keine.hidden = zeilen.length > 0; }
                lizenzZeigen(res.data || {});

                if (global.FMTabellen) {
                    global.FMTabellen.sortierbar();
                    global.FMTabellen.zeilenKlick();
                }
            });
        }

        var neuModal = doc.getElementById(cfg.modal + 'neu-modal');
        var umModal = doc.getElementById(cfg.modal + 'umbenennen-modal');
        var delModal = doc.getElementById(cfg.modal + 'loeschen-modal');

        var neuName = teil('neu-name');
        var neuFehler = teil('neu-fehler');
        var umName = teil('um-name');
        var umFehler = teil('um-fehler');
        var delFehler = teil('del-fehler');
        var aktuell = null;

        function popupFehler(feld, text) {
            global.FMPopup.meldung(feld, text);
        }

        var neuKnopf = teil('neu');
        if (neuKnopf && neuModal) {
            neuKnopf.addEventListener('click', function () {
                if (neuName) { neuName.value = ''; }
                popupFehler(neuFehler, '');
                neuModal.hidden = false;
                if (neuName) { neuName.focus(); }
            });
        }
        var neuSpeichern = teil('neu-speichern');
        if (neuSpeichern) {
            neuSpeichern.addEventListener('click', function () {

                var daten = { name: neuName ? neuName.value : '' };
                if (msno !== null) { daten.msno = msno; }
                api('anlegen', daten).then(function (res) {
                    if (!res || !res.ok) {
                        popupFehler(neuFehler, fehlertext(res && res.code ? res.code : 'antwort'));
                        return;
                    }

                    if (neuModal) { neuModal.hidden = true; }
                    listeLaden();
                });
            });
        }

        function umbenennenOeffnen(z) {
            aktuell = z;
            if (umName) { umName.value = z.name; }
            popupFehler(umFehler, '');
            if (umModal) { umModal.hidden = false; }
            if (umName) { umName.focus(); }
        }
        var umSpeichern = teil('um-speichern');
        if (umSpeichern) {
            umSpeichern.addEventListener('click', function () {
                if (!aktuell) { return; }
                api('umbenennen', { id: aktuell.id, name: umName ? umName.value : '' }).then(function (res) {
                    if (!res || !res.ok) {
                        popupFehler(umFehler, fehlertext(res && res.code ? res.code : 'antwort'));
                        return;
                    }
                    if (umModal) { umModal.hidden = true; }
                    listeLaden();
                });
            });
        }

        function loeschenOeffnen(z) {
            aktuell = z;
            if (global.FMPopup) { global.FMPopup.loeschabfrageFuellen(delModal, { name: z.name, zahlen: cfg.zahlen(z) }); }
            popupFehler(delFehler, '');
            if (delModal) { delModal.hidden = false; }
        }
        var delJa = teil('del-ja');
        if (delJa) {
            delJa.addEventListener('click', function () {
                if (!aktuell) { return; }
                api('loeschen', { id: aktuell.id }).then(function (res) {
                    if (!res || !res.ok) {
                        popupFehler(delFehler, fehlertext(res && res.code ? res.code : 'antwort'));
                        return;
                    }
                    if (delModal) { delModal.hidden = true; }
                    listeLaden();
                });
            });
        }

        var alleKnopf = teil('alle-freigaben');
        var alleModal = doc.getElementById(cfg.modal + 'alle-freigaben-modal');
        var alleJa = teil('alle-freigaben-ja');
        var FREI = 'fm-verlauf-icon-knopf-freigabe-aktiv';
        function alleKnopfStellen() {
            if (alleKnopf && tbody) { alleKnopf.hidden = !tbody.querySelector('.' + FREI); }
        }
        if (alleKnopf && tbody) {
            if (typeof MutationObserver !== 'undefined') {
                new MutationObserver(alleKnopfStellen).observe(tbody, {
                    subtree: true, childList: true, attributes: true, attributeFilter: ['class']
                });
            }
            alleKnopf.addEventListener('click', function () { if (alleModal) { alleModal.hidden = false; } });
        }
        if (alleJa) {
            alleJa.addEventListener('click', function () {
                var ziele = [];
                Array.prototype.forEach.call(tbody.querySelectorAll('[data-liste-id]'), function (tr) {
                    ziele.push(tr.getAttribute('data-liste-id'));
                });
                global.FMApi.post('freigabe.php', { site: site, aktion: 'alle_loeschen', daten: { bereich: cfg.art, ziele: ziele } }, csrf).then(function (res) {
                    if (alleModal) { alleModal.hidden = true; }
                    if (!res || !res.ok) { meldungZeigen(fehlertext(res && res.code ? res.code : 'antwort')); return; }
                    listeLaden();
                });
            });
        }

        wennSichtbar(wurzel, listeLaden);
    }

    global.FMListe = function (cfg) {
        function starteAlle() {
            Array.prototype.forEach.call(doc.querySelectorAll(cfg.wurzel), function (el) { init(cfg, el); });
        }
        if (doc.readyState === 'loading') {
            doc.addEventListener('DOMContentLoaded', starteAlle);
        } else {
            starteAlle();
        }
        return { init: function () { starteAlle(); } };
    };
})(typeof window !== 'undefined' ? window : globalThis);
