-- Stop the AI worker while applying operational rollback. Preserve observations and completed results.
UPDATE settings SET setting_value=JSON_SET(setting_value,'$.enabled',false)
WHERE setting_key LIKE 'marketing_ai.campaign_trigger.%' AND JSON_VALID(setting_value);

UPDATE marketing_ai_jobs SET status='cancelled',stage='cancelled',lease_until=NULL,checkpoint=NULL,finished_at=UTC_TIMESTAMP(),
    fingerprint=IF(JSON_EXTRACT(payload,'$.retain_fingerprint')=TRUE,fingerprint,NULL)
WHERE status IN ('queued','running','retry') AND JSON_CONTAINS_PATH(payload,'one','$.investigation');
