-- Reporting indexes for workspace totals, review lists, and automation history.

SET @ui08_index_sql = IF(NOT EXISTS (
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='marketing_ai_jobs' AND INDEX_NAME='ix_marketing_ai_jobs_created'
), 'ALTER TABLE marketing_ai_jobs ADD INDEX ix_marketing_ai_jobs_created (created_at,owner_id)', 'SELECT 1');
PREPARE ui08_index_stmt FROM @ui08_index_sql;
EXECUTE ui08_index_stmt;
DEALLOCATE PREPARE ui08_index_stmt;

SET @ui08_index_sql = IF(NOT EXISTS (
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='marketing_ai_jobs' AND INDEX_NAME='ix_marketing_ai_jobs_finished'
), 'ALTER TABLE marketing_ai_jobs ADD INDEX ix_marketing_ai_jobs_finished (kind,status,finished_at,owner_id)', 'SELECT 1');
PREPARE ui08_index_stmt FROM @ui08_index_sql;
EXECUTE ui08_index_stmt;
DEALLOCATE PREPARE ui08_index_stmt;

SET @ui08_index_sql = IF(NOT EXISTS (
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='marketing_ai_conversations' AND INDEX_NAME='ix_marketing_ai_conversations_created'
), 'ALTER TABLE marketing_ai_conversations ADD INDEX ix_marketing_ai_conversations_created (created_at,owner_id)', 'SELECT 1');
PREPARE ui08_index_stmt FROM @ui08_index_sql;
EXECUTE ui08_index_stmt;
DEALLOCATE PREPARE ui08_index_stmt;

SET @ui08_index_sql = IF(NOT EXISTS (
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='admin_audit_logs' AND INDEX_NAME='ix_audit_action_datetime'
), 'ALTER TABLE admin_audit_logs ADD INDEX ix_audit_action_datetime (action,created_at)', 'SELECT 1');
PREPARE ui08_index_stmt FROM @ui08_index_sql;
EXECUTE ui08_index_stmt;
DEALLOCATE PREPARE ui08_index_stmt;

UPDATE settings SET setting_value='1.80.0-ui08-backend-readiness'
WHERE setting_key='schema_version' AND setting_value='1.79.0-campaign-investigation-observations';
