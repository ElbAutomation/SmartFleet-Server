-- Mehrere Geraete je Standort (Spec 2026-10-06-mehrere-geraete, 3.1).
-- Jeder bestehende Standort bekommt genau ein Geraet mit id = site_id: die
-- Kennung, die das Geraet in X-FM-Site schickt, bleibt damit gleich, und weder
-- Plugin noch Firmware brauchen eine Aenderung. Die Geraetespalten bleiben in
-- fm_site vorerst stehen (064 loescht sie, sobald alle Leser umgestellt sind).
CREATE TABLE IF NOT EXISTS fm_device (
  id                VARCHAR(190) NOT NULL PRIMARY KEY,
  site_id           VARCHAR(190) NOT NULL,
  pub               VARBINARY(32) NOT NULL,
  chain             TEXT NOT NULL,
  state             VARCHAR(16) NOT NULL DEFAULT 'active',
  seq               BIGINT UNSIGNED NOT NULL DEFAULT 0,
  typ               VARCHAR(16) NOT NULL DEFAULT 'loxberry',
  serial            VARCHAR(190) NULL,
  name              VARCHAR(190) NULL,
  version           VARCHAR(190) NULL,
  agent_version     VARCHAR(32) NULL,
  chip              VARCHAR(16) NULL,
  update_verfuegbar VARCHAR(32) NULL,
  update_stufe      TINYINT NULL,
  liste_at          INT UNSIGNED NULL,
  last_seen         INT UNSIGNED NULL,
  created_at        INT UNSIGNED NOT NULL,
  KEY idx_site (site_id),
  KEY idx_serial (serial)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO fm_device (id, site_id, pub, chain, state, seq, typ, serial, name, version,
                       agent_version, chip, update_verfuegbar, update_stufe, last_seen, created_at)
SELECT id, id, pub, chain, 'active', seq, agent_typ, loxberry_id, loxberry_name, loxberry_version,
       agent_version, agent_chip, update_verfuegbar, update_stufe, last_seen, created_at
FROM fm_site;
