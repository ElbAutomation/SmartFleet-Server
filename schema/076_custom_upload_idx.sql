-- ProjektCustom::sweep() sucht liegengebliebene Uploads ueber updated_at,
-- wie Backup::sweep() und Projekt::sweep() - deren Tabellen haben den Index
-- seit jeher, diese nicht. Seit Server 1.6.3 laufen alle drei stuendlich aus
-- dem Poll (Api\Sync, META_ABLAGE_LAST_RUN).
ALTER TABLE fm_ms_projekt_custom_upload ADD KEY idx_updated (updated_at);
