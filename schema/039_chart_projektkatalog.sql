-- Katalog der Chart-Werte aus der gespeicherten Projektdatei (ersetzt den
-- bisherigen, vom Agent hochgeladenen Katalog), dazu der Stand des Baus, die
-- zuletzt bekannten Werte und offene Einzelanforderungen.

DROP TABLE IF EXISTS fm_chart_katalog;

CREATE TABLE fm_chart_katalog (
  site_id    VARCHAR(190) NOT NULL,
  msno       INT UNSIGNED NOT NULL,
  block_uuid VARCHAR(64)  NOT NULL,
  out_name   VARCHAR(32)  NOT NULL,
  k_name     VARCHAR(64)  NOT NULL DEFAULT '',
  out_uuid   VARCHAR(64)  NOT NULL DEFAULT '',
  block_name VARCHAR(190) NOT NULL DEFAULT '',
  beschr     VARCHAR(255) NOT NULL DEFAULT '',
  raum       VARCHAR(190) NOT NULL DEFAULT '',
  kategorie  VARCHAR(190) NOT NULL DEFAULT '',
  typ        VARCHAR(64)  NOT NULL DEFAULT '',
  visu       TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (site_id, msno, block_uuid, out_name),
  KEY idx_name (site_id, msno, block_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fm_chart_katalog_stand (
  site_id       VARCHAR(190) NOT NULL,
  msno          INT UNSIGNED NOT NULL,
  quelle_sha256 CHAR(64)     NOT NULL,
  elemente_sha  CHAR(16)     NOT NULL,
  quelle_ts     VARCHAR(64)  NOT NULL DEFAULT '',
  gebaut_at     INT UNSIGNED NOT NULL,
  anzahl        INT UNSIGNED NOT NULL DEFAULT 0,
  zuordnung     VARCHAR(16)  NOT NULL DEFAULT 'ok',
  PRIMARY KEY (site_id, msno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- status 0 = Wert gelesen, 1 = Ausgang nicht lesbar.
CREATE TABLE fm_chart_wert (
  site_id    VARCHAR(190) NOT NULL,
  msno       INT UNSIGNED NOT NULL,
  block_uuid VARCHAR(64)  NOT NULL,
  out_name   VARCHAR(32)  NOT NULL,
  wert       DOUBLE       NULL,
  ts         INT UNSIGNED NOT NULL,
  status     TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (site_id, msno, block_uuid, out_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fm_chart_anforderung (
  site_id        VARCHAR(190) NOT NULL,
  msno           INT UNSIGNED NOT NULL,
  block_uuid     VARCHAR(64)  NOT NULL,
  out_name       VARCHAR(32)  NOT NULL,
  angefordert_at INT UNSIGNED NOT NULL,
  PRIMARY KEY (site_id, msno, block_uuid, out_name),
  KEY idx_at (angefordert_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
