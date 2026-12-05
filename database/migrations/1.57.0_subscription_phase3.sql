-- Veggie Tokri schema 1.57.0 — Subscription Phase 3 (allowance payments, cancellation requests).

SET NAMES utf8mb4;
SET time_zone = '+05:30';

SET @db := DATABASE();

CREATE TABLE IF NOT EXISTS `subscription_allowance_payments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `subscription_delivery_day_id` BIGINT UNSIGNED NOT NULL,
  `customer_subscription_id` BIGINT UNSIGNED NOT NULL,
  `basket_id` BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `gateway` VARCHAR(32) NOT NULL,
  `amount_inr` DECIMAL(12,2) NOT NULL,
  `tax_inr` DECIMAL(12,2) NOT NULL DEFAULT 0,
  `currency` CHAR(3) NOT NULL DEFAULT 'INR',
  `status` VARCHAR(32) NOT NULL DEFAULT 'created',
  `idempotency_key` VARCHAR(64) NOT NULL,
  `gateway_order_id` VARCHAR(64) NULL,
  `gateway_payment_id` VARCHAR(64) NULL,
  `gateway_event_id` VARCHAR(64) NULL,
  `snapshot_json` JSON NOT NULL,
  `captured_at` TIMESTAMP NULL DEFAULT NULL,
  `failed_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_allowance_pay_idempotency` (`idempotency_key`),
  KEY `idx_allowance_pay_day` (`subscription_delivery_day_id`, `status`),
  KEY `idx_allowance_pay_gw_order` (`gateway_order_id`),
  KEY `idx_allowance_pay_sub` (`customer_subscription_id`, `status`),
  CONSTRAINT `fk_sap_day` FOREIGN KEY (`subscription_delivery_day_id`) REFERENCES `subscription_delivery_days` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sap_sub` FOREIGN KEY (`customer_subscription_id`) REFERENCES `customer_subscriptions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sap_basket` FOREIGN KEY (`basket_id`) REFERENCES `subscription_delivery_baskets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `subscription_cancellation_requests` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_subscription_id` BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `status` VARCHAR(32) NOT NULL DEFAULT 'requested',
  `reason_text` TEXT NULL,
  `estimated_refund_inr` DECIMAL(12,2) NULL,
  `approved_refund_inr` DECIMAL(12,2) NULL,
  `refund_payment_id` BIGINT UNSIGNED NULL,
  `admin_user_id` INT UNSIGNED NULL,
  `admin_note` TEXT NULL,
  `idempotency_key` VARCHAR(64) NOT NULL,
  `requested_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resolved_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cancel_req_idempotency` (`idempotency_key`),
  KEY `idx_cancel_req_sub_status` (`customer_subscription_id`, `status`),
  KEY `idx_cancel_req_queue` (`status`, `requested_at`),
  CONSTRAINT `fk_scr_sub` FOREIGN KEY (`customer_subscription_id`) REFERENCES `customer_subscriptions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'subscription_delivery_baskets' AND COLUMN_NAME = 'covered_total_inr'
);
SET @ddl := IF(
  @col_exists = 0,
  'ALTER TABLE `subscription_delivery_baskets`
     ADD COLUMN `covered_total_inr` DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER `total_inr`,
     ADD COLUMN `additional_pending_inr` DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER `covered_total_inr`,
     ADD COLUMN `additional_payment_id` BIGINT UNSIGNED NULL AFTER `additional_pending_inr`',
  'SELECT 1'
);
PREPARE stmt_sdb FROM @ddl;
EXECUTE stmt_sdb;
DEALLOCATE PREPARE stmt_sdb;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'subscription_delivery_basket_items' AND COLUMN_NAME = 'funding_source'
);
SET @ddl := IF(
  @col_exists = 0,
  'ALTER TABLE `subscription_delivery_basket_items`
     ADD COLUMN `funding_source` VARCHAR(32) NOT NULL DEFAULT ''subscription'' COMMENT ''subscription|additional_pending|additional_paid'' AFTER `line_total_inr`',
  'SELECT 1'
);
PREPARE stmt_sdbi FROM @ddl;
EXECUTE stmt_sdbi;
DEALLOCATE PREPARE stmt_sdbi;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'subscription_payments' AND COLUMN_NAME = 'invoice_document_id'
);
SET @ddl := IF(
  @col_exists = 0,
  'ALTER TABLE `subscription_payments` ADD COLUMN `invoice_document_id` BIGINT UNSIGNED NULL AFTER `amount_refunded_inr`',
  'SELECT 1'
);
PREPARE stmt_sp FROM @ddl;
EXECUTE stmt_sp;
DEALLOCATE PREPARE stmt_sp;

UPDATE `settings` SET `setting_value` = '1.57.0-subscription-phase3' WHERE `setting_key` = 'schema_version';