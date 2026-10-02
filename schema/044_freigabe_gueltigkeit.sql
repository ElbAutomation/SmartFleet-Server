-- Optionale Ablauffrist einer Freigabe (Nutzerwunsch) - vorher bewusst keine
-- ("Bewusste Grenzen" der Spec), jetzt umgekehrt entschieden. gueltig_dauer
-- ist der Katalogschluessel (wie zoom), ablauf_at der daraus BEIM SPEICHERN
-- berechnete absolute Zeitpunkt - anders als zoom, das live "relativ zu
-- jetzt" bleibt, muss ein Ablauf ab dem Anlegen/letzten Bearbeiten fest
-- stehen, sonst verschoebe sich die Frist bei jedem Seitenaufruf.
ALTER TABLE fm_chart_freigabe
  ADD COLUMN gueltig_dauer VARCHAR(16) NULL,
  ADD COLUMN ablauf_at INT UNSIGNED NULL,
  ADD KEY idx_ablauf (ablauf_at);
