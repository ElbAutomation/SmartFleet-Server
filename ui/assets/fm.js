(function () {
    'use strict';

    var THEME_COOKIE = 'fm_theme';

    var THEME_MAX_AGE = 31536000;

    function setCookie(name, value, maxAge) {
        document.cookie = name + '=' + value + '; path=/; max-age=' + maxAge + '; SameSite=Lax';
    }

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

        window.addEventListener('load', function () {
            window.scrollTo(0, y);
        });
    }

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

                window.dispatchEvent(new Event('resize'));
            });
        });
    }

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

    var AUTO_RELOAD_MS = 15000;
    var reloadTimer = null;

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

    function aktualisiereInhalt() {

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
                if (html !== null) {
                    ersetzeMainAusHtml(html);
                }
                planeAutoReload();
            })
            .catch(function () {
                planeAutoReload();
            });
    }

    function ersetzeMainAusHtml(html) {
        var fremdesMain = new DOMParser().parseFromString(html, 'text/html')
            .querySelector('main.fm-main');
        var altesMain = document.querySelector('main.fm-main');
        if (!fremdesMain || !altesMain) {
            return false;
        }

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

        if (window.FMPopup) {
            Array.prototype.forEach.call(document.querySelectorAll('.fm-modal-overlay:not([hidden]) .fm-modal-karte'), function (k) {
                window.FMPopup.schnappschuss(k);
                window.FMPopup.auswerten(k);
            });
        }
        return true;
    }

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

            daten = new FormData(form);
            if (knopf && knopf.name) {
                daten.append(knopf.name, knopf.value);
            }
        }

        var mitMain = !!form.closest('main.fm-main');
        fetch(form.action, { method: 'POST', body: daten, credentials: 'same-origin' })
            .then(function (r) {
                if (!r.ok) {
                    throw new Error('http ' + r.status);
                }
                if (!window.FMPopup.gleicheSeite(r.url, window.location.href)) {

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

                delete form.dataset.fmSendet;
                form.setAttribute('data-voll-laden', '');
                if (form.requestSubmit) {
                    form.requestSubmit(knopf || undefined);
                } else {
                    HTMLFormElement.prototype.submit.call(form);
                }
            });
    }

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

            try {
                sessionStorage.removeItem('fm-scroll-restore');
            } catch (e) {

            }
            sendePopupFormular(form, ev.submitter || null);
        });
    }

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

    function sichereDevicebaumZustand() {
        var knoepfe = document.querySelectorAll('#fm-devicebaum .fm-devicebaum-toggle');
        return Array.prototype.map.call(knoepfe, function (btn) {
            return btn.getAttribute('aria-expanded') === 'true';
        });
    }

    function stelleDevicebaumZustandWiederHer(zustand) {
        if (!zustand || !zustand.length) {
            return;
        }
        var knoepfe = document.querySelectorAll('#fm-devicebaum .fm-devicebaum-toggle');

        for (var i = 0; i < zustand.length && i < knoepfe.length; i++) {
            var istOffen = knoepfe[i].getAttribute('aria-expanded') === 'true';
            if (zustand[i] !== istOffen) {
                knoepfe[i].click();
            }
        }
    }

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

    function initCharts() {
        if (typeof window.FMCharts === 'undefined') {
            return;
        }

        var el = document.getElementById('fm-uebersicht-gauges');
        if (el) {
            var daten = null;
            try {
                daten = JSON.parse(el.textContent);
            } catch (e) {  }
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

        var elVerlauf = document.getElementById('fm-uebersicht-verlauf');
        if (elVerlauf) {
            var verlauf = null;
            try {
                verlauf = JSON.parse(elVerlauf.textContent);
            } catch (e) {  }
            if (Array.isArray(verlauf)) {
                verlauf.forEach(function (k) {
                    window.FMCharts.verlaufMini(k.dom, k.serien);
                });
            }
        }
    }

    function aktualisiereBreadcrumbReiter(ziel, label) {
        var breadcrumb = document.querySelector('.fm-breadcrumb');
        if (!breadcrumb) {
            return;
        }

        var vorhanden = breadcrumb.querySelector('.fm-breadcrumb-current');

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

    function initCopyButtons() {
        var knoepfe = document.querySelectorAll('[data-copy-target]');
        if (!knoepfe.length) {
            return;
        }
        Array.prototype.forEach.call(knoepfe, function (knopf) {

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

                }
                document.body.removeChild(feld);
            }

            knopf.addEventListener('click', function () {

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

    function initDeviceTree() {
        var tabelle = document.getElementById('fm-devicebaum');
        if (!tabelle) {
            return;
        }
        tabelle.addEventListener('click', function (ev) {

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

    function initSortableTables() {
        var tabellen = document.querySelectorAll('table.fm-table');
        Array.prototype.forEach.call(tabellen, function (tabelle) {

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

    function sendeFormularPerFetch(form) {
        var eigeneSeite = window.location.pathname.split('/').pop();
        fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin' })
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
                    planeAutoReload();
                } else {
                    window.location.reload();
                }
            })
            .catch(function () {

                HTMLFormElement.prototype.submit.call(form);
            });
    }

    function initAktionsFormulare() {
        Array.prototype.forEach.call(document.querySelectorAll('form[action="action.php"]'), function (form) {
            form.addEventListener('submit', function (ev) {
                ev.preventDefault();
                sendeFormularPerFetch(form);
            });
        });
    }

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

    window.FMLokaleZeit = function () { initLocalTime(); };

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

        Array.prototype.forEach.call(document.querySelectorAll('[data-utc-title-ts]'), function (el) {
            var sekunden = parseInt(el.getAttribute('data-utc-title-ts'), 10);
            var vorlage = el.getAttribute('data-utc-title');
            if (isNaN(sekunden) || vorlage === null) {
                return;
            }
            el.setAttribute('title', vorlage.replace('{zeit}', formatiert(sekunden, false)));
        });

        var versatz = String(-new Date().getTimezoneOffset());
        Array.prototype.forEach.call(document.querySelectorAll('input[data-tz-offset]'), function (el) {
            el.value = versatz;
        });
    }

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

    function schliessenSymbol() {
        var tpl = document.getElementById('fm-icon-x');
        return tpl ? tpl.innerHTML : '&times;';
    }

    function initDismissableBanners() {
        var banner = document.querySelectorAll('.fm-banner');
        Array.prototype.forEach.call(banner, function (b) {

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

    function initClickableRows() {
        var zeilen = document.querySelectorAll('tr[data-row-href]');
        Array.prototype.forEach.call(zeilen, function (zeile) {

            if (zeile.getAttribute('data-klick-gebunden') === '1') {
                return;
            }
            zeile.setAttribute('data-klick-gebunden', '1');
            zeile.addEventListener('click', function (ev) {
                if (ev.target.closest('a, button, input, select, textarea')) {
                    return;
                }

                var ziel = zeile.getAttribute('data-row-href');
                if (zeile.getAttribute('data-row-target') === '_blank') {
                    window.open(ziel, '_blank', 'noopener');
                    return;
                }
                window.location.href = ziel;
            });
        });
    }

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

            knopfElement.onclick = function () {
                schliessen();
                echterKnopf.click();
            };
        }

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

        function standortRollenFeldEinrichten(praefix) {
            var feldRolleModus = document.getElementById(praefix + '-rolle-modus');
            var feldRolleZeile = document.getElementById(praefix + '-rolle-zeile');
            var feldRolle = document.getElementById(praefix + '-rolle');
            var feldRolleVersteckt = document.getElementById(praefix + '-rolle-versteckt');
            var standortBox = document.getElementById(praefix + '-standort-rollen');
            var standortZeilenBox = document.getElementById(praefix + '-standort-zeilen');
            var standortSucheFeld = document.getElementById(praefix + '-standort-suche');
            var standortVorschlaegeBox = document.getElementById(praefix + '-standort-vorschlaege');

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

            function standortZeileErzeugen(siteId, siteName, rolle) {
                var zeile = document.createElement('div');
                zeile.className = 'fm-form-label fm-nb-standort-zeile';
                zeile.setAttribute('data-site-id', siteId);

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

            if (standortSucheFeld && standortVorschlaegeBox && standortZeilenBox) {
                var STANDORT_TREFFER_DECKEL = 20;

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

                        hinweis.textContent = (standortSucheFeld.getAttribute('data-weitere') || '%d').replace('%d', String(gesamtTreffer - treffer));
                        standortVorschlaegeBox.appendChild(hinweis);
                    }
                    standortVorschlaegeBox.hidden = (gesamtTreffer === 0);
                }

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

                    feldName.readOnly = istRemoteSupport;
                    feldEmail.readOnly = istRemoteSupport;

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

                    var loeschenImFuss = document.getElementById('fm-nb-loeschen');
                    if (loeschenImFuss) {
                        loeschenImFuss.hidden = istRemoteSupport;
                        loeschenImFuss.setAttribute('data-nutzer-id', knopf.getAttribute('data-nutzer-id') || '');
                        loeschenImFuss.setAttribute('data-nutzer-email', knopf.getAttribute('data-nutzer-email') || '');
                    }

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

            Array.prototype.forEach.call(tabelle.querySelectorAll('[data-ms-bearbeiten]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    feldMsno.value = knopf.getAttribute('data-ms-msno') || '';
                    feldName.value = knopf.getAttribute('data-ms-name') || '';
                    if (knopfReset) {
                        knopfReset.dataset.nameSync = knopf.getAttribute('data-ms-name-sync') || '';
                    }

                    var werte = { name: 'data-ms-name-sync', typ: 'data-ms-typ', serial: 'data-ms-serial', firmware: 'data-ms-firmware' };
                    Object.keys(werte).forEach(function (w) {
                        var ziel = bearbeitenModal.querySelector('[data-ms-wert="' + w + '"]');
                        if (ziel) { ziel.textContent = knopf.getAttribute(werte[w]) || '-'; }
                    });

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

            if (knopfReset) {
                knopfReset.addEventListener('click', function () {
                    feldName.value = knopfReset.dataset.nameSync || '';
                    feldName.focus();
                });
            }
        }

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

            if (knopfReset) {
                knopfReset.addEventListener('click', function () {
                    feldName.value = knopfReset.dataset.nameSync || '';
                    feldName.focus();
                });
            }
        }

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

    function initEigenesKontoModal() {
        var modal = document.getElementById('fm-eigenes-konto-modal');
        if (!modal) {
            return;
        }

        if (!modal.hasAttribute('hidden')) {
            Array.prototype.forEach.call(modal.querySelectorAll('.fm-ek-zurueck'), function (zurueckFeld) {
                zurueckFeld.value = window.location.pathname + window.location.search;
            });
        }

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

    function loeschabfrageOeffnen(modal, knopf, name) {
        var zahlen = {};
        try { zahlen = JSON.parse(knopf.getAttribute('data-pop-zahlen') || '{}'); } catch (e) { zahlen = {}; }
        if (window.FMPopup) {
            window.FMPopup.loeschabfrageFuellen(modal, { name: name || '', zahlen: zahlen });
        }
        modal.removeAttribute('hidden');
    }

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

                if (html !== null && aktuell && aktuell.hasAttribute('hidden')) {
                    seiteAusHtml(html, false);
                }
            })
            .catch(function () {

            });
    }

    document.addEventListener('click', function (ev) {
        var t = ev.target;
        if (t && t.matches && (t.matches('label.fm-form-label') || t.matches('label.fm-form-label > .fm-form-control'))) {
            ev.preventDefault();
        }
    }, true);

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
        initTheme();
        initFormularScrollErhalt();
        initEigenesKontoModal();
        initPopupFormulare();

        window.FMSeite = { aktualisieren: seiteAktualisieren };

        initElementBanner();
        initInhalt();

        document.addEventListener('keydown', function (ev) {
            if (ev.key !== 'Escape') {
                return;
            }

            Array.prototype.forEach.call(document.querySelectorAll('.fm-modal-overlay'), function (modal) {
                if (modal.hasAttribute('data-modal-gesperrt')) {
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
