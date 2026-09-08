-- Rollen-Umbenennung: "techniker" heisst ab jetzt "administrator" (Rang
-- unveraendert, siehe FM\Rollen::RANG). Wiederholbar wie 009_rollen.sql -
-- ein UPDATE ... WHERE, kein ALTER TABLE, ein zweiter Lauf aendert nichts
-- mehr.

UPDATE fm_puser SET rolle = 'administrator' WHERE rolle = 'techniker';
