-- Meldungen aus def.log UND vom Agent (Spec 5.5). Ein Kanal, eine Tabelle -
-- der Partner soll nicht zwei Orte durchsehen muessen.
--
-- msg ist VARCHAR(190), nicht 500: indizierte Textspalten duerfen bei
-- utf8mb4 nicht darueber (191 ist die Indexgrenze aelterer MySQL-Fassungen),
-- und msg steht im Eindeutigkeitsschluessel. Der Agent kuerzt selbst schon
-- auf 500 Zeichen (FM::Events::MAX_MSG_LEN) - das ist kein Widerspruch,
-- sondern die Grenze der Datenbank. Der Server kuerzt hier ein zweites Mal
-- auf 190.
--
-- uq_dedup fasst dieselbe Meldung derselben Quelle innerhalb eines Eimers
-- zusammen: der Agent drosselt schon, aber ein fehlerhafter oder alter Agent
-- darf die Tabelle trotzdem nicht fluten. INSERT ... ON DUPLICATE KEY UPDATE
-- erhoeht dann nur den Zaehler.
CREATE TABLE fm_event (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  site_id    VARCHAR(190) NOT NULL,
  ts         INT UNSIGNED NOT NULL,
  bucket     INT UNSIGNED NOT NULL,
  sev        VARCHAR(8)   NOT NULL,
  src        VARCHAR(32)  NOT NULL,
  msno       INT UNSIGNED NOT NULL DEFAULT 0,
  msg        VARCHAR(190) NOT NULL,
  n          INT UNSIGNED NOT NULL DEFAULT 1,
  created_at INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_dedup (site_id, bucket, sev, src, msno, msg),
  KEY idx_site_ts (site_id, ts),
  KEY idx_sev (site_id, sev, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
