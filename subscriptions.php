<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

Security::sendSecurityHeaders(Security::isHttps());

$base = url_base();
$plans = SubscriptionStorefrontService::publishedPlans();

$legacyPlanId = isset($_GET['plan']) ? (int) $_GET['plan'] : 0;
if ($legacyPlanId > 0) {
    foreach ($plans as $p) {
        if ((int) $p['id'] === $legacyPlanId) {
            header('Location: ' . $p['url'], true, 301);
            exit;
        }
    }
}

layout_public_start([
    'pageTitle' => 'Subscription plans — Veggie Tokri',
    'activeNav' => 'home',
]);
?>
<link rel="stylesheet" href="<?= Security::escape(asset_url('assets/css/subscription-storefront.css')) ?>">
<div class="at-container at-sub-home at-sub-home--page at-section--cream py-8 md:py-12">
    <?php if ($plans === []): ?>
        <div class="at-sub-empty">
            <h2 class="at-sub-empty__title">No plans are published right now</h2>
            <p class="at-sub-empty__text">Please check back soon. You can still shop fresh vegetables from the store.</p>
            <a href="<?= Security::escape($base) ?>/" class="at-btn at-btn--primary at-focusable">Continue shopping</a>
        </div>
    <?php else: ?>
        <?php
        $subIntroTitleTag = 'h1';
        $subIsListing = true;
        require APNI_TOKRI_ROOT . '/includes/partials/subscription-storefront-intro.php';
        require APNI_TOKRI_ROOT . '/includes/partials/subscription-storefront-collection.php';
        ?>
    <?php endif; ?>
</div>
<?php layout_public_end(); ?>
