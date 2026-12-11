<?php

declare(strict_types=1);

/**
 * Free-delivery progress component — shared by the cart page and the checkout order summary.
 * All values come from CartDeliveryBanner::fromTotals() (server totals); the cart AJAX
 * endpoints return this same markup so it refreshes after every cart / coupon / address change.
 *
 * @var array<string, mixed> $deliveryBanner
 * @var bool $deliveryProgressCompact In summary card (checkout) — slimmer chrome.
 * @var bool $benefitsBundleEmbed Main-column bundle row (cart / checkout).
 */
$deliveryBanner = $deliveryBanner ?? CartDeliveryBanner::fromTotals($totals ?? DemoCart::totals());
$deliveryProgressCompact = !empty($deliveryProgressCompact);
$deliveryProgressNoCta = !empty($deliveryProgressCheckout);
$benefitsBundleEmbed = !empty($benefitsBundleEmbed);
$bannerTone = (string) ($deliveryBanner['tone'] ?? 'muted');
$bannerState = (string) ($deliveryBanner['state'] ?? 'neutral');
$isExpansion = $bannerTone === 'expansion';
$showProgress = !empty($deliveryBanner['show_progress']);
$progressPct = (int) ($deliveryBanner['progress'] ?? 0);
$isUnlocked = $bannerState === 'unlocked';
$threshold = (float) ($deliveryBanner['threshold'] ?? 0);
$current = (float) ($deliveryBanner['current'] ?? 0);
$isCompactSuccess = $isUnlocked && !$showProgress && !$isExpansion;
if ($isExpansion) {
    if ($deliveryProgressCompact) {
        $wrapClass = 'at-checkout-delivery-progress at-delivery-coverage';
    } elseif ($benefitsBundleEmbed) {
        $wrapClass = 'at-delivery-coverage at-dlvp--embedded';
    } else {
        $wrapClass = 'at-card at-card--flat mb-4 at-delivery-coverage';
    }
} elseif ($deliveryProgressCompact) {
    $wrapClass = 'at-dlvp at-dlvp--compact';
} elseif ($benefitsBundleEmbed) {
    $wrapClass = 'at-dlvp at-dlvp--embedded';
} else {
    $wrapClass = 'at-dlvp mb-4';
}
if ($isCompactSuccess) {
    $wrapClass .= ' at-dlvp--success-row';
}
$ctaClass = 'at-btn at-btn--secondary at-btn--sm at-focusable at-dlvp__cta';
?>
<div class="<?= $wrapClass ?>" data-cart-delivery-banner data-delivery-banner-tone="<?= Security::escape($bannerTone) ?>" data-delivery-banner-state="<?= Security::escape($bannerState) ?>"<?= $isUnlocked ? ' data-delivery-unlocked="1"' : '' ?><?= $deliveryProgressNoCta ? ' data-no-cta="1"' : '' ?>>
<?php if ($isExpansion): ?>
    <div class="<?= $deliveryProgressCompact ? 'at-checkout-delivery-progress__inner' : ($benefitsBundleEmbed ? '' : 'at-card__body !py-4') ?>">
        <?php if (!empty($deliveryBanner['heading'])): ?>
            <p class="at-delivery-coverage__heading" data-cart-delivery-banner-heading><?= Security::escape((string) $deliveryBanner['heading']) ?></p>
        <?php endif; ?>
        <p class="at-delivery-coverage__text" data-cart-delivery-banner-text><?= Security::escape((string) $deliveryBanner['message']) ?></p>
        <?php if (!$deliveryProgressCompact && !$deliveryProgressNoCta && !empty($deliveryBanner['cta_href'])): ?>
            <a href="<?= Security::escape((string) $deliveryBanner['cta_href']) ?>" class="<?= $ctaClass ?> mt-2" data-cart-delivery-banner-cta><?= Security::escape((string) ($deliveryBanner['cta_label'] ?? 'Change address')) ?></a>
        <?php endif; ?>
    </div>
<?php elseif ($isCompactSuccess): ?>
    <p class="at-dlvp__success-line">
        <span class="at-dlvp__success-icon" aria-hidden="true"><?= at_icon('check', 'w-4 h-4') ?></span>
        <span data-cart-delivery-banner-text><?= Security::escape((string) $deliveryBanner['message']) ?></span>
    </p>
<?php else: ?>
    <div class="at-dlvp__row">
        <span class="at-dlvp__icon<?= $isUnlocked ? ' is-done' : '' ?>" aria-hidden="true"><?= at_icon($isUnlocked ? 'check' : 'truck', 'w-5 h-5') ?></span>
        <div class="at-dlvp__body">
            <p class="at-dlvp__msg" data-cart-delivery-banner-text><?= Security::escape((string) $deliveryBanner['message']) ?></p>
            <?php if (!empty($deliveryBanner['caption'])): ?>
                <p class="at-dlvp__caption" data-cart-delivery-banner-caption><?= Security::escape((string) $deliveryBanner['caption']) ?></p>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($showProgress): ?>
        <div class="at-dlvp__meter">
            <div class="at-dlvp__track" data-cart-delivery-progress role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $progressPct ?>" aria-label="Progress towards free delivery"<?= $threshold > 0 ? ' aria-valuetext="' . Security::escape(catalogue_format_price($current) . ' of ' . catalogue_format_price($threshold)) . '"' : '' ?>>
                <div class="at-dlvp__bar" data-cart-delivery-progress-bar style="width:<?= $progressPct ?>%"></div>
            </div>
            <span class="at-dlvp__truck<?= $isUnlocked ? ' is-done' : '' ?>" style="left:<?= $progressPct ?>%" aria-hidden="true"><?= at_icon($isUnlocked ? 'check' : 'truck', 'w-3.5 h-3.5') ?></span>
        </div>
        <?php if ($threshold > 0 && !$isUnlocked): ?>
            <div class="at-dlvp__scale">
                <span><?= Security::escape(catalogue_format_price($current)) ?> eligible</span>
                <span>FREE delivery at <?= Security::escape(catalogue_format_price($threshold)) ?></span>
            </div>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (!$deliveryProgressCompact && !$deliveryProgressNoCta): ?>
        <?php if (!empty($deliveryBanner['cta_opens_location_modal'])): ?>
            <button type="button" class="<?= $ctaClass ?>" data-at-open-modal="#at-delivery-modal" data-cart-delivery-banner-cta><?= Security::escape((string) ($deliveryBanner['cta_label'] ?? 'Select Location')) ?></button>
        <?php elseif (!empty($deliveryBanner['cta_href'])): ?>
            <a href="<?= Security::escape((string) $deliveryBanner['cta_href']) ?>" class="<?= $ctaClass ?>" data-cart-delivery-banner-cta><?= Security::escape((string) ($deliveryBanner['cta_label'] ?? 'Select delivery address')) ?></a>
        <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</div>