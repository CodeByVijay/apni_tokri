<?php

declare(strict_types=1);

/** @var array<string, mixed> $cartActivity */
/** @var int $customerId */
/** @var string $base */

$actState = (string) ($cartActivity['state'] ?? 'no_table');
$actEvents = is_array($cartActivity['events'] ?? null) ? $cartActivity['events'] : [];
$actLatest = (string) ($cartActivity['latest_at'] ?? '');
$actHasMore = !empty($cartActivity['has_more']);
$actNextBefore = (int) ($cartActivity['next_before_id'] ?? 0);
$actNextBeforeAt = (string) ($cartActivity['next_before_created_at'] ?? '');
$actOpen = isset($_GET['activity_before_id']) && (int) $_GET['activity_before_id'] > 0;
$canOrderLinks = AdminDemoPerms::can('orders');

$fmtMoney = static function (?float $amount): string {
    if ($amount === null) {
        return '—';
    }

    return catalogue_format_price($amount);
};

$eventIcon = static function (string $type): string {
    return match ($type) {
        'product_added' => 'plus',
        'quantity_increased' => 'plus',
        'quantity_decreased' => 'minus',
        'product_removed' => 'trash',
        'cart_cleared' => 'trash',
        'coupon_applied' => 'tag',
        'coupon_removed' => 'tag',
        'coupon_cleared_invalid' => 'tag',
        'guest_cart_merged' => 'repeat',
        'order_placed' => 'receipt',
        'purchased_lines_removed' => 'check',
        default => 'edit',
    };
};

$eventColor = static function (string $type): string {
    return match ($type) {
        'product_added', 'quantity_increased' => 'var(--at-success, #15803d)',
        'quantity_decreased' => 'var(--at-warning, #b45309)',
        'product_removed', 'cart_cleared' => 'var(--at-danger, #dc2626)',
        'coupon_applied' => 'var(--at-info, #2563eb)',
        'coupon_removed', 'coupon_cleared_invalid' => 'var(--at-muted, #6b7280)',
        'order_placed' => 'var(--at-primary, #16a34a)',
        'purchased_lines_removed' => 'var(--at-info, #2563eb)',
        'guest_cart_merged' => 'var(--at-info, #2563eb)',
        default => 'var(--at-muted, #6b7280)',
    };
};

$eventBg = static function (string $type): string {
    return match ($type) {
        'product_added', 'quantity_increased' => 'rgba(21,128,61,0.08)',
        'quantity_decreased' => 'rgba(180,83,9,0.08)',
        'product_removed', 'cart_cleared' => 'rgba(220,38,38,0.08)',
        'coupon_applied', 'order_placed', 'purchased_lines_removed', 'guest_cart_merged' => 'rgba(37,99,235,0.08)',
        default => 'rgba(107,114,128,0.08)',
    };
};

$eventLabel = static function (string $type): string {
    return match ($type) {
        'product_added' => 'Product added',
        'quantity_increased' => 'Quantity increased',
        'quantity_decreased' => 'Quantity decreased',
        'product_removed' => 'Product removed',
        'cart_cleared' => 'Cart cleared',
        'coupon_applied' => 'Coupon applied',
        'coupon_removed' => 'Coupon removed',
        'coupon_cleared_invalid' => 'Coupon removed (system)',
        'guest_cart_merged' => 'Guest cart merged',
        'order_placed' => 'Order placed',
        'purchased_lines_removed' => 'Purchased items removed',
        default => 'Cart updated',
    };
};

$isSystemEvent = static function (string $type): bool {
    return in_array($type, ['coupon_cleared_invalid', 'purchased_lines_removed', 'guest_cart_merged'], true);
};

$formatDate = static function (string $dt): string {
    $ts = strtotime($dt);
    if ($ts === false) {
        return '';
    }
    $today = strtotime('today');
    $yesterday = strtotime('yesterday');
    if ($ts >= $today) {
        return 'Today';
    }
    if ($ts >= $yesterday) {
        return 'Yesterday';
    }

    return date('j M Y', $ts);
};

$actCounts = [];
foreach ($actEvents as $ev) {
    $t = (string) ($ev['event_type'] ?? '');
    $actCounts[$t] = ($actCounts[$t] ?? 0) + 1;
}

$filterCat = static function (string $type): string {
    return match ($type) {
        'product_added' => 'added',
        'quantity_increased' => 'increased',
        'quantity_decreased' => 'decreased',
        'product_removed', 'cart_cleared' => 'removed',
        'coupon_applied', 'coupon_removed', 'coupon_cleared_invalid' => 'coupons',
        'order_placed' => 'orders',
        default => 'other',
    };
};
$catCounts = ['added' => 0, 'increased' => 0, 'decreased' => 0, 'removed' => 0, 'coupons' => 0, 'orders' => 0, 'other' => 0];
foreach ($actEvents as $ev) {
    $cat = $filterCat((string) ($ev['event_type'] ?? ''));
    $catCounts[$cat]++;
}
$catLabels = [
    'all' => 'All',
    'added' => 'Added',
    'increased' => 'Increased',
    'decreased' => 'Decreased',
    'removed' => 'Removed',
    'coupons' => 'Coupons',
    'orders' => 'Orders',
    'other' => 'Other',
];

?>
<style>
.vt-timeline { list-style: none; margin: 0; padding: 0; }
.vt-timeline__item { display: flex; gap: 0.625rem; padding: 0.5rem 0; border-bottom: 1px solid var(--at-border); }
.vt-timeline__item:last-child { border-bottom: 0; }
.vt-timeline__icon { width: 1.75rem; height: 1.75rem; border-radius: 50%; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.vt-timeline__icon svg { width: 14px; height: 14px; }
.vt-timeline__body { flex: 1; min-width: 0; }
.vt-timeline__title { font-weight: 600; font-size: 0.8125rem; margin: 0; display: flex; flex-wrap: wrap; gap: 0.25rem 0.5rem; align-items: baseline; }
.vt-timeline__sys { font-size: 0.625rem; font-weight: 400; color: var(--at-muted); background: var(--at-surface-2); padding: 0 0.25rem; border-radius: 0.1875rem; }
.vt-timeline__product { display: flex; gap: 0.5rem; align-items: center; margin-top: 0.25rem; }
.vt-timeline__thumb { width: 32px; height: 32px; border-radius: 0.25rem; overflow: hidden; background: var(--at-surface-2); flex-shrink: 0; }
.vt-timeline__thumb img { width: 100%; height: 100%; object-fit: contain; }
.vt-timeline__pname { font-size: 0.75rem; line-height: 1.3; }
.vt-timeline__detail { font-size: 0.6875rem; color: var(--at-muted); margin: 0.1875rem 0 0; }
.vt-timeline__time { font-size: 0.6875rem; color: var(--at-muted); margin: 0.25rem 0 0; }
.vt-timeline__dategroup { font-size: 0.6875rem; font-weight: 600; color: var(--at-muted); text-transform: uppercase; letter-spacing: 0.03em; padding: 0.5rem 0 0.25rem; border-bottom: 1px solid var(--at-border); margin-top: 0.25rem; }
.vt-timeline__dategroup:first-child { margin-top: 0; }

.vt-act-filters { display: flex; flex-wrap: wrap; gap: 0.25rem; margin-bottom: 0.75rem; }
.vt-act-filter { font-size: 0.6875rem; padding: 0.1875rem 0.5rem; border-radius: 999px; border: 1px solid var(--at-border); background: var(--at-surface-1, #fff); cursor: pointer; white-space: nowrap; }
.vt-act-filter.is-active { background: var(--at-primary, #16a34a); color: #fff; border-color: var(--at-primary, #16a34a); }
.vt-act-filter__count { opacity: 0.7; margin-left: 0.125rem; }
</style>

<div class="at-card" id="shopping-activity"><div class="at-card__body">
    <div class="flex gap-3 items-start mb-3">
        <div class="w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0" style="background:var(--at-surface-2);color:var(--at-primary,#16a34a)"><?= at_icon('repeat') ?></div>
        <div class="flex-1 min-w-0">
            <h3 class="font-bold text-base m-0">Shopping activity</h3>
            <?php if ($actLatest !== '' && $actState !== 'no_table'): ?>
                <p class="text-xs at-muted m-0 mt-0.5">Latest: <?= Security::escape(customer_format_datetime($actLatest)) ?></p>
            <?php else: ?>
                <p class="text-xs at-muted m-0 mt-0.5">Chronological cart and order activity.</p>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($actState === 'no_table'): ?>
        <p class="text-sm at-muted mb-0">Shopping activity is available after database migration 1.54.</p>
    <?php elseif ($actState === 'empty' && $actEvents === []): ?>
        <p class="text-sm at-muted mb-0">No activity recorded yet. Activity will appear here as this customer uses their cart.</p>
    <?php else: ?>
        <!-- Filters -->
        <div class="vt-act-filters" id="vt-act-filters">
            <button type="button" class="vt-act-filter is-active at-focusable" data-filter="all">All<span class="vt-act-filter__count"><?= count($actEvents) ?></span></button>
            <?php foreach ($catCounts as $cat => $cnt): ?>
                <?php if ($cnt > 0): ?>
                    <button type="button" class="vt-act-filter at-focusable" data-filter="<?= $cat ?>"><?= Security::escape($catLabels[$cat] ?? ucfirst($cat)) ?><span class="vt-act-filter__count"><?= $cnt ?></span></button>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>

        <?php
        $lastDateGroup = '';
        ?>
        <ul class="vt-timeline" id="vt-act-list">
            <?php foreach ($actEvents as $ev):
                $evType = (string) ($ev['event_type'] ?? '');
                $evCat = $filterCat($evType);
                $evCreated = (string) ($ev['created_at'] ?? '');
                $dateGroup = $formatDate($evCreated);
                $showDateGroup = $dateGroup !== '' && $dateGroup !== $lastDateGroup;
                if ($showDateGroup) {
                    $lastDateGroup = $dateGroup;
                }
                $qtyBefore = $ev['qty_before'] !== null ? (int) $ev['qty_before'] : null;
                $qtyAfter = $ev['qty_after'] !== null ? (int) $ev['qty_after'] : null;
                $sellingPrice = isset($ev['selling_price']) ? (float) $ev['selling_price'] : null;
                $regularPrice = isset($ev['regular_price']) ? (float) $ev['regular_price'] : null;
                $valueChange = null;
                if ($sellingPrice !== null && $sellingPrice > 0 && $qtyBefore !== null && $qtyAfter !== null) {
                    $valueChange = ($qtyAfter - $qtyBefore) * $sellingPrice;
                }
                ?>
                <?php if ($showDateGroup): ?>
                    <li class="vt-timeline__dategroup" data-filter-cat="all"><?= Security::escape($dateGroup) ?></li>
                <?php endif; ?>
                <li class="vt-timeline__item" data-filter-cat="<?= Security::escape($evCat) ?>">
                    <div class="vt-timeline__icon" style="background:<?= $eventBg($evType) ?>;color:<?= $eventColor($evType) ?>"><?= at_icon($eventIcon($evType)) ?></div>
                    <div class="vt-timeline__body">
                        <p class="vt-timeline__title">
                            <?= Security::escape($eventLabel($evType)) ?>
                            <?php if ($isSystemEvent($evType)): ?>
                                <span class="vt-timeline__sys">System</span>
                            <?php endif; ?>
                        </p>
                        <?php if ((string) ($ev['product_name'] ?? '') !== ''): ?>
                            <div class="vt-timeline__product">
                                <?php if ((string) ($ev['image_url'] ?? '') !== ''): ?>
                                    <div class="vt-timeline__thumb"><img src="<?= Security::escape((string) $ev['image_url']) ?>" alt="" width="32" height="32" loading="lazy"></div>
                                <?php endif; ?>
                                <div>
                                    <p class="vt-timeline__pname m-0">
                                        <?= Security::escape((string) $ev['product_name']) ?>
                                        <?php if ((string) ($ev['variant_name'] ?? '') !== ''): ?>
                                            <span class="at-muted">· <?= Security::escape((string) $ev['variant_name']) ?></span>
                                        <?php endif; ?>
                                    </p>
                                </div>
                            </div>
                        <?php endif; ?>
                        <?php if ($qtyBefore !== null || $qtyAfter !== null): ?>
                            <p class="vt-timeline__detail">
                                Qty <?= (int) ($qtyBefore ?? 0) ?> → <?= (int) ($qtyAfter ?? 0) ?>
                                <?php if ($sellingPrice !== null): ?>
                                    · <?= Security::escape($fmtMoney($sellingPrice)) ?>/unit
                                <?php endif; ?>
                                <?php if ($regularPrice !== null && $sellingPrice !== null && $regularPrice > $sellingPrice): ?>
                                    <span class="at-muted">(was <?= Security::escape($fmtMoney($regularPrice)) ?>)</span>
                                <?php endif; ?>
                                <?php if ($valueChange !== null && abs($valueChange) > 0.01): ?>
                                    · Value <?= $valueChange > 0 ? '+' : '' ?><?= Security::escape($fmtMoney($valueChange)) ?>
                                <?php endif; ?>
                            </p>
                        <?php elseif ($sellingPrice !== null): ?>
                            <p class="vt-timeline__detail">
                                Price: <?= Security::escape($fmtMoney($sellingPrice)) ?>
                                <?php if ($regularPrice !== null && $regularPrice > $sellingPrice): ?>
                                    <span class="at-muted">(was <?= Security::escape($fmtMoney($regularPrice)) ?>)</span>
                                <?php endif; ?>
                            </p>
                        <?php endif; ?>
                        <?php if ((string) ($ev['coupon_code'] ?? '') !== ''): ?>
                            <p class="vt-timeline__detail">Coupon: <strong><?= Security::escape((string) $ev['coupon_code']) ?></strong></p>
                        <?php endif; ?>
                        <?php if (!empty($ev['order_id']) && (string) ($ev['order_number'] ?? '') !== ''): ?>
                            <p class="vt-timeline__detail">
                                <?php if ($canOrderLinks): ?>
                                    <a class="underline" href="<?= Security::escape($base) ?>/admin/orders/view.php?id=<?= (int) $ev['order_id'] ?>">Order <?= Security::escape((string) $ev['order_number']) ?></a>
                                <?php else: ?>
                                    Order <?= Security::escape((string) $ev['order_number']) ?>
                                <?php endif; ?>
                            </p>
                        <?php endif; ?>
                        <p class="vt-timeline__time"><?= Security::escape(customer_format_datetime($evCreated)) ?></p>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($actHasMore && $actNextBefore > 0 && $actNextBeforeAt !== ''): ?>
            <p class="mt-3 mb-0">
                <a class="at-btn at-btn--secondary at-btn--sm at-focusable"
                   href="<?= Security::escape($base) ?>/admin/customers/view.php?id=<?= (int) $customerId ?>&amp;activity_before_at=<?= rawurlencode($actNextBeforeAt) ?>&amp;activity_before_id=<?= $actNextBefore ?>">
                    Load more activity
                </a>
            </p>
        <?php endif; ?>
        <script>
        (function(){
            var filters = document.getElementById('vt-act-filters');
            var list = document.getElementById('vt-act-list');
            if(!filters||!list)return;
            filters.addEventListener('click',function(e){
                var btn = e.target.closest('.vt-act-filter');
                if(!btn)return;
                filters.querySelectorAll('.vt-act-filter').forEach(function(b){b.classList.remove('is-active')});
                btn.classList.add('is-active');
                var cat = btn.getAttribute('data-filter');
                list.querySelectorAll('[data-filter-cat]').forEach(function(li){
                    if(cat==='all'){li.style.display='';}
                    else{
                        var c=li.getAttribute('data-filter-cat');
                        li.style.display=(c===cat||c==='all')?'':'none';
                    }
                });
            });
        })();
        </script>
    <?php endif; ?>
</div></div>