-- Apply after the installed migration chain, before enabling Phase 1 tracking.
-- Also compatible with the clean installer baseline (1.65.0). See rollback notes.
CREATE TABLE IF NOT EXISTS meta_marketing_consent (
    customer_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    grant_id CHAR(32) DEFAULT NULL,
    expires_at DATETIME DEFAULT NULL,
    CONSTRAINT fk_meta_consent_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE meta_capi_events
    ADD COLUMN tracking_mode VARCHAR(10) DEFAULT NULL,
    ADD COLUMN tracking_environment VARCHAR(16) DEFAULT NULL,
    ADD COLUMN dataset_id VARCHAR(25) DEFAULT NULL,
    ADD COLUMN test_event_code VARCHAR(32) DEFAULT NULL,
    ADD COLUMN payment_id BIGINT UNSIGNED DEFAULT NULL,
    ADD COLUMN consent_grant_id CHAR(32) DEFAULT NULL,
    ADD COLUMN browser_claimed_at DATETIME DEFAULT NULL,
    ADD COLUMN browser_data JSON DEFAULT NULL,
    ADD COLUMN tracking_failure_at DATETIME DEFAULT NULL,
    ADD COLUMN tracking_failure_reason VARCHAR(255) DEFAULT NULL,
    ADD INDEX idx_meta_tracking_expiry (created_at, id);

UPDATE meta_capi_events
SET status = 'quarantined', attempts = max_attempts, next_attempt_at = NULL,
    worker_token = NULL, processing_started_at = NULL,
    last_error = 'Legacy event has no verified destination or consent.',
    payload_json = JSON_OBJECT('scrubbed', 'legacy')
WHERE tracking_mode IS NULL AND status IN ('pending', 'failed', 'processing');

UPDATE orders SET admin_meta_json = JSON_REMOVE(admin_meta_json, '$.meta_tracking')
WHERE JSON_CONTAINS_PATH(admin_meta_json, 'one', '$.meta_tracking');

ALTER TABLE orders
    ADD COLUMN meta_checkout_context_at BIGINT UNSIGNED GENERATED ALWAYS AS (
        CAST(JSON_UNQUOTE(JSON_EXTRACT(admin_meta_json, '$.meta_tracking.context_time')) AS UNSIGNED)
    ) VIRTUAL,
    ADD INDEX idx_meta_checkout_context (meta_checkout_context_at);

INSERT IGNORE INTO settings (setting_key, setting_value, is_encrypted)
VALUES ('meta.tracking_mode', 'disabled', 0);

-- Leave the baseline label intact on a clean installer that lacks intervening releases.
UPDATE settings SET setting_value = '1.74.0-meta-tracking-foundation'
WHERE setting_key = 'schema_version' AND setting_value LIKE '1.73.0%';
