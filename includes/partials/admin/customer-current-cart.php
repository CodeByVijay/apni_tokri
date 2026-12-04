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

?>
<style>
.at-admin-customer-cart__m-card {
    border: 1px solid var(--at-border);
    border-radius: 0.5rem;
    padding: 0.75rem;
    background: var(--at-surface-1, #fff);
}
.at-admin-customer-cart__m-head {
    display: flex;
    gap: 0.75rem;
    align-items: flex-start;
}
.at-admin-customer-cart__m-thumb {
    width: 76px;
    height: 76px;
    flex: 0 0 76px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--at-surface-2);
    border-radius: 0.375rem;
    overflow: hidden;
}
.at-admin-customer-cart__m-thumb img {
    display: block;
    width: 100%;
    height: 100%;
    max-width: 76px;
    max-height: 76px;
    object-fit: contain;
    object-position: center;
}
.at-admin-customer-cart__m-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0.65rem 0.75rem;
    margin-top: 0.75rem;
    padding-top: 0.75rem;
    border-top: 1px solid var(--at-border);
}
.at-admin-customer-cart__m-grid dt {
    font-size: 0.6875rem;
    color: var(--at-muted, #6b7280);
    margin: 0;
}
.at-admin-customer-cart__m-grid dd {
    font-size: 0.8125rem;
    font-weight: 600;
    margin: 0.125rem 0 0;
}
.at-admin-customer-cart__m-kv {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 0.75rem;
    font-size: 0.8125rem;
    padding: 0.35rem 0;
}
.at-admin-customer-cart__m-kv dt { margin: 0; color: var(--at-muted, #6b7280); }
.at-admin-customer-cart__m-kv dd { margin: 0; font-weight: 600; text-align: right; }
.at-admin-customer-cart__m-kv--total {
    font-size: 0.9375rem;
    border-top: 1px solid var(--at-border);
    padding-top: 0.5rem;
    margin-top: 0.25rem;
}
.at-admin-customer-cart__m-kv--saves dd { color: var(--at-success, #15803d); }
</style>
<div class="at-card at-admin-customer-cart"><div class="at-card__body">
    <h3 class="font-bold mb-1">Current cart</h3>
    <p class="text-xs at-muted mb-3 hidden md:block">Read-only snapshot. Prices use current catalogue selling rates. Delivery not included.</p>
    <p class="text-xs at-muted mb-3 md:hidden">Current prices. Delivery charges not included.</p>

    <?php if ($state === 'storefront_unavailable'): ?>
        <p class="text-sm at-muted"><?= Security::escape((string) ($cartSnapshot['unavailable_message'] ?? 'Cart data is unavailable.')) ?></p>
    <?php elseif ($state === 'no_cart' || $state === 'empty'): ?>
        <p class="text-sm at-muted">No products in cart.</p>
        <?php if (!empty($cartSnapshot['duplicate_carts'])): ?>
            <p class="text-xs at-muted mt-2">Data note: multiple cart records exist for this customer (IDs: <?= Security::escape(implode(', ', array_map('strval', $cartSnapshot['duplicate_cart_ids'] ?? []))) ?>).</p>
        <?php endif; ?>
        <?php if (!empty($coupon['has_saved_code'])): ?>
            <p class="text-xs mt-3"><strong>Saved coupon:</strong> <?= Security::escape((string) ($coupon['code'] ?? '')) ?></p>
        <?php endif; ?>
    <?php else: ?>
        <?php if (!empty($cartSnapshot['duplicate_carts'])): ?>
            <div class="at-alert at-alert--warning text-xs mb-3" role="status">
                Data inconsistency: <?= count($cartSnapshot['duplicate_cart_ids'] ?? []) ?> cart rows exist (IDs:
                <?= Security::escape(implode(', ', array_map('strval', $cartSnapshot['duplicate_cart_ids'] ?? []))) ?>).
                The live storefront resolves a cart with <code>LIMIT 1</code> and no guaranteed order — it is unknown which row the customer sees.
                This view shows cart ID <?= (int) ($cartSnapshot['primary_cart_id'] ?? 0) ?> from the same <code>LIMIT 1</code> query.
                <?php if (($cartSnapshot['other_cart_summaries'] ?? []) !== []): ?>
                    Other cart rows may contain additional items or coupons.
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <p class="text-xs at-muted mb-3 hidden md:block">
            <?php
            if ($ctxSource !== 'unresolved'): ?>
                Account delivery pin for reference:
                <?= Security::escape((string) ($deliveryCtx['pin'] ?? '')) ?>
                (<?= $ctxSource === 'last_selected_address' ? 'last selected address' : 'default address' ?> —
                <?= Security::escape((string) ($deliveryCtx['address_label'] ?? 'Address')) ?>).
                Live session delivery selection is not visible in admin.
            <?php else: ?>
                No account delivery pin could be resolved (no valid last-selected or default address).
                Offer and coupon amounts below are catalogue-based and may be unverified vs the customer&apos;s live session.
            <?php endif; ?>
        </p>

        <div class="grid grid-cols-3 gap-2 mb-4 text-center text-sm">
            <div class="p-2 rounded-lg bg-[var(--at-surface-2)]">
                <div class="text-lg font-bold"><?= (int) ($summary['distinct_products'] ?? 0) ?></div>
                <div class="text-xs at-muted">Products</div>
            </div>
            <div class="p-2 rounded-lg bg-[var(--at-surface-2)]">
                <div class="text-lg font-bold"><?= (int) ($summary['total_quantity'] ?? 0) ?></div>
                <div class="text-xs at-muted">Total qty</div>
            </div>
            <div class="p-2 rounded-lg bg-[var(--at-surface-2)]">
                <div class="text-sm font-bold leading-snug"><?= Security::escape($fmtMoney((float) ($summary['merchandise_subtotal'] ?? 0))) ?></div>
                <div class="text-xs at-muted"><span class="md:hidden">Items subtotal</span><span class="hidden md:inline">Merchandise subtotal</span></div>
            </div>
        </div>
        <p class="text-xs at-muted mb-3 hidden md:block">
            <?= (int) ($summary['distinct_variants'] ?? 0) ?> variant<?= (int) ($summary['distinct_variants'] ?? 0) === 1 ? '' : 's' ?> in cart.
            Stored quantity total: <?= (int) ($summary['stored_total_quantity'] ?? 0) ?>.
            Checkout-eligible quantity (in stock, published, active): <?= (int) ($summary['checkout_eligible_quantity'] ?? 0) ?>.
            Merchandise subtotal counts published active lines only — not a checkout guarantee.
            <?php if ((int) ($summary['excluded_line_count'] ?? 0) > 0): ?>
                <?= (int) $summary['excluded_line_count'] ?> line<?= (int) $summary['excluded_line_count'] === 1 ? ' is' : 's are' ?> excluded from merchandise totals (unpublished / inactive catalogue).
            <?php endif; ?>
        </p>
        <p class="text-xs at-muted mb-3 md:hidden">
            <?= (int) ($summary['distinct_variants'] ?? 0) ?> pack option<?= (int) ($summary['distinct_variants'] ?? 0) === 1 ? '' : 's' ?>.
            <?= (int) ($summary['checkout_eligible_quantity'] ?? 0) ?> unit<?= (int) ($summary['checkout_eligible_quantity'] ?? 0) === 1 ? '' : 's' ?> ready to buy now.
        </p>

        <div class="hidden md:block at-admin-table-wrap mb-4">
            <table class="at-admin-table at-admin-table--dense">
                <thead>
                    <tr>
                        <th>Photo / Product</th>
                        <th>Variant / Pack</th>
                        <th class="is-num">Regular</th>
                        <th class="is-num">Sale</th>
                        <th>Discount</th>
                        <th class="is-num">In cart</th>
                        <th class="is-num">Stock</th>
                        <th class="is-num">Line total</th>
                        <th class="is-num">Savings</th>
                        <th>Added on</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($lines as $line): ?>
                    <tr>
                        <td>
                            <div class="at-dash-product">
                                <img src="<?= Security::escape((string) ($line['image_url'] ?? '')) ?>" alt="" class="at-dash-product__img" width="40" height="40" loading="lazy">
                                <span class="at-dash-product__name"><?= Security::escape((string) ($line['product_name'] ?? '')) ?></span>
                            </div>
                        </td>
                        <td class="text-sm"><?= Security::escape((string) ($line['variant_name'] ?? '')) ?></td>
                        <td class="is-num is-nowrap"><?= Security::escape($fmtMoney((float) ($line['regular_price'] ?? 0))) ?></td>
                        <td class="is-num is-nowrap"><?= Security::escape($fmtMoney((float) ($line['sale_price'] ?? 0))) ?></td>
                        <td class="is-nowrap text-xs">
                            <?php if (!empty($line['on_sale']) && (int) ($line['discount_percent'] ?? 0) > 0): ?>
                                <?= (int) $line['discount_percent'] ?>% OFF
                            <?php else: ?>
                                <span class="at-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="is-num"><?= (int) ($line['stored_quantity'] ?? $line['quantity'] ?? 0) ?></td>
                        <td class="is-num"><?= (int) ($line['available_stock'] ?? 0) ?></td>
                        <td class="is-num is-nowrap"><?= Security::escape($fmtMoney((float) ($line['line_subtotal'] ?? 0))) ?></td>
                        <td class="is-num is-nowrap"><?= !empty($line['on_sale']) ? Security::escape($fmtMoney((float) ($line['line_savings'] ?? 0))) : '—' ?></td>
                        <td class="is-nowrap text-xs"><?= Security::escape(customer_format_datetime((string) ($line['line_created_at'] ?? ''))) ?></td>
                        <td class="text-xs"><?= admin_status_badge((string) ($line['availability_code'] ?? 'unknown'), (string) ($line['availability_label'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <ul class="md:hidden space-y-3 mb-4 list-none p-0 m-0">
            <?php foreach ($lines as $line):
                $onSale = !empty($line['on_sale']);
                $lineSavings = (float) ($line['line_savings'] ?? 0);
                ?>
                <li class="at-admin-customer-cart__m-card text-sm">
                    <div class="at-admin-customer-cart__m-head">
                        <div class="at-admin-customer-cart__m-thumb" aria-hidden="true">
                            <img src="<?= Security::escape((string) ($line['image_url'] ?? '')) ?>" alt="" width="76" height="76" loading="lazy">
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="font-semibold leading-snug break-words"><?= Security::escape((string) ($line['product_name'] ?? '')) ?></p>
                            <p class="text-xs at-muted mt-0.5">Pack: <?= Security::escape((string) ($line['variant_name'] ?? '')) ?></p>
                            <p class="text-xs mt-1.5">
                                <?php if ($onSale): ?>
                                    <span class="at-muted line-through"><?= Security::escape($fmtMoney((float) ($line['regular_price'] ?? 0))) ?></span>
                                    <span class="font-semibold ml-1"><?= Security::escape($fmtMoney((float) ($line['sale_price'] ?? 0))) ?></span>
                                    <?php if ((int) ($line['discount_percent'] ?? 0) > 0): ?>
                                        <span class="ml-1 font-semibold text-xs"><?= (int) $line['discount_percent'] ?>% OFF</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="font-semibold"><?= Security::escape($fmtMoney((float) ($line['sale_price'] ?? 0))) ?></span>
                                <?php endif; ?>
                            </p>
                            <p class="text-xs mt-1"><?= admin_status_badge((string) ($line['availability_code'] ?? 'unknown'), (string) ($line['availability_label'] ?? '')) ?></p>
                        </div>
                    </div>
                    <dl class="at-admin-customer-cart__m-grid">
                        <div>
                            <dt>Quantity in cart</dt>
                            <dd><?= (int) ($line['stored_quantity'] ?? $line['quantity'] ?? 0) ?></dd>
                        </div>
                        <div>
                            <dt>Available stock</dt>
                            <dd><?= (int) ($line['available_stock'] ?? 0) ?></dd>
                        </div>
                        <div>
                            <dt>Item total</dt>
                            <dd><?= Security::escape($fmtMoney((float) ($line['line_subtotal'] ?? 0))) ?></dd>
                        </div>
                        <div>
                            <dt>Customer savings</dt>
                            <dd><?= $onSale && $lineSavings > 0 ? Security::escape($fmtMoney($lineSavings)) : '—' ?></dd>
                        </div>
                    </dl>
                    <p class="text-xs at-muted mt-2 mb-0">Added to cart: <?= Security::escape(customer_format_datetime((string) ($line['line_created_at'] ?? ''))) ?></p>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if ((string) ($summary['latest_line_added_at'] ?? '') !== ''): ?>
            <p class="text-xs at-muted mb-4 hidden md:block">Latest line recorded in this cart: <?= Security::escape(customer_format_datetime((string) $summary['latest_line_added_at'])) ?> (cart line <code>created_at</code>, not a quantity update time).</p>
            <p class="text-xs at-muted mb-4 md:hidden">Latest product added: <?= Security::escape(customer_format_datetime((string) $summary['latest_line_added_at'])) ?></p>
        <?php endif; ?>

        <div class="hidden md:grid md:grid-cols-2 gap-4 mb-4 text-sm">
            <div class="p-3 rounded-lg border border-[var(--at-border)]">
                <h4 class="font-semibold mb-2">Automatic offer</h4>
                <?php if (!empty($offer['applicable'])): ?>
                    <p><strong><?= Security::escape((string) ($offer['name'] ?? '')) ?></strong></p>
                    <?php if ((string) ($offer['description'] ?? '') !== ''): ?>
                        <p class="text-xs at-muted mt-1"><?= Security::escape((string) $offer['description']) ?></p>
                    <?php endif; ?>
                    <p class="mt-2">Discount: <?= Security::escape($fmtMoney((float) ($offer['amount'] ?? 0))) ?></p>
                    <p class="text-xs mt-1"><?= admin_status_badge('applied', (string) ($offer['status'] ?? 'Applied')) ?></p>
                <?php else: ?>
                    <p class="at-muted"><?= Security::escape((string) ($offer['message'] ?? 'No automatic offer applied')) ?></p>
                <?php endif; ?>
            </div>
            <div class="p-3 rounded-lg border border-[var(--at-border)]">
                <h4 class="font-semibold mb-2">Coupon</h4>
                <?php if (!empty($coupon['has_saved_code'])): ?>
                    <p class="font-mono text-sm"><?= Security::escape((string) ($coupon['code'] ?? '')) ?></p>
                    <?php if ((string) ($coupon['name'] ?? '') !== ''): ?>
                        <p class="text-xs at-muted"><?= Security::escape((string) $coupon['name']) ?></p>
                    <?php endif; ?>
                    <?php if ((string) ($coupon['discount_value_display'] ?? '') !== ''): ?>
                        <p class="text-xs mt-1">Value: <?= Security::escape((string) $coupon['discount_value_display']) ?> (<?= Security::escape((string) ($coupon['discount_type'] ?? '')) ?>)</p>
                    <?php endif; ?>
                    <p class="mt-2 text-xs"><?= admin_status_badge((string) ($coupon['status_code'] ?? 'coupon'), (string) ($coupon['status'] ?? '')) ?></p>
                    <?php if (($coupon['status_code'] ?? '') === 'applied'): ?>
                        <p class="text-xs mt-1">Calculated discount: <?= Security::escape($fmtMoney((float) ($coupon['calculated_discount'] ?? 0))) ?></p>
                    <?php elseif ((string) ($coupon['validation_message'] ?? '') !== ''): ?>
                        <p class="text-xs at-muted mt-1"><?= Security::escape((string) $coupon['validation_message']) ?></p>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="at-muted"><?= Security::escape((string) ($coupon['message'] ?? 'No coupon applied')) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="md:hidden space-y-2 mb-4 text-sm">
            <?php if (!empty($offer['applicable'])): ?>
                <div class="p-3 rounded-lg border border-[var(--at-border)]">
                    <p class="text-xs at-muted mb-1">Automatic offer</p>
                    <p class="font-semibold"><?= Security::escape((string) ($offer['name'] ?? '')) ?></p>
                    <?php if ((string) ($offer['description'] ?? '') !== ''): ?>
                        <p class="text-xs at-muted mt-1"><?= Security::escape((string) $offer['description']) ?></p>
                    <?php endif; ?>
                    <p class="text-xs mt-1">Discount: <?= Security::escape($fmtMoney((float) ($offer['amount'] ?? 0))) ?></p>
                    <p class="text-xs mt-1"><?= admin_status_badge('applied', (string) ($offer['status'] ?? 'Applied')) ?></p>
                </div>
            <?php else: ?>
                <dl class="at-admin-customer-cart__m-kv">
                    <dt>Automatic offer</dt>
                    <dd class="at-muted font-normal">None applied</dd>
                </dl>
            <?php endif; ?>
            <?php if (!empty($coupon['has_saved_code'])): ?>
                <div class="p-3 rounded-lg border border-[var(--at-border)]">
                    <p class="text-xs at-muted mb-1">Coupon</p>
                    <p class="font-mono text-sm"><?= Security::escape((string) ($coupon['code'] ?? '')) ?></p>
                    <?php if ((string) ($coupon['name'] ?? '') !== ''): ?>
                        <p class="text-xs at-muted"><?= Security::escape((string) $coupon['name']) ?></p>
                    <?php endif; ?>
                    <p class="text-xs mt-1"><?= admin_status_badge((string) ($coupon['status_code'] ?? 'coupon'), (string) ($coupon['status'] ?? '')) ?></p>
                    <?php if (($coupon['status_code'] ?? '') === 'applied'): ?>
                        <p class="text-xs mt-1">Discount: <?= Security::escape($fmtMoney((float) ($coupon['calculated_discount'] ?? 0))) ?></p>
                    <?php elseif ((string) ($coupon['validation_message'] ?? '') !== ''): ?>
                        <p class="text-xs at-muted mt-1"><?= Security::escape((string) $coupon['validation_message']) ?></p>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <dl class="at-admin-customer-cart__m-kv">
                    <dt>Coupon</dt>
                    <dd class="at-muted font-normal">None applied</dd>
                </dl>
            <?php endif; ?>
        </div>

        <div class="hidden md:block p-3 rounded-lg bg-[var(--at-surface-2)] text-sm max-w-md">
            <h4 class="font-semibold mb-2">Cart price summary</h4>
            <dl class="space-y-1">
                <div class="flex justify-between gap-3"><dt class="at-muted">Regular price total</dt><dd class="is-nowrap"><?= Security::escape($fmtMoney((float) ($summary['regular_total'] ?? 0))) ?></dd></div>
                <div class="flex justify-between gap-3"><dt class="at-muted">Product sale discount</dt><dd class="is-nowrap"><?= Security::escape($fmtNeg((float) ($summary['product_sale_discount'] ?? 0))) ?></dd></div>
                <div class="flex justify-between gap-3 font-semibold"><dt>Merchandise subtotal</dt><dd class="is-nowrap"><?= Security::escape($fmtMoney((float) ($summary['merchandise_subtotal'] ?? 0))) ?></dd></div>
                <div class="flex justify-between gap-3"><dt class="at-muted">Automatic offer discount</dt><dd class="is-nowrap"><?= Security::escape($fmtMoney((float) ($summary['offer_discount'] ?? 0))) ?></dd></div>
                <div class="flex justify-between gap-3"><dt class="at-muted">Coupon discount</dt><dd class="is-nowrap"><?= Security::escape($fmtNeg((float) ($summary['coupon_discount'] ?? 0))) ?></dd></div>
                <div class="flex justify-between gap-3 font-semibold border-t border-[var(--at-border)] pt-2 mt-2"><dt>Cart total after discounts</dt><dd class="is-nowrap"><?= Security::escape($fmtMoney((float) ($summary['after_discounts'] ?? 0))) ?></dd></div>
                <div class="flex justify-between gap-3"><dt class="at-muted">Total customer savings</dt><dd class="is-nowrap"><?= Security::escape($fmtMoney((float) ($summary['total_customer_savings'] ?? 0))) ?></dd></div>
            </dl>
            <p class="text-xs at-muted mt-3"><?= Security::escape((string) ($summary['pricing_note'] ?? 'Delivery charges not included.')) ?></p>
            <?php if (empty($summary['pricing_verified'])): ?>
                <p class="text-xs at-muted mt-2">Promotion discounts are shown for reference; account delivery context was not fully resolved.</p>
            <?php endif; ?>
        </div>

        <div class="md:hidden p-3 rounded-lg bg-[var(--at-surface-2)] text-sm">
            <h4 class="font-semibold mb-2">Cart total</h4>
            <dl class="m-0 p-0">
                <div class="at-admin-customer-cart__m-kv"><dt>Regular price total</dt><dd><?= Security::escape($fmtMoney((float) ($summary['regular_total'] ?? 0))) ?></dd></div>
                <div class="at-admin-customer-cart__m-kv"><dt>Sale discount</dt><dd><?= Security::escape($fmtNeg((float) ($summary['product_sale_discount'] ?? 0))) ?></dd></div>
                <div class="at-admin-customer-cart__m-kv"><dt>Items subtotal</dt><dd><?= Security::escape($fmtMoney((float) ($summary['merchandise_subtotal'] ?? 0))) ?></dd></div>
                <div class="at-admin-customer-cart__m-kv"><dt>Offer discount</dt><dd><?= Security::escape($fmtMoney((float) ($summary['offer_discount'] ?? 0))) ?></dd></div>
                <div class="at-admin-customer-cart__m-kv"><dt>Coupon discount</dt><dd><?= Security::escape($fmtNeg((float) ($summary['coupon_discount'] ?? 0))) ?></dd></div>
                <div class="at-admin-customer-cart__m-kv at-admin-customer-cart__m-kv--total"><dt>Cart total</dt><dd><?= Security::escape($fmtMoney((float) ($summary['after_discounts'] ?? 0))) ?></dd></div>
                <div class="at-admin-customer-cart__m-kv at-admin-customer-cart__m-kv--saves"><dt>Customer saves</dt><dd><?= Security::escape($fmtMoney((float) ($summary['total_customer_savings'] ?? 0))) ?></dd></div>
            </dl>
            <p class="text-xs at-muted mt-2 mb-0">Current prices. Delivery charges not included.</p>
        </div>

        <?php if ($detailsExtra !== []): ?>
            <details class="mt-4 text-xs at-muted">
                <summary class="cursor-pointer font-semibold text-sm text-[var(--at-text)] at-focusable">More about this cart</summary>
                <ul class="mt-2 space-y-2 list-disc pl-4">
                    <?php foreach ($detailsExtra as $detailLine): ?>
                        <li><?= Security::escape($detailLine) ?></li>
                    <?php endforeach; ?>
                    <?php if ((int) ($summary['excluded_line_count'] ?? 0) > 0): ?>
                        <li><?= (int) $summary['excluded_line_count'] ?> product<?= (int) $summary['excluded_line_count'] === 1 ? ' is' : 's are' ?> hidden from the items subtotal (unpublished or inactive).</li>
                    <?php endif; ?>
                </ul>
            </details>
        <?php endif; ?>
    <?php endif; ?>
</div></div>