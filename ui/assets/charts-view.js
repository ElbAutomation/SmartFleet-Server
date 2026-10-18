// Reiter "Charts" (Phase 2 - Darstellung): laedt Kartenbloecke zu 25,
// zeichnet je Karte eine Sparkline (FMCharts.verlaufMini), bedient das
// Zahnrad-Popup (Diagrammtyp/Wert-Modus) und das Reihenfolge-Popup
// (Drag&Drop mit Suchfeld). Dasselbe Grundmuster wie charts-auswahl.js:
// eine IIFE, initialisiert ueber DOMContentLoaded UND erneut nach jedem
// Auto-Reload-Austausch von <main> (data-gestartet verhindert Doppelstart).
//
// Wiederanlauf nach Auto-Reload: fm.js feuert dafuer KEIN Ereignis, sondern
// ruft aus initInhalt() eine feste, benannte Funktion auf einem globalen
// Objekt auf (Vorbild window.FMSystemwerte.init(), siehe fm.js Zeile ~410).
// Deshalb hier derselbe Vertrag statt eines Event-Listeners:
// window.FMChartsView = { init: alleStarten }, dazu in fm.js ein
// zusaetzlicher Aufruf direkt neben dem bestehenden FMSystemwerte-Aufruf.
(function () {
    'use strict';

    var SEITE = 25;

    // Griff-Symbol (drei horizontale Linien) links an jeder Zeile des
    // Reihenfolge-Popups - Nutzerwunsch: "Icon mit horizontalen Linien,
    // symbolisiert dass man hier anfassen und schieben kann, so wie im
    // iPhone". Gezeichnetes SVG wie Lupe/Zahnrad, direkt inline (dasselbe
    // Muster wie das Lupe-Symbol in kartenBauen() - kein Umweg ueber ein
    // <template>, weil es nur hier gebraucht wird).
    var GRIFF_SVG = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
        + 'stroke-linecap="round" aria-hidden="true">'
        + '<line x1="4" y1="7" x2="20" y2="7"></line>'
        + '<line x1="4" y1="12" x2="20" y2="12"></line>'
        + '<line x1="4" y1="17" x2="20" y2="17"></line></svg>';

    /** Teilt eine Gesamtzahl in Bloecke fester Groesse (letzter Block kleiner). */
    function kartenBloecke(gesamt, seite) {
        var bloecke = [];
        for (var off = 0; off < gesamt; off += seite) {
            bloecke.push({ offset: off, laenge: Math.min(seite, gesamt - off) });
        }
        return bloecke;
    }

    /** Verschiebt ein Element einer Id-Liste an einen neuen Index - reine Funktion, fuer Drag&Drop UND Tests. */
    function naechsteReihenfolge(liste, verschobenesId, zielIndex) {
        var von = liste.indexOf(verschobenesId);
        if (von === -1) {
            return liste.slice();
        }
        var neu = liste.slice();
        neu.splice(von, 1);
        var ziel = Math.max(0, Math.min(zielIndex, neu.length));
        neu.splice(ziel, 0, verschobenesId);
        return neu;
    }

    function fmt(text) {
        var a = Array.prototype.slice.call(arguments, 1);
        var i = 0;
        return String(text).replace(/%s/g, function () { return a[i++]; });
    }

    function kartenId(z) {
        return z.msno + '|' + z.block_uuid + '|' + z.out_name;
    }

    // Zahl plus Einheit, in der Schreibweise der Oberflaeche. Dieselbe
    // Zusammensetzung wie auf der Dashboard-Kachel (dashboard.js, wertText):
    // ein GESCHUETZTES Leerzeichen dazwischen (Nutzervorgabe 2026-09-25, an
    // jeder Anzeigestelle gleich; U+00A0 statt eines gewoehnlichen, weil die
    // Zeile sonst zwischen Wert und Einheit umbrach), und FMCharts.zahlLokal
    // ist dieselbe Funktion,
    // die auch die Achsen und der Tooltip benutzen - eine zweite
    // Formatierung sahe im selben Kartenkopf anders aus als im Diagramm
    // darunter.
    function wertText(roh, einheit) {
        if (roh === null || roh === undefined) { return ''; }
        var zahlText = (window.FMCharts && window.FMCharts.zahlLokal)
            ? window.FMCharts.zahlLokal(roh) : String(roh);
        return zahlText + (einheit ? '\u00a0' + einheit : '');
    }

    function init(wurzel) {
        if (wurzel.getAttribute('data-gestartet') === '1') {
            return;
        }
        wurzel.setAttribute('data-gestartet', '1');

        var iconVorlage = document.getElementById('fm-charts-icon-zahnrad');
        var iconZahnradHtml = iconVorlage ? iconVorlage.innerHTML : '';

        var T = {};
        try { T = JSON.parse(wurzel.getAttribute('data-texte') || '{}'); } catch (e) { T = {}; }
        T.aktiv_markierung = wurzel.getAttribute('data-freigabe-text') || '';
        var site = wurzel.getAttribute('data-site');
        var alleMs = wurzel.getAttribute('data-msno-alle') === '1';
        var msno = alleMs ? null : parseInt(wurzel.getAttribute('data-msno'), 10);
        var csrf = wurzel.getAttribute('data-csrf');
        var darfAendern = wurzel.getAttribute('data-edit') === '1';

        var grid = wurzel.querySelector('[data-cv="grid"]');
        // Meldung ueber der Reiterleiste (FMMeldungOben, Layout::head()).
        var meldung = (window.FMMeldungOben ? window.FMMeldungOben(wurzel.querySelector('[data-cv="meldung"]') || document.querySelector('#fm-meldung-oben [data-cv="meldung"]')) : wurzel.querySelector('[data-cv="meldung"]'));
        var keineKarten = wurzel.querySelector('[data-cv="keine-karten"]');
        var lizenz = wurzel.querySelector('[data-cv="lizenz"]');
        var mehrBox = wurzel.querySelector('[data-cv="mehr"]');
        var mehrAnzeige = wurzel.querySelector('[data-cv="anzeige"]');
        var mehrKnopf = wurzel.querySelector('[data-cv="mehr-laden"]');

        var geladen = [];  // Liste der Kartenobjekte (Server-Reihenfolge)
        var gesamt = 0;

        function t(k) { return T[k] || k; }

        function fehlerAnzeigen(text) {
            if (!meldung) { return; }
            meldung.textContent = text;
            meldung.hidden = text === '';
        }

        function api(aktion, daten) {
            return fetch('charts-view.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({ site: site, aktion: aktion, daten: daten || {} })
            }).then(function (r) {
                return r.json().catch(function () { return { ok: false, code: 'antwort' }; }).then(function (j) {
                    return { status: r.status, body: j };
                });
            }).then(function (res) {
                if (!res.body || typeof res.body.ok === 'undefined') {
                    throw new Error('antwort');
                }
                return res.body;
            });
        }

        // Verdrahtet das Schliessen-Kreuz und den Hintergrund-Klick eines
        // Popups - fehlte bisher komplett (Nutzerfund: "das Kreuz oben
        // links zum Schliessen des Fensters funktioniert nicht"). Anders
        // als das globale "Mein Konto"-Popup in fm.js sind diese beiden
        // Popups Teil von <main> und binden sich deshalb selbst, nach
        // demselben Muster wie ChartsAuswahl/VaultPanel.
        function modalSchliessenVerdrahten(modal) {
            if (!modal) { return; }
            modal.addEventListener('click', function (ev) {
                if (ev.target === modal) { modal.hidden = true; }
            });
            Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (knopf) {
                knopf.addEventListener('click', function () { modal.hidden = true; });
            });
        }

        function fehlertext(code) {
            var karte = {
                lizenz: 'fehler_lizenz', sitzung: 'fehler_sitzung', csrf: 'fehler_csrf', methode: 'fehler_methode',
                antwort: 'fehler_antwort', ungueltig: 'fehler_ungueltig', berechtigung: 'fehler_berechtigung',
                unbekannt: 'fehler_unbekannt'
            };
            return t(karte[code] || 'fehler_ungueltig');
        }

        function kartenBauen(z) {
            var el = document.createElement('div');
            // Die "-aktiv"-Klasse auf der KARTE (nicht nur auf dem Icon)
            // reserviert per CSS den Platz fuer die dritte Markierung nur
            // dann, wenn sie tatsaechlich erscheint - sonst bliebe der Platz
            // auf jeder anderen Karte leer (Nutzerkorrektur).
            el.className = 'fm-charts-karte' + (z.freigabe_aktiv ? ' fm-charts-karte-freigabe-aktiv' : '');
            el.setAttribute('data-cv-karte', kartenId(z));
            var kopf = document.createElement('div');
            kopf.className = 'fm-verlauf-kopf';
            var label = document.createElement('span');
            label.className = 'fm-verlauf-label';
            label.textContent = z.label + (alleMs ? ' (MS ' + z.msno + ')' : '');
            kopf.appendChild(label);
            var wert = document.createElement('span');
            wert.className = 'fm-verlauf-wert';
            wert.setAttribute('data-cv-wert', '1');
            kopf.appendChild(wert);
            el.appendChild(kopf);

            var chartDiv = document.createElement('div');
            chartDiv.className = 'fm-verlauf-chart';
            chartDiv.id = 'fm-cv-' + z.skey + '-' + z.msno;
            el.appendChild(chartDiv);

            var werkzeug = document.createElement('div');
            werkzeug.className = 'fm-charts-karte-werkzeug';
            // Freigabe-Markierung zuerst (= linkestes Icon, Nutzerwunsch),
            // dieselbe Groesse wie die Lupe, rot hinterlegt.
            if (z.freigabe_aktiv) {
                var freigabeIcon = document.createElement('span');
                freigabeIcon.className = 'fm-charts-karte-freigabe';
                freigabeIcon.title = t('aktiv_markierung') || '';
                freigabeIcon.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
                    + 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
                    + '<path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/>'
                    + '<polyline points="16 6 12 2 8 6"/><line x1="12" y1="2" x2="12" y2="15"/></svg>';
                werkzeug.appendChild(freigabeIcon);
            }
            var lupe = document.createElement('a');
            lupe.className = 'fm-verlauf-zoom';
            lupe.href = 'chart.php?' + new URLSearchParams({ site: site, msno: String(z.msno), b: z.block_uuid, o: z.out_name }).toString();
            lupe.setAttribute('aria-label', t('vollansicht'));
            lupe.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">'
                + '<circle cx="11" cy="11" r="7"></circle><line x1="21" y1="21" x2="16.2" y2="16.2"></line></svg>';
            werkzeug.appendChild(lupe);
            if (darfAendern) {
                var zahnrad = document.createElement('button');
                zahnrad.type = 'button';
                zahnrad.className = 'fm-btn-icon-aktion fm-btn-sekundaer';
                zahnrad.setAttribute('data-cv-zahnrad', kartenId(z));
                zahnrad.setAttribute('aria-label', t('zahnrad_titel'));
                zahnrad.title = t('zahnrad_titel');
                zahnrad.innerHTML = iconZahnradHtml;
                zahnrad.addEventListener('click', function () { zahnradOeffnen(z); });
                werkzeug.appendChild(zahnrad);
            }
            el.appendChild(werkzeug);
            return el;
        }

        function verlaufLaden(zeilen) {
            var jeMs = {};
            zeilen.forEach(function (z) {
                jeMs[z.msno] = jeMs[z.msno] || [];
                jeMs[z.msno].push(z);
            });
            Object.keys(jeMs).forEach(function (ms) {
                var liste = jeMs[ms];
                api('verlauf', { msno: parseInt(ms, 10), skeys: liste.map(function (z) { return z.skey; }) }).then(function (res) {
                    if (!res.ok) { return; }
                    liste.forEach(function (z) {
                        var punkte = (res.data.verlauf && res.data.verlauf[z.skey]) || [];
                        var daten = punkte.map(function (p) { return [p.t * 1000, Math.round(p.avg * 100) / 100]; });
                        var el = grid.querySelector('[data-cv-karte="' + kartenId(z) + '"]');
                        if (!el) { return; }
                        var wertEl = el.querySelector('[data-cv-wert]');
                        if (wertEl && punkte.length > 0) {
                            // Dieselbe Schreibweise wie die Achsen und der
                            // Tooltip im Diagramm darunter. String() gab die
                            // Zahl roh aus, also mit Punkt als Dezimalzeichen
                            // - in der deutschen Oberflaeche falsch.
                            wertEl.textContent = wertText(punkte[punkte.length - 1].avg, z.einheit_wirksam);
                        }
                        window.FMCharts.verlaufMini(el.querySelector('.fm-verlauf-chart').id, [
                            { name: z.label, rolle: 'primaer', daten: daten }
                        ], z.chart_typ);
                    });
                }).catch(function () { fehlerAnzeigen(t('fehler_antwort')); });
            });
        }

        // Aktivierte Werte des STANDORTS gegen die Grenze - jeder Wert ist
        // ein Chart. Kommt nur mit dem ersten Block; max null = unbegrenzt.
        function lizenzZeigen(d) {
            if (!lizenz || typeof d.anzahl !== 'number') { return; }
            var satz;
            if (d.max === null || d.max === undefined) {
                satz = fmt(t('lizenz_unbegrenzt'), d.anzahl);
            } else {
                satz = fmt(t('lizenz_begrenzt'), d.anzahl, d.max);
                if (d.anzahl >= d.max) { satz += ' ' + t('lizenz_voll'); }
            }
            lizenz.textContent = satz;
            lizenz.hidden = false;
        }

        function blockLaden(offset) {
            api('karten', { msno: msno, offset: offset }).then(function (res) {
                if (!res.ok) {
                    fehlerAnzeigen(fehlertext(res.code));
                    return;
                }
                fehlerAnzeigen('');
                gesamt = res.data.gesamt;
                geladen = geladen.concat(res.data.zeilen);
                res.data.zeilen.forEach(function (z) { grid.appendChild(kartenBauen(z)); });
                verlaufLaden(res.data.zeilen);
                keineKarten.hidden = gesamt > 0;
                lizenzZeigen(res.data);
                if (alleLoeschenKnopf) { alleLoeschenKnopf.hidden = !res.data.hat_aktive_freigaben; }
                var geladenAnzahl = offset + res.data.zeilen.length;
                if (geladenAnzahl < gesamt) {
                    mehrBox.hidden = false;
                    mehrAnzeige.textContent = fmt(t('anzeige'), geladenAnzahl, gesamt);
                } else {
                    mehrBox.hidden = true;
                }
            }).catch(function () { fehlerAnzeigen(t('fehler_antwort')); });
        }

        if (mehrKnopf) {
            mehrKnopf.addEventListener('click', function () { blockLaden(geladen.length); });
        }

        // ---------------- Zahnrad-Popup ----------------
        var konfigModal = document.getElementById('fm-charts-konfig-modal');
        var konfigTyp = wurzel.querySelector('[data-cv="konfig-typ"]');
        var konfigWertModus = wurzel.querySelector('[data-cv="konfig-wert-modus"]');
        var konfigSpeichernKnopf = wurzel.querySelector('[data-cv="konfig-speichern"]');
        var konfigFehler = wurzel.querySelector('[data-cv="konfig-fehler"]');
        var konfigEinheit = wurzel.querySelector('[data-cv="konfig-einheit"]');
        // Schalter "Einheit anzeigen" (Popup-Redesign): aus = ausdruecklich keine.
        var konfigEinheitAn = wurzel.querySelector('[data-cv="konfig-einheit-an"]');
        var konfigEinheitAuto = wurzel.querySelector('[data-cv="konfig-einheit-auto"]');
        var konfigEinheitAutoZeile = wurzel.querySelector('[data-cv="konfig-einheit-auto-zeile"]');
        var konfigAktuell = null;
        modalSchliessenVerdrahten(konfigModal);

        // Ein gesetzter Schalter und ein gefuelltes Feld widersprechen sich;
        // statt beim Speichern zu entscheiden, welches gilt, wird das Feld
        // gesperrt und geleert.
        function einheitFeldSperren() {
            if (!konfigEinheit || !konfigEinheitAn) { return; }
            konfigEinheit.disabled = !konfigEinheitAn.checked;
            if (!konfigEinheitAn.checked) { konfigEinheit.value = ''; }
        }
        if (konfigEinheitAn) {
            konfigEinheitAn.addEventListener('change', einheitFeldSperren);
        }

        function zahnradOeffnen(z) {
            konfigAktuell = z;
            if (konfigTyp) { konfigTyp.value = z.chart_typ; }
            if (konfigWertModus) { konfigWertModus.value = z.wert_modus; }
            if (window.FMPopup && konfigModal) {
                window.FMPopup.segmentSetzen(konfigModal, 'fm-cv-typ', z.chart_typ);
                window.FMPopup.segmentSetzen(konfigModal, 'fm-cv-modus', z.wert_modus);
            }
            if (konfigEinheitAuto) { konfigEinheitAuto.textContent = z.einheit_auto || ''; }
            if (konfigEinheitAutoZeile) { konfigEinheitAutoZeile.hidden = !z.einheit_auto; }
            if (konfigEinheit) {
                // Im Feld steht die UEBERSCHREIBUNG, die automatische nur als
                // Platzhalter: stuende sie als Inhalt drin, machte ein Klick
                // auf Speichern aus einer geerbten Einheit eine feste.
                konfigEinheit.value = (z.einheit === null || z.einheit === undefined) ? '' : z.einheit;
                konfigEinheit.placeholder = z.einheit_auto || '';
            }
            if (konfigEinheitAn) {
                konfigEinheitAn.checked = (z.einheit !== '');
                einheitFeldSperren();
            }
            if (konfigFehler) { konfigFehler.hidden = true; }
            if (konfigModal) { konfigModal.hidden = false; }
        }

        if (konfigSpeichernKnopf) {
            konfigSpeichernKnopf.addEventListener('click', function () {
                if (!konfigAktuell) { return; }
                // null = automatisch, '' = ausdruecklich keine, sonst die
                // eigene. Ein leeres Feld ist NICHT dasselbe wie der gesetzte
                // Schalter.
                var einheit = null;
                if (konfigEinheitAn && !konfigEinheitAn.checked) {
                    einheit = '';
                } else if (konfigEinheit && konfigEinheit.value.trim() !== '') {
                    einheit = konfigEinheit.value.trim();
                }
                api('konfig_speichern', {
                    msno: konfigAktuell.msno, b: konfigAktuell.block_uuid, o: konfigAktuell.out_name,
                    typ: konfigTyp.value, wert_modus: konfigWertModus.value, einheit: einheit
                }).then(function (res) {
                    if (!res.ok) {
                        window.FMPopup.meldung(konfigFehler, fehlertext(res.code));
                        return;
                    }
                    konfigAktuell.chart_typ = konfigTyp.value;
                    konfigAktuell.wert_modus = konfigWertModus.value;
                    konfigAktuell.einheit = einheit;
                    konfigAktuell.einheit_wirksam = (einheit !== null) ? einheit : (konfigAktuell.einheit_auto || '');
                    verlaufLaden([konfigAktuell]);
                    if (konfigModal) { konfigModal.hidden = true; }
                }).catch(function () { window.FMPopup.meldung(konfigFehler, t('fehler_antwort')); });
            });
        }

        // ---------------- Reihenfolge-Popup ----------------
        var reihenfolgeKnopf = wurzel.querySelector('[data-ch-reihenfolge]');
        var reihenfolgeModal = document.getElementById('fm-charts-reihenfolge-modal');
        var reihenfolgeListe = wurzel.querySelector('[data-cv="reihenfolge-liste"]');
        var reihenfolgeSpeichernKnopf = wurzel.querySelector('[data-cv="reihenfolge-speichern"]');
        var reihenfolgeFehler = wurzel.querySelector('[data-cv="reihenfolge-fehler"]');
        var reihenfolgeZeilen = []; // volle Liste, Server-Reihenfolge zu Beginn
        modalSchliessenVerdrahten(reihenfolgeModal);

        // Kein Suchfeld (Nutzerfund: "sinnlos, weil ich dann nirgends die
        // gefundenen Eintraege hinschieben kann" - ein Filter blendet die
        // Nachbarzeilen aus, die man als Ziel bräuchte). Die Liste zeigt
        // immer alle Zeilen.
        function reihenfolgeZeichnen() {
            if (!reihenfolgeListe) { return; }
            reihenfolgeListe.innerHTML = '';
            reihenfolgeZeilen.forEach(function (z) {
                var li = document.createElement('li');
                li.className = 'fm-charts-reihenfolge-zeile';
                li.setAttribute('draggable', 'true');
                li.setAttribute('data-id', kartenId(z));
                var griff = document.createElement('span');
                griff.className = 'fm-charts-reihenfolge-griff';
                griff.setAttribute('aria-hidden', 'true');
                griff.innerHTML = GRIFF_SVG;
                li.appendChild(griff);
                var label = document.createElement('span');
                label.className = 'fm-charts-reihenfolge-label';
                label.textContent = z.label;
                // Der Miniserver als zweite, gedaempfte Zeile (Popup-Redesign).
                if (alleMs) {
                    var ms = document.createElement('small');
                    ms.textContent = 'MS ' + z.msno;
                    label.appendChild(ms);
                }
                li.appendChild(label);
                reihenfolgeListe.appendChild(li);
            });
            reihenfolgeFiltern();
        }

        // Suchfeld ueber der Liste: blendet nicht passende Zeilen aus, die
        // Reihenfolge der uebrigen bleibt ziehbar.
        var reihenfolgeSuche = wurzel.querySelector('[data-cv="reihenfolge-suche"]');
        function reihenfolgeFiltern() {
            if (!reihenfolgeListe || !reihenfolgeSuche) { return; }
            var q = reihenfolgeSuche.value.trim().toLowerCase();
            Array.prototype.forEach.call(reihenfolgeListe.children, function (li) {
                li.hidden = q !== '' && li.textContent.toLowerCase().indexOf(q) === -1;
            });
        }
        if (reihenfolgeSuche) { reihenfolgeSuche.addEventListener('input', reihenfolgeFiltern); }

        // Drag&Drop ueber Event-Delegation auf der Liste statt je Zeile
        // eigener Listener - eine Liste kann (Enterprise, unbegrenzte
        // Werteanzahl) tausende Zeilen haben. Zeigt zusaetzlich deutlich,
        // WO eingefuegt wird (Nutzerfund: "sieht man sehr schlecht wo man
        // hinschiebt"): ein farbiger Strich ueber oder unter der Zeile,
        // je nachdem in welcher Haelfte der Zeile die Maus gerade steht.
        var zielZeile = null, zielNach = false;

        function zielZuruecksetzen() {
            if (zielZeile) {
                zielZeile.classList.remove('fm-charts-reihenfolge-ziel-oben', 'fm-charts-reihenfolge-ziel-unten');
            }
            zielZeile = null;
        }

        if (reihenfolgeListe) {
            reihenfolgeListe.addEventListener('dragstart', function (ev) {
                var li = ev.target.closest ? ev.target.closest('li') : null;
                if (!li) { return; }
                ev.dataTransfer.setData('text/plain', li.getAttribute('data-id'));
                li.classList.add('fm-charts-reihenfolge-ziehend');
            });
            reihenfolgeListe.addEventListener('dragover', function (ev) {
                ev.preventDefault();
                var li = ev.target.closest ? ev.target.closest('li') : null;
                if (!li) { return; }
                var rect = li.getBoundingClientRect();
                var nach = (ev.clientY - rect.top) > rect.height / 2;
                if (li !== zielZeile) {
                    zielZuruecksetzen();
                    zielZeile = li;
                }
                zielNach = nach;
                li.classList.toggle('fm-charts-reihenfolge-ziel-oben', !nach);
                li.classList.toggle('fm-charts-reihenfolge-ziel-unten', nach);
            });
            reihenfolgeListe.addEventListener('dragleave', function (ev) {
                if (!reihenfolgeListe.contains(ev.relatedTarget)) {
                    zielZuruecksetzen();
                }
            });
            reihenfolgeListe.addEventListener('dragend', function (ev) {
                var li = ev.target.closest ? ev.target.closest('li') : null;
                if (li) { li.classList.remove('fm-charts-reihenfolge-ziehend'); }
                zielZuruecksetzen();
            });
            reihenfolgeListe.addEventListener('drop', function (ev) {
                ev.preventDefault();
                var verschobenesId = ev.dataTransfer.getData('text/plain');
                var li = ev.target.closest ? ev.target.closest('li') : null;
                var nach = zielNach;
                zielZuruecksetzen();
                if (!li || !verschobenesId) { return; }
                var zielId = li.getAttribute('data-id');
                if (zielId === verschobenesId) { return; }
                var idListe = reihenfolgeZeilen.map(kartenId);
                var zielIndex = idListe.indexOf(zielId) + (nach ? 1 : 0);
                var neueIdListe = naechsteReihenfolge(idListe, verschobenesId, zielIndex);
                reihenfolgeZeilen = neueIdListe.map(function (id) {
                    return reihenfolgeZeilen.filter(function (r) { return kartenId(r) === id; })[0];
                });
                reihenfolgeZeichnen();
            });
        }

        if (reihenfolgeKnopf) {
            reihenfolgeKnopf.addEventListener('click', function () {
                api('reihenfolge_lesen', { msno: msno }).then(function (res) {
                    if (!res.ok) {
                        window.FMPopup.meldung(reihenfolgeFehler, fehlertext(res.code));
                        return;
                    }
                    if (reihenfolgeFehler) { reihenfolgeFehler.hidden = true; }
                    reihenfolgeZeilen = res.data.zeilen;
                    if (reihenfolgeSuche) { reihenfolgeSuche.value = ''; }
                    reihenfolgeZeichnen();
                    if (reihenfolgeModal) { reihenfolgeModal.hidden = false; }
                }).catch(function () { window.FMPopup.meldung(reihenfolgeFehler, t('fehler_antwort')); });
            });
        }
        if (reihenfolgeSpeichernKnopf) {
            reihenfolgeSpeichernKnopf.addEventListener('click', function () {
                var payload = reihenfolgeZeilen.map(function (z) {
                    return alleMs ? { b: z.block_uuid, o: z.out_name, msno: z.msno } : { b: z.block_uuid, o: z.out_name };
                });
                api('reihenfolge_speichern', { msno: msno, reihenfolge: payload }).then(function (res) {
                    if (!res.ok) {
                        window.FMPopup.meldung(reihenfolgeFehler, fehlertext(res.code));
                        return;
                    }
                    if (reihenfolgeModal) { reihenfolgeModal.hidden = true; }
                    grid.innerHTML = '';
                    geladen = [];
                    blockLaden(0);
                }).catch(function () { window.FMPopup.meldung(reihenfolgeFehler, t('fehler_antwort')); });
            });
        }

        // ---------------- "Alle Freigaben loeschen" ----------------
        var alleLoeschenKnopf = wurzel.querySelector('[data-cv-alle-freigaben-loeschen]');
        var alleLoeschenModal = document.getElementById('fm-charts-alle-freigaben-modal');
        modalSchliessenVerdrahten(alleLoeschenModal);
        if (alleLoeschenKnopf && alleLoeschenModal) {
            alleLoeschenKnopf.addEventListener('click', function () { alleLoeschenModal.hidden = false; });
            alleLoeschenModal.querySelector('[data-cv-alle-freigaben-ja]').addEventListener('click', function () {
                // alleMs (Standort-weite Ansicht): kein msno -> loescht den
                // ganzen Standort. Sonst: nur diesen einen Miniserver.
                fetch('freigabe.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                    body: JSON.stringify({ site: site, aktion: 'alle_loeschen', daten: alleMs ? {} : { msno: msno } })
                }).then(function (res) { return res.json(); }).then(function () {
                    alleLoeschenModal.hidden = true;
                    grid.innerHTML = '';
                    geladen = [];
                    blockLaden(0);
                }).catch(function () { alleLoeschenModal.hidden = true; });
            });
        }

        blockLaden(0);
    }

    function alleStarten() {
        document.querySelectorAll('#fm-charts-view').forEach(function (el) { init(el); });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', alleStarten);
    } else {
        alleStarten();
    }
    // fm.js feuert nach einem Auto-Reload-Austausch von <main> KEIN Ereignis,
    // sondern ruft aus initInhalt() eine feste Funktion auf einem globalen
    // Objekt auf (siehe Kopfkommentar) - deshalb hier kein
    // addEventListener('fm:inhalt-ersetzt', ...), sondern derselbe Vertrag
    // wie window.FMSystemwerte.
    window.FMChartsView = { init: alleStarten };

    if (window.__FM_CHARTSVIEW_TEST__) {
        window.FMChartsViewIntern = {
            naechsteReihenfolge: naechsteReihenfolge, kartenBloecke: kartenBloecke, wertText: wertText
        };
    }
})();
