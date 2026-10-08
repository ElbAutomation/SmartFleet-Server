-- Bereitstellungscode fuer ein weiteres Geraet oder den Ersatz eines Geraets
-- (Spec 2026-10-06-mehrere-geraete, 4.1). modus NULL = bisheriges Verhalten
-- (neuer Standort, oder Ersatz des primaeren Geraets bei vorhandenem Namen).
ALTER TABLE fm_enroll_token
  ADD COLUMN modus VARCHAR(16) NULL,
  ADD COLUMN ziel_site VARCHAR(190) NULL,
  ADD COLUMN ziel_geraet VARCHAR(190) NULL;
