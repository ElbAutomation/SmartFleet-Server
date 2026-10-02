-- Alarmmanagement: Empfangszeit einer Meldung beim Server. Der Alarmlauf
-- liest "neue und wiederkehrende Meldungen seit dem letzten Lauf" ueber
-- seen_at, nicht ueber last_ts - last_ts ist bei Agent-Meldungen die Zeit des
-- Agents und liegt bis zu einem Poll (nach einem Ausfall Tage) zurueck; eine
-- solche Meldung fiele sonst durch den Cursor (Review-Befund).
-- Der Index auf last_ts aus 052 wird damit nicht mehr gebraucht.
ALTER TABLE fm_event ADD COLUMN seen_at INT UNSIGNED NULL;
ALTER TABLE fm_event ADD KEY idx_seen_at (seen_at);
ALTER TABLE fm_event DROP INDEX idx_last_ts;
