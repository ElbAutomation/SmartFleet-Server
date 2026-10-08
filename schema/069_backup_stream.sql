-- Backup im Datenstrom (Spec 2026-10-06-esp32-p2-backup, 4.4): das Gateway
-- kennt Pruefsumme und Groesse erst am Ende. list_fp = Fingerabdruck der
-- fslist, voll_at = letzter Lauf, der alle Dateien gelesen hat.
ALTER TABLE fm_backup
  ADD COLUMN list_fp CHAR(64) COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN voll_at INT UNSIGNED NULL;
ALTER TABLE fm_backup_upload
  ADD COLUMN stream TINYINT NOT NULL DEFAULT 0,
  ADD COLUMN list_fp CHAR(64) COLLATE utf8mb4_unicode_ci NULL;
