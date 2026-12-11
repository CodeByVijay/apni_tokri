-- Requires 1.64.0 admin notification channels and the existing unpaid-order expiry schema.
-- Seed only the new event templates. Preserve templates edited after rollout.
SET NAMES utf8mb4;

INSERT INTO `notification_templates`
  (`template_key`, `event_type`, `channel`, `subject`, `body_html`, `body_text`, `is_active`)
VALUES
  ('admin.order.payment_pending.email', 'admin.order.payment_pending', 'email', '{{title}} — {{reference}}',
   '<h1 style="margin:0 0 12px;font-size:22px;color:#92400e;">{{title}}</h1><p style="padding:12px 14px;background:#fef3c7;color:#78350f;border-left:4px solid #b45309;"><strong>{{warning}}</strong></p><p><strong>Order {{reference}}</strong></p><p>{{details}}</p><p>Order created: {{event_date}}</p><p><a href="{{details_url}}" style="display:inline-block;padding:10px 16px;background:#92400e;color:#fff;text-decoration:none;">View Pending Order</a></p>',
   CONCAT('{{title}}', CHAR(10), '{{warning}}', CHAR(10), CHAR(10), 'Order {{reference}}', CHAR(10), '{{details}}', CHAR(10), 'Order created: {{event_date}}', CHAR(10), 'View Pending Order: {{details_url}}'),
   1)
ON DUPLICATE KEY UPDATE `template_key` = notification_templates.`template_key`;

INSERT INTO `push_notification_templates`
  (`template_key`, `event_type`, `title_template`, `body_template`, `click_url_template`, `is_active`)
VALUES
  ('admin.order.payment_pending.push', 'admin.order.payment_pending', 'ORDER PENDING – PAYMENT AWAITED',
   CONCAT('{payment_warning}', CHAR(10), 'Order {order_number} · {order_total}', CHAR(10), 'Payment mode: {payment_mode} · Payment status: {payment_label}', CHAR(10), 'Order status: {order_status}', CHAR(10), 'Order created: {order_created_at}', CHAR(10), 'View Pending Order'),
   '/admin/orders/view.php?id={order_id}', 1)
ON DUPLICATE KEY UPDATE `template_key` = push_notification_templates.`template_key`;

UPDATE `settings` SET `setting_value` = '1.65.0-admin-payment-pending-notification' WHERE `setting_key` = 'schema_version';
