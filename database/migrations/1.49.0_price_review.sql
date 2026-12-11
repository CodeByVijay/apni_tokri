-- Migration 1.49.0: Smart Pricing Engine Phase 4 - price review workflow,
-- persistent suggestions, publishing permission and selling price history.
--
-- Creates:
--   price_suggestions    — persistent review rows; one open row per variant.
--                          FK cascade: suggestions are workflow state, so they
--                          are removed when a product/variant is removed
--                          (variants are hard-deleted by variant saves and a
--                          RESTRICT here would block legitimate product saves).
--   price_history        — append-only selling price history. Intentionally
--                          has NO foreign keys to products/variants so rows
--                          survive deletion of catalogue records.
-- Seeds:
--   pricing.publish      — permission granted to super_admin and
--                          inventory_manager (both roles, as approved).
--
-- Safe to re-run: CREATE TABLE IF NOT EXISTS / INSERT IGNORE are idempotent.

CREATE TABLE IF NOT EXISTS `price_suggestions` (
    `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `product_id`         BIGINT UNSIGNED NOT NULL,
    `variant_id`         BIGINT UNSIGNED NOT NULL,
    `product_name`       VARCHAR(191)   NOT NULL DEFAULT '',
    `variant_name`       VARCHAR(191)   NOT NULL DEFAULT '',
    `sku`                VARCHAR(64)    NULL DEFAULT NULL,
    `regular_price`      DECIMAL(10,2)  NULL DEFAULT NULL COMMENT 'variant price at calculation time',
    `sale_price`         DECIMAL(10,2)  NULL DEFAULT NULL COMMENT 'variant sale price at calculation time',
    `current_price`      DECIMAL(10,2)  NULL DEFAULT NULL COMMENT 'effective selling price at calculation time',
    `total_cost`         DECIMAL(12,4)  NULL DEFAULT NULL,
    `target_margin_pct`  DECIMAL(6,2)   NULL DEFAULT NULL,
    `suggested_price`    DECIMAL(10,2)  NULL DEFAULT NULL,
    `rounding_mode`      VARCHAR(16)    NULL DEFAULT NULL,
    `input_fingerprint`  CHAR(64)       NULL DEFAULT NULL,
    `result_json`        MEDIUMTEXT     NULL DEFAULT NULL COMMENT 'full calculator breakdown snapshot',
    `error_text`         TEXT           NULL DEFAULT NULL,
    `status`             VARCHAR(24)    NOT NULL DEFAULT 'pending',
    `custom_price`       DECIMAL(10,2)  NULL DEFAULT NULL,
    `custom_reason`      VARCHAR(255)   NULL DEFAULT NULL,
    `below_target`       TINYINT(1)     NOT NULL DEFAULT 0,
    `sale_resolution`    VARCHAR(16)    NULL DEFAULT NULL COMMENT 'case-C choice: regular | skip',
    `calculated_at`      TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reviewed_by`        INT            NULL DEFAULT NULL,
    `reviewed_at`        TIMESTAMP      NULL DEFAULT NULL,
    `applied_at`         TIMESTAMP      NULL DEFAULT NULL,
    `applied_price`      DECIMAL(10,2)  NULL DEFAULT NULL,
    `created_at`         TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`         TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_suggest_variant` (`variant_id`),
    KEY `idx_suggest_product` (`product_id`),
    KEY `idx_suggest_status` (`status`),
    CONSTRAINT `fk_suggest_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_suggest_variant` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `price_history` (
    `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `product_id`           BIGINT UNSIGNED NOT NULL,
    `variant_id`           BIGINT UNSIGNED NOT NULL,
    `suggestion_id`        BIGINT UNSIGNED NULL DEFAULT NULL,
    `product_name`         VARCHAR(191)   NOT NULL DEFAULT '',
    `variant_name`         VARCHAR(191)   NOT NULL DEFAULT '',
    `sku`                  VARCHAR(64)    NULL DEFAULT NULL,
    `prev_regular_price`   DECIMAL(10,2)  NOT NULL,
    `prev_sale_price`      DECIMAL(10,2)  NULL DEFAULT NULL,
    `prev_effective_price` DECIMAL(10,2)  NOT NULL,
    `new_regular_price`    DECIMAL(10,2)  NOT NULL,
    `new_sale_price`       DECIMAL(10,2)  NULL DEFAULT NULL,
    `new_effective_price`  DECIMAL(10,2)  NOT NULL,
    `total_cost`           DECIMAL(12,4)  NULL DEFAULT NULL,
    `target_margin_pct`    DECIMAL(6,2)   NULL DEFAULT NULL,
    `approved_margin_pct`  DECIMAL(8,4)   NULL DEFAULT NULL,
    `suggested_price`      DECIMAL(10,2)  NULL DEFAULT NULL,
    `approved_price`       DECIMAL(10,2)  NOT NULL,
    `approval_type`        VARCHAR(16)    NOT NULL COMMENT 'accepted | custom',
    `custom_reason`        VARCHAR(255)   NULL DEFAULT NULL,
    `updated_by`           INT            NULL DEFAULT NULL,
    `updated_at`           TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ph_variant` (`variant_id`),
    KEY `idx_ph_product` (`product_id`),
    KEY `idx_ph_updated` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `admin_permissions` (`slug`, `name`, `module`) VALUES
  ('pricing.publish', 'Publish selling prices', 'pricing')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

INSERT IGNORE INTO `admin_role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `admin_roles` r
INNER JOIN `admin_permissions` p ON p.slug = 'pricing.publish'
WHERE r.slug IN ('super_admin', 'inventory_manager');

UPDATE `settings` SET `setting_value` = '1.49.0-price-review' WHERE `setting_key` = 'schema_version';
