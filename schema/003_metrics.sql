-- Telemetrie.
--
-- Zwei Tabellen mit verschiedenen Aufgaben: fm_metric_live traegt genau eine
-- Zeile je Metrik und wird ueberschrieben - daraus liest die Uebersicht, und
-- zwar unabhaengig davon, wie gross die Historie geworden ist.
-- fm_metric_hist sammelt an, aber nur fuer eine Teilmenge der Metriken.
--
-- Spaltenname mkey statt key: KEY ist in MySQL ein reserviertes Wort.
-- DOUBLE statt DECIMAL: die Werte sind Messwerte, keine Betraege.

CREATE TABLE fm_metric_live (
  site_id VARCHAR(190) NOT NULL,
  scope   VARCHAR(8)   NOT NULL,
  msno    INT UNSIGNED NOT NULL DEFAULT 0,
  mkey    VARCHAR(64)  NOT NULL,
  val     DOUBLE       NULL,
  ts      INT UNSIGNED NOT NULL,
  PRIMARY KEY (site_id, scope, msno, mkey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fm_metric_hist (
  site_id VARCHAR(190) NOT NULL,
  scope   VARCHAR(8)   NOT NULL,
  msno    INT UNSIGNED NOT NULL DEFAULT 0,
  mkey    VARCHAR(64)  NOT NULL,
  step    INT UNSIGNED NOT NULL,
  bucket  INT UNSIGNED NOT NULL,
  vmin    DOUBLE       NOT NULL,
  vmax    DOUBLE       NOT NULL,
  vsum    DOUBLE       NOT NULL,
  n       INT UNSIGNED NOT NULL,
  PRIMARY KEY (site_id, scope, msno, mkey, step, bucket),
  KEY idx_rollup (step, bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Identitaet der Miniserver. Ein Hardware-Inventar der Extensions gibt es
-- nicht: LoxAPP3.json enthaelt keines, das wurde am 2026-08-23 geprueft.
-- Was es gibt, steht hier.
CREATE TABLE fm_miniserver (
  site_id   VARCHAR(190) NOT NULL,
  msno      INT UNSIGNED NOT NULL,
  name      VARCHAR(190) NOT NULL DEFAULT '',
  serial    VARCHAR(64)  NOT NULL DEFAULT '',
  mstype    VARCHAR(16)  NOT NULL DEFAULT '',
  project   VARCHAR(190) NOT NULL DEFAULT '',
  controls  INT UNSIGNED NOT NULL DEFAULT 0,
  reachable TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_seen INT UNSIGNED NULL,
  PRIMARY KEY (site_id, msno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
