-- Version (general.json/Base.Version) und eindeutige ID (Datei unter
-- $lbsconfigdir/loxberryid.cfg) des LoxBerry selbst - fuer die
-- LoxBerry-Uebersicht (miniserver.php, msno=0), analog zu loxberry_name
-- (015_loxberry_name.sql). NULL, solange kein Sync-Zyklus mit den neuen
-- Feldern (fm_collect.pl) je gelaufen ist.
ALTER TABLE fm_site ADD COLUMN loxberry_version VARCHAR(190) NULL AFTER loxberry_name;
ALTER TABLE fm_site ADD COLUMN loxberry_id VARCHAR(190) NULL AFTER loxberry_version;
