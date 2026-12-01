<?php

declare(strict_types=1);
require_once dirname(__DIR__) . '/_init.php';
AdminDemoPerms::denyIfCannot('pricing');
$useDb = Install::isSchemaReady() && AdminAuth::check();
$base = url_base();

admin_layout_start(['pageTitle' => 'Pricing management', 'activeAdminNav' => 'pricing']);
$pageHeading = 'Pricing management';
$pageDescription = 'Update purchase rates every day, then review and save selling prices. Setup is needed only once.';
$breadcrumbs = [
    ['label' => 'Catalogue'],
    ['label' => 'Pricing management'],
];
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

$pricingTab = 'home';
require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-nav.php';

$progress = $useDb ? PricingSetupProgress::status() : ['steps' => [], 'complete' => false, 'done_count' => 0];
$setupOpen = !$progress['complete'];

/** Render a compact navigation card row. */
$linkCard = static function (string $href, string $title, string $desc, bool $primary = false): void {
    $mod = $primary ? ' at-pricing-link-card--primary' : '';
    ?>
    <a href="<?= Security::escape($href) ?>" class="at-admin-card at-pricing-link-card at-focusable<?= $mod ?>">
        <div class="at-admin-card__body">
            <div class="at-pricing-link-card__title"><?= Security::escape($title) ?></div>
            <div class="text-sm at-muted"><?= Security::escape($desc) ?></div>
        </div>
    </a>
    <?php
};
?>

<?php if ($progress['steps'] !== []): ?>
<details class="at-admin-card mb-4" <?= $setupOpen ? 'open' : '' ?>>
    <summary class="at-admin-card__body cursor-pointer at-pricing-setup-summary">
        <div class="at-pricing-link-card__title">First-time setup — <?= $progress['done_count'] ?> of <?= count($progress['steps']) ?> steps done</div>
        <div class="text-sm at-muted"><?= $progress['complete'] ? 'Setup complete — open any time to review.' : 'Do these steps once, in order. Everything is saved as you go.' ?></div>
    </summary>
    <div class="at-admin-card__body" style="padding-top:0">
        <?php foreach ($progress['steps'] as $i => $step): ?>
            <div class="at-pricing-setup-step">
                <span class="at-pricing-setup-step__num <?= $step['done'] ? 'is-done' : 'is-todo' ?>">
                    <?= $step['done'] ? '✓' : $i + 1 ?>
                </span>
                <div style="flex:1;min-width:0">
                    <a class="underline" href="<?= Security::escape($step['href']) ?>" style="font-weight:<?= $step['done'] ? '400' : '600' ?>"><?= Security::escape($step['label']) ?></a>
                    <div class="text-xs at-muted"><?= Security::escape($step['detail']) ?></div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</details>
<?php endif; ?>

<div class="at-admin-card mb-4">
    <div class="at-admin-card__body">
        <h2 class="at-admin-card__title">Daily work</h2>
        <p class="text-sm at-muted mt-0">What you do every day or after market purchases.</p>
    </div>
    <div class="at-admin-card__body" style="padding-top:0">
        <?php
        $linkCard($base . '/admin/pricing/rates.php', 'Update Purchase Rates', 'Enter today\'s vegetable purchase rates. This never changes website prices by itself.', true);
        $linkCard($base . '/admin/pricing/review.php', 'Review & Update Prices', 'See suggested selling prices, approve them, then save to the website.', true);
        $linkCard($base . '/admin/pricing/history.php', 'Price History', 'See old prices and restore a previous price when needed.');
        ?>
    </div>
</div>

<div class="at-admin-card">
    <div class="at-admin-card__body">
        <h2 class="at-admin-card__title">Setup &amp; settings</h2>
        <p class="text-sm at-muted mt-0">Needed once, then only when something changes.</p>
    </div>
    <div class="at-admin-card__body" style="padding-top:0">
        <?php
        $linkCard($base . '/admin/pricing/raw-materials.php', 'Vegetables & Ingredients', 'The vegetables and ingredients you purchase, with their units and rates.');
        $linkCard($base . '/admin/products/index.php', 'Product Cost Setup', 'Tell us which vegetables go into each product — inside the product\'s Cost & pricing tab.');
        $linkCard($base . '/admin/pricing/cost-settings.php', 'Labour & Packaging Charges', 'Cutting, washing, packing and other shared charges.');
        $linkCard($base . '/admin/pricing/margins.php', 'Profit Margin Settings', 'Your profit share in the selling price — default and per category or product.');
        ?>
    </div>
</div>

<?php
admin_layout_end();
