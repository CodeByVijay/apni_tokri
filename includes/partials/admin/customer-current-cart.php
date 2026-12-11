<?php

declare(strict_types=1);

/** @var array<string, mixed> $cartSnapshot */
/** @var string $base */

$state = (string) ($cartSnapshot['state'] ?? 'no_cart');
$summary = is_array($cartSnapshot['summary'] ?? null) ? $cartSnapshot['summary'] : [];
$coupon = is_array($cartSnapshot['coupon'] ?? null) ? $cartSnapshot['coupon'] : [];
$offer = is_array($cartSnapshot['offer'] ?? null) ? $cartSnapshot['offer'] : [];
$lines = is_array($cartSnapshot['lines'] ?? null) ? $cartSnapshot['lines'] : [];
$deliveryCtx = is_array($cartSnapshot['delivery_context'] ?? null) ? $cartSnapshot['delivery_context'] : [];

$fmtMoney = static function (float $amount): string {
    return catalogue_format_price($amount);
};
$fmtNeg = static function (float $amount) use ($fmtMoney): string {
    if ($amount <= 0) {
        return $fmtMoney(0);
    }

    return '−' . $fmtMoney($amount);
};

$detailsExtra = [];
if ((string) ($summary['pricing_note'] ?? '') !== '') {
    $detailsExtra[] = (string) $summary['pricing_note'];
}
if (empty($summary['pricing_verified'])) {
    $detailsExtra[] = 'Promotion discounts are shown for reference; account delivery context was not fully resolved.';
}
$ctxSource = (string) ($deliveryCtx['source'] ?? 'unresolved');
if ($ctxSource !== 'unresolved') {
    $detailsExtra[] = 'Delivery pin for reference: ' . (string) ($deliveryCtx['pin'] ?? '')
        . ' (' . ($ctxSource === 'last_selected_address' ? 'last selected address' : 'default address')
        . ' — ' . (string) ($deliveryCtx['address_label'] ?? 'Address') . '). '
        . 'The customer\'s live session delivery address is not visible in admin.';
} else {
    $detailsExtra[] = 'No account delivery pin could be resolved. Offer and coupon amounts may differ from the customer\'s live session.';
}
if ((string) ($summary['latest_line_added_at'] ?? '') !== '') {
    $detailsExtra[] = 'Latest product added reflects when the cart line was first saved, not a quantity update time.';
}

$cartStatusLabel = match ($state) {
    'has_items' => 'Items in cart',
    'empty' => 'Empty cart',
    'no_cart' => 'No cart',
    'storefront_unavailable' => 'Unavailable',
    default => ucfirst(str_replace('_', ' ', $state)),
};
$cartStatusColor = match ($state) {
    'has_items' => 'var(--at-success, #15803d)',
    'empty', 'no_cart' => 'var(--at-muted, #6b7280)',
    default => 'var(--at-muted, #6b7280)',
};

$latestActivity = '';
if ((string) ($summary['latest_line_added_at'] ?? '') !== '') {
    $latestActivity = customer_format_datetime((string) $summary['latest_line_added_at']);
}

$totalSavings = (float) ($summary['total_customer_savings'] ?? 0);
$savingsPercent = 0;
$regularTotal = (float) ($summary['regular_total'] ?? 0);
if ($totalSavings > 0 && $regularTotal > 0) {
    $savingsPercent = round(($totalSavings / $regularTotal) * 100, 1);
}

$hasOffer = !empty($offer['applicable']);
$hasCoupon = !empty($coupon['has_saved_code']);
$offerDiscount = (float) ($summary['offer_discount'] ?? 0);
$couponDiscount = (float) ($summary['coupon_discount'] ?? 0);
$saleDiscount = (float) ($summary['product_sale_discount'] ?? 0);

?>
<style>
.vt-cart-header { display: flex; gap: 0.75rem; align-items: flex-start; margin-bottom: 1rem; }
.vt-cart-header__icon { width: 2.25rem; height: 2.25rem; border-radius: 0.5rem; background: var(--at-surface-2); display: flex; align-items: center; justify-content: center; flex-shrink: 0; color: var(--at-primary, #16a34a); }
.vt-cart-header__info { flex: 1; min-width: 0; }
.vt-cart-header__title { font-weight: 700; font-size: 1rem; margin: 0; line-height: 1.3; }
.vt-cart-header__meta { font-size: 0.75rem; color: var(--at-muted); margin: 0.125rem 0 0; display: flex; flex-wrap: wrap; gap: 0.375rem 0.75rem; align-items: center; }
.vt-cart-header__status { display: inline-flex; align-items: center; gap: 0.25rem; font-weight: 600; }
.vt-cart-header__dot { width: 6px; height: 6px; border-radius: 50%; display: inline-block; }

.vt-cart-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 0.5rem; margin-bottom: 1rem; }
.vt-cart-stat { padding: 0.625rem 0.5rem; border-radius: 0.5rem; background: var(--at-surface-2); text-align: center; }
.vt-cart-stat__val { font-size: 1.125rem; font-weight: 700; line-height: 1.2; }
.vt-cart-stat__label { font-size: 0.6875rem; color: var(--at-muted); margin-top: 0.125rem; }

.vt-cart-line { border: 1px solid var(--at-border); border-radius: 0.5rem; padding: 0.625rem; background: var(--at-surface-1, #fff); }
.vt-cart-line__top { display: flex; gap: 0.625rem; align-items: flex-start; }
.vt-cart-line__img { width: 56px; height: 56px; flex: 0 0 56px; border-radius: 0.375rem; overflow: hidden; background: var(--at-surface-2); display: flex; align-items: center; justify-content: center; }
.vt-cart-line__img img { display: block; width: 100%; height: 100%; object-fit: contain; object-position: center; }
.vt-cart-line__info { flex: 1; min-width: 0; }
.vt-cart-line__name { font-weight: 600; font-size: 0.8125rem; line-height: 1.3; margin: 0; word-break: break-word; }
.vt-cart-line__variant { font-size: 0.6875rem; color: var(--at-muted); margin: 0.125rem 0 0; }
.vt-cart-line__price { font-size: 0.75rem; margin: 0.25rem 0 0; display: flex; flex-wrap: wrap; gap: 0.25rem; align-items: baseline; }
.vt-cart-line__price-strike { text-decoration: line-through; color: var(--at-muted); }
.vt-cart-line__price-sale { font-weight: 600; }
.vt-cart-line__price-off { font-weight: 600; font-size: 0.625rem; color: var(--at-success, #15803d); background: rgba(21,128,61,0.08); padding: 0.0625rem 0.25rem; border-radius: 0.1875rem; }
.vt-cart-line__meta { display: grid; grid-template-columns: 1fr 1fr; gap: 0.375rem 0.5rem; margin-top: 0.5rem; padding-top: 0.5rem; border-top: 1px solid var(--at-border); font-size: 0.6875rem; }
.vt-cart-line__meta dt { color: var(--at-muted); margin: 0; }
.vt-cart-line__meta dd { font-weight: 600; margin: 0; }

.vt-price-summary { padding: 0.75rem; border-radius: 0.5rem; background: var(--at-surface-2); }
.vt-price-summary__row { display: flex; justify-content: space-between; gap: 0.5rem; padding: 0.25rem 0; font-size: 0.8125rem; }
.vt-price-summary__row dt { margin: 0; color: var(--at-muted); }
.vt-price-summary__row dd { margin: 0; font-weight: 600; text-align: right; white-space: nowrap; }
.vt-price-summary__total { border-top: 1.5px solid var(--at-border); padding-top: 0.5rem; margin-top: 0.25rem; font-size: 0.9375rem; }
.vt-price-summary__total dd { color: var(--at-primary, #16a34a); font-size: 1rem; }
.vt-price-summary__saves dd { color: var(--at-success, #15803d); }

@media (min-width: 768px) {
    .vt-cart-line__img { width: 44px; height: 44px; flex: 0 0 44px; }
    .vt-cart-stats { max-width: 420px; }
    .vt-price-summary { max-width: 400px; }
}
</style>

<div class="at-card" id="customer-cart"><div class="at-card__body">
    <div class="vt-cart-header">
        <div class="vt-cart-header__icon" aria-hidden="true"><?= at_icon('bag') ?></div>
        <div class="vt-cart-header__info">
            <h3 class="vt-cart-header__title">Current cart</h3>
            <p class="vt-cart-header__meta">
                <span class="vt-cart-header__status"><span class="vt-cart-header__dot" style="background:<?= $cartStatusColor ?>"></span> <?= Security::escape($cartStatusLabel) ?></span>
                <?php if ($latestActivity !== ''): ?>
                    <span>Last activity: <?= Security::escape($latestActivity) ?></span>
                <?php endif; ?>
            </p>
            <p class="text-xs at-muted m-0 mt-0.5">Current catalogue prices. Delivery charges not included.</p>
        </div>
    </div>

    <?php if ($state === 'storefront_unavailable'): ?>
        <p class="text-sm at-muted"><?= Security::escape((string) ($cartSnapshot['unavailable_message'] ?? 'Cart data is unavailable.')) ?></p>
    <?php elseif ($state === 'no_cart' || $state === 'empty'): ?>
        <p class="text-sm at-muted">No products in cart.</p>
        <?php if (!empty($cartSnapshot['duplicate_carts'])): ?>
            <p class="text-xs at-muted mt-2">Note: multiple cart rows exist (IDs: <?= Security::escape(implode(', ', array_map('strval', $cartSnapshot['duplicate_cart_ids'] ?? []))) ?>).</p>
        <?php endif; ?>
        <?php if (!empty($coupon['has_saved_code'])): ?>
            <p class="text-xs mt-3"><strong>Saved coupon:</strong> <?= Security::escape((string) ($coupon['code'] ?? '')) ?></p>
        <?php endif; ?>
    <?php else: ?>
        <?php if (!empty($cartSnapshot['duplicate_carts'])): ?>
            <div class="at-alert at-alert--warning text-xs mb-3" role="status">
                Multiple cart rows exist (IDs: <?= Security::escape(implode(', ', array_map('strval', $cartSnapshot['duplicate_cart_ids'] ?? []))) ?>).
                Showing cart <?= (int) ($cartSnapshot['primary_cart_id'] ?? 0) ?>.
            </div>
        <?php endif; ?>

        <div class="vt-cart-stats">
            <div class="vt-cart-stat">
                <div class="vt-cart-stat__val"><?= (int) ($summary['distinct_products'] ?? 0) ?></div>
                <div class="vt-cart-stat__label">Products</div>
            </div>
            <div class="vt-cart-stat">
                <div class="vt-cart-stat__val"><?= (int) ($summary['total_quantity'] ?? 0) ?></div>
                <div class="vt-cart-stat__label">Total qty</div>
            </div>
            <div class="vt-cart-stat">
                <div class="vt-cart-stat__val" style="font-size:0.9375rem"><?= Security::escape($fmtMoney((float) ($summary['merchandise_subtotal'] ?? 0))) ?></div>
                <div class="vt-cart-stat__label">Cart value</div>
            </div>
        </div>

        <?php if ((int) ($summary['distinct_variants'] ?? 0) !== (int) ($summary['distinct_products'] ?? 0)): ?>
            <p class="text-xs at-muted mb-3"><?= (int) ($summary['distinct_variants'] ?? 0) ?> variant<?= (int) ($summary['distinct_variants'] ?? 0) === 1 ? '' : 's' ?> across <?= (int) ($summary['distinct_products'] ?? 0) ?> product<?= (int) ($summary['distinct_products'] ?? 0) === 1 ? '' : 's' ?>.</p>
        <?php endif; ?>

        <!-- Desktop table -->
        <div class="hidden md:block at-admin-table-wrap mb-4">
            <table class="at-admin-table at-admin-table--dense">
                <thead>
                    <tr>
                        <th style="min-width:180px">Product</th>
                        <th>Pack / Variant</th>
                        <th class="is-num">Price</th>
                        <th class="is-num">Selling</th>
                        <th>Discount</th>
                        <th class="is-num">Qty</th>
                        <th class="is-num">Stock</th>
                        <th class="is-num">Total</th>
                        <th class="is-num">Savings</th>
                        <th>Added</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($lines as $line):
                    $onSale = !empty($line['on_sale']);
                    $lineSavings = (float) ($line['line_savings'] ?? 0);
                    $qty = (int) ($line['stored_quantity'] ?? $line['quantity'] ?? 0);
                    $stock = (int) ($line['available_stock'] ?? 0);
                    $stockWarn = $stock > 0 && $stock < $qty;
                    ?>
                    <tr>
                        <td>
                            <div class="at-dash-product">
                                <img src="<?= Security::escape((string) ($line['image_url'] ?? '')) ?>" alt="" class="at-dash-product__img" style="object-fit:contain" width="40" height="40" loading="lazy">
                                <span class="at-dash-product__name"><?= Security::escape((string) ($line['product_name'] ?? '')) ?></span>
                            </div>
                        </td>
                        <td class="text-sm"><?= Security::escape((string) ($line['variant_name'] ?? '')) ?></td>
                        <td class="is-num is-nowrap"><?php if ($onSale): ?><span style="text-decoration:line-through;color:var(--at-muted)"><?= Security::escape($fmtMoney((float) ($line['regular_price'] ?? 0))) ?></span><?php else: ?><?= Security::escape($fmtMoney((float) ($line['regular_price'] ?? 0))) ?><?php endif; ?></td>
                        <td class="is-num is-nowrap font-semibold"><?= Security::escape($fmtMoney((float) ($line['sale_price'] ?? 0))) ?></td>
                        <td class="is-nowrap text-xs">
                            <?php if ($onSale && (int) ($line['discount_percent'] ?? 0) > 0): ?>
                                <span style="color:var(--at-success, #15803d);font-weight:600"><?= (int) $line['discount_percent'] ?>% off</span>
                            <?php else: ?>
                                <span class="at-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="is-num"><?= $qty ?></td>
                        <td class="is-num<?= $stockWarn ? ' font-semibold' : '' ?>" <?= $stockWarn ? 'style="color:var(--at-warning, #b45309)"' : '' ?>><?= $stock ?></td>
                        <td class="is-num is-nowrap font-semibold"><?= Security::escape($fmtMoney((float) ($line['line_subtotal'] ?? 0))) ?></td>
                        <td class="is-num is-nowrap"><?= $onSale && $lineSavings > 0 ? '<span style="color:var(--at-success)">' . Security::escape($fmtMoney($lineSavings)) . '</span>' : '—' ?></td>
                        <td class="is-nowrap text-xs"><?= Security::escape(customer_format_datetime((string) ($line['line_created_at'] ?? ''))) ?></td>
                        <td class="text-xs"><?= admin_status_badge((string) ($line['availability_code'] ?? 'unknown'), (string) ($line['availability_label'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Mobile cards -->
        <ul class="md:hidden space-y-2 mb-4 list-none p-0 m-0">
            <?php foreach ($lines as $line):
                $onSale = !empty($line['on_sale']);
                $lineSavings = (float) ($line['line_savings'] ?? 0);
                $qty = (int) ($line['stored_quantity'] ?? $line['quantity'] ?? 0);
                $stock = (int) ($line['available_stock'] ?? 0);
                ?>
                <li class="vt-cart-line">
                    <div class="vt-cart-line__top">
                        <div class="vt-cart-line__img" aria-hidden="true">
                            <img src="<?= Security::escape((string) ($line['image_url'] ?? '')) ?>" alt="" width="56" height="56" loading="lazy">
                        </div>
                        <div class="vt-cart-line__info">
                            <p class="vt-cart-line__name"><?= Security::escape((string) ($line['product_name'] ?? '')) ?></p>
                            <p class="vt-cart-line__variant"><?= Security::escape((string) ($line['variant_name'] ?? '')) ?></p>
                            <div class="vt-cart-line__price">
                                <?php if ($onSale): ?>
                                    <span class="vt-cart-line__price-strike"><?= Security::escape($fmtMoney((float) ($line['regular_price'] ?? 0))) ?></span>
                                    <span class="vt-cart-line__price-sale"><?= Security::escape($fmtMoney((float) ($line['sale_price'] ?? 0))) ?></span>
                                    <?php if ((int) ($line['discount_percent'] ?? 0) > 0): ?>
                                        <span class="vt-cart-line__price-off"><?= (int) $line['discount_percent'] ?>% off</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="vt-cart-line__price-sale"><?= Security::escape($fmtMoney((float) ($line['sale_price'] ?? 0))) ?></span>
                                <?php endif; ?>
                            </div>
                            <p class="text-xs mt-1 mb-0"><?= admin_status_badge((string) ($line['availability_code'] ?? 'unknown'), (string) ($line['availability_label'] ?? '')) ?></p>
                        </div>
                    </div>
                    <dl class="vt-cart-line__meta">
                        <div><dt>Qty in cart</dt><dd><?= $qty ?></dd></div>
                        <div><dt>Stock</dt><dd<?= ($stock > 0 && $stock < $qty) ? ' style="color:var(--at-warning,#b45309)"' : '' ?>><?= $stock ?></dd></div>
                        <div><dt>Item total</dt><dd><?= Security::escape($fmtMoney((float) ($line['line_subtotal'] ?? 0))) ?></dd></div>
                        <div><dt>Savings</dt><dd><?= $onSale && $lineSavings > 0 ? '<span style="color:var(--at-success)">' . Security::escape($fmtMoney($lineSavings)) . '</span>' : '—' ?></dd></div>
                    </dl>
                    <?php if ((string) ($line['line_created_at'] ?? '') !== ''): ?>
                        <p class="text-xs at-muted mt-1.5 mb-0">Added <?= Security::escape(customer_format_datetime((string) $line['line_created_at'])) ?></p>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>

        <!-- Price summary -->
        <div class="vt-price-summary mb-4">
            <h4 class="font-semibold text-sm mb-2">Price summary</h4>
            <dl class="m-0 p-0">
                <div class="vt-price-summary__row"><dt>Original price</dt><dd><?= Security::escape($fmtMoney($regularTotal)) ?></dd></div>
                <?php if ($saleDiscount > 0): ?>
                    <div class="vt-price-summary__row"><dt>Product discount</dt><dd><?= Security::escape($fmtNeg($saleDiscount)) ?></dd></div>
                <?php endif; ?>
                <?php if ($hasOffer && $offerDiscount > 0): ?>
                    <div class="vt-price-summary__row"><dt>Extra offer discount</dt><dd><?= Security::escape($fmtNeg($offerDiscount)) ?></dd></div>
                <?php elseif ($hasCoupon && $couponDiscount > 0): ?>
                <?php endif; ?>
                <?php if ($hasCoupon && $couponDiscount > 0): ?>
                    <div class="vt-price-summary__row"><dt>Coupon discount</dt><dd><?= Security::escape($fmtNeg($couponDiscount)) ?></dd></div>
                <?php endif; ?>
                <div class="vt-price-summary__row vt-price-summary__total"><dt>Final cart value</dt><dd><?= Security::escape($fmtMoney((float) ($summary['after_discounts'] ?? 0))) ?></dd></div>
                <?php if ($totalSavings > 0): ?>
                    <div class="vt-price-summary__row vt-price-summary__saves"><dt>Total customer savings<?= $savingsPercent > 0 ? ' (' . $savingsPercent . '%)' : '' ?></dt><dd><?= Security::escape($fmtMoney($totalSavings)) ?></dd></div>
                <?php endif; ?>
            </dl>
            <p class="text-xs at-muted mt-2 mb-0">Delivery charges not included.</p>
        </div>

        <?php if (!$hasOffer && !$hasCoupon && $saleDiscount <= 0): ?>
            <p class="text-xs at-muted mb-3">No offer or coupon applied. No product discounts active.</p>
        <?php else: ?>
            <?php if ($hasOffer || $hasCoupon): ?>
            <div class="grid <?= ($hasOffer && $hasCoupon) ? 'sm:grid-cols-2' : '' ?> gap-2 mb-4 text-sm">
                <?php if ($hasOffer): ?>
                    <div class="p-3 rounded-lg border border-[var(--at-border)]">
                        <p class="text-xs at-muted mb-1">Automatic offer</p>
                        <p class="font-semibold text-sm"><?= Security::escape((string) ($offer['name'] ?? '')) ?></p>
                        <?php if ((string) ($offer['description'] ?? '') !== ''): ?>
                            <p class="text-xs at-muted mt-1"><?= Security::escape((string) $offer['description']) ?></p>
                        <?php endif; ?>
                        <p class="text-xs mt-1">Discount: <?= Security::escape($fmtMoney((float) ($offer['amount'] ?? 0))) ?></p>
                        <p class="text-xs mt-1"><?= admin_status_badge('applied', (string) ($offer['status'] ?? 'Applied')) ?></p>
                    </div>
                <?php endif; ?>
                <?php if ($hasCoupon): ?>
                    <div class="p-3 rounded-lg border border-[var(--at-border)]">
                        <p class="text-xs at-muted mb-1">Coupon</p>
                        <p class="font-mono text-sm"><?= Security::escape((string) ($coupon['code'] ?? '')) ?></p>
                        <?php if ((string) ($coupon['name'] ?? '') !== ''): ?>
                            <p class="text-xs at-muted"><?= Security::escape((string) $coupon['name']) ?></p>
                        <?php endif; ?>
                        <?php if ((string) ($coupon['discount_value_display'] ?? '') !== ''): ?>
                            <p class="text-xs mt-1">Value: <?= Security::escape((string) $coupon['discount_value_display']) ?> (<?= Security::escape((string) ($coupon['discount_type'] ?? '')) ?>)</p>
                        <?php endif; ?>
                        <p class="mt-1 text-xs"><?= admin_status_badge((string) ($coupon['status_code'] ?? 'coupon'), (string) ($coupon['status'] ?? '')) ?></p>
                        <?php if (($coupon['status_code'] ?? '') === 'applied'): ?>
                            <p class="text-xs mt-1">Calculated discount: <?= Security::escape($fmtMoney((float) ($coupon['calculated_discount'] ?? 0))) ?></p>
                        <?php elseif ((string) ($coupon['validation_message'] ?? '') !== ''): ?>
                            <p class="text-xs at-muted mt-1"><?= Security::escape((string) $coupon['validation_message']) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($detailsExtra !== [] || (int) ($summary['excluded_line_count'] ?? 0) > 0): ?>
            <details class="text-xs at-muted">
                <summary class="cursor-pointer font-semibold text-sm text-[var(--at-text)] at-focusable">Additional cart information</summary>
                <ul class="mt-2 space-y-2 list-disc pl-4">
                    <?php foreach ($detailsExtra as $detailLine): ?>
                        <li><?= Security::escape($detailLine) ?></li>
                    <?php endforeach; ?>
                    <?php if ((int) ($summary['excluded_line_count'] ?? 0) > 0): ?>
                        <li><?= (int) $summary['excluded_line_count'] ?> product<?= (int) $summary['excluded_line_count'] === 1 ? ' is' : 's are' ?> excluded from totals (unpublished or inactive).</li>
                    <?php endif; ?>
                    <li><?= (int) ($summary['checkout_eligible_quantity'] ?? 0) ?> unit<?= (int) ($summary['checkout_eligible_quantity'] ?? 0) === 1 ? '' : 's' ?> eligible for checkout (in stock, published, active). Stored qty: <?= (int) ($summary['stored_total_quantity'] ?? 0) ?>.</li>
                </ul>
            </details>
        <?php endif; ?>
    <?php endif; ?>
</div></div>