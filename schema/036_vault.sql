CREATE TABLE fm_vault (
  site_id     VARCHAR(190) NOT NULL,
  kdf_salt    VARCHAR(64)  NOT NULL,
  kdf_iter    INT UNSIGNED NOT NULL,
  ident_pub   VARCHAR(64)  NOT NULL,
  enc_pub     VARCHAR(64)  NOT NULL,
  enc_sig     VARCHAR(128) NOT NULL,
  key_version INT UNSIGNED NOT NULL,
  ring_wrap   MEDIUMTEXT   NOT NULL,
  updated_at  INT UNSIGNED NOT NULL,
  PRIMARY KEY (site_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fm_vault_entry (
  site_id     VARCHAR(190) NOT NULL,
  entry_key   VARCHAR(190) NOT NULL,
  key_version INT UNSIGNED NOT NULL,
  rev         INT UNSIGNED NOT NULL DEFAULT 1,
  cipher      MEDIUMTEXT   NOT NULL,
  updated_at  INT UNSIGNED NOT NULL,
  PRIMARY KEY (site_id, entry_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
