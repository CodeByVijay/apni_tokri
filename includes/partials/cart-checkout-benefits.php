<?php

declare(strict_types=1);

/**
 * Shared cart / checkout main-column container for minimum-order + free-delivery benefits.
 * AJAX still refreshes each row via data-cart-min-order-host and data-cart-delivery-host.
 *
 * @var bool $minOrderProgressCheckoutBrowse
 * @var bool $deliveryProgressCheckout
 */
$totals = $totals ?? DemoCart::totals();
$minOrderBanner = CartMinOrderBanner::fromTotals($totals);
$minOrderVisible = !empty($minOrderBanner['visible']);
$benefitsBundleEmbed = true;
$deliveryProgressCompact = false;

ob_start();
if ($minOrderVisible) {
    require APNI_TOKRI_ROOT . '/includes/partials/cart-min-order-progress.php';
}
$minOrderHtml = (string) ob_get_clean();

ob_start();
$deliveryBanner = CartDeliveryBanner::fromTotals($totals);
require APNI_TOKRI_ROOT . '/includes/partials/cart-delivery-progress.php';
$deliveryHtml = trim((string) ob_get_clean());

if (!$minOrderVisible && $deliveryHtml === '') {
    return;
}

$bundleDual = $minOrderVisible && $deliveryHtml !== '';
$bundleClass = 'at-benefits-bundle mb-4' . ($bundleDual ? ' at-benefits-bundle--dual' : '');
?>
<div class="<?= $bundleClass ?>" data-cart-benefits-bundle>
    <div data-cart-min-order-host><?php if ($minOrderVisible) {
        echo $minOrderHtml;
    } ?></div>
    <?php if ($deliveryHtml !== ''): ?>
        <div data-cart-delivery-host><?= $deliveryHtml ?></div>
    <?php else: ?>
        <div data-cart-delivery-host hidden class="hidden"></div>
    <?php endif; ?>
</div>