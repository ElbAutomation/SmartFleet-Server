-- Wie das Hintergrundbild eines Systemschemas dargestellt wird
-- (Nutzerwunsch 2026-09-27). Drei Betriebsarten:
--
--   original  - natuerliche Pixelgroesse, das Fenster scrollt
--   passend   - in Breite UND Hoehe des Fensters eingepasst, Seitenverhaeltnis
--               bleibt (der bisherige und weiterhin voreingestellte Fall)
--   verzerrt  - auf die volle Breite UND Hoehe gezogen, Seitenverhaeltnis
--               wird aufgegeben
--
-- VARCHAR statt ENUM: Ein ENUM zu erweitern heisst ALTER TABLE auf einer
-- Tabelle, die dann schon Zeilen hat - und MySQL und MariaDB behandeln
-- ungueltige ENUM-Werte verschieden (leerer String statt Fehler ohne STRICT).
-- Der Katalog steht in FM\Schema::BILD_MODI, geprueft wird dort.
--
-- Vorgabe 'passend': Das ist genau das Verhalten, das bestehende Schemata
-- bisher hatten - ein Einspielen dieser Migration aendert an keiner Anzeige
-- etwas.
ALTER TABLE fm_schema
  ADD COLUMN bild_modus VARCHAR(16) NOT NULL DEFAULT 'passend';
