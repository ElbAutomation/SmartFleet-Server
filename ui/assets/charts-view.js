(function () {
    'use strict';

    var SEITE = 25;

    var GRIFF_SVG = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
        + 'stroke-linecap="round" aria-hidden="true">'
        + '<line x1="4" y1="7" x2="20" y2="7"></line>'
        + '<line x1="4" y1="12" x2="20" y2="12"></line>'
        + '<line x1="4" y1="17" x2="20" y2="17"></line></svg>';

    function kartenBloecke(gesamt, seite) {
        var bloecke = [];
        for (var off = 0; off < gesamt; off += seite) {
            bloecke.push({ offset: off, laenge: Math.min(seite, gesamt - off) });
        }
        return bloecke;
    }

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

        var meldung = (window.FMMeldungOben ? window.FMMeldungOben(wurzel.querySelector('[data-cv="meldung"]') || document.querySelector('#fm-meldung-oben [data-cv="meldung"]')) : wurzel.querySelector('[data-cv="meldung"]'));
        var keineKarten = wurzel.querySelector('[data-cv="keine-karten"]');
        var lizenz = wurzel.querySelector('[data-cv="lizenz"]');
        var mehrBox = wurzel.querySelector('[data-cv="mehr"]');
        var mehrAnzeige = wurzel.querySelector('[data-cv="anzeige"]');
        var mehrKnopf = wurzel.querySelector('[data-cv="mehr-laden"]');

        var geladen = [];
        var gesamt = 0;

        function t(k) { return T[k] || k; }

        function fehlerAnzeigen(text) {
            if (!meldung) { return; }
            meldung.textContent = text;
            meldung.hidden = text === '';
        }

        function api(aktion, daten) {

            return FMApi.post('charts-view.php', { site: site, aktion: aktion, daten: daten || {} }, csrf).then(function (j) {
                if (j.ohneAntwort) {
                    throw new Error('antwort');
                }
                return j;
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

                            wertEl.textContent = wertText(punkte[punkte.length - 1].avg, z.einheit_wirksam);
                        }
                        window.FMCharts.verlaufMini(el.querySelector('.fm-verlauf-chart').id, [
                            { name: z.label, rolle: 'primaer', daten: daten }
                        ], z.chart_typ);
                    });
                }).catch(function () { fehlerAnzeigen(t('fehler_antwort')); });
            });
        }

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

        var konfigModal = document.getElementById('fm-charts-konfig-modal');
        var konfigTyp = wurzel.querySelector('[data-cv="konfig-typ"]');
        var konfigWertModus = wurzel.querySelector('[data-cv="konfig-wert-modus"]');
        var konfigSpeichernKnopf = wurzel.querySelector('[data-cv="konfig-speichern"]');
        var konfigFehler = wurzel.querySelector('[data-cv="konfig-fehler"]');
        var konfigEinheit = wurzel.querySelector('[data-cv="konfig-einheit"]');

        var konfigEinheitAn = wurzel.querySelector('[data-cv="konfig-einheit-an"]');
        var konfigEinheitAuto = wurzel.querySelector('[data-cv="konfig-einheit-auto"]');
        var konfigEinheitAutoZeile = wurzel.querySelector('[data-cv="konfig-einheit-auto-zeile"]');
        var konfigAktuell = null;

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

        var reihenfolgeKnopf = wurzel.querySelector('[data-ch-reihenfolge]');
        var reihenfolgeModal = document.getElementById('fm-charts-reihenfolge-modal');
        var reihenfolgeListe = wurzel.querySelector('[data-cv="reihenfolge-liste"]');
        var reihenfolgeSpeichernKnopf = wurzel.querySelector('[data-cv="reihenfolge-speichern"]');
        var reihenfolgeFehler = wurzel.querySelector('[data-cv="reihenfolge-fehler"]');
        var reihenfolgeZeilen = [];

        function reihenfolgeZeichnen() {
            if (!reihenfolgeListe) { return; }
            reihenfolgeListe.innerHTML = '';
            reihenfolgeZeilen.forEach(function (z) {
                var li = document.createElement('li');
                li.className = 'fm-charts-reihenfolge-zeile';
                li.setAttribute('data-id', kartenId(z));

                var griff = document.createElement('button');
                griff.type = 'button';
                griff.className = 'fm-charts-reihenfolge-griff';
                griff.setAttribute('aria-label', fmt(t('reihenfolge_griff'), z.label));
                griff.innerHTML = GRIFF_SVG;
                li.appendChild(griff);
                var label = document.createElement('span');
                label.className = 'fm-charts-reihenfolge-label';
                label.textContent = z.label;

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

        var reihenfolgeSuche = wurzel.querySelector('[data-cv="reihenfolge-suche"]');
        function reihenfolgeFiltern() {
            if (!reihenfolgeListe || !reihenfolgeSuche) { return; }
            var q = reihenfolgeSuche.value.trim().toLowerCase();
            Array.prototype.forEach.call(reihenfolgeListe.children, function (li) {
                li.hidden = q !== '' && li.textContent.toLowerCase().indexOf(q) === -1;
            });
        }
        if (reihenfolgeSuche) { reihenfolgeSuche.addEventListener('input', reihenfolgeFiltern); }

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

                try { fang.setPointerCapture(ev.pointerId); } catch (e) {  }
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

        var alleLoeschenKnopf = wurzel.querySelector('[data-cv-alle-freigaben-loeschen]');
        var alleLoeschenModal = document.getElementById('fm-charts-alle-freigaben-modal');
        if (alleLoeschenKnopf && alleLoeschenModal) {
            alleLoeschenKnopf.addEventListener('click', function () { alleLoeschenModal.hidden = false; });
            alleLoeschenModal.querySelector('[data-cv-alle-freigaben-ja]').addEventListener('click', function () {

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

        var panel = wurzel.closest ? wurzel.closest('.fm-tabpanel') : null;
        var veraltet = false;
        function neuLaden() {
            veraltet = false;
            grid.innerHTML = '';
            geladen = [];
            blockLaden(0);
        }
        function aufAenderung() {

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

    window.FMChartsView = { init: alleStarten };

    if (window.__FM_CHARTSVIEW_TEST__) {
        window.FMChartsViewIntern = {
            naechsteReihenfolge: naechsteReihenfolge, reihenfolgeNeben: reihenfolgeNeben,
            kartenBloecke: kartenBloecke, wertText: wertText
        };
    }
})();
