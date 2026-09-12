-- Zufaelliger Dateiname fuer den .Loxone-Programmstand statt des festen
-- Namens "programm.Loxone" - Nutzerwunsch 2026-09-13: "so wie die Backups
-- auch" (fm_backup.name, BackupStore::neuerPfad()). Anders als Backups
-- fuehrt fm_ms_projekt aber KEINE Generationen: bei jedem Ersatz wird die
-- alte, jetzt verwaiste Datei aufgeraeumt (Projekt::complete()). NULL fuer
-- Zeilen von vor dieser Aenderung - projekt-download.php faellt dafuer auf
-- den alten festen Namen zurueck, keine Zwangsmigration bestehender Dateien
-- noetig (dasselbe Prinzip wie bei den alten, flachen Backup-Pfaden).
ALTER TABLE fm_ms_projekt
  ADD COLUMN dateiname VARCHAR(190) NULL AFTER sha256;
