-- Loxone-kompatibler Backup-Dateiname (Nutzerwunsch 2026-09-09): Loxone
-- Config erkennt ein entpacktes Backup im eigenen Backups-Verzeichnis nur,
-- wenn es genau so heisst wie beim LoxBerry-eigenen Backup-Plugin -
-- "Backup_<IP>_<Zeitstempel>_<Firmware ohne Punkte>". Der Agent baut den
-- Namen (FM::Miniserver::loxname(), agent/lib/FM/Miniserver.pm) und schickt
-- ihn optional mit - NULL bei aelterer Firmware ohne die noetigen Endpunkte,
-- server/ui/download.php faellt dann auf das bisherige Namensschema zurueck.
--
-- Auf fm_backup_upload UND fm_backup: Backup::init() legt die laufende
-- Uebertragung dort zuerst an, Backup::complete() uebernimmt den Wert von
-- dort in die endgueltige Zeile - derselbe Weg wie bei den uebrigen Feldern
-- (scope, fingerprint, sha256, ...).
ALTER TABLE fm_backup_upload ADD COLUMN loxname VARCHAR(190) NULL DEFAULT NULL;
ALTER TABLE fm_backup        ADD COLUMN loxname VARCHAR(190) NULL DEFAULT NULL;
