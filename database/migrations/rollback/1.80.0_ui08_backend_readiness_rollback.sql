-- Preserve all AI job results and the recommendation and trigger audit history.

SET @ui08_index_sql = IF(EXISTS (
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='marketing_ai_jobs' AND INDEX_NAME='ix_marketing_ai_jobs_created'
), 'ALTER TABLE marketing_ai_jobs DROP INDEX ix_marketing_ai_jobs_created', 'SELECT 1');
PREPARE ui08_index_stmt FROM @ui08_index_sql;
EXECUTE ui08_index_stmt;
DEALLOCATE PREPARE ui08_index_stmt;

SET @ui08_index_sql = IF(EXISTS (
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='marketing_ai_jobs' AND INDEX_NAME='ix_marketing_ai_jobs_finished'
), 'ALTER TABLE marketing_ai_jobs DROP INDEX ix_marketing_ai_jobs_finished', 'SELECT 1');
PREPARE ui08_index_stmt FROM @ui08_index_sql;
EXECUTE ui08_index_stmt;
DEALLOCATE PREPARE ui08_index_stmt;

SET @ui08_index_sql = IF(EXISTS (
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='marketing_ai_conversations' AND INDEX_NAME='ix_marketing_ai_conversations_created'
), 'ALTER TABLE marketing_ai_conversations DROP INDEX ix_marketing_ai_conversations_created', 'SELECT 1');
PREPARE ui08_index_stmt FROM @ui08_index_sql;
EXECUTE ui08_index_stmt;
DEALLOCATE PREPARE ui08_index_stmt;

SET @ui08_index_sql = IF(EXISTS (
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='admin_audit_logs' AND INDEX_NAME='ix_audit_action_datetime'
), 'ALTER TABLE admin_audit_logs DROP INDEX ix_audit_action_datetime', 'SELECT 1');
PREPARE ui08_index_stmt FROM @ui08_index_sql;
EXECUTE ui08_index_stmt;
DEALLOCATE PREPARE ui08_index_stmt;

UPDATE settings SET setting_value='1.79.0-campaign-investigation-observations'
WHERE setting_key='schema_version' AND setting_value='1.80.0-ui08-backend-readiness';
