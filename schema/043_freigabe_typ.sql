-- Token traegt jetzt ein fuehrendes Typzeichen (aktuell nur 'c' fuer Chart) -
-- share.php kann so kuenftige Freigabe-Arten (Dashboard, ...) allein anhand
-- des ersten Zeichens verzweigen, ohne das URL-Format zu aendern. Siehe
-- FM\ChartFreigabe::TYP.
ALTER TABLE fm_chart_freigabe MODIFY COLUMN token CHAR(49) NOT NULL;
