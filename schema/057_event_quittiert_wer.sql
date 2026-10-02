-- Popup-Redesign (Spec 2026-09-29): wer und wann eine Meldung quittiert
-- hat - fuer die Zeitleiste im Meldungsdetail. Aufheben und erneutes
-- Auftreten leeren beides (Events::quittieren()/ingest()).
ALTER TABLE fm_event
  ADD COLUMN quittiert_at INT UNSIGNED NULL AFTER quittiert,
  ADD COLUMN quittiert_von INT UNSIGNED NULL AFTER quittiert_at;
