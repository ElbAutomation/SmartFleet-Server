// Reiter "Charts" (Phase 2 - Darstellung): laedt Kartenbloecke zu 25,
// zeichnet je Karte eine Sparkline (FMCharts.verlaufMini), bedient das
// Zahnrad-Popup (Diagrammtyp/Wert-Modus) und das Reihenfolge-Popup
// (Ziehen per Maus/Finger/Stift und Pfeiltasten, mit Suchfeld). Dasselbe Grundmuster wie charts-auswahl.js:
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

    /**
     * Verschiebt verschobenesId vor bzw. hinter refId. Der Index zaehlt in
     * der Liste OHNE den verschobenen Eintrag - so fuegt naechsteReihenfolge()
     * ein. Bis 2026-10-18 rechnete das Ablegen in der vollen Liste, und eine
     * nach unten gezogene Zeile landete eine Position zu weit.
     */
    function reihenfolgeNeben(liste, verschobenesId, refId, dahinter) {
        if (verschobenesId === refId) {
            return liste.slice();
        }
        var ohne = liste.filter(function (id) { return id !== verschobenesId; });
        var i = ohne.indexOf(refId);
        if (i === -1) {
            return liste.slice();
        }
        return naechsteReihenfolge(liste, verschobenesId, i + (dahinter ? 1 : 0));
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
        var grenze = wurzel.querySelector('[data-cv="grenze"]');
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
            // Ohne auswertbare Antwort weiter als Ablehnung: die Aufrufer
            // zeigen dann im catch fehler_antwort.
            return FMApi.post('charts-view.php', { site: site, aktion: aktion, daten: daten || {} }, csrf).then(function (j) {
                if (j.ohneAntwort) {
                    throw new Error('antwort');
                }
                return j;
            });
        }

        // Kreuz, Abbrechen und Hintergrund schliesst popup.js fuer jede
        // fm-pop-Karte (Serveroptimierung M34).

        function fehlertext(code) {
            var karte = {
                sitzung: 'fehler_sitzung', csrf: 'fehler_csrf', methode: 'fehler_methode',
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
            // Nicht mehr in der Projektdatei: Die Karte bleibt mit ihrem
            // Verlauf stehen, bis der Wert im Reiter Systemwerte geloescht wird.
            if (z.geloescht) {
                var weg = document.createElement('span');
                weg.className = 'fm-badge fm-badge-error fm-charts-geloescht';
                weg.textContent = t('geloescht');
                var d = new Date(z.geloescht * 1000);
                weg.title = fmt(t('geloescht_titel'), d.toLocaleString());
                label.appendChild(document.createTextNode(' '));
                label.appendChild(weg);
            }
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
        // ein Chart. Kommt nur mit dem ersten Block.
        function grenzeZeigen(d) {
            if (!grenze || typeof d.anzahl !== 'number' || typeof d.max !== 'number') { return; }
            var satz = fmt(t('grenze_belegt'), d.anzahl, d.max);
            if (d.anzahl >= d.max) { satz += ' ' + t('grenze_voll'); }
            grenze.textContent = satz;
            grenze.hidden = false;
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
                grenzeZeigen(res.data);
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
                if (window.FMSpeichern) { window.FMSpeichern.laeuft(konfigSpeichernKnopf); }
                api('konfig_speichern', {
                    msno: konfigAktuell.msno, b: konfigAktuell.block_uuid, o: konfigAktuell.out_name,
                    typ: konfigTyp.value, wert_modus: konfigWertModus.value, einheit: einheit
                }).then(function (res) {
                    if (window.FMSpeichern) { window.FMSpeichern.zuruecksetzen(konfigSpeichernKnopf); }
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
                }).catch(function () {
                    if (window.FMSpeichern) { window.FMSpeichern.zuruecksetzen(konfigSpeichernKnopf); }
                    window.FMPopup.meldung(konfigFehler, t('fehler_antwort'));
                });
            });
        }

        // ---------------- Reihenfolge-Popup ----------------
        var reihenfolgeKnopf = wurzel.querySelector('[data-ch-reihenfolge]');
        var reihenfolgeModal = document.getElementById('fm-charts-reihenfolge-modal');
        var reihenfolgeListe = wurzel.querySelector('[data-cv="reihenfolge-liste"]');
        var reihenfolgeSpeichernKnopf = wurzel.querySelector('[data-cv="reihenfolge-speichern"]');
        var reihenfolgeFehler = wurzel.querySelector('[data-cv="reihenfolge-fehler"]');
        var reihenfolgeZeilen = []; // volle Liste, Server-Reihenfolge zu Beginn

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
                li.setAttribute('data-id', kartenId(z));
                // Der Griff ist ein Button: ziehen mit Maus, Finger oder
                // Stift, verschieben mit den Pfeiltasten (Entwurf B
                // "Diagramm-Reihenfolge", 2026-10-18).
                var griff = document.createElement('button');
                griff.type = 'button';
                griff.className = 'fm-charts-reihenfolge-griff';
                griff.setAttribute('aria-label', fmt(t('reihenfolge_griff'), z.label));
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

        // Verschieben ueber Event-Delegation auf der Liste statt je Zeile
        // eigener Listener - eine Liste kann (hohe Grenze der
        // Werteanzahl) tausende Zeilen haben. Pointer-Events statt HTML5-
        // Drag&Drop: das funktioniert mit Maus, Finger und Stift gleich
        // (HTML5-Ziehen ist auf Touch-Geraeten je nach Browser unzuverlaessig).
        // Die Maus zieht an der ganzen Zeile, Finger und Stift nur am Griff -
        // sonst liesse sich die Liste nicht mehr scrollen. Ein farbiger Strich
        // ueber oder unter der Zielzeile zeigt, WO eingefuegt wird
        // (Nutzerfund: "sieht man sehr schlecht wo man hinschiebt").
        var reihenfolgeAnsage = wurzel.querySelector('[data-cv="reihenfolge-ansage"]');
        var zug = null;

        function sichtbareIds() {
            return Array.prototype.filter.call(reihenfolgeListe.children, function (li) { return !li.hidden; })
                .map(function (li) { return li.getAttribute('data-id'); });
        }

        function zeilenVerschieben(id, refId, dahinter) {
            var idListe = reihenfolgeZeilen.map(kartenId);
            var neueIdListe = reihenfolgeNeben(idListe, id, refId, dahinter);
            var nachId = {};
            reihenfolgeZeilen.forEach(function (r) { nachId[kartenId(r)] = r; });
            reihenfolgeZeilen = neueIdListe.map(function (i) { return nachId[i]; });
            reihenfolgeZeichnen();
        }

        function griffFokussieren(id) {
            var v = sichtbareIds();
            var li = reihenfolgeListe.children[reihenfolgeZeilen.map(kartenId).indexOf(id)];
            if (!li) { return; }
            var g = li.querySelector('.fm-charts-reihenfolge-griff');
            if (g) { g.focus(); }
            if (li.scrollIntoView) { li.scrollIntoView({ block: 'nearest' }); }
            if (reihenfolgeAnsage) {
                var z = reihenfolgeZeilen.filter(function (r) { return kartenId(r) === id; })[0];
                reihenfolgeAnsage.textContent = fmt(t('reihenfolge_position'), z ? z.label : '', v.indexOf(id) + 1, v.length);
            }
        }

        function zielZuruecksetzen() {
            if (zug && zug.ziel) {
                zug.ziel.classList.remove('fm-charts-reihenfolge-ziel-oben', 'fm-charts-reihenfolge-ziel-unten');
            }
            if (zug) { zug.ziel = null; }
        }

        function zielSetzen() {
            var r = reihenfolgeListe.getBoundingClientRect();
            var y = Math.max(r.top + 1, Math.min(r.bottom - 1, zug.y));
            var e = document.elementFromPoint(r.left + r.width / 2, y);
            var li = e && e.closest ? e.closest('.fm-charts-reihenfolge-zeile') : null;
            if (!li || !reihenfolgeListe.contains(li)) { return; }
            var lr = li.getBoundingClientRect();
            var nach = (y - lr.top) > lr.height / 2;
            if (li !== zug.ziel) {
                zielZuruecksetzen();
                zug.ziel = li;
            }
            zug.nach = nach;
            li.classList.toggle('fm-charts-reihenfolge-ziel-oben', !nach);
            li.classList.toggle('fm-charts-reihenfolge-ziel-unten', nach);
        }

        // Steht Finger oder Maus am oberen/unteren Rand der Liste, scrollt sie
        // weiter - auch ohne Bewegung, dann kommt kein pointermove.
        function randScrollen() {
            if (!zug) { return; }
            var r = reihenfolgeListe.getBoundingClientRect();
            var rand = 36, schritt = 0;
            if (zug.y < r.top + rand) { schritt = -Math.ceil((r.top + rand - zug.y) / 4); }
            else if (zug.y > r.bottom - rand) { schritt = Math.ceil((zug.y - (r.bottom - rand)) / 4); }
            if (schritt) {
                reihenfolgeListe.scrollTop += schritt;
                zielSetzen();
            }
            window.requestAnimationFrame(randScrollen);
        }

        function zugEnde(ablegen) {
            if (!zug) { return; }
            var z = zug;
            var ziel = z.ziel, nach = z.nach;
            zielZuruecksetzen();
            z.li.classList.remove('fm-charts-reihenfolge-ziehend');
            zug = null;
            if (ablegen && ziel && ziel.getAttribute('data-id') !== z.id) {
                zeilenVerschieben(z.id, ziel.getAttribute('data-id'), nach);
                griffFokussieren(z.id);
            }
        }

        if (reihenfolgeListe) {
            reihenfolgeListe.addEventListener('pointerdown', function (ev) {
                if (ev.button !== 0 || zug) { return; }
                var li = ev.target.closest ? ev.target.closest('.fm-charts-reihenfolge-zeile') : null;
                var griff = ev.target.closest ? ev.target.closest('.fm-charts-reihenfolge-griff') : null;
                if (!li || (!griff && ev.pointerType !== 'mouse')) { return; }
                ev.preventDefault();
                var fang = griff || li;
                // Ohne Capture laufen pointermove/pointerup trotzdem ueber die
                // Liste; ein Fehler hier (Zeiger schon weg) soll das Ziehen
                // nicht verhindern.
                try { fang.setPointerCapture(ev.pointerId); } catch (e) { /* weiter ohne Capture */ }
                zug = { id: li.getAttribute('data-id'), li: li, y: ev.clientY, ziel: null, nach: false };
                li.classList.add('fm-charts-reihenfolge-ziehend');
                window.requestAnimationFrame(randScrollen);
            });
            reihenfolgeListe.addEventListener('pointermove', function (ev) {
                if (!zug) { return; }
                zug.y = ev.clientY;
                zielSetzen();
            });
            reihenfolgeListe.addEventListener('pointerup', function () { zugEnde(true); });
            reihenfolgeListe.addEventListener('pointercancel', function () { zugEnde(false); });
            reihenfolgeListe.addEventListener('lostpointercapture', function () { zugEnde(false); });

            // Tastatur am Griff: Pfeil hoch/runter um eine sichtbare Zeile,
            // Pos1/Ende an den Anfang bzw. das Ende der sichtbaren Liste.
            reihenfolgeListe.addEventListener('keydown', function (ev) {
                var griff = ev.target.closest ? ev.target.closest('.fm-charts-reihenfolge-griff') : null;
                if (!griff) { return; }
                var id = griff.parentNode.getAttribute('data-id');
                var v = sichtbareIds();
                var i = v.indexOf(id), ref = null, dahinter = false;
                if (ev.key === 'ArrowUp') { ref = v[i - 1]; }
                else if (ev.key === 'ArrowDown') { ref = v[i + 1]; dahinter = true; }
                else if (ev.key === 'Home') { ref = v[0]; }
                else if (ev.key === 'End') { ref = v[v.length - 1]; dahinter = true; }
                else { return; }
                ev.preventDefault();
                if (!ref || ref === id) { return; }
                zeilenVerschieben(id, ref, dahinter);
                griffFokussieren(id);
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
                if (window.FMSpeichern) { window.FMSpeichern.laeuft(reihenfolgeSpeichernKnopf); }
                api('reihenfolge_speichern', { msno: msno, reihenfolge: payload }).then(function (res) {
                    if (window.FMSpeichern) { window.FMSpeichern.zuruecksetzen(reihenfolgeSpeichernKnopf); }
                    if (!res.ok) {
                        window.FMPopup.meldung(reihenfolgeFehler, fehlertext(res.code));
                        return;
                    }
                    if (reihenfolgeModal) { reihenfolgeModal.hidden = true; }
                    grid.innerHTML = '';
                    geladen = [];
                    blockLaden(0);
                }).catch(function () {
                    if (window.FMSpeichern) { window.FMSpeichern.zuruecksetzen(reihenfolgeSpeichernKnopf); }
                    window.FMPopup.meldung(reihenfolgeFehler, t('fehler_antwort'));
                });
            });
        }

        // ---------------- "Alle Freigaben loeschen" ----------------
        var alleLoeschenKnopf = wurzel.querySelector('[data-cv-alle-freigaben-loeschen]');
        var alleLoeschenModal = document.getElementById('fm-charts-alle-freigaben-modal');
        if (alleLoeschenKnopf && alleLoeschenModal) {
            alleLoeschenKnopf.addEventListener('click', function () { alleLoeschenModal.hidden = false; });
            alleLoeschenModal.querySelector('[data-cv-alle-freigaben-ja]').addEventListener('click', function () {
                // alleMs (Standort-weite Ansicht): kein msno -> loescht den
                // ganzen Standort. Sonst: nur diesen einen Miniserver. In
                // beiden Faellen nur Chart-Freigaben (bereich 'charts').
                FMApi.post('freigabe.php', { site: site, aktion: 'alle_loeschen', daten: alleMs ? { bereich: 'charts' } : { msno: msno, bereich: 'charts' } }, csrf).then(function (j) {
                    alleLoeschenModal.hidden = true;
                    if (j.ohneAntwort) { return; }
                    grid.innerHTML = '';
                    geladen = [];
                    blockLaden(0);
                });
            });
        }

        var gestartet = false;
        wennSichtbar(wurzel, function () { gestartet = true; blockLaden(0); });

        // Aenderung im Reiter Systemwerte (charts-auswahl.js meldet jedes
        // erfolgreiche Speichern): Karten und Zaehler sind dann veraltet.
        // Neu geladen wird erst, wenn der Reiter wieder sichtbar ist, und
        // nur nach einer Aenderung - ein blosser Reiterwechsel laedt nichts.
        var panel = wurzel.closest ? wurzel.closest('.fm-tabpanel') : null;
        var veraltet = false;
        function neuLaden() {
            veraltet = false;
            grid.innerHTML = '';
            geladen = [];
            blockLaden(0);
        }
        function aufAenderung() {
            // fm.js tauscht beim Auto-Reload <main> aus - die alte Instanz
            // meldet sich dann ab, die neue hat ihre eigene Liste.
            if (!document.body.contains(wurzel)) {
                document.removeEventListener('fm:systemwerte-geaendert', aufAenderung);
                if (beobachter) { beobachter.disconnect(); }
                return;
            }
            if (!gestartet) { return; }
            if (!panel || panel.classList.contains('fm-tabpanel-active')) {
                neuLaden();
            } else {
                veraltet = true;
            }
        }
        document.addEventListener('fm:systemwerte-geaendert', aufAenderung);
        var beobachter = null;
        if (panel && typeof MutationObserver !== 'undefined') {
            beobachter = new MutationObserver(function () {
                if (veraltet && panel.classList.contains('fm-tabpanel-active')) {
                    neuLaden();
                }
            });
            beobachter.observe(panel, { attributes: true, attributeFilter: ['class'] });
        }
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
            naechsteReihenfolge: naechsteReihenfolge, reihenfolgeNeben: reihenfolgeNeben,
            kartenBloecke: kartenBloecke, wertText: wertText
        };
    }
})();
