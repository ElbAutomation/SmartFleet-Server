// Reiter "Systemwerte": Auswahl der Bausteinausgaenge eines Miniservers.
//
// Gesucht, gefiltert und sortiert wird SERVERSEITIG (ChartsApi-Aktion
// "suche"). Ein Miniserver kann zehntausende Ausgaenge haben - eine
// vollstaendige Liste im Browser waere weder zu laden noch zu filtern.
// Sichtbar sind deshalb hoechstens 300 Zeilen, "Mehr laden" holt je 100
// weitere, und die generische Filter-/Sortierlogik in fm.js bindet diese
// Tabelle bewusst nicht (Markup traegt data-ch-filter/data-ch-sort statt
// data-filter/data-sort-dir, dazu data-nosort an jedem Kopf).
//
// Werte werden NIE im Stapel geholt: sie kosten je Ausgang einen Abruf am
// Miniserver. Eine Zeile ohne bekannten Wert zeigt einen Knopf, der genau
// diesen einen Wert anfordert; die Antwort kommt mit dem naechsten Poll des
// Agents, danach fragt das Skript alle 10 s nach, solange etwas aussteht.
//
// Die reine Auswahl-Logik (Delta gegen den Serverstand, Zaehlung, Grenze)
// haengt an keinem DOM und ist in tests/js/charts-auswahl.test.mjs geprueft.
(function (global) {
    'use strict';

    // ------------------------------------------------------- reine Logik
    function schluessel(b, o) { return b + '|' + o; }
    function zaehlen(m) { return Object.keys(m).length; }
    function liste(m) { return Object.keys(m).map(function (k) { return m[k]; }); }

    /**
     * Die ungespeicherte Aenderung gegenueber dem Serverstand, als zwei
     * Karten: hinzu (neu angehakt) und weg (Haken entfernt). Eine
     * vollstaendige Liste "alles Gewaehlte" gibt es im Browser nicht -
     * gewaehlt sein koennen auch Zeilen, die der aktuelle Filter gar nicht
     * zeigt. Deshalb Delta statt Gesamtliste, und gezaehlt wird gegen
     * basis: die Zahl der beim Server gespeicherten Werte des ganzen
     * Standorts (die Grenze gilt je Standort, nicht je Miniserver).
     */
    function Auswahl() {
        this.hinzu = {};
        this.weg = {};
        this.basis = 0;
        this.max = null;   // null = unbegrenzt
    }

    Auswahl.prototype.anzahl = function () {
        return this.basis + zaehlen(this.hinzu) - zaehlen(this.weg);
    };

    Auswahl.prototype.gewaehltJetzt = function (k, gespeichert) {
        if (this.hinzu[k]) { return true; }
        if (this.weg[k]) { return false; }
        return !!gespeichert;
    };

    /**
     * Setzt oder loest einen Haken. Zurueck auf den gespeicherten Zustand
     * heisst: aus BEIDEN Karten loeschen - nicht in die jeweils andere
     * eintragen, sonst schickte ein Hin und Her am Ende eine Aenderung, die
     * es gar nicht gibt.
     *
     * @return {ok, code} - code 'chart_grenze', wenn die Grenze erreicht ist.
     */
    Auswahl.prototype.setzen = function (k, eintrag, an, gespeichert) {
        if (!!an === !!gespeichert) {
            delete this.hinzu[k];
            delete this.weg[k];
            return { ok: true, code: '' };
        }
        if (an) {
            if (this.max !== null && this.max !== undefined && this.anzahl() >= this.max) {
                return { ok: false, code: 'chart_grenze' };
            }
            delete this.weg[k];
            this.hinzu[k] = eintrag;
        } else {
            delete this.hinzu[k];
            this.weg[k] = eintrag;
        }
        return { ok: true, code: '' };
    };

    Auswahl.prototype.offen = function () {
        return zaehlen(this.hinzu) + zaehlen(this.weg) > 0;
    };

    Auswahl.prototype.leeren = function () {
        this.hinzu = {};
        this.weg = {};
    };

    /** Kopie der beiden Karten - das, was ein "speichern" gerade sendet. */
    Auswahl.prototype.schnappschuss = function () {
        var h = {}, w = {}, self = this;
        Object.keys(this.hinzu).forEach(function (k) { h[k] = self.hinzu[k]; });
        Object.keys(this.weg).forEach(function (k) { w[k] = self.weg[k]; });
        return { hinzu: h, weg: w };
    };

    /**
     * Uebernimmt genau das, was gesendet wurde, in den Serverstand. Nur das:
     * waehrend die Anfrage lief, kann der Partner weitergeklickt haben -
     * diese Haken sind noch nicht gespeichert und muessen in den Karten
     * bleiben. Ein waehrenddessen zurueckgenommener Haken zaehlt nicht mit,
     * deshalb wird nur gezaehlt, was noch in der Karte steht.
     */
    Auswahl.prototype.bestaetigen = function (snap) {
        var self = this, plus = 0, minus = 0;
        Object.keys(snap.hinzu).forEach(function (k) {
            if (self.hinzu[k]) { delete self.hinzu[k]; plus++; }
        });
        Object.keys(snap.weg).forEach(function (k) {
            if (self.weg[k]) { delete self.weg[k]; minus++; }
        });
        this.basis += plus - minus;
    };

    /**
     * Welchen Zeitpunkt der Einleitungstext nennt, in Sekunden (0 = keinen).
     *
     * Jedes Datum der Oberflaeche geht durch den Ortszeit-Helfer, nie durch
     * eine feste Formatierung - deshalb zuerst katalog_epoch (der Eingang
     * beim Server, Sekunden). Der rohe Zeitstempel aus der Projektdatei
     * (katalog_stand, z.B. "2026-09-12 16:13:07") ist nur der Rueckfall,
     * und auch nur, wenn er sich ueberhaupt als Zeitpunkt lesen laesst:
     * Loxone Config schreibt dort nicht immer ein Datum.
     */
    function standEpoch(stand, epoch) {
        var e = Number(epoch);
        if (e > 0) { return Math.floor(e); }
        if (!stand) { return 0; }
        var s = String(stand);
        var ms = Date.parse(s);
        if (isNaN(ms)) { ms = Date.parse(s.replace(' ', 'T')); }   // "…16:13:07" ohne T ist nicht ueberall gueltig
        return isNaN(ms) ? 0 : Math.floor(ms / 1000);
    }

    /**
     * Wert und Einheit fuer die Wertspalte. Mit einem GESCHUETZTEN
     * Leerzeichen dazwischen (U+00A0, Nutzervorgabe 2026-09-25/27: ein
     * gewoehnliches liess die Zeile zwischen Wert und Einheit umbrechen) -
     * dieselbe Schreibweise wie im Kartenkopf
     * des Reiters "Charts" und auf der Dashboard-Kachel. Die Zahl ist schon
     * formatiert (zahl() braucht das DOM fuer die Sprache), hier kommt nur
     * die Einheit dazu; so bleibt die Regel ohne DOM pruefbar.
     */
    function wertMitEinheit(zahlText, einheit) {
        if (zahlText === null || zahlText === undefined || zahlText === '') { return ''; }
        return String(zahlText) + (einheit ? '\u00a0' + einheit : '');
    }

    var Logik = {
        schluessel: schluessel, liste: liste, zaehlen: zaehlen, standEpoch: standEpoch,
        wertMitEinheit: wertMitEinheit, Auswahl: Auswahl
    };
    global.FMSystemwerteLogik = Logik;
    if (typeof module !== 'undefined' && module.exports) { module.exports = Logik; }

    var doc = global.document;
    if (!doc || !doc.getElementById) { return; }

    // ------------------------------------------------------- Oberflaeche
    // Neu startbar: fm.js tauscht bei jedem automatischen Neuladen <main>
    // aus, <script>-Tags darin laufen nicht erneut. Aller Zustand lebt
    // deshalb in starten(), das je Wurzelelement genau einmal laeuft.
    function starten() {
    var wurzel = doc.getElementById('fm-charts-auswahl');
    if (!wurzel || wurzel.getAttribute('data-gestartet') === '1') { return; }
    wurzel.setAttribute('data-gestartet', '1');
    var T = {};
    try { T = JSON.parse(wurzel.getAttribute('data-texte') || '{}'); } catch (e) { T = {}; }
    var site = wurzel.getAttribute('data-site');
    // Site-weite Ansicht (Reiter "Systemwerte" auf site.php, Nutzerwunsch
    // 2026-09-22): data-msno-alle="1", data-msno bleibt leer.
    // ChartsAuswahl::rendern() setzt beides serverseitig.
    var alleMs = wurzel.getAttribute('data-msno-alle') === '1';
    var msno = alleMs ? null : parseInt(wurzel.getAttribute('data-msno'), 10);
    var csrf = wurzel.getAttribute('data-csrf');
    var darfAendern = wurzel.getAttribute('data-edit') === '1';
    var istInhaber = wurzel.getAttribute('data-inhaber') === '1';
    var iconAnfordern = wurzel.getAttribute('data-icon-anfordern') || '';
    var iconWarten = wurzel.getAttribute('data-icon-warten') || '';

    var SEITE = 300;            // erste Ladung (ChartsApi::SEITE)
    var NACH = 100;             // je Klick auf "Mehr laden"
    var ABFRAGE_MS = 10000;     // Nachfrage nach angeforderten Werten
    var ABFRAGE_MAX = 100;      // Schluessel je Nachfrage (ChartsApi::WERTE_MAX)
    var WARTE_MAX_MS = 720000;  // 12 min = Chart::ANFORDERUNG_TTL (10 min) plus Reserve
    var SUCH_MS = 300;          // Entprellung des Suchfelds

    var daten = null;
    var ui = {};
    var auswahl = new Auswahl();
    var filter = { q: '', raum: '', kat: '', typ: '', aktiv: '', visu: '', wert: '', msno: '' };
    var sortierung = { sort: 'bezeichnung', dir: 'asc' };
    var geladen = 0, gesamt = 0, laufend = 0;
    var wartend = {};   // Schluessel -> Zeitpunkt der Anforderung (ms)
    var zellen = {};    // Schluessel -> { z: Zeilenobjekt, td: Wertzelle }
    var reihen = {};    // Schluessel -> { cb: Checkbox, z: Zeilenobjekt|null (null bei "nicht mehr da"), tr: Kindzeile|null }
    var unterwegs = {}; // Schluessel -> true, waehrend eine Speicheranfrage genau diese Zeile traegt
    // Baustein-Baum (Nutzerwunsch 2026-09-22): block_uuid -> { tr, cb, pfeil,
    // kinder: [Schluessel, ...], offen: bool }. Ausgaenge desselben
    // Bausteins kommen dank ChartKatalog::suchen()s Sortierung (block_uuid
    // vor out_name im Tiebreak) immer zusammenhaengend an - auch ueber
    // "Mehr laden" hinweg (die naechste Seite haengt direkt an die vorige
    // an), deshalb reicht ein einfacher, sequenzieller Aufbau ohne
    // Positionssuche im DOM.
    var baugruppen = {};
    // Die zuletzt gesehene, noch nicht abgeschlossene Baustein-Gruppe
    // (siehe zeilenAnhaengen()) - erst wenn sicher ist, dass keine weiteren
    // Ausgaenge dieses Bausteins mehr folgen (naechste Zeile hat eine
    // andere block_uuid, oder der Katalog ist erschoepft), entscheidet
    // gruppeAbschliessen() zwischen flacher Zeile (ein Ausgang) und Baum
    // (mehrere).
    var offeneGruppe = null;
    var timer = null, suchTimer = null, gesperrtGezeigt = false, abfrageLaeuft = false, speicherLaeuft = false;

    function fmt(text) {
        var a = Array.prototype.slice.call(arguments, 1);
        var i = 0;
        return String(text).replace(/%s/g, function () { return a[i++]; });
    }

    function el(tag, klasse, text) {
        var e = doc.createElement(tag);
        if (klasse) { e.className = klasse; }
        if (text !== undefined && text !== null) { e.textContent = text; }
        return e;
    }

    function sicht(e, an) {
        if (!e) { return; }
        if (an) { e.removeAttribute('hidden'); } else { e.setAttribute('hidden', 'hidden'); }
    }

    // Dieselbe Darstellung wie initLocalTime() in fm.js (dort nicht
    // aufrufbar, weil die Elemente erst nach dem Laden entstehen).
    function zeit(ts) {
        if (!ts) { return ''; }
        var d = new Date(ts * 1000);
        function z(n) { return (n < 10 ? '0' : '') + n; }
        var de = doc.documentElement.lang === 'de';
        var tag = de ? (z(d.getDate()) + '.' + z(d.getMonth() + 1) + '.' + d.getFullYear())
                     : (d.getFullYear() + '-' + z(d.getMonth() + 1) + '-' + z(d.getDate()));
        return tag + ' ' + z(d.getHours()) + ':' + z(d.getMinutes());
    }

    function zahl(w) {
        if (w === null || w === undefined) { return ''; }
        return Number(w).toLocaleString(doc.documentElement.lang || undefined, { maximumFractionDigits: 3 });
    }

    function jetzt() { return Date.now ? Date.now() : new Date().getTime(); }

    // Die Auswahl hat sich auf dem Server geaendert: Der Reiter Charts
    // (charts-view.js) laedt Karten und Zaehler neu, sobald er sichtbar wird.
    function geaendertMelden() {
        var e;
        try {
            e = new global.CustomEvent('fm:systemwerte-geaendert');
        } catch (x) {
            e = doc.createEvent('Event');
            e.initEvent('fm:systemwerte-geaendert', false, false);
        }
        doc.dispatchEvent(e);
    }

    function anruf(aktion, nutzdaten) {
        return fetch('charts-auswahl.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify({ site: site, aktion: aktion, daten: nutzdaten })
        // Eigener Code fuer "keine auswertbare Antwort": Hier landet auch die
        // HTML-Fehlerseite eines PHP-Abbruchs (haeufigster Fall auf einer
        // frisch eingespielten Installation - die Chart-Tabellen entstehen
        // erst, wenn Db::migrate() gelaufen ist, also beim Oeffnen der
        // Einstellungen). 'ungueltig' hiesse dort "Ungueltige Eingabe" und
        // schickte den Partner in die falsche Richtung.
        }).then(function (r) { return r.json(); }).catch(function () {
            return { ok: false, code: 'antwort', data: {} };
        });
    }

    /**
     * Nutzerwunsch 2026-09-22: schliessbar wie jede andere Meldung der
     * WebUI. fm.js haengt einen Schliessen-Knopf nur in Baugruppen ein, die
     * schon beim Laden der Seite als .fm-banner im Markup stehen
     * (initDismissableBanners()) - diese Zelle bekommt ihre Banner-Klasse
     * aber erst spaeter, per AJAX-Antwort, und bleibt fm.js deshalb
     * verborgen. Der Knopf entsteht daher hier, mit demselben Klassennamen
     * (fm-banner-close), damit dieselbe fm.css-Regel greift.
     */
    function meldung(text, fehler) {
        ui.meldung.textContent = '';
        ui.meldung.className = 'fm-charts-meldung' + (text ? (fehler ? ' fm-banner fm-banner-danger' : ' fm-banner fm-banner-info') : '');
        if (!text) { return; }
        ui.meldung.appendChild(doc.createTextNode(text));
        var knopf = el('button', 'fm-banner-close');
        knopf.type = 'button';
        knopf.setAttribute('aria-label', T.meldung_schliessen);
        // Gezeichnetes Kreuz aus dem <template> von Layout::head(), nie ein
        // Schriftzeichen - dieselbe Regel wie bei jedem Symbolknopf.
        var tpl = doc.getElementById('fm-icon-x');
        knopf.innerHTML = tpl ? tpl.innerHTML : '&times;';
        knopf.addEventListener('click', function () { meldung(''); });
        ui.meldung.appendChild(knopf);
    }

    function fehlertext(code) {
        return T['fehler_' + code] || T.fehler_ungueltig || code;
    }

    function ch(name) { return wurzel.querySelector('[data-ch="' + name + '"]'); }

    // Gezaehlt wird der ganze Standort (auswahl.anzahl() baut auf 'anzahl'
    // der Antwort auf), daran haengt die Grenze.
    function zaehler() {
        var max = daten ? daten.max_werte : null;
        var n = auswahl.anzahl();
        if (typeof max !== 'number') {
            ui.zaehler.textContent = '';
            return;
        }
        ui.zaehler.textContent = fmt(T.zaehler, n, max) + (n >= max && T.zaehler_voll ? ' ' + T.zaehler_voll : '');
    }

    /**
     * Ist die Grenze erreicht, werden alle noch NICHT aktiven Kontrollkaest-
     * chen gesperrt (Nutzerwunsch 2026-09-22) - man kann nichts mehr
     * aktivieren, ohne vorher etwas zu deaktivieren. Bereits aktive Zeilen
     * bleiben immer bedienbar, sonst liesse sich die Grenze nie wieder
     * unterschreiten. Sobald wieder Platz ist (weniger gewaehlt als max,
     * oder unbegrenzt), werden alle wieder freigegeben.
     */
    function grenzeAnwenden() {
        var max = auswahl.max;
        var voll = (max !== null && max !== undefined && auswahl.anzahl() >= max);
        Object.keys(reihen).forEach(function (k) {
            // Eine Zeile, deren Speicheranfrage gerade unterwegs ist, bleibt
            // unangetastet - sonst koennte dieser Durchlauf sie mitten in
            // der Anfrage wieder freigeben, waehrend speichernAuto() sie
            // bewusst gesperrt haelt.
            if (unterwegs[k]) { return; }
            var r = reihen[k];
            if (r.cb.checked) { return; }
            r.cb.disabled = !darfAendern || voll;
            r.cb.title = (darfAendern && voll) ? T.grenze_voll_hinweis : '';
        });
    }

    /**
     * @param {?Object} namen Roher Wert -> Klartext (z.B. Typ-Uebersetzung).
     *   Fehlt die Zuordnung fuer einen Wert, bleibt der rohe Wert die
     *   Anzeige - dieselbe Regel wie bei der Tabellenspalte "Typ".
     */
    function optionen(select, werte, namen) {
        while (select.options.length > 1) { select.remove(1); }
        werte.forEach(function (w) {
            var o = el('option', null, (namen && namen[w]) ? namen[w] : w);
            o.value = w;
            select.appendChild(o);
        });
    }

    function aktivSetzen(tr, an) {
        tr.classList.toggle('fm-row-ok', !!an);
    }

    /**
     * Gelbe Zeile, waehrend eine Anforderung laeuft ODER sobald ein Wert
     * bekannt ist (dasselbe Token wie die uebrigen Status-Zeilen,
     * fm-row-warn) - unabhaengig von "aktiv" (fm-row-ok), das ist eine
     * zweite Klasse auf derselben Zeile. Ist die Zeile zugleich aktiv, soll
     * Gruen gewinnen (Nutzerwunsch 2026-09-22); dafuer sorgt die
     * ID-spezifischere Regel in fm.css, nicht die Reihenfolge hier.
     */
    function wertFarbeSetzen(tr, hervorheben) {
        tr.classList.toggle('fm-row-warn', !!hervorheben);
    }

    // ------------------------------------------------- Werte und Anfordern
    /**
     * Zeichnet die Wertzelle aus dem Zeilenobjekt. Reihenfolge mit Bedacht:
     * eine laufende Anforderung schlaegt einen alten Wert (sonst saehe ein
     * erneutes Anfordern aus, als sei nichts passiert), und "nicht lesbar"
     * behaelt den Knopf - sonst gaebe es nach einem einmaligen Fehlschlag
     * keinen Weg mehr, es noch einmal zu versuchen.
     */
    function wertZelle(td, z) {
        var k = schluessel(z.b, z.o);
        td.textContent = '';
        td.removeAttribute('title');
        wertFarbeSetzen(td.parentNode, !!z.angefordert || (z.wert !== null && z.wert !== undefined));
        if (z.angefordert) {
            // Zeitpunkt der Anforderung: der Server liefert bislang KEINEN
            // (weder "suche" noch "werte" geben angefordert_at zurueck, nur
            // den Schalter angefordert) - kommt einer dazu, gilt er, sonst
            // der Zeitpunkt, an dem diese Seite sie zuerst gesehen hat. Nur
            // fuer den Verfall nach WARTE_MAX_MS gebraucht; ein hier zu spaet
            // gesetzter Stempel laesst den Knopf spaeter wiederkommen, nie zu
            // frueh.
            if (!wartend[k]) {
                wartend[k] = z.angefordert_at ? Number(z.angefordert_at) * 1000 : jetzt();
            }
            if (darfAendern) { td.appendChild(anfordernKnopf(td, z, true)); }
            return;
        }
        delete wartend[k];
        if (z.wert !== null && z.wert !== undefined) {
            td.appendChild(doc.createTextNode(wertMitEinheit(zahl(z.wert), z.einheit)));
            if (z.wert_ts) { td.title = zeit(z.wert_ts); }
            return;
        }
        // wert_status: 1 = Ausgang nicht lesbar, 0 = gelesen, -1 = nie geholt.
        if (z.wert_status === 1) {
            td.appendChild(el('span', 'fm-charts-wert-leer', T.wert_nicht_lesbar));
        }
        if (!darfAendern) { return; }
        td.appendChild(anfordernKnopf(td, z, false));
    }

    /**
     * Der Anfordern-Knopf traegt zwei Zustaende in einem Element, nicht in
     * zwei verschiedenen: waehrend die Anforderung laeuft, bleibt derselbe
     * Knopf sichtbar (nur das Symbol und der Titel wechseln, und er wird
     * gesperrt) - sonst saehe es aus, als sei die Zeile wieder unbeantwortet.
     * Die Hilfetexte stehen nur im title (Tooltip beim Hover), nicht als
     * eigener Fliesstext daneben - eine kompakte Tabellenzelle, kein
     * zweiter Satz je Zeile.
     */
    function anfordernKnopf(td, z, wartet) {
        var b = el('button', 'fm-btn-icon-aktion fm-btn-sekundaer');
        b.type = 'button';
        if (wartet) {
            b.disabled = true;
            b.setAttribute('aria-label', T.wert_wartet);
            b.title = T.wert_angefordert_hinweis;
            b.innerHTML = iconWarten;
            return b;
        }
        // Dasselbe Zeichen wie der Filter-Zuruecksetzen-Knopf, vertikal
        // gespiegelt (fm.css .fm-icon-gespiegelt) - siehe ChartsAuswahl.php.
        b.className += ' fm-icon-gespiegelt';
        b.setAttribute('aria-label', T.anfordern);
        b.title = T.anfordern_hinweis;
        b.innerHTML = iconAnfordern;
        b.addEventListener('click', function () {
            b.disabled = true;
            // z.msno statt der ggf. fehlenden aeusseren msno (site-weite
            // Ansicht, Nutzerwunsch 2026-09-22) - jede Zeile traegt ihren
            // eigenen, echten Miniserver, auch ausserhalb dieser Ansicht
            // (dort ist z.msno ohnehin gleich der aeusseren msno).
            anruf('wert_anfordern', { msno: z.msno, b: z.b, o: z.o }).then(function (a) {
                if (!a.ok) {
                    b.disabled = false;
                    meldung(fehlertext(a.code), true);
                    return;
                }
                meldung('');
                z.angefordert = true;
                wertZelle(td, z);
                abfragen();
            });
        });
        return b;
    }

    /** Startet die Nachfrage, falls noch keine laeuft. */
    function abfragen() {
        if (timer !== null || !zaehlen(wartend)) { return; }
        timer = global.setInterval(nachfragen, ABFRAGE_MS);
    }

    function stoppen() {
        if (timer !== null) {
            global.clearInterval(timer);
            timer = null;
        }
    }

    /**
     * Fragt die angeforderten Werte nach. Endet, sobald nichts mehr
     * aussteht ODER die Wurzel nicht mehr im Dokument haengt (fm.js hat
     * <main> getauscht) - ohne die zweite Bedingung liefe der Zeitgeber bis
     * zum naechsten Seitenwechsel weiter und schickte Anfragen fuer eine
     * Tabelle, die es nicht mehr gibt.
     */
    function nachfragen() {
        if (!doc.body || !doc.body.contains(wurzel)) { stoppen(); return; }
        // Eine noch laufende Nachfrage nicht ueberholen: antwortet der
        // Server einmal langsamer als der Takt, stapelten sich sonst
        // Anfragen, die alle dasselbe fragen.
        if (abfrageLaeuft) { return; }
        var nun = jetzt();
        var frage = [];
        Object.keys(wartend).forEach(function (k) {
            if (nun - wartend[k] > WARTE_MAX_MS) {
                // Die Anforderung ist beim Server laengst verfallen: wieder
                // als "nicht angefordert" zeichnen, statt ewig zu warten.
                delete wartend[k];
                if (zellen[k]) {
                    zellen[k].z.angefordert = false;
                    wertZelle(zellen[k].td, zellen[k].z);
                }
                return;
            }
            if (frage.length < ABFRAGE_MAX) { frage.push(k); }
        });
        if (!frage.length) { stoppen(); return; }
        abfrageLaeuft = true;
        // Ohne msno in der site-weiten Ansicht (Nutzerwunsch 2026-09-22):
        // die angefragten Schluessel koennen zu VERSCHIEDENEN Miniservern
        // gehoeren, Chart::werteAbfragen() sucht dann ueber den ganzen
        // Standort (block_uuid+out_name gelten praktisch als site-weit
        // eindeutig, siehe dort).
        var d = { schluessel: frage };
        if (!alleMs) { d.msno = msno; }
        anruf('werte', d).then(function (a) {
            abfrageLaeuft = false;
            if (!doc.body || !doc.body.contains(wurzel)) { stoppen(); return; }
            // Ein Fehlschlag bleibt still: der naechste Takt versucht es
            // erneut, eine Fehlermeldung alle 10 s waere nur Laerm.
            if (a.ok) {
                var w = (a.data && a.data.werte) ? a.data.werte : {};
                Object.keys(w).forEach(function (k) {
                    var e = zellen[k];
                    if (!e) { delete wartend[k]; return; }
                    e.z.wert = w[k].wert;
                    e.z.wert_ts = w[k].wert_ts;
                    e.z.wert_status = w[k].wert_status;
                    e.z.angefordert = w[k].angefordert;
                    e.z.angefordert_at = w[k].angefordert_at;   // heute nicht geliefert, siehe wertZelle()
                    wertZelle(e.td, e.z);   // loescht wartend[k], wenn nichts mehr aussteht
                });
            }
            if (!zaehlen(wartend)) { stoppen(); }
        });
    }

    // ------------------------------------------------------ Suche und Liste
    /**
     * Die aktuellen Filterfelder (ohne leere) - dieselben gehen an "suche",
     * "alle_abwaehlen" und "werte_aktualisieren", damit alle drei auf
     * dieselben Zeilen wirken wie die Tabelle gerade zeigt.
     */
    function filterDaten() {
        var d = {};
        Object.keys(filter).forEach(function (k) {
            if (filter[k] === '') { return; }
            // 'msno' ist der interne Zustandsname des MS-No.-Filters
            // (site-weite Ansicht, Nutzerwunsch 2026-09-22; dasselbe
            // data-ch-filter="msno" wie raum/kat/typ) - geht aber als
            // eigenes Feld 'msno_filter' hinaus. 'msno' selbst ist bereits
            // die Aktions-Reichweite (welcher/alle Miniserver, siehe unten
            // und ChartsApi::entscheiden()); beides unter demselben
            // Schluessel wuerde sich gegenseitig ueberschreiben.
            d[k === 'msno' ? 'msno_filter' : k] = filter[k];
        });
        return d;
    }

    /** Ist irgendein Filter gesetzt (Suche eingeschlossen)? */
    function gefiltertAktiv() {
        return Object.keys(filterDaten()).length > 0;
    }

    function sucheAnfrage(offset, limit) {
        var d = filterDaten();
        // msno bleibt weg, wenn die Seite alle Miniserver zeigt (site-weite
        // Ansicht) - ChartKatalog::klausel() liest dann stattdessen
        // msno_filter (oben) fuer die Einschraenkung auf EINEN Miniserver.
        if (!alleMs) { d.msno = msno; }
        d.offset = offset; d.limit = limit; d.sort = sortierung.sort; d.dir = sortierung.dir;
        return anruf('suche', d);
    }

    function stammdaten(d) {
        // "nicht_mehr_da" liefert der Server nur bei offset 0 - eine Antwort
        // von "Mehr laden" darf die Liste deshalb nicht loeschen.
        if (d.nicht_mehr_da === undefined && daten && daten.nicht_mehr_da) { d.nicht_mehr_da = daten.nicht_mehr_da; }
        daten = d;
        auswahl.basis = d.anzahl;
        auswahl.max = (d.max_werte === null || d.max_werte === undefined) ? null : d.max_werte;
    }

    function neuLaden() {
        var stand = ++laufend;
        sucheAnfrage(0, SEITE).then(function (a) {
            if (stand !== laufend) { return; }   // eine neuere Suche hat Vorrang
            if (!a.ok) { meldung(fehlertext(a.code), true); return; }
            stammdaten(a.data);
            hilfeText();
            gesperrtHinweis();
            zaehler();
            var sichtbar = zustandZeigen(daten.zustand);
            stoppen();
            wartend = {};
            zellen = {};
            reihen = {};
            unterwegs = {};
            baugruppen = {};
            offeneGruppe = null;
            ui.tbody.textContent = '';
            geladen = 0;
            gesamt = sichtbar ? daten.gesamt : 0;
            if (sichtbar) { zeilenAnhaengen(daten.zeilen); }
            mehrZeigen();
            if (daten.offset === 0) { extra(); }
            abfragen();
        });
    }

    function mehrLaden() {
        var knopf = ch('mehr-laden');
        if (knopf.disabled) { return; }
        var stand = laufend;
        knopf.disabled = true;
        sucheAnfrage(geladen, NACH).then(function (a) {
            knopf.disabled = false;
            if (stand !== laufend) { return; }   // inzwischen laeuft eine neue Suche
            if (!a.ok) { meldung(fehlertext(a.code), true); return; }
            stammdaten(a.data);
            // gesamt VOR zeilenAnhaengen() setzen: die Entscheidung, ob die
            // letzte Baustein-Gruppe dieses Stapels schon vollstaendig ist
            // (gruppeAbschliessen()), braucht den aktuellen Stand, nicht den
            // der vorigen Seite.
            gesamt = a.data.gesamt;
            zeilenAnhaengen(a.data.zeilen);
            mehrZeigen();
            zaehler();
            abfragen();
        });
    }

    function mehrZeigen() {
        var rest = gesamt - geladen;
        // Passt alles auf eine Seite, verschwindet der ganze Block - ein
        // "30 von 30 Eintraegen angezeigt" braucht niemand.
        sicht(ch('mehr'), !(gesamt === 0 || (rest <= 0 && gesamt <= SEITE)));
        ch('anzeige').textContent = fmt(T.anzeige, geladen, gesamt);
        sicht(ch('mehr-laden'), rest > 0);
        sicht(ch('enger'), rest > 0);
    }

    /**
     * Baustein-Baum (Nutzerwunsch 2026-09-22): oberste Ebene ist der
     * Baustein (Bezeichnung/Beschreibung/Raum/Kategorie/Typ), seine
     * Ausgaenge stehen als Kindzeilen darunter (nur Aktiv/Ausgang/Wert
     * befuellt). Aufklappbar per Klick auf die Bausteinzeile - ihre
     * Checkbox ist rein abgeleitet (disabled, "hat mindestens einen
     * aktiven Ausgang") und deshalb selbst kein Klickziel. Ein Baustein mit
     * nur EINEM Ausgang bekommt keinen Baum (Nutzerkorrektur 2026-09-22):
     * eine einzige, flache Zeile mit allen Spalten befuellt, wie vor der
     * Baumansicht - siehe flacheZeileErzeugen() und gruppeAbschliessen().
     * Der Aufklapp-Pfeil sitzt in einer EIGENEN Spalte (fm-devicebaum-
     * pfeil, direkt nach "Aktiv", siehe ChartsAuswahl::rendern()) statt im
     * Bezeichnungstext - sonst verschieben sich Pfeil UND Name gegenueber
     * den anderen Zeilen (Nutzerkorrektur 2026-09-22).
     */
    function baustainZeileErzeugen(z) {
        var tr = el('tr', 'fm-baustein-zeile');
        // MS No. (Nutzerwunsch 2026-09-22): erste Spalte, nur in der
        // site-weiten Ansicht - miniserver.php rendert den Kopf dafuer gar
        // nicht erst (ChartsAuswahl::rendern()), diese Zelle muss dort
        // deshalb ebenso entfallen, sonst verschieben sich alle Spalten.
        if (alleMs) { tr.appendChild(el('td', 'fm-col-msno', String(z.msno))); }
        var tdCb = el('td');
        var cb = el('input');
        cb.type = 'checkbox';
        cb.disabled = true;
        tdCb.appendChild(cb);
        tr.appendChild(tdCb);
        var tdPfeil = el('td', 'fm-devicebaum-pfeil');
        var pfeil = el('button', 'fm-devicebaum-toggle');
        pfeil.type = 'button';
        pfeil.setAttribute('aria-expanded', 'false');
        pfeil.setAttribute('aria-label', T.baustein_aufklappen);
        pfeil.innerHTML = '&#9656;';
        tdPfeil.appendChild(pfeil);
        tr.appendChild(tdPfeil);
        tr.appendChild(el('td', 'fm-col-bezeichnung', z.name));
        tr.appendChild(el('td', 'fm-col-beschreibung', z.beschr || ''));
        tr.appendChild(el('td', 'fm-col-raum', z.raum || ''));
        tr.appendChild(el('td', 'fm-col-kategorie', z.kat || ''));
        var typZelle = el('td', 'fm-col-typ', z.typ_name || z.typ || '');
        if (z.typ_name && z.typ_name !== z.typ) { typZelle.title = z.typ; }
        tr.appendChild(typZelle);
        tr.appendChild(el('td'));   // Ausgang: nur in Kindzeilen befuellt
        tr.appendChild(el('td'));   // Wert: nur in Kindzeilen befuellt
        var gruppe = { tr: tr, cb: cb, pfeil: pfeil, kinder: [], offen: false };
        tr.addEventListener('click', function () {
            if (gruppe.offen) { baumSchliessen(gruppe); } else { baumOeffnen(gruppe); }
        });
        ui.tbody.appendChild(tr);
        return gruppe;
    }

    function baumOeffnen(gruppe) {
        gruppe.offen = true;
        gruppe.pfeil.setAttribute('aria-expanded', 'true');
        gruppe.kinder.forEach(function (k) { if (reihen[k]) { reihen[k].tr.hidden = false; } });
    }

    function baumSchliessen(gruppe) {
        gruppe.offen = false;
        gruppe.pfeil.setAttribute('aria-expanded', 'false');
        gruppe.kinder.forEach(function (k) { if (reihen[k]) { reihen[k].tr.hidden = true; } });
    }

    /**
     * Der abgeleitete Haken auf der Bausteinzeile: an, sobald IRGENDEIN
     * Ausgang der Gruppe aktiv ist - in Hellblau (fm-checkbox-abgeleitet,
     * fm.css), damit er sich von einer echten Aktivierung unterscheidet.
     * Ist mindestens ein Ausgang aktiv, klappt der Baum automatisch auf
     * (Nutzerwunsch); Schliessen bleibt danach trotzdem moeglich - hier
     * wird nur beim UEBERGANG zu "hat einen aktiven Ausgang" geoeffnet,
     * nicht bei jedem Aufruf erneut erzwungen.
     */
    function baustainAktivAktualisieren(gruppe) {
        var aktiv = gruppe.kinder.some(function (k) { return reihen[k] && reihen[k].cb.checked; });
        var wurde = gruppe.cb.checked;
        gruppe.cb.checked = aktiv;
        gruppe.cb.classList.toggle('fm-checkbox-abgeleitet', aktiv);
        if (aktiv && !wurde) { baumOeffnen(gruppe); }
    }

    /**
     * Baut EINE Ausgangszeile - entweder als Kindzeile eines Bausteins
     * (gruppe gesetzt: Bezeichnung..Typ leer, eingerueckt, anfangs
     * versteckt bis aufgeklappt) oder als flache Zeile eines Bausteins mit
     * nur einem Ausgang (gruppe null: alle Spalten befuellt, immer
     * sichtbar, wie vor der Baumansicht). Traegt in beiden Faellen eine
     * LEERE Pfeil-Zelle - nur die Bausteinzeile eines echten Baums
     * bekommt den Pfeil.
     */
    function ausgangsZeileErzeugen(z, k, gruppe) {
        var tr = el('tr', gruppe ? 'fm-baustein-kind' : '');
        if (gruppe) { tr.hidden = !gruppe.offen; }
        // MS No.: nur in der site-weiten Ansicht, und dort nur bei einer
        // FLACHEN Zeile befuellt (gruppe null) - eine Kindzeile steht schon
        // sichtbar unter ihrer Bausteinzeile, die die Nummer traegt (wie
        // Beschreibung/Raum/Kategorie/Typ bleibt sie dort leer).
        if (alleMs) { tr.appendChild(el('td', 'fm-col-msno', gruppe ? '' : String(z.msno))); }
        var td = el('td');
        var cb = el('input');
        cb.type = 'checkbox';
        cb.checked = auswahl.gewaehltJetzt(k, z.gewaehlt);
        cb.disabled = !darfAendern;
        cb.addEventListener('change', function () {
            // msno mit in den Eintrag: in der site-weiten Ansicht (Reiter
            // "Systemwerte" auf site.php, Nutzerwunsch 2026-09-22) koennen
            // Zeilen verschiedener Miniserver gleichzeitig ungespeichert
            // sein - speichernAuto() gruppiert danach, welcher Miniserver
            // in EINEM "speichern"-Aufruf gemeint ist.
            var r = auswahl.setzen(k, { b: z.b, o: z.o, msno: z.msno }, cb.checked, !!z.gewaehlt);
            if (!r.ok) {
                cb.checked = false;
                meldung(fehlertext(r.code), true);
                return;
            }
            // Die Zeile bleibt sichtbar, auch wenn der Filter "Aktiv" sie
            // jetzt ausschliesst: sie verschwindet erst mit der naechsten
            // Suche, sonst huepfte die Liste unter der Hand.
            aktivSetzen(tr, cb.checked);
            if (gruppe) { baustainAktivAktualisieren(gruppe); }
            meldung('');
            zaehler();
            // Nutzerwunsch 2026-09-22: keine eigene "Aenderungen
            // speichern"-Handlung mehr - jeder Haken geht sofort raus.
            speichernAuto();
        });
        reihen[k] = { cb: cb, z: z, tr: tr };
        td.appendChild(cb);
        tr.appendChild(td);
        // Pfeil-Spalte: leer, nur die Bausteinzeile selbst traegt einen
        // (baustainZeileErzeugen()) - MUSS nach der Aktiv-Zelle kommen,
        // genau wie im Tabellenkopf (Aktiv, dann Pfeil), sonst landet die
        // Checkbox unter dem falschen, titellosen Kopf (Nutzerkorrektur
        // 2026-09-22: "bei Bausteinen ohne Baum steht die Selectbox in der
        // falschen Spalte").
        tr.appendChild(el('td'));
        aktivSetzen(tr, cb.checked);
        // Nutzerwunsch 2026-09-22: nicht nur das kleine Kontrollkaestchen
        // soll die Zeile aktivieren, die ganze Zeile soll klickbar sein. Ein
        // Klick auf die Checkbox selbst loest ihr eigenes 'change' schon aus
        // (sonst kippte sie zweimal); ein Klick auf den Anfordern-Knopf oder
        // ein anderes Bedienelement in der Zeile soll seine eigene Wirkung
        // behalten, nicht zusaetzlich die Auswahl umschalten. Bewusst KEINE
        // cursor-Regel dafuer (siehe die anderen Kommentare in diesem
        // Bereich) - der Mauszeiger bleibt ueberall der Standardzeiger.
        tr.addEventListener('click', function (ev) {
            if (cb.disabled || ev.target === cb) { return; }
            if (ev.target.closest && ev.target.closest('button, a, input, select, label')) { return; }
            cb.checked = !cb.checked;
            cb.dispatchEvent(new Event('change', { bubbles: true }));
        });
        if (gruppe) {
            // Nutzerwunsch 2026-09-22: die Kindzeile wiederholt die
            // Bezeichnung ihres Bausteins, mit einem Pfeil nach unten/
            // rechts davor (z.name ist bei JEDER Zeile eines Bausteins
            // identisch, auch bei einer Kindzeile - dieselbe k.block_name-
            // Spalte) - bessere Uebersicht, gerade wenn nur eine einzelne
            // Kindzeile sichtbar ist (gefilterte Ansicht). Nutzerkorrektur
            // 2026-09-22 (zweimal nachgebessert): weder ein Pfeilzeichen
            // (U+21B3, schriftartabhaengiger optischer Schwerpunkt) noch
            // dasselbe als gezeichnetes SVG mit vertical-align: middle sass
            // zuverlaessig mittig zur Textzeile - vertical-align richtet
            // sich nach der Grundlinie plus einem Bruchteil der x-Hoehe,
            // nicht nach der GEOMETRISCHEN Zeilenmitte. fm-baustein-name-
            // kind-reihe loest das stattdessen ueber Flexbox
            // (align-items: center = echte Boxmitte, unabhaengig von jeder
            // Schrift) - Pfeil und Text als zwei Flex-Kinder einer Zeile.
            // Ein Zeilenumbruch im Textteil bleibt dabei automatisch auf
            // dessen eigene Box beschraenkt (beginnt rechts vom Pfeil),
            // ohne den fruehere haengenden Einzug (padding-left/text-indent)
            // - der hatte den Umbruch zugleich zu weit eingerueckt
            // (Nutzerkorrektur: "die zweite Zeile wird zu weit nach rechts
            // eingerueckt").
            var nameZelle = el('td', 'fm-col-bezeichnung');
            var reihe = el('span', 'fm-baustein-name-kind-reihe');
            var pfeilSvg = el('span', 'fm-baustein-pfeil-zeichen');
            pfeilSvg.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
                + 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
                + '<path d="M7 4v10h9"/><path d="M13 10l4 4-4 4"/></svg>';
            reihe.appendChild(pfeilSvg);
            reihe.appendChild(el('span', 'fm-baustein-name-kind-text', z.name));
            nameZelle.appendChild(reihe);
            tr.appendChild(nameZelle);
            tr.appendChild(el('td', 'fm-col-beschreibung'));
            tr.appendChild(el('td', 'fm-col-raum'));
            tr.appendChild(el('td', 'fm-col-kategorie'));
            tr.appendChild(el('td', 'fm-col-typ'));
        } else {
            tr.appendChild(el('td', 'fm-col-bezeichnung', z.name));
            tr.appendChild(el('td', 'fm-col-beschreibung', z.beschr || ''));
            tr.appendChild(el('td', 'fm-col-raum', z.raum || ''));
            tr.appendChild(el('td', 'fm-col-kategorie', z.kat || ''));
            var typZelle = el('td', 'fm-col-typ', z.typ_name || z.typ || '');
            if (z.typ_name && z.typ_name !== z.typ) { typZelle.title = z.typ; }
            tr.appendChild(typZelle);
        }
        // Nutzerwunsch 2026-09-22: die Zelle zeigt nur den kurzen
        // Ausgangsnamen (z.B. "Tp") - der Hilfetext (Beschreibung des
        // Ausgangs aus dem Elementkatalog) steht als Tooltip, nicht mehr
        // ausgeschrieben in der Spalte, sonst sprengte er die Breite.
        // fm-baustein-einzug rueckt eine Kindzeile sichtbar unter ihren
        // Baustein ein; eine flache Zeile (kein Baum) bekommt keinen Einzug.
        var ausgangZelle = el('td', gruppe ? 'fm-baustein-einzug' : null, z.o);
        if (z.text) { ausgangZelle.title = z.text + ' (' + z.o + ')'; }
        tr.appendChild(ausgangZelle);
        var wz = el('td', 'fm-charts-wert');
        tr.appendChild(wz);
        zellen[k] = { z: z, td: wz };
        wertZelle(wz, z);
        ui.tbody.appendChild(tr);
        if (gruppe) {
            gruppe.kinder.push(k);
            baustainAktivAktualisieren(gruppe);
        }
    }

    /**
     * Entscheidet Baum oder flache Zeile, sobald eine Baustein-Gruppe
     * VOLLSTAENDIG bekannt ist (siehe zeilenAnhaengen()): genau ein Ausgang
     * -> flache Zeile (Nutzerwunsch 2026-09-22, kein Baum fuer nur einen
     * Ausgang), mehrere -> Bausteinzeile plus Kindzeilen.
     *
     * Bei aktivem Filter gilt das NICHT (Nutzerwunsch 2026-09-22, "der
     * Filter Aktiv zeigt jetzt nur den Ausgang, es muss aber immer auch
     * das Hauptelement gezeigt werden"): ein Filter kann Geschwister-
     * Ausgaenge desselben Bausteins ausblenden, ohne dass hier bekannt
     * waere, ob dieser Baustein tatsaechlich nur einen einzigen Ausgang
     * hat oder nur einer davon passt - deshalb IMMER als Baum, gleich
     * aufgeklappt, solange ein Filter greift.
     */
    function gruppeAbschliessen(offen) {
        var gefiltert = gefiltertAktiv();
        if (offen.zeilen.length === 1 && !gefiltert) {
            var z = offen.zeilen[0];
            ausgangsZeileErzeugen(z, schluessel(z.b, z.o), null);
            return;
        }
        var gruppe = baustainZeileErzeugen(offen.zeilen[0]);
        baugruppen[offen.b] = gruppe;
        offen.zeilen.forEach(function (z) { ausgangsZeileErzeugen(z, schluessel(z.b, z.o), gruppe); });
        if (gefiltert) { baumOeffnen(gruppe); }
    }

    function zeilenAnhaengen(zeilen) {
        zeilen.forEach(function (z) {
            // msno mit in die Grenzpruefung (site-weite Ansicht, Nutzerwunsch
            // 2026-09-22): ChartKatalog::suchen()s Sortierung stellt msno
            // ohnehin vor block_uuid, ein Miniserverwechsel bricht die
            // Gruppe also so gut wie immer auch schon ueber b - explizit
            // pruefen kostet nichts und macht es unabhaengig davon.
            if (offeneGruppe && (offeneGruppe.msno !== z.msno || offeneGruppe.b !== z.b)) {
                gruppeAbschliessen(offeneGruppe);
                offeneGruppe = null;
            }
            if (!offeneGruppe) { offeneGruppe = { msno: z.msno, b: z.b, zeilen: [] }; }
            offeneGruppe.zeilen.push(z);
        });
        geladen += zeilen.length;
        // Die letzte Gruppe dieses Stapels ist nur dann sicher vollstaendig,
        // wenn keine weiteren Zeilen mehr folgen koennen: ChartKatalog::
        // suchen() haelt die Ausgaenge eines Bausteins zusammen (Tiebreak
        // block_uuid vor out_name), also KOENNTE "Mehr laden" noch weitere
        // Ausgaenge DIESES Bausteins nachliefern, solange der Katalog nicht
        // erschoepft ist - erst am Ende darf entschieden werden, ob es beim
        // einen gesehenen Ausgang bleibt (flache Zeile) oder ein Baum
        // daraus wird.
        if (offeneGruppe && geladen >= gesamt) {
            gruppeAbschliessen(offeneGruppe);
            offeneGruppe = null;
        }
        grenzeAnwenden();
    }

    /**
     * Zustand des Katalogs. "aktuell" zeigt die Tabelle, "zuordnung" zeigt
     * sie ebenfalls (sie bleibt leer) samt Begruendung, alles andere nur
     * den Grund - eine leere Tabelle ohne Erklaerung sieht aus wie ein
     * Fehler des Produkts.
     */
    function zustandZeigen(zustand) {
        var text = zustand === 'kein_projekt' ? T.kein_projekt
                 : zustand === 'bauen_laeuft' ? T.bauen_laeuft
                 : zustand === 'parse' ? T.projekt_parse
                 : zustand === 'zuordnung' ? T.zuordnung
                 // Bausteine gelesen, aber kein auswertbarer Ausgang: eigener
                 // Text, nicht der von "zuordnung" - der spricht von mehreren
                 // Miniservern und waere hier schlicht falsch.
                 : zustand === 'leer' ? T.leer : '';
        ch('leer-text').textContent = text;
        sicht(ch('leer'), text !== '');
        var sichtbar = (zustand === 'aktuell' || zustand === 'zuordnung');
        sicht(ch('inhalt'), sichtbar);
        return sichtbar;
    }

    // ------------------------------------------------- Filter, Sortierung
    function filterFelder() { return wurzel.querySelectorAll('[data-ch-filter]'); }

    function filterName(feld) {
        var n = feld.getAttribute('data-ch-filter');
        return n === 'suche' ? 'q' : n;
    }

    function filterUebernehmen() {
        Array.prototype.forEach.call(filterFelder(), function (feld) {
            var k = filterName(feld);
            if (Object.prototype.hasOwnProperty.call(filter, k)) { filter[k] = feld.value.trim(); }
        });
        neuLaden();
    }

    function sortSetzen(th) {
        var k = th.getAttribute('data-ch-sort');
        var dir;
        if (sortierung.sort === k) {
            dir = sortierung.dir === 'asc' ? 'desc' : 'asc';
        } else {
            // Beim Wert will man zuerst den groessten sehen. Bei "Aktiv"
            // bleibt es bei asc: der Server dreht diese Spalte selbst um,
            // asc heisst dort "die gewaehlten zuerst".
            dir = (k === 'wert') ? 'desc' : 'asc';
        }
        sortierung = { sort: k, dir: dir };
        sortPfeile();
        neuLaden();
    }

    function sortPfeile() {
        Array.prototype.forEach.call(wurzel.querySelectorAll('[data-ch-sort]'), function (th) {
            if (th.getAttribute('data-ch-sort') === sortierung.sort) {
                th.setAttribute('data-sort-dir', sortierung.dir);
            } else {
                th.removeAttribute('data-sort-dir');
            }
        });
    }

    function verdrahtenFilter() {
        Array.prototype.forEach.call(filterFelder(), function (feld) {
            if (feld.getAttribute('data-ch-filter') === 'suche') {
                feld.addEventListener('input', function () {
                    if (suchTimer !== null) { global.clearTimeout(suchTimer); }
                    var eigener = global.setTimeout(function () {
                        // Nur der zuletzt gestartete Zeitgeber darf suchen -
                        // und nur, solange die Seite noch steht: nach dem
                        // <main>-Tausch durch fm.js schriebe filterUebernehmen()
                        // in eine Tabelle, die es nicht mehr gibt.
                        if (suchTimer !== eigener) { return; }
                        suchTimer = null;
                        if (!doc.body || !doc.body.contains(wurzel)) { return; }
                        filterUebernehmen();
                    }, SUCH_MS);
                    suchTimer = eigener;
                });
            } else {
                feld.addEventListener('change', filterUebernehmen);
            }
        });
        // Zwei Zuruecksetzen-Knoepfe wie in fm.js: "auswahl" leert nur die
        // Auswahllisten, "suche" nur das Suchfeld.
        Array.prototype.forEach.call(wurzel.querySelectorAll('[data-ch-reset]'), function (knopf) {
            knopf.addEventListener('click', function () {
                var ziel = knopf.getAttribute('data-ch-reset');
                Array.prototype.forEach.call(filterFelder(), function (feld) {
                    var istSuche = feld.getAttribute('data-ch-filter') === 'suche';
                    if ((ziel === 'suche') === istSuche) { feld.value = ''; }
                });
                filterUebernehmen();
            });
        });
        Array.prototype.forEach.call(wurzel.querySelectorAll('[data-ch-sort]'), function (th) {
            th.addEventListener('click', function () { sortSetzen(th); });
        });
        sortPfeile();
    }

    // --------------------------------------------------------- Speichern
    /**
     * Sofort-Speichern (Nutzerwunsch 2026-09-22: kein eigener "Aenderungen
     * speichern"-Knopf mehr - jeder Haken geht sofort raus). Ausgeloest nach
     * jedem Klick auf ein Kontrollkaestchen (Haupttabelle wie "nicht mehr
     * da"). Waehrend eine Anfrage laeuft, sperrt sie NUR die gerade
     * gesendeten Kaestchen; kommt in der Zwischenzeit ein weiterer Klick auf
     * eine ANDERE Zeile, sammelt sich der neue Haken in auswahl und wird am
     * Ende dieser Anfrage sofort nachgeschickt (die abschliessende
     * speichernAuto()) - so bleibt jede Aenderung binnen Sekunden beim
     * Server, statt stundenlang ungesendet in auswahl.hinzu/weg zu stehen.
     * Genau DAS war die Ursache eines gemeldeten Fehlers (2026-09-22): ein
     * vergessener, nie gespeicherter Haken von Stunden zuvor wurde beim
     * naechsten Speichern-Klick mit hinausgeschickt und machte eine bereits
     * aktive Zeile ungewollt wieder inaktiv.
     *
     * In der site-weiten Ansicht (Reiter "Systemwerte" auf site.php,
     * Nutzerwunsch 2026-09-22) koennen ungespeicherte Zeilen VERSCHIEDENER
     * Miniserver gleichzeitig in auswahl.hinzu/weg stehen - ein einzelner
     * "speichern"-Aufruf darf aber nur EINEN Miniserver tragen
     * (Chart::auswahlAendern() ist bewusst so geblieben, siehe dort). Diese
     * Funktion nimmt deshalb pro Aufruf nur die Eintraege EINES Miniservers
     * (der msno der ZUERST gefundenen offenen Aenderung) - der Rest bleibt
     * fuer den naechsten, rekursiven Aufruf (unten) stehen. Ausserhalb der
     * site-weiten Ansicht gibt es ohnehin nur einen Miniserver, der Filter
     * ist dort ein wirkungsloser Durchlauf.
     */
    function speicherTeil() {
        var ersterSchluessel = Object.keys(auswahl.hinzu)[0];
        var ersterEintrag = ersterSchluessel !== undefined ? auswahl.hinzu[ersterSchluessel] : undefined;
        if (ersterEintrag === undefined) {
            ersterSchluessel = Object.keys(auswahl.weg)[0];
            ersterEintrag = ersterSchluessel !== undefined ? auswahl.weg[ersterSchluessel] : undefined;
        }
        if (ersterEintrag === undefined) { return null; }
        var zielMsno = ersterEintrag.msno;
        var h = {}, w = {};
        Object.keys(auswahl.hinzu).forEach(function (k) { if (auswahl.hinzu[k].msno === zielMsno) { h[k] = auswahl.hinzu[k]; } });
        Object.keys(auswahl.weg).forEach(function (k) { if (auswahl.weg[k].msno === zielMsno) { w[k] = auswahl.weg[k]; } });
        return { msno: zielMsno, hinzu: h, weg: w };
    }

    function speichernAuto() {
        if (speicherLaeuft || !auswahl.offen()) { return; }
        var snap = speicherTeil();
        if (!snap) { return; }
        var betroffen = Object.keys(snap.hinzu).concat(Object.keys(snap.weg));
        speicherLaeuft = true;
        betroffen.forEach(function (k) { unterwegs[k] = true; if (reihen[k]) { reihen[k].cb.disabled = true; } });
        anruf('speichern', { msno: snap.msno, hinzu: liste(snap.hinzu), weg: liste(snap.weg) }).then(function (a) {
            speicherLaeuft = false;
            betroffen.forEach(function (k) { delete unterwegs[k]; });
            if (!a.ok) {
                // Fehlgeschlagene Aenderungen zurueckziehen: das Kaestchen
                // zeigt wieder den zuletzt bestaetigten Zustand, nicht den
                // gescheiterten Versuch - ohne einen "Speichern"-Knopf zum
                // erneuten Anstossen waere ein stehen gebliebener Versuch
                // sonst ein Haken, der weder gespeichert noch zurueckgesetzt ist.
                Object.keys(snap.hinzu).forEach(function (k) {
                    delete auswahl.hinzu[k];
                    if (reihen[k]) { reihen[k].cb.checked = false; }
                    if (reihen[k] && reihen[k].z) { aktivSetzen(reihen[k].cb.closest('tr'), false); }
                });
                Object.keys(snap.weg).forEach(function (k) {
                    delete auswahl.weg[k];
                    if (reihen[k]) { reihen[k].cb.checked = true; }
                    if (reihen[k] && reihen[k].z) { aktivSetzen(reihen[k].cb.closest('tr'), true); }
                });
                meldung(fehlertext(a.code), true);
            } else {
                auswahl.bestaetigen(snap);
                Object.keys(snap.hinzu).forEach(function (k) { if (reihen[k] && reihen[k].z) { reihen[k].z.gewaehlt = true; } });
                Object.keys(snap.weg).forEach(function (k) { if (reihen[k] && reihen[k].z) { reihen[k].z.gewaehlt = false; } });
                if (daten && daten.nicht_mehr_da) {
                    var vorher = daten.nicht_mehr_da.length;
                    daten.nicht_mehr_da = daten.nicht_mehr_da.filter(function (w) { return !snap.weg[schluessel(w.b, w.o)]; });
                    if (daten.nicht_mehr_da.length !== vorher) { extra(); }
                }
                meldung('');
                geaendertMelden();
            }
            betroffen.forEach(function (k) {
                if (!reihen[k]) { return; }
                reihen[k].cb.disabled = !darfAendern;
                // Baustein-Haken nachziehen: bei einem fehlgeschlagenen
                // Versuch (oben zurueckgezogen) genauso wie bei einem
                // geglueckten - beide Male kann sich "hat einen aktiven
                // Ausgang" fuer die Gruppe dieser Zeile geaendert haben.
                if (reihen[k].z && baugruppen[reihen[k].z.b]) { baustainAktivAktualisieren(baugruppen[reihen[k].z.b]); }
            });
            zaehler();
            grenzeAnwenden();
            // Waehrenddessen aufgelaufene Aenderungen gleich mitnehmen.
            speichernAuto();
        });
    }

    // ------------------------------------------------------------ Popups
    function popupOeffnen(modal) {
        window.FMPopup.meldung(modal.querySelector('[data-ch="popup-fehler"]'), '');
        modal.removeAttribute('hidden');
    }

    function popupSchliessen(modal) { modal.setAttribute('hidden', 'hidden'); }

    function popupFehler(modal, text) {
        window.FMPopup.meldung(modal.querySelector('[data-ch="popup-fehler"]'), text);
    }

    function popupVerdrahten(modal) {
        modal.addEventListener('click', function (ev) { if (ev.target === modal) { popupSchliessen(modal); } });
        Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (k) {
            k.addEventListener('click', function () { popupSchliessen(modal); });
        });
    }

    function aktualisieren(modal) {
        var ok = modal.querySelector('[data-ch="aktualisieren-ok"]');
        ok.disabled = true;
        anruf('aktualisieren', { msno: msno }).then(function (a) {
            ok.disabled = false;
            if (a.ok) {
                popupSchliessen(modal);
                meldung(T.aktualisieren_ok, false);
            } else {
                popupFehler(modal, fehlertext(a.code));
            }
        });
    }

    function abwaehlen(modal) {
        var ok = modal.querySelector('[data-ch="abwaehlen-ok"]');
        ok.disabled = true;
        var d = filterDaten();
        if (!alleMs) { d.msno = msno; }
        anruf('alle_abwaehlen', d).then(function (a) {
            ok.disabled = false;
            if (!a.ok) {
                popupFehler(modal, fehlertext(a.code));
                return;
            }
            // Der Server hat die sichtbare (gefilterte) Auswahl geloescht.
            // Eigene, noch nicht gespeicherte Haken bleiben stehen zu
            // lassen waere hier riskant: ein lokal zurueckgenommener Haken
            // (weg) auf einer Zeile, die der Server gerade mit geloescht
            // hat, zaehlte sonst doppelt (einmal ueber die neue basis,
            // einmal ueber die weiterhin gefuellte weg-Karte) - darum
            // werden alle ungespeicherten Haken verworfen, nicht nur die
            // der sichtbaren Zeilen.
            auswahl.leeren();
            neuLaden();
            popupSchliessen(modal);
            meldung(T.gespeichert, false);
            geaendertMelden();
        });
    }

    /**
     * "Werte aktualisieren": fordert fuer die sichtbaren Zeilen, die aktiv
     * sind oder einen bekannten Wert haben, eine neue Messung an, ohne Bestaetigung (dieselbe
     * Kostenabwaegung wie beim einzelnen Anfordern-Knopf - der Hinweis
     * steht als Tooltip am Knopf, nicht in einem Zwischenschritt).
     */
    function werteAktualisieren(btn) {
        btn.disabled = true;
        // Bugfund waehrend der site-weiten Ansicht (Nutzerwunsch 2026-09-22):
        // msno fehlte hier schon VORHER im Aufruf - jeder Klick auf "Werte
        // aktualisieren" waere serverseitig immer mit "ungueltig"
        // gescheitert (ChartsApi::entscheiden() verlangte msno fuer diese
        // Aktion). Wie bei den anderen Aufrufen: weg, wenn die Seite alle
        // Miniserver zeigt.
        var d = filterDaten();
        if (!alleMs) { d.msno = msno; }
        anruf('werte_aktualisieren', d).then(function (a) {
            btn.disabled = false;
            if (!a.ok) {
                meldung(fehlertext(a.code), true);
                return;
            }
            var text = fmt(T.werte_aktualisieren_ok, a.data.angefordert);
            if (a.data.uebersprungen > 0) {
                text += ' ' + fmt(T.werte_aktualisieren_grenze, a.data.uebersprungen);
            }
            meldung(text, false);
            neuLaden();
            abfragen();
        });
    }

    function popups() {
        var m1 = wurzel.querySelector('#fm-charts-abwaehlen-modal');
        var m2 = wurzel.querySelector('#fm-charts-aktualisieren-modal');
        if (m1) {
            popupVerdrahten(m1);
            ch('abwaehlen').addEventListener('click', function () {
                // Die gespeicherte Zahl DIESES Miniservers kommt vom Server
                // (aktiv_anzahl) - der Browser kennt immer nur die geladenen
                // Zeilen und haette bei 300 von 9000 falsch gezaehlt. Noch
                // nicht gespeicherte Haken bleiben bewusst aussen vor:
                // "alle abwaehlen" wirkt auf das, was gespeichert ist.
                var n = (daten && daten.aktiv_anzahl !== undefined) ? daten.aktiv_anzahl : 0;
                if (window.FMPopup) { window.FMPopup.loeschabfrageFuellen(m1, { name: String(n) }); }
                popupOeffnen(m1);
            });
            m1.querySelector('[data-ch="abwaehlen-ok"]').addEventListener('click', function () { abwaehlen(m1); });
        }
        if (m2) {
            popupVerdrahten(m2);
            // Nur noch der Knopf im leeren Zustand (kein Katalog usw.) -
            // der im Werkzeugbereich heisst seit 2026-09-22 "Werte
            // aktualisieren" und traegt data-ch="werte-aktualisieren"
            // statt data-ch-aktualisieren (siehe unten).
            Array.prototype.forEach.call(wurzel.querySelectorAll('[data-ch-aktualisieren]'), function (k) {
                k.addEventListener('click', function () { popupOeffnen(m2); });
            });
            m2.querySelector('[data-ch="aktualisieren-ok"]').addEventListener('click', function () { aktualisieren(m2); });
        }
        var wa = ch('werte-aktualisieren');
        if (wa) { wa.addEventListener('click', function () { werteAktualisieren(wa); }); }
    }

    // ------------------------------------------------------------ Grenzen
    // Satz zum letzten erfolgreichen Speichern der Grenzen, fuer den Button
    // des neu gebauten Blocks.
    var grenzenErgebnis = null;

    function grenzenBlock() {
        var box = el('div', 'fm-charts-grenzen');
        box.appendChild(el('h4', null, T.grenzen_titel));
        var felder = {};
        // Zwei verschiedene Dinge, und sie durften nicht verwechselt werden:
        // "grenzen" sind die WIRKSAMEN Werte (Vorgabe, dann Inhaber, dann
        // Standort), "standort_grenzen" ist allein die Ueberschreibung DIESES
        // Standorts - und nur die schreibt der Knopf. Stand im Feld der
        // wirksame Wert, machte ein Klick auf Speichern aus einer geerbten
        // Vorgabe stillschweigend eine feste Standortgrenze, die spaeteren
        // Aenderungen des Inhabers nicht mehr folgt.
        var g = daten.grenzen || {};
        var eigen = daten.standort_grenzen || {};
        [['max_werte', T.grenze_max], ['detail_tage', T.grenze_detail], ['stunden_tage', T.grenze_stunden]].forEach(function (f) {
            var lb = el('label', 'fm-charts-grenze');
            lb.appendChild(el('span', null, f[1] + ' '));
            var inp = el('input');
            inp.type = 'number';
            inp.min = '1';
            // Leer = keine eigene Grenze. Der Platzhalter zeigt, was dann gilt.
            inp.value = (eigen[f[0]] === null || eigen[f[0]] === undefined) ? '' : String(eigen[f[0]]);
            inp.placeholder = (g[f[0]] === null || g[f[0]] === undefined) ? '' : String(g[f[0]]);
            felder[f[0]] = inp;
            lb.appendChild(inp);
            box.appendChild(lb);
        });
        function senden(werte, knopf) {
            if (knopf && global.FMSpeichern) { global.FMSpeichern.laeuft(knopf); }
            anruf('grenzen', { werte: werte }).then(function (a) {
                var satz = a.ok ? T.grenzen_gespeichert : fehlertext(a.code);
                meldung(satz, !a.ok);
                if (knopf && global.FMSpeichern) {
                    if (a.ok) { grenzenErgebnis = satz; global.FMSpeichern.zuruecksetzen(knopf); }
                    else { global.FMSpeichern.fehler(knopf, satz); }
                }
                // Neu laden statt die Felder von Hand nachzuziehen: mit der
                // Grenze aendert sich auch, was die Suche liefert.
                if (a.ok) { neuLaden(); }
            });
        }
        var s = el('button', 'fm-btn', T.grenze_speichern);
        s.type = 'button';
        // Nach dem Neuaufbau traegt der neue Button das Ergebnis (speichern.js).
        if (grenzenErgebnis !== null && global.FMSpeichern) {
            var erg = grenzenErgebnis;
            grenzenErgebnis = null;
            setTimeout(function () { global.FMSpeichern.ok(s, erg); }, 0);
        }
        s.addEventListener('click', function () {
            // Ein leeres Feld heisst "keine eigene Grenze" und wird gar nicht
            // erst mitgeschickt: Chart::gueltig() prueft nur die Felder, die
            // da sind, und was fehlt, bleibt geerbt. Sind alle drei leer,
            // faellt der Standort komplett auf die Vorgabe zurueck - dasselbe
            // wie der Knopf daneben.
            var werte = {};
            Object.keys(felder).forEach(function (n) {
                var roh = String(felder[n].value).replace(/^\s+|\s+$/g, '');
                if (roh !== '') { werte[n] = parseInt(roh, 10); }
            });
            senden(werte, s);
        });
        var v = el('button', 'fm-btn fm-btn-sekundaer', T.grenze_vorgabe);
        v.type = 'button';
        v.addEventListener('click', function () { senden({}); });
        box.appendChild(s);
        box.appendChild(v);
        return box;
    }

    // Einleitungstext: %s wird zum Zeitpunkt der Projektdatei, immer in
    // Ortszeit des Browsers (standEpoch() oben waehlt die Quelle).
    function hilfeText() {
        var p = ch('hilfe');
        p.textContent = '';
        var epoch = daten ? standEpoch(daten.katalog_stand, daten.katalog_epoch) : 0;
        if (epoch === 0) {
            p.appendChild(doc.createTextNode(T.hilfe_ohne_datum));
            return;
        }
        var teile = String(T.hilfe).split('%s');
        p.appendChild(doc.createTextNode(teile[0]));
        for (var i = 1; i < teile.length; i++) {
            p.appendChild(el('span', 'fm-charts-katalog-zeit', zeit(epoch)));
            p.appendChild(doc.createTextNode(teile[i]));
        }
    }

    function gesperrtHinweis() {
        if (!daten.gesperrt || gesperrtGezeigt) { return; }
        gesperrtGezeigt = true;
        var g = el('p', 'fm-charts-hinweis', T.gesperrt);
        // Direkt NACH dem Einleitungstext - die Meldung (Fehler) bleibt das
        // oberste Element (Nutzerwunsch 2026-09-22).
        ch('hilfe').parentNode.insertBefore(g, ch('hilfe').nextSibling);
    }

    function extra() {
        var box = ch('extra');
        box.textContent = '';
        var fehlend = (daten && daten.nicht_mehr_da) ? daten.nicht_mehr_da : [];
        if (fehlend.length) {
            box.appendChild(el('h4', null, T.nicht_mehr_da));
            var ul = el('ul');
            fehlend.forEach(function (w) {
                var k = schluessel(w.b, w.o);
                var li = el('li');
                var lb = el('label');
                var cb = el('input');
                cb.type = 'checkbox';
                cb.checked = auswahl.gewaehltJetzt(k, true);
                cb.disabled = !darfAendern;
                cb.addEventListener('change', function () {
                    // Diese Eintraege stehen beim Server, aber nicht mehr im
                    // Katalog - sie sind immer "gespeichert gewaehlt" und
                    // lassen sich nur abwaehlen (kein "hinzu" moeglich: ein
                    // Katalog-Eintrag, den es nicht mehr gibt, laesst sich
                    // nicht erneut speichern). msno kommt von Chart::
                    // nichtMehrDa() mit (site-weite Ansicht, siehe oben).
                    var r = auswahl.setzen(k, { b: w.b, o: w.o, msno: w.msno }, cb.checked, true);
                    if (!r.ok) {
                        cb.checked = false;
                        meldung(fehlertext(r.code), true);
                        return;
                    }
                    meldung('');
                    zaehler();
                    speichernAuto();
                });
                reihen[k] = { cb: cb, z: null };
                lb.appendChild(cb);
                // MS No. mit im Text (site-weite Ansicht, Nutzerwunsch
                // 2026-09-22): welcher Miniserver ist sonst nicht erkennbar,
                // Chart::nichtMehrDa() liefert w.msno dafuer mit.
                lb.appendChild(doc.createTextNode(' ' + w.label + ' (' + w.o + ')' + (alleMs ? ' - ' + fmt(T.msno_kurz, w.msno) : '')));
                li.appendChild(lb);
                ul.appendChild(li);
            });
            box.appendChild(ul);
        }
        if (istInhaber && !daten.gesperrt) { box.appendChild(grenzenBlock()); }
    }

    function ersteLadung() {
        // Meldung ueber der Reiterleiste (FMMeldungOben, Layout::head()).
        ui.meldung = (window.FMMeldungOben ? window.FMMeldungOben(ch('meldung') || document.querySelector('#fm-meldung-oben [data-ch="meldung"]')) : ch('meldung'));
        ui.zaehler = ch('zaehler');
        ui.tbody = wurzel.querySelector('#systemwerte-tabelle tbody');
        verdrahtenFilter();
        popups();
        ch('mehr-laden').addEventListener('click', mehrLaden);

        // Die Optionen der Auswahllisten und die erste Seite kommen
        // unabhaengig voneinander - die Liste soll nicht auf die Optionen
        // warten muessen. msno weg in der site-weiten Ansicht (Nutzerwunsch
        // 2026-09-22): ChartKatalog::optionen() liefert dann zusaetzlich
        // 'msno'/'msno_namen' fuer den MS-No.-Filter selbst.
        var od = {};
        if (!alleMs) { od.msno = msno; }
        anruf('optionen', od).then(function (a) {
            if (!a.ok) { return; }
            var felder = alleMs ? ['msno', 'raum', 'kat', 'typ'] : ['raum', 'kat', 'typ'];
            felder.forEach(function (f) {
                var s = wurzel.querySelector('[data-ch-filter="' + f + '"]');
                if (!s) { return; }
                optionen(s, a.data[f] || [], f === 'typ' ? a.data.typ_namen : (f === 'msno' ? a.data.msno_namen : null));
                // Eine waehrenddessen getroffene Wahl erhalten; steht sie
                // nicht in den Optionen, faellt das Feld auf "Alle" zurueck
                // und der Filter muss das auch tun.
                s.value = filter[f];
                if (s.value !== filter[f]) { filter[f] = s.value; }
            });
        });
        neuLaden();
    }

    // Die Liste wird erst geholt, wenn der Reiter sichtbar wird: die Seite
    // rendert alle Reiter, nicht jeder Besuch braucht die Auswahl.
    var panel = wurzel.closest ? wurzel.closest('.fm-tabpanel') : null;
    var angestossen = false;
    function laden() {
        if (angestossen) { return; }
        angestossen = true;
        ersteLadung();
    }
    if (!panel || panel.classList.contains('fm-tabpanel-active')) {
        laden();
    } else if (global.MutationObserver) {
        var beobachter = new global.MutationObserver(function () {
            if (panel.classList.contains('fm-tabpanel-active')) {
                beobachter.disconnect();
                laden();
            }
        });
        beobachter.observe(panel, { attributes: true, attributeFilter: ['class'] });
    } else {
        laden();
    }
    }

    global.FMSystemwerte = { init: starten };
    starten();
})(typeof window !== 'undefined' ? window : globalThis);
