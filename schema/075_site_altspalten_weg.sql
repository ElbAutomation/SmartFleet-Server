-- Die Geraetespalten von fm_site (Spec 2026-10-06-mehrere-geraete, 3.1)
-- leben seit 063 in fm_device; seit Server 1.4.0 liest und schreibt sie kein
-- Code mehr. 064 hat nur pub und chain optional gemacht, damit ein
-- zurueckgeholter alter Stand sie weiter lesen konnte. Entfernen nur in einer
-- Pflichtstufe (Export mit --stufe, Spec 2026-09-28-server-updates, 10): sie
-- wird einzeln eingespielt, ein Rueckfall landet also auf der zuvor
-- installierten Version. Ab 1.4.0 liest keine die Spalten mehr; nur ein
-- gescheitertes Update direkt von 1.3.x fiele auf Code zurueck, der sie braucht.
ALTER TABLE fm_site
  DROP COLUMN pub,
  DROP COLUMN chain,
  DROP COLUMN seq,
  DROP COLUMN loxberry_name,
  DROP COLUMN loxberry_version,
  DROP COLUMN loxberry_id,
  DROP COLUMN agent_typ,
  DROP COLUMN agent_chip,
  DROP COLUMN agent_version,
  DROP COLUMN update_verfuegbar,
  DROP COLUMN update_stufe;
