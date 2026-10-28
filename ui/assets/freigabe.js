(function () {
    'use strict';

    var modal = document.getElementById('fm-freigabe-modal');
    if (!modal) { return; }
    var loeschenModal = document.getElementById('fm-freigabe-loeschen-modal');
    var csrf = modal.getAttribute('data-csrf') || '';
    var aktuellerKontext = null;

    var T = {};
    try { T = JSON.parse(modal.getAttribute('data-texte') || '{}'); } catch (e) { T = {}; }

    function feld(name) { return modal.querySelector('[data-fr="' + name + '"]'); }

    function labelVon(name) { return feld(name).closest('.fm-form-label'); }

    function api(site, aktion, daten) {
        return FMApi.post('freigabe.php', { site: site, aktion: aktion, daten: daten }, csrf);
    }

    function fehlerAnzeigen(code) {
        window.FMPopup.meldung(feld('fehler'), T[code] || T.ungueltig || code, 'danger');
    }

    function zoomVerfuegbarkeitAktualisieren() {
        var istFein = feld('ansicht').value === 'fein';
        feld('zoom').disabled = istFein;
        if (istFein) { feld('zoom').value = ''; }
    }
    feld('ansicht').addEventListener('change', zoomVerfuegbarkeitAktualisieren);

    function anzeigeAbgleichen() {
        if (window.FMPopup) {
            window.FMPopup.segmentSetzen(modal, 'fm-fr-zugriff', feld('zugriff').value);
            window.FMPopup.segmentSetzen(modal, 'fm-fr-theme', feld('theme').value);
        }
        feld('loeschen').hidden = feld('ergebnis-block').hidden;
    }

    function zeileBefuellen(zeile, link) {
        var ersterReiter = modal.querySelector('[data-pop-reiter="fr:zugriff"]');
        if (ersterReiter && window.FMPopup) { window.FMPopup.reiterZeigen(ersterReiter); }
        if (!zeile) {
            feld('zugriff').value = 'login';
            feld('ansicht').value = 'fein';
            feld('zoom').value = '';
            feld('gueltig').value = '';
            feld('theme').value = 'hell';
            feld('ergebnis-block').hidden = true;
            modal.querySelector('[data-fr="titel"]').textContent = modal.getAttribute('data-titel-neu') || '';
            feld('speichern').textContent = modal.getAttribute('data-speichern-neu') || '';
            zoomVerfuegbarkeitAktualisieren();
            anzeigeAbgleichen();
            return;
        }
        feld('zugriff').value = zeile.login_pflicht ? 'login' : 'offen';
        feld('ansicht').value = zeile.stufe;
        feld('zoom').value = zeile.zoom || '';
        feld('gueltig').value = zeile.gueltig_dauer || '';

        feld('theme').value = zeile.theme || 'hell';
        feld('link-feld').value = link || '';
        feld('ergebnis-block').hidden = false;
        modal.querySelector('[data-fr="titel"]').textContent = modal.getAttribute('data-titel-bearbeiten') || '';
        feld('speichern').textContent = modal.getAttribute('data-speichern-bearbeiten') || '';
        zoomVerfuegbarkeitAktualisieren();
        anzeigeAbgleichen();
    }

    function lizenzSperre(gesperrt) {
        modal.querySelectorAll('[data-fr="form"] select, [data-pop-segment]').forEach(function (el) { el.disabled = gesperrt; });
        feld('speichern').disabled = gesperrt;
        if (gesperrt) {
            window.FMPopup.meldung(feld('fehler'), T.nur_silver || '', 'info');
        } else {
            zoomVerfuegbarkeitAktualisieren();
        }
    }

    function oeffnen(kontext) {
        aktuellerKontext = kontext;
        feld('fehler').hidden = true;
        var ohneReihe = kontext.art === 'dash' || kontext.art === 'schema';
        labelVon('ansicht').hidden = ohneReihe;
        labelVon('zoom').hidden = ohneReihe;
        modal.hidden = false;
        api(kontext.site, 'lesen', { msno: kontext.msno, art: kontext.art, ziel_a: kontext.zielA, ziel_b: kontext.zielB || '' })
            .then(function (res) {
                if (!res.ok) { fehlerAnzeigen(res.code); return; }
                zeileBefuellen(res.data.zeile, res.data.link);
                lizenzSperre(res.data.erlaubt === false);
            });
    }

    feld('speichern').addEventListener('click', function () {
        if (!aktuellerKontext) { return; }
        var knopf = feld('speichern');

        if (knopf.disabled) { return; }
        knopf.disabled = true;
        feld('fehler').hidden = true;

        var warBearbeiten = !feld('ergebnis-block').hidden;
        var zoomWert = feld('zoom').value;
        var gueltigWert = feld('gueltig').value;
        api(aktuellerKontext.site, 'speichern', {
            msno: aktuellerKontext.msno, art: aktuellerKontext.art,
            ziel_a: aktuellerKontext.zielA, ziel_b: aktuellerKontext.zielB || '',
            login_pflicht: feld('zugriff').value === 'login',
            stufe: feld('ansicht').value,
            zoom: zoomWert === '' ? null : zoomWert,
            gueltig_dauer: gueltigWert === '' ? null : gueltigWert,
            theme: feld('theme').value
        }).then(function (res) {
            knopf.disabled = false;
            if (!res.ok) { fehlerAnzeigen(res.code); return; }
            zeileBefuellen(res.data.zeile, res.data.link);
            if (aktuellerKontext.knopf) { aktuellerKontext.knopf.classList.add('fm-verlauf-icon-knopf-freigabe-aktiv'); }

            if (warBearbeiten) { modal.hidden = true; }
        });
    });

    feld('loeschen').addEventListener('click', function () { loeschenModal.hidden = false; });

    var loeschenJa = loeschenModal.querySelector('[data-fr="loeschen-ja"]');
    loeschenJa.addEventListener('click', function () {
        if (!aktuellerKontext) { return; }
        api(aktuellerKontext.site, 'loeschen', {
            msno: aktuellerKontext.msno, art: aktuellerKontext.art,
            ziel_a: aktuellerKontext.zielA, ziel_b: aktuellerKontext.zielB || ''
        }).then(function (res) {
            loeschenModal.hidden = true;
            if (!res.ok) { fehlerAnzeigen(res.code); return; }
            if (aktuellerKontext.knopf) { aktuellerKontext.knopf.classList.remove('fm-verlauf-icon-knopf-freigabe-aktiv'); }
            modal.hidden = true;
        });
    });

    [modal, loeschenModal].forEach(function (m) {
        m.addEventListener('click', function (ev) { if (ev.target === m) { m.hidden = true; } });
        Array.prototype.forEach.call(m.querySelectorAll('[data-modal-schliessen]'), function (k) {
            k.addEventListener('click', function () { m.hidden = true; });
        });
    });

    window.FMFreigabe = { oeffnen: oeffnen };
})();
