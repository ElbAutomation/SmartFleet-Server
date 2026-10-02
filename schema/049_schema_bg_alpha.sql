-- Deckkraft des Elementhintergrunds in Prozent (Nutzerwunsch 2026-09-27).
--
-- Bis hierher war der Hintergrund ein Entweder-oder: bg_farbe NULL hiess
-- "transparent", ein Farbwert hiess "voll deckend". Der Partner will
-- dazwischen waehlen koennen - ein Wert auf einem Grundriss soll lesbar
-- sein, ohne den Grundriss darunter zu verdecken.
--
-- 100 als Vorgabe ist genau das bisherige Verhalten: Jedes bestehende
-- Element behaelt seinen Hintergrund unveraendert.
--
-- bg_farbe NULL bleibt daneben bestehen und heisst weiterhin "gar kein
-- Hintergrund". Zwei Wege zum selben Ergebnis (NULL oder alpha 0) sind
-- Absicht: Die Zeilen von vor dieser Migration tragen NULL, und sie
-- nachtraeglich auf eine Farbe mit alpha 0 umzuschreiben hiesse, eine Farbe
-- zu erfinden, die niemand gewaehlt hat.
ALTER TABLE fm_schema_element
  ADD COLUMN bg_alpha TINYINT UNSIGNED NOT NULL DEFAULT 100;
