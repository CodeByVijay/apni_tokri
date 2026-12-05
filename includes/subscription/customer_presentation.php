<?php

declare(strict_types=1);

/**
 * Customer-facing labels for subscription deliveries. Maps existing backend states only.
 */
final class SubscriptionCustomerPresentation
{
    public static function formatDeliveryDate(string $ymd): string
    {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $ymd, new DateTimeZone(SubscriptionScheduleGenerator::TZ));
        if (!$dt) {
            return $ymd;
        }

        return $dt->format('l, j F');
    }

    public static function formatCutoff(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw, new DateTimeZone(SubscriptionScheduleGenerator::TZ));
        if (!$dt) {
            return $raw;
        }

        return $dt->format('D, j M, g:i A');
    }

    public static function subscriptionStatusLabel(string $status): string
    {
        return match ($status) {
            'active' => 'Active',
            'paused' => 'Paused',
            'completed' => 'Completed',
            'pending_payment' => 'Payment pending',
            'payment_failed' => 'Payment failed',
            'cancelled' => 'Cancelled',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    /**
     * @param array<string, mixed> $day
     * @return array{key: string, label: string, tone: string}
     */
    public static function deliveryState(array $day, bool $locked, string $basketRowStatus, bool $hasLiveItems): array
    {
        $status = (string) ($day['status'] ?? '');
        $fulfil = (string) ($day['fulfilment_status'] ?? 'none');
        $dayBasket = (string) ($day['basket_status'] ?? 'none');

        if ($status === 'delivered' || $fulfil === 'delivered') {
            return ['key' => 'delivered', 'label' => 'Delivered', 'tone' => 'ok'];
        }
        if ($status === 'cancelled' || $fulfil === 'cancelled') {
            return ['key' => 'cancelled', 'label' => 'Cancelled', 'tone' => 'bad'];
        }
        if ($status === 'skipped') {
            return ['key' => 'skipped', 'label' => 'Skipped', 'tone' => 'warn'];
        }
        if ($basketRowStatus === 'confirmed' || $dayBasket === 'confirmed') {
            return ['key' => 'confirmed', 'label' => 'Confirmed', 'tone' => 'ok'];
        }
        if ($locked && $status === 'scheduled') {
            return ['key' => 'closed', 'label' => 'Selection closed', 'tone' => 'warn'];
        }
        if ($basketRowStatus === 'draft' || $dayBasket === 'custom') {
            return ['key' => 'draft', 'label' => 'Draft saved', 'tone' => 'info'];
        }
        if (($basketRowStatus === 'suggested' || $dayBasket === 'suggested') && $hasLiveItems) {
            return ['key' => 'pending', 'label' => 'Selection pending', 'tone' => 'info'];
        }

        return ['key' => 'upcoming', 'label' => 'Upcoming', 'tone' => 'neutral'];
    }

    public static function menuSkipReason(string $reason): string
    {
        return match ($reason) {
            'Out of stock', 'Insufficient stock for the suggested quantity' => 'Out of stock',
            'Would exceed your daily allowance' => 'Does not fit your daily allowance',
            'On your avoid list' => 'On your avoid list',
            'Invalid menu price' => 'Price unavailable',
            default => 'Unavailable',
        };
    }

    public static function isLiveBasketStatus(string $status): bool
    {
        return in_array($status, ['suggested', 'draft', 'confirmed'], true);
    }

    /**
     * In-stock published variants for the customer picker. Prices follow the same
     * menu-price-then-variant rule the basket service uses when saving.
     *
     * @return list<array{id: int, product_name: string, variant_name: string, price: float, stock: int, image: string}>
     */
    public static function pickerCatalogue(): array
    {
        if (!Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->query(
            'SELECT v.id, v.name AS variant_name, v.price, v.sale_price, v.stock_qty, p.name AS product_name,
                    (SELECT m.unit_price_inr FROM subscription_menu_template_items m
                     WHERE m.variant_id = v.id ORDER BY m.id DESC LIMIT 1) AS menu_price,
                    (SELECT pi.file_path FROM product_images pi
                     WHERE pi.product_id = p.id
                     ORDER BY pi.is_primary DESC, pi.sort_order ASC, pi.id ASC LIMIT 1) AS image_path
             FROM product_variants v
             INNER JOIN products p ON p.id = v.product_id
             WHERE v.is_active = 1 AND p.status = \'published\' AND v.stock_qty > 0
             ORDER BY p.name ASC, v.sort_order ASC, v.name ASC'
        );
        $rows = $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        $out = [];
        foreach ($rows as $row) {
            $menu = $row['menu_price'];
            $unit = $menu !== null && $menu !== ''
                ? round((float) $menu, 2)
                : round((float) ($row['sale_price'] ?? $row['price']), 2);
            if ($unit <= 0) {
                continue;
            }
            $image = '';
            $path = (string) ($row['image_path'] ?? '');
            if ($path !== '') {
                $image = product_image_asset_url(['file_path' => $path]);
            }
            $out[] = [
                'id' => (int) $row['id'],
                'product_name' => (string) $row['product_name'],
                'variant_name' => (string) $row['variant_name'],
                'price' => $unit,
                'stock' => (int) $row['stock_qty'],
                'image' => $image,
            ];
        }

        return $out;
    }

    /**
     * @param list<int> $variantIds
     * @return array<int, string>
     */
    public static function imagesForVariants(array $variantIds): array
    {
        $variantIds = array_values(array_unique(array_filter(array_map('intval', $variantIds))));
        if ($variantIds === [] || !Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $placeholders = implode(',', array_fill(0, count($variantIds), '?'));
        $stmt = Database::pdo()->prepare(
            "SELECT v.id AS variant_id, pi.file_path
             FROM product_variants v
             INNER JOIN product_images pi ON pi.product_id = v.product_id
             WHERE v.id IN ({$placeholders})
             ORDER BY pi.is_primary DESC, pi.sort_order ASC, pi.id ASC"
        );
        $stmt->execute($variantIds);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int) $row['variant_id'];
            if (isset($map[$id])) {
                continue;
            }
            $path = (string) ($row['file_path'] ?? '');
            if ($path !== '') {
                $map[$id] = product_image_asset_url(['file_path' => $path]);
            }
        }

        return $map;
    }
}
