(function () {
  'use strict';

  var PFADE = {
    GET: ['status', 'miniserver', 'netz', 'protokoll', 'netzpruefung', 'fernwartung', 'wlan/scan', 'fernwartung/passwort'],
    POST: ['miniserver', 'miniserver/test', 'netz', 'netzpruefung', 'neustart', 'geraet', 'fernwartung/passwort', 'fernwartung/riegel', 'tresor', 'update']
  };
  var GRENZE = { GET: 30000, POST: 60000, datei: 60000 };

  function erlaubt(m, pfad) {
    return Object.prototype.hasOwnProperty.call(PFADE, m) && PFADE[m].indexOf(pfad) >= 0;
  }

  function neu(server) {
    var offen = {};
    var unterwegs = {};
    var zahl = 0;

    function melden() {
      var n = Object.keys(unterwegs).length;
      if (n !== zahl) { zahl = n; if (server.laeuft) { server.laeuft(n); } }
    }

    function fertig(schluessel, ergebnis) {
      delete unterwegs[schluessel];
      melden();
      return ergebnis;
    }

    function stellen(methode, params, grenze) {
      var schluessel = methode + '\n' + JSON.stringify(params);
      if (unterwegs[schluessel]) { return unterwegs[schluessel]; }
      var p = new Promise(function (loesen) {
        server.aufruf(methode, params).then(function (r) {
          if (!r || !r.ok || !r.id) { loesen(fertig(schluessel, { fehler: r && r.code ? r.code : 'netz' })); return; }
          offen[r.id] = { loesen: loesen, bis: server.jetzt() + grenze, schluessel: schluessel };
        }, function () {
          loesen(fertig(schluessel, { fehler: 'netz' }));
        });
      });
      unterwegs[schluessel] = p;
      melden();
      return p;
    }

    function schliessen(id, ergebnis) {
      var o = offen[id];
      if (!o) { return; }
      delete offen[id];
      o.loesen(fertig(o.schluessel, ergebnis));
    }

    return {

      web: function (m, pfad, rumpf) {
        if (!erlaubt(m, pfad)) { return Promise.resolve({ fehler: 'fern_gesperrt' }); }
        var params = { m: m, pfad: pfad };
        if (m === 'POST') { params.rumpf = rumpf && typeof rumpf === 'object' ? rumpf : {}; }
        return stellen('web', params, GRENZE[m]);
      },
      dateien: function () { return stellen('web.dateien', {}, GRENZE.datei); },
      datei: function (pfad, ab) { return stellen('web.datei', { pfad: pfad, ab: ab }, GRENZE.datei); },
      offen: function () { return Object.keys(offen).length; },

      takt: function () {
        var ids = Object.keys(offen).map(Number);
        if (!ids.length) { return Promise.resolve(); }
        var seit = Math.min.apply(null, ids) - 1;
        return server.ergebnisse(seit).then(function (r) {
          (r && r.aufrufe ? r.aufrufe : []).forEach(function (a) {
            if (!offen[a.id] || a.state === 'neu' || a.state === 'abgeholt') { return; }
            if (a.state === 'fertig') { schliessen(a.id, a.ergebnis || {}); return; }
            schliessen(a.id, { fehler: a.state === 'fehler' && a.ergebnis && a.ergebnis.fehler ? a.ergebnis.fehler : 'fern_zeit' });
          });
        }, function () {}).then(function () {
          var t = server.jetzt();
          Object.keys(offen).forEach(function (id) {
            if (offen[id] && t > offen[id].bis) { schliessen(Number(id), { fehler: 'fern_zeit' }); }
          });
        });
      }
    };
  }

  window.FMFernBruecke = { erlaubt: erlaubt, neu: neu };
})();
