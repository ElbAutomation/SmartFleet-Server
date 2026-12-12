// FMApi.post: der gemeinsame JSON-Aufruf der Partner-UI an die Endpunkte
// hinter FM\Ui\Anfrage (Serveroptimierung M32). Vorher hatte jedes
// Seitenskript seinen eigenen fetch-Wrapper mit eigener Fehlerbehandlung.
//
// Loest IMMER auf, nie ab: entweder mit dem JSON des Servers oder - bei
// Netzfehler oder einer Antwort, die kein JSON ist (HTML-Fehlerseite eines
// PHP-Abbruchs) - mit { ok: false, code: 'antwort', data: {}, ohneAntwort:
// true, status }. status ist der HTTP-Status, 0 bei Netzfehler. Aufrufer,
// die bisher eine Ablehnung erwartet haben, pruefen ohneAntwort.
//
// Ohne defer eingebunden (Layout::head, share.php, fernwartung-sitzung.php),
// damit es vor jedem Seitenskript steht.
(function (global) {
    'use strict';

    function ohneAntwort(status) {
        return { ok: false, code: 'antwort', data: {}, ohneAntwort: true, status: status };
    }

    function post(url, body, csrf) {
        var kopf = { 'Content-Type': 'application/json' };
        if (csrf) {
            kopf['X-CSRF-Token'] = csrf;
        }
        return global.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: kopf,
            body: JSON.stringify(body)
        }).then(function (r) {
            return r.json().then(function (j) {
                return j && typeof j === 'object' && typeof j.ok !== 'undefined' ? j : ohneAntwort(r.status);
            }, function () {
                return ohneAntwort(r.status);
            });
        }, function () {
            return ohneAntwort(0);
        });
    }

    global.FMApi = { post: post };
})(globalThis);
