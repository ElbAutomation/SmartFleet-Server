// Vollansicht eines Dashboards: Gridstack verkabeln, Kacheln fuellen, jede
// Minute nachladen.
//
// KEIN Seitenreload und kein <main>-Austausch: fm.js tauscht bei seinem
// Auto-Reload das ganze <main> aus, das wuerde Gridstack und jede
// echarts-Instanz zerstoeren. Diese Seite setzt deshalb data-auto-reload
// nicht (ui/dashboard.php ruft head() mit autoReload=false) und haelt hier
// ihren eigenen Takt.
(function (global) {
    'use strict';

    // 1 Minute (Nutzerwunsch 2026-09-25). Der Agent meldet sich im
    // Minutentakt, seine Kennzahlen sammelt er alle fuenf - die Anzeige
    // laeuft also oefter, als sich Messwerte aendern koennen. Was sich
    // dazwischen bewegt, ist der Zustand: erreichbar, zuletzt gesehen,
    // eine frische Meldung.
    var TAKT_MS   = 60000;
    var SCHMAL_PX = 768;     // bis hierher ist das Raster fest, siehe init()

    // Wieviele Fehlschlaege in Folge, bevor der Takt das sagt. Ein einzelner
    // Aussetzer soll kein rotes Band malen - eine Daueranzeige auf einem
    // Monitor darf aber nicht tagelang Werte von vorhin zeigen, ohne es zu
    // sagen (lieber sichtbar falsch als unsichtbar weg).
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

    // Das Kreuz als gezeichnetes SVG, aus dem <template id="fm-icon-x">, das
    // Layout::head() auf jeder Seite ausgibt - nie ein Schriftzeichen.
    function schliessenSymbol() {
        var tpl = document.getElementById('fm-icon-x');
        return tpl ? tpl.innerHTML : '&times;';
    }

    // Die Meldung traegt ihr eigenes Schliessen-Kreuz (Nutzerwunsch
    // 2026-09-24: jede Meldung ist wegklickbar). Nicht das von fm.js:
    // initDismissableBanners() laeuft einmal beim Laden der Seite, die
    // Meldung entsteht aber erst spaeter - und sein Kreuz ENTFERNT das
    // Element, waehrend dieses hier wiederverwendet wird (die naechste
    // Meldung schreibt in dasselbe <div>). Es versteckt deshalb nur.
    //
    // Der Text steht in einem eigenen <span>: textContent auf der Meldung
    // selbst wuerde den Knopf bei jeder neuen Meldung mit wegwerfen.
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
        // Das Symbol kommt aus dem <template>, das Layout::head() auf jeder
        // Seite ausgibt - ein gezeichnetes SVG, nie ein Schriftzeichen.
        zu.innerHTML = schliessenSymbol();
        // Die Beschriftung aus data-texte holen statt sie durch sieben
        // Aufrufstellen zu reichen. Eine Meldung erscheint selten, das
        // Parsen faellt nicht ins Gewicht.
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

    // Kreuz zum Entfernen einer Kachel. Das Symbol kommt aus dem <template>
    // der Seite (Layout::iconTrash(), SVG) - Symbolknoepfe sind in diesem
    // Projekt nie ein Schriftzeichen.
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

    // Zahnrad je Kachel: oeffnet "Kachel einstellen" (Ansicht, Zoomausschnitt).
    // Steht LINKS vom Kreuz, damit das Entfernen dort bleibt, wo es der
    // Partner schon kennt - und damit ein Fehlgriff nicht loescht.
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

    // Welche Arten es fuer ein Geraet gibt. Der LoxBerry (msno 0) fuehrt
    // KEINE Bausteinwerte - fuer ihn gibt es den Reiter "Systemwerte" gar
    // nicht, und die Quellenliste der Art 'wert' bliebe dort immer leer. Eine
    // Auswahl, hinter der nie etwas steht, gehoert nicht in die Liste.
    function artenFuer(msnoWert) {
        return String(msnoWert) === '0'
            ? ['system', 'gauge', 'zustand']
            : ['wert', 'system', 'gauge', 'zustand'];
    }

    // Zoomausschnitte, die zur Ansicht passen. Die feine Stufe reicht so weit,
    // wie der Standort 5-Minuten-Werte aufbewahrt (FM\Spanne), und der Zoom
    // kann dort nur VERKUERZEN - ein laengerer Ausschnitt wuerde serverseitig
    // gekappt und saehe aus wie ein Knopf ohne Wirkung.
    var ZOOM_SEK = { stunden_6: 21600, stunden_24: 86400, tage_2: 172800, tage_7: 604800, tage_30: 2592000 };
    function zoomsFuer(stufe, feinSek) {
        return Object.keys(ZOOM_SEK).filter(function (k) {
            return stufe === 'grob' || ZOOM_SEK[k] <= (feinSek || 86400);
        });
    }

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

    // Der zuletzt gemessene Punkt einer Kachel - Spec Abschnitt 2 verlangt
    // fuer die Chart-Kachel "Titel, aktueller Wert, Achsen". Auf einem
    // Monitor soll der Partner die Zahl ABLESEN koennen und sie nicht aus der
    // Kurve schaetzen muessen; eine Gauge hilft dafuer nicht, deren Katalog
    // kennt nur CPU, Temperatur und Speicher.
    //
    // Genommen wird die PRIMAERE Reihe - eine system-Kachel fuehrt mehrere
    // (etwa eine sekundaere Vergleichslinie), und die Zahl im Kopf muss die
    // sein, um die es geht. Ohne primaere die erste mit Punkten.
    //
    // Das Reihenformat ist ueberall [Zeit in Millisekunden, Wert]; null heisst
    // "kein Wert" und fuehrt zu einer LEEREN Anzeige, nicht zu einer Null.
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

    // Zahl plus Einheit, in der Schreibweise der Oberflaeche - ein
    // GESCHUETZTES Leerzeichen dazwischen (U+00A0, Nutzervorgabe
    // 2026-09-25/27: ein gewoehnliches brach die Zeile zwischen Wert und
    // Einheit um). FMCharts.zahlLokal() ist dieselbe Funktion, die
    // auch die Achsen und der Tooltip benutzen - eine zweite Formatierung
    // sahe in derselben Kachel anders aus als im Diagramm darunter.
    function wertText(wert, einheit) {
        if (wert === null || wert === undefined) { return ''; }
        var zahlText = (global.FMCharts && global.FMCharts.zahlLokal)
            ? global.FMCharts.zahlLokal(wert) : String(wert);
        return zahlText + (einheit ? '\u00a0' + einheit : '');
    }

    // "Aktueller Wert" im Popup "Kachel hinzufuegen": d ist die Vorschau-
    // Kachel aus der Aktion 'vorschau', gelesen wie in kachelFuellen(). Leer
    // heisst: keine Zeile (Quelle nicht lieferbar, Zustand ohne Wert).
    function aktuellText(d, T) {
        if (!d || d.status !== 'ok' || d.art === 'zustand') { return ''; }
        var w = wertText(d.art === 'gauge' ? d.wert : letzterWert(d.reihen), d.einheit);
        return String(T.aktueller_wert || '%s').replace('%s', w === '' ? (T.keine_daten || '') : w);
    }

    // Die dom-Id des Diagramms EINER Kachel. Eine Stelle: sie wird beim
    // Zeichnen gebraucht und beim Entsorgen, und beide muessen dieselbe
    // Zeichenkette bilden.
    function domIdVon(kachelId) {
        return 'fm-db-' + String(kachelId === undefined || kachelId === null ? '' : kachelId)
            .replace(/[^A-Za-z0-9_-]/g, '');
    }

    // Die Instanzen der Kacheln unter $el entsorgen, BEVOR deren Knoten
    // verschwinden. echarts kennt den Abgang eines Knotens nicht; ohne das
    // blieben die Instanzen in FMCharts stehen und der globale
    // resize-Listener liefe fuer immer auf abgehaengten Elementen.
    function chartsEntsorgen(el) {
        if (!global.FMCharts || !global.FMCharts.entsorge || !el) { return; }
        var items = el.classList && el.classList.contains('grid-stack-item')
            ? [el] : Array.prototype.slice.call(el.querySelectorAll('.grid-stack-item'));
        items.forEach(function (item) {
            global.FMCharts.entsorge(domIdVon(item.getAttribute('data-kachel-id')));
        });
    }

    // Grenzen einer Gauge - dieselbe Quelle wie auf der Geraeteseite
    // (FM\Metrics::GERAETE_GRENZEN, ueber data-grenzen). Die Schluessel des
    // Gauge-Katalogs sind 'cpu', 'temp' und 'speicher_pct'/'ram_pct'.
    function gaugeGrenzen(G, ziel) {
        if (ziel === 'cpu') { return G.cpu || {}; }
        if (ziel === 'temp') { return G.temp || {}; }
        return G.speicher || {};
    }

    function oderVorgabe(wert, vorgabe) {
        return (wert === undefined || wert === null) ? vorgabe : wert;
    }

    // Eine Kachel fuellen. Die Antwortform ist fuer alle vier Arten gleich
    // (siehe FM\DashboardDaten): id, art, status, label, geraet.
    function kachelFuellen(item, d, T, bearbeiten, G) {
        var inhalt = item.querySelector('.grid-stack-item-content');
        if (!inhalt) { return; }
        inhalt.innerHTML = '';

        // Nur die Zustandskachel bekommt die Klasse, und nur sie darf sie
        // haben: An ihr haengt in fm.css ein container-type, das den Inhalt
        // der Box mit der Kachelgroesse skalieren laesst. Auf einer
        // Diagrammkachel waere die Groesseneinschliessung ueberfluessig und
        // nur ein Risiko fuer echarts' eigene Messung. Bei jedem Fuellen neu
        // gesetzt, weil eine Kachel ihre Art ueber das Popup wechseln kann.
        inhalt.classList.toggle('fm-dashboard-zustand', !!(d && d.art === 'zustand'));

        if (!d || d.status !== 'ok') {
            hinweisKachel(inhalt, T['quelle_fehlt']);
        } else if (d.art === 'zustand') {
            // html kommt aus FM\Ui\Geraetebox::statusbox() - serverseitig
            // gebaut und dort bereits maskiert.
            inhalt.innerHTML = d.html || '';
        } else {
            var titel = document.createElement('div');
            titel.className = 'fm-dashboard-kachel-titel';
            var name = document.createElement('span');
            name.className = 'fm-dashboard-kachel-name';
            // textContent, nie innerHTML: Geraete- und Wertnamen kommen aus
            // der Anlage des Kunden.
            name.textContent = (d.geraet ? d.geraet + ' · ' : '') + (d.label || '');
            titel.appendChild(name);
            // Aktueller Wert rechts im Kopf, wie auf der Chart-Karte im
            // Reiter "Charts" (charts-view.js: .fm-verlauf-wert). Eine Gauge
            // zeigt ihre Zahl im Zeiger selbst, dort waere sie doppelt.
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
            // Nur wo Ansicht und Zoom ueberhaupt etwas bewirken: eine Gauge
            // zeigt einen Augenblickswert, eine Zustandsbox gar keine Reihe -
            // ein Zahnrad dort verspraeche eine Wirkung, die es nicht gibt.
            if (d && (d.art === 'wert' || d.art === 'system')) {
                inhalt.appendChild(konfigKnopf(T));
            }
            inhalt.appendChild(wegKnopf(T));
        }
        if (!d || d.status !== 'ok' || d.art === 'zustand') {
            return;
        }

        // Ein Diagramm ohne Messwerte und eine Gauge ohne Messung zeigen
        // "Keine Daten", NICHT eine Null - miniserver.php laesst eine Gauge
        // ohne Wert aus demselben Grund ganz weg.
        var leer = (d.art === 'gauge') ? (d.wert === null || d.wert === undefined) : !hatPunkte(d.reihen);
        if (leer) {
            hinweisKachel(inhalt, T['keine_daten']);
            return;
        }

        var domId = domIdVon(d.id);
        var ziel = document.createElement('div');
        ziel.className = 'fm-dashboard-kachel-chart';
        ziel.id = domId;
        // Vor den Wegknopf, damit der oben rechts frei bleibt.
        inhalt.insertBefore(ziel, inhalt.querySelector('[data-db="kachel-weg"]'));

        if (!global.FMCharts) {
            return;
        }
        if (d.art === 'gauge') {
            // Die CPU-Grenzen haengen vom Miniserver-Typ ab und kommen dann mit
            // der Kachel (d.grenzen); sonst die gemeinsamen aus data-grenzen.
            var g = (d.ziel === 'cpu' && d.grenzen) ? d.grenzen : gaugeGrenzen(G || {}, d.ziel);
            // Temperatur bekommt die Ring-Gauge mit eigener Skala, nicht die
            // Prozentskala 0-100 - genau wie auf der Geraeteseite (fm.js,
            // typ 'temperatur'/'ring'). Dieselbe Kennzahl darf hier nicht
            // anders aussehen als dort.
            if ((d.einheit || '') === '°C') {
                // Letztes Argument: kompakt. NUR hier - auf einer Kachel
                // bestimmt der Partner die Groesse, auf der Geraeteseite
                // das Raster. Dort sind die Zahlen handverlesen und sollen
                // so bleiben.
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
        // Letztes Argument: ohne den Schieberegler unten (Nutzerwunsch
        // 2026-09-24). Er kostet 36 Pixel Hoehe, auf einer kleinen Kachel
        // ein Viertel des Diagramms.
        global.FMCharts.verlaufGross(domId, d.reihen || [], d.einheit || '', spanne, d.chart_typ || 'linie', true);
    }

    function alleFuellen(wurzel, liste, T, bearbeiten, G) {
        (liste || []).forEach(function (d) {
            var id = String(d.id || '').replace(/"/g, '');
            var item = id === '' ? null : wurzel.querySelector('[data-kachel-id="' + id + '"]');
            if (item) { kachelFuellen(item, d, T, bearbeiten, G); }
        });
    }

    // Das Geruest EINER Kachel, genau wie ui/dashboard.php es rendert - eine
    // Stelle fuer "hinzufuegen" und fuer den Neuaufbau nach dem Speichern.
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

    // Die Kachelliste im Zustand, in dem Gridstack sie gerade haelt.
    //
    // Lage und Groesse kommen aus el.gridstackNode und NICHT aus den
    // gs-*-Attributen: die Attribute sind der Startwert beim Laden, den
    // laufenden Stand fuehrt Gridstack im Knoten.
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
        // Vorgabegroesse je Art, vom Server aus FM\Dashboard::VORGABE_GROESSE
        // mitgegeben. Frueher standen die Zahlen hier ein zweites Mal - faellt
        // eine davon unter MIN_GROESSE, lehnt der Server jede frisch
        // hinzugefuegte Kachel ab, und weil die Kachel im Raster
        // stehenbleibt, scheitert danach JEDES Speichern.
        var V = jsonAttr(wurzel, 'data-vorgaben');
        // Laenge und Name der feinen Ansicht je Kachelart: Systemwerte und
        // Geraetewerte haben am Standort getrennte Aufbewahrungen.
        var spannen = jsonAttr(wurzel, 'data-spannen');
        function spanneVon(art) { return (art === 'wert' ? spannen.wert : spannen.system) || { sek: 86400, text: '' }; }
        function stufen(art) {
            return [{ wert: 'fein', text: spanneVon(art).text }, { wert: 'grob', text: T['stufe_grob'] || '' }];
        }
        var spalten = zahl(wurzel.getAttribute('data-spalten'), 12);
        var dashId = wurzel.getAttribute('data-id');
        var darfAendern = wurzel.getAttribute('data-edit') === '1';
        // Die oeffentliche Freigabe-Seite (share.php) liegt in der
        // Serverwurzel und hat keine Sitzung - dashboard-api.php ist von dort
        // weder erreichbar noch erlaubt. Sie haelt ihren Takt deshalb als
        // Seitenneuladen, genau wie die geteilte Chart-Seite
        // (FMCharts.autoRefreshEinrichten).
        var share = wurzel.getAttribute('data-share') === '1';

        // Bis einschliesslich SCHMAL_PX ist das Raster FEST und einspaltig.
        // Gridstack schreibt beim Spaltenwechsel die Koordinaten aller
        // Kacheln um; ein Speichern aus der Ein-Spalten-Ansicht wuerde jede
        // Kachel auf x=0,w=1 festschreiben und das Layout zerstoeren, fuer
        // das das Dashboard gebaut wurde. Ansehen geht trotzdem auf jedem
        // Geraet.
        //
        // GROESSER, nicht groesser-gleich: Gridstack schaltet bei
        // s <= breakpoints[0].w auf eine Spalte (checkDynamicColumn im
        // Bundle). Bei exakt SCHMAL_PX waere das Raster sonst beweglich, der
        // Hinweis unsichtbar - und Speichern trotzdem gesperrt.
        var breitGenug = global.innerWidth > SCHMAL_PX;
        // Ein Dashboard oeffnet IMMER im Lesemodus (Nutzerwunsch) - auch fuer
        // einen Administrator an einem breiten Bildschirm. Der Stift in der
        // Werkzeugleiste schaltet um; darfUmschalten sagt nur, OB es diesen
        // Schalter gibt. Vorher war 'bearbeiten' eine Konstante aus Rolle
        // und Breite, und jedes Oeffnen war damit schon ein Bearbeiten.
        var darfUmschalten = darfAendern && breitGenug;
        var bearbeiten = false;

        // Roter Hinweis mittig im Kopf, solange im Bearbeitungsmodus etwas
        // veraendert und noch nicht gespeichert ist (Nutzerwunsch
        // 2026-09-25). Er ersetzt die weggefallene Erfolgsmeldung: Eine
        // Meldung NACH dem Speichern half niemandem, eine Warnung DAVOR
        // schon - das Speichern passiert erst beim Verlassen des Modus, und
        // wer den Tab vorher schliesst, verliert seine Anordnung.
        //
        // Ueber das Dokument gesucht: Der Hinweis steht im Kopf der Seite,
        // also ausserhalb der Karte.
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
        // "Noch keine Kacheln" schreibt der Server; nach dem Hinzufuegen
        // (oder Entfernen der letzten) folgt er dem Raster.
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
            // Start immer statisch - der Stift schaltet ueber
            // grid.setStatic() um.
            staticGrid: true,
            // Gridstack 12 kennt kein disableOneColumnMode mehr - die
            // Spaltenumschaltung haengt an columnOpts. Ohne diesen Block
            // bliebe das Raster auch auf dem Handy zwoelfspaltig.
            //
            // columnMax MUSS mitkommen: ohne es normalisiert das Bundle auf
            // 12. Waere SPALTEN je groesser, liefe das Raster still auf 12 -
            // und weil der Speichern-Knopf getColumn() gegen spalten prueft,
            // waere Speichern auf einem grossen Monitor dauerhaft gesperrt.
            columnOpts: {
                breakpointForWindow: true,
                columnMax: spalten,
                breakpoints: [{ w: SCHMAL_PX, c: 1 }]
            }
        }, gridEl);

        // Der zuletzt gelieferte Kachelstand. Der Stift baut daraus neu
        // auf, wenn Zahnrad und Kreuz erscheinen oder verschwinden sollen -
        // dafuer den Server zu fragen waere eine Abfrage fuer eine reine
        // Anzeigefrage.
        var letzteKacheln = [];
        // Die drei Knoepfe stehen seit 2026-09-24 in der Kopfzeile der
        // Seite, also AUSSERHALB der Karte - wurzel.querySelector() findet
        // sie dort nicht (Nutzerbefund: "die Button oben rechts
        // funktionieren nicht mehr"). Es gibt je genau einen pro Seite.
        var hinzuKnopf = document.querySelector('[data-db="hinzufuegen"]');
        function neuFuellen() { alleFuellen(wurzel, letzteKacheln, T, bearbeiten, G); }

        var roh = document.getElementById('fm-dashboard-daten');
        if (roh) {
            try {
                letzteKacheln = JSON.parse(roh.textContent || '[]');
                alleFuellen(wurzel, letzteKacheln, T, bearbeiten, G);
            } catch (e) { /* ohne Startdaten fuellt der erste Takt nach */ }
        }

        // Aufeinanderfolgende Fehlschlaege des Takts. Erst ab TAKT_STUMM
        // sagt die Seite es - ein einzelner Aussetzer ist kein Anlass fuer
        // ein rotes Band, eine abgelaufene Sitzung dagegen schon: sonst
        // zeigte ein Monitor tagelang Werte von vorhin, ohne jeden Hinweis.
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
        // Zaehler bis zur naechsten Aktualisierung (Nutzerwunsch
        // 2026-09-24), unter der Karte rechts. Er gilt fuer BEIDE
        // Betriebsarten: die Vollansicht laedt die Kacheln nach, die
        // Freigabe-Seite laedt sich neu - der Takt ist derselbe, also auch
        // die Anzeige.
        // Ueber das Dokument, nicht ueber die Wurzel: Der Zaehler steht
        // AUSSERHALB der Karte (Nutzerwunsch), wurzel.querySelector() findet
        // ihn deshalb nie. Es gibt genau einen je Seite.
        var taktEl = document.querySelector('[data-db="takt"]');
        var taktZiel = 0;
        function taktNeu() { taktZiel = (new Date()).getTime() + TAKT_MS; }
        function taktZeichnen() {
            if (!taktEl) { return; }
            var rest = Math.max(0, taktZiel - (new Date()).getTime());
            // Aufgerundet: Bei 0,4 Sekunden Rest stuende sonst "0:00" da,
            // waehrend noch gewartet wird.
            var s = Math.ceil(rest / 1000);
            var mmss = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
            taktEl.textContent = (T['takt'] || '%s').replace('%s', mmss);
        }
        taktNeu();
        taktZeichnen();
        global.setInterval(taktZeichnen, 1000);

        // Im Hintergrund-Tab nicht laden (Serveroptimierung M13); der
        // verpasste Takt kommt beim Zurueckkehren sofort.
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
            // setTimeout, nicht setInterval: nach dem Neuladen zaehlt die
            // frische Seite von vorn. Ein Intervall wuerde sich mit jedem
            // Ladevorgang aufaddieren.
            global.setTimeout(function () {
                if (global.document.hidden) { taktVerpasst = true; return; }
                global.location.reload();
            }, TAKT_MS);
        } else {
            global.setInterval(function () {
                if (global.document.hidden) { taktVerpasst = true; return; }
                // Der Zaehler springt beim AUSLOESEN zurueck, nicht erst bei
                // der Antwort: Sonst stuende er waehrend eines langsamen
                // Nachladens auf 0:00 und saehe aus, als haenge die Seite.
                taktNeu();
                nachladen();
            }, TAKT_MS);
        }

        // Gridstack aendert die Pixelgroesse einer Kachel, ohne dass das
        // Fenster sich aendert - echarts hoert nur auf resize des FENSTERS
        // und liesse das Diagramm sonst in der alten Groesse stehen.
        if (darfUmschalten) {
            // 'change' feuert bei JEDER Aenderung an Lage oder Groesse -
            // Ziehen, Groesse aendern, und auch beim Verschieben anderer
            // Kacheln, die ausweichen muessen. Genau das ist "es hat sich
            // etwas geaendert".
            grid.on('change', function () {
                if (bearbeiten) { offenSetzen(true); }
            });
            grid.on('resizestop', function () {
                if (global.FMCharts && global.FMCharts.resizeAlle) { global.FMCharts.resizeAlle(); }
            });
        }

        // Nach dem Speichern das Raster aus der Serverantwort neu aufbauen:
        // frisch hinzugefuegte Kacheln tragen bis dahin nur eine vorlaeufige
        // id, ihre echte vergibt erst kachelnSpeichern(). Ohne diesen
        // Schritt bekaeme so eine Kachel nie Werte.
        function neuAufbauen() {
            return post(wurzel, 'lesen', { id: dashId }).then(function (a) {
                if (!a || !a.ok) { return; }
                // Erst entsorgen, dann entfernen: removeAll() nimmt die
                // Knoten mit, die echarts-Instanzen blieben sonst stehen.
                chartsEntsorgen(gridEl);
                // Der Neuaufbau MUSS in einer Stapelbuchung stehen. Gemessen
                // im Browser: Nach removeAll() schreibt Gridstack 12.4.0 die
                // Geometrie einzeln angehaengter Kacheln nicht mehr aus - die
                // Kachel behaelt zwar gs-w/gs-h und ihren Knoten, faellt aber
                // auf die Vorgabe der Vendor-Regel zurueck (eine Spalte, eine
                // Zeile). Aus 5x4 wurde sichtbar 1x1, das Diagramm darin
                // schrumpfte mit, und beim naechsten Umschalten wieder.
                // batchUpdate(false) loest den Durchgang aus, der die echten
                // Groessen schreibt - dasselbe, was grid.load() intern tut
                // (beide Wege gegeneinander gemessen: 563x320 statt 113x80).
                //
                // removeAll() steht VOR der Klammer, und das ist kein
                // Schoenheitsfehler: Innerhalb der Stapelbuchung raeumt es
                // die alten Knoten nicht aus dem DOM, und das Raster
                // verdoppelte bei jedem Umschalten seine Kachelzahl (2, 4,
                // 8 - im Browser gesehen, nachdem die Groesse stimmte).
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

        // Eine Fassung des Speicherns, zwei Ausloeser: der Knopf "Layout
        // speichern" und das Popup "Kachel einstellen". Zwei Kopien liefen
        // auseinander, sobald eine davon eine Sperre bekommt - und die
        // Schmal-Sperre unten ist genau so eine.
        function layoutSpeichern() {
            // Zweite Sperre neben staticGrid: das Fenster kann nach dem
            // Laden schmal geworden sein, und dann haelt Gridstack
            // laengst eine Ein-Spalten-Fassung der Koordinaten.
            if (grid.getColumn() !== spalten) {
                meldung(wurzel, T['layout_schmal'], false);
                return Promise.resolve(false);
            }
            return post(wurzel, 'kacheln_speichern', { id: dashId, kacheln: sammeln(wurzel) }).then(function (a) {
                if (a && a.ok) {
                    // KEINE Erfolgsmeldung (Nutzerwunsch 2026-09-25): Das
                    // Speichern passiert beim Verlassen des Bearbeitungs-
                    // modus von selbst, und ein Band, das danach ueber dem
                    // Raster steht, schiebt die Kacheln jedes Mal nach
                    // unten. Ein Fehlschlag meldet sich weiterhin.
                    // Eine noch stehende aeltere Meldung geht weg.
                    meldung(wurzel, '', true);
                    return neuAufbauen().then(function () { return true; });
                }
                meldung(wurzel, fehlertext(T, a), false);
                return false;
            });
        }

        // Der Stift schaltet zwischen Lesen und Bearbeiten um. Beim Ausschalten
        // wird AUTOMATISCH gespeichert (Nutzerwunsch) - einen eigenen
        // Speichern-Knopf gibt es nicht mehr.
        //
        // letzteKacheln haelt den zuletzt gelieferten Datenstand: Zahnrad und
        // Kreuz entstehen in kachelFuellen(), also muss nach dem Umschalten
        // neu gefuellt werden. Ein Neuladen vom Server dafuer waere eine
        // Abfrage fuer eine reine Anzeigefrage.
        var stift = document.querySelector('[data-db="bearbeiten-umschalten"]');
        if (stift && !darfUmschalten) { stift.hidden = true; }
        if (stift && darfUmschalten) {
            var stiftStand = function () {
                // Die Klasse am Wurzelelement traegt den gestrichelten Rahmen
                // und den Eckgriff jeder Kachel (fm.css). Seit der Mauszeiger
                // sich nirgends mehr aendert, ist das die einzige
                // Ankuendigung, dass eine Kachel formbar ist - deshalb am
                // ganzen Raster sichtbar und nicht erst beim Ueberfahren.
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
                    // Ausschalten: erst sperren, dann speichern. Umgekehrt
                    // koennte waehrend des Speicherns noch gezogen werden,
                    // und die Antwort baute ein Raster auf, das der Partner
                    // inzwischen wieder veraendert hat.
                    bearbeiten = false;
                    grid.setStatic(true);
                    stiftStand();
                    neuFuellen();
                    // Erst nach der Antwort wegnehmen: Scheitert das
                    // Speichern, ist weiterhin etwas offen, und genau das
                    // soll der Hinweis sagen.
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

        // "Kachel einstellen": Ansicht und Zoomausschnitt einer bestehenden
        // Kachel. Geschrieben wird in die data-Attribute der Kachel, gespeichert
        // ueber denselben Weg wie das Layout - kacheln_speichern schickt die
        // vollstaendige Liste, stufe und zoom sind darin schon enthalten. Es
        // braucht also weder eine eigene Aktion noch einen eigenen Endpunkt.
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

            // Die Zoomliste folgt der Ansicht, genau wie im Hinzufuegen-
            // Popup: Auf der feinen Stufe gibt es nur, was der Standort
            // aufbewahrt, ein laengerer Ausschnitt wuerde darauf gekappt.
            var kfZoomFuellen = function (wunsch) {
                var liste = zoomsFuer(kfStufe.value, spanneVon(kfItem ? kfItem.getAttribute('data-art') : '').sek);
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
                    // textContent: der Kacheltitel traegt Geraete- und
                    // Ausgangsnamen aus der Anlage des Kunden.
                    var t2 = item.querySelector('.fm-dashboard-kachel-name');
                    kfName.textContent = t2 ? t2.textContent : '';
                }
                var kfArt = wurzel.querySelector('[data-db="kf-art"]');
                if (kfArt) { kfArt.textContent = T['art_' + (item.getAttribute('data-art') || '')] || ''; }
                fuelleKf(kfStufe, stufen(item.getAttribute('data-art')), item.getAttribute('data-stufe') || 'fein');
                kfZoomFuellen(item.getAttribute('data-zoom') || '');
                konfigModal.hidden = false;
            });

            // Schliessen ueber Kreuz und Hintergrund - das fehlte hier ganz
            // (Nutzerbefund: "wenn ich das Zahnradsymbol klicke, kann ich das
            // Popup nicht mehr schliessen"). Das Hinzufuegen-Popup weiter
            // unten hatte es, dieses nie: zwei Popups, eine Verdrahtung
            // vergessen.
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
                // Sofort speichern statt auf "Layout speichern" zu warten: eine
                // geaenderte Ansicht, die man nicht sieht, sieht aus wie ein
                // Knopf ohne Wirkung. neuAufbauen() holt danach die Werte im
                // neuen Zeitfenster.
                layoutSpeichern();
            });
        }

        var hinzu = hinzuKnopf;
        var modal = document.getElementById('fm-dashboard-kachel-modal');
        // An BEARBEITEN gebunden, nicht nur an die Existenz von Knopf und
        // Popup - genau wie der Speichern-Knopf und das Entfernen-Kreuz.
        // Beides rendert ui/dashboard.php schon bei $darfAendern, also auch
        // auf einem schmalen Geraet: dort liess sich bis zur
        // Abschlusspruefung eine Kachel hinzufuegen, die "Layout speichern"
        // danach mit dem Schmal-Hinweis ablehnte. Die Kachel war weg, ohne
        // dass jemand gesagt haette warum.
        //
        // Und der Knopf verschwindet dabei, statt tot dazustehen: den Grund
        // sagt der Schmal-Hinweis darueber. Ein Knopf, der auf nichts
        // reagiert, laesst den Partner an der Seite zweifeln, nicht am
        // Geraet.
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

            // "Aktueller Wert" der gewaehlten Quelle. Jede Anfrage bekommt
            // eine Nummer; eine Antwort, die von einer spaeteren Wahl
            // ueberholt wurde, wird verworfen.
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
                    o.textContent = e.text;   // textContent, nie innerHTML: Namen kommen aus der Anlage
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
                // Ein Dashboard eines Geraets darf nur dessen Quellen
                // anbieten - dieselbe Einschraenkung, die
                // Dashboard::kachelGueltig() danach durchsetzt.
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
                    fStufe.value = 'fein';
                    artFuellen();
                    stufeFuellen();
                    quelleFuellen();
                    feldStand();
                    aktuellLaden();
                    modal.hidden = false;
                });
            });

            // Die Artenliste haengt am gewaehlten Geraet, die Zoomliste an
            // der Ansicht - beide werden bei jedem Wechsel neu gebaut. Die
            // bisherige Wahl bleibt stehen, wenn es sie noch gibt; sonst
            // gewinnt der erste Eintrag, statt einen Wert zu behalten, den
            // die Liste gar nicht mehr fuehrt.
            // Die Art ist ein Umschalter (Popup-Redesign): Stellungen, die das
            // Geraet nicht kennt, werden gesperrt; die bisherige Wahl bleibt,
            // wenn es sie noch gibt, sonst gewinnt die erste.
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
            /** Die Ansichten der gewaehlten Art; die bisherige Wahl bleibt. */
            function stufeFuellen() {
                var vorher = fStufe.value;
                fuelle(fStufe, stufen(fArt.value));
                fStufe.value = vorher === 'grob' ? 'grob' : 'fein';
                zoomFuellen();
            }

            function zoomFuellen() {
                var vorher = fZoom.value;
                var liste = zoomsFuer(fStufe.value, spanneVon(fArt.value).sek);
                fuelle(fZoom, [{ wert: '', text: T['zoom_alles'] || '' }].concat(
                    liste.map(function (k) { return { wert: k, text: T['zoom_' + k] || k }; })
                ));
                if (vorher === '' || liste.indexOf(vorher) !== -1) { fZoom.value = vorher; }
            }

            // Eine Zustandskachel zeigt keine Reihe - Ansicht und
            // Zoomausschnitt haetten dort nichts zu tun. Gesperrt statt
            // versteckt: Das Popup soll beim Umschalten der Art nicht die
            // Hoehe wechseln (siehe Popup-Regeln: feste Hoehe statt
            // springender Groesse).
            function feldStand() {
                var zustand = fArt.value === 'zustand';
                fStufe.disabled = zustand;
                fZoom.disabled = zustand;
            }

            fGeraet.addEventListener('change', function () {
                artFuellen();
                stufeFuellen();
                quelleFuellen();
                feldStand();
                aktuellLaden();
            });
            fArt.addEventListener('change', function () {
                stufeFuellen();
                quelleFuellen();
                feldStand();
                aktuellLaden();
            });
            fQuelle.addEventListener('change', aktuellLaden);
            fStufe.addEventListener('change', zoomFuellen);

            wurzel.querySelector('[data-db="kachel-speichern"]').addEventListener('click', function () {
                var art = fArt.value;
                if (art !== 'zustand' && fQuelle.value === '') {
                    // Kein Eintrag im Quellenfeld: der Server lehnte die
                    // ganze Liste ab, also gar nicht erst hinzufuegen.
                    modalFehler(T['fehler_kachel'] || '');
                    return;
                }
                // Rueckfall auf [4, 3], falls data-vorgaben fehlt oder die Art
                // nicht fuehrt: MIN_GROESSE ist fuer jede Art hoechstens
                // [2, 2], eine so gebaute Kachel lehnt der Server nie ab.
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
                // makeWidget(), nicht addWidget(): Gridstack 12 nimmt in
                // addWidget() kein HTMLElement mehr entgegen. Und wie beim
                // Neuaufbau in einer Stapelbuchung - ohne sie bleibt die
                // Geometrie ungeschrieben und die Kachel erscheint 1x1.
                grid.batchUpdate();
                gridEl.appendChild(el);
                grid.makeWidget(el, { w: groesse[0], h: groesse[1] });
                grid.batchUpdate(false);
                // Bis zum Verlassen des Bearbeitungsmodus hat diese Kachel
                // nur eine vorlaeufige id ('neu-…'), zu der der Server keine
                // Daten kennt - alleFuellen() findet sie deshalb nicht und
                // laesst sie leer. Eine leere Kachel sieht aber aus wie ein
                // Fehler, also sagt sie selbst, worauf sie wartet.
                hinweisKachel(el.querySelector('.grid-stack-item-content'), T['kachel_neu']);
                offenSetzen(true);
                modal.hidden = true;
                // Die neue Kachel bleibt leer, bis "Layout speichern" sie
                // anlegt - danach baut neuAufbauen() das Raster mit ihrer
                // echten id neu auf und holt ihre Werte.
                meldung(wurzel, '', true);
            });

            // Schliessen ueber Kreuz und Hintergrund. Escape erledigt die
            // generische Behandlung in fm.js ueber alle .fm-modal-overlay.
            modal.addEventListener('click', function (ev) {
                if (ev.target === modal) { modal.hidden = true; }
            });
            Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (k) {
                k.addEventListener('click', function () { modal.hidden = true; });
            });
        }

        // Kachel entfernen: nur im Bearbeitungsmodus. Ereignis am Raster
        // statt an jeder Kachel, damit auch nachtraeglich hinzugefuegte
        // erfasst sind.
        if (darfUmschalten) {
            gridEl.addEventListener('click', function (ev) {
                // Im Lesemodus gibt es das Kreuz gar nicht - die Pruefung
                // hier faengt trotzdem den Fall ab, dass ein Klick noch
                // waehrend des Umschaltens ankommt.
                if (!bearbeiten) { return; }
                var knopf = ev.target.closest ? ev.target.closest('[data-db="kachel-weg"]') : null;
                if (!knopf) { return; }
                var item = knopf.closest('.grid-stack-item');
                if (item) {
                    // Erst entsorgen, dann entfernen - siehe neuAufbauen().
                    chartsEntsorgen(item);
                    grid.removeWidget(item);
                    offenSetzen(true);
                }
            });
        }

        // Freigabe-Knopf, Verdrahtung wie in ui/chart.php. msno 0: eine
        // Freigabe gehoert dem Dashboard, nicht einem Geraet - dieselbe
        // Zeile sucht ui/dashboard.php mit ChartFreigabe::finden().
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

    // Testhaken wie in charts-view.js (window.__FM_CHARTSVIEW_TEST__): die
    // reinen Funktionen sind ohne Browser pruefbar, init() nicht. Spec
    // Abschnitt 12 verlangt einen JS-Laeufer fuer die Layout-Serialisierung
    // (tests/js/dashboard.test.mjs).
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
