-- Quittieren einzelner Meldungen (Nutzerwunsch): eine quittierte Meldung
-- zaehlt nicht mehr in die Uebersicht/den Alarm ('fehler'-Grund, Fleet-
-- Kacheln), bleibt aber bis zum Ablauf der Aufbewahrungsfrist sichtbar in
-- der Meldungsliste. Kommt die GLEICHE Meldung (site_id, bucket, sev, src,
-- msno, msg) erneut herein, setzt Events::ingest()/note() dieses Feld
-- wieder auf 0 zurueck - "quittiert" gilt nur, solange sich nichts Neues
-- ereignet hat.
ALTER TABLE fm_event
  ADD COLUMN quittiert TINYINT(1) NOT NULL DEFAULT 0 AFTER n;
