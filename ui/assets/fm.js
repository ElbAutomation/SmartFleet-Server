// Kleines Skript der Partner-UI: Reiter umschalten, Hell/Dunkel
// umschalten, Live-Werte nachladen. Kein Framework, kein Build.
//
// Die Farbwahl bleibt im Cookie, damit Layout::head sie beim naechsten
// Aufruf serverseitig setzt und die Seite nicht erst hell aufblitzt und
// dann dunkel wird (Spec 7.0).
(function () {
    'use strict';

    var THEME_COOKIE = 'fm_theme';
    // Ein Jahr, in Sekunden - lang genug, dass die Wahl nicht staendig
    // neu getroffen werden muss.
    var THEME_MAX_AGE = 31536000;

    function setCookie(name, value, maxAge) {
        document.cookie = name + '=' + value + '; path=/; max-age=' + maxAge + '; SameSite=Lax';
    }

    /**
     * Schaltet zwischen hell und dunkel um: Klasse an body, Cookie setzen.
     */
    function initTheme() {
        var btn = document.getElementById('fm-theme-toggle');
        if (!btn) {
            return;
        }
        btn.addEventListener('click', function () {
            var istDunkel = document.body.classList.toggle('fm-dark');
            setCookie(THEME_COOKIE, istDunkel ? 'dark' : 'light', THEME_MAX_AGE);
        });
    }

    /**
     * Nutzerfund 2026-09-06 ("das haben wir fast jedes Mal, wenn du ein
     * Formularelement baust"): ein normales POST-Formular ohne eigene
     * JavaScript-Behandlung fuehrt zu einem echten Seitenwechsel (der
     * Server antwortet mit einem Redirect) - der Browser kennt dabei keine
     * Scrollposition und die Seite springt nach dem Absenden an den Anfang,
     * selbst wenn das Formular weit unten stand. Generisch geloest statt je
     * Formular: die Position wird bei JEDEM echten POST-Absenden im
     * sessionStorage gemerkt und nach dem naechsten Laden einmalig wieder
     * angefahren - unabhaengig davon, welche Seite als naechstes kommt oder
     * welches Formular das war. Ein AJAX-Formular (z.B. ueber
     * sendeFormularPerFetch(), siehe dort - auf site.php inzwischen JEDES
     * Formular) ruft preventDefault() auf, bevor 'submit' hier ankommt, und
     * loest deshalb nie einen Seitenwechsel aus - fuer solche bleibt die
     * Position ohnehin unveraendert. Bleibt als Ausweichloesung fuer Seiten
     * ohne eigenes <main>-Austausch-Formular (z.B. settings.php).
     */
    function initFormularScrollErhalt() {
        var SCHLUESSEL = 'fm-scroll-restore';

        document.addEventListener('submit', function (ev) {
            var form = ev.target;
            if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() !== 'post') {
                return;
            }
            try {
                sessionStorage.setItem(SCHLUESSEL, String(window.scrollY));
            } catch (e) {
                // Privater Modus o.ae. ohne Storage - dann bleibt es beim
                // bisherigen Verhalten, kein Absturz.
            }
        }, true);

        var gemerkt = null;
        try {
            gemerkt = sessionStorage.getItem(SCHLUESSEL);
            if (gemerkt !== null) {
                sessionStorage.removeItem(SCHLUESSEL);
            }
        } catch (e) {
            gemerkt = null;
        }
        if (gemerkt === null) {
            return;
        }
        var y = parseInt(gemerkt, 10);
        if (isNaN(y)) {
            return;
        }
        // Erst nach 'load', nicht schon bei DOMContentLoaded: Bilder und
        // Nachlade-Inhalte (initInhalt()) koennen die Seitenhoehe noch
        // verschieben, ein zu frueher Sprung landete dann daneben.
        window.addEventListener('load', function () {
            window.scrollTo(0, y);
        });
    }

    /**
     * Reiter innerhalb einer Seite: Buttons mit [data-tab] schalten die
     * Sichtbarkeit von Elementen mit passender [data-tabpanel] um. Rein
     * clientseitig, laedt selbst nichts nach - fuer das automatische
     * Neuladen ganzer Ansichten gibt es planeAutoReload() (siehe dort), das nach
     * jedem Reiterwechsel neu bewertet wird.
     */
    function initTabs() {
        var tabs = document.querySelectorAll('[data-tab]');
        if (!tabs.length) {
            return;
        }
        Array.prototype.forEach.call(tabs, function (tab) {
            tab.addEventListener('click', function () {
                var ziel = tab.getAttribute('data-tab');
                var gruppe = tab.closest('.fm-tabs');
                if (!gruppe) {
                    return;
                }
                var geschwister = gruppe.querySelectorAll('[data-tab]');
                Array.prototype.forEach.call(geschwister, function (g) {
                    g.classList.remove('fm-tab-active');
                });
                tab.classList.add('fm-tab-active');

                var panels = document.querySelectorAll('[data-tabpanel]');
                Array.prototype.forEach.call(panels, function (p) {
                    var passend = p.getAttribute('data-tabpanel') === ziel;
                    p.classList.toggle('fm-tabpanel-active', passend);
                });
                meldungenObenLeeren();

                aktualisiereBreadcrumbReiter(ziel, tab.textContent);
                aktualisiereReiterInUrl(ziel);
                planeAutoReload();

                // Ein Diagramm (z.B. ECharts), das in einem zuvor
                // unsichtbaren Reiter (display:none) initialisiert wurde,
                // haelt eine Groesse von 0x0 - erst ein "richtiges"
                // resize-Ereignis, NACHDEM der Reiter sichtbar ist, laesst
                // es sich neu einpassen. Generisch statt spezifisch fuer
                // ein Diagramm: jede Seite, die auf resize reagiert,
                // profitiert davon, wenn ihr Reiter gerade erst sichtbar
                // wurde.
                window.dispatchEvent(new Event('resize'));
            });
        });
    }

    /**
     * Traegt den aktiven Reiter in die Adresszeile ein (Nutzerwunsch): ein
     * Neuladen oder ein gesetztes Lesezeichen soll auf demselben Reiter
     * landen statt immer auf der Uebersicht. replaceState() statt
     * pushState() - ein Reiterwechsel ist kein eigener Verlaufsschritt, der
     * "Zurueck" braeuchte. ?tab=... statt eines #-Ankers: site.php wertet
     * genau diesen Parameter serverseitig schon aus (Breadcrumb, aktiver
     * Reiter beim ersten Laden) - ein zweites System (Anker) wuerde
     * dieselbe Information doppelt und unabhaengig vorhalten.
     */
    function aktualisiereReiterInUrl(ziel) {
        if (!window.history || !window.history.replaceState) {
            return;
        }
        var url = new URL(window.location.href);
        if (ziel === 'live') {
            url.searchParams.delete('tab');
        } else {
            url.searchParams.set('tab', ziel);
        }
        window.history.replaceState(null, '', url.toString());
    }

    /**
     * Automatisches Neuladen fuer Ansichten mit wechselnden Daten
     * (Nutzerwunsch, alle 15s). KEIN voller Seitenreload - das liess die
     * gesamte Seite (Kopf, Navigation, Karte) sichtbar "zucken", als wuerde
     * sie von Grund auf neu aufgebaut (Partner-Rueckmeldung). Stattdessen
     * holt aktualisiereInhalt() dieselbe URL per fetch() und ersetzt nur
     * <main> - Kopfbereich und Navigation bleiben unangetastet im DOM
     * stehen. Der aktive Reiter bleibt erhalten, weil er in der URL steht
     * (siehe aktualisiereReiterInUrl()) und der Server ihn beim erneuten
     * Aufruf derselben URL wieder aktiv rendert.
     *
     * NICHT auf Seiten/Reitern mit Formularen (Auftraege, Einstellungen,
     * Login, ...) - ein Ersetzen wuerde dort Zwischenzustand zerstoeren.
     * Server::head() setzt data-auto-reload deshalb nur, wo das nicht der
     * Fall ist: bei Seiten ohne eigene Reiter direkt am body, bei site.php
     * einzeln je [data-tabpanel].
     */
    var AUTO_RELOAD_MS = 15000;
    var reloadTimer = null;
    // Im Hintergrund-Tab kein Neuladen (Serveroptimierung M13): ein
    // vergessener Tab erzeugte sonst ohne Ende Last. Der faellige Tick wird
    // vorgemerkt und beim Zurueckkehren sofort nachgeholt - sichtbar aendert
    // sich nichts.
    var reloadVerpasst = false;
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && reloadVerpasst) {
            reloadVerpasst = false;
            aktualisiereInhalt();
        }
    });

    function planeAutoReload() {
        if (reloadTimer) {
            clearTimeout(reloadTimer);
            reloadTimer = null;
        }
        var tabpanels = document.querySelectorAll('[data-tabpanel]');
        var massgeblich = tabpanels.length
            ? document.querySelector('.fm-tabpanel-active')
            : document.body;
        if (massgeblich && massgeblich.hasAttribute('data-auto-reload')) {
            reloadTimer = setTimeout(aktualisiereInhalt, AUTO_RELOAD_MS);
        }
    }

    /**
     * Holt die aktuelle Seite erneut und ersetzt nur <main> - siehe
     * planeAutoReload() fuer die Begruendung. Alle Init-Funktionen, die an
     * Elemente INNERHALB von <main> binden, muessen danach erneut laufen:
     * die alten Elemente sind mit dem ausgetauschten <main> aus dem DOM
     * verschwunden, ihre Listener damit wirkungslos - ein erneuter Aufruf
     * auf den NEUEN Elementen ist deshalb gefahrlos (keine doppelten
     * Listener). initTheme() (Kopfbereich) bleibt bewusst
     * aussen vor - initInhalt() ist genau die Teilmenge, die main-gebunden
     * und wiederholt aufrufbar ist.
     *
     * Ein Redirect (z.B. abgelaufene Sitzung, Server schickt zu login.php)
     * oder eine Fehlerantwort fuehrt zu einem echten Sprung dorthin statt
     * endlos im Hintergrund zu scheitern. Ein Netzwerkfehler dagegen ist
     * kein Grund, eine funktionierende Seite wegzuwerfen - der naechste
     * Tick probiert es einfach erneut.
     */
    function aktualisiereInhalt() {
        // Ist das Meldungs-Detail-Popup gerade offen (Nutzerwunsch), wuerde
        // das Ersetzen von <main> es unter dem Nutzer wegreissen, waehrend
        // er es gerade liest. Stattdessen diesen Tick auslassen und es beim
        // naechsten erneut versuchen - die Aktionsknoepfe im Popup schliessen
        // es selbst vor dem Absenden (initMeldungModal()), sodass ein
        // eigenes Quittieren/Loeschen nicht endlos aufgeschoben wird.
        //
        // Dasselbe gilt fuer JEDES offene Popup (Fund 2026-09-30: das Popup
        // "Fernwartung" schloss sich nach spaetestens 15 s von selbst, weil
        // sein Markup in <main> liegt und durch frisches, verborgenes ersetzt
        // wurde). Deshalb nicht mehr nur das Meldungs-Detail pruefen.
        var modal = document.querySelector('.fm-modal-overlay:not([hidden])');
        if (modal) {
            planeAutoReload();
            return;
        }
        if (document.hidden) {
            reloadVerpasst = true;
            return;
        }
        fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) {
                if (!r.ok || r.redirected) {
                    window.location.reload();
                    return null;
                }
                return r.text();
            })
            .then(function (html) {
                if (html !== null && ersetzeMainAusHtml(html)) {
                    speichernNachLaden();
                }
                planeAutoReload();
            })
            .catch(function () {
                planeAutoReload();
            });
    }

    /**
     * Baut aus einer vollstaendigen HTML-Antwort das neue <main> und setzt
     * es an die Stelle des jetzigen (Karte und Filterzustand bleiben dabei
     * erhalten, siehe uebernehmeStatischeBloecke()/sichereFilterZustand()) -
     * der gemeinsame Kern von aktualisiereInhalt() (periodisches Neuladen)
     * und sendeFormularPerFetch() (jedes Formular auf site.php): beide
     * wollen denselben sanften Austausch, keinen echten Seitenwechsel.
     *
     * @return bool true bei Erfolg, false wenn kein <main> gefunden wurde
     *   (der Aufrufer entscheidet dann selbst ueber einen Ausweg).
     */
    function ersetzeMainAusHtml(html) {
        var fremdesMain = new DOMParser().parseFromString(html, 'text/html')
            .querySelector('main.fm-main');
        var altesMain = document.querySelector('main.fm-main');
        if (!fremdesMain || !altesMain) {
            return false;
        }
        // importNode() VOR jeder Verschiebung, damit die Karte (siehe
        // uebernehmeStatischeBloecke()) niemals durch das fremde
        // DOMParser-Dokument wandert - nur zwischen zwei Stellen IM SELBEN
        // Dokument, sonst innerhalb dieser Verschiebung.
        var neuesMain = document.importNode(fremdesMain, true);
        uebernehmeStatischeBloecke(altesMain, neuesMain);
        var filterZustand = sichereFilterZustand();
        var devicebaumZustand = sichereDevicebaumZustand();
        altesMain.replaceWith(neuesMain);
        initInhalt();
        stelleFilterZustandWiederHer(filterZustand);
        stelleDevicebaumZustandWiederHer(devicebaumZustand);
        return true;
    }

    /**
     * Popups ohne Seitenneuaufbau (Nutzerwunsch 2026-09-30: jedes Schliessen
     * und jeder Wechsel in ein Folge-Popup baute die ganze Seite neu auf,
     * sichtbar als "Zucken"). Ein POST-Formular in einem Popup geht per
     * fetch() ab (initPopupFormulare()), die Antwort - dieselbe Seite, die
     * sonst der Browser geladen haette - tauscht hier nur ein:
     *
     * - mitMain: <main> wie beim automatischen Neuladen, danach laufen die
     *   Inline-Skripte darin neu (Passwortpruefung u.a., binden per id) und
     *   externe mit data-fm-neu-binden (Tresor, Updates, Projektdatei:
     *   binden sich beim Laden fest an ihre Elemente). Alle anderen
     *   externen (echarts, fm-charts) bleiben geladen - ein zweiter Lauf
     *   verdoppelte ihre Fenster-Listener; initInhalt() bedient sie.
     * - immer: Popups AUSSERHALB von <main> ("Mein Konto" im Kopf), deren
     *   Stand der Server gerendert hat (naechster Zwei-Faktor-Schritt,
     *   Meldung).
     *
     * false = nicht einsetzbar (andere Sprache, kein <main>): der Aufrufer
     * laedt dann wie frueher.
     */
    function skripteAusfuehren(wurzel) {
        Array.prototype.forEach.call(wurzel.querySelectorAll('script'), function (alt) {
            if (!window.FMPopup || !window.FMPopup.ausfuehrbar(alt.getAttribute('type'))) {
                return;
            }
            if (alt.hasAttribute('src') && !alt.hasAttribute('data-fm-neu-binden')) {
                return;
            }
            var neu = document.createElement('script');
            Array.prototype.forEach.call(alt.attributes, function (a) {
                neu.setAttribute(a.name, a.value);
            });
            // Eingefuegte externe Skripte laufen sonst in Ladereihenfolge,
            // nicht in Dokumentreihenfolge (vault-krypto.js vor
            // vault-einrichten.js).
            neu.async = false;
            neu.textContent = alt.textContent;
            alt.parentNode.replaceChild(neu, alt);
        });
    }

    function tauscheAussenPopups(dok) {
        Array.prototype.forEach.call(dok.querySelectorAll('.fm-modal-overlay[id]'), function (neu) {
            if (neu.closest('main.fm-main')) {
                return;
            }
            var alt = document.getElementById(neu.id);
            if (!alt || alt.closest('main.fm-main')) {
                return;
            }
            var importiert = document.importNode(neu, true);
            alt.parentNode.replaceChild(importiert, alt);
            skripteAusfuehren(importiert);
        });
    }

    function seiteAusHtml(html, mitMain) {
        var dok = new DOMParser().parseFromString(html, 'text/html');
        if ((dok.documentElement.getAttribute('lang') || '') !== (document.documentElement.getAttribute('lang') || '')) {
            return false;
        }
        if (mitMain) {
            if (!ersetzeMainAusHtml(html)) {
                return false;
            }
            skripteAusfuehren(document.querySelector('main.fm-main'));
        }
        tauscheAussenPopups(dok);
        initEigenesKontoModal();
        initCopyButtons();
        initModalOeffner();
        initLocalTime();
        // Offen eingesetzte Popups: Pflichtfelder und Sperren auswerten wie
        // beim Laden der Seite (popup.js wertet sonst nur beim Oeffnen aus).
        if (window.FMPopup) {
            Array.prototype.forEach.call(document.querySelectorAll('.fm-modal-overlay:not([hidden]) .fm-modal-karte'), function (k) {
                window.FMPopup.schnappschuss(k);
                window.FMPopup.auswerten(k);
            });
        }
        speichernNachLaden();
        return true;
    }

    // Rueckmeldung am Speichern-Button (speichern.js) nach jedem Neuaufbau.
    function speichernNachLaden() {
        if (window.FMSpeichern) {
            window.FMSpeichern.nachLaden();
        }
    }

    /**
     * Holt die aktuelle Seite neu und setzt sie ohne Neuaufbau ein - fuer
     * Skripte, die nach einer erfolgreichen Aktion bisher neu luden
     * (Tresor einrichten/entfernen, Projektdatei hochgeladen).
     */
    function seiteAktualisieren() {
        return fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) {
                return (r.ok && !r.redirected) ? r.text() : null;
            })
            .then(function (html) {
                if (html === null || !seiteAusHtml(html, true)) {
                    window.location.reload();
                }
            })
            .catch(function () {
                window.location.reload();
            });
    }

    function sendePopupFormular(form, knopf) {
        if (form.dataset.fmSendet) {
            return;
        }
        form.dataset.fmSendet = '1';
        var daten;
        try {
            daten = new FormData(form, knopf || undefined);
        } catch (e) {
            // Aeltere Browser kennen den zweiten Parameter nicht.
            daten = new FormData(form);
            if (knopf && knopf.name) {
                daten.append(knopf.name, knopf.value);
            }
        }
        // "Mein Konto" liegt ausserhalb von <main>: dort nur das Popup
        // tauschen, <main> einer beliebigen Seite (Dashboard, Schema) bliebe
        // sonst ohne die Initialisierung ihrer eigenen Skripte.
        var mitMain = !!form.closest('main.fm-main');
        fetch(form.action, { method: 'POST', body: daten, credentials: 'same-origin' })
            .then(function (r) {
                if (!r.ok) {
                    throw new Error('http ' + r.status);
                }
                if (!window.FMPopup.gleicheSeite(r.url, window.location.href)) {
                    // Andere Seite (Login nach abgelaufener Sitzung):
                    // dorthin wechseln statt fremden Inhalt einzusetzen.
                    window.location.href = r.url;
                    return null;
                }
                return r.text();
            })
            .then(function (html) {
                delete form.dataset.fmSendet;
                if (html !== null && !seiteAusHtml(html, mitMain)) {
                    window.location.reload();
                }
            })
            .catch(function () {
                // Netzwerkfehler: der gewoehnliche Weg bleibt als Ausweg.
                delete form.dataset.fmSendet;
                form.setAttribute('data-voll-laden', '');
                if (form.requestSubmit) {
                    form.requestSubmit(knopf || undefined);
                } else {
                    HTMLFormElement.prototype.submit.call(form);
                }
            });
    }

    // Einmal, am Dokument: erfasst auch Formulare, die spaeter durch einen
    // Tausch hinzukommen. Formulare mit eigenem Submit-Handler (action.php
    // ueber initAktionsFormulare(), Skript-Popups) haben preventDefault()
    // schon gerufen und bleiben unberuehrt.
    function initPopupFormulare() {
        document.addEventListener('submit', function (ev) {
            var form = ev.target;
            if (ev.defaultPrevented || !window.FMPopup || !form || form.tagName !== 'FORM') {
                return;
            }
            var f = {
                methode: form.getAttribute('method'),
                aktion: form.action,
                imPopup: !!form.closest('.fm-modal-overlay'),
                vollLaden: form.hasAttribute('data-voll-laden')
            };
            if (!window.FMPopup.perFetch(f, window.location.href)) {
                return;
            }
            ev.preventDefault();
            // initFormularScrollErhalt() hat sich die Position fuer den
            // naechsten Seitenaufbau gemerkt - den gibt es hier nicht; sonst
            // spraenge ein spaeterer, fremder Aufbau dorthin.
            try {
                sessionStorage.removeItem('fm-scroll-restore');
            } catch (e) {
                // ohne Storage nichts zu tun
            }
            sendePopupFormular(form, ev.submitter || null);
        });
    }

    /**
     * Haelt eine gesetzte Filterauswahl/Suche (initFilter()) ueber das
     * automatische Neuladen hinweg am Leben - ohne das wuerden Schwere-/
     * Quelle-/Geraete-/Raum-Filter und Suchtext alle 15s stillschweigend
     * zurueckgesetzt, weil das frische <main> die Filterleiste unbefuellt
     * mitbringt. dispatchEvent() stoesst die (von initInhalt() gerade neu
     * gebundene) Filterlogik an, statt sie hier zu duplizieren.
     */
    function sichereFilterZustand() {
        var zustand = {};
        Array.prototype.forEach.call(document.querySelectorAll('[data-filter]'), function (feld) {
            zustand[feld.getAttribute('data-filter')] = feld.value;
        });
        return zustand;
    }

    function stelleFilterZustandWiederHer(zustand) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-filter]'), function (feld) {
            var name = feld.getAttribute('data-filter');
            if (!Object.prototype.hasOwnProperty.call(zustand, name) || zustand[name] === feld.value) {
                return;
            }
            feld.value = zustand[name];
            feld.dispatchEvent(new Event(feld.tagName === 'SELECT' ? 'change' : 'input'));
        });
    }

    /**
     * Haelt den Aufklapp-Zustand der Geraetestatus-Tabelle (miniserver.php,
     * initDeviceTree()) ueber das automatische Neuladen hinweg am Leben -
     * ohne das faellt jeder aufgeklappte Ast beim naechsten 15s-Tick wieder
     * auf die Server-Vorgabe (Tiefe 0-2 offen) zurueck, obwohl sich an den
     * Geraeten selbst nichts geaendert hat (Nutzerwunsch 2026-09-10:
     * "bei jeden refresh ... verliert die tabelle ihren collapse status").
     *
     * Bewusst NICHT ueber [data-static-block] (wie die Karte) geloest: die
     * Tabelle traegt echte Live-Werte (Online/Offline, "Stand: vor X Min"),
     * die weiterhin alle 15s aktualisiert werden sollen - nur die Interaktion
     * (welcher Ast offen ist) ist reines Client-Wissen und muss ueberleben.
     *
     * Gemerkt wird per POSITION (der wievielte Aufklapp-Knopf), nicht per
     * Geraetename: die Reihenfolge ist serverseitig deterministisch, solange
     * sich der Geraetebaum selbst nicht aendert - und genau dann, wenn er
     * sich doch aendert, ist ein Zurueckfallen auf die Vorgabe ohnehin
     * richtig (die alte Position zeigt dann auf ein anderes Geraet).
     */
    function sichereDevicebaumZustand() {
        var knoepfe = document.querySelectorAll('#fm-devicebaum .fm-devicebaum-toggle');
        return Array.prototype.map.call(knoepfe, function (btn) {
            return btn.getAttribute('aria-expanded') === 'true';
        });
    }

    /**
     * Klickt jeden vorher aufgeklappten Knopf erneut an - dieselbe Logik wie
     * ein echter Nutzerklick (initDeviceTree()), keine eigene Kopie der
     * Auf-/Zuklapp-Regeln. Die Reihenfolge ist unerheblich: jeder Klick
     * wirkt nur auf die EIGENEN direkten Kinder, unabhaengig davon, ob die
     * eigene Zeile gerade selbst sichtbar ist.
     */
    function stelleDevicebaumZustandWiederHer(zustand) {
        if (!zustand || !zustand.length) {
            return;
        }
        var knoepfe = document.querySelectorAll('#fm-devicebaum .fm-devicebaum-toggle');
        // Symmetrisch: Tiefe 0/1 ("Hauptgeraete") sind von Haus aus schon
        // aufgeklappt (miniserver.php) - hat der Nutzer einen davon bewusst
        // ZUGEKLAPPT, muss der Reload das ebenso wiederherstellen wie ein
        // AUFgeklapptes tieferes Geraet, nicht nur eine Richtung.
        for (var i = 0; i < zustand.length && i < knoepfe.length; i++) {
            var istOffen = knoepfe[i].getAttribute('aria-expanded') === 'true';
            if (zustand[i] !== istOffen) {
                knoepfe[i].click();
            }
        }
    }

    /**
     * Elemente mit [data-static-block] bleiben beim automatischen Neuladen
     * VOLLSTAENDIG unangetastet - bisher nur die Karte (Nutzerwunsch: ihre
     * Positionen aendern sich praktisch nie, ein Neuaufbau wuerde Zoom/
     * Ausschnitt zuruecksetzen und die Kacheln sichtbar neu laden lassen,
     * selbst wieder ein "Zucken"). Der alte Block wird an die Stelle im
     * neuen Main verschoben, an der dort der frische, gleich benannte Block
     * der Serverantwort steht - dieser wird verworfen.
     *
     * WICHTIG: neuesMain muss zu diesem Zeitpunkt bereits per
     * document.importNode() in DIESES Dokument uebernommen sein. Ohne das
     * wandert der alte Block (mitsamt seiner Leaflet-Kacheln) kurzzeitig
     * durch das FREMDE Dokument des DOMParser - Chrome zeichnet dessen
     * Bilder dabei sichtbar neu, obwohl der DOM-Knoten derselbe bleibt und
     * die Leaflet-Instanz nie zerstoert wird. Erst der Umzug ganz ohne
     * Dokumentwechsel ist wirklich unsichtbar.
     */
    function uebernehmeStatischeBloecke(altesMain, neuesMain) {
        var alte = altesMain.querySelectorAll('[data-static-block]');
        Array.prototype.forEach.call(alte, function (block) {
            var schluessel = block.getAttribute('data-static-block');
            var stelle = neuesMain.querySelector('[data-static-block="' + schluessel + '"]');
            if (stelle) {
                stelle.replaceWith(block);
            }
        });
    }

    /**
     * Buendelt die Init-Funktionen, die an Inhalte INNERHALB von <main>
     * binden - siehe aktualisiereInhalt() fuer den Grund, warum das eine
     * eigene, wiederholt aufrufbare Gruppe ist statt einfach aller
     * init*-Aufrufe aus DOMContentLoaded. window.FMKarte.init() gehoert
     * bewusst NICHT dazu - siehe uebernehmeKarte(), die Karte wird nie neu
     * aufgebaut, nur einmalig beim ersten Laden (DOMContentLoaded unten).
     */
    function initInhalt() {
        initTabs();
        initCopyButtons();
        initSortableTables();
        initFilter();
        initAktionsFormulare();
        initMeldungSammelaktionen();
        initLocalTime();
        initDismissableBanners();
        initClickableRows();
        initNutzerAktiviertModal();
        initMeldungModal();
        initAuftragModal();
        initNutzerModal();
        initStandortModal();
        initMiniserverModal();
        initGatewayModal();
        initModalOeffner();
        initCharts();
        initDeviceTree();
        initDokumentationAkkordeon();
        if (window.FMSystemwerte && typeof window.FMSystemwerte.init === 'function') {
            window.FMSystemwerte.init();
        }
        if (window.FMTabellen === undefined) {
            // Sortierung und Zeilenklick sind hier verdrahtet, werden aber
            // auch von Skripten gebraucht, die ihre Zeilen ERST im Browser
            // erzeugen (dashboard-liste.js). Beide Funktionen sind seit der
            // Bindungssperre oben mehrfach aufrufbar; nachbauen muesste sie
            // sonst jeder selbst, mit eigener Sortierlogik daneben.
            window.FMTabellen = { sortierbar: initSortableTables, zeilenKlick: initClickableRows };
        }
        if (window.FMChartsView && typeof window.FMChartsView.init === 'function') {
            window.FMChartsView.init();
        }
        if (window.FMDashboards && typeof window.FMDashboards.init === 'function') {
            window.FMDashboards.init();
        }
        if (window.FMSchemaListe && typeof window.FMSchemaListe.init === 'function') {
            window.FMSchemaListe.init();
        }
        if (window.FMAlarme && typeof window.FMAlarme.init === 'function') {
            window.FMAlarme.init();
        }
        if (window.FMVaultUi && typeof window.FMVaultUi.init === 'function') {
            window.FMVaultUi.init();
        }
    }

    /**
     * Gauge-Diagramme (miniserver.php, Reiter "Uebersicht", fm-charts.js) -
     * anders als die Karte (window.FMKarte.init(), einmalig) MUSS das bei
     * JEDEM initInhalt()-Lauf erneut passieren: die Werte sind live, ein
     * Auto-Reload liefert frische Zahlen im ausgetauschten <main>, aber
     * darin enthaltene <script>-Tags fuehren sich selbst nicht erneut aus
     * (weder inline noch mit src) - ohne diesen aktiven Re-Read blieben die
     * Diagramme nach dem ersten Neuladen auf dem allerersten Wert stehen.
     * Ohne den Datenblock (jede andere Seite) tut die Funktion nichts.
     */
    function initCharts() {
        if (typeof window.FMCharts === 'undefined') {
            return;
        }

        var el = document.getElementById('fm-uebersicht-gauges');
        if (el) {
            var daten = null;
            try {
                daten = JSON.parse(el.textContent);
            } catch (e) { /* siehe unten - leer bleibt leer */ }
            if (Array.isArray(daten)) {
                daten.forEach(function (g) {
                    if (g.typ === 'prozent') {
                        window.FMCharts.prozentGauge(g.dom, g.wert, g.warn, g.fehler, g.einheit, false, g.zone);
                    } else if (g.typ === 'temperatur') {
                        window.FMCharts.temperaturGauge(g.dom, g.wert, g.min, g.max, g.warn, g.fehler);
                    } else if (g.typ === 'ring') {
                        window.FMCharts.temperaturGauge(g.dom, g.wert, g.min, g.max, g.warn, g.fehler, g.einheit);
                    } else if (g.typ === 'buspolar') {
                        window.FMCharts.busPolar(g.dom, g.werte, g.kategorien, g.warn, g.fehler);
                    } else if (g.typ === 'load') {
                        window.FMCharts.load(g.dom, g.werte);
                    }
                });
            }
        }

        // Verlaufs-Kacheln (miniserver.php, unter dem Live-Grid) - eigener
        // Block, weil die Datenform eine andere ist als bei den Gauges oben
        // (Zeitreihen statt ein einzelner Momentanwert) - dieselbe
        // "muss bei jedem Auto-Reload neu gelesen werden"-Begruendung.
        var elVerlauf = document.getElementById('fm-uebersicht-verlauf');
        if (elVerlauf) {
            var verlauf = null;
            try {
                verlauf = JSON.parse(elVerlauf.textContent);
            } catch (e) { /* leer bleibt leer */ }
            if (Array.isArray(verlauf)) {
                verlauf.forEach(function (k) {
                    window.FMCharts.verlaufMini(k.dom, k.serien);
                });
            }
        }
    }

    /**
     * Haelt die Breadcrumb-Zeile mit dem gerade angeklickten Reiter
     * synchron. Noetig, weil initTabs() rein clientseitig umschaltet (kein
     * Neuladen) - das serverseitig gerenderte Markup kennt beim ersten
     * Laden nur den Reiter aus der URL (?tab=...) und wuerde sonst nach
     * einem Klick auf z.B. "Meldungen" weiter "Uebersicht" anzeigen. Ohne
     * Wirkung auf Seiten ohne Breadcrumb (z.B. settings.php, das eigene
     * Reiter hat, aber ueber das Hauptmenue erreichbar ist).
     */
    function aktualisiereBreadcrumbReiter(ziel, label) {
        var breadcrumb = document.querySelector('.fm-breadcrumb');
        if (!breadcrumb) {
            return;
        }
        // Der Standortname davor ist IMMER ein Link (site.php) - ein
        // ".fm-breadcrumb-current" kann in dieser Zeile deshalb nur der
        // Reiter-Teil sein, egal ob er beim Laden schon vom Server gesetzt
        // wurde (?tab=meldungen in der URL) oder erst durch einen frueheren
        // Klick hier entstanden ist. Kein eigenes Merkzeichen noetig.
        var vorhanden = breadcrumb.querySelector('.fm-breadcrumb-current');
        // "live" (site.php) bzw. "uebersicht" (miniserver.php) bekommen
        // keinen zusaetzlichen Teil - dieselbe Begruendung auf beiden
        // Seiten (waere redundant, der Teil davor IST schon die
        // Uebersicht). Zwei Tab-Schluessel fuer dieselbe Rolle, weil beide
        // Seiten ihre Reiter unabhaengig voneinander benennen.
        if (ziel === 'live' || ziel === 'uebersicht') {
            if (vorhanden) {
                var sep = vorhanden.previousElementSibling;
                if (sep && sep.classList.contains('fm-breadcrumb-sep')) {
                    sep.parentNode.removeChild(sep);
                }
                vorhanden.parentNode.removeChild(vorhanden);
            }
            return;
        }
        if (vorhanden) {
            vorhanden.textContent = label;
            return;
        }
        var neuerSep = document.createElement('span');
        neuerSep.className = 'fm-breadcrumb-sep';
        neuerSep.setAttribute('aria-hidden', 'true');
        neuerSep.innerHTML = '&rsaquo;';
        var neuerTeil = document.createElement('span');
        neuerTeil.className = 'fm-breadcrumb-current';
        neuerTeil.textContent = label;
        breadcrumb.appendChild(neuerSep);
        breadcrumb.appendChild(neuerTeil);
    }

    /**
     * Kopieren-Knoepfe: ein Element mit [data-copy-target="<id>"] kopiert den
     * Text des Elements mit dieser ID in die Zwischenablage. Rueckmeldung nur
     * ueber Farbe (Klasse fm-btn-icon-ok, 500ms) - ein Icon-Wechsel auf einen
     * Haken und zurueck wirkte in einer frueheren Fassung
     * wie ein Flackern statt einer Bestaetigung.
     */
    function initCopyButtons() {
        var knoepfe = document.querySelectorAll('[data-copy-target]');
        if (!knoepfe.length) {
            return;
        }
        Array.prototype.forEach.call(knoepfe, function (knopf) {
            // Einmal je Knopf: initInhalt() laeuft nach jedem Tausch von
            // <main> erneut (auch ueber Popup-Formulare, seiteAusHtml()).
            if (knopf.dataset.fmKopierenVerdrahtet) {
                return;
            }
            knopf.dataset.fmKopierenVerdrahtet = '1';

            function zeigeErfolg() {
                knopf.classList.add('fm-btn-icon-ok');
                setTimeout(function () {
                    knopf.classList.remove('fm-btn-icon-ok');
                }, 500);
            }

            function fallback(text) {
                var feld = document.createElement('textarea');
                feld.value = text;
                feld.style.position = 'fixed';
                feld.style.opacity = '0';
                document.body.appendChild(feld);
                feld.focus();
                feld.select();
                try {
                    document.execCommand('copy');
                    zeigeErfolg();
                } catch (e) {
                    // Kein Feedback statt einer Fehlermeldung - kopieren ist
                    // eine Bequemlichkeit, kein sicherheitsrelevanter Schritt.
                }
                document.body.removeChild(feld);
            }

            knopf.addEventListener('click', function () {
                // Ein Eingabefeld traegt seinen Inhalt in .value, NICHT in
                // .textContent - letzteres ist bei <input> immer leer, der
                // Knopf kopierte also nichts (gefunden am Link-Feld des
                // Freigabe-Popups, dem ersten <input> als Kopierziel; alle
                // frueheren Ziele waren <pre>/<code>). Die Abfrage auf den
                // Typ statt auf den Tag-Namen deckt kuenftige Feldarten mit
                // ab, und <pre>/<code> haben gar keine value-Eigenschaft.
                // Das Ziel erst beim Klick suchen: nach einem Tausch kann es
                // ein neues Element mit derselben id sein.
                var ziel = document.getElementById(knopf.getAttribute('data-copy-target'));
                if (!ziel) {
                    return;
                }
                var text = (typeof ziel.value === 'string') ? ziel.value : ziel.textContent;
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(zeigeErfolg, function () {
                        fallback(text);
                    });
                } else {
                    fallback(text);
                }
            });
        });
    }

    /**
     * Klick auf den Aufklapp-Pfeil einer Gerätebaum-Zeile (miniserver.php,
     * Uebersicht-Reiter): schaltet alle DIREKTEN Kinder sichtbar/unsichtbar
     * (naechste Zeilen mit data-tiefe = eigene Tiefe + 1, bis eine Zeile mit
     * data-tiefe <= eigener Tiefe kommt). Ein zugeklapptes Kind reisst seine
     * eigenen Enkel mit (eigener Pfeil wird wieder auf "zu" gesetzt) - sonst
     * blieben Enkel sichtbar, obwohl ihr direkter Elternknoten gerade
     * verschwunden ist.
     *
     * Event-Delegation auf die Tabelle, nicht auf jeden Button einzeln - die
     * Tabelle wird bei jedem initInhalt()-Lauf komplett neu aus dem HTML
     * uebernommen (siehe dessen Kopfkommentar), doppeltes Binden ist damit
     * ausgeschlossen.
     */
    function initDeviceTree() {
        var tabelle = document.getElementById('fm-devicebaum');
        if (!tabelle) {
            return;
        }
        tabelle.addEventListener('click', function (ev) {
            // Die GANZE Zeile ist klickbar, nicht nur der kleine Pfeil
            // (Nutzerwunsch: der Baum soll deutlich erkennbar aufklappbar
            // sein) - data-hat-kinder steht nur auf Zeilen mit Kindern.
            // Ein Klick auf den Pfeil selbst trifft ueber .closest() dieselbe
            // Zeile, es gibt also nur EINEN Umschaltpfad, keine doppelte
            // Handhabung.
            var zeile = ev.target.closest('tr[data-hat-kinder]');
            if (!zeile || !tabelle.contains(zeile)) {
                return;
            }
            var btn = zeile.querySelector('.fm-devicebaum-toggle');
            if (!btn) {
                return;
            }
            var tiefe = parseInt(zeile.getAttribute('data-tiefe'), 10);
            var aufklappen = btn.getAttribute('aria-expanded') !== 'true';
            btn.setAttribute('aria-expanded', aufklappen ? 'true' : 'false');

            // Aufklappen zeigt NUR die direkten Kinder (tiefe+1) - tiefer
            // Verschachteltes bleibt, wie es war (typischerweise eingeklappt,
            // siehe unten). Zuklappen dagegen muss ALLES darunter verstecken,
            // nicht nur die direkten Kinder: "Hauptgeraete" (Tiefe 0-2) sind
            // mehrere Ebenen gleichzeitig von Haus aus offen (miniserver.php,
            // aufgeklappt = tiefe<=2) - ein Klick auf Tiefe 0 traf sonst nur
            // Tiefe 1 und liess bereits sichtbare Tiefe-2-Zeilen (z.B.
            // Extension-Module unter "Link") verwaist sichtbar stehen, obwohl
            // ihr eigener Elternknoten gerade verschwand (Nutzerkorrektur
            // 2026-09-10, live beobachtet).
            var node = zeile.nextElementSibling;
            while (node) {
                var nodeTiefe = parseInt(node.getAttribute('data-tiefe'), 10);
                if (isNaN(nodeTiefe) || nodeTiefe <= tiefe) {
                    break;
                }
                if (aufklappen) {
                    if (nodeTiefe === tiefe + 1) {
                        node.hidden = false;
                    }
                } else {
                    node.hidden = true;
                    var kindBtn = node.querySelector('.fm-devicebaum-toggle');
                    if (kindBtn) {
                        kindBtn.setAttribute('aria-expanded', 'false');
                    }
                }
                node = node.nextElementSibling;
            }
        });
    }

    /**
     * Dokumentations-Reiter (miniserver.php) als ein-/aufklappbares
     * Akkordeon - Nutzerwunsch 2026-09-15: "die html ansicht soll
     * sektionsweise an den ueberschriften ein- und aufklappbar sein ...
     * ganz oben zwei button alles aufklappen, alles einklappen ... oben
     * rechts ... in jeder sektion am ende einen link um an den
     * seitenanfang zu springen." Arbeitet rein clientseitig auf der von
     * FM\Ui\Dokumentation::alsHtml() gelieferten FLACHEN Knotenfolge
     * (h2-h5 und ihr jeweiliger Inhalt als Geschwister, alle in .dk-doc) -
     * keine Aenderung an der PHP-Seite selbst noetig, die denselben
     * flachen Code weiterhin fuer den Markdown-/HTML-Download erzeugt.
     *
     * data-dk-akkordeon-fertig verhindert doppeltes Verarbeiten, falls
     * initInhalt() aus anderem Grund (z.B. Auto-Reload eines anderen
     * Reiters) erneut laeuft, ohne dass dieser Container ausgetauscht
     * wurde - anders als bei initDeviceTree() steht hier nicht von
     * vornherein fest, dass das HTML bei jedem Lauf frisch ist.
     */
    function initDokumentationAkkordeon() {
        var container = document.querySelector('[data-dk-akkordeon]');
        if (!container || container.hasAttribute('data-dk-akkordeon-fertig')) {
            return;
        }
        container.setAttribute('data-dk-akkordeon-fertig', '1');

        var inhalt = container.querySelector('.dk-doc');
        if (!inhalt) {
            return;
        }
        var seitenanfangText = container.getAttribute('data-dk-seitenanfang') || 'Seitenanfang';
        var tiefeJeTag = { H2: 2, H3: 3, H4: 4, H5: 5 };

        // Flache Geschwisterfolge (Ueberschrift + ihr Inhalt bis zur
        // naechsten Ueberschrift gleicher oder hoeherer Ebene) in
        // verschachtelte .dk-abschnitt-Container umbauen. Ein kleiner
        // Stapel haelt fest, welcher Container gerade das Ziel ist -
        // Ueberschriften tieferer Ebene (z.B. h4 unter h3) landen als
        // EIGENER, verschachtelter Abschnitt im Rumpf des umschliessenden.
        var kinder = Array.prototype.slice.call(inhalt.childNodes);
        inhalt.textContent = '';
        var stapel = [{ tiefe: 1, el: inhalt }];
        kinder.forEach(function (knoten) {
            var tiefe = (knoten.nodeType === 1) ? tiefeJeTag[knoten.tagName] : undefined;
            if (!tiefe) {
                stapel[stapel.length - 1].el.appendChild(knoten);
                return;
            }
            while (stapel.length > 1 && stapel[stapel.length - 1].tiefe >= tiefe) {
                stapel.pop();
            }
            var abschnitt = document.createElement('div');
            abschnitt.className = 'dk-abschnitt';
            var rumpf = document.createElement('div');
            rumpf.className = 'dk-abschnitt-rumpf';
            knoten.classList.add('dk-abschnitt-kopf');
            knoten.setAttribute('tabindex', '0');
            knoten.setAttribute('role', 'button');
            knoten.setAttribute('aria-expanded', 'true');
            abschnitt.appendChild(knoten);
            abschnitt.appendChild(rumpf);
            stapel[stapel.length - 1].el.appendChild(abschnitt);
            stapel.push({ tiefe: tiefe, el: rumpf });
        });

        // "Seitenanfang"-Link ans Ende JEDES Abschnitts MIT Inhalt
        // (Nutzerwunsch: "in jeder sektion am ende"). Ein Abschnitt OHNE
        // jeden Inhalt (Nutzerwunsch 2026-09-15: "sektionen, die keine
        // daten enthalten, sollen nicht aufklappbar sein, z.b. die
        // verwalteten tablets" - z.B. eine Erweiterung ohne Seriennummer/
        // Adresse/Anschluesse/Geraete, bei der zwischen ihrer Ueberschrift
        // und der naechsten schlicht nichts steht) bekommt weder Klick-
        // Optik noch einen Link - es gaebe nichts, wovon man "zurueck"
        // muesste. dk-abschnitt-leer markiert ihn fuer die Knoepfe unten.
        //
        // Reihenfolge RUECKWAERTS (tiefste/letzte Abschnitte zuerst) -
        // Nutzerbeleg 2026-09-15: "teilweise habe ich zum seitenanfang
        // zweimal direkt untereinander stehen". Passiert, wenn eine Sektion
        // MIT einer verschachtelten Untersektion endet: ohne die Pruefung
        // unten stuenden zwei identische Links direkt hintereinander (der
        // Sohn traegt schon seinen eigenen). Vorwaerts (Dokumentreihenfolge)
        // stuende zum Zeitpunkt der Elternsektion noch nicht fest, ob ihr
        // letztes Kind spaeter leer bleibt oder einen Link bekommt -
        // rueckwaerts ist das bei jedem Elternschritt bereits entschieden.
        Array.prototype.slice.call(inhalt.querySelectorAll('.dk-abschnitt')).reverse().forEach(function (abschnitt) {
            var rumpf = abschnitt.querySelector(':scope > .dk-abschnitt-rumpf');
            var kopf = abschnitt.querySelector(':scope > .dk-abschnitt-kopf');
            if (!rumpf || !kopf) {
                return;
            }
            if (rumpf.childNodes.length === 0) {
                abschnitt.classList.add('dk-abschnitt-leer');
                kopf.classList.remove('dk-abschnitt-kopf');
                kopf.removeAttribute('tabindex');
                kopf.removeAttribute('role');
                kopf.removeAttribute('aria-expanded');
                return;
            }
            var letztes = rumpf.lastElementChild;
            if (letztes && letztes.classList.contains('dk-abschnitt') && !letztes.classList.contains('dk-abschnitt-leer')) {
                // Endet bereits mit einem NICHT-leeren Unterabschnitt, der
                // (rueckwaerts schon verarbeitet) seinen eigenen Link
                // traegt - kein zweiter, redundanter Link direkt darunter.
                return;
            }
            var link = document.createElement('a');
            link.href = '#dk-oben';
            link.className = 'dk-seitenanfang';
            link.textContent = '▲ ' + seitenanfangText;
            rumpf.appendChild(link);
        });

        function umschalten(abschnitt, aufklappen) {
            var kopf = abschnitt.querySelector(':scope > .dk-abschnitt-kopf');
            abschnitt.classList.toggle('dk-eingeklappt', !aufklappen);
            if (kopf) {
                kopf.setAttribute('aria-expanded', aufklappen ? 'true' : 'false');
            }
        }

        // Event-Delegation auf .dk-doc statt auf jede Ueberschrift einzeln -
        // dieselbe Bauweise wie initDeviceTree() oben.
        inhalt.addEventListener('click', function (ev) {
            var kopf = ev.target.closest('.dk-abschnitt-kopf');
            if (!kopf || !inhalt.contains(kopf)) {
                return;
            }
            umschalten(kopf.parentElement, kopf.parentElement.classList.contains('dk-eingeklappt'));
        });
        inhalt.addEventListener('keydown', function (ev) {
            if (ev.key !== 'Enter' && ev.key !== ' ') {
                return;
            }
            var kopf = ev.target.closest('.dk-abschnitt-kopf');
            if (!kopf || !inhalt.contains(kopf)) {
                return;
            }
            ev.preventDefault();
            umschalten(kopf.parentElement, kopf.parentElement.classList.contains('dk-eingeklappt'));
        });

        // :not(.dk-abschnitt-leer) - ein Abschnitt ohne Inhalt hat oben
        // schon seine Klick-Optik verloren, "Alles auf-/einklappen" soll
        // ihn dann konsequenterweise auch nicht anfassen.
        var alleAufKnopf = container.querySelector('[data-dk-alle-auf]');
        var alleZuKnopf = container.querySelector('[data-dk-alle-zu]');
        if (alleAufKnopf) {
            alleAufKnopf.addEventListener('click', function () {
                Array.prototype.forEach.call(inhalt.querySelectorAll('.dk-abschnitt:not(.dk-abschnitt-leer)'), function (a) { umschalten(a, true); });
            });
        }
        if (alleZuKnopf) {
            alleZuKnopf.addEventListener('click', function () {
                Array.prototype.forEach.call(inhalt.querySelectorAll('.dk-abschnitt:not(.dk-abschnitt-leer)'), function (a) { umschalten(a, false); });
            });
        }
    }

    /**
     * Sortierbare Tabellen: Standard fuer jede .fm-table mit <thead>. Eine
     * Kopfzelle wird uebersprungen, wenn sie leer ist, bereits einen eigenen
     * Link traegt (die Flottenuebersicht sortiert serverseitig, mit eigenem
     * Pfeil - index.php:fleet_sort_link()) oder data-nosort gesetzt hat.
     *
     * Sortiert wird nach data-sort am <td> (fuer Werte, deren Anzeige nicht
     * in ihrer natuerlichen Reihenfolge sortierbar ist), sonst nach dem
     * getrimmten Text. Zahlen (inklusive Dezimalpunkt/-komma und Vorzeichen)
     * werden numerisch verglichen, alles andere als Text (de-Gebietsschema).
     */
    function initSortableTables() {
        var tabellen = document.querySelectorAll('table.fm-table');
        Array.prototype.forEach.call(tabellen, function (tabelle) {
            // Genau einmal je Tabelle binden. Beim Auto-Reload ist das
            // ohnehin ein frisches Element, aber der Reiter "Dashboards"
            // ruft diese Funktion nach JEDEM Fuellen seiner Tabelle erneut
            // (die Zeilen entstehen erst im Browser) - ein zweiter Listener
            // am selben Spaltenkopf drehte die Sortierung zweimal um und
            // damit sichtbar gar nicht.
            if (tabelle.getAttribute('data-sortier-gebunden') === '1') {
                return;
            }
            var kopf = tabelle.querySelector('thead');
            var koerper = tabelle.querySelector('tbody');
            if (!kopf || !koerper) {
                return;
            }
            tabelle.setAttribute('data-sortier-gebunden', '1');
            var zellen = kopf.querySelectorAll('tr:last-child th');
            Array.prototype.forEach.call(zellen, function (th, index) {
                if (th.hasAttribute('data-nosort') || th.querySelector('a') || th.textContent.trim() === '') {
                    return;
                }
                th.setAttribute('data-sortable', '');
                th.addEventListener('click', function () {
                    sortiereNachSpalte(tabelle, koerper, zellen, th, index);
                });
            });
        });
    }

    function zellenWert(zeile, index) {
        var zelle = zeile.children[index];
        if (!zelle) {
            return '';
        }
        var attr = zelle.getAttribute('data-sort');
        return (attr !== null ? attr : zelle.textContent).trim();
    }

    function alsZahl(wert) {
        if (wert === '') {
            return NaN;
        }
        var normalisiert = wert.replace(/\./g, '').replace(',', '.');
        return /^-?\d+(\.\d+)?$/.test(normalisiert) ? parseFloat(normalisiert) : NaN;
    }

    function sortiereNachSpalte(tabelle, koerper, alleSpalten, aktiveSpalte, index) {
        var bisher = aktiveSpalte.getAttribute('data-sort-dir');
        var richtung = (bisher === 'asc') ? 'desc' : 'asc';

        Array.prototype.forEach.call(alleSpalten, function (th) {
            th.removeAttribute('data-sort-dir');
        });
        aktiveSpalte.setAttribute('data-sort-dir', richtung);

        var zeilen = Array.prototype.slice.call(koerper.querySelectorAll('tr'));
        var vorzeichen = (richtung === 'asc') ? 1 : -1;

        zeilen.sort(function (a, b) {
            var wa = zellenWert(a, index);
            var wb = zellenWert(b, index);
            var za = alsZahl(wa);
            var zb = alsZahl(wb);
            if (!isNaN(za) && !isNaN(zb)) {
                return (za - zb) * vorzeichen;
            }
            return wa.localeCompare(wb, 'de') * vorzeichen;
        });

        zeilen.forEach(function (zeile) {
            koerper.appendChild(zeile);
        });
    }

    /**
     * Filterleiste oberhalb einer Tabelle (Nutzerwunsch: Schwere/Quelle/
     * Geraet/Raum sowie ein Suchfeld, bisher fuer die Meldungsliste in
     * site.php). Ein Container mit [data-filter-target="<table-id>"] traegt
     * beliebig viele Felder mit [data-filter="<name>"] - jedes ausser dem
     * Suchfeld ist ein <select>, dessen Wert gegen das gleichnamige
     * data-<name>-Attribut jeder Tabellenzeile geprueft wird (site.php
     * setzt data-sev/-quelle/-geraet/-raum je <tr>, siehe dort - der
     * Filterwert ist bewusst der ROHE Wert, nicht die uebersetzte
     * Beschriftung, damit die Sprache keine Rolle spielt). Ein leerer Wert
     * ("Alle") schliesst kein Feld aus. [data-filter="suche"] ist ein
     * Freitextfeld und vergleicht stattdessen gegen den GESAMTEN
     * sichtbaren Text der Zeile.
     *
     * Rein clientseitig (kein Server-Roundtrip), passend zur bestehenden
     * Sortierung (initSortableTables()) - beide arbeiten auf denselben,
     * bereits geladenen Zeilen.
     */
    function initFilter() {
        var container = document.querySelectorAll('[data-filter-target]');
        Array.prototype.forEach.call(container, function (leiste) {
            var tabelle = document.getElementById(leiste.getAttribute('data-filter-target'));
            var koerper = tabelle ? tabelle.querySelector('tbody') : null;
            if (!koerper) {
                return;
            }
            var felder = leiste.querySelectorAll('[data-filter]');

            function anwenden() {
                var aktiv = {};
                var suche = '';
                Array.prototype.forEach.call(felder, function (feld) {
                    var name = feld.getAttribute('data-filter');
                    var wert = feld.value.trim();
                    if (name === 'suche') {
                        suche = wert.toLowerCase();
                    } else if (wert !== '') {
                        aktiv[name] = wert;
                    }
                });

                var sichtbar = 0, gesamt = 0;
                Array.prototype.forEach.call(koerper.querySelectorAll('tr:not([data-filter-leer])'), function (zeile) {
                    gesamt++;
                    var passt = true;
                    for (var name in aktiv) {
                        // Mehrere Werte mit | (Rollen pro Standort): trifft,
                        // wenn einer davon passt.
                        var wert = zeile.getAttribute('data-' + name);
                        if (wert !== aktiv[name] && (wert === null || wert.split('|').indexOf(aktiv[name]) < 0)) {
                            passt = false;
                            break;
                        }
                    }
                    if (passt && suche !== '') {
                        passt = zeile.textContent.toLowerCase().indexOf(suche) !== -1;
                    }
                    zeile.style.display = passt ? '' : 'none';
                    if (passt) { sichtbar++; }
                });
                leerZeileZeigen(gesamt > 0 && sichtbar === 0 && (suche !== '' || Object.keys(aktiv).length > 0));
            }

            // Filter ohne Treffer: eine Zeile "Keine Eintraege fuer diese
            // Auswahl" statt eines nackten Tabellenkopfs (Entwurf 2026-10-18,
            // Punkt 6). Text aus <template id="fm-filter-leer"> (Layout::head()).
            function leerZeileZeigen(an) {
                var zeile = koerper.querySelector('tr[data-filter-leer]');
                var vorlage = document.getElementById('fm-filter-leer');
                if (!an) {
                    if (zeile) { zeile.hidden = true; }
                    return;
                }
                if (!zeile && vorlage) {
                    zeile = document.createElement('tr');
                    zeile.setAttribute('data-filter-leer', '');
                    zeile.className = 'fm-filter-leer';
                    var zelle = document.createElement('td');
                    var kopf = tabelle.querySelector('thead tr');
                    zelle.colSpan = kopf ? kopf.children.length : 1;
                    zelle.appendChild(document.createTextNode(vorlage.getAttribute('data-text') + ' '));
                    // Ein echter Link: nur der bekommt vom Browser den Hand-Cursor
                    // (eigene cursor-Regeln gibt es in dieser Oberflaeche nicht).
                    var knopf = document.createElement('a');
                    knopf.href = '#';
                    knopf.setAttribute('role', 'button');
                    knopf.className = 'fm-link-knopf';
                    knopf.textContent = vorlage.getAttribute('data-reset');
                    knopf.addEventListener('click', function (ev) {
                        ev.preventDefault();
                        Array.prototype.forEach.call(felder, function (feld) { feld.value = ''; });
                        anwenden();
                    });
                    zelle.appendChild(knopf);
                    zeile.appendChild(zelle);
                    koerper.appendChild(zeile);
                }
                if (zeile) { zeile.hidden = false; }
            }

            Array.prototype.forEach.call(felder, function (feld) {
                feld.addEventListener(feld.tagName === 'SELECT' ? 'change' : 'input', anwenden);
            });

            // Zwei Zuruecksetzen-Knoepfe (Nutzerwunsch): "auswahl" leert nur
            // die <select>-Filter, "suche" nur das Suchfeld - getrennt, weil
            // eine laufende Suche nicht verloren gehen soll, nur weil der
            // Partner die Auswahllisten zuruecksetzt, und umgekehrt.
            Array.prototype.forEach.call(leiste.querySelectorAll('[data-filter-reset]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    var ziel = knopf.getAttribute('data-filter-reset');
                    Array.prototype.forEach.call(felder, function (feld) {
                        var istSuche = feld.getAttribute('data-filter') === 'suche';
                        if ((ziel === 'suche') === istSuche) {
                            feld.value = '';
                        }
                    });
                    anwenden();
                });
            });
        });
    }

    /**
     * Schickt EIN Formular per fetch() statt als echte Formular-Einsendung
     * ab - ein normaler POST haette den Browser auf action.php navigieren
     * lassen und danach auf die aufrufende Seite zurueck, was die
     * Bildlaufposition auf den Seitenanfang zuruecksetzt (wiederholte
     * Partner-Rueckmeldung, zuletzt am Zeitplan-Formular: "die Seite
     * springt/zuckt beim Speichern"). Der fruehere Versuch, die Position
     * stattdessen NACH dem Sprung wieder anzufahren
     * (initFormularScrollErhalt(), sessionStorage), blieb sichtbar ruckelig -
     * ein tatsaechlicher Seitenwechsel samt Neuaufbau der Seite findet dabei
     * ja trotzdem statt, nur gefolgt von einem Ruecksprung. Richtig ist, den
     * Seitenwechsel gar nicht erst geschehen zu lassen: die Antwort (nach
     * dem serverseitigen Redirect, den action.php immer macht) wird wie
     * beim automatischen Neuladen nur in <main> eingesetzt - die Seite
     * bewegt sich nicht.
     *
     * War zuerst nur fuer die Meldungs-Aktionsformulare gebaut
     * (site.php: site_meldung_aktion_formular(), inzwischen FM\Ui\
     * Meldungen::aktionFormular()) - initAktionsFormulare() wendet
     * dasselbe inzwischen auf JEDES Formular an, das an action.php postet,
     * damit ein neues Formular dieses Verhalten automatisch mitbekommt,
     * statt dass jedes Mal eine eigene Markierung vergessen werden kann.
     *
     * r.url zeigt nach fetch()s automatischem Redirect-Folgen die
     * ENDGUELTIGE Adresse: bleibt sie bei der Seite, von der aus abgeschickt
     * wurde (site.php ODER miniserver.php - action.php leitet je nach
     * Herkunft der Meldungs-Aktion auf beide zurueck, siehe dessen
     * $rueckseite), war es der erwartete Ablauf; landet sie anderswo (z.B.
     * login.php bei abgelaufener Sitzung), wird stattdessen dorthin
     * navigiert statt <main> einer fremden Seite einzusetzen. Der Vergleich
     * gegen den eigenen Dateinamen (statt fest gegen "site.php") ist
     * seitenunabhaengig - genau wie initAktionsFormulare() selbst.
     */
    function sendeFormularPerFetch(form, knopf) {
        var eigeneSeite = window.location.pathname.split('/').pop();
        // Der gedrueckte Knopf gehoert mit in den Rumpf: new FormData(form)
        // laesst ihn weg, und "Vorgabe verwenden" (Grenzen der Systemwerte)
        // unterscheidet sich von "Speichern" allein durch seinen Namen.
        var daten = new FormData(form);
        if (knopf && knopf.name) {
            daten.append(knopf.name, knopf.value);
        }
        fetch(form.action, { method: 'POST', body: daten, credentials: 'same-origin' })
            .then(function (r) {
                if (!r.ok) {
                    throw new Error('http ' + r.status);
                }
                if (eigeneSeite === '' || r.url.indexOf(eigeneSeite) === -1) {
                    window.location.href = r.url;
                    return null;
                }
                return r.text();
            })
            .then(function (html) {
                if (html === null) {
                    return;
                }
                if (ersetzeMainAusHtml(html)) {
                    speichernNachLaden();
                    planeAutoReload();
                } else {
                    window.location.reload();
                }
            })
            .catch(function () {
                // fetch() ist gescheitert (z.B. Netzwerkfehler) - der
                // gewoehnliche Weg (voller Seitenwechsel) bleibt als Ausweg,
                // damit die Aktion wenigstens durchgeht. submit() kennt
                // keinen Knopf, sein Name geht als verstecktes Feld mit.
                if (knopf && knopf.name) {
                    var feld = document.createElement('input');
                    feld.type = 'hidden';
                    feld.name = knopf.name;
                    feld.value = knopf.value;
                    form.appendChild(feld);
                }
                HTMLFormElement.prototype.submit.call(form);
            });
    }

    /**
     * JEDES Formular, das an action.php postet (site.php UND seit dem
     * gefilterten Systemstatus-Reiter auch miniserver.php), ueber
     * sendeFormularPerFetch() abschicken statt als echten Seitenwechsel -
     * generisch ueber das action-Attribut, keine Klasse je Formular noetig
     * (siehe dortigen Kommentar). Ausnahmen (ein POST, der bewusst auf eine
     * ANDERE Seite fuehren soll) gibt es auf keiner der beiden Seiten -
     * jedes Formular dort geht an action.php und kommt zur selben Seite
     * zurueck.
     */
    function initAktionsFormulare() {
        Array.prototype.forEach.call(document.querySelectorAll('form[action="action.php"]'), function (form) {
            form.addEventListener('submit', function (ev) {
                ev.preventDefault();
                sendeFormularPerFetch(form, ev.submitter || null);
            });
        });
    }

    /**
     * "Alle quittieren"/"Alle loeschen" (Nutzerwunsch) wirken auf alle
     * GERADE SICHTBAREN Zeilen der Meldungstabelle - also unter
     * Beruecksichtigung der aktiven Filter/Suche (initFilter() oben blendet
     * nicht passende Zeilen per style.display aus). Jede Zeile traegt ihre
     * Dedup-Kennung schon in den versteckten Feldern ihres eigenen
     * Aktions-Formulars (site.php: site_meldung_aktion_formular()) - hier
     * nur ausgelesen, nicht neu zusammengebaut, damit beide Wege (einzeln,
     * Sammelaktion) exakt dieselben Werte verwenden.
     */
    function initMeldungSammelaktionen() {
        var knoepfe = document.querySelectorAll('[data-meldung-sammel]');
        if (!knoepfe.length) {
            return;
        }
        var formular = document.getElementById('fm-meldung-sammel-form');
        if (!formular) {
            return;
        }
        Array.prototype.forEach.call(knoepfe, function (knopf) {
            knopf.addEventListener('click', function () {
                var aktion = knopf.getAttribute('data-meldung-sammel');
                var tabelle = document.getElementById('meldungen-tabelle');
                var zeilen = tabelle
                    ? Array.prototype.filter.call(tabelle.querySelectorAll('tbody tr'), function (tr) {
                        return tr.style.display !== 'none';
                    })
                    : [];
                var liste = zeilen.map(function (tr) {
                    var feld = function (name) {
                        var el = tr.querySelector('input[name="' + name + '"]');
                        return el ? el.value : '';
                    };
                    return {
                        sev: feld('meldung_sev'),
                        src: feld('meldung_src'),
                        msno: feld('meldung_msno'),
                        msg: feld('meldung_msg')
                    };
                });
                if (!liste.length) {
                    return;
                }
                // Nachfrage ueber die Vorlage E (popup.js); nach der
                // Bestaetigung laeuft derselbe Klick noch einmal durch.
                var bestaetigen = knopf.getAttribute('data-pop-bestaetigen-liste');
                if (bestaetigen && knopf.getAttribute('data-pop-bestaetigt') !== '1' && window.FMPopup) {
                    window.FMPopup.bestaetigen(document.getElementById(bestaetigen), { name: String(liste.length) }, function () {
                        knopf.setAttribute('data-pop-bestaetigt', '1');
                        knopf.click();
                    });
                    return;
                }
                knopf.removeAttribute('data-pop-bestaetigt');
                formular.elements['meldung_aktion'].value = aktion;
                formular.elements['meldung_liste'].value = JSON.stringify(liste);
                sendeFormularPerFetch(formular);
            });
        });
    }

    /**
     * Wandelt jede Zeitangabe mit [data-utc-ts] (FM\Ui\Layout::zeit()) von
     * UTC in die Ortszeit DIESES Browsers um - der Server rechnet und
     * speichert ausschliesslich in UTC (unbekannte Zeitzone eines
     * Webhosters), aber der Partner soll seine eigene Zeit sehen, und die
     * kennt nur der Browser. Ohne JavaScript bleibt die UTC-Anzeige stehen,
     * die der Server als Text mitliefert - lesbar, nur ohne Umrechnung.
     *
     * Das Datumsformat richtet sich nach der Sprache der Seite
     * (document.documentElement.lang, von Layout::head() gesetzt) -
     * Nutzerwunsch: Deutsch zeigt TT.MM.JJJJ (z.B. "04.09.2026"), nicht die
     * bisherige ISO-Reihenfolge JJJJ-MM-TT, die fuer deutsche Partner falsch
     * wirkte. Andere Sprachen (aktuell nur Englisch) bleiben bei ISO -
     * international eindeutig, nicht angefragt zu aendern.
     */
    // Fuer Skripte, die Zeiten nachtraeglich einsetzen (z.B. Passwort
    // Tresor verwalten): alle [data-utc-ts] neu formatieren.
    window.FMLokaleZeit = function () { initLocalTime(); };

    /**
     * Beim Reiterwechsel gehoert eine Rueckmeldung nicht mehr zur Ansicht
     * (Entwurf 2026-10-18, Punkt 7): das Server-Banner ueber der
     * Reiterleiste verschwindet, die Meldungsflaechen der Reiter-Skripte
     * (FMMeldungOben(), Layout::head()) werden geleert. Sie bleiben im DOM -
     * ihr Skript haelt eine Referenz und schreibt die naechste Meldung hinein.
     */
    function meldungenObenLeeren() {
        var stelle = document.getElementById('fm-meldung-oben');
        if (!stelle) {
            return;
        }
        Array.prototype.forEach.call(stelle.children, function (el) {
            if (!el.hasAttribute('data-meldung-reiter')) {
                el.hidden = true;
                return;
            }
            el.innerHTML = '';
            if (el.classList.contains('fm-banner')) {
                el.hidden = true;
            }
        });
    }

    function initLocalTime() {
        function zweistellig(n) {
            return (n < 10 ? '0' : '') + n;
        }
        var istDeutsch = document.documentElement.lang === 'de';
        function formatiert(sekunden, nurDatum) {
            var d = new Date(sekunden * 1000);
            var tag = zweistellig(d.getDate());
            var monat = zweistellig(d.getMonth() + 1);
            var jahr = d.getFullYear();
            var text = istDeutsch ? (tag + '.' + monat + '.' + jahr) : (jahr + '-' + monat + '-' + tag);
            if (!nurDatum) {
                text += ' ' + zweistellig(d.getHours()) + ':' + zweistellig(d.getMinutes());
            }
            return text;
        }
        Array.prototype.forEach.call(document.querySelectorAll('[data-utc-ts]'), function (el) {
            var sekunden = parseInt(el.getAttribute('data-utc-ts'), 10);
            if (isNaN(sekunden)) {
                return;
            }
            el.textContent = formatiert(sekunden, el.getAttribute('data-utc-fmt') === 'date');
        });
        // Zeit in einem title-Attribut (Layout::zeitTitel()): Vorlage mit
        // {zeit}, der Server-Wert in UTC bleibt ohne Skript stehen.
        Array.prototype.forEach.call(document.querySelectorAll('[data-utc-title-ts]'), function (el) {
            var sekunden = parseInt(el.getAttribute('data-utc-title-ts'), 10);
            var vorlage = el.getAttribute('data-utc-title');
            if (isNaN(sekunden) || vorlage === null) {
                return;
            }
            el.setAttribute('title', vorlage.replace('{zeit}', formatiert(sekunden, false)));
        });
        // Zeitzone fuer serverseitig gebildete Namen (Kopie einer
        // Projektdatei): Minuten oestlich von UTC.
        var versatz = String(-new Date().getTimezoneOffset());
        Array.prototype.forEach.call(document.querySelectorAll('input[data-tz-offset]'), function (el) {
            el.value = versatz;
        });
    }

    /**
     * Streifen "Neue Bausteindaten" (FM\Ui\ElementBanner, Spec
     * 2026-09-21-elementdatei Abschnitt 6) - "Ja" baut die E-Mail, "Nein"
     * merkt sich den abgelehnten Stand.
     *
     * Der Streifen liegt AUSSERHALB von <main> (siehe Ui\Layout::head()) und
     * ueberlebt damit den 15-Sekunden-Austausch des Inhalts. Deshalb gehoert
     * diese Funktion NICHT in initInhalt(), sondern wird einmalig beim Laden
     * gerufen; das data-gestartet-Merkzeichen ist der Riegel dagegen, dass
     * ein zweiter Aufruf (aus welchem Grund auch immer) die Knoepfe ein
     * zweites Mal bindet und jede Anfrage doppelt losschickt.
     *
     * Der Streifen entfernt sich nach einer angenommenen Antwort selbst: Der
     * Server wuerde ihn beim naechsten Seitenaufbau ohnehin nicht mehr
     * ausliefern, und bis dahin soll er nicht dastehen, als waere nichts
     * passiert.
     */
    function initElementBanner() {
        var wurzel = document.getElementById('fm-elemente-banner');
        if (!wurzel || wurzel.getAttribute('data-gestartet') === '1') {
            return;
        }
        wurzel.setAttribute('data-gestartet', '1');

        var csrf = wurzel.getAttribute('data-csrf') || '';
        var texte = {};
        try {
            texte = JSON.parse(wurzel.getAttribute('data-texte') || '{}');
        } catch (e) {
            texte = {};
        }
        var meldung = wurzel.querySelector('[data-elemente="meldung"]');
        var knoepfe = wurzel.querySelectorAll('button[data-elemente]');

        function sperren(zu) {
            Array.prototype.forEach.call(knoepfe, function (k) {
                k.disabled = zu;
            });
        }

        function fehler(code) {
            sperren(false);
            if (!meldung) {
                return;
            }
            var text = texte[code] || texte.fehler || '';
            if (text === '') {
                // Lieber gar keine Meldung als ein leerer, farbiger Absatz,
                // der aussieht, als fehle dort etwas - die Knoepfe sind
                // bereits wieder benutzbar, das ist die eigentliche Auskunft.
                return;
            }
            meldung.textContent = text;
            meldung.removeAttribute('hidden');
        }

        var textFeld = wurzel.querySelector('[data-elemente="text"]');
        var textVorher = textFeld ? textFeld.innerHTML : '';
        var inhaltKnopf = wurzel.querySelector('[data-elemente="inhalt"]');
        var inhaltText = wurzel.querySelector('[data-elemente="inhalt-text"]');

        function T(k, wert) {
            return String(texte[k] || '').replace('%s', wert === undefined ? '' : String(wert));
        }

        function anfrage(aktion) {
            return fetch('elemente.php', {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({ aktion: aktion })
            }).then(function (r) {
                return r.json().catch(function () { return null; });
            });
        }

        // Endzustand nach "Ja": Der Streifen bleibt mit einer Bestaetigung
        // (oder dem Rueckfall-Hinweis) stehen, mit Schliessen-Knopf. Beim
        // naechsten Seitenaufbau liefert der Server ihn nicht mehr aus.
        function fertig(text) {
            while (wurzel.firstChild) {
                wurzel.removeChild(wurzel.firstChild);
            }
            wurzel.classList.add('fm-elemente-banner-fertig');
            var p = document.createElement('p');
            p.className = 'fm-elemente-ok-text';
            p.textContent = text;
            wurzel.appendChild(p);
            var zu = document.createElement('button');
            zu.type = 'button';
            zu.className = 'fm-banner-close';
            var vorlage = document.getElementById('fm-icon-x');
            zu.setAttribute('aria-label', (vorlage && vorlage.getAttribute('data-label')) || '×');
            zu.innerHTML = schliessenSymbol();
            zu.addEventListener('click', function () {
                var streifen = wurzel.parentNode;
                if (streifen && streifen.parentNode) {
                    streifen.parentNode.removeChild(streifen);
                }
            });
            wurzel.appendChild(zu);
        }

        function mailprogramm(d) {
            // Rueckfall: erst das Mailfenster (ein mailto: navigiert die
            // Seite nicht weg), danach - nur wenn der Bericht zu lang war -
            // die Datei zum Anhaengen. Der kleine Abstand gibt dem
            // Mailprogramm den Vortritt; zwei Uebergaben im selben
            // Wimpernschlag verschluckt mancher Browser.
            window.location.href = d.mailto;
            if (d.export) {
                window.setTimeout(function () {
                    var l = document.createElement('a');
                    l.href = 'elemente-export.php';
                    l.setAttribute('download', '');
                    document.body.appendChild(l);
                    l.click();
                    document.body.removeChild(l);
                }, 500);
            }
        }

        function senden(aktion) {
            sperren(true);
            if (meldung) {
                meldung.setAttribute('hidden', 'hidden');
            }
            if (aktion === 'ja' && textFeld) {
                textFeld.textContent = T('sendet');
            }
            anfrage(aktion).then(function (antwort) {
                if (!antwort || !antwort.ok) {
                    if (textFeld) { textFeld.innerHTML = textVorher; }
                    fehler(antwort && antwort.code ? antwort.code : '');
                    return;
                }
                var d = antwort.data || {};
                if (aktion === 'ja' && d.gesendet) {
                    fertig(T('gesendet', d.an || ''));
                    return;
                }
                if (aktion === 'ja' && d.mailto) {
                    mailprogramm(d);
                    fertig(d.grund ? T('rueckfall', d.grund) : T('rueckfall_ohne_grund'));
                    return;
                }
                var streifen = wurzel.parentNode;
                if (streifen && streifen.parentNode) {
                    streifen.parentNode.removeChild(streifen);
                }
            }).catch(function () {
                if (textFeld) { textFeld.innerHTML = textVorher; }
                fehler('');
            });
        }

        // "Inhalt anzeigen": die Mail, wie "Ja" sie verschicken wuerde. Erst
        // beim ersten Aufklappen geholt - der Streifen haengt in jedem
        // Seitenkopf, der Bericht soll dort nicht jedes Mal mitgebaut werden.
        function inhaltZeigen(zeigen) {
            inhaltText.hidden = !zeigen;
            inhaltKnopf.textContent = T(zeigen ? 'inhalt_ausblenden' : 'inhalt_anzeigen');
            inhaltKnopf.setAttribute('aria-expanded', zeigen ? 'true' : 'false');
        }
        if (inhaltKnopf && inhaltText) {
            inhaltKnopf.addEventListener('click', function () {
                if (!inhaltText.hidden) {
                    inhaltZeigen(false);
                    return;
                }
                if (inhaltText.textContent !== '') {
                    inhaltZeigen(true);
                    return;
                }
                inhaltKnopf.disabled = true;
                anfrage('vorschau').then(function (antwort) {
                    inhaltKnopf.disabled = false;
                    if (!antwort || !antwort.ok || !antwort.data || typeof antwort.data.text !== 'string') {
                        fehler(antwort && antwort.code ? antwort.code : '');
                        return;
                    }
                    inhaltText.textContent = antwort.data.text;
                    inhaltZeigen(true);
                }).catch(function () {
                    inhaltKnopf.disabled = false;
                    fehler('');
                });
            });
        }

        Array.prototype.forEach.call(knoepfe, function (k) {
            var aktion = k.getAttribute('data-elemente');
            if (aktion !== 'ja' && aktion !== 'nein') {
                return;
            }
            k.addEventListener('click', function () {
                senden(aktion);
            });
        });
    }

    /**
     * Jede .fm-banner bekommt einen Schliessen-Knopf, unabhaengig davon, auf
     * welcher Seite und mit welchem Inhalt sie erzeugt wurde - Standard fuer
     * die ganze WebUI, ohne dass jede Aufrufstelle in settings.php/site.php/
     * index.php/login.php einzeln angefasst werden muss. Entfernt die
     * Baugruppe rein clientseitig aus der Seite; der zugrundeliegende Zustand
     * (z.B. "Notzugang aktiv") aendert sich dadurch nicht und erscheint beim
     * naechsten Laden der Seite wieder, falls er weiter zutrifft.
     */
    /**
     * Das Kreuz als gezeichnetes SVG, aus dem <template id="fm-icon-x">, das
     * Layout::head() auf jeder Seite ausgibt. Bis 2026-09-24 stand hier ein
     * &times; - ein Schriftzeichen, und damit genau das, was die Projektregel
     * "Symbole sind gezeichnet" ausschliesst. Der Rueckfall bleibt trotzdem
     * stehen: Eine Seite ohne das Template soll ein Kreuz zeigen, keinen
     * leeren Knopf.
     */
    function schliessenSymbol() {
        var tpl = document.getElementById('fm-icon-x');
        return tpl ? tpl.innerHTML : '&times;';
    }

    function initDismissableBanners() {
        var banner = document.querySelectorAll('.fm-banner');
        Array.prototype.forEach.call(banner, function (b) {
            // fm-banner-fest: Rollenhinweise beschreiben den
            // Zustand eines Reiters statt etwas zu melden - ohne Kreuz, sonst
            // bliebe nach dem Schliessen ein leerer Reiter.
            if (b.querySelector('.fm-banner-close') || b.classList.contains('fm-banner-fest')) {
                return;
            }
            var knopf = document.createElement('button');
            knopf.type = 'button';
            knopf.className = 'fm-banner-close';
            var vorlage = document.getElementById('fm-icon-x');
            knopf.setAttribute('aria-label', (vorlage && vorlage.getAttribute('data-label')) || '\u00d7');
            knopf.innerHTML = schliessenSymbol();
            knopf.addEventListener('click', function () {
                // Hinweis "neue Version" (Spec 2026-09-28-server-updates):
                // Schliessen gilt fuer diese Version, bis eine neuere kommt.
                var v = b.getAttribute('data-update-version');
                if (v) {
                    document.cookie = 'fm_upd_weg=' + encodeURIComponent(v) + '; path=/; max-age=31536000; SameSite=Lax'
                        + (location.protocol === 'https:' ? '; Secure' : '');
                }
                b.remove();
            });
            b.appendChild(knopf);
        });
    }

    /**
     * Ganze Tabellenzeilen anklickbar: eine <tr data-row-href="..."> navigiert
     * bei einem Klick irgendwo in der Zeile dorthin - Standard fuer jede
     * Tabelle, die das braucht (bisher die Standortuebersicht, index.php).
     * Ein Klick auf einen eigenen Link/Button/Formularelement IN der Zeile
     * navigiert stattdessen normal dorthin, nicht zusaetzlich zur Zeile.
     */
    function initClickableRows() {
        var zeilen = document.querySelectorAll('tr[data-row-href]');
        Array.prototype.forEach.call(zeilen, function (zeile) {
            // Wie bei initSortableTables(): der Reiter "Dashboards" ruft das
            // nach jedem Fuellen erneut, und ein zweiter Listener an
            // derselben Zeile loeste die Navigation doppelt aus.
            if (zeile.getAttribute('data-klick-gebunden') === '1') {
                return;
            }
            zeile.setAttribute('data-klick-gebunden', '1');
            zeile.addEventListener('click', function (ev) {
                if (ev.target.closest('a, button, input, select, textarea')) {
                    return;
                }
                // data-row-target="_blank": die Zeile oeffnet einen neuen
                // Tab statt zu navigieren. Opt-in je Tabelle, nicht als
                // Vorgabe - die Standortuebersicht soll weiterhin IM Tab
                // bleiben, nur der Reiter "Dashboards" setzt es (das
                // Dashboard laeuft im Vollbild ohne Kopfzeile, der
                // aufrufende Tab ist der einzige Rueckweg).
                var ziel = zeile.getAttribute('data-row-href');
                if (zeile.getAttribute('data-row-target') === '_blank') {
                    window.open(ziel, '_blank', 'noopener');
                    return;
                }
                window.location.href = ziel;
            });
        });
    }

    /**
     * Popup mit dem einmaligen Klartextpasswort nach Aktivierung des
     * eingebauten Remote-Support-Kontos (settings.php, Nutzerwunsch
     * 2026-09-18: "wird leicht uebersehen") - wird vom Server bereits offen
     * gerendert (#fm-nutzer-aktiviert-modal ohne hidden), das gleichlautende
     * Banner (#fm-nutzer-aktiviert-banner) startet dagegen "hidden" und
     * erscheint erst, wenn das Popup wieder zugeht.
     *
     * Der Beobachter statt eigener Schliessen-Logik: Das Popup laesst sich
     * auf drei Wegen schliessen (Hintergrund-Klick hier, der eigene X-Knopf
     * hier, UND die generische Escape-Behandlung ganz unten in dieser Datei,
     * die ueber ALLE .fm-modal-overlay-Popups iteriert und sie einzeln
     * ueber schliesseModal() zumacht). Ein MutationObserver auf das
     * hidden-Attribut faengt alle drei Wege gleich ab, statt die Escape-
     * Behandlung um einen Sonderfall fuer genau dieses eine Popup zu
     * erweitern.
     */
    function initNutzerAktiviertModal() {
        var modal = document.getElementById('fm-nutzer-aktiviert-modal');
        if (!modal) {
            return;
        }
        var banner = document.getElementById('fm-nutzer-aktiviert-banner');

        function schliessen() {
            modal.setAttribute('hidden', 'hidden');
        }
        modal.addEventListener('click', function (ev) {
            if (ev.target === modal) {
                schliessen();
            }
        });
        Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (knopf) {
            knopf.addEventListener('click', schliessen);
        });

        if (banner) {
            new MutationObserver(function (_mutationen, beobachter) {
                if (modal.hasAttribute('hidden')) {
                    banner.removeAttribute('hidden');
                    beobachter.disconnect();
                }
            }).observe(modal, { attributes: true, attributeFilter: ['hidden'] });
        }
    }

    /**
     * Klick auf eine Meldungszeile oeffnet das wiederverwendbare Detail-
     * Popup (#fm-meldung-modal, site.php) - im Stil der Loxone-App
     * (Nutzerwunsch). Fuellt es aus den data-*-Attributen und den bereits
     * gerenderten Zellen der angeklickten Zeile. Die beiden Aktionsknoepfe
     * im Popup bauen KEINE eigene Aktionslogik nach - sie loesen einen
     * echten Klick auf den in der Zeile schon vorhandenen Aktionsknopf aus
     * (site_meldung_aktion_formular()), damit CSRF-Feld, Bestaetigungsdialog
     * (Loeschen) und initAktionsFormulare() unveraendert greifen.
     *
     * Aufruf gehoert in initInhalt() - nach jedem Fragment-Tausch
     * (aktualisiereInhalt()/sendeFormularPerFetch()) entsteht ein neues
     * #fm-meldung-modal, dessen Knoepfe frisch verdrahtet werden muessen.
     */
    function initMeldungModal() {
        var modal = document.getElementById('fm-meldung-modal');
        var tabelle = document.getElementById('meldungen-tabelle');
        if (!modal || !tabelle) {
            return;
        }
        var icon = modal.querySelector('[data-modal-icon]');
        var titel = modal.querySelector('[data-modal-titel]');
        var untertitel = modal.querySelector('[data-modal-untertitel]');
        var aufgetreten = modal.querySelector('[data-modal-aufgetreten]');
        var geraet = modal.querySelector('[data-modal-geraet]');
        var raum = modal.querySelector('[data-modal-raum]');
        var beschreibung = modal.querySelector('[data-modal-beschreibung]');
        var aktionErfolg = modal.querySelector('[data-modal-aktion="erfolg"]');
        var aktionLoeschen = modal.querySelector('[data-modal-aktion="loeschen"]');
        var sevChip = modal.querySelector('[data-modal-sev]');
        var zuletzt = modal.querySelector('[data-modal-zuletzt]');
        var quittiert = modal.querySelector('[data-modal-quittiert]');
        var quittiertZeit = modal.querySelector('[data-modal-quittiert-zeit]');
        var quittiertZeile = modal.querySelector('[data-modal-quittiert-zeile]');

        function schliessen() {
            modal.setAttribute('hidden', 'hidden');
        }

        function verknuepfeAktion(knopfElement, zeile, selektor) {
            if (!knopfElement) {
                return;
            }
            var echterKnopf = zeile.querySelector(selektor);
            if (!echterKnopf) {
                knopfElement.hidden = true;
                knopfElement.onclick = null;
                return;
            }
            knopfElement.hidden = false;
            if (knopfElement === aktionErfolg) {
                knopfElement.textContent = echterKnopf.getAttribute('title') || echterKnopf.getAttribute('aria-label') || '';
            }
            // click() statt sendeFormularPerFetch() direkt: loest auch das
            // inline onclick="return confirm(...)" des echten Loesch-Knopfes
            // aus (site_meldung_aktion_formular()) - ohne die Bestaetigung
            // hier zu duplizieren.
            knopfElement.onclick = function () {
                schliessen();
                echterKnopf.click();
            };
        }

        // Setzt eine Zeitangabe ueber data-utc-ts (initLocalTime()), nie
        // fest formatiert; 0/leer = keine.
        function zeitSetzen(el, ts) {
            if (!el) { return; }
            el.removeAttribute('data-utc-ts');
            el.textContent = '';
            if (ts) {
                el.setAttribute('data-utc-ts', ts);
                initLocalTime();
            }
        }

        function oeffnen(zeile) {
            var sev = zeile.getAttribute('data-sev');
            var sevKlasse = (sev === 'error' || sev === 'warn' || sev === 'info') ? sev : 'ok';
            // Symbol im Farbkreis, gezeichnet (Vorlagen im Popup), nie ein
            // Schriftzeichen.
            icon.className = 'fm-pop-symbol fm-pop-symbol-' + (sevKlasse === 'error' ? 'loeschen' : (sevKlasse === 'warn' ? 'warn' : 'info'));
            var vorlage = modal.querySelector(sevKlasse === 'error' || sevKlasse === 'warn' ? '[data-modal-icon-warn]' : '[data-modal-icon-info]');
            icon.innerHTML = vorlage ? vorlage.innerHTML : '';
            titel.textContent = zeile.getAttribute('data-msg-titel') || '';
            if (sevChip) {
                sevChip.textContent = zeile.getAttribute('data-sev-label') || '';
                sevChip.className = 'fm-meldung-chip fm-meldung-chip-' + sevKlasse;
            }
            var teile = [zeile.getAttribute('data-quelle-text') || '', zeile.getAttribute('data-msg-untertitel') || ''];
            untertitel.textContent = teile.filter(function (x) { return x !== ''; }).join(' · ');

            var zeitZelle = zeile.querySelector('.fm-col-zeitpunkt');
            aufgetreten.textContent = zeitZelle ? zeitZelle.textContent.trim() : '';
            zeitSetzen(zuletzt, zeile.getAttribute('data-zuletzt-ts'));

            // Quittiert: der Zeilenknopf "Quittierung aufheben" (sekundaer)
            // steht genau dann da; wer und wann nur, wenn der Server es kennt.
            var istQuittiert = !!zeile.querySelector('.fm-btn-sekundaer');
            var qAt = zeile.getAttribute('data-quittiert-at') || '';
            var qName = zeile.getAttribute('data-quittiert-name') || '';
            if (quittiert) {
                quittiert.textContent = !istQuittiert ? (modal.getAttribute('data-label-offen') || '')
                    : (qName ? (modal.getAttribute('data-label-quittiert') || '').replace('{name}', qName) : (modal.getAttribute('data-label-quittiert-ohne') || ''));
            }
            zeitSetzen(quittiertZeit, istQuittiert ? qAt : '');
            if (quittiertZeile) { quittiertZeile.classList.toggle('an', istQuittiert); }

            var geraetZelle = zeile.querySelector('.fm-col-geraet');
            geraet.textContent = geraetZelle ? geraetZelle.textContent.trim() : '';

            var raumText = zeile.getAttribute('data-raum');
            raum.textContent = (raumText && raumText !== '-') ? raumText : '-';

            // https-Adressen im Text anklickbar (Loxone-Firmware: Download und
            // Known Issues); alles andere bleibt Text, nie innerHTML.
            beschreibung.textContent = '';
            (zeile.getAttribute('data-beschreibung') || '').split(/(https:\/\/[^\s]+)/).forEach(function (teil, i) {
                if (i % 2 === 1) {
                    var link = document.createElement('a');
                    link.href = teil;
                    link.target = '_blank';
                    link.rel = 'noopener';
                    link.textContent = teil;
                    beschreibung.appendChild(link);
                } else if (teil !== '') {
                    beschreibung.appendChild(document.createTextNode(teil));
                }
            });

            verknuepfeAktion(aktionErfolg, zeile, '.fm-btn-erfolg, .fm-btn-sekundaer');
            verknuepfeAktion(aktionLoeschen, zeile, '.fm-btn-loeschen');

            modal.removeAttribute('hidden');
        }

        Array.prototype.forEach.call(tabelle.querySelectorAll('tbody tr'), function (zeile) {
            zeile.addEventListener('click', function (ev) {
                if (ev.target.closest('a, button, input, select, textarea')) {
                    return;
                }
                oeffnen(zeile);
            });
        });

        modal.addEventListener('click', function (ev) {
            if (ev.target === modal) {
                schliessen();
            }
        });
        var schliessenKnopf = modal.querySelector('[data-modal-schliessen]');
        if (schliessenKnopf) {
            schliessenKnopf.addEventListener('click', schliessen);
        }
    }

    /**
     * Detail zu einem Auftrag (Reiter "Auftraege", FM\Ui\Auftraege): ein
     * Klick auf eine Zeile befuellt das eine Popup aus den data-*-Attributen
     * der Zeile - dasselbe Muster wie initMeldungModal(). Schliessen
     * (Kreuz, Button, Hintergrund) erledigt popup.js.
     */
    function initAuftragModal() {
        var modal = document.getElementById('fm-auftrag-modal');
        var tabelle = document.getElementById('auftraege-tabelle');
        if (!modal || !tabelle) {
            return;
        }
        function feld(name) {
            return modal.querySelector('[data-auftrag-' + name + ']');
        }
        function text(name, wert) {
            var el = feld(name);
            if (el) { el.textContent = wert; }
        }
        // Zeitangaben ueber data-utc-ts (initLocalTime()), nie fest formatiert.
        function zeit(name, ts) {
            var el = feld(name);
            if (!el) { return; }
            el.removeAttribute('data-utc-ts');
            el.textContent = ts ? '' : (modal.getAttribute('data-label-offen') || '-');
            if (ts) {
                el.setAttribute('data-utc-ts', ts);
            }
        }
        function oeffnen(zeile) {
            var a = function (n) { return zeile.getAttribute('data-' + n) || ''; };
            text('titel', a('titel'));
            text('ziel', a('ziel'));
            var chip = feld('zustand');
            if (chip) {
                chip.textContent = a('zustand-text');
                chip.className = 'fm-badge ' + a('zustand-klasse');
            }
            text('von', a('von') || '-');
            zeit('angelegt', a('angelegt'));
            zeit('abgeholt', a('abgeholt'));
            zeit('bestaetigt', a('bestaetigt'));
            text('versuche', (modal.getAttribute('data-label-versuche') || '%s').replace('%s', a('versuche')));
            text('rueck', a('rueck') || '-');
            text('roh', a('rueck-roh'));
            var rohZeile = feld('roh-zeile');
            if (rohZeile) { rohZeile.hidden = a('rueck-roh') === ''; }
            initLocalTime();
            modal.removeAttribute('hidden');
        }
        Array.prototype.forEach.call(tabelle.querySelectorAll('tbody tr'), function (zeile) {
            zeile.addEventListener('click', function (ev) {
                if (ev.target.closest('a, button, input, select, textarea')) {
                    return;
                }
                oeffnen(zeile);
            });
        });
    }

    /**
     * Bearbeiten-/Loeschen-Popup der Nutzerverwaltung (settings.php,
     * Nutzerwunsch 2026-09-05: "beim Editieren soll ein Popup aufgehen",
     * "beim Loeschen eine Sicherheitsabfrage in Form eines Popups") - ein
     * Klick auf eines der beiden Icons in der Aktionen-Spalte befuellt das
     * jeweils EINE, wiederverwendbare Popup aus den data-nutzer-*-
     * Attributen der angeklickten Schaltflaeche, dasselbe Muster wie
     * initMeldungModal() oben. Das Bearbeiten-Popup ist ein echtes,
     * server-verarbeitetes Formular - diese Funktion befuellt nur seine
     * Felder, sie sendet nichts per JavaScript ab.
     */
    function initNutzerModal() {
        var tabelle = document.getElementById('nutzer-tabelle');
        var bearbeitenModal = document.getElementById('fm-nutzer-modal');
        var loeschenModal = document.getElementById('fm-nutzer-loeschen-modal');
        if (!tabelle) {
            return;
        }

        function schliessen(modal) {
            modal.setAttribute('hidden', 'hidden');
        }

        var labelsRoh = document.getElementById('fm-rollen-labels');
        var labels = {};
        if (labelsRoh) {
            try {
                labels = JSON.parse(labelsRoh.textContent) || {};
            } catch (e) {
                labels = {};
            }
        }
        var alleStandorteRoh = document.getElementById('fm-standorte-alle');
        var alleStandorte = {};
        if (alleStandorteRoh) {
            try {
                alleStandorte = JSON.parse(alleStandorteRoh.textContent) || {};
            } catch (e) {
                alleStandorte = {};
            }
        }

        // Nutzerwunsch 2026-09-18: das Anlegen-Formular soll dieselben
        // Rollen-Felder haben wie das Bearbeiten-Popup - statt den Aufbau
        // zweimal zu schreiben, baut diese Fabrik ihn einmal je id-Praefix
        // ('fm-nb-' fuers Popup, 'fm-na-' fuers Formular) auf. Liefert
        // zurueck, was ein Aufrufer von aussen braucht: die Zeilenfabrik
        // (zum Neuaufbau aus data-nutzer-standort-rollen beim Popup-Oeffnen),
        // die Sichtbarkeitsfunktion und die Elemente fuer eigene Listener.
        function standortRollenFeldEinrichten(praefix) {
            var feldRolleModus = document.getElementById(praefix + '-rolle-modus');
            var feldRolleZeile = document.getElementById(praefix + '-rolle-zeile');
            var feldRolle = document.getElementById(praefix + '-rolle');
            var feldRolleVersteckt = document.getElementById(praefix + '-rolle-versteckt');
            var standortBox = document.getElementById(praefix + '-standort-rollen');
            var standortZeilenBox = document.getElementById(praefix + '-standort-zeilen');
            var standortSucheFeld = document.getElementById(praefix + '-standort-suche');
            var standortVorschlaegeBox = document.getElementById(praefix + '-standort-vorschlaege');

            // "pro Standort" ohne einen einzigen Standort gab einen Nutzer
            // ohne jeden Zugang: ein unsichtbares Pflichtfeld in der Box
            // (popup.js sperrt den Knopf, solange es leer und die Box
            // sichtbar ist) traegt, ob Zeilen da sind.
            if (standortBox && standortZeilenBox && !standortBox.querySelector('[data-standort-anzahl]')) {
                var anzahlFeld = document.createElement('input');
                anzahlFeld.type = 'hidden';
                anzahlFeld.setAttribute('data-standort-anzahl', '');
                anzahlFeld.setAttribute('data-pop-pflicht', '');
                standortBox.appendChild(anzahlFeld);
                var anzahlSetzen = function () {
                    anzahlFeld.value = standortZeilenBox.children.length > 0 ? '1' : '';
                    anzahlFeld.dispatchEvent(new Event('input', { bubbles: true }));
                };
                new MutationObserver(anzahlSetzen).observe(standortZeilenBox, { childList: true });
                anzahlSetzen();
            }

            // Nutzerwunsch 2026-09-18: "Rolle" und die Standort-Zuweisungen
            // zeigen sich gegenseitig aus - bei "pro Standort" ist die globale
            // Rolle irrelevant (siehe Rollen::rolleAmStandort()), das Feld
            // verschwindet deshalb, statt beides gleichzeitig anzuzeigen. Ein
            // disabled <select> schickt seinen Wert nicht mit - das versteckte
            // Geschwisterfeld (gleicher Feldname) traegt ihn dann stattdessen,
            // genau wie beim Support-Konto (gesperrt) schon bisher.
            function sichtbarkeitAktualisieren(gesperrt) {
                var proStandort = !!(feldRolleModus && feldRolleModus.value === 'pro_standort');
                if (standortBox) {
                    standortBox.hidden = !proStandort;
                }
                if (feldRolleZeile) {
                    feldRolleZeile.hidden = proStandort;
                }
                if (feldRolleVersteckt && feldRolle) {
                    feldRolleVersteckt.value = feldRolle.value;
                }
                if (feldRolle) {
                    feldRolle.disabled = gesperrt || proStandort;
                }
                if (feldRolleVersteckt) {
                    feldRolleVersteckt.disabled = !(gesperrt || proStandort);
                }
            }

            // Baut eine Standort-Zeile (Name + Rollen-Auswahl + Entfernen-Knopf)
            // fuer die Zeilenbox - weder beim Oeffnen des Popups (aus
            // data-nutzer-standort-rollen) noch beim Hinzufuegen ueber die Suche
            // kommt eine solche Zeile vom Server, siehe settings_seite_rendern().
            // Die Icon-Vorlagen (fm-nb-icon-*) und CSS-Klassen sind bewusst
            // NICHT praefixiert - es gibt sie nur einmal je Seite und beide
            // Formulare teilen sich dieselbe Optik.
            function standortZeileErzeugen(siteId, siteName, rolle) {
                var zeile = document.createElement('div');
                zeile.className = 'fm-form-label fm-nb-standort-zeile';
                zeile.setAttribute('data-site-id', siteId);

                // Pfeil + Einzug (Nutzerwunsch): macht sichtbar, dass diese
                // Zeile zur Standort-Auswahl (Suchfeld) darueber gehoert.
                var text = document.createElement('span');
                text.className = 'fm-form-label-text fm-nb-standort-zeile-label';
                var iconZugehoerigkeit = document.getElementById('fm-nb-icon-zugehoerigkeit');
                if (iconZugehoerigkeit && iconZugehoerigkeit.content) {
                    text.appendChild(iconZugehoerigkeit.content.cloneNode(true));
                }
                text.appendChild(document.createTextNode(siteName));
                zeile.appendChild(text);

                var control = document.createElement('span');
                control.className = 'fm-form-control';

                var auswahl = document.createElement('select');
                auswahl.name = 'standort_rolle[' + siteId + ']';
                auswahl.className = 'fm-nb-standort-rolle-select';
                var rollenReihenfolge = ['betrachter', 'betrachter_backup', 'administrator'];
                for (var i = 0; i < rollenReihenfolge.length; i++) {
                    var wert = rollenReihenfolge[i];
                    var option = document.createElement('option');
                    option.value = wert;
                    option.textContent = labels[wert] || wert;
                    if (wert === rolle) {
                        option.selected = true;
                    }
                    auswahl.appendChild(option);
                }
                control.appendChild(auswahl);

                var entfernenKnopf = document.createElement('button');
                entfernenKnopf.type = 'button';
                entfernenKnopf.className = 'fm-btn-icon-aktion fm-btn-loeschen fm-nb-standort-entfernen';
                var iconVorlage = document.getElementById('fm-nb-icon-entfernen');
                if (iconVorlage && iconVorlage.content) {
                    entfernenKnopf.appendChild(iconVorlage.content.cloneNode(true));
                }
                entfernenKnopf.addEventListener('click', function () {
                    zeile.parentNode.removeChild(zeile);
                });
                control.appendChild(entfernenKnopf);

                zeile.appendChild(control);
                return zeile;
            }

            // Suchfeld "Weiterer Standort": filtert clientseitig gegen
            // alleStandorte (einmal pro Seitenaufruf geladen, nicht pro
            // Nutzerzeile) - kein Server-Roundtrip, auch bei vielen Standorten.
            if (standortSucheFeld && standortVorschlaegeBox && standortZeilenBox) {
                var STANDORT_TREFFER_DECKEL = 20;

                // Nutzerwunsch 2026-09-17: bei 10-20 Standorten ist ein reines
                // Suchfeld unpraktisch (man muesste den Namen auswendig kennen).
                // Dieselbe Funktion zeigt deshalb bei leerem Feld (Fokus/Klick)
                // bereits alle Standorte wie ein Dropdown - Tippen filtert
                // dieselbe Liste weiter, wie eine Suche. Ein Feld fuer beides.
                function standortVorschlaegeAnzeigen() {
                    var begriff = standortSucheFeld.value.toLowerCase();
                    standortVorschlaegeBox.innerHTML = '';
                    var treffer = 0;
                    var gesamtTreffer = 0;
                    for (var sid in alleStandorte) {
                        if (!Object.prototype.hasOwnProperty.call(alleStandorte, sid)) {
                            continue;
                        }
                        if (standortZeilenBox.querySelector('[data-site-id="' + sid + '"]')) {
                            continue;
                        }
                        var name = alleStandorte[sid];
                        if (begriff !== '' && name.toLowerCase().indexOf(begriff) === -1) {
                            continue;
                        }
                        gesamtTreffer++;
                        if (treffer >= STANDORT_TREFFER_DECKEL) {
                            continue;
                        }
                        var eintrag = document.createElement('button');
                        eintrag.type = 'button';
                        eintrag.className = 'fm-nb-standort-vorschlag';
                        eintrag.textContent = name;
                        // Ohne preventDefault hier verliert standortSucheFeld beim
                        // mousedown auf den Vorschlag den Fokus (blur), noch bevor
                        // der Klick verarbeitet wird - der Browser interpretiert das
                        // als Abbruch der Interaktion mit der Vorschlagsliste, der
                        // nachfolgende click kam dadurch nie an (Nutzerfund).
                        eintrag.addEventListener('mousedown', function (ev) {
                            ev.preventDefault();
                        });
                        eintrag.addEventListener('click', (function (sidFest, nameFest) {
                            return function () {
                                standortZeilenBox.appendChild(standortZeileErzeugen(sidFest, nameFest, 'betrachter'));
                                standortSucheFeld.value = '';
                                standortVorschlaegeBox.hidden = true;
                                standortVorschlaegeBox.innerHTML = '';
                                standortSucheFeld.focus();
                            };
                        }(sid, name)));
                        standortVorschlaegeBox.appendChild(eintrag);
                        treffer++;
                    }
                    if (gesamtTreffer > treffer) {
                        var hinweis = document.createElement('span');
                        hinweis.className = 'fm-nb-standort-vorschlag-hinweis';
                        // Text vom Server (data-weitere, lang/*.ini), nicht fest im Skript.
                        hinweis.textContent = (standortSucheFeld.getAttribute('data-weitere') || '%d').replace('%d', String(gesamtTreffer - treffer));
                        standortVorschlaegeBox.appendChild(hinweis);
                    }
                    standortVorschlaegeBox.hidden = (gesamtTreffer === 0);
                }

                // Tastatur wie bei den Alarm-Empfaengern: Pfeile waehlen,
                // Enter uebernimmt (sonst schickte Enter das ganze Nutzer-
                // formular ab), Escape schliesst nur die Liste.
                var standortIndex = -1;
                standortSucheFeld.addEventListener('keydown', function (ev) {
                    var knoepfe = standortVorschlaegeBox.hidden ? [] : standortVorschlaegeBox.querySelectorAll('.fm-nb-standort-vorschlag');
                    if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
                        if (!knoepfe.length) { return; }
                        ev.preventDefault();
                        standortIndex = (standortIndex + (ev.key === 'ArrowDown' ? 1 : -1) + knoepfe.length) % knoepfe.length;
                        Array.prototype.forEach.call(knoepfe, function (b, i) { b.classList.toggle('fm-alarm-vorschlag-aktiv', i === standortIndex); });
                    } else if (ev.key === 'Enter') {
                        ev.preventDefault();
                        var wahl = knoepfe[standortIndex >= 0 ? standortIndex : 0];
                        if (wahl && (standortIndex >= 0 || knoepfe.length === 1)) { wahl.click(); }
                    } else if (ev.key === 'Escape' && !standortVorschlaegeBox.hidden) {
                        ev.preventDefault();
                        ev.stopPropagation();
                        standortVorschlaegeBox.hidden = true;
                    }
                });
                ['input', 'focus', 'click'].forEach(function (typ) {
                    standortSucheFeld.addEventListener(typ, function () { standortIndex = -1; });
                });
                standortSucheFeld.addEventListener('input', standortVorschlaegeAnzeigen);
                standortSucheFeld.addEventListener('focus', standortVorschlaegeAnzeigen);
                standortSucheFeld.addEventListener('click', standortVorschlaegeAnzeigen);
                // Kleine Verzoegerung, damit ein Klick auf einen Vorschlag noch
                // ankommt, bevor blur die Liste schliesst.
                standortSucheFeld.addEventListener('blur', function () {
                    setTimeout(function () {
                        standortVorschlaegeBox.hidden = true;
                    }, 150);
                });
            }

            return {
                rolleModusFeld: feldRolleModus,
                zeilenBox: standortZeilenBox,
                sucheFeld: standortSucheFeld,
                vorschlaegeBox: standortVorschlaegeBox,
                zeileErzeugen: standortZeileErzeugen,
                sichtbarkeitAktualisieren: sichtbarkeitAktualisieren
            };
        }

        // Popup "Neuer Nutzer": einmal einrichten und die Sichtbarkeit auf
        // den (server-gerenderten) Ausgangswert des Modus-Feldes abstimmen,
        // ohne eine Sperre (es gibt noch keinen Nutzer). Nach einem
        // gescheiterten Anlegen stehen die Standort-Zuweisungen in
        // data-standort-rollen und werden hier wieder aufgebaut.
        var standortFeldAnlegen = standortRollenFeldEinrichten('fm-na');
        var neuModal = document.getElementById('fm-nutzer-neu-modal');
        if (neuModal && standortFeldAnlegen.zeilenBox) {
            var vorbelegt = {};
            try {
                vorbelegt = JSON.parse(neuModal.getAttribute('data-standort-rollen') || '{}') || {};
            } catch (e) {
                vorbelegt = {};
            }
            Object.keys(vorbelegt).forEach(function (sid) {
                standortFeldAnlegen.zeilenBox.appendChild(
                    standortFeldAnlegen.zeileErzeugen(sid, alleStandorte[sid] || sid, vorbelegt[sid]));
            });
        }
        standortFeldAnlegen.sichtbarkeitAktualisieren(false);
        if (standortFeldAnlegen.rolleModusFeld) {
            standortFeldAnlegen.rolleModusFeld.addEventListener('change', function () {
                standortFeldAnlegen.sichtbarkeitAktualisieren(false);
            });
        }

        if (bearbeitenModal) {
            var feldId    = document.getElementById('fm-nb-user-id');
            var feldName  = document.getElementById('fm-nb-name');
            var feldEmail = document.getElementById('fm-nb-email');
            var feldRolle = document.getElementById('fm-nb-rolle');
            var feldAktiv = document.getElementById('fm-nb-aktiv');
            var feldAktivLabel = document.getElementById('fm-nb-aktiv-label');
            var feldPw    = document.getElementById('fm-nb-pw');
            var feldPwWdh = document.getElementById('fm-nb-pw-wdh');
            var pwZeile    = document.getElementById('fm-nb-pw-zeile');
            var pwHilfe    = document.getElementById('fm-nb-pw-hilfe');
            var pwWdhZeile = document.getElementById('fm-nb-pw-wdh-zeile');
            var pwHinweis  = document.getElementById('fm-nb-pw-hinweis');
            var standortFeldBearbeiten = standortRollenFeldEinrichten('fm-nb');
            // Vom Popup-Oeffnen bis zum naechsten Oeffnen gueltig - der
            // change-Listener auf dem Modus-Feld (unten) liegt ausserhalb des
            // Klick-Handlers und braucht denselben Wert erneut.
            var aktuellIstRemoteSupport = false;

            function aktivLabelAktualisieren() {
                if (feldAktivLabel && feldAktiv) {
                    feldAktivLabel.textContent = feldAktiv.checked ? 'aktiv' : 'deaktiviert';
                }
            }
            if (feldAktiv) {
                feldAktiv.addEventListener('change', aktivLabelAktualisieren);
            }

            Array.prototype.forEach.call(tabelle.querySelectorAll('[data-nutzer-bearbeiten]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    var istRemoteSupport = knopf.getAttribute('data-nutzer-remotesupport') === '1';
                    feldId.value = knopf.getAttribute('data-nutzer-id') || '';
                    feldName.value = knopf.getAttribute('data-nutzer-name') || '';
                    feldEmail.value = knopf.getAttribute('data-nutzer-email') || '';
                    // Beim eingebauten Support-Konto sind Name/E-Mail/Rolle
                    // fest (Nutzerwunsch) - seine Identitaet haengt an
                    // REMOTE_SUPPORT_EMAIL (FM\Auth::istRemoteSupport()).
                    // readonly statt disabled bei Name/E-Mail, damit der Wert
                    // trotzdem mit abgeschickt wird (ein disabled-Feld faehrt
                    // der Browser aus der Anfrage heraus) - settings_nutzer_
                    // bearbeiten() ignoriert eine E-Mail-Aenderung dort
                    // ohnehin zusaetzlich serverseitig.
                    feldName.readOnly = istRemoteSupport;
                    feldEmail.readOnly = istRemoteSupport;

                    // Die aktuell gespeicherte Rolle bleibt immer waehlbar,
                    // auch wenn die Auswahl sie fuer eine NEUE Zuweisung
                    // nicht anbietet - dieselbe
                    // Ueberlegung wie vorher in settings_seite_rendern() je
                    // Zeile, hier fuer das EINE gemeinsame Auswahlfeld
                    // nachgebaut.
                    var rolle = knopf.getAttribute('data-nutzer-rolle') || '';
                    if (rolle && !feldRolle.querySelector('option[value="' + rolle + '"]') && labels[rolle]) {
                        var option = document.createElement('option');
                        option.value = rolle;
                        option.textContent = labels[rolle];
                        feldRolle.appendChild(option);
                    }
                    feldRolle.value = rolle;
                    if (standortFeldBearbeiten.rolleModusFeld && standortFeldBearbeiten.zeilenBox) {
                        var standortRollenRoh = knopf.getAttribute('data-nutzer-standort-rollen') || '{}';
                        var standortRollen = {};
                        try {
                            standortRollen = JSON.parse(standortRollenRoh) || {};
                        } catch (e) {
                            standortRollen = {};
                        }
                        standortFeldBearbeiten.rolleModusFeld.value = knopf.getAttribute('data-nutzer-rolle-modus') || 'global';
                        // Umschalter (Popup-Bausteine): die gedrueckte Stellung folgt dem Wert.
                        if (window.FMPopup) {
                            window.FMPopup.segmentSetzen(bearbeitenModal, 'fm-nb-rolle-modus', standortFeldBearbeiten.rolleModusFeld.value);
                        }

                        standortFeldBearbeiten.zeilenBox.innerHTML = '';
                        for (var sid in standortRollen) {
                            if (Object.prototype.hasOwnProperty.call(standortRollen, sid)) {
                                var siteName = alleStandorte[sid] || sid;
                                standortFeldBearbeiten.zeilenBox.appendChild(
                                    standortFeldBearbeiten.zeileErzeugen(sid, siteName, standortRollen[sid])
                                );
                            }
                        }
                        if (standortFeldBearbeiten.sucheFeld) {
                            standortFeldBearbeiten.sucheFeld.value = '';
                        }
                        if (standortFeldBearbeiten.vorschlaegeBox) {
                            standortFeldBearbeiten.vorschlaegeBox.hidden = true;
                            standortFeldBearbeiten.vorschlaegeBox.innerHTML = '';
                        }
                    }
                    aktuellIstRemoteSupport = istRemoteSupport;
                    standortFeldBearbeiten.sichtbarkeitAktualisieren(istRemoteSupport);

                    feldAktiv.checked = knopf.getAttribute('data-nutzer-aktiv') === '1';
                    aktivLabelAktualisieren();

                    // Das Support-Konto verwaltet sein Passwort ausschliesslich
                    // ueber Aktivieren/Deaktivieren (siehe settings_nutzer_
                    // bearbeiten()) - die Felder verschwinden deshalb ganz,
                    // statt eine wirkungslose Eingabe zuzulassen, mit einem
                    // Hinweis anstelle (Nutzerwunsch).
                    feldPw.value = '';
                    feldPwWdh.value = '';
                    feldPw.disabled = istRemoteSupport;
                    feldPwWdh.disabled = istRemoteSupport;
                    if (pwZeile) { pwZeile.hidden = istRemoteSupport; }
                    if (pwHilfe) { pwHilfe.hidden = istRemoteSupport; }
                    if (pwWdhZeile) { pwWdhZeile.hidden = istRemoteSupport; }
                    if (pwHinweis) { pwHinweis.hidden = !istRemoteSupport; }
                    if (feldPw.dispatchEvent) {
                        feldPw.dispatchEvent(new Event('input'));
                    }

                    // Loeschen im Fuss: dieselben Angaben wie der Knopf der
                    // Tabellenzeile; das Support-Konto hat keinen.
                    var loeschenImFuss = document.getElementById('fm-nb-loeschen');
                    if (loeschenImFuss) {
                        loeschenImFuss.hidden = istRemoteSupport;
                        loeschenImFuss.setAttribute('data-nutzer-id', knopf.getAttribute('data-nutzer-id') || '');
                        loeschenImFuss.setAttribute('data-nutzer-email', knopf.getAttribute('data-nutzer-email') || '');
                    }
                    // Immer mit dem Reiter Konto beginnen.
                    var ersterReiter = bearbeitenModal.querySelector('[data-pop-reiter="nb:konto"]');
                    if (ersterReiter && window.FMPopup) { window.FMPopup.reiterZeigen(ersterReiter); }

                    bearbeitenModal.removeAttribute('hidden');
                });
            });

            if (standortFeldBearbeiten.rolleModusFeld) {
                standortFeldBearbeiten.rolleModusFeld.addEventListener('change', function () {
                    standortFeldBearbeiten.sichtbarkeitAktualisieren(aktuellIstRemoteSupport);
                });
            }
        }

        var nbLoeschen = document.getElementById('fm-nb-loeschen');
        if (loeschenModal && nbLoeschen && !nbLoeschen.dataset.fmVerdrahtet) {
            nbLoeschen.dataset.fmVerdrahtet = '1';
            nbLoeschen.addEventListener('click', function () {
                document.getElementById('fm-nl-user-id').value = nbLoeschen.getAttribute('data-nutzer-id') || '';
                if (bearbeitenModal) { bearbeitenModal.setAttribute('hidden', 'hidden'); }
                loeschabfrageOeffnen(loeschenModal, nbLoeschen, nbLoeschen.getAttribute('data-nutzer-email'));
            });
        }

        if (loeschenModal) {
            var loeschenId = document.getElementById('fm-nl-user-id');
            Array.prototype.forEach.call(tabelle.querySelectorAll('[data-nutzer-loeschen]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    loeschenId.value = knopf.getAttribute('data-nutzer-id') || '';
                    loeschabfrageOeffnen(loeschenModal, knopf, knopf.getAttribute('data-nutzer-email'));
                });
            });
        }

        [bearbeitenModal, loeschenModal].forEach(function (modal) {
            if (!modal) {
                return;
            }
            modal.addEventListener('click', function (ev) {
                if (ev.target === modal) {
                    schliessen(modal);
                }
            });
            Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    schliessen(modal);
                });
            });
        });
    }

    /**
     * Bearbeiten-/Loeschen-Popup des Reiters "Standort Management"
     * (settings.php, Nutzerwunsch 2026-09-06) - dasselbe Muster wie
     * initNutzerModal() oben, ohne Passwortfeld (Standorte haben keins).
     * Das Bearbeiten-Popup traegt ein ZWEITES <form> fuer
     * settings_standort_code_erneuern() (Bereitstellungscode-FM1-...-Code
     * erneut erzeugen, Nachbesserung 2026-09-06 - siehe settings.php-
     * Kommentar dort, warum nicht einfach die rohe Zertifikatskette
     * angezeigt wird) - beide Formulare brauchen dieselbe Standort-
     * Kennung, deshalb wird sie in zwei eigene versteckte Felder kopiert.
     */
    function initStandortModal() {
        var tabelle = document.getElementById('standort-tabelle');
        var bearbeitenModal = document.getElementById('fm-standort-modal');
        var loeschenModal = document.getElementById('fm-standort-loeschen-modal');
        if (!tabelle) {
            return;
        }

        function schliessen(modal) {
            modal.setAttribute('hidden', 'hidden');
        }

        if (bearbeitenModal) {
            var feldId       = document.getElementById('fm-sb-id');
            var feldName     = document.getElementById('fm-sb-name');
            var feldAktiv    = document.getElementById('fm-sb-aktiv');
            var feldAktivLabel = document.getElementById('fm-sb-aktiv-label');
            // Zweites <form> im selben Popup (settings_standort_code_erneuern()) -
            // braucht dieselbe Standort-Kennung wie das Bearbeiten-Formular,
            // aber ein eigenes verstecktes Feld, weil beide Formulare eine
            // andere Aktion abschicken.
            var feldCodeSite = document.getElementById('fm-sb-code-site');

            function aktivLabelAktualisieren() {
                if (feldAktivLabel && feldAktiv) {
                    feldAktivLabel.textContent = feldAktiv.checked ? 'aktiv' : 'deaktiviert';
                }
            }
            if (feldAktiv) {
                feldAktiv.addEventListener('change', aktivLabelAktualisieren);
            }

            Array.prototype.forEach.call(tabelle.querySelectorAll('[data-standort-bearbeiten]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    var id = knopf.getAttribute('data-standort-id') || '';
                    feldId.value = id;
                    feldName.value = knopf.getAttribute('data-standort-name') || '';
                    if (feldCodeSite) {
                        feldCodeSite.value = id;
                    }
                    feldAktiv.checked = knopf.getAttribute('data-standort-aktiv') === '1';
                    aktivLabelAktualisieren();
                    var loeschenImPopup = document.getElementById('fm-sb-loeschen');
                    if (loeschenImPopup) { loeschenImPopup.setAttribute('data-standort-id', id); }
                    bearbeitenModal.removeAttribute('hidden');
                });
            });
        }

        // "Loeschen" in der Gefahrenzone des Bearbeiten-Popups: derselbe Weg
        // wie der Knopf der Tabellenzeile (Folgen, Namenspruefung).
        var sbLoeschen = document.getElementById('fm-sb-loeschen');
        if (sbLoeschen && !sbLoeschen.dataset.fmVerdrahtet) {
            sbLoeschen.dataset.fmVerdrahtet = '1';
            sbLoeschen.addEventListener('click', function () {
                var id = sbLoeschen.getAttribute('data-standort-id') || '';
                var zeilenKnopf = Array.prototype.filter.call(tabelle.querySelectorAll('[data-standort-loeschen]'), function (k) {
                    return k.getAttribute('data-standort-id') === id;
                })[0];
                if (!zeilenKnopf) { return; }
                if (bearbeitenModal) { schliessen(bearbeitenModal); }
                zeilenKnopf.click();
            });
        }

        if (loeschenModal) {
            var loeschenId = document.getElementById('fm-sl-id');
            Array.prototype.forEach.call(tabelle.querySelectorAll('[data-standort-loeschen]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    loeschenId.value = knopf.getAttribute('data-standort-id') || '';
                    loeschabfrageOeffnen(loeschenModal, knopf, knopf.getAttribute('data-standort-name'));
                });
            });
        }

        [bearbeitenModal, loeschenModal].forEach(function (modal) {
            if (!modal) {
                return;
            }
            modal.addEventListener('click', function (ev) {
                if (ev.target === modal) {
                    schliessen(modal);
                }
            });
            Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    schliessen(modal);
                });
            });
        });
    }

    /**
     * Bearbeiten-/Loeschen-Popups der Tabelle "Vorhandene Miniserver"
     * (site.php, Reiter "Einstellungen") - dasselbe Muster wie
     * initStandortModal(). Das Bearbeiten-Popup traegt ZWEI Formulare
     * (Umbenennen und Zuruecksetzen, site.php) - beide brauchen dieselbe
     * Miniservernummer, deshalb zwei eigene versteckte Felder statt eines
     * gemeinsamen.
     */
    function initMiniserverModal() {
        var tabelle = document.getElementById('ms-verwaltung-tabelle');
        var bearbeitenModal = document.getElementById('fm-ms-modal');
        var loeschenModal = document.getElementById('fm-ms-loeschen-modal');
        if (!tabelle) {
            return;
        }

        function schliessen(modal) {
            modal.setAttribute('hidden', 'hidden');
        }

        if (bearbeitenModal) {
            var feldMsno      = document.getElementById('fm-ms-msno');
            var feldName      = document.getElementById('fm-ms-name');
            var knopfReset    = document.getElementById('fm-ms-name-reset');
            // Der synchronisierte Name der GERADE geoeffneten Zeile - auf dem
            // Reset-Knopf selbst gemerkt (dataset), nicht in einer eigenen
            // Variable: knopfReset existiert nur einmal im ganzen Popup, sein
            // eigener dataset-Wert reicht als Zwischenspeicher.
            Array.prototype.forEach.call(tabelle.querySelectorAll('[data-ms-bearbeiten]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    feldMsno.value = knopf.getAttribute('data-ms-msno') || '';
                    feldName.value = knopf.getAttribute('data-ms-name') || '';
                    if (knopfReset) {
                        knopfReset.dataset.nameSync = knopf.getAttribute('data-ms-name-sync') || '';
                    }
                    // Abschnitt Geraet: die gemeldeten Eckdaten der Zeile.
                    var werte = { name: 'data-ms-name-sync', typ: 'data-ms-typ', serial: 'data-ms-serial', firmware: 'data-ms-firmware' };
                    Object.keys(werte).forEach(function (w) {
                        var ziel = bearbeitenModal.querySelector('[data-ms-wert="' + w + '"]');
                        if (ziel) { ziel.textContent = knopf.getAttribute(werte[w]) || '-'; }
                    });
                    // Update-Symbol neben der Firmware (Ui\Firmware::nurSymbol(),
                    // vom Server gebaut und im Attribut maskiert).
                    var fwZiel = bearbeitenModal.querySelector('[data-ms-wert="firmware"]');
                    var fwSymbol = knopf.getAttribute('data-ms-firmware-symbol') || '';
                    if (fwZiel && fwSymbol !== '') {
                        fwZiel.classList.add('fm-firmware');
                        fwZiel.insertAdjacentHTML('beforeend', fwSymbol);
                    }
                    var loeschenImPopup = document.getElementById('fm-ms-bearbeiten-loeschen');
                    if (loeschenImPopup) { loeschenImPopup.setAttribute('data-ms-msno', feldMsno.value); }
                    bearbeitenModal.removeAttribute('hidden');
                });
            });

            // Setzt NUR den synchronisierten Namen ins Feld ein - kein Absenden,
            // kein Schliessen des Popups (Nutzerwunsch): der Partner sieht das
            // Ergebnis erst und uebernimmt es bewusst per "Speichern".
            if (knopfReset) {
                knopfReset.addEventListener('click', function () {
                    feldName.value = knopfReset.dataset.nameSync || '';
                    feldName.focus();
                });
            }
        }

        // "Miniserver loeschen" im Bearbeiten-Popup: derselbe Weg wie der
        // Knopf der Tabellenzeile (Folgen der Loeschabfrage).
        var msLoeschen = document.getElementById('fm-ms-bearbeiten-loeschen');
        if (msLoeschen && !msLoeschen.dataset.fmVerdrahtet) {
            msLoeschen.dataset.fmVerdrahtet = '1';
            msLoeschen.addEventListener('click', function () {
                var msno = msLoeschen.getAttribute('data-ms-msno') || '';
                var zeilenKnopf = Array.prototype.filter.call(tabelle.querySelectorAll('[data-ms-loeschen]'), function (k) {
                    return k.getAttribute('data-ms-msno') === msno;
                })[0];
                if (!zeilenKnopf) { return; }
                if (bearbeitenModal) { schliessen(bearbeitenModal); }
                zeilenKnopf.click();
            });
        }

        if (loeschenModal) {
            var loeschenMsno = document.getElementById('fm-ms-loeschen-msno');
            Array.prototype.forEach.call(tabelle.querySelectorAll('[data-ms-loeschen]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    loeschenMsno.value = knopf.getAttribute('data-ms-msno') || '';
                    loeschabfrageOeffnen(loeschenModal, knopf, knopf.getAttribute('data-ms-name'));
                });
            });
        }

        [bearbeitenModal, loeschenModal].forEach(function (modal) {
            if (!modal) {
                return;
            }
            modal.addEventListener('click', function (ev) {
                if (ev.target === modal) {
                    schliessen(modal);
                }
            });
            Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    schliessen(modal);
                });
            });
        });
    }

    /**
     * Bearbeiten-/Loeschen-Popups der Tabelle "Vorhandene Gateways"
     * (site.php, Reiter "Einstellungen", Nutzerwunsch 2026-10-07) - dasselbe
     * Muster wie initMiniserverModal(), Kennung ist die Nummer des Gateways.
     */
    function initGatewayModal() {
        var tabelle = document.getElementById('gw-verwaltung-tabelle');
        var bearbeitenModal = document.getElementById('fm-gw-modal');
        var loeschenModal = document.getElementById('fm-gw-loeschen-modal');
        if (!tabelle) {
            return;
        }

        function schliessen(modal) {
            modal.setAttribute('hidden', 'hidden');
        }

        if (bearbeitenModal) {
            var feldMsno   = document.getElementById('fm-gw-msno');
            var feldName   = document.getElementById('fm-gw-name');
            var knopfReset = document.getElementById('fm-gw-name-reset');
            Array.prototype.forEach.call(tabelle.querySelectorAll('[data-gw-bearbeiten]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    feldMsno.value = knopf.getAttribute('data-gw-msno') || '';
                    feldName.value = knopf.getAttribute('data-gw-name') || '';
                    if (knopfReset) {
                        knopfReset.dataset.nameSync = knopf.getAttribute('data-gw-name-sync') || '';
                    }
                    var werte = { name: 'data-gw-name-sync', typ: 'data-gw-typ', serial: 'data-gw-serial', version: 'data-gw-version' };
                    Object.keys(werte).forEach(function (w) {
                        var ziel = bearbeitenModal.querySelector('[data-gw-wert="' + w + '"]');
                        if (ziel) { ziel.textContent = knopf.getAttribute(werte[w]) || '-'; }
                    });
                    var loeschenImPopup = document.getElementById('fm-gw-bearbeiten-loeschen');
                    if (loeschenImPopup) { loeschenImPopup.setAttribute('data-gw-msno', feldMsno.value); }
                    bearbeitenModal.removeAttribute('hidden');
                });
            });
            // Setzt nur den gemeldeten Namen ins Feld, ohne abzuschicken.
            if (knopfReset) {
                knopfReset.addEventListener('click', function () {
                    feldName.value = knopfReset.dataset.nameSync || '';
                    feldName.focus();
                });
            }
        }

        // "Gateway entfernen" im Bearbeiten-Popup: derselbe Weg wie der
        // Knopf der Tabellenzeile.
        var gwLoeschen = document.getElementById('fm-gw-bearbeiten-loeschen');
        if (gwLoeschen && !gwLoeschen.dataset.fmVerdrahtet) {
            gwLoeschen.dataset.fmVerdrahtet = '1';
            gwLoeschen.addEventListener('click', function () {
                var msno = gwLoeschen.getAttribute('data-gw-msno') || '';
                var zeilenKnopf = Array.prototype.filter.call(tabelle.querySelectorAll('[data-gw-loeschen]'), function (k) {
                    return k.getAttribute('data-gw-msno') === msno;
                })[0];
                if (!zeilenKnopf || zeilenKnopf.disabled) { return; }
                if (bearbeitenModal) { schliessen(bearbeitenModal); }
                zeilenKnopf.click();
            });
        }

        if (loeschenModal) {
            var loeschenMsno = document.getElementById('fm-gw-loeschen-msno');
            Array.prototype.forEach.call(tabelle.querySelectorAll('[data-gw-loeschen]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    loeschenMsno.value = knopf.getAttribute('data-gw-msno') || '';
                    loeschabfrageOeffnen(loeschenModal, knopf, knopf.getAttribute('data-gw-name'));
                });
            });
        }

        [bearbeitenModal, loeschenModal].forEach(function (modal) {
            if (!modal) {
                return;
            }
            modal.addEventListener('click', function (ev) {
                if (ev.target === modal) {
                    schliessen(modal);
                }
            });
            Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    schliessen(modal);
                });
            });
        });
    }

    /**
     * Oeffnet ein Popup ueber [data-modal-oeffnen="<id-des-popups>"] - die
     * eigene Mailadresse im Kopf UND (Nutzerwunsch 2026-09-05) das
     * Bearbeiten-Icon der EIGENEN Zeile in der Nutzertabelle oeffnen beide
     * dasselbe "Mein Konto"-Popup damit. Je Element gegen doppeltes
     * Verdrahten abgesichert (dataset.fmModalOeffnerVerdrahtet): der
     * Kopf-Knopf liegt AUSSERHALB von <main> und bleibt bei jedem
     * automatischen Neuladen derselbe Knoten, waehrend ein Tabellen-Knopf
     * dabei durch einen NEUEN ersetzt wird (siehe initInhalt()) - die
     * Markierung macht diese Funktion fuer BEIDE Faelle sicher wiederholt
     * aufrufbar. Traegt das Ziel .fm-ek-zurueck-Felder (das "Mein Konto"-
     * Popup traegt mehrere davon - Hauptformular, der Zwei-Faktor-Bereich mit
     * seinen mehreren Schritten und der "Code senden"-Knopf fuer die
     * E-Mail-Aenderung -, alle bekommen denselben Rueckweg).
     */
    function initModalOeffner() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-modal-oeffnen]'), function (knopf) {
            if (knopf.dataset.fmModalOeffnerVerdrahtet) {
                return;
            }
            knopf.dataset.fmModalOeffnerVerdrahtet = '1';
            knopf.addEventListener('click', function () {
                var modal = document.getElementById(knopf.getAttribute('data-modal-oeffnen'));
                if (!modal) {
                    return;
                }
                Array.prototype.forEach.call(modal.querySelectorAll('.fm-ek-zurueck'), function (zurueckFeld) {
                    zurueckFeld.value = window.location.pathname + window.location.search;
                });
                modal.removeAttribute('hidden');
            });
        });
    }

    /**
     * Schliessen des "Mein Konto"-Popups (Backdrop-Klick, [data-modal-
     * schliessen]) - lebt AUSSERHALB von <main>, deshalb NICHT Teil von
     * initInhalt() (siehe deren Kopfkommentar: wiederholte Aufrufe binden
     * dort gefahrlos an <main>-gebundene Elemente, weil das automatische
     * Neuladen NUR <main> ersetzt). Ein erneutes Verdrahten hier wuerde bei
     * jedem automatischen Neuladen einen weiteren Listener auf demselben,
     * nie ausgetauschten Popup anhaeufen - deshalb einmalig in
     * DOMContentLoaded aufgerufen, wie initTheme().
     */
    function initEigenesKontoModal() {
        var modal = document.getElementById('fm-eigenes-konto-modal');
        if (!modal) {
            return;
        }

        // Bug gefunden 2026-09-06 beim Testen der Zwei-Faktor-Einrichtung:
        // .fm-ek-zurueck-Felder wurden bislang NUR beim Oeffnen per Klick
        // befuellt (initModalOeffner()) - ein vom SERVER schon offen
        // gerendertes Popup (kontoOffen=true, z.B. nach einem Fehler oder
        // mitten im mehrstufigen Zwei-Faktor-Ablauf) lief nie durch diesen
        // Klick-Pfad. Jede weitere Aktion AUS diesem wieder geoeffneten
        // Popup heraus (falscher Code erneut absenden, naechster Schritt)
        // schickte deshalb ein leeres "zurueck" und landete auf index.php
        // statt auf der Seite, von der aus alles begann.
        if (!modal.hasAttribute('hidden')) {
            Array.prototype.forEach.call(modal.querySelectorAll('.fm-ek-zurueck'), function (zurueckFeld) {
                zurueckFeld.value = window.location.pathname + window.location.search;
            });
        }

        // Einmal je Popup-Element: seiteAusHtml() ruft diese Funktion nach
        // jedem Tausch, das getauschte Popup ist dann ein neues Element.
        if (modal.dataset.fmKontoVerdrahtet) {
            return;
        }
        modal.dataset.fmKontoVerdrahtet = '1';

        modal.addEventListener('click', function (ev) {
            if (ev.target === modal) {
                schliesseModal(modal);
            }
        });
        Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (schliessenKnopf) {
            schliessenKnopf.addEventListener('click', function () {
                schliesseModal(modal);
            });
        });
    }

    /**
     * Oeffnet eine Loeschabfrage der Vorlage E (FM\Ui\Popup::loeschabfrage)
     * fuer die Tabellenzeile des Knopfs: Name fett in die Frage, Anzahlen
     * fuer die Folgen aus data-pop-zahlen (vom Server beim Rendern gezaehlt).
     */
    function loeschabfrageOeffnen(modal, knopf, name) {
        var zahlen = {};
        try { zahlen = JSON.parse(knopf.getAttribute('data-pop-zahlen') || '{}'); } catch (e) { zahlen = {}; }
        if (window.FMPopup) {
            window.FMPopup.loeschabfrageFuellen(modal, { name: name || '', zahlen: zahlen });
        }
        modal.removeAttribute('hidden');
    }

    /**
     * Schliesst ein .fm-modal-overlay - IMMER moeglich, auch waehrend einer
     * laufenden Zwei-Faktor-Einrichtung im "Mein Konto"-Popup (Nutzerwunsch
     * 2026-09-06). "Mein Konto" ist serverseitig gerendert (Schritte,
     * Meldungen); ein reines hidden zeigte diesen Stand beim naechsten
     * Oeffnen wieder. Bis 2026-09-30 lud Schliessen deshalb die ganze Seite
     * neu - sichtbar als "Zucken" (Nutzerwunsch: nirgends mehr). Jetzt holt
     * es den Ausgangszustand still im Hintergrund und tauscht nur das Popup
     * aus, solange es noch zu ist. Den Flash hat FM\Session::takeFlash()
     * beim Aufbau der Seite bereits geloescht - die Anfrage liefert den
     * Ausgangszustand.
     */
    function schliesseModal(modal) {
        modal.setAttribute('hidden', 'hidden');
        if (modal.id !== 'fm-eigenes-konto-modal') {
            return;
        }
        fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) {
                return (r.ok && !r.redirected) ? r.text() : null;
            })
            .then(function (html) {
                var aktuell = document.getElementById('fm-eigenes-konto-modal');
                // Inzwischen wieder geoeffnet: dann nichts unter der Hand
                // austauschen.
                if (html !== null && aktuell && aktuell.hasAttribute('hidden')) {
                    seiteAusHtml(html, false);
                }
            })
            .catch(function () {
                // Ohne frischen Stand zeigt das Popup beim naechsten Oeffnen
                // den letzten - kein Grund, die Seite neu zu laden.
            });
    }

    // Eine Formularzeile ist ein <label> ueber die volle Breite: ein Klick in
    // die leere Flaeche rechts schaltete den Schalter darin um. Nur Text und
    // Steuerelement selbst sollen wirken, die leere Flaeche nicht.
    document.addEventListener('click', function (ev) {
        var t = ev.target;
        if (t && t.matches && (t.matches('label.fm-form-label') || t.matches('label.fm-form-label > .fm-form-control'))) {
            ev.preventDefault();
        }
    }, true);

    /**
     * Checkbox "unbegrenzt" neben einer Grenze oder Frist (FM\Ui\Grenzfeld):
     * sperrt das Feld und zeigt den Warnhinweis.
     */
    function initGrenzfelder() {
        // Einmalig am Dokument: Nach dem Speichern wird <main> getauscht.
        function anwenden(haken) {
            var box = haken.closest('.fm-grenzfeld');
            Array.prototype.forEach.call(box.querySelectorAll('input[type="number"], select'), function (f) {
                f.disabled = haken.checked;
            });
            box.querySelector('.fm-grenz-warnung').hidden = !haken.checked;
        }
        document.addEventListener('change', function (ev) {
            var haken = ev.target;
            if (!haken.hasAttribute || !haken.hasAttribute('data-grenze-unbegrenzt')) {
                return;
            }
            anwenden(haken);
            // data-grenze-zieht: Feinaufloesung unbegrenzt macht auch die
            // Grobaufloesung unbegrenzt, und umgekehrt beim Abwaehlen.
            Array.prototype.forEach.call(haken.form.querySelectorAll('[data-grenze-zieht]'), function (quelle) {
                var ziel = haken.form.elements[quelle.getAttribute('data-grenze-zieht') + '_unbegrenzt'];
                if (haken === quelle && quelle.checked && !ziel.checked) {
                    ziel.checked = true;
                    anwenden(ziel);
                } else if (haken === ziel && !ziel.checked && quelle.checked) {
                    quelle.checked = false;
                    anwenden(quelle);
                }
            });
            if (!haken.checked) {
                haken.closest('.fm-grenzfeld').querySelector('input[type="number"]').focus();
            }
        });
    }

    /**
     * Menue-Knopf der Kopfzeile bis 1080 px (Entwurf 2026-10-18, Punkt 8):
     * klappt Menue und Nutzerbereich auf und zu. Zu bei Klick daneben, bei
     * Escape und nach der Wahl eines Menuepunkts. Der Kopf liegt ausserhalb
     * von <main>, einmal zu binden genuegt.
     */
    function initKopfMenue() {
        var knopf = document.querySelector('.fm-head-menue-knopf');
        var menue = document.getElementById('fm-head-menue');
        if (!knopf || !menue) {
            return;
        }
        function setzen(offen) {
            menue.classList.toggle('fm-offen', offen);
            knopf.setAttribute('aria-expanded', offen ? 'true' : 'false');
        }
        knopf.addEventListener('click', function (ev) {
            ev.stopPropagation();
            setzen(!menue.classList.contains('fm-offen'));
        });
        document.addEventListener('click', function (ev) {
            if (!menue.classList.contains('fm-offen')) {
                return;
            }
            if (!menue.contains(ev.target) || (ev.target.closest && ev.target.closest('.fm-nav-item'))) {
                setzen(false);
            }
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && menue.classList.contains('fm-offen')) {
                setzen(false);
                knopf.focus();
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        initKopfMenue();
        initGrenzfelder();
        initTheme();
        initFormularScrollErhalt();
        initEigenesKontoModal();
        initPopupFormulare();
        // Fuer Seitenskripte, die nach einer Aktion bisher neu luden.
        window.FMSeite = { aktualisieren: seiteAktualisieren };
        // Einmalig, NICHT in initInhalt(): der Streifen "Neue Bausteindaten"
        // liegt ausserhalb von <main> und ueberlebt den Auto-Reload - siehe
        // initElementBanner().
        initElementBanner();
        initInhalt();
        // Einmalig, nicht Teil von initInhalt() - siehe dort. Sucht das
        // Popup bei jedem Tastendruck frisch (statt sich eine Referenz zu
        // merken), weil ein Fragment-Tausch das Element durch ein neues
        // ersetzt - eine gemerkte Referenz zeigte sonst nach dem ersten
        // Auto-Reload ins Leere und ein zweiter Listener wuerde sich bei
        // jedem Tausch dazugesellen.
        document.addEventListener('keydown', function (ev) {
            if (ev.key !== 'Escape') {
                return;
            }
            // Generisch ueber ALLE Popups dieser Art (Meldungen-Detail,
            // Nutzer bearbeiten/loeschen, Mein Konto) - dieselbe Schliessen-
            // Funktion wie bei X/Hintergrund-Klick, statt fuer jedes neue
            // Popup eine eigene ID hier einzutragen. schliesseModal()
            // verweigert von selbst, wenn ein Zwei-Faktor-Schritt aktiv ist.
            // Ausnahme: data-modal-gesperrt (Update-Lauf) schliesst nur der
            // eigene OK-Knopf, data-modal-nur-kreuz nur das Kreuz.
            Array.prototype.forEach.call(document.querySelectorAll('.fm-modal-overlay'), function (modal) {
                if (modal.hasAttribute('data-modal-gesperrt') || modal.hasAttribute('data-modal-nur-kreuz')) {
                    return;
                }
                if (!modal.hasAttribute('hidden')) {
                    schliesseModal(modal);
                }
            });
        });
        if (window.FMKarte) {
            window.FMKarte.init();
        }
        planeAutoReload();
    });
})();
