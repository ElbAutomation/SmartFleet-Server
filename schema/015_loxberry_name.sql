-- Der vom Betreiber im LoxBerry selbst vergebene Name (general.json,
-- Network.Friendlyname - LoxBerry::System::lbfriendlyname()), fuer die
-- "Geraet"-Spalte der Standort-Uebersicht (Ui\Site). NULL, solange kein
-- Sync-Zyklus mit dieser Funktion je gelaufen ist oder der Betreiber nie
-- einen Namen vergeben hat - site.php faellt dann auf "LoxBerry" zurueck.
ALTER TABLE fm_site ADD COLUMN loxberry_name VARCHAR(190) NULL AFTER name;
