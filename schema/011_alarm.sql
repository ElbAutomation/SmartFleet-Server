-- Gedaechtnis der Alarmzustaende ueber mehrere Poll-Zyklen (Subsystem 6,
-- Task 1). Eine Zeile je Standort und Grund, solange der Grund ununter-
-- brochen vorliegt - erholt er sich, verschwindet die Zeile wieder (siehe
-- FM\Alarm::bewerten()).
--
-- seit merkt sich den Beginn der laufenden Serie, zyklen ihre Laenge in
-- aufeinanderfolgenden Alarmlaeufen (nicht Sekunden - der Polltakt ist die
-- Einheit, siehe Klassenkommentar in Alarm.php). Ab drei gilt ein Grund als
-- echt.
--
-- gemeldet_at ist der Riegel gegen doppelten Versand (Task 3): Er wird VOR
-- der Mail gesetzt, mit WHERE gemeldet_at IS NULL in einer Anweisung.
--
-- quittiert_bis wird NICHT benutzt, und das ist eine Entscheidung, keine
-- Luecke. Task 1 hatte die Spalte als Fundament fuer ein Quittieren je Grund
-- angelegt; beim Bauen von Task 4 zeigte sich, dass sie keine Wirkung haette,
-- die gemeldet_at nicht schon hat:
--   - gemeldet_at verhindert bereits, dass derselbe Alarm zweimal meldet.
--   - Der einzige Fall, in dem ein Grund erneut melden koennte, ist Flackern
--     (Erholung, dann Wiederkehr) - und dabei LOESCHT Alarm::bewerten() die
--     Zeile, also auch ein hier abgelegtes quittiert_bis. Genau das Flackern,
--     gegen das man quittiert, haette die Quittierung aufgehoben.
-- Deshalb liegt die Stummschaltung aus Spec 7.2 je Standort in
-- fm_site_config (Alarm::stummSetzen()), wo sie das Verschwinden einer
-- fm_alarm-Zeile ueberlebt.
--
-- Die Spalte bleibt stehen statt entfernt zu werden: Eine ungelesene Spalte
-- kostet nichts, eine Migration, die eine Spalte fallen laesst, ist auf
-- Shared Hosting nicht wiederholbar (siehe Db::migrate) - und wer spaeter
-- doch je Grund quittieren will, findet sie vor.
--
-- grund ist VARCHAR(32): der laengste feste Schluessel ist
-- 'zert_laeuft_ab' (15 Zeichen), reichlich Luft nach oben.
CREATE TABLE IF NOT EXISTS fm_alarm (
  site_id       VARCHAR(190) NOT NULL,
  grund         VARCHAR(32)  NOT NULL,
  seit          INT UNSIGNED NOT NULL,
  zyklen        INT UNSIGNED NOT NULL DEFAULT 1,
  gemeldet_at   INT UNSIGNED NULL,
  quittiert_bis INT UNSIGNED NULL,
  PRIMARY KEY (site_id, grund)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;
