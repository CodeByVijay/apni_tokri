SET NAMES utf8mb4;

ALTER TABLE `orders`
  DROP COLUMN `coupon_discount`,
  DROP COLUMN `offer_discount`,
  DROP COLUMN `offer_name`,
  DROP COLUMN `offer_id`;

UPDATE `settings` SET `setting_value` = '1.51.0-product-ingredients-optional-qty' WHERE `setting_key` = 'schema_version';