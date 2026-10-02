-- Warteschlange der Bausteintypen, die auf dieser Anlage noch niemand
-- analysiert hat (Spec 2026-09-21-elementdatei, Abschnitt 5). Je Standort,
-- Miniserver und Typ EIN Beispielbaustein - nicht je Baustein: analysiert
-- wird der TYP, nicht das Geraet, und ein zweiter Baustein desselben Typs
-- liefert dieselbe Ausgangsliste.
--
-- site_id ist VARCHAR(190) wie in jeder anderen Tabelle dieses Schemas
-- (fm_site.id). Eine kuerzere Spalte haette hier bei jedem Vergleich eine
-- stille Kuerzung riskiert.
--
-- versuche zaehlt die AUSLIEFERUNGEN an den Agent (ElementAnalyse::
-- fuerAgent), nicht die Antworten: Ein Miniserver, der nicht antwortet,
-- wuerde sonst nie einen Versuch verbrauchen und ewig in der Schlange
-- stehen. Bei versuche >= 3 wird nicht mehr ausgeliefert; die Antwort auf
-- den dritten Versuch entscheidet endgueltig (ignorieren bzw. unbekannt
-- mit Vermerk fehlgeschlagen) und loescht die Zeile.
--
-- at ist der Zeitpunkt der letzten Auslieferung (0 = noch nie): daran haengt
-- sowohl die Reihenfolge (aelteste zuerst) als auch die Bremse, die einen
-- Eintrag hoechstens einmal je Minute erneut mitgibt.
--
-- idx_verbraucht (ohne site_id!) gehoert der Wartung: Sie sucht ueber ALLE
-- Standorte nach Zeilen, deren Versuche aufgebraucht sind und die seit einer
-- Stunde keine Antwort mehr bekommen haben (alter Agent ohne ep-Unterstuetzung).

CREATE TABLE IF NOT EXISTS fm_element_pruefung (
  site_id     VARCHAR(190) NOT NULL,
  msno        INT UNSIGNED NOT NULL,
  typ         VARCHAR(80)  NOT NULL,
  block_uuid  VARCHAR(64)  NOT NULL,
  versuche    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  at          INT UNSIGNED NOT NULL DEFAULT 0,
  angelegt_at INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (site_id, msno, typ),
  KEY idx_offen (site_id, versuche, at),
  KEY idx_verbraucht (versuche, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
