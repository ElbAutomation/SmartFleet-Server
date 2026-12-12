// Reiter "Dashboards" (Standort und Geraet): was diese Liste vom gemeinsamen
// Kern in fm-liste.js unterscheidet. fm.js ruft window.FMDashboards.init()
// nach jedem Austausch von <main> (siehe Kopfkommentar dort).
(function (global) {
    'use strict';

    global.FMDashboards = global.FMListe({
        wurzel: '#fm-dashboards',
        attr: 'data-dl',
        api: 'dashboard-api.php',
        seite: 'dashboard.php',
        art: 'dash',
        icons: 'fm-dashboards-icon-',
        modal: 'fm-dashboard-',
        spalten: function (z, zelle) {
            return [zelle(z.kacheln, z.kacheln)];
        },
        zahlen: function (z) {
            return { kacheln: z.kacheln };
        }
    });
})(typeof window !== 'undefined' ? window : globalThis);
