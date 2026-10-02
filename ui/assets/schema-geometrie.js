// Die Rechenfunktionen des Systemschema-Editors: Pixel und Prozent,
// Schriftgroesse, Drehung, Eckgriffe, Z-Level.
//
// Eigene Datei neben schema.js, und zwar aus zwei Gruenden. Erstens ist das
// der einzige Teil des Editors, den ein Node-Laeufer ohne Browser pruefen
// kann (tests/js/schema-geometrie.test.mjs). Zweitens versteckt sich ein
// Rechenfehler hier am teuersten: Ein um ein Prozent verschobenes Element
// faellt niemandem auf, bis jemand den Grundriss austauscht.
//
// Kein DOM-Zugriff, kein window - ausser der Zuweisung ganz unten.
(function (global) {
    'use strict';

    /** 1 pt sind 96/72 CSS-Pixel. */
    var PT_ZU_PX = 96 / 72;

    var Geo = {
        /**
         * Schriftgroesse in CSS-Pixeln.
         *
         * $pt gilt bei UNSKALIERTER Anzeige des Hintergrundbildes
         * (Anzeigebreite = natuerliche Breite). Wird das Bild kleiner
         * dargestellt, schrumpft die Schrift im selben Verhaeltnis - sonst
         * zerrisse eine Beschriftung, die auf dem Monitor passt, die
         * Komposition auf dem Handy.
         *
         * Fehlt eine der beiden Breiten (0), gilt die unskalierte Groesse:
         * eine Division durch null waere NaN, und ein Schema ohne messbare
         * Breite soll trotzdem lesbar bleiben.
         */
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

        /**
         * Dreht einen Punkt um einen Mittelpunkt. Gebraucht wird das beim
         * Ziehen eines GEDREHTEN Elements: Die Mausbewegung kommt im
         * Bildschirmsystem, der Griff sitzt im gedrehten System, und ohne
         * Ruecktransformation wandert das Element schraeg davon.
         *
         * Positive Grad drehen im Uhrzeigersinn, wie CSS rotate().
         */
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

        /** Jeder Winkel auf 0..359 - die Spalte rot ist UNSIGNED. */
        winkelNormal: function (grad) {
            var g = Math.round(grad) % 360;
            if (g < 0) { g += 360; }
            return g;
        },

        /**
         * Auf ein Raster runden und wieder auf 0..359 bringen. 358 mit
         * Raster 15 ergibt 0, nicht 360 - sonst schriebe der Editor einen
         * Wert, den der Server ablehnt.
         */
        rasten: function (grad, raster) {
            if (!raster) { return Geo.winkelNormal(grad); }
            return Geo.winkelNormal(Math.round(grad / raster) * raster);
        },

        /**
         * Einen Rahmen an einem Eckgriff aendern.
         *
         * $griff ist 'ol', 'or', 'ul' oder 'ur' (oben/unten links/rechts).
         * $dx/$dy ist die Verschiebung des Griffs in derselben Einheit wie
         * der Rahmen.
         *
         * Die GEGENUEBERLIEGENDE Ecke bleibt immer liegen - das ist, was ein
         * Eckgriff verspricht. Unterschreitet die Groesse $min, bleibt sie
         * bei $min stehen, statt den Rahmen umzustuelpen: Ein Rahmen mit
         * negativer Breite laesst sich danach nicht mehr anfassen.
         *
         * Ein unbekannter Griff aendert nichts, statt zu werfen - der Wert
         * kommt aus einem data-Attribut.
         */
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

        /**
         * Von hinten nach vorn, bei gleichem z in Eingangsreihenfolge.
         *
         * Array.prototype.sort ist seit ES2019 stabil, aber nicht jeder
         * Browser, der dieses Projekt oeffnet, muss das sein - deshalb der
         * Index als zweiter Schluessel statt eines Verlasses darauf.
         *
         * Die EINGABELISTE bleibt unberuehrt: Der Aufrufer haelt sie noch,
         * und eine still umsortierte Liste ist die Art Fehler, die man erst
         * drei Funktionen spaeter bemerkt.
         */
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

        /**
         * Das z-Level eines NEUEN Elements: vor allen bestehenden. Am Deckel
         * bleibt es am Deckel - lieber zwei Elemente auf derselben Ebene als
         * eines, das der Server ablehnt.
         *
         * $deckel ist die Obergrenze (FM\Schema::Z_MAX). Ohne Angabe gilt
         * 999; der Aufrufer reicht sie durch, damit die Grenze an EINER
         * Stelle steht und nicht hier ein zweites Mal.
         */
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

        /**
         * Kennzahlen fuer das Verlaufs-Popup: aktueller Wert (der letzte),
         * Minimum, Maximum und Mittel der Hauptreihe (die erste ohne Rolle
         * "sekundaer"). Luecken (null) zaehlen nicht; ohne Werte null.
         */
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

        /**
         * Welches Symbol ein Element bei zustand (0, 1 oder null) zeigt -
         * dieselbe Regel wie schema_icon_wirksam() in ui/schema.php: das
         * Symbol dieses Zustands, falls es eines hat, sonst das
         * Standardsymbol. Ohne eigene Farbe traegt ein Zustandssymbol die
         * Farbe des Standardsymbols. null = kein Symbol.
         *
         * Steht hier und nicht in schema.js, weil es der einzige Teil der
         * Symbole ist, der ohne DOM zu pruefen ist - und genau der, dessen
         * Fehler niemand sieht: "Ohne Messwert das Symbol fuer 0" saehe aus
         * wie ein geschlossenes Fenster.
         *
         * stand: {icon, fill, farbe, zustand: {"0": {icon, fill, farbe}, ...}|null}
         */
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
    // Damit der Node-Laeufer dieselbe Datei laden kann wie der Browser -
    // dasselbe Muster wie in charts-auswahl.js.
    if (typeof module !== 'undefined' && module.exports) { module.exports = Geo; }
})(typeof window !== 'undefined' ? window : globalThis);
