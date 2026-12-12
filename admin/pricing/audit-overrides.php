<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('pricing');
if (!Install::isSchemaReady() || !AdminAuth::check()) {
    admin_layout_start(['pageTitle' => 'Override audit', 'activeAdminNav' => 'pricing']);
    echo '<p>Database not ready.</p>';
    admin_layout_end();
    exit;
}

$audit = PricingOverrideAudit::collect();
$standard = $audit['standard'];
$categoryRows = $audit['category_rows'];
$rows = $audit['rows'];
$stats = $audit['stats'];

admin_layout_start(['pageTitle' => 'Pricing override audit', 'activeAdminNav' => 'pricing']);
$pageHeading = 'Pricing override audit';
$pageDescription = 'Category, product, ingredient and variant overrides vs current inherited Smart Pricing defaults. Redundant = matches inherited value.';
$breadcrumbs = [
    ['label' => 'Catalogue'],
    ['label' => 'Pricing management'],
    ['label' => 'Override audit'],
];
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
?>

<div class="at-admin-card mb-4">
    <div class="at-admin-card__body text-sm space-y-2">
        <p class="m-0"><strong>Current defaults (inherit):</strong>
            <?= Security::escape(implode(' · ', $standard)) ?>
        </p>
        <p class="m-0">
            Configured products: <strong><?= (int) $stats['products'] ?></strong> ·
            Category overrides: <strong><?= (int) $stats['category_overrides'] ?></strong> ·
            Product overrides: <strong><?= (int) $stats['product_overrides'] ?></strong> ·
            Ingredient overrides: <strong><?= (int) $stats['ingredient_overrides'] ?></strong> ·
            Variant overrides: <strong><?= (int) $stats['variant_conflicts'] ?></strong> ·
            Redundant flags: <strong><?= (int) $stats['redundant'] ?></strong> ·
            Needs review: <strong><?= (int) $stats['review'] ?></strong>
        </p>
        <p class="at-muted m-0 text-xs">Clear overrides via each product&rsquo;s Cost &amp; pricing tab or Category/Cost Settings — blank inherits, explicit 0 is preserved as zero. This page is read-only.</p>
    </div>
</div>

<?php if ($categoryRows !== []): ?>
<div class="at-admin-table-wrap mb-4">
    <table class="at-admin-table at-admin-table--cards">
        <thead><tr>
            <th>Category</th>
            <th>Category overrides vs global</th>
            <th>Verdict</th>
            <th class="is-actions">Action</th>
        </tr></thead>
        <tbody>
        <?php foreach ($categoryRows as $cr): ?>
            <tr>
                <td data-label="Category"><strong><?= Security::escape($cr['category_name']) ?></strong></td>
                <td data-label="Overrides">
                    <?php foreach ($cr['notes'] as $n): ?>
                        <div class="text-sm">
                            <?= Security::escape($n['label']) ?>: <strong><?= Security::escape($n['value_display']) ?></strong>
                            <span class="text-xs at-muted">(vs <?= Security::escape($n['inherited_display']) ?> from <?= Security::escape($n['inherited_source']) ?>)</span>
                            <span class="at-status <?= $n['verdict'] === 'redundant' ? 'at-status--warn' : '' ?>"><?= Security::escape($n['verdict']) ?></span>
                        </div>
                    <?php endforeach; ?>
                </td>
                <td data-label="Verdict">
                    <?php
                    $hasReview = false;
                    foreach ($cr['notes'] as $n) {
                        if ($n['verdict'] === 'review') {
                            $hasReview = true;
                        }
                    }
                    echo $hasReview ? 'Owner review' : 'Likely redundant';
                    ?>
                </td>
                <td data-label="Action" class="is-actions">
                    <a class="at-btn at-btn--sm at-btn--secondary at-focusable" href="<?= Security::escape(url_base()) ?>/admin/categories/edit.php?id=<?= (int) $cr['category_id'] ?>">Category</a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<div class="at-admin-table-wrap">
    <table class="at-admin-table at-admin-table--cards">
        <thead><tr>
            <th>Product</th>
            <th>Scope / Variant</th>
            <th>Overrides</th>
            <th class="text-right">Total cost</th>
            <th>Verdict</th>
            <th class="is-actions">Action</th>
        </tr></thead>
        <tbody>
        <?php if ($rows === []): ?>
            <tr><td colspan="6" class="at-muted">No product, ingredient or variant overrides on configured products.</td></tr>
        <?php else: foreach ($rows as $r): ?>
            <tr>
                <td data-label="Product">
                    <a href="<?= Security::escape(url_base()) ?>/admin/products/edit.php?id=<?= (int) $r['product_id'] ?>#pricing"><?= Security::escape($r['product_name']) ?></a>
                    <div class="text-xs at-muted"><?= Security::escape($r['category']) ?></div>
                </td>
                <td data-label="Scope / Variant"><?= Security::escape($r['variant_name']) ?> <span class="at-muted"><?= Security::escape($r['pack_qty']) ?></span></td>
                <td data-label="Overrides">
                    <?php foreach ($r['notes'] as $n): ?>
                        <div class="text-sm">
                            <?= Security::escape($n['label']) ?>: <strong><?= Security::escape($n['value_display']) ?></strong>
                            <span class="text-xs at-muted">(vs <?= Security::escape($n['inherited_display']) ?> from <?= Security::escape($n['inherited_source']) ?>)</span>
                            <span class="at-status <?= $n['verdict'] === 'redundant' ? 'at-status--warn' : '' ?>"><?= Security::escape($n['verdict']) ?></span>
                        </div>
                    <?php endforeach; ?>
                    <?php if ((float) ($r['prep_in_total'] ?? 0) > 0 || (float) ($r['other_in_total'] ?? 0) > 0): ?>
                        <div class="text-xs at-muted mt-1">In calc: prep ₹<?= number_format((float) $r['prep_in_total'], 2) ?> · variant other ₹<?= number_format((float) $r['other_in_total'], 2) ?></div>
                    <?php endif; ?>
                </td>
                <td data-label="Total cost" class="text-right at-num">₹<?= $r['total_cost'] !== null ? number_format((float) $r['total_cost'], 2) : '—' ?></td>
                <td data-label="Verdict">
                    <?php
                    $hasReview = false;
                    foreach ($r['notes'] as $n) {
                        if ($n['verdict'] === 'review') {
                            $hasReview = true;
                        }
                    }
                    echo $hasReview ? 'Owner review' : 'Likely redundant';
                    ?>
                </td>
                <td data-label="Action" class="is-actions">
                    <a class="at-btn at-btn--sm at-btn--secondary at-focusable" href="<?= Security::escape(url_base()) ?>/admin/products/edit.php?id=<?= (int) $r['product_id'] ?>#pricing">Cost tab</a>
                </td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>

<?php admin_layout_end(); ?>
