-- Auftraege tragen ein Zielgeraet (Spec 2026-10-06-mehrere-geraete, 5.4).
-- Bestand: Geraetekennung = Standortkennung (063). NULL = nicht zustellbar
-- (Miniserver ohne Geraet), der Auftrag bleibt liegen.
ALTER TABLE fm_job ADD COLUMN device_id VARCHAR(190) NULL;
UPDATE fm_job SET device_id = site_id;
CREATE INDEX idx_job_device ON fm_job (device_id, state);
