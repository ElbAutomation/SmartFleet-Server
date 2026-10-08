-- Standortweite Nummern (Spec 2026-10-06-mehrere-geraete, 3.2). Das erste
-- Geraet behaelt msno 0, seine Miniserver behalten 1..n: keine Datenumstellung.
-- msno_next ist der Zaehler; Nummern werden nie wiederverwendet (eine geloeschte
-- und neu vergebene Nummer machte z.B. einen alten Freigabe-Link wieder scharf).
ALTER TABLE fm_site ADD COLUMN msno_next INT UNSIGNED NOT NULL DEFAULT 0;

-- fm_nummer: die Nummer, die alle uebrigen Tabellen benutzen. device_id ist
-- bei art='geraet' das Geraet selbst, bei art='ms' der Besitzer (NULL = ohne
-- Geraet). idx_serial bewusst ohne UNIQUE: steht derselbe Miniserver zweimal
-- in general.json, gaebe es im Bestand sonst einen Migrationsfehler.
CREATE TABLE IF NOT EXISTS fm_nummer (
  site_id   VARCHAR(190) NOT NULL,
  msno      INT UNSIGNED NOT NULL,
  art       VARCHAR(8)   NOT NULL,
  serial    VARCHAR(190) NOT NULL DEFAULT '',
  device_id VARCHAR(190) NULL,
  PRIMARY KEY (site_id, msno),
  KEY idx_serial (site_id, art, serial),
  KEY idx_device (device_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- fm_lokal: wie ein Geraet seine Miniserver nummeriert. zuletzt = letzte
-- Probe, in der das Geraet diese Nummer gefuehrt hat.
CREATE TABLE IF NOT EXISTS fm_lokal (
  device_id VARCHAR(190) NOT NULL,
  lokal_no  INT UNSIGNED NOT NULL,
  msno      INT UNSIGNED NOT NULL,
  zuletzt   INT UNSIGNED NULL,
  PRIMARY KEY (device_id, lokal_no),
  KEY idx_msno (msno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO fm_nummer (site_id, msno, art, serial, device_id)
SELECT d.site_id, 0, 'geraet', COALESCE(d.serial, ''), d.id FROM fm_device d;

INSERT IGNORE INTO fm_nummer (site_id, msno, art, serial, device_id)
SELECT m.site_id, m.msno, 'ms', m.serial, m.site_id FROM fm_miniserver m WHERE m.msno > 0;

INSERT IGNORE INTO fm_lokal (device_id, lokal_no, msno, zuletzt)
SELECT m.site_id, m.msno, m.msno, m.last_seen FROM fm_miniserver m WHERE m.msno > 0;

UPDATE fm_site s SET msno_next = 1 + GREATEST(
  COALESCE((SELECT MAX(m.msno) FROM fm_miniserver m WHERE m.site_id = s.id), 0),
  COALESCE((SELECT MAX(b.msno) FROM fm_backup b WHERE b.site_id = s.id), 0),
  COALESCE((SELECT MAX(p.msno) FROM fm_ms_projekt p WHERE p.site_id = s.id), 0));
