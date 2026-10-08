-- Agenttyp je Standort (Spec 2026-10-05-esp32-p1a-grundgeraet, Abschnitt 8).
-- 'loxberry' (Plugin) oder 'esp32'. Bestehende Standorte und jedes Plugin
-- ohne agent-Feld im Enroll bleiben 'loxberry'.
ALTER TABLE fm_site
  ADD COLUMN agent_typ VARCHAR(16) NOT NULL DEFAULT 'loxberry';
