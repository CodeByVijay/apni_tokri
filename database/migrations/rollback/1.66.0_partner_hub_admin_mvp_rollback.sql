-- Rollback for 1.66.0_partner_hub_admin_mvp.sql
-- Removes Partner Management RBAC permissions and role mappings.
-- Preserves partner_creators and partner_creator_memberships data.

SET NAMES utf8mb4;

DELETE rp
FROM `admin_role_permissions` rp
INNER JOIN `admin_permissions` p ON p.`id` = rp.`permission_id`
WHERE p.`slug` IN (
  'partners.dashboard.view',
  'partners.applications.view',
  'partners.applications.review',
  'partners.accounts.view',
  'partners.accounts.manage',
  'partners.membership.manage',
  'partners.settings.manage'
);

DELETE FROM `admin_permissions`
WHERE `slug` IN (
  'partners.dashboard.view',
  'partners.applications.view',
  'partners.applications.review',
  'partners.accounts.view',
  'partners.accounts.manage',
  'partners.membership.manage',
  'partners.settings.manage'
);
