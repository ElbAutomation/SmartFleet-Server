-- Kurzlebiger "Flash"-Zustand je Sitzung (Nutzerwunsch 2026-09-06): das
-- globale "Mein Konto"-Popup (Ui\Layout::head()) ist von JEDER Seite aus
-- erreichbar und muss nach einem Redirect wissen, ob es offen bleiben soll,
-- mit welchem Fehler und welchen eingegebenen Werten - ohne das ueber die
-- URL zu transportieren (kein Klartext von Name/E-Mail/Meldungscode in der
-- Adresszeile, Browserverlauf oder Server-Log). Ein Wert wird genau einmal
-- gelesen und dabei sofort geloescht (FM\Session::takeFlash()).
ALTER TABLE fm_psession ADD COLUMN flash TEXT NULL DEFAULT NULL;
