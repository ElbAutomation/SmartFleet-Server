-- Systemschema: ein hochgeladener Grundriss und darauf pixelgenau
-- platzierte Boxen. Siehe Spec 2026-09-27-systemschema.
--
-- msno ist NULL bei einem Standort-Schema und NICHT 0: 0 ist bereits der
-- LoxBerry, eine 0 wuerde beide Faelle verschmelzen. Dieselbe Regel wie bei
-- fm_dashboard; NULL steht in keinem UNIQUE-Index, die MySQL-Falle
-- (NULL kollidiert nie mit NULL) greift also nicht.
--
-- bild_w/bild_h sind die NATUERLICHEN Pixelmasse des Hintergrundbildes. Sie
-- stehen hier, weil sie die "100 %-Ansicht" definieren, auf die sich
-- schrift_pt bezieht - ohne sie muesste jede Anzeigestelle die Datei
-- aufmachen, nur um eine Schriftgroesse zu rechnen.
CREATE TABLE fm_schema (
  id         VARCHAR(190) NOT NULL PRIMARY KEY,
  site_id    VARCHAR(190) NOT NULL,
  msno       INT UNSIGNED NULL,
  name       VARCHAR(120) NOT NULL,
  bild_datei VARCHAR(190) NULL,
  bild_typ   VARCHAR(8)   NULL,
  bild_w     SMALLINT UNSIGNED NULL,
  bild_h     SMALLINT UNSIGNED NULL,
  bild_bytes INT UNSIGNED NULL,
  created_at INT UNSIGNED NOT NULL,
  updated_at INT UNSIGNED NOT NULL,
  created_by INT UNSIGNED NULL,
  KEY idx_site (site_id, msno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- site_id steht hier, obwohl es schon am Schema haengt: ohne die Spalte
-- koennten Store::deleteSite()/deleteMiniserver() die Elemente nicht mit
-- ihrer generischen Schleife (DELETE ... WHERE site_id = ?) erfassen,
-- sondern braeuchten eine Unterabfrage ueber fm_schema - eine
-- Sonderbehandlung genau in dem Code, dessen Wert darin besteht, dass er
-- fuer jede Tabelle gleich aussieht. Dieselbe Ueberlegung wie bei
-- fm_dashboard_kachel.site_id.
--
-- x/w sind Prozent der BILDBREITE, y/h Prozent der BILDHOEHE. Das bildet CSS
-- eins zu eins ab (left/width beziehen sich auf die Containerbreite,
-- top/height auf die Hoehe), und weil der Container immer das
-- Seitenverhaeltnis des Bildes haelt, ist die Skalierung in beiden
-- Richtungen dieselbe. DECIMAL statt eines Gleitkommatyps: 0,0001 %
-- Aufloesung ohne Rundungsdrift, auf einem 4000 px breiten Bild sind das
-- 0,4 Pixel.
--
-- ziel ist VARCHAR(500) und nicht VARCHAR(190) wie bei der Dashboard-Kachel:
-- eine externe URL sprengt 190 Zeichen ohne Weiteres. Die Spalte steht in
-- keinem Index, die 190er-Grenze fuer indizierte Textspalten gilt hier also
-- nicht.
--
-- zu_0/zu_1 ersetzen die ANZEIGE einer 0 bzw. 1 durch einen Text (Spec 3.6).
-- NULL heisst "keine Zuordnung"; ein leerer String ist nicht erlaubt, ein
-- Element, das bei 0 gar nichts anzeigt, sieht aus wie ein defektes.
--
-- einheit folgt fm_chart_sel.einheit: NULL = die aufgeloeste Einheit,
-- '' = ausdruecklich keine Einheit anzeigen. Ein Sentinel-Wert in derselben
-- Spalte waere der naheliegende Weg und ist verworfen - jede Zeichenkette,
-- die als Sperrwert dient, kann jemand als Einheit eintippen.
CREATE TABLE fm_schema_element (
  id            VARCHAR(190) NOT NULL PRIMARY KEY,
  schema_id     VARCHAR(190) NOT NULL,
  site_id       VARCHAR(190) NOT NULL,
  art           VARCHAR(16)  NOT NULL,
  msno          INT UNSIGNED NOT NULL,
  ziel          VARCHAR(500) NOT NULL,
  x             DECIMAL(8,4) NOT NULL DEFAULT 0,
  y             DECIMAL(8,4) NOT NULL DEFAULT 0,
  w             DECIMAL(8,4) NOT NULL DEFAULT 20,
  h             DECIMAL(8,4) NOT NULL DEFAULT 10,
  rot           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  z             SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  schrift_pt    DECIMAL(5,1) NOT NULL DEFAULT 12.0,
  fett          TINYINT(1)   NOT NULL DEFAULT 0,
  kursiv        TINYINT(1)   NOT NULL DEFAULT 0,
  rahmen        TINYINT(1)   NOT NULL DEFAULT 1,
  schrift_farbe CHAR(7)      NULL,
  bg_farbe      CHAR(7)      NULL,
  rahmen_farbe  CHAR(7)      NULL,
  beschriftung  VARCHAR(120) NULL,
  einheit       VARCHAR(24)  NULL,
  zu_0          VARCHAR(40)  NULL,
  zu_1          VARCHAR(40)  NULL,
  stufe         VARCHAR(8)   NOT NULL DEFAULT 'fein',
  zoom          VARCHAR(16)  NULL,
  KEY idx_schema (schema_id),
  KEY idx_site (site_id, msno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
