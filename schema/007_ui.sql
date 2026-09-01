-- Nutzer des Partners. Ein Konto, das sich anmelden darf.
--
-- pw_hash traegt einen Argon2id-Hash aus password_hash(); die Laenge ist
-- nicht garantiert stabil, deshalb VARCHAR(255) und kein Index darauf.
--
-- totp_secret und recovery sind NULL, solange kein zweiter Faktor gesetzt
-- ist. recovery haelt die Wiederherstellungscodes als Hash, durch Komma
-- getrennt - ein verbrauchter wird geleert, nicht entfernt, damit die Zahl
-- der verbleibenden ablesbar bleibt.
CREATE TABLE fm_puser (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email        VARCHAR(190) NOT NULL,
  pw_hash      VARCHAR(255) NOT NULL,
  -- Vorgabe bewusst 'betrachter', die KLEINSTE Rolle (Spec 7.0.2): Wer eine
  -- Zeile ohne Rollenangabe einfuegt, soll die geringste Berechtigung
  -- bekommen, nicht die hoechste. Bis 009_rollen.sql stand hier 'admin' -
  -- eine Rolle, die es nicht mehr gibt und die auf Rang 0 fiele; das war
  -- sicher, aber irrefuehrend.
  rolle        VARCHAR(16)  NOT NULL DEFAULT 'betrachter',
  mfa_typ      VARCHAR(8)   NOT NULL DEFAULT '',
  totp_secret  VARCHAR(64)  NULL,
  mfa_mail     VARCHAR(190) NULL,
  recovery     TEXT         NULL,
  state        VARCHAR(16)  NOT NULL DEFAULT 'active',
  last_login   INT UNSIGNED NULL,
  created_at   INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sitzungen. Gespeichert wird NUR der Hash der Sitzungs-ID: wer diese
-- Tabelle liest, kann damit keine Sitzung uebernehmen.
--
-- PHPs eigene Sitzungsverwaltung wird bewusst nicht benutzt - ihr
-- save_path zeigt beim Hoster auf ein gemeinsames Verzeichnis, lesbar fuer
-- andere Kunden desselben Servers.
CREATE TABLE fm_psession (
  sid_hash   CHAR(64)     NOT NULL PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  pending    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  herkunft   VARCHAR(64)  NOT NULL DEFAULT '',
  created_at INT UNSIGNED NOT NULL,
  last_seen  INT UNSIGNED NOT NULL,
  expires_at INT UNSIGNED NOT NULL,
  KEY idx_user (user_id),
  KEY idx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Anmeldeversuche, fuer die Verzoegerung. Je Konto UND je Herkunft, damit
-- ein Angreifer aus einem Netz nicht das Konto fuer den Partner sperrt.
CREATE TABLE fm_login_try (
  id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email     VARCHAR(190) NOT NULL,
  herkunft  VARCHAR(64)  NOT NULL,
  ts        INT UNSIGNED NOT NULL,
  KEY idx_email_ts (email, ts),
  KEY idx_herkunft_ts (herkunft, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Wer hat wann was ausgeloest. Geschrieben VOR der Ausfuehrung, damit auch
-- ein abgestuerzter Auftrag in der Spur steht.
CREATE TABLE fm_audit (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ts         INT UNSIGNED NOT NULL,
  user_id    INT UNSIGNED NULL,
  email      VARCHAR(190) NOT NULL DEFAULT '',
  herkunft   VARCHAR(64)  NOT NULL DEFAULT '',
  aktion     VARCHAR(32)  NOT NULL,
  site_id    VARCHAR(190) NOT NULL DEFAULT '',
  detail     VARCHAR(190) NOT NULL DEFAULT '',
  KEY idx_ts (ts),
  KEY idx_site (site_id, ts),
  KEY idx_aktion (aktion, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
