<?php

declare(strict_types=1);

/** @var string $sectionTitle */
/** @var string|null $sectionSubtitle */
/** @var string|null $sectionHref */
/** @var string|null $sectionLinkLabel */
/** @var list<array<string, mixed>> $products */
/** @var string|null $sectionLayout */
/** @var string|null $sectionModifier optional BEM suffix (debug / analytics) */
/** @var bool|null $sectionShowcase Best sellers, Featured, New arrivals — homepage card deck */
$sectionLayout = $sectionLayout ?? 'rail';
$homeGridLayout = $sectionLayout === 'home-grid';
$homeRailCards = $sectionLayout === 'home-rail';
$homeProductCards = $homeGridLayout || $homeRailCards;
$sectionShowcase = !empty($sectionShowcase);
$showcaseClass = $sectionShowcase ? ' at-home-products--showcase' : '';
$sectionModClass = '';
if (!empty($sectionModifier) && is_string($sectionModifier)) {
    $safe = preg_replace('/[^a-z0-9-]/', '', $sectionModifier) ?? '';
    if ($safe !== '') {
        $sectionModClass = ' at-home-products--' . $safe;
    }
}
?>
<section class="at-section<?= $homeGridLayout ? ' at-home-products' . $showcaseClass . $sectionModClass : ($homeProductCards ? ' at-home-product-cards' : '') ?>">
    <div class="at-container">
        <div class="at-section-head">
            <div>
                <h2 class="at-h2"><?= Security::escape($sectionTitle) ?></h2>
                <?php if (!empty($sectionSubtitle)): ?>
                    <p><?= Security::escape($sectionSubtitle) ?></p>
                <?php endif; ?>
            </div>
            <?php if (!empty($sectionHref) && !empty($sectionLinkLabel)): ?>
                <a href="<?= Security::escape($sectionHref) ?>" class="at-link-arrow at-focusable"><?= Security::escape($sectionLinkLabel) ?></a>
            <?php endif; ?>
        </div>
        <?php if ($products === []): ?>
            <?php
            if (function_exists('storefront_catalogue_coming_soon') && storefront_catalogue_coming_soon()) {
                $emptyTitle = 'Products coming soon';
                $emptyMessage = 'We\'re preparing our catalogue.';
            } else {
                $emptyTitle = 'No products in this section';
                $emptyMessage = storefront_uses_demo_catalogue()
                    ? 'Admin will configure homepage sections in a later stage.'
                    : 'Check back soon for new items in this section.';
            }
            require APNI_TOKRI_ROOT . '/includes/partials/empty-state.php';
            ?>
        <?php else: ?>
            <div class="at-rail at-rail--5<?= $homeGridLayout ? ' at-home-grid' : '' ?>">
                <?php foreach ($products as $product): ?>
                    <?php
                    $homeProductCard = $homeProductCards;
                    require APNI_TOKRI_ROOT . '/includes/partials/product-card.php';
                    ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
