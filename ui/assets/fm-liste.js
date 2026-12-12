// Gemeinsamer Kern der Reiter "Dashboards" und "Systemschema" (Standort und
// Geraet, Serveroptimierung M34): holt die Liste ueber den API-Endpunkt,
// fuellt die Tabelle und bedient die drei Popups (Anlegen, Umbenennen,
// Loeschen). Das Geruest - Tabelle, Kopfzeilen, Popups - rendert
// FM\Ui\DashboardListe bzw. FM\Ui\SchemaListe; hier entstehen nur die
// Zeilen. Was beide unterscheidet (Endpunkt, Attribut-Praefix, Spalten,
// Zahlen der Loeschabfrage), beschreiben dashboard-liste.js und
// schema-liste.js und reichen es an FMListe(cfg).
//
// Wiederanlauf nach Auto-Reload: fm.js tauscht beim 15-Sekunden-Reload das
// ganze <main> aus; Skripte darin laufen NICHT erneut. Ein Ereignis feuert
// fm.js dafuer nicht, sondern ruft aus initInhalt() eine feste Funktion auf
// einem globalen Objekt auf (window.FMDashboards, window.FMSchemaListe) -
// genau das Objekt, das FMListe(cfg) zurueckgibt. Ohne das waeren Knoepfe
// und Popups nach dem ersten Reload tot.
//
// cfg: wurzel (Selektor), attr (data-dl / data-sl), api, seite (Ziel der
// Zeile), art (fuer FMFreigabe), icons (ID-Praefix der <template>),
// modal (ID-Praefix der Popups), spalten(z, zelle) -> [td, ...] zwischen
// Name und Zeit, zahlen(z) -> Zahlen der Loeschabfrage.
(function (global) {
    'use strict';

    if (global.FMListe) { return; }

    var doc = global.document;

    /**
     * Dieselbe Darstellung wie initLocalTime() in fm.js. Die Funktion dort
     * ist hier nicht aufrufbar (sie laeuft in einer eigenen IIFE), und die
     * Zeilen entstehen ohnehin erst nach dem letzten initInhalt()-Lauf -
     * deshalb setzt diese Funktion den Text selbst. Das Attribut
     * data-utc-ts bleibt trotzdem stehen: laeuft initLocalTime() spaeter
     * doch noch einmal ueber die Seite, rechnet es denselben Wert aus,
     * statt eine fest formatierte Zeichenkette vorzufinden.
     */
    function zeitText(ts) {
        if (!ts) { return ''; }
        var d = new Date(ts * 1000);
        function z(n) { return (n < 10 ? '0' : '') + n; }
        var de = doc.documentElement.lang === 'de';
        var tag = de ? (z(d.getDate()) + '.' + z(d.getMonth() + 1) + '.' + d.getFullYear())
                     : (d.getFullYear() + '-' + z(d.getMonth() + 1) + '-' + z(d.getDate()));
        return tag + ' ' + z(d.getHours()) + ':' + z(d.getMinutes());
    }

    // Eine Zelle mit eigenem Sortierwert: zellenWert() in fm.js nimmt
    // data-sort dem Text vor. Ohne das sortierte "10" vor "9", weil alsZahl()
    // zwar Zahlen kennt, der Text hier aber schon eine ist - der Grund ist die
    // Zeit daneben, die als "24.09.2026 08:15" nie zur Zahl wird.
    function zelle(sortWert, text) {
        var td = doc.createElement('td');
        td.setAttribute('data-sort', String(sortWert));
        td.textContent = String(text);
        return td;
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

    function init(cfg, wurzel) {
        // Genau einmal je Wurzelelement - initInhalt() ruft init() nach
        // JEDEM Fragmenttausch, und ein zweiter Lauf haengte an jedem Knopf
        // einen zweiten Listener.
        if (wurzel.getAttribute('data-gestartet') === '1') { return; }
        wurzel.setAttribute('data-gestartet', '1');

        var T = {};
        try { T = JSON.parse(wurzel.getAttribute('data-texte') || '{}'); } catch (e) { T = {}; }
        function t(k) { return T[k] || k; }
        function teil(name) { return wurzel.querySelector('[' + cfg.attr + '="' + name + '"]'); }

        var site = wurzel.getAttribute('data-site');
        // Leer = Standort-Ebene. "0" ist der LoxBerry und damit eine ECHTE
        // Geraeteebene - deshalb der Vergleich gegen '' statt einer
        // Wahrheitspruefung, die die 0 verschluckt haette.
        var msnoRoh = wurzel.getAttribute('data-msno');
        var msno = (msnoRoh === null || msnoRoh === '') ? null : parseInt(msnoRoh, 10);
        var csrf = wurzel.getAttribute('data-csrf');
        var darfAendern = wurzel.getAttribute('data-edit') === '1';

        var tbody = teil('tbody');
        // Meldung ueber der Reiterleiste (FMMeldungOben, Layout::head()).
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
            // Keine auswertbare Antwort (auch die HTML-Fehlerseite eines
            // PHP-Abbruchs) kommt als Code 'antwort' - 'ungueltig' hiesse
            // "Ungueltige Eingabe" und schickte den Partner in die falsche
            // Richtung.
            return FMApi.post(cfg.api, { site: site, aktion: aktion, daten: daten || {} }, csrf);
        }


        function symbolKnopf(html, titel, klasse) {
            var b = doc.createElement('button');
            b.type = 'button';
            b.className = 'fm-btn-icon-aktion' + (klasse ? ' ' + klasse : '');
            b.setAttribute('aria-label', titel);
            b.title = titel;
            // Der Inhalt ist das serverseitig gerenderte <template> mit dem
            // SVG - keine Anlagendaten, deshalb ist innerHTML hier in
            // Ordnung. Jeder Wert aus der Datenbank geht ueber textContent.
            b.innerHTML = html;
            return b;
        }

        function zeileBauen(z) {
            var tr = doc.createElement('tr');
            var ziel = cfg.seite + '?site=' + encodeURIComponent(site) + '&id=' + encodeURIComponent(z.id);
            // Die GANZE Zeile fuehrt zur Vollansicht (Nutzerwunsch).
            // initClickableRows() in fm.js laesst Klicks auf a/button/input
            // in Ruhe - der Name-Link und die Symbolknoepfe behalten also
            // ihre eigene Wirkung.
            tr.setAttribute('data-row-href', ziel);
            // Immer ein NEUER Tab (Nutzerwunsch 2026-09-24): Die Vollansicht
            // laeuft ohne Kopfzeile, und der Weg zurueck ist dieser Tab hier.
            // Ohne ihn waere die Liste weg und mit ihr jede Navigation.
            tr.setAttribute('data-row-target', '_blank');
            // Fuer "Alle Freigaben loeschen": genau die ids dieser Liste.
            tr.setAttribute('data-liste-id', z.id);

            var tdName = doc.createElement('td');
            var a = doc.createElement('a');
            a.href = ziel;
            a.target = '_blank';
            // noopener: Der neue Tab bekommt kein window.opener und kann den
            // aufrufenden nicht umleiten.
            a.rel = 'noopener';
            a.textContent = z.name;
            a.title = t('oeffnen');
            tdName.appendChild(a);
            tr.appendChild(tdName);

            cfg.spalten(z, zelle, t).forEach(function (td) { tr.appendChild(td); });

            var tdZeit = doc.createElement('td');
            // Sortiert wird nach dem Zeitstempel, nicht nach der
            // dargestellten Zeichenkette: die steht je nach Sprache als
            // 24.09.2026 oder 2026-09-24 da und sortierte einmal falsch.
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
                // Teilen LINKS von Loeschen (Nutzerwunsch 2026-09-25) -
                // dasselbe Popup wie in der Vollansicht, damit nichts erst
                // geoeffnet werden muss, um es zu teilen. Ohne freigabe.js
                // (kein Aenderungsrecht, also auch kein Popup im Markup)
                // entfaellt der Knopf ganz, statt ins Leere zu zeigen.
                if (global.FMFreigabe) {
                    // Eine bestehende Freigabe rot wie in der Vollansicht;
                    // freigabe.js schaltet die Klasse nach Speichern/Loeschen.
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

        // Belegte und freie Plaetze des STANDORTS: 'anzahl' zaehlt alle
        // Ebenen des Standorts, nicht nur die Zeilen dieser Tabelle;
        // 'max' null heisst unbegrenzt.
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
            // An der Grenze ist der Button gesperrt wie "Neue Regel" im
            // Alarmmanagement; der Satz daneben sagt warum. Der Server lehnt
            // trotzdem selbst ab.
            var knopf = teil('neu');
            if (knopf) { knopf.disabled = d.max !== null && d.max !== undefined && d.anzahl >= d.max; }
        }

        function listeLaden() {
            // msno null = Standort-Ebene: das Feld bleibt ganz weg, denn die
            // API unterscheidet "nicht gesetzt" von der Zahl 0.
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
                // Sortierung und Zeilenklick sitzen in fm.js und laufen dort
                // aus initInhalt() - zu diesem Zeitpunkt ist die Tabelle aber
                // noch leer, die Zeilen entstehen erst hier. Beide Funktionen
                // binden seit der Sperre in fm.js hoechstens einmal je
                // Tabelle bzw. Zeile, ein erneuter Aufruf ist also gefahrlos.
                if (global.FMTabellen) {
                    global.FMTabellen.sortierbar();
                    global.FMTabellen.zeilenKlick();
                }
            });
        }

        // ---------------- Popups ----------------
        var neuModal = doc.getElementById(cfg.modal + 'neu-modal');
        var umModal = doc.getElementById(cfg.modal + 'umbenennen-modal');
        var delModal = doc.getElementById(cfg.modal + 'loeschen-modal');
        // Kreuz, Abbrechen und Hintergrund schliesst popup.js fuer jede
        // fm-pop-Karte (Serveroptimierung M34).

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
                // Die EBENE muss mit: ohne sie legt der Server einen Eintrag
                // auf Standort-Ebene an (msno NULL), waehrend listeLaden()
                // daneben nach der Geraetenummer fragt - der frisch angelegte
                // Eintrag erschien dann nirgends, wo man ihn gesucht haette.
                // Dieselbe Bildung wie dort, inklusive der Unterscheidung
                // "nicht gesetzt" gegen die Zahl 0 (LoxBerry).
                var daten = { name: neuName ? neuName.value : '' };
                if (msno !== null) { daten.msno = msno; }
                api('anlegen', daten).then(function (res) {
                    if (!res || !res.ok) {
                        popupFehler(neuFehler, fehlertext(res && res.code ? res.code : 'antwort'));
                        return;
                    }
                    // Nach Erfolg schliesst ein Popup von selbst.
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

        // ---------------- Alle Freigaben loeschen ----------------
        // Nur die Freigaben der Eintraege dieser Liste (Nutzervorgabe
        // 2026-11-04): der Server bekommt ihre ids, nicht den Standort - ein
        // Dashboard traegt immer msno 0, msno grenzt also nichts ab. Sichtbar
        // nur, solange eine Zeile eine Freigabe hat; freigabe.js schaltet die
        // Klasse am Zeilen-Button, der Beobachter zieht den Button nach.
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
