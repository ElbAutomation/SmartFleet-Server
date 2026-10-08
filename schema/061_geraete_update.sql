-- Updates der Geraete (Spec 2026-10-06-geraete-updates, 2.5)
ALTER TABLE fm_site
  ADD COLUMN agent_chip VARCHAR(16) COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN update_verfuegbar VARCHAR(32) COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN update_stufe TINYINT NULL;
