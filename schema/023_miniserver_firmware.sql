-- Firmware-Version des Miniservers ("17.1.7.3"), gemeldet ueber
-- /jdev/cfg/version (agent/lib/FM/Miniserver.pm::firmware_version()) -
-- bislang nur fuer den Loxone-kompatiblen Backup-Dateinamen abgerufen, jetzt
-- zusaetzlich Teil der Identitaet (Nutzerwunsch: Anzeige in der
-- Standort-Uebersicht). 32 Zeichen reichen fuer das Vier-Teile-Schema mit
-- deutlichem Puffer nach oben.
ALTER TABLE fm_miniserver
  ADD COLUMN firmware VARCHAR(32) NOT NULL DEFAULT '' AFTER mstype;
