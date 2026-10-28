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
