(function (global) {
    'use strict';

    function token(name, fallback) {
        var wert = getComputedStyle(document.body).getPropertyValue(name);
        wert = wert ? wert.trim() : '';
        return wert || fallback;
    }

    function alpha(hex, deckkraft) {
        hex = String(hex).replace('#', '');
        if (hex.length !== 6) {
            return hex;
        }
        var r = parseInt(hex.substr(0, 2), 16), g = parseInt(hex.substr(2, 2), 16), b = parseInt(hex.substr(4, 2), 16);
        return 'rgba(' + r + ',' + g + ',' + b + ',' + deckkraft + ')';
    }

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

    var ZONEN_DECKKRAFT = 0.5;

    var GAUGE_GELB = '#FFC107';

    var ZONE_OK_GRAU_DECKKRAFT = 0.35;

    function zonenfarben() {
        return {
            ok: alpha(token('--fm-border', '#dde5e0'), ZONE_OK_GRAU_DECKKRAFT),
            warn: alpha(GAUGE_GELB, ZONEN_DECKKRAFT),
            fehler: alpha(token('--fm-danger', '#b3422e'), ZONEN_DECKKRAFT)
        };
    }

    function zonenfarbenVoll() {
        return {
            ok: token('--fm-accent', '#2e7d4f'),
            warn: GAUGE_GELB,
            fehler: token('--fm-danger', '#b3422e')
        };
    }

    var instanzen = {};

    var anpasser = {};

    var letzteWerte = {};

    var schonGezeichnet = {};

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

    var letzteGroesse = {};
    var beobachter = (typeof ResizeObserver !== 'undefined') ? new ResizeObserver(function (eintraege) {
        eintraege.forEach(function (e) {
            var id = e.target.id;
            if (!instanzen[id]) { return; }
            var breite = Math.round(e.contentRect.width);
            var hoehe = Math.round(e.contentRect.height);

            if (!breite || !hoehe) { return; }
            var alt = letzteGroesse[id];
            if (alt && alt.breite === breite && alt.hoehe === hoehe) { return; }
            letzteGroesse[id] = { breite: breite, hoehe: hoehe };

            global.requestAnimationFrame(function () {
                var c = instanzen[id];
                if (!c || typeof c.resize !== 'function') { return; }
                c.resize();
                if (anpasser[id]) { anpasser[id](); }
            });
        });
    }) : null;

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

            var startOption = klonMitFunktionen(option);

            startOption.series.forEach(function (s) {
                if (Array.isArray(wert)) {
                    s.data.forEach(function (d, i) { d.value = letzteWerte[domId][i]; });
                } else {
                    s.data[0].value = letzteWerte[domId];
                }
            });
            startOption.animation = false;
            chart.setOption(startOption);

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

    window.addEventListener('resize', function () {
        Object.keys(instanzen).forEach(function (id) { instanzen[id].resize(); });
    });

    var GAUGE_BASIS = 200;
    function gaugeMass(domId) {
        var el = document.getElementById(domId);
        var seite = el ? Math.min(el.clientWidth || 0, el.clientHeight || 0) : 0;
        if (!seite) { return { s: 1, klein: false }; }
        return {
            s: Math.max(0.4, Math.min(1.4, seite / GAUGE_BASIS)),

            klein: seite < 150
        };
    }
    function gpx(m, wert) { return Math.max(1, Math.round(wert * m.s)); }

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

                axisLabel: { show: !m.klein, color: text, distance: gpx(m, 32), fontSize: gpx(m, 11), formatter: zahlLokal },

                detail: {

                    offsetCenter: [0, '78%'],
                    valueAnimation: true, color: farbe, fontSize: gpx(m, 22),
                    formatter: function (value) { return zahlLokal(Math.round(value)) + '\u00a0' + einheit; }
                },
                data: [{ value: wert }]
            }]
        };
    }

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

        var innenFarbe = dunkler(farbe, 0.78);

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

            radius: '66%',
            startAngle: 200,
            endAngle: -20,
            min: min,
            max: max,
            data: [{ value: wert }]
        };
        return {
            series: [

                Object.assign({}, basis, {
                    radius: '60%',
                    splitNumber: 10,
                    itemStyle: { color: innenFarbe },
                    progress: { show: true, width: gpx(m, 18) },
                    pointer: { show: false },

                    axisLine: { lineStyle: { width: gpx(m, 18), color: [[1, 'transparent']] } },
                    axisTick: { show: false },
                    splitLine: { show: false },
                    axisLabel: { show: false },
                    anchor: { show: false },
                    title: { show: false },

                    detail: {
                        valueAnimation: true, width: '60%', lineHeight: gpx(m, 34), borderRadius: 8,
                        offsetCenter: [0, '-8%'], fontSize: gpx(m, einheit.length > 2 ? 22 : 30), fontWeight: 'bolder',
                        formatter: function (value) { return zahlLokal(Math.round(value)) + '\u00a0' + einheit; },
                        color: 'inherit'
                    }
                }),
                Object.assign({}, basis, {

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

    function busPolarOption(werte, kategorien, warnAb, fehlerAb) {
        var f = zonenfarbenVoll();
        var muted = token('--fm-text-muted', '#5c6d65');
        var max = niceAxisMax(werte, 5);
        var data = werte.map(function (w, i) {
            var farbe = w >= fehlerAb ? f.fehler : (w >= warnAb ? f.warn : f.ok);
            return { name: kategorien[i], value: w, itemStyle: { color: farbe } };
        });
        return {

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

    function verlaufFarbe(rolle) {
        return rolle === 'sekundaer' ? token('--fm-info', '#2563a8') : token('--fm-accent', '#2e7d4f');
    }

    function verlaufXAchse(spanneMs) {
        var jetzt = Date.now();
        return { min: jetzt - spanneMs, max: jetzt };
    }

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

            spanne = Math.max(Math.abs(max) * 0.1, 1);
        }
        var puffer = spanne * 0.35;

        var unten = Math.round((min - puffer) * 100) / 100;
        var oben = Math.round((max + puffer) * 100) / 100;

        if (min >= 0 && unten < 0) { unten = 0; }
        if (einheit === '%' && max <= 100 && oben > 100) { oben = 100; }
        return { min: unten, max: oben };
    }

    function verlaufDeutsch() {
        var lang = (document.documentElement.getAttribute('lang') || '').toLowerCase();
        return lang.indexOf('de') === 0;
    }

    function zahlLokal(wert) {
        var n = Number(wert);
        if (!isFinite(n)) {
            return String(wert);
        }

        var s = String(Number(n.toFixed(10)));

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

            params = params.filter(function (p) { return p.value && p.value[1] !== null; });
            if (!params.length) {
                return '';
            }
            var zeilen = params.map(function (p) {

                return p.marker + ' ' + p.seriesName + ': <b>' + zahlLokal(p.value[1])
                    + (einheit ? '\u00a0' + einheit : '') + '</b>';
            });
            return zeit + '<br>' + zeilen.join('<br>');
        };
    }

    function verlaufZeitachsenFormat() {
        return verlaufDeutsch()
            ? { year: '{MM}.{yyyy}', month: '{dd}.{MM}.', day: '{dd}.{MM}.',
                hour: '{HH}:{mm}', minute: '{HH}:{mm}', second: '{HH}:{mm}:{ss}',
                none: '{dd}.{MM}. {HH}:{mm}' }
            : { year: '{yyyy}-{MM}', month: '{MM}-{dd}', day: '{MM}-{dd}',
                hour: '{HH}:{mm}', minute: '{HH}:{mm}', second: '{HH}:{mm}:{ss}',
                none: '{yyyy}-{MM}-{dd} {HH}:{mm}' };
    }

    var MS_JE_TAG = 24 * 60 * 60 * 1000;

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

            grid: { left: 52, right: 24, top: serien.length > 1 ? 36 : 16, bottom: ohneZoom ? 34 : 76 },
            xAxis: {
                type: 'time', min: achseX.min, max: achseX.max,
                axisLine: { lineStyle: { color: border } },
                axisLabel: { color: muted, fontSize: 11, formatter: verlaufZeitachsenFormat() }
            },
            yAxis: {
                type: 'value', name: einheit || '', nameTextStyle: { color: muted },
                axisLine: { show: false },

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

                    moveHandleStyle: { color: border },
                    dataBackground: { lineStyle: { color: border }, areaStyle: { color: alpha(muted, 0.15) } },
                    selectedDataBackground: { lineStyle: { color: muted }, areaStyle: { color: alpha(muted, 0.25) } } }
            ],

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

        prozentGauge: function (domId, wert, warnAb, fehlerAb, einheit, kompakt, zone) {
            var mass = function () { return kompakt ? gaugeMass(domId) : null; };
            var c = init(domId, gaugeOption(wert, 0, 100, warnAb, fehlerAb, einheit || '%', mass(), zone), wert);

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

        busPolar: function (domId, werte, kategorien, warnAb, fehlerAb) {
            return init(domId, busPolarOption(werte, kategorien, warnAb, fehlerAb), werte);
        },

        load: function (domId, werte) {
            return init(domId, loadGaugeOption(werte), werte);
        },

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
            chart.setOption(verlaufGrossOption(serien, einheit, spanneMs, typ, ohneZoom), true);
            instanzen[domId] = chart;
            return chart;
        },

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

        resizeAlle: function () {
            Object.keys(instanzen).forEach(function (k) {
                if (instanzen[k] && typeof instanzen[k].resize === 'function') {
                    instanzen[k].resize();
                }
            });
        },

        entsorge: function (domId) {
            if (instanzen[domId]) {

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

    global.FMCharts.zahlLokal = zahlLokal;

    if (global.__FM_CHARTS_TEST__) {
        global.FMChartsIntern = {
            verlaufMiniOption: verlaufMiniOption, verlaufGrossOption: verlaufGrossOption,
            zahlLokal: zahlLokal, gaugeOption: gaugeOption, init: init,
            verlaufTooltipFormatter: verlaufTooltipFormatter
        };
    }
})(window);
