-- Aktueller Programmstand (LoxPlan) je Miniserver - anders als fm_backup
-- IMMER nur die neueste Version, keine Generationen (siehe Projekt.php-
-- Klassenkommentar).
CREATE TABLE fm_ms_projekt (
  site_id         VARCHAR(190) NOT NULL,
  msno            INT UNSIGNED NOT NULL,
  quelle_ts       VARCHAR(64)  NOT NULL,
  sha256          CHAR(64)     NOT NULL,
  size            BIGINT UNSIGNED NOT NULL,
  aktualisiert_at INT UNSIGNED NOT NULL,
  PRIMARY KEY (site_id, msno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Laufende Uebertragungen, strukturgleich zu fm_backup_upload.
CREATE TABLE fm_ms_projekt_upload (
  id          CHAR(32)     NOT NULL PRIMARY KEY,
  site_id     VARCHAR(190) NOT NULL,
  msno        INT UNSIGNED NOT NULL,
  quelle_ts   VARCHAR(64)  NOT NULL,
  sha256      CHAR(64)     NOT NULL,
  size        BIGINT UNSIGNED NOT NULL,
  chunks      INT UNSIGNED NOT NULL,
  received    INT UNSIGNED NOT NULL DEFAULT 0,
  tmp_name    VARCHAR(190) NOT NULL,
  created_at  INT UNSIGNED NOT NULL,
  updated_at  INT UNSIGNED NOT NULL,
  KEY idx_site (site_id),
  KEY idx_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
