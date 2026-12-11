-- Rollback for 1.67.0_partner_hub_step_b_coupons_referrals.sql
-- Removes Step B tables, permissions, and settings.

SET NAMES utf8mb4;

DROP TABLE IF EXISTS `partner_order_attributions`;
DROP TABLE IF EXISTS `partner_referral_links`;
DROP TABLE IF EXISTS `partner_coupon_assignments`;

DELETE rp
FROM `admin_role_permissions` rp
INNER JOIN `admin_permissions` p ON p.`id` = rp.`permission_id`
WHERE p.`slug` IN (
  'partners.coupons.view',
  'partners.coupons.manage',
  'partners.referrals.manage',
  'partners.orders.view'
);

DELETE FROM `admin_permissions`
WHERE `slug` IN (
  'partners.coupons.view',
  'partners.coupons.manage',
  'partners.referrals.manage',
  'partners.orders.view'
);

DELETE FROM `partner_settings`
WHERE `setting_key` IN ('storefront_canonical_url', 'referral_validity_days');
