-- Zaehlt Auslieferungsversuche eines Auftrags. Ohne diese Grenze wuerde ein
-- Auftrag, den der Agent dauerhaft nicht ausfuehren kann, endlos wiederholt:
-- jeder Poll liefert 'queued' und 'delivered' erneut aus, damit eine
-- verlorengegangene Quittung keinen Auftrag verschluckt. Ab drei Versuchen
-- ohne Quittung wird der Auftrag stattdessen als 'failed' abgeschlossen.
ALTER TABLE fm_job ADD COLUMN attempts INT UNSIGNED NOT NULL DEFAULT 0;
