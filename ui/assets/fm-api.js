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
