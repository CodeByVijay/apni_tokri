-- Order-level snapshot of automatic offer applied at checkout (immutable after placement).
SET NAMES utf8mb4;

ALTER TABLE `orders`
  ADD COLUMN `offer_id` INT UNSIGNED NULL DEFAULT NULL AFTER `coupon_code`,
  ADD COLUMN `offer_name` VARCHAR(191) NULL DEFAULT NULL AFTER `offer_id`,
  ADD COLUMN `offer_discount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `offer_name`,
  ADD COLUMN `coupon_discount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `offer_discount`;

UPDATE `settings` SET `setting_value` = '1.52.0-order-offer-snapshot' WHERE `setting_key` = 'schema_version';