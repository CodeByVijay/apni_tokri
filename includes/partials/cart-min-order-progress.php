<?php

declare(strict_types=1);

/**
 * Minimum-order progress — cart main column and checkout main column only.
 *
 * @var array<string, mixed> $minOrderBanner
 * @var bool $minOrderProgressCompact
 * @var bool $benefitsBundleEmbed
 */
$minOrderBanner = $minOrderBanner ?? CartMinOrderBanner::fromTotals($totals ?? DemoCart::totals());
if (empty($minOrderBanner['visible'])) {
    return;
}
$minOrderProgressCompact = !empty($minOrderProgressCompact);
$benefitsBundleEmbed = !empty($benefitsBundleEmbed);
$bannerState = (string) ($minOrderBanner['state'] ?? 'progress');
$isMet = $bannerState === 'min_met';
$showProgress = !empty($minOrderBanner['show_progress']);
$progressPct = (int) ($minOrderBanner['progress'] ?? 0);
$threshold = (float) ($minOrderBanner['threshold'] ?? 0);
$current = (float) ($minOrderBanner['current'] ?? 0);
$isCompactSuccess = $isMet && !$showProgress;
$iconName = $isMet ? 'check' : 'cart';
$wrapClass = 'at-dlvp at-dlvp--min-order';
if ($benefitsBundleEmbed) {
    $wrapClass .= ' at-dlvp--embedded';
} elseif ($minOrderProgressCompact) {
    $wrapClass .= ' at-dlvp--compact';
} else {
    $wrapClass .= ' mb-4';
}
if ($isCompactSuccess) {
    $wrapClass .= ' at-dlvp--success-row';
}
?>
<div class="<?= $wrapClass ?>" data-cart-min-order-banner data-min-order-banner-state="<?= Security::escape($bannerState) ?>"<?= $isMet ? ' data-min-order-met="1"' : '' ?>>
    <?php if ($isCompactSuccess): ?>
        <p class="at-dlvp__success-line">
            <span class="at-dlvp__success-icon" aria-hidden="true"><?= at_icon('check', 'w-4 h-4') ?></span>
            <span data-cart-min-order-banner-text><?= Security::escape((string) ($minOrderBanner['message'] ?? '')) ?></span>
        </p>
    <?php else: ?>
        <div class="at-dlvp__row">
            <span class="at-dlvp__icon<?= $isMet ? ' is-done' : '' ?>" aria-hidden="true"><?= at_icon($iconName, 'w-5 h-5') ?></span>
            <div class="at-dlvp__body">
                <p class="at-dlvp__msg" data-cart-min-order-banner-text><?= Security::escape((string) ($minOrderBanner['message'] ?? '')) ?></p>
                <?php if (!empty($minOrderBanner['caption'])): ?>
                    <p class="at-dlvp__caption" data-cart-min-order-banner-caption><?= Security::escape((string) $minOrderBanner['caption']) ?></p>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($showProgress): ?>
            <div class="at-dlvp__meter">
                <div class="at-dlvp__track" data-cart-min-order-progress role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $progressPct ?>" aria-label="Progress towards minimum order"<?= $threshold > 0 ? ' aria-valuetext="' . Security::escape(catalogue_format_price($current) . ' of ' . catalogue_format_price($threshold)) . '"' : '' ?>>
                    <div class="at-dlvp__bar" data-cart-min-order-progress-bar style="width:<?= $progressPct ?>%"></div>
                </div>
                <span class="at-dlvp__truck at-dlvp__marker<?= $isMet ? ' is-done' : '' ?>" style="left:<?= $progressPct ?>%" aria-hidden="true"><?= at_icon($isMet ? 'check' : 'cart', 'w-3.5 h-3.5') ?></span>
            </div>
            <?php if ($threshold > 0 && !$isMet): ?>
                <div class="at-dlvp__scale">
                    <span><?= Security::escape(catalogue_format_price($current)) ?> eligible</span>
                    <span>Minimum order <?= Security::escape(catalogue_format_price($threshold)) ?></span>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (!empty($minOrderBanner['note'])): ?>
            <p class="at-dlvp__caption at-dlvp__note" data-cart-min-order-banner-note><?= Security::escape((string) $minOrderBanner['note']) ?></p>
        <?php endif; ?>
        <?php if (!empty($minOrderProgressCheckoutBrowse) && !$isMet): ?>
            <a href="<?= Security::escape(url_base()) ?>/" class="at-btn at-btn--secondary at-btn--sm at-focusable at-dlvp__cta">Browse products</a>
        <?php endif; ?>
    <?php endif; ?>
</div>