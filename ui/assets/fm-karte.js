// Karte auf der Standort- UND der Miniserver-Uebersicht (index.php,
// miniserver.php - beide betten dieselben Elemente ein: #fm-karte,
// #fm-karte-daten). Zeichnet die von PHP gelieferten Punkte mit Leaflet auf
// einer OpenStreetMap-Kachelkarte ein - ein PIN je Punkt, gefaerbt nach
// seinem Zustand.
//
// Das Skript kennt den UNTERSCHIED zwischen "Standort" und "Miniserver"
// bewusst NICHT: jeder Punkt bringt fertiges, bereits maskiertes HTML fuer
// seinen Hover-Text (tooltip) und ein fertiges Sprungziel (href) mit - PHP
// entscheidet, was ein Punkt bedeutet und wie er beschriftet wird, dieses
// Skript zeichnet nur.
//
// Farben kommen NICHT aus dieser Datei: die Pins sind ein <span> mit einer
// fm-map-pin-<zustand>-Klasse, die Farbe steht ausschliesslich in fm.css
// (dieselben Token wie Statusabzeichen/Kacheln) - dieselbe Hell/Dunkel-
// Umschaltung wie ueberall sonst, ohne dass dieses Skript sie kennen muss.
//
// window.FMKarte.init() statt eines einmaligen IIFE-Laufs: fm.js ruft es
// EINMALIG bei DOMContentLoaded auf. Diese Datei startet sich deshalb nicht
// mehr selbst - ein zusaetzlicher Eigenstart liefe dem defer'ten fm.js
// voraus und baeute die Karte beim ersten Laden zweimal auf.
//
// Beim automatischen Neuladen des Seiteninhalts (fm.js: planeAutoReload())
// wird die Karte NICHT neu aufgebaut (Nutzerwunsch) - ihre Positionen
// aendern sich praktisch nie, und ein Neuaufbau wuerde Zoom/Ausschnitt
// zuruecksetzen und die Kacheln sichtbar neu laden lassen. fm.js haengt die
// bestehende #fm-karte stattdessen unveraendert in den neuen Seiteninhalt um
// (siehe dort: uebernehmeKarte()) - init() hier laeuft also pro Seitenaufruf
// nur ein einziges Mal. Die Zerstoerung einer vorherigen Instanz (.remove())
// bleibt trotzdem stehen, als Sicherheitsnetz gegen einen versehentlichen
// zweiten Aufruf, nicht als erwarteter Regelfall.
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

    // Die Kachelquelle liefert bis Zoomstufe 19 - das bleibt die Grenze fuers
    // MANUELLE Hineinzoomen (Scrollrad, +-Knopf), der Nutzer soll so nah
    // heranzoomen koennen, wie die Kacheln es hergeben.
    var TILE_MAX_ZOOM  = 19;
    // AUTOMATISCHE Start-Zoomstufe (Partner-Vorgabe, empirisch ermittelt:
    // staerker als das hineingezoomt wirkt eine automatische Voreinstellung
    // wie ein Strassenplan, nicht wie eine Uebersicht) - kein maxZoom am
    // Map-Objekt selbst, nur an den fitWorld()/setView()/fitBounds()-
    // Aufrufen unten. Ueber [data-zoom-offset] je Seite einstellbar (Vorgabe
    // 9): ein einzelner Standort (site.php) braucht keinen so weiten
    // Ausschnitt wie eine ganze Flotte (index.php/miniserver.php) und darf
    // naeher heranzoomen.
    var zoomOffset = parseInt(container.getAttribute('data-zoom-offset'), 10);
    if (isNaN(zoomOffset)) {
        zoomOffset = 9;
    }
    var START_MAX_ZOOM = TILE_MAX_ZOOM - zoomOffset;
    // Ab dieser Zoomstufe werden mehrere Punkte an derselben Koordinate
    // EINZELN gezeigt (auseinandergezogen); darunter steht statt ihrer ein
    // einzelner Sammelmarker. Grund: ein Versatz von wenigen Metern liegt
    // bei kleiner Zoomstufe ohnehin unter einem Bildschirmpixel und war
    // dort wirkungslos - man sah trotzdem nur einen PIN (Partner-
    // Rueckmeldung).
    var SPLIT_ZOOM = TILE_MAX_ZOOM - 3;
    // Zoomstufe, auf die ein Klick auf den Sammelmarker springt - tief genug
    // im "Einzeln"-Bereich (>= SPLIT_ZOOM), dass er sofort verschwindet und
    // Platz fuer die echten PINs macht.
    var CLICK_ZOOM = TILE_MAX_ZOOM - 1;
    // Versatz beim Auseinanderziehen einer Gruppe, in Metern ungefaehr
    // umgerechnet in Breitengrad - reicht bei SPLIT_ZOOM (und darueber) fuer
    // eigene Klickflaechen je Punkt.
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

    // Dieselbe Dringlichkeits-Rangfolge wie Fleet::ZUSTAND_LISTE /
    // Miniservers::ZUSTAND_LISTE serverseitig (error vor warn vor info vor
    // ok) - fuer die Farbe des Sammelmarkers zaehlt der schlechteste
    // Zustand in der Gruppe.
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
        // p.tooltip kommt fertig aufbereitet UND bereits maskiert von PHP
        // (Layout::esc() auf jedes fremde Feld wie Standort-/Miniservername)
        // - dieses Skript baut daraus keinen eigenen String zusammen, siehe
        // Kopfkommentar.
        marker.bindTooltip(p.tooltip, { direction: 'top', sticky: true });
        // Kein <a>-Element um den Marker: Leaflet braucht das Klick-Ereignis
        // selbst (Karten-Interaktion), ein verschachtelter Link wuerde damit
        // kollidieren. p.href fehlt auf der Standort-eigenen Uebersicht
        // (site.php) absichtlich - es gibt noch keine Miniserver-
        // Detailseite, zu der ein Klick dort fuehren koennte.
        if (p.href) {
            marker.on('click', function () {
                window.location.href = p.href;
            });
        }
        return marker;
    }

    // Nach (gerundeter) Koordinate gruppieren - mehrere Punkte an EXAKT
    // derselben Stelle kommen vor (z.B. mehrere Miniserver einer Anlage, in
    // Loxone Config mit derselben Position eingetragen).
    var gruppen = {};
    punkte.forEach(function (p) {
        var schluessel = p.lat.toFixed(6) + ',' + p.lon.toFixed(6);
        (gruppen[schluessel] = gruppen[schluessel] || []).push(p);
    });

    var punktListe   = []; // fuer fitBounds()/setView() - alle Positionen
    var sammelLayer  = L.layerGroup(); // ein virtueller PIN je Gruppe, < SPLIT_ZOOM
    var einzelLayer  = L.layerGroup(); // die echten PINs jeder Gruppe, >= SPLIT_ZOOM

    Object.keys(gruppen).forEach(function (schluessel) {
        var gruppe = gruppen[schluessel];
        var mitte  = [gruppe[0].lat, gruppe[0].lon];

        if (gruppe.length === 1) {
            // Kein Konflikt an dieser Position - immer normal anzeigen,
            // unabhaengig von der Zoomstufe, kein Sammelmarker noetig.
            einzelMarker(gruppe[0], mitte[0], mitte[1]).addTo(karte);
            punktListe.push(mitte);
            return;
        }

        // Sammelmarker: EIN virtueller PIN fuer die ganze Gruppe, gefaerbt
        // nach dem schlechtesten Zustand darin. Ein Klick zoomt heran statt
        // irgendwohin zu navigieren - bei mehreren zusammengefassten Zielen
        // gibt es kein einzelnes "das eine" Sprungziel.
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

    // Sammel-/Einzellayer je nach aktueller Zoomstufe umschalten - beim
    // ersten Zeichnen UND bei jeder spaeteren Zoomaenderung (auch durch den
    // Sammelmarker-Klick selbst, der ueber 'zoomend' hierher zurueckkommt).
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

    // Start-Zoom: so weit hinein wie moeglich, ohne dass ein Punkt aus dem
    // Bild faellt, aber gedeckelt auf START_MAX_ZOOM - danach darf der
    // Nutzer frei weiter hineinzoomen. Bei genau einem Punkt haette
    // fitBounds() (Flaeche null) ohne diesen Deckel volle Kachel-Zoomstufe
    // zur Folge, deshalb direkt der feste Wert. Ohne jeden Punkt (noch kein
    // Miniserver hat je eine Koordinate gemeldet) zeigt die Karte die
    // Weltkarte statt leer zu bleiben - fitWorld() ist genau dafuer
    // Leaflets eigene Methode.
    if (punktListe.length === 0) {
        karte.fitWorld();
    } else if (punktListe.length === 1) {
        karte.setView(punktListe[0], START_MAX_ZOOM);
    } else {
        karte.fitBounds(punktListe, { padding: [30, 30], maxZoom: START_MAX_ZOOM });
        // Nutzerwunsch: nach dem automatischen Einpassen aller Punkte noch
        // einen Schritt zusaetzlich hinauszoomen - mehr Rand als das reine
        // Einpassen liefert. Ohne Animation, damit der Sprung nicht sichtbar
        // ruckelt (fitBounds() selbst animiert beim ALLERERSTEN Aufruf auch
        // nicht, es gibt ja noch keine Ausgangsansicht zum Uebergehen).
        karte.zoomOut(1, { animate: false });
    }

        layerAktualisieren();
    };
})();
