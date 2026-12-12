/*
 * Reiter der Miniserver und Gateways eines Standorts (FM\Ui\MsTabs,
 * miniserver.php), zwischen beiden ein fester Trennstrich.
 *
 * Immer genau eine Reihe:
 *  1. Passt alles, stehen die Namen vollstaendig da.
 *  2. Sonst werden zuerst die laengsten Namen auf eine gemeinsame
 *     Hoechstbreite gekuerzt ("..."), kurze bleiben ganz.
 *  3. Muesste ein Reiter dafuer unter drei Buchstaben plus "..." fallen,
 *     stehen alle auf drei Buchstaben plus "...", und rechts erscheinen zwei
 *     Pfeile zum Blaettern (wie die Tabs in Chrome). Wischen geht auch.
 * Gekuerzte Reiter tragen den vollen Namen als Tooltip.
 *
 * Gemessen wird in Layout-Pixeln (offsetWidth/scrollWidth), unabhaengig von
 * Zoom und Schriftgroesse.
 */
(function () {
    'use strict';

    var kopf = document.querySelector('.fm-ms-tabs');
    if (!kopf) {
        return;
    }
    var leiste = kopf.querySelector('.fm-ms-tabs-leiste');
    var pfeile = kopf.querySelectorAll('[data-ms-blaettern]');
    var tabs = Array.prototype.slice.call(leiste.querySelectorAll('.fm-ms-tab'));
    var MIN_ZEICHEN = 3;

    function zeichen(text) {
        return Array.from ? Array.from(text) : text.split('');
    }

    function textBreite(span, text) {
        var alt = span.textContent;
        var mw = span.style.maxWidth;
        span.style.maxWidth = 'none';
        span.textContent = text;
        var w = span.scrollWidth;
        span.textContent = alt;
        span.style.maxWidth = mw;
        return w;
    }

    function pfeileStellen() {
        pfeile[0].disabled = leiste.scrollLeft <= 0;
        pfeile[1].disabled = leiste.scrollLeft + leiste.clientWidth >= leiste.scrollWidth - 1;
    }

    function aktivZeigen() {
        var an = leiste.querySelector('.fm-ms-tab-aktiv');
        if (!an) {
            return;
        }
        var rand = parseFloat(getComputedStyle(leiste).paddingRight) || 0;
        var rechts = an.offsetLeft + an.offsetWidth + rand;
        if (rechts > leiste.scrollLeft + leiste.clientWidth) {
            leiste.scrollLeft = rechts - leiste.clientWidth;
        } else if (an.offsetLeft - rand < leiste.scrollLeft) {
            leiste.scrollLeft = Math.max(0, an.offsetLeft - rand);
        }
    }

    function einpassen() {
        kopf.classList.remove('fm-ms-tabs-blaettern');
        tabs.forEach(function (t) {
            t.querySelector('.fm-ms-tab-name').style.maxWidth = 'none';
            t.removeAttribute('title');
        });
        var cs = getComputedStyle(leiste);
        var platz = leiste.clientWidth - (parseFloat(cs.paddingLeft) || 0) - (parseFloat(cs.paddingRight) || 0);
        var luecke = parseFloat(cs.columnGap) || 0;
        // Der Trennstrich vor den Gateways ist fest: Breite, Rand, eine Luecke.
        var fest = 0;
        Array.prototype.forEach.call(leiste.querySelectorAll('.fm-ms-tabs-trenner'), function (t) {
            var c = getComputedStyle(t);
            fest += t.offsetWidth + (parseFloat(c.marginLeft) || 0) + (parseFloat(c.marginRight) || 0) + luecke;
        });
        var info = tabs.map(function (t) {
            var s = t.querySelector('.fm-ms-tab-name');
            var name = s.textContent;
            var voll = s.scrollWidth;
            var z = zeichen(name);
            var min = z.length > MIN_ZEICHEN
                ? Math.min(voll, Math.ceil(textBreite(s, z.slice(0, MIN_ZEICHEN).join('') + '…')) + 1)
                : voll;
            return { t: t, s: s, name: name, voll: voll, rest: t.offsetWidth - s.offsetWidth, min: min };
        });
        function summe(kappe) {
            return info.reduce(function (a, x) {
                return a + x.rest + Math.min(x.voll, Math.max(kappe, x.min));
            }, 0) + luecke * (info.length - 1) + fest;
        }
        if (summe(Infinity) <= platz) {
            pfeileStellen();
            return;
        }
        if (summe(0) <= platz) {
            var lo = 0;
            var hi = Math.max.apply(null, info.map(function (x) { return x.voll; }));
            while (hi - lo > 0.5) {
                var mitte = (lo + hi) / 2;
                if (summe(mitte) <= platz) {
                    lo = mitte;
                } else {
                    hi = mitte;
                }
            }
            info.forEach(function (x) {
                var w = Math.min(x.voll, Math.max(Math.floor(lo), x.min));
                if (w < x.voll) {
                    x.s.style.maxWidth = w + 'px';
                    x.t.title = x.name;
                }
            });
            pfeileStellen();
            return;
        }
        info.forEach(function (x) {
            x.s.style.maxWidth = x.min + 'px';
            if (x.min < x.voll) {
                x.t.title = x.name;
            }
        });
        kopf.classList.add('fm-ms-tabs-blaettern');
        aktivZeigen();
        pfeileStellen();
    }

    // Der Reiter der Seite wechselt ohne Neuladen (fm.js, replaceState auf
    // ?tab=) - die Links auf die anderen Geraete ziehen ihn mit.
    function linksNachziehen() {
        var tab = new URLSearchParams(window.location.search).get('tab');
        tabs.forEach(function (a) {
            var url = new URL(a.getAttribute('href'), window.location.href);
            if (tab && tab !== 'uebersicht') {
                url.searchParams.set('tab', tab);
            } else {
                url.searchParams.delete('tab');
            }
            a.setAttribute('href', url.pathname.split('/').pop() + url.search);
        });
    }

    Array.prototype.forEach.call(pfeile, function (b) {
        b.addEventListener('click', function () {
            var richtung = parseInt(b.getAttribute('data-ms-blaettern'), 10);
            leiste.scrollBy({ left: richtung * leiste.clientWidth * 0.8, behavior: 'smooth' });
        });
    });
    leiste.addEventListener('scroll', pfeileStellen, { passive: true });
    document.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('[data-tab]')) {
            linksNachziehen();
        }
    });

    var breite = -1;
    function beiGroesse() {
        if (leiste.clientWidth !== breite) {
            einpassen();
            breite = leiste.clientWidth;
        }
    }
    if (window.ResizeObserver) {
        new ResizeObserver(beiGroesse).observe(kopf);
    } else {
        window.addEventListener('resize', beiGroesse);
    }
    einpassen();
    breite = leiste.clientWidth;
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(function () { einpassen(); breite = leiste.clientWidth; });
    }
})();
