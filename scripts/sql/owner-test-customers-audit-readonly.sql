-- Owner test customers — read-only audit (customers.id 1 and 7 only)
-- Run in phpMyAdmin on production; SELECT only.

SET SESSION TRANSACTION READ ONLY;
START TRANSACTION;

SELECT 'customers' AS section;
SELECT id, mobile, name, email, is_active, created_at, last_selected_address_id
FROM customers
WHERE id IN (1, 7)
ORDER BY id;

SELECT 'verify_mobile' AS section;
SELECT id, mobile,
       REPLACE(REPLACE(REPLACE(REPLACE(mobile,'+91',''),' ',''),'-',''),'\t','') AS digits
FROM customers WHERE id IN (1, 7);

SELECT 'orders_by_customer' AS section;
SELECT customer_id, COUNT(*) AS orders FROM orders WHERE customer_id IN (1, 7) GROUP BY customer_id;

SELECT 'order_class_retain' AS section;
SELECT o.id, o.order_number, o.customer_id, o.payment_status,
       EXISTS(SELECT 1 FROM invoices i WHERE i.order_id = o.id) AS has_invoice,
       EXISTS(SELECT 1 FROM refund_requests rr WHERE rr.order_id = o.id) AS has_refund_request,
       EXISTS(SELECT 1 FROM payments p WHERE p.order_id = o.id AND p.gateway IN ('razorpay','cashfree')) AS has_live_pg
FROM orders o
WHERE o.customer_id IN (1, 7)
ORDER BY o.customer_id, o.id;

SELECT 'orders_deletable_simulated' AS section;
SELECT o.id, o.order_number, o.customer_id
FROM orders o
WHERE o.customer_id IN (1, 7)
  AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.order_id = o.id)
  AND NOT EXISTS (SELECT 1 FROM refund_requests rr WHERE rr.order_id = o.id)
  AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.order_id = o.id AND p.gateway IN ('razorpay','cashfree'))
ORDER BY o.customer_id, o.id;

SELECT 'invoices_retain' AS section;
SELECT id, invoice_number, order_id, customer_id, grand_total, document_status
FROM invoices WHERE customer_id IN (1, 7) ORDER BY id;

SELECT 'non_order_deletion_counts' AS section;
SELECT 'customer_addresses' AS tbl, COUNT(*) AS c FROM customer_addresses WHERE customer_id IN (1, 7)
UNION ALL SELECT 'carts', COUNT(*) FROM carts WHERE customer_id IN (1, 7)
UNION ALL SELECT 'cart_items', COUNT(*) FROM cart_items WHERE cart_id IN (SELECT id FROM carts WHERE customer_id IN (1, 7))
UNION ALL SELECT 'customer_cart_events', COUNT(*) FROM customer_cart_events WHERE customer_id IN (1, 7)
UNION ALL SELECT 'cart_recovery_reminders', COUNT(*) FROM cart_recovery_reminders WHERE customer_id IN (1, 7)
UNION ALL SELECT 'cart_recovery_attributions', COUNT(*) FROM cart_recovery_attributions WHERE customer_id IN (1, 7)
UNION ALL SELECT 'customer_otp_attempts', COUNT(*) FROM customer_otp_attempts WHERE mobile IN (SELECT mobile FROM customers WHERE id IN (1, 7))
UNION ALL SELECT 'customer_remember_tokens', COUNT(*) FROM customer_remember_tokens WHERE customer_id IN (1, 7)
UNION ALL SELECT 'customer_notifications', COUNT(*) FROM customer_notifications WHERE customer_id IN (1, 7)
UNION ALL SELECT 'support_tickets', COUNT(*) FROM support_tickets WHERE customer_id IN (1, 7)
UNION ALL SELECT 'notification_queue_pending', COUNT(*) FROM notification_queue
  WHERE status IN ('pending','processing') AND recipient_ref IN ('customer:1','customer:7')
UNION ALL SELECT 'customer_registration_consents', COUNT(*) FROM customer_registration_consents WHERE customer_id IN (1, 7)
UNION ALL SELECT 'customer_marketing_preferences', COUNT(*) FROM customer_marketing_preferences WHERE customer_id IN (1, 7);

ROLLBACK;