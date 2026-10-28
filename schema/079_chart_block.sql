-- Chartwerte abgeschlossener Tage als ein Block je Reihe, Stufe und Tag
-- (Serveroptimierung Stufe 4, Entscheidung 2026-10-26): binaer kodiert und,
-- wo zlib da ist, gepackt. Gemessen an echten Werten 2,3 B je Punkt statt
-- 250-357 B als Zeile in fm_chart_data. Der laufende und der letzte Tag
-- bleiben Zeilen (Eingang, Verdichtung und Anzeige der letzten Stunden
-- unveraendert); FM\ChartBlock::archivieren() packt aeltere Tage und loescht
-- deren Zeilen. tag = Tagesanfang UTC (Unix-Sekunden). format: 1 = roh,
-- 2 = gzcompress.
CREATE TABLE IF NOT EXISTS fm_chart_block (
  site_id VARCHAR(190) NOT NULL,
  msno    INT UNSIGNED NOT NULL,
  skey    VARCHAR(32)  NOT NULL,
  step    INT UNSIGNED NOT NULL,
  tag     INT UNSIGNED NOT NULL,
  format  TINYINT UNSIGNED NOT NULL,
  daten   MEDIUMBLOB   NOT NULL,
  PRIMARY KEY (site_id, msno, skey, step, tag),
  KEY idx_tag (step, tag)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
