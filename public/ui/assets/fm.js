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
     * Reiter innerhalb einer Seite: Buttons mit [data-tab] schalten die
     * Sichtbarkeit von Elementen mit passender [data-tabpanel] um. Rein
     * clientseitig, laedt nichts nach - fuer das Nachladen von Werten gibt
     * es initLiveReload().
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
            });
        });
    }

    /**
     * Laedt Live-Werte periodisch nach, ohne die Seite neu zu laden. Der
     * Endpunkt liefert JSON; welche Felder es gibt, entscheidet die Seite
     * ueber [data-live] am jeweiligen Element (Feldname als Wert).
     */
    function initLiveReload() {
        var container = document.querySelector('[data-live-url]');
        if (!container) {
            return;
        }
        var url = container.getAttribute('data-live-url');

        function tick() {
            fetch(url, { credentials: 'same-origin' })
                .then(function (r) {
                    return r.ok ? r.json() : null;
                })
                .then(function (daten) {
                    if (!daten) {
                        return;
                    }
                    var felder = container.querySelectorAll('[data-live]');
                    Array.prototype.forEach.call(felder, function (el) {
                        var pfad = el.getAttribute('data-live').split('.');
                        var wert = daten;
                        for (var i = 0; i < pfad.length; i++) {
                            if (wert === null || typeof wert !== 'object') {
                                wert = undefined;
                                break;
                            }
                            wert = wert[pfad[i]];
                        }
                        if (wert !== undefined) {
                            el.textContent = wert;
                        }
                    });
                })
                .catch(function () {
                    // Ein fehlgeschlagener Nachladeversuch ist kein Fehler,
                    // der den Partner unterbrechen sollte - die naechste
                    // Runde probiert es erneut.
                });
        }

        tick();
        setInterval(tick, 30000);
    }

    document.addEventListener('DOMContentLoaded', function () {
        initTheme();
        initTabs();
        initLiveReload();
    });
})();
