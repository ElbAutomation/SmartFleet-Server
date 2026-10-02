-- Alarmmanagement: Erholungsmail je Regel waehlbar (Nutzerwunsch
-- 2026-09-29). Vorgabe aus - ohne den Schalter gibt es nur Alarm- und
-- Erinnerungsmails; der Zustand erholt sich trotzdem.
ALTER TABLE fm_alarm_regel ADD COLUMN erholung_melden TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER erinnern_s;
