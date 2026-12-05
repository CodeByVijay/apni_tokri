-- SUPERSEDED: promoted to database/migrations/1.57.0_subscription_phase3.sql (official chain).
-- Retained for diff reference only — do not apply in addition to 1.57.0.
--
-- Rollback: drop tables/columns in reverse order (see bottom).

-- Additional product payment above daily subscription allowance (per delivery day).
CREATE TABLE IF NOT EXISTS `subscription_allowance_payments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `subscription_delivery_day_id` bigint unsigned NOT NULL,
  `customer_subscription_id` bigint unsigned NOT NULL,
  `basket_id` bigint unsigned NOT NULL,
  `customer_id` bigint unsigned NOT NULL,
  `gateway` varchar(32) NOT NULL,
  `amount_inr` decimal(12,2) NOT NULL,
  `tax_inr` decimal(12,2) NOT NULL DEFAULT '0.00',
  `currency` char(3) NOT NULL DEFAULT 'INR',
  `status` varchar(32) NOT NULL DEFAULT 'created',
  `idempotency_key` varchar(64) NOT NULL,
  `gateway_order_id` varchar(64) DEFAULT NULL,
  `gateway_payment_id` varchar(64) DEFAULT NULL,
  `snapshot_json` json NOT NULL COMMENT 'Immutable basket lines and amounts at payment initiation',
  `captured_at` timestamp NULL DEFAULT NULL,
  `failed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_allowance_pay_idempotency` (`idempotency_key`),
  KEY `idx_allowance_pay_day` (`subscription_delivery_day_id`,`status`),
  KEY `idx_allowance_pay_sub` (`customer_subscription_id`,`status`),
  CONSTRAINT `fk_sap_day` FOREIGN KEY (`subscription_delivery_day_id`) REFERENCES `subscription_delivery_days` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sap_sub` FOREIGN KEY (`customer_subscription_id`) REFERENCES `customer_subscriptions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sap_basket` FOREIGN KEY (`basket_id`) REFERENCES `subscription_delivery_baskets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Whole-subscription cancellation requests (customer-initiated; admin resolves).
CREATE TABLE IF NOT EXISTS `subscription_cancellation_requests` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `customer_subscription_id` bigint unsigned NOT NULL,
  `customer_id` bigint unsigned NOT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'requested',
  `reason_text` text,
  `estimated_refund_inr` decimal(12,2) DEFAULT NULL,
  `approved_refund_inr` decimal(12,2) DEFAULT NULL,
  `refund_payment_id` bigint unsigned DEFAULT NULL COMMENT 'subscription_payments.id for gateway refund',
  `admin_user_id` int unsigned DEFAULT NULL,
  `admin_note` text,
  `idempotency_key` varchar(64) NOT NULL,
  `requested_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cancel_req_idempotency` (`idempotency_key`),
  KEY `idx_cancel_req_sub_status` (`customer_subscription_id`,`status`),
  KEY `idx_cancel_req_queue` (`status`,`requested_at`),
  CONSTRAINT `fk_scr_sub` FOREIGN KEY (`customer_subscription_id`) REFERENCES `customer_subscriptions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `subscription_delivery_baskets`
  ADD COLUMN `covered_total_inr` decimal(12,2) NOT NULL DEFAULT '0.00' AFTER `total_inr`,
  ADD COLUMN `additional_pending_inr` decimal(12,2) NOT NULL DEFAULT '0.00' AFTER `covered_total_inr`,
  ADD COLUMN `additional_payment_id` bigint unsigned DEFAULT NULL AFTER `additional_pending_inr`;

ALTER TABLE `subscription_delivery_basket_items`
  ADD COLUMN `funding_source` varchar(32) NOT NULL DEFAULT 'subscription' COMMENT 'subscription|additional_pending|additional_paid' AFTER `line_total_inr`;

ALTER TABLE `subscription_payments`
  ADD COLUMN `invoice_document_id` bigint unsigned DEFAULT NULL COMMENT 'Future link to subscription invoice record' AFTER `amount_refunded_inr`;

-- Rollback (manual):
-- ALTER TABLE subscription_payments DROP COLUMN invoice_document_id;
-- ALTER TABLE subscription_delivery_basket_items DROP COLUMN funding_source;
-- ALTER TABLE subscription_delivery_baskets DROP COLUMN additional_payment_id, DROP COLUMN additional_pending_inr, DROP COLUMN covered_total_inr;
-- DROP TABLE subscription_cancellation_requests;
-- DROP TABLE subscription_allowance_payments;