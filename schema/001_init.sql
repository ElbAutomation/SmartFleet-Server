-- Grundschema Subsystem 1.
-- VARCHAR(190) statt (255) bei allen indizierten Textspalten: unter utf8mb4
-- ist 191 die Grenze fuer einen Index in aelteren MySQL-Fassungen. Das ist
-- der kleinste gemeinsame Nenner.
--
-- Collation immer explizit utf8mb4_unicode_ci: ohne Angabe nimmt jeder
-- Server seinen Standard (MySQL 8 utf8mb4_0900_ai_ci, den MariaDB nicht
-- kennt), und zwei Tabellen mit verschiedenen Collations lassen den ersten
-- JOIN mit "Illegal mix of collations" scheitern.

-- IF NOT EXISTS: Db::migrate() legt diese Tabelle bereits vor der
-- Migrationsschleife an, damit sie den Fortschritt selbst festhalten kann.
CREATE TABLE IF NOT EXISTS fm_meta (
  k VARCHAR(64) NOT NULL PRIMARY KEY,
  v TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE fm_partner (
  id         VARCHAR(190) NOT NULL PRIMARY KEY,
  name       VARCHAR(190) NOT NULL,
  ca_cert    TEXT NOT NULL,
  srv_chain  TEXT NOT NULL,
  created_at INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE fm_site (
  id         VARCHAR(190) NOT NULL PRIMARY KEY,
  name       VARCHAR(190) NOT NULL,
  pub        VARBINARY(32) NOT NULL,
  chain      TEXT NOT NULL,
  state      VARCHAR(16) NOT NULL DEFAULT 'active',
  seq        BIGINT UNSIGNED NOT NULL DEFAULT 0,
  last_seen  INT UNSIGNED NULL,
  created_at INT UNSIGNED NOT NULL,
  KEY idx_state (state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE fm_enroll_token (
  token_hash CHAR(64) NOT NULL PRIMARY KEY,
  site_name  VARCHAR(190) NOT NULL,
  expires_at INT UNSIGNED NOT NULL,
  used_at    INT UNSIGNED NULL,
  site_id    VARCHAR(190) NULL,
  created_at INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Replay-Schutz. Der Primaerschluessel IST die Pruefung: ein zweites
-- Einfuegen derselben Nonce schlaegt fehl, und genau daran erkennt der
-- Server die Wiederholung.
CREATE TABLE fm_nonce (
  site_id VARCHAR(190) NOT NULL,
  nonce   CHAR(22) NOT NULL,
  seen_at INT UNSIGNED NOT NULL,
  PRIMARY KEY (site_id, nonce),
  KEY idx_seen (seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE fm_job (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  site_id      VARCHAR(190) NOT NULL,
  type         VARCHAR(32) NOT NULL,
  payload      TEXT NOT NULL,
  state        VARCHAR(16) NOT NULL DEFAULT 'queued',
  idem         CHAR(32) NOT NULL,
  created_at   INT UNSIGNED NOT NULL,
  delivered_at INT UNSIGNED NULL,
  acked_at     INT UNSIGNED NULL,
  result       TEXT NULL,
  UNIQUE KEY uq_idem (site_id, idem),
  KEY idx_site_state (site_id, state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE fm_site_desired (
  site_id    VARCHAR(190) NOT NULL PRIMARY KEY,
  json       TEXT NOT NULL,
  updated_at INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;
