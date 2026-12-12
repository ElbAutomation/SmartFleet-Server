// Reiter "Updates" (Spec 2026-09-28-server-updates, Abschnitt 7): Upload in
// Stuecken zu 1 MB, Antreiben der Update-Schritte, Zeitfenster in Ortszeit.
(function () {
    'use strict';

    var NACH_AENDERUNG = ['kopieren', 'migrieren', 'abschluss'];
    // Die acht Schritte eines Laufs in ihrer Reihenfolge (update.schritt.*).
    var SCHRITTE = ['laden', 'pruefen', 'entpacken', 'sichern', 'wartung', 'kopieren', 'migrieren', 'abschluss'];

    // Zustand je Schritt fuer die Schrittliste im Popup (Popup-Redesign):
    // 'fertig' davor, 'aktiv' der laufende, 'fehler' der gescheiterte, ''
    // danach.
    function schrittStand(z) {
        var aktuell = -1, fehler = false;
        if (z) {
            if (z.schritt === 'fertig') { aktuell = SCHRITTE.length; }
            else if (z.schritt === 'fehler' || z.schritt === 'zurueckgespielt') { aktuell = SCHRITTE.indexOf(z.fehler_schritt); fehler = true; }
            else { aktuell = SCHRITTE.indexOf(z.schritt); }
        }
        return SCHRITTE.map(function (s, i) {
            if (aktuell < 0) { return ''; }
            if (i < aktuell) { return 'fertig'; }
            if (i === aktuell) { return fehler ? 'fehler' : 'aktiv'; }
            return '';
        });
    }

    // Kasten mit dem Laufstand auf der Seite: nur solange ein Lauf ansteht
    // oder eine Handlung verlangt. Ein abgeschlossener oder erledigter Lauf
    // ist ein alter Stand - sein Ergebnis hat das Popup gezeigt, und beim
    // Neuladen bleibt er verborgen (Nutzerwunsch 2026-09-28).
    function laufAnzeige(u) {
        var z = u.zustand;
        if (!z) {
            return { sichtbar: false, fortsetzen: false, zurueck: false };
        }
        // Wiederherstellen nur, wenn niemand antreibt (Wartungsflag
        // verfallen) oder der Rueckfall selbst gescheitert ist - nie
        // parallel zum eigenen Lauf.
        var zurueck = (u.laeuft && NACH_AENDERUNG.indexOf(z.schritt) >= 0 && !u.wartung_aktiv)
            || (z.schritt === 'fehler' && NACH_AENDERUNG.indexOf(z.fehler_schritt) >= 0);
        return { sichtbar: !!(u.laeuft || zurueck), fortsetzen: !!u.laeuft, zurueck: !!zurueck };
    }

    // Zeitfenster: vier feste Sechs-Stunden-Fenster in Ortszeit, gespeichert
    // in UTC (Nutzerwunsch 2026-09-28). versatz = Minuten, die zu UTC addiert
    // die Ortszeit ergeben (-Date.getTimezoneOffset()).
    var FENSTER = [0, 6, 12, 18];

    function zweistellig(n) { return ('0' + n).slice(-2); }

    function hhmm(minuten) {
        var m = ((minuten % 1440) + 1440) % 1440;
        return zweistellig(Math.floor(m / 60)) + ':' + zweistellig(m % 60);
    }

    function fensterUtc(stundeOrt, versatz) {
        var von = stundeOrt * 60 - versatz;
        return hhmm(von) + '-' + hhmm(von + 360);
    }

    function fensterMinuten(utc) {
        var m = /^(\d\d):(\d\d)-(\d\d):(\d\d)$/.exec(utc || '');
        if (!m) {
            return null;
        }
        var von = +m[1] * 60 + +m[2], bis = +m[3] * 60 + +m[4];
        return { von: von, dauer: ((bis - von) % 1440 + 1440) % 1440 || 1440 };
    }

    // Stundenwert des passenden Fensters oder -1. Eine Stunde Versatz gilt
    // noch als dasselbe Fenster - sonst fiele ein im Winter gespeichertes
    // Fenster im Sommer aus der Auswahl.
    function fensterWahl(utc, versatz) {
        var f = fensterMinuten(utc);
        if (!f || f.dauer !== 360) {
            return -1;
        }
        var ort = ((f.von + versatz) % 1440 + 1440) % 1440;
        for (var i = 0; i < FENSTER.length; i++) {
            var d = Math.abs(ort - FENSTER[i] * 60);
            if (Math.min(d, 1440 - d) <= 60) {
                return FENSTER[i];
            }
        }
        return -1;
    }

    function fensterText(utc, versatz) {
        var f = fensterMinuten(utc);
        return f ? hhmm(f.von + versatz) + '–' + hhmm(f.von + f.dauer + versatz) : utc;
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { SCHRITTE: SCHRITTE, schrittStand: schrittStand, laufAnzeige: laufAnzeige, fensterUtc: fensterUtc, fensterWahl: fensterWahl, fensterText: fensterText };
    }
    if (typeof document === 'undefined') {
        return;
    }
    var wurzel = document.getElementById('fm-update');
    if (!wurzel) {
        return;
    }
    // Meldung ueber der Reiterleiste (FMMeldungOben, Layout::head()); das
    // Skript sucht sie per id, der Ort ist gleich.
    if (window.FMMeldungOben) {
        window.FMMeldungOben(document.getElementById('fm-update-meldung'));
    }
    var csrf = wurzel.getAttribute('data-csrf');
    var texte = JSON.parse(wurzel.getAttribute('data-texte') || '{}');
    var STUECK = 1048576;

    function $(id) { return document.getElementById(id); }

    function text(schluessel, arg) {
        var t = texte[schluessel] || texte['code.intern'] || '';
        return arg !== undefined ? t.replace('%s', arg) : t;
    }

    function api(aktion, daten) {
        return fetch('update-api.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ aktion: aktion, csrf: csrf, daten: daten || {} })
        }).then(function (r) {
            return r.json().catch(function () { return { ok: false, code: 'intern' }; });
        });
    }

    // Banner mit Schliessen-Kreuz; der Text steht in einem eigenen <span>.
    function banner(box, inhalt, art) {
        box.innerHTML = '';
        if (!inhalt) {
            return;
        }
        var b = document.createElement('div');
        b.className = 'fm-banner fm-banner-' + (art || 'info');
        var t = document.createElement('span');
        t.textContent = inhalt;
        b.appendChild(t);
        var knopf = document.createElement('button');
        knopf.type = 'button';
        knopf.className = 'fm-banner-close';
        knopf.setAttribute('aria-label', text('meldung_schliessen'));
        var tpl = document.getElementById('fm-icon-x');
        knopf.innerHTML = tpl ? tpl.innerHTML : '';
        knopf.addEventListener('click', function () { b.remove(); });
        b.appendChild(knopf);
        box.appendChild(b);
    }

    function meldung(inhalt, art) {
        banner($('fm-update-meldung'), inhalt, art);
        if (inhalt) {
            $('fm-update-meldung').scrollIntoView({ block: 'nearest' });
        }
    }

    function fehler(r) {
        var c = (r && r.code) ? r.code : 'intern';
        meldung(text('code.' + c, r && r.arg ? r.arg : undefined), 'danger');
    }

    // ---------------------------------------------------------- Lauf

    function schrittText(z) {
        var s = z.schritt;
        return (s === 'fehler' || s === 'zurueckgespielt') ? text('schritt.' + s, z.fehler) : text('schritt.' + s);
    }

    function anteil(z) {
        if (z.schritt === 'fertig') {
            return 1;
        }
        return typeof z.fortschritt === 'number' ? z.fortschritt : 0;
    }

    function zeigeLauf(u) {
        var z = u.zustand;
        var a = laufAnzeige(u);
        $('fm-update-lauf').hidden = !a.sichtbar;
        $('fm-update-protokoll').hidden = !(z && z.log) || u.laeuft;
        if (!a.sichtbar) {
            return;
        }
        $('fm-update-lauf-text').textContent = text('fortschritt', z.ziel_v || '') + ': ' + schrittText(z);
        $('fm-update-balken').style.width = Math.round(anteil(z) * 100) + '%';
        $('fm-update-fortsetzen').hidden = !a.fortsetzen;
        $('fm-update-zurueck').hidden = !a.zurueck;
    }

    // ---------------------------------------------------------- Popup

    var logAb = 0;

    function popupOeffnen(version) {
        logAb = 0;
        $('fm-update-log').textContent = '';
        $('fm-update-modal-titel').textContent = text('fortschritt', version || '');
        $('fm-update-modal-schritt').textContent = '';
        $('fm-update-modal-balken').style.width = '0%';
        schrittlisteSetzen(null);
        banner($('fm-update-modal-meldung'), '');
        $('fm-update-ok').disabled = true;
        $('fm-update-modal').hidden = false;
    }

    function popupSchliessen() {
        $('fm-update-modal').hidden = true;
    }

    // Neues Stueck des Protokolls anhaengen. Ist der Stand kleiner als der
    // gemerkte, hat ein neuer Lauf die Datei ersetzt: von vorn lesen.
    function logAnhaengen(log) {
        if (!log) {
            return;
        }
        var pre = $('fm-update-log');
        if (log.bis < logAb) {
            pre.textContent = '';
            logAb = 0;
            return;
        }
        if (log.text) {
            var unten = pre.scrollHeight - pre.scrollTop - pre.clientHeight < 24;
            pre.appendChild(document.createTextNode(log.text));
            if (unten) {
                pre.scrollTop = pre.scrollHeight;
            }
        }
        logAb = log.bis;
    }

    // Schrittliste und Prozent im Popup (Popup-Redesign).
    function schrittlisteSetzen(z) {
        var stand = schrittStand(z);
        SCHRITTE.forEach(function (s, i) {
            var li = document.querySelector('#fm-update-modal [data-schritt="' + s + '"]');
            if (li) { li.className = stand[i]; }
        });
        var p = $('fm-update-modal-prozent');
        if (p) { p.textContent = z ? Math.round(anteil(z) * 100) + ' %' : ''; }
    }

    function popupStand(u) {
        var z = u.zustand;
        logAnhaengen(u.log);
        if (!z) {
            return;
        }
        schrittlisteSetzen(z);
        if (z.ziel_v) {
            $('fm-update-modal-titel').textContent = text('fortschritt', z.ziel_v);
        }
        $('fm-update-modal-schritt').textContent = schrittText(z);
        $('fm-update-modal-balken').style.width = Math.round(anteil(z) * 100) + '%';
    }

    function popupEnde(u, r) {
        var z = u ? u.zustand : null;
        if (z) { schrittlisteSetzen(z); }
        if (r) {
            var c = r.code || 'intern';
            banner($('fm-update-modal-meldung'), text('code.' + c, r.arg), 'danger');
        } else if (z && z.schritt === 'fertig') {
            banner($('fm-update-modal-meldung'), (z.geaendert && z.geaendert.length)
                ? text('schritt.fertig') + ' ' + text('geaendert', String(z.geaendert.length))
                : text('schritt.fertig'), (z.geaendert && z.geaendert.length) ? 'warn' : 'ok');
        } else if (z) {
            banner($('fm-update-modal-meldung'), schrittText(z), 'danger');
        }
        $('fm-update-ok').disabled = false;
        $('fm-update-ok').focus();
    }

    function antreiben() {
        api('schritt', { log_ab: logAb }).then(function (r) {
            if (!r.ok) {
                popupEnde(null, r);
                return;
            }
            popupStand(r.data);
            zeigeLauf(r.data);
            if (r.data.laeuft) {
                window.setTimeout(antreiben, 300);
            } else {
                // Rest des Protokolls holen, dann das Ergebnis zeigen.
                api('status', { log_ab: logAb }).then(function (r2) {
                    if (r2.ok) {
                        logAnhaengen(r2.data.log);
                    }
                    popupEnde(r.data, null);
                }).catch(function () {
                    popupEnde(r.data, null);
                });
            }
        }).catch(function () {
            window.setTimeout(antreiben, 3000);
        });
    }

    // ---------------------------------------------------------- Upload

    function hex(puffer) {
        return Array.prototype.map.call(new Uint8Array(puffer), function (b) {
            return ('0' + b.toString(16)).slice(-2);
        }).join('');
    }

    function base64(puffer) {
        var s = '';
        var a = new Uint8Array(puffer);
        for (var i = 0; i < a.length; i += 32768) {
            s += String.fromCharCode.apply(null, a.subarray(i, i + 32768));
        }
        return btoa(s);
    }

    // Geprueftes Paket: Kasten mit Dateiname und Haken statt Upload-Flaeche,
    // darunter Installieren und Abbrechen (Nutzerwunsch 2026-09-28).
    function zeigeBereit(upload) {
        $('fm-update-bereit-name').textContent = upload ? upload.name : '';
        $('fm-update-bereit-version').textContent = upload ? text('paket_version', upload.v) : '';
        $('fm-update-bereit').setAttribute('data-v', upload ? upload.v : '');
        $('fm-update-dropzone').hidden = !!upload;
        $('fm-update-bereit').hidden = !upload;
        $('fm-update-installieren').hidden = !upload;
        $('fm-update-abbrechen').hidden = !upload;
    }

    function hochladen(datei) {
        var balkenBox = $('fm-update-upload');
        var balken = balkenBox.querySelector('.fm-fortschritt-balken');
        zeigeBereit(null);
        meldung('');
        balkenBox.hidden = false;
        balken.style.width = '0%';
        datei.arrayBuffer().then(function (puffer) {
            return crypto.subtle.digest('SHA-256', puffer).then(function (h) {
                return api('upload_init', { groesse: puffer.byteLength, sha256: hex(h), name: datei.name }).then(function (r) {
                    if (!r.ok) {
                        throw r;
                    }
                    var offset = 0;
                    function weiter() {
                        if (offset >= puffer.byteLength) {
                            return api('upload_complete');
                        }
                        var teil = puffer.slice(offset, offset + STUECK);
                        return api('upload_chunk', { offset: offset, daten: base64(teil) }).then(function (r2) {
                            if (!r2.ok) {
                                throw r2;
                            }
                            offset += teil.byteLength;
                            balken.style.width = Math.round(offset / puffer.byteLength * 100) + '%';
                            return weiter();
                        });
                    }
                    return weiter();
                });
            });
        }).then(function (r) {
            balkenBox.hidden = true;
            if (!r.ok) {
                throw r;
            }
            meldung(text('pruefung_ok', r.data.v), 'ok');
            zeigeBereit(r.data.upload);
        }).catch(function (r) {
            balkenBox.hidden = true;
            fehler(r);
        });
    }

    // ---------------------------------------------------------- Zeitfenster

    var VERSATZ = -new Date().getTimezoneOffset();
    // Fuer beide Formulare (Server-Updates, Updates der Geraete): gespeichertes
    // UTC-Fenster in Ortszeit auswaehlen.
    function fensterAuswaehlen(auswahl, gespeichert) {
        if (!auswahl || gespeichert === null) {
            return;
        }
        var wahl = fensterWahl(gespeichert, VERSATZ);
        if (wahl >= 0) {
            auswahl.value = String(wahl);
        } else {
            // Fenster ausserhalb der vier (config.php, aelterer Stand): als
            // eigene Option, damit Speichern es nicht stillschweigend aendert.
            var o = document.createElement('option');
            o.value = 'utc:' + gespeichert;
            o.textContent = fensterText(gespeichert, VERSATZ);
            auswahl.insertBefore(o, auswahl.firstChild);
            auswahl.value = o.value;
        }
    }
    function fensterWert(auswahl) {
        var w = auswahl.value;
        return w.indexOf('utc:') === 0 ? w.slice(4) : fensterUtc(+w, VERSATZ);
    }
    var auswahl = $('fm-update-fenster');
    var zeile = document.querySelector('[data-fenster-utc]');
    fensterAuswaehlen(auswahl, zeile ? zeile.getAttribute('data-fenster-utc') : null);
    var geraeteZeile = document.querySelector('[data-geraete-fenster-utc]');
    fensterAuswaehlen($('fm-geraete-update-fenster'), geraeteZeile ? geraeteZeile.getAttribute('data-geraete-fenster-utc') : null);

    // Dieselbe Darstellung wie initLocalTime() in fm.js (dort in einer
    // eigenen IIFE, hier nicht aufrufbar); data-utc-ts bleibt stehen.
    function zeitText(ts, nurDatum) {
        var d = new Date(ts * 1000);
        var de = document.documentElement.lang === 'de';
        var tag = de ? (zweistellig(d.getDate()) + '.' + zweistellig(d.getMonth() + 1) + '.' + d.getFullYear())
                     : (d.getFullYear() + '-' + zweistellig(d.getMonth() + 1) + '-' + zweistellig(d.getDate()));
        return nurDatum ? tag : tag + ' ' + zweistellig(d.getHours()) + ':' + zweistellig(d.getMinutes());
    }

    function zeitenSetzen(wurzel) {
        Array.prototype.forEach.call(wurzel.querySelectorAll('[data-utc-ts]'), function (el) {
            el.textContent = zeitText(+el.getAttribute('data-utc-ts'), el.getAttribute('data-utc-fmt') === 'date');
        });
    }

    // "Naechste Pruefung" aus der Antwort des Speicherns.
    function zeigeTermin(u) {
        var zeile = $('fm-update-termin');
        if (!zeile) {
            return;
        }
        var ts = (u.auto && u.naechster_termin > 0) ? u.naechster_termin : 0;
        zeile.hidden = ts === 0;
        var span = zeile.querySelector('[data-utc-ts]');
        if (span && ts > 0) {
            span.setAttribute('data-utc-ts', String(ts));
            span.textContent = zeitText(ts);
        }
    }

    var form = $('fm-update-auto');
    if (form) {
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            api('einstellungen', { auto: $('fm-update-auto-an').checked, fenster: fensterWert(auswahl) })
                .then(function (r) {
                    if (r.ok) {
                        zeigeTermin(r.data);
                        meldung(text('gespeichert'), 'ok');
                    } else {
                        fehler(r);
                    }
                });
        });
    }

    // Updates der Geraete (Spec 2026-10-06, 2.1)
    var geraeteForm = $('fm-geraete-update');
    if (geraeteForm) {
        geraeteForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            api('geraete_einstellungen', { auto: $('fm-geraete-update-an').checked, fenster: fensterWert($('fm-geraete-update-fenster')) })
                .then(function (r) {
                    if (r.ok) {
                        meldung(text('gespeichert'), 'ok');
                    } else {
                        fehler(r);
                    }
                });
        });
    }

    // Installationsstatistik (Spec 2026-10-30)
    var statistikForm = $('fm-statistik');
    if (statistikForm) {
        statistikForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            api('statistik', { an: $('fm-statistik-an').checked })
                .then(function (r) {
                    if (r.ok) {
                        meldung(text('gespeichert'), 'ok');
                    } else {
                        fehler(r);
                    }
                });
        });
    }

    // ---------------------------------------------------------- Knoepfe

    var dateiFeld = $('fm-update-datei');
    $('fm-update-datei-knopf').addEventListener('click', function () { dateiFeld.click(); });
    dateiFeld.addEventListener('change', function () {
        if (dateiFeld.files.length) {
            hochladen(dateiFeld.files[0]);
        }
        dateiFeld.value = '';
    });
    var zone = $('fm-update-dropzone');
    zone.addEventListener('dragover', function (ev) { ev.preventDefault(); });
    zone.addEventListener('drop', function (ev) {
        ev.preventDefault();
        if (!dateiFeld.disabled && ev.dataTransfer.files.length) {
            hochladen(ev.dataTransfer.files[0]);
        }
    });
    $('fm-update-abbrechen').addEventListener('click', function () {
        api('upload_verwerfen').then(function (r) {
            if (!r.ok) {
                fehler(r);
                return;
            }
            meldung('');
            zeigeBereit(null);
        });
    });
    $('fm-update-installieren').addEventListener('click', function () {
        $('fm-update-installieren').hidden = true;
        $('fm-update-abbrechen').hidden = true;
        popupOeffnen($('fm-update-bereit').getAttribute('data-v'));
        api('installieren', { log_ab: 0 }).then(function (r) {
            if (!r.ok) {
                popupSchliessen();
                fehler(r);
                $('fm-update-installieren').hidden = false;
                $('fm-update-abbrechen').hidden = false;
                return;
            }
            $('fm-update-bereit').hidden = true;
            popupStand(r.data);
            zeigeLauf(r.data);
            antreiben();
        }).catch(function () {
            popupSchliessen();
            fehler(null);
            $('fm-update-installieren').hidden = false;
            $('fm-update-abbrechen').hidden = false;
        });
    });
    $('fm-update-fortsetzen').addEventListener('click', function () {
        popupOeffnen('');
        antreiben();
    });
    $('fm-update-ok').addEventListener('click', function () {
        window.location.reload();
    });
    $('fm-update-zurueck').addEventListener('click', function () {
        api('zurueckspielen').then(function (r) {
            if (!r.ok) {
                fehler(r);
                return;
            }
            zeigeLauf(r.data);
        });
    });
    var erneut = $('fm-update-erneut');
    if (erneut) {
        erneut.addEventListener('click', function () {
            api('erneut').then(function (r) {
                if (r.ok) {
                    window.location.reload();
                } else {
                    fehler(r);
                }
            });
        });
    }
    var pruefen = $('fm-update-pruefen');
    // "Jetzt pruefen": ohne Neuladen der Seite (Nutzermeldung 2026-09-28).
    // Das Symbol dreht sich, bis die Antwort da ist - mindestens eine
    // Umdrehung, sonst ist ein schneller Abruf nicht zu sehen. Danach
    // "Letzte Pruefung" direkt setzen und nur den Block der verfuegbaren
    // Versionen aus der frisch geholten Seite uebernehmen; die Stand-Tabelle
    // bleibt stehen, weil dieser Knopf in ihr sitzt.
    if (pruefen) {
        pruefen.addEventListener('click', function () {
            pruefen.disabled = true;
            pruefen.classList.add('fm-update-dreht');
            var mindestens = new Promise(function (fertig) { window.setTimeout(fertig, 700); });
            Promise.all([api('pruefen'), mindestens]).then(function (e) {
                var r = e[0];
                if (!r.ok) {
                    fehler(r);
                    return null;
                }
                var zeit = $('fm-update-letzte-pruefung');
                zeit.innerHTML = '';
                var span = document.createElement('span');
                span.setAttribute('data-utc-ts', String(r.data.letzte_pruefung));
                span.textContent = zeitText(r.data.letzte_pruefung, false);
                zeit.appendChild(span);
                var v = r.data.verfuegbar || [];
                meldung(v.length ? text('pruefung_neu', v[v.length - 1].v) : text('pruefung_keine'), v.length ? 'info' : 'ok');
                return fetch(window.location.href, { credentials: 'same-origin' }).then(function (res) {
                    return res.text();
                }).then(function (html) {
                    var neu = new DOMParser().parseFromString(html, 'text/html').getElementById('fm-update-verfuegbar');
                    var alt = $('fm-update-verfuegbar');
                    if (neu && alt) {
                        alt.innerHTML = neu.innerHTML;
                        zeitenSetzen(alt);
                    }
                });
            }).catch(function () {
                fehler(null);
            }).then(function () {
                pruefen.disabled = false;
                pruefen.classList.remove('fm-update-dreht');
            });
        });
    }

    api('status').then(function (r) {
        if (r.ok) {
            zeigeLauf(r.data);
        }
    });
})();
