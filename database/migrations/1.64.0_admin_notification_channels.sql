-- Requires the notification queue, templates, and admin push schema (1.62.0 / 1.63.0).
-- Preserve existing enum order, rows, settings, and edited templates.
ALTER TABLE `notification_queue`
  MODIFY COLUMN `channel` ENUM('email','sms','in_app','push_admin','telegram_admin') NOT NULL;

INSERT INTO `notification_templates`
  (`template_key`, `event_type`, `channel`, `subject`, `body_html`, `body_text`, `is_active`)
SELECT CONCAT(event_type, '.email'), event_type, 'email', '{{title}} — {{reference}}',
  '<h1 style="margin:0 0 12px;font-size:22px;">{{title}}</h1><p style="margin:0 0 8px;"><strong>{{reference}}</strong></p><p style="margin:0 0 8px;">{{details}}</p><p style="margin:0 0 20px;color:#475569;">{{event_date}}</p><p style="margin:0;"><a style="display:inline-block;background:#2d7048;color:#fff;padding:10px 16px;border-radius:6px;text-decoration:none;" href="{{details_url}}">View details in admin</a></p>',
  CONCAT('{{title}}', CHAR(10), '{{reference}}', CHAR(10), '{{details}}', CHAR(10), '{{event_date}}', CHAR(10), 'View details in admin: {{details_url}}'),
  1
FROM (
  SELECT 'admin.order.confirmed' AS event_type UNION ALL
  SELECT 'admin.order.cancelled' UNION ALL
  SELECT 'admin.support.ticket_created' UNION ALL
  SELECT 'admin.support.customer_reply' UNION ALL
  SELECT 'admin.refund.approval_required' UNION ALL
  SELECT 'admin.delivery.upcoming' UNION ALL
  SELECT 'admin.order.pending_processing'
) AS admin_events
ON DUPLICATE KEY UPDATE `template_key` = notification_templates.`template_key`;

UPDATE `settings` SET `setting_value` = '1.64.0-admin-notification-channels' WHERE `setting_key` = 'schema_version';
