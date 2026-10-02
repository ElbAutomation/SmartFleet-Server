-- Charts: vom Partner gewaehlte Bausteinausgaenge (Katalog, Auswahl, Werte).
-- Werte in fm_chart_data: Mittelwert = vsum / n, Maximum = vmax.
-- gen kennzeichnet eine Katalog-Uebertragung; ein Lauf ersetzt die alte.

CREATE TABLE fm_chart_katalog (
  site_id    VARCHAR(190) NOT NULL,
  msno       INT UNSIGNED NOT NULL,
  block_uuid VARCHAR(64)  NOT NULL,
  out_name   VARCHAR(32)  NOT NULL,
  gen        VARCHAR(16)  NOT NULL DEFAULT '',
  block_name VARCHAR(190) NOT NULL DEFAULT '',
  raum       VARCHAR(190) NOT NULL DEFAULT '',
  kategorie  VARCHAR(190) NOT NULL DEFAULT '',
  typ        VARCHAR(64)  NOT NULL DEFAULT '',
  einheit    VARCHAR(32)  NOT NULL DEFAULT '',
  wert       DOUBLE       NULL,
  wert_ts    INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (site_id, msno, block_uuid, out_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fm_chart_sel (
  site_id      VARCHAR(190) NOT NULL,
  msno         INT UNSIGNED NOT NULL,
  block_uuid   VARCHAR(64)  NOT NULL,
  out_name     VARCHAR(32)  NOT NULL,
  skey         VARCHAR(32)  NOT NULL,
  label        VARCHAR(190) NOT NULL DEFAULT '',
  angelegt_at  INT UNSIGNED NOT NULL DEFAULT 0,
  angelegt_von VARCHAR(190) NOT NULL DEFAULT '',
  PRIMARY KEY (site_id, msno, block_uuid, out_name),
  KEY idx_skey (site_id, msno, skey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fm_chart_data (
  site_id    VARCHAR(190) NOT NULL,
  msno       INT UNSIGNED NOT NULL,
  skey       VARCHAR(32)  NOT NULL,
  step       INT UNSIGNED NOT NULL,
  bucket     INT UNSIGNED NOT NULL,
  vsum       DOUBLE       NOT NULL,
  vmax       DOUBLE       NOT NULL,
  n          INT UNSIGNED NOT NULL,
  verdichtet TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (site_id, msno, skey, step, bucket),
  KEY idx_rollup (step, bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
