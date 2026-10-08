-- Geraetespalten leben seit 063 in fm_device (Spec 2026-10-06-mehrere-geraete,
-- 3.1). Store::siteById() liefert die alten Feldnamen aus dem primaeren Geraet.
--
-- Die Altspalten in fm_site werden HIER NICHT entfernt, nur pub und chain
-- optional gemacht, damit Store::createSite() einen Standort ohne sie anlegen
-- kann. Regel "nur erweitern" (Spec 2026-09-28-server-updates, Abschnitt 10):
-- scheitert ein Update nach dieser Datei, liest der zurueckgeholte alte Code
-- fm_site.pub weiter. Entfernt werden die Spalten in einer eigenen Migration
-- einer Pflichtstufe (Export mit --stufe), siehe docs/projekt/mehrere-geraete.md.
--
-- Der Dateiname bleibt aus der ersten Fassung (DROP): Datenbanken, die sie
-- schon angewandt haben, fuehren 064 nicht erneut aus - dort fehlen die
-- Spalten bereits, und der Code braucht sie nicht.
ALTER TABLE fm_site
  MODIFY pub VARBINARY(32) NULL,
  MODIFY chain TEXT NULL;
