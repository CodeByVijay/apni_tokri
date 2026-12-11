-- Rollback for 1.68.0_partner_hub_step_c_commissions_payouts.sql
-- WARNING: Executing this rollback drops all Step C commission, ledger, and payout history tables!
-- Only run before live payouts/commissions are recorded.

SET NAMES utf8mb4;

DROP TABLE IF EXISTS `partner_commission_ledger`;
DROP TABLE IF EXISTS `partner_payout_requests`;
DROP TABLE IF EXISTS `partner_payout_details`;
DROP TABLE IF EXISTS `partner_commissions`;
DROP TABLE IF EXISTS `partner_commission_overrides`;

DELETE rp
FROM `admin_role_permissions` rp
INNER JOIN `admin_permissions` p ON p.`id` = rp.`permission_id`
WHERE p.`slug` IN (
  'partners.commissions.view',
  'partners.commissions.manage',
  'partners.payouts.view',
  'partners.payouts.manage'
);

DELETE FROM `admin_permissions`
WHERE `slug` IN (
  'partners.commissions.view',
  'partners.commissions.manage',
  'partners.payouts.view',
  'partners.payouts.manage'
);

DELETE FROM `partner_settings`
WHERE `setting_key` IN (
  'commission_enabled',
  'default_commission_percent',
  'commission_holding_days',
  'payout_enabled',
  'min_withdrawal_inr'
);
