-- Stop the Phase 6 cron and disable the host live-request gate before applying.
UPDATE settings SET setting_value=JSON_SET(setting_value,'$.enabled',CAST('false' AS JSON))
WHERE setting_key='marketing_ai.global' AND JSON_VALID(setting_value);
UPDATE marketing_ai_jobs
SET status='cancelled', stage='cancelled', lease_until=NULL, finished_at=UTC_TIMESTAMP(), checkpoint=NULL
WHERE status IN ('queued','retry','running');
-- Preserve all historical results, evidence, credentials and diagnostics.
