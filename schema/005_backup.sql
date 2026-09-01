-- Backups je Standort und Miniserver.
-- Der Fingerabdruck ist inhaltsbasiert (nicht der ZIP-Hash) und dient dem
-- Vergleich "hat sich etwas geaendert". sha256 prueft die Uebertragung.
CREATE TABLE fm_backup (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  site_id     VARCHAR(190) NOT NULL,
  msno        INT UNSIGNED NOT NULL,
  ts          INT UNSIGNED NOT NULL,
  scope       VARCHAR(32)  NOT NULL DEFAULT 'system',
  fingerprint CHAR(64)     NOT NULL,
  sha256      CHAR(64)     NOT NULL,
  size        BIGINT UNSIGNED NOT NULL,
  files       INT UNSIGNED NOT NULL DEFAULT 0,
  name        VARCHAR(190) NOT NULL,
  created_at  INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_fp (site_id, msno, fingerprint),
  KEY idx_site_ms (site_id, msno, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Laufende Uebertragungen. Stuecke kommen der Reihe nach; received ist die
-- Zahl der bereits angenommenen. Wiederaufsetzen heisst "weiter bei received".
CREATE TABLE fm_backup_upload (
  id          CHAR(32)     NOT NULL PRIMARY KEY,
  site_id     VARCHAR(190) NOT NULL,
  msno        INT UNSIGNED NOT NULL,
  ts          INT UNSIGNED NOT NULL,
  scope       VARCHAR(32)  NOT NULL DEFAULT 'system',
  fingerprint CHAR(64)     NOT NULL,
  sha256      CHAR(64)     NOT NULL,
  size        BIGINT UNSIGNED NOT NULL,
  files       INT UNSIGNED NOT NULL DEFAULT 0,
  chunks      INT UNSIGNED NOT NULL,
  received    INT UNSIGNED NOT NULL DEFAULT 0,
  tmp_name    VARCHAR(190) NOT NULL,
  created_at  INT UNSIGNED NOT NULL,
  updated_at  INT UNSIGNED NOT NULL,
  KEY idx_site (site_id),
  KEY idx_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Der Nachweis, dass die Ablage wirklich gesperrt ist.
-- Geprueft wird von AUSSEN durch den Agenten - der Server kann es nicht
-- selbst, weil curl und allow_url_fopen nicht zum kleinsten gemeinsamen
-- Nenner gehoeren. Solange hier keine 403 steht, weist backup/init ab.
CREATE TABLE fm_backup_guard (
  k          VARCHAR(64)  NOT NULL PRIMARY KEY,
  canary     VARCHAR(190) NOT NULL DEFAULT '',
  status     INT NOT NULL DEFAULT 0,
  checked_at INT UNSIGNED NULL,
  note       VARCHAR(190) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
