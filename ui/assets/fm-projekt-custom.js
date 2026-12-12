// Eigene Projektdateien (Reiter "Projekt", miniserver.php): Drag&Drop +
// Dateiauswahl im Upload-Popup, clientseitiges SHA-256, chunk-weises
// Hochladen ueber die sitzungsauthentifizierten Endpunkte
// projekt-custom-{init,chunk,complete}.php, sowie das fetch-gesteuerte
// Auschecken (sperrt UND laedt herunter, ohne die Seite neu zu laden -
// Nutzerwunsch 2026-09-13). Eigene Datei statt Teil von fm.js - dasselbe
// Prinzip wie fm-tunnel.js (ein fokussiertes Thema, das crypto.subtle
// braucht).
(function () {
    'use strict';

    var CHUNK_SIZE = 1048576;
    var ENDUNGEN = ['.loxone', '.loxplan', '.lxplan'];

    function endungErlaubt(name) {
        var n = name.toLowerCase();
        for (var i = 0; i < ENDUNGEN.length; i++) {
            if (n.slice(-ENDUNGEN[i].length) === ENDUNGEN[i]) {
                return true;
            }
        }
        return false;
    }

    function bytesToHex(bytes) {
        var hex = '';
        for (var i = 0; i < bytes.length; i++) {
            var h = bytes[i].toString(16);
            hex += (h.length === 1 ? '0' + h : h);
        }
        return hex;
    }

    function sha256Hex(datei) {
        return datei.arrayBuffer().then(function (buf) {
            return window.crypto.subtle.digest('SHA-256', buf);
        }).then(function (digest) {
            return bytesToHex(new Uint8Array(digest));
        });
    }

    function arrayBufferToBase64(buf) {
        var bytes = new Uint8Array(buf);
        var binaer = '';
        for (var i = 0; i < bytes.length; i++) {
            binaer += String.fromCharCode(bytes[i]);
        }
        return window.btoa(binaer);
    }

    function jsonPost(url, body) {
        return fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(body)
        }).then(function (resp) {
            return resp.json().then(function (data) {
                return { status: resp.status, data: data };
            });
        });
    }

    /**
     * Kompletter Ablauf: init -> alle Stuecke chunk() -> complete(). Wirft
     * (Promise-Ablehnung) mit einer lesbaren Fehlermeldung, wenn irgendein
     * Schritt einen Nicht-200er liefert.
     */
    function hochladen(datei, felder, fortschritt) {
        return sha256Hex(datei).then(function (sha256) {
            var initFelder = {
                site: felder.site, msno: parseInt(felder.msno, 10),
                anzeigename: datei.name, size: datei.size, sha256: sha256,
                csrf: felder.csrf
            };
            if (felder.checkinFuer) {
                initFelder.checkin_fuer = felder.checkinFuer;
            }
            return jsonPost('projekt-custom-init.php', initFelder).then(function (r) {
                if (r.status !== 200) {
                    throw new Error((r.data && r.data.error) || 'init fehlgeschlagen');
                }
                var uploadId = r.data.upload;
                var chunks = Math.ceil(datei.size / CHUNK_SIZE);
                var kette = Promise.resolve();
                var stueckHochladen = function (n) {
                    var stueck = datei.slice(n * CHUNK_SIZE, (n + 1) * CHUNK_SIZE);
                    return stueck.arrayBuffer().then(function (buf) {
                        return jsonPost('projekt-custom-chunk.php', {
                            site: felder.site, upload: uploadId, n: n,
                            data: arrayBufferToBase64(buf), csrf: felder.csrf
                        });
                    }).then(function (r2) {
                        if (r2.status !== 200) {
                            throw new Error((r2.data && r2.data.error) || 'chunk fehlgeschlagen');
                        }
                        if (fortschritt) {
                            fortschritt((n + 1) / chunks);
                        }
                    });
                };
                for (var n = 0; n < chunks; n++) {
                    kette = kette.then(stueckHochladen.bind(null, n));
                }
                return kette.then(function () {
                    return jsonPost('projekt-custom-complete.php', {
                        site: felder.site, msno: parseInt(felder.msno, 10), upload: uploadId, csrf: felder.csrf
                    });
                }).then(function (r3) {
                    if (r3.status !== 200) {
                        throw new Error((r3.data && r3.data.error) || 'complete fehlgeschlagen');
                    }
                    return r3.data;
                });
            });
        });
    }

    /**
     * Extrahiert den Dateinamen aus einem Content-Disposition-Header -
     * bevorzugt filename*=UTF-8''<prozentkodiert> (siehe projekt-custom-
     * checkout.php), sonst das einfache filename="...".
     */
    function dateinameAusHeader(header, rueckfall) {
        if (!header) {
            return rueckfall;
        }
        var sternMatch = header.match(/filename\*=UTF-8''([^;]+)/i);
        if (sternMatch) {
            try {
                return decodeURIComponent(sternMatch[1]);
            } catch (e) {
                // faellt unten durch
            }
        }
        var einfachMatch = header.match(/filename="([^"]+)"/i);
        if (einfachMatch) {
            return einfachMatch[1];
        }
        return rueckfall;
    }

    /** Startet den Download eines bereits geladenen Blobs ueber einen kurzlebigen <a>-Knoten. */
    function blobHerunterladen(blob, dateiname) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = dateiname;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    }

    /**
     * Auschecken per fetch statt eines echten Formular-Absendens (Nutzerwunsch
     * 2026-09-13: "wenn ich auschecke soll sich das Formular direkt
     * aktualisieren", kein Seiten-Neuladen). Bei Erfolg: Datei herunterladen
     * UND die Zeile lokal umschalten (frei- auf gesperrt-Gruppe, Zeilenfarbe) -
     * bei Misserfolg (haeufigster Fall: ein anderer Nutzer war schneller) eine
     * einfache Fehlermeldung, ohne die Seite zu verlassen.
     */
    function auschecken(knopf) {
        // Verschluesselte Datei: erst das Masterpasswort-Popup
        // (fm-tresor-schluessel.js), das den Dateischluessel k freigibt.
        // Fehler erscheinen dann im Popup statt als alert().
        if (knopf.hasAttribute('data-tresordl-siegel') && window.FMTresorDownload) {
            window.FMTresorDownload.anfordern(window.FMTresorDownload.angaben(knopf, function (k) {
                knopf.disabled = true;
                return auscheckenAusfuehren(knopf, k).then(function () {
                    knopf.disabled = false;
                }, function (e) {
                    knopf.disabled = false;
                    throw e;
                });
            }));
            return;
        }
        knopf.disabled = true;
        auscheckenAusfuehren(knopf, '').catch(function (e) {
            window.alert(e.message || 'Auschecken fehlgeschlagen.');
        }).finally(function () {
            knopf.disabled = false;
        });
    }

    function auscheckenAusfuehren(knopf, k) {
        var id = knopf.getAttribute('data-projekt-custom-id');
        var site = knopf.getAttribute('data-projekt-custom-site');
        var msno = knopf.getAttribute('data-projekt-custom-msno');
        var csrf = knopf.getAttribute('data-projekt-custom-csrf');
        var zeile = knopf.closest('tr');

        var body = new URLSearchParams();
        body.set('id', id);
        body.set('site', site);
        body.set('msno', msno);
        body.set('csrf', csrf);
        if (k) { body.set('k', k); }

        return fetch('projekt-custom-checkout.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: body
        }).then(function (resp) {
            var contentType = resp.headers.get('Content-Type') || '';
            if (!resp.ok || contentType.indexOf('application/json') !== -1) {
                return resp.json().then(function (data) {
                    var e = new Error((data && data.error) || 'auschecken fehlgeschlagen');
                    e.status = resp.status;
                    throw e;
                });
            }
            var dateiname = dateinameAusHeader(resp.headers.get('Content-Disposition'), 'projekt.loxone');
            return resp.blob().then(function (blob) {
                blobHerunterladen(blob, dateiname);
                if (zeile) {
                    zeile.classList.add('fm-projekt-custom-gesperrt');
                    // .fm-pc-frei steht auf MEHREREN Elementen der Zeile
                    // (Auschecken-Knopf UND Loeschen-Formular, an
                    // unterschiedlichen Stellen der Aktionen-Reihenfolge -
                    // siehe FM\Ui\Projekt::customAktionenRendern()) - alle
                    // zusammen aus-, die gesperrt-Gruppe einblenden.
                    Array.prototype.forEach.call(zeile.querySelectorAll('.fm-pc-frei'), function (el) {
                        el.hidden = true;
                    });
                    var gesperrtGruppe = zeile.querySelector('.fm-pc-gesperrt-ich');
                    if (gesperrtGruppe) { gesperrtGruppe.hidden = false; }
                }
            });
        });
    }

    function schliessbarMachen(modal) {
        if (!modal || modal.dataset.fmPcModalVerdrahtet) {
            return;
        }
        modal.dataset.fmPcModalVerdrahtet = '1';
        modal.addEventListener('click', function (ev) {
            if (ev.target === modal) {
                modal.setAttribute('hidden', 'hidden');
            }
        });
        Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-schliessen]'), function (knopf) {
            knopf.addEventListener('click', function () {
                modal.setAttribute('hidden', 'hidden');
            });
        });
    }

    function initProjektCustom() {
        var uploadModal = document.getElementById('fm-projekt-custom-upload-modal');
        var umbenennenModal = document.getElementById('fm-projekt-custom-umbenennen-modal');
        var loeschenModal = document.getElementById('fm-projekt-custom-loeschen-modal');
        schliessbarMachen(uploadModal);
        schliessbarMachen(umbenennenModal);
        schliessbarMachen(loeschenModal);

        if (uploadModal) {
            var checkinFuerFeld = document.getElementById('fm-pcu-checkin-fuer');
            var titelFeld = document.getElementById('fm-pcu-titel');
            var eincheckenHinweis = document.getElementById('fm-pcu-einchecken-hinweis');
            Array.prototype.forEach.call(document.querySelectorAll('[data-modal-oeffnen="fm-projekt-custom-upload-modal"]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    var checkinFuer = knopf.getAttribute('data-checkin-fuer') || '';
                    if (checkinFuerFeld) {
                        checkinFuerFeld.value = checkinFuer;
                    }
                    if (titelFeld) {
                        titelFeld.textContent = titelFeld.getAttribute(
                            checkinFuer ? 'data-titel-einchecken' : 'data-titel-hochladen'
                        ) || '';
                    }
                    if (eincheckenHinweis) {
                        eincheckenHinweis.hidden = !checkinFuer;
                    }
                    // Beim Einchecken oben die Karte der ausgecheckten Datei
                    // (Popup-Redesign): Name, von wem und wann.
                    var bezug = document.getElementById('fm-pcu-bezug');
                    if (bezug) {
                        bezug.hidden = !checkinFuer;
                        var setze = function (k, text) {
                            var f = bezug.querySelector('[data-pcu-bezug="' + k + '"]');
                            if (f) { f.textContent = text; }
                            return f;
                        };
                        setze('name', knopf.getAttribute('data-checkin-name') || '');
                        setze('wer', knopf.getAttribute('data-checkin-email') || '');
                        var zeit = setze('zeit', '');
                        var ts = knopf.getAttribute('data-checkin-at') || '';
                        if (zeit) {
                            zeit.removeAttribute('data-utc-ts');
                            if (ts) {
                                zeit.setAttribute('data-utc-ts', ts);
                                if (window.FMLokaleZeit) { window.FMLokaleZeit(); }
                            }
                        }
                    }
                });
            });
        }

        if (umbenennenModal) {
            var idFeld = document.getElementById('fm-pcr-id');
            var nameFeld = document.getElementById('fm-pcr-name');
            var bemerkungFeld = document.getElementById('fm-pcr-bemerkung');
            Array.prototype.forEach.call(document.querySelectorAll('[data-projekt-custom-bearbeiten]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    idFeld.value = knopf.getAttribute('data-projekt-custom-id') || '';
                    if (nameFeld) { nameFeld.value = knopf.getAttribute('data-projekt-custom-name') || ''; }
                    if (bemerkungFeld) { bemerkungFeld.value = knopf.getAttribute('data-projekt-custom-bemerkung') || ''; }
                    umbenennenModal.removeAttribute('hidden');
                });
            });
        }

        if (loeschenModal) {
            var loeschenIdFeld = document.getElementById('fm-pcl-id');
            Array.prototype.forEach.call(document.querySelectorAll('[data-projekt-custom-loeschen]'), function (knopf) {
                knopf.addEventListener('click', function () {
                    loeschenIdFeld.value = knopf.getAttribute('data-projekt-custom-id') || '';
                    if (window.FMPopup) {
                        window.FMPopup.loeschabfrageFuellen(loeschenModal, { name: knopf.getAttribute('data-projekt-custom-name') || '' });
                    }
                    loeschenModal.removeAttribute('hidden');
                });
            });
        }

        Array.prototype.forEach.call(document.querySelectorAll('.fm-pc-auschecken-knopf'), function (knopf) {
            if (knopf.dataset.fmPcAuscheckenVerdrahtet) {
                return;
            }
            knopf.dataset.fmPcAuscheckenVerdrahtet = '1';
            knopf.addEventListener('click', function () {
                auschecken(knopf);
            });
        });

        var dropzone = document.getElementById('fm-pcu-dropzone');
        var dateiEingabe = document.getElementById('fm-pcu-datei');
        var dateiKnopf = document.getElementById('fm-pcu-datei-knopf');
        var fortschrittBox = document.getElementById('fm-pcu-fortschritt');
        var fortschrittBalken = fortschrittBox ? fortschrittBox.querySelector('.fm-fortschritt-balken') : null;
        var fehlerBox = document.getElementById('fm-pcu-fehler');
        var nameEl = document.getElementById('fm-pcu-name');
        if (!dropzone || !dateiEingabe || dropzone.dataset.fmPcDropzoneVerdrahtet) {
            return;
        }
        dropzone.dataset.fmPcDropzoneVerdrahtet = '1';

        function fehlerZeigen(text) {
            window.FMPopup.meldung(fehlerBox, text);
        }

        // Waehrend des Hochladens zeigt die Ablageflaeche den Dateinamen
        // ueber dem Balken statt Hinweis und Knopf.
        function laedt(name) {
            dropzone.classList.toggle('fm-pc-laedt', name !== '');
            if (nameEl) {
                nameEl.textContent = name;
                nameEl.hidden = name === '';
            }
            if (fortschrittBox) {
                fortschrittBox.hidden = name === '';
            }
        }

        function verarbeiten(datei) {
            if (!datei) {
                return;
            }
            if (fehlerBox) {
                fehlerBox.hidden = true;
            }
            if (!endungErlaubt(datei.name)) {
                fehlerZeigen('Nur .loxone/.LoxPlan/.LxPlan sind erlaubt.');
                return;
            }
            var felder = {
                site: document.getElementById('fm-pcu-site').value,
                msno: document.getElementById('fm-pcu-msno').value,
                checkinFuer: document.getElementById('fm-pcu-checkin-fuer').value,
                csrf: document.getElementById('fm-pcu-csrf').value
            };
            laedt(datei.name);
            hochladen(datei, felder, function (anteil) {
                if (fortschrittBalken) {
                    fortschrittBalken.style.width = Math.round(anteil * 100) + '%';
                }
            }).then(function () {
                // Liste und Bezugsdatei ohne Neuaufbau der Seite (fm.js).
                if (window.FMSeite) {
                    window.FMSeite.aktualisieren();
                } else {
                    window.location.reload();
                }
            }).catch(function (e) {
                laedt('');
                fehlerZeigen(e.message || 'Hochladen fehlgeschlagen.');
            });
        }

        dateiKnopf.addEventListener('click', function () {
            dateiEingabe.click();
        });
        dateiEingabe.addEventListener('change', function () {
            verarbeiten(dateiEingabe.files && dateiEingabe.files[0]);
        });

        ['dragenter', 'dragover'].forEach(function (ev) {
            dropzone.addEventListener(ev, function (e) {
                e.preventDefault();
                dropzone.classList.add('fm-dropzone-aktiv');
            });
        });
        ['dragleave', 'drop'].forEach(function (ev) {
            dropzone.addEventListener(ev, function (e) {
                e.preventDefault();
                dropzone.classList.remove('fm-dropzone-aktiv');
            });
        });
        dropzone.addEventListener('drop', function (e) {
            var datei = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
            verarbeiten(datei);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initProjektCustom);
    } else {
        initProjektCustom();
    }
})();
