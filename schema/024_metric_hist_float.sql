-- Speicherplatz: vmin/vmax/vsum von DOUBLE (8 Byte) auf FLOAT (4 Byte).
--
-- Das sind die drei groessten Spalten von fm_metric_hist - die Tabelle, die
-- ueber die gesamte Retention hinweg anwaechst (anders als fm_metric_live,
-- das je Metrik nur eine Zeile ueberschreibt). Die Werte sind Messwerte
-- (Prozent, Grad, Fehlerzaehler), keine Betraege - FLOATs 24-Bit-Mantisse
-- stellt Ganzzahlen bis 2^24 (~16,7 Mio.) exakt dar und reicht fuer diese
-- Groessenordnungen bequem.
ALTER TABLE fm_metric_hist
  MODIFY COLUMN vmin FLOAT NOT NULL,
  MODIFY COLUMN vmax FLOAT NOT NULL,
  MODIFY COLUMN vsum FLOAT NOT NULL;
