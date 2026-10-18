// Vollansicht und Editor eines Systemschemas.
//
// Die Flaeche ist KEIN Raster - deshalb kein Gridstack, sondern eigene
// Pointer-Events. Gerechnet wird in Pixeln (das ist, was der Zeiger
// liefert), gespeichert wird in Prozent, und umgerechnet an genau einer
// Stelle (FMSchemaGeo), damit Ziehen, Skalieren und Tastatur nicht drei
// Fassungen derselben Formel benutzen.
//
// Diese Datei meldet sich NICHT am <main>-Auto-Reload von fm.js an: der
// tauscht das ganze <main> aus und risse den Editor mitten im Zustand
// auseinander. Stattdessen ein eigener Minutentakt, der im
// Bearbeitungsmodus ruht.
(function (global) {
    'use strict';

    var doc = global.document;
    var Geo = global.FMSchemaGeo;

    /**
     * Eine Minute, dieselbe Zahl wie dashboard.js (Nutzerwunsch
     * 2026-09-27). Hier standen bis dahin 300000 mit dem Kommentar "wie
     * beim Dashboard" - das Dashboard laeuft seit dem Umbau vom 2026-09-25
     * auf 60000, der Kommentar war also doppelt falsch.
     */
    var TAKT_MS = 60000;
    /** Unter dieser Breite wird nur angesehen (Spec 7.5). */
    var EDIT_MIN_BREITE = 768;
    /** Rasterung der Drehung bei gedrueckter Umschalttaste. */
    var DREH_RASTER = 15;
    /** Kleinste Elementgroesse in Prozent - darunter ist nichts mehr greifbar. */
    var MIN_PROZENT = 1;
    /** Ebene: -10 bis +10, siehe FM\Schema::Z_MIN/Z_MAX. */
    var Z_MIN = -10;
    var Z_MAX = 10;
    /**
     * Versatz fuer den z-index. Ein negativer z-index legte das Element
     * hinter das Hintergrundbild, das im selben Stapelkontext liegt - mit
     * dem Versatz bleiben alle Elemente darueber und behalten trotzdem ihre
     * Reihenfolge untereinander. Dieselbe Zahl wie FM\Schema::Z_OFFSET.
     */
    var Z_OFFSET = 11;

    /**
     * Eine Farbe mit Deckkraft. Ohne Farbe gibt es gar keinen Hintergrund -
     * das ist der Zustand der Zeilen von vor Migration 049 und heisst etwas
     * anderes als "Farbe mit 0 % Deckkraft" (dort ist eine Farbe gewaehlt,
     * sie ist nur unsichtbar).
     */
    function rgba(hex, alpha) {
        if (!hex) { return 'transparent'; }
        var r = parseInt(hex.substr(1, 2), 16);
        var g = parseInt(hex.substr(3, 2), 16);
        var b = parseInt(hex.substr(5, 2), 16);
        if (isNaN(r) || isNaN(g) || isNaN(b)) { return 'transparent'; }
        return 'rgba(' + r + ',' + g + ',' + b + ',' + (alpha / 100) + ')';
    }

    function jsonAttr(el, name) {
        try { return JSON.parse(el.getAttribute(name) || '{}'); } catch (e) { return {}; }
    }

    function zahl(wert, vorgabe) {
        var n = parseFloat(wert);
        return isNaN(n) ? vorgabe : n;
    }

    function init(wurzel) {
        // Genau einmal je Wurzelelement.
        if (wurzel.getAttribute('data-gestartet') === '1') { return; }
        wurzel.setAttribute('data-gestartet', '1');

        var T = jsonAttr(wurzel, 'data-texte');
        function t(k) { return T[k] || k; }

        var site = wurzel.getAttribute('data-site');
        var schemaId = wurzel.getAttribute('data-id');
        var msnoRoh = wurzel.getAttribute('data-msno');
        // Leer = Standort-Ebene. "0" ist der LoxBerry und damit eine ECHTE
        // Geraeteebene.
        var schemaMsno = (msnoRoh === null || msnoRoh === '') ? null : parseInt(msnoRoh, 10);
        var csrf = wurzel.getAttribute('data-csrf');
        var darfAendern = wurzel.getAttribute('data-edit') === '1';
        var share = wurzel.getAttribute('data-share') === '1';
        var bezugBreite = zahl(wurzel.getAttribute('data-bezug-breite'), 1600);
        var bezugHoehe = zahl(wurzel.getAttribute('data-bezug-hoehe'), 900);
        var bildModus = wurzel.getAttribute('data-bild-modus') || 'passend';
        var bildMax = zahl(wurzel.getAttribute('data-bild-max'), 4194304);
        var maxElemente = zahl(wurzel.getAttribute('data-max-elemente'), 200);

        var flaeche = wurzel.querySelector('[data-sb="flaeche"]');
        var meldung = wurzel.querySelector('[data-sb="meldung"]');
        var schmal = wurzel.querySelector('[data-sb="schmal"]');
        var leerHinweis = wurzel.querySelector('[data-sb="leer"]');
        var taktFeld = doc.querySelector('[data-sb="takt"]');
        var ungespeichertFeld = doc.querySelector('[data-sb="ungespeichert"]');
        if (!flaeche) { return; }

        var bearbeiten = false;
        var ungespeichert = false;
        var auswahl = null;      // das gewaehlte .fm-schema-el
        var rahmen = null;       // der Auswahlrahmen darin
        var quellen = null;      // Antwort von 'quellen', einmal geholt

        // ---------------- Meldungen ----------------

        /**
         * Das Schliessen-Kreuz einer Meldung: das gezeichnete SVG aus dem
         * <template id="fm-icon-x">, das Layout::head() auf jeder Seite
         * ausgibt. Nie ein Schriftzeichen.
         */
        function schliessenSymbol() {
            var tpl = doc.getElementById('fm-icon-x');
            return tpl ? tpl.innerHTML : '';
        }

        /**
         * JEDE Meldung der Partner-UI steht oben und traegt ein
         * Schliessen-Kreuz - ohne Ausnahme, auch innerhalb eines Popups.
         *
         * Das eigene Kreuz und nicht das von fm.js: initDismissableBanners()
         * laeuft einmal beim Laden der Seite, die Meldung entsteht aber
         * spaeter - und sein Kreuz ENTFERNT das Element per remove(),
         * waehrend dieses hier wiederverwendet wird. Die naechste Meldung
         * schriebe danach in einen abgehaengten Knoten und waere still
         * verschwunden.
         *
         * Der Text steht in einem eigenen <span>: textContent auf dem Banner
         * selbst wuerde den Knopf bei jeder neuen Meldung mit wegwerfen.
         *
         * $banner ist das .fm-banner-Element, $grundklasse seine bleibende
         * Klasse (die Seite hat eine eigene, ein Popup nicht).
         */
        function bannerSetzen(banner, text, istFehler, grundklasse) {
            if (!banner) { return; }
            banner.innerHTML = '';
            var span = doc.createElement('span');
            span.textContent = text || '';
            banner.appendChild(span);

            var zu = doc.createElement('button');
            zu.type = 'button';
            zu.className = 'fm-banner-close';
            zu.innerHTML = schliessenSymbol();
            zu.setAttribute('aria-label', t('meldung_schliessen'));
            zu.setAttribute('title', t('meldung_schliessen'));
            zu.addEventListener('click', function () { banner.hidden = true; });
            banner.appendChild(zu);

            banner.className = (grundklasse ? grundklasse + ' ' : '')
                + 'fm-banner ' + (istFehler ? 'fm-banner-danger' : 'fm-banner-ok');
            banner.hidden = (text || '') === '';
        }

        function meldungZeigen(text, istFehler) {
            bannerSetzen(meldung, text, istFehler, 'fm-schema-meldung');
        }

        function fehlertext(antwort) {
            var code = (antwort && antwort.code) ? antwort.code : 'unbekannt';
            var karte = {
                grenze: 'fehler_grenze', name: 'fehler_name', element: 'fehler_element',
                zuviele: 'fehler_zuviele', lizenz: 'fehler_lizenz', sitzung: 'fehler_sitzung',
                csrf: 'fehler_csrf', antwort: 'fehler_antwort', berechtigung: 'fehler_berechtigung',
                unbekannt: 'fehler_unbekannt', gross: 'fehler_gross', typ: 'fehler_typ',
                masse: 'fehler_masse', lesen: 'fehler_lesen', upload: 'fehler_upload',
                ablage: 'fehler_ablage', speicher: 'fehler_speicher'
            };
            return t(karte[code] || 'fehler_unbekannt');
        }

        function api(aktion, daten) {
            return fetch('schema-api.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({ site: site, aktion: aktion, daten: daten || {} })
            // Eigener Code fuer "keine auswertbare Antwort": Hier landet auch
            // die HTML-Fehlerseite eines PHP-Abbruchs.
            }).then(function (r) { return r.json(); }).catch(function () {
                return { ok: false, code: 'antwort', data: {} };
            });
        }

        // ---------------- Anzeige ----------------

        function elemente() {
            return Array.prototype.slice.call(flaeche.querySelectorAll('.fm-schema-el'));
        }

        function inhaltVon(el) {
            var i = el.querySelector('.fm-schema-el-inhalt');
            if (!i) {
                i = doc.createElement('span');
                i.className = 'fm-schema-el-inhalt';
                el.appendChild(i);
            }
            return i;
        }

        // ---------------- Symbole (Spec 2026-09-30-schema-symbole) ----------------

        var SVG_NS = 'http://www.w3.org/2000/svg';
        // Der Vorrat der Seite: je ein <symbol> fuer die Symbole, die das
        // Schema benutzt (schema_icon_vorrat() in ui/schema.php).
        var vorrat = wurzel.querySelector('[data-sb="icon-vorrat"]');
        var katalog = null;      // Antwort von 'icons', erst im Popup geholt
        var katalogNach = {};    // Name -> Katalogeintrag

        /** Der Symbolstand eines Elements aus seinen Attributen. */
        function symbolStandVon(el) {
            var z = null;
            var roh = el.getAttribute('data-icon-zustand') || '';
            if (roh) {
                try { z = JSON.parse(roh); } catch (e) { z = null; }
            }
            // Immer ein Objekt mit den Schluesseln "0"/"1": Eine Liste
            // hinterliesse beim Entfernen eines Zustands ein Loch (null).
            if (Array.isArray(z)) {
                var o = {};
                z.forEach(function (v, i) { if (v) { o[String(i)] = v; } });
                z = Object.keys(o).length ? o : null;
            }
            return {
                icon: el.getAttribute('data-icon') || null,
                fill: el.getAttribute('data-icon-fill') === '1',
                farbe: el.getAttribute('data-icon-farbe') || null,
                pos: el.getAttribute('data-icon-pos') === 'hinten' ? 'hinten' : 'vorn',
                zustand: (z && typeof z === 'object') ? z : null
            };
        }

        /**
         * Traegt ein Symbol in den Vorrat ein, falls es dort fehlt - fuer
         * ein Symbol, das der Editor gerade gewaehlt hat. Ohne Katalog (die
         * Ansichtsseite laedt ihn nie) bleibt es beim Vorrat des Servers.
         */
        function vorratSicherstellen(icon, fill) {
            var id = 'fm-si-' + icon + (fill ? '-f' : '');
            if (!vorrat || doc.getElementById(id) || !katalog || !katalogNach[icon]) { return id; }
            var sym = doc.createElementNS(SVG_NS, 'symbol');
            sym.setAttribute('id', id);
            sym.setAttribute('viewBox', katalog.viewbox);
            var p = doc.createElementNS(SVG_NS, 'path');
            p.setAttribute('d', fill ? katalogNach[icon].pf : katalogNach[icon].p);
            sym.appendChild(p);
            vorrat.appendChild(sym);
            return id;
        }

        function symbolKnoten(sym, klasse) {
            var s = doc.createElementNS(SVG_NS, 'svg');
            s.setAttribute('class', klasse || 'fm-schema-el-icon');
            s.setAttribute('aria-hidden', 'true');
            s.setAttribute('focusable', 'false');
            if (sym.farbe) { s.style.color = sym.farbe; }
            var u = doc.createElementNS(SVG_NS, 'use');
            u.setAttribute('href', '#' + vorratSicherstellen(sym.icon, sym.fill));
            s.appendChild(u);
            return s;
        }

        /**
         * Symbol und Text in einen Inhalt schreiben - dasselbe Markup wie
         * schema_inhalt_html() in ui/schema.php. Der Text ueber
         * textContent, nie ueber innerHTML: Er ist Kundenbestand.
         */
        function inhaltZeichnen(inhalt, text, sym, pos) {
            while (inhalt.firstChild) { inhalt.removeChild(inhalt.firstChild); }
            var span = doc.createElement('span');
            span.className = 'fm-schema-el-text';
            span.textContent = text || '';
            inhalt.appendChild(span);
            if (sym) {
                var s = symbolKnoten(sym);
                if (pos === 'hinten') { inhalt.appendChild(s); } else { inhalt.insertBefore(s, span); }
            }
        }

        /** Den Inhalt eines Elements der Flaeche setzen, samt Symbol fuer diesen Zustand. */
        function textSetzen(el, text, zustand) {
            var stand = symbolStandVon(el);
            var sym = el.getAttribute('data-art') === 'form' ? null : Geo.symbolWirksam(stand, zustand);
            inhaltZeichnen(inhaltVon(el), text, sym, stand.pos);
        }

        /**
         * Der Anzeigetext eines Wert-Elements. Die ZAHL wird hier formatiert
         * und nicht auf dem Server: Die Formatierung haengt an der Sprache
         * des Betrachters, nicht an der des Servers - dieselbe Regel wie
         * beim Datum. Der Server hat nur entschieden, OB eine Zahl erscheint
         * oder ein zugeordneter Text.
         */
        function wertText(el, d) {
            var besch = el.getAttribute('data-beschriftung') || '';
            var kern;
            if (!d || d.status !== 'ok') {
                kern = t('quelle_fehlt');
            } else if (d.text !== null && d.text !== undefined && d.text !== '') {
                kern = String(d.text);
            } else if (d.wert === null || d.wert === undefined) {
                kern = t('keine_daten');
            } else {
                var zt = (global.FMCharts && global.FMCharts.zahlLokal)
                    ? global.FMCharts.zahlLokal(d.wert) : String(d.wert);
                // Geschuetztes Leerzeichen: Ein Umbruch zwischen Zahl und
                // Einheit zerreisst eine kleine Box auf einem Grundriss.
                kern = zt + (d.einheit ? ' ' + d.einheit : '');
            }
            return besch ? (besch + ' ' + kern) : kern;
        }

        function stilAnwenden(el) {
            var breite = flaeche.clientWidth;
            var pt = zahl(el.getAttribute('data-pt'), 12);
            el.style.fontSize = Geo.schriftPx(pt, breite, bezugBreite) + 'px';
            el.style.fontWeight = el.getAttribute('data-fett') === '1' ? '700' : '400';
            el.style.fontStyle = el.getAttribute('data-kursiv') === '1' ? 'italic' : 'normal';
            var sf = el.getAttribute('data-schrift-farbe');
            el.style.color = sf ? sf : '';
            el.style.background = rgba(el.getAttribute('data-bg-farbe'),
                zahl(el.getAttribute('data-bg-alpha'), 100));
            var rahmenAn = el.getAttribute('data-rahmen') === '1';
            var rf = el.getAttribute('data-rahmen-farbe');
            if (!rahmenAn) {
                el.style.border = 'none';
            } else {
                el.style.border = '';
                el.style.borderColor = rf ? rf : '';
            }
            var rot = zahl(el.getAttribute('data-rot'), 0);
            el.style.transform = rot ? ('rotate(' + rot + 'deg)') : '';
            el.style.left = el.getAttribute('data-x') + '%';
            el.style.top = el.getAttribute('data-y') + '%';
            el.style.width = el.getAttribute('data-w') + '%';
            el.style.height = el.getAttribute('data-h') + '%';
            el.style.zIndex = String((parseInt(el.getAttribute('data-z'), 10) || 0) + Z_OFFSET);
        }

        function alleStile() {
            elemente().forEach(stilAnwenden);
        }

        /**
         * Wie hoch darf die Flaeche sein, damit sie ins Fenster passt?
         *
         * Gemessen statt gerechnet: Was ueber der Flaeche steht (Kopfzeile,
         * Meldung, Schmal-Hinweis) aendert sich je nach Zustand, und eine
         * feste Zahl waere beim ersten eingeblendeten Hinweis falsch. Der
         * Abzug am Ende ist der Platz fuer den Taktzaehler unter der Karte
         * und den Aussenabstand.
         */
        function verfuegbareHoehe() {
            var oben = flaeche.getBoundingClientRect().top;
            return Math.max(120, global.innerHeight - oben - 48);
        }

        /**
         * Die drei Anzeigearten (Nutzerwunsch 2026-09-27).
         *
         * 'original'  - natuerliche Pixelgroesse. Die Flaeche bekommt feste
         *               Masse, der Rahmen darum scrollt.
         * 'passend'   - in Breite UND Hoehe eingepasst, ohne Verzerrung:
         *               der kleinere der beiden Faktoren gewinnt.
         * 'verzerrt'  - volle Breite UND volle Hoehe, Seitenverhaeltnis
         *               wird aufgegeben.
         *
         * Gerechnet wird HIER und nicht in CSS: 'passend' braucht beide
         * Fenstermasse gleichzeitig, und aspect-ratio kennt nur eines.
         */
        function layoutAnwenden() {
            var rahmen = flaeche.parentNode;
            var platzB = rahmen ? rahmen.clientWidth : flaeche.clientWidth;
            var platzH = verfuegbareHoehe();
            if (!platzB) { return; }

            if (bildModus === 'original') {
                flaeche.style.aspectRatio = '';
                flaeche.style.width = bezugBreite + 'px';
                flaeche.style.height = bezugHoehe + 'px';
            } else if (bildModus === 'verzerrt') {
                flaeche.style.aspectRatio = '';
                flaeche.style.width = platzB + 'px';
                flaeche.style.height = platzH + 'px';
            } else {
                // passend: der kleinere Faktor bestimmt beide Masse, sonst
                // raesse eine der beiden Kanten aus dem Fenster.
                var f = Math.min(platzB / bezugBreite, platzH / bezugHoehe);
                flaeche.style.aspectRatio = '';
                flaeche.style.width = Math.floor(bezugBreite * f) + 'px';
                flaeche.style.height = Math.floor(bezugHoehe * f) + 'px';
            }
            alleStile();
        }

        function datenAnwenden(liste) {
            var nach = {};
            (liste || []).forEach(function (d) { if (d && d.id) { nach[d.id] = d; } });
            elemente().forEach(function (el) {
                var art = el.getAttribute('data-art');
                if (art !== 'wert' && art !== 'system') { return; }
                var d = nach[el.getAttribute('data-el-id')];
                textSetzen(el, wertText(el, d), (d && d.status === 'ok') ? d.zustand : null);
            });
        }

        // Die Startdaten des ersten Aufrufs.
        var startEl = doc.getElementById('fm-schema-daten');
        if (startEl) {
            try { datenAnwenden(JSON.parse(startEl.textContent || '[]')); } catch (e) { /* leer lassen */ }
        }
        layoutAnwenden();

        // Die Groesse der Flaeche haengt am Fenster, die Schriftgroesse an
        // der Breite der Flaeche - beides bei jeder Aenderung neu rechnen.
        //
        // ResizeObserver auf dem RAHMEN, nicht auf der Flaeche: Seit
        // layoutAnwenden() die Flaeche selbst bemisst, wuerde ein Beobachter
        // auf ihr seine eigene Aenderung beobachten und in einer Schleife
        // enden.
        if (global.ResizeObserver && flaeche.parentNode) {
            var beobachter = new global.ResizeObserver(function () { layoutAnwenden(); });
            beobachter.observe(flaeche.parentNode);
        }
        global.addEventListener('resize', layoutAnwenden);

        // ---------------- Takt ----------------

        var taktZiel = (new Date()).getTime() + TAKT_MS;
        var fehlerInFolge = 0;

        function taktNeu() { taktZiel = (new Date()).getTime() + TAKT_MS; }

        function nachladen() {
            // Im Bearbeitungsmodus ruht der Takt: Ein Wertwechsel, der die
            // Breite eines Elements aendert, waehrend jemand es zieht, ist
            // ein Fehler ohne Nutzen.
            if (bearbeiten) { taktNeu(); return; }
            if (share) {
                // Die Freigabe-Seite erreicht schema-api.php nicht (keine
                // Sitzung) - sie laedt sich stattdessen selbst neu.
                global.location.reload();
                return;
            }
            api('daten', { id: schemaId }).then(function (res) {
                taktNeu();
                if (!res || !res.ok) {
                    fehlerInFolge++;
                    if (fehlerInFolge >= 3) { meldungZeigen(t('takt_fehler'), true); }
                    return;
                }
                fehlerInFolge = 0;
                datenAnwenden(res.data && res.data.elemente);
            });
        }

        function taktZeichnen() {
            if (!taktFeld) { return; }
            var rest = Math.max(0, Math.round((taktZiel - (new Date()).getTime()) / 1000));
            if (bearbeiten) { taktFeld.textContent = ''; return; }
            var min = Math.floor(rest / 60);
            var sek = rest % 60;
            taktFeld.textContent = t('takt').replace('%s', min + ':' + (sek < 10 ? '0' : '') + sek);
            if (rest <= 0) { nachladen(); }
        }
        global.setInterval(taktZeichnen, 1000);
        taktZeichnen();

        // ---------------- Klick im Ansichtsmodus ----------------

        var verlaufModal = doc.getElementById('fm-schema-verlauf-modal');
        var verlaufTitel = doc.querySelector('[data-sb="verlauf-titel"]');
        var verlaufFehler = doc.querySelector('[data-sb="verlauf-fehler"]');

        function modalVerdrahten(modal) {
            if (!modal) { return; }
            modal.addEventListener('click', function (ev) {
                if (ev.target === modal) { modal.hidden = true; }
            });
            Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (k) {
                k.addEventListener('click', function () { modal.hidden = true; });
            });
        }
        modalVerdrahten(verlaufModal);

        // Popup-Redesign: Kennzahlen des sichtbaren Ausschnitts, Zeitraum
        // (Ansicht) als Umschalter, CSV und Bild wie im Verlauf des
        // Miniservers.
        var verlaufEl = null, verlaufDaten = null;
        var verlaufAnsicht = doc.querySelector('[data-sb="verlauf-ansicht"]');
        function zahlText(v, einheit) {
            if (v === null || v === undefined) { return '-'; }
            var s = Math.round(v * 100) / 100;
            var txt = (typeof s.toLocaleString === 'function') ? s.toLocaleString(doc.documentElement.lang || undefined) : String(s);
            return txt + (einheit ? ' ' + einheit : '');
        }
        function kennzahlenSetzen() {
            var serien = (verlaufDaten && verlaufDaten.reihen) || [];
            if (global.FMCharts && global.FMCharts.serienImSichtbarenBereich) {
                serien = global.FMCharts.serienImSichtbarenBereich('fm-schema-verlauf-chart', serien);
            }
            var k = Geo && Geo.kennzahlen ? Geo.kennzahlen(serien) : null;
            var einheit = verlaufDaten ? (verlaufDaten.einheit || '') : '';
            ['aktuell', 'min', 'max', 'mittel'].forEach(function (key) {
                var f = doc.querySelector('[data-sb="kennzahl-' + key + '"]');
                if (f) { f.textContent = k ? zahlText(k[key], einheit) : '-'; }
            });
        }
        function verlaufLaden() {
            if (!verlaufEl) { return; }
            var daten = { id: schemaId, element: verlaufEl.getAttribute('data-el-id') };
            if (verlaufAnsicht && verlaufAnsicht.value) { daten.ansicht = verlaufAnsicht.value; }
            api('verlauf', daten).then(function (res) {
                if (!res || !res.ok || !res.data || !res.data.element) {
                    bannerSetzen(verlaufFehler, fehlertext(res), true, '');
                    return;
                }
                var d = res.data.element;
                verlaufDaten = d;
                if (verlaufTitel) { verlaufTitel.textContent = d.label || ''; }
                if (global.FMCharts && global.FMCharts.verlaufGross) {
                    var spanne = (verlaufAnsicht && verlaufAnsicht.value === 'grob' ? 30 : 1) * 24 * 3600 * 1000;
                    var chart = global.FMCharts.verlaufGross(
                        'fm-schema-verlauf-chart', d.reihen || [], d.einheit || '',
                        spanne, d.chart_typ || 'linie', false
                    );
                    if (chart && chart.on) { chart.on('datazoom', kennzahlenSetzen); }
                }
                kennzahlenSetzen();
            });
        }
        function verlaufOeffnen(el) {
            if (!verlaufModal) { return; }
            if (verlaufFehler) { verlaufFehler.hidden = true; }
            if (verlaufTitel) { verlaufTitel.textContent = inhaltVon(el).textContent; }
            verlaufEl = el;
            verlaufDaten = null;
            kennzahlenSetzen();
            if (verlaufAnsicht && global.FMPopup) {
                global.FMPopup.segmentSetzen(verlaufModal, 'fm-sb-verlauf-ansicht', el.getAttribute('data-stufe') === 'grob' ? 'grob' : 'fein');
            }
            verlaufModal.hidden = false;
            if (share) {
                // Ohne Sitzung gibt es keinen Endpunkt fuer den Verlauf.
                // Ehrlich melden statt eines leeren Kastens.
                bannerSetzen(verlaufFehler, t('fehler_berechtigung'), true, '');
                return;
            }
            verlaufLaden();
        }
        if (verlaufAnsicht) { verlaufAnsicht.addEventListener('change', verlaufLaden); }
        var verlaufCsv = doc.querySelector('[data-sb="verlauf-csv"]');
        if (verlaufCsv) {
            verlaufCsv.addEventListener('click', function () {
                if (!verlaufDaten || !global.FMCharts) { return; }
                global.FMCharts.csvExport(verlaufDaten.label || 'verlauf',
                    global.FMCharts.serienImSichtbarenBereich('fm-schema-verlauf-chart', verlaufDaten.reihen || []));
            });
        }
        var verlaufBild = doc.querySelector('[data-sb="verlauf-bild"]');
        if (verlaufBild) {
            verlaufBild.addEventListener('click', function () {
                if (!verlaufDaten || !global.FMCharts) { return; }
                global.FMCharts.bildExport('fm-schema-verlauf-chart', verlaufDaten.label || 'verlauf');
            });
        }

        flaeche.addEventListener('click', function (ev) {
            if (bearbeiten) { return; }
            var el = ev.target.closest ? ev.target.closest('.fm-schema-el') : null;
            if (!el) { return; }
            var art = el.getAttribute('data-art');
            var ziel = el.getAttribute('data-ziel') || '';
            if (art === 'wert' || art === 'system') {
                verlaufOeffnen(el);
            } else if (art === 'weblink') {
                // noopener: Der neue Tab bekommt kein window.opener und kann
                // den aufrufenden nicht umleiten. Die Adresse ist bereits
                // serverseitig auf http/https geprueft.
                global.open(ziel, '_blank', 'noopener');
            } else if (art === 'schemalink') {
                global.location.href = 'schema.php?site=' + encodeURIComponent(site)
                    + '&id=' + encodeURIComponent(ziel);
            } else if (art === 'dashlink') {
                global.location.href = 'dashboard.php?site=' + encodeURIComponent(site)
                    + '&id=' + encodeURIComponent(ziel);
            }
        });

        if (!darfAendern) { return; }

        // ================= Ab hier nur mit Aenderungsrecht =================

        function ungespeichertSetzen(wert) {
            ungespeichert = wert;
            if (ungespeichertFeld) { ungespeichertFeld.hidden = !wert; }
        }

        // ---------------- Auswahl ----------------

        var auswahlVorlage = doc.getElementById('fm-schema-auswahl-vorlage');

        function auswahlAufheben() {
            if (rahmen && rahmen.parentNode) { rahmen.parentNode.removeChild(rahmen); }
            if (auswahl) { auswahl.classList.remove('fm-schema-el-gewaehlt'); }
            rahmen = null;
            auswahl = null;
        }

        function auswaehlen(el) {
            if (auswahl === el) { return; }
            auswahlAufheben();
            auswahl = el;
            // Dicker gruener Rahmen am gewaehlten Element (Nutzerwunsch
            // 2026-09-27) - eine Klasse, keine Inline-Farbe: Der Stil eines
            // Elements gehoert dem Partner, die Auswahlkennzeichnung dem
            // Editor, und eine Inline-Farbe ueberschriebe seine.
            el.classList.add('fm-schema-el-gewaehlt');
            if (!auswahlVorlage) { return; }
            // Der Rahmen wird ein KIND des Elements: So dreht und skaliert er
            // mit, ohne dass irgendwo eine zweite Transformation gerechnet
            // werden muesste.
            rahmen = auswahlVorlage.content.firstElementChild.cloneNode(true);
            el.appendChild(rahmen);
            griffeVerdrahten();
        }

        /**
         * Das Zahnrad oben rechts in JEDEM Element (Nutzerwunsch
         * 2026-09-27). Es oeffnet dasselbe Popup wie das Plus.
         *
         * Nur im Bearbeitungsmodus sichtbar (CSS), aber IMMER im Baum:
         * Waere es erst beim Umschalten angehaengt, muesste jedes frisch
         * angelegte Element daran denken - und genau das vergisst man.
         *
         * Das Symbol kommt aus dem <template>; ein Schriftzeichen waere in
         * diesem Projekt ein Fehler.
         */
        function zahnradAnhaengen(el) {
            if (el.querySelector('.fm-schema-el-zahnrad')) { return; }
            var tpl = doc.getElementById('fm-schema-icon-zahnrad');
            var b = doc.createElement('button');
            b.type = 'button';
            b.className = 'fm-schema-el-zahnrad';
            b.innerHTML = tpl ? tpl.innerHTML : '';
            b.setAttribute('aria-label', t('element_einstellen'));
            b.setAttribute('title', t('element_einstellen'));
            b.addEventListener('click', function (ev) {
                ev.stopPropagation();
                auswaehlen(el);
                elementPopupOeffnen(el);
            });
            el.appendChild(b);
        }

        // Jedes bestehende Element bekommt sein Zahnrad gleich beim Start.
        elemente().forEach(zahnradAnhaengen);

        // ---------------- Ziehen, Skalieren, Drehen ----------------

        function flaecheMass() {
            var r = flaeche.getBoundingClientRect();
            return { b: r.width, h: r.height, l: r.left, o: r.top };
        }

        function setzen(el, feld, wert, stellen) {
            el.setAttribute('data-' + feld, wert.toFixed(stellen === undefined ? 4 : stellen));
        }

        /**
         * Eine Zeigerbewegung in die LOKALE Achse des Elements drehen.
         *
         * Ohne das zoege ein gedrehtes Element schraeg davon: Die
         * Mausbewegung kommt im Bildschirmsystem, der Eckgriff sitzt im
         * gedrehten System.
         */
        function lokal(dx, dy, rot) {
            if (!rot) { return { x: dx, y: dy }; }
            var p = Geo.dreh({ x: dx, y: dy }, { x: 0, y: 0 }, -rot);
            return { x: p.x, y: p.y };
        }

        function ziehenStarten(ev, el, modus, griff) {
            ev.preventDefault();
            ev.stopPropagation();
            var m = flaecheMass();
            var startX = ev.clientX;
            var startY = ev.clientY;
            var x0 = zahl(el.getAttribute('data-x'), 0);
            var y0 = zahl(el.getAttribute('data-y'), 0);
            var w0 = zahl(el.getAttribute('data-w'), 10);
            var h0 = zahl(el.getAttribute('data-h'), 10);
            var rot0 = zahl(el.getAttribute('data-rot'), 0);
            // Der Mittelpunkt in Bildschirmkoordinaten - Bezug fuer das Drehen.
            var mitteX = m.l + (x0 + w0 / 2) / 100 * m.b;
            var mitteY = m.o + (y0 + h0 / 2) / 100 * m.h;
            var startWinkel = Math.atan2(startY - mitteY, startX - mitteX) * 180 / Math.PI;

            var ziel = ev.currentTarget;
            if (ziel.setPointerCapture) { ziel.setPointerCapture(ev.pointerId); }

            function bewegen(e2) {
                var dxPx = e2.clientX - startX;
                var dyPx = e2.clientY - startY;
                if (modus === 'ziehen') {
                    setzen(el, 'x', Geo.begrenzen(x0 + Geo.pxZuProzent(dxPx, m.b), -50, 200));
                    setzen(el, 'y', Geo.begrenzen(y0 + Geo.pxZuProzent(dyPx, m.h), -50, 200));
                } else if (modus === 'groesse') {
                    var l = lokal(dxPx, dyPx, rot0);
                    var neu = Geo.griffZuRahmen(
                        { x: x0, y: y0, w: w0, h: h0 }, griff,
                        Geo.pxZuProzent(l.x, m.b), Geo.pxZuProzent(l.y, m.h), MIN_PROZENT
                    );
                    setzen(el, 'x', Geo.begrenzen(neu.x, -50, 200));
                    setzen(el, 'y', Geo.begrenzen(neu.y, -50, 200));
                    setzen(el, 'w', Geo.begrenzen(neu.w, MIN_PROZENT, 200));
                    setzen(el, 'h', Geo.begrenzen(neu.h, MIN_PROZENT, 200));
                } else if (modus === 'drehen') {
                    var jetzt = Math.atan2(e2.clientY - mitteY, e2.clientX - mitteX) * 180 / Math.PI;
                    var grad = rot0 + (jetzt - startWinkel);
                    el.setAttribute('data-rot', String(
                        e2.shiftKey ? Geo.rasten(grad, DREH_RASTER) : Geo.winkelNormal(grad)
                    ));
                }
                stilAnwenden(el);
                ungespeichertSetzen(true);
            }
            function schluss() {
                doc.removeEventListener('pointermove', bewegen);
                doc.removeEventListener('pointerup', schluss);
                doc.removeEventListener('pointercancel', schluss);
            }
            doc.addEventListener('pointermove', bewegen);
            doc.addEventListener('pointerup', schluss);
            doc.addEventListener('pointercancel', schluss);
        }

        function griffeVerdrahten() {
            if (!rahmen) { return; }
            Array.prototype.forEach.call(rahmen.querySelectorAll('.fm-schema-griff'), function (g) {
                g.addEventListener('pointerdown', function (ev) {
                    ziehenStarten(ev, auswahl, 'groesse', g.getAttribute('data-griff'));
                });
            });
            var dreher = rahmen.querySelector('.fm-schema-dreher');
            if (dreher) {
                dreher.addEventListener('pointerdown', function (ev) {
                    ziehenStarten(ev, auswahl, 'drehen', '');
                });
            }
        }

        flaeche.addEventListener('pointerdown', function (ev) {
            if (!bearbeiten) { return; }
            var el = ev.target.closest ? ev.target.closest('.fm-schema-el') : null;
            if (!el) { auswahlAufheben(); return; }
            // Klicks auf Griff, Dreher oder einen Knopf im Element haben ihre
            // eigene Wirkung - ein Ziehen von dort waere eine Geste zu viel.
            if (ev.target.closest('.fm-schema-griff, .fm-schema-dreher, button, input, select, textarea')) {
                return;
            }
            auswaehlen(el);
            ziehenStarten(ev, el, 'ziehen', '');
        });

        // Tastatur: feine Verschiebung, Entfernen, Auswahl aufheben.
        doc.addEventListener('keydown', function (ev) {
            if (!bearbeiten || !auswahl) { return; }
            // Nicht, wenn gerade in ein Feld getippt wird.
            var a = doc.activeElement;
            if (a && (a.tagName === 'INPUT' || a.tagName === 'SELECT' || a.tagName === 'TEXTAREA')) { return; }
            var schritt = ev.shiftKey ? 1 : 0.1;
            var dx = 0;
            var dy = 0;
            if (ev.key === 'ArrowLeft') { dx = -schritt; }
            else if (ev.key === 'ArrowRight') { dx = schritt; }
            else if (ev.key === 'ArrowUp') { dy = -schritt; }
            else if (ev.key === 'ArrowDown') { dy = schritt; }
            else if (ev.key === 'Escape') { auswahlAufheben(); return; }
            else if (ev.key === 'Delete') {
                var weg = auswahl;
                auswahlAufheben();
                if (weg.parentNode) { weg.parentNode.removeChild(weg); }
                ungespeichertSetzen(true);
                ev.preventDefault();
                return;
            } else { return; }
            ev.preventDefault();
            setzen(auswahl, 'x', zahl(auswahl.getAttribute('data-x'), 0) + dx);
            setzen(auswahl, 'y', zahl(auswahl.getAttribute('data-y'), 0) + dy);
            stilAnwenden(auswahl);
            ungespeichertSetzen(true);
        });

        // Doppelklick oeffnet die Einstellungen des Elements - kuerzer als
        // der Umweg ueber ein Zahnrad, das auf dem Element laege und es
        // verdeckte (dieselbe Ueberlegung, die beim Dashboard den
        // gezeichneten Eckgriff verworfen hat).
        flaeche.addEventListener('dblclick', function (ev) {
            if (!bearbeiten) { return; }
            var el = ev.target.closest ? ev.target.closest('.fm-schema-el') : null;
            if (!el) { return; }
            auswaehlen(el);
            elementPopupOeffnen(el);
        });

        // ---------------- Bearbeitungsmodus ----------------

        var knopfBearbeiten = doc.querySelector('[data-sb="bearbeiten-umschalten"]');
        var knopfHinzu = doc.querySelector('[data-sb="hinzufuegen"]');
        var knopfBild = doc.querySelector('[data-sb="bild"]');

        function breitGenug() { return global.innerWidth >= EDIT_MIN_BREITE; }

        function bearbeitenSetzen(wert) {
            if (wert && !breitGenug()) {
                if (schmal) { schmal.hidden = false; }
                return;
            }
            bearbeiten = wert;
            wurzel.classList.toggle('fm-schema-bearbeiten', wert);
            if (knopfBearbeiten) {
                // aria-pressed ist der Zustand fuer Hilfsmittel, .fm-aktiv
                // der SICHTBARE: Diese Klasse gruent den Knopf ein, und nur
                // fuer sie gibt es eine CSS-Regel
                // (.fm-verlauf-icon-knopf.fm-aktiv). Ohne sie blieb der
                // Stift farblos, obwohl der Bearbeitungsmodus lief
                // (Nutzermeldung 2026-09-27) - dashboard.js macht es an
                // seinem Stift genauso.
                knopfBearbeiten.setAttribute('aria-pressed', wert ? 'true' : 'false');
                knopfBearbeiten.classList.toggle('fm-aktiv', wert);
            }
            if (knopfHinzu) { knopfHinzu.disabled = !wert; }
            // Der Bild-Knopf haengt am selben Schalter: Ein Bildwechsel
            // laedt die Seite neu und gehoert zum Bearbeiten.
            if (knopfBild) { knopfBild.disabled = !wert; }
            if (!wert) { auswahlAufheben(); }
            if (schmal) { schmal.hidden = true; }
            taktNeu();
            taktZeichnen();
        }

        if (knopfBearbeiten) {
            knopfBearbeiten.addEventListener('click', function () {
                if (bearbeiten) {
                    speichern().then(function (ok) { if (ok) { bearbeitenSetzen(false); } });
                } else {
                    bearbeitenSetzen(true);
                }
            });
        }

        global.addEventListener('resize', function () {
            if (bearbeiten && !breitGenug()) { bearbeitenSetzen(false); }
        });

        // Ein unbeabsichtigtes Verlassen mit ungespeicherten Aenderungen
        // fragt nach. Der Text kommt vom Browser - eigene Texte zeigt
        // keiner mehr an.
        global.addEventListener('beforeunload', function (ev) {
            if (!ungespeichert) { return; }
            ev.preventDefault();
            ev.returnValue = '';
        });

        // Freigabe-Knopf, Verdrahtung wie in dashboard.js und ui/chart.php:
        // data-freigabe-oeffnen wird NICHT automatisch gebunden - freigabe.js
        // stellt nur window.FMFreigabe.oeffnen() bereit, und jede Vollansicht
        // verdrahtet ihren einen Knopf selbst. Ohne diesen Block blieb er tot
        // (Nutzermeldung 2026-09-27).
        //
        // msno 0: Eine Freigabe gehoert dem SCHEMA, nicht einem Geraet -
        // dieselbe Zeile sucht ui/schema.php mit ChartFreigabe::finden().
        var freigabeKnopf = doc.querySelector('[data-freigabe-oeffnen]');
        if (freigabeKnopf && global.FMFreigabe) {
            freigabeKnopf.addEventListener('click', function () {
                global.FMFreigabe.oeffnen({
                    site: site,
                    msno: 0,
                    art: freigabeKnopf.getAttribute('data-art'),
                    zielA: freigabeKnopf.getAttribute('data-ziel-a'),
                    zielB: '',
                    knopf: freigabeKnopf
                });
            });
        }

        // ---------------- Speichern ----------------

        function elementSammeln(el) {
            var art = el.getAttribute('data-art');
            var einheitGesetzt = el.getAttribute('data-einheit-gesetzt') === '1';
            var zu0 = el.getAttribute('data-zu0') || '';
            var zu1 = el.getAttribute('data-zu1') || '';
            var sf = el.getAttribute('data-schrift-farbe') || '';
            var bg = el.getAttribute('data-bg-farbe') || '';
            var rf = el.getAttribute('data-rahmen-farbe') || '';
            var besch = el.getAttribute('data-beschriftung') || '';
            var datenArt = (art === 'wert' || art === 'system');
            return {
                art: art,
                msno: parseInt(el.getAttribute('data-msno'), 10) || 0,
                ziel: el.getAttribute('data-ziel') || '',
                x: zahl(el.getAttribute('data-x'), 0),
                y: zahl(el.getAttribute('data-y'), 0),
                w: zahl(el.getAttribute('data-w'), 10),
                h: zahl(el.getAttribute('data-h'), 10),
                rot: parseInt(el.getAttribute('data-rot'), 10) || 0,
                z: parseInt(el.getAttribute('data-z'), 10) || 0,
                schrift_pt: zahl(el.getAttribute('data-pt'), 12),
                fett: el.getAttribute('data-fett') === '1',
                kursiv: el.getAttribute('data-kursiv') === '1',
                rahmen: el.getAttribute('data-rahmen') === '1',
                schrift_farbe: sf || null,
                bg_farbe: bg || null,
                rahmen_farbe: rf || null,
                beschriftung: besch || null,
                // NULL und '' sind bei der Einheit VERSCHIEDENE Dinge, und
                // ein Attribut kann das nicht unterscheiden - deshalb das
                // Flag daneben.
                einheit: (datenArt && einheitGesetzt) ? (el.getAttribute('data-einheit') || '') : null,
                zu_0: (datenArt && zu0) ? zu0 : null,
                zu_1: (datenArt && zu1) ? zu1 : null,
                stufe: el.getAttribute('data-stufe') || 'fein',
                zoom: el.getAttribute('data-zoom') || null,
                // Eine Form traegt kein Symbol, nur ein Systemwert Symbole
                // je Zustand - der Server lehnt beides sonst ab.
                icon: (art !== 'form' && el.getAttribute('data-icon')) ? el.getAttribute('data-icon') : null,
                icon_pos: el.getAttribute('data-icon-pos') === 'hinten' ? 'hinten' : 'vorn',
                icon_fill: el.getAttribute('data-icon-fill') === '1',
                icon_farbe: el.getAttribute('data-icon-farbe') || null,
                icon_zustand: art === 'wert' ? symbolStandVon(el).zustand : null
            };
        }

        function speichern() {
            // DIESELBE Reihenfolge wie die Antwort: elemente() liefert die
            // DOM-Reihenfolge, der Server schreibt in genau dieser und gibt
            // die neuen ids so zurueck.
            var knoten = elemente();
            var liste = knoten.map(elementSammeln);
            return api('elemente_speichern', { id: schemaId, elemente: liste }).then(function (res) {
                if (!res || !res.ok) {
                    meldungZeigen(fehlertext(res), true);
                    return false;
                }
                // Jede Zeile bekommt beim Speichern eine NEUE id. Ohne das
                // Zurueckschreiben haelt der Browser tote ids - und an der
                // id haengt beides: die Zuordnung der Werte beim naechsten
                // Takt (datenAnwenden()) und der Verlauf beim Klick auf ein
                // Element. Letzterer meldete deshalb "Unbekannter Fehler"
                // (Nutzermeldung 2026-09-27).
                var ids = (res.data && res.data.ids) ? res.data.ids : null;
                if (ids && ids.length === knoten.length) {
                    knoten.forEach(function (el, i) { el.setAttribute('data-el-id', ids[i]); });
                }
                meldungZeigen('', false);
                ungespeichertSetzen(false);
                return true;
            });
        }

        // ---------------- Popups ----------------

        // Seit dem 2026-09-27 gibt es nur noch EIN Element-Popup: Das
        // Zahnrad am Element und das Plus in der Kopfzeile fuehren beide
        // hierher.
        var elModal = doc.getElementById('fm-schema-element-modal');
        var bildModal = doc.getElementById('fm-schema-bild-modal');
        modalVerdrahten(elModal);
        modalVerdrahten(bildModal);

        /**
         * Die Auswahlliste der Quellen - einmal geholt und behalten. Sie
         * aendert sich waehrend einer Sitzung nicht, und jedes Oeffnen des
         * Popups eine Runde zum Server zu schicken waere die haeufigste
         * Anfrage dieser Seite.
         */
        function quellenHolen() {
            if (quellen) { return Promise.resolve(quellen); }
            return api('quellen', schemaMsno === null ? { id: schemaId }
                                                      : { id: schemaId, msno: schemaMsno })
                .then(function (res) {
                    quellen = (res && res.ok) ? res.data
                        : { geraete: [], schemata: [], dashboards: [] };
                    return quellen;
                });
        }

        function feld(name) { return doc.querySelector('[data-sb="' + name + '"]'); }


        // Auch die Meldung IM Popup bekommt ihr Schliessen-Kreuz - die Regel
        // gilt ohne Ausnahme (Popup-Design-Regeln, "Meldungen").
        function popupFehler(name, text) {
            bannerSetzen(feld(name), text, true, '');
        }

        var ARTEN = ['wert', 'system', 'text', 'weblink', 'schemalink', 'dashlink', 'form'];
        var STUFEN = ['fein', 'grob'];
        var ZOOMS = ['', 'stunden_6', 'stunden_24', 'tage_2', 'tage_7', 'tage_30'];

        function artOptionen(sel) {
            if (!sel) { return; }
            sel.innerHTML = '';
            ARTEN.forEach(function (a) {
                var o = doc.createElement('option');
                o.value = a;
                o.textContent = t('art_' + a);
                sel.appendChild(o);
            });
        }

        function stufeOptionen(sel) {
            if (!sel) { return; }
            sel.innerHTML = '';
            STUFEN.forEach(function (s) {
                var o = doc.createElement('option');
                o.value = s;
                o.textContent = t('stufe_' + s);
                sel.appendChild(o);
            });
        }

        function zoomOptionen(sel) {
            if (!sel) { return; }
            sel.innerHTML = '';
            ZOOMS.forEach(function (z) {
                var o = doc.createElement('option');
                o.value = z;
                o.textContent = z === '' ? t('zoom_alles') : t('zoom_' + z);
                sel.appendChild(o);
            });
        }

        // --- Element anlegen UND bearbeiten: EIN Popup -------------------
        //
        // Das Zahnrad am Element und das Plus in der Kopfzeile fuehren auf
        // dasselbe Popup (Nutzerwunsch 2026-09-27). $bearbeitetes ist dabei
        // der Unterschied: null = ein neues Element, sonst das bestehende.

        var ARTEN = ['wert', 'system', 'text', 'weblink', 'schemalink', 'dashlink', 'form'];
        var STUFEN = ['fein', 'grob'];
        var ZOOMS = ['', 'stunden_6', 'stunden_24', 'tage_2', 'tage_7', 'tage_30'];
        var bearbeitetes = null;
        /** Der zuletzt geholte Live-Wert der gewaehlten Quelle. */
        var vorschauDaten = null;
        /**
         * Reiter "Symbol": der Arbeitsstand des Popups in der Form von
         * symbolStandVon(), und welcher Zustand gerade bearbeitet wird -
         * 'std' (Standard), '0' oder '1'. Auf das Element geschrieben wird
         * erst beim Uebernehmen.
         */
        var symStand = null;
        var symSlot = 'std';
        var symGruppe = 'alle';
        var symSuche = '';

        // Die Wortpaare der Wertzuordnung. Jedes steht im Dropdown in BEIDE
        // Richtungen (Nutzerwunsch 2026-09-27): "0:Gesperrt | 1:Frei" und
        // "1:Gesperrt | 0:Frei" - welcher Zustand die 0 ist, weiss nur der,
        // der den Baustein programmiert hat.
        //
        // Die Woerter kommen aus data-texte, nicht aus dem Skript: Sie
        // stehen in der Oberflaeche und muessen uebersetzt sein.
        var PAARE = [
            ['zu_aus', 'zu_ein'],
            ['zu_zu', 'zu_auf'],
            ['zu_geschlossen', 'zu_offen'],
            ['zu_inaktiv', 'zu_aktiv'],
            ['zu_nein', 'zu_ja'],
            ['zu_normal', 'zu_stoerung'],
            ['zu_gesperrt', 'zu_frei']
        ];

        /**
         * Die Eintraege des Dropdowns: "Keine", "Eigene", dann jedes Paar in
         * beide Richtungen. Der Wert eines Eintrags traegt die beiden Texte
         * selbst - so muss beim Auswaehlen nichts nachgeschlagen werden.
         */
        function zuordnungEintraege() {
            var aus = [
                { wert: 'keine', label: t('zuordnung_keine'), a: '', e: '' },
                { wert: 'eigene', label: t('zuordnung_eigene'), a: null, e: null }
            ];
            PAARE.forEach(function (p, i) {
                var w1 = t(p[0]);
                var w2 = t(p[1]);
                aus.push({ wert: 'p' + i + 'a', label: '0:' + w1 + ' | 1:' + w2, a: w1, e: w2 });
                aus.push({ wert: 'p' + i + 'b', label: '1:' + w1 + ' | 0:' + w2, a: w2, e: w1 });
            });
            return aus;
        }

        function optionenSetzen(sel, liste) {
            if (!sel) { return; }
            var alt = sel.value;
            sel.innerHTML = '';
            liste.forEach(function (e) {
                var o = doc.createElement('option');
                o.value = e.ziel;
                // textContent, nie innerHTML: Ein Bausteinname ist
                // Kundenbestand.
                o.textContent = e.label;
                sel.appendChild(o);
            });
            // Die bisherige Auswahl halten, wenn es sie noch gibt - sonst
            // sprang beim Fuellen jedes Mal auf den ersten Eintrag.
            if (alt) { sel.value = alt; }
        }

        function schluesselOptionen(sel, schluessel, praefix) {
            if (!sel) { return; }
            var alt = sel.value;
            sel.innerHTML = '';
            schluessel.forEach(function (k) {
                var o = doc.createElement('option');
                o.value = k;
                o.textContent = (k === '' && praefix === 'zoom_') ? t('zoom_alles') : t(praefix + k);
                sel.appendChild(o);
            });
            if (alt) { sel.value = alt; }
        }

        // Die Arten in Gruppen (Popup-Redesign, grosse Auswahllisten
        // unterteilt): Werte, Beschriftung, Links.
        var ART_GRUPPEN = [
            ['art_gruppe_werte', ['wert', 'system']],
            ['art_gruppe_beschriftung', ['text', 'form']],
            ['art_gruppe_links', ['weblink', 'schemalink', 'dashlink']]
        ];
        function artGruppen(sel) {
            if (!sel) { return; }
            var alt = sel.value;
            sel.innerHTML = '';
            ART_GRUPPEN.forEach(function (g) {
                var og = doc.createElement('optgroup');
                og.label = t(g[0]);
                g[1].forEach(function (k) {
                    var o = doc.createElement('option');
                    o.value = k;
                    o.textContent = t('art_' + k);
                    og.appendChild(o);
                });
                sel.appendChild(og);
            });
            if (alt) { sel.value = alt; }
        }

        function wert(name) { var f = feld(name); return f ? f.value : ''; }
        function haken(name) { var f = feld(name); return f ? f.checked : false; }
        function setzeFeld(name, v) { var f = feld(name); if (f) { f.value = v; } }
        function setzeHaken(name, v) { var f = feld(name); if (f) { f.checked = v; } }

        /**
         * Fett und Kursiv sind Umschaltknoepfe, keine Kaestchen - der
         * Zustand steht in aria-pressed. Das ist nicht nur Beiwerk fuer
         * Screenreader: Es ist der EINE Ort, an dem er steht, und die
         * CSS-Regel haengt ebenfalls daran.
         */
        function knopfAn(name) {
            var b = feld(name);
            return b ? b.getAttribute('aria-pressed') === 'true' : false;
        }
        function setzeKnopf(name, an) {
            var b = feld(name);
            if (b) { b.setAttribute('aria-pressed', an ? 'true' : 'false'); }
        }
        /**
         * Eine Formularzeile zeigen oder verstecken - UND ihren Hilfetext
         * gleich mit.
         *
         * Der Hilfetext ist ein GESCHWISTER des Labels (nur so rueckt ihn
         * die Regel ".fm-form-label + .fm-form-help" unter das Feld ein) und
         * traegt kein eigenes data-Attribut. Ohne diesen Schritt blieb er
         * stehen, waehrend sein Feld verschwand - und stand dann unter einem
         * FREMDEN Feld: Bei einem Text-Element erschien so der Hinweis "Muss
         * mit http:// beginnen" unter der Beschriftung (Nutzermeldung
         * 2026-09-27).
         *
         * Automatisch statt je Zeile von Hand: Das hier vergisst man beim
         * naechsten neuen Feld garantiert.
         */
        function zeigZeile(name, an) {
            var z = feld(name);
            if (!z) { return; }
            z.hidden = !an;
            var naechst = z.nextElementSibling;
            if (naechst && naechst.classList.contains('fm-form-help')) {
                naechst.hidden = !an;
            }
        }

        function aktuelleArt() { return wert('e-art') || 'wert'; }
        function istDatenArt(art) { return art === 'wert' || art === 'system'; }

        /** Was im Popup gerade als ziel gilt - je nach Art ein anderes Feld. */
        function zielAusFeldern(art) {
            if (art === 'wert' || art === 'system') { return wert('e-quelle'); }
            if (art === 'text') { return wert('e-text'); }
            if (art === 'weblink') { return wert('e-url'); }
            if (art === 'schemalink' || art === 'dashlink') { return wert('e-sprung'); }
            return '';
        }

        /**
         * Die Vorschau: dieselbe Box wie auf der Flaeche, mit demselben Text
         * und demselben Stil. Sie rechnet NICHT selbst - der Text entsteht
         * aus vorschauDaten (dem Live-Wert vom Server) durch dieselbe
         * Funktion wie auf der Flaeche.
         */
        function vorschauZeichnen() {
            var box = feld('el-vorschau');
            var txt = feld('el-vorschau-text');
            if (!box || !txt) { return; }
            var art = aktuelleArt();

            // Bei "Bei 0" / "Bei 1" im Reiter Symbol zeigt die Vorschau
            // DIESEN Zustand statt des aktuellen Messwerts - sonst saehe man
            // das gerade gewaehlte Symbol nur, wenn die Anlage zufaellig in
            // diesem Zustand steht.
            var simuliert = art === 'wert' && (symSlot === '0' || symSlot === '1');
            var zustand = simuliert ? Number(symSlot)
                : ((vorschauDaten && vorschauDaten.status === 'ok') ? vorschauDaten.zustand : null);

            var inhalt;
            if (istDatenArt(art)) {
                // wertText() liest die Beschriftung aus einem Element -
                // hier ein Stellvertreter mit demselben Attribut.
                box.setAttribute('data-beschriftung', wert('e-beschriftung'));
                var d = vorschauDaten;
                if (simuliert) {
                    // Dieselbe Entscheidung wie SchemaDaten::anzeige(): ein
                    // zugeordneter Text ohne Einheit, sonst die Zahl.
                    var zt = wert('e-zu' + symSlot).trim();
                    d = {
                        status: 'ok', text: zt || null, wert: zt ? null : zustand,
                        einheit: zt ? '' : ((vorschauDaten && vorschauDaten.einheit) || '')
                    };
                }
                // Ohne gewaehlte Quelle gibt es nichts, was "fehlen" koennte.
                inhalt = (!simuliert && !zielAusFeldern(art)) ? t('quelle_waehlen') : wertText(box, d);
            } else if (art === 'text') {
                inhalt = wert('e-text');
            } else if (art === 'form') {
                inhalt = '';
            } else {
                inhalt = wert('e-beschriftung') || zielAusFeldern(art);
            }
            var sym = (art === 'form' || !symStand) ? null : Geo.symbolWirksam(symStand, zustand);
            inhaltZeichnen(txt, inhalt, sym, symStand ? symStand.pos : 'vorn');
            var marke = feld('el-vorschau-zustand');
            if (marke) { marke.textContent = simuliert ? t('icon_vorschau_zustand').replace('%s', symSlot) : ''; }

            // Stil unmittelbar aus den Feldern - ohne Serveraufruf, damit
            // jede Aenderung sofort sichtbar ist.
            var pt = Geo.begrenzen(zahl(wert('e-pt'), 12), 6, 200);
            box.style.fontSize = (pt * 96 / 72) + 'px';
            box.style.fontWeight = knopfAn('e-fett') ? '700' : '400';
            box.style.fontStyle = knopfAn('e-kursiv') ? 'italic' : 'normal';
            box.style.color = wert('e-schrift-farbe') || '';
            box.style.background = rgba(wert('e-bg-farbe'), zahl(wert('e-bg-alpha'), 100));
            if (haken('e-rahmen')) {
                box.style.border = '';
                box.style.borderColor = wert('e-rahmen-farbe') || '';
            } else {
                box.style.border = 'none';
            }
            // Die Vorschau zeigt das Element ABSICHTLICH ungedreht
            // (Nutzerwunsch 2026-09-27): Sie soll zeigen, was darin steht -
            // eine gedrehte Box in einem kleinen Kasten ist schwerer zu
            // lesen und sagt ueber Text, Farbe und Groesse nichts aus, was
            // die ungedrehte nicht auch sagt. Die Drehung sieht man auf der
            // Flaeche.
            box.style.transform = '';
        }

        /**
         * Der dreiwertige Zustand der Einheit, genau wie in den Charts:
         * null = die automatisch erkannte, '' = ausdruecklich keine, sonst
         * die eigene. Ein leeres Feld ist NICHT dasselbe wie der gesetzte
         * Schalter.
         */
        function einheitAusFeldern() {
            var k = feld('e-einheit-keine');
            if (k && k.checked) { return ''; }
            var v = wert('e-einheit').trim();
            return v === '' ? null : v;
        }

        /**
         * Den Live-Wert der gewaehlten Quelle holen und die Vorschau
         * nachziehen. Nur bei einer Datenart und nur mit einem Ziel - sonst
         * gaebe es nichts abzufragen.
         */
        function vorschauWertHolen() {
            var art = aktuelleArt();
            var ziel = zielAusFeldern(art);
            if (!istDatenArt(art) || !ziel) {
                vorschauDaten = null;
                vorschauZeichnen();
                return;
            }
            api('quelle_wert', {
                id: schemaId, art: art, ziel: ziel,
                msno_quelle: parseInt(wert('e-geraet'), 10) || 0,
                stufe: wert('e-stufe') || 'fein',
                zoom: wert('e-zoom'),
                einheit: einheitAusFeldern(),
                zu_0: wert('e-zu0'),
                zu_1: wert('e-zu1')
            }).then(function (res) {
                vorschauDaten = (res && res.ok && res.data) ? res.data.wert : null;
                // Die automatisch erkannte Einheit steht als PLATZHALTER im
                // Feld, nicht als Inhalt: Als Inhalt machte ein Klick auf
                // Uebernehmen aus einer geerbten Einheit eine feste.
                var f = feld('e-einheit');
                if (f) {
                    f.placeholder = (res && res.ok && res.data && res.data.einheit_auto)
                        ? res.data.einheit_auto : '';
                }
                vorschauZeichnen();
            });
        }

        /**
         * Nur Geraete mit Quellen dieser Art (ein LoxBerry hat keine
         * Systemwerte: die Quelle blieb leer). Das gewaehlte bleibt stehen,
         * auch ohne Quellen - ein bestehendes Element zeigt sonst ein
         * fremdes Geraet statt "Quelle fehlt".
         */
        function geraeteFuellen() {
            var art = aktuelleArt();
            var sel = feld('e-geraet');
            if (!sel || !istDatenArt(art)) { return; }
            var gewaehlt = bearbeitetes ? sel.value : '';
            var liste = ((quellen && quellen.geraete) || []).filter(function (g) {
                return ((g[art] || []).length > 0) || String(g.msno) === gewaehlt;
            });
            optionenSetzen(sel, liste.map(function (g) {
                return { ziel: String(g.msno), label: g.name };
            }));
            // Ein neues Element steht sonst auf einem Geraet, das es nicht
            // mehr in der Liste gibt (leere Auswahl).
            if (sel.selectedIndex < 0 && liste.length) { sel.value = String(liste[0].msno); }
        }

        function quelleFuellen() {
            var art = aktuelleArt();
            if (!istDatenArt(art)) { return; }
            var ms = parseInt(wert('e-geraet'), 10);
            var g = ((quellen && quellen.geraete) || []).filter(function (x) { return x.msno === ms; })[0];
            optionenSetzen(feld('e-quelle'), (g && g[art]) || []);
        }

        function felderZeigen() {
            var art = aktuelleArt();
            var datenArt = istDatenArt(art);
            zeigZeile('e-zeile-geraet', datenArt);
            zeigZeile('e-zeile-quelle', datenArt);
            // Die Beschriftung wirkt nur, wo sie etwas anzeigt: als Vorsatz
            // vor einem Wert oder als sichtbarer Linktext. Ein Text-Element
            // traegt seinen Inhalt im Feld "Text", eine Flaeche hat keinen.
            zeigZeile('e-zeile-beschriftung', art !== 'text' && art !== 'form');
            zeigZeile('e-zeile-text', art === 'text');
            zeigZeile('e-zeile-url', art === 'weblink');
            zeigZeile('e-zeile-sprung', art === 'schemalink' || art === 'dashlink');
            // Eine Einheit hat NUR ein Systemwert (Nutzerkorrektur
            // 2026-09-27). Ein Text, ein Link oder eine Flaeche hat keine,
            // und beim Geraetewert steht sie fest im Katalog der
            // Systemkennzahlen.
            zeigZeile('e-zeile-einheit', art === 'wert');
            zeigZeile('e-zeile-einheit-keine', art === 'wert');
            // NUR beim Systemwert (Nutzerwunsch 2026-09-27), nicht beim
            // Geraetewert: Eine Kennzahl wie CPU-Auslastung wird nie 0 oder
            // 1 im Sinne eines Schaltzustands.
            zeigZeile('e-zeile-zuordnung', art === 'wert');
            zeigZeile('e-zeile-stufe', datenArt);
            zeigZeile('e-zeile-zoom', datenArt);
            // Eine Form hat keinen Inhalt, vor den ein Symbol treten koennte
            // - der Reiter verschwindet, und stand er offen, geht es zurueck
            // auf "Inhalt". Symbole je Zustand nur beim Systemwert, wie die
            // Wertzuordnung.
            var symReiter = doc.querySelector('[data-pop-reiter="se:symbol"]');
            if (symReiter) {
                symReiter.hidden = (art === 'form');
                if (art === 'form' && symReiter.getAttribute('aria-selected') === 'true' && global.FMPopup) {
                    var inhaltReiter = doc.querySelector('[data-pop-reiter="se:inhalt"]');
                    if (inhaltReiter) { global.FMPopup.reiterZeigen(inhaltReiter); }
                }
            }
            zeigZeile('e-zeile-icon-slot', art === 'wert');
            if (art !== 'wert') { symSlot = 'std'; }
            if (symStand) { symAlles(); }
            if (datenArt) { geraeteFuellen(); quelleFuellen(); }
            if (art === 'schemalink' || art === 'dashlink') {
                optionenSetzen(feld('e-sprung'),
                    ((quellen && (art === 'schemalink' ? quellen.schemata : quellen.dashboards)) || []));
            }
        }

        /**
         * Das Popup oeffnen - fuer ein bestehendes Element ($el) oder fuer
         * ein neues ($el null).
         */
        function elementPopupOeffnen(el) {
            bearbeitetes = el;
            vorschauDaten = null;
            popupFehler('el-fehler', '');
            // Eine frische Kopie des Stands: Aenderungen im Reiter wirken
            // erst beim Uebernehmen, ein Schliessen verwirft sie.
            symStand = el ? symbolStandVon(el)
                : { icon: null, fill: false, farbe: null, pos: 'vorn', zustand: null };
            symSlot = 'std';
            symSuche = '';
            setzeFeld('e-icon-suche', '');

            quellenHolen().then(function (q) {
                artGruppen(feld('e-art'));
                var ersterReiter = doc.querySelector('[data-pop-reiter="se:inhalt"]');
                if (ersterReiter && window.FMPopup) { window.FMPopup.reiterZeigen(ersterReiter); }
                schluesselOptionen(feld('e-stufe'), STUFEN, 'stufe_');
                schluesselOptionen(feld('e-zoom'), ZOOMS, 'zoom_');
                optionenSetzen(feld('e-geraet'), (q.geraete || []).map(function (g) {
                    return { ziel: String(g.msno), label: g.name };
                }));

                if (el) {
                    setzeFeld('e-art', el.getAttribute('data-art'));
                    setzeFeld('e-geraet', el.getAttribute('data-msno'));
                    setzeFeld('e-beschriftung', el.getAttribute('data-beschriftung') || '');
                    // null (nicht gesetzt) = automatisch, '' = keine,
                    // sonst die eigene - aus den beiden Attributen
                    // zurueckgelesen.
                    var eGesetzt = el.getAttribute('data-einheit-gesetzt') === '1';
                    var eWert = el.getAttribute('data-einheit') || '';
                    setzeFeld('e-einheit', eGesetzt ? eWert : '');
                    setzeHaken('e-einheit-keine', eGesetzt && eWert === '');
                    setzeFeld('e-pt', String(Math.round(zahl(el.getAttribute('data-pt'), 12))));
                    setzeFeld('e-rot', el.getAttribute('data-rot') || '0');
                    setzeFeld('e-z', el.getAttribute('data-z') || '0');
                    setzeFeld('e-schrift-farbe', el.getAttribute('data-schrift-farbe') || '#000000');
                    setzeFeld('e-bg-farbe', el.getAttribute('data-bg-farbe') || '#FFFFFF');
                    setzeFeld('e-rahmen-farbe', el.getAttribute('data-rahmen-farbe') || '#000000');
                    setzeFeld('e-bg-alpha', String(Math.round(zahl(el.getAttribute('data-bg-alpha'), 100))));
                    setzeHaken('e-rahmen', el.getAttribute('data-rahmen') === '1');
                    setzeKnopf('e-fett', el.getAttribute('data-fett') === '1');
                    setzeKnopf('e-kursiv', el.getAttribute('data-kursiv') === '1');
                    setzeFeld('e-zu0', el.getAttribute('data-zu0') || '');
                    setzeFeld('e-zu1', el.getAttribute('data-zu1') || '');
                    zuordnungWaehlen(el.getAttribute('data-zu0') || '',
                                     el.getAttribute('data-zu1') || '');
                    setzeFeld('e-stufe', el.getAttribute('data-stufe') || 'fein');
                    setzeFeld('e-zoom', el.getAttribute('data-zoom') || '');
                    var art = el.getAttribute('data-art');
                    felderZeigen();
                    if (art === 'text') { setzeFeld('e-text', el.getAttribute('data-ziel') || ''); }
                    if (art === 'weblink') { setzeFeld('e-url', el.getAttribute('data-ziel') || ''); }
                    if (art === 'schemalink' || art === 'dashlink') {
                        setzeFeld('e-sprung', el.getAttribute('data-ziel') || '');
                    }
                    if (istDatenArt(art)) { setzeFeld('e-quelle', el.getAttribute('data-ziel') || ''); }
                } else {
                    // Vorgaben eines frischen Elements - dieselben Werte,
                    // mit denen es gleich angelegt wird.
                    setzeFeld('e-art', 'wert');
                    setzeFeld('e-beschriftung', '');
                    setzeFeld('e-text', '');
                    setzeFeld('e-url', '');
                    setzeFeld('e-einheit', '');
                    setzeHaken('e-einheit-keine', false);
                    setzeFeld('e-pt', '12');
                    setzeFeld('e-rot', '0');
                    setzeFeld('e-z', String(Geo.naechstesZ(elemente().map(function (x) {
                        return { z: parseInt(x.getAttribute('data-z'), 10) || 0 };
                    }), Z_MAX)));
                    setzeFeld('e-schrift-farbe', '#000000');
                    setzeFeld('e-bg-farbe', '#FFFFFF');
                    setzeFeld('e-rahmen-farbe', '#000000');
                    setzeFeld('e-bg-alpha', '100');
                    setzeHaken('e-rahmen', true);
                    setzeKnopf('e-fett', false);
                    setzeKnopf('e-kursiv', false);
                    setzeFeld('e-zu0', '');
                    setzeFeld('e-zu1', '');
                    zuordnungWaehlen('', '');
                    setzeFeld('e-stufe', 'fein');
                    setzeFeld('e-zoom', '');
                    if (schemaMsno !== null) { setzeFeld('e-geraet', String(schemaMsno)); }
                    felderZeigen();
                }
                rahmenfarbeSperren();
                einheitFeldSperren();
                // Die Schieber uebernehmen den Stand der Felder - sonst
                // stuenden sie beim Oeffnen auf ihrem Vorgabewert und
                // sprangen beim ersten Anfassen.
                ['e-bg-alpha', 'e-rot', 'e-z'].forEach(function (n) {
                    var sch = feld(n + '-schieber');
                    var ein = feld(n);
                    if (sch && ein) { sch.value = ein.value; }
                });
                vorschauZeichnen();
                vorschauWertHolen();
                if (elModal) { elModal.hidden = false; }
            });
        }

        // Jede Aenderung an der Darstellung wirkt sofort in der Vorschau -
        // ohne Serveraufruf. Nur ein Wechsel der QUELLE holt einen neuen
        // Wert.
        // Fett und Kursiv: Umschaltknoepfe statt Kaestchen.
        ['e-fett', 'e-kursiv'].forEach(function (n) {
            var b = feld(n);
            if (b) {
                b.addEventListener('click', function () {
                    setzeKnopf(n, !knopfAn(n));
                    vorschauZeichnen();
                });
            }
        });

        ['e-beschriftung', 'e-text', 'e-pt', 'e-rot', 'e-schrift-farbe', 'e-bg-farbe',
         'e-bg-alpha', 'e-rahmen-farbe', 'e-rahmen', 'e-z'].forEach(function (n) {
            var f = feld(n);
            if (f) {
                f.addEventListener('input', vorschauZeichnen);
                f.addEventListener('change', vorschauZeichnen);
            }
        });
        ['e-einheit', 'e-zu0', 'e-zu1'].forEach(function (n) {
            var f = feld(n);
            // Einheit und Wertzuordnung entscheidet der SERVER (welcher
            // Text bei 0 und 1 erscheint, welche Einheit gilt) - deshalb
            // hier ein neuer Abruf statt eines Nachbaus im Browser.
            if (f) { f.addEventListener('change', vorschauWertHolen); }
        });
        ['e-quelle', 'e-stufe', 'e-zoom', 'e-sprung', 'e-url'].forEach(function (n) {
            var f = feld(n);
            if (f) { f.addEventListener('change', function () { vorschauWertHolen(); }); }
        });
        /**
         * Zahlenfeld und Schieber halten denselben Wert. Beide Richtungen,
         * und beide begrenzen auf die Spanne, die im Markup steht - so gibt
         * es genau EINE Quelle fuer die Grenzen, und ein getippter Wert
         * ausserhalb wird nicht erst beim Speichern abgewiesen.
         */
        function schieberKoppeln(name) {
            var eingabe = feld(name);
            var schieber = feld(name + '-schieber');
            if (!eingabe || !schieber) { return; }
            var min = zahl(eingabe.getAttribute('data-min'), 0);
            var max = zahl(eingabe.getAttribute('data-max'), 100);
            eingabe.addEventListener('input', function () {
                var v = parseInt(eingabe.value, 10);
                if (!isNaN(v)) { schieber.value = String(Geo.begrenzen(v, min, max)); }
                vorschauZeichnen();
            });
            eingabe.addEventListener('change', function () {
                var v = Math.round(Geo.begrenzen(zahl(eingabe.value, min), min, max));
                eingabe.value = String(v);
                schieber.value = String(v);
                vorschauZeichnen();
            });
            schieber.addEventListener('input', function () {
                eingabe.value = schieber.value;
                vorschauZeichnen();
            });
        }
        ['e-bg-alpha', 'e-rot', 'e-z'].forEach(schieberKoppeln);

        /**
         * Die eigene Auswahlliste der Schriftgroesse. <datalist> liess sich
         * je nach Browser nicht oeffnen (Nutzermeldung 2026-09-27) - ein
         * eigener Knopf mit eigener Liste verhaelt sich ueberall gleich.
         */
        (function () {
            var eingabe = feld('e-pt');
            var knopf = feld('e-pt-auf');
            var liste = feld('e-pt-liste');
            if (!eingabe || !knopf || !liste) { return; }

            function zu() {
                liste.hidden = true;
                knopf.setAttribute('aria-expanded', 'false');
            }
            function auf() {
                liste.hidden = false;
                knopf.setAttribute('aria-expanded', 'true');
            }
            knopf.addEventListener('click', function (ev) {
                ev.stopPropagation();
                if (liste.hidden) { auf(); } else { zu(); }
            });
            Array.prototype.forEach.call(liste.querySelectorAll('.fm-groesse-eintrag'),
                function (b) {
                    b.addEventListener('click', function () {
                        eingabe.value = b.getAttribute('data-groesse');
                        zu();
                        vorschauZeichnen();
                    });
                });
            // Ein Klick daneben schliesst die Liste. Am Popup, nicht am
            // Dokument: Sie lebt nur, solange das Popup offen ist, und ein
            // Listener am Dokument bliebe darueber hinaus bestehen.
            if (elModal) {
                elModal.addEventListener('click', function (ev) {
                    if (!ev.target.closest || !ev.target.closest('.fm-groesse-feld')) { zu(); }
                });
            }
        }());

        /**
         * Ein gesetzter Schalter und ein gefuelltes Feld widersprechen
         * sich; statt beim Uebernehmen zu entscheiden, welches gilt, wird
         * das Feld gesperrt und geleert. Wort fuer Wort das Verhalten des
         * Zahnrad-Popups der Charts (charts-view.js).
         */
        function einheitFeldSperren() {
            var f = feld('e-einheit');
            var k = feld('e-einheit-keine');
            if (!f || !k) { return; }
            f.disabled = k.checked;
            if (k.checked) { f.value = ''; }
        }
        if (feld('e-einheit-keine')) {
            feld('e-einheit-keine').addEventListener('change', function () {
                einheitFeldSperren();
                vorschauWertHolen();
            });
        }

        /**
         * Ohne Rahmen ist die Rahmenfarbe wirkungslos (Nutzerwunsch
         * 2026-09-27) - ein bedienbares Feld, das nichts bewirkt, ist die
         * schlimmere Variante von beidem. Dieselbe Ueberlegung wie bei den
         * Zuordnungsfeldern.
         */
        function rahmenfarbeSperren() {
            var f = feld('e-rahmen-farbe');
            if (f) { f.disabled = !haken('e-rahmen'); }
        }
        if (feld('e-rahmen')) {
            feld('e-rahmen').addEventListener('change', function () {
                rahmenfarbeSperren();
                einheitFeldSperren();
                vorschauZeichnen();
            });
        }

        if (feld('e-art')) {
            feld('e-art').addEventListener('change', function () {
                felderZeigen();
                vorschauWertHolen();
            });
        }
        if (feld('e-geraet')) {
            feld('e-geraet').addEventListener('change', function () {
                quelleFuellen();
                vorschauWertHolen();
            });
        }
        /**
         * Die beiden Textfelder sind nur bei "Eigene" frei. Eine Auswahl im
         * Dropdown GILT - ein daneben editierbares Feld, das nichts
         * bewirkt, waere die schlimmere Variante von beidem.
         */
        function zuordnungFelderSperren(eigene) {
            var f0 = feld('e-zu0');
            var f1 = feld('e-zu1');
            if (f0) { f0.disabled = !eigene; }
            if (f1) { f1.disabled = !eigene; }
        }

        /**
         * Welcher Dropdown-Eintrag passt zu den gespeicherten Texten? Leer
         * heisst "Keine", ein bekanntes Paar seine Richtung, alles andere
         * "Eigene".
         */
        function zuordnungWaehlen(zu0, zu1) {
            var sel = feld('e-zu-vorschlag');
            if (!sel) { return; }
            var gefunden = 'eigene';
            if (!zu0 && !zu1) {
                gefunden = 'keine';
            } else {
                zuordnungEintraege().forEach(function (e) {
                    if (e.a !== null && e.a === zu0 && e.e === zu1) { gefunden = e.wert; }
                });
            }
            sel.value = gefunden;
            zuordnungFelderSperren(gefunden === 'eigene');
        }

        if (feld('e-zu-vorschlag')) {
            var zuSel = feld('e-zu-vorschlag');
            zuordnungEintraege().forEach(function (e) {
                var o = doc.createElement('option');
                o.value = e.wert;
                o.textContent = e.label;
                zuSel.appendChild(o);
            });
            zuSel.addEventListener('change', function () {
                var gewaehlt = null;
                zuordnungEintraege().forEach(function (e) {
                    if (e.wert === zuSel.value) { gewaehlt = e; }
                });
                if (!gewaehlt) { return; }
                if (gewaehlt.wert === 'eigene') {
                    // Die bisherigen Texte bleiben stehen - sie sind der
                    // Ausgangspunkt fuer die eigene Fassung.
                    zuordnungFelderSperren(true);
                } else {
                    setzeFeld('e-zu0', gewaehlt.a);
                    setzeFeld('e-zu1', gewaehlt.e);
                    zuordnungFelderSperren(false);
                }
                vorschauWertHolen();
            });
        }

        if (knopfHinzu) {
            knopfHinzu.addEventListener('click', function () {
                if (elemente().length >= maxElemente) {
                    meldungZeigen(t('fehler_zuviele'), true);
                    return;
                }
                elementPopupOeffnen(null);
            });
        }

        // --- Reiter "Symbol" ---
        //
        // Der Katalog kommt beim ersten Oeffnen des Reiters (aktion
        // "icons") und bleibt fuer die Sitzung der Seite im Speicher. Die
        // Kacheln tragen ihren Pfad selbst; in den Vorrat der Seite kommt
        // nur, was tatsaechlich gewaehlt wird.

        function katalogHolen() {
            if (katalog) { return Promise.resolve(katalog); }
            return api('icons', {}).then(function (res) {
                if (!res || !res.ok || !res.data || !res.data.icons) { throw new Error('icons'); }
                katalog = res.data;
                katalog.icons.forEach(function (k) { katalogNach[k.n] = k; });
                return katalog;
            });
        }

        /** Der gerade bearbeitete Zustand: {icon, fill, farbe}. */
        function symSlotStand() {
            if (symSlot === 'std') { return symStand; }
            return (symStand.zustand && symStand.zustand[symSlot]) || { icon: null, fill: false, farbe: null };
        }

        /**
         * Aenderungen am gerade bearbeiteten Zustand. Bei 0 und 1 heisst
         * "kein Symbol" "wie Standard" - der Eintrag faellt dann ganz weg,
         * statt mit icon null stehen zu bleiben (Schema::iconZustandGueltig).
         */
        function symSlotAendern(werte) {
            if (symSlot === 'std') {
                Object.keys(werte).forEach(function (k) { symStand[k] = werte[k]; });
                return;
            }
            var z = symStand.zustand || {};
            var alt = z[symSlot] || { icon: null, fill: false, farbe: null };
            var neu = {
                icon: ('icon' in werte) ? werte.icon : alt.icon,
                fill: ('fill' in werte) ? werte.fill : alt.fill,
                farbe: ('farbe' in werte) ? werte.farbe : alt.farbe
            };
            if (neu.icon) { z[symSlot] = neu; } else { delete z[symSlot]; }
            symStand.zustand = Object.keys(z).length ? z : null;
        }

        function svgPfad(pfad) {
            var s = doc.createElementNS(SVG_NS, 'svg');
            s.setAttribute('viewBox', katalog.viewbox);
            s.setAttribute('aria-hidden', 'true');
            s.setAttribute('focusable', 'false');
            var p = doc.createElementNS(SVG_NS, 'path');
            p.setAttribute('d', pfad);
            s.appendChild(p);
            return s;
        }

        /** Das Bild der ersten Kachel: durchgestrichener Kreis bzw. Rueckpfeil ("wie Standard"). */
        function leerSymbol(standard) {
            var s = doc.createElementNS(SVG_NS, 'svg');
            s.setAttribute('viewBox', '0 0 24 24');
            s.setAttribute('aria-hidden', 'true');
            s.setAttribute('focusable', 'false');
            (standard ? ['M12 4a8 8 0 1 0 0 16a8 8 0 1 0 0-16z', 'm6.5 17.5 11-11']
                      : ['M9 7 4 12l5 5', 'M4 12h11a5 5 0 0 1 5 5v1']).forEach(function (d) {
                var p = doc.createElementNS(SVG_NS, 'path');
                p.setAttribute('d', d);
                s.appendChild(p);
            });
            return s;
        }

        function leeren(el) { while (el.firstChild) { el.removeChild(el.firstChild); } }

        function symGruppenZeichnen() {
            var box = feld('e-icon-gruppen');
            if (!box || !katalog) { return; }
            leeren(box);
            [{ key: 'alle', name: t('icon_gruppe_alle') }].concat(katalog.gruppen).forEach(function (g) {
                var b = doc.createElement('button');
                b.type = 'button';
                b.className = 'fm-icon-gruppe';
                b.setAttribute('data-gruppe', g.key);
                b.setAttribute('aria-pressed', g.key === symGruppe ? 'true' : 'false');
                b.textContent = g.name;
                box.appendChild(b);
            });
        }

        function symTrifft(k, q) {
            if (!q) { return true; }
            q = q.toLowerCase();
            return k.name.toLowerCase().indexOf(q) >= 0 || k.alt.toLowerCase().indexOf(q) >= 0
                || k.n.replace(/_/g, ' ').indexOf(q) >= 0;
        }

        function symRasterZeichnen() {
            var r = feld('e-icon-raster');
            var gew = feld('e-icon-gewaehlt');
            if (!r) { return; }
            leeren(r);
            if (!katalog) {
                var p = doc.createElement('p');
                p.className = 'fm-icon-raster-leer';
                p.textContent = t('icon_laden');
                r.appendChild(p);
                if (gew) { gew.textContent = ''; }
                return;
            }
            var c = symSlotStand();
            if (!symSuche) {
                var leerText = t(symSlot === 'std' ? 'icon_kein' : 'icon_wie_standard');
                var lb = doc.createElement('button');
                lb.type = 'button';
                lb.className = 'fm-icon-kachel fm-icon-kachel-leer';
                lb.setAttribute('role', 'option');
                lb.setAttribute('data-icon', '');
                lb.setAttribute('title', leerText);
                lb.setAttribute('aria-label', leerText);
                lb.setAttribute('aria-pressed', c.icon ? 'false' : 'true');
                lb.appendChild(leerSymbol(symSlot === 'std'));
                r.appendChild(lb);
            }
            var liste = katalog.icons.filter(function (k) {
                return (symGruppe === 'alle' || k.g === symGruppe) && symTrifft(k, symSuche);
            });
            liste.forEach(function (k) {
                var b = doc.createElement('button');
                b.type = 'button';
                b.className = 'fm-icon-kachel';
                b.setAttribute('role', 'option');
                b.setAttribute('data-icon', k.n);
                b.setAttribute('title', k.name);
                b.setAttribute('aria-label', k.name);
                b.setAttribute('aria-pressed', c.icon === k.n ? 'true' : 'false');
                b.appendChild(svgPfad(c.fill ? k.pf : k.p));
                r.appendChild(b);
            });
            if (!liste.length) {
                var n = doc.createElement('p');
                n.className = 'fm-icon-raster-leer';
                n.textContent = t('icon_nichts_gefunden');
                r.appendChild(n);
            }
            if (gew) {
                gew.textContent = c.icon
                    ? t('icon_gewaehlt').replace('%s', katalogNach[c.icon] ? katalogNach[c.icon].name : c.icon)
                    : t(symSlot === 'std' ? 'icon_keins_gewaehlt' : 'icon_zustand_leer');
            }
        }

        /**
         * "Symbol fuer": Standard, Bei 0, Bei 1 - jeder Knopf mit dem
         * Symbol, das in diesem Zustand gilt, und dem zugeordneten Text aus
         * dem Reiter "Inhalt" (wer "Bei 1 · Offen" liest, muss nicht
         * nachsehen, was 1 war).
         */
        function symSlotsZeichnen() {
            var box = feld('e-icon-slots');
            if (!box) { return; }
            leeren(box);
            if (aktuelleArt() !== 'wert') { return; }
            [['std', t('icon_standard')], ['0', t('icon_bei_0')], ['1', t('icon_bei_1')]].forEach(function (s) {
                var zt = s[0] === 'std' ? '' : wert('e-zu' + s[0]).trim();
                var b = doc.createElement('button');
                b.type = 'button';
                b.setAttribute('data-slot', s[0]);
                b.setAttribute('aria-pressed', symSlot === s[0] ? 'true' : 'false');
                var sym = s[0] === 'std' ? Geo.symbolWirksam(symStand, null)
                    : (symStand.zustand && symStand.zustand[s[0]] ? Geo.symbolWirksam(symStand, Number(s[0])) : null);
                if (sym) {
                    b.appendChild(symbolKnoten(sym, 'fm-icon-slot-bild'));
                } else {
                    var leer = doc.createElement('span');
                    leer.className = 'fm-icon-slot-leer';
                    leer.setAttribute('aria-hidden', 'true');
                    b.appendChild(leer);
                }
                var l = doc.createElement('span');
                l.textContent = s[1] + (zt ? ' · ' + zt : '');
                b.appendChild(l);
                box.appendChild(b);
            });
        }

        /** Position, Fuellung und Farbe auf den gerade bearbeiteten Zustand abgleichen. */
        function symSteuerAbgleichen() {
            var c = symSlotStand();
            var irgendeins = !!(symStand.icon || symStand.zustand);
            if (global.FMPopup && elModal) { global.FMPopup.segmentSetzen(elModal, 'fm-se-icon-pos', symStand.pos); }
            Array.prototype.forEach.call(doc.querySelectorAll('[data-pop-segment="fm-se-icon-pos"]'), function (b) {
                b.disabled = !irgendeins;
            });
            setzeHaken('e-icon-fill', !!c.fill);
            setzeHaken('e-icon-eigene', !!c.farbe);
            if (c.farbe) { setzeFeld('e-icon-farbe', c.farbe); }
            if (feld('e-icon-fill')) { feld('e-icon-fill').disabled = !c.icon; }
            if (feld('e-icon-eigene')) { feld('e-icon-eigene').disabled = !c.icon; }
            if (feld('e-icon-farbe')) { feld('e-icon-farbe').disabled = !c.icon || !c.farbe; }
        }

        function symAlles() {
            if (!symStand) { return; }
            symSlotsZeichnen();
            symRasterZeichnen();
            symSteuerAbgleichen();
            vorschauZeichnen();
        }

        (function () {
            var reiterKnopf = doc.querySelector('[data-pop-reiter="se:symbol"]');
            if (reiterKnopf) {
                reiterKnopf.addEventListener('click', function () {
                    katalogHolen().then(function () {
                        symGruppenZeichnen();
                        symAlles();
                    }).catch(function () {
                        var r = feld('e-icon-raster');
                        if (!r) { return; }
                        leeren(r);
                        var p = doc.createElement('p');
                        p.className = 'fm-icon-raster-leer';
                        p.textContent = t('icon_fehler');
                        r.appendChild(p);
                    });
                });
            }
            if (feld('e-icon-suche')) {
                feld('e-icon-suche').addEventListener('input', function () {
                    symSuche = this.value.trim();
                    symRasterZeichnen();
                });
            }
            if (feld('e-icon-gruppen')) {
                feld('e-icon-gruppen').addEventListener('click', function (ev) {
                    var b = ev.target.closest('[data-gruppe]');
                    if (!b) { return; }
                    symGruppe = b.getAttribute('data-gruppe');
                    Array.prototype.forEach.call(this.querySelectorAll('[data-gruppe]'), function (x) {
                        x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
                    });
                    symRasterZeichnen();
                });
            }
            if (feld('e-icon-raster')) {
                feld('e-icon-raster').addEventListener('click', function (ev) {
                    var k = ev.target.closest('.fm-icon-kachel');
                    if (!k || !symStand) { return; }
                    symSlotAendern({ icon: k.getAttribute('data-icon') || null });
                    symAlles();
                });
            }
            if (feld('e-icon-slots')) {
                feld('e-icon-slots').addEventListener('click', function (ev) {
                    var b = ev.target.closest('[data-slot]');
                    if (!b || !symStand) { return; }
                    symSlot = b.getAttribute('data-slot');
                    symAlles();
                });
            }
            if (feld('e-icon-pos')) {
                feld('e-icon-pos').addEventListener('change', function () {
                    if (!symStand) { return; }
                    symStand.pos = this.value === 'hinten' ? 'hinten' : 'vorn';
                    vorschauZeichnen();
                });
            }
            if (feld('e-icon-fill')) {
                feld('e-icon-fill').addEventListener('change', function () {
                    if (!symStand) { return; }
                    symSlotAendern({ fill: this.checked });
                    symAlles();
                });
            }
            if (feld('e-icon-eigene')) {
                feld('e-icon-eigene').addEventListener('change', function () {
                    if (!symStand) { return; }
                    symSlotAendern({ farbe: this.checked ? wert('e-icon-farbe') : null });
                    symAlles();
                });
            }
            if (feld('e-icon-farbe')) {
                feld('e-icon-farbe').addEventListener('input', function () {
                    if (!symStand) { return; }
                    symSlotAendern({ farbe: this.value });
                    symSlotsZeichnen();
                    vorschauZeichnen();
                });
            }
            // Die zugeordneten Texte stehen auf den Knoepfen "Bei 0/1".
            ['e-zu0', 'e-zu1', 'e-zu-vorschlag'].forEach(function (n) {
                var f = feld(n);
                if (f) { f.addEventListener(n === 'e-zu-vorschlag' ? 'change' : 'input', function () { if (symStand) { symSlotsZeichnen(); } }); }
            });
        })();

        /** Die Felder des Popups auf ein Element schreiben. */
        function feldWerteUebernehmen(el) {
            var art = aktuelleArt();
            var datenArt = istDatenArt(art);
            el.setAttribute('data-art', art);
            el.setAttribute('data-ziel', zielAusFeldern(art));
            // Auf der Geraeteebene gilt nur dieses Geraet - der Server lehnt
            // alles andere ab.
            el.setAttribute('data-msno', String(
                schemaMsno !== null ? schemaMsno : (parseInt(wert('e-geraet'), 10) || 0)
            ));
            // Nicht speichern, wo sie nichts bewirkt - ein abgelegter Wert,
            // den niemand liest, wird irgendwann geglaubt.
            var beschriftungWirkt = (art !== 'text' && art !== 'form');
            el.setAttribute('data-beschriftung', beschriftungWirkt ? wert('e-beschriftung') : '');
            // Ganze Punktgroessen (Nutzerwunsch 2026-09-27) - eine halbe
            // Punktgroesse hat auf einem Grundriss keine Bedeutung. Die
            // Spalte ist DECIMAL(5,1), die Nachkommastelle bleibt also 0.
            el.setAttribute('data-pt',
                Math.round(Geo.begrenzen(zahl(wert('e-pt'), 12), 6, 200)).toFixed(1));
            el.setAttribute('data-rot', String(Geo.winkelNormal(zahl(wert('e-rot'), 0))));
            el.setAttribute('data-z',
                String(Math.round(Geo.begrenzen(zahl(wert('e-z'), 0), Z_MIN, Z_MAX))));
            el.setAttribute('data-schrift-farbe', wert('e-schrift-farbe'));
            el.setAttribute('data-bg-farbe', wert('e-bg-farbe'));
            el.setAttribute('data-bg-alpha',
                String(Math.round(Geo.begrenzen(zahl(wert('e-bg-alpha'), 100), 0, 100))));
            el.setAttribute('data-rahmen', haken('e-rahmen') ? '1' : '0');
            el.setAttribute('data-rahmen-farbe', haken('e-rahmen') ? wert('e-rahmen-farbe') : '');
            el.setAttribute('data-fett', knopfAn('e-fett') ? '1' : '0');
            el.setAttribute('data-kursiv', knopfAn('e-kursiv') ? '1' : '0');
            // Symbol: nicht bei einer Form, Symbole je Zustand nur beim
            // Systemwert - ein Wert aus einem ausgeblendeten Reiter waere
            // ein Wert, den niemand gesetzt hat.
            var st = symStand || { icon: null, fill: false, farbe: null, pos: 'vorn', zustand: null };
            var mitSymbol = art !== 'form' && !!st.icon;
            el.setAttribute('data-icon', mitSymbol ? st.icon : '');
            el.setAttribute('data-icon-fill', mitSymbol && st.fill ? '1' : '0');
            el.setAttribute('data-icon-farbe', mitSymbol && st.farbe ? st.farbe : '');
            el.setAttribute('data-icon-pos', st.pos === 'hinten' ? 'hinten' : 'vorn');
            el.setAttribute('data-icon-zustand', (art === 'wert' && st.zustand) ? JSON.stringify(st.zustand) : '');
            if (datenArt) {
                // Eine Einheit gibt es nur beim Systemwert; beim
                // Geraetewert steht sie fest im Katalog.
                var e = (art === 'wert') ? einheitAusFeldern() : null;
                if (e === null) {
                    el.setAttribute('data-einheit', '');
                    el.setAttribute('data-einheit-gesetzt', '0');
                } else {
                    el.setAttribute('data-einheit', e);
                    el.setAttribute('data-einheit-gesetzt', '1');
                }
                // Die Zuordnung gilt nur beim Systemwert - bei einem
                // Geraetewert steht die Zeile gar nicht erst im Popup, und
                // ein Wert aus einem versteckten Feld waere ein Wert, den
                // niemand gesetzt hat.
                el.setAttribute('data-zu0', art === 'wert' ? wert('e-zu0').trim() : '');
                el.setAttribute('data-zu1', art === 'wert' ? wert('e-zu1').trim() : '');
                el.setAttribute('data-stufe', wert('e-stufe') || 'fein');
                el.setAttribute('data-zoom', wert('e-zoom'));
            } else {
                el.setAttribute('data-einheit', '');
                el.setAttribute('data-einheit-gesetzt', '0');
                el.setAttribute('data-zu0', '');
                el.setAttribute('data-zu1', '');
            }
        }

        /** Den angezeigten Text eines Elements aus dem aktuellen Stand setzen. */
        function inhaltNachUebernahme(el) {
            var art = el.getAttribute('data-art');
            if (istDatenArt(art)) {
                // Der Wert steht bereits da - er kam mit der Vorschau
                // (Nutzerwunsch 2026-09-27: sofort anzeigen, nicht erst beim
                // naechsten Takt).
                textSetzen(el, wertText(el, vorschauDaten),
                    (vorschauDaten && vorschauDaten.status === 'ok') ? vorschauDaten.zustand : null);
            } else if (art === 'form') {
                textSetzen(el, '', null);
            } else if (art === 'text') {
                textSetzen(el, el.getAttribute('data-ziel') || '', null);
            } else {
                textSetzen(el, el.getAttribute('data-beschriftung')
                    || el.getAttribute('data-ziel') || '', null);
            }
        }

        function elementNeuAnlegen() {
            var el = doc.createElement('div');
            el.className = 'fm-schema-el';
            el.setAttribute('data-el-id', 'neu-' + Math.random().toString(36).slice(2));
            el.setAttribute('data-x', '40.0000');
            el.setAttribute('data-y', '45.0000');
            el.setAttribute('data-w', '20.0000');
            el.setAttribute('data-h', '8.0000');
            el.setAttribute('data-stufe', 'fein');
            el.setAttribute('data-zoom', '');
            var inhalt = doc.createElement('span');
            inhalt.className = 'fm-schema-el-inhalt';
            el.appendChild(inhalt);
            flaeche.appendChild(el);
            zahnradAnhaengen(el);
            return el;
        }

        if (feld('el-speichern')) {
            feld('el-speichern').addEventListener('click', function () {
                var art = aktuelleArt();
                if (art !== 'form' && zielAusFeldern(art) === '') {
                    popupFehler('el-fehler', t('fehler_element'));
                    return;
                }
                var el = bearbeitetes ? bearbeitetes : elementNeuAnlegen();
                feldWerteUebernehmen(el);
                inhaltNachUebernahme(el);
                stilAnwenden(el);
                if (leerHinweis) { leerHinweis.hidden = true; }
                if (elModal) { elModal.hidden = true; }
                auswaehlen(el);
                ungespeichertSetzen(true);
            });
        }

        // --- Hintergrundbild ---
        //
        // Ablauf (Nutzerwunsch 2026-09-27): Eine gewaehlte Datei zeigt SOFORT
        // eine Vorschau, das Popup bleibt offen, und am Schema aendert sich
        // noch nichts. Erst "Uebernehmen" laedt hoch und aktiviert.
        //
        // Deshalb geht beim Auswaehlen NICHTS zum Server: Die Vorschau
        // entsteht aus der Datei selbst (Objekt-URL). Nur so stimmt "noch
        // nicht aktiv" auch wirklich - ein bereits hochgeladenes Bild, das
        // erst spaeter gilt, braeuchte einen zweiten Zustand in der
        // Datenbank und liesse bei jedem Abbruch eine verwaiste Datei
        // zurueck.
        //
        // Der Preis: Bei einem grossen Bild wartet man beim Uebernehmen,
        // nicht schon beim Auswaehlen.

        var MODI = ['original', 'passend', 'verzerrt'];
        var gewaehlteDatei = null;
        var entfernenGewaehlt = false;
        var objektUrl = null;

        /** Liegt ueberhaupt ein Bild am Schema? Die Flaeche weiss es. */
        function hatBild() {
            return flaeche.querySelector('.fm-schema-bild') !== null;
        }

        function objektUrlFreigeben() {
            if (objektUrl) {
                global.URL.revokeObjectURL(objektUrl);
                objektUrl = null;
            }
        }

        /**
         * Die Vorschau zeigt entweder die frisch gewaehlte Datei oder das
         * bisherige Bild der Flaeche - und wenn es keines gibt, den
         * Platzhalter.
         */
        function vorschauSetzen() {
            var img = feld('bild-vorschau-bild');
            var leer = feld('bild-vorschau-leer');
            if (!img || !leer) { return; }
            // Entfernen nur, wenn es etwas zu entfernen gibt: ein Bild auf
            // der Flaeche (nicht schon vorgemerkt) oder eine gewaehlte Datei.
            var weg = feld('bild-weg');
            if (weg) { weg.disabled = !gewaehlteDatei && (!hatBild() || entfernenGewaehlt); }

            if (gewaehlteDatei) {
                objektUrlFreigeben();
                objektUrl = global.URL.createObjectURL(gewaehlteDatei);
                img.setAttribute('src', objektUrl);
                img.hidden = false;
                leer.hidden = true;
                return;
            }
            // Ein vorgemerktes Entfernen zeigt den Platzhalter, obwohl das
            // Bild noch da ist - die Vorschau zeigt den Zustand NACH dem
            // Uebernehmen, nicht den aktuellen.
            var flaechenBild = entfernenGewaehlt ? null : flaeche.querySelector('.fm-schema-bild');
            if (!flaechenBild) {
                img.removeAttribute('src');
                img.hidden = true;
                leer.hidden = false;
                return;
            }
            img.setAttribute('src', flaechenBild.getAttribute('src'));
            img.hidden = false;
            leer.hidden = true;
        }

        // Die Anzeige ist ein Umschalter (Popup-Redesign); seine Stellungen
        // rendert der Server aus FM\Schema::BILD_MODI.
        function modusOptionen() {
            var sel = feld('bild-modus');
            if (!sel) { return; }
            sel.value = bildModus;
            if (global.FMPopup && bildModal) { global.FMPopup.segmentSetzen(bildModal, 'fm-sb-modus', bildModus); }
        }

        // Warnung zum Seitenverhaeltnis nur, wenn das gewaehlte Bild ein
        // anderes hat als die Flaeche (1 % Toleranz) - dann verschieben sich
        // die Elemente.
        function verhaeltnisPruefen(url) {
            var warnung = feld('bild-warnung');
            if (!warnung) { return; }
            warnung.hidden = true;
            // Ohne Elemente verschiebt sich nichts.
            if (!url || !global.Image || elemente().length === 0) { return; }
            var bild = new global.Image();
            bild.onload = function () {
                var bw = zahl(wurzel.getAttribute('data-bezug-breite'), 0);
                var bh = zahl(wurzel.getAttribute('data-bezug-hoehe'), 0);
                if (!bw || !bh || !bild.naturalWidth || !bild.naturalHeight) { return; }
                var alt = bw / bh, neu = bild.naturalWidth / bild.naturalHeight;
                warnung.hidden = Math.abs(neu - alt) / alt < 0.01;
            };
            bild.src = url;
        }

        if (knopfBild && bildModal) {
            knopfBild.addEventListener('click', function () {
                popupFehler('bild-fehler', '');
                // Jedes Oeffnen faengt von vorn an - eine beim letzten Mal
                // gewaehlte Datei und ein vorgemerktes Entfernen sind
                // verworfen.
                gewaehlteDatei = null;
                entfernenGewaehlt = false;
                objektUrlFreigeben();
                var f = feld('bild-datei');
                if (f) { f.value = ''; }
                modusOptionen();
                vorschauSetzen();
                verhaeltnisPruefen(null);
                bildModal.hidden = false;
            });
        }

        // Das Popup wird auch ueber das Kreuz oder den Hintergrund
        // geschlossen - die Objekt-URL muss in jedem Fall freigegeben
        // werden, sonst haelt der Browser die Datei im Speicher.
        if (bildModal) {
            bildModal.addEventListener('click', function (ev) {
                if (ev.target === bildModal) { objektUrlFreigeben(); }
            });
            Array.prototype.forEach.call(
                bildModal.querySelectorAll('[data-modal-schliessen]'),
                function (k) { k.addEventListener('click', objektUrlFreigeben); }
            );
        }

        var dateiFeld = feld('bild-datei');
        if (dateiFeld) {
            dateiFeld.addEventListener('change', function () {
                popupFehler('bild-fehler', '');
                var datei = (dateiFeld.files && dateiFeld.files[0]) ? dateiFeld.files[0] : null;
                if (!datei) {
                    gewaehlteDatei = null;
                    vorschauSetzen();
                    return;
                }
                // Dieselben beiden Grenzen, die der Server prueft - hier nur,
                // um den Weg zu sparen. Die verbindliche Pruefung bleibt
                // FM\SchemaBild::pruefen(): Sie liest den INHALT, waehrend
                // der Browser nur meldet, was der Dateiname verspricht.
                if (datei.type !== 'image/png' && datei.type !== 'image/jpeg') {
                    gewaehlteDatei = null;
                    dateiFeld.value = '';
                    vorschauSetzen();
                    popupFehler('bild-fehler', t('fehler_typ'));
                    return;
                }
                if (datei.size > bildMax) {
                    gewaehlteDatei = null;
                    dateiFeld.value = '';
                    vorschauSetzen();
                    popupFehler('bild-fehler', t('fehler_gross'));
                    return;
                }
                // Beides zugleich gibt es nicht: Wer ein Bild waehlt, will
                // es setzen, nicht entfernen.
                entfernenGewaehlt = false;
                gewaehlteDatei = datei;
                vorschauSetzen();
                verhaeltnisPruefen(objektUrl);
            });
        }
        // Der Knopf oeffnet die (verborgene) Dateiauswahl.
        if (feld('bild-waehlen') && dateiFeld) {
            feld('bild-waehlen').addEventListener('click', function () { dateiFeld.click(); });
        }

        function bildHochladen(datei) {
            var fd = new FormData();
            fd.append('site', site);
            fd.append('bild', datei);
            return fetch('schema-bild.php?id=' + encodeURIComponent(schemaId), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': csrf },
                body: fd
            }).then(function (r) { return r.json(); }).catch(function () {
                return { ok: false, code: 'antwort' };
            });
        }

        /**
         * "Uebernehmen": erst das Bild, dann die Anzeigeart, dann neu laden.
         *
         * In dieser Reihenfolge, weil ein neues Bild Bezugsbreite und
         * -hoehe aendert und damit jede Schriftgroesse: Neu laden ist
         * ehrlicher als ein Nachrechnen an fuenf Stellen. Vorher werden die
         * Elemente gespeichert, damit ungespeicherte Aenderungen nicht mit
         * dem Neuladen verlorengehen.
         *
         * Ist weder ein Bild gewaehlt noch die Anzeigeart geaendert,
         * schliesst der Knopf nur - ein Serveraufruf ohne Wirkung waere ein
         * Knopf, der etwas zu tun vorgibt.
         */
        if (feld('bild-hochladen')) {
            feld('bild-hochladen').addEventListener('click', function () {
                var sel = feld('bild-modus');
                var gewaehlt = sel ? sel.value : bildModus;
                var modusNeu = (gewaehlt !== bildModus);

                if (!gewaehlteDatei && !entfernenGewaehlt && !modusNeu) {
                    objektUrlFreigeben();
                    if (bildModal) { bildModal.hidden = true; }
                    return;
                }

                var schritt;
                if (gewaehlteDatei) {
                    // KEINE Zwischenmeldung (Nutzerwunsch 2026-09-27): Beim
                    // Uebernehmen erscheint nur im Fehlerfall etwas. Eine
                    // Erfolgsmeldung stuende ohnehin nur so lange, bis die
                    // Seite neu laedt - lange genug zum Aufblitzen, zu kurz
                    // zum Lesen.
                    schritt = bildHochladen(gewaehlteDatei).then(function (res) {
                        return (res && res.ok) ? true : fehlertext(res);
                    });
                } else if (entfernenGewaehlt) {
                    schritt = api('bild_loeschen', { id: schemaId }).then(function (res) {
                        return (res && res.ok) ? true : fehlertext(res);
                    });
                } else {
                    schritt = Promise.resolve(true);
                }

                schritt.then(function (erg) {
                    if (erg !== true) {
                        popupFehler('bild-fehler', erg);
                        return null;
                    }
                    if (!modusNeu) { return true; }
                    return api('bild_modus', { id: schemaId, modus: gewaehlt }).then(function (res) {
                        return (res && res.ok) ? true : fehlertext(res);
                    });
                }).then(function (erg) {
                    if (erg !== true) {
                        if (erg !== null) { popupFehler('bild-fehler', erg); }
                        return;
                    }
                    // Erst schliessen, dann speichern und neu laden: Das
                    // Popup soll nicht noch eine Sekunde offen stehen,
                    // waehrend im Hintergrund gearbeitet wird.
                    objektUrlFreigeben();
                    if (bildModal) { bildModal.hidden = true; }
                    speichern().then(function () { global.location.reload(); });
                });
            });
        }

        // "Bild entfernen" MERKT NUR VOR (Nutzerwunsch 2026-09-27) - genau wie
        // das Auswaehlen einer Datei. Die Vorschau zeigt sofort den
        // Platzhalter, entfernt wird beim Uebernehmen.
        if (feld('bild-weg')) {
            feld('bild-weg').addEventListener('click', function () {
                popupFehler('bild-fehler', '');
                // Eine gewaehlte Datei faellt weg - beides zugleich gibt es
                // nicht.
                gewaehlteDatei = null;
                objektUrlFreigeben();
                var f = feld('bild-datei');
                if (f) { f.value = ''; }
                // Vorgemerkt wird nur, wenn es ueberhaupt etwas zu entfernen
                // gibt. Sonst waere beim Uebernehmen ein Serveraufruf faellig,
                // der nichts tut.
                entfernenGewaehlt = hatBild();
                vorschauSetzen();
            });
        }
    }

    function starteAlle() {
        Array.prototype.forEach.call(doc.querySelectorAll('#fm-schema'), function (el) { init(el); });
    }

    if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', starteAlle);
    } else {
        starteAlle();
    }

    // Diese Seite haengt NICHT am <main>-Auto-Reload (siehe Kopfkommentar) -
    // das Objekt steht trotzdem bereit, damit ein spaeterer Aufrufer
    // denselben Vertrag vorfindet wie bei FMDashboards.
    global.FMSchema = { init: function () { starteAlle(); } };
})(typeof window !== 'undefined' ? window : globalThis);
