-- Zusatzangaben aus der Projektdatei selbst - Nutzerwunsch 2026-09-12:
-- Firmware-/Config-Version sowie Ersteller/Kunde im Projekt-Reiter
-- anzeigen. Alle drei optional (NULL), weil das Auslesen aus dem
-- .Loxone-Kopf fehlschlagen kann (unerwartetes Format, aeltere Firmware)
-- und ein fehlendes Feld die Programmsicherung nicht scheitern lassen darf.
ALTER TABLE fm_ms_projekt
  ADD COLUMN config_version VARCHAR(32)  NULL AFTER size,
  ADD COLUMN creator        VARCHAR(190) NULL AFTER config_version,
  ADD COLUMN cust           VARCHAR(190) NULL AFTER creator;

ALTER TABLE fm_ms_projekt_upload
  ADD COLUMN config_version VARCHAR(32)  NULL AFTER size,
  ADD COLUMN creator        VARCHAR(190) NULL AFTER config_version,
  ADD COLUMN cust           VARCHAR(190) NULL AFTER creator;
