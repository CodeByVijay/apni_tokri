<?php

declare(strict_types=1);

/**
 * Storefront payment page — order not eligible for new payment (cancelled, expired, etc.).
 *
 * @var string $ineligibleTitle
 * @var string $ineligibleMessage
 * @var string $orderNumber
 */
$orderNumber = trim((string) ($orderNumber ?? ''));
?>
<div class="at-container py-8 md:py-12 max-w-lg at-payment-page">
    <div class="at-empty">
        <div class="at-empty__icon"><?= at_icon('info') ?></div>
        <h1 class="at-h1 !text-xl"><?= Security::escape($ineligibleTitle) ?></h1>
        <p class="mt-2 text-sm at-muted"><?= Security::escape($ineligibleMessage) ?></p>
        <?php if ($orderNumber !== ''): ?>
            <p class="mt-2 text-sm at-muted">Order <span class="font-mono font-bold"><?= Security::escape($orderNumber) ?></span></p>
        <?php endif; ?>
        <div class="flex flex-col gap-3 mt-6 max-w-sm mx-auto w-full">
            <a href="<?= Security::escape(url_base()) ?>/" class="at-btn at-btn--primary at-focusable at-btn--block text-center">
                Continue shopping
            </a>
            <a href="<?= Security::escape(url_base()) ?>/my-orders" class="at-btn at-btn--secondary at-focusable at-btn--block text-center">
                <?= at_icon('receipt', 'w-4 h-4') ?> View My Orders
            </a>
            <?php if ($orderNumber !== ''): ?>
                <a href="<?= Security::escape(url_base()) ?>/order-details?id=<?= rawurlencode($orderNumber) ?>" class="at-btn at-btn--ghost at-focusable at-btn--block text-center">
                    View order details
                </a>
            <?php endif; ?>
        </div>
    </div>
</div>