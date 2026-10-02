-- Chart-Freigabe: ein Zufalls-Link je Chart (site_id+msno+art+ziel), oeffentlich
-- oder login-pflichtig ansehbar ueber share.php. Siehe
-- Spec 2026-09-22-chart-freigabe.
CREATE TABLE fm_chart_freigabe (
  id            VARCHAR(190) NOT NULL PRIMARY KEY,
  site_id       VARCHAR(190) NOT NULL,
  msno          INT UNSIGNED NOT NULL,
  art           VARCHAR(8)   NOT NULL,
  ziel          VARCHAR(190) NOT NULL,
  token         CHAR(48)     NOT NULL,
  login_pflicht TINYINT(1)   NOT NULL DEFAULT 1,
  stufe         VARCHAR(8)   NOT NULL DEFAULT 'fein',
  zoom          VARCHAR(16)  NULL,
  created_at    INT UNSIGNED NOT NULL,
  updated_at    INT UNSIGNED NOT NULL,
  created_by    INT UNSIGNED NULL,
  UNIQUE KEY idx_ziel (site_id, msno, art, ziel),
  UNIQUE KEY idx_token (token),
  KEY idx_site (site_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
