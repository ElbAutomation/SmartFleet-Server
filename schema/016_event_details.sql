-- Zusaetzliche, NICHT im Eindeutigkeitsschluessel stehende Angaben zu einer
-- Meldung (Nutzerwunsch). Die bestehende Spalte ts bleibt unveraendert auf
-- dem ERSTEN Auftreten stehen (siehe Klassenkommentar Events.php) - last_ts
-- traegt zusaetzlich das letzte Auftreten, aktualisiert bei jedem
-- Dedup-Treffer in Events::ingest()/note().
--
-- room und detail sind bislang nur fuer Miniserver-Systemmeldungen
-- (src='ms_message') gefuellt - bei jeder anderen Quelle bleiben sie NULL.
-- Bewusst NICHT Teil von uq_dedup: zwei Meldungen mit gleichem Titel und
-- Geraet in unterschiedlichen Raeumen waeren sonst zwei separate Zeilen,
-- obwohl der Partner sie als "dieselbe Meldung" erwartet - msg (Titel plus
-- betroffenes Geraet) ist als Schluessel bereits eindeutig genug.
--
-- detail ist TEXT statt VARCHAR: es steht in keinem Index und traegt den
-- vollen, unveraenderten Beschreibungstext des Miniservers, der die
-- 190-Zeichen-Grenze von msg deutlich ueberschreiten kann.
ALTER TABLE fm_event
  ADD COLUMN last_ts INT UNSIGNED NULL AFTER ts,
  ADD COLUMN room VARCHAR(190) NULL AFTER msg,
  ADD COLUMN detail TEXT NULL AFTER room;
