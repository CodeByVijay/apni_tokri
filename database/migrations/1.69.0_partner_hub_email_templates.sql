-- Partner Hub Phase 4: Premium Partner Email Templates
-- Seeds registration confirmation, approval welcome, and coupon ready templates.
-- Do NOT execute without owner approval.

SET NAMES utf8mb4;

INSERT INTO `notification_templates`
  (`template_key`, `event_type`, `channel`, `subject`, `body_html`, `body_text`, `is_active`)
VALUES
  ('partner.registration.confirmed.email', 'partner.registration.confirmed', 'email',
   'Application Received — Partner Hub ({{application_ref}})',
   '<p>Hello {{partner_name}}, your Partner Hub application ({{application_ref}}) has been received and is pending review.</p>',
   'Hello {{partner_name}}, your Partner Hub application ({{application_ref}}) has been received and is pending review.',
   1),
  ('partner.account.approved.email', 'partner.account.approved', 'email',
   'Welcome to Partner Hub — Your Account Is Approved!',
   '<p>Congratulations {{partner_name}}! Your Partner Hub account (#{{partner_id}}) is now approved on the Basic Plan.</p>',
   'Congratulations {{partner_name}}! Your Partner Hub account (#{{partner_id}}) is now approved on the Basic Plan.',
   1),
  ('partner.coupon.ready.email', 'partner.coupon.ready', 'email',
   'Your Personal Partner Coupon Is Ready ({{coupon_code}})',
   '<p>Hello {{partner_name}}, your personal partner coupon {{coupon_code}} is now active.</p>',
   'Hello {{partner_name}}, your personal partner coupon {{coupon_code}} is now active.',
   1)
ON DUPLICATE KEY UPDATE
  `template_key` = `notification_templates`.`template_key`;
