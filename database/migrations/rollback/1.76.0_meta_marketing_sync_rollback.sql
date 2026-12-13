-- Stop cron/sync_meta_marketing.php before applying. Keep historical observations.
UPDATE settings
SET setting_value = JSON_SET(setting_value, '$.enabled', CAST('false' AS JSON), '$.revision', REPLACE(UUID(), '-', ''))
WHERE setting_key = 'meta_marketing.configuration' AND JSON_VALID(setting_value);
UPDATE meta_marketing_sync_state
SET requested = NULL, status = 'idle', checkpoint = NULL, due_at = NULL, retry_at = NULL, retry_count = 0;
