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

$standard = [
    'wastage_pct' => 15.0,
    'packaging' => '₹10/packet (pack default or global)',
    'labour' => '₹5/packet',
    'cutting' => '₹2/kg purchased',
    'other' => '₹3/packet',
    'prep' => '₹0 (variant)',
    'variant_other' => '₹0 (variant)',
    'margin_default' => '10% global',
    'margin_rtc' => '15% Ready-to-Cook category',
];

$pdo = Database::pdo();
$products = $pdo->query(
    'SELECT p.id, p.name, p.category_id, c.name AS category_name
     FROM products p
     LEFT JOIN categories c ON c.id = p.category_id
     WHERE EXISTS (SELECT 1 FROM product_ingredients i WHERE i.product_id = p.id)
     ORDER BY p.name'
)->fetchAll(PDO::FETCH_ASSOC) ?: [];

$rows = [];
$stats = ['products' => count($products), 'variant_conflicts' => 0, 'redundant' => 0, 'review' => 0];

foreach ($products as $prod) {
    $pid = (int) $prod['id'];
    $resolved = PricingCostSettings::resolveForProduct($pid);
    $variants = $pdo->prepare(
        'SELECT v.id, v.name, vc.packaging_charge, vc.prep_charge, vc.other_charge, vc.qty, vc.qty_unit
         FROM product_variants v
         LEFT JOIN variant_cost_settings vc ON vc.variant_id = v.id
         WHERE v.product_id = ?
         ORDER BY v.sort_order, v.id'
    );
    $variants->execute([$pid]);
    foreach ($variants->fetchAll(PDO::FETCH_ASSOC) ?: [] as $vr) {
        $vid = (int) $vr['id'];
        $notes = [];
        $prep = $vr['prep_charge'] !== null ? (float) $vr['prep_charge'] : null;
        $other = $vr['other_charge'] !== null ? (float) $vr['other_charge'] : null;
        $pack = $vr['packaging_charge'] !== null ? (float) $vr['packaging_charge'] : null;
        if ($prep !== null && $prep > 0) {
            $notes[] = ['prep_charge', $prep, $prep === 5.0 ? 'redundant' : 'review'];
        }
        if ($other !== null && $other > 0) {
            $notes[] = ['other_charge', $other, $other === 5.0 || $other === 3.0 ? 'redundant' : 'review'];
        }
        if ($pack !== null) {
            $inh = PricingCostSettings::resolvePackagingCharge($vid);
            $notes[] = ['packaging_charge', $pack, abs($pack - (float) $inh['value']) < 0.01 ? 'redundant' : 'review'];
        }
        if ($notes === []) {
            continue;
        }
        $calc = PricingCalculator::forVariant($vid);
        $stats['variant_conflicts']++;
        foreach ($notes as $n) {
            if ($n[2] === 'redundant') {
                $stats['redundant']++;
            } else {
                $stats['review']++;
            }
        }
        $rows[] = [
            'product_id' => $pid,
            'product_name' => (string) $prod['name'],
            'category' => (string) ($prod['category_name'] ?? ''),
            'variant_id' => $vid,
            'variant_name' => (string) $vr['name'],
            'pack_qty' => trim((string) ($vr['qty'] ?? '') . ' ' . (string) ($vr['qty_unit'] ?? '')),
            'notes' => $notes,
            'total_cost' => $calc['total_cost'] ?? null,
            'prep_in_total' => $calc['prep_charge'] ?? 0,
            'other_in_total' => $calc['other_charge'] ?? 0,
            'packaging' => $calc['packaging_charge'] ?? null,
            'margin' => $resolved['margin_pct'] ?? null,
        ];
    }
}

admin_layout_start(['pageTitle' => 'Pricing override audit', 'activeAdminNav' => 'pricing']);
$pageHeading = 'Pricing override audit';
$pageDescription = 'Variant-level prep, other and packaging overrides vs current shop defaults. Redundant = likely safe to clear after approval.';
$breadcrumbs = [
    ['label' => 'Catalogue'],
    ['label' => 'Pricing management'],
    ['label' => 'Override audit'],
];
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
?>

<div class="at-admin-card mb-4">
    <div class="at-admin-card__body text-sm space-y-2">
        <p class="m-0"><strong>Standard (inherit):</strong>
            <?= Security::escape(implode(' · ', $standard)) ?>
        </p>
        <p class="m-0">
            Configured products: <strong><?= (int) $stats['products'] ?></strong> ·
            Variants with explicit overrides: <strong><?= (int) $stats['variant_conflicts'] ?></strong> ·
            Redundant flags: <strong><?= (int) $stats['redundant'] ?></strong> ·
            Needs review: <strong><?= (int) $stats['review'] ?></strong>
        </p>
        <p class="at-muted m-0 text-xs">Clear overrides via each product&rsquo;s Cost &amp; pricing tab (advanced variant table) or approved bulk SQL — this page is read-only.</p>
    </div>
</div>

<div class="at-admin-table-wrap">
    <table class="at-admin-table at-admin-table--cards">
        <thead><tr>
            <th>Product</th>
            <th>Variant</th>
            <th>Overrides</th>
            <th class="text-right">Total cost</th>
            <th>Verdict</th>
            <th class="is-actions">Action</th>
        </tr></thead>
        <tbody>
        <?php if ($rows === []): ?>
            <tr><td colspan="6" class="at-muted">No variant prep/other/packaging overrides on configured products.</td></tr>
        <?php else: foreach ($rows as $r): ?>
            <tr>
                <td data-label="Product">
                    <a href="<?= Security::escape(url_base()) ?>/admin/products/edit.php?id=<?= (int) $r['product_id'] ?>#pricing"><?= Security::escape($r['product_name']) ?></a>
                    <div class="text-xs at-muted"><?= Security::escape($r['category']) ?></div>
                </td>
                <td data-label="Variant"><?= Security::escape($r['variant_name']) ?> <span class="at-muted"><?= Security::escape($r['pack_qty']) ?></span></td>
                <td data-label="Overrides">
                    <?php foreach ($r['notes'] as $n): ?>
                        <div class="text-sm"><?= Security::escape($n[0]) ?>: ₹<?= number_format((float) $n[1], 2) ?> <span class="at-status <?= $n[2] === 'redundant' ? 'at-status--warn' : '' ?>"><?= Security::escape($n[2]) ?></span></div>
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
                        if ($n[2] === 'review') {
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