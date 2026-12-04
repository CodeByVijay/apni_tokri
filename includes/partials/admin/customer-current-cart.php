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

?>
<div class="at-card"><div class="at-card__body">
    <h3 class="font-bold mb-1">Current cart</h3>
    <p class="text-xs at-muted mb-3">Read-only snapshot. Prices use current catalogue selling rates. Delivery not included.</p>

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

        <?php
        $ctxSource = (string) ($deliveryCtx['source'] ?? 'unresolved');
        if ($ctxSource !== 'unresolved'): ?>
            <p class="text-xs at-muted mb-3">
                Account delivery pin for reference:
                <?= Security::escape((string) ($deliveryCtx['pin'] ?? '')) ?>
                (<?= $ctxSource === 'last_selected_address' ? 'last selected address' : 'default address' ?> —
                <?= Security::escape((string) ($deliveryCtx['address_label'] ?? 'Address')) ?>).
                Live session delivery selection is not visible in admin.
            </p>
        <?php else: ?>
            <p class="text-xs at-muted mb-3">
                No account delivery pin could be resolved (no valid last-selected or default address).
                Offer and coupon amounts below are catalogue-based and may be unverified vs the customer&apos;s live session.
            </p>
        <?php endif; ?>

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
                <div class="text-xs at-muted">Merchandise subtotal</div>
            </div>
        </div>
        <p class="text-xs at-muted mb-3">
            <?= (int) ($summary['distinct_variants'] ?? 0) ?> variant<?= (int) ($summary['distinct_variants'] ?? 0) === 1 ? '' : 's' ?> in cart.
            Stored quantity total: <?= (int) ($summary['stored_total_quantity'] ?? 0) ?>.
            Checkout-eligible quantity (in stock, published, active): <?= (int) ($summary['checkout_eligible_quantity'] ?? 0) ?>.
            Merchandise subtotal counts published active lines only — not a checkout guarantee.
            <?php if ((int) ($summary['excluded_line_count'] ?? 0) > 0): ?>
                <?= (int) $summary['excluded_line_count'] ?> line<?= (int) $summary['excluded_line_count'] === 1 ? ' is' : 's are' ?> excluded from merchandise totals (unpublished / inactive catalogue).
            <?php endif; ?>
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

        <ul class="md:hidden space-y-3 mb-4">
            <?php foreach ($lines as $line): ?>
                <li class="flex gap-3 p-3 rounded-lg bg-[var(--at-surface-2)] text-sm">
                    <img src="<?= Security::escape((string) ($line['image_url'] ?? '')) ?>" alt="" class="at-dash-product__img shrink-0" width="48" height="48" loading="lazy">
                    <div class="min-w-0 flex-1 space-y-1">
                        <p class="font-semibold leading-snug"><?= Security::escape((string) ($line['product_name'] ?? '')) ?></p>
                        <p class="text-xs at-muted">Pack: <?= Security::escape((string) ($line['variant_name'] ?? '')) ?></p>
                        <p class="text-xs">Regular: <?= Security::escape($fmtMoney((float) ($line['regular_price'] ?? 0))) ?>
                            · Sale: <?= Security::escape($fmtMoney((float) ($line['sale_price'] ?? 0))) ?>
                            <?php if (!empty($line['on_sale']) && (int) ($line['discount_percent'] ?? 0) > 0): ?>
                                · <span class="font-semibold"><?= (int) $line['discount_percent'] ?>% OFF</span>
                            <?php endif; ?>
                        </p>
                        <p class="text-xs">In cart: <?= (int) ($line['stored_quantity'] ?? $line['quantity'] ?? 0) ?>
                            · Stock: <?= (int) ($line['available_stock'] ?? 0) ?>
                            · Line: <?= Security::escape($fmtMoney((float) ($line['line_subtotal'] ?? 0))) ?>
                            <?php if (!empty($line['on_sale'])): ?>
                                · Savings: <?= Security::escape($fmtMoney((float) ($line['line_savings'] ?? 0))) ?>
                            <?php endif; ?>
                        </p>
                        <p class="text-xs at-muted">Added: <?= Security::escape(customer_format_datetime((string) ($line['line_created_at'] ?? ''))) ?></p>
                        <p class="text-xs"><?= admin_status_badge((string) ($line['availability_code'] ?? 'unknown'), (string) ($line['availability_label'] ?? '')) ?></p>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if ((string) ($summary['latest_line_added_at'] ?? '') !== ''): ?>
            <p class="text-xs at-muted mb-4">Latest line recorded in this cart: <?= Security::escape(customer_format_datetime((string) $summary['latest_line_added_at'])) ?> (cart line <code>created_at</code>, not a quantity update time).</p>
        <?php endif; ?>

        <div class="grid md:grid-cols-2 gap-4 mb-4 text-sm">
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

        <div class="p-3 rounded-lg bg-[var(--at-surface-2)] text-sm max-w-md">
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
    <?php endif; ?>
</div></div>