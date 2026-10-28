window.FMKarte = window.FMKarte || {};

(function () {
    'use strict';

    var aktuelleKarte = null;

    window.FMKarte.init = function () {
        if (aktuelleKarte) {
            aktuelleKarte.remove();
            aktuelleKarte = null;
        }

        var container = document.getElementById('fm-karte');
        var datenEl   = document.getElementById('fm-karte-daten');
        if (!container || !datenEl || typeof L === 'undefined') {
            return;
        }

    var punkte;
    try {
        punkte = JSON.parse(datenEl.textContent);
    } catch (e) {
        punkte = [];
    }
    if (!Array.isArray(punkte)) {
        punkte = [];
    }

    var TILE_MAX_ZOOM  = 19;

    var zoomOffset = parseInt(container.getAttribute('data-zoom-offset'), 10);
    if (isNaN(zoomOffset)) {
        zoomOffset = 9;
    }
    var START_MAX_ZOOM = TILE_MAX_ZOOM - zoomOffset;

    var SPLIT_ZOOM = TILE_MAX_ZOOM - 3;

    var CLICK_ZOOM = TILE_MAX_ZOOM - 1;

    var VERSATZ_GRAD = 15 / 111320;

    var karte = L.map(container);
    aktuelleKarte = karte;
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: TILE_MAX_ZOOM,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" '
            + 'target="_blank" rel="noopener">OpenStreetMap</a>'
            + (document.documentElement.lang === 'de' ? '-Mitwirkende' : ' contributors')
    }).addTo(karte);

    function pinIcon(zustand) {
        return L.divIcon({
            className: 'fm-map-pin-wrap',
            html: '<span class="fm-map-pin fm-map-pin-' + zustand + '"></span>',
            iconSize: [24, 24],
            iconAnchor: [12, 24],
            popupAnchor: [0, -22]
        });
    }

    var RANG = { error: 0, warn: 1, info: 2, ok: 3 };
    function schlechtesterZustand(gruppe) {
        var ergebnis = gruppe[0].zustand;
        gruppe.forEach(function (p) {
            if ((RANG[p.zustand] === undefined ? 9 : RANG[p.zustand])
                < (RANG[ergebnis] === undefined ? 9 : RANG[ergebnis])) {
                ergebnis = p.zustand;
            }
        });
        return ergebnis;
    }

    function einzelMarker(p, lat, lon) {
        var marker = L.marker([lat, lon], { icon: pinIcon(p.zustand) });

        marker.bindTooltip(p.tooltip, { direction: 'top', sticky: true });

        if (p.href) {
            marker.on('click', function () {
                window.location.href = p.href;
            });
        }
        return marker;
    }

    var gruppen = {};
    punkte.forEach(function (p) {
        var schluessel = p.lat.toFixed(6) + ',' + p.lon.toFixed(6);
        (gruppen[schluessel] = gruppen[schluessel] || []).push(p);
    });

    var punktListe   = [];
    var sammelLayer  = L.layerGroup();
    var einzelLayer  = L.layerGroup();

    Object.keys(gruppen).forEach(function (schluessel) {
        var gruppe = gruppen[schluessel];
        var mitte  = [gruppe[0].lat, gruppe[0].lon];

        if (gruppe.length === 1) {

            einzelMarker(gruppe[0], mitte[0], mitte[1]).addTo(karte);
            punktListe.push(mitte);
            return;
        }

        var sammelMarker = L.marker(mitte, { icon: pinIcon(schlechtesterZustand(gruppe)) });
        sammelMarker.bindTooltip(
            gruppe.length + ' Geräte an dieser Position - anklicken zum Heranzoomen',
            { direction: 'top', sticky: true }
        );
        sammelMarker.on('click', function () {
            karte.setView(mitte, CLICK_ZOOM);
        });
        sammelMarker.addTo(sammelLayer);

        gruppe.forEach(function (p, i) {
            var winkel = (2 * Math.PI * i) / gruppe.length;
            var lat = p.lat + VERSATZ_GRAD * Math.cos(winkel);
            var lon = p.lon + VERSATZ_GRAD * Math.sin(winkel) / Math.cos(p.lat * Math.PI / 180);
            einzelMarker(p, lat, lon).addTo(einzelLayer);
            punktListe.push([lat, lon]);
        });
    });

    function layerAktualisieren() {
        if (karte.getZoom() < SPLIT_ZOOM) {
            if (!karte.hasLayer(sammelLayer)) { sammelLayer.addTo(karte); }
            if (karte.hasLayer(einzelLayer)) { karte.removeLayer(einzelLayer); }
        } else {
            if (!karte.hasLayer(einzelLayer)) { einzelLayer.addTo(karte); }
            if (karte.hasLayer(sammelLayer)) { karte.removeLayer(sammelLayer); }
        }
    }
    karte.on('zoomend', layerAktualisieren);

    if (punktListe.length === 0) {
        karte.fitWorld();
    } else if (punktListe.length === 1) {
        karte.setView(punktListe[0], START_MAX_ZOOM);
    } else {
        karte.fitBounds(punktListe, { padding: [30, 30], maxZoom: START_MAX_ZOOM });

        karte.zoomOut(1, { animate: false });
    }

        layerAktualisieren();
    };
})();
