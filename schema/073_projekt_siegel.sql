-- Projektdateien fuer den Tresor versiegelt ablegen (Spec 2026-10-20-
-- projektdatei-verschluesselung-design.md, Abschnitt 13).
--
-- schluessel_offen: Dateischluessel (base64url) nur waehrend Upload und
-- Auswertung, danach NULL. schluessel_tresor: derselbe Schluessel, fuer den
-- Tresor des Standorts versiegelt (Format 1 wie vault-krypto.js), dazu die
-- key_version, auf die versiegelt wurde. Altbestand (Klartext) hat beides
-- NULL; DEFAULT 'fertig' und abgelegt = 1 beschreiben ihn richtig.
ALTER TABLE fm_ms_projekt
  ADD COLUMN schluessel_tresor TEXT COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN key_version INT UNSIGNED NULL,
  ADD COLUMN schluessel_offen VARCHAR(64) COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN auswertung VARCHAR(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'fertig',
  ADD COLUMN auswertung_seit INT UNSIGNED NULL,
  ADD COLUMN auswertung_fehler VARCHAR(190) COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN neu_noetig TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN neu_angefordert_at INT UNSIGNED NULL,
  ADD COLUMN neu_angefordert_stand VARCHAR(32) COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN abgelegt TINYINT(1) NOT NULL DEFAULT 1;

ALTER TABLE fm_ms_projekt_upload
  ADD COLUMN schluessel VARCHAR(64) COLLATE utf8mb4_unicode_ci NULL;

ALTER TABLE fm_ms_projekt_custom
  ADD COLUMN schluessel_tresor TEXT COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN key_version INT UNSIGNED NULL;

ALTER TABLE fm_ms_projekt_custom_upload
  ADD COLUMN schluessel VARCHAR(64) COLLATE utf8mb4_unicode_ci NULL;
