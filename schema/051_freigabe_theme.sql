-- Die Darstellung (hell/dunkel), mit der ein Freigabe-Link geoeffnet wird
-- (Nutzerwunsch 2026-09-27) - fuer Charts, Dashboards und Systemschemata
-- gleichermassen, es ist EINE Freigabetabelle.
--
-- Bisher war share.php immer hell: die Seite laedt weder fm.js noch den
-- Themenumschalter, und die Klasse fm-dark stand nirgends im <body>. Ein
-- Schema oder Dashboard, das auf einem Monitor an einer dunklen Wand haengt,
-- liess sich damit nicht dunkel zeigen.
--
-- DEFAULT 'hell' ist deshalb nicht nur ein Vorgabewert, sondern die
-- Fortschreibung des bisherigen Verhaltens: Jede bereits verteilte Freigabe
-- sieht nach dieser Migration genauso aus wie vorher.
--
-- Der Wert ist ein Katalogschluessel wie zoom und gueltig_dauer
-- (ChartFreigabe::THEMES), nicht der Name einer CSS-Klasse: Was im Markup
-- daraus wird, entscheidet share.php.
ALTER TABLE fm_chart_freigabe
  ADD COLUMN theme VARCHAR(8) NOT NULL DEFAULT 'hell';
