-- Requires the Partner Hub tables and the Meta tracking foundation migration.
-- Existing outbox rows keep NULL here and continue through the Website worker path.
ALTER TABLE meta_capi_events
    MODIFY order_id BIGINT UNSIGNED DEFAULT NULL,
    MODIFY order_number VARCHAR(32) DEFAULT NULL,
    ADD COLUMN partner_creator_id BIGINT UNSIGNED DEFAULT NULL,
    ADD INDEX idx_meta_capi_partner (partner_creator_id, sent_at);

ALTER TABLE partner_creators
    ADD COLUMN meta_consent_grant CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    ADD COLUMN meta_consent_expires_at DATETIME DEFAULT NULL,
    ADD INDEX idx_partner_meta_consent (meta_consent_grant);

UPDATE settings SET setting_value = '1.81.0-partner-meta-tracking'
WHERE setting_key = 'schema_version' AND setting_value LIKE '1.80.0%';
