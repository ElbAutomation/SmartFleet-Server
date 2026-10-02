-- Charts Phase 2: Reihenfolge und Diagrammkonfiguration je aktiviertem Wert
-- (fm_chart_sel), dazu die optionale, standortweite Reihenfolge.

ALTER TABLE fm_chart_sel
  ADD COLUMN position   INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN chart_typ  VARCHAR(16)  NOT NULL DEFAULT 'linie',
  ADD COLUMN wert_modus VARCHAR(16)  NOT NULL DEFAULT 'avg';

CREATE TABLE fm_chart_site_order (
  site_id    VARCHAR(190) NOT NULL,
  msno       INT UNSIGNED NOT NULL,
  block_uuid VARCHAR(64)  NOT NULL,
  out_name   VARCHAR(32)  NOT NULL,
  position   INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (site_id, msno, block_uuid, out_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
