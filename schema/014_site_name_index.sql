-- Store::siteIdByName() sucht ab jetzt bei JEDEM Enrollment nach dem
-- Standortnamen (Api\Enroll::handle(), Ersatzcode-Erkennung) - vorher gab
-- es dafuer keinen Zugriffspfad ausser einem vollstaendigen Tabellenscan.
-- Bei der ueberschaubaren Standortzahl pro Installation waere das noch
-- lange kein Problem gewesen, ein Index kostet hier aber nichts.
ALTER TABLE fm_site ADD KEY idx_name (name);
