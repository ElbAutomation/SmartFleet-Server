-- Verdichtungsmarkierung statt Loeschung (Fix-Runde 3, Nutzerfund 2026-09-09).
--
-- FM\Metrics::rollup() hat die 5-Minuten-Zeile bisher SOFORT geloescht,
-- sobald sie in die Stunden-Stufe eingeflossen ist - dadurch ueberlebte eine
-- 5-Minuten-Zeile hoechstens bis zum Ende ihrer eigenen Stunde (0-59
-- Minuten), nie die volle Tages-Retention aus FM\Metrics::RETENTION[300].
-- Diese Spalte ersetzt die Loeschung als "fertig verdichtet"-Signal: rollup()
-- markiert nur noch (0 -> 1) statt zu loeschen, prune() entfernt die Zeile
-- weiterhin unveraendert nach Ablauf ihrer eigenen Retention - unabhaengig
-- vom Markierungsstand. Details in FM\Metrics::rollup().
ALTER TABLE fm_metric_hist
  ADD COLUMN verdichtet TINYINT UNSIGNED NOT NULL DEFAULT 0;
