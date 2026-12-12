-- Migration 1.73.0: Smart Pricing — Immutable historical production cost snapshot per order item.
-- Do NOT execute on production without owner approval.
--
-- Creates:
--   order_item_cost_snapshots — stores configured production cost at order placement time.
--   Enforces at most one snapshot per order_item_id via UNIQUE KEY uq_oics_order_item.
--   Safe to re-run (CREATE TABLE IF NOT EXISTS).

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `order_item_cost_snapshots` (
    `id`                         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `order_id`                   BIGINT UNSIGNED NOT NULL,
    `order_item_id`              BIGINT UNSIGNED NOT NULL,
    `product_id`                 BIGINT UNSIGNED NULL DEFAULT NULL,
    `variant_id`                 BIGINT UNSIGNED NULL DEFAULT NULL,
    `quantity`                   INT UNSIGNED    NOT NULL,
    `cost_status`                VARCHAR(32)     NOT NULL COMMENT 'available | unavailable',
    `unavailable_reason`         VARCHAR(255)    NULL DEFAULT NULL,
    `raw_material_cost_per_pack` DECIMAL(12,4)   NULL DEFAULT NULL,
    `processing_cost_per_pack`   DECIMAL(12,4)   NULL DEFAULT NULL,
    `packaging_cost_per_pack`    DECIMAL(12,4)   NULL DEFAULT NULL,
    `prep_cost_per_pack`         DECIMAL(12,4)   NULL DEFAULT NULL,
    `other_cost_per_pack`        DECIMAL(12,4)   NULL DEFAULT NULL,
    `total_cost_per_pack`        DECIMAL(12,4)   NULL DEFAULT NULL,
    `total_cost`                 DECIMAL(12,4)   NULL DEFAULT NULL COMMENT 'total_cost_per_pack * quantity',
    `calculated_at`              DATETIME        NOT NULL,
    `created_at`                 TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_oics_order_item` (`order_item_id`),
    KEY `idx_oics_order` (`order_id`),
    KEY `idx_oics_variant` (`variant_id`),
    CONSTRAINT `fk_oics_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_oics_order_item` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
