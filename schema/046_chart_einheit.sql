-- Einheit eines Chart-Werts aus drei Quellen. Getrennte Spalten, damit beide
-- Ueberschreibungen zuruecknehmbar bleiben: loescht der Partner seine
-- Einheit, gilt wieder die automatische, und eine LEERE Agent-Meldung darf
-- die aus der Projektdatei nicht ausloeschen (bei benannten Ausgaengen
-- meldet der Agent bauartbedingt nie eine - gemessen 0 von 92).
--
-- fm_chart_sel.einheit erlaubt NULL, und der Unterschied traegt Bedeutung:
--   NULL = keine Ueberschreibung, die automatische gilt
--   ''   = ausdruecklich KEINE Einheit anzeigen
--   Text = eigene Einheit
-- Ein Sentinel-Wert in derselben Spalte waere der naheliegende Weg und ist
-- verworfen: jede Zeichenkette, die als Sperrwert dient, kann jemand als
-- Einheit eintippen.

ALTER TABLE fm_chart_katalog ADD COLUMN einheit VARCHAR(32) NOT NULL DEFAULT '';
ALTER TABLE fm_chart_wert    ADD COLUMN einheit VARCHAR(32) NOT NULL DEFAULT '';
ALTER TABLE fm_chart_sel     ADD COLUMN einheit VARCHAR(32) NULL DEFAULT NULL;

-- Den Stand leeren, NICHT den Katalog: ohne Marker meldet
-- ChartKatalog::zustand() "bauen", der naechste Aufruf des Reiters baut neu,
-- und bis dahin steht der alte Katalog vollstaendig da - nur ohne Einheiten.
-- Ein Leeren des Katalogs selbst haette den Reiter bis zum ersten Neubau
-- leer gezeigt.
DELETE FROM fm_chart_katalog_stand;
