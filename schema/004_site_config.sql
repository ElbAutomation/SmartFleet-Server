-- Konfiguration je Standort, vom Partner am Server gesetzt.
--
-- Getrennt von fm_site_desired: dessen Inhalt geht im sync-Response an den
-- Agenten - Retention und Historien-Teilmenge sind aber Serverwissen ueber
-- einen Standort und haben auf dem Kunden-LoxBerry nichts zu suchen.
--
-- json traegt zwei optionale Schluessel:
--   retention: Abbildung Stufe -> Sekunden (Vorgabe: Metrics::RETENTION)
--   hist_keys: Liste der Metriknamen fuer die Historie (Vorgabe: Metrics::HIST_KEYS)
-- Fehlt ein Schluessel oder ist die Konfiguration unbrauchbar, gilt die
-- jeweilige Vorgabe - siehe Metrics::retentionFor() und Metrics::histKeysFor().

CREATE TABLE fm_site_config (
  site_id    VARCHAR(190) NOT NULL PRIMARY KEY,
  json       TEXT NOT NULL,
  updated_at INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
