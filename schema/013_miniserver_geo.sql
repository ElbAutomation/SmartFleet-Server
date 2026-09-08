-- Koordinaten des Miniservers, fuer eine kuenftige Flottenuebersicht auf
-- OpenStreetMap-Basis (server/lib/Store.php::upsertMiniserver()). Der Agent
-- liest sie direkt aus msInfo der Strukturdatei (agent/lib/FM/Miniserver.pm),
-- nicht aus einer vom Betreiber gepflegten Einstellung - deshalb koennen sie
-- fehlen, solange kein Miniserver eine Position meldet.
--
-- DECIMAL statt DOUBLE: exakte Dezimalstellen, kein Rundungsfehler beim
-- Anzeigen. 9,6 deckt Laengengrade bis 999,999999 ab, mehr als der
-- moegliche Bereich von -180 bis 180 verlangt.
ALTER TABLE fm_miniserver
  ADD COLUMN location  VARCHAR(190)  NULL AFTER project,
  ADD COLUMN latitude  DECIMAL(9,6)  NULL AFTER location,
  ADD COLUMN longitude DECIMAL(9,6)  NULL AFTER latitude;
