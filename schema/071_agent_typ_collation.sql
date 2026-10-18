-- fm_site.agent_typ (060) bekommt die Collation ausdruecklich, wie jede
-- Textspalte (harte Regel: utf8mb4_unicode_ci, gemeinsamer Kern von MySQL
-- und MariaDB; Review P1a). 060 ist veroeffentlicht und bleibt unveraendert.
ALTER TABLE fm_site
  MODIFY agent_typ VARCHAR(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'loxberry';
