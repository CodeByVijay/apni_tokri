<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

Security::sendSecurityHeaders(Security::isHttps());

$catalogue = demo_catalogue();
$loadCatalogueJs = true;
$base = url_base();

$seoHome = SeoResolver::forHomepage();
$heroImageUrl = asset_url('assets/images/demo/hero-basket.jpg');
layout_public_start([
    'seo' => $seoHome,
    'jsonLd' => SeoStructuredData::forHomepage($seoHome),
    'activeNav' => 'home',
    'preloadLcpImage' => $heroImageUrl,
    'loadHomeMobileCss' => true,
    'loadHomeFeaturedNewCss' => true,
    'homeMobileChrome' => true,
]);
require APNI_TOKRI_ROOT . '/includes/partials/demo-banner.php';

$primaryCategoryUrl = catalogue_primary_category_url();

$categoryHints = [
    'vegetables' => 'Daily staples',
    'fruits' => 'Seasonal picks',
    'cut' => 'Washed & ready',
    'pickles' => 'Pantry favourites',
];
?>

<!-- Hero -->
<section class="at-hero at-home-hero">
    <div class="at-container at-hero__grid at-home-hero__grid">
        <div class="at-reveal at-home-hero__content">
            <p class="at-eyebrow">Indore · Fresh, packed with care</p>
            <h1 class="at-display mt-3"><?= Security::escape(__('tagline')) ?></h1>
            <p class="at-lead mt-4 max-w-lg">Fresh vegetables, fruits and daily staples — clear prices upfront.</p>

            <div class="at-home-hero__ctas mt-6 flex flex-wrap gap-3">
                <a href="<?= Security::escape($primaryCategoryUrl) ?>" class="at-btn at-btn--accent at-btn--lg at-focusable">Shop fresh vegetables <?= at_icon('arrow-right', 'w-5 h-5') ?></a>
                <a href="<?= Security::escape($base) ?>/my-subscriptions" class="at-btn at-btn--secondary at-btn--lg at-focusable">See subscriptions</a>
            </div>
        </div>
        <div class="at-hero__media at-home-hero__media at-reveal" style="animation-delay:.08s">
            <img src="<?= Security::escape($heroImageUrl) ?>" alt="A cane tokri basket filled with tomatoes, capsicum, bananas, apples and coriander" width="1024" height="576" fetchpriority="high" decoding="async">
            <div class="at-hero__chip">
                <?= at_icon('shield') ?>
                <span>Checked &amp; packed<br><span class="at-muted font-normal">before it leaves us</span></span>
            </div>
        </div>
    </div>
</section>

<?php HomepageTrustRenderer::renderSections($base, $catalogue, 'after_hero'); ?>

<?php if (!storefront_catalogue_coming_soon()): ?>
<?php
if (CommerceGateway::useDatabase()) {
    $storefrontOffers = OfferStorefront::activeCards(CustomerAuth::id());
    if ($storefrontOffers !== []) {
        require APNI_TOKRI_ROOT . '/includes/partials/home-store-offers.php';
    }
}
?>
<?php endif; ?>

<!-- Categories -->
<section class="at-section at-home-cats" aria-labelledby="home-cats">
    <div class="at-container">
        <div class="at-section-head">
            <div>
                <h2 id="home-cats" class="at-h2">Shop by category</h2>
                <p>Everything for the daily tokri, in four aisles.</p>
            </div>
        </div>
        <?php if (storefront_catalogue_coming_soon()): ?>
            <?php
            $emptyTitle = 'Products coming soon';
            $emptyMessage = 'We\'re preparing our catalogue.';
            require APNI_TOKRI_ROOT . '/includes/partials/empty-state.php';
            ?>
        <?php else: ?>
        <div class="at-home-cat-rail grid grid-cols-2 lg:grid-cols-4 gap-3 md:gap-5">
            <?php foreach (catalogue_homepage_categories() as $cat):
                $name = Lang::locale() === 'hi' ? ($cat['name_hi'] ?? $cat['name']) : $cat['name'];
                $count = count($catalogue->productsInCategory((string) $cat['slug']));
                ?>
                <a href="<?= Security::escape(catalogue_category_url($cat)) ?>" class="at-category-tile at-focusable">
                    <img src="<?= Security::escape(catalogue_category_tile_image($cat)) ?>" alt="<?= Security::escape(catalogue_category_tile_image_alt($cat)) ?>" loading="lazy">
                    <span class="at-category-tile__label">
                        <strong><?= Security::escape($name) ?></strong>
                        <span><span class="at-home-cat-hint"><?= Security::escape($categoryHints[$cat['slug']] ?? '') ?></span><span class="at-home-cat-sep" aria-hidden="true"> · </span><span class="at-home-cat-count"><?= (int) $count ?> items</span></span>
                    </span>
                </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</section>

<?php if (!storefront_catalogue_coming_soon()): ?>
<?php
$sectionLayout = 'home-grid';
$sectionShowcase = true;
$sectionModifier = null;
$sectionTitle = 'Best sellers';
$sectionSubtitle = storefront_uses_demo_catalogue()
    ? 'Our most-picked items (demo flags until real sales data exists)'
    : 'Customer favourites';
$sectionHref = catalogue_shop_url('bestsellers');
$sectionLinkLabel = 'Browse all';
$products = catalogue_home_eligible_products($catalogue->productsWithFlag('bestseller', PHP_INT_MAX), 5);
if ($products !== []) {
    require APNI_TOKRI_ROOT . '/includes/partials/home-section.php';
}

// Featured products (existing is_featured flag). No browse link until a featured collection is requested.
$sectionShowcase = true;
$sectionModifier = 'featured';
$sectionTitle = 'Featured products';
$sectionSubtitle = 'Hand-picked for your tokri';
$sectionHref = null;
$sectionLinkLabel = null;
$products = catalogue_home_eligible_products($catalogue->productsWithFlag('featured', PHP_INT_MAX), 5);
if ($products !== []) {
    require APNI_TOKRI_ROOT . '/includes/partials/home-section.php';
}

// New arrivals (existing is_new_arrival flag; newest first by created_at when DB-backed).
$sectionShowcase = true;
$sectionModifier = 'new-arrivals';
$sectionTitle = 'New arrivals';
$sectionSubtitle = 'Just added to the store';
$sectionHref = catalogue_shop_url('new');
$sectionLinkLabel = 'Browse all';
$products = catalogue_home_eligible_products($catalogue->productsWithFlag('new', PHP_INT_MAX), 5);
if ($products !== []) {
    require APNI_TOKRI_ROOT . '/includes/partials/home-section.php';
}
?>

<?php
// Rails are grouped so each shelf is visually full with the small demo catalogue.
$rails = [
    ['Fresh vegetables & fruits', 'Daily staples and seasonal picks', ['vegetables', 'fruits']],
    ['Ready-cut & pantry', 'Save prep time; stock up on favourites', ['cut', 'pickles']],
];
foreach ($rails as $rail) {
    $sectionShowcase = false;
    $sectionModifier = null;
    $sectionHref = null;
    $sectionLinkLabel = null;
    $sectionTitle = $rail[0];
    $sectionSubtitle = $rail[1];
    $railSlugs = $rail[2];
    $linkSlug = catalogue_first_public_category_slug($railSlugs);
    $sectionHref = $linkSlug !== null
        ? $base . '/category/' . rawurlencode($linkSlug)
        : $primaryCategoryUrl;
    $sectionLinkLabel = 'View all';
    $products = catalogue_home_eligible_products(catalogue_products_in_public_categories($railSlugs), 5);
    if ($products === []) {
        continue;
    }
    require APNI_TOKRI_ROOT . '/includes/partials/home-section.php';
}
?>
<?php endif; ?>

<!-- Subscriptions -->
<section class="at-section at-section--white" id="subscriptions">
    <div class="at-container">
        <div class="at-section-head">
            <div>
                <p class="at-eyebrow">Prepaid plans</p>
                <h2 class="at-h2 mt-1">Never run out of the basics</h2>
                <p>Pay once for a fixed number of deliveries. Skip rules and carry-forward are explained before you pay.</p>
            </div>
        </div>
        <?php $homePlans = SubscriptionCheckoutService::activeStorefrontPlanCards(); ?>
        <?php if ($homePlans === []): ?>
            <div class="at-alert at-alert--info">Subscription plans will be available soon.</div>
        <?php else: ?>
        <div class="at-plans at-home-plans">
            <?php foreach ($homePlans as $i => $plan):
                $featured = $i === 1 && count($homePlans) > 1;
                ?>
                <article class="at-plan <?= $featured ? 'at-plan--featured' : '' ?>">
                    <?php if ($featured): ?><span class="at-badge at-badge--green at-plan__ribbon">Popular</span><?php endif; ?>
                    <h3 class="at-h3"><?= Security::escape($plan['name']) ?></h3>
                    <p class="at-plan__price mt-3"><?= Security::escape(catalogue_format_price((float) $plan['price'])) ?></p>
                    <p class="text-sm at-muted mt-1"><?= (int) $plan['delivery_count'] ?> deliveries · <?= (int) $plan['calendar_duration_days'] ?>-day window · <?= Security::escape($plan['frequency_label'] ?? 'Daily') ?></p>
                    <ul class="flex-1 mt-3 text-sm">
                        <li><?= at_icon('check') ?><span>Basket allowance ≈ <?= Security::escape(catalogue_format_price((float) ($plan['daily_allowance_inr'] ?? 0))) ?>/day</span></li>
                        <li><?= at_icon('check') ?><span>Skip rules explained before you pay</span></li>
                    </ul>
                    <a href="<?= Security::escape($base) ?>/subscribe?plan=<?= (int) $plan['id'] ?>" class="at-btn <?= $featured ? 'at-btn--primary' : 'at-btn--secondary' ?> at-btn--block mt-4">Subscribe</a>
                </article>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php
        $cmsSubTermsSuffix = 'before subscribing.';
        require APNI_TOKRI_ROOT . '/includes/partials/cms-subscription-terms-link.php';
        ?>
    </div>
</section>

<?php HomepageTrustRenderer::renderSections($base, $catalogue, 'after_subscriptions'); ?>

<?php
layout_public_end();
