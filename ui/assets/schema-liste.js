// Reiter "Systemschema" (Standort und Geraet): was diese Liste vom
// gemeinsamen Kern in fm-liste.js unterscheidet. fm.js ruft
// window.FMSchemaListe.init() nach jedem Austausch von <main> (siehe
// Kopfkommentar dort).
(function (global) {
    'use strict';

    global.FMSchemaListe = global.FMListe({
        wurzel: '#fm-schemata',
        attr: 'data-sl',
        api: 'schema-api.php',
        seite: 'schema.php',
        art: 'schema',
        icons: 'fm-schemata-icon-',
        modal: 'fm-schema-',
        spalten: function (z, zelle, t) {
            // Bild sortiert nach 1/0, nicht nach dem Wort - sonst haengt die
            // Reihenfolge an der Sprache.
            return [
                zelle(z.elemente, z.elemente),
                zelle(z.hat_bild ? '1' : '0', z.hat_bild ? t('bild_ja') : t('bild_nein'))
            ];
        },
        zahlen: function (z) {
            return { elemente: z.elemente, bild: z.hat_bild ? 1 : 0 };
        }
    });
})(typeof window !== 'undefined' ? window : globalThis);
