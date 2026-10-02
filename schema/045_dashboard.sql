-- Dashboards: frei zusammengestellte Kachelansichten je Standort oder je
-- Miniserver. Siehe Spec 2026-09-23-dashboards.
--
-- msno ist NULL bei einem Standort-Dashboard und NICHT 0: 0 ist bereits der
-- LoxBerry, eine 0 wuerde beide Faelle verschmelzen. NULL steht hier in
-- keinem UNIQUE-Index, die MySQL-Falle (NULL kollidiert nie mit NULL) greift
-- also nicht.
CREATE TABLE fm_dashboard (
  id         VARCHAR(190) NOT NULL PRIMARY KEY,
  site_id    VARCHAR(190) NOT NULL,
  msno       INT UNSIGNED NULL,
  name       VARCHAR(120) NOT NULL,
  created_at INT UNSIGNED NOT NULL,
  updated_at INT UNSIGNED NOT NULL,
  created_by INT UNSIGNED NULL,
  KEY idx_site (site_id, msno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- site_id steht hier, obwohl es schon am Dashboard haengt: ohne die Spalte
-- koennten Store::deleteSite()/deleteMiniserver() die Kacheln nicht mit ihrer
-- generischen Schleife erfassen, sondern braeuchten eine Unterabfrage - eine
-- Sonderbehandlung genau in dem Code, dessen Wert darin besteht, dass er fuer
-- jede Tabelle gleich aussieht.
--
-- KEIN UNIQUE ueber (dashboard_id, art, msno, ziel): derselbe Wert darf
-- zweimal auf einem Dashboard liegen, einmal als 24-Std.-Verlauf und einmal
-- als Stundenwerte. Genau deshalb stehen stufe/zoom an der Kachel.
CREATE TABLE fm_dashboard_kachel (
  id           VARCHAR(190) NOT NULL PRIMARY KEY,
  dashboard_id VARCHAR(190) NOT NULL,
  site_id      VARCHAR(190) NOT NULL,
  art          VARCHAR(16)  NOT NULL,
  msno         INT UNSIGNED NOT NULL,
  ziel         VARCHAR(190) NOT NULL,
  x            TINYINT  UNSIGNED NOT NULL DEFAULT 0,
  y            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  w            TINYINT  UNSIGNED NOT NULL DEFAULT 4,
  h            TINYINT  UNSIGNED NOT NULL DEFAULT 3,
  stufe        VARCHAR(8)   NOT NULL DEFAULT 'fein',
  zoom         VARCHAR(16)  NULL,
  KEY idx_dash (dashboard_id),
  KEY idx_site (site_id, msno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
