// Gemeinsame ECharts-Bausteine fuer Geraete-Kennzahlen (miniserver.php).
//
// Reine Bausteine, kein eigener Zustand ausser der Liste der erzeugten
// Diagramme (fuer resize()/erneutes Initialisieren) und dem zuletzt
// gezeigten Wert je Diagramm (fuer die Animation, siehe init()). Vorbild:
// die ECharts-Beispielgalerie (https://echarts.apache.org/examples/en/
// index.html), "Stage Speed Gauge" (Zeiger + Zonen) und "Temperature Gauge
// chart" (grosse zentrierte Zahl) - zu einem einzigen Aufbau
// zusammengefuehrt, mit neutralem Zeiger/Zahlen statt zonenfarbig
// (Nutzerfeedback: "Zeiger, Wert, Skala, Zahlen alle wie normale
// Textfarbe") und blassen Zonenfarben ueber Transparenz statt Beimischung
// (Nutzerfeedback: "unsere schon verwendeten warning/error Farben, blasser/
// transparent" - eine erste Fassung mischte JEDE Farbe im Diagramm blasser,
// nicht nur die Zonen).
(function (global) {
    'use strict';

    // Liest einen Farb-Token aus fm.css. WICHTIG: von document.body, nicht
    // von document.documentElement (<html>) - fm.css setzt die dunklen
    // Werte auf body.fm-dark, und ein Custom Property auf einem Element
    // wirkt nur auf dieses Element und seine NACHFAHREN, nie auf einen
    // Vorfahren. getComputedStyle(document.documentElement) saehe deshalb
    // im Dunkelmodus weiterhin die hellen :root-Werte.
    function token(name, fallback) {
        var wert = getComputedStyle(document.body).getPropertyValue(name);
        wert = wert ? wert.trim() : '';
        return wert || fallback;
    }

    // Macht eine Hex-Farbe blass ueber ECHTE Transparenz (rgba), nicht ueber
    // eine Beimischung Richtung Hintergrund - Nutzerwunsch: "diese sehen
    // blasser (transparent?) aus". Reagiert damit automatisch auf JEDEN
    // Hintergrund darunter (Kartenhintergrund, Rand, ...), nicht nur auf
    // einen einzelnen angenommenen Zielton.
    function alpha(hex, deckkraft) {
        hex = String(hex).replace('#', '');
        if (hex.length !== 6) {
            return hex;
        }
        var r = parseInt(hex.substr(0, 2), 16), g = parseInt(hex.substr(2, 2), 16), b = parseInt(hex.substr(4, 2), 16);
        return 'rgba(' + r + ',' + g + ',' + b + ',' + deckkraft + ')';
    }

    // Dunklere Fassung derselben Farbe (fuer den inneren, duenneren Ring der
    // Temperatur-Gauge - siehe temperaturGaugeOption()) - dieselbe Zwei-Ton-
    // Optik wie in der ECharts-Vorlage "Temperature Gauge chart" (dort
    // #FFAB91 aussen/#FD7347 innen), nur mit unseren Zustandsfarben statt
    // der festen Orangetoene der Vorlage.
    function dunkler(hex, faktor) {
        hex = String(hex).replace('#', '');
        if (hex.length !== 6) {
            return hex;
        }
        var r = Math.round(parseInt(hex.substr(0, 2), 16) * faktor);
        var g = Math.round(parseInt(hex.substr(2, 2), 16) * faktor);
        var b = Math.round(parseInt(hex.substr(4, 2), 16) * faktor);
        return 'rgb(' + r + ',' + g + ',' + b + ')';
    }

    // Nutzerfeedback: "blasse Grenzen auf der Skala sind nun zu blass
    // geworden, wieder etwas kraeftiger" - von 0.35 auf 0.5 angehoben.
    var ZONEN_DECKKRAFT = 0.5;

    // "Gelb" ist bewusst NICHT --fm-warn (#9a6600, ein dunkles Goldbraun) -
    // gemessen mit einem lokalen Vergleichsaufbau: mit Deckkraft ueberlagert
    // wirkt --fm-warn braeunlich-rot statt gelb (Nutzerfeedback: "gelb sieht
    // irgendwie rot aus"). Material Design Amber (#FFC107), im selben
    // Aufbau geprueft, liest sich eindeutig als Gelb und bleibt klar von Rot
    // unterscheidbar - deshalb hier eigens gesetzt statt aus einem
    // vorhandenen Token gelesen.
    var GAUGE_GELB = '#FFC107';

    // "Gruen als Grenze lassen wir ganz weg" (Nutzerentscheidung) - GILT NUR
    // FUER DAS ZONENBAND (axisLine): der Bereich unterhalb der Warnschwelle
    // bekommt dort keine eigene Zustandsfarbe mehr, sondern einen neutralen,
    // HELLEN Grauton (Nutzerfeedback: "das Grau in der Skala heller") - ueber
    // Transparenz auf --fm-border aufgehellt, statt der vollen Randfarbe.
    // Zeiger/Wert (zonenfarbenVoll() unten) sind davon AUSDRUECKLICH
    // ausgenommen (Nutzerfeedback: "Zeiger und Wert soll so bleiben!") - die
    // behalten alle drei Zustandsfarben inklusive Gruen.
    var ZONE_OK_GRAU_DECKKRAFT = 0.35;

    function zonenfarben() {
        return {
            ok: alpha(token('--fm-border', '#dde5e0'), ZONE_OK_GRAU_DECKKRAFT),
            warn: alpha(GAUGE_GELB, ZONEN_DECKKRAFT),
            fehler: alpha(token('--fm-danger', '#b3422e'), ZONEN_DECKKRAFT)
        };
    }

    // Zeiger und der grosse Wert (Nutzerwunsch: "kraeftige, gut lesbare
    // Farben", spaeter bestaetigt: "so bleiben") - alle drei Zustandsfarben
    // in voller Deckkraft, GRUEN eingeschlossen (anders als beim Zonenband).
    function zonenfarbenVoll() {
        return {
            ok: token('--fm-accent', '#2e7d4f'),
            warn: GAUGE_GELB,
            fehler: token('--fm-danger', '#b3422e')
        };
    }

    var instanzen = {};
    // Zuletzt angezeigter Wert je Diagramm-Element (ueberlebt einen DOM-
    // Tausch durch das automatische Neuladen, weil diese Datei selbst dabei
    // nicht neu geladen wird) - siehe init() fuer die Animation.
    var letzteWerte = {};

    // Wie JSON.parse(JSON.stringify(x)), aber Funktionen (detail.formatter
    // in gaugeOption()/temperaturGaugeOption(), seit Nutzervorgabe "immer
    // ganze Zahl" eine Funktion statt eines Platzhalter-Texts) bleiben
    // erhalten statt beim JSON-Umweg stillschweigend zu verschwinden - der
    // Seed-Frame (siehe init() unten) zeigte sonst fuer einen Frame den
    // ECharts-Standard (ungerundete Nachkommastellen), bevor der eigentliche
    // Aufruf mit dem echten formatter uebernimmt.
    function klonMitFunktionen(wert) {
        if (Array.isArray(wert)) {
            return wert.map(klonMitFunktionen);
        }
        if (wert && typeof wert === 'object') {
            var out = {};
            Object.keys(wert).forEach(function (k) { out[k] = klonMitFunktionen(wert[k]); });
            return out;
        }
        return wert;
    }

    // Erzeugt (oder ersetzt) das Diagramm in $domId. Wurde fuer dieses
    // Element schon einmal ein Wert gezeigt (letzteWerte), wird die Gauge
    // ZUERST ohne Animation auf diesen alten Wert gesetzt und danach MIT
    // Animation auf den neuen - der Zeiger bewegt sich sichtbar vom letzten
    // zum aktuellen Wert, statt bei jedem Neuladen wieder bei 0 anzufangen
    // (Nutzerfeedback). Beim allerersten Aufruf (kein bekannter alter Wert)
    // bleibt es bei der Standardanimation von 0 zum ersten Wert.
    function init(domId, option, wert) {
        var el = document.getElementById(domId);
        if (!el || typeof echarts === 'undefined') {
            return null;
        }
        if (instanzen[domId]) {
            instanzen[domId].dispose();
            delete instanzen[domId];
        }
        var chart = echarts.init(el);
        if (Object.prototype.hasOwnProperty.call(letzteWerte, domId)) {
            // Zwei setOption()-Aufrufe im selben Skript-Durchlauf fasst
            // ECharts zu einem einzigen Render-Durchgang zusammen - der
            // "geseedete" erste Frame (ohne Animation, beim alten Wert)
            // wird nie gemalt, und der zweite Aufruf animiert dann von
            // ECharts' echtem Ausgangszustand (0) statt vom alten Wert.
            // Gemessen: mit einem lokalen Testaufbau nachvollzogen - der
            // Zeiger sprang trotz dieser zwei Aufrufe sichtbar auf 0
            // zurueck. requestAnimationFrame() zwischen beiden Aufrufen
            // erzwingt einen echten Zeichen-Durchgang fuer den Seed-Frame,
            // bevor der zweite (animierte) Aufruf startet.
            var startOption = klonMitFunktionen(option);
            // Alle Serien setzen (die Temperatur-Gauge hat zwei uebereinander
            // liegende - siehe temperaturGaugeOption()), nicht nur die erste.
            // Bus-Fehler-Polar hat VIER Datenpunkte in einer Serie statt eines
            // einzelnen (wert ist dort ein Array) - jeder Balken wird auf
            // seinen eigenen letzten Wert gesetzt, an gleicher Stelle wie
            // beim vorigen Aufruf (die vier Kategorien sind fest).
            startOption.series.forEach(function (s) {
                if (Array.isArray(wert)) {
                    s.data.forEach(function (d, i) { d.value = letzteWerte[domId][i]; });
                } else {
                    s.data[0].value = letzteWerte[domId];
                }
            });
            startOption.animation = false;
            chart.setOption(startOption);
            requestAnimationFrame(function () {
                chart.setOption(option);
            });
        } else {
            chart.setOption(option);
        }
        letzteWerte[domId] = wert;
        instanzen[domId] = chart;
        return chart;
    }

    // Reagiert sowohl auf ein echtes Fenster-Resize als auch auf das
    // synthetische resize-Ereignis, das initTabs() (fm.js) nach jedem
    // Reiterwechsel ausloest - ein Diagramm, das in einem zuvor
    // unsichtbaren Reiter initialisiert wurde, haelt sonst eine Groesse
    // von 0x0.
    window.addEventListener('resize', function () {
        Object.keys(instanzen).forEach(function (id) { instanzen[id].resize(); });
    });

    // Gauge-Aufbau fuer CPU/Speicher (Zeiger-Stil, mit Zonenband). Skalen-
    // zahlen/-striche in gedaempftem Grau statt Schwarz (Nutzerfeedback: "das
    // Grau und die Farbe der Werte auf der Skala - das ist kein tiefschwarz
    // sondern dunkles grau", an der ECharts-Vorlage abgelesen, die dort
    // #999 verwendet - hier ueber --fm-text-muted, damit es ein Token bleibt).
    function gaugeOption(wert, min, max, warnAb, fehlerAb, einheit) {
        var text = token('--fm-text-muted', '#5c6d65');
        var f = zonenfarben();
        var fVoll = zonenfarbenVoll();
        var spanne = (max - min) || 1;
        var farbe = fVoll.ok;
        if (wert >= fehlerAb) {
            farbe = fVoll.fehler;
        } else if (wert >= warnAb) {
            farbe = fVoll.warn;
        }
        return {
            series: [{
                type: 'gauge',
                center: ['50%', '54%'],
                radius: '87%',
                min: min,
                max: max,
                itemStyle: { color: farbe },
                progress: { show: false },
                pointer: { itemStyle: { color: farbe }, length: '55%', width: 5 },
                axisLine: {
                    lineStyle: {
                        width: 22,
                        color: [
                            [Math.max(0, Math.min(1, (warnAb - min) / spanne)), f.ok],
                            [Math.max(0, Math.min(1, (fehlerAb - min) / spanne)), f.warn],
                            [1, f.fehler]
                        ]
                    }
                },
                axisTick: { distance: -22, length: 6, lineStyle: { color: text, width: 1 } },
                splitLine: { distance: -22, length: 18, lineStyle: { color: text, width: 2 } },
                // distance deutlich groesser als zuvor (26) - Nutzerwunsch:
                // "Abstand zwischen der Beschriftung der Skala zur Skala
                // groesser - ueberschneidet sich aktuell".
                axisLabel: { color: text, distance: 38, fontSize: 11 },
                // formatter als FUNKTION statt Platzhalter-Text (Nutzer-
                // vorgabe: CPU-Auslastung immer als volle Zahl, keine
                // Nachkommastelle). "precision: 0" allein reichte nicht -
                // waehrend der Zaehler-Animation (valueAnimation) interpoliert
                // ECharts durch Zwischenwerte und formatiert sie beim
                // Auto-Reload (alle 15s) teils ungerundet, bis die Animation
                // fertig ist ("springt auf Nachkommastellen zurueck",
                // Nutzerfund). Eine Formatierfunktion wird auf JEDEM
                // Animations-Frame mit dem aktuellen Zwischenwert aufgerufen
                // und rundet deshalb immer, nicht erst am Ziel-Wert.
                detail: {
                    valueAnimation: true, color: farbe, fontSize: 22,
                    formatter: function (value) { return Math.round(value) + ' ' + einheit; }
                },
                data: [{ value: wert }]
            }]
        };
    }

    // Eigener Aufbau fuer die Temperatur, nach der ECharts-Vorlage
    // "Temperature Gauge chart" (Nutzerwunsch: "soll so aussehen wie hier" -
    // zwei uebereinander liegende Gauge-Serien auf DEMSELBEN Radius, breiter
    // Bogen aussen/schmaler Bogen innen, wie in der Vorlage). Bei uns tragen
    // die zwei Baender andere Rollen als in der Vorlage: der BREITE Bogen
    // ist der Wertbalken (progress bis zum aktuellen Wert), eingefaerbt in
    // der gedaempften/dunklen Fassung der aktuellen Zustandsfarbe
    // (Nutzerwunsch: "in dunkelgruen, dunkelgelb, dunkelrot"). Der SCHMALE
    // Bogen ist eine feste Grenzanzeige (axisLine mit Farbverlauf wie bei
    // CPU/Speicher, siehe gaugeOption()), zeigt IMMER den vollen Bereich
    // gruen/gelb/rot - unabhaengig vom aktuellen Wert, in der blassen
    // Fassung der Zustandsfarben (Nutzerwunsch: "gleichen Farben wie im
    // Diagramm CPU Auslastung", "die hellen Farben").
    function temperaturGaugeOption(wert, min, max, warnAb, fehlerAb, einheit) {
        einheit = einheit || '°C';
        var grau = token('--fm-text-muted', '#5c6d65');
        var spur = token('--fm-border', '#dde5e0');
        var fVoll = zonenfarbenVoll();
        var spanne = (max - min) || 1;
        var farbe = fVoll.ok;
        if (wert >= fehlerAb) {
            farbe = fVoll.fehler;
        } else if (wert >= warnAb) {
            farbe = fVoll.warn;
        }
        // fVoll liefert reine Hex-Werte (--fm-accent/GAUGE_GELB/--fm-danger),
        // dunkler() darf also direkt darauf angewendet werden.
        var innenFarbe = dunkler(farbe, 0.78);
        // Blasse Fassung der Zustandsfarben fuer den festen Grenzring
        // (Nutzerfeedback: "hier sollen die hellen Farben gezeigt werden,
        // z.B. FFE082 anstelle FFC107") - dieselbe Abblassung (alpha,
        // ZONEN_DECKKRAFT) wie zonenfarben() bei CPU Auslastung, nur mit
        // Gruen statt dem dortigen Grau fuer die OK-Zone (dort bewusst ohne
        // Gruen, hier ausdruecklich mit - siehe zonenfarbenVoll()).
        var grenzenFarbenBlass = {
            ok: alpha(fVoll.ok, ZONEN_DECKKRAFT),
            warn: alpha(fVoll.warn, ZONEN_DECKKRAFT),
            fehler: alpha(fVoll.fehler, ZONEN_DECKKRAFT)
        };
        var grenzenFarben = [
            [Math.max(0, Math.min(1, (warnAb - min) / spanne)), grenzenFarbenBlass.ok],
            [Math.max(0, Math.min(1, (fehlerAb - min) / spanne)), grenzenFarbenBlass.warn],
            [1, grenzenFarbenBlass.fehler]
        ];
        var basis = {
            type: 'gauge',
            center: ['50%', '62%'],
            radius: '72%', // eingezogen, sonst schneidet die Box 0/100 an
            startAngle: 200,
            endAngle: -20,
            min: min,
            max: max,
            data: [{ value: wert }]
        };
        return {
            series: [
                // Wertbalken: eigener, kleinerer Radius als der Grenzring
                // unten - Nutzerfeedback: "der Wertbalken ueberdeckt wieder
                // den Grenzwertbalken. der Radius des Wertebalkens muss
                // kleiner". Traegt bewusst KEINE Ticks/Skala - die bleiben
                // unten am Grenzring (Radius 72%, Breite 26 - die Breite
                // durfte nicht kleiner werden, weil eine schmalere axisLine
                // an dieser Stelle die Beschriftung rotieren liess).
                Object.assign({}, basis, {
                    radius: '66%',
                    splitNumber: 10,
                    itemStyle: { color: innenFarbe },
                    progress: { show: true, width: 18 },
                    pointer: { show: false },
                    // Kein sichtbarer Hintergrund/Spur (Nutzerwunsch: "der
                    // Hintergrund muss 100% transparent sein") - nur der
                    // gefuellte Wertbalken selbst ist zu sehen.
                    axisLine: { lineStyle: { width: 18, color: [[1, 'transparent']] } },
                    axisTick: { show: false },
                    splitLine: { show: false },
                    axisLabel: { show: false },
                    anchor: { show: false },
                    title: { show: false },
                    // formatter als FUNKTION statt Platzhalter-Text
                    // (Nutzervorgabe: Temperatur UND Speicherauslastung
                    // immer als volle Zahl, keine Nachkommastelle - gilt
                    // fuer beide Nutzungen dieser Funktion). "precision: 0"
                    // allein reichte nicht - waehrend der Zaehler-Animation
                    // (valueAnimation) interpoliert ECharts durch Zwischen-
                    // werte und formatiert sie beim Auto-Reload (alle 15s)
                    // teils ungerundet, bis die Animation fertig ist
                    // ("springt auf Nachkommastellen zurueck", Nutzerfund).
                    // Eine Formatierfunktion wird auf JEDEM Animations-Frame
                    // mit dem aktuellen Zwischenwert aufgerufen und rundet
                    // deshalb immer, nicht erst am Ziel-Wert.
                    detail: {
                        valueAnimation: true, width: '60%', lineHeight: 34, borderRadius: 8,
                        offsetCenter: [0, '-8%'], fontSize: 30, fontWeight: 'bolder',
                        formatter: function (value) { return Math.round(value) + ' ' + einheit; },
                        color: 'inherit'
                    }
                }),
                Object.assign({}, basis, {
                    // 10 statt der 12 aus der Vorlage (dort fuer 0-60 passend,
                    // "5er-Schritte") - unser Bereich ist 0-100, splitNumber
                    // 12 ergaebe krumme Bruchzahlen (41.666..., 33.333...)
                    // und ueberlappende Beschriftung. 10 ergibt saubere
                    // Zehnerschritte, wie bei CPU/Speicher.
                    splitNumber: 10,
                    progress: { show: false },
                    pointer: { show: false },
                    axisLine: { lineStyle: { width: 26, color: grenzenFarben } },
                    axisTick: { distance: -38, splitNumber: 5, lineStyle: { width: 1, color: grau } },
                    splitLine: { distance: -44, length: 12, lineStyle: { width: 2, color: grau } },
                    axisLabel: { distance: -6, color: grau, fontSize: 11 },
                    anchor: { show: false },
                    title: { show: false },
                    detail: { show: false }
                })
            ]
        };
    }

    // Rundet einen Achsen-Hoechstwert auf 1/2/5/10 * 10^n auf ("nice number") -
    // Vorgabe bleibt "mindest" (Standard 5, siehe Nutzerwunsch: "bei uns von
    // 1-5 bei default"), erst wenn ein Wert darueber liegt, waechst die Achse.
    // 15% Luft ueber dem hoechsten Wert, damit der hoechste Balken nicht direkt
    // am Rand klebt.
    function niceAxisMax(werte, mindest) {
        mindest = mindest || 5;
        var hoechster = 0;
        for (var i = 0; i < werte.length; i++) {
            if (werte[i] > hoechster) { hoechster = werte[i]; }
        }
        if (hoechster <= mindest) {
            return mindest;
        }
        var ziel = hoechster * 1.15;
        var exp = Math.floor(Math.log10(ziel));
        var frac = ziel / Math.pow(10, exp);
        var niceFrac = frac <= 1 ? 1 : frac <= 2 ? 2 : frac <= 5 ? 5 : 10;
        return Math.max(mindest, niceFrac * Math.pow(10, exp));
    }

    // Bus-Fehler-Kachel: Radial-Polar-Bar nach Nutzervorlage (ECharts-Beispiel
    // "Radial Polar Bar Label Position"), mit Anpassungen aus dem Feedback in
    // der Vorschau-Runde:
    //  - Balkenfarbe statt Fixblau, dieselben drei Zustandsfarben wie bei
    //    CPU/Speicher/Temperatur (zonenfarbenVoll()).
    //  - kein Titel, keine Balkenbeschriftung, keine Legende - Farbe und
    //    Laenge tragen die Aussage.
    //  - Skala nur an jeder 2. Linie beschriftet (axisLabel.formatter statt
    //    interval - "interval" als Callback bekommt den LABEL-TEXT, nicht die
    //    Zahl, und griff in der Vorschau nicht zuverlaessig).
    //  - Achse waechst automatisch (niceAxisMax), Vorgabe bleibt 0-5.
    // kategorien kommt aus miniserver.php (Reihenfolge: Receive/Frame/
    // Overrun/Parity) statt hier fest zu stehen, damit eine spaetere
    // Uebersetzungs- oder Reihenfolgeentscheidung an einer Stelle bleibt.
    function busPolarOption(werte, kategorien, warnAb, fehlerAb) {
        var f = zonenfarbenVoll();
        var muted = token('--fm-text-muted', '#5c6d65');
        var max = niceAxisMax(werte, 5);
        var data = werte.map(function (w, i) {
            var farbe = w >= fehlerAb ? f.fehler : (w >= warnAb ? f.warn : f.ok);
            return { name: kategorien[i], value: w, itemStyle: { color: farbe } };
        });
        return {
            // Radius kleiner als in der Vorschau (dort 78%) - die echte Kachel
            // ist schmaler als die Vorschau-Kachel, ein zu grosser Ring
            // schneidet dort die Kategorienamen ("Receive", "Overrun") am
            // Rand ab. Mehr Luft aussen loest das, ohne die Balken selbst
            // kleiner wirken zu lassen als bei den anderen drei Kacheln.
            polar: { center: ['50%', '54%'], radius: ['14%', '62%'] },
            angleAxis: {
                type: 'category', data: kategorien, startAngle: 75,
                axisLine: { lineStyle: { color: token('--fm-border', '#dde5e0') } },
                axisTick: { show: false },
                axisLabel: { color: token('--fm-text', '#182620'), fontSize: 12 }
            },
            radiusAxis: {
                type: 'value', min: 0, max: max, splitNumber: 5,
                axisLine: { lineStyle: { color: token('--fm-border', '#dde5e0') } },
                axisTick: { show: false },
                axisLabel: {
                    color: muted, fontSize: 10,
                    formatter: function (value, idx) { return (idx % 2 === 0 && value > 0) ? value : ''; }
                },
                splitLine: { lineStyle: { color: token('--fm-border', '#dde5e0') } }
            },
            series: [{ type: 'bar', coordinateSystem: 'polar', data: data, roundCap: true, animationDuration: 500 }]
        };
    }

    // Load-Kachel des LoxBerry (ersetzt dort die Bus-Fehler-Kachel, die es
    // bei einem LoxBerry nicht gibt) - drei konzentrische Ringe (1/5/15
    // Minuten), nach der ECharts-Vorlage "Gauge Ring" (Nutzerwunsch: "als
    // Ring Gauge"). Anders als bei CPU/Speicher/Temperatur gibt es hier
    // KEINE Warn-/Fehler-Faerbung: eine sinnvolle Schwelle haengt von der
    // Kernzahl der Maschine ab, die hier nicht ausgewertet wird - die drei
    // Ringe bekommen stattdessen feste, gut unterscheidbare Farben (dieselbe
    // Token-Quelle wie der Rest der Oberflaeche, kein neuer Farbwert).
    // Groesster/aeusserster Ring ist der 1-Minuten-Wert (die aktuellste
    // Last, am leichtesten ablesbar), der 15-Minuten-Wert liegt innen.
    //
    // BEWUSST OHNE Beschriftung/Zahl IM Ring: bei drei stark unterschiedlich
    // grossen konzentrischen Radien (88/61/34 %) skaliert ECharts'
    // detail.offsetCenter (in Prozent) mit dem RADIUS DER JEWEILIGEN Serie -
    // gleiche Prozentwerte ergeben deshalb drei verschieden weit versetzte,
    // nicht sauber untereinander stehende Textzeilen. Feste Pixel-Offsets
    // waeren zwar moeglich, haengen dann aber an der festen Kachelgroesse
    // (266px, fm.css) und brechen bei einer schmaleren Spalte. Die Werte
    // stehen stattdessen als Legende UNTER dem Diagramm (server-gerendert,
    // siehe ms_uebersicht_load_chart_box() in miniserver.php) - derselbe
    // Aufbau wie die Zwei-Farben-Legende der Temperatur-Verlaufskachel.
    function loadGaugeOption(werte) {
        var spur = token('--fm-border', '#dde5e0');
        var farben = [
            token('--fm-accent', '#2e7d4f'),
            token('--fm-info', '#2563a8'),
            token('--fm-tunnel', '#7c3aed')
        ];
        var radien = ['88%', '61%', '34%'];
        var breite = 11;
        var max = niceAxisMax(werte, 5);
        var series = werte.map(function (w, i) {
            return {
                type: 'gauge', center: ['50%', '54%'], radius: radien[i],
                min: 0, max: max, startAngle: 90, endAngle: -270,
                pointer: { show: false },
                progress: { show: true, width: breite, itemStyle: { color: farben[i] } },
                axisLine: { lineStyle: { width: breite, color: [[1, spur]] } },
                axisTick: { show: false }, splitLine: { show: false }, axisLabel: { show: false },
                anchor: { show: false }, title: { show: false }, detail: { show: false },
                data: [{ value: w }]
            };
        });
        return { series: series };
    }

    // Farbe je Reihenrolle - dieselbe Zuordnung wie die Legende in
    // fm.css (.fm-verlauf-punkt-primaer/-sekundaer): primaer = --fm-accent
    // (dieselbe Farbe wie CPU/Temperatur-Gauge), sekundaer = --fm-info -
    // der einzige im System bereits vergebene "blaue" Ton, keine neue Farbe
    // fuer eine zweite Datenreihe noetig (siehe Kommentar in fm.css :root).
    function verlaufFarbe(rolle) {
        return rolle === 'sekundaer' ? token('--fm-info', '#2563a8') : token('--fm-accent', '#2e7d4f');
    }

    // Waagerechte Achse als FESTES Zeitfenster (jetzt - spanneMs bis jetzt),
    // statt ECharts den Bereich aus den tatsaechlich vorhandenen Punkten
    // ableiten zu lassen. Nutzerwunsch: "die kleinen Diagramme sollen die
    // letzten 24h anzeigen" - bei einem frisch angemeldeten Standort mit
    // erst wenigen Minuten Historie wuerde die automatische Anpassung die
    // Linie sonst ueber die GESAMTE Kachelbreite ziehen und einen falschen
    // Eindruck vom Zeitraum geben (ein 20-Minuten-Ausschnitt saehe aus wie
    // 24 Stunden). Mit fester Achse bleibt die Linie ein kurzes Stueck am
    // rechten Rand, bis genug Historie da ist - ehrlich statt geschoent.
    function verlaufXAchse(spanneMs) {
        var jetzt = Date.now();
        return { min: jetzt - spanneMs, max: jetzt };
    }

    // Senkrechte Achse mit Puffer ueber UND unter den tatsaechlichen Werten,
    // damit die Linie ungefaehr mittig sitzt (Nutzerwunsch: "oft sitzen die
    // Linien ganz am oberen Rand"). ECharts' eigenes scale:true rundet nur
    // auf "schoene" Zahlen und laesst dabei oft wenig Luft auf einer Seite -
    // hier wird bewusst symmetrisch um Minimum/Maximum der echten Werte
    // gepuffert (35% der Spannbreite je Seite), nicht "schoen" gerundet.
    // Ueber ALLE Reihen zusammen (nicht je Reihe einzeln), damit CPU- und
    // STM32-Temperatur auf derselben Achse sichtbar bleiben.
    function verlaufYAchse(serien) {
        var werte = [];
        serien.forEach(function (s) {
            s.daten.forEach(function (p) { werte.push(p[1]); });
        });
        if (!werte.length) {
            return { min: undefined, max: undefined };
        }
        var min = Math.min.apply(null, werte);
        var max = Math.max.apply(null, werte);
        var spanne = max - min;
        if (spanne <= 0) {
            // Flache Linie (ein Punkt, oder alle Werte gleich) - eine
            // kuenstliche Bandbreite, sonst haette die Achse Hoehe 0.
            spanne = Math.max(Math.abs(max) * 0.1, 1);
        }
        var puffer = spanne * 0.35;
        // Auf 2 Nachkommastellen runden - Nutzerfund: eine Rohsubtraktion wie
        // "7.1 - puffer" ergibt in Fliesskommazahlen oft Werte wie
        // 7.134500000000001. Ohne eigenen Formatter zeigt ECharts fuer eine
        // unrunde Achsengrenze ZUSAETZLICH zu den normalen "schoenen"
        // Zwischenstrichen ein Randlabel GENAU an dieser unrunden Grenze -
        // sichtbar als kaputt formatierte Zahl (CPU-Kachel: "9999996"/
        // "0000001") oder als ein eng gequetschter Zusatzschritt direkt neben
        // einem regulaeren Strich (Speicher-Kachel: "sehr kleine Schritte am
        // Rand"). showMinLabel/showMaxLabel:false unten blendet dieses
        // Extra-Label ohnehin aus - die Rundung bleibt trotzdem, falls
        // irgendwo sonst (Tooltip, Zoom-Schieberegler) der rohe Wert landet.
        return { min: Math.round((min - puffer) * 100) / 100, max: Math.round((max + puffer) * 100) / 100 };
    }

    // Sprache der Seite (<html lang="...">, von FM\Lang::aktuell() gesetzt) -
    // dieselbe Quelle, die initLocalTime() in fm.js fuer Datumsfelder
    // ausserhalb von Diagrammen benutzt (Nutzerfeedback, wiederholt: "jedes
    // angezeigte Datum in der Locale des Browsers/der Seite, nie fest
    // formatiert"). ECharts' Zeitachse kann nicht durch initLocalTime()
    // laufen (die ersetzt nur fertigen DOM-Text, keine bei jedem Redraw neu
    // gezeichneten Canvas-/SVG-Beschriftungen) - deshalb hier ein eigener,
    // aber nach demselben Prinzip gebauter Weg.
    function verlaufDeutsch() {
        var lang = (document.documentElement.getAttribute('lang') || '').toLowerCase();
        return lang.indexOf('de') === 0;
    }

    function verlaufTooltipFormatter(einheit) {
        var deutsch = verlaufDeutsch();
        return function (params) {
            if (!params || !params.length) {
                return '';
            }
            var zeit = new Date(params[0].value[0]).toLocaleString(deutsch ? 'de-DE' : 'en-US', {
                day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit'
            });
            var zeilen = params.map(function (p) {
                return p.marker + ' ' + p.seriesName + ': <b>' + p.value[1] + (einheit || '') + '</b>';
            });
            return zeit + '<br>' + zeilen.join('<br>');
        };
    }

    // Beschriftung der Zeitachse im grossen Diagramm, je Zoomstufe anders
    // (Stunden/Minuten beim Hineinzoomen, Tag.Monat beim Herauszoomen ueber
    // mehrere Tage) - ECharts' eigenes Objekt-Format fuer Zeitachsen deckt
    // genau das ab, siehe https://echarts.apache.org/en/option.html#xAxis.axisLabel.formatter.
    // Nutzerfund: ohne eigene Vorlage zeigte die Tages-Ebene nur "10" statt
    // "10.09." - ECharts' eingebaute Vorgabe nennt dort nur den Tag.
    function verlaufZeitachsenFormat() {
        return verlaufDeutsch()
            ? { year: '{MM}.{yyyy}', month: '{dd}.{MM}.', day: '{dd}.{MM}.',
                hour: '{hh}:{mm}', minute: '{hh}:{mm}', second: '{hh}:{mm}:{ss}',
                none: '{dd}.{MM}. {hh}:{mm}' }
            : { year: '{yyyy}-{MM}', month: '{MM}-{dd}', day: '{MM}-{dd}',
                hour: '{hh}:{mm}', minute: '{hh}:{mm}', second: '{hh}:{mm}:{ss}',
                none: '{yyyy}-{MM}-{dd} {hh}:{mm}' };
    }

    // Vereinfachte Verlaufs-Kachel (Uebersicht-Reiter, unter dem Live-Grid) -
    // Nutzerwunsch: "kleiner", "im Stil der schon bestehenden Live Gauge
    // Diagramme". Keine Achsen, keine Legende (die steht als HTML unter der
    // Kachel, siehe ms_verlauf_kachel_rendern() in miniserver.php), nur
    // Linie + Tooltip. animation:false statt der Gauge-Technik (init()s
    // "vom letzten Wert animieren"): die passt auf EINEN Datenpunkt, nicht
    // auf eine ganze Zeitreihe - ein sofortiges Neuzeichnen bei jedem
    // Auto-Reload ist fuer eine Sparkline das uebliche Verhalten, keine
    // Animation noetig oder erwartet.
    var MS_JE_TAG = 24 * 60 * 60 * 1000;

    function verlaufMiniOption(serien) {
        var border = token('--fm-border', '#dde5e0');
        var achseX = verlaufXAchse(MS_JE_TAG);
        var achseY = verlaufYAchse(serien);
        var eSerien = serien.map(function (s) {
            var farbe = verlaufFarbe(s.rolle);
            var eintrag = {
                name: s.name, type: 'line', data: s.daten, showSymbol: false,
                lineStyle: { width: s.rolle === 'sekundaer' ? 1.5 : 2, color: farbe }
            };
            if (s.rolle !== 'sekundaer') {
                eintrag.areaStyle = { color: alpha(farbe, 0.12) };
            }
            return eintrag;
        });
        return {
            animation: false,
            grid: { left: 2, right: 4, top: 4, bottom: 2 },
            xAxis: { type: 'time', show: false, boundaryGap: false, min: achseX.min, max: achseX.max },
            yAxis: { type: 'value', show: false, min: achseY.min, max: achseY.max },
            tooltip: {
                trigger: 'axis', axisPointer: { type: 'line', lineStyle: { color: border } },
                textStyle: { fontSize: 11 }, formatter: verlaufTooltipFormatter('')
            },
            series: eSerien
        };
    }

    // Vollbild-Verlauf (chart.php) - echte Achsen, Legende ab
    // zwei Reihen, Zoom per Schieberegler (unten) und Mausrad/Ziehen (im
    // Diagramm selbst) - Vorbild die ECharts-Vorlage "line-aqi".
    function verlaufGrossOption(serien, einheit, spanneMs) {
        var text = token('--fm-text', '#182620');
        var muted = token('--fm-text-muted', '#5c6d65');
        var border = token('--fm-border', '#dde5e0');
        var achseX = verlaufXAchse(spanneMs || MS_JE_TAG);
        var achseY = verlaufYAchse(serien);
        var eSerien = serien.map(function (s) {
            var farbe = verlaufFarbe(s.rolle);
            var eintrag = {
                name: s.name, type: 'line', data: s.daten, showSymbol: false,
                lineStyle: { width: s.rolle === 'sekundaer' ? 1.5 : 2, color: farbe }
            };
            if (s.rolle !== 'sekundaer') {
                eintrag.areaStyle = { color: alpha(farbe, 0.08) };
            }
            return eintrag;
        });
        var option = {
            color: serien.map(function (s) { return verlaufFarbe(s.rolle); }),
            grid: { left: 52, right: 24, top: serien.length > 1 ? 36 : 16, bottom: 76 },
            xAxis: {
                type: 'time', min: achseX.min, max: achseX.max,
                axisLine: { lineStyle: { color: border } },
                axisLabel: { color: muted, fontSize: 11, formatter: verlaufZeitachsenFormat() }
            },
            yAxis: {
                type: 'value', name: einheit || '', nameTextStyle: { color: muted },
                axisLine: { show: false },
                // showMinLabel/showMaxLabel:false - siehe Kommentar in
                // verlaufYAchse(): ohne das zeigt ECharts zusaetzlich zu den
                // normalen Zwischenstrichen ein Label GENAU an der (nicht
                // "schoenen") Achsengrenze, sichtbar als kaputte Zahl oder
                // als eng gequetschter Extra-Schritt am Rand.
                axisLabel: { color: muted, fontSize: 11, showMinLabel: false, showMaxLabel: false },
                splitLine: { lineStyle: { color: border } }, min: achseY.min, max: achseY.max
            },
            tooltip: {
                trigger: 'axis', axisPointer: { type: 'cross', lineStyle: { color: border } },
                textStyle: { fontSize: 12 }, formatter: verlaufTooltipFormatter(einheit)
            },
            dataZoom: [
                { type: 'inside', start: 0, end: 100 },
                { type: 'slider', start: 0, end: 100, height: 24, bottom: 32,
                    borderColor: border, fillerColor: alpha(verlaufFarbe('primaer'), 0.12),
                    handleStyle: { color: verlaufFarbe('primaer') }, textStyle: { color: muted, fontSize: 10 } }
            ],
            series: eSerien
        };
        if (serien.length > 1) {
            option.legend = { top: 0, right: 0, textStyle: { color: text, fontSize: 12 }, itemWidth: 14, itemHeight: 8 };
        }
        return option;
    }

    global.FMCharts = {
        prozentGauge: function (domId, wert, warnAb, fehlerAb, einheit) {
            return init(domId, gaugeOption(wert, 0, 100, warnAb, fehlerAb, einheit || '%'), wert);
        },
        temperaturGauge: function (domId, wert, min, max, warnAb, fehlerAb, einheit) {
            return init(domId, temperaturGaugeOption(wert, min, max, warnAb, fehlerAb, einheit), wert);
        },
        // Nutzt dieselbe init()-Technik wie die Gauges: nur beim allerersten
        // Laden von 0 aufbauen, jedes weitere Neuladen animiert nur die
        // ECHTE Wertaenderung (Nutzerfeedback: "wie die anderen Diagramme").
        // wert ist hier ein Array (vier Balken) statt eines Skalars - init()
        // erkennt das und seedet jeden Balken einzeln (siehe dort).
        busPolar: function (domId, werte, kategorien, warnAb, fehlerAb) {
            return init(domId, busPolarOption(werte, kategorien, warnAb, fehlerAb), werte);
        },
        // LoxBerry-Load-Kachel (drei konzentrische Ringe) - siehe
        // loadGaugeOption() fuer den Grund ohne Warn-/Fehlergrenze und ohne
        // Beschriftung im Ring selbst.
        load: function (domId, werte) {
            return init(domId, loadGaugeOption(werte), werte);
        },
        // Kein init()/letzteWerte() - dieselbe Begruendung wie bei busPolar()
        // oben: eine ganze Zeitreihe je Aufruf, keine "vom letzten Einzelwert
        // animieren"-Situation. Wird ausserdem nur einmal pro Seitenaufruf
        // gerufen (miniserver.php hat kein Auto-Reload fuer diese Kacheln
        // ueber diesen Weg, und chart.php ist eine einmalig
        // geladene Seite ohne Neuladen).
        verlaufMini: function (domId, serien) {
            var el = document.getElementById(domId);
            if (!el || typeof echarts === 'undefined') {
                return null;
            }
            if (instanzen[domId]) {
                instanzen[domId].dispose();
                delete instanzen[domId];
            }
            var chart = echarts.init(el);
            chart.setOption(verlaufMiniOption(serien));
            instanzen[domId] = chart;
            return chart;
        },
        verlaufGross: function (domId, serien, einheit, spanneMs) {
            var el = document.getElementById(domId);
            if (!el || typeof echarts === 'undefined') {
                return null;
            }
            if (instanzen[domId]) {
                instanzen[domId].dispose();
                delete instanzen[domId];
            }
            var chart = echarts.init(el);
            chart.setOption(verlaufGrossOption(serien, einheit, spanneMs), true); // true: Optionen NICHT mit der vorigen Stufe zusammenfuehren
            instanzen[domId] = chart;
            return chart;
        }
    };
})(window);
