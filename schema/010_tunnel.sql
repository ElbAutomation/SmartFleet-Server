-- Challenge fuer den privilegierten Job "Tunnel oeffnen" (Spec 4.3).
-- Die Nonce ist CHAR(22): base64url ohne Fuellzeichen ueber 16 Byte aus
-- random_bytes(), wie fm_nonce (schema/001_init.sql) fuer den
-- Request-Replay-Schutz.
--
-- expires_at statt eines TTL-Felds: Challenge::einloesen() vergleicht direkt
-- gegen "jetzt" in einer einzigen DELETE-Anweisung (siehe Challenge.php) -
-- keine zweite Berechnung, die vom Erzeugen abweichen koennte.
CREATE TABLE IF NOT EXISTS fm_challenge (
  nonce      CHAR(22)     NOT NULL PRIMARY KEY,
  site_id    VARCHAR(190) NOT NULL,
  expires_at INT UNSIGNED NOT NULL,
  created_at INT UNSIGNED NOT NULL,
  KEY idx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;
