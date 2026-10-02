-- Alarmmanagement: "Ruhezeit nach Meldung" als eigene Einstellung neben
-- "Erinnern" (Nutzerentscheidung 2026-09-29, Variante A). NULL =
-- Standortvorgabe, 0 = keine. Bestehende Regeln ohne Erholungsmail behalten
-- ihr bisheriges Verhalten: dort wirkte die Erinnerungszeit als Ruhezeit.
ALTER TABLE fm_alarm_regel ADD COLUMN ruhe_s INT UNSIGNED NULL AFTER erinnern_s;
UPDATE fm_alarm_regel SET ruhe_s = erinnern_s WHERE erholung_melden = 0 AND erinnern_s IS NOT NULL AND erinnern_s > 0;
