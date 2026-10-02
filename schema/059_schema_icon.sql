-- Symbole an Elementen des Systemschemas (Spec 2026-09-30-schema-symbole).
--
-- icon          Name aus FM\SchemaIconKatalog, NULL = kein Symbol. Jedes
--               bestehende Element bleibt damit unveraendert.
-- icon_pos      'vorn' (vor Beschriftung bzw. Wert) oder 'hinten' (nach
--               der Einheit). Gilt auch fuer die Symbole je Zustand.
-- icon_fill     gefuellte Fassung des Symbols.
-- icon_farbe    '#RRGGBB', NULL = Schriftfarbe des Elements.
-- icon_zustand  NUR beim Systemwert: JSON mit den Symbolen fuer die Werte 0
--               und 1, {"0":{"icon":..,"fill":..,"farbe":..},"1":{..}}.
--               TEXT statt JSON-Typ (gemeinsamer Kern von MySQL und
--               MariaDB). NULL = kein Symbol je Zustand.
ALTER TABLE fm_schema_element
  ADD COLUMN icon         VARCHAR(40) NULL,
  ADD COLUMN icon_pos     VARCHAR(6)  NOT NULL DEFAULT 'vorn',
  ADD COLUMN icon_fill    TINYINT(1)  NOT NULL DEFAULT 0,
  ADD COLUMN icon_farbe   CHAR(7)     NULL,
  ADD COLUMN icon_zustand TEXT        NULL;
