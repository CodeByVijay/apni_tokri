-- Stop the new cron and disable both channels before any code rollback.
-- Preserve the outbox columns, durable consent and quarantine markers. Scrub
-- any remaining new unsent events so older application code cannot replay them.
UPDATE settings SET setting_value = '0' WHERE setting_key IN ('meta.pixel_enabled', 'meta.capi_enabled');
UPDATE settings SET setting_value = 'disabled' WHERE setting_key = 'meta.tracking_mode';
UPDATE meta_capi_events
SET status = 'quarantined', attempts = max_attempts, next_attempt_at = NULL,
    worker_token = NULL, processing_started_at = NULL, browser_data = NULL,
    last_error = 'Delivery stopped during tracking rollback.',
    payload_json = JSON_OBJECT('scrubbed', 'rollback')
WHERE status IN ('pending', 'failed', 'processing');
UPDATE meta_capi_events SET browser_data = NULL WHERE browser_data IS NOT NULL;
UPDATE orders SET admin_meta_json = JSON_REMOVE(admin_meta_json, '$.meta_tracking')
WHERE JSON_CONTAINS_PATH(admin_meta_json, 'one', '$.meta_tracking');
-- Keep both flags off under older code. Reinstall by redeploying the new code
-- with this preserved schema. Neither overwritten payloads nor legacy
-- snapshots can be restored by rollback.
