-- Notzugang (Spec 7.0.1) - der Weg zurueck in den Server, wenn ein verteilter
-- Rateangriff den Partner aus seinem eigenen Server aussperrt.
--
-- Gespeichert wird NUR der Hash des Schluessels (wie sid_hash in
-- fm_psession) - der Klartext existiert nur einmal, als Teil der per Mail
-- verschickten URL, und geht in keine Tabelle.
--
-- Praktisch immer hoechstens eine Zeile ohne ended_by und mit
-- expires_at > jetzt ("die aktive Episode") - siehe FM\Notzugang::
-- aktiveZeile(). Aeltere Zeilen bleiben stehen (kein Loeschen), sie tragen
-- die Ratenbegrenzung (mail_last der zuletzt angelegten Zeile) und die
-- Audit-Spur mit.
CREATE TABLE IF NOT EXISTS fm_notzugang (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  key_hash     CHAR(64) NOT NULL,
  created_at   INT UNSIGNED NOT NULL,
  expires_at   INT UNSIGNED NOT NULL,
  mail_last    INT UNSIGNED NOT NULL DEFAULT 0,
  used_at      INT UNSIGNED NULL,
  ended_by     INT UNSIGNED NULL,
  -- Wettlaufschutz: zwei gleichzeitige Requests duerften nicht zwei aktive
  -- Episoden anlegen - die zuerst verschickte URL waere sofort tot, ohne dass
  -- irgendetwas das erklaert. aktiv_marker ist NULL fuer jede nicht (mehr)
  -- aktive Zeile und genau 1 fuer die eine aktive. MySQL und MariaDB lassen in
  -- einem UNIQUE-Index beliebig viele NULL-Werte zu, aber hoechstens EINEN
  -- Datensatz mit demselben Nicht-NULL-Wert - genau das erzwingt "hoechstens
  -- eine aktive Episode gleichzeitig". Der INSERT in ausloesen() traegt
  -- aktiv_marker=1 ein; ein zweiter, gleichzeitiger INSERT scheitert mit
  -- SQLSTATE 23000, dasselbe Muster wie beim Nonce-Replay-Schutz.
  aktiv_marker TINYINT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY idx_expires (expires_at),
  UNIQUE KEY uq_aktiv (aktiv_marker)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
