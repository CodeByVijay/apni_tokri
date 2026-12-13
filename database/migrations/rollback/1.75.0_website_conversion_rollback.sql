-- Operational rollback preserves measurements and the ability to redeploy.
-- Stop website analytics retention after disabling collection. Keep the Phase 1 worker in service.
UPDATE settings SET setting_value = '0'
WHERE setting_key IN ('website.analytics_enabled', 'website.attribution_enabled', 'website.diagnostics_enabled');
