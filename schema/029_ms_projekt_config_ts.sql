-- Der echte Zeitpunkt der Programmversion, aus DateS im .Loxone-Kopf
-- (Loxone-eigene Epoche, Sekunden seit 2009-01-01 UTC) - Nutzerwunsch
-- 2026-09-12: quelle_ts (LoxAPPversion3) aendert sich auch bei rein
-- App-seitigen Aenderungen ohne neue Projektversion (am echten Geraet
-- gemessen), taugt also nicht mehr als Datumsquelle. DateS aendert sich
-- nur, wenn tatsaechlich neu gespeichert/exportiert wurde, und ist bereits
-- ein echter UTC-Zeitstempel - anders als quelle_ts keine Zeitzonen-
-- Unsicherheit. Optional (NULL): aeltere Firmware oder ein unerwartetes
-- Format darf die Programmsicherung nicht scheitern lassen, siehe
-- Projekt::complete()s Ruecksfall auf quelle_ts.
ALTER TABLE fm_ms_projekt_upload
  ADD COLUMN config_ts INT UNSIGNED NULL AFTER cust;
