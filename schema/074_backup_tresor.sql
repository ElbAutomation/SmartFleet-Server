-- Backups mit dem Passwort Tresor und Wiederherstellungscode (Spec
-- 2026-10-21-backup-tresor-design.md, Abschnitte 5 und 6).
--
-- fm_backup: schluessel_tresor ist der Dateischluessel K, auf dem Gateway
-- fuer den Tresor des Standorts versiegelt (Format 1 wie vault-krypto.js),
-- dazu die key_version. kopf ist der 32-Byte-Startkopf des 7z, mit K
-- verschluesselt (das Gateway kennt ihn erst am Ende, die Datei selbst ist
-- SFX1 ab Byte 32). sha256_klar ist die Pruefsumme des entschluesselten 7z;
-- sie entsteht beim ersten Entschluesseln, der Server kennt K vorher nicht.
-- Altbestand (7z mit dem Miniserver-Passwort) hat alle vier NULL.
ALTER TABLE fm_backup
  ADD COLUMN schluessel_tresor TEXT COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN key_version INT UNSIGNED NULL,
  ADD COLUMN kopf VARCHAR(190) COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN sha256_klar CHAR(64) COLLATE utf8mb4_unicode_ci NULL;

ALTER TABLE fm_backup_upload
  ADD COLUMN schluessel_tresor TEXT COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN key_version INT UNSIGNED NULL;

-- Wiederherstellungscode: wh_schluessel ist ein Zufallsschluessel, mit dem
-- aus dem Code abgeleiteten Schluessel verpackt (PBKDF2 mit wh_salt und
-- kdf_iter, AES-GCM); wh_ring ist der Schluesselbund, mit diesem
-- Zufallsschluessel verpackt. Der Zufallsschluessel steht auch im
-- Schluesselbund selbst, so bleibt der Code gueltig, wenn das Masterpasswort
-- wechselt. wh_at: wann der Inhaber bestaetigt hat, den Code aufbewahrt zu
-- haben; NULL heisst "kein gueltiger Code" (Warnung im Systemstatus).
ALTER TABLE fm_vault
  ADD COLUMN wh_salt VARCHAR(64) COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN wh_schluessel VARCHAR(190) COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN wh_ring MEDIUMTEXT COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN wh_at INT UNSIGNED NULL;
