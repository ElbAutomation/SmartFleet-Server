-- Die Ebene eines Elements reicht jetzt von -10 bis +10 (Nutzerwunsch
-- 2026-09-27), vorher 0 bis 999.
--
-- Die Spalte muss dafuer VORZEICHENBEHAFTET werden - UNSIGNED haette eine
-- -1 unter MySQL/MariaDB ohne STRICT still zu 0 gemacht und mit STRICT das
-- ganze Speichern abgewiesen. Beides waere ein Element, dessen Ebene nicht
-- die ist, die der Partner eingestellt hat.
--
-- Bestehende Werte ueber 10 werden auf 10 gezogen: Sonst wuerde eine
-- Elementliste, die eine solche Zeile enthaelt, beim naechsten Speichern
-- VOLLSTAENDIG abgewiesen (elementeSpeichern() ist alles-oder-nichts) - und
-- der Partner saehe einen Fehler an einem Element, das er gar nicht
-- angefasst hat.
ALTER TABLE fm_schema_element
  MODIFY COLUMN z SMALLINT NOT NULL DEFAULT 0;

UPDATE fm_schema_element SET z = 10 WHERE z > 10;
