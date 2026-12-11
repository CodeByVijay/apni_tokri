-- Partner Hub Phase 4 — Step C: Commission Ledger, Payout Requests & Settings
-- Requires:
--   1. Main app commerce & RBAC tables (orders, admin_users, admin_roles, admin_permissions, admin_role_permissions)
--   2. Partner Hub Phase 3 tables (partner_creators, partner_settings)
--   3. Step A (1.66.0) and Step B (1.67.0) migrations
-- Idempotent / additive: Does not alter existing commerce tables.
-- Do NOT execute without project owner approval.

SET NAMES utf8mb4;

-- 1. Optional Partner-Wise Commission Rate Override
CREATE TABLE IF NOT EXISTS `partner_commission_overrides` (
  `creator_id` BIGINT UNSIGNED NOT NULL,
  `commission_percent` DECIMAL(5,2) NOT NULL,
  `reason` VARCHAR(500) NOT NULL DEFAULT '',
  `updated_by_admin_id` INT UNSIGNED NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`creator_id`),
  CONSTRAINT `ck_pco_percent` CHECK (`commission_percent` >= 0.00 AND `commission_percent` <= 100.00),
  CONSTRAINT `fk_pco_creator` FOREIGN KEY (`creator_id`) REFERENCES `partner_creators` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_pco_admin` FOREIGN KEY (`updated_by_admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Partner Commissions (1:1 per attributed order, immutable calculation snapshots)
CREATE TABLE IF NOT EXISTS `partner_commissions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `creator_id` BIGINT UNSIGNED NOT NULL,
  `attribution_source` ENUM('coupon', 'referral') NOT NULL,
  `rate_percent` DECIMAL(5,2) NOT NULL,
  `gross_product_paise` BIGINT NOT NULL,
  `discount_paise` BIGINT NOT NULL,
  `delivery_fee_paise` BIGINT NOT NULL,
  `eligible_amount_paise` BIGINT NOT NULL,
  `commission_paise` BIGINT NOT NULL,
  `reversed_paise` BIGINT NOT NULL DEFAULT 0,
  `status` ENUM('pending', 'on_hold', 'available', 'reserved', 'paid', 'cancelled', 'reversed') NOT NULL DEFAULT 'pending',
  `review_required` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `review_note` VARCHAR(500) NULL,
  `holding_days` INT UNSIGNED NOT NULL DEFAULT 7,
  `delivered_at` DATETIME NULL,
  `holding_ends_at` DATETIME NULL,
  `available_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pc_order` (`order_id`),
  KEY `ix_pc_creator_status` (`creator_id`, `status`, `created_at`),
  KEY `ix_pc_holding` (`status`, `holding_ends_at`),
  CONSTRAINT `fk_pc_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_pc_creator` FOREIGN KEY (`creator_id`) REFERENCES `partner_creators` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Partner Payout Details (UPI / Bank Transfer)
CREATE TABLE IF NOT EXISTS `partner_payout_details` (
  `creator_id` BIGINT UNSIGNED NOT NULL,
  `preferred_method` ENUM('upi', 'bank_transfer') NOT NULL DEFAULT 'upi',
  `upi_id` VARCHAR(120) NULL,
  `account_holder_name` VARCHAR(120) NULL,
  `bank_name` VARCHAR(120) NULL,
  `account_number_last4` VARCHAR(4) NULL,
  `account_number_masked` VARCHAR(32) NULL,
  `account_number_encrypted` TEXT NULL,
  `ifsc_code` VARCHAR(16) NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`creator_id`),
  CONSTRAINT `fk_ppd_creator` FOREIGN KEY (`creator_id`) REFERENCES `partner_creators` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Partner Payout Requests (Manual approval & settlement)
CREATE TABLE IF NOT EXISTS `partner_payout_requests` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_number` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `creator_id` BIGINT UNSIGNED NOT NULL,
  `amount_paise` BIGINT NOT NULL,
  `payment_method` ENUM('upi', 'bank_transfer') NOT NULL,
  `payout_snapshot_json` JSON NOT NULL,
  `status` ENUM('pending', 'approved', 'rejected', 'paid') NOT NULL DEFAULT 'pending',
  `admin_remarks` VARCHAR(500) NULL,
  `rejection_reason` VARCHAR(500) NULL,
  `transaction_reference` VARCHAR(120) NULL,
  `paid_date` DATE NULL,
  `reviewed_by_admin_id` INT UNSIGNED NULL,
  `paid_by_admin_id` INT UNSIGNED NULL,
  `requested_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reviewed_at` DATETIME NULL,
  `paid_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ppr_number` (`request_number`),
  KEY `ix_ppr_creator_status` (`creator_id`, `status`, `requested_at`),
  KEY `ix_ppr_status` (`status`, `requested_at`),
  CONSTRAINT `ck_ppr_amount` CHECK (`amount_paise` > 0),
  CONSTRAINT `fk_ppr_creator` FOREIGN KEY (`creator_id`) REFERENCES `partner_creators` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ppr_reviewed_admin` FOREIGN KEY (`reviewed_by_admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ppr_paid_admin` FOREIGN KEY (`paid_by_admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Append-Only Financial Ledger (duplicate-event protection via idempotency_key)
CREATE TABLE IF NOT EXISTS `partner_commission_ledger` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `creator_id` BIGINT UNSIGNED NOT NULL,
  `commission_id` BIGINT UNSIGNED NULL,
  `payout_request_id` BIGINT UNSIGNED NULL,
  `entry_type` ENUM(
    'commission_pending',
    'commission_on_hold',
    'commission_available',
    'commission_cancelled',
    'refund_reversal',
    'negative_adjustment',
    'payout_reserved',
    'payout_released',
    'payout_paid'
  ) NOT NULL,
  `amount_paise` BIGINT NOT NULL,
  `idempotency_key` VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `notes` VARCHAR(500) NOT NULL DEFAULT '',
  `created_by_admin_id` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pcl_idempotency` (`idempotency_key`),
  KEY `ix_pcl_creator_date` (`creator_id`, `created_at`),
  KEY `ix_pcl_commission` (`commission_id`),
  KEY `ix_pcl_payout` (`payout_request_id`),
  CONSTRAINT `fk_pcl_creator` FOREIGN KEY (`creator_id`) REFERENCES `partner_creators` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_pcl_commission` FOREIGN KEY (`commission_id`) REFERENCES `partner_commissions` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_pcl_payout` FOREIGN KEY (`payout_request_id`) REFERENCES `partner_payout_requests` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_pcl_admin` FOREIGN KEY (`created_by_admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Granular Step C Admin Permissions
INSERT INTO `admin_permissions` (`slug`, `name`, `module`) VALUES
  ('partners.commissions.view', 'View partner commissions and financial ledger', 'partners'),
  ('partners.commissions.manage', 'Manage partner commission overrides and adjustments', 'partners'),
  ('partners.payouts.view', 'View partner payout requests and history', 'partners'),
  ('partners.payouts.manage', 'Approve, reject, and settle partner payouts', 'partners')
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `module` = VALUES(`module`);

INSERT IGNORE INTO `admin_role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `admin_roles` r
INNER JOIN `admin_permissions` p ON p.slug IN (
  'partners.commissions.view',
  'partners.commissions.manage',
  'partners.payouts.view',
  'partners.payouts.manage'
)
WHERE r.slug = 'super_admin';

-- 7. Step C Settings (disabled until admin configures and enables them; no default commission % assumed)
INSERT INTO `partner_settings` (`setting_key`, `setting_value`) VALUES
  ('commission_enabled', '0'),
  ('default_commission_percent', ''),
  ('commission_holding_days', '7'),
  ('payout_enabled', '0'),
  ('min_withdrawal_inr', '200')
ON DUPLICATE KEY UPDATE
  `setting_key` = `partner_settings`.`setting_key`;
