-- Rollen pro Standort (Gold-Merkmal, Matrix-Schluessel 'rollen', siehe
-- FM\Rollen::LIZENZ_FEATURE). rolle_modus entscheidet, ob fm_puser.rolle ('global',
-- wie bisher) oder fm_puser_site_rolle ('pro_standort') die wirksame Rolle
-- liefert. fm_puser.rolle bleibt bei 'pro_standort' unveraendert gespeichert
-- (FM\Rollen::rolleAmStandort()), nur die WIRKUNG wechselt.
ALTER TABLE fm_puser
  ADD COLUMN rolle_modus VARCHAR(16) NOT NULL DEFAULT 'global' AFTER rolle;

-- Keine Zeile bedeutet KEIN ZUGRIFF - es gibt bewusst keinen Rollenwert
-- "kein_zugriff" (siehe FM\Rollen::darfAmStandort()).
CREATE TABLE fm_puser_site_rolle (
  puser_id INT UNSIGNED NOT NULL,
  site_id  VARCHAR(190) NOT NULL,
  rolle    VARCHAR(16)  NOT NULL,
  PRIMARY KEY (puser_id, site_id),
  KEY idx_site (site_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
