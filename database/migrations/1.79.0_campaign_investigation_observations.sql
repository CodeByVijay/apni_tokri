-- Preserve unknown first observations for entities imported before this migration.
SET @marketing_first_seen_sql = IF(EXISTS (
    SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='meta_marketing_entities' AND COLUMN_NAME='first_observed_at_utc'
), 'SELECT 1', 'ALTER TABLE meta_marketing_entities ADD COLUMN first_observed_at_utc DATETIME NULL DEFAULT NULL,
    ADD INDEX ix_meta_marketing_first_observed (account_id,entity_level,first_observed_at_utc,entity_id)');
PREPARE marketing_first_seen_stmt FROM @marketing_first_seen_sql;
EXECUTE marketing_first_seen_stmt;
DEALLOCATE PREPARE marketing_first_seen_stmt;

-- UTC_TIMESTAMP() as an expression is evaluated on insertion and does not rewrite preexisting NULLs.
ALTER TABLE meta_marketing_entities ALTER COLUMN first_observed_at_utc SET DEFAULT (UTC_TIMESTAMP());

UPDATE settings SET setting_value='1.79.0-campaign-investigation-observations'
WHERE setting_key='schema_version' AND setting_value LIKE '1.78.0%';
