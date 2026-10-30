-- Installationsstatistik (Spec 2026-10-30-installationsstatistik): Das Upgrade
-- auf 1.8.0 schaltet sie bei bestehenden Installationen einmalig ein
-- (Entscheidung 2026-10-30). INSERT IGNORE, damit ein spaeteres Ausschalten
-- erhalten bleibt. Bei einer Neueinrichtung ueberschreibt Setup::einrichten()
-- den Wert gleich danach mit dem Haken der Einrichtung.
INSERT IGNORE INTO fm_meta (k, v) VALUES ('statistik_an', '1');
