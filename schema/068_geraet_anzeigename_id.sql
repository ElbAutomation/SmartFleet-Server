-- Gateways (Nutzerwunsch 2026-10-07):
-- display_name: Anzeigename aus den Einstellungen des Standorts, hat Vorrang
-- vor dem Namen, den LoxBerry oder Gateway bei jedem Sync melden (wie
-- fm_miniserver.display_name). NULL = der gemeldete Name.
-- serial: die LoxBerry-ID gilt ueberall nur mit 12 Zeichen - das Plugin
-- schickt nur noch so viele, Store::updateLoxberryId() kuerzt fuer aeltere
-- Plugins, und hier wird der Bestand gekuerzt. Die Kennung eines
-- SmartFleet-Gateways bleibt unberuehrt.
ALTER TABLE fm_device ADD COLUMN display_name VARCHAR(190) COLLATE utf8mb4_unicode_ci NULL AFTER name;

UPDATE fm_device SET serial = LEFT(serial, 12) WHERE typ <> 'esp32' AND CHAR_LENGTH(serial) > 12;
