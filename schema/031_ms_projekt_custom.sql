-- Eigene, vom Partner hochgeladene Projektdateien - separat von
-- fm_ms_projekt (automatische Sicherung).
CREATE TABLE fm_ms_projekt_custom (
  id                CHAR(32)     NOT NULL PRIMARY KEY,
  site_id           VARCHAR(190) NOT NULL,
  msno              INT UNSIGNED NOT NULL,
  dateiname         VARCHAR(190) NOT NULL,
  anzeigename       VARCHAR(190) NOT NULL,
  size              BIGINT UNSIGNED NOT NULL,
  sha256            CHAR(64)     NOT NULL,
  config_version    VARCHAR(32)  NULL,
  creator           VARCHAR(190) NULL,
  cust              VARCHAR(190) NULL,
  config_ts         INT UNSIGNED NULL,
  herkunft          VARCHAR(16)  NOT NULL,
  hochgeladen_von    INT UNSIGNED NULL,
  hochgeladen_email  VARCHAR(190) NULL,
  hochgeladen_at     INT UNSIGNED NOT NULL,
  aktualisiert_at    INT UNSIGNED NOT NULL,
  ausgecheckt_von    INT UNSIGNED NULL,
  ausgecheckt_email  VARCHAR(190) NULL,
  ausgecheckt_at     INT UNSIGNED NULL,
  KEY idx_site_ms (site_id, msno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fm_ms_projekt_custom_upload (
  id                CHAR(32)     NOT NULL PRIMARY KEY,
  site_id           VARCHAR(190) NOT NULL,
  msno              INT UNSIGNED NOT NULL,
  anzeigename       VARCHAR(190) NOT NULL,
  size              BIGINT UNSIGNED NOT NULL,
  sha256            CHAR(64)     NOT NULL,
  chunks            INT UNSIGNED NOT NULL,
  received          INT UNSIGNED NOT NULL DEFAULT 0,
  tmp_name          VARCHAR(190) NOT NULL,
  checkin_fuer      CHAR(32)     NULL,
  hochgeladen_von   INT UNSIGNED NOT NULL,
  hochgeladen_email VARCHAR(190) NOT NULL,
  created_at        INT UNSIGNED NOT NULL,
  updated_at        INT UNSIGNED NOT NULL,
  KEY idx_site (site_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
