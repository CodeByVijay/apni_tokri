-- Partner Hub Phase 4 — Step A: Admin Foundation (RBAC permissions & Basic Plan seed)
-- Requires:
--   1. Main app RBAC tables (admin_roles, admin_permissions, admin_role_permissions)
--   2. Partner Hub Phase 3 tables (partner_membership_plans)
-- Idempotent: Safe to re-run without duplicating permissions or plan rows.
-- Do NOT execute without project owner approval.

SET NAMES utf8mb4;

-- 1. Granular Partner Management permissions
INSERT INTO `admin_permissions` (`slug`, `name`, `module`) VALUES
  ('partners.dashboard.view', 'View Partner Hub dashboard', 'partners'),
  ('partners.applications.view', 'View partner applications', 'partners'),
  ('partners.applications.review', 'Approve or reject partner applications', 'partners'),
  ('partners.accounts.view', 'View partner accounts and profiles', 'partners'),
  ('partners.accounts.manage', 'Suspend, reactivate, disable, or re-review partner accounts', 'partners'),
  ('partners.membership.manage', 'Assign free Basic membership to approved partners', 'partners'),
  ('partners.settings.manage', 'Manage supported Partner Hub operational settings', 'partners')
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `module` = VALUES(`module`);

-- 2. Grant all Partner Management permissions to Super Admin role
INSERT IGNORE INTO `admin_role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `admin_roles` r
INNER JOIN `admin_permissions` p ON p.slug IN (
  'partners.dashboard.view',
  'partners.applications.view',
  'partners.applications.review',
  'partners.accounts.view',
  'partners.accounts.manage',
  'partners.membership.manage',
  'partners.settings.manage'
)
WHERE r.slug = 'super_admin';

-- 3. Idempotent seed for the free Basic Plan in Partner Hub membership foundation
INSERT INTO `partner_membership_plans` (`plan_key`, `name`, `plan_type`, `is_enabled`)
VALUES ('basic', 'Basic Plan', 'free', 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `plan_type` = VALUES(`plan_type`),
  `is_enabled` = VALUES(`is_enabled`);
