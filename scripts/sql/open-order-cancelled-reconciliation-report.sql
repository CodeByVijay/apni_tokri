-- Read-only: open payment completion exceptions where fulfilment failed because the order was already cancelled.
-- Run on production replica or admin read-only connection; do not modify data.

SELECT
    pce.id AS exception_id,
    pce.status AS exception_status,
    pce.failure_category,
    pce.captured_amount_inr,
    pce.gateway,
    pce.gateway_payment_id,
    pce.gateway_order_id,
    pce.created_at AS exception_created_at,
    o.id AS order_id,
    o.order_number,
    o.status AS order_status,
    o.payment_status AS order_payment_status,
    o.payment_expires_at,
    oce.reason_code AS cancellation_reason_code,
    oce.requested_by AS cancellation_requested_by
FROM payment_completion_exceptions pce
INNER JOIN orders o ON o.id = pce.order_id
LEFT JOIN order_cancellation_events oce ON oce.order_id = o.id
WHERE pce.failure_category = 'order_cancelled'
  AND pce.status = 'open'
ORDER BY pce.created_at DESC;