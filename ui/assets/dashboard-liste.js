// Reiter "Dashboards" (Standort und Geraet): holt die Liste ueber
// ui/dashboard-api.php, fuellt die Tabelle und bedient die drei Popups
// (Anlegen, Umbenennen, Loeschen). Das Geruest - Tabelle, Kopfzeilen,
// Popups - rendert FM\Ui\DashboardListe; hier entstehen nur die Zeilen.
//
// Wiederanlauf nach Auto-Reload: fm.js tauscht beim 15-Sekunden-Reload das
// ganze <main> aus; Skripte darin laufen NICHT erneut. Ein Ereignis feuert
// fm.js dafuer nicht, sondern ruft aus initInhalt() eine feste Funktion auf
// einem globalen Objekt auf (Vorbild window.FMSystemwerte). Deshalb hier
// derselbe Vertrag: window.FMDashboards = { init: starteAlle }, dazu in
// fm.js ein Aufruf neben dem bestehenden FMSystemwerte-Aufruf. Ohne das
// waeren Knoepfe und Popups nach dem ersten Reload tot.
(function (global) {
    'use strict';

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

    function init(wurzel) {
        // Genau einmal je Wurzelelement - initInhalt() ruft init() nach
        // JEDEM Fragmenttausch, und ein zweiter Lauf haengte an jedem Knopf
        // einen zweiten Listener.
        if (wurzel.getAttribute('data-gestartet') === '1') { return; }
        wurzel.setAttribute('data-gestartet', '1');

        var T = {};
        try { T = JSON.parse(wurzel.getAttribute('data-texte') || '{}'); } catch (e) { T = {}; }
        function t(k) { return T[k] || k; }

        var site = wurzel.getAttribute('data-site');
        // Leer = Standort-Ebene. "0" ist der LoxBerry und damit eine ECHTE
        // Geraeteebene - deshalb der Vergleich gegen '' statt einer
        // Wahrheitspruefung, die die 0 verschluckt haette.
        var msnoRoh = wurzel.getAttribute('data-msno');
        var msno = (msnoRoh === null || msnoRoh === '') ? null : parseInt(msnoRoh, 10);
        var csrf = wurzel.getAttribute('data-csrf');
        var darfAendern = wurzel.getAttribute('data-edit') === '1';

        var tbody = wurzel.querySelector('[data-dl="tbody"]');
        // Meldung ueber der Reiterleiste (FMMeldungOben, Layout::head()).
        var meldung = (window.FMMeldungOben ? window.FMMeldungOben(wurzel.querySelector('[data-dl="meldung"]') || document.querySelector('#fm-meldung-oben [data-dl="meldung"]')) : wurzel.querySelector('[data-dl="meldung"]'));
        var keine = wurzel.querySelector('[data-dl="keine"]');
        var lizenz = wurzel.querySelector('[data-dl="lizenz"]');

        var iconEye = doc.getElementById('fm-dashboards-icon-eye');
        var iconEdit = doc.getElementById('fm-dashboards-icon-edit');
        var iconTrash = doc.getElementById('fm-dashboards-icon-trash');
        var iconTeilen = doc.getElementById('fm-dashboards-icon-teilen');
        var iconEyeHtml = iconEye ? iconEye.innerHTML : '';
        var iconEditHtml = iconEdit ? iconEdit.innerHTML : '';
        var iconTrashHtml = iconTrash ? iconTrash.innerHTML : '';
        var iconTeilenHtml = iconTeilen ? iconTeilen.innerHTML : '';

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
            return fetch('dashboard-api.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({ site: site, aktion: aktion, daten: daten || {} })
            // Eigener Code fuer "keine auswertbare Antwort": Hier landet auch
            // die HTML-Fehlerseite eines PHP-Abbruchs. 'ungueltig' hiesse
            // "Ungueltige Eingabe" und schickte den Partner in die falsche
            // Richtung.
            }).then(function (r) { return r.json(); }).catch(function () {
                return { ok: false, code: 'antwort', data: {} };
            });
        }

        // Verdrahtet Schliessen-Kreuz und Hintergrund-Klick eines Popups.
        // Diese Popups sind Teil von <main> und binden sich deshalb selbst -
        // dasselbe Muster wie in charts-view.js.
        function modalVerdrahten(modal) {
            if (!modal) { return; }
            modal.addEventListener('click', function (ev) {
                if (ev.target === modal) { modal.hidden = true; }
            });
            Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (knopf) {
                knopf.addEventListener('click', function () { modal.hidden = true; });
            });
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
            var ziel = 'dashboard.php?site=' + encodeURIComponent(site) + '&id=' + encodeURIComponent(z.id);
            // Die GANZE Zeile fuehrt zum Dashboard (Nutzerwunsch).
            // initClickableRows() in fm.js laesst Klicks auf a/button/input
            // in Ruhe - der Name-Link und die drei Symbolknoepfe behalten
            // also ihre eigene Wirkung.
            tr.setAttribute('data-row-href', ziel);
            // Immer ein NEUER Tab (Nutzerwunsch 2026-09-24): Das Dashboard
            // laeuft im Vollbild ohne Kopfzeile, und der Weg zurueck ist
            // dieser Tab hier. Ohne ihn waere die Liste weg und mit ihr
            // jede Navigation.
            tr.setAttribute('data-row-target', '_blank');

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

            var tdKacheln = doc.createElement('td');
            // data-sort: zellenWert() in fm.js nimmt es dem Text vor. Ohne
            // das sortierte "10" vor "9", weil alsZahl() zwar Zahlen kennt,
            // der Text hier aber schon eine ist - der Grund ist die Zeit
            // daneben, die als "24.09.2026 08:15" nie zur Zahl wird.
            tdKacheln.setAttribute('data-sort', String(z.kacheln));
            tdKacheln.textContent = String(z.kacheln);
            tr.appendChild(tdKacheln);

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
                // dasselbe Popup wie in der Vollansicht, damit ein Dashboard
                // nicht erst geoeffnet werden muss, um es zu teilen.
                // Ohne freigabe.js (kein Aenderungsrecht, also auch kein
                // Popup im Markup) entfaellt der Knopf ganz, statt ins Leere
                // zu zeigen.
                if (global.FMFreigabe) {
                    // Eine bestehende Freigabe rot wie in der Vollansicht;
                    // freigabe.js schaltet die Klasse nach Speichern/Loeschen.
                    var teilen = symbolKnopf(iconTeilenHtml, t('teilen'),
                        z.freigabe_aktiv ? 'fm-verlauf-icon-knopf-freigabe-aktiv' : '');
                    teilen.addEventListener('click', function () {
                        global.FMFreigabe.oeffnen({
                            site: site, msno: 0, art: 'dash', zielA: z.id, zielB: '', knopf: teilen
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
            var knopf = wurzel.querySelector('[data-dl="neu"]');
            if (knopf) { knopf.disabled = d.max !== null && d.max !== undefined && d.anzahl >= d.max; }
        }

        function listeLaden() {
            // msno null = Standort-Ebene: das Feld bleibt ganz weg, denn
            // DashboardApi unterscheidet "nicht gesetzt" von der Zahl 0.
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
        var neuModal = doc.getElementById('fm-dashboard-neu-modal');
        var umModal = doc.getElementById('fm-dashboard-umbenennen-modal');
        var delModal = doc.getElementById('fm-dashboard-loeschen-modal');
        modalVerdrahten(neuModal);
        modalVerdrahten(umModal);
        modalVerdrahten(delModal);

        var neuName = wurzel.querySelector('[data-dl="neu-name"]');
        var neuFehler = wurzel.querySelector('[data-dl="neu-fehler"]');
        var umName = wurzel.querySelector('[data-dl="um-name"]');
        var umFehler = wurzel.querySelector('[data-dl="um-fehler"]');
        var delFehler = wurzel.querySelector('[data-dl="del-fehler"]');
        var aktuell = null;

        function popupFehler(feld, text) {
            window.FMPopup.meldung(feld, text);
        }

        var neuKnopf = wurzel.querySelector('[data-dl="neu"]');
        if (neuKnopf && neuModal) {
            neuKnopf.addEventListener('click', function () {
                if (neuName) { neuName.value = ''; }
                popupFehler(neuFehler, '');
                neuModal.hidden = false;
                if (neuName) { neuName.focus(); }
            });
        }
        var neuSpeichern = wurzel.querySelector('[data-dl="neu-speichern"]');
        if (neuSpeichern) {
            neuSpeichern.addEventListener('click', function () {
                // Die EBENE muss mit: ohne sie legt der Server ein
                // Standort-Dashboard an (msno NULL), waehrend listeLaden()
                // daneben nach der Geraetenummer fragt - das frisch
                // angelegte Dashboard erschien dann nirgends, wo man es
                // gesucht haette. Dieselbe Bildung wie dort, inklusive der
                // Unterscheidung "nicht gesetzt" gegen die Zahl 0 (LoxBerry).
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
        var umSpeichern = wurzel.querySelector('[data-dl="um-speichern"]');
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
            if (window.FMPopup) { window.FMPopup.loeschabfrageFuellen(delModal, { name: z.name, zahlen: { kacheln: z.kacheln } }); }
            popupFehler(delFehler, '');
            if (delModal) { delModal.hidden = false; }
        }
        var delJa = wurzel.querySelector('[data-dl="del-ja"]');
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

        listeLaden();
    }

    function starteAlle() {
        Array.prototype.forEach.call(doc.querySelectorAll('#fm-dashboards'), function (el) { init(el); });
    }

    if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', starteAlle);
    } else {
        starteAlle();
    }

    // Siehe Kopfkommentar: fm.js ruft das nach jedem <main>-Austausch aus
    // initInhalt() auf, ein Ereignis gibt es dafuer nicht.
    global.FMDashboards = { init: function () { starteAlle(); } };
})(typeof window !== 'undefined' ? window : globalThis);
