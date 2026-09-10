-- Geraetebaum von /data/status (agent/lib/FM/Miniserver.pm::devicetree()) -
-- unveraendertes JSON {tag,attrs,children}, kein Verlauf gewuenscht, deshalb
-- kein eigenes Historien-Schema wie bei fm_metric_hist. MEDIUMTEXT statt
-- TEXT: bei einer grossen Anlage (mehrere hundert 1-Wire-Sensoren/Extensions)
-- soll die 64-KB-Grenze von TEXT nicht ueberraschend zuschlagen.
ALTER TABLE fm_miniserver
  ADD COLUMN devicetree    MEDIUMTEXT   NULL AFTER controls,
  ADD COLUMN devicetree_at INT UNSIGNED NULL AFTER devicetree;
