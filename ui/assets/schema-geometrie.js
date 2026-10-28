(function (global) {
    'use strict';

    var PT_ZU_PX = 96 / 72;

    var Geo = {

        schriftPx: function (pt, anzeigeBreite, bezugsBreite) {
            var basis = pt * PT_ZU_PX;
            if (!bezugsBreite || !anzeigeBreite) { return basis; }
            return basis * (anzeigeBreite / bezugsBreite);
        },

        pxZuProzent: function (px, containerPx) {
            if (!containerPx) { return 0; }
            return (px / containerPx) * 100;
        },

        prozentZuPx: function (p, containerPx) {
            return (p / 100) * containerPx;
        },

        begrenzen: function (wert, min, max) {
            if (wert < min) { return min; }
            if (wert > max) { return max; }
            return wert;
        },

        dreh: function (punkt, mitte, grad) {
            var r = grad * Math.PI / 180;
            var c = Math.cos(r);
            var s = Math.sin(r);
            var dx = punkt.x - mitte.x;
            var dy = punkt.y - mitte.y;
            return {
                x: mitte.x + dx * c - dy * s,
                y: mitte.y + dx * s + dy * c
            };
        },

        winkelNormal: function (grad) {
            var g = Math.round(grad) % 360;
            if (g < 0) { g += 360; }
            return g;
        },

        rasten: function (grad, raster) {
            if (!raster) { return Geo.winkelNormal(grad); }
            return Geo.winkelNormal(Math.round(grad / raster) * raster);
        },

        griffZuRahmen: function (rahmen, griff, dx, dy, min) {
            var m = min || 0;
            var x = rahmen.x;
            var y = rahmen.y;
            var w = rahmen.w;
            var h = rahmen.h;
            var links = (griff === 'ol' || griff === 'ul');
            var oben  = (griff === 'ol' || griff === 'or');
            if (griff !== 'ol' && griff !== 'or' && griff !== 'ul' && griff !== 'ur') {
                return { x: x, y: y, w: w, h: h };
            }
            if (links) {
                var rechteKante = x + w;
                w = w - dx;
                if (w < m) { w = m; }
                x = rechteKante - w;
            } else {
                w = w + dx;
                if (w < m) { w = m; }
            }
            if (oben) {
                var untereKante = y + h;
                h = h - dy;
                if (h < m) { h = m; }
                y = untereKante - h;
            } else {
                h = h + dy;
                if (h < m) { h = m; }
            }
            return { x: x, y: y, w: w, h: h };
        },

        nachZSortiert: function (liste) {
            var mitIndex = liste.map(function (e, i) { return { e: e, i: i }; });
            mitIndex.sort(function (a, b) {
                var za = a.e.z || 0;
                var zb = b.e.z || 0;
                if (za !== zb) { return za - zb; }
                return a.i - b.i;
            });
            return mitIndex.map(function (p) { return p.e; });
        },

        naechstesZ: function (liste, deckel) {
            var grenze = (deckel === undefined || deckel === null) ? 999 : deckel;
            var max = null;
            liste.forEach(function (e) {
                var z = e.z || 0;
                if (max === null || z > max) { max = z; }
            });
            if (max === null) { return 0; }
            return max >= grenze ? grenze : max + 1;
        },

        kennzahlen: function (serien) {
            var haupt = null;
            (serien || []).forEach(function (s) {
                if (!haupt && s.rolle !== 'sekundaer') { haupt = s; }
            });
            if (!haupt && serien && serien.length) { haupt = serien[0]; }
            if (!haupt) { return null; }
            var werte = (haupt.daten || []).map(function (p) { return p[1]; })
                .filter(function (v) { return typeof v === 'number' && isFinite(v); });
            if (!werte.length) { return null; }
            var summe = werte.reduce(function (a, b) { return a + b; }, 0);
            return {
                aktuell: werte[werte.length - 1],
                min: Math.min.apply(null, werte),
                max: Math.max.apply(null, werte),
                mittel: summe / werte.length
            };
        },

        symbolWirksam: function (stand, zustand) {
            if (!stand) { return null; }
            var std = stand.icon ? { icon: stand.icon, fill: !!stand.fill, farbe: stand.farbe || null } : null;
            if ((zustand === 0 || zustand === 1) && stand.zustand && stand.zustand[String(zustand)]) {
                var z = stand.zustand[String(zustand)];
                if (z && z.icon) {
                    return { icon: z.icon, fill: !!z.fill, farbe: z.farbe || (std ? std.farbe : null) };
                }
            }
            return std;
        }
    };

    global.FMSchemaGeo = Geo;

    if (typeof module !== 'undefined' && module.exports) { module.exports = Geo; }
})(typeof window !== 'undefined' ? window : globalThis);
