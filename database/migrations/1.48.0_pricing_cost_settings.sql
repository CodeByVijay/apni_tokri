-- Migration 1.48.0: Smart Pricing Engine Phase 2 - cost settings, margins,
-- product raw material mapping, combo ingredients and variant cost config.
-- Safe to re-run: CREATE TABLE IF NOT EXISTS / INSERT IGNORE are idempotent.

-- Category-level overrides. NULL column = inherit from global defaults.
CREATE TABLE IF NOT EXISTS `category_pricing_settings` (
    `category_id`        INT UNSIGNED NOT NULL,
    `labour_rate`        DECIMAL(12,2) NULL DEFAULT NULL,
    `labour_basis`       ENUM('per_kg_purchased','per_kg_finished','per_packet') NULL DEFAULT NULL,
    `cutting_rate`       DECIMAL(12,2) NULL DEFAULT NULL,
    `cutting_basis`      ENUM('per_kg_purchased','per_kg_finished','per_packet') NULL DEFAULT NULL,
    `washing_rate`       DECIMAL(12,2) NULL DEFAULT NULL,
    `washing_basis`      ENUM('per_kg_purchased','per_kg_finished','per_packet') NULL DEFAULT NULL,
    `utilities_rate`     DECIMAL(12,2) NULL DEFAULT NULL,
    `utilities_basis`    ENUM('per_kg_purchased','per_kg_finished','per_packet') NULL DEFAULT NULL,
    `other_rate`         DECIMAL(12,2) NULL DEFAULT NULL,
    `other_basis`        ENUM('per_kg_purchased','per_kg_finished','per_packet') NULL DEFAULT NULL,
    `wastage_pct`        DECIMAL(6,2)  NULL DEFAULT NULL,
    `packaging_charge`   DECIMAL(10,2) NULL DEFAULT NULL,
    `margin_pct`         DECIMAL(6,2)  NULL DEFAULT NULL,
    `updated_by`         INT UNSIGNED NULL DEFAULT NULL,
    `updated_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`category_id`),
    KEY `idx_category_pricing_updated_by` (`updated_by`),
    CONSTRAINT `fk_catpricing_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_catpricing_admin` FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Product-level overrides. NULL column = inherit (product -> category -> global).
CREATE TABLE IF NOT EXISTS `product_pricing_settings` (
    `product_id`         BIGINT UNSIGNED NOT NULL,
    `labour_rate`        DECIMAL(12,2) NULL DEFAULT NULL,
    `labour_basis`       ENUM('per_kg_purchased','per_kg_finished','per_packet') NULL DEFAULT NULL,
    `cutting_rate`       DECIMAL(12,2) NULL DEFAULT NULL,
    `cutting_basis`      ENUM('per_kg_purchased','per_kg_finished','per_packet') NULL DEFAULT NULL,
    `washing_rate`       DECIMAL(12,2) NULL DEFAULT NULL,
    `washing_basis`      ENUM('per_kg_purchased','per_kg_finished','per_packet') NULL DEFAULT NULL,
    `utilities_rate`     DECIMAL(12,2) NULL DEFAULT NULL,
    `utilities_basis`    ENUM('per_kg_purchased','per_kg_finished','per_packet') NULL DEFAULT NULL,
    `other_rate`         DECIMAL(12,2) NULL DEFAULT NULL,
    `other_basis`        ENUM('per_kg_purchased','per_kg_finished','per_packet') NULL DEFAULT NULL,
    `wastage_pct`        DECIMAL(6,2)  NULL DEFAULT NULL,
    `packaging_charge`   DECIMAL(10,2) NULL DEFAULT NULL,
    `margin_pct`         DECIMAL(6,2)  NULL DEFAULT NULL,
    `updated_by`         INT UNSIGNED NULL DEFAULT NULL,
    `updated_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`product_id`),
    KEY `idx_product_pricing_updated_by` (`updated_by`),
    CONSTRAINT `fk_prodpricing_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_prodpricing_admin` FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-variant cost configuration. packaging_charge NULL = resolved via
-- variant -> product -> category -> pack-size default -> global.
CREATE TABLE IF NOT EXISTS `variant_cost_settings` (
    `variant_id`         BIGINT UNSIGNED NOT NULL,
    `qty`                DECIMAL(12,3) NULL DEFAULT NULL,
    `qty_unit`           VARCHAR(16)   NULL DEFAULT NULL,
    `recipe_multiplier`  DECIMAL(10,3) NULL DEFAULT NULL,
    `packaging_charge`   DECIMAL(10,2) NULL DEFAULT NULL,
    `prep_charge`        DECIMAL(10,2) NULL DEFAULT NULL,
    `other_charge`       DECIMAL(10,2) NULL DEFAULT NULL,
    `updated_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`variant_id`),
    KEY `idx_variant_cost_qty` (`qty`, `qty_unit`),
    CONSTRAINT `fk_varcost_variant` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Product ingredient / raw material mapping.
-- variant_id NULL = base recipe applied to every variant (scaled by the
-- variant's recipe_multiplier). A non-NULL variant_id overrides the base
-- row for the same material on that variant.
-- variant_scope (variant_id or 0 for base) is maintained by the app so a
-- UNIQUE key can enforce one row per (product, material, scope) while
-- allowing NULL variant_id. A generated column cannot be used here —
-- MySQL forbids CASCADE foreign keys on columns referenced by one.
CREATE TABLE IF NOT EXISTS `product_ingredients` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `product_id`       BIGINT UNSIGNED NOT NULL,
    `raw_material_id`  BIGINT UNSIGNED NOT NULL,
    `variant_id`       BIGINT UNSIGNED NULL DEFAULT NULL,
    `variant_scope`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `qty`              DECIMAL(12,3) NOT NULL,
    `qty_unit`         VARCHAR(16)   NOT NULL,
    `wastage_pct`      DECIMAL(6,2)  NULL DEFAULT NULL,
    `sort_order`       INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_product_ingredient` (`product_id`, `raw_material_id`, `variant_scope`),
    KEY `idx_ing_material` (`raw_material_id`),
    KEY `idx_ing_variant` (`variant_id`),
    CONSTRAINT `fk_ing_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ing_material` FOREIGN KEY (`raw_material_id`) REFERENCES `raw_materials` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_ing_variant` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Global packaging charge defaults by finished pack size. Matched against
-- the variant cost config qty + qty_unit (unit-converted), never against
-- variant display names.
CREATE TABLE IF NOT EXISTS `pricing_pack_defaults` (
    `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `qty`        DECIMAL(12,3) NOT NULL,
    `qty_unit`   VARCHAR(16)   NOT NULL,
    `charge`     DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pack_default_size` (`qty`, `qty_unit`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `pricing_pack_defaults` (`qty`, `qty_unit`, `charge`, `sort_order`) VALUES
    (100,  'g',       3.00,  10),
    (250,  'g',       5.00,  20),
    (500,  'g',       7.00,  30),
    (1,    'kg',     10.00,  40),
    (2,    'serving', 8.00,  50),
    (4,    'serving',12.00,  60),
    (6,    'serving',16.00,  70);

-- Global cost + margin defaults live in the settings table so they inherit
-- the existing AppSettings caching layer.
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`, `is_encrypted`) VALUES
    ('pricing.cost.labour_rate',     '0',                0),
    ('pricing.cost.labour_basis',    'per_kg_finished',  0),
    ('pricing.cost.cutting_rate',    '0',                0),
    ('pricing.cost.cutting_basis',   'per_kg_finished',  0),
    ('pricing.cost.washing_rate',    '0',                0),
    ('pricing.cost.washing_basis',   'per_kg_finished',  0),
    ('pricing.cost.utilities_rate',  '0',                0),
    ('pricing.cost.utilities_basis', 'per_kg_finished',  0),
    ('pricing.cost.other_rate',      '0',                0),
    ('pricing.cost.other_basis',     'per_kg_finished',  0),
    ('pricing.wastage_pct',          '0',                0),
    ('pricing.packaging_charge',     '0',                0),
    ('pricing.margin_pct',           '0',                0),
    ('pricing.regular_price_markup_pct', '25',          0),
    ('pricing.rounding_mode',        'end59',            0);

UPDATE `settings` SET `setting_value` = '1.48.0-pricing-cost-settings' WHERE `setting_key` = 'schema_version';
