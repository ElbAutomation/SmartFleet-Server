-- Sprache je Nutzer (Nutzerwunsch 2026-09-29): Mails gehen in der Sprache
-- ihres Empfaengers raus, die Oberflaeche folgt ihr nach dem Anmelden.
-- NULL = keine Wahl getroffen, dann gilt FM\Lang::STANDARD.
ALTER TABLE fm_puser ADD COLUMN sprache VARCHAR(8) NULL;
