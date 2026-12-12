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
    // Je Diagramm optional eine Funktion, die seine Option NEU rechnet, wenn
    // sich der Kasten geaendert hat. Nur die Gauges brauchen sie: Ihre
    // Bandbreiten und Schriftgroessen stehen als Pixelzahlen in der Option,
    // und chart.resize() ruehrt die Option nicht an.
    var anpasser = {};
    // Zuletzt angezeigter Wert je Diagramm-Element (ueberlebt einen DOM-
    // Tausch durch das automatische Neuladen, weil diese Datei selbst dabei
    // nicht neu geladen wird) - siehe init() fuer die Animation.
    var letzteWerte = {};
    // Welche Verlaufs-Kachel schon einmal gezeichnet wurde. Nur die ERSTE
    // Zeichnung animiert, siehe verlaufMini(). Ueberlebt den DOM-Tausch aus
    // demselben Grund wie letzteWerte.
    var schonGezeichnet = {};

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
    // Jedes Diagramm beobachtet seinen EIGENEN Kasten. Der reine
    // window-resize-Zuhoerer weiter unten reicht nicht: Er feuert nur beim
    // Fenster, und ob er vor oder nach dem Layout des Rasters laeuft, ist
    // nicht festgelegt - gemessen kam echarts dabei an die alte Groesse und
    // blieb darauf stehen, bis die Seite neu geladen wurde (Nutzerbefund:
    // "erst ein Reload im resizeden Fenster skaliert die Elemente wieder
    // richtig"). Ein ResizeObserver misst den Kasten selbst, nach dem
    // Layout - und deckt zugleich jede Groessenaenderung OHNE Fensterwechsel
    // ab, etwa das Ziehen einer Dashboard-Kachel.
    //
    // Keine Rueckkopplung: Die Kaesten werden vom Raster bemessen, nie vom
    // Inhalt - ein groesser gezeichnetes Diagramm macht seinen Kasten also
    // nicht groesser.
    // Zuletzt VERARBEITETE Groesse je Diagramm. Ohne diesen Riegel kann die
    // Beobachtung zur Endlosschleife werden: Der Rueckruf zeichnet, das
    // Zeichnen meldet eine Groesse, der Rueckruf laeuft wieder - gemessen,
    // die Seite fror ein und liess sich nicht einmal mehr abfotografieren.
    // Gleiche Groesse wie beim letzten Mal heisst deshalb: nichts tun.
    var letzteGroesse = {};
    var beobachter = (typeof ResizeObserver !== 'undefined') ? new ResizeObserver(function (eintraege) {
        eintraege.forEach(function (e) {
            var id = e.target.id;
            if (!instanzen[id]) { return; }
            var breite = Math.round(e.contentRect.width);
            var hoehe = Math.round(e.contentRect.height);
            // Ein Kasten ohne Ausdehnung (verstecktes Popup, Kachel im
            // Aufbau) ist keine Groessenaenderung, auf die man zeichnen
            // koennte - echarts wuerde daraus eine 0x0-Leinwand machen.
            if (!breite || !hoehe) { return; }
            var alt = letzteGroesse[id];
            if (alt && alt.breite === breite && alt.hoehe === hoehe) { return; }
            letzteGroesse[id] = { breite: breite, hoehe: hoehe };
            // Ausserhalb des Rueckrufs zeichnen: Der Browser fasst mehrere
            // Aenderungen desselben Frames zusammen, und was hier passiert,
            // loest keine weitere Runde im selben Durchgang aus.
            global.requestAnimationFrame(function () {
                var c = instanzen[id];
                if (!c || typeof c.resize !== 'function') { return; }
                c.resize();
                if (anpasser[id]) { anpasser[id](); }
            });
        });
    }) : null;

    // Die Content-Box eines Elements, gerechnet wie der ResizeObserver sie
    // meldet (contentRect: ohne Innenabstand und Rahmen). clientWidth allein
    // reichte nicht - es zaehlt den Innenabstand mit, und ein Container mit
    // Padding haette bei jedem Zeichnen eine scheinbare Groessenaenderung
    // ergeben.
    function contentGroesse(el) {
        var px = function (v) { return parseFloat(v) || 0; };
        var b = el.clientWidth || 0;
        var h = el.clientHeight || 0;
        var cs = global.getComputedStyle ? global.getComputedStyle(el) : null;
        if (cs) {
            b -= px(cs.paddingLeft) + px(cs.paddingRight);
            h -= px(cs.paddingTop) + px(cs.paddingBottom);
        }
        return { breite: Math.round(Math.max(0, b)), hoehe: Math.round(Math.max(0, h)) };
    }

    function beobachten(el) {
        if (!beobachter || !el) { return; }
        // Die Groesse BEIM ZEICHNEN als Ausgangswert eintragen. Ein
        // ResizeObserver meldet sich unmittelbar nach observe() einmal mit
        // der aktuellen Groesse, ganz ohne Aenderung - und weil <main> beim
        // Auto-Reload ausgetauscht wird, passiert das bei JEDEM Neuzeichnen
        // erneut. Ohne diesen Eintrag galt dieses Anfangs-Ereignis als
        // Groessenaenderung, und das resize() im naechsten Frame brach die
        // gerade begonnene Animation ab: Der Zeiger stand sofort auf dem
        // Zielwert, waehrend die Zahl darunter weiterzaehlte (valueAnimation
        // haengt am Text, nicht am Layout) - genau der Nutzerbefund "nur der
        // Zahlenwert zaehlt hoch, aber nicht der Graph".
        //
        // Gemessen mit virtueller Uhr (Frames von Hand getaktet, weil Chrome
        // Timer in einem Hintergrund-Tab auf 1 Hz drosselt): drei Frames
        // nach dem Zeichnen stand der Zeiger mitten in der Bewegung, direkt
        // nach resize() auf dem Endwert, danach bewegte er sich nicht mehr.
        //
        // Ein Element ohne Ausdehnung (verstecktes Panel, Kachel im Aufbau)
        // bekommt KEINEN Eintrag: Dort ist das erste echte Ereignis die
        // Groesse, mit der ueberhaupt erst gezeichnet werden kann.
        var g = contentGroesse(el);
        if (g.breite && g.hoehe) { letzteGroesse[el.id] = g; }
        beobachter.observe(el);
    }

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
        beobachten(el);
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
            // animation ausdruecklich WIEDER einschalten. setOption() fuehrt
            // Optionen zusammen, und gaugeOption()/temperaturGaugeOption()/
            // busPolarOption()/loadGaugeOption() tragen selbst kein
            // animation-Feld - das false des Seed-Frames blieb dadurch
            // stehen, und der Zeiger stand ohne jede Bewegung beim neuen
            // Wert. Gemessen mit echarts 5.6.0: nach dem zweiten
            // setOption() ohne dieses Feld meldet getOption().animation
            // weiter false.
            //
            // Sichtbar war der Fehler nur ab dem ersten Auto-Reload: Beim
            // allerersten Zeichnen ist kein alter Wert bekannt, dieser
            // Zweig laeuft also nicht, und die Gauge baut sich mit der
            // Standardanimation von 0 auf.
            option.animation = true;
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
    // Groessenmassstab EINER Gauge. Die Pixelzahlen weiter unten (Bandbreite,
    // Abstaende, Schriftgroessen) sind fuer einen Kasten von GAUGE_BASIS
    // Pixeln gezeichnet - auf der Geraeteseite hat jede Gauge diese Groesse.
    // Auf einer Dashboard-Kachel bestimmt sie der Partner, und dort standen
    // dieselben Zahlen quer ueber dem Zeiger (Nutzerbefund: "bei kleinen
    // Kacheln ist die Schrift viel zu gross").
    //
    // Gerechnet wird mit der KLEINEREN Seite: Eine breite, flache Kachel hat
    // fuer eine Gauge genauso wenig Platz wie eine schmale, hohe.
    var GAUGE_BASIS = 200;
    function gaugeMass(domId) {
        var el = document.getElementById(domId);
        var seite = el ? Math.min(el.clientWidth || 0, el.clientHeight || 0) : 0;
        if (!seite) { return { s: 1, klein: false }; }
        return {
            s: Math.max(0.4, Math.min(1.4, seite / GAUGE_BASIS)),
            // Darunter ist fuer die Skalenbeschriftung kein Platz - sie waere
            // laenger als der Zeiger. Lieber weglassen als uebereinander
            // schreiben (Nutzerwunsch: "da muss die Skala ausgeblendet sein").
            klein: seite < 150
        };
    }
    function gpx(m, wert) { return Math.max(1, Math.round(wert * m.s)); }

    // zone (optional): der Wert, nach dem die Farbe bestimmt wird, wenn er vom
    // angezeigten abweicht - die CPU-Auslastung faerbt sich nach dem Mittelwert
    // der letzten sechs Stichproben, angezeigt wird der aktuelle Wert.
    function gaugeOption(wert, min, max, warnAb, fehlerAb, einheit, m, zone) {
        m = m || { s: 1, klein: false };
        var text = token('--fm-text-muted', '#5c6d65');
        var f = zonenfarben();
        var fVoll = zonenfarbenVoll();
        var spanne = (max - min) || 1;
        var farbe = fVoll.ok;
        var zw = (zone === undefined || zone === null) ? wert : zone;
        if (zw >= fehlerAb) {
            farbe = fVoll.fehler;
        } else if (zw >= warnAb) {
            farbe = fVoll.warn;
        }
        return {
            series: [{
                type: 'gauge',
                // Eingezogen und hoeher gesetzt (Nutzerbefund 2026-09-24:
                // "die Skala ist nicht komplett lesbar"): Bei 87% lagen die
                // aeussersten Zahlen 0 und 100 am Rand der Box, und der
                // grosse Wert in der Mitte stand zwischen ihnen. Mit 80%
                // und dem Wert UNTER dem Zifferblatt (detail.offsetCenter)
                // hat beides Platz.
                center: ['50%', '48%'],
                radius: '80%',
                min: min,
                max: max,
                itemStyle: { color: farbe },
                progress: { show: false },
                pointer: { itemStyle: { color: farbe }, length: '55%', width: gpx(m, 5) },
                axisLine: {
                    lineStyle: {
                        width: gpx(m, 22),
                        color: [
                            [Math.max(0, Math.min(1, (warnAb - min) / spanne)), f.ok],
                            [Math.max(0, Math.min(1, (fehlerAb - min) / spanne)), f.warn],
                            [1, f.fehler]
                        ]
                    }
                },
                axisTick: { show: !m.klein, distance: -gpx(m, 22), length: gpx(m, 6), lineStyle: { color: text, width: 1 } },
                splitLine: { show: !m.klein, distance: -gpx(m, 22), length: gpx(m, 18), lineStyle: { color: text, width: 2 } },
                // distance deutlich groesser als zuvor (26) - Nutzerwunsch:
                // "Abstand zwischen der Beschriftung der Skala zur Skala
                // groesser - ueberschneidet sich aktuell".
                axisLabel: { show: !m.klein, color: text, distance: gpx(m, 32), fontSize: gpx(m, 11), formatter: zahlLokal },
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
                    // UNTER dem Zifferblatt statt darin: In der Mitte stiess die
                    // Zahl an die Skalenbeschriftungen 0 und 100. Prozent-
                    // angabe, waechst also mit dem Radius mit.
                    offsetCenter: [0, '78%'],
                    valueAnimation: true, color: farbe, fontSize: gpx(m, 22),
                    formatter: function (value) { return zahlLokal(Math.round(value)) + '\u00a0' + einheit; }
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
    function temperaturGaugeOption(wert, min, max, warnAb, fehlerAb, einheit, m) {
        m = m || { s: 1, klein: false };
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
            center: ['50%', '56%'],
            // Weiter eingezogen als die 72% von frueher: Die Beschriftung
            // liegt bei dieser Bauart AUSSEN (axisLabel.distance negativ),
            // und 0 wie 100 wurden vom Kastenrand angeschnitten
            // (Nutzerbefund 2026-09-24). Gemessen an einem Kasten von
            // 243x266: bei 66% steht die ganze Skala frei.
            radius: '66%',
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
                // unten am Grenzring (Radius 66%, Breite 26 - die Breite
                // durfte nicht kleiner werden, weil eine schmalere axisLine
                // an dieser Stelle die Beschriftung rotieren liess).
                Object.assign({}, basis, {
                    radius: '60%',
                    splitNumber: 10,
                    itemStyle: { color: innenFarbe },
                    progress: { show: true, width: gpx(m, 18) },
                    pointer: { show: false },
                    // Kein sichtbarer Hintergrund/Spur (Nutzerwunsch: "der
                    // Hintergrund muss 100% transparent sein") - nur der
                    // gefuellte Wertbalken selbst ist zu sehen.
                    axisLine: { lineStyle: { width: gpx(m, 18), color: [[1, 'transparent']] } },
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
                        valueAnimation: true, width: '60%', lineHeight: gpx(m, 34), borderRadius: 8,
                        offsetCenter: [0, '-8%'], fontSize: gpx(m, einheit.length > 2 ? 22 : 30), fontWeight: 'bolder',
                        formatter: function (value) { return zahlLokal(Math.round(value)) + '\u00a0' + einheit; },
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
                    axisLine: { lineStyle: { width: gpx(m, 26), color: grenzenFarben } },
                    axisTick: { show: !m.klein, distance: -gpx(m, 38), splitNumber: 5, lineStyle: { width: 1, color: grau } },
                    splitLine: { show: !m.klein, distance: -gpx(m, 44), length: gpx(m, 12), lineStyle: { width: 2, color: grau } },
                    axisLabel: { show: !m.klein, distance: -gpx(m, 4), color: grau, fontSize: gpx(m, 11) },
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
                    formatter: function (value, idx) { return (idx % 2 === 0 && value > 0) ? zahlLokal(value) : ''; }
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
    function verlaufYAchse(serien, einheit) {
        var werte = [];
        serien.forEach(function (s) {
            s.daten.forEach(function (p) { if (p[1] !== null) { werte.push(p[1]); } });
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
        var unten = Math.round((min - puffer) * 100) / 100;
        var oben = Math.round((max + puffer) * 100) / 100;
        // Der Puffer schiebt keine Achse unter 0, wenn kein Wert negativ ist,
        // und keine Prozentachse ueber 100 (CPU-Kachel zeigte -30 bis 120).
        if (min >= 0 && unten < 0) { unten = 0; }
        if (einheit === '%' && max <= 100 && oben > 100) { oben = 100; }
        return { min: unten, max: oben };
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

    // Jede Zahl, die in einem Diagramm erscheint, in der Sprache der Seite -
    // aus demselben Grund wie die Zeitachse darueber. ECharts formatiert eine
    // Achsenbeschriftung ohne eigenen formatter selbst, und zwar IMMER nach
    // englischer Konvention: "12,345" statt des deutschen "12.345"
    // (Nutzerfund an der Y-Achse). Wo eine Formatierfunktion die Zahl bisher
    // roh zurueckgab, fehlte der Tausenderpunkt ganz UND das Dezimalkomma
    // ("12.5" statt "12,5") - derselbe Fehler, nur anders sichtbar.
    //
    // Die Nachkommastellen werden NICHT festgelegt, sondern aus der Zahl
    // uebernommen: eine Achse mit den Schritten 0,5 / 1 / 1,5 darf nicht auf
    // 0 / 1 / 2 zusammenfallen, und ein Messwert soll seine Genauigkeit
    // behalten. Der Deckel bei 10 Stellen faengt Gleitkomma-Artefakte ab
    // (0.30000000000000004), wie sie beim Berechnen von Achsenschritten
    // entstehen koennen.
    function zahlLokal(wert) {
        var n = Number(wert);
        if (!isFinite(n)) {
            return String(wert);
        }
        // toFixed(10) kappt das Artefakt, das erneute Number() wirft die
        // dabei angehaengten Nullen wieder weg - erst DANACH zaehlen die
        // Nachkommastellen. Ein blosses Deckeln ueber minimumFractionDigits
        // taete das Gegenteil und fuellte auf "0,3000000000" auf (vom Test
        // gefunden).
        var s = String(Number(n.toFixed(10)));
        // Exponentialschreibweise (1e-7) hat keine Nachkommastellen in
        // diesem Sinn - solche Werte bleiben, wie sie sind.
        if (s.indexOf('e') !== -1 || s.indexOf('E') !== -1) {
            return s;
        }
        var punkt = s.indexOf('.');
        var stellen = punkt === -1 ? 0 : s.length - punkt - 1;
        return Number(s).toLocaleString(verlaufDeutsch() ? 'de-DE' : 'en-US', {
            minimumFractionDigits: stellen, maximumFractionDigits: stellen
        });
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
            // Luecken-Punkte (mitLuecken()) tragen null und gehoeren nicht
            // in den Tooltip.
            params = params.filter(function (p) { return p.value && p.value[1] !== null; });
            if (!params.length) {
                return '';
            }
            var zeilen = params.map(function (p) {
                // Einheit mit GESCHUETZTEM Leerzeichen zum Wert (U+00A0,
                // Nutzervorgabe 2026-09-25/27) - dieselbe Schreibweise wie
                // im Kartenkopf, auf der Kachel und in der Wertspalte.
                return p.marker + ' ' + p.seriesName + ': <b>' + zahlLokal(p.value[1])
                    + (einheit ? '\u00a0' + einheit : '') + '</b>';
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
    //
    // {HH} (Grossbuchstaben), NICHT {hh}: ECharts unterscheidet bei diesen
    // Zeit-Tokens zwischen 24-Stunden ({HH}/{H}, 00-23) und 12-Stunden
    // ({hh}/{h}, 1-12) OHNE jede AM/PM-Kennzeichnung. Mit {hh} zeigte die
    // Achse fuer 20:00 Uhr schlicht "08:00" (Nutzerfund) - kein Zeitzonen-
    // oder Locale-Problem, ein falsches Formatzeichen.
    function verlaufZeitachsenFormat() {
        return verlaufDeutsch()
            ? { year: '{MM}.{yyyy}', month: '{dd}.{MM}.', day: '{dd}.{MM}.',
                hour: '{HH}:{mm}', minute: '{HH}:{mm}', second: '{HH}:{mm}:{ss}',
                none: '{dd}.{MM}. {HH}:{mm}' }
            : { year: '{yyyy}-{MM}', month: '{MM}-{dd}', day: '{MM}-{dd}',
                hour: '{HH}:{mm}', minute: '{HH}:{mm}', second: '{HH}:{mm}:{ss}',
                none: '{yyyy}-{MM}-{dd} {HH}:{mm}' };
    }

    // Vereinfachte Verlaufs-Kachel (Uebersicht-Reiter, unter dem Live-Grid) -
    // Nutzerwunsch: "kleiner", "im Stil der schon bestehenden Live Gauge
    // Diagramme". Keine Achsen, keine Legende (die steht als HTML unter der
    // Kachel, siehe ms_verlauf_kachel_rendern() in miniserver.php), nur
    // Linie + Tooltip.
    //
    // Die Linie waechst BEIM OEFFNEN ein und bei jedem weiteren Zeichnen
    // NICHT mehr (Nutzervorgabe 2026-09-27) - verlaufMini() entscheidet das
    // je Kachel, siehe dort. Die Option selbst traegt kein animation-Feld:
    // Ein festes animation:false hatte die Kachel auch beim Oeffnen stumm
    // gestellt, ein festes true liess sie alle 15 Sekunden neu einwachsen.
    // Die Gauge-Technik aus init() ("vom letzten Wert animieren") passt hier
    // nicht: Sie seedet EINEN Datenpunkt, nicht eine ganze Zeitreihe.
    var MS_JE_TAG = 24 * 60 * 60 * 1000;

    /**
     * Fehlen Messwerte (Gateway aus, Verbindung weg), zog ECharts die Linie
     * ueber die Luecke, als haette es Werte gegeben. Ist ein Abstand mehr
     * als dreimal so gross wie der uebliche (Median), steht dort ein Punkt
     * mit null - die Linie bricht ab.
     */
    function mitLuecken(daten) {
        if (!daten || daten.length < 3 || !Array.isArray(daten[0])) {
            return daten;
        }
        var abst = [];
        for (var i = 1; i < daten.length; i++) {
            abst.push(daten[i][0] - daten[i - 1][0]);
        }
        abst.sort(function (a, b) { return a - b; });
        var median = abst[Math.floor(abst.length / 2)];
        if (!(median > 0)) {
            return daten;
        }
        var aus = [daten[0]];
        for (i = 1; i < daten.length; i++) {
            if (daten[i][0] - daten[i - 1][0] > median * 3) {
                aus.push([daten[i - 1][0] + median, null]);
            }
            aus.push(daten[i]);
        }
        return aus;
    }

    function verlaufMiniOption(serien, typ) {
        var eTyp = typ === 'balken' ? 'bar' : 'line';
        var border = token('--fm-border', '#dde5e0');
        var achseX = verlaufXAchse(MS_JE_TAG);
        var achseY = verlaufYAchse(serien);
        var eSerien = serien.map(function (s) {
            var farbe = verlaufFarbe(s.rolle);
            var eintrag = {
                name: s.name, type: eTyp, data: eTyp === 'line' ? mitLuecken(s.daten) : s.daten, showSymbol: false,
                lineStyle: { width: s.rolle === 'sekundaer' ? 1.5 : 2, color: farbe },
                itemStyle: eTyp === 'bar' ? { color: farbe } : undefined
            };
            if (s.rolle !== 'sekundaer' && eTyp === 'line') {
                eintrag.areaStyle = { color: alpha(farbe, 0.12) };
            }
            return eintrag;
        });
        return {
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

    // Vollbild-Verlauf (systemchart.php) - echte Achsen, Legende ab
    // zwei Reihen, Zoom per Schieberegler (unten) und Mausrad/Ziehen (im
    // Diagramm selbst) - Vorbild die ECharts-Vorlage "line-aqi".
    //
    // ohneZoom: ohne den Schieberegler unten (Dashboard-Kachel,
    // Nutzerwunsch 2026-09-24). Er kostet dort 36 Pixel Hoehe - auf einer
    // kleinen Kachel ein Viertel des Diagramms -, und wer ein Dashboard auf
    // einen Monitor haengt, zieht dort keinen Ausschnitt auf. Das Zoomen im
    // Diagramm selbst (Mausrad, Ziehen) bleibt, es kostet keinen Platz.
    function verlaufGrossOption(serien, einheit, spanneMs, typ, ohneZoom) {
        var eTyp = typ === 'balken' ? 'bar' : 'line';
        var text = token('--fm-text', '#182620');
        var muted = token('--fm-text-muted', '#5c6d65');
        var border = token('--fm-border', '#dde5e0');
        var achseX = verlaufXAchse(spanneMs || MS_JE_TAG);
        var achseY = verlaufYAchse(serien, einheit);
        var eSerien = serien.map(function (s) {
            var farbe = verlaufFarbe(s.rolle);
            var eintrag = {
                name: s.name, type: eTyp, data: eTyp === 'line' ? mitLuecken(s.daten) : s.daten, showSymbol: false,
                lineStyle: { width: s.rolle === 'sekundaer' ? 1.5 : 2, color: farbe },
                itemStyle: eTyp === 'bar' ? { color: farbe } : undefined
            };
            if (s.rolle !== 'sekundaer' && eTyp === 'line') {
                eintrag.areaStyle = { color: alpha(farbe, 0.08) };
            }
            return eintrag;
        });
        var option = {
            color: serien.map(function (s) { return verlaufFarbe(s.rolle); }),
            // Ohne Schieberegler faellt unten dessen Platz weg (Regler 24
            // hoch, 32 ueber dem Rand) - uebrig bleibt, was die Zeitachse
            // selbst braucht.
            grid: { left: 52, right: 24, top: serien.length > 1 ? 36 : 16, bottom: ohneZoom ? 34 : 76 },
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
                axisLabel: {
                    color: muted, fontSize: 11, showMinLabel: false, showMaxLabel: false,
                    formatter: zahlLokal
                },
                splitLine: { lineStyle: { color: border } }, min: achseY.min, max: achseY.max
            },
            tooltip: {
                trigger: 'axis', axisPointer: { type: 'cross', lineStyle: { color: border } },
                textStyle: { fontSize: 12 }, formatter: verlaufTooltipFormatter(einheit)
            },
            dataZoom: ohneZoom ? [{ type: 'inside', start: 0, end: 100 }] : [
                { type: 'inside', start: 0, end: 100 },
                { type: 'slider', start: 0, end: 100, height: 24, bottom: 32,
                    borderColor: border, fillerColor: alpha(verlaufFarbe('primaer'), 0.12),
                    handleStyle: { color: verlaufFarbe('primaer') }, textStyle: { color: muted, fontSize: 10 },
                    // Ohne diese Farben zeichnet ECharts Leiste und Datenschatten
                    // in festem Hellgrau - im dunklen Theme ein heller Balken.
                    moveHandleStyle: { color: border },
                    dataBackground: { lineStyle: { color: border }, areaStyle: { color: alpha(muted, 0.15) } },
                    selectedDataBackground: { lineStyle: { color: muted }, areaStyle: { color: alpha(muted, 0.25) } } }
            ],
            // Fuer den Bereich-Zoom-Knopf (Nutzerwunsch: "ein Fenster mit der
            // Maus aufziehen", zoomt X UND Y zugleich - das eingebaute
            // dataZoom oben zoomt nur X). Kein eigenes Toolbox-Icon (siehe
            // bereichZoomAktivieren() unten) - die Brush-Komponente selbst
            // ist nur die Infrastruktur, aktiviert wird sie ueber
            // dispatchAction() vom eigenen Knopf aus. Die blosse Anwesenheit
            // einer brush-Komponente laesst ECharts von sich aus eine
            // toolbox-Komponente mit dem eingebauten "Box Select"-Knopf
            // einblenden (gemessen, auch bei brush.toolbox: []) - deshalb
            // die toolbox unten explizit abschalten.
            brush: {
                xAxisIndex: 0, yAxisIndex: 0,
                brushStyle: { borderWidth: 1, color: alpha(verlaufFarbe('primaer'), 0.15), borderColor: verlaufFarbe('primaer') },
                removeOnClick: true
            },
            toolbox: { show: false },
            series: eSerien
        };
        if (serien.length > 1) {
            option.legend = { top: 0, right: 0, textStyle: { color: text, fontSize: 12 }, itemWidth: 14, itemHeight: 8 };
        }
        return option;
    }

    global.FMCharts = {
        // $kompakt schaltet die Groessenanpassung EIN. Ohne sie bleibt es bei
        // den handverlesenen Pixelzahlen aus gaugeOption() - genau so, wie
        // die Gauges auf der Geraeteseite seit jeher aussehen.
        //
        // Die Trennung ist Absicht (Nutzerbefund 2026-09-24: "durch
        // Aenderungen an den Dashboards skalieren die Gauges in den
        // Uebersichten nicht mehr richtig"): Auf der Geraeteseite bestimmt
        // das Raster die Kastengroesse, dort waren die Zahlen schon richtig.
        // Auf einer Dashboard-Kachel bestimmt sie der Partner, und nur dort
        // muessen sie mitgehen.
        prozentGauge: function (domId, wert, warnAb, fehlerAb, einheit, kompakt, zone) {
            var mass = function () { return kompakt ? gaugeMass(domId) : null; };
            var c = init(domId, gaugeOption(wert, 0, 100, warnAb, fehlerAb, einheit || '%', mass(), zone), wert);
            // Beim Aendern der Kastengroesse reicht chart.resize() nicht: Die
            // Bandbreiten und Schriftgroessen stehen als Pixelzahlen in der
            // Option und wuerden mitwandern, nicht mitwachsen. Deshalb hier
            // ein Anpasser, den der Groessenbeobachter aufruft - nur im
            // kompakten Betrieb, sonst gaebe es nichts anzupassen.
            if (kompakt) {
                anpasser[domId] = function () {
                    var akt = instanzen[domId];
                    if (akt) { akt.setOption(gaugeOption(wert, 0, 100, warnAb, fehlerAb, einheit || '%', mass(), zone)); }
                };
            }
            return c;
        },
        temperaturGauge: function (domId, wert, min, max, warnAb, fehlerAb, einheit, kompakt) {
            var mass = function () { return kompakt ? gaugeMass(domId) : null; };
            var c = init(domId, temperaturGaugeOption(wert, min, max, warnAb, fehlerAb, einheit, mass()), wert);
            if (kompakt) {
                anpasser[domId] = function () {
                    var akt = instanzen[domId];
                    if (akt) { akt.setOption(temperaturGaugeOption(wert, min, max, warnAb, fehlerAb, einheit, mass())); }
                };
            }
            return c;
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
        // animieren"-Situation.
        //
        // Animiert wird NUR beim ersten Zeichnen dieser Kachel, also wenn der
        // Partner die Seite oeffnet (Nutzervorgabe 2026-09-27: "die Charts
        // sollen bei Aktualisierung nicht animiert werden, nur wenn man den
        // Reiter oeffnet"). fm.js zeichnet die Kachel bei JEDEM Auto-Reload
        // neu (initCharts() liest den Datenblock des ausgetauschten <main>
        // erneut) - ohne diese Unterscheidung waechst dieselbe Linie alle 15
        // Sekunden von vorn ein.
        //
        // Der Merker liegt im Modul, nicht am Element: <main> wird beim
        // Auto-Reload ausgetauscht, das Element ist danach ein anderes -
        // eine Markierung daran waere bei jedem Reload wieder weg. Diese
        // Datei selbst wird dabei nicht neu geladen, der Merker ueberlebt
        // also genau so lange wie die Seite (ein echter Seitenaufruf setzt
        // ihn zurueck, und genau dann soll die Kachel ja einwachsen).
        verlaufMini: function (domId, serien, typ) {
            var el = document.getElementById(domId);
            if (!el || typeof echarts === 'undefined') {
                return null;
            }
            if (instanzen[domId]) {
                instanzen[domId].dispose();
                delete instanzen[domId];
            }
            var chart = echarts.init(el);
            beobachten(el);
            var opt = verlaufMiniOption(serien, typ);
            opt.animation = !Object.prototype.hasOwnProperty.call(schonGezeichnet, domId);
            schonGezeichnet[domId] = true;
            chart.setOption(opt);
            instanzen[domId] = chart;
            return chart;
        },
        verlaufGross: function (domId, serien, einheit, spanneMs, typ, ohneZoom) {
            var el = document.getElementById(domId);
            if (!el || typeof echarts === 'undefined') {
                return null;
            }
            if (instanzen[domId]) {
                instanzen[domId].dispose();
                delete instanzen[domId];
            }
            var chart = echarts.init(el);
            beobachten(el);
            chart.setOption(verlaufGrossOption(serien, einheit, spanneMs, typ, ohneZoom), true); // true: Optionen NICHT mit der vorigen Stufe zusammenfuehren
            instanzen[domId] = chart;
            return chart;
        },
        // CSV-Download der gerade angezeigten Reihe(n) - Nutzerwunsch
        // (chart.php/systemchart.php, Download-Knopf oben rechts). Rein
        // clientseitig: die Daten liegen als Serien (dasselbe Format wie an
        // verlaufGross()) schon im Browser, kein Server-Endpunkt noetig.
        // Semikolon als Trennzeichen (deutsches Excel oeffnet eine Komma-
        // CSV bei deutschem Gebietsschema sonst als eine einzige Spalte),
        // UTF-8-BOM voran, damit Excel unter Windows Umlaute in den
        // Reihennamen (z.B. "Aussentemperatur") richtig erkennt.
        csvExport: function (dateiname, serien) {
            var pad = function (n) { return (n < 10 ? '0' : '') + n; };
            var zeitText = function (ms) {
                var d = new Date(ms);
                return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' '
                    + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
            };
            var alleZeiten = {};
            serien.forEach(function (s) {
                s.daten.forEach(function (p) { alleZeiten[p[0]] = true; });
            });
            var zeitListe = Object.keys(alleZeiten).map(Number).sort(function (a, b) { return a - b; });
            var werteJeReihe = serien.map(function (s) {
                var karte = {};
                s.daten.forEach(function (p) { karte[p[0]] = p[1]; });
                return karte;
            });
            var zeile = function (teile) { return teile.join(';'); };
            var zeilen = [zeile(['Zeitpunkt'].concat(serien.map(function (s) { return s.name; })))];
            zeitListe.forEach(function (t) {
                var werte = werteJeReihe.map(function (karte) {
                    return Object.prototype.hasOwnProperty.call(karte, t) ? String(karte[t]) : '';
                });
                zeilen.push(zeile([zeitText(t)].concat(werte)));
            });
            var blob = new Blob(['﻿' + zeilen.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
            var url = URL.createObjectURL(blob);
            var a = document.createElement('a');
            a.href = url;
            a.download = dateiname;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
        },
        // Bild-Export ueber die vorhandene ECharts-Instanz (Nutzerwunsch:
        // eigener Knopf im selben Design wie der CSV-Download statt
        // ECharts' eingebauter Toolbox, die anders aussah und mitten im
        // Diagramm sass). backgroundColor explizit, sonst exportiert
        // ECharts einen transparenten Hintergrund - im Dunkelmodus waere
        // dunkler Text auf transparent kaum lesbar, wenn das Bild spaeter
        // auf hellem Grund landet (E-Mail, Dokument).
        bildExport: function (domId, dateiname) {
            var chart = instanzen[domId];
            if (!chart) {
                return;
            }
            var url = chart.getDataURL({
                type: 'png', pixelRatio: 2, backgroundColor: token('--fm-card-bg', '#ffffff')
            });
            var a = document.createElement('a');
            a.href = url;
            a.download = dateiname;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
        },
        // Sichtbarer Zeitbereich der X-Achse gerade jetzt - kombiniert die
        // ZWEI unabhaengigen Zoom-Wege dieses Diagramms: xAxis.min/max
        // selbst (vom Bereich-Zoom-Knopf direkt gesetzt, siehe
        // bereichZoomAktivieren()) als AEUSSERE Grenze, und dataZoom[0].
        // start/end (Mausrad/Schieberegler, ein Prozentsatz DAVON) als
        // zusaetzliche Einschraenkung darin. null = kein Diagramm/keine
        // Achsengrenzen bekannt, dann zeigt der Aufrufer alles.
        sichtbarerZeitbereich: function (domId) {
            var chart = instanzen[domId];
            if (!chart) {
                return null;
            }
            var opt = chart.getOption();
            var xAxisOpt = opt.xAxis && opt.xAxis[0];
            if (!xAxisOpt || typeof xAxisOpt.min !== 'number' || typeof xAxisOpt.max !== 'number') {
                return null;
            }
            var dz = opt.dataZoom && opt.dataZoom[0];
            var start = dz && typeof dz.start === 'number' ? dz.start : 0;
            var end = dz && typeof dz.end === 'number' ? dz.end : 100;
            var spanne = xAxisOpt.max - xAxisOpt.min;
            return { von: xAxisOpt.min + spanne * start / 100, bis: xAxisOpt.min + spanne * end / 100 };
        },
        // Nutzerwunsch: der CSV-Download soll nur den gerade sichtbaren
        // (gezoomten) Ausschnitt exportieren, nicht die komplette Reihe -
        // bei mehrjaehrigen Stundenwerten waere "alles" sonst unnoetig
        // riesig. Ohne erkennbaren Zoom (sichtbarerZeitbereich() liefert
        // null) bleiben die Reihen unveraendert.
        serienImSichtbarenBereich: function (domId, serien) {
            var bereich = this.sichtbarerZeitbereich(domId);
            if (!bereich) {
                return serien;
            }
            return serien.map(function (s) {
                return {
                    name: s.name, rolle: s.rolle,
                    daten: s.daten.filter(function (p) { return p[0] >= bereich.von && p[0] <= bereich.bis; })
                };
            });
        },
        // Bereich-Zoom per Maus (Nutzerfrage: "bietet ECharts eine Funktion
        // zum Zoomen, indem man ein Fenster mit der Maus aufzieht" - ja,
        // ueber die Brush-Komponente, hier ohne deren eigene Toolbox-Optik,
        // ausgeloest vom eigenen Knopf im selben Design wie Download/
        // Kamera). Ein Klick aktiviert den Ziehen-Cursor; das naechste
        // gezogene Rechteck setzt xAxis/yAxis min/max auf den markierten
        // Datenbereich (BEIDE Achsen, anders als das eingebaute dataZoom
        // oben, das nur die Zeitachse zoomt) und schaltet sich danach
        // selbst wieder ab - kein Dauerzustand, der normale Klicks im
        // Diagramm (Tooltip) sonst staendig als Rechteck-Ziehen missdeuten
        // wuerde. Zurueck zur vollen Ansicht: Stufe wechseln (24 Std./
        // Stundenwerte baut das Diagramm ohnehin komplett neu auf).
        bereichZoomAktivieren: function (domId) {
            var chart = instanzen[domId];
            if (!chart) {
                return;
            }
            chart.dispatchAction({
                type: 'takeGlobalCursor', key: 'brush',
                brushOption: { brushType: 'rect', brushMode: 'single' }
            });
            var handler = function (params) {
                chart.off('brushEnd', handler);
                chart.dispatchAction({ type: 'brush', areas: [] });
                chart.dispatchAction({ type: 'takeGlobalCursor', key: 'brush', brushOption: { brushType: false } });
                var area = params.areas && params.areas[0];
                if (!area || !area.coordRange) {
                    return;
                }
                var xr = area.coordRange[0], yr = area.coordRange[1];
                chart.setOption({ xAxis: { min: xr[0], max: xr[1] }, yAxis: { min: yr[0], max: yr[1] } });
            };
            chart.on('brushEnd', handler);
        },

        // Alle gehaltenen Instanzen neu vermessen. Gebraucht vom Dashboard:
        // Gridstack aendert die Pixelgroesse einer Kachel, ohne dass sich das
        // Fenster aendert - echarts hoert aber nur auf resize des FENSTERS
        // (siehe der Listener weiter oben), und das Diagramm bliebe sonst in
        // der alten Groesse stehen.
        resizeAlle: function () {
            Object.keys(instanzen).forEach(function (k) {
                if (instanzen[k] && typeof instanzen[k].resize === 'function') {
                    instanzen[k].resize();
                }
            });
        },

        // Eine Instanz entsorgen und vergessen. Gebraucht vom Dashboard,
        // wenn eine Kachel VERSCHWINDET (entfernt oder Raster neu aufgebaut):
        // init() entsorgt nur beim Wiederverwenden derselben domId, ein
        // ersatzlos entfernter Knoten bliebe sonst als Instanz stehen - und
        // der globale resize-Listener oben liefe fuer immer auf einem
        // abgehaengten Element.
        entsorge: function (domId) {
            if (instanzen[domId]) {
                // Den Beobachter VOR dem dispose() abmelden: getDom() liefert
                // danach nichts mehr, und ein weiter beobachteter Knoten
                // riefe resize() auf einer entsorgten Instanz.
                if (beobachter && typeof instanzen[domId].getDom === 'function') {
                    var el = instanzen[domId].getDom();
                    if (el) { beobachter.unobserve(el); }
                }
                instanzen[domId].dispose();
                delete instanzen[domId];
            }
            delete letzteWerte[domId];
            delete anpasser[domId];
            delete letzteGroesse[domId];
        },

        // Ein/Aus-Schalter fuer eine Daueranzeige auf einem Monitor
        // (Nutzerwunsch). Ein voller Seiten-Reload statt eines AJAX-Nachladens
        // - einfacher als ein zweiter JSON-Endpunkt fuer dieselben Daten, und
        // ein Reload setzt Zoom/Zeitraum ohnehin wieder auf die 24-Std.-
        // Ausgangsansicht zurueck, was fuer eine Daueranzeige eher erwuenscht
        // ist als ein staendig staerker verschobener Ausschnitt. Der
        // Ein/Aus-Zustand selbst braucht keinen eigenen Speicher: Ist der
        // Schalter beim Auslösen AUS, steht hier laengst kein Timer mehr, der
        // Reload findet also gar nicht erst statt - nach einem Reload greift
        // wieder die servergesetzte Vorgabe (Standard: ein).
        autoRefreshEinrichten: function (knopf, intervallMs) {
            if (!knopf) {
                return;
            }
            var timer = null;
            var verpasst = false;
            document.addEventListener('visibilitychange', function () {
                if (!document.hidden && verpasst && timer) {
                    window.location.reload();
                }
            });
            function starten() {
                if (timer) {
                    return;
                }
                // Im Hintergrund-Tab nicht neu laden (Serveroptimierung M13) -
                // die Seite samt echarts jede Minute neu zu parsen war die
                // teuerste Form des Takts. Nachgeholt beim Zurueckkehren.
                timer = setInterval(function () {
                    if (document.hidden) { verpasst = true; return; }
                    window.location.reload();
                }, intervallMs);
            }
            function stoppen() {
                if (timer) {
                    clearInterval(timer);
                    timer = null;
                }
            }
            if (knopf.classList.contains('fm-aktiv')) {
                starten();
            }
            knopf.addEventListener('click', function () {
                var aktiv = knopf.classList.toggle('fm-aktiv');
                knopf.setAttribute('aria-pressed', aktiv ? 'true' : 'false');
                if (aktiv) {
                    starten();
                } else {
                    stoppen();
                }
            });
        }
    };

    // zahlLokal() gehoert in die OEFFENTLICHE Schnittstelle, nicht nur in den
    // Testexport darunter: Jede Stelle ausserhalb eines Diagramms, die einen
    // Messwert hinschreibt, braucht dieselbe Schreibweise wie die Achsen und
    // der Tooltip daneben. dashboard.js fragte sie ab, fand sie nicht und
    // fiel auf String(wert) zurueck - der aktuelle Wert oben rechts in einer
    // Kachel stand deshalb als "20.56" da statt "20,56" (Nutzerfund).
    global.FMCharts.zahlLokal = zahlLokal;

    // Nur fuer tests/js/fm-charts-typ.test.mjs: die IIFE laeuft dort in einer
    // VM-Sandbox mit window.__FM_CHARTS_TEST__ = true, gesetzt VOR diesem
    // Skript. Im echten Browser existiert diese Variable nicht, der Zweig
    // bleibt tot - kein zusaetzliches Objekt im Produktionscode.
    if (global.__FM_CHARTS_TEST__) {
        global.FMChartsIntern = {
            verlaufMiniOption: verlaufMiniOption, verlaufGrossOption: verlaufGrossOption,
            zahlLokal: zahlLokal, gaugeOption: gaugeOption, init: init,
            verlaufTooltipFormatter: verlaufTooltipFormatter
        };
    }
})(window);
