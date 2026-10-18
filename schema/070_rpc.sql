-- Fernwartungssitzung des Gateways per JSON-RPC (Spec
-- 2026-10-11-esp32-p4b-fernwartung, 5). Eine Sitzung je rpc_open-Auftrag
-- (id = fm_job.id), darin die Aufrufe aus dem Popup. fm_rpc traegt eine
-- eigene site_id, damit Store::deleteSite() sie ohne Sonderfall mitnimmt.
CREATE TABLE IF NOT EXISTS fm_rpc_sitzung (
  id           BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  site_id      VARCHAR(190) NOT NULL,
  device_id    VARCHAR(190) NOT NULL,
  von          INT UNSIGNED NULL,
  geoeffnet_at INT UNSIGNED NULL,
  ablauf       INT UNSIGNED NOT NULL,
  letzter_poll INT UNSIGNED NULL,
  zuschauer_at INT UNSIGNED NULL,
  fehler       VARCHAR(32) NULL,
  ende_grund   VARCHAR(32) NULL,
  ende_at      INT UNSIGNED NULL,
  KEY k_geraet (device_id, id),
  KEY k_site (site_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_rpc (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  site_id     VARCHAR(190) NOT NULL,
  sitzung     BIGINT UNSIGNED NOT NULL,
  methode     VARCHAR(32) NOT NULL,
  params      TEXT NULL,
  state       VARCHAR(12) NOT NULL,
  ergebnis    MEDIUMTEXT NULL,
  von         INT UNSIGNED NULL,
  created_at  INT UNSIGNED NOT NULL,
  abgeholt_at INT UNSIGNED NULL,
  fertig_at   INT UNSIGNED NULL,
  KEY k_sitzung (sitzung, state),
  KEY k_site (site_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
