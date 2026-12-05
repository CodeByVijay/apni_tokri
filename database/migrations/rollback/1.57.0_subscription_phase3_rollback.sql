-- Rollback 1.57.0 — Subscription Phase 3.
-- Aborts if captured allowance payments exist (protects financial history).

SET NAMES utf8mb4;

SET @captured := 0;
SET @cancel_rows := 0;
SET @tbl := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscription_allowance_payments'
);
SET @captured := IF(@tbl > 0,
  (SELECT COUNT(*) FROM subscription_allowance_payments WHERE status = 'captured'),
  0);
SET @cancel_tbl := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscription_cancellation_requests'
);
SET @cancel_rows := IF(@cancel_tbl > 0,
  (SELECT COUNT(*) FROM subscription_cancellation_requests
   WHERE status IN ('approved', 'completed') OR approved_refund_inr > 0 OR refund_payment_id IS NOT NULL),
  0);
SET @msg := IF(@captured > 0,
  'ROLLBACK BLOCKED: captured subscription_allowance_payments exist',
  IF(@cancel_rows > 0,
    'ROLLBACK BLOCKED: resolved subscription_cancellation_requests exist',
    'OK'
  )
);
SELECT @msg AS rollback_guard;

SET @blocked := IF(@captured > 0 OR @cancel_rows > 0, 1, 0);

SET @ddl := IF(@blocked = 0 AND @tbl > 0,
  'DROP TABLE IF EXISTS `subscription_cancellation_requests`',
  'SELECT 1'
);
PREPARE s1 FROM @ddl;
EXECUTE s1;
DEALLOCATE PREPARE s1;

SET @ddl := IF(@blocked = 0 AND @tbl > 0,
  'DROP TABLE IF EXISTS `subscription_allowance_payments`',
  'SELECT 1'
);
PREPARE s2 FROM @ddl;
EXECUTE s2;
DEALLOCATE PREPARE s2;

SET @db := DATABASE();

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'subscription_payments' AND COLUMN_NAME = 'invoice_document_id'
);
SET @ddl := IF(@blocked = 0 AND @col_exists > 0,
  'ALTER TABLE `subscription_payments` DROP COLUMN `invoice_document_id`',
  'SELECT 1'
);
PREPARE s3 FROM @ddl;
EXECUTE s3;
DEALLOCATE PREPARE s3;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'subscription_delivery_basket_items' AND COLUMN_NAME = 'funding_source'
);
SET @ddl := IF(@blocked = 0 AND @col_exists > 0,
  'ALTER TABLE `subscription_delivery_basket_items` DROP COLUMN `funding_source`',
  'SELECT 1'
);
PREPARE s4 FROM @ddl;
EXECUTE s4;
DEALLOCATE PREPARE s4;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'subscription_delivery_baskets' AND COLUMN_NAME = 'covered_total_inr'
);
SET @ddl := IF(@blocked = 0 AND @col_exists > 0,
  'ALTER TABLE `subscription_delivery_baskets`
     DROP COLUMN `additional_payment_id`,
     DROP COLUMN `additional_pending_inr`,
     DROP COLUMN `covered_total_inr`',
  'SELECT 1'
);
PREPARE s5 FROM @ddl;
EXECUTE s5;
DEALLOCATE PREPARE s5;

UPDATE `settings` SET `setting_value` = '1.55.0-cart-recovery-phase3' WHERE `setting_key` = 'schema_version';