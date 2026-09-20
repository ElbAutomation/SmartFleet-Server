-- Die Rollenspalten waren VARCHAR(16), 'betrachter_backup' hat aber 17
-- Zeichen. Unter STRICT_TRANS_TABLES scheitert der Insert; ohne Strict-Modus
-- wuerde der Name still gekappt und die Rolle faellt auf Rang 0.
--
-- MODIFY auf eine feste Definition ist wiederholbar (ein zweiter Lauf nach
-- einem fm_meta-Verlust aendert nichts) - anders als ADD COLUMN.
ALTER TABLE fm_puser MODIFY rolle VARCHAR(24) NOT NULL DEFAULT 'betrachter';
ALTER TABLE fm_puser_site_rolle MODIFY rolle VARCHAR(24) NOT NULL;
