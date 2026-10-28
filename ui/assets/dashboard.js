(function (global) {
    'use strict';

    var TAKT_MS   = 60000;
    var SCHMAL_PX = 768;

    var TAKT_STUMM = 3;

    function jsonAttr(el, name) {
        try {
            return JSON.parse(el.getAttribute(name) || '{}');
        } catch (e) {
            return {};
        }
    }

    function zahl(wert, vorgabe) {
        var n = parseInt(wert, 10);
        return isNaN(n) ? vorgabe : n;
    }

    function post(wurzel, aktion, daten) {
        return FMApi.post('dashboard-api.php', { site: wurzel.getAttribute('data-site'), aktion: aktion, daten: daten || {} },
            wurzel.getAttribute('data-csrf'));
    }

    function schliessenSymbol() {
        var tpl = document.getElementById('fm-icon-x');
        return tpl ? tpl.innerHTML : '&times;';
    }

    function meldung(wurzel, text, ok) {
        var m = wurzel.querySelector('[data-db="meldung"]');
        if (!m) { return; }
        m.innerHTML = '';
        var span = document.createElement('span');
        span.textContent = text || '';
        m.appendChild(span);

        var zu = document.createElement('button');
        zu.type = 'button';
        zu.className = 'fm-banner-close';

        zu.innerHTML = schliessenSymbol();

        var titel = jsonAttr(wurzel, 'data-texte')['meldung_schliessen'] || '';
        zu.setAttribute('aria-label', titel);
        zu.setAttribute('title', titel);
        zu.addEventListener('click', function () { m.hidden = true; });
        m.appendChild(zu);

        m.className = 'fm-dashboard-meldung fm-banner ' + (ok ? 'fm-banner-ok' : 'fm-banner-danger');
        m.hidden = (text || '') === '';
    }

    function fehlertext(T, antwort) {
        var code = (antwort && antwort.code) || 'unbekannt';
        return T['fehler_' + code] || T['fehler_unbekannt'] || '';
    }

    function wegKnopf(T) {
        var tpl = document.getElementById('fm-dashboard-icon-weg');
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'fm-dashboard-kachel-weg';
        b.setAttribute('data-db', 'kachel-weg');
        b.setAttribute('aria-label', T['kachel_entfernen'] || '');
        b.setAttribute('title', T['kachel_entfernen'] || '');
        b.innerHTML = tpl ? tpl.innerHTML : '';
        return b;
    }

    function konfigKnopf(T) {
        var tpl = document.getElementById('fm-dashboard-icon-zahnrad');
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'fm-dashboard-kachel-konfig';
        b.setAttribute('data-db', 'kachel-konfig');
        b.setAttribute('aria-label', T['kachel_konfig'] || '');
        b.setAttribute('title', T['kachel_konfig'] || '');
        b.innerHTML = tpl ? tpl.innerHTML : '';
        return b;
    }

    function artenFuer(msnoWert) {
        return String(msnoWert) === '0'
            ? ['system', 'gauge', 'zustand']
            : ['wert', 'system', 'gauge', 'zustand'];
    }

    var ZOOM_LANG = ['stunden_6', 'stunden_24', 'tage_2', 'tage_7', 'tage_30'];
    var ZOOM_KURZ = ['stunden_6', 'stunden_24'];
    function zoomsFuer(stufe) { return stufe === 'grob' ? ZOOM_LANG : ZOOM_KURZ; }

    function hinweisKachel(inhalt, text) {
        var p = document.createElement('p');
        p.className = 'fm-dashboard-kachel-fehlt';
        p.textContent = text || '';
        inhalt.appendChild(p);
    }

    function hatPunkte(reihen) {
        var n = 0;
        (reihen || []).forEach(function (s) {
            n += (s && s.daten) ? s.daten.length : 0;
        });
        return n > 0;
    }

    function letzterWert(reihen) {
        var gewaehlt = null;
        (reihen || []).forEach(function (s) {
            if (!s || !s.daten || !s.daten.length) { return; }
            if (gewaehlt === null || (s.rolle === 'primaer' && gewaehlt.rolle !== 'primaer')) {
                gewaehlt = s;
            }
        });
        if (gewaehlt === null) { return null; }
        var p = gewaehlt.daten[gewaehlt.daten.length - 1];
        if (!p || p.length < 2 || p[1] === null || p[1] === undefined) { return null; }
        return p[1];
    }

    function wertText(wert, einheit) {
        if (wert === null || wert === undefined) { return ''; }
        var zahlText = (global.FMCharts && global.FMCharts.zahlLokal)
            ? global.FMCharts.zahlLokal(wert) : String(wert);
        return zahlText + (einheit ? '\u00a0' + einheit : '');
    }

    function aktuellText(d, T) {
        if (!d || d.status !== 'ok' || d.art === 'zustand') { return ''; }
        var w = wertText(d.art === 'gauge' ? d.wert : letzterWert(d.reihen), d.einheit);
        return String(T.aktueller_wert || '%s').replace('%s', w === '' ? (T.keine_daten || '') : w);
    }

    function domIdVon(kachelId) {
        return 'fm-db-' + String(kachelId === undefined || kachelId === null ? '' : kachelId)
            .replace(/[^A-Za-z0-9_-]/g, '');
    }

    function chartsEntsorgen(el) {
        if (!global.FMCharts || !global.FMCharts.entsorge || !el) { return; }
        var items = el.classList && el.classList.contains('grid-stack-item')
            ? [el] : Array.prototype.slice.call(el.querySelectorAll('.grid-stack-item'));
        items.forEach(function (item) {
            global.FMCharts.entsorge(domIdVon(item.getAttribute('data-kachel-id')));
        });
    }

    function gaugeGrenzen(G, ziel) {
        if (ziel === 'cpu') { return G.cpu || {}; }
        if (ziel === 'temp') { return G.temp || {}; }
        return G.speicher || {};
    }

    function oderVorgabe(wert, vorgabe) {
        return (wert === undefined || wert === null) ? vorgabe : wert;
    }

    function kachelFuellen(item, d, T, bearbeiten, G) {
        var inhalt = item.querySelector('.grid-stack-item-content');
        if (!inhalt) { return; }
        inhalt.innerHTML = '';

        inhalt.classList.toggle('fm-dashboard-zustand', !!(d && d.art === 'zustand'));

        if (!d || d.status !== 'ok') {
            hinweisKachel(inhalt, T['quelle_fehlt']);
        } else if (d.art === 'zustand') {

            inhalt.innerHTML = d.html || '';
        } else {
            var titel = document.createElement('div');
            titel.className = 'fm-dashboard-kachel-titel';
            var name = document.createElement('span');
            name.className = 'fm-dashboard-kachel-name';

            name.textContent = (d.geraet ? d.geraet + ' · ' : '') + (d.label || '');
            titel.appendChild(name);

            if (d.art !== 'gauge') {
                var wertEl = document.createElement('span');
                wertEl.className = 'fm-verlauf-wert';
                wertEl.setAttribute('data-db-wert', '1');
                wertEl.textContent = wertText(letzterWert(d.reihen), d.einheit);
                titel.appendChild(wertEl);
            }
            inhalt.appendChild(titel);
        }

        if (bearbeiten) {

            if (d && (d.art === 'wert' || d.art === 'system')) {
                inhalt.appendChild(konfigKnopf(T));
            }
            inhalt.appendChild(wegKnopf(T));
        }
        if (!d || d.status !== 'ok' || d.art === 'zustand') {
            return;
        }

        var leer = (d.art === 'gauge') ? (d.wert === null || d.wert === undefined) : !hatPunkte(d.reihen);
        if (leer) {
            hinweisKachel(inhalt, T['keine_daten']);
            return;
        }

        var domId = domIdVon(d.id);
        var ziel = document.createElement('div');
        ziel.className = 'fm-dashboard-kachel-chart';
        ziel.id = domId;

        inhalt.insertBefore(ziel, inhalt.querySelector('[data-db="kachel-weg"]'));

        if (!global.FMCharts) {
            return;
        }
        if (d.art === 'gauge') {

            var g = (d.ziel === 'cpu' && d.grenzen) ? d.grenzen : gaugeGrenzen(G || {}, d.ziel);

            if ((d.einheit || '') === '°C') {

                global.FMCharts.temperaturGauge(
                    domId, d.wert, oderVorgabe(g.min, 0), oderVorgabe(g.max, 100),
                    oderVorgabe(g.warn, 65), oderVorgabe(g.fehler, 80), d.einheit || '', true
                );
                return;
            }
            global.FMCharts.prozentGauge(
                domId, d.wert, oderVorgabe(g.warn, 80), oderVorgabe(g.fehler, 95), d.einheit || '', true, d.zone
            );
            return;
        }
        var spanne = 0;
        (d.reihen || []).forEach(function (s) {
            if (s.daten && s.daten.length) {
                spanne = Math.max(spanne, s.daten[s.daten.length - 1][0] - s.daten[0][0]);
            }
        });

        global.FMCharts.verlaufGross(domId, d.reihen || [], d.einheit || '', spanne, d.chart_typ || 'linie', true);
    }

    function alleFuellen(wurzel, liste, T, bearbeiten, G) {
        (liste || []).forEach(function (d) {
            var id = String(d.id || '').replace(/"/g, '');
            var item = id === '' ? null : wurzel.querySelector('[data-kachel-id="' + id + '"]');
            if (item) { kachelFuellen(item, d, T, bearbeiten, G); }
        });
    }

    function kachelElement(k) {
        var el = document.createElement('div');
        el.className = 'grid-stack-item';
        el.setAttribute('data-kachel-id', String(k.id === undefined || k.id === null ? '' : k.id));
        el.setAttribute('data-art', String(k.art));
        el.setAttribute('data-msno', String(k.msno));
        el.setAttribute('data-ziel', String(k.ziel === undefined || k.ziel === null ? '' : k.ziel));
        el.setAttribute('data-stufe', String(k.stufe || 'fein'));
        el.setAttribute('data-zoom', (k.zoom === null || k.zoom === undefined) ? '' : String(k.zoom));
        el.setAttribute('gs-w', String(k.w));
        el.setAttribute('gs-h', String(k.h));
        if (k.x !== undefined && k.x !== null) { el.setAttribute('gs-x', String(k.x)); }
        if (k.y !== undefined && k.y !== null) { el.setAttribute('gs-y', String(k.y)); }
        el.innerHTML = '<div class="grid-stack-item-content fm-dashboard-kachel"></div>';
        return el;
    }

    function sammeln(wurzel) {
        var out = [];
        Array.prototype.forEach.call(wurzel.querySelectorAll('.grid-stack-item'), function (el) {
            var n = el.gridstackNode || {};
            var zoom = el.getAttribute('data-zoom') || '';
            out.push({
                art: el.getAttribute('data-art'),
                msno: zahl(el.getAttribute('data-msno'), 0),
                ziel: el.getAttribute('data-ziel') || '',
                x: zahl(n.x, zahl(el.getAttribute('gs-x'), 0)),
                y: zahl(n.y, zahl(el.getAttribute('gs-y'), 0)),
                w: zahl(n.w, zahl(el.getAttribute('gs-w'), 1)),
                h: zahl(n.h, zahl(el.getAttribute('gs-h'), 1)),
                stufe: el.getAttribute('data-stufe') || 'fein',
                zoom: zoom === '' ? null : zoom
            });
        });
        return out;
    }

    function init(wurzel) {
        if (!wurzel || wurzel.getAttribute('data-gestartet') === '1') { return; }
        wurzel.setAttribute('data-gestartet', '1');

        var T = jsonAttr(wurzel, 'data-texte');
        var G = jsonAttr(wurzel, 'data-grenzen');

        var V = jsonAttr(wurzel, 'data-vorgaben');
        var spalten = zahl(wurzel.getAttribute('data-spalten'), 12);
        var dashId = wurzel.getAttribute('data-id');
        var darfAendern = wurzel.getAttribute('data-edit') === '1';

        var share = wurzel.getAttribute('data-share') === '1';

        var breitGenug = global.innerWidth > SCHMAL_PX;

        var darfUmschalten = darfAendern && breitGenug;
        var bearbeiten = false;

        var warnEl = document.querySelector('[data-db="ungespeichert"]');
        var offen = false;
        function offenSetzen(wert) {
            offen = wert;
            if (warnEl) { warnEl.hidden = !wert; }
        }

        var hinweis = wurzel.querySelector('[data-db="schmal"]');
        if (hinweis && darfAendern && !breitGenug) { hinweis.hidden = false; }

        var gridEl = wurzel.querySelector('[data-db="grid"]');
        if (!gridEl || !global.GridStack) { return; }

        var leerHinweis = wurzel.querySelector('[data-db="leer"]');
        if (leerHinweis && global.MutationObserver) {
            new global.MutationObserver(function () {
                leerHinweis.hidden = !!gridEl.querySelector('.grid-stack-item');
            }).observe(gridEl, { childList: true });
        }
        var grid = global.GridStack.init({
            column: spalten,
            cellHeight: 80,
            margin: 8,

            staticGrid: true,

            columnOpts: {
                breakpointForWindow: true,
                columnMax: spalten,
                breakpoints: [{ w: SCHMAL_PX, c: 1 }]
            }
        }, gridEl);

        var letzteKacheln = [];

        var hinzuKnopf = document.querySelector('[data-db="hinzufuegen"]');
        function neuFuellen() { alleFuellen(wurzel, letzteKacheln, T, bearbeiten, G); }

        var roh = document.getElementById('fm-dashboard-daten');
        if (roh) {
            try {
                letzteKacheln = JSON.parse(roh.textContent || '[]');
                alleFuellen(wurzel, letzteKacheln, T, bearbeiten, G);
            } catch (e) {  }
        }

        var fehlschlaege = 0;

        function nachladen() {
            return post(wurzel, 'daten', { id: dashId }).then(function (a) {
                if (a && a.ok) {
                    if (fehlschlaege >= TAKT_STUMM) {
                        meldung(wurzel, '', true);
                    }
                    fehlschlaege = 0;
                    letzteKacheln = a.data.kacheln || [];
                    alleFuellen(wurzel, letzteKacheln, T, bearbeiten, G);
                    return;
                }
                fehlschlaege += 1;
                if (fehlschlaege >= TAKT_STUMM) {
                    meldung(wurzel, T['takt_fehler'], false);
                }
            });
        }

        var taktEl = document.querySelector('[data-db="takt"]');
        var taktZiel = 0;
        function taktNeu() { taktZiel = (new Date()).getTime() + TAKT_MS; }
        function taktZeichnen() {
            if (!taktEl) { return; }
            var rest = Math.max(0, taktZiel - (new Date()).getTime());

            var s = Math.ceil(rest / 1000);
            var mmss = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
            taktEl.textContent = (T['takt'] || '%s').replace('%s', mmss);
        }
        taktNeu();
        taktZeichnen();
        global.setInterval(taktZeichnen, 1000);

        var taktVerpasst = false;
        global.document.addEventListener('visibilitychange', function () {
            if (!global.document.hidden && taktVerpasst) {
                taktVerpasst = false;
                if (share) {
                    global.location.reload();
                } else {
                    taktNeu();
                    nachladen();
                }
            }
        });
        if (share) {

            global.setTimeout(function () {
                if (global.document.hidden) { taktVerpasst = true; return; }
                global.location.reload();
            }, TAKT_MS);
        } else {
            global.setInterval(function () {
                if (global.document.hidden) { taktVerpasst = true; return; }

                taktNeu();
                nachladen();
            }, TAKT_MS);
        }

        if (darfUmschalten) {

            grid.on('change', function () {
                if (bearbeiten) { offenSetzen(true); }
            });
            grid.on('resizestop', function () {
                if (global.FMCharts && global.FMCharts.resizeAlle) { global.FMCharts.resizeAlle(); }
            });
        }

        function neuAufbauen() {
            return post(wurzel, 'lesen', { id: dashId }).then(function (a) {
                if (!a || !a.ok) { return; }

                chartsEntsorgen(gridEl);

                grid.removeAll();
                grid.batchUpdate();
                (a.data.kacheln || []).forEach(function (k) {
                    var el = kachelElement(k);
                    gridEl.appendChild(el);
                    grid.makeWidget(el, { x: k.x, y: k.y, w: k.w, h: k.h });
                });
                grid.batchUpdate(false);
                return nachladen();
            });
        }

        function layoutSpeichern() {

            if (grid.getColumn() !== spalten) {
                meldung(wurzel, T['layout_schmal'], false);
                return Promise.resolve(false);
            }
            return post(wurzel, 'kacheln_speichern', { id: dashId, kacheln: sammeln(wurzel) }).then(function (a) {
                if (a && a.ok) {

                    meldung(wurzel, '', true);
                    return neuAufbauen().then(function () { return true; });
                }
                meldung(wurzel, fehlertext(T, a), false);
                return false;
            });
        }

        var stift = document.querySelector('[data-db="bearbeiten-umschalten"]');
        if (stift && !darfUmschalten) { stift.hidden = true; }
        if (stift && darfUmschalten) {
            var stiftStand = function () {

                wurzel.classList.toggle('fm-dashboard-bearbeiten', bearbeiten);
                stift.classList.toggle('fm-aktiv', bearbeiten);
                stift.setAttribute('aria-pressed', bearbeiten ? 'true' : 'false');
                var titel = bearbeiten ? (T['bearbeiten_aus'] || '') : (T['bearbeiten'] || '');
                stift.setAttribute('title', titel);
                stift.setAttribute('aria-label', titel);
                if (hinzuKnopf) { hinzuKnopf.disabled = !bearbeiten; }
            };
            stiftStand();
            stift.addEventListener('click', function () {
                if (bearbeiten) {

                    bearbeiten = false;
                    grid.setStatic(true);
                    stiftStand();
                    neuFuellen();

                    layoutSpeichern().then(function (ok) {
                        if (ok) { offenSetzen(false); }
                    });
                    return;
                }
                bearbeiten = true;
                offenSetzen(false);
                grid.setStatic(false);
                stiftStand();
                neuFuellen();
            });
        }

        var konfigModal = document.getElementById('fm-dashboard-konfig-modal');
        if (darfUmschalten && konfigModal) {
            var kfStufe  = wurzel.querySelector('[data-db="kf-stufe"]');
            var kfZoom   = wurzel.querySelector('[data-db="kf-zoom"]');
            var kfName   = wurzel.querySelector('[data-db="konfig-name"]');
            var kfFehler = wurzel.querySelector('[data-db="konfig-fehler"]');
            var kfItem   = null;

            var fuelleKf = function (sel, eintraege, wert) {
                sel.innerHTML = '';
                eintraege.forEach(function (e) {
                    var o = document.createElement('option');
                    o.value = e.wert;
                    o.textContent = e.text;
                    if (e.wert === wert) { o.selected = true; }
                    sel.appendChild(o);
                });
            };

            var kfZoomFuellen = function (wunsch) {
                var liste = zoomsFuer(kfStufe.value);
                var wert = (wunsch === undefined) ? kfZoom.value : wunsch;
                if (wert !== '' && liste.indexOf(wert) === -1) { wert = ''; }
                fuelleKf(kfZoom, [{ wert: '', text: T['zoom_alles'] || '' }].concat(
                    liste.map(function (k) { return { wert: k, text: T['zoom_' + k] || k }; })
                ), wert);
            };
            kfStufe.addEventListener('change', function () { kfZoomFuellen(); });

            gridEl.addEventListener('click', function (ev) {
                var knopf = ev.target.closest ? ev.target.closest('[data-db="kachel-konfig"]') : null;
                if (!knopf) { return; }
                var item = knopf.closest('.grid-stack-item');
                if (!item) { return; }
                kfItem = item;
                window.FMPopup.meldung(kfFehler, '');
                if (kfName) {

                    var t2 = item.querySelector('.fm-dashboard-kachel-name');
                    kfName.textContent = t2 ? t2.textContent : '';
                }
                var kfArt = wurzel.querySelector('[data-db="kf-art"]');
                if (kfArt) { kfArt.textContent = T['art_' + (item.getAttribute('data-art') || '')] || ''; }
                fuelleKf(kfStufe, [
                    { wert: 'fein', text: T['stufe_fein'] || '' },
                    { wert: 'grob', text: T['stufe_grob'] || '' }
                ], item.getAttribute('data-stufe') || 'fein');
                kfZoomFuellen(item.getAttribute('data-zoom') || '');
                konfigModal.hidden = false;
            });

            konfigModal.addEventListener('click', function (ev) {
                if (ev.target === konfigModal) { konfigModal.hidden = true; }
            });
            Array.prototype.forEach.call(konfigModal.querySelectorAll('[data-modal-schliessen]'), function (k) {
                k.addEventListener('click', function () { konfigModal.hidden = true; });
            });

            wurzel.querySelector('[data-db="konfig-speichern"]').addEventListener('click', function () {
                if (!kfItem) { return; }
                kfItem.setAttribute('data-stufe', kfStufe.value);
                kfItem.setAttribute('data-zoom', kfZoom.value);
                konfigModal.hidden = true;
                kfItem = null;

                layoutSpeichern();
            });
        }

        var hinzu = hinzuKnopf;
        var modal = document.getElementById('fm-dashboard-kachel-modal');

        if (hinzu && !darfUmschalten) { hinzu.hidden = true; }
        if (darfUmschalten && hinzu && modal) {
            var fGeraet = wurzel.querySelector('[data-db="k-geraet"]');
            var fArt    = wurzel.querySelector('[data-db="k-art"]');
            var fQuelle = wurzel.querySelector('[data-db="k-quelle"]');
            var fStufe  = wurzel.querySelector('[data-db="k-stufe"]');
            var fZoom   = wurzel.querySelector('[data-db="k-zoom"]');
            var fFehler = wurzel.querySelector('[data-db="kachel-fehler"]');
            var fAktuell = wurzel.querySelector('[data-db="k-aktuell"]');
            var quellen = null;
            var aktuellNr = 0;

            var aktuellLaden = function () {
                if (!fAktuell) { return; }
                var nr = ++aktuellNr;
                fAktuell.hidden = true;
                if (fArt.value === 'zustand' || fQuelle.value === '' || fGeraet.value === '') { return; }
                post(wurzel, 'vorschau', {
                    msno: zahl(fGeraet.value, 0), art: fArt.value, ziel: fQuelle.value, stufe: fStufe.value || 'fein'
                }).then(function (a) {
                    if (nr !== aktuellNr) { return; }
                    var text = (a && a.ok) ? aktuellText(a.data.kachel, T) : '';
                    fAktuell.textContent = text;
                    fAktuell.hidden = text === '';
                });
            };

            var modalFehler = function (text) {
                window.FMPopup.meldung(fFehler, text);
            };
            var fuelle = function (sel, eintraege) {
                sel.innerHTML = '';
                eintraege.forEach(function (e) {
                    var o = document.createElement('option');
                    o.value = e.wert;
                    o.textContent = e.text;
                    sel.appendChild(o);
                });
            };
            var quelleFuellen = function () {
                if (!quellen) { return; }
                var g = quellen.geraete.filter(function (x) { return String(x.msno) === fGeraet.value; })[0];
                var art = fArt.value;
                if (!g) { fuelle(fQuelle, []); return; }
                if (art === 'zustand') { fuelle(fQuelle, [{ wert: '', text: g.name }]); return; }
                fuelle(fQuelle, (g[art] || []).map(function (q) { return { wert: q.ziel, text: q.label }; }));
            };

            hinzu.addEventListener('click', function () {

                var msno = wurzel.getAttribute('data-msno');
                var daten = (msno === null || msno === '') ? {} : { msno: zahl(msno, 0) };
                post(wurzel, 'quellen', daten).then(function (a) {
                    if (!a || !a.ok) {
                        meldung(wurzel, fehlertext(T, a), false);
                        return;
                    }
                    quellen = a.data;
                    modalFehler('');
                    fuelle(fGeraet, quellen.geraete.map(function (g) {
                        return { wert: String(g.msno), text: g.name };
                    }));
                    fuelle(fStufe, [
                        { wert: 'fein', text: T['stufe_fein'] || '' },
                        { wert: 'grob', text: T['stufe_grob'] || '' }
                    ]);
                    artFuellen();
                    zoomFuellen();
                    quelleFuellen();
                    feldStand();
                    aktuellLaden();
                    modal.hidden = false;
                });
            });

            function artFuellen() {
                var vorher = fArt.value;
                var arten = artenFuer(fGeraet.value);
                Array.prototype.forEach.call(modal.querySelectorAll('[data-pop-segment="fm-db-art"]'), function (b) {
                    b.disabled = arten.indexOf(b.getAttribute('data-wert')) === -1;
                });
                var wert = arten.indexOf(vorher) !== -1 ? vorher : arten[0];
                fArt.value = wert;
                if (window.FMPopup) { window.FMPopup.segmentSetzen(modal, 'fm-db-art', wert); }
            }
            function zoomFuellen() {
                var vorher = fZoom.value;
                var liste = zoomsFuer(fStufe.value);
                fuelle(fZoom, [{ wert: '', text: T['zoom_alles'] || '' }].concat(
                    liste.map(function (k) { return { wert: k, text: T['zoom_' + k] || k }; })
                ));
                if (vorher === '' || liste.indexOf(vorher) !== -1) { fZoom.value = vorher; }
            }

            function feldStand() {
                var zustand = fArt.value === 'zustand';
                fStufe.disabled = zustand;
                fZoom.disabled = zustand;
            }

            fGeraet.addEventListener('change', function () {
                artFuellen();
                quelleFuellen();
                feldStand();
                aktuellLaden();
            });
            fArt.addEventListener('change', function () {
                quelleFuellen();
                feldStand();
                aktuellLaden();
            });
            fQuelle.addEventListener('change', aktuellLaden);
            fStufe.addEventListener('change', zoomFuellen);

            wurzel.querySelector('[data-db="kachel-speichern"]').addEventListener('click', function () {
                var art = fArt.value;
                if (art !== 'zustand' && fQuelle.value === '') {

                    modalFehler(T['fehler_kachel'] || '');
                    return;
                }

                var groesse = V[art] || V.wert || [4, 3];
                var el = kachelElement({
                    id: 'neu-' + Date.now(),
                    art: art,
                    msno: zahl(fGeraet.value, 0),
                    ziel: art === 'zustand' ? '' : fQuelle.value,
                    stufe: fStufe.value,
                    zoom: fZoom.value === '' ? null : fZoom.value,
                    w: groesse[0], h: groesse[1]
                });

                grid.batchUpdate();
                gridEl.appendChild(el);
                grid.makeWidget(el, { w: groesse[0], h: groesse[1] });
                grid.batchUpdate(false);

                hinweisKachel(el.querySelector('.grid-stack-item-content'), T['kachel_neu']);
                offenSetzen(true);
                modal.hidden = true;

                meldung(wurzel, '', true);
            });

            modal.addEventListener('click', function (ev) {
                if (ev.target === modal) { modal.hidden = true; }
            });
            Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (k) {
                k.addEventListener('click', function () { modal.hidden = true; });
            });
        }

        if (darfUmschalten) {
            gridEl.addEventListener('click', function (ev) {

                if (!bearbeiten) { return; }
                var knopf = ev.target.closest ? ev.target.closest('[data-db="kachel-weg"]') : null;
                if (!knopf) { return; }
                var item = knopf.closest('.grid-stack-item');
                if (item) {

                    chartsEntsorgen(item);
                    grid.removeWidget(item);
                    offenSetzen(true);
                }
            });
        }

        var freigabeKnopf = document.querySelector('[data-freigabe-oeffnen]');
        if (freigabeKnopf && global.FMFreigabe) {
            freigabeKnopf.addEventListener('click', function () {
                global.FMFreigabe.oeffnen({
                    site: wurzel.getAttribute('data-site'),
                    msno: 0,
                    art: freigabeKnopf.getAttribute('data-art'),
                    zielA: freigabeKnopf.getAttribute('data-ziel-a'),
                    zielB: '',
                    knopf: freigabeKnopf
                });
            });
        }
    }

    global.FMDashboard = { init: init };

    if (global.__FM_DASHBOARD_TEST__) {
        global.FMDashboardIntern = {
            sammeln: sammeln, kachelElement: kachelElement, domIdVon: domIdVon,
            letzterWert: letzterWert, wertText: wertText, hatPunkte: hatPunkte, aktuellText: aktuellText,
            kachelFuellen: kachelFuellen, artenFuer: artenFuer, zoomsFuer: zoomsFuer
        };
    }

    document.addEventListener('DOMContentLoaded', function () {
        init(document.getElementById('fm-dashboard'));
    });
}(window));
