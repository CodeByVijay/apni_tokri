-- Rollback for 1.69.0_partner_hub_email_templates.sql
SET NAMES utf8mb4;

DELETE FROM `notification_templates`
WHERE `template_key` IN (
  'partner.registration.confirmed.email',
  'partner.account.approved.email',
  'partner.coupon.ready.email'
);
