// Popup "Freigabe" (chart.php/systemchart.php) - Anlegen/Bearbeiten/Loeschen
// eines share.php-Links fuer genau EIN Chart. Ein Popup pro Seite (ein
// einziger Freigabe-Knopf je Vollansicht), window.FMFreigabe.oeffnen(kontext)
// setzt den Ziel-Kontext bei jedem Oeffnen neu.
(function () {
    'use strict';

    var modal = document.getElementById('fm-freigabe-modal');
    if (!modal) { return; }
    var loeschenModal = document.getElementById('fm-freigabe-loeschen-modal');
    var csrf = modal.getAttribute('data-csrf') || '';
    var aktuellerKontext = null;

    // Uebersetzte Fehlertexte, vom Server als JSON mitgegeben - dasselbe
    // Muster wie charts-view.js. Faellt das Parsen aus, bleibt T leer und
    // fehlerAnzeigen() zeigt den Code; das ist der Notnagel, nicht der
    // Normalfall (frueher war es umgekehrt).
    var T = {};
    try { T = JSON.parse(modal.getAttribute('data-texte') || '{}'); } catch (e) { T = {}; }

    function feld(name) { return modal.querySelector('[data-fr="' + name + '"]'); }

    // "Ansicht" und "Zoomausschnitt" gelten nur fuer EIN Chart - ein
    // Dashboard (art='dash') bringt je Kachel seine eigene Einstellung mit,
    // ein Systemschema (art='schema') je Element, und
    // FM\Ui\FreigabeApi::entscheiden() verwirft 'stufe'/'zoom' fuer BEIDE
    // ohnehin (setzt stufe='fein', zoom=null). Ohne das Ausblenden saehe der
    // Partner zwei Felder, deren Wert nie gespeichert wird.
    //
    // 'schema' war bis zum 2026-09-27 nicht mitgefasst: Der Server verwarf
    // die Werte schon, das Popup zeigte die Felder aber weiter - genau der
    // Fall, den dieser Kommentar ausschliessen soll.
    //
    // absichtlich ERST beim Oeffnen ermittelt (nicht hier auf Modul-Ebene):
    // .closest() liefe sonst bei JEDEM Laden von freigabe.js, auch auf einer
    // Seite, die das Popup nie oeffnet - unnoetige DOM-Traversierung beim
    // Laden statt beim tatsaechlichen Gebrauch.
    function labelVon(name) { return feld(name).closest('.fm-form-label'); }

    function api(site, aktion, daten) {
        return fetch('freigabe.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify({ site: site, aktion: aktion, daten: daten })
        }).then(function (res) {
            return res.json().then(function (json) { return { status: res.status, json: json }; });
        }).then(function (r) { return r.json; }).catch(function () {
            return { ok: false, code: 'antwort', data: {} };
        });
    }

    function fehlerAnzeigen(code) {
        window.FMPopup.meldung(feld('fehler'), T[code] || T.ungueltig || code, 'danger');
    }

    // Bei "24 Std." (fein) ergibt ein zusaetzlicher Zoomausschnitt keinen
    // Sinn (Nutzerwunsch) - das Feld wird gesperrt UND auf "Gesamte Ansicht"
    // zurueckgesetzt, damit kein unsichtbar gesetzter Wert unbemerkt
    // mitgespeichert wird.
    function zoomVerfuegbarkeitAktualisieren() {
        var istFein = feld('ansicht').value === 'fein';
        feld('zoom').disabled = istFein;
        if (istFein) { feld('zoom').value = ''; }
    }
    feld('ansicht').addEventListener('change', zoomVerfuegbarkeitAktualisieren);

    // Umschalter (Popup-Bausteine) und Loeschen im Fuss folgen den Werten.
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
        // Ein leeres/fehlendes theme kommt von einer Zeile, die vor Migration
        // 051 entstand: 'hell' ist dort der richtige Wert, denn genau so sah
        // die Seite bisher aus.
        feld('theme').value = zeile.theme || 'hell';
        feld('link-feld').value = link || '';
        feld('ergebnis-block').hidden = false;
        modal.querySelector('[data-fr="titel"]').textContent = modal.getAttribute('data-titel-bearbeiten') || '';
        feld('speichern').textContent = modal.getAttribute('data-speichern-bearbeiten') || '';
        zoomVerfuegbarkeitAktualisieren();
        anzeigeAbgleichen();
    }

    // Ohne Lizenz (Freigabelinks ab Silver) geht das Popup gesperrt auf:
    // Hinweis oben, Felder und Erstellen gesperrt. Loeschen eines alten
    // Links bleibt moeglich.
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
        // Gegen den Doppelklick: ChartFreigabe::speichern() liest erst und
        // fuegt dann ein, ohne Sperre dazwischen. Zwei gleichzeitige Anfragen
        // laufen beide in den INSERT, der zweite bricht am UNIQUE-Index ab -
        // und weil der Fehlerhandler HTML statt JSON liefert, saehe der
        // Partner "Keine auswertbare Antwort", obwohl die Freigabe entstanden
        // ist. Der gesperrte Knopf ist die billigere Haelfte der Loesung.
        if (knopf.disabled) { return; }
        knopf.disabled = true;
        feld('fehler').hidden = true;
        // Erstellen oder Aktualisieren? Der sichtbare Ergebnis-Bereich ist
        // der Beleg dafuer, dass beim Oeffnen schon eine Freigabe bestand -
        // festgehalten VOR der Anfrage, weil zeileBefuellen() ihn danach in
        // beiden Faellen sichtbar schaltet.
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
            // Beim Aktualisieren schliesst das Popup von selbst (Nutzerwunsch),
            // wie jedes Popup nach einem erfolgreichen Vorgang. Beim ERSTELLEN
            // bleibt es bewusst offen: der Link ist gerade erst entstanden und
            // will kopiert werden (Spec 4.2.5) - beim Aktualisieren ist er
            // unveraendert und laengst weitergegeben.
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
