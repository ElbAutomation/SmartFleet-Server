-- Alarmmanagement: Regeln je Standort, ihre Empfaenger und die Laufzustaende
-- je Regel und Ziel (Geraet bzw. Meldung). Ersetzt fm_alarm aus Subsystem 6;
-- die Tabelle wird hier geleert und verschwindet mit dem Zusammenfassen des
-- Schemas vor dem ersten Release.
--
-- dauer_s/erinnern_s: NULL = Standortvorgabe (fm_site_config), 0 = sofort
-- bzw. nie. standard_key ist nur bei Regeln aus dem Standardkatalog gesetzt;
-- der eindeutige Schluessel verhindert, dass derselbe Eintrag zweimal
-- angelegt wird (NULL darf mehrfach vorkommen).
CREATE TABLE fm_alarm_regel (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  site_id       VARCHAR(190) NOT NULL,
  titel         VARCHAR(190) NOT NULL,
  beschreibung  VARCHAR(500) NOT NULL DEFAULT '',
  aktiv         TINYINT UNSIGNED NOT NULL DEFAULT 1,
  geraet        VARCHAR(8)   NOT NULL,
  msno          INT UNSIGNED NULL,
  quelle        VARCHAR(12)  NOT NULL,
  quelle_key    VARCHAR(64)  NOT NULL DEFAULT '',
  operator      VARCHAR(8)   NOT NULL,
  schwelle      VARCHAR(32)  NOT NULL DEFAULT '',
  schweregrad   VARCHAR(8)   NOT NULL,
  dauer_s       INT UNSIGNED NULL,
  erinnern_s    INT UNSIGNED NULL,
  standard_key  VARCHAR(64)  NULL,
  zuletzt_at    INT UNSIGNED NULL,
  angelegt_at  INT UNSIGNED NOT NULL DEFAULT 0,
  angelegt_von  VARCHAR(190) NOT NULL DEFAULT '',
  geaendert_at  INT UNSIGNED NOT NULL DEFAULT 0,
  geaendert_von VARCHAR(190) NOT NULL DEFAULT '',
  KEY idx_site (site_id),
  UNIQUE KEY uq_standard (site_id, standard_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- art: rolle (wert = Rollenschluessel), nutzer (wert = fm_puser.id),
-- mail (wert = Adresse ohne Login, kleingeschrieben).
CREATE TABLE fm_alarm_empfaenger (
  regel_id INT UNSIGNED NOT NULL,
  art      VARCHAR(8)   NOT NULL,
  wert     VARCHAR(190) NOT NULL,
  PRIMARY KEY (regel_id, art, wert)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ziel: g:standort, g:<msno> (Zustandsalarme) oder m:<sha1> (Meldung).
-- seit = Beginn der aktuellen Phase (Mindestdauer), alarm_seit = Beginn des
-- Alarms (Anzeige "ausgeloest seit").
CREATE TABLE fm_alarm_zustand (
  regel_id    INT UNSIGNED NOT NULL,
  ziel        VARCHAR(64)  NOT NULL,
  phase       VARCHAR(10)  NOT NULL,
  seit        INT UNSIGNED NOT NULL,
  alarm_seit  INT UNSIGNED NULL,
  gemeldet_at INT UNSIGNED NULL,
  wert        VARCHAR(190) NOT NULL DEFAULT '',
  PRIMARY KEY (regel_id, ziel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Der Alarmlauf liest "Meldungen seit dem letzten Lauf" ueber last_ts: eine
-- wiederkehrende Meldung erhoeht nur n und last_ts, ihre id bleibt.
ALTER TABLE fm_event ADD KEY idx_last_ts (last_ts);

DELETE FROM fm_alarm;
