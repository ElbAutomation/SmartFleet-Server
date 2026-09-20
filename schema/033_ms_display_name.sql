-- Anzeigename fuer die Miniserver-Verwaltung (Nutzerwunsch: "Editieren soll
-- den Namen aendern koennen"). Getrennt von `name`, das bei JEDEM Sync vom
-- Miniserver selbst ueberschrieben wird (Store::upsertMiniserver()) - eine
-- reine Umbenennung von `name` waere beim naechsten Poll wieder weg. Bleibt
-- NULL/leer, solange niemand manuell umbenannt hat; Store::miniservers()
-- liefert dann unveraendert den synchronisierten Namen.
ALTER TABLE fm_miniserver
  ADD COLUMN display_name VARCHAR(190) NULL AFTER name;
