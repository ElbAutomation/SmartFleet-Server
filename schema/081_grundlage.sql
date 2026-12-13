-- 081_grundlage.sql - das Schema des SmartFleet-Servers in einer Datei.
--
-- Fasst die 80 Migrationen bis Server 1.7.3 zusammen (ihre Namen stehen in
-- schema/alt/namen.txt). Eine neue Installation spielt nur diese Datei ein.
-- Eine bestehende Installation auf 1.7.3 hat alle 80 Namen in der
-- Buchfuehrung - FM\Db::migrate() traegt diese Datei dort nur als angewandt
-- ein, ohne sie auszufuehren. Eine aeltere Installation muss zuerst auf 1.7.3.
--
-- Tabellen alphabetisch, danach die Datenzeilen einer frischen Installation.
-- Kein Semikolon in Kommentaren oder Texten: FM\Db::splitStatements() trennt
-- an jedem.

CREATE TABLE IF NOT EXISTS fm_alarm (
  `site_id` varchar(190) NOT NULL,
  `grund` varchar(32) NOT NULL,
  `seit` int(10) unsigned NOT NULL,
  `zyklen` int(10) unsigned NOT NULL DEFAULT 1,
  `gemeldet_at` int(10) unsigned DEFAULT NULL,
  `quittiert_bis` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`site_id`,`grund`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_alarm_empfaenger (
  `regel_id` int(10) unsigned NOT NULL,
  `art` varchar(8) NOT NULL,
  `wert` varchar(190) NOT NULL,
  PRIMARY KEY (`regel_id`,`art`,`wert`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_alarm_regel (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `site_id` varchar(190) NOT NULL,
  `titel` varchar(190) NOT NULL,
  `beschreibung` varchar(500) NOT NULL DEFAULT '',
  `aktiv` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `geraet` varchar(8) NOT NULL,
  `msno` int(10) unsigned DEFAULT NULL,
  `quelle` varchar(12) NOT NULL,
  `quelle_key` varchar(64) NOT NULL DEFAULT '',
  `operator` varchar(8) NOT NULL,
  `schwelle` varchar(32) NOT NULL DEFAULT '',
  `schweregrad` varchar(8) NOT NULL,
  `dauer_s` int(10) unsigned DEFAULT NULL,
  `erinnern_s` int(10) unsigned DEFAULT NULL,
  `ruhe_s` int(10) unsigned DEFAULT NULL,
  `erholung_melden` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `standard_key` varchar(64) DEFAULT NULL,
  `zuletzt_at` int(10) unsigned DEFAULT NULL,
  `angelegt_at` int(10) unsigned NOT NULL DEFAULT 0,
  `angelegt_von` varchar(190) NOT NULL DEFAULT '',
  `geaendert_at` int(10) unsigned NOT NULL DEFAULT 0,
  `geaendert_von` varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_standard` (`site_id`,`standard_key`),
  KEY `idx_site` (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_alarm_zustand (
  `regel_id` int(10) unsigned NOT NULL,
  `ziel` varchar(64) NOT NULL,
  `phase` varchar(10) NOT NULL,
  `seit` int(10) unsigned NOT NULL,
  `alarm_seit` int(10) unsigned DEFAULT NULL,
  `gemeldet_at` int(10) unsigned DEFAULT NULL,
  `wert` varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY (`regel_id`,`ziel`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_audit (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ts` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `email` varchar(190) NOT NULL DEFAULT '',
  `herkunft` varchar(64) NOT NULL DEFAULT '',
  `aktion` varchar(32) NOT NULL,
  `site_id` varchar(190) NOT NULL DEFAULT '',
  `detail` varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_ts` (`ts`),
  KEY `idx_site` (`site_id`,`ts`),
  KEY `idx_aktion` (`aktion`,`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_backup (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `ts` int(10) unsigned NOT NULL,
  `scope` varchar(32) NOT NULL DEFAULT 'system',
  `fingerprint` char(64) NOT NULL,
  `sha256` char(64) NOT NULL,
  `size` bigint(20) unsigned NOT NULL,
  `files` int(10) unsigned NOT NULL DEFAULT 0,
  `name` varchar(190) NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `loxname` varchar(190) DEFAULT NULL,
  `list_fp` char(64) DEFAULT NULL,
  `voll_at` int(10) unsigned DEFAULT NULL,
  `schluessel_tresor` text DEFAULT NULL,
  `key_version` int(10) unsigned DEFAULT NULL,
  `kopf` varchar(190) DEFAULT NULL,
  `sha256_klar` char(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fp` (`site_id`,`msno`,`fingerprint`),
  KEY `idx_site_ms` (`site_id`,`msno`,`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_backup_guard (
  `k` varchar(64) NOT NULL,
  `canary` varchar(190) NOT NULL DEFAULT '',
  `status` int(11) NOT NULL DEFAULT 0,
  `checked_at` int(10) unsigned DEFAULT NULL,
  `note` varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_backup_upload (
  `id` char(32) NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `ts` int(10) unsigned NOT NULL,
  `scope` varchar(32) NOT NULL DEFAULT 'system',
  `fingerprint` char(64) NOT NULL,
  `sha256` char(64) NOT NULL,
  `size` bigint(20) unsigned NOT NULL,
  `files` int(10) unsigned NOT NULL DEFAULT 0,
  `chunks` int(10) unsigned NOT NULL,
  `received` int(10) unsigned NOT NULL DEFAULT 0,
  `tmp_name` varchar(190) NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `updated_at` int(10) unsigned NOT NULL,
  `loxname` varchar(190) DEFAULT NULL,
  `stream` tinyint(4) NOT NULL DEFAULT 0,
  `list_fp` char(64) DEFAULT NULL,
  `schluessel_tresor` text DEFAULT NULL,
  `key_version` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_site` (`site_id`),
  KEY `idx_updated` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_challenge (
  `nonce` char(22) NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `expires_at` int(10) unsigned NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`nonce`),
  KEY `idx_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_chart_anforderung (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `block_uuid` varchar(64) NOT NULL,
  `out_name` varchar(32) NOT NULL,
  `angefordert_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`site_id`,`msno`,`block_uuid`,`out_name`),
  KEY `idx_at` (`angefordert_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_chart_block (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `skey` varchar(32) NOT NULL,
  `step` int(10) unsigned NOT NULL,
  `tag` int(10) unsigned NOT NULL,
  `format` tinyint(3) unsigned NOT NULL,
  `daten` mediumblob NOT NULL,
  PRIMARY KEY (`site_id`,`msno`,`skey`,`step`,`tag`),
  KEY `idx_tag` (`step`,`tag`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_chart_data (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `skey` varchar(32) NOT NULL,
  `step` int(10) unsigned NOT NULL,
  `bucket` int(10) unsigned NOT NULL,
  `vsum` double NOT NULL,
  `vmax` double NOT NULL,
  `n` int(10) unsigned NOT NULL,
  `verdichtet` tinyint(3) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`site_id`,`msno`,`skey`,`step`,`bucket`),
  KEY `idx_rollup` (`step`,`bucket`),
  KEY `idx_offen` (`step`,`verdichtet`,`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_chart_freigabe (
  `id` varchar(190) NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `art` varchar(8) NOT NULL,
  `ziel` varchar(190) NOT NULL,
  `token` char(49) NOT NULL,
  `login_pflicht` tinyint(1) NOT NULL DEFAULT 1,
  `stufe` varchar(8) NOT NULL DEFAULT 'fein',
  `zoom` varchar(16) DEFAULT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `updated_at` int(10) unsigned NOT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `gueltig_dauer` varchar(16) DEFAULT NULL,
  `ablauf_at` int(10) unsigned DEFAULT NULL,
  `theme` varchar(8) NOT NULL DEFAULT 'hell',
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_ziel` (`site_id`,`msno`,`art`,`ziel`),
  UNIQUE KEY `idx_token` (`token`),
  KEY `idx_site` (`site_id`),
  KEY `idx_ablauf` (`ablauf_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_chart_katalog (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `block_uuid` varchar(64) NOT NULL,
  `out_name` varchar(32) NOT NULL,
  `k_name` varchar(64) NOT NULL DEFAULT '',
  `out_uuid` varchar(64) NOT NULL DEFAULT '',
  `block_name` varchar(190) NOT NULL DEFAULT '',
  `beschr` varchar(255) NOT NULL DEFAULT '',
  `raum` varchar(190) NOT NULL DEFAULT '',
  `kategorie` varchar(190) NOT NULL DEFAULT '',
  `typ` varchar(64) NOT NULL DEFAULT '',
  `visu` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `einheit` varchar(32) NOT NULL DEFAULT '',
  PRIMARY KEY (`site_id`,`msno`,`block_uuid`,`out_name`),
  KEY `idx_name` (`site_id`,`msno`,`block_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_chart_katalog_stand (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `quelle_sha256` char(64) NOT NULL,
  `elemente_sha` char(16) NOT NULL,
  `quelle_ts` varchar(64) NOT NULL DEFAULT '',
  `gebaut_at` int(10) unsigned NOT NULL,
  `anzahl` int(10) unsigned NOT NULL DEFAULT 0,
  `zuordnung` varchar(16) NOT NULL DEFAULT 'ok',
  PRIMARY KEY (`site_id`,`msno`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_chart_sel (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `block_uuid` varchar(64) NOT NULL,
  `out_name` varchar(32) NOT NULL,
  `skey` varchar(32) NOT NULL,
  `label` varchar(190) NOT NULL DEFAULT '',
  `angelegt_at` int(10) unsigned NOT NULL DEFAULT 0,
  `angelegt_von` varchar(190) NOT NULL DEFAULT '',
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `chart_typ` varchar(16) NOT NULL DEFAULT 'linie',
  `wert_modus` varchar(16) NOT NULL DEFAULT 'avg',
  `einheit` varchar(32) DEFAULT NULL,
  PRIMARY KEY (`site_id`,`msno`,`block_uuid`,`out_name`),
  KEY `idx_skey` (`site_id`,`msno`,`skey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_chart_site_order (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `block_uuid` varchar(64) NOT NULL,
  `out_name` varchar(32) NOT NULL,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`site_id`,`msno`,`block_uuid`,`out_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_chart_wert (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `block_uuid` varchar(64) NOT NULL,
  `out_name` varchar(32) NOT NULL,
  `wert` double DEFAULT NULL,
  `ts` int(10) unsigned NOT NULL,
  `status` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `einheit` varchar(32) NOT NULL DEFAULT '',
  PRIMARY KEY (`site_id`,`msno`,`block_uuid`,`out_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_dashboard (
  `id` varchar(190) NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `updated_at` int(10) unsigned NOT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_site` (`site_id`,`msno`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_dashboard_kachel (
  `id` varchar(190) NOT NULL,
  `dashboard_id` varchar(190) NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `art` varchar(16) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `ziel` varchar(190) NOT NULL,
  `x` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `y` smallint(5) unsigned NOT NULL DEFAULT 0,
  `w` tinyint(3) unsigned NOT NULL DEFAULT 4,
  `h` tinyint(3) unsigned NOT NULL DEFAULT 3,
  `stufe` varchar(8) NOT NULL DEFAULT 'fein',
  `zoom` varchar(16) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_dash` (`dashboard_id`),
  KEY `idx_site` (`site_id`,`msno`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_device (
  `id` varchar(190) NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `pub` varbinary(32) NOT NULL,
  `chain` text NOT NULL,
  `state` varchar(16) NOT NULL DEFAULT 'active',
  `seq` bigint(20) unsigned NOT NULL DEFAULT 0,
  `typ` varchar(16) NOT NULL DEFAULT 'loxberry',
  `serial` varchar(190) DEFAULT NULL,
  `name` varchar(190) DEFAULT NULL,
  `display_name` varchar(190) DEFAULT NULL,
  `version` varchar(190) DEFAULT NULL,
  `agent_version` varchar(32) DEFAULT NULL,
  `chip` varchar(16) DEFAULT NULL,
  `update_verfuegbar` varchar(32) DEFAULT NULL,
  `update_stufe` tinyint(4) DEFAULT NULL,
  `liste_at` int(10) unsigned DEFAULT NULL,
  `last_seen` int(10) unsigned DEFAULT NULL,
  `created_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_site` (`site_id`),
  KEY `idx_serial` (`serial`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_element_pruefung (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `typ` varchar(80) NOT NULL,
  `block_uuid` varchar(64) NOT NULL,
  `versuche` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `at` int(10) unsigned NOT NULL DEFAULT 0,
  `angelegt_at` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`site_id`,`msno`,`typ`),
  KEY `idx_offen` (`site_id`,`versuche`,`at`),
  KEY `idx_verbraucht` (`versuche`,`at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_enroll_token (
  `token_hash` char(64) NOT NULL,
  `site_name` varchar(190) NOT NULL,
  `deploy_code` text DEFAULT NULL,
  `expires_at` int(10) unsigned NOT NULL,
  `used_at` int(10) unsigned DEFAULT NULL,
  `site_id` varchar(190) DEFAULT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `modus` varchar(16) DEFAULT NULL,
  `ziel_site` varchar(190) DEFAULT NULL,
  `ziel_geraet` varchar(190) DEFAULT NULL,
  PRIMARY KEY (`token_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_event (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `site_id` varchar(190) NOT NULL,
  `ts` int(10) unsigned NOT NULL,
  `last_ts` int(10) unsigned DEFAULT NULL,
  `bucket` int(10) unsigned NOT NULL,
  `sev` varchar(8) NOT NULL,
  `src` varchar(32) NOT NULL,
  `msno` int(10) unsigned NOT NULL DEFAULT 0,
  `msg` varchar(190) NOT NULL,
  `room` varchar(190) DEFAULT NULL,
  `detail` text DEFAULT NULL,
  `n` int(10) unsigned NOT NULL DEFAULT 1,
  `quittiert` tinyint(1) NOT NULL DEFAULT 0,
  `quittiert_at` int(10) unsigned DEFAULT NULL,
  `quittiert_von` int(10) unsigned DEFAULT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `seen_at` int(10) unsigned DEFAULT NULL,
  `code` varchar(64) DEFAULT NULL,
  `args` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_dedup` (`site_id`,`bucket`,`sev`,`src`,`msno`,`msg`),
  KEY `idx_site_ts` (`site_id`,`ts`),
  KEY `idx_sev` (`site_id`,`sev`,`ts`),
  KEY `idx_seen_at` (`seen_at`),
  KEY `idx_offen` (`quittiert`,`sev`,`site_id`,`msno`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_job (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `site_id` varchar(190) NOT NULL,
  `type` varchar(32) NOT NULL,
  `payload` text NOT NULL,
  `state` varchar(16) NOT NULL DEFAULT 'queued',
  `idem` char(32) NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `delivered_at` int(10) unsigned DEFAULT NULL,
  `acked_at` int(10) unsigned DEFAULT NULL,
  `result` text DEFAULT NULL,
  `attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `device_id` varchar(190) DEFAULT NULL,
  `result_code` varchar(64) DEFAULT NULL,
  `result_args` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_idem` (`site_id`,`idem`),
  KEY `idx_site_state` (`site_id`,`state`),
  KEY `idx_site_created` (`site_id`,`created_at`),
  KEY `idx_job_device` (`device_id`,`state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_login_try (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(190) NOT NULL,
  `herkunft` varchar(64) NOT NULL,
  `ts` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_email_ts` (`email`,`ts`),
  KEY `idx_herkunft_ts` (`herkunft`,`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_lokal (
  `device_id` varchar(190) NOT NULL,
  `lokal_no` int(10) unsigned NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `zuletzt` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`device_id`,`lokal_no`),
  KEY `idx_msno` (`msno`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_meta (
  `k` varchar(64) NOT NULL,
  `v` text NOT NULL,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_metric_hist (
  `site_id` varchar(190) NOT NULL,
  `scope` varchar(8) NOT NULL,
  `msno` int(10) unsigned NOT NULL DEFAULT 0,
  `mkey` varchar(64) NOT NULL,
  `step` int(10) unsigned NOT NULL,
  `bucket` int(10) unsigned NOT NULL,
  `vmin` float NOT NULL,
  `vmax` float NOT NULL,
  `vsum` float NOT NULL,
  `n` int(10) unsigned NOT NULL,
  `verdichtet` tinyint(3) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`site_id`,`scope`,`msno`,`mkey`,`step`,`bucket`),
  KEY `idx_rollup` (`step`,`bucket`),
  KEY `idx_offen` (`step`,`verdichtet`,`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_metric_live (
  `site_id` varchar(190) NOT NULL,
  `scope` varchar(8) NOT NULL,
  `msno` int(10) unsigned NOT NULL DEFAULT 0,
  `mkey` varchar(64) NOT NULL,
  `val` double DEFAULT NULL,
  `ts` int(10) unsigned NOT NULL,
  PRIMARY KEY (`site_id`,`scope`,`msno`,`mkey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_miniserver (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `name` varchar(190) NOT NULL DEFAULT '',
  `display_name` varchar(190) DEFAULT NULL,
  `serial` varchar(64) NOT NULL DEFAULT '',
  `mstype` varchar(16) NOT NULL DEFAULT '',
  `firmware` varchar(32) NOT NULL DEFAULT '',
  `project` varchar(190) NOT NULL DEFAULT '',
  `location` varchar(190) DEFAULT NULL,
  `latitude` decimal(9,6) DEFAULT NULL,
  `longitude` decimal(9,6) DEFAULT NULL,
  `controls` int(10) unsigned NOT NULL DEFAULT 0,
  `devicetree` mediumtext DEFAULT NULL,
  `devicetree_at` int(10) unsigned DEFAULT NULL,
  `reachable` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `last_seen` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`site_id`,`msno`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_ms_projekt (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `quelle_ts` varchar(64) NOT NULL,
  `sha256` char(64) NOT NULL,
  `dateiname` varchar(190) DEFAULT NULL,
  `size` bigint(20) unsigned NOT NULL,
  `config_version` varchar(32) DEFAULT NULL,
  `creator` varchar(190) DEFAULT NULL,
  `cust` varchar(190) DEFAULT NULL,
  `aktualisiert_at` int(10) unsigned NOT NULL,
  `schluessel_tresor` text DEFAULT NULL,
  `key_version` int(10) unsigned DEFAULT NULL,
  `schluessel_offen` varchar(64) DEFAULT NULL,
  `auswertung` varchar(16) NOT NULL DEFAULT 'fertig',
  `auswertung_seit` int(10) unsigned DEFAULT NULL,
  `auswertung_fehler` varchar(190) DEFAULT NULL,
  `neu_noetig` tinyint(1) NOT NULL DEFAULT 0,
  `neu_angefordert_at` int(10) unsigned DEFAULT NULL,
  `neu_angefordert_stand` varchar(32) DEFAULT NULL,
  `abgelegt` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`site_id`,`msno`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_ms_projekt_custom (
  `id` char(32) NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `dateiname` varchar(190) NOT NULL,
  `anzeigename` varchar(190) NOT NULL,
  `bemerkung` text DEFAULT NULL,
  `size` bigint(20) unsigned NOT NULL,
  `sha256` char(64) NOT NULL,
  `config_version` varchar(32) DEFAULT NULL,
  `creator` varchar(190) DEFAULT NULL,
  `cust` varchar(190) DEFAULT NULL,
  `config_ts` int(10) unsigned DEFAULT NULL,
  `herkunft` varchar(16) NOT NULL,
  `hochgeladen_von` int(10) unsigned DEFAULT NULL,
  `hochgeladen_email` varchar(190) DEFAULT NULL,
  `hochgeladen_at` int(10) unsigned NOT NULL,
  `aktualisiert_at` int(10) unsigned NOT NULL,
  `ausgecheckt_von` int(10) unsigned DEFAULT NULL,
  `ausgecheckt_email` varchar(190) DEFAULT NULL,
  `ausgecheckt_at` int(10) unsigned DEFAULT NULL,
  `schluessel_tresor` text DEFAULT NULL,
  `key_version` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_site_ms` (`site_id`,`msno`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_ms_projekt_custom_upload (
  `id` char(32) NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `anzeigename` varchar(190) NOT NULL,
  `size` bigint(20) unsigned NOT NULL,
  `sha256` char(64) NOT NULL,
  `chunks` int(10) unsigned NOT NULL,
  `received` int(10) unsigned NOT NULL DEFAULT 0,
  `tmp_name` varchar(190) NOT NULL,
  `checkin_fuer` char(32) DEFAULT NULL,
  `hochgeladen_von` int(10) unsigned NOT NULL,
  `hochgeladen_email` varchar(190) NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `updated_at` int(10) unsigned NOT NULL,
  `schluessel` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_site` (`site_id`),
  KEY `idx_updated` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_ms_projekt_upload (
  `id` char(32) NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `quelle_ts` varchar(64) NOT NULL,
  `sha256` char(64) NOT NULL,
  `size` bigint(20) unsigned NOT NULL,
  `config_version` varchar(32) DEFAULT NULL,
  `creator` varchar(190) DEFAULT NULL,
  `cust` varchar(190) DEFAULT NULL,
  `config_ts` int(10) unsigned DEFAULT NULL,
  `chunks` int(10) unsigned NOT NULL,
  `received` int(10) unsigned NOT NULL DEFAULT 0,
  `tmp_name` varchar(190) NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `updated_at` int(10) unsigned NOT NULL,
  `schluessel` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_site` (`site_id`),
  KEY `idx_updated` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_nonce (
  `site_id` varchar(190) NOT NULL,
  `nonce` char(22) NOT NULL,
  `seen_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`site_id`,`nonce`),
  KEY `idx_seen` (`seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_notzugang (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `key_hash` char(64) NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `expires_at` int(10) unsigned NOT NULL,
  `mail_last` int(10) unsigned NOT NULL DEFAULT 0,
  `used_at` int(10) unsigned DEFAULT NULL,
  `ended_by` int(10) unsigned DEFAULT NULL,
  `aktiv_marker` tinyint(3) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_aktiv` (`aktiv_marker`),
  KEY `idx_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_nummer (
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `art` varchar(8) NOT NULL,
  `serial` varchar(190) NOT NULL DEFAULT '',
  `device_id` varchar(190) DEFAULT NULL,
  PRIMARY KEY (`site_id`,`msno`),
  KEY `idx_serial` (`site_id`,`art`,`serial`),
  KEY `idx_device` (`device_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_partner (
  `id` varchar(190) NOT NULL,
  `name` varchar(190) NOT NULL,
  `ca_cert` text NOT NULL,
  `srv_chain` text NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_psession (
  `sid_hash` char(64) NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `pending` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `herkunft` varchar(64) NOT NULL DEFAULT '',
  `created_at` int(10) unsigned NOT NULL,
  `last_seen` int(10) unsigned NOT NULL,
  `expires_at` int(10) unsigned NOT NULL,
  `flash` text DEFAULT NULL,
  PRIMARY KEY (`sid_hash`),
  KEY `idx_user` (`user_id`),
  KEY `idx_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_puser (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(190) NOT NULL,
  `name` varchar(190) NOT NULL DEFAULT '',
  `pw_hash` varchar(255) NOT NULL,
  `rolle` varchar(24) NOT NULL DEFAULT 'betrachter',
  `rolle_modus` varchar(16) NOT NULL DEFAULT 'global',
  `mfa_typ` varchar(8) NOT NULL DEFAULT '',
  `totp_secret` varchar(64) DEFAULT NULL,
  `mfa_mail` varchar(190) DEFAULT NULL,
  `recovery` text DEFAULT NULL,
  `state` varchar(16) NOT NULL DEFAULT 'active',
  `last_login` int(10) unsigned DEFAULT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `sprache` varchar(8) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_puser_site_rolle (
  `puser_id` int(10) unsigned NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `rolle` varchar(24) NOT NULL,
  PRIMARY KEY (`puser_id`,`site_id`),
  KEY `idx_site` (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_rpc (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `site_id` varchar(190) NOT NULL,
  `sitzung` bigint(20) unsigned NOT NULL,
  `methode` varchar(32) NOT NULL,
  `params` text DEFAULT NULL,
  `state` varchar(12) NOT NULL,
  `ergebnis` mediumtext DEFAULT NULL,
  `von` int(10) unsigned DEFAULT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `abgeholt_at` int(10) unsigned DEFAULT NULL,
  `fertig_at` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `k_sitzung` (`sitzung`,`state`),
  KEY `k_site` (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_rpc_sitzung (
  `id` bigint(20) unsigned NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `device_id` varchar(190) NOT NULL,
  `von` int(10) unsigned DEFAULT NULL,
  `geoeffnet_at` int(10) unsigned DEFAULT NULL,
  `ablauf` int(10) unsigned NOT NULL,
  `letzter_poll` int(10) unsigned DEFAULT NULL,
  `zuschauer_at` int(10) unsigned DEFAULT NULL,
  `fehler` varchar(32) DEFAULT NULL,
  `ende_grund` varchar(32) DEFAULT NULL,
  `ende_at` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `k_geraet` (`device_id`,`id`),
  KEY `k_site` (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_schema (
  `id` varchar(190) NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `msno` int(10) unsigned DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `bild_datei` varchar(190) DEFAULT NULL,
  `bild_typ` varchar(8) DEFAULT NULL,
  `bild_w` smallint(5) unsigned DEFAULT NULL,
  `bild_h` smallint(5) unsigned DEFAULT NULL,
  `bild_bytes` int(10) unsigned DEFAULT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `updated_at` int(10) unsigned NOT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `bild_modus` varchar(16) NOT NULL DEFAULT 'passend',
  PRIMARY KEY (`id`),
  KEY `idx_site` (`site_id`,`msno`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_schema_element (
  `id` varchar(190) NOT NULL,
  `schema_id` varchar(190) NOT NULL,
  `site_id` varchar(190) NOT NULL,
  `art` varchar(16) NOT NULL,
  `msno` int(10) unsigned NOT NULL,
  `ziel` varchar(500) NOT NULL,
  `x` decimal(8,4) NOT NULL DEFAULT 0.0000,
  `y` decimal(8,4) NOT NULL DEFAULT 0.0000,
  `w` decimal(8,4) NOT NULL DEFAULT 20.0000,
  `h` decimal(8,4) NOT NULL DEFAULT 10.0000,
  `rot` smallint(5) unsigned NOT NULL DEFAULT 0,
  `z` smallint(6) NOT NULL DEFAULT 0,
  `schrift_pt` decimal(5,1) NOT NULL DEFAULT 12.0,
  `fett` tinyint(1) NOT NULL DEFAULT 0,
  `kursiv` tinyint(1) NOT NULL DEFAULT 0,
  `rahmen` tinyint(1) NOT NULL DEFAULT 1,
  `schrift_farbe` char(7) DEFAULT NULL,
  `bg_farbe` char(7) DEFAULT NULL,
  `rahmen_farbe` char(7) DEFAULT NULL,
  `beschriftung` varchar(120) DEFAULT NULL,
  `einheit` varchar(24) DEFAULT NULL,
  `zu_0` varchar(40) DEFAULT NULL,
  `zu_1` varchar(40) DEFAULT NULL,
  `stufe` varchar(8) NOT NULL DEFAULT 'fein',
  `zoom` varchar(16) DEFAULT NULL,
  `bg_alpha` tinyint(3) unsigned NOT NULL DEFAULT 100,
  `icon` varchar(40) DEFAULT NULL,
  `icon_pos` varchar(6) NOT NULL DEFAULT 'vorn',
  `icon_fill` tinyint(1) NOT NULL DEFAULT 0,
  `icon_farbe` char(7) DEFAULT NULL,
  `icon_zustand` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_schema` (`schema_id`),
  KEY `idx_site` (`site_id`,`msno`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_site (
  `id` varchar(190) NOT NULL,
  `name` varchar(190) NOT NULL,
  `state` varchar(16) NOT NULL DEFAULT 'active',
  `last_seen` int(10) unsigned DEFAULT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `msno_next` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_state` (`state`),
  KEY `idx_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_site_config (
  `site_id` varchar(190) NOT NULL,
  `json` text NOT NULL,
  `updated_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_site_desired (
  `site_id` varchar(190) NOT NULL,
  `json` text NOT NULL,
  `updated_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_vault (
  `site_id` varchar(190) NOT NULL,
  `kdf_salt` varchar(64) NOT NULL,
  `kdf_iter` int(10) unsigned NOT NULL,
  `ident_pub` varchar(64) NOT NULL,
  `enc_pub` varchar(64) NOT NULL,
  `enc_sig` varchar(128) NOT NULL,
  `key_version` int(10) unsigned NOT NULL,
  `ring_wrap` mediumtext NOT NULL,
  `updated_at` int(10) unsigned NOT NULL,
  `wh_salt` varchar(64) DEFAULT NULL,
  `wh_schluessel` varchar(190) DEFAULT NULL,
  `wh_ring` mediumtext DEFAULT NULL,
  `wh_at` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fm_vault_entry (
  `site_id` varchar(190) NOT NULL,
  `entry_key` varchar(190) NOT NULL,
  `key_version` int(10) unsigned NOT NULL,
  `rev` int(10) unsigned NOT NULL DEFAULT 1,
  `cipher` mediumtext NOT NULL,
  `updated_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`site_id`,`entry_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Datenzeilen einer frischen Installation. INSERT IGNORE: ein erneuter Lauf
-- nach Verlust von fm_meta legt nichts doppelt an.

INSERT IGNORE INTO fm_meta (k, v)
  VALUES ('statistik_an', '1');
INSERT IGNORE INTO fm_puser (email, name, pw_hash, rolle, rolle_modus, mfa_typ, totp_secret, mfa_mail, recovery, state, last_login, created_at, sprache)
  VALUES ('RemoteSupport@smartfleetmanager.de', 'Remote Support', '$argon2id$v=19$m=65536,t=4,p=1$REUvUjhLS2loaVJSZktLWQ$BqjZ2Hna0nt1JGLaiOw77QCMFr+vRQ8VtzB3ViIqQ8E', 'inhaber', 'global', '', NULL, NULL, NULL, 'inactive', NULL, UNIX_TIMESTAMP(), NULL);
