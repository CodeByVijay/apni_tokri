<?php

declare(strict_types=1);

final class NotificationTemplateVariables
{
    /** @return list<string> */
    public static function allowedForEventType(string $eventType): array
    {
        if ($eventType === PushAdminNotificationService::EVENT_PAYMENT_PENDING) {
            return ['title', 'reference', 'details', 'event_date', 'warning', 'details_url'];
        }
        if (str_starts_with($eventType, 'admin.')) {
            return ['title', 'reference', 'details', 'event_date', 'details_url'];
        }
        $common = ['customer_name', 'site_name'];
        $order = ['order_number', 'amount', 'gateway_name', 'payment_reference', 'payment_retry_url', 'order_url', 'orders_url', 'paid_at', 'event_date'];
        $status = ['status_label', 'status_from'];
        $refund = ['request_number', 'amount', 'amount_line', 'status_label', 'order_number'];
        $support = ['ticket_number'];

        switch ($eventType) {
            case 'order.placed':
                return array_values(array_unique(array_merge($common, $order)));
            case 'order.status':
                return array_values(array_unique(array_merge($common, $order, $status)));
            case 'payment.success':
            case 'payment.failed':
                return array_values(array_unique(array_merge($common, $order, [
                    'subtotal',
                    'discount_total',
                    'delivery_fee',
                    'total_paid',
                    'delivery_address',
                    'delivery_slot_line',
                    'order_items_html',
                    'order_items_text',
                    'order_summary_html',
                    'track_order_url',
                ])));
            case 'refund.initiated':
                return array_values(array_unique(array_merge($common, $refund)));
            case 'refund.completed':
                return array_values(array_unique(array_merge($common, $refund, [
                    'gateway_name',
                    'refund_reference',
                    'completion_date',
                    'order_url',
                    'event_date',
                ])));
            case 'refund.status_updated':
                return array_values(array_unique(array_merge($common, $refund)));
            case 'support.ticket_created':
            case 'support.ticket_replied':
                return array_values(array_unique(array_merge($common, $support)));
            default:
                return $common;
        }
    }

    /** @return array<string, string> */
    public static function samplePreviewPayload(string $eventType): array
    {
        if ($eventType === PushAdminNotificationService::EVENT_PAYMENT_PENDING) {
            return [
                'title' => PushAdminNotificationService::PAYMENT_PENDING_TITLE,
                'reference' => 'AT-SAMPLE-001',
                'details' => 'Amount ₹499.00 · Payment mode Cashfree · Payment status Pending · Order status Pending payment',
                'event_date' => date('j M Y, g:i A'),
                'warning' => PushAdminNotificationService::PAYMENT_PENDING_WARNING,
                'details_url' => SeoUrl::absolute('/admin/orders/view.php?id=101'),
            ];
        }
        if (str_starts_with($eventType, 'admin.')) {
            [$reference, $details, $path] = match ($eventType) {
                'admin.support.ticket_created', 'admin.support.customer_reply' => [
                    'TK-SAMPLE-001', 'Order support · Status open', '/admin/support/index.php',
                ],
                'admin.refund.approval_required' => [
                    'RF-SAMPLE-001', 'Order AT-SAMPLE-001 · Refund ₹250.00 · Awaiting approval', '/admin/refunds/index.php',
                ],
                'admin.delivery.upcoming' => [
                    'Delivery #101', 'Scheduled for ' . date('d M Y', strtotime('+1 day')), '/admin/subscriptions/deliveries.php',
                ],
                default => [
                    'AT-SAMPLE-001', 'Order total ₹499.00 · 3 line items · Cashfree (Paid)', '/admin/orders/index.php',
                ],
            };

            return [
                'title' => AdminNotificationChannels::eventLabel($eventType),
                'reference' => $reference,
                'details' => $details,
                'event_date' => date('d M Y, h:i A T'),
                'details_url' => SeoUrl::absolute($path),
            ];
        }
        $sampleOrder = 'AT-SAMPLE-001';
        $payload = [
            'customer_name' => 'Sample Customer',
            'site_name' => trim((string) (AppSettings::get('app.name', 'Veggie Tokri') ?? 'Veggie Tokri')) ?: 'Veggie Tokri',
            'order_number' => $sampleOrder,
            'amount' => '499.00',
            'gateway_name' => 'Cashfree',
            'payment_reference' => 'cf_sample_pay_12345',
            'payment_retry_url' => OrderEmailContext::customerPaymentRetryUrl($sampleOrder),
            'order_url' => OrderEmailContext::customerOrderDetailUrl($sampleOrder),
            'orders_url' => OrderEmailContext::customerOrdersListUrl(),
            'paid_at' => date('Y-m-d H:i:s'),
            'event_date' => date('d M Y, h:i A'),
            'status_label' => 'Out for delivery',
            'status_from' => 'Preparing',
            'request_number' => 'RF-SAMPLE-001',
            'amount_line' => ' of ₹250.00',
            'ticket_number' => 'TK-SAMPLE-001',
        ];

        $allowed = self::allowedForEventType($eventType);
        $out = [];
        foreach ($allowed as $key) {
            $out[$key] = $payload[$key] ?? '';
        }

        return $out;
    }

    public static function eventTypeLabel(string $eventType): string
    {
        return ucwords(str_replace(['.', '_'], [' · ', ' '], $eventType));
    }

    /**
     * @return list<string> Unknown variable names used in template text.
     */
    public static function findUnknownVariables(string $text, string $eventType): array
    {
        $allowed = self::allowedForEventType($eventType);
        $allowedMap = array_fill_keys($allowed, true);
        $unknown = [];
        if (preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $text, $m)) {
            foreach ($m[1] as $var) {
                if (!isset($allowedMap[$var])) {
                    $unknown[$var] = true;
                }
            }
        }

        return array_keys($unknown);
    }
}
