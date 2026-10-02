-- Reiter "Auftraege": wer einen Auftrag angelegt hat (fm_puser.id), fuer
-- die Spalte "Ausgeloest von". NULL bei Auftraegen aus der Zeit davor.
-- Der Index traegt das Aufraeumen nach der Aufbewahrungsfrist
-- (Store::pruneJobs()) und die Liste im Reiter (neueste zuerst).
ALTER TABLE fm_job
  ADD COLUMN created_by INT UNSIGNED NULL AFTER created_at,
  ADD KEY idx_site_created (site_id, created_at);
