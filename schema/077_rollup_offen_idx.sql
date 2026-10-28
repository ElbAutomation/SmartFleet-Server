-- Die Verdichtung sucht ihre Arbeit mit
--   WHERE step = ? AND bucket < ? AND verdichtet = 0 ORDER BY bucket LIMIT n
-- (Metrics::rollup, Chart::rollup). idx_rollup (step, bucket) enthaelt
-- verdichtet nicht: die Abfrage las ab dem aeltesten Eimer jede schon
-- verdichtete 5-Minuten-Zeile der ganzen Detailfrist - gemessen 0,6 s je
-- Minute fuer Charts in testapp-Groesse, 3,8 s je Sync fuer Systemwerte bei
-- 100 Standorten, auch wenn nichts zu tun war. Mit (step, verdichtet, bucket)
-- liest sie nur die offenen Zeilen (gemessen 2,3 ms). idx_rollup bleibt fuer
-- prune(). Serveroptimierung M1.
ALTER TABLE fm_chart_data ADD KEY idx_offen (step, verdichtet, bucket);
ALTER TABLE fm_metric_hist ADD KEY idx_offen (step, verdichtet, bucket);
