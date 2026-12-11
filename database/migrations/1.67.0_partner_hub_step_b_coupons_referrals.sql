-- Partner Hub Phase 4 — Step B: Coupon Assignment, Referral Links & Order Attribution
-- Requires:
--   1. Main app commerce & RBAC tables (orders, coupons, admin_users, admin_roles, admin_permissions, admin_role_permissions)
--   2. Partner Hub Phase 3 tables (partner_creators, partner_settings)
--   3. Step A migration (1.66.0_partner_hub_admin_mvp.sql)
-- Idempotent / additive: Does not alter existing commerce tables.
-- Do NOT execute without project owner approval.

SET NAMES utf8mb4;

-- 1. Partner Coupon Assignments (1 active coupon per partner, 1 active partner per coupon)
CREATE TABLE IF NOT EXISTS `partner_coupon_assignments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `creator_id` BIGINT UNSIGNED NOT NULL,
  `coupon_id` INT UNSIGNED NOT NULL,
  `is_active` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `is_general_coupon_confirmed` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `active_creator_guard` BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `is_active` = 1 THEN `creator_id` ELSE NULL END) STORED,
  `active_coupon_guard` INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `is_active` = 1 THEN `coupon_id` ELSE NULL END) STORED,
  `assigned_by_admin_id` INT UNSIGNED NULL,
  `revoked_by_admin_id` INT UNSIGNED NULL,
  `assignment_reason` VARCHAR(500) NOT NULL DEFAULT '',
  `revocation_reason` VARCHAR(500) NULL,
  `assigned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revoked_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pca_active_creator` (`active_creator_guard`),
  UNIQUE KEY `uq_pca_active_coupon` (`active_coupon_guard`),
  KEY `ix_pca_creator_history` (`creator_id`, `assigned_at`),
  KEY `ix_pca_coupon_history` (`coupon_id`, `assigned_at`),
  CONSTRAINT `ck_pca_is_active` CHECK (`is_active` IN (0, 1)),
  CONSTRAINT `fk_pca_creator` FOREIGN KEY (`creator_id`) REFERENCES `partner_creators` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_pca_coupon` FOREIGN KEY (`coupon_id`) REFERENCES `coupons` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_pca_assigned_admin` FOREIGN KEY (`assigned_by_admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pca_revoked_admin` FOREIGN KEY (`revoked_by_admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Partner Referral Links (unique non-sequential code, 1 active link per partner, history preserved)
CREATE TABLE IF NOT EXISTS `partner_referral_links` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `creator_id` BIGINT UNSIGNED NOT NULL,
  `referral_code` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `is_active` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `active_creator_guard` BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `is_active` = 1 THEN `creator_id` ELSE NULL END) STORED,
  `created_by_admin_id` INT UNSIGNED NULL,
  `disabled_by_admin_id` INT UNSIGNED NULL,
  `status_reason` VARCHAR(500) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `disabled_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_prl_code` (`referral_code`),
  UNIQUE KEY `uq_prl_active_creator` (`active_creator_guard`),
  KEY `ix_prl_creator_history` (`creator_id`, `created_at`),
  CONSTRAINT `ck_prl_is_active` CHECK (`is_active` IN (0, 1)),
  CONSTRAINT `fk_prl_creator` FOREIGN KEY (`creator_id`) REFERENCES `partner_creators` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_prl_created_admin` FOREIGN KEY (`created_by_admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_prl_disabled_admin` FOREIGN KEY (`disabled_by_admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Immutable Partner Order Attributions (1:1 per order)
CREATE TABLE IF NOT EXISTS `partner_order_attributions` (
  `order_id` BIGINT UNSIGNED NOT NULL,
  `creator_id` BIGINT UNSIGNED NOT NULL,
  `attribution_source` ENUM('coupon', 'referral') NOT NULL,
  `coupon_id` INT UNSIGNED NULL,
  `coupon_code_snapshot` VARCHAR(64) NULL,
  `referral_link_id` BIGINT UNSIGNED NULL,
  `referral_code_snapshot` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  `attributed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`order_id`),
  KEY `ix_poa_creator_date` (`creator_id`, `attributed_at`),
  KEY `ix_poa_source_date` (`attribution_source`, `attributed_at`),
  CONSTRAINT `fk_poa_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_poa_creator` FOREIGN KEY (`creator_id`) REFERENCES `partner_creators` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_poa_coupon` FOREIGN KEY (`coupon_id`) REFERENCES `coupons` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_poa_referral_link` FOREIGN KEY (`referral_link_id`) REFERENCES `partner_referral_links` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Granular Step B Admin Permissions
INSERT INTO `admin_permissions` (`slug`, `name`, `module`) VALUES
  ('partners.coupons.view', 'View partner coupon and referral assignments', 'partners'),
  ('partners.coupons.manage', 'Assign, change, or revoke partner coupons', 'partners'),
  ('partners.referrals.manage', 'Generate, enable, disable, or regenerate partner referral links', 'partners'),
  ('partners.orders.view', 'View partner attributed orders', 'partners')
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `module` = VALUES(`module`);

INSERT IGNORE INTO `admin_role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `admin_roles` r
INNER JOIN `admin_permissions` p ON p.slug IN (
  'partners.coupons.view',
  'partners.coupons.manage',
  'partners.referrals.manage',
  'partners.orders.view'
)
WHERE r.slug = 'super_admin';

-- 5. Step B Partner Settings (referral_validity_days = 0 means inactive until owner configures/approves)
INSERT INTO `partner_settings` (`setting_key`, `setting_value`) VALUES
  ('storefront_canonical_url', ''),
  ('referral_validity_days', '0')
ON DUPLICATE KEY UPDATE
  `setting_key` = `partner_settings`.`setting_key`;
