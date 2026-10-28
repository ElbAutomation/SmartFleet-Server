-- Offene Fehler- und Warnmeldungen ueber ALLE Standorte (Flotte,
-- Miniserver- und Gateway-Liste, Events::schwereAlleStandorte):
--   WHERE sev IN ('error','warn') AND quittiert = 0 GROUP BY site_id, msno
-- Kein Index enthielt quittiert; die Abfrage las die ganze Tabelle
-- (gemessen an 100 000 Meldungen: 27,9 ms, mit diesem Index 0,3 ms).
-- Je Standort nutzt die Abfrage weiter idx_sev. Serveroptimierung M19.
ALTER TABLE fm_event ADD KEY idx_offen (quittiert, sev, site_id, msno);
