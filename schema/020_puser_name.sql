-- Anzeigename je Konto (Nutzerwunsch 2026-09-05) - bisher gab es nur die
-- Mailadresse. Leer bei bestehenden Konten, bis ein Inhaber ihn im
-- Bearbeiten-Formular ergaenzt; kein Zwang zur sofortigen Migration
-- bestehender Daten.
ALTER TABLE fm_puser ADD COLUMN name VARCHAR(190) NOT NULL DEFAULT '' AFTER email;

-- Das eingebaute Support-Konto (schema/019_remotesupport.sql) bekommt
-- seinen Namen gleich mit - lief 019 schon vor dieser Datei, existiert die
-- Zeile bereits und wird hier nur noch benannt.
UPDATE fm_puser SET name = 'Remote Support' WHERE email = 'RemoteSupport@smartfleetmanager.de';
