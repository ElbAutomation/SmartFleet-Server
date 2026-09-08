-- Eingebautes Support-Konto, in jeder Installation vorhanden (Nutzerwunsch
-- 2026-09-05): RemoteSupport@smartfleetmanager.de, Rolle Inhaber, aber
-- standardmaessig deaktiviert (state='inactive') - erst FM\Auth::aktivieren()
-- setzt ein echtes, einmalig angezeigtes Passwort. Bis dahin ist pw_hash ein
-- gueltiger Argon2id-Hash eines einmalig erzeugten, nie notierten Zufalls-
-- werts - unbrauchbar als Passwort, aber NOT NULL-vertraeglich. Der eigentliche
-- Schutz ist ohnehin state='inactive': FM\Auth::verify() lehnt jeden nicht
-- aktiven Nutzer ab, unabhaengig vom Hash.
--
-- INSERT IGNORE statt INSERT: wiederholbar wie 009_rollen.sql/
-- 018_administrator.sql - ein zweiter Lauf (oder eine Installation, in der
-- ein Partner die Zeile inzwischen von Hand geloescht haette, waere sie
-- loeschbar) legt sie nicht doppelt an. Sie IST aber nicht loeschbar (siehe
-- settings_nutzer_loeschen(), FM\Auth::REMOTE_SUPPORT_EMAIL) - dieser Fall
-- ist rein defensiv.
INSERT IGNORE INTO fm_puser (email, pw_hash, rolle, mfa_typ, state, created_at)
VALUES (
  'RemoteSupport@smartfleetmanager.de',
  '$argon2id$v=19$m=65536,t=4,p=1$REUvUjhLS2loaVJSZktLWQ$BqjZ2Hna0nt1JGLaiOw77QCMFr+vRQ8VtzB3ViIqQ8E',
  'inhaber',
  '',
  'inactive',
  UNIX_TIMESTAMP()
);
