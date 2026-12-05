<?php

declare(strict_types=1);

/**
 * Subscription financial documents — uses captured payment snapshot; does not duplicate per-delivery sales invoices.
 */
final class SubscriptionInvoiceService
{
    /**
     * @return array{ok: bool, message?: string, document?: array<string, mixed>}
     */
    public static function purchaseInvoicePreview(int $subscriptionPaymentId): array
    {
        if (!Install::isSchemaReady()) {
            return ['ok' => false, 'message' => 'Database not ready.'];
        }
        $st = Database::pdo()->prepare(
            'SELECT sp.*, cs.plan_snapshot_json, cs.subscription_number, c.email, c.name AS customer_name
             FROM subscription_payments sp
             INNER JOIN customer_subscriptions cs ON cs.id = sp.customer_subscription_id
             INNER JOIN customers c ON c.id = cs.customer_id
             WHERE sp.id = ? AND sp.status = ? LIMIT 1'
        );
        $st->execute([$subscriptionPaymentId, 'captured']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['ok' => false, 'message' => 'Captured subscription payment not found.'];
        }
        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($row);
        $checkout = is_array($snapshot['checkout_pricing'] ?? null) ? $snapshot['checkout_pricing'] : [];
        $taxNote = 'Tax lines use store configuration at payment time; legal classification not verified in this preview.';

        return [
            'ok' => true,
            'document' => [
                'type' => 'subscription_purchase',
                'subscription_number' => (string) $row['subscription_number'],
                'plan_name' => (string) ($snapshot['name'] ?? ''),
                'delivery_count' => (int) ($snapshot['delivery_count'] ?? 0),
                'plan_amount_inr' => round((float) ($row['amount'] ?? 0), 2),
                'delivery_charges_inr' => round((float) ($checkout['delivery_charges_total_inr'] ?? 0), 2),
                'total_paid_inr' => round((float) ($row['amount'] ?? 0), 2),
                'captured_at' => (string) ($row['captured_at'] ?? ''),
                'gateway_payment_id' => (string) ($row['gateway_payment_id'] ?? ''),
                'customer_name' => (string) ($row['customer_name'] ?? ''),
                'customer_email' => (string) ($row['email'] ?? ''),
                'tax_note' => $taxNote,
                'immutable_snapshot' => true,
            ],
        ];
    }

    /** Additional product payment receipt metadata (full PDF integration pending tax approval). */
    public static function additionalPaymentReceipt(int $allowancePaymentId): array
    {
        if (!SubscriptionPhase3Schema::allowancePaymentsReady()) {
            return ['ok' => false, 'message' => 'Not available.'];
        }
        $st = Database::pdo()->prepare(
            "SELECT * FROM subscription_allowance_payments WHERE id = ? AND status = 'captured' LIMIT 1"
        );
        $st->execute([$allowancePaymentId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['ok' => false, 'message' => 'Payment not found.'];
        }

        return [
            'ok' => true,
            'document' => [
                'type' => 'subscription_additional_products',
                'amount_inr' => (float) $row['amount_inr'],
                'captured_at' => (string) ($row['captured_at'] ?? ''),
                'day_id' => (int) $row['subscription_delivery_day_id'],
                'tax_note' => 'Uses existing tax configuration when PDF generation is enabled.',
            ],
        ];
    }
}