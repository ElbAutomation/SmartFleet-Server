-- Aktivierte Systemwerte, die es in der Projektdatei nicht mehr gibt.
--
-- geloescht_at: NULL = vorhanden; sonst der Zeitpunkt des Katalogbaus, der
-- den Ausgang nicht mehr fand. Solange er gesetzt ist, fragt das Gateway den
-- Wert nicht ab (jede Abfrage waere ein 404 und kostete Punkte bei der
-- Application Firewall des Miniservers), der Verlauf bleibt aber stehen.
-- Die Katalogzeile bleibt dazu erhalten (ChartKatalog::bauenIntern()).
ALTER TABLE fm_chart_sel ADD COLUMN geloescht_at INT UNSIGNED NULL DEFAULT NULL;

-- Bestand: Ein Neubau vor diesem Stand hat die Katalogzeile schon entfernt.
-- Markiert wird nur, wo ein vollstaendig gebauter Katalog steht - ohne ihn
-- fehlt jede Zeile, und das hiesse nichts.
UPDATE fm_chart_sel s SET s.geloescht_at = UNIX_TIMESTAMP()
WHERE s.geloescht_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM fm_chart_katalog k
                  WHERE k.site_id = s.site_id AND k.msno = s.msno AND k.block_uuid = s.block_uuid AND k.out_name = s.out_name)
  AND EXISTS (SELECT 1 FROM fm_chart_katalog_stand t
              WHERE t.site_id = s.site_id AND t.msno = s.msno AND t.zuordnung = 'ok' AND t.anzahl > 0);

-- Damit sie in der Liste stehen, bekommen sie eine Katalogzeile mit dem Namen
-- aus ihrer Bezeichnung ("Name - Ausgang"). Raum, Typ und Kategorie sind
-- nicht mehr bekannt.
INSERT INTO fm_chart_katalog (site_id, msno, block_uuid, out_name, block_name)
SELECT s.site_id, s.msno, s.block_uuid, s.out_name,
       CASE WHEN RIGHT(s.label, CHAR_LENGTH(s.out_name) + 3) = CONCAT(' - ', s.out_name)
            THEN LEFT(s.label, CHAR_LENGTH(s.label) - CHAR_LENGTH(s.out_name) - 3) ELSE s.label END
FROM fm_chart_sel s
WHERE s.geloescht_at IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM fm_chart_katalog k
                  WHERE k.site_id = s.site_id AND k.msno = s.msno AND k.block_uuid = s.block_uuid AND k.out_name = s.out_name);
