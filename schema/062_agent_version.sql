-- Version des Agenten selbst (Plugin bzw. Gateway-Firmware) fuer die Updates
-- der Geraete (Spec 2026-10-06-geraete-updates, 4.3). loxberry_version ist beim
-- LoxBerry die Version des LoxBerry, nicht die des Plugins.
ALTER TABLE fm_site
  ADD COLUMN agent_version VARCHAR(32) COLLATE utf8mb4_unicode_ci NULL;
