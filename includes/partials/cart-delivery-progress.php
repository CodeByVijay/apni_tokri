<?php

declare(strict_types=1);

/**
 * Free-delivery progress banner (cart page + checkout order summary).
 *
 * @var array{message: string, heading?: string, tone: string, show_progress: bool, progress: int, cta_href?: string, cta_label?: string} $deliveryBanner
 * @var bool $deliveryProgressCompact In summary card (checkout) — no duplicate card chrome.
 */
$deliveryBanner = $deliveryBanner ?? CartDeliveryBanner::fromTotals($totals ?? DemoCart::totals());
$deliveryProgressCompact = !empty($deliveryProgressCompact);
$bannerTone = (string) ($deliveryBanner['tone'] ?? 'muted');
$isExpansion = $bannerTone === 'expansion';
$bannerIcon = $bannerTone === 'success' ? 'check' : ($isExpansion ? 'info' : 'truck');
$bannerClass = $bannerTone === 'success' ? 'text-[var(--at-success)]' : '';
$wrapClass = $deliveryProgressCompact ? 'at-checkout-delivery-progress' : 'at-card at-card--flat mb-4';
if ($isExpansion) {
    $wrapClass .= ' at-delivery-coverage';
}
?>
<div class="<?= $wrapClass ?>" data-cart-delivery-banner data-delivery-banner-tone="<?= Security::escape($bannerTone) ?>">
    <div class="<?= $deliveryProgressCompact ? 'at-checkout-delivery-progress__inner' : 'at-card__body !py-4' ?>">
        <?php if ($isExpansion && !empty($deliveryBanner['heading'])): ?>
            <p class="at-delivery-coverage__heading" data-cart-delivery-banner-heading><?= Security::escape((string) $deliveryBanner['heading']) ?></p>
            <p class="at-delivery-coverage__text" data-cart-delivery-banner-text><?= Security::escape((string) $deliveryBanner['message']) ?></p>
        <?php else: ?>
            <p class="text-sm font-semibold flex items-center gap-2 <?= Security::escape($bannerClass) ?>" data-cart-delivery-banner-text><?= at_icon($bannerIcon, 'w-5 h-5 ' . ($bannerTone === 'success' ? '' : 'text-[var(--at-green)]')) ?><?= Security::escape((string) $deliveryBanner['message']) ?></p>
        <?php endif; ?>
        <?php if (!$deliveryProgressCompact && !empty($deliveryBanner['cta_href'])): ?>
            <a href="<?= Security::escape((string) $deliveryBanner['cta_href']) ?>" class="at-btn at-btn--secondary at-btn--sm at-focusable mt-2" data-cart-delivery-banner-cta><?= Security::escape((string) ($deliveryBanner['cta_label'] ?? 'Select delivery address')) ?></a>
        <?php elseif (!$deliveryProgressCompact): ?>
            <a href="<?= Security::escape(url_base()) ?>/checkout" class="at-btn at-btn--secondary at-btn--sm at-focusable mt-2 hidden" data-cart-delivery-banner-cta>Select delivery address</a>
        <?php else: ?>
            <a href="<?= Security::escape(url_base()) ?>/checkout" class="at-btn at-btn--secondary at-btn--sm at-focusable mt-2 hidden" data-cart-delivery-banner-cta aria-hidden="true" tabindex="-1">Select delivery address</a>
        <?php endif; ?>
        <div class="at-progress mt-3 <?= $deliveryBanner['show_progress'] ? '' : 'hidden' ?>" data-cart-delivery-progress role="progressbar" aria-valuenow="<?= (int) $deliveryBanner['progress'] ?>" aria-valuemin="0" aria-valuemax="100"><div class="at-progress__bar" data-cart-delivery-progress-bar style="width:<?= (int) $deliveryBanner['progress'] ?>%"></div></div>
    </div>
</div>