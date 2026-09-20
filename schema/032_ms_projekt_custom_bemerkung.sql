-- Freie Bemerkung je eigener Projektdatei (Nutzerwunsch 2026-09-13), ueber
-- den Bearbeiten-Knopf zusammen mit dem Anzeigenamen editierbar - siehe
-- ui/projekt-custom.php: projekt_custom_umbenennen_entscheiden().
ALTER TABLE fm_ms_projekt_custom
  ADD COLUMN bemerkung TEXT NULL AFTER anzeigename;
