-- Meldungen und Auftragsrueckmeldungen mit Code und Werten (FM\Meldungstext).
-- Plugin, Gateway und Server senden neben dem deutschen Text einen Code und
-- die Werte, die in ihn eingesetzt werden; die Partner-UI und die Alarmmail
-- setzen daraus den Text in der Sprache des Betrachters zusammen. msg bleibt
-- der Schluessel der Meldung (Dedup, Quittieren, Alarmzustand) und der
-- Rueckfall fuer aeltere Gateways ohne Code.
ALTER TABLE fm_event
  ADD COLUMN code VARCHAR(64) COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN args TEXT COLLATE utf8mb4_unicode_ci NULL;

ALTER TABLE fm_job
  ADD COLUMN result_code VARCHAR(64) COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN result_args TEXT COLLATE utf8mb4_unicode_ci NULL;
